<?php

use App\Models\Role;
use App\Models\User;
use App\Services\LMStudioService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeDiscoveryMockLmStudio(
    array $responses,
    array &$history = [],
    bool $queryV0 = true,
    string $defaultModel = 'qwen/qwen4-35b-a3b'
): LMStudioService {
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);

    if (app()->bound(LMStudioService::class)) {
        $service = app(LMStudioService::class);
        $service->setClient($client);
        $service->setQueryV0Catalog($queryV0);
        $service->setDefaultModel($defaultModel);
        $service->setLmsCommandRunner(null);
        return $service;
    }

    $service = new LMStudioService($client, 'http://192.168.1.160:1234', $defaultModel);
    $service->setQueryV0Catalog($queryV0);
    app()->instance(LMStudioService::class, $service);

    return $service;
}

function makeV0CatalogResponse(array $entries): PsrResponse
{
    return new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'object' => 'list',
        'data' => $entries,
    ]));
}

function makeV1ListResponse(array $ids): PsrResponse
{
    return new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
        'object' => 'list',
        'data' => array_map(fn (string $id): array => [
            'id' => $id,
            'object' => 'model',
            'owned_by' => 'organization_owner',
        ], $ids),
    ]));
}

test('parses lms ls --json via injected CLI runner and strictly excludes all embedding models', function () {
    $recordedCalls = [];
    $lm = makeDiscoveryMockLmStudio([
        new ConnectException('Offline HTTP', new PsrRequest('GET', 'http://192.168.1.160:1234/api/v0/models')),
        new ConnectException('Offline HTTP', new PsrRequest('GET', 'http://192.168.1.160:1234/v1/models')),
    ]);

    $lm->setLmsCommandRunner(function (array $args, string $binary) use (&$recordedCalls): array {
        $recordedCalls[] = ['args' => $args, 'binary' => $binary];

        if ($args === ['ls', '--json']) {
            return [
                'exit_code' => 0,
                'stdout' => json_encode([
                    [
                        'modelKey' => 'qwen/qwen4-35b-a3b',
                        'type' => 'vlm',
                        'arch' => 'qwen4exp',
                        'paramsString' => '35B',
                        'quantization' => ['name' => 'Q4_K_M'],
                        'maxContextLength' => 1048576,
                        'loadedContextLength' => 123904,
                        'state' => 'loaded',
                        'publisher' => 'qwen',
                    ],
                    [
                        'modelKey' => 'qwen/qwen3.8-27b',
                        'type' => 'llm',
                        'arch' => 'qwen35',
                        'paramsString' => '27B',
                        'quantization' => 'Q4_K_M',
                        'maxContextLength' => 262144,
                        'state' => 'not-loaded',
                        'publisher' => 'qwen',
                    ],
                    [
                        'modelKey' => 'text-embedding-nomic-embed-text-v1.5',
                        'type' => 'embeddings',
                        'arch' => 'nomic-bert',
                        'maxContextLength' => 8192,
                        'state' => 'loaded',
                    ],
                    [
                        'modelKey' => 'BAAI/bge-large-en-v1.5',
                        'type' => 'embedding',
                        'arch' => 'bert',
                        'maxContextLength' => 512,
                        'state' => 'not-loaded',
                    ],
                    [
                        'modelKey' => 'intfloat/e5-large-v2',
                        'type' => 'llm',
                        'arch' => 'bert',
                        'maxContextLength' => 512,
                        'state' => 'not-loaded',
                    ],
                    [
                        'modelKey' => 'BAAI/bge-reranker-large',
                        'type' => 'rerank',
                        'maxContextLength' => 512,
                        'state' => 'not-loaded',
                    ],
                ]),
            ];
        }

        return ['exit_code' => 1, 'stdout' => ''];
    });

    $res = $lm->listModels();

    expect($recordedCalls)->toHaveCount(1);
    expect($recordedCalls[0]['args'])->toBe(['ls', '--json']);
    expect($res['lmstudio_online'])->toBeFalse();
    expect($res['source'])->toBe('cli');
    expect($res['default_model'])->toBe('qwen/qwen4-35b-a3b');

    $ids = array_column($res['models'], 'id');
    expect($ids)->toBe(['qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b']);
    expect($res['excluded_embedding_ids'])->toContain(
        'text-embedding-nomic-embed-text-v1.5',
        'BAAI/bge-large-en-v1.5',
        'intfloat/e5-large-v2',
        'BAAI/bge-reranker-large'
    );

    $qwen4 = $res['models'][0];
    expect($qwen4['slug'])->toBe('qwen4-35b-a3b');
    expect($qwen4['state'])->toBe('loaded');
    expect($qwen4['is_loaded'])->toBeTrue();
    expect($qwen4['type'])->toBe('vlm');
    expect($qwen4['is_embedding'])->toBeFalse();
    expect($qwen4['context_length'])->toBe(123904);
    expect($qwen4['max_context_length'])->toBe(1048576);
    expect($qwen4['quantization'])->toBe('Q4_K_M');

    $qwen38 = $res['models'][1];
    expect($qwen38['slug'])->toBe('qwen3.8-27b');
    expect($qwen38['state'])->toBe('not-loaded');
    expect($qwen38['is_loaded'])->toBeFalse();
    expect($qwen38['type'])->toBe('llm');
    expect($qwen38['is_embedding'])->toBeFalse();

    // Opt-in includeEmbeddings still surfaces them flagged is_embedding = true
    $withEmbeddings = $lm->listModels(true);
    $allIds = array_column($withEmbeddings['models'], 'id');
    expect($allIds)->toContain(
        'qwen/qwen4-35b-a3b',
        'text-embedding-nomic-embed-text-v1.5',
        'BAAI/bge-large-en-v1.5',
        'intfloat/e5-large-v2'
    );
});

