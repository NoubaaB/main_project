<?php

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiDataEntryBatchJob;
use App\Models\AiDataEntryBatch;
use App\Models\AiDataEntryChunk;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\Corporal;
use App\Models\FortnightActivity;
use App\Models\Role;
use App\Models\Section;
use App\Models\User;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use App\Services\Ai\DataEntry\AiDataEntryImportParser;
use App\Services\Ai\DataEntry\DataEntryTableRegistry;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Mutations\Tools\ProposeDataEntryBatchTool;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Storage::fake('local');
    ModelChangeObserver::resetMutes();
    // Prevent single-process PHPUnit heap accumulation across hundreds of preceding
    // tests from prematurely tripping the 192 MB worker chunk continuation budget.
    config()->set(
        'ai_mutations.data_entry.chunk_memory_mb',
        max(512, (int) ceil(memory_get_usage(true) / (1024 * 1024)) + 256)
    );
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function deRoleUser(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true,
    bool $uniqueSuffix = true
): User {
    $name = $uniqueSuffix ? ($roleName . ' ' . Str::random(6)) : $roleName;

    $role = Role::create([
        'name' => $name,
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * @return array<int, string>
 */
function deFullWorkforcePermissions(): array
{
    return [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.view_audit',
        'workforce.view',
        'workforce.fortnight',
        'workforce.create',
        'workforce.edit',
    ];
}

/**
 * @return array{workforces: array<int, Workforce>, section: Section, corporal: Corporal}
 */
function deSeedWorkforceFixtures(int $workforceCount = 3): array
{
    $section = Section::create([
        'name' => 'Section Filetage ' . Str::random(4),
        'daily_price' => 150.00,
        'is_price_modifiable' => true,
    ]);

    $corporal = Corporal::create([
        'full_name' => 'Caporal Dakhla ' . Str::random(4),
        'sex' => 'male',
        'daily_price' => 180.00,
    ]);

    $workforces = [];
    for ($i = 1; $i <= $workforceCount; $i++) {
        $workforces[] = Workforce::create([
            'full_name' => "Ouvrier DataEntry {$i}",
            'matricule' => 'DE-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '-' . Str::random(3),
            'sex' => $i % 2 === 0 ? 'female' : 'male',
            'daily_price' => 120.00,
        ]);
    }

    return [
        'workforces' => $workforces,
        'section' => $section,
        'corporal' => $corporal,
    ];
}

/**
 * Build a valid in-memory XLSX file and return its binary contents.
 *
 * @param array<int, array<int, mixed>> $sheetRows
 */
function deBuildXlsxBytes(array $sheetRows): string
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    foreach ($sheetRows as $rowIdx => $cols) {
        foreach ($cols as $colIdx => $val) {
            $sheet->setCellValue([$colIdx + 1, $rowIdx + 1], $val);
        }
    }

    $tmp = tempnam(sys_get_temp_dir(), 'dexlsx_');
    $writer = new XlsxWriter($spreadsheet);
    $writer->save($tmp);
    $bytes = (string) file_get_contents($tmp);
    $spreadsheet->disconnectWorksheets();
    unset($spreadsheet);
    @unlink($tmp);

    return $bytes;
}

/**
 * Build a raw ZIP archive in memory (for macro/corrupted spreadsheet security tests).
 *
 * @param array<string, string> $entries
 */
function deBuildZipBytes(array $entries): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'dezip_');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}

/**
 * Propose + confirm (+ optionally execute) via HTTP endpoints.
 *
 * @param array<string, mixed> $proposePayload
 * @return array{propose: \Illuminate\Testing\TestResponse, confirm: \Illuminate\Testing\TestResponse, execute: ?\Illuminate\Testing\TestResponse, proposal: AiMutationProposal, batch: AiDataEntryBatch}
 */
