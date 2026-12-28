<?php

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiToolCall;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\Production;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\User;
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Voice\AiVoiceSttClient;
use App\Services\Ai\Voice\AiVoiceTranscriptNormalizer;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Message\RequestInterface;

uses(RefreshDatabase::class);

const VOICE_TEST_SECRET_TOKEN = 'test-asr-secret-token-9f8e7d6c5b';
const VOICE_TEST_LAN_URL = 'http://192.168.1.160:8890';

/**
 * Isolated temporary staging directory used exclusively by this test suite.
 */
function voiceTestTempDir(): string
{
    return storage_path('framework/testing/ai_voice_tmp_test');
}

/**
 * Isolated fixture directory for test UploadedFile inputs (separate from config('ai_voice.temp_dir')).
 */
function voiceTestUploadsDir(): string
{
    return storage_path('framework/testing/ai_voice_uploads_test');
}

/**
 * Recursively remove a directory and all its contents safely.
 */
function voiceTestRemoveDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = @scandir($dir);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                voiceTestRemoveDirRecursive($path);
            } elseif (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
    }

    @rmdir($dir);
}

/**
 * List all non-dot files currently remaining in the isolated temp directory.
 *
 * @return array<int, string>
 */
function voiceTestListTempFiles(?string $dir = null): array
{
    $target = $dir ?? voiceTestTempDir();
    if (!is_dir($target)) {
        return [];
    }

    $entries = @scandir($target);
    if (!is_array($entries)) {
        return [];
    }

    return array_values(array_filter(
        $entries,
        static fn (string $name): bool => $name !== '.' && $name !== '..' && !str_starts_with($name, '.')
    ));
}

/**
 * Create a user with explicit role permissions and active flag.
 *
 * @param array<int, string> $permissions
 */
