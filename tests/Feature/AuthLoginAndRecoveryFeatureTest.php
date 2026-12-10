<?php

use App\Events\ModelChanged;
use App\Mail\PasswordResetMail;
use App\Models\CompanySetting;
use App\Models\PasswordResetLog;
use App\Models\Role;
use App\Models\User;
use App\Services\DynamicMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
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
        'can_recover_password' => true,
        'daily_recovery_limit' => 10,
        'password' => Hash::make('OldPassword123!'),
    ], $overrides));
}

beforeEach(function () {
    RateLimiter::clear('login:test@test.com|127.0.0.1');
    RateLimiter::clear('login:locked@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:forgot@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:limit@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:blocked@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:quota@example.com|127.0.0.1');
    RateLimiter::clear('forgot-password:inactive@example.com|127.0.0.1');
});

test('migration drops mail_settings, adds user recovery limit/access columns, and seeds company policy defaults', function () {
    expect(Schema::hasTable('mail_settings'))->toBeFalse();
    expect(Schema::hasTable('password_reset_logs'))->toBeTrue();
    expect(Schema::hasTable('password_reset_tokens'))->toBeTrue();
    expect(Schema::hasColumn('users', 'can_recover_password'))->toBeTrue();
    expect(Schema::hasColumn('users', 'daily_recovery_limit'))->toBeTrue();

    expect(CompanySetting::getValue('support_contact_name'))->toBe('ELBACHIR NOUBAA');
    expect(CompanySetting::getValue('support_phone'))->toBe('+212 616-550828');
    expect(CompanySetting::getValue('support_whatsapp'))->toBe('+212 616-550828');
    expect(CompanySetting::getValue('support_email'))->toBe('bachirvillamar@gmail.com');
    expect(CompanySetting::getValue('recovery_reset_expire_minutes'))->toBe('60');
    expect(CompanySetting::getValue('recovery_default_daily_limit'))->toBe('10');
    expect(CompanySetting::getValue('recovery_mail_active'))->toBe('1');
});

test('DynamicMailService getSmtpSummary reads mail config without exposing secrets, .env, or framework details', function () {
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.gmail.com',
        'mail.mailers.smtp.port' => 465,
        'mail.mailers.smtp.scheme' => 'smtps',
        'mail.mailers.smtp.username' => 'bachirakf@gmail.com',
        'mail.mailers.smtp.password' => 'super-secret-app-pass-1234',
        'mail.from.address' => 'bachirakf@gmail.com',
        'mail.from.name' => 'Atlantic Kan Fish',
    ]);

    $summary = app(DynamicMailService::class)->getSmtpSummary();
    $json = json_encode($summary);

    expect($summary['mailer'])->toBe('smtp');
    expect($summary['transport'])->toBe('smtp');
    expect($summary['supported_transports'])->toBe(['smtp']);
    expect($summary['host'])->toBe('smtp.gmail.com');
    expect($summary['port'])->toBe(465);
    expect($summary['encryption'])->toBe('smtps');
    expect($summary['username'])->toBe('bachirakf@gmail.com');
    expect($summary['from_address'])->toBe('bachirakf@gmail.com');
    expect($summary['from_name'])->toBe('Atlantic Kan Fish');
    expect($summary['has_password'])->toBeTrue();
    expect($summary['configured'])->toBeTrue();
    expect($summary['reset_expire_minutes'])->toBe(60);
    expect($summary['default_daily_limit'])->toBe(10);
    expect($summary['is_active'])->toBeTrue();
    expect($summary)->not->toHaveKey('password');
    expect($summary)->not->toHaveKey('config_source');
    expect($json)->not->toContain('super-secret-app-pass-1234');
    expect(strtolower($json))->not->toContain('.env');
    expect(strtolower($json))->not->toContain('laravel');
    expect(strtolower($json))->not->toContain('facade');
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

        $json = $res->json();
        expect($json)->not->toHaveKey('ice');
        expect($json)->not->toHaveKey('iban');
        expect($json)->not->toHaveKey('bank_account_number');
        expect($json)->not->toHaveKey('password');
    }
});