function deProposeConfirmExecute(
    \Tests\TestCase $test,
    array $proposePayload,
    bool $execute = true
): array {
    $proposeRes = $test->postJson('/api/ai/data-entry/batches/propose', $proposePayload);
    $proposeRes->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $hash = (string) $proposeRes->json('proposal.proposal_hash');
    $challenge = $proposeRes->json('proposal.challenge_phrase');

    $confirmBody = [
        'proposal_hash' => $hash,
        'acknowledged' => true,
    ];
    if (is_string($challenge) && $challenge !== '') {
        $confirmBody['challenge_phrase'] = $challenge;
    }

    $confirmRes = $test->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", $confirmBody);
    $confirmRes->assertStatus(200);

    $executeRes = null;
    if ($execute) {
        $executeRes = $test->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
            'proposal_hash' => $hash,
        ]);
    }

    $proposal = AiMutationProposal::where('uuid', $uuid)->firstOrFail();
    $batch = AiDataEntryBatch::where('proposal_id', $proposal->id)->firstOrFail();

    return [
        'propose' => $proposeRes,
        'confirm' => $confirmRes,
        'execute' => $executeRes,
        'proposal' => $proposal,
        'batch' => $batch,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. End-to-End Unlimited Bulk Data Entry (> 1,000 records: 1,200 rows)
// ─────────────────────────────────────────────────────────────────────────────

it('1. stages, confirms, and executes 1,200 fortnight_activities rows across 12 chunks with private disk staging, bounded preview, 409 hash tamper guard, and idempotent replay', function () {
    // Verify defaults: unlimited bulk (0) and Stage 5A
    expect(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled')
        ->and(config('ai_mutations.data_entry.max_bulk_items'))->toBe(0)
        ->and(config('ai_mutations.data_entry.chunk_size'))->toBe(100)
        ->and(config('ai_mutations.data_entry.preview_rows'))->toBe(20);

    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(40);
    $user = deRoleUser('UnlimitedBulkOperator', deFullWorkforcePermissions());
    Sanctum::actingAs($user);

    // Explicit max_bulk_items > 0 is still enforced when configured
    config()->set('ai_mutations.data_entry.max_bulk_items', 5);
    $capRows = [];
    for ($i = 0; $i < 6; $i++) {
        $capRows[] = [
            'workforce_id' => $fixtures['workforces'][0]->id,
            'date' => Carbon::create(2026, 9, 1)->addDays($i)->toDateString(),
            'section_id' => $fixtures['section']->id,
            'price' => 150,
        ];
    }
    $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'reject',
        'rows' => $capRows,
    ])->assertStatus(422);

    // Reset to unlimited default (0) and propose 1,200 rows (40 workforces x 30 days)
    config()->set('ai_mutations.data_entry.max_bulk_items', 0);

    $rows = [];
    $baseDate = Carbon::create(2026, 11, 1);
    for ($d = 0; $d < 30; $d++) {
        $dateStr = $baseDate->copy()->addDays($d)->toDateString();
        foreach ($fixtures['workforces'] as $wf) {
            $rows[] = [
                'workforce_id' => $wf->id,
                'date' => $dateStr,
                'section_id' => $fixtures['section']->id,
                'price' => 155.50,
            ];
        }
    }
    expect($rows)->toHaveCount(1200);

    $proposeRes = $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'reject',
        'rows' => $rows,
        'summary' => 'Unlimited 1,200-row November fortnight batch',
    ])->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $hash = (string) $proposeRes->json('proposal.proposal_hash');
    $challenge = (string) $proposeRes->json('proposal.challenge_phrase');
    $batchUuid = (string) $proposeRes->json('batch.uuid');

    /** @var AiMutationProposal $proposal */
    $proposal = AiMutationProposal::where('uuid', $uuid)->firstOrFail();
    /** @var AiDataEntryBatch $batch */
    $batch = AiDataEntryBatch::where('uuid', $batchUuid)->firstOrFail();

    expect($batch->total_rows)->toBe(1200)
        ->and($batch->valid_rows)->toBe(1200)
        ->and($batch->invalid_rows)->toBe(0)
        ->and($batch->total_chunks)->toBe(12)
        ->and($batch->status)->toBe(AiDataEntryBatch::STATUS_READY);

    // 12 chunks created on private local disk; proposal normalized_payload stays compact (no row bloat)
    $chunks = AiDataEntryChunk::where('batch_id', $batch->id)->orderBy('chunk_index')->get();
    expect($chunks)->toHaveCount(12)
        ->and(Storage::disk('local')->exists((string) $batch->storage_path))->toBeTrue()
        ->and(array_key_exists('rows', $proposal->normalized_payload ?? []))->toBeFalse()
        ->and($proposal->normalized_payload['total_chunks'] ?? null)->toBe(12)
        ->and(count($proposal->preview_summary['preview_rows'] ?? []))->toBeLessThanOrEqual(20)
        ->and(count($proposal->preview_summary['preview_rows'] ?? []))->toBe(20)
        ->and(count($batch->preview_sample_json ?? []))->toBeLessThanOrEqual(20);

    foreach ($chunks as $chunk) {
        expect($chunk->row_count)->toBe(100)
            ->and(Storage::disk('local')->exists((string) $chunk->chunk_payload_path))->toBeTrue();
    }

    // Tampered hash on confirm returns 409
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => str_repeat('a', 64),
        'acknowledged' => true,
        'challenge_phrase' => $challenge,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');

    // Valid confirm returns 200
    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'challenge_phrase' => $challenge,
    ])
        ->assertStatus(200)
        ->assertJsonPath('proposal.status', AiMutationProposal::STATUS_CONFIRMED);

    // Execute (queue_connection=sync runs ExecuteAiDataEntryBatchJob synchronously across all 12 chunks)
    Event::fake([ModelChanged::class]);
    $execRes = $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
        'proposal_hash' => $hash,
    ]);
    expect(in_array($execRes->status(), [200, 202], true))->toBeTrue();

    $batch->refresh();
    $proposal->refresh();

    expect($batch->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($batch->processed_chunks)->toBe(12)
        ->and($batch->inserted_count)->toBe(1200)
        ->and($batch->updated_count)->toBe(0)
        ->and($batch->failed_count)->toBe(0)
        ->and($proposal->status)->toBe(AiMutationProposal::STATUS_EXECUTED)
        ->and(FortnightActivity::count())->toBe(1200);

    // Polling endpoint confirms completed status & 100% progress
    $this->getJson("/api/ai/data-entry/batches/{$batch->uuid}")
        ->assertStatus(200)
        ->assertJsonPath('batch.status', AiDataEntryBatch::STATUS_COMPLETED)
        ->assertJsonPath('batch.processed_chunks', 12)
        ->assertJsonPath('batch.inserted_count', 1200);

    // Repeated execution is idempotent (HTTP 200, zero duplicate inserts)
    $replayRes = $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
        'proposal_hash' => $hash,
    ])
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('idempotent_replay', true);

    expect($replayRes->json('execution_result.inserted_count'))->toBe(1200)
        ->and(FortnightActivity::count())->toBe(1200);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. FortnightActivity Domain Validation Rules
// ─────────────────────────────────────────────────────────────────────────────

