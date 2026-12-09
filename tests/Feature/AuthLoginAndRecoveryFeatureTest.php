<?php

use App\Mail\PasswordResetMail;
use App\Mail\TestSmtpMail;
use App\Models\CompanySetting;
use App\Models\MailSetting;
use App\Models\PasswordResetLog;
use App\Models\Role;
use App\Models\User;
use App\Services\DynamicMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeRole(bool $isSuperAdmin, array $permissions = [], string $name = 'Role'): Role
{
    return Role::create([
        'name' => $name . '_' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);
}

function makeUserWithRole(Role $role, array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role_id' => $role->id,
        'is_active' => true,
        'password' => Hash::make('OldPassword123!'),
    ], $overrides));
}

beforeEach(function () {
    RateLimiter::clear('login:test@test.com|127.0.0.1');
    RateLimiter::clear('login:locked@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:forgot@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:limit@example.com|127.0.0.1');
});

test('migration seeds encrypted mail_settings and company support defaults safely', function () {
    $rawRow = DB::table('mail_settings')->first();

    expect($rawRow)->not->toBeNull();
    expect($rawRow->host)->toBe('smtp.gmail.com');
    expect((int) $rawRow->port)->toBe(587);
    expect($rawRow->encryption)->toBe('tls');
    expect($rawRow->username)->toBe('bachirvillamar@gmail.com');
    expect($rawRow->from_address)->toBe('bachirvillamar@gmail.com');
    expect($rawRow->from_name)->toBe('Jupiter ERP — Villamar');
    expect((int) $rawRow->reset_expire_minutes)->toBe(60);
    // Raw DB column MUST be encrypted, never plaintext
    expect($rawRow->password)->not->toBe('azerty123456*');
    expect($rawRow->password)->not->toContain('azerty123456*');

    $model = MailSetting::current();
    expect($model->decryptedPassword())->toBe('azerty123456*');
    expect($model->has_password)->toBeTrue();
    expect($model->toArray())->not->toHaveKey('password');
    expect($model->toSafeArray())->not->toHaveKey('password');
    expect($model->toSafeArray()['has_password'])->toBeTrue();

    expect(CompanySetting::getValue('support_contact_name'))->toBe('ELBACHIR NOUBAA');
    expect(CompanySetting::getValue('support_phone'))->toBe('+212 616-550828');
    expect(CompanySetting::getValue('support_whatsapp'))->toBe('+212 616-550828');
    expect(CompanySetting::getValue('support_email'))->toBe('bachirvillamar@gmail.com');
});

test('public company logos and company branding endpoints return safe support fields without secrets', function () {
    CompanySetting::setValue('company_name', 'Congelation Villamar');
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('ice', '001234567890123');
    CompanySetting::setValue('iban', 'MA6400112233445566778899');
    CompanySetting::setValue('bank_account_number', '111222333444');

    foreach (['/api/public/company-logos', '/api/public/company-branding'] as $endpoint) {
        $res = $this->getJson($endpoint);
        $res->assertStatus(200);
        $res->assertJson([
            'company_name' => 'Congelation Villamar',
            'company_city' => 'Dakhla',
            'support_contact_name' => 'ELBACHIR NOUBAA',
            'support_phone' => '+212 616-550828',
            'support_whatsapp' => '+212 616-550828',
            'support_email' => 'bachirvillamar@gmail.com',
        ]);

        // Must never expose private fiscal/banking or SMTP secrets
        $json = $res->json();
        expect($json)->not->toHaveKey('ice');
        expect($json)->not->toHaveKey('iban');
        expect($json)->not->toHaveKey('bank_account_number');
        expect($json)->not->toHaveKey('password');
        expect(json_encode($json))->not->toContain('azerty123456*');
    }
});

test('company settings update persists support contact fields and validates support email', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    Sanctum::actingAs($superAdmin);

    $badRes = $this->putJson('/api/company-settings', [
        'support_email' => 'not-an-email',
    ]);
    $badRes->assertStatus(422)->assertJsonValidationErrors(['support_email']);

    $okRes = $this->putJson('/api/company-settings', [
        'support_contact_name' => 'ELBACHIR SUPPORT',
        'support_phone' => '+212 600-112233',
        'support_whatsapp' => '+212 600-112233',
        'support_email' => 'support@villamar.ma',
    ]);
    $okRes->assertStatus(200);
    expect($okRes->json('settings.support_contact_name'))->toBe('ELBACHIR SUPPORT');
    expect($okRes->json('settings.support_phone'))->toBe('+212 600-112233');
    expect($okRes->json('settings.support_whatsapp'))->toBe('+212 600-112233');
    expect($okRes->json('settings.support_email'))->toBe('support@villamar.ma');

    $publicRes = $this->getJson('/api/public/company-branding');
    $publicRes->assertStatus(200)->assertJson([
        'support_contact_name' => 'ELBACHIR SUPPORT',
        'support_phone' => '+212 600-112233',
        'support_whatsapp' => '+212 600-112233',
        'support_email' => 'support@villamar.ma',
    ]);
});

test('login returns 401 on invalid credentials, 403 on disabled account, and enforces 429 rate limit after 5 attempts', function () {
    $role = makeRole(false, [], 'Operator');
    $user = makeUserWithRole($role, [
        'email' => 'locked@example.com',
        'password' => Hash::make('CorrectPass123!'),
        'is_active' => true,
    ]);

    // 5 failed attempts return HTTP 401
    for ($i = 0; $i < 5; $i++) {
        $res = $this->postJson('/api/login', [
            'email' => 'locked@example.com',
            'password' => 'wrong-password',
        ]);
        $res->assertStatus(401)
            ->assertJson(['message' => 'email or password not correct']);
    }

    // 6th attempt triggers HTTP 429 with retry_after
    $throttled = $this->postJson('/api/login', [
        'email' => 'locked@example.com',
        'password' => 'CorrectPass123!',
    ]);
    $throttled->assertStatus(429);
    expect($throttled->json('retry_after'))->toBeGreaterThan(0);

    // Clear throttle and verify valid login returns 201
    RateLimiter::clear('login:locked@example.com|127.0.0.1');
    $success = $this->postJson('/api/login', [
        'email' => 'locked@example.com',
        'password' => 'CorrectPass123!',
    ]);
    $success->assertStatus(201);
    expect($success->json('token'))->not->toBeEmpty();
    expect(json_encode($success->json()))->not->toContain('azerty123456*');

    // Disabled user returns 403
    $user->update(['is_active' => false]);
    $disabled = $this->postJson('/api/login', [
        'email' => 'locked@example.com',
        'password' => 'CorrectPass123!',
    ]);
    $disabled->assertStatus(403)
        ->assertJson([
            'message' => 'account_disabled',
            'disabled' => true,
        ]);
});

