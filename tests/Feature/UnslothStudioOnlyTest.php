<?php

use App\Models\User;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

/**
 * Create a mocked UnslothClient backed by Guzzle MockHandler + request history capture.
 *
 * @param array<int, Response|\Throwable> $responses
 * @param array<int, array<string, mixed>> $history
 */
function usOnlyMockedClient(
    array $responses,
    array &$history = [],
    string $rootUrl = 'http://192.168.1.160:8888',
    string $apiUrl = 'http://192.168.1.160:8888/v1',
    string $apiKey = 'sk-unsloth-only-test-key',
    string $defaultModel = 'lmstudio-community/Qwen3.8-27B-GGUF',
    int $timeout = 60
): UnslothClient {
    config()->set('services.unsloth.url', $rootUrl);
    config()->set('services.unsloth.api_url', $apiUrl);
    config()->set('services.unsloth.port', (int) (parse_url($rootUrl, PHP_URL_PORT) ?: 8888));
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
        $rootUrl,
        $apiUrl,
        $defaultModel,
        $timeout
    );
}

/**
 * Build a single OpenAI-compatible SSE data frame for Unsloth Studio streaming tests.
 *
 * @param array<string, mixed> $delta
 */
function usOnlySseChunk(array $delta, ?string $finishReason = null, string $model = 'lmstudio-community/Qwen3.8-27B-GGUF'): string
{
    return 'data: ' . json_encode([
        'id' => 'chatcmpl-usonly',
        'object' => 'chat.completion.chunk',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'delta' => $delta,
            'finish_reason' => $finishReason,
        ]],
    ], JSON_UNESCAPED_UNICODE) . "\n\n";
}

/**
 * Temporarily override environment variables across $_ENV, $_SERVER, and putenv, then restore.
 *
 * @param array<string, string|null> $overrides
 * @return array<string, mixed>
 */