it('2. enforces FortnightActivity XOR section/corporal, Q1/Q2 derivation & mismatch, non-negative price, workforce FK, and paid fortnight lock', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(2);
    $wf1 = $fixtures['workforces'][0];
    $wf2 = $fixtures['workforces'][1];
    $section = $fixtures['section'];
    $corporal = $fixtures['corporal'];

    // Lock November 2026 Q1 for wf1 as paid
    WorkforceFortnightPayment::create([
        'workforce_id' => $wf1->id,
        'year' => 2026,
        'month' => 11,
        'fortnight_period' => 'Q1',
        'is_paid' => true,
    ]);

    $user = deRoleUser('DomainRuleOperator', deFullWorkforcePermissions());
    Sanctum::actingAs($user);

    // When ALL rows fail domain rules -> 422 validation_failed with zero staged batches
    $allBad = $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'rows' => [
            // Both section_id AND corporal_id set (XOR violation)
            ['workforce_id' => $wf2->id, 'date' => '2026-11-05', 'section_id' => $section->id, 'corporal_id' => $corporal->id, 'price' => 120],
            // Neither section_id NOR corporal_id set (XOR violation)
            ['workforce_id' => $wf2->id, 'date' => '2026-11-06', 'price' => 120],
            // Period mismatch (day 5 is Q1, not Q2)
            ['workforce_id' => $wf2->id, 'date' => '2026-11-05', 'fortnight_period' => 'Q2', 'section_id' => $section->id, 'price' => 120],
            // Negative price
            ['workforce_id' => $wf2->id, 'date' => '2026-11-07', 'section_id' => $section->id, 'price' => -25],
            // Non-existent workforce FK
            ['workforce_id' => 999999, 'date' => '2026-11-08', 'section_id' => $section->id, 'price' => 120],
            // Paid fortnight lock (wf1, 2026-11-10 -> Q1 is paid!)
            ['workforce_id' => $wf1->id, 'date' => '2026-11-10', 'section_id' => $section->id, 'price' => 120],
        ],
    ])->assertStatus(422);

    $allErrText = json_encode($allBad->json('errors'));
    expect($allErrText)->toContain('XOR')
        ->and($allErrText)->toContain('Either section_id or corporal_id')
        ->and($allErrText)->toContain('belongs to Q1, not Q2')
        ->and($allErrText)->toContain('price must be >= 0')
        ->and($allErrText)->toContain('does not exist')
        ->and($allErrText)->toContain('already marked as paid and locked')
        ->and(AiDataEntryBatch::count())->toBe(0);

    // Mixed batch: 2 valid rows (auto-derived Q1/Q2 + default price from section/corporal) + 1 paid-locked row
    $mixed = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'rows' => [
            // Auto-derives Q1 (day 10) and default price from section (150.00)
            ['workforce_id' => $wf2->id, 'date' => '2026-11-10', 'section_id' => $section->id],
            // Auto-derives Q2 (day 20) and default price from corporal (180.00)
            ['workforce_id' => $wf1->id, 'date' => '2026-11-20', 'corporal_id' => $corporal->id],
            // Paid fortnight Q1 for wf1 -> invalid & excluded
            ['workforce_id' => $wf1->id, 'date' => '2026-11-04', 'section_id' => $section->id, 'price' => 150],
        ],
    ], execute: true);

    $mixed['execute']->assertStatus(200);
    $batch = $mixed['batch']->fresh();

    expect($batch->total_rows)->toBe(3)
        ->and($batch->valid_rows)->toBe(2)
        ->and($batch->invalid_rows)->toBe(1)
        ->and($batch->inserted_count)->toBe(2);

    $actQ1 = FortnightActivity::where('workforce_id', $wf2->id)->whereDate('date', '2026-11-10')->firstOrFail();
    $actQ2 = FortnightActivity::where('workforce_id', $wf1->id)->whereDate('date', '2026-11-20')->firstOrFail();

    expect($actQ1->fortnight_period)->toBe('Q1')
        ->and((float) $actQ1->price)->toBe(150.0)
        ->and($actQ1->section_id)->toBe($section->id)
        ->and($actQ1->corporal_id)->toBeNull()
        ->and($actQ2->fortnight_period)->toBe('Q2')
        ->and((float) $actQ2->price)->toBe(180.0)
        ->and($actQ2->corporal_id)->toBe($corporal->id)
        ->and($actQ2->section_id)->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Duplicate Handling Policies (reject / skip / update)
// ─────────────────────────────────────────────────────────────────────────────

