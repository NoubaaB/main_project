<?php

use App\Models\AiProactiveReport;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use App\Services\Ai\Proactive\AiProactivePermissionGuard;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('services.unsloth.url', 'http://192.168.1.160:8888');
    config()->set('services.unsloth.api_url', 'http://192.168.1.160:8888/v1');
    config()->set('services.unsloth.api_key', 'sk-test-key');
    config()->set('services.unsloth.model', 'lmstudio-community/Qwen3.8-27B-GGUF');
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
    Cache::flush();
});

function twMockClient(array $responses, array &$history = [], string $defaultModel = 'lmstudio-community/Qwen3.8-27B-GGUF'): UnslothClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));

    return new UnslothClient(
        new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        $defaultModel
    );
}

function twCreateAdmin(): User
{
    $role = Role::create([
        'name' => 'Super Admin ' . uniqid(),
        'is_super_admin' => true,
        'permissions' => ['ai_prompt.view', 'ai.select_model', 'ai.view_thinking', 'ai.view_sql', 'users.manage', 'users.roles'],
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
        'can_select_ai_model' => true,
    ]);
}

test('resolves exact per-model dynamic thinking profiles across all model architectures', function () {
    $client = twMockClient([]);

    // 1. Live Qwen3.8-27B-GGUF: enable_thinking_effort with ['low', 'medium', 'xhigh']
    $qwen38Jinja = "{%- if enable_thinking is undefined or enable_thinking is true %}{%- set resolved = reasoning_effort|default('xhigh') %}{%- if resolved not in ('xhigh', 'medium', 'low') %}{{- raise_exception('bad') }}{%- endif %}{%- endif %}";
    $qwen38 = $client->resolveModelThinkingProfile([
        'supports_reasoning' => true,
        'reasoning_style' => 'enable_thinking_effort',
        'reasoning_effort_levels' => ['xhigh', 'medium', 'low'],
        'reasoning_always_on' => false,
        'reasoning_effort_default' => null,
        'chat_template' => $qwen38Jinja,
    ]);

    expect($qwen38['supports_reasoning'])->toBeTrue()
        ->and($qwen38['reasoning_style'])->toBe('enable_thinking_effort')
        ->and($qwen38['reasoning_always_on'])->toBeFalse()
        ->and($qwen38['reasoning_effort_options'])->toBe(['low', 'medium', 'xhigh'])
        ->and($qwen38['thinking_modes'])->toBe(['off', 'low', 'medium', 'xhigh'])
        ->and($qwen38['default_thinking_mode'])->toBe('medium')
        ->and($qwen38['thinking_mode_options'])->toHaveCount(4)
        ->and($qwen38['thinking_mode_options'][0])->toBe([
            'value' => 'off',
            'label_key' => 'thinking_off',
            'short_label_key' => 'ai_thinking_short_off',
            'description_key' => null,
            'is_off' => true,
            'is_default' => false,
            'reasoning_effort' => null,
        ])
        ->and($qwen38['thinking_mode_options'][2]['value'])->toBe('medium')
        ->and($qwen38['thinking_mode_options'][2]['is_default'])->toBeTrue()
        ->and($qwen38['thinking_mode_options'][3])->toBe([
            'value' => 'xhigh',
            'label_key' => 'thinking_xhigh',
            'short_label_key' => 'ai_thinking_short_xhigh',
            'description_key' => null,
            'is_off' => false,
            'is_default' => false,
            'reasoning_effort' => 'xhigh',
        ]);

    // 2. Always-on effort model (e.g. gpt-oss / o3): NO 'off' option
    $alwaysOn = $client->resolveModelThinkingProfile([
        'supports_reasoning' => true,
        'reasoning_style' => 'reasoning_effort',
        'reasoning_effort_levels' => ['high', 'low', 'medium'],
        'reasoning_always_on' => true,
    ]);

    expect($alwaysOn['thinking_modes'])->toBe(['low', 'medium', 'high'])
        ->and($alwaysOn['reasoning_effort_options'])->toBe(['low', 'medium', 'high'])
        ->and($alwaysOn['default_thinking_mode'])->toBe('medium')
        ->and($alwaysOn['reasoning_always_on'])->toBeTrue();

    // 3. Binary enable_thinking toggle model (e.g. standard Qwen3 / DeepSeek-R1)
    $binary = $client->resolveModelThinkingProfile([
        'supports_reasoning' => true,
        'reasoning_style' => 'enable_thinking',
        'reasoning_always_on' => false,
        'chat_template' => '{%- if enable_thinking %}<think>{%- endif %}',
    ]);

    expect($binary['thinking_modes'])->toBe(['off', 'on'])
        ->and($binary['reasoning_effort_options'])->toBe([])
        ->and($binary['default_thinking_mode'])->toBe('on')
        ->and($binary['thinking_mode_options'][1])->toBe([
            'value' => 'on',
            'label_key' => 'thinking_on',
            'short_label_key' => 'ai_thinking_short_on',
            'description_key' => null,
            'is_off' => false,
            'is_default' => true,
            'reasoning_effort' => null,
        ]);

    // 3b. Binary model via explicit empty reasoning_effort_levels: []
    $binaryEmptyLevels = $client->resolveModelThinkingProfile([
        'supports_reasoning' => true,
        'has_explicit_empty_effort_levels' => true,
        'reasoning_always_on' => false,
    ]);
    expect($binaryEmptyLevels['thinking_modes'])->toBe(['off', 'on'])
        ->and($binaryEmptyLevels['default_thinking_mode'])->toBe('on')
        ->and($binaryEmptyLevels['reasoning_effort_options'])->toBe([]);

    // 4. OpenAI/Gemini style with 'none' + 'minimal' + 'low' + 'medium' + 'high'
    $fiveTier = $client->resolveModelThinkingProfile([
        'supports_reasoning' => true,
        'reasoning_style' => 'reasoning_effort',
        'reasoning_effort_levels' => ['high', 'none', 'minimal', 'medium', 'low'],
        'reasoning_always_on' => false,
    ]);

    expect($fiveTier['thinking_modes'])->toBe(['none', 'minimal', 'low', 'medium', 'high'])
        ->and($fiveTier['reasoning_effort_options'])->toBe(['none', 'minimal', 'low', 'medium', 'high'])
        ->and($fiveTier['thinking_mode_options'][0]['is_off'])->toBeTrue()
        ->and($fiveTier['thinking_mode_options'][0]['reasoning_effort'])->toBe('none');

    // 5. Full 6-tier model with max + xhigh
    $maxTier = $client->resolveModelThinkingProfile([
        'supports_reasoning' => true,
        'reasoning_effort_levels' => ['max', 'xhigh', 'high', 'medium', 'low'],
        'reasoning_always_on' => false,
    ]);

    expect($maxTier['thinking_modes'])->toBe(['off', 'low', 'medium', 'high', 'xhigh', 'max'])
        ->and($maxTier['reasoning_effort_options'])->toBe(['low', 'medium', 'high', 'xhigh', 'max']);

    // 6. Non-reasoning model
    $nonReasoning = $client->resolveModelThinkingProfile([
        'supports_reasoning' => false,
    ]);

    expect($nonReasoning['supports_reasoning'])->toBeFalse()
        ->and($nonReasoning['thinking_modes'])->toBe(['off'])
        ->and($nonReasoning['reasoning_effort_options'])->toBe([])
        ->and($nonReasoning['default_thinking_mode'])->toBe('off')
        ->and($nonReasoning['thinking_mode_options'])->toHaveCount(1);
});