test('company settings update persists support contact fields and validates support email', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    Sanctum::actingAs($superAdmin);

    $this->putJson('/api/company-settings', [
        'support_email' => 'not-an-email',
    ])->assertStatus(422)->assertJsonValidationErrors(['support_email']);

    $okRes = $this->putJson('/api/company-settings', [
        'support_contact_name' => 'ELBACHIR SUPPORT',
        'support_phone' => '+212 600-112233',
        'support_whatsapp' => '+212 600-112233',
        'support_email' => 'support@villamar.ma',
    ]);
    $okRes->assertStatus(200);
    expect($okRes->json('settings.support_contact_name'))->toBe('ELBACHIR SUPPORT');

    $this->getJson('/api/public/company-branding')->assertStatus(200)->assertJson([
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

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/login', [
            'email' => 'locked@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(401)->assertJson(['message' => 'email or password not correct']);
    }

    $throttled = $this->postJson('/api/login', [
        'email' => 'locked@example.com',
        'password' => 'CorrectPass123!',
    ]);
    $throttled->assertStatus(429);
    expect($throttled->json('retry_after'))->toBeGreaterThan(0);

    RateLimiter::clear('login:locked@example.com|127.0.0.1');
    $success = $this->postJson('/api/login', [
        'email' => 'locked@example.com',
        'password' => 'CorrectPass123!',
    ]);
    $success->assertStatus(201);
    expect($success->json('token'))->not->toBeEmpty();

    $user->update(['is_active' => false]);
    $this->postJson('/api/login', [
        'email' => 'locked@example.com',
        'password' => 'CorrectPass123!',
    ])->assertStatus(403)->assertJson([
        'message' => 'account_disabled',
        'disabled' => true,
    ]);
});

test('self-service forgot password sends localized PasswordResetMail, stores hashed token, logs event, and enforces rate limit', function () {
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
            && $mail->recipientName === 'Karim Operator'
            && $mail->isAdminInitiated === false
            && str_contains($html, 'Créer un nouveau mot de passe')
            && str_contains($html, 'ELBACHIR NOUBAA');
    });

    $parsedQuery = [];
    parse_str((string) parse_url((string) $capturedResetUrl, PHP_URL_QUERY), $parsedQuery);
    $plainToken = $parsedQuery['token'] ?? '';
    expect(strlen($plainToken))->toBe(64);

    $tokenRow = DB::table('password_reset_tokens')->where('email', 'forgot@example.com')->first();
    expect($tokenRow)->not->toBeNull();
    expect(Hash::check($plainToken, $tokenRow->token))->toBeTrue();

    $log = PasswordResetLog::where('email', 'forgot@example.com')->latest('id')->first();
    expect($log)->not->toBeNull();
    expect($log->status)->toBe('sent');
    expect($log->channel)->toBe('self_request');
    expect($log->locale)->toBe('fr');

    // Non-existent email returns 200 without dispatching mail
    Mail::fake();
    $this->postJson('/api/auth/forgot-password', [
        'email' => 'nonexistent@example.com',
        'locale' => 'en',
    ])->assertStatus(200)->assertJson(['success' => true]);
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