test('falls back to lms ls plain-text table parser and rejects EMBEDDING section rows', function () {
    $recordedCalls = [];
    $lm = makeDiscoveryMockLmStudio([
        new ConnectException('Offline HTTP', new PsrRequest('GET', 'http://192.168.1.160:1234/api/v0/models')),
        new ConnectException('Offline HTTP', new PsrRequest('GET', 'http://192.168.1.160:1234/v1/models')),
    ]);

    $lmsTableStdout = <<<'TXT'
You have 6 models, taking up 39.2 GB of disk space.

LLM                           PARAMS   ARCH       QUANT    SIZE      CTX     STATE
✓ qwen/qwen4-35b-a3b          35B      qwen4exp   Q4_K_M   20.4 GB   128k    loaded
  qwen/qwen3.8-27b            27B      qwen35     Q4_K_M   16.2 GB   262144  not-loaded

VLM                           PARAMS   ARCH       QUANT    SIZE      CTX     STATE
  qwen/qwen2.5-vl-7b          7B       qwen2vl    Q4_K_M   4.8 GB    32k     not-loaded

EMBEDDING                                PARAMS   ARCH         QUANT   SIZE     CTX
  text-embedding-nomic-embed-text-v1.5   137M     nomic-bert   Q8_0    146 MB   8192
  bge-large                              335M     bert         FP16    670 MB   512
  e5-large                               335M     bert         FP16    670 MB   512
TXT;

    $lm->setLmsCommandRunner(function (array $args) use (&$recordedCalls, $lmsTableStdout) {
        $recordedCalls[] = $args;
        if ($args === ['ls', '--json']) {
            return ['exit_code' => 1, 'stdout' => 'unknown flag --json'];
        }
        if ($args === ['ls']) {
            return $lmsTableStdout;
        }
        return null;
    });

    $res = $lm->listModels();

    expect($recordedCalls)->toBe([['ls', '--json'], ['ls']]);
    expect($res['source'])->toBe('cli');

    $ids = array_column($res['models'], 'id');
    expect($ids)->toContain('qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b', 'qwen/qwen2.5-vl-7b');
    expect($ids)->not->toContain('text-embedding-nomic-embed-text-v1.5');
    expect($ids)->not->toContain('bge-large');
    expect($ids)->not->toContain('e5-large');
    expect($res['excluded_embedding_ids'])->toContain(
        'text-embedding-nomic-embed-text-v1.5',
        'bge-large',
        'e5-large'
    );

    $byId = collect($res['models'])->keyBy('id');
    expect($byId['qwen/qwen4-35b-a3b']['is_loaded'])->toBeTrue();
    expect($byId['qwen/qwen4-35b-a3b']['state'])->toBe('loaded');
    expect($byId['qwen/qwen4-35b-a3b']['quantization'])->toBe('Q4_K_M');
    expect($byId['qwen/qwen4-35b-a3b']['max_context_length'])->toBe(128 * 1024);

    expect($byId['qwen/qwen3.8-27b']['is_loaded'])->toBeFalse();
    expect($byId['qwen/qwen3.8-27b']['state'])->toBe('not-loaded');
    expect($byId['qwen/qwen3.8-27b']['max_context_length'])->toBe(262144);

    expect($byId['qwen/qwen2.5-vl-7b']['type'])->toBe('vlm');
    expect($byId['qwen/qwen2.5-vl-7b']['max_context_length'])->toBe(32 * 1024);
});