function voiceTestRoleUser(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true
): User {
    $role = Role::create([
        'name' => $roleName . ' ' . Str::random(6),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Configure voice ASR settings deterministically for tests (zero real LAN calls).
 */
function voiceTestConfigureEnabled(
    string $asrUrl = VOICE_TEST_LAN_URL,
    string $token = VOICE_TEST_SECRET_TOKEN,
    bool $allowExternal = false,
    int $requestsPerMinute = 60,
    int $maxBytes = 20971520,
    int $maxDurationSeconds = 90
): void {
    config()->set('ai_voice.enabled', true);
    config()->set('ai_voice.asr_url', $asrUrl);
    config()->set('ai_voice.asr_token', $token);
    config()->set('ai_voice.asr_protocol', 'raw');
    config()->set('ai_voice.asr_path', '/transcribe');
    config()->set('ai_voice.health_path', '/health');
    config()->set('ai_voice.allow_external_provider', $allowExternal);
    config()->set('ai_voice.requests_per_minute', $requestsPerMinute);
    config()->set('ai_voice.max_bytes', $maxBytes);
    config()->set('ai_voice.max_duration_seconds', $maxDurationSeconds);
    config()->set('ai_voice.duration_grace_seconds', 2);
    config()->set('ai_voice.health_cache_seconds', 15);
    config()->set('ai_voice.temp_dir', voiceTestTempDir());
}

/**
 * Bind a deterministic Guzzle MockHandler-backed AiVoiceSttClient into Laravel's container
 * and flush cached route controller instances so AiVoiceController receives the mock.
 *
 * @param array<int, Response|Throwable> $responses
 * @param array<int, array<string, mixed>> $history
 * @param array<int, string> $capturedBodies
 */
function voiceTestBindMockSttClient(
    array $responses,
    array &$history = [],
    array &$capturedBodies = []
): AiVoiceSttClient {
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);

    // Capture raw stream payload BEFORE AiVoiceSttClient::transcribe() closes the PSR stream in finally{}
    $stack->push(function (callable $handler) use (&$capturedBodies) {
        return function (RequestInterface $request, array $options) use ($handler, &$capturedBodies) {
            $body = $request->getBody();
            $contents = (string) $body;
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $capturedBodies[] = $contents;

            return $handler($request, $options);
        };
    });

    $stack->push(Middleware::history($history));

    $guzzle = new GuzzleClient([
        'handler' => $stack,
        'http_errors' => false,
    ]);

    $client = new AiVoiceSttClient($guzzle);
    app()->instance(AiVoiceSttClient::class, $client);

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    return $client;
}

/**
 * Generate a valid minimal binary audio payload for the requested container format.
 */
function voiceTestAudioBytes(string $format, int $minBytes = 128): string
{
    $pad = static function (string $prefix, int $target): string {
        $remaining = max(0, $target - strlen($prefix));

        return $prefix . str_repeat("\x00\x01\x02\x03", (int) ceil($remaining / 4));
    };

    return match ($format) {
        // EBML / WebM magic bytes: 1A 45 DF A3
        'webm' => $pad("\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm", $minBytes),

        // OggS container header with OpusHead identification
        'ogg' => $pad("OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01\x13OpusHead\x01\x01\x38\x01\x80\xBB\x00\x00\x00\x00\x00", $minBytes),

        // Valid 16-bit mono 16kHz PCM RIFF/WAVE file
        'wav' => (static function () use ($minBytes): string {
            $dataLen = max(64, $minBytes - 44);
            $riffSize = 36 + $dataLen;
            $header = 'RIFF'
                . pack('V', $riffSize)
                . 'WAVE'
                . 'fmt '
                . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
                . 'data'
                . pack('V', $dataLen);

            return $header . str_repeat("\x00\x00", (int) ceil($dataLen / 2));
        })(),

        // ISO Base Media MP4/M4A ftyp box with M4A brand
        'mp4', 'm4a' => $pad("\x00\x00\x00\x18ftypM4A \x00\x00\x00\x00M4A isomiso2\x00\x00\x00\x08mdat", $minBytes),

        // ID3v2.3 header followed by valid MPEG-1 Layer III frame sync
        'mp3' => $pad("ID3\x03\x00\x00\x00\x00\x00\x00\xFF\xFB\x90\x00", $minBytes),

        default => throw new InvalidArgumentException("Unsupported test audio format: {$format}"),
    };
}

/**
 * Build an UploadedFile backed by exact binary bytes (supporting custom client MIME parameters like ;codecs=opus).
 */
function voiceTestUploadedAudio(string $filename, string $bytes, ?string $mimeType = null): UploadedFile
{
    $uploadsDir = voiceTestUploadsDir();
    if (!is_dir($uploadsDir)) {
        @mkdir($uploadsDir, 0700, true);
    }

    $path = $uploadsDir . DIRECTORY_SEPARATOR . Str::uuid() . '_' . basename($filename);
    file_put_contents($path, $bytes);

    return new UploadedFile(
        $path,
        $filename,
        $mimeType ?? 'application/octet-stream',
        UPLOAD_ERR_OK,
        true
    );
}

/**
 * Assert that a raw JSON response body never leaks internal network, auth, env, or vendor details.
 */
function voiceTestAssertNoInternalLeaks(string $rawBody, string $token = VOICE_TEST_SECRET_TOKEN): void
{
    $lower = strtolower($rawBody);
    // Mask valid random UUID request_id before checking for the 4-digit port '8890'
    // so a random UUID containing '8890' cannot cause a false-positive test flake.
    $bodyWithoutUuid = preg_replace(
        '/"request_id"\s*:\s*"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}"/i',
        '"request_id":"<uuid>"',
        $rawBody
    ) ?? $rawBody;

    expect($rawBody)
        ->not->toContain('192.168.')
        ->not->toContain('192.168.1.160')
        ->not->toContain('127.0.0.1')
        ->not->toContain(':8890')
        ->not->toContain($token)
        ->and($bodyWithoutUuid)
        ->not->toContain('8890')
        ->and($lower)
        ->not->toContain('unsloth')
        ->not->toContain('lmstudio')
        ->not->toContain('ai_voice_');
}

beforeEach(function () {
    Cache::flush();
    voiceTestRemoveDirRecursive(voiceTestTempDir());
    voiceTestRemoveDirRecursive(voiceTestUploadsDir());
    config()->set('ai_voice.temp_dir', voiceTestTempDir());
});

afterEach(function () {
    Cache::flush();
    voiceTestRemoveDirRecursive(voiceTestTempDir());
    voiceTestRemoveDirRecursive(voiceTestUploadsDir());
});

// ─────────────────────────────────────────────────────────────────────────────
// 1. STRICT INVARIANTS GUARD
// ─────────────────────────────────────────────────────────────────────────────

test('1. strict invariants guard: 13 read-only tools, 6 proposal tools, 6 mutation modules, MAX_ROUNDS=6, and phpunit default ai_voice.enabled=false', function () {
    // 1. AiToolRegistry::all() == 13 (all read-only)
    $toolRegistry = app(AiToolRegistry::class);
    $allTools = $toolRegistry->all();
    expect($allTools)->toHaveCount(13)
        ->and(array_keys($allTools))->toEqualCanonicalizing([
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

    foreach ($allTools as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }

    // 2. AiProposalToolRegistry::all() == 6
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->all())->toHaveCount(6)
        ->and(array_keys($proposalRegistry->all()))->toEqualCanonicalizing([
            'propose_spare_part_mutation',
            'propose_charge_mutation',
            'propose_production_mutation',
            'propose_shipping_mutation',
            'propose_data_entry_batch',
            'propose_trash_mutation',
        ]);

    // 3. AiMutationCatalogRegistry::allowedModules() == 6
    expect(AiMutationCatalogRegistry::allowedModules())->toHaveCount(6)
        ->and(AiMutationCatalogRegistry::allowedModules())->toEqualCanonicalizing([
            'spare_parts',
            'charges',
            'production',
            'shippings',
            'data_entry',
            'trash',
        ]);

    // 4. AiAgentOrchestrator::MAX_ROUNDS === 6
    expect(AiAgentOrchestrator::MAX_ROUNDS)->toBe(6);

    // 5. Default phpunit.xml has AI_VOICE_ENABLED=false so tests never touch live LAN
    expect(config('ai_voice.enabled'))->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. CAPABILITIES ENDPOINT (GET /api/ai/voice/capabilities)
// ─────────────────────────────────────────────────────────────────────────────

test('2a. GET /api/ai/voice/capabilities enforces authentication, ai_prompt.view permission, and active user status', function () {
    // 401 unauthenticated
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(401);

    // 403 user without ai_prompt.view
    $noAiPerm = voiceTestRoleUser('ChargesOnly', ['charges.view'], isSuperAdmin: false, isActive: true);
    Sanctum::actingAs($noAiPerm);
    $this->getJson('/api/ai/voice/capabilities')->assertStatus(403);

    // 403 inactive user EVEN WITH ai_prompt.view permission
    $inactiveWithPerm = voiceTestRoleUser('InactiveAiUser', ['ai_prompt.view'], isSuperAdmin: false, isActive: false);
    Sanctum::actingAs($inactiveWithPerm);
    $this->getJson('/api/ai/voice/capabilities')
        ->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'code' => 'permission_denied',
        ]);

    // 403 inactive super admin
    $inactiveAdmin = voiceTestRoleUser('InactiveAdmin', [], isSuperAdmin: true, isActive: false);
    Sanctum::actingAs($inactiveAdmin);
    $this->getJson('/api/ai/voice/capabilities')
        ->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'code' => 'permission_denied',
        ]);
});

test('2b. GET /api/ai/voice/capabilities returns disabled state when AI_VOICE_ENABLED=false without making upstream calls', function () {
    $user = voiceTestRoleUser('AiViewer', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    config()->set('ai_voice.enabled', false);
    $history = [];
    voiceTestBindMockSttClient([], $history);

    $response = $this->getJson('/api/ai/voice/capabilities');
    $response->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'enabled' => false,
            'available' => false,
            'busy' => false,
            'reason' => 'disabled',
            'max_duration_seconds' => (int) config('ai_voice.max_duration_seconds'),
            'max_bytes' => (int) config('ai_voice.max_bytes'),
            'supported_languages' => ['auto', 'ar', 'fr', 'en', 'es'],
        ]);

    expect($history)->toHaveCount(0);
    voiceTestAssertNoInternalLeaks((string) $response->getContent());
});