test('buildChatPayload reconciles and sends exact engine thinking params per model without invalid effort values', function () {
    // Model 1: Qwen3.8 with ['off', 'low', 'medium', 'xhigh']
    $h1 = [];
    $qwenClient = twMockClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => true]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_reasoning' => true,
            'reasoning_style' => 'enable_thinking_effort',
            'reasoning_effort_levels' => ['low', 'medium', 'xhigh'],
            'reasoning_always_on' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
    ], $h1);

    $qwenClient->listLlmModels(true);
    $resHighClamped = $qwenClient->chat([['role' => 'user', 'content' => 'Hi']], 'lmstudio-community/Qwen3.8-27B-GGUF', ['thinking_mode' => 'high']);
    $resMaxClamped = $qwenClient->chat([['role' => 'user', 'content' => 'Hi']], 'lmstudio-community/Qwen3.8-27B-GGUF', ['thinking_mode' => 'max']);
    $resMinClamped = $qwenClient->chat([['role' => 'user', 'content' => 'Hi']], 'lmstudio-community/Qwen3.8-27B-GGUF', ['thinking_mode' => 'minimal']);
    $resOff = $qwenClient->chat([['role' => 'user', 'content' => 'Hi']], 'lmstudio-community/Qwen3.8-27B-GGUF', ['thinking_mode' => 'off']);

    $pHigh = json_decode((string) $h1[2]['request']->getBody(), true);
    $pMax = json_decode((string) $h1[3]['request']->getBody(), true);
    $pMin = json_decode((string) $h1[4]['request']->getBody(), true);
    $pOff = json_decode((string) $h1[5]['request']->getBody(), true);

    expect($resHighClamped['thinking_mode'])->toBe('xhigh')
        ->and($pHigh['reasoning_effort'])->toBe('xhigh')
        ->and($pHigh['enable_thinking'])->toBeTrue()
        ->and($resMaxClamped['thinking_mode'])->toBe('xhigh')
        ->and($pMax['reasoning_effort'])->toBe('xhigh')
        ->and($resMinClamped['thinking_mode'])->toBe('low')
        ->and($pMin['reasoning_effort'])->toBe('low')
        ->and($resOff['thinking_mode'])->toBe('off')
        ->and($pOff['enable_thinking'])->toBeFalse()
        ->and(array_key_exists('reasoning_effort', $pOff))->toBeFalse();

    // Model 2: Standard ['off', 'low', 'medium', 'high'] model sends exact 'high' (NOT forced to xhigh!)
    $h2 = [];
    $stdClient = twMockClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'org/Standard-Reasoning-32B', 'loaded' => true]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'active_model' => 'org/Standard-Reasoning-32B',
            'loaded' => ['org/Standard-Reasoning-32B'],
            'supports_reasoning' => true,
            'reasoning_style' => 'reasoning_effort',
            'reasoning_effort_levels' => ['low', 'medium', 'high'],
            'reasoning_always_on' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
    ], $h2, 'org/Standard-Reasoning-32B');

    $stdClient->listLlmModels(true);
    $resExactHigh = $stdClient->chat([['role' => 'user', 'content' => 'Hi']], 'org/Standard-Reasoning-32B', ['thinking_mode' => 'high']);
    $resXhighClamped = $stdClient->chat([['role' => 'user', 'content' => 'Hi']], 'org/Standard-Reasoning-32B', ['thinking_mode' => 'xhigh']);

    expect($resExactHigh['thinking_mode'])->toBe('high')
        ->and(json_decode((string) $h2[2]['request']->getBody(), true)['reasoning_effort'])->toBe('high')
        ->and($resXhighClamped['thinking_mode'])->toBe('high')
        ->and(json_decode((string) $h2[3]['request']->getBody(), true)['reasoning_effort'])->toBe('high');

    // Model 3: Binary enable_thinking model (['off', 'on']) omits reasoning_effort and toggles enable_thinking
    $h3 = [];
    $binClient = twMockClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'org/Binary-Think-14B', 'loaded' => true]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'active_model' => 'org/Binary-Think-14B',
            'loaded' => ['org/Binary-Think-14B'],
            'supports_reasoning' => true,
            'reasoning_style' => 'enable_thinking',
            'reasoning_always_on' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
    ], $h3, 'org/Binary-Think-14B');

    $binClient->listLlmModels(true);
    $resBin = $binClient->chat([['role' => 'user', 'content' => 'Hi']], 'org/Binary-Think-14B', ['thinking_mode' => 'medium']);
    $pBin = json_decode((string) $h3[2]['request']->getBody(), true);

    expect($resBin['thinking_mode'])->toBe('on')
        ->and($pBin['enable_thinking'])->toBeTrue()
        ->and(array_key_exists('reasoning_effort', $pBin))->toBeFalse();

    // Model 4: Non-reasoning model (['off']) omits both reasoning_effort and enable_thinking
    $h4 = [];
    $noReasonClient = twMockClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'org/Plain-Instruct-8B', 'loaded' => true]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'active_model' => 'org/Plain-Instruct-8B',
            'loaded' => ['org/Plain-Instruct-8B'],
            'supports_reasoning' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])),
    ], $h4, 'org/Plain-Instruct-8B');

    $noReasonClient->listLlmModels(true);
    $resNoReason = $noReasonClient->chat([['role' => 'user', 'content' => 'Hi']], 'org/Plain-Instruct-8B', ['thinking_mode' => 'high']);
    $pNoReason = json_decode((string) $h4[2]['request']->getBody(), true);

    expect($resNoReason['thinking_mode'])->toBe('off')
        ->and(array_key_exists('reasoning_effort', $pNoReason))->toBeFalse()
        ->and(array_key_exists('enable_thinking', $pNoReason))->toBeFalse();
});