test('merges HTTP /api/v0/models and /v1/models catalogs with loaded state and excludes all embeddings', function () {
    $history = [];
    $lm = makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            [
                'id' => 'qwen/qwen4-35b-a3b',
                'type' => 'vlm',
                'state' => 'loaded',
                'arch' => 'qwen4exp',
                'quantization' => 'Q4_K_M',
                'max_context_length' => 1048576,
                'loaded_context_length' => 123904,
            ],
            [
                'id' => 'qwen/qwen3.8-27b',
                'type' => 'vlm',
                'state' => 'not-loaded',
                'arch' => 'qwen35',
                'quantization' => 'Q4_K_M',
                'max_context_length' => 262144,
            ],
            [
                'id' => 'text-embedding-nomic-embed-text-v1.5',
                'type' => 'embeddings',
                'state' => 'loaded',
                'arch' => 'nomic-bert',
                'max_context_length' => 8192,
            ],
            [
                'id' => 'custom/semantic-embed-v2',
                'type' => 'embeddings',
                'state' => 'not-loaded',
            ],
        ]),
        makeV1ListResponse([
            'qwen/qwen4-35b-a3b',
            'deepseek/deepseek-r1-distill-qwen-32b',
            'text-embedding-nomic-embed-text-v1.5',
            'my-local-embed-model',
        ]),
    ], $history, true);

    $res = $lm->listModels();

    expect($history)->toHaveCount(2);
    expect((string) $history[0]['request']->getUri())->toBe('http://192.168.1.160:1234/api/v0/models');
    expect((string) $history[1]['request']->getUri())->toBe('http://192.168.1.160:1234/v1/models');

    expect($res['lmstudio_online'])->toBeTrue();
    expect($res['source'])->toBe('live');
    expect($res['default_model'])->toBe('qwen/qwen4-35b-a3b');

    $ids = array_column($res['models'], 'id');
    expect($ids)->toBe([
        'qwen/qwen4-35b-a3b',
        'deepseek/deepseek-r1-distill-qwen-32b',
        'qwen/qwen3.8-27b',
    ]);
    expect($res['excluded_embedding_ids'])->toContain(
        'text-embedding-nomic-embed-text-v1.5',
        'custom/semantic-embed-v2',
        'my-local-embed-model'
    );

    $qwen4 = $res['models'][0];
    expect($qwen4['is_default'])->toBeTrue();
    expect($qwen4['is_loaded'])->toBeTrue();
    expect($qwen4['state'])->toBe('loaded');
    expect($qwen4['type'])->toBe('vlm');
    expect($qwen4['context_length'])->toBe(123904);

    $qwen38 = $res['models'][2];
    expect($qwen38['is_loaded'])->toBeFalse();
    expect($qwen38['state'])->toBe('not-loaded');
    expect($qwen38['max_context_length'])->toBe(262144);
});

