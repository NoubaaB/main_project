<?php

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\CompanySetting;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Ai\AiUiBlueprintService;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

/**
 * Create a mocked UnslothClient backed by Guzzle MockHandler + request history capture.
 *
 * @param array<int, Response> $responses
 * @param array<int, array<string, mixed>> $history
 */
function makeMockedUnslothClient(
    array $responses,
    array &$history = [],
    string $apiKey = 'sk-unsloth-test-key-4a84d230',
    string $defaultModel = 'lmstudio-community/Qwen4-35B-A3B-GGUF',
    int $timeout = 60
): UnslothClient {
    config()->set('services.unsloth.url', 'http://192.168.1.160:8888');
    config()->set('services.unsloth.api_url', 'http://192.168.1.160:8888/v1');
    config()->set('services.unsloth.port', 8888);
    config()->set('services.unsloth.api_key', $apiKey);

    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $guzzle = new Client([
        'handler' => $stack,
        'http_errors' => false,
    ]);

    return new UnslothClient(
        $guzzle,
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        $defaultModel,
        $timeout
    );
}

/**
 * Build a role + user with exact permission keys and optional AI model restrictions.
 *
 * @param array<int, string> $permissions
 * @param array<int, string>|null $allowedAiModels
 */
function createRoleUser(
    array $permissions,
    ?array $allowedAiModels = null,
    ?string $defaultAiModel = null,
    ?bool $canSelectAiModel = null
): User {
    $role = Role::create([
        'name' => 'AI Test Role ' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
        'allowed_ai_models' => $allowedAiModels,
        'default_ai_model' => $defaultAiModel,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
        'can_select_ai_model' => $canSelectAiModel,
        'allowed_ai_models' => $allowedAiModels,
        'default_ai_model' => $defaultAiModel,
    ]);
}

/**
 * Create a Super Admin explicitly opted into the AI Chat segment (zero implicit bypass).
 */
function aiV3ChatAdminUser(object $test): User
{
    $admin = $test->createAdminUser();
    $admin->role->update(['permissions' => ['ai.chat.view']]);

    return $admin->fresh('role');
}