test('self-service forgot password sends localized branded email, stores hashed token, logs event, and enforces rate limit', function () {
    Mail::fake();

    $role = makeRole(false, [], 'Staff');
    $user = makeUserWithRole($role, [
        'name' => 'Karim Operator',
        'email' => 'forgot@example.com',
    ]);

    $capturedResetUrl = null;
    $res = $this->postJson('/api/auth/forgot-password', [
        'email' => 'forgot@example.com',
        'locale' => 'fr',
    ]);

    $res->assertStatus(200)->assertJson([
        'success' => true,
        'mail_sent' => true,
        'mail_error' => null,
    ]);

    Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use ($user, &$capturedResetUrl) {
        $capturedResetUrl = $mail->resetUrl;
        $html = $mail->render();
        return $mail->hasTo($user->email)
            && $mail->mailLocale === 'fr'
            && $mail->isAdminInitiated === false
            && str_contains($html, 'Créer un nouveau mot de passe')
            && str_contains($html, 'ELBACHIR NOUBAA')
            && str_contains($html, 'https://wa.me/212616550828');
    });

    // Token stored in password_reset_tokens MUST be hashed, not plaintext
    $parsedQuery = [];
    parse_str((string) parse_url((string) $capturedResetUrl, PHP_URL_QUERY), $parsedQuery);
    $plainToken = $parsedQuery['token'] ?? '';
    expect(strlen($plainToken))->toBe(64);

    $tokenRow = DB::table('password_reset_tokens')->where('email', 'forgot@example.com')->first();
    expect($tokenRow)->not->toBeNull();
    expect($tokenRow->token)->not->toBe($plainToken);
    expect(Hash::check($plainToken, $tokenRow->token))->toBeTrue();

    // PasswordResetLog persisted
    $log = PasswordResetLog::where('email', 'forgot@example.com')->latest('id')->first();
    expect($log)->not->toBeNull();
    expect($log->channel)->toBe('self_request');
    expect($log->status)->toBe('sent');
    expect($log->locale)->toBe('fr');
    expect($log->used_at)->toBeNull();

    // Non-existent email returns 200 without dispatching mail
    Mail::fake();
    $ghostRes = $this->postJson('/api/auth/forgot-password', [
        'email' => 'nonexistent@example.com',
        'locale' => 'en',
    ]);
    $ghostRes->assertStatus(200)->assertJson(['success' => true]);
    Mail::assertNothingSent();

    // Rate limiting: 5 attempts allowed, 6th returns 429
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'limit@example.com',
        ])->assertStatus(200);
    }
    $this->postJson('/api/auth/forgot-password', [
        'email' => 'limit@example.com',
    ])->assertStatus(429);
});

test('reset token validation and completion updates password, revokes all Sanctum tokens, enforces single-use, and marks log used', function () {
    Mail::fake();

    $role = makeRole(false, [], 'Analyst');
    $user = makeUserWithRole($role, [
        'name' => 'Salma Analyst',
        'email' => 'salma@example.com',
        'password' => Hash::make('OldSecret123!'),
    ]);

    // Issue two active Sanctum tokens to prove ALL tokens are revoked on password reset
    $initialRememberToken = $user->remember_token;
    $user->createToken('desktop-session');
    $user->createToken('mobile-session');
    expect($user->tokens()->count())->toBe(2);

    $capturedToken = null;
    $this->postJson('/api/auth/forgot-password', [
        'email' => 'salma@example.com',
        'locale' => 'en',
    ])->assertStatus(200);

    Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$capturedToken) {
        $q = [];
        parse_str((string) parse_url($mail->resetUrl, PHP_URL_QUERY), $q);
        $capturedToken = $q['token'] ?? null;
        return true;
    });

    // Invalid token check
    $this->postJson('/api/auth/reset-password/validate', [
        'email' => 'salma@example.com',
        'token' => 'wrong-token-value',
    ])->assertStatus(200)->assertJson([
        'valid' => false,
        'reason' => 'invalid',
        'user_name' => null,
    ]);

    // Valid token check
    $validRes = $this->postJson('/api/auth/reset-password/validate', [
        'email' => 'salma@example.com',
        'token' => $capturedToken,
    ]);
    $validRes->assertStatus(200)->assertJson([
        'valid' => true,
        'reason' => null,
        'user_name' => 'Salma Analyst',
    ]);
    expect($validRes->json('expires_in_minutes'))->toBeGreaterThan(0);

    // Reject weak password (<8 chars)
    $this->postJson('/api/auth/reset-password', [
        'email' => 'salma@example.com',
        'token' => $capturedToken,
        'password' => 'short1',
        'password_confirmation' => 'short1',
    ])->assertStatus(422)->assertJsonValidationErrors(['password']);

    // Complete password reset
    $resetRes = $this->postJson('/api/auth/reset-password', [
        'email' => 'salma@example.com',
        'token' => $capturedToken,
        'password' => 'NewStrongPass#2026',
        'password_confirmation' => 'NewStrongPass#2026',
    ]);
    $resetRes->assertStatus(200)->assertJson(['success' => true]);

    // Verify password changed, remember_token rotated, & ALL Sanctum tokens revoked
    $user->refresh();
    expect(Hash::check('NewStrongPass#2026', $user->password))->toBeTrue();
    expect($user->remember_token)->not->toBe($initialRememberToken);
    expect(strlen((string) $user->remember_token))->toBe(60);
    expect($user->tokens()->count())->toBe(0);

    // Verify token deleted (single-use enforcement)
    expect(DB::table('password_reset_tokens')->where('email', 'salma@example.com')->exists())->toBeFalse();
    $this->postJson('/api/auth/reset-password', [
        'email' => 'salma@example.com',
        'token' => $capturedToken,
        'password' => 'AnotherPass#2026',
        'password_confirmation' => 'AnotherPass#2026',
    ])->assertStatus(422);

    // Verify PasswordResetLog.used_at was populated
    $log = PasswordResetLog::where('email', 'salma@example.com')->latest('id')->first();
    expect($log->used_at)->not->toBeNull();

    // Verify user can log in with the new password
    $this->postJson('/api/login', [
        'email' => 'salma@example.com',
        'password' => 'NewStrongPass#2026',
    ])->assertStatus(201);
});

test('expired reset token is rejected by both validate and reset endpoints', function () {
    $role = makeRole(false, [], 'Viewer');
    $user = makeUserWithRole($role, ['email' => 'expired@example.com']);

    $plainToken = str_repeat('a', 64);
    DB::table('password_reset_tokens')->insert([
        'email' => $user->email,
        'token' => Hash::make($plainToken),
        'created_at' => now()->subMinutes(120),
    ]);

    $this->postJson('/api/auth/reset-password/validate', [
        'email' => $user->email,
        'token' => $plainToken,
    ])->assertStatus(200)->assertJson([
        'valid' => false,
        'reason' => 'expired',
        'expires_in_minutes' => 0,
    ]);

    $this->postJson('/api/auth/reset-password', [
        'email' => $user->email,
        'token' => $plainToken,
        'password' => 'ValidPass#2026',
        'password_confirmation' => 'ValidPass#2026',
    ])->assertStatus(422)->assertJson([
        'success' => false,
        'reason' => 'expired',
    ]);
});

test('all admin mail and recovery endpoints enforce strict is_super_admin guard (even blocking users.manage)', function () {
    $targetUser = makeUserWithRole(makeRole(false, [], 'Target'), ['email' => 'target@example.com']);
    $regularUser = makeUserWithRole(makeRole(false, ['dashboard.view'], 'Regular'), ['email' => 'regular@example.com']);
    $userManager = makeUserWithRole(makeRole(false, ['users.manage', 'users.roles'], 'UserManager'), ['email' => 'manager@example.com']);

    $endpoints = [
        ['GET', '/api/admin/mail-settings', []],
        ['PUT', '/api/admin/mail-settings', ['host' => 'smtp.gmail.com', 'port' => 587, 'from_address' => 'a@b.com', 'reset_expire_minutes' => 60]],
        ['POST', '/api/admin/mail-settings/test', ['recipient_email' => 'a@b.com']],
        ['POST', '/api/admin/mail-settings/diagnose', []],
        ['GET', '/api/admin/mail-settings/preview-reset-email?locale=en', []],
        ['POST', "/api/admin/users/{$targetUser->id}/send-password-reset", ['locale' => 'en']],
        ['POST', "/api/admin/users/{$targetUser->id}/generate-reset-link", ['locale' => 'en']],
    ];

    // Unauthenticated -> 401
    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)->assertStatus(401);
    }

    // Regular user -> 403
    Sanctum::actingAs($regularUser);
    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)->assertStatus(403);
    }

    // Non-super-admin WITH users.manage permission -> STILL strictly 403!
    Sanctum::actingAs($userManager);
    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)->assertStatus(403);
    }
});