test('per-user recovery disable blocks forgot-password, invalidates prior links immediately, and restores when re-enabled', function () {
    Mail::fake();
    Event::fake([ModelChanged::class]);

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['email' => 'boss@villamar.ma']);
    $user = makeUserWithRole(makeRole(false, [], 'Worker'), [
        'name' => 'Blocked User',
        'email' => 'blocked@example.com',
    ]);

    // First issue a valid reset token while enabled
    $capturedToken = null;
    $this->postJson('/api/auth/forgot-password', [
        'email' => 'blocked@example.com',
        'locale' => 'en',
    ])->assertStatus(200);

    Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$capturedToken) {
        $q = [];
        parse_str((string) parse_url($mail->resetUrl, PHP_URL_QUERY), $q);
        $capturedToken = $q['token'] ?? null;
        return true;
    });

    // Admin disables recovery for this user -> deletes tokens, broadcasts User updated
    Sanctum::actingAs($superAdmin);
    $toggleRes = $this->patchJson("/api/admin/users/{$user->id}/toggle-recovery", [
        'can_recover_password' => false,
    ]);
    $toggleRes->assertStatus(200)->assertJson([
        'success' => true,
        'user' => [
            'id' => $user->id,
            'can_recover_password' => false,
        ],
        'summary' => [
            'can_recover_password' => false,
        ],
    ]);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'User' && $e->action === 'updated' && $e->recordId === $user->id);
    expect(DB::table('password_reset_tokens')->where('email', 'blocked@example.com')->exists())->toBeFalse();

    // Even if an old token row existed, validateResetToken and resetPassword must block with recovery_disabled
    DB::table('password_reset_tokens')->insert([
        'email' => 'blocked@example.com',
        'token' => Hash::make((string) $capturedToken),
        'created_at' => now(),
    ]);

    $this->postJson('/api/auth/reset-password/validate', [
        'email' => 'blocked@example.com',
        'token' => $capturedToken,
    ])->assertStatus(200)->assertJson([
        'valid' => false,
        'reason' => 'recovery_disabled',
    ]);

    $this->postJson('/api/auth/reset-password', [
        'email' => 'blocked@example.com',
        'token' => $capturedToken,
        'password' => 'StrongPass#2026',
        'password_confirmation' => 'StrongPass#2026',
    ])->assertStatus(403)->assertJson([
        'success' => false,
        'recovery_disabled' => true,
        'reason' => 'recovery_disabled',
    ]);

    // Self-service forgot-password records 'blocked' log, does NOT send mail, returns 403
    Mail::fake();
    $forgotBlocked = $this->postJson('/api/auth/forgot-password', [
        'email' => 'blocked@example.com',
        'locale' => 'en',
    ]);
    $forgotBlocked->assertStatus(403)->assertJson([
        'success' => false,
        'recovery_disabled' => true,
        'mail_error' => 'recovery_disabled',
    ]);
    expect($forgotBlocked->json('support.support_contact_name'))->toBe('ELBACHIR NOUBAA');
    Mail::assertNothingSent();

    $blockedLog = PasswordResetLog::where('email', 'blocked@example.com')->where('status', 'blocked')->latest('id')->first();
    expect($blockedLog)->not->toBeNull();
    expect($blockedLog->channel)->toBe('self_request');

    // Admin send-password-reset also returns 422 and logs 'blocked'
    $adminBlocked = $this->postJson("/api/admin/users/{$user->id}/send-password-reset", ['locale' => 'en']);
    $adminBlocked->assertStatus(422)->assertJson([
        'success' => false,
        'recovery_disabled' => true,
        'log' => ['status' => 'blocked'],
    ]);
    Mail::assertNothingSent();

    // Re-enabling restores both admin resend and self-service recovery
    $this->patchJson("/api/admin/users/{$user->id}/toggle-recovery", [
        'can_recover_password' => true,
    ])->assertStatus(200)->assertJson([
        'user' => ['can_recover_password' => true],
    ]);

    $this->postJson("/api/admin/users/{$user->id}/send-password-reset", ['locale' => 'en'])
        ->assertStatus(200)
        ->assertJson(['success' => true, 'log' => ['status' => 'sent']]);
    $this->postJson('/api/auth/forgot-password', [
        'email' => 'blocked@example.com',
        'locale' => 'en',
    ])->assertStatus(200)->assertJson(['success' => true, 'mail_sent' => true]);
    Mail::assertSent(PasswordResetMail::class, 2);
});