test('2c. GET /api/ai/voice/capabilities probes /health with X-ASR-Token when enabled and never leaks internal metadata', function () {
    $user = voiceTestRoleUser('AiViewer', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled();
    $history = [];
    voiceTestBindMockSttClient([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'status' => 'ok',
            'model' => 'large-v3-turbo',
            'model_loaded' => true,
            'busy' => false,
            'uptime_s' => 2123.6,
        ])),
    ], $history);

    $response = $this->getJson('/api/ai/voice/capabilities');
    $response->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'enabled' => true,
            'available' => true,
            'busy' => false,
            'reason' => 'ok',
            'max_duration_seconds' => 90,
            'max_bytes' => 20971520,
            'supported_languages' => ['auto', 'ar', 'fr', 'en', 'es'],
        ]);

    // Verify exact GET /health request with X-ASR-Token header
    expect($history)->toHaveCount(1);
    /** @var RequestInterface $req */
    $req = $history[0]['request'];
    expect($req->getMethod())->toBe('GET')
        ->and($req->getUri()->getPath())->toBe('/health')
        ->and($req->getUri()->getQuery())->toBe('')
        ->and($req->getHeaderLine('X-ASR-Token'))->toBe(VOICE_TEST_SECRET_TOKEN);

    // Zero leakage of IP, localhost, token, unsloth, or AI_VOICE_
    voiceTestAssertNoInternalLeaks((string) $response->getContent());

    // Cached second call does NOT hit upstream /health again
    $cachedRes = $this->getJson('/api/ai/voice/capabilities');
    $cachedRes->assertStatus(200)->assertJson(['ok' => true, 'available' => true, 'busy' => false]);
    expect($history)->toHaveCount(1);
});

test('2c2. GET /api/ai/voice/capabilities reports busy=true when /health returns busy and supports refresh=1', function () {
    $user = voiceTestRoleUser('AiViewerBusy', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled();
    $history = [];
    voiceTestBindMockSttClient([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'status' => 'ok',
            'model' => 'large-v3-turbo',
            'model_loaded' => true,
            'busy' => true,
        ])),
    ], $history);

    $res = $this->getJson('/api/ai/voice/capabilities?refresh=1');
    $res->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'enabled' => true,
            'available' => true,
            'busy' => true,
            'reason' => 'busy',
        ]);

    expect($history)->toHaveCount(1);
    voiceTestAssertNoInternalLeaks((string) $res->getContent());
});

test('2d. GET /api/ai/voice/capabilities SSRF guard blocks external non-RFC1918 host when allow_external_provider=false', function () {
    $user = voiceTestRoleUser('AiViewer', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(
        asrUrl: 'https://evil.example.com',
        token: VOICE_TEST_SECRET_TOKEN,
        allowExternal: false
    );

    $history = [];
    voiceTestBindMockSttClient([], $history);

    $response = $this->getJson('/api/ai/voice/capabilities');
    $response->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'enabled' => true,
            'available' => false,
            'busy' => false,
            'reason' => 'not_configured',
        ]);

    expect($history)->toHaveCount(0);
    expect((string) $response->getContent())->not->toContain('evil.example.com');
    voiceTestAssertNoInternalLeaks((string) $response->getContent());
});

test('2e. GET /api/ai/voice/capabilities degrades gracefully when /health fails or times out without leaking internal details', function () {
    $user = voiceTestRoleUser('AiViewer', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled();

    // Case 1: Network ConnectException containing LAN IP, port, token, vendor, and env var
    $history1 = [];
    voiceTestBindMockSttClient([
        new ConnectException(
            'cURL error 28: Connection timed out to http://192.168.1.160:8890/health X-ASR-Token: ' . VOICE_TEST_SECRET_TOKEN . ' AI_VOICE_ASR_URL unsloth',
            new GuzzleRequest('GET', VOICE_TEST_LAN_URL . '/health')
        ),
    ], $history1);

    $timeoutRes = $this->getJson('/api/ai/voice/capabilities?refresh=1');
    $timeoutRes->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'enabled' => true,
            'available' => false,
            'busy' => false,
            'reason' => 'unavailable',
        ]);
    expect($history1)->toHaveCount(1);
    voiceTestAssertNoInternalLeaks((string) $timeoutRes->getContent());
    expect((string) $timeoutRes->getContent())->not->toContain('cURL error');

    // Case 2: Upstream HTTP 500 returning sensitive error payload
    $history2 = [];
    voiceTestBindMockSttClient([
        new Response(500, ['Content-Type' => 'application/json'], (string) json_encode([
            'error' => 'Crash on http://192.168.1.160:8890 with ' . VOICE_TEST_SECRET_TOKEN . ' AI_VOICE_ASR_TOKEN unsloth',
        ])),
    ], $history2);

    $errRes = $this->getJson('/api/ai/voice/capabilities?refresh=1');
    $errRes->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'enabled' => true,
            'available' => false,
            'busy' => false,
            'reason' => 'unavailable',
        ]);
    expect($history2)->toHaveCount(1);
    voiceTestAssertNoInternalLeaks((string) $errRes->getContent());
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. TRANSCRIBE ENDPOINT — AUTH, FEATURE FLAG, CONCURRENCY & RATE LIMITING
// ─────────────────────────────────────────────────────────────────────────────