/**
 * Parse raw `event: ... \n data: ... \n\n` frames from a StreamedResponse body.
 *
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function parseSseFrames(string $raw): array
{
    $frames = [];
    $blocks = preg_split("/\r?\n\r?\n/", trim($raw)) ?: [];

    foreach ($blocks as $block) {
        $lines = preg_split("/\r?\n/", trim($block)) ?: [];
        $eventName = 'message';
        $dataLines = [];

        foreach ($lines as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = trim(substr($line, 5));
            }
        }

        if (!empty($dataLines)) {
            $decoded = json_decode(implode("\n", $dataLines), true);
            $frames[] = [
                'event' => $eventName,
                'data' => is_array($decoded) ? $decoded : ['raw' => implode("\n", $dataLines)],
            ];
        }
    }

    return $frames;
}

function buildSseChunkPayload(array $delta, ?string $finishReason = null, string $model = 'lmstudio-community/Qwen4-35B-A3B-GGUF', ?array $usage = null): string
{
    $event = [
        'id' => 'chatcmpl-test',
        'object' => 'chat.completion.chunk',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'delta' => $delta,
            'finish_reason' => $finishReason,
        ]],
    ];

    if ($usage !== null) {
        $event['usage'] = $usage;
    }

    return 'data: ' . json_encode($event, JSON_UNESCAPED_UNICODE) . "\n\n";
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. UNSLOTH STUDIO LIVE DISCOVERY, EMBEDDING EXCLUSION, ALIASES & MODEL LOADING
// ─────────────────────────────────────────────────────────────────────────────

test('UnslothClient discovers live LLMs from /v1/models + /api/inference/status, excludes embeddings, resolves aliases, and loads models cleanly', function () {
    $history = [];
    $unsloth = makeMockedUnslothClient([
        // 1. GET /v1/models discovery
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'object' => 'model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 32768,
                    'max_context_length' => 32768,
                    'display_name' => 'Qwen 3.8 27B',
                ],
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'object' => 'model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => true,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 65536,
                    'max_context_length' => 65536,
                    'display_name' => 'Qwen4 35B A3B',
                    'loaded_instances' => [[
                        'id' => 'qwen35b',
                        'engine' => 'unsloth-studio',
                        'config' => ['context_length' => 16384],
                    ]],
                ],
                [
                    'id' => 'qwen/qwen3-vl-8b',
                    'type' => 'vlm',
                    'object' => 'model',
                    'owned_by' => 'unsloth-studio',
                    'max_context_length' => 32768,
                    'capabilities' => ['vision' => true, 'tool_use' => true],
                ],
                [
                    'id' => 'text-embedding-nomic-embed-text-v1.5',
                    'type' => 'embedding',
                    'architecture' => 'nomic-bert',
                ],
                [
                    'id' => 'BAAI/bge-large-en-v1.5',
                    'type' => 'llm',
                ],
                [
                    'id' => 'BAAI/bge-reranker-v2-m3',
                    'type' => 'rerank',
                ],
            ],
        ])),
        // 2. GET /api/inference/status enrichment
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'qwen35b',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'serving' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 16384,
            'max_context_length' => 65536,
            'supports_reasoning' => true,
            'supports_tools' => true,
            'reasoning_effort_options' => ['off', 'low', 'medium', 'high'],
        ])),
        // 3-4. loadModel() refresh lookup for already-loaded Qwen4
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'loaded' => true,
                    'loaded_instances' => [['id' => 'qwen35b', 'config' => ['context_length' => 16384]]],
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'loaded' => false,
                    'max_context_length' => 32768,
                ],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'qwen35b',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 16384,
        ])),
        // 5-6. loadModel() refresh lookup before POST /api/inference/load for unloaded Qwen3.8
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'loaded' => true,
                    'loaded_instances' => [['id' => 'qwen35b', 'config' => ['context_length' => 16384]]],
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'max_context_length' => 32768,
                ],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
        ])),
        // 7. POST /api/inference/load response
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'loaded',
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'instance_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'load_time_seconds' => 1.45,
            'context_length' => 32768,
        ])),
    ], $history);

    $models = $unsloth->listLlmModels(true);
    expect($models)->toHaveCount(3);
    expect(array_column($models, 'id'))->toBe([
        'lmstudio-community/Qwen4-35B-A3B-GGUF',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        'qwen/qwen3-vl-8b',
    ]);
    expect($models[0]['is_loaded'])->toBeTrue();
    expect($models[0]['instance_id'])->toBe('qwen35b');
    expect($models[0]['supports_reasoning'])->toBeTrue();
    expect($models[0]['thinking_modes'])->toBe(['off', 'low', 'medium', 'high']);
    expect($models[2]['supports_vision'])->toBeTrue();

    // Alias resolution: slug, legacy ID & loaded instance alias -> canonical ID
    expect($unsloth->resolveModelIdAlias('qwen4-35b-a3b'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF');
    expect($unsloth->resolveModelIdAlias('qwen35b'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF');
    expect($unsloth->resolveModelIdAlias('qwen3.8-27b'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF');

    // Already-loaded model returns immediately without POST /api/inference/load
    $already = $unsloth->loadModel('lmstudio-community/Qwen4-35B-A3B-GGUF');
    expect($already['loaded'])->toBeTrue()
        ->and($already['already_loaded'])->toBeTrue()
        ->and($already['instance_id'])->toBe('qwen35b');

    // Unloaded model triggers POST /api/inference/load
    $loaded = $unsloth->loadModel('lmstudio-community/Qwen3.8-27B-GGUF', 32768);
    expect($loaded['loaded'])->toBeTrue()
        ->and($loaded['already_loaded'])->toBeFalse()
        ->and($loaded['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($loaded['context_length'])->toBe(32768)
        ->and($loaded['load_time_ms'])->toBe(1450);

    // Only Unsloth endpoints called (never /api/v0 or /api/v1)
    expect((string) $history[6]['request']->getUri())->toContain('/api/inference/load');
    foreach ($history as $entry) {
        $uri = (string) $entry['request']->getUri();
        expect($uri)->not->toContain('/api/v0/')
            ->and($uri)->not->toContain('/api/v1/');
    }

    // Embedding load strictly throws InvalidArgumentException
    expect(fn () => $unsloth->loadModel('text-embedding-nomic-embed-text-v1.5'))
        ->toThrow(InvalidArgumentException::class);
});

test('UnslothClient falls back from /v1/models to /api/inference/models and /api/inference/status while strictly excluding embeddings', function () {
    // 1. /v1/models 404 -> /api/inference/models 200 + /api/inference/status 200
    $historyFallback = [];
    $unslothFallback = makeMockedUnslothClient([
        new Response(404, [], 'Not Found'),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'models' => [
                ['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'type' => 'llm', 'max_context_length' => 32768],
                ['id' => 'text-embedding-nomic-embed-text-v1.5', 'type' => 'embeddings'],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 32768,
        ])),
    ], $historyFallback);

    $fallbackModels = $unslothFallback->listLlmModels(true);
    expect($fallbackModels)->toHaveCount(1)
        ->and($fallbackModels[0]['id'])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($fallbackModels[0]['is_loaded'])->toBeTrue();
    expect($historyFallback)->toHaveCount(3)
        ->and((string) $historyFallback[0]['request']->getUri())->toContain('/v1/models')
        ->and((string) $historyFallback[1]['request']->getUri())->toContain('/api/inference/models')
        ->and((string) $historyFallback[2]['request']->getUri())->toContain('/api/inference/status');

    // 2. /v1/models returns 200 with only embedding models -> strictly excluded
    $historyEmbedOnly = [];
    $unslothEmbedOnly = makeMockedUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'nomic-ai/nomic-embed-text-v1.5', 'object' => 'model'],
                ['id' => 'BAAI/bge-reranker-v2-m3', 'object' => 'model'],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => [],
        ])),
    ], $historyEmbedOnly);

    expect($unslothEmbedOnly->listLlmModels(true))->toBe([])
        ->and($unslothEmbedOnly->getLastDiscoveryError())->not->toBeEmpty();

    // 3. All Unsloth discovery endpoints down (500) -> returns [] with discovery error (no CLI fallback)
    $historyDown = [];
    $unslothDown = makeMockedUnslothClient([
        new Response(500, [], 'Server Down'),
        new Response(500, [], 'Server Down'),
        new Response(500, [], 'Server Down'),
    ], $historyDown);

    expect($unslothDown->listLlmModels(true))->toBe([])
        ->and($unslothDown->getLastDiscoveryError())->toContain('/v1/models')
        ->and($unslothDown->getLastDiscoveryError())->toContain('/api/inference/models');
});

test('GET /api/ai/models, POST /api/ai/models/load, and Role/User index live AI model sync enforce permissions & exclude embeddings', function () {
    $unsloth = makeMockedUnslothClient([
        // GET /api/ai/models?refresh=1 -> /v1/models + /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'display_name' => 'Qwen4 35B A3B', 'loaded' => true],
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'display_name' => 'Qwen 3.8 27B', 'loaded' => false],
                ['id' => 'text-embedding-nomic-embed-text-v1.5', 'type' => 'embedding'],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
        ])),
        // POST /api/ai/models/load -> discovery inside loadModel() (/v1/models + /api/inference/status)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => false, 'max_context_length' => 32768],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => [],
        ])),
        // POST /api/inference/load returns 404 -> triggers warmup /v1/chat/completions fallback
        new Response(404, [], 'Not Found'),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['content' => 'ok']]],
        ])),
        // GET /api/admin/roles -> User::allAiModelsWithLiveUnsloth() (/v1/models + /api/inference/status)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true],
                ['id' => 'text-embedding-nomic-embed-text-v1.5', 'type' => 'embedding'],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
        ])),
    ]);
    $this->app->instance(UnslothClient::class, $unsloth);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $modelsRes = $this->getJson('/api/ai/models?refresh=1')->assertOk();
    $ids = array_column($modelsRes->json('models'), 'id');
    expect($ids)->toContain('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($ids)->toContain('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($ids)->not->toContain('text-embedding-nomic-embed-text-v1.5');
    expect($modelsRes->json('can_select_model'))->toBeTrue();

    // Load model via warmup fallback
    $loadRes = $this->postJson('/api/ai/models/load', ['model' => 'qwen3.8-27b'])->assertOk();
    expect($loadRes->json('ok'))->toBeTrue()
        ->and($loadRes->json('loaded'))->toBeTrue()
        ->and($loadRes->json('model'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF');

    // Reject embedding load
    $this->postJson('/api/ai/models/load', ['model' => 'text-embedding-nomic-embed-text-v1.5'])
        ->assertStatus(422);

    // Role index sync (User::allAiModelsWithLiveUnsloth) excludes embeddings, includes live LLM & populates unsloth.known_live_model_ids
    $rolesRes = $this->getJson('/api/admin/roles')->assertOk();
    $allAiIds = array_column($rolesRes->json('all_ai_models'), 'id');
    expect($allAiIds)->toContain('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($allAiIds)->not->toContain('text-embedding-nomic-embed-text-v1.5')
        ->and(Cache::get('unsloth.known_live_model_ids'))->toContain('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and(UnslothClient::CACHE_KEY_MODELS)->toBe('unsloth.llm_models');

    // Restricted user without ai.select_model gets 403 on model load
    $basicUser = createRoleUser(['ai_prompt.view']);
    Sanctum::actingAs($basicUser);
    $this->postJson('/api/ai/models/load', ['model' => 'lmstudio-community/Qwen3.8-27B-GGUF'])
        ->assertStatus(403)
        ->assertJsonPath('required_permission', 'ai.select_model');

    // User without ai_prompt.view gets 403 on all /api/ai/* routes
    $noAiUser = createRoleUser(['charges.view']);
    Sanctum::actingAs($noAiUser);
    $this->getJson('/api/ai/models')->assertStatus(403);
    $this->postJson('/api/ai/chat', ['message' => 'Hello'])->assertStatus(403);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. CoT STREAMING, THINKING MODES, INCOGNITO, FEEDBACK, REPLIES, BULK DELETE & RBAC
// ─────────────────────────────────────────────────────────────────────────────

test('POST /api/ai/chat/stream streams thinking_delta -> thinking_done -> answer_delta -> ui -> done without leaking JSON fences', function () {
    $sseStreamBody = implode('', [
        buildSseChunkPayload(['reasoning_content' => 'Checking live Dakhla charges ']),
        buildSseChunkPayload(['reasoning_content' => 'and preparing KPI summary.']),
        buildSseChunkPayload(['content' => "Total charges stand at **15,000.00 MAD**.\n\n"]),
        buildSseChunkPayload(['content' => "```ui-json\n[{\"type\":\"kpi_cards\",\"title\":\"Overview\","]),
        buildSseChunkPayload(['content' => "\"cards\":[{\"label\":\"Charges\",\"value\":15000,\"unit\":\"currency\"}]}]\n```"]),
        buildSseChunkPayload([], 'stop', 'qwen/qwen4-35b-a3b', ['total_tokens' => 142]),
        "data: [DONE]\n\n",
    ]);

    $history = [];
    $lm = makeMockedUnslothClient([
        // ensureModelLoadedIfNeeded -> listLlmModels() (/v1/models + /api/inference/status)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'loaded' => true,
                    'loaded_instances' => [['id' => 'qwen35b']],
                ],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'qwen35b',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'supports_tools' => false,
            'supports_reasoning' => true,
        ])),
        // streamChat() SSE response
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseStreamBody),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $response = $this->post('/api/ai/chat/stream', [
        'message' => 'Hello Jupiter AI, give me an overview of Dakhla operations',
        'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
        'thinking_mode' => 'high',
        'incognito' => false,
    ]);

    $response->assertOk();
    $frames = parseSseFrames($response->streamedContent());
    $eventNames = array_column($frames, 'event');

    expect($eventNames)->toContain('meta')
        ->and($eventNames)->toContain('thinking_delta')
        ->and($eventNames)->toContain('thinking_done')
        ->and($eventNames)->toContain('answer_delta')
        ->and($eventNames)->toContain('ui')
        ->and($eventNames)->toContain('done');

    // Verify order: first thinking_delta < thinking_done < first answer_delta < ui < done
    $firstThinkIdx = array_search('thinking_delta', $eventNames, true);
    $thinkDoneIdx = array_search('thinking_done', $eventNames, true);
    $firstAnswerIdx = array_search('answer_delta', $eventNames, true);
    $uiIdx = array_search('ui', $eventNames, true);
    $doneIdx = array_search('done', $eventNames, true);

    expect($firstThinkIdx)->toBeLessThan($thinkDoneIdx)
        ->and($thinkDoneIdx)->toBeLessThan($firstAnswerIdx)
        ->and($firstAnswerIdx)->toBeLessThan($uiIdx)
        ->and($uiIdx)->toBeLessThan($doneIdx);

    // Raw ui-json fence must NOT leak into streamed answer_delta chunks
    $answerChunks = collect($frames)->where('event', 'answer_delta')->pluck('data.delta')->implode('');
    expect($answerChunks)->toContain('15,000.00 MAD')
        ->and($answerChunks)->not->toContain('ui-json');

    $uiFrame = collect($frames)->firstWhere('event', 'ui');
    expect($uiFrame['data']['ui_components'][0]['type'])->toBe('kpi_cards');

    $doneFrame = collect($frames)->firstWhere('event', 'done');
    expect($doneFrame['data']['ok'])->toBeTrue()
        ->and($doneFrame['data']['thinking_mode'])->toBe('high')
        ->and($doneFrame['data']['conversation_id'])->not->toBeNull();

    // Outgoing Unsloth payload used reasoning_effort=xhigh & instance alias qwen35b
    $chatReqBody = json_decode((string) $history[2]['request']->getBody(), true);
    expect($chatReqBody['reasoning_effort'])->toBe('xhigh')
        ->and($chatReqBody['model'])->toBe('qwen35b');

    // DB persisted both user & assistant messages with reasoning
    $conv = AiConversation::first();
    expect($conv)->not->toBeNull()
        ->and($conv->thinking_mode)->toBe('high');
    $assistantMsg = AiMessage::where('role', 'assistant')->first();
    expect($assistantMsg->reasoning)->toContain('Checking live Dakhla charges')
        ->and($assistantMsg->ui_components)->toHaveCount(1);
});

test('thinking_mode off/low/medium/high and reasoning_effort retry fallback with /no_think work cleanly', function () {
    $history = [];
    $lm = makeMockedUnslothClient([
        // Call 1 (off) -> 400 rejecting reasoning_effort
        new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'Unknown field: reasoning_effort'],
        ])),
        // Retry 1 without reasoning_effort + /no_think
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Fast answer.']]],
        ])),
        // Call 2 (low)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => "<think>Short thought</think>\nLow answer."]]],
        ])),
        // Call 3 (medium)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Medium answer.', 'reasoning_content' => 'Medium CoT']]],
        ])),
        // Call 4 (high)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'High answer.', 'reasoning_content' => 'Deep CoT']]],
        ])),
    ], $history);

    $resOff = $lm->chat([['role' => 'user', 'content' => 'Hi']], null, ['thinking_mode' => 'off']);
    expect($resOff['thinking_mode'])->toBe('off')
        ->and($resOff['content'])->toBe('Fast answer.');

    $firstPayload = json_decode((string) $history[0]['request']->getBody(), true);
    $retryPayload = json_decode((string) $history[1]['request']->getBody(), true);
    expect(array_key_exists('reasoning_effort', $firstPayload))->toBeFalse()
        ->and($firstPayload['enable_thinking'])->toBeFalse()
        ->and($firstPayload['chat_template_kwargs'])->toBe(['enable_thinking' => false])
        ->and(array_key_exists('reasoning_effort', $retryPayload))->toBeFalse()
        ->and(array_key_exists('enable_thinking', $retryPayload))->toBeFalse()
        ->and(array_key_exists('chat_template_kwargs', $retryPayload))->toBeFalse()
        ->and($retryPayload['messages'][0]['content'])->toContain('/no_think');

    $resLow = $lm->chat([['role' => 'user', 'content' => 'Q']], null, ['thinking_mode' => 'low']);
    expect($resLow['reasoning'])->toBe('Short thought')
        ->and($resLow['content'])->toBe('Low answer.');
    expect(json_decode((string) $history[2]['request']->getBody(), true)['reasoning_effort'])->toBe('low');

    $resMed = $lm->chat([['role' => 'user', 'content' => 'Q']], null, ['thinking_mode' => 'medium']);
    expect($resMed['reasoning'])->toBe('Medium CoT');
    expect(json_decode((string) $history[3]['request']->getBody(), true)['reasoning_effort'])->toBe('medium');

    $resHigh = $lm->chat([['role' => 'user', 'content' => 'Q']], null, ['thinking_mode' => 'high']);
    expect($resHigh['reasoning'])->toBe('Deep CoT');
    expect(json_decode((string) $history[4]['request']->getBody(), true)['reasoning_effort'])->toBe('xhigh');
});

test('incognito mode persists zero DB rows while feedback, reply linking, single delete, and bulk delete work cleanly', function () {
    $lm = makeMockedUnslothClient([
        // 1. Incognito chat (populates inMemoryModels via listLlmModels + chat)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true, 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'supports_tools' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Incognito reply.', 'reasoning_content' => 'Secret thought']]],
        ])),
        // 2. Incognito stream (reuses cached inMemoryModels)
        new Response(200, ['Content-Type' => 'text/event-stream'], buildSseChunkPayload(['content' => 'Stream incognito'], 'stop') . "data: [DONE]\n\n"),
        // 3. Persistent turn 1
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'First answer about Dakhla fish.']]],
        ])),
        // 4. Persistent turn 2 (reply linking)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Follow-up answer.']]],
        ])),
    ]);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    // Incognito JSON + Stream -> 0 rows saved
    $incogRes = $this->postJson('/api/ai/chat', [
        'message' => 'Confidential question',
        'incognito' => true,
    ])->assertOk();
    expect($incogRes->json('incognito'))->toBeTrue()
        ->and($incogRes->json('conversation_id'))->toBeNull()
        ->and($incogRes->json('answer'))->toBe('Incognito reply.');

    $incogStream = $this->post('/api/ai/chat/stream', [
        'message' => 'Confidential stream',
        'incognito' => true,
    ])->assertOk();
    $incogFrames = parseSseFrames($incogStream->streamedContent());
    expect(collect($incogFrames)->where('event', 'answer_delta')->pluck('data.delta')->implode(''))->toContain('Stream incognito');
    expect(collect($incogFrames)->firstWhere('event', 'done')['data']['incognito'])->toBeTrue();

    $this->assertDatabaseCount('ai_conversations', 0);
    $this->assertDatabaseCount('ai_messages', 0);

    // Persistent turn 1 + turn 2 with reply_to_id
    $turn1 = $this->postJson('/api/ai/chat', ['message' => 'Hello Jupiter AI'])->assertOk();
    expect($turn1->json('answer'))->toBe('First answer about Dakhla fish.');
    $convId = $turn1->json('conversation_id');
    $userMsg1Id = $turn1->json('user_message_id');
    $assistantMsg1Id = $turn1->json('assistant_message_id');

    $turn2 = $this->postJson('/api/ai/chat', [
        'conversation_id' => $convId,
        'reply_to_id' => $assistantMsg1Id,
        'message' => 'Expand on that please',
    ])->assertOk();
    expect($turn2->json('answer'))->toBe('Follow-up answer.');
    $userMsg2Id = $turn2->json('user_message_id');
    $assistantMsg2Id = $turn2->json('assistant_message_id');

    // Conversation messages include formatted timestamps & reply_to payload
    $msgsRes = $this->getJson("/api/ai/conversations/{$convId}/messages")->assertOk();
    $msgs = collect($msgsRes->json('messages'));
    expect($msgs)->toHaveCount(4);
    expect($msgs->firstWhere('id', $userMsg2Id)['reply_to']['id'])->toBe($assistantMsg1Id);
    expect($msgs->firstWhere('id', $userMsg1Id)['created_at_formatted'])->not->toBeEmpty();

    // Feedback: like -> dislike -> null
    $this->postJson("/api/ai/messages/{$assistantMsg1Id}/feedback", ['feedback' => 'like'])
        ->assertOk()->assertJsonPath('feedback', 'like');
    $this->postJson("/api/ai/messages/{$assistantMsg1Id}/feedback", ['feedback' => 'dislike'])
        ->assertOk()->assertJsonPath('feedback', 'dislike');
    $this->postJson("/api/ai/messages/{$assistantMsg1Id}/feedback", ['feedback' => null])
        ->assertOk()->assertJsonPath('feedback', null);

    // Single delete
    $this->deleteJson("/api/ai/messages/{$userMsg1Id}")
        ->assertOk()
        ->assertJsonPath('deleted_count', 1)
        ->assertJsonPath('snackbar.show', true);
    $this->assertSoftDeleted('ai_messages', ['id' => $userMsg1Id]);

    // Multi-select bulk delete
    $bulkRes = $this->postJson('/api/ai/messages/bulk-delete', [
        'conversation_id' => $convId,
        'ids' => [$assistantMsg1Id, $userMsg2Id],
    ])->assertOk();
    expect($bulkRes->json('deleted_count'))->toBe(2)
        ->and($bulkRes->json('snackbar.show'))->toBeTrue()
        ->and($bulkRes->json('snackbar.color'))->toBe('#42A5F5')
        ->and($bulkRes->json('snackbar.deleted_count'))->toBe(2);

    $this->assertSoftDeleted('ai_messages', ['id' => $assistantMsg1Id]);
    $this->assertSoftDeleted('ai_messages', ['id' => $userMsg2Id]);
    expect(AiMessage::where('conversation_id', $convId)->count())->toBe(1);

    // Conversation delete
    $this->deleteJson("/api/ai/conversations/{$convId}")
        ->assertOk()->assertJsonPath('deleted', true);
    $this->assertSoftDeleted('ai_conversations', ['id' => $convId]);
    $this->assertSoftDeleted('ai_messages', ['id' => $assistantMsg2Id]);
});

test('role permission gating hides thinking & SQL from unauthorized roles and exposes them to authorized roles', function () {
    $supplier = Supplier::create(['name' => 'Gated Supplier']);
    $cat = ChargeCategory::create(['name' => 'Gated Cat']);
    Charge::create([
        'date' => date('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 500,
        'total_price' => 4000,
    ]);

    $sseBody = implode('', [
        buildSseChunkPayload(['reasoning_content' => 'Private CoT reasoning']),
        buildSseChunkPayload(['content' => 'There is 1 charge today.'], 'stop'),
        "data: [DONE]\n\n",
    ]);

    $lm = makeMockedUnslothClient([
        // User WITHOUT view_thinking / view_sql:
        // 1. ensureModelLoadedIfNeeded -> listLlmModels (/v1/models + /api/inference/status)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true, 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'supports_tools' => false,
        ])),
        // 2. SQL generation
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'SELECT COUNT(*) AS cnt FROM charges WHERE deleted_at IS NULL']]],
        ])),
        // 3. Stream answer with reasoning_content
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseBody),

        // User WITH view_thinking + view_sql (reuses cached inMemoryModels):
        // 4. SQL generation
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'SELECT COUNT(*) AS cnt FROM charges WHERE deleted_at IS NULL']]],
        ])),
        // 5. Stream answer with reasoning_content
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseBody),
    ]);
    $this->app->instance(UnslothClient::class, $lm);

    // Restricted user: only ai_prompt.view + charges.view (NO ai.select_model, NO ai.view_thinking, NO ai.view_sql)
    $restricted = createRoleUser(['ai_prompt.view', 'charges.view']);
    Sanctum::actingAs($restricted);

    // Cannot select non-default model
    $this->postJson('/api/ai/chat', [
        'message' => 'Hi',
        'model' => 'qwen/qwen4-35b-a3b',
    ])->assertStatus(403)->assertJsonPath('required_permission', 'ai.select_model');

    // Stream hides thinking_delta & sql events
    $res1 = $this->post('/api/ai/chat/stream', [
        'message' => 'How many charges today?',
    ])->assertOk();
    $frames1 = parseSseFrames($res1->streamedContent());
    $events1 = array_column($frames1, 'event');

    expect($events1)->not->toContain('thinking_delta')
        ->and($events1)->not->toContain('sql')
        ->and($events1)->toContain('thinking_done');

    $thinkDone1 = collect($frames1)->firstWhere('event', 'thinking_done');
    expect($thinkDone1['data']['has_reasoning'])->toBeFalse();

    $done1 = collect($frames1)->firstWhere('event', 'done');
    expect($done1['data']['message']['reasoning'])->toBeNull()
        ->and($done1['data']['message']['sql_queries'])->toBe([]);

    // History fetch also redacts reasoning & sql_queries
    $conv1Id = $done1['data']['conversation_id'];
    $hist1 = $this->getJson("/api/ai/conversations/{$conv1Id}/messages")->assertOk();
    $assistant1 = collect($hist1->json('messages'))->firstWhere('role', 'assistant');
    expect($assistant1['reasoning'])->toBeNull()
        ->and($assistant1['sql_queries'])->toBe([]);

    // Privileged user WITH ai.view_thinking & ai.view_sql receives thinking_delta, sql, reasoning, and sql_queries
    $privileged = createRoleUser(['ai_prompt.view', 'charges.view', 'ai.view_thinking', 'ai.view_sql']);
    Sanctum::actingAs($privileged);

    $res2 = $this->post('/api/ai/chat/stream', [
        'message' => 'How many charges today?',
    ])->assertOk();
    $frames2 = parseSseFrames($res2->streamedContent());
    $events2 = array_column($frames2, 'event');

    expect($events2)->toContain('thinking_delta')
        ->and($events2)->toContain('sql')
        ->and($events2)->toContain('thinking_done');

    $done2 = collect($frames2)->firstWhere('event', 'done');
    expect($done2['data']['message']['reasoning'])->toBe('Private CoT reasoning')
        ->and($done2['data']['message']['sql_queries'])->not->toBeEmpty();
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. SCHEMA INSPECTOR, READ-ONLY SQL, MOROCCAN TVA GROUNDING, ROUTES & EXCEL/UI
// ─────────────────────────────────────────────────────────────────────────────

test('ErpSchemaInspector enforces table RBAC, blocks write SQL, auto-repairs SQL, and grounds Dakhla 0% vs Casablanca 20% TVA', function () {
    $supplier = Supplier::create(['name' => 'Dakhla Supplier']);
    $cat = ChargeCategory::create(['name' => 'Dakhla Cat']);
    Charge::create([
        'date' => date('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 1200,
        'total_price' => 18000,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 18000,
    ]);

    $inspector = app(ErpSchemaInspector::class);

    // User with charges.view only -> sees charges/suppliers, does NOT see shippings/users
    $chargesUser = createRoleUser(['ai_prompt.view', 'charges.view']);
    $authTables = array_keys($inspector->getAuthorizedSchema($chargesUser));
    expect($authTables)->toContain('charges')
        ->and($authTables)->toContain('detail_charges')
        ->and($authTables)->toContain('suppliers')
        ->and($authTables)->not->toContain('shippings')
        ->and($authTables)->not->toContain('users')
        ->and($authTables)->not->toContain('ai_conversations');

    // Valid read-only query executes cleanly
    $okSql = $inspector->executeSafeReadQuery($chargesUser, 'SELECT COUNT(*) AS cnt, SUM(total_price) AS total_mad FROM charges WHERE deleted_at IS NULL');
    expect($okSql['ok'])->toBeTrue()
        ->and((int) $okSql['rows'][0]['cnt'])->toBe(1)
        ->and((float) $okSql['rows'][0]['total_mad'])->toBe(18000.0);

    // Write / DDL / multi-statement / unauthorized table queries are strictly blocked
    expect($inspector->executeSafeReadQuery($chargesUser, 'DELETE FROM charges')['ok'])->toBeFalse();
    expect($inspector->executeSafeReadQuery($chargesUser, 'SELECT 1; DROP TABLE charges')['ok'])->toBeFalse();
    expect($inspector->executeSafeReadQuery($chargesUser, 'PRAGMA table_info(charges)')['ok'])->toBeFalse();

    $deniedSql = $inspector->executeSafeReadQuery($chargesUser, 'SELECT * FROM shippings');
    expect($deniedSql['ok'])->toBeFalse()
        ->and($deniedSql['permission_denied'])->toBeTrue()
        ->and($deniedSql['denied_tables'])->toContain('shippings');

    $blockedSys = $inspector->executeSafeReadQuery($chargesUser, 'SELECT * FROM ai_conversations');
    expect($blockedSys['ok'])->toBeFalse()
        ->and($blockedSys['permission_denied'])->toBeTrue();

    // Moroccan Dakhla 0% TVA vs Casablanca 20% TVA prompt grounding
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('company_tva_regime', 'auto');
    $promptBuilder = app(DakhlaFiscalPromptBuilder::class);
    $dakhlaHeader = $promptBuilder->buildSystemContextHeader($chargesUser);
    expect($dakhlaHeader)->toContain('Dakhla')
        ->and($dakhlaHeader)->toContain('0% TVA')
        ->and($dakhlaHeader)->toContain('20% Standard TVA')
        ->and($dakhlaHeader)->toContain(date('Y-m-d'));

    CompanySetting::setValue('company_city', 'Casablanca');
    $casaHeader = $promptBuilder->buildSystemContextHeader($chargesUser);
    expect($casaHeader)->toContain('Casablanca')
        ->and($casaHeader)->toContain('TVA 20%');

    // SQL self-correction retry via /api/ai/chat
    $lm = makeMockedUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true, 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'supports_tools' => false,
        ])),
        // Attempt 1 -> bad column error
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'SELECT nonexistent_col FROM charges']]],
        ])),
        // Attempt 2 -> repaired SQL succeeds
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'SELECT total_price, total_weight FROM charges WHERE deleted_at IS NULL']]],
        ])),
        // Final synthesis answer
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Total charges are 18,000 MAD (1,200 kg) with 0% Dakhla TVA.']]],
        ])),
    ]);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'How much total charges do we have today?',
    ])->assertOk();

    expect($chatRes->json('sql_queries'))->toHaveCount(1)
        ->and($chatRes->json('sql_queries.0.sql'))->toContain('total_price')
        ->and($chatRes->json('sql_queries.0.row_count'))->toBe(1);
});

test('AppRouteCatalogService validates permitted route buttons and AiUiBlueprintService normalizes Excel & ApexCharts safely', function () {
    $routeCatalog = app(AppRouteCatalogService::class);
    $allRoutes = $routeCatalog->getAllRoutes(true);
    $paths = array_column($allRoutes, 'path');

    expect($paths)->toContain('/charges/list_charge')
        ->and($paths)->toContain('/production/list')
        ->and($paths)->toContain('/shippings/list_shipping')
        ->and($paths)->not->toContain('/login');

    // User with charges.view ONLY can open /charges/list_charge, NOT /shippings/list_shipping
    $chargesOnlyUser = createRoleUser(['ai_prompt.view', 'charges.view']);
    expect($routeCatalog->isRoutePermittedForUser($chargesOnlyUser, '/charges/list_charge'))->toBeTrue()
        ->and($routeCatalog->isRoutePermittedForUser($chargesOnlyUser, '/shippings/list_shipping'))->toBeFalse();

    Sanctum::actingAs($chargesOnlyUser);
    $routesRes = $this->getJson('/api/ai/routes')->assertOk();
    $userPaths = array_column($routesRes->json('routes'), 'path');
    expect($userPaths)->toContain('/charges/list_charge')
        ->and($userPaths)->not->toContain('/shippings/list_shipping');

    // AiUiBlueprintService validation: strips JS string callbacks, flattens donut series, filters unauthorized routes
    $blueprint = app(AiUiBlueprintService::class);
    $validated = $blueprint->parseAndValidate([
        [
            'type' => 'kpi_cards',
            'title' => 'Dakhla Summary',
            'cards' => [
                ['label' => 'Revenue', 'value' => 125000, 'unit' => 'currency', 'icon' => 'mdi-money', 'route_path' => '/charges/list_charge'],
            ],
        ],
        [
            'type' => 'apex_chart',
            'title' => 'Share by Species',
            'chart_type' => 'donut',
            'categories' => ['Sardine', 'Mackerel'],
            'series' => [['name' => 'Weight', 'data' => [7000, 3000]]],
            'unit' => 'kg',
            'options' => [
                'tooltip' => ['y' => ['formatter' => 'function(v){ return v; }']],
            ],
        ],
        [
            'type' => 'route_buttons',
            'title' => 'Modules',
            'buttons' => [
                ['label' => 'Charges List', 'route_path' => '/charges/list_charge'],
                ['label' => 'Shippings List', 'route_path' => '/shippings/list_shipping'],
                ['label' => 'Fake Evil Route', 'route_path' => 'javascript:alert(1)'],
            ],
        ],
        [
            'type' => 'data_table',
            'title' => 'Top Suppliers',
            'rows' => [
                ['supplier' => 'Atlantic', 'total_price' => 45000],
                ['supplier' => 'Sahara', 'total_price' => 30000],
            ],
        ],
    ], $chargesOnlyUser);

    expect($validated)->toHaveCount(4);
    expect($validated[0]['cards'][0]['icon'])->toBe('mdi-cash-multiple');
    expect($validated[1]['chart_type'])->toBe('donut')
        ->and($validated[1]['series'])->toBe([7000.0, 3000.0])
        ->and(json_encode($validated[1]['options']))->not->toContain('function(');
    expect($validated[2]['buttons'])->toHaveCount(1)
        ->and($validated[2]['buttons'][0]['route_path'])->toBe('/charges/list_charge');
    expect($validated[3]['type'])->toBe('data_table')
        ->and($validated[3]['rows'])->toHaveCount(2);

    // End-to-end Excel workbook analysis synthesis via /api/ai/chat
    $lm = makeMockedUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true, 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'supports_tools' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Analyzed the Excel reception sheet with 2 suppliers totaling 9,500 kg.']]],
        ])),
    ]);
    $this->app->instance(UnslothClient::class, $lm);

    $excelRes = $this->postJson('/api/ai/chat', [
        'message' => 'Analyze this Excel sheet with KPI cards, a pie chart, and a table',
        'excel_data' => [
            'file_name' => 'dakhla_receptions.xlsx',
            'sheet_count' => 1,
            'total_rows' => 2,
            'sheets' => [[
                'name' => 'Receptions',
                'headers' => ['supplier', 'total_weight', 'total_price'],
                'row_count' => 2,
                'column_count' => 3,
                'rows' => [
                    ['supplier' => 'Atlantic Fish', 'total_weight' => 6000, 'total_price' => 48000],
                    ['supplier' => 'Dakhla Pecherie', 'total_weight' => 3500, 'total_price' => 28000],
                ],
            ]],
        ],
    ])->assertOk();

    $uiTypes = array_column($excelRes->json('ui_components'), 'type');
    expect($uiTypes)->toContain('kpi_cards')
        ->and($uiTypes)->toContain('apex_chart')
        ->and($uiTypes)->toContain('data_table');

    $chartComp = collect($excelRes->json('ui_components'))->firstWhere('type', 'apex_chart');
    expect($chartComp['chart_type'])->toBe('pie')
        ->and(is_numeric($chartComp['series'][0]))->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. QA REGRESSION TESTS (#540): CONTEXT BUDGET, GUARDRAIL UNLOAD, UNITS & FENCES
// ─────────────────────────────────────────────────────────────────────────────

test('UnslothClient getModelContextLength and VRAM guardrail unload-and-retry work cleanly', function () {
    $history = [];
    $unsloth = makeMockedUnslothClient([
        // 1. listLlmModels(true) -> GET /v1/models
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'loaded' => true,
                    'loaded_instances' => [['id' => 'qwen35b', 'config' => ['context_length' => 16384]]],
                    'max_context_length' => 65536,
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'max_context_length' => 8192,
                ],
            ],
        ])),
        // 2. listLlmModels(true) -> GET /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'qwen35b',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 16384,
        ])),
        // 3. Initial POST /api/inference/load rejects with VRAM guardrail error
        new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'Insufficient VRAM / system memory guardrail exceeded'],
        ])),
        // 4. Automatic POST /api/inference/unload for loaded qwen35b
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'unloaded',
            'model' => 'qwen35b',
        ])),
        // 5. Retry POST /api/inference/load succeeds
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'loaded',
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'instance_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'context_length' => 8192,
            'load_time_seconds' => 0.8,
        ])),
    ], $history);

    $res = $unsloth->loadModel('lmstudio-community/Qwen3.8-27B-GGUF', 8192);

    expect($res['loaded'])->toBeTrue()
        ->and($res['already_loaded'])->toBeFalse()
        ->and($res['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($res['context_length'])->toBe(8192);

    // Verify unload was requested for qwen35b before retry load
    expect((string) $history[3]['request']->getUri())->toContain('/api/inference/unload');
    $unloadBody = json_decode((string) $history[3]['request']->getBody(), true);
    expect($unloadBody['model_path'])->toBe('qwen35b')
        ->and($unloadBody['force_cancel_active'])->toBeTrue();
    expect((string) $history[4]['request']->getUri())->toContain('/api/inference/load');

    // getModelContextLength inspects catalog cleanly without hidden requests
    $unslothCtx = makeMockedUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true, 'loaded_instances' => [['id' => 'qwen35b', 'config' => ['context_length' => 16384]]]],
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => false, 'max_context_length' => 8192],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 16384,
        ])),
    ]);
    $unslothCtx->listLlmModels(true);
    expect($unslothCtx->getModelContextLength('lmstudio-community/Qwen4-35B-A3B-GGUF'))->toBe(16384)
        ->and($unslothCtx->getModelContextLength('qwen3.8-27b'))->toBe(8192)
        ->and($unslothCtx->getModelContextLength('missing/model'))->toBeNull();
});

test('ErpSchemaInspector stays within strict context char budget and AiAssistantController retries compact SQL on exceed_context_size_error', function () {
    $supplier = Supplier::create(['name' => 'Budget Supplier']);
    $cat = ChargeCategory::create(['name' => 'Budget Cat']);
    Charge::create([
        'date' => date('Y-m-d'),
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 1200,
        'total_price' => 24000,
    ]);

    $admin = aiV3ChatAdminUser($this);
    $inspector = app(ErpSchemaInspector::class);

    $budget11k = $inspector->buildSchemaPrompt($admin, ['charges'], 11000, ['charges', 'supplier']);
    $budget7k = $inspector->buildSchemaPrompt($admin, ['charges'], 7000, ['charges', 'supplier']);

    expect(strlen($budget11k))->toBeLessThanOrEqual(11000)
        ->and($budget11k)->toContain('charges')
        ->and(strlen($budget7k))->toBeLessThanOrEqual(7000)
        ->and($budget7k)->toContain('charges');

    // Controller SQL overflow retry on 8192-ctx model
    $history = [];
    $lm = makeMockedUnslothClient([
        // 1. listLlmModels() -> 8192 ctx loaded model (/v1/models + /api/inference/status)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                'loaded' => true,
                'loaded_instances' => [['id' => 'qwen35b', 'config' => ['context_length' => 8192]]],
                'max_context_length' => 8192,
            ]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 8192,
            'supports_tools' => false,
        ])),
        // 2. First SQL call throws exceed_context_size_error (400)
        new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'exceed_context_size_error: request exceeds n_ctx 8192'],
        ])),
        // 3. Automatic compact SQL retry (maxChars=3500) succeeds
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'SELECT SUM(total_weight) AS total_kg, SUM(total_price) AS total_mad FROM charges WHERE deleted_at IS NULL']]],
        ])),
        // 4. Final synthesis answer
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [['message' => ['content' => 'Today total charges are 1,200 kg for 24,000 MAD.']]],
        ])),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);
    Sanctum::actingAs($admin);

    $res = $this->postJson('/api/ai/chat', [
        'message' => 'How much total charges weight and price today?',
    ])->assertOk();

    expect($res->json('sql_queries'))->toHaveCount(1)
        ->and($res->json('answer'))->toContain('24,000 MAD');

    // Verify retry SQL prompt was strictly smaller than initial SQL prompt
    $firstSqlSys = json_decode((string) $history[2]['request']->getBody(), true)['messages'][0]['content'];
    $retrySqlSys = json_decode((string) $history[3]['request']->getBody(), true)['messages'][0]['content'];
    expect(strlen($retrySqlSys))->toBeLessThan(strlen($firstSqlSys));
});

test('AiUiBlueprintService maps positional array rows, resolves Weight_kg to kg (not ht), and strips malformed/single-line fences', function () {
    $blueprint = app(AiUiBlueprintService::class);
    $admin = aiV3ChatAdminUser($this);

    // 1. Positional array rows + underscore unit boundary checks
    $validated = $blueprint->parseAndValidate([
        [
            'type' => 'data_table',
            'title' => 'Receptions',
            'columns' => ['Supplier', 'Weight_kg', 'Total_MAD'],
            'rows' => [
                ['Atlantic Fish', 1200, 24000],
                ['Dakhla Port', 800, 16000],
            ],
        ],
        [
            'type' => 'data_table',
            'title' => 'Headerless Table',
            'rows' => [
                ['Sardine', 500],
            ],
        ],
    ], $admin);

    expect($validated)->toHaveCount(2);
    expect($validated[0]['columns'][1]['format'])->toBe('kg')
        ->and($validated[0]['columns'][2]['format'])->toBe('currency')
        ->and($validated[0]['rows'][0])->toBe([
            'Supplier' => 'Atlantic Fish',
            'Weight_kg' => 1200,
            'Total_MAD' => 24000,
        ]);

    expect($validated[1]['columns'][0]['key'])->toBe('col_0')
        ->and($validated[1]['rows'][0])->toBe(['col_0' => 'Sardine', 'col_1' => 500]);

    // 2. Single-line ui-json + trailing unclosed action-json stripping
    $rawText = "Summary ready.\n```ui-json [{\"type\":\"kpi_cards\",\"cards\":[{\"label\":\"Weight_kg\",\"value\":1200}]}]```\n```action-json {\"operation\":\"delete\",";
    $extracted = $blueprint->extractAllFences($rawText, $admin);
    $cleaned = $blueprint->stripResidualFences($extracted['clean_text']);

    expect($extracted['ui_components'])->toHaveCount(1)
        ->and($extracted['ui_components'][0]['cards'][0]['unit'])->toBe('kg')
        ->and($cleaned)->toBe('Summary ready.')
        ->and($cleaned)->not->toContain('ui-json')
        ->and($cleaned)->not->toContain('action-json');
});

test('POST /api/ai/chat/stream strips single-line and unclosed special fences cleanly during live SSE streaming', function () {
    $sseStreamBody = implode('', [
        buildSseChunkPayload(['content' => "Total receptions are 1,200 kg.\n"]),
        buildSseChunkPayload(['content' => '```ui-json [{"type":"kpi_cards","cards":[{"label":"Weight_kg","value":1200}]}]```']),
        buildSseChunkPayload(['content' => "\n```action-json {\"operation\":\"insert\","], 'stop'),
        "data: [DONE]\n\n",
    ]);

    $lm = makeMockedUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF', 'loaded' => true, 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'supports_tools' => false,
        ])),
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseStreamBody),
    ]);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $response = $this->post('/api/ai/chat/stream', [
        'message' => 'Hello, tell me about our Dakhla summary',
        'thinking_mode' => 'off',
    ])->assertOk();

    $frames = parseSseFrames($response->streamedContent());
    $answerText = collect($frames)->where('event', 'answer_delta')->pluck('data.delta')->implode('');
    $uiFrame = collect($frames)->firstWhere('event', 'ui');
    $doneFrame = collect($frames)->firstWhere('event', 'done');

    expect($uiFrame)->not->toBeNull()
        ->and($uiFrame['data']['ui_components'][0]['cards'][0]['unit'])->toBe('kg');
    expect($answerText)->toContain('1,200 kg')
        ->and($answerText)->not->toContain('ui-json')
        ->and($answerText)->not->toContain('action-json');
    expect($doneFrame['data']['message']['content'])->toBe('Total receptions are 1,200 kg.');
});

test('AiUiBlueprintService extracts and strips bare unfenced ui-json, action-json, and trigger-json blocks cleanly', function () {
    $blueprint = app(AiUiBlueprintService::class);
    $admin = aiV3ChatAdminUser($this);

    $bareText = implode("\n", [
        'Prepared the requested summary and watcher.',
        '',
        'ui-json',
        '[{"type":"kpi_cards","cards":[{"label":"Weight_kg","value":4200}]}]',
        '',
        'action-json',
        '{"operation":"insert","table":"charges","records":[{"total_weight":4200,"total_price":33600}],"summary":"Insert 1 charge"}',
        '',
        'trigger-json',
        '{"title":"Daily 100t","target_table":"charges","metric_type":"sum","metric_column":"total_weight","scope":"daily","operator":">=","threshold":100000}',
    ]);

    $extracted = $blueprint->extractAllFences($bareText, $admin);
    $cleaned = $blueprint->stripResidualFences($extracted['clean_text']);

    expect($extracted['ui_components'])->toHaveCount(1)
        ->and($extracted['ui_components'][0]['cards'][0]['unit'])->toBe('kg')
        ->and($extracted['action_payload'])->not->toBeNull()
        ->and($extracted['action_payload']['operation'])->toBe('insert')
        ->and($extracted['action_payload']['table'])->toBe('charges')
        ->and($extracted['trigger_payload'])->not->toBeNull()
        ->and($extracted['trigger_payload']['target_table'])->toBe('charges')
        ->and((int) $extracted['trigger_payload']['threshold'])->toBe(100000);

    expect($cleaned)->toBe('Prepared the requested summary and watcher.')
        ->and($cleaned)->not->toContain('ui-json')
        ->and($cleaned)->not->toContain('action-json')
        ->and($cleaned)->not->toContain('trigger-json');

    // Also verify truncated bare unfenced JSON block is stripped cleanly by stripResidualFences()
    $truncatedBare = "Here is the preview.\naction-json\n{\"operation\":\"delete\",\"table\":\"charges\"";
    expect($blueprint->stripResidualFences($truncatedBare))->toBe('Here is the preview.');
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. UNSLOTH STUDIO DISCOVERY, ALIASES, ASYNC LOAD, UNLOAD RBAC & BEARER AUTH
// ─────────────────────────────────────────────────────────────────────────────

test('Unsloth Studio /v1/models + /api/inference/status discovery enriches metadata and resolves legacy aliases', function () {
    $history = [];
    $lm = makeMockedUnslothClient([
        // 1. GET /v1/models
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'object' => 'model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 1048576,
                    'max_context_length' => 1048576,
                    'display_name' => 'Qwen4-35B-A3B-GGUF',
                    'status' => ['value' => 'unloaded'],
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'object' => 'model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 262144,
                    'display_name' => 'Qwen3.8-27B-GGUF',
                    'status' => ['value' => 'unloaded'],
                ],
                [
                    'id' => 'nomic-ai/nomic-embed-text-v1.5',
                    'object' => 'model',
                    'owned_by' => 'unsloth-studio',
                    'type' => 'embedding',
                ],
            ],
        ])),
        // 2. GET /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'loading' => [],
            'serving' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 131072,
            'max_context_length' => 1048576,
            'supports_reasoning' => true,
            'supports_tools' => true,
            'is_vision' => true,
            'gguf_variant' => 'Q4_K_M',
        ])),
    ], $history);

    expect($lm)->toBeInstanceOf(UnslothClient::class);

    $models = $lm->listLlmModels(true);
    expect($models)->toHaveCount(2);
    expect(array_column($models, 'id'))->toBe([
        'lmstudio-community/Qwen4-35B-A3B-GGUF',
        'lmstudio-community/Qwen3.8-27B-GGUF',
    ]);

    expect($models[0]['is_loaded'])->toBeTrue()
        ->and($models[0]['quantization'])->toBe('Q4_K_M')
        ->and($models[0]['max_context_length'])->toBe(1048576)
        ->and($models[0]['loaded_context_length'])->toBe(131072)
        ->and($models[0]['params_string'])->toBe('35B-A3B')
        ->and($models[0]['tag'])->toBe('AI • Loaded')
        ->and($models[0]['supports_reasoning'])->toBeTrue()
        ->and($models[0]['supports_tools'])->toBeTrue()
        ->and($models[0]['supports_vision'])->toBeTrue();

    expect($models[1]['is_loaded'])->toBeFalse()
        ->and($models[1]['quantization'])->toBe('Q4_K_M')
        ->and($models[1]['max_context_length'])->toBe(262144)
        ->and($models[1]['params_string'])->toBe('27B')
        ->and($models[1]['tag'])->toBe('AI');

    expect((string) $history[0]['request']->getUri())->toContain('/v1/models')
        ->and((string) $history[1]['request']->getUri())->toContain('/api/inference/status')
        ->and($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-unsloth-test-key-4a84d230')
        ->and($history[1]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-unsloth-test-key-4a84d230');

    // Legacy slug & repo alias mapping across both UnslothClient & User::resolveAiModelAlias
    expect($lm->resolveModelIdAlias('qwen/qwen4-35b-a3b'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($lm->resolveModelIdAlias('qwen4-35b-a3b'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($lm->resolveModelIdAlias('qwen/qwen3.8-27b'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($lm->resolveModelIdAlias('qwen3.8-27b'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF');

    expect(User::resolveAiModelAlias('qwen/qwen4-35b-a3b'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and(User::resolveAiModelAlias('qwen4-35b-a3b'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and(User::resolveAiModelAlias('qwen/qwen3.8-27b'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF');
});

test('Unsloth Studio POST /api/inference/load handles model_path, gguf_variant, async load_in_flight polling, and VRAM unload-and-retry', function () {
    // 1. Async load_in_flight polling via /api/inference/status
    $pollHistory = [];
    $pollLm = makeMockedUnslothClient([
        // listLlmModels -> GET /v1/models
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 1048576,
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 262144,
                ],
            ],
        ])),
        // listLlmModels -> GET /api/inference/status (idle)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => [],
            'loading' => [],
        ])),
        // POST /api/inference/load -> async 202 load_in_flight
        new Response(202, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'loading',
            'load_in_flight' => true,
        ])),
        // Poll 1: GET /api/inference/status (still loading)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => true,
            'loading' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'loaded' => [],
        ])),
        // Poll 2: GET /api/inference/status (ready)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loading' => [],
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'serving' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'context_length' => 131072,
        ])),
    ], $pollHistory);

    $pollResult = $pollLm->loadModel('qwen/qwen3.8-27b', 131072);

    expect($pollResult['loaded'])->toBeTrue()
        ->and($pollResult['already_loaded'])->toBeFalse()
        ->and($pollResult['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($pollResult['context_length'])->toBe(131072);

    expect((string) $pollHistory[2]['request']->getUri())->toContain('/api/inference/load')
        ->and($pollHistory[2]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-unsloth-test-key-4a84d230');
    $loadBody = json_decode((string) $pollHistory[2]['request']->getBody(), true);
    expect($loadBody['model_path'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($loadBody['gguf_variant'])->toBe('Q4_K_M')
        ->and($loadBody['context_length'])->toBe(131072)
        ->and($loadBody['max_seq_length'])->toBe(131072);
    expect((string) $pollHistory[3]['request']->getUri())->toContain('/api/inference/status')
        ->and((string) $pollHistory[4]['request']->getUri())->toContain('/api/inference/status');

    // 2. VRAM deferred error triggers POST /api/inference/unload on loaded model + retry load
    $vramHistory = [];
    $vramLm = makeMockedUnslothClient([
        // GET /v1/models
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 1048576,
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 262144,
                ],
            ],
        ])),
        // GET /api/inference/status (Qwen4 currently occupies VRAM)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 65536,
        ])),
        // Initial POST /api/inference/load fails with FastAPI _deferred_error VRAM issue
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            '_deferred_error' => [
                'status_code' => 400,
                'detail' => 'Insufficient VRAM memory guardrail exceeded',
            ],
        ])),
        // Automatic POST /api/inference/unload for Qwen4
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'unloaded',
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
        ])),
        // Retry POST /api/inference/load succeeds
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'loaded',
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'context_length' => 65536,
            'load_time_seconds' => 1.25,
        ])),
    ], $vramHistory);

    $vramResult = $vramLm->loadModel('lmstudio-community/Qwen3.8-27B-GGUF', 65536);

    expect($vramResult['loaded'])->toBeTrue()
        ->and($vramResult['already_loaded'])->toBeFalse()
        ->and($vramResult['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($vramResult['context_length'])->toBe(65536);

    expect((string) $vramHistory[3]['request']->getUri())->toContain('/api/inference/unload');
    $unloadPayload = json_decode((string) $vramHistory[3]['request']->getBody(), true);
    expect($unloadPayload['model_path'])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($unloadPayload['force_cancel_active'])->toBeTrue();
    expect((string) $vramHistory[4]['request']->getUri())->toContain('/api/inference/load');
});

test('POST /api/ai/models/unload calls Unsloth /api/inference/unload and enforces RBAC permissions', function () {
    $history = [];
    $lm = makeMockedUnslothClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'unloaded',
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
        ])),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);

    // 1. Admin unloads via legacy alias -> resolves to Qwen4-35B-A3B-GGUF & calls Unsloth /api/inference/unload
    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $res = $this->postJson('/api/ai/models/unload', [
        'model' => 'qwen/qwen4-35b-a3b',
    ])->assertOk();

    expect($res->json('ok'))->toBeTrue()
        ->and($res->json('unloaded'))->toBeTrue()
        ->and($res->json('instance_id'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF');

    expect($history)->toHaveCount(1)
        ->and((string) $history[0]['request']->getUri())->toContain('/api/inference/unload')
        ->and($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-unsloth-test-key-4a84d230');
    $unloadBody = json_decode((string) $history[0]['request']->getBody(), true);
    expect($unloadBody)->toBe([
        'model_path' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
        'force_cancel_active' => true,
    ]);

    // 2. Embedding model is strictly rejected (422)
    $this->postJson('/api/ai/models/unload', [
        'model' => 'text-embedding-nomic-embed-text-v1.5',
    ])->assertStatus(422);

    // 3. User without ai.select_model gets 403
    $noSelectUser = createRoleUser(['ai_prompt.view']);
    Sanctum::actingAs($noSelectUser);
    $this->postJson('/api/ai/models/unload', [
        'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
    ])->assertStatus(403)
        ->assertJsonPath('required_permission', 'ai.select_model');

    // 4. User with ai.select_model restricted to Qwen4 cannot unload Qwen3.8
    $restrictedModelUser = createRoleUser(
        ['ai_prompt.view', 'ai.select_model'],
        ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
        'lmstudio-community/Qwen4-35B-A3B-GGUF',
        true
    );
    Sanctum::actingAs($restrictedModelUser);
    $this->postJson('/api/ai/models/unload', [
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
    ])->assertStatus(403)
        ->assertJsonPath('required_permission', 'ai.select_model');

    // 5. User without ai_prompt.view gets 403
    $noAiUser = createRoleUser(['charges.view']);
    Sanctum::actingAs($noAiUser);
    $this->postJson('/api/ai/models/unload', [
        'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
    ])->assertStatus(403);
});

test('Unsloth Studio OpenAI chat and SSE streaming pass Authorization Bearer sk-unsloth-* headers', function () {
    $sseStreamBody = implode('', [
        buildSseChunkPayload(['reasoning_content' => 'Checking Unsloth status '], null, 'lmstudio-community/Qwen4-35B-A3B-GGUF'),
        buildSseChunkPayload(['content' => 'Unsloth Studio streaming works cleanly.'], 'stop', 'lmstudio-community/Qwen4-35B-A3B-GGUF', ['total_tokens' => 64]),
        "data: [DONE]\n\n",
    ]);

    $history = [];
    $lm = makeMockedUnslothClient([
        // 1. ensureModelLoadedIfNeeded -> GET /v1/models
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [[
                'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                'owned_by' => 'unsloth-studio',
                'loaded' => true,
                'quant' => 'Q4_K_M',
                'native_context_length' => 1048576,
            ]],
        ])),
        // 2. ensureModelLoadedIfNeeded -> GET /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'loaded' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
            'context_length' => 131072,
        ])),
        // 3. Sync POST /v1/chat/completions
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'choices' => [[
                'message' => [
                    'content' => 'Unsloth sync response ready.',
                    'reasoning_content' => 'Sync reasoning trace.',
                ],
            ]],
        ])),
        // 4. Stream POST /v1/chat/completions
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseStreamBody),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    // Sync chat using legacy alias -> resolves to Unsloth canonical model
    $syncRes = $this->postJson('/api/ai/chat', [
        'message' => 'Hello Jupiter AI',
        'model' => 'qwen/qwen4-35b-a3b',
        'thinking_mode' => 'medium',
        'incognito' => true,
    ])->assertOk();

    expect($syncRes->json('answer'))->toBe('Unsloth sync response ready.')
        ->and($syncRes->json('model'))->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF');

    // SSE stream
    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'Stream from Jupiter AI',
        'model' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
        'thinking_mode' => 'high',
        'incognito' => true,
    ])->assertOk();

    $frames = parseSseFrames($streamRes->streamedContent());
    $events = array_column($frames, 'event');
    expect($events)->toContain('meta')
        ->and($events)->toContain('thinking_delta')
        ->and($events)->toContain('thinking_done')
        ->and($events)->toContain('answer_delta')
        ->and($events)->toContain('done');
    expect(collect($frames)->where('event', 'answer_delta')->pluck('data.delta')->implode(''))
        ->toBe('Unsloth Studio streaming works cleanly.');

    // Verify all 4 requests carried Authorization: Bearer sk-unsloth-*
    expect($history)->toHaveCount(4);
    foreach ($history as $entry) {
        expect($entry['request']->getHeaderLine('Authorization'))
            ->toBe('Bearer sk-unsloth-test-key-4a84d230');
    }

    $syncPayload = json_decode((string) $history[2]['request']->getBody(), true);
    $streamPayload = json_decode((string) $history[3]['request']->getBody(), true);
    expect($syncPayload['model'])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($syncPayload['stream'])->toBeFalse()
        ->and($streamPayload['model'])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($streamPayload['stream'])->toBeTrue();
});

test('Unsloth Studio loadModel resolves complete local ref from /api/models/local and omits gguf_variant', function () {
    config()->set('services.unsloth.probe_local_models', true);

    try {
        $history = [];
        $lm = makeMockedUnslothClient([
            // 1. GET /v1/models
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'object' => 'list',
                'data' => [
                    [
                        'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                        'owned_by' => 'unsloth-studio',
                        'quant' => 'Q4_K_M',
                        'native_context_length' => 1048576,
                        'display_name' => 'Qwen4-35B-A3B-GGUF',
                    ],
                    [
                        'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                        'owned_by' => 'unsloth-studio',
                        'quant' => 'Q4_K_M',
                        'native_context_length' => 262144,
                        'display_name' => 'Qwen3.8-27B-GGUF',
                    ],
                ],
            ])),
            // 2. GET /api/inference/status (idle)
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'load_in_flight' => false,
                'loaded' => [],
                'loading' => [],
            ])),
            // 3. GET /api/models/local (skip partial: true, select partial: false ref:...)
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'models' => [
                    [
                        'id' => 'ref:partial-ignored-111',
                        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                        'display_name' => 'Qwen3.8-27B-GGUF',
                        'partial' => true,
                    ],
                    [
                        'id' => 'ref:39703b0a1994dff9ecb070b01d3d4e09',
                        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                        'display_name' => 'Qwen3.8-27B-GGUF',
                        'partial' => false,
                    ],
                    [
                        'id' => 'ref:517edc23e966b22797e7d20d9d995f7b',
                        'model_id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                        'display_name' => 'Qwen4-35B-A3B-GGUF',
                        'partial' => false,
                    ],
                ],
            ])),
            // 4. POST /api/inference/load
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'status' => 'loaded',
                'model' => 'ref:39703b0a1994dff9ecb070b01d3d4e09',
                'context_length' => 131072,
            ])),
        ], $history);

        $result = $lm->loadModel('lmstudio-community/Qwen3.8-27B-GGUF', 131072);

        expect($result['loaded'])->toBeTrue()
            ->and($result['already_loaded'])->toBeFalse()
            ->and($result['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
            ->and($result['context_length'])->toBe(131072);

        expect($history)->toHaveCount(4)
            ->and((string) $history[2]['request']->getUri())->toContain('/api/models/local')
            ->and((string) $history[3]['request']->getUri())->toContain('/api/inference/load');

        $loadBody = json_decode((string) $history[3]['request']->getBody(), true);
        expect($loadBody['model_path'])->toBe('ref:39703b0a1994dff9ecb070b01d3d4e09')
            ->and(array_key_exists('gguf_variant', $loadBody))->toBeFalse()
            ->and($loadBody['context_length'])->toBe(131072)
            ->and($loadBody['max_seq_length'])->toBe(131072);
    } finally {
        config()->set('services.unsloth.probe_local_models', false);
    }
});

test('Unsloth Studio loadModel pre-flight status guard fails fast when another model is load_in_flight without posting /api/inference/load', function () {
    config()->set('services.unsloth.preflight_status_check', true);

    try {
        $history = [];
        $lm = makeMockedUnslothClient([
            // 1. listLlmModels -> GET /v1/models
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'object' => 'list',
                'data' => [
                    [
                        'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                        'owned_by' => 'unsloth-studio',
                        'quant' => 'Q4_K_M',
                    ],
                    [
                        'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                        'owned_by' => 'unsloth-studio',
                        'quant' => 'Q4_K_M',
                    ],
                ],
            ])),
            // 2. listLlmModels -> GET /api/inference/status
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'load_in_flight' => false,
                'loaded' => [],
                'loading' => [],
            ])),
            // 3. preflightUnslothLoadStatus -> GET /api/inference/status (another model is busy loading)
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'load_in_flight' => true,
                'loading' => ['lmstudio-community/Qwen4-35B-A3B-GGUF'],
                'loaded' => [],
                'active_model' => null,
            ])),
        ], $history);

        expect(fn () => $lm->loadModel('lmstudio-community/Qwen3.8-27B-GGUF'))
            ->toThrow(\RuntimeException::class, "AI Engine is currently busy loading 'Qwen4-35B-A3B-GGUF'");

        expect($history)->toHaveCount(3);
        foreach ($history as $entry) {
            expect((string) $entry['request']->getUri())->not->toContain('/api/inference/load');
        }
    } finally {
        config()->set('services.unsloth.preflight_status_check', false);
    }
});

test('Unsloth Studio GET /api/ai/models deduplicates bare-slug loaded runtime aliases into canonical entries', function () {
    $history = [];
    $lm = makeMockedUnslothClient([
        // 1. GET /v1/models (emits BOTH bare loaded alias and canonical publisher/slug entries)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'Qwen3.8-27B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => true,
                    'status' => ['value' => 'loaded'],
                    'quant' => 'Q4_K_M',
                    'context_length' => 124672,
                    'native_context_length' => 262144,
                    'display_name' => 'Qwen3.8-27B-GGUF',
                ],
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 262144,
                    'display_name' => 'Qwen3.8-27B-GGUF',
                ],
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'quant' => 'Q4_K_M',
                    'native_context_length' => 1048576,
                    'display_name' => 'Qwen4-35B-A3B-GGUF',
                ],
            ],
        ])),
        // 2. GET /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => ['ref:105059df75fd904b6f8d17b1980f1d93'],
            'serving' => ['Qwen3.8-27B-GGUF'],
            'active_model' => 'Qwen3.8-27B-GGUF',
            'model_identifier' => 'Qwen3.8-27B-GGUF',
            'context_length' => 124672,
        ])),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $res = $this->getJson('/api/ai/models?refresh=1')->assertOk();
    $models = collect($res->json('models'));

    expect($models)->toHaveCount(2);
    expect($models->pluck('id')->all())->not->toContain('Qwen3.8-27B-GGUF');

    $qwen38 = $models->firstWhere('id', 'lmstudio-community/Qwen3.8-27B-GGUF');
    $qwen4 = $models->firstWhere('id', 'lmstudio-community/Qwen4-35B-A3B-GGUF');

    expect($qwen38)->not->toBeNull()
        ->and($qwen38['is_loaded'])->toBeTrue()
        ->and($qwen38['state'])->toBe('loaded')
        ->and($qwen38['tag'])->toBe('AI • Loaded')
        ->and($qwen38['loaded_context_length'])->toBe(124672)
        ->and(collect($qwen38['loaded_instances'])->pluck('id')->all())->toContain('Qwen3.8-27B-GGUF');

    expect($qwen4)->not->toBeNull()
        ->and($qwen4['is_loaded'])->toBeFalse()
        ->and($qwen4['tag'])->toBe('AI');
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. PHASE 1 UPGRADES: QWEN3.8 DEFAULT, DYNAMIC CAPABILITIES, TOOL CALLING & MULTIMODAL
// ─────────────────────────────────────────────────────────────────────────────

test('Default AI model is Qwen3.8-27B-GGUF and offline fallback reports capabilities_detected=false', function () {
    expect(User::DEFAULT_AI_MODEL)->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(User::ALL_AI_MODELS[0])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(User::ALL_AI_MODELS[1])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and(User::ALL_AI_MODELS_DETAILS[0]['id'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(User::ALL_AI_MODELS_DETAILS[0]['tag'])->toBe('AI • Default')
        ->and(User::ALL_AI_MODELS_DETAILS[0]['capabilities_detected'])->toBeFalse()
        ->and(User::ALL_AI_MODELS_DETAILS[0]['supports_tools'])->toBeNull()
        ->and(User::ALL_AI_MODELS_DETAILS[0]['supports_vision'])->toBeNull()
        ->and(User::ALL_AI_MODELS_DETAILS[0]['supports_reasoning'])->toBeNull()
        ->and(User::ALL_AI_MODELS_DETAILS[1]['id'])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and(User::ALL_AI_MODELS_DETAILS[1]['tag'])->toBe('AI')
        ->and(config('services.unsloth.known_models')[0])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and(config('services.lmstudio'))->toBeNull();

    // Offline /api/ai/models fallback sets capabilities_detected=false, supports_tools=false, supports_vision=false
    $offlineLm = makeMockedUnslothClient([
        new Response(503, [], 'Unavailable'),
        new Response(503, [], 'Unavailable'),
        new Response(503, [], 'Unavailable'),
    ]);
    $this->app->instance(UnslothClient::class, $offlineLm);

    $admin = aiV3ChatAdminUser($this);
    Sanctum::actingAs($admin);

    $res = $this->getJson('/api/ai/models?refresh=1')->assertOk();
    expect($res->json('online'))->toBeFalse()
        ->and($res->json('default_model'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($res->json('models.0.id'))->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($res->json('models.0.supports_tools'))->toBeFalse()
        ->and($res->json('models.0.supports_vision'))->toBeFalse()
        ->and($res->json('models.0.capabilities_detected'))->toBeFalse();
});

test('UnslothClient detectModelCapabilities parses Unsloth status & Jinja chat_template dynamically without hardcoding', function () {
    $history = [];
    $jinjaTemplate = "{%- if reasoning_effort in ['low', 'medium', 'xhigh'] %}<think>{% endif %}";
    $lm = makeMockedUnslothClient([
        // 1. GET /v1/models (no hardcoded capabilities on either entry)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => true,
                    'native_context_length' => 262144,
                ],
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => false,
                    'native_context_length' => 1048576,
                ],
            ],
        ])),
        // 2. GET /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'serving' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_tools' => true,
            'is_vision' => true,
            'supports_reasoning' => true,
            'chat_template' => $jinjaTemplate,
            'context_length' => 131072,
            'max_context_length' => 262144,
            'parallel_slots' => 2,
        ])),
    ], $history);

    // listLlmModels(true) populates catalog AND caches lastUnslothStatus (2 HTTP calls total)
    $models = $lm->listLlmModels(true);
    expect($history)->toHaveCount(2);

    $loadedEntry = collect($models)->firstWhere('id', 'lmstudio-community/Qwen3.8-27B-GGUF');
    $unloadedEntry = collect($models)->firstWhere('id', 'lmstudio-community/Qwen4-35B-A3B-GGUF');

    expect($loadedEntry['capabilities_detected'])->toBeTrue()
        ->and($loadedEntry['capabilities_source'])->toBe('engine_status')
        ->and($loadedEntry['parallel_slots'])->toBe(2)
        ->and($loadedEntry['reasoning_effort_options'])->toBe(['low', 'medium', 'xhigh'])
        ->and($loadedEntry['supports_tools'])->toBeTrue()
        ->and($loadedEntry['supports_vision'])->toBeTrue()
        ->and($loadedEntry['supports_reasoning'])->toBeTrue();

    // Unloaded entry without payload capabilities must NOT default to true
    expect($unloadedEntry['capabilities_detected'])->toBeFalse()
        ->and($unloadedEntry['supports_tools'])->toBeFalse()
        ->and($unloadedEntry['supports_vision'])->toBeFalse()
        ->and($unloadedEntry['supports_reasoning'])->toBeFalse();

    // detectModelCapabilities() reuses cached inMemoryModels + lastUnslothStatus with 0 extra HTTP round trips
    $capsLoaded = $lm->detectModelCapabilities('lmstudio-community/Qwen3.8-27B-GGUF');
    $capsUnloaded = $lm->detectModelCapabilities('lmstudio-community/Qwen4-35B-A3B-GGUF');
    expect($history)->toHaveCount(2);

    expect($capsLoaded)->toMatchArray([
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'detected' => true,
        'source' => 'engine_status',
        'is_loaded' => true,
        'supports_tools' => true,
        'supports_vision' => true,
        'supports_reasoning' => true,
        'reasoning_effort_options' => ['low', 'medium', 'xhigh'],
        'context_length' => 131072,
        'max_context_length' => 262144,
        'parallel_slots' => 2,
        'backend' => 'unsloth',
    ]);

    expect($capsUnloaded['detected'])->toBeFalse()
        ->and($capsUnloaded['source'])->toBe('none')
        ->and($capsUnloaded['is_loaded'])->toBeFalse()
        ->and($capsUnloaded['supports_tools'])->toBeFalse()
        ->and($capsUnloaded['supports_vision'])->toBeFalse()
        ->and($capsUnloaded['supports_reasoning'])->toBeFalse();
});

test('UnslothClient supports sync/stream tool_calls, cancellation, multimodal payloads, /no_think array fallback, and static helpers', function () {
    $history = [];
    $toolsDef = [[
        'type' => 'function',
        'function' => [
            'name' => 'query_charges',
            'description' => 'Query Dakhla charges',
            'parameters' => [
                'type' => 'object',
                'properties' => ['limit' => ['type' => 'integer']],
            ],
        ],
    ]];

    $sseToolBody = implode('', [
        buildSseChunkPayload(['content' => '<think>Need to check charges']),
        buildSseChunkPayload(['content' => '</think>']),
        buildSseChunkPayload([
            'tool_calls' => [[
                'index' => 0,
                'id' => 'call_stream_1',
                'type' => 'function',
                'function' => ['name' => 'query_charges', 'arguments' => '{"limit":'],
            ]],
        ]),
        buildSseChunkPayload([
            'tool_calls' => [[
                'index' => 0,
                'function' => ['arguments' => '5}'],
            ]],
        ], 'tool_calls'),
        "data: [DONE]\n\n",
    ]);

    $sseAbortBody = implode('', [
        buildSseChunkPayload(['content' => 'First chunk ']),
        buildSseChunkPayload(['content' => 'Second chunk']),
        "data: [DONE]\n\n",
    ]);

    $lm = makeMockedUnslothClient([
        // 1. Sync chat rejects enable_thinking -> retries with /no_think on multimodal user message
        new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'Unknown field: enable_thinking'],
        ])),
        // 2. Retry succeeds returning tool_calls (including invalid JSON edge case & duplicate/missing ID)
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        [
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'query_charges', 'arguments' => '{"limit":10}'],
                        ],
                        [
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'broken_tool', 'arguments' => '{invalid-json'],
                        ],
                    ],
                ],
            ]],
        ])),
        // 3. Stream chat with <think> + chunked tool_calls
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseToolBody),
        // 4. Stream chat aborted cooperatively via shouldAbort
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseAbortBody),
    ], $history);

    $messages = [
        [
            'role' => 'system',
            'content' => [
                ['type' => 'text', 'text' => 'You are Jupiter ERP AI.'],
                ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/ignored-in-system.png']],
            ],
        ],
        UnslothClient::buildMultimodalUserMessage('Inspect this invoice', ['data:image/png;base64,AAAA']),
    ];

    $syncRes = $lm->chat($messages, null, [
        'thinking_mode' => 'off',
        'tools' => $toolsDef,
        'tool_choice' => 'auto',
        'parallel_tool_calls' => false,
    ]);

    expect($syncRes['has_tool_calls'])->toBeTrue()
        ->and($syncRes['tool_calls'])->toHaveCount(2)
        ->and($syncRes['tool_calls'][0]['id'])->toBe('call_1')
        ->and($syncRes['tool_calls'][0]['arguments_valid'])->toBeTrue()
        ->and($syncRes['tool_calls'][0]['arguments_decoded'])->toBe(['limit' => 10])
        ->and($syncRes['tool_calls'][1]['id'])->not->toBe('call_1')
        ->and($syncRes['tool_calls'][1]['arguments_valid'])->toBeFalse()
        ->and($syncRes['tool_calls'][1]['arguments_error'])->not->toBeNull();

    $initialPayload = json_decode((string) $history[0]['request']->getBody(), true);
    $retriedPayload = json_decode((string) $history[1]['request']->getBody(), true);

    // System message flattened to text (no images); user keeps multimodal content; tools attached
    expect($initialPayload['messages'][0]['content'])->toBe('You are Jupiter ERP AI.')
        ->and($initialPayload['messages'][1]['content'])->toBeArray()
        ->and($initialPayload['messages'][1]['content'][1]['type'])->toBe('image_url')
        ->and($initialPayload['tools'])->toHaveCount(1)
        ->and($initialPayload['tool_choice'])->toBe('auto')
        ->and($initialPayload['parallel_tool_calls'])->toBeFalse()
        ->and($initialPayload['enable_thinking'])->toBeFalse()
        ->and($initialPayload['chat_template_kwargs'])->toBe(['enable_thinking' => false]);

    // Retry stripped thinking kwargs and appended /no_think into multimodal user text part
    expect(array_key_exists('enable_thinking', $retriedPayload))->toBeFalse()
        ->and(array_key_exists('chat_template_kwargs', $retriedPayload))->toBeFalse()
        ->and($retriedPayload['messages'][1]['content'][0]['text'])->toContain('/no_think');

    // Static multi-turn tool loop helpers
    $nextTurnMessages = UnslothClient::appendToolRoundMessages(
        $messages,
        [$syncRes['tool_calls'][0]],
        ['call_1' => ['rows' => [['total_price' => 12000]]]]
    );
    expect($nextTurnMessages)->toHaveCount(4)
        ->and($nextTurnMessages[2]['role'])->toBe('assistant')
        ->and($nextTurnMessages[2]['content'])->toBeNull()
        ->and($nextTurnMessages[2]['tool_calls'][0]['id'])->toBe('call_1')
        ->and($nextTurnMessages[3]['role'])->toBe('tool')
        ->and($nextTurnMessages[3]['tool_call_id'])->toBe('call_1')
        ->and($nextTurnMessages[3]['name'])->toBe('query_charges')
        ->and($nextTurnMessages[3]['content'])->toContain('12000');

    // Streaming tool_calls + callbacks
    $toolDeltas = [];
    $completedCalls = [];
    $thinkingDoneCount = 0;
    $streamRes = $lm->streamChat($nextTurnMessages, null, ['thinking_mode' => 'medium', 'tools' => $toolsDef], [
        'onThinkingDone' => function () use (&$thinkingDoneCount): void {
            $thinkingDoneCount++;
        },
        'onToolCallDelta' => function (array $chunk) use (&$toolDeltas): void {
            $toolDeltas[] = $chunk;
        },
        'onToolCallsComplete' => function (array $calls) use (&$completedCalls): void {
            $completedCalls = $calls;
        },
    ]);

    expect($streamRes['reasoning'])->toBe('Need to check charges')
        ->and($thinkingDoneCount)->toBe(1)
        ->and($streamRes['has_tool_calls'])->toBeTrue()
        ->and($streamRes['aborted'])->toBeFalse()
        ->and($streamRes['tool_calls'])->toHaveCount(1)
        ->and($streamRes['tool_calls'][0]['id'])->toBe('call_stream_1')
        ->and($streamRes['tool_calls'][0]['function']['name'])->toBe('query_charges')
        ->and($streamRes['tool_calls'][0]['arguments_decoded'])->toBe(['limit' => 5])
        ->and($toolDeltas)->toHaveCount(2)
        ->and($completedCalls)->toHaveCount(1);

    // Cooperative stream cancellation via shouldAbort
    $abortCheckCount = 0;
    $abortRes = $lm->streamChat([['role' => 'user', 'content' => 'Abort test']], null, [], [
        'shouldAbort' => function () use (&$abortCheckCount): bool {
            $abortCheckCount++;
            return $abortCheckCount >= 2;
        },
    ]);
    expect($abortRes['aborted'])->toBeTrue();
});