function usOnlyLoadServicesConfigWithEnv(array $overrides): array
{
    $snapshot = [];
    foreach ($overrides as $key => $val) {
        $snapshot[$key] = [
            'has_env' => array_key_exists($key, $_ENV),
            'env' => $_ENV[$key] ?? null,
            'has_server' => array_key_exists($key, $_SERVER),
            'server' => $_SERVER[$key] ?? null,
            'getenv' => getenv($key),
        ];

        if ($val === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
            putenv("{$key}={$val}");
        }
    }

    try {
        /** @var array<string, mixed> $loaded */
        $loaded = require base_path('config/services.php');
        return $loaded;
    } finally {
        foreach ($snapshot as $key => $orig) {
            if ($orig['has_env']) {
                $_ENV[$key] = $orig['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($orig['has_server']) {
                $_SERVER[$key] = $orig['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($orig['getenv'] !== false) {
                putenv("{$key}={$orig['getenv']}");
            } else {
                putenv($key);
            }
        }
    }
}

test('config resolution removes services.lmstudio and resolves services.unsloth solely from UNSLOTH_STUDIO_* env vars', function () {
    expect(config('services.lmstudio'))->toBeNull();

    $unsloth = config('services.unsloth');
    expect($unsloth)->toBeArray()
        ->and($unsloth)->toHaveKeys([
            'url',
            'api_url',
            'port',
            'api_key',
            'model',
            'timeout',
            'connect_timeout',
            'allow_external_provider',
            'known_models',
        ])
        ->and($unsloth['api_key'])->not->toBe('lm-studio');

    // When LM_STUDIO_* vars are set to conflicting values and UNSLOTH_STUDIO_* are unset,
    // config/services.php must completely ignore LM_STUDIO_* and never default api_key to 'lm-studio'.
    $defaultsWithLmPollution = usOnlyLoadServicesConfigWithEnv([
        'LM_STUDIO_URL' => 'http://10.99.99.99:1234',
        'LM_STUDIO_API_URL' => 'http://10.99.99.99:1234/v1',
        'LM_STUDIO_PORT' => '1234',
        'LM_STUDIO_API_KEY' => 'lm-studio',
        'LM_STUDIO_MODEL' => 'legacy/lm-studio-model',
        'LM_STUDIO_TIMEOUT' => '15',
        'LM_STUDIO_CONNECT_TIMEOUT' => '3',
        'UNSLOTH_STUDIO_URL' => null,
        'UNSLOTH_STUDIO_API_URL' => null,
        'UNSLOTH_STUDIO_PORT' => null,
        'UNSLOTH_STUDIO_API_KEY' => null,
        'UNSLOTH_STUDIO_MODEL' => null,
        'UNSLOTH_STUDIO_TIMEOUT' => null,
        'UNSLOTH_STUDIO_CONNECT_TIMEOUT' => null,
        'UNSLOTH_ALLOW_EXTERNAL_PROVIDER' => null,
    ]);

    expect($defaultsWithLmPollution['lmstudio'] ?? null)->toBeNull()
        ->and($defaultsWithLmPollution['unsloth']['url'])->toBe('http://192.168.1.160:8888')
        ->and($defaultsWithLmPollution['unsloth']['api_url'])->toBe('http://192.168.1.160:8888/v1')
        ->and($defaultsWithLmPollution['unsloth']['port'])->toBe(8888)
        ->and($defaultsWithLmPollution['unsloth']['api_key'])->toBe('')
        ->and($defaultsWithLmPollution['unsloth']['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($defaultsWithLmPollution['unsloth']['timeout'])->toBe(180)
        ->and($defaultsWithLmPollution['unsloth']['connect_timeout'])->toBe(10)
        ->and($defaultsWithLmPollution['unsloth']['allow_external_provider'])->toBeFalse();

    // When UNSLOTH_STUDIO_* vars are explicitly set alongside conflicting LM_STUDIO_* vars,
    // UNSLOTH_STUDIO_* values win 100%.
    $explicitUnsloth = usOnlyLoadServicesConfigWithEnv([
        'LM_STUDIO_URL' => 'http://10.99.99.99:1234',
        'LM_STUDIO_API_URL' => 'http://10.99.99.99:1234/v1',
        'LM_STUDIO_PORT' => '1234',
        'LM_STUDIO_API_KEY' => 'lm-studio',
        'LM_STUDIO_MODEL' => 'legacy/lm-studio-model',
        'LM_STUDIO_TIMEOUT' => '15',
        'UNSLOTH_STUDIO_URL' => 'http://192.168.1.210:9090',
        'UNSLOTH_STUDIO_API_URL' => 'http://192.168.1.210:9090/v1',
        'UNSLOTH_STUDIO_PORT' => '9090',
        'UNSLOTH_STUDIO_API_KEY' => 'sk-unsloth-explicit-env',
        'UNSLOTH_STUDIO_MODEL' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
        'UNSLOTH_STUDIO_TIMEOUT' => '240',
        'UNSLOTH_STUDIO_CONNECT_TIMEOUT' => '12',
        'UNSLOTH_ALLOW_EXTERNAL_PROVIDER' => 'true',
    ]);

    expect($explicitUnsloth['unsloth']['url'])->toBe('http://192.168.1.210:9090')
        ->and($explicitUnsloth['unsloth']['api_url'])->toBe('http://192.168.1.210:9090/v1')
        ->and($explicitUnsloth['unsloth']['port'])->toBe(9090)
        ->and($explicitUnsloth['unsloth']['api_key'])->toBe('sk-unsloth-explicit-env')
        ->and($explicitUnsloth['unsloth']['model'])->toBe('lmstudio-community/Qwen4-35B-A3B-GGUF')
        ->and($explicitUnsloth['unsloth']['timeout'])->toBe(240)
        ->and($explicitUnsloth['unsloth']['connect_timeout'])->toBe(12)
        ->and($explicitUnsloth['unsloth']['allow_external_provider'])->toBeTrue();
});

test('zero LM Studio class or legacy fallback methods exist and custom port 1234 still calls Unsloth endpoints only', function () {
    expect(class_exists('App\\Services\\Ai\\LmStudioClient'))->toBeFalse();

    $ref = new ReflectionClass(UnslothClient::class);
    $legacyMethods = [
        'isUnslothBackend',
        'setLmsCommandRunner',
        'discoverModelsViaLmsCli',
        'runLmsCommand',
        'resolveLmsBinary',
        'parseLmsTextTable',
    ];
    foreach ($legacyMethods as $method) {
        expect($ref->hasMethod($method))->toBeFalse();
    }

    $history = [];
    $client = usOnlyMockedClient([
        // 1. listLlmModels(true): /v1/models + /api/inference/status
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => false, 'quant' => 'Q4_K_M'],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => [],
        ])),
        // 2. loadModel(): /v1/models + /api/inference/status + POST /api/inference/load
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => false, 'quant' => 'Q4_K_M'],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'loaded' => [],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'loaded',
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'context_length' => 32768,
        ])),
        // 3. unloadModel(): POST /api/inference/unload
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'unloaded',
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        ])),
    ], $history, 'http://192.168.1.160:1234', 'http://192.168.1.160:1234/v1');

    $models = $client->listLlmModels(true);
    expect($models)->toHaveCount(1);

    $loadRes = $client->loadModel('lmstudio-community/Qwen3.8-27B-GGUF', 32768);
    expect($loadRes['loaded'])->toBeTrue();

    $unloadRes = $client->unloadModel('lmstudio-community/Qwen3.8-27B-GGUF');
    expect($unloadRes['unloaded'])->toBeTrue();

    $paths = array_map(
        static fn (array $entry): string => (string) $entry['request']->getUri()->getPath(),
        $history
    );

    expect($paths)->toBe([
        '/v1/models',
        '/api/inference/status',
        '/v1/models',
        '/api/inference/status',
        '/api/inference/load',
        '/api/inference/unload',
    ]);

    foreach ($paths as $path) {
        expect($path)->not->toContain('/api/v0/models')
            ->and($path)->not->toContain('/api/v1/models')
            ->and($path)->not->toContain('/api/v1/models/load')
            ->and($path)->not->toContain('/api/v1/models/unload');
    }
});