test('3a. POST /api/ai/voice/transcribe and /api/ai/transcribe enforce auth, ai_prompt.view permission, and active status', function () {
    $endpoints = ['/api/ai/voice/transcribe', '/api/ai/transcribe'];

    // 401 unauthenticated
    foreach ($endpoints as $endpoint) {
        $this->postJson($endpoint)->assertStatus(401);
    }

    // 403 missing ai_prompt.view
    $noPerm = voiceTestRoleUser('NoAiPerm', ['charges.view'], isSuperAdmin: false, isActive: true);
    Sanctum::actingAs($noPerm);
    foreach ($endpoints as $endpoint) {
        $this->postJson($endpoint)->assertStatus(403);
    }

    // 403 inactive user with ai_prompt.view
    $inactive = voiceTestRoleUser('InactiveAi', ['ai_prompt.view'], isSuperAdmin: false, isActive: false);
    Sanctum::actingAs($inactive);
    foreach ($endpoints as $endpoint) {
        $this->postJson($endpoint)
            ->assertStatus(403)
            ->assertJson([
                'ok' => false,
                'code' => 'permission_denied',
            ]);
    }
});

test('3b. POST transcribe returns 503 voice_disabled when disabled and 503 voice_not_configured when empty or external host blocked', function () {
    $user = voiceTestRoleUser('AiVoiceUser', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    $history = [];
    voiceTestBindMockSttClient([], $history);

    // 1. Disabled -> 503 voice_disabled on both endpoints
    config()->set('ai_voice.enabled', false);
    foreach (['/api/ai/voice/transcribe', '/api/ai/transcribe'] as $endpoint) {
        $this->post($endpoint, [
            'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertJson([
                'ok' => false,
                'code' => 'voice_disabled',
            ]);
    }

    // 2. Enabled with empty asr_url -> 503 voice_not_configured
    voiceTestConfigureEnabled(asrUrl: '');
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(503)
        ->assertJson([
            'ok' => false,
            'code' => 'voice_not_configured',
        ]);

    // 3. Enabled with blocked external host (SSRF guard) -> 503 voice_not_configured
    voiceTestConfigureEnabled(asrUrl: 'https://evil.example.com', allowExternal: false);
    $res = $this->post('/api/ai/transcribe', [
        'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
    ], ['Accept' => 'application/json']);

    $res->assertStatus(503)
        ->assertJson([
            'ok' => false,
            'code' => 'voice_not_configured',
        ]);

    expect($history)->toHaveCount(0)
        ->and((string) $res->getContent())->not->toContain('evil.example.com');
});

test('3c. POST transcribe enforces per-user concurrency lock (429 voice_busy) and releases lock reliably after success and failure', function () {
    $user = voiceTestRoleUser('AiVoiceUser', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled();

    $history = [];
    voiceTestBindMockSttClient([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'transcript' => 'Test concurrence OK',
            'detected_language' => 'fr',
            'language_probability' => 0.99,
            'duration_s' => 1.2,
            'latency_s' => 0.08,
            'request_id' => 'req-lock-ok-1',
        ])),
        new Response(500, ['Content-Type' => 'application/json'], (string) json_encode([
            'error' => 'upstream crash',
        ])),
    ], $history);

    $lockKey = "ai_voice_transcribe:user:{$user->id}";
    $heldLock = Cache::lock($lockKey, 60);
    expect($heldLock->get())->toBeTrue();

    try {
        // While lock is held -> 429 voice_busy and zero upstream requests
        $busyRes = $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
            'language' => 'fr-FR',
        ], ['Accept' => 'application/json']);

        $busyRes->assertStatus(429)
            ->assertJson([
                'ok' => false,
                'code' => 'voice_busy',
            ]);
        expect($history)->toHaveCount(0);
    } finally {
        $heldLock->release();
    }

    // After releasing -> request succeeds (200) and controller releases the lock in finally{}
    $okRes = $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
        'language' => 'fr-FR',
    ], ['Accept' => 'application/json']);
    $okRes->assertStatus(200)->assertJson(['ok' => true]);

    $probeAfterSuccess = Cache::lock($lockKey, 60);
    expect($probeAfterSuccess->get())->toBeTrue();
    $probeAfterSuccess->release();

    // Even after an upstream 500 error, controller releases the lock in finally{}
    $errRes = $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
        'language' => 'fr-FR',
    ], ['Accept' => 'application/json']);
    $errRes->assertStatus(503)->assertJson(['ok' => false, 'code' => 'voice_service_unavailable']);

    $probeAfterError = Cache::lock($lockKey, 60);
    expect($probeAfterError->get())->toBeTrue();
    $probeAfterError->release();
});