test('per-user daily recovery limit blocks requests at quota, records blocked log, and ignores yesterday or failed/blocked logs', function () {
    Mail::fake();

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $user = makeUserWithRole(makeRole(false, [], 'Worker'), [
        'email' => 'quota@example.com',
        'daily_recovery_limit' => 2,
    ]);

    // Yesterday's 'sent' log + today's 'failed' and 'blocked' logs must NOT consume today's limit
    $yesterdayLog = PasswordResetLog::create([
        'user_id' => $user->id,
        'email' => $user->email,
        'channel' => 'self_request',
        'status' => 'sent',
        'locale' => 'en',
    ]);
    DB::table('password_reset_logs')
        ->where('id', $yesterdayLog->id)
        ->update(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);

    PasswordResetLog::create([
        'user_id' => $user->id,
        'email' => $user->email,
        'channel' => 'self_request',
        'status' => 'failed',
        'locale' => 'en',
    ]);
    PasswordResetLog::create([
        'user_id' => $user->id,
        'email' => $user->email,
        'channel' => 'self_request',
        'status' => 'blocked',
        'locale' => 'en',
    ]);

    $usageBefore = app(DynamicMailService::class)->getDailyRecoveryUsage($user);
    expect($usageBefore['limit'])->toBe(2);
    expect($usageBefore['sent_today'])->toBe(0);
    expect($usageBefore['remaining_today'])->toBe(2);
    expect($usageBefore['limit_reached'])->toBeFalse();

    // Requests 1 & 2 succeed
    $this->postJson('/api/auth/forgot-password', ['email' => 'quota@example.com'])->assertStatus(200);
    $this->postJson('/api/auth/forgot-password', ['email' => 'quota@example.com'])->assertStatus(200);
    Mail::assertSent(PasswordResetMail::class, 2);

    // Request 3 hits daily limit -> 429 + 'blocked' log + NO mail
    Mail::fake();
    $limitRes = $this->postJson('/api/auth/forgot-password', ['email' => 'quota@example.com']);
    $limitRes->assertStatus(429)->assertJson([
        'success' => false,
        'daily_limit_reached' => true,
        'mail_error' => 'daily_limit_reached',
        'daily_limit' => 2,
        'sent_today' => 2,
    ]);
    Mail::assertNothingSent();

    $blockedLog = PasswordResetLog::where('email', 'quota@example.com')->where('status', 'blocked')->latest('id')->first();
    expect($blockedLog->error_message)->toBe('Daily recovery mail limit reached (2/2).');

    // Admin send also blocked with 422 + 'blocked' log + NO mail until admin raises limit
    Sanctum::actingAs($superAdmin);
    Mail::fake();
    $this->postJson("/api/admin/users/{$user->id}/send-password-reset", ['locale' => 'en'])
        ->assertStatus(422)
        ->assertJson([
            'success' => false,
            'daily_limit_reached' => true,
            'daily_limit' => 2,
            'sent_today' => 2,
            'log' => [
                'status' => 'blocked',
                'channel' => 'admin_resend',
            ],
        ]);
    Mail::assertNothingSent();

    // PATCH /api/admin/users/{user}/recovery-limit enforces 1..500 range
    $this->patchJson("/api/admin/users/{$user->id}/recovery-limit", [
        'daily_recovery_limit' => 0,
    ])->assertStatus(422)->assertJsonValidationErrors(['daily_recovery_limit']);
    $this->patchJson("/api/admin/users/{$user->id}/recovery-limit", [
        'daily_recovery_limit' => 501,
    ])->assertStatus(422)->assertJsonValidationErrors(['daily_recovery_limit']);

    // Boundary 1 and 500 succeed, then set to 5 for quota recovery test
    $this->patchJson("/api/admin/users/{$user->id}/recovery-limit", [
        'daily_recovery_limit' => 1,
    ])->assertStatus(200);
    $this->patchJson("/api/admin/users/{$user->id}/recovery-limit", [
        'daily_recovery_limit' => 500,
    ])->assertStatus(200);

    // Raise limit via PATCH /api/admin/users/{user}/recovery-limit
    $raiseRes = $this->patchJson("/api/admin/users/{$user->id}/recovery-limit", [
        'daily_recovery_limit' => 5,
    ]);
    $raiseRes->assertStatus(200)->assertJson([
        'success' => true,
        'user' => [
            'daily_recovery_limit' => 5,
            'sent_today' => 2,
            'remaining_today' => 3,
        ],
        'summary' => [
            'daily_recovery_limit' => 5,
            'sent_today' => 2,
            'remaining_today' => 3,
            'limit_reached' => false,
        ],
    ]);

    // Now both admin send and self-service forgot-password succeed immediately
    $this->postJson("/api/admin/users/{$user->id}/send-password-reset", ['locale' => 'en'])
        ->assertStatus(200)
        ->assertJson(['success' => true]);
    $this->postJson('/api/auth/forgot-password', [
        'email' => 'quota@example.com',
        'locale' => 'en',
    ])->assertStatus(200)->assertJson(['success' => true, 'mail_sent' => true]);
    Mail::assertSent(PasswordResetMail::class, 2);
});

test('recovery_mail_active false handles self-service gracefully and rejects admin send with 422', function () {
    Mail::fake();

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $user = makeUserWithRole(makeRole(false, [], 'Worker'), ['email' => 'inactive@example.com']);

    CompanySetting::setValue('recovery_mail_active', '0');

    $selfRes = $this->postJson('/api/auth/forgot-password', ['email' => 'inactive@example.com']);
    $selfRes->assertStatus(200)->assertJson([
        'success' => true,
        'mail_sent' => false,
        'mail_error' => 'recovery_inactive',
    ]);
    expect($selfRes->json('support.support_contact_name'))->toBe('ELBACHIR NOUBAA');
    Mail::assertNothingSent();

    Sanctum::actingAs($superAdmin);
    $this->postJson("/api/admin/users/{$user->id}/send-password-reset", ['locale' => 'en'])
        ->assertStatus(422)
        ->assertJson([
            'success' => false,
            'recovery_inactive' => true,
        ]);
    Mail::assertNothingSent();
});