test('request auth header, /v1/chat/completions payload shape, reasoning_effort, tool_calls, and multimodal image_url work cleanly', function () {
    // 1. Empty api_key omits Authorization header completely (never Bearer lm-studio)
    $noAuthHistory = [];
    $noAuthClient = usOnlyMockedClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['content' => 'Hello without auth']]],
        ])),
    ], $noAuthHistory, 'http://192.168.1.160:8888', 'http://192.168.1.160:8888/v1', '');

    $noAuthClient->chat([['role' => 'user', 'content' => 'Ping']], null, ['thinking_mode' => 'low']);
    expect($noAuthHistory[0]['request']->hasHeader('Authorization'))->toBeFalse();

    // 2. Non-empty api_key sends Authorization: Bearer ... and validates payload + tool_calls + multimodal + SSE
    $toolsDef = [[
        'type' => 'function',
        'function' => [
            'name' => 'lookup_stock',
            'description' => 'Lookup frozen fish stock',
            'parameters' => [
                'type' => 'object',
                'properties' => ['species' => ['type' => 'string']],
            ],
        ],
    ]];

    $sseToolStream = implode('', [
        usOnlySseChunk(['reasoning_content' => 'Checking stock ']),
        usOnlySseChunk([
            'tool_calls' => [[
                'index' => 0,
                'id' => 'call_sse_1',
                'type' => 'function',
                'function' => ['name' => 'lookup_stock', 'arguments' => '{"species":'],
            ]],
        ]),
        usOnlySseChunk([
            'tool_calls' => [[
                'index' => 0,
                'function' => ['arguments' => '"sardine"}'],
            ]],
        ], 'tool_calls'),
        "data: [DONE]\n\n",
    ]);

    $history = [];
    $client = usOnlyMockedClient([
        // Call 0: thinking_mode=low
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['content' => 'Low ok']]],
        ])),
        // Call 1: thinking_mode=medium
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['content' => 'Medium ok']]],
        ])),
        // Call 2: thinking_mode=high -> reasoning_effort=xhigh + tools + multimodal image_url
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_sync_1',
                        'type' => 'function',
                        'function' => ['name' => 'lookup_stock', 'arguments' => '{"species":"octopus"}'],
                    ]],
                ],
            ]],
        ])),
        // Call 3: thinking_mode=off -> server rejects enable_thinking -> Call 4 retries with /no_think
        new Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['message' => 'Unknown field: enable_thinking'],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['content' => 'Off ok']]],
        ])),
        // Call 5: streamChat chunked SSE tool_calls
        new Response(200, ['Content-Type' => 'text/event-stream'], $sseToolStream),
    ], $history, 'http://192.168.1.160:8888', 'http://192.168.1.160:8888/v1', 'sk-unsloth-only-secret');

    $client->chat([['role' => 'user', 'content' => 'Test low']], null, ['thinking_mode' => 'low']);
    $client->chat([['role' => 'user', 'content' => 'Test medium']], null, ['thinking_mode' => 'medium']);

    $multimodalMessages = [
        UnslothClient::buildMultimodalUserMessage('Check image & stock', ['data:image/png;base64,iVBORw0KGgo=']),
    ];
    $syncToolRes = $client->chat($multimodalMessages, null, [
        'thinking_mode' => 'high',
        'tools' => $toolsDef,
        'tool_choice' => 'auto',
    ]);

    expect($syncToolRes['has_tool_calls'])->toBeTrue()
        ->and($syncToolRes['tool_calls'])->toHaveCount(1)
        ->and($syncToolRes['tool_calls'][0]['id'])->toBe('call_sync_1')
        ->and($syncToolRes['tool_calls'][0]['function']['name'])->toBe('lookup_stock')
        ->and($syncToolRes['tool_calls'][0]['arguments_valid'])->toBeTrue()
        ->and($syncToolRes['tool_calls'][0]['arguments_decoded'])->toBe(['species' => 'octopus']);

    $offRes = $client->chat([['role' => 'user', 'content' => 'Fast answer']], null, ['thinking_mode' => 'off']);
    expect($offRes['content'])->toBe('Off ok');

    $streamDeltas = [];
    $streamCompleted = [];
    $streamRes = $client->streamChat([['role' => 'user', 'content' => 'Stream stock']], null, [
        'thinking_mode' => 'high',
        'tools' => $toolsDef,
    ], [
        'onToolCallDelta' => function (array $chunk) use (&$streamDeltas): void {
            $streamDeltas[] = $chunk;
        },
        'onToolCallsComplete' => function (array $calls) use (&$streamCompleted): void {
            $streamCompleted = $calls;
        },
    ]);

    expect($streamRes['reasoning'])->toBe('Checking stock')
        ->and($streamRes['has_tool_calls'])->toBeTrue()
        ->and($streamRes['tool_calls'])->toHaveCount(1)
        ->and($streamRes['tool_calls'][0]['id'])->toBe('call_sse_1')
        ->and($streamRes['tool_calls'][0]['arguments_decoded'])->toBe(['species' => 'sardine'])
        ->and($streamDeltas)->toHaveCount(2)
        ->and($streamCompleted)->toHaveCount(1);

    foreach ($history as $entry) {
        expect((string) $entry['request']->getUri()->getPath())->toBe('/v1/chat/completions')
            ->and($entry['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-unsloth-only-secret');
    }

    $lowPayload = json_decode((string) $history[0]['request']->getBody(), true);
    $medPayload = json_decode((string) $history[1]['request']->getBody(), true);
    $highPayload = json_decode((string) $history[2]['request']->getBody(), true);
    $offRetryPayload = json_decode((string) $history[4]['request']->getBody(), true);
    $streamPayload = json_decode((string) $history[5]['request']->getBody(), true);

    expect($lowPayload['model'])->toBe('lmstudio-community/Qwen3.8-27B-GGUF')
        ->and($lowPayload['stream'])->toBeFalse()
        ->and($lowPayload['reasoning_effort'])->toBe('low');

    expect($medPayload['reasoning_effort'])->toBe('medium');

    expect($highPayload['reasoning_effort'])->toBe('xhigh')
        ->and($highPayload['stream'])->toBeFalse()
        ->and($highPayload['tools'])->toHaveCount(1)
        ->and($highPayload['tool_choice'])->toBe('auto')
        ->and($highPayload['messages'][0]['content'][0]['type'])->toBe('text')
        ->and($highPayload['messages'][0]['content'][1])->toBe([
            'type' => 'image_url',
            'image_url' => ['url' => 'data:image/png;base64,iVBORw0KGgo='],
        ]);

    expect(array_key_exists('reasoning_effort', $offRetryPayload))->toBeFalse()
        ->and($offRetryPayload['messages'][0]['content'])->toContain('/no_think');

    expect($streamPayload['stream'])->toBeTrue()
        ->and($streamPayload['reasoning_effort'])->toBe('xhigh')
        ->and($streamPayload['tools'])->toHaveCount(1);
});