test('3d. POST transcribe enforces per-user rate limit (requests_per_minute=2 -> 3rd request returns 429)', function () {
    $user = voiceTestRoleUser('RateLimitedVoiceUser', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 2);

    $okPayload = (string) json_encode([
        'transcript' => 'Bonjour Dakhla',
        'detected_language' => 'fr',
        'language_probability' => 0.98,
        'duration_s' => 0.9,
        'latency_s' => 0.04,
    ]);

    $history = [];
    voiceTestBindMockSttClient([
        new Response(200, ['Content-Type' => 'application/json'], $okPayload),
        new Response(200, ['Content-Type' => 'application/json'], $okPayload),
        new Response(200, ['Content-Type' => 'application/json'], $okPayload),
    ], $history);

    // 1st request -> 200
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('c1.wav', voiceTestAudioBytes('wav'), 'audio/wav'),
    ], ['Accept' => 'application/json'])->assertStatus(200);

    // 2nd request (on alias /api/ai/transcribe, sharing ai-voice-transcribe limiter) -> 200
    $this->post('/api/ai/transcribe', [
        'audio' => voiceTestUploadedAudio('c2.wav', voiceTestAudioBytes('wav'), 'audio/wav'),
    ], ['Accept' => 'application/json'])->assertStatus(200);

    // 3rd request -> 429 Too Many Requests (blocked at throttle middleware before hitting ASR)
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('c3.wav', voiceTestAudioBytes('wav'), 'audio/wav'),
    ], ['Accept' => 'application/json'])->assertStatus(429);

    expect($history)->toHaveCount(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. TRANSCRIBE ENDPOINT — STRICT AUDIO VALIDATION & SECURITY
// ─────────────────────────────────────────────────────────────────────────────

test('4a. POST transcribe rejects missing, empty, oversized, excessive-duration, unknown-language, blocked-extension, and disguised payloads with 422', function () {
    $user = voiceTestRoleUser('AudioSecurityTester', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 100, maxBytes: 4096, maxDurationSeconds: 90);

    $history = [];
    voiceTestBindMockSttClient([], $history);

    // 1. Missing audio
    $this->post('/api/ai/voice/transcribe', [], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'empty_audio']);

    // 2. 0-byte audio
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('empty.webm', '', 'audio/webm'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'empty_audio']);

    // 3. Oversized audio (> max_bytes = 4096)
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('big.webm', voiceTestAudioBytes('webm', 5000), 'audio/webm'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'file_too_large']);

    // 4. duration_ms exceeding (max_duration_seconds + 2) * 1000 = 92000
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('long.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
        'duration_ms' => 92001,
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'duration_exceeded']);

    // 5. Unknown language
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
        'language' => 'xx',
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'unsupported_language']);

    // 6. Blocked extensions (even when wrapping valid audio bytes)
    foreach (['evil.php', 'page.html', 'vector.svg', 'archive.zip'] as $blockedName) {
        $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio($blockedName, voiceTestAudioBytes('wav'), 'audio/wav'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'code' => 'invalid_audio']);
    }

    // 7. Disguised dangerous payloads pretending to be .webm or .wav
    $disguisedPayloads = [
        ['fake_html.webm', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', 'audio/webm'],
        ['fake_svg.webm', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><circle r="10"/></svg>', 'audio/webm'],
        ['fake_php.wav', '<?php echo shell_exec($_GET["cmd"]); ?>', 'audio/wav'],
        ['fake_zip.webm', "PK\x03\x04\x14\x00\x00\x00\x08\x00" . str_repeat("\x00", 48), 'audio/webm'],
        ['fake_elf.wav', "\x7FELF\x02\x01\x01\x00" . str_repeat("\x00", 56), 'audio/wav'],
        ['fake_heic.mp4', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00heicmif1" . str_repeat("\x00", 32), 'audio/mp4'],
        ['fake_webp.wav', "RIFF\x24\x00\x00\x00WEBPVP8 " . str_repeat("\x00", 32), 'audio/wav'],
    ];

    foreach ($disguisedPayloads as [$filename, $payload, $mime]) {
        $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio($filename, $payload, $mime),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'code' => 'invalid_audio']);
    }

    // Zero upstream calls made & zero temp files left behind
    expect($history)->toHaveCount(0)
        ->and(voiceTestListTempFiles())->toBeEmpty();
});

test('4a2. POST transcribe enforces duration boundary (accepts 92000ms, rejects server-reported duration > 92000ms and cleans temp file)', function () {
    $user = voiceTestRoleUser('DurationBoundaryTester', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 60, maxDurationSeconds: 90);

    $history = [];
    voiceTestBindMockSttClient([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'transcript' => 'Durée limite exacte.',
            'detected_language' => 'fr',
            'language_probability' => 0.99,
            'duration_s' => 92.0,
            'latency_s' => 0.1,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'transcript' => 'Trop long coté serveur.',
            'detected_language' => 'fr',
            'language_probability' => 0.99,
            'duration_s' => 95.5,
            'latency_s' => 0.1,
        ])),
    ], $history);

    // Exact grace boundary (90 + 2) * 1000 = 92000ms -> accepted (200)
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('exact.wav', voiceTestAudioBytes('wav'), 'audio/wav'),
        'duration_ms' => 92000,
    ], ['Accept' => 'application/json'])
        ->assertStatus(200)
        ->assertJson(['ok' => true, 'duration_ms' => 92000]);

    // Server-detected duration exceeding 92000ms -> rejected (422 duration_exceeded), temp file purged
    $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('server_long.wav', voiceTestAudioBytes('wav'), 'audio/wav'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'code' => 'duration_exceeded']);

    expect($history)->toHaveCount(2)
        ->and(voiceTestListTempFiles())->toBeEmpty();
});