test('reset token validation and completion updates password, revokes all Sanctum tokens, enforces single-use, and marks log used', function () {
    Mail::fake();

    $user = makeUserWithRole(makeRole(false, [], 'Analyst'), [
        'name' => 'Salma Analyst',
        'email' => 'salma@example.com',
        'password' => Hash::make('OldSecret123!'),
    ]);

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

    $this->postJson('/api/auth/reset-password/validate', [
        'email' => 'salma@example.com',
        'token' => 'wrong-token-value',
    ])->assertStatus(200)->assertJson([
        'valid' => false,
        'reason' => 'invalid',
    ]);

    $validRes = $this->postJson('/api/auth/reset-password/validate', [
        'email' => 'salma@example.com',
        'token' => $capturedToken,
    ]);
    $validRes->assertStatus(200)->assertJson([
        'valid' => true,
        'reason' => null,
        'user_name' => 'Salma Analyst',
    ]);

    $this->postJson('/api/auth/reset-password', [
        'email' => 'salma@example.com',
        'token' => $capturedToken,
        'password' => 'NewStrongPass#2026',
        'password_confirmation' => 'NewStrongPass#2026',
    ])->assertStatus(200)->assertJson(['success' => true]);

    $user->refresh();
    expect(Hash::check('NewStrongPass#2026', $user->password))->toBeTrue();
    expect($user->remember_token)->not->toBe($initialRememberToken);
    expect($user->tokens()->count())->toBe(0);
    expect(DB::table('password_reset_tokens')->where('email', 'salma@example.com')->exists())->toBeFalse();

    $log = PasswordResetLog::where('email', 'salma@example.com')->latest('id')->first();
    expect($log->used_at)->not->toBeNull();
});

test('all admin mail and recovery endpoints enforce strict is_super_admin guard (even blocking users.manage)', function () {
    $targetUser = makeUserWithRole(makeRole(false, [], 'Target'), ['email' => 'target@example.com']);
    $regularUser = makeUserWithRole(makeRole(false, ['dashboard.view'], 'Regular'), ['email' => 'regular@example.com']);
    $userManager = makeUserWithRole(makeRole(false, ['users.manage', 'users.roles'], 'UserManager'), ['email' => 'manager@example.com']);

    $endpoints = [
        ['GET', '/api/admin/mail-settings', []],
        ['PUT', '/api/admin/mail-settings', ['reset_expire_minutes' => 60, 'default_daily_limit' => 10, 'is_active' => true]],
        ['POST', '/api/admin/mail-settings/test', ['test_email' => 'a@b.com']],
        ['POST', '/api/admin/mail-settings/diagnostics', []],
        ['POST', '/api/admin/mail-settings/diagnose', []],
        ['GET', '/api/admin/mail-settings/preview?locale=en', []],
        ['GET', '/api/admin/mail-settings/preview-reset-email?locale=en', []],
        ['PATCH', "/api/admin/users/{$targetUser->id}/toggle-recovery", []],
        ['PATCH', "/api/admin/users/{$targetUser->id}/recovery-limit", ['daily_recovery_limit' => 15]],
        ['POST', "/api/admin/users/{$targetUser->id}/send-password-reset", ['locale' => 'en']],
        ['POST', "/api/admin/users/{$targetUser->id}/generate-reset-link", ['locale' => 'en']],
    ];

    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)->assertStatus(401);
    }

    Sanctum::actingAs($regularUser);
    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)->assertStatus(403);
    }

    Sanctum::actingAs($userManager);
    foreach ($endpoints as [$method, $uri, $payload]) {
        $this->json($method, $uri, $payload)->assertStatus(403);
    }
});