test('super admin can read, update (preserving password when blank), test, and preview branded reset email in EN/FR/ES', function () {
    Mail::fake();

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), [
        'name' => 'Admin Boss',
        'email' => 'admin@villamar.ma',
    ]);
    Sanctum::actingAs($superAdmin);

    // 1. GET mail settings
    $getRes = $this->getJson('/api/admin/mail-settings');
    $getRes->assertStatus(200);
    expect($getRes->json('mail_setting.host'))->toBe('smtp.gmail.com');
    expect($getRes->json('mail_setting.has_password'))->toBeTrue();
    expect($getRes->json('mail_setting'))->not->toHaveKey('password');
    expect($getRes->json('support.support_contact_name'))->toBe('ELBACHIR NOUBAA');

    // 2. PUT mail settings WITHOUT password -> preserves existing encrypted password
    $putKeepRes = $this->putJson('/api/admin/mail-settings', [
        'mailer' => 'smtp',
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'encryption' => 'tls',
        'username' => 'bachirvillamar@gmail.com',
        'password' => '',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Villamar ERP Alerts',
        'reset_expire_minutes' => 45,
        'is_active' => true,
    ]);
    $putKeepRes->assertStatus(200);
    expect($putKeepRes->json('mail_setting.from_name'))->toBe('Villamar ERP Alerts');
    expect($putKeepRes->json('mail_setting.reset_expire_minutes'))->toBe(45);
    expect($putKeepRes->json('mail_setting'))->not->toHaveKey('password');
    expect(MailSetting::current()->decryptedPassword())->toBe('azerty123456*');

    // 3. PUT mail settings WITH new password -> encrypts new password
    $this->putJson('/api/admin/mail-settings', [
        'mailer' => 'smtp',
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'encryption' => 'tls',
        'username' => 'bachirvillamar@gmail.com',
        'password' => 'abcd efgh ijkl mnop',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Villamar ERP Alerts',
        'reset_expire_minutes' => 60,
        'is_active' => true,
    ])->assertStatus(200);
    expect(MailSetting::current()->decryptedPassword())->toBe('abcd efgh ijkl mnop');
    expect(DB::table('mail_settings')->first()->password)->not->toContain('abcd efgh ijkl mnop');

    // 4. POST test email -> sends TestSmtpMail and updates telemetry
    $testRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'verify@villamar.ma',
        'locale' => 'en',
    ]);
    $testRes->assertStatus(200)->assertJson([
        'success' => true,
        'mail_setting' => [
            'last_test_status' => 'success',
            'last_test_error' => null,
        ],
    ]);
    expect($testRes->json('mail_setting.last_tested_at'))->not->toBeNull();
    Mail::assertSent(TestSmtpMail::class, fn (TestSmtpMail $mail) => $mail->hasTo('verify@villamar.ma'));

    // 5. GET email preview in EN, FR, ES
    foreach ([
        'en' => 'Create New Password',
        'fr' => 'Créer un nouveau mot de passe',
        'es' => 'Crear nueva contraseña',
    ] as $locale => $expectedCta) {
        $previewRes = $this->getJson("/api/admin/mail-settings/preview-reset-email?locale={$locale}");
        $previewRes->assertStatus(200);
        expect($previewRes->json('locale'))->toBe($locale);
        expect($previewRes->json('subject'))->not->toBeEmpty();
        $html = (string) $previewRes->json('html');
        expect($html)->toContain($expectedCta);
        expect($html)->toContain('#0D47A1');
        expect($html)->toContain('bgcolor="#1565C0"');
        expect($html)->toContain('<!--[if mso]>');
        expect($html)->toContain('<v:roundrect');
        expect($html)->toContain('overflow-wrap:anywhere');
        expect($html)->toContain('@media (prefers-color-scheme: dark)');
        expect($html)->toContain('[data-ogsc]');
        expect($html)->toContain('[data-ogsb]');
        expect($html)->toContain('ELBACHIR NOUBAA');
        expect($html)->toContain('https://wa.me/212616550828');
        expect(strlen($html))->toBeLessThan(102400);
    }

    // 6. Verify multipart plain-text fallback views & MSO/dark-mode markup on both Mailables
    $support = app(DynamicMailService::class)->getSupportContact();
    $resetMail = new PasswordResetMail('Test User', 'u@villamar.ma', 'https://villamar.jupiter.local/auth/reset-password?token=abc&email=u%40villamar.ma', 60, 'en', true, 'Admin', $support);
    expect($resetMail->content()->text)->toBe('emails.password-reset-text');
    $resetText = view('emails.password-reset-text', $resetMail->content()->with)->render();
    expect($resetText)->toContain('https://villamar.jupiter.local/auth/reset-password?token=abc&email=u%40villamar.ma');
    expect($resetText)->toContain('ELBACHIR NOUBAA');

    $testMail = new TestSmtpMail('smtp.gmail.com', 587, 'tls', 'bachirvillamar@gmail.com', 'Jupiter ERP', 'Super Admin', $support, 'fr');
    expect($testMail->content()->text)->toBe('emails.test-smtp-text');
    $testHtml = $testMail->render();
    expect($testHtml)->toContain('<!--[if mso]>');
    expect($testHtml)->toContain('bgcolor="#1565C0"');
    expect($testHtml)->toContain('@media (prefers-color-scheme: dark)');
    expect($testHtml)->toContain('[data-ogsc]');
    expect(strlen($testHtml))->toBeLessThan(102400);
    $testText = view('emails.test-smtp-text', $testMail->content()->with)->render();
    expect($testText)->toContain('smtp.gmail.com');
});

test('super admin can dispatch and resend password recovery email to active user and blocked for disabled user', function () {
    Mail::fake();

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), [
        'name' => 'Elbachir Admin',
        'email' => 'super@villamar.ma',
    ]);
    $activeTarget = makeUserWithRole(makeRole(false, [], 'Worker'), [
        'name' => 'Youssef Operator',
        'email' => 'youssef@villamar.ma',
        'is_active' => true,
    ]);
    $disabledTarget = makeUserWithRole(makeRole(false, [], 'Disabled'), [
        'name' => 'Old Staff',
        'email' => 'disabled@villamar.ma',
        'is_active' => false,
    ]);

    Sanctum::actingAs($superAdmin);

    // Disabled target rejected with 422
    $this->postJson("/api/admin/users/{$disabledTarget->id}/send-password-reset", [
        'locale' => 'es',
    ])->assertStatus(422)->assertJson(['success' => false]);
    Mail::assertNothingSent();

    // Active target dispatches branded email with admin notice
    $res = $this->postJson("/api/admin/users/{$activeTarget->id}/send-password-reset", [
        'locale' => 'es',
    ]);
    $res->assertStatus(200)->assertJson([
        'success' => true,
        'log' => [
            'user_id' => $activeTarget->id,
            'email' => 'youssef@villamar.ma',
            'initiated_by' => $superAdmin->id,
            'channel' => 'admin_resend',
            'status' => 'sent',
            'locale' => 'es',
        ],
    ]);

    Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use ($activeTarget) {
        $html = $mail->render();
        return $mail->hasTo($activeTarget->email)
            && $mail->isAdminInitiated === true
            && $mail->mailLocale === 'es'
            && str_contains($html, 'Enviado por un administrador')
            && str_contains($html, 'Crear nueva contraseña');
    });

    // Summary reflects sent log
    $indexRes = $this->getJson('/api/admin/mail-settings');
    $indexRes->assertStatus(200);
    expect($indexRes->json("user_recovery_summary.{$activeTarget->id}.status"))->toBe('sent');
    expect($indexRes->json("user_recovery_summary.{$activeTarget->id}.total_count"))->toBe(1);
});