test('4b. POST transcribe accepts valid WebM, Ogg, WAV, MP4/M4A, and MP3 binary headers and forwards exact normalized headers and RAW binary body to /transcribe without query string', function () {
    $user = voiceTestRoleUser('FormatTester', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 60);

    $cases = [
        [
            'format' => 'webm',
            'filename' => 'clip.webm',
            'client_mime' => 'audio/webm;codecs=opus',
            'expected_mime' => 'audio/webm',
            'input_lang' => 'fr-FR',
            'expected_lang' => 'fr',
        ],
        [
            'format' => 'ogg',
            'filename' => 'clip.ogg',
            'client_mime' => 'audio/ogg;codecs=opus',
            'expected_mime' => 'audio/ogg',
            'input_lang' => 'ar-MA',
            'expected_lang' => 'ar',
        ],
        [
            'format' => 'wav',
            'filename' => 'clip.wav',
            'client_mime' => 'audio/wav',
            'expected_mime' => 'audio/wav',
            'input_lang' => 'en-US',
            'expected_lang' => 'en',
        ],
        [
            'format' => 'm4a',
            'filename' => 'clip.m4a',
            'client_mime' => 'audio/mp4',
            'expected_mime' => 'audio/mp4',
            'input_lang' => 'es-ES',
            'expected_lang' => 'es',
        ],
        [
            'format' => 'mp3',
            'filename' => 'clip.mp3',
            'client_mime' => 'audio/mpeg',
            'expected_mime' => 'audio/mpeg',
            'input_lang' => 'auto',
            'expected_lang' => 'auto',
        ],
    ];

    $responses = [];
    foreach ($cases as $idx => $case) {
        $responses[] = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'transcript' => "Sample {$case['format']} transcript",
            'detected_language' => $case['expected_lang'] === 'auto' ? 'fr' : $case['expected_lang'],
            'language_probability' => 0.97,
            'duration_s' => 1.5,
            'latency_s' => 0.06,
            'request_id' => "asr-req-{$idx}",
        ]));
    }

    $history = [];
    $capturedBodies = [];
    voiceTestBindMockSttClient($responses, $history, $capturedBodies);

    foreach ($cases as $idx => $case) {
        $rawBytes = voiceTestAudioBytes($case['format']);
        $res = $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio($case['filename'], $rawBytes, $case['client_mime']),
            'language' => $case['input_lang'],
            'duration_ms' => 1500,
        ], ['Accept' => 'application/json']);

        $res->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'transcript' => "Sample {$case['format']} transcript",
                'text' => "Sample {$case['format']} transcript",
                'request_id' => "asr-req-{$idx}",
            ]);

        /** @var RequestInterface $sentRequest */
        $sentRequest = $history[$idx]['request'];
        expect($sentRequest->getMethod())->toBe('POST')
            ->and($sentRequest->getUri()->getPath())->toBe('/transcribe')
            ->and($sentRequest->getUri()->getQuery())->toBe('')
            ->and($sentRequest->getHeaderLine('Content-Type'))->toBe($case['expected_mime'])
            ->and($sentRequest->getHeaderLine('X-ASR-Token'))->toBe(VOICE_TEST_SECRET_TOKEN)
            ->and($sentRequest->getHeaderLine('X-Language'))->toBe($case['expected_lang'])
            ->and(Str::isUuid($sentRequest->getHeaderLine('X-Request-Id')))->toBeTrue()
            ->and($capturedBodies[$idx])->toBe($rawBytes)
            ->and(str_contains($capturedBodies[$idx], 'multipart/form-data'))->toBeFalse();
    }

    expect($history)->toHaveCount(count($cases))
        ->and(voiceTestListTempFiles())->toBeEmpty();
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. TRANSCRIBE SUCCESS, NORMALIZATION, PRIVACY, CLEANUP & ZERO SIDE-EFFECTS
// ─────────────────────────────────────────────────────────────────────────────

test('5a. happy path on both /api/ai/voice/transcribe and /api/ai/transcribe normalizes FR/AR transcripts, cleans temp files, creates zero DB rows, and logs metadata only (never transcript or audio)', function () {
    $user = voiceTestRoleUser('AiVoiceAnalyst', ['ai_prompt.view', 'charges.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled();

    $rawFrTranscript = "  \xEF\xBB\xBF\x00Montre\tmoi   les charges de  dakhla  en  mad  ht , avec  ice et tva .  ";
    $expectedFrTranscript = 'Montre moi les charges de Dakhla en MAD HT, avec ICE et TVA.';

    $rawArTranscript = "  بغيت نشوف  فواتير  dakhla   بالمبلغ  25000  mad  ht ،  واش  كاين  ice  ؟  ";
    $expectedArTranscript = 'بغيت نشوف فواتير Dakhla بالمبلغ 25000 MAD HT، واش كاين ICE؟';

    $history = [];
    $capturedBodies = [];
    voiceTestBindMockSttClient([
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'transcript' => $rawFrTranscript,
            'detected_language' => 'fr',
            'language_probability' => 0.9912,
            'duration_s' => 2.4,
            'latency_s' => 0.125,
            'request_id' => 'voice-req-fr-001',
        ])),
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'transcript' => $rawArTranscript,
            'detected_language' => 'ar',
            'language_probability' => 0.9645,
            'duration_s' => 3.1,
            'latency_s' => 0.18,
            'request_id' => 'voice-req-ar-002',
        ])),
    ], $history, $capturedBodies);

    $beforeCounts = [
        'ai_conversations' => AiConversation::count(),
        'ai_messages' => AiMessage::count(),
        'ai_tool_calls' => AiToolCall::count(),
        'charges' => Charge::count(),
        'productions' => Production::count(),
        'shippings' => Shipping::count(),
        'audit_logs' => AuditLog::count(),
    ];

    Log::spy();

    $wavBytes = voiceTestAudioBytes('wav', 256);
    $webmBytes = voiceTestAudioBytes('webm', 256);

    // 1. Primary route: POST /api/ai/voice/transcribe (French + ERP acronyms)
    $res1 = $this->post('/api/ai/voice/transcribe', [
        'audio' => voiceTestUploadedAudio('fr_query.wav', $wavBytes, 'audio/wav'),
        'language' => 'fr-FR',
        'duration_ms' => 2400,
    ], ['Accept' => 'application/json']);

    $res1->assertStatus(200)
        ->assertExactJson([
            'ok' => true,
            'transcript' => $expectedFrTranscript,
            'text' => $expectedFrTranscript,
            'detected_language' => 'fr',
            'language_probability' => 0.9912,
            'duration_ms' => 2400,
            'latency_ms' => 125,
            'request_id' => 'voice-req-fr-001',
        ]);

    // Temp dir must be 100% empty immediately after success
    expect(voiceTestListTempFiles())->toBeEmpty();

    // 2. Alias route: POST /api/ai/transcribe (Arabic / Darija + mixed Latin ERP acronyms)
    $res2 = $this->post('/api/ai/transcribe', [
        'audio' => voiceTestUploadedAudio('ar_query.webm', $webmBytes, 'audio/webm'),
        'language' => 'ar-MA',
        'duration_ms' => 3100,
    ], ['Accept' => 'application/json']);

    $res2->assertStatus(200)
        ->assertExactJson([
            'ok' => true,
            'transcript' => $expectedArTranscript,
            'text' => $expectedArTranscript,
            'detected_language' => 'ar',
            'language_probability' => 0.9645,
            'duration_ms' => 3100,
            'latency_ms' => 180,
            'request_id' => 'voice-req-ar-002',
        ]);

    // Temp dir must remain 100% empty
    expect(voiceTestListTempFiles())->toBeEmpty();

    // ZERO side effects: no ai_conversations, ai_messages, ai_tool_calls, or ERP rows created
    expect([
        'ai_conversations' => AiConversation::count(),
        'ai_messages' => AiMessage::count(),
        'ai_tool_calls' => AiToolCall::count(),
        'charges' => Charge::count(),
        'productions' => Production::count(),
        'shippings' => Shipping::count(),
        'audit_logs' => AuditLog::count(),
    ])->toBe($beforeCounts);

    // Privacy: Laravel logs received ONLY metadata-only info entries, NEVER transcript text or audio bytes
    $allowedAuditKeys = [
        'request_id',
        'user_id',
        'size_bytes',
        'mime',
        'duration_ms',
        'requested_language',
        'detected_language',
        'latency_ms',
        'status',
        'error_code',
    ];

    Log::shouldHaveReceived('info')
        ->twice()
        ->withArgs(function (string $message, array $context) use (
            $allowedAuditKeys,
            $expectedFrTranscript,
            $expectedArTranscript,
            $wavBytes,
            $webmBytes
        ): bool {
            expect(array_keys($context))->toEqualCanonicalizing($allowedAuditKeys)
                ->and($context['status'])->toBe('ok')
                ->and($context['error_code'])->toBeNull();

            $serialized = (string) json_encode(['message' => $message, 'context' => $context], JSON_UNESCAPED_UNICODE);

            expect($serialized)
                ->not->toContain('Montre')
                ->not->toContain('Dakhla')
                ->not->toContain('بغيت')
                ->not->toContain('فواتير')
                ->not->toContain($expectedFrTranscript)
                ->not->toContain($expectedArTranscript)
                ->not->toContain('RIFF')
                ->not->toContain(base64_encode($wavBytes))
                ->not->toContain(base64_encode($webmBytes))
                ->not->toContain(VOICE_TEST_SECRET_TOKEN)
                ->not->toContain('192.168.');

            return true;
        });

    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('debug');
});