test('super admin index, policy update (including apply_default_to_all_users), test email, SMTP-only diagnostics, and preview work end-to-end', function () {
    Mail::fake();
    Event::fake([ModelChanged::class]);

    config([
        'mail.mailers.smtp.host' => 'smtp.gmail.com',
        'mail.mailers.smtp.port' => 465,
        'mail.mailers.smtp.scheme' => 'smtps',
        'mail.mailers.smtp.username' => 'bachirakf@gmail.com',
        'mail.mailers.smtp.password' => 'secret-smtp-pwd-999',
        'mail.from.address' => 'bachirakf@gmail.com',
        'mail.from.name' => 'Atlantic Kan Fish',
    ]);

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['email' => 'admin@villamar.ma']);
    $zeroLogUser = makeUserWithRole(makeRole(false, [], 'Staff'), [
        'email' => 'nologs@villamar.ma',
        'daily_recovery_limit' => 8,
    ]);
    Sanctum::actingAs($superAdmin);

    // 1. GET /api/admin/mail-settings includes ALL users even with 0 logs and redacts MAIL_PASSWORD
    $indexRes = $this->getJson('/api/admin/mail-settings');
    $indexRes->assertStatus(200);
    expect($indexRes->json('mail_setting.mailer'))->toBe('smtp');
    expect($indexRes->json('mail_setting.transport'))->toBe('smtp');
    expect($indexRes->json('mail_setting.supported_transports'))->toBe(['smtp']);
    expect($indexRes->json('mail_setting.has_password'))->toBeTrue();
    expect($indexRes->json('mail_setting'))->not->toHaveKey('password');
    expect($indexRes->getContent())->not->toContain('secret-smtp-pwd-999');
    expect($indexRes->json("user_recovery_summary.{$zeroLogUser->id}"))->toMatchArray([
        'user_id' => $zeroLogUser->id,
        'can_recover_password' => true,
        'daily_recovery_limit' => 8,
        'sent_today' => 0,
        'remaining_today' => 8,
        'limit_reached' => false,
        'total_count' => 0,
        'sent_count' => 0,
        'failed_count' => 0,
        'blocked_count' => 0,
        'last_status' => 'never',
        'status' => 'never',
    ]);

    // 2. PUT /api/admin/mail-settings validates 1..500 and updates policy + propagates to all users when requested
    $this->putJson('/api/admin/mail-settings', [
        'reset_expire_minutes' => 45,
        'default_daily_limit' => 0,
        'is_active' => true,
    ])->assertStatus(422)->assertJsonValidationErrors(['default_daily_limit']);
    $this->putJson('/api/admin/mail-settings', [
        'reset_expire_minutes' => 45,
        'default_daily_limit' => 501,
        'is_active' => true,
    ])->assertStatus(422)->assertJsonValidationErrors(['default_daily_limit']);

    $putRes = $this->putJson('/api/admin/mail-settings', [
        'reset_expire_minutes' => 45,
        'default_daily_limit' => 20,
        'is_active' => true,
        'apply_default_to_all_users' => true,
    ]);
    $putRes->assertStatus(200)->assertJson([
        'applied_to_all_users' => true,
        'mail_setting' => [
            'reset_expire_minutes' => 45,
            'default_daily_limit' => 20,
            'is_active' => true,
        ],
    ]);
    $zeroLogUser->refresh();
    expect($zeroLogUser->daily_recovery_limit)->toBe(20);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'User' && $e->action === 'updated');
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'CompanySetting' && $e->action === 'updated');

    // 3. POST /api/admin/mail-settings/test validates test_email and sends PasswordResetMail
    $this->postJson('/api/admin/mail-settings/test', ['test_email' => 'bad-email'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['test_email']);

    $testRes = $this->postJson('/api/admin/mail-settings/test', [
        'test_email' => 'verify@villamar.ma',
        'locale' => 'es',
    ]);
    $testRes->assertStatus(200)->assertJson([
        'success' => true,
        'mail_setting' => [
            'last_test_status' => 'success',
            'last_test_error' => null,
        ],
    ]);
    Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $mail) => $mail->hasTo('verify@villamar.ma') && $mail->isTest === true && $mail->mailLocale === 'es');

    // 4. POST /api/admin/mail-settings/diagnostics runs ONLY DNS + SMTP 465 + SMTP 587
    $mockService = Mockery::mock(DynamicMailService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $mockService->shouldReceive('probeDnsHost')->once()->with('smtp.gmail.com')->andReturn([
        'key' => 'dns_smtp',
        'label' => 'DNS (smtp.gmail.com)',
        'ok' => true,
        'latency_ms' => 12,
        'detail' => 'IPv4: 142.250.27.108',
    ]);
    $mockService->shouldReceive('probeSocket')->twice()->andReturn(
        ['ok' => true, 'latency_ms' => 45, 'detail' => 'Connected to 142.250.27.108:465 (TLS/SSL)'],
        ['ok' => false, 'latency_ms' => 2500, 'detail' => 'Failed 142.250.27.108:587: Timed out']
    );
    app()->instance(DynamicMailService::class, $mockService);

    $diagRes = $this->postJson('/api/admin/mail-settings/diagnostics');
    $diagRes->assertStatus(200)->assertJson([
        'host' => 'smtp.gmail.com',
        'smtp_reachable' => true,
        'port_465_reachable' => true,
        'port_587_reachable' => false,
    ]);
    $keys = array_column($diagRes->json('checks'), 'key');
    expect($keys)->toBe(['dns_smtp', 'smtp_465', 'smtp_587']);
    app()->forgetInstance(DynamicMailService::class);

    // 5. GET /api/admin/mail-settings/preview returns localized HTML + text in EN/FR/ES without framework or .env info
    foreach (['en' => 'Create New Password', 'fr' => 'Créer un nouveau mot de passe', 'es' => 'Crear nueva contraseña'] as $loc => $cta) {
        $prevRes = $this->getJson("/api/admin/mail-settings/preview?locale={$loc}");
        $prevRes->assertStatus(200);
        expect($prevRes->json('locale'))->toBe($loc);
        $html = (string) $prevRes->json('html');
        $text = (string) $prevRes->json('text');
        expect($html)->toContain($cta);
        expect($text)->not->toBeEmpty();

        foreach (['.env', 'laravel', 'facade', 'symfony', 'sanctum', 'vuetify'] as $forbidden) {
            expect(strtolower($html))->not->toContain($forbidden);
            expect(strtolower($text))->not->toContain($forbidden);
        }

        $testMail = new PasswordResetMail(
            userName: 'Test User',
            userEmail: 'verify@villamar.ma',
            resetUrl: 'https://villamar.jupiter.local/login',
            expireMinutes: 60,
            locale: $loc,
            isAdminInitiated: true,
            support: app(DynamicMailService::class)->getSupportContact(),
            isTest: true
        );
        $testHtml = $testMail->render();
        $testText = $testMail->renderText();
        foreach (['.env', 'laravel', 'facade', 'symfony', 'sanctum', 'vuetify', 'smtp.gmail.com'] as $forbidden) {
            expect(strtolower($testHtml))->not->toContain($forbidden);
            expect(strtolower($testText))->not->toContain($forbidden);
        }
    }
});

