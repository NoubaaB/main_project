<?php

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\CompanySetting;
use App\Models\Role;
use App\Models\StaticCharge;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AiDatabaseService;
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
    $lm = new LMStudioService(null, config('services.lmstudio.url', 'http://192.168.1.160:1234'), 'qwen/qwen3.8-27b');
    $discovery = $lm->listModels();

    if (!$discovery['lmstudio_online']) {
        $this->markTestSkipped('Live LM Studio LAN server at 192.168.1.160:1234 is not reachable from test runner.');
    }

    expect(array_column($discovery['models'], 'id'))->toContain('qwen/qwen3.8-27b');

    $dakhlaPrompt = app(DakhlaAccountingPromptService::class);
    $thinkingDeltas = [];
    $answerDeltas = [];

    $res = $lm->streamChat(
        [
            ['role' => 'system', 'content' => $dakhlaPrompt->getDakhlaAccountingRulesPrompt()],
            ['role' => 'user', 'content' => 'In Dakhla, Morocco, for a client invoice of 10000 DH, what is the TVA rate (%) and final Net amount to pay? Reply concisely in 1 sentence.'],
        ],
        [
            'model' => 'qwen/qwen3.8-27b',
            'reasoning_effort' => 'low',
            'max_tokens' => 250,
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