test('GET /api/ai/models returns qwen/qwen4-35b-a3b metadata, confidential masking, display_label for permitted users, and zero embeddings', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            [
                'id' => 'qwen/qwen4-35b-a3b',
                'type' => 'vlm',
                'state' => 'loaded',
                'quantization' => 'Q4_K_M',
                'max_context_length' => 1048576,
                'loaded_context_length' => 123904,
            ],
            [
                'id' => 'qwen/qwen3.8-27b',
                'type' => 'llm',
                'state' => 'not-loaded',
                'quantization' => 'Q4_K_M',
                'max_context_length' => 262144,
            ],
            [
                'id' => 'text-embedding-nomic-embed-text-v1.5',
                'type' => 'embeddings',
                'state' => 'loaded',
            ],
            [
                'id' => 'bge-large',
                'type' => 'embedding',
                'state' => 'not-loaded',
            ],
        ]),
        makeV1ListResponse([
            'qwen/qwen4-35b-a3b',
            'text-embedding-nomic-embed-text-v1.5',
        ]),
    ]);

    $res = $this->getJson('/api/ai/models?refresh=1');
    $res->assertOk()
        ->assertJsonPath('default_model', 'qwen/qwen4-35b-a3b')
        ->assertJsonPath('can_select_model', true)
        ->assertJsonPath('lmstudio_online', true)
        ->assertJsonPath('source', 'live')
        ->assertJsonPath('refreshed', true);

    $models = $res->json('models');
    $ids = array_column($models, 'id');
    expect($ids)->toBe(['qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b']);
    expect($ids)->not->toContain('text-embedding-nomic-embed-text-v1.5', 'bge-large');

    // Index 0: qwen/qwen4-35b-a3b with masked confidential name/tag + readable selector display_label
    $first = $models[0];
    expect($first['id'])->toBe('qwen/qwen4-35b-a3b');
    expect($first['slug'])->toBe('qwen4-35b-a3b');
    expect($first['model_key'])->toBe('qwen4-35b-a3b');
    expect($first['display_label'])->toBe('qwen4-35b-a3b');
    expect($first['name'])->toBe('Jupiter AI Assistant');
    expect($first['tag'])->toBe('Default');
    expect($first['provider'])->toBe('internal');
    expect($first['owned_by'])->toBe('jupiter');
    expect($first['state'])->toBe('loaded');
    expect($first['is_loaded'])->toBeTrue();
    expect($first['model_type'])->toBe('vlm');
    expect($first['is_embedding'])->toBeFalse();
    expect($first['context_length'])->toBe(123904);
    expect($first['quantization'])->toBe('Q4_K_M');

    // Index 1: qwen/qwen3.8-27b
    $second = $models[1];
    expect($second['id'])->toBe('qwen/qwen3.8-27b');
    expect($second['slug'])->toBe('qwen3.8-27b');
    expect($second['display_label'])->toBe('qwen3.8-27b');
    expect($second['name'])->toBe('Jupiter AI Model 1');
    expect($second['tag'])->toBe('Reasoning');
    expect($second['state'])->toBe('not-loaded');
    expect($second['is_loaded'])->toBeFalse();
    expect($second['model_type'])->toBe('llm');

    // Locked / non-selector user receives masked display_label ('Jupiter AI Assistant')
    $lockedRole = Role::create([
        'name' => 'Locked Operator',
        'is_super_admin' => false,
        'permissions' => ['charges.view'],
    ]);
    $lockedUser = User::factory()->create([
        'role_id' => $lockedRole->id,
        'is_active' => true,
        'can_select_ai_model' => false,
        'default_ai_model' => 'qwen/qwen4-35b-a3b',
    ]);
    Sanctum::actingAs($lockedUser);

    makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            ['id' => 'qwen/qwen4-35b-a3b', 'type' => 'llm', 'state' => 'loaded'],
        ]),
        makeV1ListResponse(['qwen/qwen4-35b-a3b']),
    ]);

    $lockedRes = $this->getJson('/api/ai/models')->assertOk();
    $lockedRes->assertJsonPath('can_select_model', false);
    $lockedRes->assertJsonPath('models.0.id', 'qwen/qwen4-35b-a3b');
    $lockedRes->assertJsonPath('models.0.name', 'Jupiter AI Assistant');
    $lockedRes->assertJsonPath('models.0.display_label', 'Jupiter AI Assistant');
    $lockedRes->assertJsonPath('models.0.tag', 'Default');
});