it('3. enforces duplicate handling policies (reject, skip, update with before_snapshots_json) on (workforce_id, date, fortnight_period)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(1);
    $wf = $fixtures['workforces'][0];
    $section = $fixtures['section'];
    $corporal = $fixtures['corporal'];

    $existing = FortnightActivity::create([
        'workforce_id' => $wf->id,
        'date' => '2026-11-05',
        'fortnight_period' => 'Q1',
        'section_id' => $section->id,
        'corporal_id' => null,
        'price' => 100.00,
        'is_fixed_price' => false,
    ]);

    $user = deRoleUser('DupPolicyOperator', deFullWorkforcePermissions());
    Sanctum::actingAs($user);

    // 3a. duplicate_policy = reject (all-duplicate batch rejected at propose 422)
    $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'reject',
        'rows' => [
            ['workforce_id' => $wf->id, 'date' => '2026-11-05', 'fortnight_period' => 'Q1', 'section_id' => $section->id, 'price' => 200],
        ],
    ])->assertStatus(422);

    // 3b. duplicate_policy = skip (duplicate skipped, new row inserted)
    $skipRun = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'skip',
        'rows' => [
            ['workforce_id' => $wf->id, 'date' => '2026-11-05', 'fortnight_period' => 'Q1', 'section_id' => $section->id, 'price' => 999],
            ['workforce_id' => $wf->id, 'date' => '2026-11-06', 'fortnight_period' => 'Q1', 'section_id' => $section->id, 'price' => 160],
        ],
    ], execute: true);

    $skipRun['execute']->assertStatus(200);
    $skipBatch = $skipRun['batch']->fresh();
    expect($skipBatch->inserted_count)->toBe(1)
        ->and($skipBatch->skipped_count)->toBe(1)
        ->and($skipBatch->updated_count)->toBe(0)
        ->and((float) $existing->fresh()->price)->toBe(100.0);

    // 3c. duplicate_policy = update (existing updated, before_snapshots_json captured)
    $updateRun = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'update',
        'rows' => [
            ['workforce_id' => $wf->id, 'date' => '2026-11-05', 'fortnight_period' => 'Q1', 'corporal_id' => $corporal->id, 'price' => 225.75, 'is_fixed_price' => true],
            ['workforce_id' => $wf->id, 'date' => '2026-11-07', 'fortnight_period' => 'Q1', 'section_id' => $section->id, 'price' => 170],
        ],
    ], execute: true);

    $updateRun['execute']->assertStatus(200);
    $updBatch = $updateRun['batch']->fresh();
    $updChunk = AiDataEntryChunk::where('batch_id', $updBatch->id)->firstOrFail();

    $updatedSnaps = array_values(array_filter(
        $updChunk->before_snapshots_json ?? [],
        static fn (array $entry): bool => ($entry['kind'] ?? null) === 'updated'
    ));
    $insertedSnaps = array_values(array_filter(
        $updChunk->before_snapshots_json ?? [],
        static fn (array $entry): bool => ($entry['kind'] ?? null) === 'inserted'
    ));

    expect($updBatch->inserted_count)->toBe(1)
        ->and($updBatch->updated_count)->toBe(1)
        ->and($updBatch->skipped_count)->toBe(0)
        ->and((float) $existing->fresh()->price)->toBe(225.75)
        ->and($existing->fresh()->corporal_id)->toBe($corporal->id)
        ->and($existing->fresh()->section_id)->toBeNull()
        ->and($existing->fresh()->is_fixed_price)->toBeTrue()
        ->and($updChunk->before_snapshots_json)->toHaveCount(2)
        ->and($updatedSnaps)->toHaveCount(1)
        ->and($insertedSnaps)->toHaveCount(1)
        ->and($updatedSnaps[0]['id'])->toBe($existing->id)
        ->and((float) $updatedSnaps[0]['before']['price'])->toBe(100.0)
        ->and($updatedSnaps[0]['before']['section_id'])->toBe($section->id);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. CSV / XLSX Upload Parsing & Security
// ─────────────────────────────────────────────────────────────────────────────

it('4. parses CSV and XLSX uploads, neutralizes CSV/formula injection, and rejects macro-enabled or malicious spreadsheet files', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(1);
    $wf = $fixtures['workforces'][0];
    $section = $fixtures['section'];
    $user = deRoleUser('ImportSecurityOperator', array_merge(deFullWorkforcePermissions(), ['spare_parts.create']));
    Sanctum::actingAs($user);

    /** @var AiDataEntryImportParser $parser */
    $parser = app(AiDataEntryImportParser::class);

    // 4a. Formula injection neutralization via parseCsvString()
    $csvWithFormulas = implode("\n", [
        'name,brand,notes,unit_price',
        '"=SUM(1,1)","+cmd|\'/C calc\'!A0","-1+1",45.50',
        '"@SUM(A1:A2)",SKF,"-12.50",90.00',
    ]);
    $parsedCsv = $parser->parseCsvString($csvWithFormulas);

    expect($parsedCsv['total_rows'])->toBe(2)
        ->and($parsedCsv['formula_cells_neutralized'])->toBe(4)
        ->and($parsedCsv['rows'][0]['name'])->toBe("'=SUM(1,1)")
        ->and($parsedCsv['rows'][0]['brand'])->toBe("'+cmd|'/C calc'!A0")
        ->and($parsedCsv['rows'][0]['notes'])->toBe("'-1+1")
        ->and($parsedCsv['rows'][1]['name'])->toBe("'@SUM(A1:A2)")
        ->and($parsedCsv['rows'][1]['notes'])->toBe('-12.50') // plain signed negative number preserved
        ->and($parsedCsv['warnings'][0] ?? '')->toContain('Neutralized 4 cell(s)')
        ->and(AiDataEntryImportParser::neutralizeForCsvExport('=HYPERLINK("http://evil")'))->toBe("'=HYPERLINK(\"http://evil\")");

    // 4b. Real XLSX upload via HTTP /api/ai/data-entry/batches/propose + execute
    $xlsxBytes = deBuildXlsxBytes([
        ['workforce_id', 'date', 'section_id', 'price'],
        [$wf->id, '2026-11-11', $section->id, 145],
        [$wf->id, '2026-11-12', $section->id, 155],
    ]);

    $xlsxUpload = UploadedFile::fake()->createWithContent('activities.xlsx', $xlsxBytes);
    $xlsxPropose = $this->post('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'file' => $xlsxUpload,
    ])->assertStatus(201);

    expect($xlsxPropose->json('batch.source_type'))->toBe(AiDataEntryBatch::SOURCE_EXCEL)
        ->and($xlsxPropose->json('batch.total_rows'))->toBe(2)
        ->and($xlsxPropose->json('batch.valid_rows'))->toBe(2);

    $xlsxUuid = (string) $xlsxPropose->json('proposal.uuid');
    $xlsxHash = (string) $xlsxPropose->json('proposal.proposal_hash');
    $xlsxChallenge = (string) $xlsxPropose->json('proposal.challenge_phrase');

    $this->postJson("/api/ai/mutations/proposals/{$xlsxUuid}/confirm", [
        'proposal_hash' => $xlsxHash,
        'acknowledged' => true,
        'challenge_phrase' => $xlsxChallenge,
    ])->assertStatus(200);

    $this->postJson("/api/ai/mutations/proposals/{$xlsxUuid}/execute", [
        'proposal_hash' => $xlsxHash,
    ])->assertStatus(200);

    expect(FortnightActivity::count())->toBe(2);

    // 4c. CSV upload via HTTP /api/ai/data-entry/batches/propose
    $csvUpload = UploadedFile::fake()->createWithContent(
        'spare_parts.csv',
        "reference,name,unit_price\n\"DE-CSV-1\",\"=SUM(1,1) Valve\",120\n"
    );
    $csvPropose = $this->post('/api/ai/data-entry/batches/propose', [
        'target_table' => 'spare_parts',
        'operation_type' => 'insert',
        'file' => $csvUpload,
    ])->assertStatus(201);

    expect($csvPropose->json('batch.source_type'))->toBe(AiDataEntryBatch::SOURCE_CSV)
        ->and($csvPropose->json('batch.preview_sample.0.values.name'))->toBe("'=SUM(1,1) Valve");

    // 4d. Reject macro-enabled / unsafe extensions (.xlsm, .docm) and embedded VBA inside .xlsx
    foreach (['macros.xlsm', 'evil.docm'] as $badName) {
        $badFile = UploadedFile::fake()->createWithContent($badName, $xlsxBytes);
        expect(fn () => $parser->parseUploadedFile($badFile))->toThrow(InvalidArgumentException::class);

        $this->post('/api/ai/data-entry/batches/propose', [
            'target_table' => 'fortnight_activities',
            'file' => $badFile,
        ])->assertStatus(422);
    }

    $vbaDisguisedXlsx = UploadedFile::fake()->createWithContent('vba_inside.xlsx', deBuildZipBytes([
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>',
        'xl/vbaProject.bin' => 'MZ_FAKE_VBA_MACRO',
    ]));
    expect(fn () => $parser->parseUploadedFile($vbaDisguisedXlsx))->toThrow(InvalidArgumentException::class);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Synthetic Data Restrictions (Non-Prod Allowed vs Production Blocked)
