<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('GET /manifest.json returns valid dynamic manifest for omitted, dark, and light themes and verifies all icon assets exist', function () {
    $defaultRes = $this->get('/manifest.json');
    $defaultRes->assertStatus(200);
    expect(strtolower((string) $defaultRes->headers->get('Content-Type')))->toContain('application/manifest+json');
    expect(strtolower((string) $defaultRes->headers->get('Cache-Control')))->toContain('no-cache');

    $defaultManifest = $defaultRes->json();
    expect($defaultManifest['id'] ?? null)->toBe('/');
    expect($defaultManifest['scope'] ?? null)->toBe('/');
    expect($defaultManifest['start_url'] ?? null)->toBe('/');
    expect($defaultManifest['display'] ?? null)->toBe('standalone');
    expect($defaultManifest['theme_color'] ?? null)->toBe('#7B1FA2');
    expect($defaultManifest['background_color'] ?? null)->toBe('#121212');

    // Separate "any" and "maskable" icon entries (never combined into "any maskable")
    $icons = $defaultManifest['icons'] ?? [];
    expect($icons)->toBeArray()->not->toBeEmpty();

    $purposes = array_column($icons, 'purpose');
    expect($purposes)->toContain('any');
    expect($purposes)->toContain('maskable');

    foreach ($icons as $icon) {
        expect($icon['purpose'] ?? '')->not->toContain('any maskable');
        $relativePath = ltrim((string) ($icon['src'] ?? ''), '/');
        expect($relativePath)->not->toBe('');
        expect(is_file(public_path($relativePath)))->toBeTrue("Missing manifest icon on disk: {$relativePath}");
    }

    // Dark theme manifest
    $darkRes = $this->get('/manifest.json?theme=dark');
    $darkRes->assertStatus(200);
    expect(strtolower((string) $darkRes->headers->get('Content-Type')))->toContain('application/manifest+json');
    expect($darkRes->json('theme_color'))->toBe('#121212');
    expect($darkRes->json('background_color'))->toBe('#121212');

    // Light theme manifest
    $lightRes = $this->get('/manifest.json?theme=light');
    $lightRes->assertStatus(200);
    expect(strtolower((string) $lightRes->headers->get('Content-Type')))->toContain('application/manifest+json');
    expect($lightRes->json('theme_color'))->toBe('#FFFFFF');
    expect($lightRes->json('background_color'))->toBe('#FFFFFF');
});

test('public/pwa-192x192.png exists and matches public/storage/icons/icon-192x192.png', function () {
    $pwaIcon = public_path('pwa-192x192.png');
    $sourceIcon = public_path('storage/icons/icon-192x192.png');

    expect(is_file($pwaIcon))->toBeTrue();
    expect(is_file($sourceIcon))->toBeTrue();
    expect(sha1_file($pwaIcon))->toBe(sha1_file($sourceIcon));
});

test('GET /service-worker.js serves non-cached SW with strict allowlist and preserves Stage 6 Web Push', function () {
    $response = $this->get('/service-worker.js');
    $response->assertStatus(200);

    $contentType = strtolower((string) $response->headers->get('Content-Type'));
    $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));

    expect($contentType)->toContain('application/javascript');
    expect($cacheControl)->toContain('no-store');
    expect($cacheControl)->toContain('no-cache');
    expect((string) $response->headers->get('Service-Worker-Allowed'))->toBe('/');

    $body = (string) $response->getContent();

    // No skipWaiting() inside install event handler
    expect($body)->toMatch("/addEventListener\\(\\s*'install'[\\s\\S]*?PRECACHE_ASSETS/");
    preg_match("/addEventListener\\(\\s*'install'[\\s\\S]*?\\n\\s*\\}\\);/", $body, $installMatch);
    expect($installMatch[0] ?? '')->not->toBe('');
    expect($installMatch[0])->not->toContain('skipWaiting');

    // Controlled SKIP_WAITING and CLEAR_USER_CACHES message handlers exist
    expect($body)->toContain("data.type === 'SKIP_WAITING'");
    expect($body)->toContain("data.type === 'CLEAR_USER_CACHES'");

    // No generic catch-all GET / dynamic cache bucket
    expect($body)->not->toContain('DYNAMIC_CACHE_NAME');
    expect($body)->not->toContain('Stale-While-Revalidate');

    // Stage 6 Web Push handlers preserved
    expect($body)->toContain("addEventListener('push'");
    expect($body)->toContain("addEventListener('notificationclick'");
    expect($body)->toContain("addEventListener('pushsubscriptionchange'");
    expect($body)->toContain('OPEN_AI_ALERT');
    expect($body)->toContain('NAVIGATE_TO');
    expect($body)->toContain('RESUBSCRIBE_PUSH');
});

test('GET /offline.html returns generic unauthenticated shell with zero ERP data or credentials', function () {
    $response = $this->get('/offline.html');
    $response->assertStatus(200);

    expect(strtolower((string) $response->headers->get('Content-Type')))->toContain('text/html');

    $html = (string) $response->getContent();
    expect($html)->toContain('Jupiter ERP');
    expect($html)->toContain('#7B1FA2');

    // Must not embed tokens, passwords, auth headers, or private ERP API payloads
    expect($html)->not->toContain('Bearer ');
    expect($html)->not->toContain('password');
    expect($html)->not->toContain('Authorization');
    expect($html)->not->toContain('/api/');
    expect($html)->not->toContain('sanctum');
});

test('PWA routes do not bypass authentication on protected API endpoints', function () {
    $this->getJson('/api/me')->assertStatus(401);
    $this->getJson('/api/webpush/status')->assertStatus(401);
});

test('welcome.blade.php declares manifest link and contains no bare inline serviceWorker.register', function () {
    $blade = file_get_contents(resource_path('views/welcome.blade.php'));
    expect($blade)->toBeString();
    expect($blade)->toContain('rel="manifest"');
    expect($blade)->toContain('/manifest.json?theme=');
    expect($blade)->not->toContain('serviceWorker.register');
});