test('smtp failure diagnostics redact credentials, omit .env/PHP internals, and detect Gmail 535 and blocked ports', function () {
    config([
        'mail.mailers.smtp.host' => 'smtp.gmail.com',
        'mail.mailers.smtp.port' => 465,
        'mail.mailers.smtp.username' => 'bachirakf@gmail.com',
        'mail.mailers.smtp.password' => 'secret-gmail-app-pwd',
    ]);

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    Sanctum::actingAs($superAdmin);

    $failingService = Mockery::mock(DynamicMailService::class)->makePartial();
    $failingService->shouldReceive('sendMailable')
        ->once()
        ->andThrow(new RuntimeException('535-5.7.8 Username and Password not accepted. Password: secret-gmail-app-pwd'));
    app()->instance(DynamicMailService::class, $failingService);

    $res = $this->postJson('/api/admin/mail-settings/test', [
        'test_email' => 'admin@villamar.ma',
    ]);
    $res->assertStatus(422)->assertJson([
        'success' => false,
        'gmail_app_password_hint' => true,
        'smtp_port_blocked' => false,
        'mail_setting' => [
            'last_test_status' => 'failed',
        ],
    ]);
    expect($res->getContent())->not->toContain('secret-gmail-app-pwd');
    expect($res->json('error'))->toContain('[REDACTED]');
    expect(strtolower($res->getContent()))->not->toContain('.env');
    expect(strtolower($res->getContent()))->not->toContain('mail_password');
    expect(strtolower($res->getContent()))->not->toContain('stream_socket_client');

    app()->forgetInstance(DynamicMailService::class);
});

test('UserManagementController exposes, validates, and broadcasts can_recover_password, daily_recovery_limit (default 10), and sent_today', function () {
    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'));
    $role = makeRole(false, [], 'Operator');
    Sanctum::actingAs($superAdmin);

    $defaultRes = $this->postJson('/api/admin/users', [
        'name' => 'Default Limit User',
        'email' => 'default-limit@villamar.ma',
        'password' => 'SecretPass123!',
        'role_id' => $role->id,
    ]);
    $defaultRes->assertStatus(201)->assertJson([
        'user' => [
            'can_recover_password' => true,
            'daily_recovery_limit' => 10,
            'sent_today' => 0,
        ],
    ]);

    $createRes = $this->postJson('/api/admin/users', [
        'name' => 'Quota User',
        'email' => 'quota-user@villamar.ma',
        'password' => 'SecretPass123!',
        'role_id' => $role->id,
        'can_recover_password' => false,
        'daily_recovery_limit' => 25,
    ]);
    $createRes->assertStatus(201)->assertJson([
        'user' => [
            'can_recover_password' => false,
            'daily_recovery_limit' => 25,
            'sent_today' => 0,
        ],
    ]);
    $uid = $createRes->json('user.id');

    $this->putJson("/api/admin/users/{$uid}", [
        'name' => 'Quota User',
        'email' => 'quota-user@villamar.ma',
        'role_id' => $role->id,
        'daily_recovery_limit' => 999,
    ])->assertStatus(422)->assertJsonValidationErrors(['daily_recovery_limit']);

    $updateRes = $this->putJson("/api/admin/users/{$uid}", [
        'name' => 'Quota User Updated',
        'email' => 'quota-user@villamar.ma',
        'role_id' => $role->id,
        'can_recover_password' => true,
        'daily_recovery_limit' => 15,
    ]);
    $updateRes->assertStatus(200)->assertJson([
        'user' => [
            'can_recover_password' => true,
            'daily_recovery_limit' => 15,
        ],
    ]);

    PasswordResetLog::create([
        'user_id' => $uid,
        'email' => 'quota-user@villamar.ma',
        'channel' => 'self_request',
        'status' => 'sent',
        'locale' => 'en',
    ]);

    $indexRes = $this->getJson('/api/admin/users');
    $indexRes->assertStatus(200);
    $found = collect($indexRes->json('users'))->firstWhere('id', $uid);
    expect($found['can_recover_password'])->toBeTrue();
    expect($found['daily_recovery_limit'])->toBe(15);
    expect($found['sent_today'])->toBe(1);
    expect($found['remaining_today'])->toBe(14);
});