test('resolves bare slug aliases to canonical LM Studio IDs and rejects manual embedding model requests', function () {
    $lm = makeDiscoveryMockLmStudio([]);

    expect($lm->resolveModelIdAlias('qwen4-35b-a3b'))->toBe('qwen/qwen4-35b-a3b');
    expect($lm->resolveModelIdAlias('qwen3.8-27b'))->toBe('qwen/qwen3.8-27b');
    expect($lm->resolveModelIdAlias('custom-coder-32b', ['acme/custom-coder-32b']))->toBe('acme/custom-coder-32b');

    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    // 1. Bare slug "qwen4-35b-a3b" in /api/ai/chat resolves to "qwen/qwen4-35b-a3b" in outgoing payload
    $history = [];
    makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            ['id' => 'qwen/qwen4-35b-a3b', 'type' => 'vlm', 'state' => 'loaded'],
            ['id' => 'text-embedding-nomic-embed-text-v1.5', 'type' => 'embeddings', 'state' => 'loaded'],
        ]),
        makeV1ListResponse(['qwen/qwen4-35b-a3b', 'text-embedding-nomic-embed-text-v1.5']),
        new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-alias',
            'object' => 'chat.completion',
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => 'TVA à Dakhla est 0% (Exonéré).',
                    'reasoning_content' => 'Dakhla exempt.',
                ],
                'finish_reason' => 'stop',
            ]],
        ])),
    ], $history);

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Quel est le taux de TVA à Dakhla ?',
        'model' => 'qwen4-35b-a3b',
        'locale' => 'fr',
    ]);
    $chatRes->assertOk()
        ->assertJsonPath('model', 'qwen/qwen4-35b-a3b');

    // Verify outgoing chat completion payload used canonical ID qwen/qwen4-35b-a3b
    expect($history)->toHaveCount(3);
    $outgoingPayload = json_decode((string) $history[2]['request']->getBody(), true);
    expect($outgoingPayload['model'])->toBe('qwen/qwen4-35b-a3b');

    // 1b. Bare slug "qwen4-35b-a3b" in /api/ai/chat/stream also resolves to "qwen/qwen4-35b-a3b"
    $streamHistory = [];
    $ssePayload = "data: " . json_encode([
        'model' => 'qwen/qwen4-35b-a3b',
        'choices' => [['index' => 0, 'delta' => ['content' => 'Dakhla TVA is 0% (Exonéré).']]],
    ]) . "\n\n"
        . "data: " . json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [['index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop']],
        ]) . "\n\n"
        . "data: [DONE]\n\n";

    makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            ['id' => 'qwen/qwen4-35b-a3b', 'type' => 'vlm', 'state' => 'loaded'],
        ]),
        makeV1ListResponse(['qwen/qwen4-35b-a3b']),
        new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $ssePayload),
    ], $streamHistory);

    $streamRes = $this->post('/api/ai/chat/stream', [
        'message' => 'What is the TVA rate in Dakhla?',
        'model' => 'qwen4-35b-a3b',
        'locale' => 'en',
    ]);
    $streamRes->assertStatus(200);
    $rawStream = $streamRes->streamedContent();
    expect($rawStream)->toContain('"model":"qwen/qwen4-35b-a3b"');
    expect($streamHistory)->toHaveCount(3);
    $streamOutgoingPayload = json_decode((string) $streamHistory[2]['request']->getBody(), true);
    expect($streamOutgoingPayload['model'])->toBe('qwen/qwen4-35b-a3b');

    // 2. Manual requests targeting embedding models are rejected cleanly with 422 before completion call
    foreach (['text-embedding-nomic-embed-text-v1.5', 'bge-large', 'e5-large'] as $embeddingId) {
        $rejectHistory = [];
        makeDiscoveryMockLmStudio([
            makeV0CatalogResponse([
                ['id' => 'qwen/qwen4-35b-a3b', 'type' => 'vlm', 'state' => 'loaded'],
                ['id' => $embeddingId, 'type' => 'embeddings', 'state' => 'loaded'],
            ]),
            makeV1ListResponse(['qwen/qwen4-35b-a3b', $embeddingId]),
        ], $rejectHistory);

        $this->postJson('/api/ai/chat', [
            'message' => 'Hello',
            'model' => $embeddingId,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'embedding_model_not_supported');

        expect($rejectHistory)->toHaveCount(2);

        $streamRejectHistory = [];
        makeDiscoveryMockLmStudio([
            makeV0CatalogResponse([
                ['id' => 'qwen/qwen4-35b-a3b', 'type' => 'vlm', 'state' => 'loaded'],
                ['id' => $embeddingId, 'type' => 'embeddings', 'state' => 'loaded'],
            ]),
            makeV1ListResponse(['qwen/qwen4-35b-a3b', $embeddingId]),
        ], $streamRejectHistory);

        $this->postJson('/api/ai/chat/stream', [
            'message' => 'Hello',
            'model' => $embeddingId,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'embedding_model_not_supported');

        expect($streamRejectHistory)->toHaveCount(2);
    }
});