test('detectModelCapabilities returns backend=unsloth and dynamically reflects supports_tools true and false from /api/inference/status', function () {
    // Case A: supports_tools = true
    $toolsEnabledClient = usOnlyMockedClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => true],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_tools' => true,
            'is_vision' => false,
            'supports_reasoning' => true,
            'context_length' => 65536,
        ])),
    ]);

    $capsTrue = $toolsEnabledClient->detectModelCapabilities('lmstudio-community/Qwen3.8-27B-GGUF', true);
    expect($capsTrue['backend'])->toBe('unsloth')
        ->and($capsTrue['detected'])->toBeTrue()
        ->and($capsTrue['source'])->toBe('engine_status')
        ->and($capsTrue['supports_tools'])->toBeTrue()
        ->and($capsTrue['supports_reasoning'])->toBeTrue()
        ->and($capsTrue['context_length'])->toBe(65536);

    // Case B: supports_tools = false (same model slug, live runtime reports false)
    $toolsDisabledClient = usOnlyMockedClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list',
            'data' => [
                ['id' => 'lmstudio-community/Qwen3.8-27B-GGUF', 'loaded' => true],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'load_in_flight' => false,
            'active_model' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'loaded' => ['lmstudio-community/Qwen3.8-27B-GGUF'],
            'supports_tools' => false,
            'is_vision' => true,
            'supports_reasoning' => false,
            'context_length' => 32768,
        ])),
    ]);

    $capsFalse = $toolsDisabledClient->detectModelCapabilities('lmstudio-community/Qwen3.8-27B-GGUF', true);
    expect($capsFalse['backend'])->toBe('unsloth')
        ->and($capsFalse['detected'])->toBeTrue()
        ->and($capsFalse['source'])->toBe('engine_status')
        ->and($capsFalse['supports_tools'])->toBeFalse()
        ->and($capsFalse['supports_vision'])->toBeTrue()
        ->and($capsFalse['supports_reasoning'])->toBeFalse()
        ->and($capsFalse['context_length'])->toBe(32768);
});