test('5b. AiVoiceTranscriptNormalizer cleans whitespace/control chars, normalizes standalone ERP acronyms without corrupting substrings or Arabic/Darija text', function () {
    $normalizer = app(AiVoiceTranscriptNormalizer::class);

    // Standalone ERP acronyms normalized while preserving words that merely contain those substrings
    $latinResult = $normalizer->normalize(
        "  madame a vérifié  le prix  ht et  ttc  en  mad  avec tva, ice, onp, wap, fifo à  dakhla (  stock 12.50 kg ) .\r\n\r\n\r\nhtml et price restent intacts . "
    );

    expect($latinResult)->toBe(
        "madame a vérifié le prix HT et TTC en MAD avec TVA, ICE, ONP, WAP, FIFO à Dakhla (stock 12.50 kg).\n\nhtml et price restent intacts."
    );

    // Arabic / Darija script + Arabic comma & question mark preserved cleanly
    $arabicResult = $normalizer->normalize("  \x07شحال مجموع الشحنات ديال  dakhla  هاد الشهر ؟  عافاك عطيني الثمن بـ  mad  ،  شكرا !  ");
    expect($arabicResult)->toBe('شحال مجموع الشحنات ديال Dakhla هاد الشهر؟ عافاك عطيني الثمن بـ MAD، شكرا !');

    // Empty / whitespace-only inputs collapse cleanly
    expect($normalizer->normalize(''))->toBe('')
        ->and($normalizer->normalize("   \t\x00\x1F\r\n  "))->toBe('');
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. UPSTREAM ERROR HANDLING, TEMP CLEANUP ON FAILURE & ZERO-LEAK SANITIZATION
// ─────────────────────────────────────────────────────────────────────────────

test('6a. upstream ASR 422 empty_audio / undecodable_audio / unsupported_language map cleanly to 422 and purge temp files', function () {
    $user = voiceTestRoleUser('AiVoiceErrorUser', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 60);

    $history = [];
    voiceTestBindMockSttClient([
        new Response(422, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'empty_audio'])),
        new Response(422, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'undecodable_audio'])),
        new Response(422, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'unsupported_language'])),
    ], $history);

    foreach (['empty_audio', 'undecodable_audio', 'unsupported_language'] as $expectedCode) {
        $res = $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio('clip.webm', voiceTestAudioBytes('webm'), 'audio/webm'),
        ], ['Accept' => 'application/json']);

        $res->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'code' => $expectedCode,
            ]);

        voiceTestAssertNoInternalLeaks((string) $res->getContent());
        expect(voiceTestListTempFiles())->toBeEmpty();
    }

    expect($history)->toHaveCount(3);
});

test('6b. upstream ASR 429 and 503 busy map to 503 voice_service_busy and purge temp files', function () {
    $user = voiceTestRoleUser('AiVoiceBusyUser', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 60);

    $history = [];
    voiceTestBindMockSttClient([
        new Response(429, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'too_many_requests'])),
        new Response(503, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'busy', 'busy' => true])),
    ], $history);

    for ($i = 0; $i < 2; $i++) {
        $res = $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio("busy_{$i}.wav", voiceTestAudioBytes('wav'), 'audio/wav'),
        ], ['Accept' => 'application/json']);

        $res->assertStatus(503)
            ->assertJson([
                'ok' => false,
                'code' => 'voice_service_busy',
            ]);

        voiceTestAssertNoInternalLeaks((string) $res->getContent());
        expect(voiceTestListTempFiles())->toBeEmpty();
    }

    expect($history)->toHaveCount(2);
});