test('RoleController::index and UserManagementController::index expose qwen/qwen4-35b-a3b in all_ai_models and exclude embeddings', function () {
    $admin = $this->createAdminUser();
    Sanctum::actingAs($admin);

    makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            [
                'id' => 'qwen/qwen4-35b-a3b',
                'type' => 'vlm',
                'state' => 'loaded',
                'quantization' => 'Q4_K_M',
                'loaded_context_length' => 123904,
            ],
            [
                'id' => 'qwen/qwen3.8-27b',
                'type' => 'llm',
                'state' => 'not-loaded',
            ],
            [
                'id' => 'acme/dynamic-live-llm-70b',
                'type' => 'llm',
                'state' => 'not-loaded',
            ],
            [
                'id' => 'text-embedding-nomic-embed-text-v1.5',
                'type' => 'embeddings',
                'state' => 'loaded',
            ],
            [
                'id' => 'bge-large',
                'type' => 'embedding',
                'state' => 'not-loaded',
            ],
        ]),
        makeV1ListResponse([
            'qwen/qwen4-35b-a3b',
            'text-embedding-nomic-embed-text-v1.5',
        ]),
    ]);

    $rolesRes = $this->getJson('/api/admin/roles')->assertOk();
    $roleAiModels = $rolesRes->json('all_ai_models');
    $roleIds = array_column($roleAiModels, 'id');

    expect($roleIds)->toContain('qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b', 'acme/dynamic-live-llm-70b');
    expect($roleIds)->not->toContain('text-embedding-nomic-embed-text-v1.5', 'bge-large');
    foreach ($roleAiModels as $entry) {
        expect($entry['is_embedding'] ?? false)->toBeFalse();
    }

    // Fresh mock queue for UserManagementController::index()
    makeDiscoveryMockLmStudio([
        makeV0CatalogResponse([
            [
                'id' => 'qwen/qwen4-35b-a3b',
                'type' => 'vlm',
                'state' => 'loaded',
                'quantization' => 'Q4_K_M',
                'loaded_context_length' => 123904,
            ],
            [
                'id' => 'qwen/qwen3.8-27b',
                'type' => 'llm',
                'state' => 'not-loaded',
            ],
            [
                'id' => 'text-embedding-nomic-embed-text-v1.5',
                'type' => 'embeddings',
                'state' => 'loaded',
            ],
            [
                'id' => 'e5-large',
                'type' => 'embeddings',
                'state' => 'not-loaded',
            ],
        ]),
        makeV1ListResponse(['qwen/qwen4-35b-a3b']),
    ]);

    $usersRes = $this->getJson('/api/admin/users')->assertOk();
    $userAiModels = $usersRes->json('all_ai_models');
    $userIds = array_column($userAiModels, 'id');

    expect($userIds)->toContain('qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b');
    expect($userIds)->not->toContain('text-embedding-nomic-embed-text-v1.5', 'e5-large');
    foreach ($userAiModels as $entry) {
        expect($entry['is_embedding'] ?? false)->toBeFalse();
    }

    // Role & User creation resolve bare alias and reject embedding models with 422
    $this->postJson('/api/admin/roles', [
        'name' => 'Embedding Test Role',
        'permissions' => ['charges.view'],
        'default_ai_model' => 'text-embedding-nomic-embed-text-v1.5',
    ])->assertStatus(422);

    $createdRole = $this->postJson('/api/admin/roles', [
        'name' => 'Qwen4 Operator',
        'permissions' => ['charges.view', 'ai.select_model'],
        'default_ai_model' => 'qwen4-35b-a3b',
        'allowed_ai_models' => ['qwen4-35b-a3b', 'qwen3.8-27b'],
    ])->assertStatus(201);

    expect($createdRole->json('role.default_ai_model'))->toBe('qwen/qwen4-35b-a3b');
    expect($createdRole->json('role.allowed_ai_models'))->toBe(['qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b']);

    $roleId = $createdRole->json('role.id');
    $this->postJson('/api/admin/users', [
        'name' => 'Blocked Embed User',
        'email' => 'embed-reject@example.com',
        'password' => 'password123',
        'role_id' => $roleId,
        'allowed_ai_models' => ['bge-large'],
    ])->assertStatus(422);
});