test('smtp failure diagnostics detect Gmail 535 app password requirement, redact credentials, and persist failed logs', function () {
    $service = app(DynamicMailService::class);
    $setting = MailSetting::current();

    $exception = new RuntimeException(
        'SMTP 535-5.7.8 Username and Password not accepted (Application-specific password required). Secret: azerty123456*.'
    );

    $diagnostic = $service->diagnoseSmtpException($exception, $setting);
    expect($diagnostic['gmail_app_password_hint'])->toBeTrue();
    expect($diagnostic['message'])->toContain('Gmail App Password');
    expect($diagnostic['message'])->not->toContain('azerty123456*');
    expect($diagnostic['message'])->toContain('[REDACTED]');

    // Verify POST /api/admin/mail-settings/test returns 422 with gmail_app_password_hint when SMTP auth fails
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $failingService = Mockery::mock(DynamicMailService::class)->makePartial();
    $failingService->shouldReceive('sendMailable')
        ->once()
        ->andThrow(new RuntimeException('535-5.7.8 Username and Password not accepted. Application-specific password required.'));
    app()->instance(DynamicMailService::class, $failingService);

    Sanctum::actingAs($superAdmin);
    $testFailRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'admin@villamar.ma',
    ]);
    $testFailRes->assertStatus(422)->assertJson([
        'success' => false,
        'gmail_app_password_hint' => true,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    expect($testFailRes->json('error'))->toContain('Gmail App Password');
    expect($testFailRes->json('mail_setting.last_test_error'))->toContain('Gmail App Password');

    // Reset container binding and verify disabled SMTP persists failed log and returns 422 on admin send
    app()->forgetInstance(DynamicMailService::class);
    $setting->refresh();
    $setting->update(['is_active' => false]);
    $target = makeUserWithRole(makeRole(false, [], 'Worker'), ['email' => 'failcase@villamar.ma']);

    $failRes = $this->postJson("/api/admin/users/{$target->id}/send-password-reset", ['locale' => 'en']);
    $failRes->assertStatus(422)->assertJson([
        'success' => false,
        'log' => [
            'status' => 'failed',
            'channel' => 'admin_resend',
            'email' => 'failcase@villamar.ma',
        ],
    ]);

    expect(PasswordResetLog::where('email', 'failcase@villamar.ma')->where('status', 'failed')->exists())->toBeTrue();
});

test('public forgot password hides raw SMTP diagnostics behind mail_delivery_unavailable while logging details for admins', function () {
    $role = makeRole(false, [], 'Operator');
    $user = makeUserWithRole($role, [
        'name' => 'Public Target',
        'email' => 'public-smtp-fail@villamar.ma',
    ]);

    $failingService = Mockery::mock(DynamicMailService::class)->makePartial();
    $failingService->shouldReceive('sendMailable')
        ->once()
        ->andThrow(new RuntimeException('535-5.7.8 Username and Password not accepted on smtp.gmail.com:587. Application-specific password required.'));
    app()->instance(DynamicMailService::class, $failingService);

    $res = $this->postJson('/api/auth/forgot-password', [
        'email' => $user->email,
        'locale' => 'en',
    ]);

    $res->assertStatus(200)->assertJson([
        'success' => true,
        'mail_sent' => false,
        'mail_error' => 'mail_delivery_unavailable',
    ]);

    $rawBody = $res->getContent();
    expect($rawBody)->not->toContain('smtp.gmail.com');
    expect($rawBody)->not->toContain('535');
    expect($rawBody)->not->toContain('587');
    expect($rawBody)->not->toContain('azerty123456*');

    // Full sanitized diagnostics MUST still be persisted in password_reset_logs for Super Admins
    $log = PasswordResetLog::where('email', $user->email)->latest('id')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('failed');
    expect($log->channel)->toBe('self_request');
    expect($log->error_message)->toContain('Gmail App Password');
    expect($log->error_message)->not->toContain('azerty123456*');
});

test('api_key is encrypted at rest, hidden from JSON, preserved when blank, and non-smtp mailers allow nullable host/port', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    Sanctum::actingAs($superAdmin);

    $putRes = $this->putJson('/api/admin/mail-settings', [
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbDemoWebhook/exec',
        'api_key' => 'super-secret-script-token-999',
        'app_base_url' => 'https://villamar.jupiter.local/',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP — Villamar',
        'reset_expire_minutes' => 60,
        'is_active' => true,
    ]);

    $putRes->assertStatus(200);
    expect($putRes->json('mail_setting.mailer'))->toBe('google_script');
    expect($putRes->json('mail_setting.webhook_url'))->toBe('https://script.google.com/macros/s/AKfycbDemoWebhook/exec');
    expect($putRes->json('mail_setting.app_base_url'))->toBe('https://villamar.jupiter.local');
    expect($putRes->json('mail_setting.has_api_key'))->toBeTrue();
    expect($putRes->json('mail_setting'))->not->toHaveKey('api_key');
    expect($putRes->json('mail_setting'))->not->toHaveKey('password');
    expect($putRes->getContent())->not->toContain('super-secret-script-token-999');

    // Verify encrypted at rest in DB
    $rawRow = DB::table('mail_settings')->first();
    expect($rawRow->api_key)->not->toBe('super-secret-script-token-999');
    expect($rawRow->api_key)->not->toContain('super-secret-script-token-999');

    $model = MailSetting::current();
    expect($model->decryptedApiKey())->toBe('super-secret-script-token-999');
    expect($model->toArray())->not->toHaveKey('api_key');
    expect($model->toSafeArray())->not->toHaveKey('api_key');
    expect($model->toSafeArray()['has_api_key'])->toBeTrue();

    // Subsequent update omitting/blanking api_key preserves existing encrypted api_key
    $keepRes = $this->putJson('/api/admin/mail-settings', [
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbDemoWebhook/exec',
        'api_key' => '',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP Updated',
        'reset_expire_minutes' => 45,
        'is_active' => true,
    ]);
    $keepRes->assertStatus(200);
    expect(MailSetting::current()->decryptedApiKey())->toBe('super-secret-script-token-999');
    expect($keepRes->json('mail_setting.has_api_key'))->toBeTrue();

    // GET /api/admin/mail-settings never exposes raw api_key
    $getRes = $this->getJson('/api/admin/mail-settings');
    $getRes->assertStatus(200);
    expect($getRes->json('mail_setting'))->not->toHaveKey('api_key');
    expect($getRes->json('mail_setting.has_api_key'))->toBeTrue();
    expect($getRes->getContent())->not->toContain('super-secret-script-token-999');
});