test('6c. upstream ASR 401, 500, and ConnectException return 503 voice_service_unavailable, purge temp files, and NEVER leak IP, port, token, or env names', function () {
    $user = voiceTestRoleUser('AiVoiceSanitizeUser', ['ai_prompt.view']);
    Sanctum::actingAs($user);

    voiceTestConfigureEnabled(requestsPerMinute: 60);

    $history = [];
    voiceTestBindMockSttClient([
        new Response(401, ['Content-Type' => 'application/json'], (string) json_encode([
            'error' => 'unauthorized',
            'detail' => 'Bad X-ASR-Token: ' . VOICE_TEST_SECRET_TOKEN . ' at http://192.168.1.160:8890/transcribe (AI_VOICE_ASR_TOKEN)',
        ])),
        new Response(500, ['Content-Type' => 'application/json'], (string) json_encode([
            'error' => 'Internal server error at http://192.168.1.160:8890 with token ' . VOICE_TEST_SECRET_TOKEN . ' AI_VOICE_ASR_URL Unsloth Studio',
        ])),
        new ConnectException(
            'cURL error 7: Failed to connect to http://192.168.1.160:8890 port 8890 with token ' . VOICE_TEST_SECRET_TOKEN . ' AI_VOICE_ASR_URL',
            new GuzzleRequest('POST', VOICE_TEST_LAN_URL . '/transcribe')
        ),
    ], $history);

    Log::spy();

    for ($i = 0; $i < 3; $i++) {
        $res = $this->post('/api/ai/voice/transcribe', [
            'audio' => voiceTestUploadedAudio("fail_{$i}.webm", voiceTestAudioBytes('webm'), 'audio/webm'),
        ], ['Accept' => 'application/json']);

        $res->assertStatus(503)
            ->assertJson([
                'ok' => false,
                'code' => 'voice_service_unavailable',
            ]);

        voiceTestAssertNoInternalLeaks((string) $res->getContent());
        expect(voiceTestListTempFiles())->toBeEmpty();
    }

    expect($history)->toHaveCount(3);

    // Warning logs recorded only audit metadata — never internal IP, token, or audio bytes
    Log::shouldHaveReceived('warning')
        ->times(3)
        ->withArgs(function (string $message, array $context): bool {
            $serialized = (string) json_encode(['message' => $message, 'context' => $context], JSON_UNESCAPED_UNICODE);
            expect($context['error_code'])->toBe('voice_service_unavailable')
                ->and($serialized)->not->toContain('192.168.1.160')
                ->and($serialized)->not->toContain('8890')
                ->and($serialized)->not->toContain(VOICE_TEST_SECRET_TOKEN)
                ->and($serialized)->not->toContain('AI_VOICE_');

            return true;
        });

    // Direct unit check on AiVoiceSttClient::sanitizeClientError()
    $sttClient = app(AiVoiceSttClient::class);
    $sanitized = $sttClient->sanitizeClientError(
        "Error calling http://192.168.1.160:8890/transcribe with X-ASR-Token: "
        . VOICE_TEST_SECRET_TOKEN
        . " AI_VOICE_ASR_URL=http://192.168.1.160:8890 AI_VOICE_ASR_URL=http://127.0.0.1:8890/transcribe. AI_VOICE_ASR_TOKEN=tok.en.123. on Unsloth Studio\nStack trace:\n#0 /var/www/app.php(12): fail()"
    );

    voiceTestAssertNoInternalLeaks($sanitized);
    expect($sanitized)
        ->not->toContain('.168.')
        ->not->toContain('.0.0.1')
        ->not->toContain('tok.en.123')
        ->not->toContain('Stack trace');
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. ORPHAN TEMP FILE PRUNE COMMAND (ai:prune-voice-temp)
// ─────────────────────────────────────────────────────────────────────────────

test('7. artisan ai:prune-voice-temp deletes orphaned files older than threshold while preserving fresh files and dotfiles', function () {
    $tempDir = voiceTestTempDir();
    expect(mkdir($tempDir, 0700, true))->toBeTrue();

    $oldFile = $tempDir . DIRECTORY_SEPARATOR . 'orphan-old-' . Str::uuid() . '.webm';
    $freshFile = $tempDir . DIRECTORY_SEPARATOR . 'active-fresh-' . Str::uuid() . '.wav';
    $dotFile = $tempDir . DIRECTORY_SEPARATOR . '.keep';

    file_put_contents($oldFile, voiceTestAudioBytes('webm'));
    file_put_contents($freshFile, voiceTestAudioBytes('wav'));
    file_put_contents($dotFile, '');

    // Set mtime > 20 minutes ago on oldFile and dotFile, and now on freshFile
    $now = time();
    expect(touch($oldFile, $now - (25 * 60)))->toBeTrue();
    expect(touch($dotFile, $now - (25 * 60)))->toBeTrue();
    expect(touch($freshFile, $now))->toBeTrue();
    clearstatcache();

    $this->artisan('ai:prune-voice-temp')
        ->expectsOutputToContain('Pruned 1 orphaned AI voice temporary file(s).')
        ->assertSuccessful();

    clearstatcache();
    expect(is_file($oldFile))->toBeFalse()
        ->and(is_file($freshFile))->toBeTrue()
        ->and(is_file($dotFile))->toBeTrue();
});

test('7b. artisan ai:prune-voice-temp succeeds cleanly when temp directory does not exist', function () {
    voiceTestRemoveDirRecursive(voiceTestTempDir());
    expect(is_dir(voiceTestTempDir()))->toBeFalse();

    $this->artisan('ai:prune-voice-temp')
        ->expectsOutputToContain('Pruned 0 orphaned AI voice temporary file(s).')
        ->assertSuccessful();
});