// ─────────────────────────────────────────────────────────────────────────────

it('5. allows explicitly labeled synthetic test data in non-production and strictly blocks synthetic generation/execution and mutations in production', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(3);
    $user = deRoleUser('SyntheticOperator', deFullWorkforcePermissions());
    Sanctum::actingAs($user);

    // 5a. Non-production synthetic staging & execution succeeds with explicit is_synthetic + synthetic_label
    $synthFlow = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'generator' => [
            'count' => 12,
            'workforce_ids' => array_map(fn ($w) => $w->id, $fixtures['workforces']),
            'section_id' => $fixtures['section']->id,
            'start_date' => '2026-10-01',
            'synthetic_label' => 'QA_SYNTH_BATCH',
        ],
    ], execute: true);

    $synthFlow['execute']->assertStatus(200);
    $synthBatch = $synthFlow['batch']->fresh();

    expect($synthBatch->is_synthetic)->toBeTrue()
        ->and($synthBatch->synthetic_label)->toBe('QA_SYNTH_BATCH')
        ->and($synthBatch->source_type)->toBe(AiDataEntryBatch::SOURCE_SYNTHETIC)
        ->and($synthBatch->inserted_count)->toBe(12)
        ->and(implode(' ', $synthBatch->warnings_json ?? []))->toContain('QA_SYNTH_BATCH')
        ->and(FortnightActivity::count())->toBe(12);

    // Stage a second synthetic batch while in testing, then switch to 'production' to test execution block
    $prodBlockedFlow = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'generator' => [
            'count' => 5,
            'workforce_ids' => [$fixtures['workforces'][0]->id],
            'section_id' => $fixtures['section']->id,
            'start_date' => '2026-12-01',
            'synthetic_label' => 'PROD_BLOCK_TEST',
        ],
    ], execute: false);

    // 5b. Production environment strictly blocks synthetic generator, synthetic batch execution, AND isExecutionGloballyAllowed()
    $origEnv = app()->environment();
    try {
        app()->detectEnvironment(static fn (): string => 'production');

        expect(app(AiMutationPermissionGuard::class)->isExecutionGloballyAllowed())->toBeFalse()
            ->and(config('ai_mutations.data_entry.allow_synthetic_in_production'))->toBeFalse();

        /** @var AiDataEntryImportParser $parser */
        $parser = app(AiDataEntryImportParser::class);
        $adapter = app(DataEntryTableRegistry::class)->resolve('fortnight_activities');
        expect(fn () => $parser->generateSyntheticRows($adapter, 5))->toThrow(RuntimeException::class);

        $this->postJson('/api/ai/data-entry/batches/propose', [
            'target_table' => 'fortnight_activities',
            'generator' => ['count' => 5, 'section_id' => $fixtures['section']->id],
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'proposal_denied');

        $this->postJson('/api/ai/data-entry/batches/propose', [
            'target_table' => 'fortnight_activities',
            'is_synthetic' => true,
            'rows' => [
                ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-12-10', 'section_id' => $fixtures['section']->id],
            ],
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'proposal_denied');

        // Pre-staged synthetic batch cannot execute in production
        $this->postJson("/api/ai/mutations/proposals/{$prodBlockedFlow['proposal']->uuid}/execute", [
            'proposal_hash' => $prodBlockedFlow['proposal']->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        expect(FortnightActivity::count())->toBe(12);
    } finally {
        app()->detectEnvironment(static fn (): string => $origEnv);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Allowlist & RBAC Security Boundaries
// ─────────────────────────────────────────────────────────────────────────────

it('6. blocks unmapped/sensitive tables, raw_sql/hard_delete, super_admin without ai.mutations.*, missing domain perms, and cross-user IDOR', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(1);
    /** @var DataEntryTableRegistry $registry */
    $registry = app(DataEntryTableRegistry::class);

    // 6a. Sensitive / unmapped tables strictly denied
    $deniedTables = [
        'users',
        'roles',
        'invoices',
        'client_invoices',
        'supplier_invoices',
        'payments',
        'ai_mutation_proposals',
        'ai_data_entry_batches',
        'non_existent_custom_table',
    ];
    foreach ($deniedTables as $tbl) {
        expect($registry->isAllowlisted($tbl))->toBeFalse();
    }

    foreach (['raw_sql', 'hard_delete', 'force_delete', 'delete', 'truncate'] as $badOp) {
        expect($registry->isProhibitedOperation($badOp))->toBeTrue();
    }

    // 6b. Super Admin WITHOUT explicit ai.mutations.* is strictly denied (no bypass)
    $superAdminNoOptIn = deRoleUser('SuperAdminNoOptIn', [
        'ai_prompt.view',
        'ai.mutations.manage',
        'workforce.view',
        'workforce.fortnight',
        'workforce.create',
        'spare_parts.create',
    ], isSuperAdmin: true, uniqueSuffix: false);

    Sanctum::actingAs($superAdminNoOptIn);
    $this->getJson('/api/ai/data-entry/tables')->assertStatus(403);
    $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-11-01', 'section_id' => $fixtures['section']->id],
        ],
    ])->assertStatus(403);

    /** @var ProposeDataEntryBatchTool $tool */
    $tool = app(ProposeDataEntryBatchTool::class);
    $toolDenied = $tool->execute($superAdminNoOptIn, [
        'mode' => 'propose',
        'target_table' => 'fortnight_activities',
        'rows' => [['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-11-01', 'section_id' => $fixtures['section']->id]],
    ]);
    expect($toolDenied['ok'])->toBeFalse()
        ->and($toolDenied['permission_denied'])->toBeTrue();

    // 6c. User WITH ai.mutations.propose + bulk + high_impact WITHOUT domain permissions is denied for fortnight_activities
    $mutOnlyUser = deRoleUser('MutOnlyNoDomain', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'spare_parts.create',
    ]);
    Sanctum::actingAs($mutOnlyUser);

    $tablesRes = $this->getJson('/api/ai/data-entry/tables')->assertStatus(200);
    expect(array_keys($tablesRes->json('tables')))->toContain('spare_parts')
        ->and(array_keys($tablesRes->json('tables')))->not->toContain('fortnight_activities');

    $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-11-01', 'section_id' => $fixtures['section']->id],
        ],
    ])->assertStatus(403);

    // 6d. Authorized user hits sensitive table or prohibited operation -> 422
    $fullUser = deRoleUser('FullDeUser', deFullWorkforcePermissions());
    Sanctum::actingAs($fullUser);

    foreach ($deniedTables as $tbl) {
        $this->postJson('/api/ai/data-entry/batches/propose', [
            'target_table' => $tbl,
            'rows' => [['name' => 'Test']],
        ])->assertStatus(422);
    }

    $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'hard_delete',
        'rows' => [['id' => 1]],
    ])->assertStatus(422);

    $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'raw_sql',
        'rows' => [['sql' => 'DROP TABLE users']],
    ])->assertStatus(422);

    // 6e. Cross-user batch isolation (404 masked + audit logged)
    $owned = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-11-01', 'section_id' => $fixtures['section']->id],
        ],
    ], execute: false);

    Sanctum::actingAs($mutOnlyUser);
    $this->getJson("/api/ai/data-entry/batches/{$owned['batch']->uuid}")->assertStatus(404);
    $this->postJson("/api/ai/data-entry/batches/{$owned['batch']->uuid}/resume")->assertStatus(404);
    $this->postJson("/api/ai/data-entry/batches/{$owned['batch']->uuid}/rollback")->assertStatus(404);
    expect(AiMutationAuditLog::where('event_type', 'ownership_access_denied')->where('target_id', $owned['batch']->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Chunk Budget Continuation, Honest Partial Completion, Resume, & SoftDelete Rollback
// ─────────────────────────────────────────────────────────────────────────────

it('7a. supports chunk budget continuation via max_chunks_per_job', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(5);
    $user = deRoleUser('ChunkAndRollbackOp', deFullWorkforcePermissions());
    Sanctum::actingAs($user);

    // 7a. Chunk budget continuation (max_chunks_per_job = 2 on a 4-chunk batch)
    config()->set('ai_mutations.data_entry.chunk_size', 10);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);
    config()->set('ai_mutations.data_entry.max_chunks_per_job', 2);
    config()->set('ai_mutations.queue_connection', 'database');

    $budgetRows = [];
    for ($d = 0; $d < 7; $d++) {
        $dateStr = Carbon::create(2026, 8, 1)->addDays($d)->toDateString();
        foreach ($fixtures['workforces'] as $wf) {
            $budgetRows[] = [
                'workforce_id' => $wf->id,
                'date' => $dateStr,
                'section_id' => $fixtures['section']->id,
                'price' => 140,
            ];
        }
    }
    expect($budgetRows)->toHaveCount(35); // 4 chunks: 10, 10, 10, 5

    Queue::fake();
    $budgetFlow = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'rows' => $budgetRows,
    ], execute: true);
    $budgetFlow['execute']->assertStatus(202);
    Queue::assertPushedOn('ai-mutations', ExecuteAiDataEntryBatchJob::class);

    /** @var AiDataEntryExecutionService $execService */
    $execService = app(AiDataEntryExecutionService::class);

    // First job slice processes 2 chunks and dispatches continuation job
    (new ExecuteAiDataEntryBatchJob((int) $budgetFlow['batch']->id, (int) $budgetFlow['proposal']->id, (int) $user->id))
        ->handle($execService);

    $budgetBatch = $budgetFlow['batch']->fresh();
    expect($budgetBatch->status)->toBe(AiDataEntryBatch::STATUS_QUEUED)
        ->and($budgetBatch->processed_chunks)->toBe(2)
        ->and($budgetBatch->inserted_count)->toBe(20)
        ->and(FortnightActivity::count())->toBe(20);

    // Continuation job slice processes remaining 2 chunks to completion
    (new ExecuteAiDataEntryBatchJob((int) $budgetFlow['batch']->id, (int) $budgetFlow['proposal']->id, (int) $user->id))
        ->handle($execService);

    $budgetBatch->refresh();
    expect($budgetBatch->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($budgetBatch->processed_chunks)->toBe(4)
        ->and($budgetBatch->inserted_count)->toBe(35)
        ->and($budgetFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_EXECUTED)
        ->and(FortnightActivity::count())->toBe(35);
});