test('AI endpoints accept all canonical thinking modes, reconcile per model, and reject invalid values', function () {
    $history = [];
    $lm = twMockClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => true]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_reasoning' => true,
            'reasoning_style' => 'enable_thinking_effort',
            'reasoning_effort_levels' => ['low', 'medium', 'xhigh'],
            'reasoning_always_on' => false,
            'supports_tools' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['content' => 'Exact xhigh answer']]],
        ])),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = twCreateAdmin();
    Sanctum::actingAs($admin);

    // Populate catalog first
    $modelsRes = $this->getJson('/api/ai/models?refresh=1')->assertOk();
    expect($modelsRes->json('models.0.thinking_modes'))->toBe(['off', 'low', 'medium', 'xhigh'])
        ->and($modelsRes->json('models.0.default_thinking_mode'))->toBe('medium')
        ->and($modelsRes->json('models.0.thinking_mode_options'))->toHaveCount(4);

    // Invalid thinking_mode returns 422
    $this->postJson('/api/ai/conversations', [
        'title' => 'Bad mode',
        'thinking_mode' => 'ultra_invalid_mode',
    ])->assertStatus(422);

    // Valid 'max' reconciles cleanly to 'xhigh' on Qwen3.8
    $convRes = $this->postJson('/api/ai/conversations', [
        'title' => 'Deep reasoning thread',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'max',
    ])->assertStatus(201);
    expect($convRes->json('conversation.thinking_mode'))->toBe('xhigh');

    // Sync chat accepts 'xhigh' directly
    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Hello Jupiter AI',
        'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'xhigh',
        'incognito' => true,
    ])->assertOk();
    expect($chatRes->json('thinking_mode'))->toBe('xhigh');
});