test('handles pipe-delimited lms ls tables, single-call custom client mode, User::isModelAllowed alias/embedding checks, and offline RoleController fallback', function () {
    $history = [];
    $lm = makeDiscoveryMockLmStudio([
        makeV1ListResponse(['qwen/qwen4-35b-a3b', 'text-embedding-nomic-embed-text-v1.5']),
    ], $history, false);

    $pipeTable = <<<'TXT'
MODEL | TYPE | ARCH | PARAMS | QUANT | MAX CTX | STATE
qwen/qwen4-35b-a3b (loaded) | llm | qwen4exp | 35B | Q4_K_M | 1048576 | loaded
qwen/qwen3.8-27b | llm | qwen35 | 27B | Q4_K_M | 262144 | not-loaded
bge-large | embedding | bert | 335M | FP16 | 512 | not-loaded
e5-large | embeddings | bert | 335M | FP16 | 512 | not-loaded
TXT;

    $lm->setLmsCommandRunner(fn (array $args) => $args === ['ls'] ? $pipeTable : null);

    $res = $lm->listModels();

    // When queryV0=false (default for mocked single-response tests), ONLY /v1/models is requested
    expect($history)->toHaveCount(1);
    expect((string) $history[0]['request']->getUri())->toBe('http://192.168.1.160:1234/v1/models');
    expect(array_column($res['models'], 'id'))->toBe(['qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b']);
    expect($res['excluded_embedding_ids'])->toContain('text-embedding-nomic-embed-text-v1.5', 'bge-large', 'e5-large');

    // User::isModelAllowed enforces embedding exclusion even for Super Admin and matches bare slugs
    $admin = $this->createAdminUser();
    expect($admin->isModelAllowed('qwen4-35b-a3b'))->toBeTrue();
    expect($admin->isModelAllowed('text-embedding-nomic-embed-text-v1.5'))->toBeFalse();
    expect($admin->isModelAllowed('bge-large'))->toBeFalse();

    $role = Role::create([
        'name' => 'Alias Allowed Role',
        'is_super_admin' => false,
        'permissions' => ['ai.select_model'],
        'allowed_ai_models' => ['qwen/qwen4-35b-a3b'],
    ]);
    $user = User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
        'can_select_ai_model' => true,
    ]);
    expect($user->isModelAllowed('qwen4-35b-a3b'))->toBeTrue();
    expect($user->isModelAllowed('qwen/qwen4-35b-a3b'))->toBeTrue();
    expect($user->isModelAllowed('qwen/qwen3.8-27b'))->toBeFalse();
    expect($user->isModelAllowed('e5-large'))->toBeFalse();

    // Offline RoleController::index() safely degrades to static catalog with qwen/qwen4-35b-a3b & zero embeddings
    Sanctum::actingAs($admin);
    makeDiscoveryMockLmStudio([
        new ConnectException('Offline v0', new PsrRequest('GET', 'http://192.168.1.160:1234/api/v0/models')),
        new ConnectException('Offline v1', new PsrRequest('GET', 'http://192.168.1.160:1234/v1/models')),
    ]);
    $offlineRoles = $this->getJson('/api/admin/roles')->assertOk();
    $offlineIds = array_column($offlineRoles->json('all_ai_models'), 'id');
    expect($offlineIds)->toContain('qwen/qwen4-35b-a3b', 'qwen/qwen3.8-27b');
    expect($offlineIds)->not->toContain('text-embedding-nomic-embed-text-v1.5', 'bge-large', 'e5-large');
});