test('super admin can generate and copy single-use manual recovery links with spam/inactive guards and intact email quota', function () {
    Event::fake([ModelChanged::class]);

    $superAdmin = makeUserWithRole(makeRole(true, [], 'SuperAdmin'), ['email' => 'sa-link@villamar.ma']);
    $staffRole = makeRole(false, ['users.manage'], 'StaffManager');
    $manager = makeUserWithRole($staffRole, ['email' => 'mgr-link@villamar.ma']);
    $target = makeUserWithRole(makeRole(false, [], 'Operator'), [
        'name' => 'Recovery Target',
        'email' => 'target-link@villamar.ma',
        'is_active' => true,
        'can_recover_password' => true,
        'daily_recovery_limit' => 10,
    ]);
    $inactive = makeUserWithRole(makeRole(false, [], 'Operator'), [
        'email' => 'inactive-link@villamar.ma',
        'is_active' => false,
    ]);
    $blocked = makeUserWithRole(makeRole(false, [], 'Operator'), [
        'email' => 'blocked-link@villamar.ma',
        'is_active' => true,
        'can_recover_password' => false,
    ]);

    // Strict Super Admin guard blocks non-super-admin
    Sanctum::actingAs($manager);
    $this->postJson("/api/admin/users/{$target->id}/generate-reset-link", ['locale' => 'fr'])
        ->assertStatus(403);

    Sanctum::actingAs($superAdmin);

    // Rejects inactive and spam-blocked users
    $this->postJson("/api/admin/users/{$inactive->id}/generate-reset-link")
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    $this->postJson("/api/admin/users/{$blocked->id}/generate-reset-link", ['locale' => 'es'])
        ->assertStatus(422)
        ->assertJson([
            'success' => false,
            'recovery_disabled' => true,
            'log' => [
                'channel' => 'admin_manual_link',
                'status' => 'blocked',
            ],
        ]);

    // Valid user succeeds, broadcasts log, preserves email quota, and produces working reset link
    $res = $this->postJson("/api/admin/users/{$target->id}/generate-reset-link", ['locale' => 'fr']);
    $res->assertStatus(200)->assertJson([
        'success' => true,
        'locale' => 'fr',
        'expire_minutes' => 60,
        'log' => [
            'user_id' => $target->id,
            'channel' => 'admin_manual_link',
            'status' => 'sent',
            'locale' => 'fr',
        ],
        'summary' => [
            'sent_today' => 0,
            'remaining_today' => 10,
        ],
    ]);

    $resetUrl = (string) $res->json('reset_url');
    expect($resetUrl)->toContain('/auth/reset-password?token=');
    expect($resetUrl)->toContain('email=' . urlencode('target-link@villamar.ma'));
    expect((string) $res->json('whatsapp_text'))->toContain($resetUrl);
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'PasswordResetLog' && $e->action === 'created');

    parse_str((string) parse_url($resetUrl, PHP_URL_QUERY), $queryParams);
    $plainToken = $queryParams['token'] ?? '';
    expect($plainToken)->not->toBeEmpty();

    $this->postJson('/api/auth/reset-password/validate', [
        'token' => $plainToken,
        'email' => 'target-link@villamar.ma',
    ])->assertStatus(200)->assertJson(['valid' => true]);

    $this->postJson('/api/auth/reset-password', [
        'token' => $plainToken,
        'email' => 'target-link@villamar.ma',
        'password' => 'ManualLinkNewPass123!',
        'password_confirmation' => 'ManualLinkNewPass123!',
    ])->assertStatus(200)->assertJson(['success' => true]);

    $target->refresh();
    expect(Hash::check('ManualLinkNewPass123!', $target->password))->toBeTrue();
});