it('7b. records honest partial_completed on mid-batch failure, resumes to completion, and compensates via SoftDelete + before-snapshot rollback', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = deSeedWorkforceFixtures(5);
    $user = deRoleUser('PartialAndRollbackOp', deFullWorkforcePermissions());
    Sanctum::actingAs($user);

    // Honest partial_completed on chunk #1 failure, followed by resume
    config()->set('ai_mutations.data_entry.chunk_size', 5);
    config()->set('ai_mutations.data_entry.sync_threshold', 5);
    config()->set('ai_mutations.data_entry.max_chunks_per_job', 50);
    config()->set('ai_mutations.queue_connection', 'sync');

    $partialRows = [];
    for ($d = 0; $d < 3; $d++) {
        $dateStr = Carbon::create(2026, 9, 1)->addDays($d)->toDateString();
        foreach ($fixtures['workforces'] as $wf) {
            $partialRows[] = [
                'workforce_id' => $wf->id,
                'date' => $dateStr,
                'section_id' => $fixtures['section']->id,
                'price' => 150,
            ];
        }
    }
    expect($partialRows)->toHaveCount(15); // 3 chunks of 5 rows

    $partialFlow = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'rows' => $partialRows,
    ], execute: false);

    $chunk1 = AiDataEntryChunk::where('batch_id', $partialFlow['batch']->id)
        ->where('chunk_index', 1)
        ->firstOrFail();
    $chunk1Path = (string) $chunk1->chunk_payload_path;
    $chunk1Backup = Storage::disk('local')->get($chunk1Path);
    Storage::disk('local')->delete($chunk1Path);

    // Execute: chunk 0 succeeds (5 rows), chunk 1 fails -> honest partial_completed
    $this->postJson("/api/ai/mutations/proposals/{$partialFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $partialFlow['proposal']->proposal_hash,
    ]);

    $pBatch = $partialFlow['batch']->fresh();
    expect($pBatch->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED)
        ->and($pBatch->processed_chunks)->toBe(1)
        ->and($pBatch->inserted_count)->toBe(5)
        ->and($pBatch->failed_count)->toBe(5)
        ->and($pBatch->isResumable())->toBeTrue()
        ->and($pBatch->canRollback())->toBeTrue()
        ->and($partialFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and($chunk1->fresh()->status)->toBe(AiDataEntryChunk::STATUS_FAILED)
        ->and(FortnightActivity::count())->toBe(5);

    // Restore chunk 1 payload and resume via HTTP endpoint
    Storage::disk('local')->put($chunk1Path, (string) $chunk1Backup);

    $resumeRes = $this->postJson("/api/ai/data-entry/batches/{$pBatch->uuid}/resume");
    expect(in_array($resumeRes->status(), [200, 202], true))->toBeTrue();

    $pBatch->refresh();
    $freshProposalAfterResume = $partialFlow['proposal']->fresh();
    expect($pBatch->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($pBatch->processed_chunks)->toBe(3)
        ->and($pBatch->inserted_count)->toBe(15)
        ->and($pBatch->failed_count)->toBe(0)
        ->and($freshProposalAfterResume->preview_summary['data_entry_batch']['status'] ?? null)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and(FortnightActivity::count())->toBe(15);

    // SoftDelete + before_snapshots_json rollback compensation
    $existingA = FortnightActivity::where('workforce_id', $fixtures['workforces'][0]->id)
        ->whereDate('date', '2026-09-01')
        ->firstOrFail();
    $existingB = FortnightActivity::where('workforce_id', $fixtures['workforces'][1]->id)
        ->whereDate('date', '2026-09-01')
        ->firstOrFail();

    $mixedRollbackFlow = deProposeConfirmExecute($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'update',
        'rows' => [
            // 2 updates
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-09-01', 'corporal_id' => $fixtures['corporal']->id, 'price' => 310.00],
            ['workforce_id' => $fixtures['workforces'][1]->id, 'date' => '2026-09-01', 'corporal_id' => $fixtures['corporal']->id, 'price' => 320.00],
            // 3 new inserts
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-09-10', 'section_id' => $fixtures['section']->id, 'price' => 155.00],
            ['workforce_id' => $fixtures['workforces'][1]->id, 'date' => '2026-09-10', 'section_id' => $fixtures['section']->id, 'price' => 155.00],
            ['workforce_id' => $fixtures['workforces'][2]->id, 'date' => '2026-09-10', 'section_id' => $fixtures['section']->id, 'price' => 155.00],
        ],
    ], execute: true);

    $mixedRollbackFlow['execute']->assertStatus(200);
    $rbBatch = $mixedRollbackFlow['batch']->fresh();
    expect($rbBatch->inserted_count)->toBe(3)
        ->and($rbBatch->updated_count)->toBe(2)
        ->and((float) $existingA->fresh()->price)->toBe(310.0)
        ->and((float) $existingB->fresh()->price)->toBe(320.0)
        ->and(FortnightActivity::count())->toBe(18);

    $rbChunk = AiDataEntryChunk::where('batch_id', $rbBatch->id)->firstOrFail();
    $insertedIds = $rbChunk->inserted_ids_json;
    expect($insertedIds)->toHaveCount(3);

    $rollbackRes = $this->postJson("/api/ai/data-entry/batches/{$rbBatch->uuid}/rollback")
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rolled_back', true)
        ->assertJsonPath('batch.status', AiDataEntryBatch::STATUS_ROLLED_BACK)
        ->assertJsonPath('batch.rolled_back_count', 5)
        ->assertJsonPath('snackbar.show', true);

    // Inserted rows are SoftDeleted (deleted_at NOT null, record still in DB)
    foreach ($insertedIds as $insId) {
        $trashed = FortnightActivity::withTrashed()->find($insId);
        expect($trashed)->not->toBeNull()
            ->and($trashed->deleted_at)->not->toBeNull();
    }

    // Updated rows restored to exact before-snapshot state
    expect((float) $existingA->fresh()->price)->toBe(150.0)
        ->and($existingA->fresh()->section_id)->toBe($fixtures['section']->id)
        ->and($existingA->fresh()->corporal_id)->toBeNull()
        ->and((float) $existingB->fresh()->price)->toBe(150.0)
        ->and($existingB->fresh()->section_id)->toBe($fixtures['section']->id)
        ->and($existingB->fresh()->corporal_id)->toBeNull()
        ->and(FortnightActivity::count())->toBe(15);

    // Repeated rollback returns idempotent 200 replay
    $this->postJson("/api/ai/data-entry/batches/{$rbBatch->uuid}/rollback")
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rolled_back', true)
        ->assertJsonPath('idempotent_replay', true);
});