test('google_script HTTPS port 443 transport sends payload via Http::fake and surfaces script errors cleanly', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['name' => 'Super Admin']);
    Sanctum::actingAs($superAdmin);

    MailSetting::current()->update([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbTest123/exec',
        'api_key' => 'bridge-secret-xyz',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP — Villamar',
        'is_active' => true,
    ]);

    Http::fake([
        'https://script.google.com/macros/s/AKfycbTest123/exec' => Http::sequence()
            ->push(['success' => true, 'id' => 'gmail-msg-1'], 200)
            ->push(['success' => false, 'error' => 'Invalid shared secret bridge-secret-xyz'], 200)
            ->push(['sent' => false, 'error' => 'Missing or invalid recipient email'], 200)
            ->push(['ok' => false, 'message' => 'Rejected bridge-secret-xyz'], 200)
            ->push(['status' => 'error', 'error' => 'Daily Gmail quota exceeded'], 200),
    ]);

    // 1. Successful dispatch via Google Apps Script
    $okRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $okRes->assertStatus(200)->assertJson([
        'success' => true,
        'smtp_port_blocked' => false,
        'mail_setting' => [
            'last_test_status' => 'success',
            'last_test_error' => null,
        ],
    ]);

    Http::assertSent(function ($request) {
        return $request->url() === 'https://script.google.com/macros/s/AKfycbTest123/exec'
            && $request['secret'] === 'bridge-secret-xyz'
            && $request['to'] === 'ops@villamar.ma'
            && !empty($request['subject'])
            && str_contains((string) $request['html'], 'Jupiter ERP')
            && !empty($request['text'])
            && $request['from_name'] === 'Jupiter ERP — Villamar'
            && $request['reply_to'] === 'bachirvillamar@gmail.com';
    });

    // 2. Script returns { success: false } -> 422 and redacts shared secret
    $failRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $failRes->assertStatus(422)->assertJson([
        'success' => false,
        'smtp_port_blocked' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    expect($failRes->json('error'))->toContain('Gmail HTTPS Bridge rejected delivery');
    expect($failRes->getContent())->not->toContain('bridge-secret-xyz');
    expect($failRes->json('error'))->toContain('[REDACTED]');

    // 3. Alternate failure keys (sent: false, ok: false, status: 'error') -> 422 & redacted
    foreach (['Missing or invalid recipient email', '[REDACTED]', 'Daily Gmail quota exceeded'] as $expectedErrorFragment) {
        $altFail = $this->postJson('/api/admin/mail-settings/test', [
            'recipient_email' => 'ops@villamar.ma',
            'locale' => 'en',
        ]);
        $altFail->assertStatus(422)->assertJson(['success' => false]);
        expect($altFail->json('error'))->toContain('Gmail HTTPS Bridge rejected delivery');
        expect($altFail->json('error'))->toContain($expectedErrorFragment);
        expect($altFail->getContent())->not->toContain('bridge-secret-xyz');
    }
});

test('brevo and resend HTTPS port 443 transports dispatch emails cleanly via Http::fake', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['name' => 'Admin Boss']);
    $targetUser = makeUserWithRole(makeRole(false, [], 'Staff'), [
        'name' => 'Nadia Staff',
        'email' => 'nadia@villamar.ma',
        'is_active' => true,
    ]);
    Sanctum::actingAs($superAdmin);

    // 1. Brevo API transport on admin password reset
    MailSetting::current()->update([
        'mailer' => 'brevo',
        'api_key' => 'xkeysib-brevo-demo-key',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP — Villamar',
        'is_active' => true,
    ]);

    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<brevo-ok@villamar.ma>'], 201),
        'https://api.resend.com/emails' => Http::response(['id' => 're_ok_999'], 200),
    ]);

    $brevoRes = $this->postJson("/api/admin/users/{$targetUser->id}/send-password-reset", [
        'locale' => 'fr',
    ]);
    $brevoRes->assertStatus(200)->assertJson([
        'success' => true,
        'smtp_port_blocked' => false,
        'log' => [
            'email' => 'nadia@villamar.ma',
            'channel' => 'admin_resend',
            'status' => 'sent',
            'locale' => 'fr',
        ],
    ]);

    Http::assertSent(function ($request) {
        return $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request->hasHeader('api-key', 'xkeysib-brevo-demo-key')
            && ($request['sender']['email'] ?? null) === 'bachirvillamar@gmail.com'
            && ($request['sender']['name'] ?? null) === 'Jupiter ERP — Villamar'
            && ($request['to'][0]['email'] ?? null) === 'nadia@villamar.ma'
            && str_contains((string) ($request['htmlContent'] ?? ''), 'Créer un nouveau mot de passe')
            && !empty($request['textContent']);
    });

    // 2. Resend API transport on diagnostic test email
    MailSetting::current()->update([
        'mailer' => 'resend',
        'api_key' => 're_resend_demo_key',
    ]);

    $resendRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'verify-resend@villamar.ma',
        'locale' => 'es',
    ]);
    $resendRes->assertStatus(200)->assertJson([
        'success' => true,
        'smtp_port_blocked' => false,
    ]);

    Http::assertSent(function ($request) {
        return $request->url() === 'https://api.resend.com/emails'
            && $request->hasHeader('Authorization', 'Bearer re_resend_demo_key')
            && $request['from'] === 'Jupiter ERP — Villamar <bachirvillamar@gmail.com>'
            && $request['to'] === ['verify-resend@villamar.ma']
            && !empty($request['subject'])
            && !empty($request['html'])
            && !empty($request['text']);
    });
});

test('diagnoseSmtpException and admin endpoints set smtp_port_blocked on firewall timeout errors', function () {
    $service = app(DynamicMailService::class);
    $setting = MailSetting::current();
    $setting->update(['mailer' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 587]);

    $timeoutEx = new RuntimeException(
        'Connection could not be established with host "tcp://142.250.27.108:587": stream_socket_client(): Unable to connect (WSAETIMEDOUT 10060)'
    );

    $diagnostic = $service->diagnoseSmtpException($timeoutEx, $setting);
    expect($diagnostic['smtp_port_blocked'])->toBeTrue();
    expect($diagnostic['gmail_app_password_hint'])->toBeFalse();
    expect($diagnostic['message'])->toContain('Gmail HTTPS Bridge');
    expect($diagnostic['message'])->toContain('Generate Manual Recovery Link');

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $targetUser = makeUserWithRole(makeRole(false, [], 'Worker'), ['email' => 'blocked-smtp@villamar.ma']);

    $failingService = Mockery::mock(DynamicMailService::class)->makePartial();
    $failingService->shouldReceive('sendMailable')
        ->twice()
        ->andThrow($timeoutEx);
    app()->instance(DynamicMailService::class, $failingService);

    Sanctum::actingAs($superAdmin);

    $testRes = $this->postJson('/api/admin/mail-settings/test', ['recipient_email' => 'admin@villamar.ma']);
    $testRes->assertStatus(422)->assertJson([
        'success' => false,
        'smtp_port_blocked' => true,
        'gmail_app_password_hint' => false,
    ]);

    $sendRes = $this->postJson("/api/admin/users/{$targetUser->id}/send-password-reset", ['locale' => 'en']);
    $sendRes->assertStatus(422)->assertJson([
        'success' => false,
        'smtp_port_blocked' => true,
        'gmail_app_password_hint' => false,
    ]);
});

test('super admin network connectivity diagnose endpoint returns all 7 checks and recommends google_script when SMTP blocked', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    Sanctum::actingAs($superAdmin);

    $mockService = Mockery::mock(DynamicMailService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $mockService->shouldReceive('probeDnsGmail')->once()->andReturn([
        'key' => 'dns_gmail',
        'label' => 'DNS (smtp.gmail.com)',
        'ok' => true,
        'latency_ms' => 18,
        'detail' => 'IPv4: 142.250.27.108',
    ]);
    $mockService->shouldReceive('probeSocket')->andReturnUsing(function (string $host, int $port, bool $ssl) {
        if ($port === 443) {
            return ['ok' => true, 'latency_ms' => 420, 'detail' => "Connected to {$host}:443 (TLS/SSL)"];
        }
        return ['ok' => false, 'latency_ms' => 2500, 'detail' => "Failed {$host}:{$port} [10060]: Timed out"];
    });
    app()->instance(DynamicMailService::class, $mockService);

    $res = $this->postJson('/api/admin/mail-settings/diagnose');
    $res->assertStatus(200)->assertJson([
        'smtp_reachable' => false,
        'https_reachable' => true,
        'recommended_mailer' => 'google_script',
    ]);

    $keys = array_column($res->json('checks'), 'key');
    expect($keys)->toBe([
        'dns_gmail',
        'smtp_configured',
        'smtp_gmail_587',
        'smtp_gmail_465',
        'https_google_script',
        'https_brevo',
        'https_resend',
    ]);
    expect($res->json('summary'))->toContain('HTTPS port 443');
});