test('public API payloads and errors contain zero Unsloth Studio, LM Studio, env var, or internal URL/IP leaks', function () {
    $history = [];
    $lm = twMockClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'publisher' => 'lmstudio-community',
                    'display_name' => 'Qwen3.8-27B-GGUF',
                    'loaded' => true,
                ],
                [
                    'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
                    'owned_by' => 'unsloth-studio',
                    'publisher' => 'lmstudio-community',
                    'display_name' => 'Qwen4-35B-A3B-GGUF',
                    'loaded' => false,
                ],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'model_identifier' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_reasoning' => true,
            'reasoning_style' => 'enable_thinking_effort',
            'reasoning_effort_levels' => ['low', 'medium', 'xhigh'],
            'reasoning_always_on' => false,
            'supports_tools' => true,
            'is_vision' => true,
        ])),
    ], $history);
    $this->app->instance(UnslothClient::class, $lm);

    $admin = twCreateAdmin();
    Sanctum::actingAs($admin);

    // 1. GET /api/ai/models (online)
    $modelsRes = $this->getJson('/api/ai/models?refresh=1')->assertOk();
    foreach ($modelsRes->json('models') as $m) {
        $publicFields = json_encode([
            'tag' => $m['tag'] ?? null,
            'publisher' => $m['publisher'] ?? null,
            'name' => $m['name'] ?? null,
            'display_name' => $m['display_name'] ?? null,
            'label' => $m['label'] ?? null,
            'capabilities_source' => $m['capabilities_source'] ?? null,
            'engines' => array_column($m['loaded_instances'] ?? [], 'engine'),
        ]);
        expect($publicFields)->not->toMatch('/unsloth|lm[\s_-]*studio|192\.168\.|127\.0\.0\.1|localhost:/i');
    }
    expect($modelsRes->json('models.0.tag'))->toBe('AI • Loaded')
        ->and($modelsRes->json('models.0.publisher'))->toBeNull()
        ->and($modelsRes->json('models.0.capabilities_source'))->toBe('engine_status')
        ->and($modelsRes->json('models.0.loaded_instances.0.engine'))->toBe('ai-engine')
        ->and($modelsRes->json('models.1.tag'))->toBe('AI');

    // 2. GET /api/admin/roles & /api/admin/users (all_ai_models)
    $rolesRes = $this->getJson('/api/admin/roles')->assertOk();
    foreach ($rolesRes->json('all_ai_models') as $m) {
        expect((string) ($m['tag'] ?? ''))->not->toMatch('/unsloth|lm[\s_-]*studio/i')
            ->and($m['thinking_mode_options'])->toBeArray()->not->toBeEmpty()
            ->and($m['default_thinking_mode'])->toBeString();
    }

    $usersRes = $this->getJson('/api/admin/users')->assertOk();
    foreach ($usersRes->json('all_ai_models') as $m) {
        expect((string) ($m['tag'] ?? ''))->not->toMatch('/unsloth|lm[\s_-]*studio/i')
            ->and($m['thinking_mode_options'])->toBeArray()->not->toBeEmpty()
            ->and($m['default_thinking_mode'])->toBeString();
    }

    // 3. Proactive status exposes ai_narrative_enabled (never unsloth_narrative_enabled) & reports hide legacy 'unsloth'
    $status = app(AiProactiveMonitorService::class)->statusSnapshot($admin);
    expect(array_key_exists('ai_narrative_enabled', $status))->toBeTrue()
        ->and(array_key_exists('unsloth_narrative_enabled', $status))->toBeFalse();

    $legacyReport = AiProactiveReport::create([
        'report_uuid' => (string) \Illuminate\Support\Str::uuid(),
        'report_type' => AiProactiveReport::TYPE_DAILY_SUMMARY,
        'report_date' => now()->toDateString(),
        'period_start' => now()->startOfDay(),
        'period_end' => now()->endOfDay(),
        'generated_by_user_id' => $admin->id,
        'required_permissions' => ['spare_parts.view'],
        'title' => 'Daily Digest',
        'summary_markdown' => 'Executive summary text',
        'sections' => ['spare_parts' => ['key' => 'spare_parts', 'required_permission' => 'spare_parts.view', 'metrics' => ['count' => 1], 'markdown' => '## Spare Parts']],
        'metrics' => ['spare_parts' => ['count' => 1]],
        'email_status' => AiProactiveReport::EMAIL_DISABLED,
        'email_payload_preview' => ['delivery_enabled' => false, 'mode' => 'prepared_only', 'generated_via' => 'unsloth'],
        'generated_via' => 'unsloth',
    ]);
    $filteredReport = app(AiProactivePermissionGuard::class)->filterReportForUser($legacyReport, $admin);
    expect($filteredReport['generated_via'])->toBe('ai')
        ->and($filteredReport['email_payload_preview']['generated_via'])->toBe('ai')
        ->and(json_encode($filteredReport))->not->toMatch('/unsloth|lm[\s_-]*studio/i');

    // 4. Error responses scrub vendor names, env vars, and internal IP:port URLs
    $dummyReq = new Psr7Request('POST', 'http://192.168.1.160:8888/api/inference/load');
    $errClient = twMockClient([
        new ConnectException('Unsloth Studio connection refused at http://192.168.1.160:8888/v1/models', $dummyReq),
        new ConnectException('Unsloth Studio connection refused at http://192.168.1.160:8888/api/inference/models', $dummyReq),
        new ConnectException('Unsloth Studio connection refused at http://192.168.1.160:8888/api/inference/status', $dummyReq),
        new ConnectException('Failed to connect to 127.0.0.1:8888 (LM Studio / Unsloth Studio)', $dummyReq),
    ]);
    $this->app->instance(UnslothClient::class, $errClient);

    $loadFail = $this->postJson('/api/ai/models/load', ['model' => 'lmstudio-community/Qwen3.8-27B-GGUF'])->assertStatus(502);
    expect((string) $loadFail->json('message'))
        ->not->toMatch('/unsloth|lm[\s_-]*studio|192\.168\.|127\.0\.0\.1|localhost:|UNSLOTH_ALLOW/i');
});

test('external host block error on /api/ai/models never leaks env var names or vendor branding', function () {
    config()->set('services.unsloth.allow_external_provider', false);
    $extClient = new UnslothClient(null, 'https://external.example.com', 'https://external.example.com/v1');
    $this->app->instance(UnslothClient::class, $extClient);

    $admin = twCreateAdmin();
    Sanctum::actingAs($admin);

    $extRes = $this->getJson('/api/ai/models?refresh=1')->assertOk();
    expect($extRes->json('online'))->toBeFalse()
        ->and((string) $extRes->json('error'))
        ->toContain('blocked')
        ->not->toMatch('/unsloth|lm[\s_-]*studio|UNSLOTH_ALLOW/i');
});