// ─────────────────────────────────────────────────────────────────────────────
// 8. Prompt Builder & Registry Invariants
// ─────────────────────────────────────────────────────────────────────────────

it('8. verifies DakhlaFiscalPromptBuilder prompt updates, AiToolRegistry (13 read-only), AiProposalToolRegistry (6 proposal), and single GET audit route', function () {
    /** @var AiToolRegistry $readOnlyRegistry */
    $readOnlyRegistry = app(AiToolRegistry::class);
    $readTools = $readOnlyRegistry->all();

    expect($readTools)->toHaveCount(13)
        ->and(array_keys($readTools))->toEqualCanonicalizing([
            'query_erp_database',
            'warehouse_stock_overview',
            'article_wap_history',
            'client_wap_analytics',
            'invoice_settlement_summary',
            'spare_parts_inventory',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
            'search_business_knowledge',
            'calculate_business_rule',
        ]);
    foreach ($readTools as $t) {
        expect($t->isReadOnly())->toBeTrue();
    }
    expect(fn () => $readOnlyRegistry->register(app(ProposeDataEntryBatchTool::class)))->toThrow(LogicException::class);

    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);
    $proposalTools = $proposalRegistry->all();

    expect($proposalTools)->toHaveCount(6)
        ->and(array_keys($proposalTools))->toEqualCanonicalizing([
            'propose_spare_part_mutation',
            'propose_charge_mutation',
            'propose_production_mutation',
            'propose_shipping_mutation',
            'propose_data_entry_batch',
            'propose_trash_mutation',
        ]);

    config()->set('ai_mutations.enabled', true);
    $user = deRoleUser('PromptVerifyOp', array_merge(deFullWorkforcePermissions(), [
        'charges.view',
        'production.view',
        'shippings.view',
        'spare_parts.view',
    ]));

    $authorizedTools = array_values(array_merge(
        $readOnlyRegistry->getAuthorizedTools($user),
        $proposalRegistry->getAuthorizedTools($user)
    ));

    /** @var DakhlaFiscalPromptBuilder $promptBuilder */
    $promptBuilder = app(DakhlaFiscalPromptBuilder::class);
    $promptWithMutations = $promptBuilder->buildNativeAgentSystemPrompt($user, $authorizedTools);

    expect($promptWithMutations)->not->toContain('STRICT READ-ONLY MODE')
        ->and($promptWithMutations)->toContain('DATA ENTRY VIA CONFIRMED PROPOSALS')
        ->and($promptWithMutations)->toContain('propose_data_entry_batch')
        ->and($promptWithMutations)->toContain('fortnight_activities')
        ->and($promptWithMutations)->not->toContain('only spare parts');

    // Without proposal tools, prompt falls back to READ-ONLY MODE
    $promptReadOnly = $promptBuilder->buildNativeAgentSystemPrompt(
        $user,
        array_values($readOnlyRegistry->getAuthorizedTools($user))
    );
    expect($promptReadOnly)->toContain('STRICT READ-ONLY MODE');

    // Exact 1 GET route under api/ai/mutations/audit
    $auditRoutes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/ai/mutations/audit'))
        ->values();
    expect($auditRoutes)->toHaveCount(1)
        ->and($auditRoutes->first()->methods())->toContain('GET')
        ->and($auditRoutes->first()->methods())->not->toContain('PUT', 'PATCH', 'DELETE', 'POST');
});