test('buildResetUrl avoids http://localhost when HTTP host or app_base_url is available', function () {
    $service = app(DynamicMailService::class);
    $setting = MailSetting::current();

    // Priority 1: app_base_url override always wins
    config(['app.url' => 'http://localhost']);
    $setting->update(['app_base_url' => 'https://erp.villamar.ma/']);
    $url1 = $service->buildResetUrl('tok123', 'user@villamar.ma', $setting);
    expect($url1)->toStartWith('https://erp.villamar.ma/auth/reset-password?token=tok123');

    // Priority 2: non-localhost config('app.url') wins when app_base_url is empty
    $setting->update(['app_base_url' => null]);
    config(['app.url' => 'https://broterhood.congelationvillamar.com']);
    $url2 = $service->buildResetUrl('tok123', 'user@villamar.ma', $setting);
    expect($url2)->toStartWith('https://broterhood.congelationvillamar.com/auth/reset-password?token=tok123');

    // Priority 3: live HTTP request host wins over http://localhost config('app.url')
    config(['app.url' => 'http://localhost']);
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $targetUser = makeUserWithRole(makeRole(false, [], 'Worker'), ['email' => 'hostcheck@villamar.ma']);
    Sanctum::actingAs($superAdmin);

    $res = $this->postJson("https://villamar.jupiter.local/api/admin/users/{$targetUser->id}/generate-reset-link", [
        'locale' => 'en',
    ]);
    $res->assertStatus(200);
    expect($res->json('reset_url'))->toStartWith('https://villamar.jupiter.local/auth/reset-password?token=');
    expect($res->json('reset_url'))->not->toContain('http://localhost');
});

test('super admin generate-reset-link creates single-use reset link, logs admin_manual_link, and completes full reset + login', function () {
    config(['app.url' => 'http://localhost']);

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['name' => 'Elbachir Admin']);
    $targetUser = makeUserWithRole(makeRole(false, [], 'Operator'), [
        'name' => 'Hassan Operator',
        'email' => 'hassan@villamar.ma',
        'is_active' => true,
        'password' => Hash::make('OldManualPass123!'),
    ]);
    $disabledUser = makeUserWithRole(makeRole(false, [], 'Disabled'), [
        'name' => 'Inactive Staff',
        'email' => 'inactive-link@villamar.ma',
        'is_active' => false,
    ]);

    Sanctum::actingAs($superAdmin);

    // Disabled user rejected with 422
    $this->postJson("/api/admin/users/{$disabledUser->id}/generate-reset-link", ['locale' => 'fr'])
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    // Active user generates canonical single-use link on live domain
    $genRes = $this->postJson("https://villamar.jupiter.local/api/admin/users/{$targetUser->id}/generate-reset-link", [
        'locale' => 'fr',
    ]);
    $genRes->assertStatus(200)->assertJson([
        'success' => true,
        'expire_minutes' => 60,
        'locale' => 'fr',
        'log' => [
            'user_id' => $targetUser->id,
            'email' => 'hassan@villamar.ma',
            'initiated_by' => $superAdmin->id,
            'channel' => 'admin_manual_link',
            'status' => 'sent',
            'locale' => 'fr',
        ],
    ]);

    $resetUrl = (string) $genRes->json('reset_url');
    expect($resetUrl)->toStartWith('https://villamar.jupiter.local/auth/reset-password?token=');
    expect($genRes->json('whatsapp_text'))->toContain('Hassan Operator');
    expect($genRes->json('whatsapp_text'))->toContain($resetUrl);
    expect($genRes->json('whatsapp_text'))->toContain('60 minutes');

    $parsedQuery = [];
    parse_str((string) parse_url($resetUrl, PHP_URL_QUERY), $parsedQuery);
    $plainToken = $parsedQuery['token'] ?? '';
    expect(strlen($plainToken))->toBe(64);

    // Token stored hashed in password_reset_tokens
    $tokenRow = DB::table('password_reset_tokens')->where('email', 'hassan@villamar.ma')->first();
    expect($tokenRow)->not->toBeNull();
    expect($tokenRow->token)->not->toBe($plainToken);
    expect(Hash::check($plainToken, $tokenRow->token))->toBeTrue();

    // Validate token
    $this->postJson('/api/auth/reset-password/validate', [
        'email' => 'hassan@villamar.ma',
        'token' => $plainToken,
    ])->assertStatus(200)->assertJson([
        'valid' => true,
        'user_name' => 'Hassan Operator',
    ]);

    // Complete password reset
    $this->postJson('/api/auth/reset-password', [
        'email' => 'hassan@villamar.ma',
        'token' => $plainToken,
        'password' => 'ManualResetPass#2026',
        'password_confirmation' => 'ManualResetPass#2026',
    ])->assertStatus(200)->assertJson(['success' => true]);

    // Single-use enforcement
    $this->postJson('/api/auth/reset-password', [
        'email' => 'hassan@villamar.ma',
        'token' => $plainToken,
        'password' => 'SecondAttempt#2026',
        'password_confirmation' => 'SecondAttempt#2026',
    ])->assertStatus(422);

    // Log marked as used
    $log = PasswordResetLog::where('email', 'hassan@villamar.ma')->latest('id')->first();
    expect($log->channel)->toBe('admin_manual_link');
    expect($log->used_at)->not->toBeNull();

    // User logs in with new password
    $this->postJson('/api/login', [
        'email' => 'hassan@villamar.ma',
        'password' => 'ManualResetPass#2026',
    ])->assertStatus(201);
});

