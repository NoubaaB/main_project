<?php

use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeSanitizer;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeSignificanceEngine;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeUnslothEvaluator;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.change_intelligence.enabled', true);
    config()->set('ai_proactive.change_intelligence.ai_enabled', true);
    config()->set('ai_proactive.change_intelligence.circuit_breaker_failure_threshold', 3);
    config()->set('ai_proactive.change_intelligence.circuit_breaker_cooldown_seconds', 300);
    config()->set('ai_proactive.change_intelligence.bulk_mute_threshold', 15);
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

function s6MakeSanitizer(): AiChangeSanitizer
{
    return new AiChangeSanitizer(new AiChangeModuleRegistry());
}

function s6MakeEngine(): AiChangeSignificanceEngine
{
    return new AiChangeSignificanceEngine(new AiChangeModuleRegistry());
}

/**
 * @param array<int, mixed> $responses
 * @param array<int, array<string, mixed>>|null $history
 */
function s6MakeEvaluator(array $responses, ?array &$history = null): AiChangeUnslothEvaluator
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    if ($history !== null) {
        $stack->push(Middleware::history($history));
    }

    $guzzle = new GuzzleClient(['handler' => $stack]);
    $unsloth = new UnslothClient(
        client: $guzzle,
        baseUrl: 'http://127.0.0.1:59999',
        apiUrl: 'http://127.0.0.1:59999/v1',
        defaultModel: 'lmstudio-community/Qwen3.8-27B-GGUF',
        timeout: 10
    );

    return new AiChangeUnslothEvaluator($unsloth, s6MakeSanitizer());
}

function s6VerdictResponse(array $verdict, string $model = 'lmstudio-community/Qwen3.8-27B-GGUF'): GuzzleResponse
{
    return new GuzzleResponse(
        200,
        ['Content-Type' => 'application/json'],
        json_encode([
            'model' => $model,
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => json_encode($verdict, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ],
            ]],
            'usage' => ['total_tokens' => 95],
        ], JSON_THROW_ON_ERROR)
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1) Deterministic Rule Classification
// ─────────────────────────────────────────────────────────────────────────────

it('ignores cosmetic updates, trivial master-data edits, unmapped tables, and excluded system tables without AI', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    // 1. Cosmetic / timestamp-only update on charges
    $cosmetic = $sanitizer->sanitize([
        'table' => 'charges',
        'record_id' => 101,
        'operation' => 'updated',
        'dirty_keys' => ['updated_at'],
        'before' => ['id' => 101, 'total_price' => 1200, 'updated_at' => '2026-12-17T10:00:00Z'],
        'after' => ['id' => 101, 'total_price' => 1200, 'updated_at' => '2026-12-17T10:05:00Z'],
    ]);
    $resCosmetic = $engine->evaluateSingle($cosmetic);
    expect($resCosmetic['decision'])->toBe(AiChangeSignificanceEngine::DECISION_IGNORE)
        ->and($resCosmetic['rule_code'])->toBe('COSMETIC_OR_NO_BUSINESS_DELTA')
        ->and($resCosmetic['mandatory'])->toBeFalse();

    // 2. Trivial master-data label/note edit on low-sensitivity table
    $trivial = $sanitizer->sanitize([
        'table' => 'spare_part_categories',
        'record_id' => 9,
        'operation' => 'updated',
        'dirty_keys' => ['description'],
        'before' => ['id' => 9, 'name' => 'Bearings', 'description' => 'Old desc'],
        'after' => ['id' => 9, 'name' => 'Bearings', 'description' => 'Updated desc'],
    ]);
    $resTrivial = $engine->evaluateSingle($trivial);
    expect($resTrivial['decision'])->toBe(AiChangeSignificanceEngine::DECISION_IGNORE)
        ->and($resTrivial['rule_code'])->toBe('TRIVIAL_MASTER_DATA_EDIT')
        ->and($resTrivial['mandatory'])->toBeFalse();

    // 3. Unmapped table (default-deny)
    $unmapped = $sanitizer->sanitize([
        'table' => 'custom_unmapped_scratch',
        'record_id' => 1,
        'operation' => 'deleted',
        'before' => ['id' => 1, 'amount' => 99999],
        'after' => [],
    ]);
    expect($unmapped['mapped'])->toBeFalse();
    $resUnmapped = $engine->evaluateSingle($unmapped);
    expect($resUnmapped['decision'])->toBe(AiChangeSignificanceEngine::DECISION_IGNORE)
        ->and($resUnmapped['rule_code'])->toBe('UNMAPPED_OR_EXCLUDED_TABLE')
        ->and($resUnmapped['mandatory'])->toBeFalse();

    // 4. Excluded system/AI/notification/push tables
    foreach ([
        'ai_proactive_alerts',
        'ai_change_evaluations',
        'ai_alert_deliveries',
        'ai_user_alert_preferences',
        'notifications',
        'audit_logs',
        'push_subscriptions',
        'sessions',
        'jobs',
        'cache',
    ] as $excludedTable) {
        $ev = $sanitizer->sanitize([
            'table' => $excludedTable,
            'record_id' => 7,
            'operation' => 'created',
            'after' => ['id' => 7],
        ]);
        expect($ev['excluded'])->toBeTrue()
            ->and($ev['mapped'])->toBeFalse();

        $resExcluded = $engine->evaluateSingle($ev);
        expect($resExcluded['decision'])->toBe(AiChangeSignificanceEngine::DECISION_IGNORE)
            ->and($resExcluded['rule_code'])->toBe('UNMAPPED_OR_EXCLUDED_TABLE');
    }
});