test('fail-closed error modes handle ConnectException, HTTP 500, empty catalog, unreachable operations, and external host policy', function () {
    $dummyReq = new Psr7Request('GET', 'http://192.168.1.160:8888/v1/models');

    // 1. ConnectException -> healthCheck() returns online: false, backend: 'unsloth', clear error
    $connClient = usOnlyMockedClient([
        new ConnectException('Connection refused to 192.168.1.160:8888', $dummyReq),
        new ConnectException('Connection refused to 192.168.1.160:8888', $dummyReq),
        new ConnectException('Connection refused to 192.168.1.160:8888', $dummyReq),
    ]);
    $connHealth = $connClient->healthCheck();
    expect($connHealth['online'])->toBeFalse()
        ->and($connHealth['backend'])->toBe('unsloth')
        ->and($connHealth['error'])->toContain('Connection refused');

    // 2. HTTP 500 -> healthCheck() returns online: false, backend: 'unsloth', clear error
    $http500Client = usOnlyMockedClient([
        new Response(500, [], 'Internal Server Error'),
        new Response(500, [], 'Internal Server Error'),
        new Response(500, [], 'Internal Server Error'),
    ]);
    $http500Health = $http500Client->healthCheck();
    expect($http500Health['online'])->toBeFalse()
        ->and($http500Health['backend'])->toBe('unsloth')
        ->and($http500Health['error'])->not->toBeEmpty();

    // 3. Empty model catalog -> healthCheck() returns online: false, backend: 'unsloth', clear error
    $emptyClient = usOnlyMockedClient([
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['object' => 'list', 'data' => []])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['load_in_flight' => false, 'loaded' => []])),
    ]);
    $emptyHealth = $emptyClient->healthCheck();
    expect($emptyHealth['online'])->toBeFalse()
        ->and($emptyHealth['backend'])->toBe('unsloth')
        ->and($emptyHealth['models_count'])->toBe(0)
        ->and($emptyHealth['error'])->not->toBeEmpty();

    // 4. chat(), streamChat(), loadModel(), and unloadModel() throw RuntimeException when unreachable
    $unreachableChat = usOnlyMockedClient([
        new ConnectException('Connection timed out', new Psr7Request('POST', 'http://192.168.1.160:8888/v1/chat/completions')),
    ]);
    expect(fn () => $unreachableChat->chat([['role' => 'user', 'content' => 'Hi']]))
        ->toThrow(\RuntimeException::class, 'Connection timed out');

    $unreachableStream = usOnlyMockedClient([
        new ConnectException('Stream connection refused', new Psr7Request('POST', 'http://192.168.1.160:8888/v1/chat/completions')),
    ]);
    expect(fn () => $unreachableStream->streamChat([['role' => 'user', 'content' => 'Hi']]))
        ->toThrow(\RuntimeException::class, 'Stream connection refused');

    $unreachableLoad = usOnlyMockedClient([
        new ConnectException('Connection refused', $dummyReq),
        new ConnectException('Connection refused', $dummyReq),
        new ConnectException('Connection refused', $dummyReq),
        new ConnectException('Load endpoint unreachable', new Psr7Request('POST', 'http://192.168.1.160:8888/api/inference/load')),
    ]);
    expect(fn () => $unreachableLoad->loadModel('lmstudio-community/Qwen3.8-27B-GGUF'))
        ->toThrow(\RuntimeException::class, 'Load endpoint unreachable');

    $unreachableUnload = usOnlyMockedClient([
        new ConnectException('Unload endpoint unreachable', new Psr7Request('POST', 'http://192.168.1.160:8888/api/inference/unload')),
    ]);
    expect(fn () => $unreachableUnload->unloadModel('lmstudio-community/Qwen3.8-27B-GGUF'))
        ->toThrow(\RuntimeException::class, 'Unload endpoint unreachable');

    // 5. External non-RFC1918 host fails closed when UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false
    config()->set('services.unsloth.allow_external_provider', false);
    $externalClient = new UnslothClient(
        null,
        'https://api.external-ai-provider.example.com',
        'https://api.external-ai-provider.example.com/v1'
    );

    expect($externalClient->isEndpointAllowed())->toBeFalse();
    expect(fn () => $externalClient->listLlmModels(true))
        ->toThrow(\RuntimeException::class, 'External AI provider endpoint is blocked');
    expect(fn () => $externalClient->chat([['role' => 'user', 'content' => 'Hi']]))
        ->toThrow(\RuntimeException::class, 'External AI provider endpoint is blocked');
    expect(fn () => $externalClient->streamChat([['role' => 'user', 'content' => 'Hi']]))
        ->toThrow(\RuntimeException::class, 'External AI provider endpoint is blocked');
    expect(fn () => $externalClient->loadModel('lmstudio-community/Qwen3.8-27B-GGUF'))
        ->toThrow(\RuntimeException::class, 'External AI provider endpoint is blocked');
    expect(fn () => $externalClient->unloadModel('lmstudio-community/Qwen3.8-27B-GGUF'))
        ->toThrow(\RuntimeException::class, 'External AI provider endpoint is blocked');

    $extHealth = $externalClient->healthCheck();
    expect($extHealth['online'])->toBeFalse()
        ->and($extHealth['backend'])->toBe('unsloth')
        ->and($extHealth['error'])->toContain('External AI provider endpoint is blocked');
});

test('production AI mutation defaults remain strictly disabled for stage 4b spare parts pilot', function () {
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse()
        ->and(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled')
        ->and(config('ai_mutations.allowed_modules'))->toBe(['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash']);
});