test('MailSetting toSafeArray exposes is_configured and missing_requirements across smtp, google_script, brevo, resend, and log', function () {
    // SMTP incomplete vs complete
    $smtpIncomplete = new MailSetting([
        'mailer' => 'smtp',
        'host' => '',
        'port' => 0,
        'password' => 'top-secret-smtp-pass',
        'from_address' => '',
        'is_active' => true,
    ]);
    $smtpIncompleteSafe = $smtpIncomplete->toSafeArray();
    expect($smtpIncompleteSafe['is_configured'])->toBeFalse();
    expect($smtpIncompleteSafe['missing_requirements'])->toBe(['host', 'port', 'from_address']);
    expect($smtpIncompleteSafe)->not->toHaveKey('password');
    expect($smtpIncompleteSafe)->not->toHaveKey('api_key');

    $smtpComplete = new MailSetting([
        'mailer' => 'smtp',
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    expect($smtpComplete->toSafeArray()['is_configured'])->toBeTrue();
    expect($smtpComplete->toSafeArray()['missing_requirements'])->toBe([]);

    // Google Script: missing all, /dev URL, optional secret (no api_key), and complete with secret
    $gsMissing = new MailSetting([
        'mailer' => 'google_script',
        'webhook_url' => '',
        'api_key' => null,
        'from_address' => '',
    ]);
    expect($gsMissing->toSafeArray()['is_configured'])->toBeFalse();
    expect($gsMissing->toSafeArray()['missing_requirements'])->toBe(['webhook_url', 'from_address']);

    $gsDev = new MailSetting([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbDemo/dev',
        'api_key' => 'gs-secret-abc',
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    expect($gsDev->toSafeArray()['is_configured'])->toBeFalse();
    expect($gsDev->toSafeArray()['missing_requirements'])->toBe(['webhook_url']);

    $gsOptionalSecret = new MailSetting([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbDemo/exec',
        'api_key' => null,
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    $gsOptionalSecretSafe = $gsOptionalSecret->toSafeArray();
    expect($gsOptionalSecretSafe['is_configured'])->toBeTrue();
    expect($gsOptionalSecretSafe['missing_requirements'])->toBe([]);
    expect($gsOptionalSecretSafe['has_api_key'])->toBeFalse();

    $gsComplete = new MailSetting([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbDemo/exec',
        'api_key' => 'gs-secret-abc',
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    $gsCompleteSafe = $gsComplete->toSafeArray();
    expect($gsCompleteSafe['is_configured'])->toBeTrue();
    expect($gsCompleteSafe['missing_requirements'])->toBe([]);
    expect($gsCompleteSafe['has_api_key'])->toBeTrue();
    expect($gsCompleteSafe)->not->toHaveKey('api_key');
    expect($gsCompleteSafe)->not->toHaveKey('password');

    // Brevo: missing key vs complete
    $brevoIncomplete = new MailSetting([
        'mailer' => 'brevo',
        'api_key' => null,
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    expect($brevoIncomplete->toSafeArray()['is_configured'])->toBeFalse();
    expect($brevoIncomplete->toSafeArray()['missing_requirements'])->toBe(['api_key']);

    $brevoComplete = new MailSetting([
        'mailer' => 'brevo',
        'api_key' => 'xkeysib-123',
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    expect($brevoComplete->toSafeArray()['is_configured'])->toBeTrue();
    expect($brevoComplete->toSafeArray()['missing_requirements'])->toBe([]);
    expect($brevoComplete->toSafeArray())->not->toHaveKey('api_key');

    // Resend: missing key + from_address vs complete
    $resendIncomplete = new MailSetting([
        'mailer' => 'resend',
        'api_key' => null,
        'from_address' => '',
    ]);
    expect($resendIncomplete->toSafeArray()['is_configured'])->toBeFalse();
    expect($resendIncomplete->toSafeArray()['missing_requirements'])->toBe(['api_key', 'from_address']);

    $resendComplete = new MailSetting([
        'mailer' => 'resend',
        'api_key' => 're_123',
        'from_address' => 'bachirvillamar@gmail.com',
    ]);
    expect($resendComplete->toSafeArray()['is_configured'])->toBeTrue();
    expect($resendComplete->toSafeArray()['missing_requirements'])->toBe([]);
    expect($resendComplete->toSafeArray())->not->toHaveKey('api_key');

    // Log mailer
    $logIncomplete = new MailSetting([
        'mailer' => 'log',
        'from_address' => '',
    ]);
    expect($logIncomplete->toSafeArray()['is_configured'])->toBeFalse();
    expect($logIncomplete->toSafeArray()['missing_requirements'])->toBe(['from_address']);
});

test('google_script rejects /dev and editor URLs on update and sendViaGoogleScript, and dispatches cleanly without shared secret', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    Sanctum::actingAs($superAdmin);

    // 1. PUT /api/admin/mail-settings rejects /dev, /edit, and macros/echo URLs with 422
    foreach ([
        'https://script.google.com/macros/s/AKfycbDemo123/dev',
        'https://script.google.com/home/projects/abc123/edit',
        'https://script.googleusercontent.com/macros/echo?user_content_key=temp123',
    ] as $badUrl) {
        $res = $this->putJson('/api/admin/mail-settings', [
            'mailer' => 'google_script',
            'webhook_url' => $badUrl,
            'from_address' => 'bachirvillamar@gmail.com',
            'from_name' => 'Jupiter ERP',
            'reset_expire_minutes' => 60,
            'is_active' => true,
        ]);
        $res->assertStatus(422)->assertJsonValidationErrors(['webhook_url']);
        expect($res->json('errors.webhook_url.0'))->toContain('Deploy -> New deployment -> Web app');
        expect($res->json('errors.webhook_url.0'))->toContain('/exec');
    }

    // 2. Partial update with empty webhook_url remains allowed for saving draft settings
    $partialRes = $this->putJson('/api/admin/mail-settings', [
        'mailer' => 'google_script',
        'webhook_url' => '',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP',
        'reset_expire_minutes' => 60,
        'is_active' => true,
    ]);
    $partialRes->assertStatus(200);
    expect($partialRes->json('mail_setting.is_configured'))->toBeFalse();
    expect($partialRes->json('mail_setting.missing_requirements'))->toContain('webhook_url');

    // 3. sendViaGoogleScript throws actionable RuntimeException on /dev URL without hitting HTTP
    Http::fake([
        'https://script.google.com/macros/s/AKfycbDemo123/exec' => Http::response([
            'success' => true,
            'message' => 'Email sent successfully',
        ], 200),
    ]);
    $service = app(DynamicMailService::class);
    $support = $service->getSupportContact();
    $mailable = new TestSmtpMail('script.google.com', 443, 'https', 'bachirvillamar@gmail.com', 'Jupiter ERP', 'Admin', $support, 'en');

    $devSetting = new MailSetting([
        'mailer' => 'google_script',
        'webhook_url' => '  https://script.google.com/macros/s/AKfycbDemo123/dev  ',
        'api_key' => 'secret-xyz',
        'from_address' => 'bachirvillamar@gmail.com',
        'is_active' => true,
    ]);

    expect(fn () => $service->sendMailable('ops@villamar.ma', $mailable, $devSetting))
        ->toThrow(RuntimeException::class, 'Deploy -> New deployment -> Web app');
    Http::assertNothingSent();

    // 4. sendViaGoogleScript dispatches cleanly when shared secret (api_key) is empty/null
    MailSetting::current()->update([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbDemo123/exec',
        'api_key' => null,
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP',
        'is_active' => true,
    ]);

    $testRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $testRes->assertStatus(200)->assertJson([
        'success' => true,
        'mail_setting' => [
            'is_configured' => true,
            'has_api_key' => false,
            'last_test_status' => 'success',
        ],
    ]);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === 'https://script.google.com/macros/s/AKfycbDemo123/exec'
        && $request['secret'] === ''
        && $request['to'] === 'ops@villamar.ma');
});

test('google_script follows 302 Found redirect to script.googleusercontent.com cleanly via Http::fake and logs sent', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['name' => 'Elbachir Admin']);
    $targetUser = makeUserWithRole(makeRole(false, [], 'Worker'), [
        'name' => 'Omar Worker',
        'email' => 'omar@villamar.ma',
        'is_active' => true,
    ]);
    Sanctum::actingAs($superAdmin);

    MailSetting::current()->update([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbRedirectTest/exec',
        'api_key' => 'redirect-secret-123',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP — Villamar',
        'is_active' => true,
    ]);

    Http::fake([
        'https://script.google.com/macros/s/AKfycbRedirectTest/exec' => Http::sequence()
            ->push('', 302, ['Location' => 'https://script.googleusercontent.com/macros/echo?user_content_key=demo_redirect']),
        'https://script.googleusercontent.com/macros/echo*' => Http::sequence()
            ->push(['success' => true, 'id' => 'redirected-ok-1'], 200),
    ]);

    $res = $this->postJson("/api/admin/users/{$targetUser->id}/send-password-reset", [
        'locale' => 'en',
    ]);

    $res->assertStatus(200)->assertJson([
        'success' => true,
        'smtp_port_blocked' => false,
        'transport_not_configured' => false,
        'log' => [
            'user_id' => $targetUser->id,
            'email' => 'omar@villamar.ma',
            'channel' => 'admin_resend',
            'status' => 'sent',
            'locale' => 'en',
        ],
    ]);

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://script.google.com/macros/s/AKfycbRedirectTest/exec'
        && $request['secret'] === 'redirect-secret-123'
        && $request['to'] === 'omar@villamar.ma');
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://script.googleusercontent.com/macros/echo?user_content_key=demo_redirect');
});

test('test and send-password-reset return transport_not_configured true when google_script has no webhook_url or delivery is disabled', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $targetUser = makeUserWithRole(makeRole(false, [], 'Worker'), [
        'email' => 'unconfigured@villamar.ma',
        'is_active' => true,
    ]);
    Sanctum::actingAs($superAdmin);

    $setting = MailSetting::current();
    $setting->update([
        'mailer' => 'google_script',
        'webhook_url' => null,
        'api_key' => null,
        'from_address' => 'bachirvillamar@gmail.com',
        'is_active' => true,
    ]);

    $testRes = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'admin@villamar.ma',
        'locale' => 'en',
    ]);
    $testRes->assertStatus(422)->assertJson([
        'success' => false,
        'gmail_app_password_hint' => false,
        'smtp_port_blocked' => false,
        'transport_not_configured' => true,
    ]);
    expect($testRes->json('error'))->toContain('webhook URL is missing');

    $sendRes = $this->postJson("/api/admin/users/{$targetUser->id}/send-password-reset", [
        'locale' => 'en',
    ]);
    $sendRes->assertStatus(422)->assertJson([
        'success' => false,
        'gmail_app_password_hint' => false,
        'smtp_port_blocked' => false,
        'transport_not_configured' => true,
        'log' => [
            'status' => 'failed',
            'email' => 'unconfigured@villamar.ma',
        ],
    ]);
    expect($sendRes->json('error'))->toContain('webhook URL is missing');

    // Disabled by administrator also yields transport_not_configured: true
    $setting->update(['is_active' => false]);
    $disabledRes = $this->postJson("/api/admin/users/{$targetUser->id}/send-password-reset", [
        'locale' => 'en',
    ]);
    $disabledRes->assertStatus(422)->assertJson([
        'success' => false,
        'transport_not_configured' => true,
    ]);

    // diagnoseSmtpException detects all missing configuration messages
    $service = app(DynamicMailService::class);
    foreach ([
        'Gmail HTTPS Bridge webhook URL is missing or invalid.',
        'Brevo API key is missing.',
        'Google Apps Script shared secret is missing.',
        'Google Apps Script /dev URL detected.',
        'Outgoing mail delivery is currently disabled by administrator.',
    ] as $msg) {
        $diag = $service->diagnoseSmtpException(new RuntimeException($msg), $setting);
        expect($diag['transport_not_configured'])->toBeTrue();
        expect($diag['smtp_port_blocked'])->toBeFalse();
        expect($diag['gmail_app_password_hint'])->toBeFalse();
    }
});

test('google_script HTTP 401/403, missing doPost(e) 200 HTML, and HTML error responses return actionable guidance without raw JS leaks', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['name' => 'Super Admin']);
    Sanctum::actingAs($superAdmin);

    MailSetting::current()->update([
        'mailer' => 'google_script',
        'webhook_url' => 'https://script.google.com/macros/s/AKfycbAuthGateTest/exec',
        'api_key' => 'bridge-access-secret-777',
        'from_address' => 'bachirvillamar@gmail.com',
        'from_name' => 'Jupiter ERP — Villamar',
        'is_active' => true,
    ]);

    Http::fake([
        'https://script.google.com/macros/s/AKfycbAuthGateTest/exec' => Http::sequence()
            ->push(
                "<html><script>window['ppConfig']={}</script></html>",
                401,
                ['Content-Type' => 'text/html; charset=UTF-8']
            )
            ->push(
                '<html lang="en"><body><a href="https://accounts.google.com/ServiceLogin">Sign in</a></body></html>',
                403,
                ['Content-Type' => 'text/html']
            )
            ->push(
                "<html><body><script>window['ppConfig']={};</script><div>خطأ تعذر العثور على دالة النص البرمجي: doPost</div></body></html>",
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            )
            ->push(
                '<html><head><style>.err{color:red}</style></head><body><script>var hidden=true;</script><div>Google Apps Script returned unexpected HTML error page</div></body></html>',
                200,
                ['Content-Type' => 'text/html']
            )
            ->push(
                '<html><head><style>body{margin:0}</style></head><body><script>var emptyVisible=1;</script></body></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
    ]);

    // 1. HTTP 401 with Google ppConfig HTML -> 422 with clear "Who has access" -> "Anyone" guidance, zero raw JS leakage
    $res401 = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $res401->assertStatus(422)->assertJson([
        'success' => false,
        'gmail_app_password_hint' => false,
        'smtp_port_blocked' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    $error401 = (string) $res401->json('error');
    expect($error401)->toContain('HTTP 401');
    expect($error401)->toContain('Google Sign-In required');
    expect($error401)->toContain('Deploy -> Manage deployments -> Edit (pencil icon)');
    expect($error401)->toContain('Who has access');
    expect($error401)->toContain('Only myself');
    expect($error401)->toContain('Anyone');
    expect($res401->json('mail_setting.last_test_error'))->toBe($error401);
    expect($res401->getContent())->not->toContain('ppConfig');
    expect($res401->getContent())->not->toContain('<script');
    expect($res401->getContent())->not->toContain('<html');
    expect($res401->getContent())->not->toContain('bridge-access-secret-777');

    // 2. HTTP 403 with ServiceLogin HTML -> 422 with same actionable guidance, zero HTML/login URL leakage
    $res403 = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $res403->assertStatus(422)->assertJson([
        'success' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    expect((string) $res403->json('error'))->toContain('HTTP 403');
    expect((string) $res403->json('error'))->toContain('Who has access');
    expect((string) $res403->json('error'))->toContain('Anyone');
    expect($res403->getContent())->not->toContain('ServiceLogin');
    expect($res403->getContent())->not->toContain('accounts.google.com');

    // 3. HTTP 200 OK HTML reporting missing doPost (even alongside ppConfig script) -> 422 with doPost(e) + New version guidance, zero JS leak
    $res200DoPost = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $res200DoPost->assertStatus(422)->assertJson([
        'success' => false,
        'gmail_app_password_hint' => false,
        'smtp_port_blocked' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    $errorDoPost = (string) $res200DoPost->json('error');
    expect($errorDoPost)->toContain('doPost(e)');
    expect($errorDoPost)->toContain('Version: New version');
    expect($errorDoPost)->toContain('Code.gs');
    expect($res200DoPost->json('mail_setting.last_test_error'))->toBe($errorDoPost);
    expect($res200DoPost->getContent())->not->toContain('ppConfig');
    expect($res200DoPost->getContent())->not->toContain('<script');

    // 4. HTTP 200 OK HTML with visible non-doPost error -> strips <script>/<style> and surfaces visible error + Anyone hint
    $res200Html = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $res200Html->assertStatus(422)->assertJson([
        'success' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    expect((string) $res200Html->json('error'))->toContain('Gmail HTTPS Bridge returned an HTML page instead of JSON');
    expect((string) $res200Html->json('error'))->toContain('Google Apps Script returned unexpected HTML error page');
    expect((string) $res200Html->json('error'))->toContain('Who has access: Anyone');
    expect($res200Html->getContent())->not->toContain('var hidden');
    expect($res200Html->getContent())->not->toContain('color:red');

    // 5. HTTP 200 OK HTML with no visible text after stripping <script>/<style> -> falls back cleanly to Anyone hint
    $res200EmptyHtml = $this->postJson('/api/admin/mail-settings/test', [
        'recipient_email' => 'ops@villamar.ma',
        'locale' => 'en',
    ]);
    $res200EmptyHtml->assertStatus(422)->assertJson([
        'success' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    expect((string) $res200EmptyHtml->json('error'))->toContain('Gmail HTTPS Bridge returned an HTML page instead of JSON. Ensure your Google Apps Script Web App is deployed');
    expect((string) $res200EmptyHtml->json('error'))->toContain('Who has access: Anyone');
    expect($res200EmptyHtml->getContent())->not->toContain('emptyVisible');
});