it('classifies soft delete, hard delete, reference delete, cancelled, status_removed, negative stock, large delta, and privilege/mail changes as mandatory_alert', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    // 1. Soft delete on critical table
    $softDel = $sanitizer->sanitize([
        'table' => 'charges',
        'record_id' => 55,
        'operation' => 'deleted',
        'before' => ['id' => 55, 'total_ttc' => 12000, 'total_weight' => 800, 'deleted_at' => null],
        'after' => ['id' => 55, 'total_ttc' => 12000, 'total_weight' => 800, 'deleted_at' => '2026-12-17T12:00:00Z'],
        'meta' => ['soft_delete' => true],
    ]);
    $resSoftDel = $engine->evaluateSingle($softDel);
    expect($resSoftDel['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resSoftDel['mandatory'])->toBeTrue()
        ->and($resSoftDel['severity'])->toBe('critical')
        ->and($resSoftDel['operation'])->toBe('soft_deleted')
        ->and($resSoftDel['rule_code'])->toBe('DESTRUCTIVE_CRITICAL_OPERATION');

    // 2. Hard delete on critical table
    $hardDel = $sanitizer->sanitize([
        'table' => 'client_invoices',
        'record_id' => 88,
        'operation' => 'deleted',
        'before' => ['id' => 88, 'total_ttc' => 45000],
        'after' => [],
        'meta' => ['hard_delete' => true, 'force_delete' => true],
    ]);
    $resHardDel = $engine->evaluateSingle($hardDel);
    expect($resHardDel['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resHardDel['mandatory'])->toBeTrue()
        ->and($resHardDel['severity'])->toBe('critical')
        ->and($resHardDel['operation'])->toBe('hard_deleted');

    // 3a. Reference delete: invoice_id cleared on charges
    $refCleared = $sanitizer->sanitize([
        'table' => 'charges',
        'record_id' => 56,
        'operation' => 'updated',
        'dirty_keys' => ['invoice_id'],
        'before' => ['id' => 56, 'invoice_id' => 301],
        'after' => ['id' => 56, 'invoice_id' => null],
    ]);
    $resRefCleared = $engine->evaluateSingle($refCleared);
    expect($resRefCleared['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resRefCleared['mandatory'])->toBeTrue()
        ->and($resRefCleared['severity'])->toBe('critical')
        ->and($resRefCleared['rule_code'])->toBe('INVOICE_LINK_REMOVED');

    // 3b. Reference delete: child link row deleted
    $childRefDel = $sanitizer->sanitize([
        'table' => 'supplier_payment_order_invoices',
        'record_id' => 14,
        'operation' => 'reference_deleted',
        'before' => ['id' => 14, 'supplier_payment_order_id' => 3, 'supplier_invoice_id' => 77, 'allocated_amount' => 15000],
        'after' => [],
    ]);
    $resChildRef = $engine->evaluateSingle($childRefDel);
    expect($resChildRef['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resChildRef['mandatory'])->toBeTrue()
        ->and($resChildRef['severity'])->toBe('critical')
        ->and($resChildRef['operation'])->toBe('reference_deleted');

    // 4. Status cancelled
    $cancelled = $sanitizer->sanitize([
        'table' => 'supplier_payment_orders',
        'record_id' => 19,
        'operation' => 'updated',
        'dirty_keys' => ['status'],
        'before' => ['id' => 19, 'status' => 'issued', 'total_amount' => 25000],
        'after' => ['id' => 19, 'status' => 'cancelled', 'total_amount' => 25000],
    ]);
    $resCancelled = $engine->evaluateSingle($cancelled);
    expect($resCancelled['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resCancelled['mandatory'])->toBeTrue()
        ->and($resCancelled['severity'])->toBe('critical')
        ->and($resCancelled['operation'])->toBe('cancelled');

    // 5. Status removed
    $statusRemoved = $sanitizer->sanitize([
        'table' => 'quality_controls',
        'record_id' => 22,
        'operation' => 'updated',
        'dirty_keys' => ['approval_status'],
        'before' => ['id' => 22, 'approval_status' => 'approved'],
        'after' => ['id' => 22, 'approval_status' => ''],
    ]);
    $resStatusRemoved = $engine->evaluateSingle($statusRemoved);
    expect($resStatusRemoved['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resStatusRemoved['mandatory'])->toBeTrue()
        ->and($resStatusRemoved['severity'])->toBe('critical')
        ->and($resStatusRemoved['operation'])->toBe('status_removed');

    // 6. Negative stock balance
    $negBalance = $sanitizer->sanitize([
        'table' => 'warehouse_balances',
        'record_id' => 41,
        'operation' => 'updated',
        'dirty_keys' => ['remaining_weight'],
        'before' => ['id' => 41, 'warehouse_id' => 2, 'remaining_weight' => 120],
        'after' => ['id' => 41, 'warehouse_id' => 2, 'remaining_weight' => -15],
    ]);
    $resNegBalance = $engine->evaluateSingle($negBalance);
    expect($resNegBalance['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resNegBalance['mandatory'])->toBeTrue()
        ->and($resNegBalance['severity'])->toBe('critical')
        ->and($resNegBalance['rule_code'])->toBe('NEGATIVE_WAREHOUSE_BALANCE');

    // 7a. Large monetary amount delta
    $largeAmount = $sanitizer->sanitize([
        'table' => 'charges',
        'record_id' => 70,
        'operation' => 'updated',
        'dirty_keys' => ['total_ttc'],
        'before' => ['id' => 70, 'total_ttc' => 2000],
        'after' => ['id' => 70, 'total_ttc' => 72000],
    ]);
    $resLargeAmt = $engine->evaluateSingle($largeAmount);
    expect($resLargeAmt['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resLargeAmt['mandatory'])->toBeTrue()
        ->and($resLargeAmt['severity'])->toBe('critical')
        ->and($resLargeAmt['rule_code'])->toBe('LARGE_NUMERIC_DELTA');

    // 7b. Large weight delta
    $largeWeight = $sanitizer->sanitize([
        'table' => 'detail_charges',
        'record_id' => 71,
        'operation' => 'updated',
        'dirty_keys' => ['weight'],
        'before' => ['id' => 71, 'weight' => 500, 'warehouse_id' => 1],
        'after' => ['id' => 71, 'weight' => 3000, 'warehouse_id' => 1],
    ]);
    $resLargeW = $engine->evaluateSingle($largeWeight);
    expect($resLargeW['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resLargeW['mandatory'])->toBeTrue()
        ->and($resLargeW['rule_code'])->toBe('LARGE_NUMERIC_DELTA');

    // 8a. User privilege / role change
    $userPriv = $sanitizer->sanitize([
        'table' => 'users',
        'record_id' => 5,
        'operation' => 'updated',
        'dirty_keys' => ['role_id'],
        'before' => ['id' => 5, 'role_id' => 2, 'is_active' => true],
        'after' => ['id' => 5, 'role_id' => 1, 'is_active' => true],
    ]);
    $resUserPriv = $engine->evaluateSingle($userPriv);
    expect($resUserPriv['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resUserPriv['mandatory'])->toBeTrue()
        ->and($resUserPriv['severity'])->toBe('critical')
        ->and($resUserPriv['rule_code'])->toBe('SECURITY_USER_PRIVILEGE_CHANGED');

    // 8b. Role permission / super admin change
    $roleChange = $sanitizer->sanitize([
        'table' => 'roles',
        'record_id' => 3,
        'operation' => 'updated',
        'dirty_keys' => ['permissions', 'is_super_admin'],
        'before' => ['id' => 3, 'name' => 'Operator', 'is_super_admin' => false, 'permissions' => ['charges.view']],
        'after' => ['id' => 3, 'name' => 'Operator', 'is_super_admin' => true, 'permissions' => ['charges.view', 'users.manage']],
    ]);
    $resRole = $engine->evaluateSingle($roleChange);
    expect($resRole['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resRole['mandatory'])->toBeTrue()
        ->and($resRole['severity'])->toBe('critical')
        ->and($resRole['rule_code'])->toBe('SECURITY_ROLE_OR_PERMISSIONS_CHANGED');

    // 8c. Mail settings change
    $mailChange = $sanitizer->sanitize([
        'table' => 'mail_settings',
        'record_id' => 1,
        'operation' => 'updated',
        'dirty_keys' => ['port', 'encryption'],
        'before' => ['id' => 1, 'mailer' => 'smtp', 'port' => 587, 'encryption' => 'tls'],
        'after' => ['id' => 1, 'mailer' => 'smtp', 'port' => 465, 'encryption' => 'ssl'],
    ]);
    $resMail = $engine->evaluateSingle($mailChange);
    expect($resMail['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resMail['mandatory'])->toBeTrue()
        ->and($resMail['severity'])->toBe('critical')
        ->and($resMail['rule_code'])->toBe('SECURITY_MAIL_SETTINGS_CHANGED');

    // 8d. Company mail/recovery setting change
    $companyMail = $sanitizer->sanitize([
        'table' => 'company_settings',
        'record_id' => 12,
        'operation' => 'updated',
        'dirty_keys' => ['value'],
        'before' => ['id' => 12, 'key' => 'smtp_password', 'value' => 'old-secret'],
        'after' => ['id' => 12, 'key' => 'smtp_password', 'value' => 'new-secret'],
    ]);
    $resCompMail = $engine->evaluateSingle($companyMail);
    expect($resCompMail['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($resCompMail['mandatory'])->toBeTrue()
        ->and($resCompMail['severity'])->toBe('critical')
        ->and($resCompMail['rule_code'])->toBe('SECURITY_MAIL_OR_RECOVERY_SETTING_CHANGED');
});

it('consolidates bulk bursts at or above bulk_mute_threshold into ONE correlation summary alert', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    $events = [];
    for ($i = 1; $i <= 16; $i++) {
        $events[] = $sanitizer->sanitize([
            'table' => 'detail_charges',
            'record_id' => 500 + $i,
            'operation' => 'created',
            'after' => [
                'id' => 500 + $i,
                'charge_id' => 99,
                'weight' => 100,
                'total_price' => 1500,
                'warehouse_id' => 1,
            ],
            'meta' => [
                'correlation_id' => 'bulk-import-xyz',
                'is_bulk' => true,
            ],
        ]);
    }

    $result = $engine->evaluateBatch($events, [
        'bulk_mute_threshold' => 15,
        'correlation_id' => 'bulk-import-xyz',
        'is_bulk' => true,
        'record_count' => 16,
    ]);

    expect($result['decision'])->toBe(AiChangeSignificanceEngine::DECISION_MANDATORY_ALERT)
        ->and($result['mandatory'])->toBeTrue()
        ->and($result['rule_code'])->toBe('BULK_MUTATION_BURST')
        ->and($result['record_count'])->toBe(16)
        ->and($result['title'])->toContain('16 records')
        ->and($result['metric_snapshot']['record_count'])->toBe(16);
});

it('routes ambiguous medium edits to ai_evaluate', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    $medium = $sanitizer->sanitize([
        'table' => 'clients',
        'record_id' => 12,
        'operation' => 'updated',
        'dirty_keys' => ['payment_delay_days'],
        'before' => ['id' => 12, 'name' => 'Client Ocean', 'payment_delay_days' => 30],
        'after' => ['id' => 12, 'name' => 'Client Ocean', 'payment_delay_days' => 60],
    ]);

    $res = $engine->evaluateSingle($medium);

    expect($res['decision'])->toBe(AiChangeSignificanceEngine::DECISION_AI_EVALUATE)
        ->and($res['mandatory'])->toBeFalse()
        ->and($res['rule_code'])->toBe('MODERATE_CANDIDATE_FOR_AI')
        ->and($res['permission_codes'])->toContain('shippings.view', 'client_invoices.view');
});

// ─────────────────────────────────────────────────────────────────────────────
// 2) Sanitizer Allowlist, Redaction & Pre-Delete Snapshots
// ─────────────────────────────────────────────────────────────────────────────

it('strips secrets, passwords, tokens, IBANs, emails, phones, and push keys before evaluation and AI prompt construction', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    // User update with sensitive non-allowlisted credentials
    $userSanitized = $sanitizer->sanitize([
        'table' => 'users',
        'record_id' => 42,
        'operation' => 'updated',
        'dirty_keys' => ['role_id', 'password', 'remember_token', 'email'],
        'before' => [
            'id' => 42,
            'name' => 'Karim',
            'email' => 'karim@secret-erp.ma',
            'password' => '$2y$10$supersecrethash',
            'remember_token' => 'rem-tok-999999',
            'api_token' => 'sk-1234567890abcdef1234567890',
            'auth_token' => 'push-auth-secret',
            'public_key' => 'push-p256dh-secret',
            'role_id' => 2,
        ],
        'after' => [
            'id' => 42,
            'name' => 'Karim',
            'email' => 'karim-new@secret-erp.ma',
            'password' => '$2y$10$anotherhash',
            'remember_token' => 'rem-tok-000000',
            'api_token' => 'sk-newtoken1234567890abcdef',
            'auth_token' => 'push-auth-secret-2',
            'public_key' => 'push-p256dh-secret-2',
            'role_id' => 3,
        ],
    ]);

    $jsonUser = json_encode($userSanitized);
    expect($jsonUser)->not->toContain('supersecrethash')
        ->not->toContain('anotherhash')
        ->not->toContain('rem-tok')
        ->not->toContain('karim@secret-erp.ma')
        ->not->toContain('sk-1234567890abcdef1234567890')
        ->not->toContain('push-auth-secret')
        ->not->toContain('push-p256dh-secret')
        ->and($userSanitized['changed_fields'])->toHaveKey('role_id')
        ->and($userSanitized['changed_fields'])->not->toHaveKey('password')
        ->and($userSanitized['changed_fields'])->not->toHaveKey('email');

    // Client update with IBAN/RIB/phone/email + free-text token leakage in an allowlisted field
    $clientSanitized = $sanitizer->sanitize([
        'table' => 'clients',
        'record_id' => 17,
        'operation' => 'updated',
        'dirty_keys' => ['name', 'iban', 'rib', 'phone', 'email', 'payment_delay_days'],
        'before' => [
            'id' => 17,
            'name' => 'Atlas Fish',
            'email' => 'finance@atlasfish.ma',
            'phone' => '+212600112233',
            'iban' => 'MA64011519000001205000534921',
            'rib' => '011780000012345678901234',
            'payment_delay_days' => 30,
        ],
        'after' => [
            'id' => 17,
            'name' => 'Atlas Fish Bearer sk-projSecretToken12345678901234 contact cfo@atlasfish.ma',
            'email' => 'cfo@atlasfish.ma',
            'phone' => '+212699887766',
            'iban' => 'MA64011519000001205000534999',
            'rib' => '011780000099999999999999',
            'payment_delay_days' => 45,
        ],
    ]);

    $jsonClient = json_encode($clientSanitized);
    expect($jsonClient)->not->toContain('MA64011519000001205000534921')
        ->not->toContain('011780000012345678901234')
        ->not->toContain('+212600112233')
        ->not->toContain('finance@atlasfish.ma')
        ->not->toContain('cfo@atlasfish.ma')
        ->not->toContain('sk-projSecretToken12345678901234')
        ->and($clientSanitized['after']['name'])->toContain('[REDACTED_EMAIL]')
        ->and($clientSanitized['after']['name'])->toContain('Bearer [REDACTED]');

    // Company settings SMTP password redaction
    $smtpSanitized = $sanitizer->sanitize([
        'table' => 'company_settings',
        'record_id' => 4,
        'operation' => 'updated',
        'dirty_keys' => ['value'],
        'before' => ['id' => 4, 'key' => 'smtp_password', 'value' => 'TopSecretSMTP!99'],
        'after' => ['id' => 4, 'key' => 'smtp_password', 'value' => 'NewTopSecretSMTP!88'],
    ]);
    expect($smtpSanitized['after']['value'])->toBe('[REDACTED_SETTING]')
        ->and(json_encode($smtpSanitized))->not->toContain('TopSecretSMTP');

    // Verify AI prompt construction also scrubs any sensitive keys passed in payload
    $det = $engine->evaluateSingle($clientSanitized);
    $history = [];
    $evaluator = s6MakeEvaluator([
        s6VerdictResponse([
            'significant' => true,
            'severity' => 'warning',
            'confidence' => 0.85,
            'reason_code' => 'PAYMENT_TERMS_EXTENDED',
            'title' => 'Payment terms extended',
            'summary' => 'Client payment delay changed from 30 to 45 days.',
            'recommended_action' => 'Review client credit terms.',
        ]),
    ], $history);

    $dirtyPayloadWithLeakyKeys = array_merge($clientSanitized['sanitized_summary'], [
        'password' => 'leaked-pwd-123',
        'auth_token' => 'leaked-push-auth',
        'iban' => 'MA64011519000001205000534921',
        'phone' => '+212611223344',
    ]);

    $envelope = $evaluator->evaluate($det, $dirtyPayloadWithLeakyKeys);
    expect($envelope['final_decision'])->toBe('alert')
        ->and($history)->toHaveCount(1);

    $sentPromptBody = (string) $history[0]['request']->getBody();
    expect($sentPromptBody)->not->toContain('leaked-pwd-123')
        ->not->toContain('leaked-push-auth')
        ->not->toContain('MA64011519000001205000534921')
        ->not->toContain('+212611223344')
        ->not->toContain('sk-projSecretToken12345678901234')
        ->toContain('[REDACTED]');
});

it('captures clean pre-delete snapshots without leaking sensitive columns', function () {
    $sanitizer = s6MakeSanitizer();

    $deletedCharge = $sanitizer->sanitize([
        'table' => 'charges',
        'record_id' => 305,
        'operation' => 'deleted',
        'before' => [
            'id' => 305,
            'date' => '2026-12-16',
            'total_ttc' => 42500.75,
            'total_weight' => 1850.5,
            'invoice_id' => 91,
            'supplier_id' => 12,
            'secret_token' => 'should-never-appear',
        ],
        'after' => [
            'id' => 305,
            'deleted_at' => '2026-12-17T08:00:00Z',
        ],
        'meta' => ['soft_delete' => true],
    ]);

    expect($deletedCharge['operation'])->toBe('soft_deleted')
        ->and($deletedCharge['pre_delete_snapshot'])->toMatchArray([
            'total_ttc' => 42500.75,
            'total_weight' => 1850.5,
            'invoice_id' => 91,
            'date' => '2026-12-16',
        ])
        ->and($deletedCharge['pre_delete_snapshot'])->not->toHaveKey('secret_token')
        ->and($deletedCharge['deltas']['amount_delta'])->toBe(-42500.75)
        ->and($deletedCharge['deltas']['weight_delta'])->toBe(-1850.5);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3) Circuit Breaker & Fail-Closed Guarantees
// ─────────────────────────────────────────────────────────────────────────────

it('fails closed on Unsloth timeout, HTTP error, malformed JSON, invalid schema, and open circuit while NEVER suppressing mandatory_alert', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    $ambiguousEvent = $sanitizer->sanitize([
        'table' => 'clients',
        'record_id' => 25,
        'operation' => 'updated',
        'dirty_keys' => ['payment_delay_days'],
        'before' => ['id' => 25, 'payment_delay_days' => 30],
        'after' => ['id' => 25, 'payment_delay_days' => 60],
    ]);
    $detAmbiguous = $engine->evaluateSingle($ambiguousEvent);
    expect($detAmbiguous['decision'])->toBe(AiChangeSignificanceEngine::DECISION_AI_EVALUATE);

    // 1. Timeout / ConnectException (UnslothClient retries once when response_format is set, so 2 exceptions per call)
    $evalTimeout = s6MakeEvaluator([
        new ConnectException('Connection timed out', new GuzzleRequest('POST', 'http://127.0.0.1:59999/v1/chat/completions')),
        new ConnectException('Connection timed out', new GuzzleRequest('POST', 'http://127.0.0.1:59999/v1/chat/completions')),
    ]);
    $r1 = $evalTimeout->evaluate($detAmbiguous, $ambiguousEvent['sanitized_summary']);
    expect($r1['final_decision'])->toBe('error_fail_closed')
        ->and($r1['significant'])->toBeFalse()
        ->and($r1['ai_invoked'])->toBeTrue()
        ->and($r1['reason_code'])->toBe('UNSLOTH_EXCEPTION_FAIL_CLOSED')
        ->and($evalTimeout->circuitState()['failures'])->toBe(1)
        ->and($evalTimeout->circuitState()['open'])->toBeFalse();

    // 2. Malformed non-JSON output -> fails closed, failure #2
    $evalMalformed = s6MakeEvaluator([
        new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'Qwen3.8-27B-GGUF',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'NOT VALID JSON {{{']]],
        ])),
    ]);
    $r2 = $evalMalformed->evaluate($detAmbiguous, $ambiguousEvent['sanitized_summary']);
    expect($r2['final_decision'])->toBe('error_fail_closed')
        ->and($r2['significant'])->toBeFalse()
        ->and($r2['reason_code'])->toBe('MALFORMED_JSON_FAIL_CLOSED')
        ->and($evalMalformed->circuitState()['failures'])->toBe(2)
        ->and($evalMalformed->circuitState()['open'])->toBeFalse();

    // 3. Schema-invalid JSON (missing recommended_action / bad types) -> fails closed & opens circuit at threshold=3
    $evalSchemaBad = s6MakeEvaluator([
        s6VerdictResponse([
            'significant' => 'yes', // must be strict bool
            'severity' => 'extreme',
            'confidence' => 1.5,
            'reason_code' => '',
            'title' => 'Bad',
            'summary' => 'Bad',
            'recommended_action' => '',
        ]),
    ]);
    $r3 = $evalSchemaBad->evaluate($detAmbiguous, $ambiguousEvent['sanitized_summary']);
    expect($r3['final_decision'])->toBe('error_fail_closed')
        ->and($r3['significant'])->toBeFalse()
        ->and($r3['reason_code'])->toBe('SCHEMA_INVALID_FAIL_CLOSED')
        ->and($evalSchemaBad->circuitState()['failures'])->toBe(3)
        ->and($evalSchemaBad->circuitState()['open'])->toBeTrue();

    // 4. With circuit OPEN, ai_evaluate fails CLOSED with ZERO HTTP calls
    $historyAfterOpen = [];
    $evalOpenCircuit = s6MakeEvaluator([], $historyAfterOpen);
    $r4 = $evalOpenCircuit->evaluate($detAmbiguous, $ambiguousEvent['sanitized_summary']);
    expect($r4['final_decision'])->toBe('circuit_open')
        ->and($r4['significant'])->toBeFalse()
        ->and($r4['ai_invoked'])->toBeFalse()
        ->and($r4['reason_code'])->toBe('CIRCUIT_OPEN_FAIL_CLOSED')
        ->and($historyAfterOpen)->toHaveCount(0);

    // 5. CRITICAL INVARIANT: mandatory_alert is NEVER suppressed even when circuit is OPEN and AI is offline/disabled
    $mandatoryEvent = $sanitizer->sanitize([
        'table' => 'charges',
        'record_id' => 999,
        'operation' => 'deleted',
        'before' => ['id' => 999, 'total_ttc' => 88000, 'deleted_at' => null],
        'after' => ['id' => 999, 'total_ttc' => 88000, 'deleted_at' => '2026-12-17T12:00:00Z'],
        'meta' => ['soft_delete' => true],
    ]);
    $detMandatory = $engine->evaluateSingle($mandatoryEvent);
    config()->set('ai_proactive.change_intelligence.ai_enabled', false);

    $rMandatory = $evalOpenCircuit->evaluate($detMandatory, $mandatoryEvent['sanitized_summary']);
    expect($rMandatory['final_decision'])->toBe('alert')
        ->and($rMandatory['significant'])->toBeTrue()
        ->and($rMandatory['mandatory'])->toBeTrue()
        ->and($rMandatory['severity'])->toBe('critical')
        ->and($rMandatory['ai_invoked'])->toBeFalse();
});

it('rejects low-confidence AI verdicts and prevents AI from overriding locked module permissions or scope', function () {
    $sanitizer = s6MakeSanitizer();
    $engine = s6MakeEngine();

    $ambiguousEvent = $sanitizer->sanitize([
        'table' => 'clients',
        'record_id' => 33,
        'operation' => 'updated',
        'dirty_keys' => ['payment_delay_days'],
        'before' => ['id' => 33, 'payment_delay_days' => 30],
        'after' => ['id' => 33, 'payment_delay_days' => 45],
    ]);
    $det = $engine->evaluateSingle($ambiguousEvent);

    // Low confidence (0.30 < 0.55) -> ignored
    $evalLowConf = s6MakeEvaluator([
        s6VerdictResponse([
            'significant' => true,
            'severity' => 'warning',
            'confidence' => 0.30,
            'reason_code' => 'LOW_CONF_TEST',
            'title' => 'Minor shift',
            'summary' => 'Low confidence verdict.',
            'recommended_action' => 'Ignore.',
        ]),
    ]);
    $resLow = $evalLowConf->evaluate($det, $ambiguousEvent['sanitized_summary']);
    expect($resLow['final_decision'])->toBe('ignored')
        ->and($resLow['significant'])->toBeFalse()
        ->and($resLow['reason_code'])->toBe('LOW_CONFIDENCE_IGNORED');

    // High confidence valid verdict -> keeps deterministic locked permissions/module/route even if model tries to spoof them
    $evalValid = s6MakeEvaluator([
        s6VerdictResponse([
            'significant' => true,
            'severity' => 'warning',
            'confidence' => 0.91,
            'reason_code' => 'CREDIT_TERMS_SHIFT',
            'title' => 'Client credit window extended',
            'summary' => 'Payment delay changed from 30 to 45 days.',
            'recommended_action' => 'Confirm credit approval.',
            'module' => 'users',
            'required_permission' => 'dashboard.view',
            'permission_codes' => ['dashboard.view'],
            'target_route' => '/evil-override',
        ]),
    ]);
    $resValid = $evalValid->evaluate($det, $ambiguousEvent['sanitized_summary']);
    expect($resValid['final_decision'])->toBe('alert')
        ->and($resValid['significant'])->toBeTrue()
        ->and($resValid['module'])->toBe('partners')
        ->and($resValid['permission_codes'])->toBe(['shippings.view', 'client_invoices.view', 'settings.manage'])
        ->and($resValid['target_route'])->toBe('/parameters/client-management');
});
