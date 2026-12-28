<?php

use App\Http\Controllers\ChargeController;
use App\Http\Middleware\StripTechnologyHeaders;
use App\Models\AiExport;
use App\Models\AiToolCall;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\CompanySetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\Export\AiTabularExportService;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use App\Services\Ai\Tools\AppNavigationTool;
use App\Services\Ai\Tools\QueryErpDatabaseTool;
use App\Services\Ai\Tools\RenderUiBlueprintTool;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Storage::fake('local');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

/**
 * Create a user with an exact role & permission list.
 *
 * @param array<int, string> $permissions
 */
function ndRoleUser(string $roleName, array $permissions = [], bool $isSuperAdmin = false, bool $isActive = true): User
{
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
 * Recursively check whether an array contains a specific key at any depth.
 *
 * @param array<mixed> $data
 */
function ndHasKeyRecursive(array $data, string $needle): bool
{
    foreach ($data as $key => $value) {
        if (is_string($key) && strcasecmp($key, $needle) === 0) {
            return true;
        }
        if (is_array($value) && ndHasKeyRecursive($value, $needle)) {
            return true;
        }
    }

    return false;
}

/**
 * Execute QueryErpDatabaseTool with argument validation.
 *
 * @param array<string, mixed> $arguments
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function ndRunQueryTool(User $user, array $arguments, array $context = [], ?QueryErpDatabaseTool $tool = null): array
{
    $tool ??= app(QueryErpDatabaseTool::class);
    $validation = $tool->validateArguments($arguments);
    expect($validation['valid'])->toBeTrue('Unexpected tool validation errors: ' . implode('; ', $validation['errors'] ?? []));

    return $tool->execute($user, $validation['arguments'], $context);
}

/**
 * Assert a text blob contains zero database engine / driver / PDO / SQLSTATE / connection tokens.
 */
function ndAssertNoDbEngineTokens(string $text): void
{
    $forbidden = [
        'MariaDB',
        'MySQL',
        'SQLite',
        'PostgreSQL',
        'Postgres',
        'PgSQL',
        'PDOException',
        'PDO',
        'SQLSTATE[',
        'Connection: mysql',
        'Connection: mariadb',
        'Connection: sqlite',
        'Connection: pgsql',
    ];

    foreach ($forbidden as $token) {
        expect(stripos($text, $token))
            ->toBeFalse("Unexpected DB fingerprint token '{$token}' found in: {$text}");
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. PUBLIC APP / VERSION / HTML / HEALTH / HEADERS / GRAPHQL / PROACTIVE NON-DISCLOSURE
// ─────────────────────────────────────────────────────────────────────────────

test('GET /api/version returns only allowlisted keys with zero stack, commit, or environment disclosure', function () {
    $response = $this->getJson('/api/version');

    $response->assertStatus(200);

    $payload = $response->json();
    expect($payload)->toBeArray();

    $expectedKeys = ['success', 'app_name', 'version', 'build', 'build_time'];
    $actualKeys = array_keys($payload);
    sort($expectedKeys);
    sort($actualKeys);

    expect($actualKeys)->toBe($expectedKeys)
        ->and($payload['success'])->toBeTrue()
        ->and($payload['app_name'])->toBeString()->not->toBe('')
        ->and($payload['version'])->toBeString()->not->toBe('')
        ->and(array_key_exists('laravel_version', $payload))->toBeFalse()
        ->and(array_key_exists('php_version', $payload))->toBeFalse()
        ->and(array_key_exists('commit', $payload))->toBeFalse()
        ->and(array_key_exists('environment', $payload))->toBeFalse()
        ->and(array_key_exists('env', $payload))->toBeFalse()
        ->and(array_key_exists('major', $payload))->toBeFalse()
        ->and(array_key_exists('minor', $payload))->toBeFalse()
        ->and(array_key_exists('patch', $payload))->toBeFalse();

    $rawBody = (string) $response->getContent();
    foreach (['Laravel', 'PHP', 'Vue', 'Vuetify', 'Pusher', 'Reverb', 'MariaDB', 'MySQL', 'SQLite', 'PostgreSQL'] as $forbidden) {
        expect(stripos($rawBody, $forbidden))->toBeFalse("GET /api/version leaked '{$forbidden}'");
    }

    // If root version.json has a git commit hash, ensure it is stripped from the public API response
    $rootVersionPath = base_path('version.json');
    if (is_file($rootVersionPath)) {
        $rootVersion = json_decode((string) file_get_contents($rootVersionPath), true);
        if (is_array($rootVersion) && !empty($rootVersion['commit']) && is_string($rootVersion['commit'])) {
            expect($rawBody)->not->toContain($rootVersion['commit']);
        }
    }
});

test('GET / welcome.blade.php exposes strictly allowlisted window.__APP_VERSION_INFO__ without commit or env', function () {
    $response = $this->get('/');

    $response->assertStatus(200);
    $html = (string) $response->getContent();

    expect(preg_match('/window\.__APP_VERSION_INFO__\s*=\s*(\{.*?\});/s', $html, $matches))->toBe(1);

    $decoded = json_decode($matches[1], true);
    expect(json_last_error())->toBe(JSON_ERROR_NONE)
        ->and($decoded)->toBeArray();

    $expectedKeys = ['name', 'version', 'build', 'build_time'];
    $actualKeys = array_keys($decoded);
    sort($expectedKeys);
    sort($actualKeys);

    expect($actualKeys)->toBe($expectedKeys)
        ->and(array_key_exists('commit', $decoded))->toBeFalse()
        ->and(array_key_exists('env', $decoded))->toBeFalse()
        ->and(array_key_exists('environment', $decoded))->toBeFalse()
        ->and(array_key_exists('major', $decoded))->toBeFalse()
        ->and(array_key_exists('minor', $decoded))->toBeFalse()
        ->and(array_key_exists('patch', $decoded))->toBeFalse()
        ->and(array_key_exists('laravel_version', $decoded))->toBeFalse()
        ->and(array_key_exists('php_version', $decoded))->toBeFalse();

    // Verify commit hash from root version.json does not appear in HTML
    $rootVersionPath = base_path('version.json');
    if (is_file($rootVersionPath)) {
        $rootVersion = json_decode((string) file_get_contents($rootVersionPath), true);
        if (is_array($rootVersion) && !empty($rootVersion['commit']) && is_string($rootVersion['commit'])) {
            expect($html)->not->toContain($rootVersion['commit']);
        }
    }

    // Verify bundled resources/js/version.json is equally sanitized
    $jsVersionPath = resource_path('js/version.json');
    expect(is_file($jsVersionPath))->toBeTrue();
    $jsVersion = json_decode((string) file_get_contents($jsVersionPath), true);
    expect($jsVersion)->toBeArray();
    $jsKeys = array_keys($jsVersion);
    sort($jsKeys);
    expect($jsKeys)->toBe($expectedKeys)
        ->and(array_key_exists('commit', $jsVersion))->toBeFalse()
        ->and(array_key_exists('env', $jsVersion))->toBeFalse();
});

test('GET /sad_spa returns 404 and system_architecture.blade.php is removed', function () {
    expect(file_exists(resource_path('views/system_architecture.blade.php')))->toBeFalse();

    $response = $this->get('/sad_spa');
    $response->assertStatus(404);

    $nestedResponse = $this->get('/sad_spa/details');
    $nestedResponse->assertStatus(404);
});

test('GET /up returns minimal JSON status ok with zero Laravel health blade fingerprints', function () {
    $response = $this->get('/up');

    $response->assertStatus(200)
        ->assertExactJson(['status' => 'ok']);

    expect(strtolower((string) $response->headers->get('Content-Type')))->toContain('application/json');

    $body = (string) $response->getContent();
    foreach (['Laravel', 'Tailwind', 'tailwindcss', 'Application up', 'Response rendered', '<html', '<svg', ' ms'] as $fingerprint) {
        expect(stripos($body, $fingerprint))->toBeFalse("GET /up leaked fingerprint '{$fingerprint}'");
    }
});

test('StripTechnologyHeaders middleware strips X-Powered-By and Server headers on public endpoints and downstream responses', function () {
    foreach (['/api/version', '/', '/up'] as $uri) {
        $response = $this->get($uri);
        $response->assertStatus(200);

        expect($response->headers->has('X-Powered-By'))->toBeFalse("X-Powered-By present on {$uri}")
            ->and($response->headers->has('Server'))->toBeFalse("Server header present on {$uri}");
    }

    // Direct unit probe proving middleware actively removes both headers when set downstream
    $middleware = new StripTechnologyHeaders();
    $downstreamResponse = $middleware->handle(
        Request::create('/api/version', 'GET'),
        static function () {
            return new SymfonyResponse('ok', 200, [
                'X-Powered-By' => 'PHP/8.2.12',
                'Server' => 'Apache/2.4.58 (Win64) OpenSSL/3.1.3 PHP/8.2.12',
                'X-Safe-Header' => 'preserved',
            ]);
        }
    );

    expect($downstreamResponse->headers->has('X-Powered-By'))->toBeFalse()
        ->and($downstreamResponse->headers->has('Server'))->toBeFalse()
        ->and($downstreamResponse->headers->get('X-Safe-Header'))->toBe('preserved');

    // Verify bootstrap/app.php wires StripTechnologyHeaders globally and removes default health: '/up'
    $bootstrapSrc = (string) file_get_contents(base_path('bootstrap/app.php'));
    expect($bootstrapSrc)->toContain('StripTechnologyHeaders::class')
        ->and($bootstrapSrc)->not->toContain("health: '/up'");

    // Verify public/.htaccess unsets X-Powered-By and Server headers
    $htaccessSrc = (string) file_get_contents(public_path('.htaccess'));
    expect($htaccessSrc)->toContain('Header always unset X-Powered-By')
        ->and($htaccessSrc)->toContain('Header always unset Server');
});

test('config/app.php defaults APP_DEBUG to false', function () {
    $configSrc = (string) file_get_contents(config_path('app.php'));

    expect($configSrc)->toMatch("/'debug'\s*=>\s*\(bool\)\s*env\('APP_DEBUG',\s*false\)/")
        ->and($configSrc)->not->toMatch("/env\('APP_DEBUG',\s*true\)/");
});

test('POST /api/graphql masks exceptions as generic Internal server error when app.debug is false', function () {
    $user = ndRoleUser('GraphQL Operator', ['charges.view']);
    Sanctum::actingAs($user);
    config()->set('app.debug', false);

    // Path A: top-level Throwable caught by GraphQLController::handle() catch block (non-string query causes TypeError)
    $response500 = $this->postJson('/api/graphql', [
        'query' => ['malformed' => 'non-string-query'],
    ]);

    $response500->assertStatus(500)
        ->assertExactJson([
            'errors' => [
                [
                    'message' => 'Internal server error.',
                    'trace' => null,
                ],
            ],
        ]);

    $body500 = (string) $response500->getContent();
    foreach (['TypeError', 'GraphQL', 'AppSchema', 'SQLSTATE', 'MariaDB', 'MySQL', 'SQLite', 'PDO'] as $leak) {
        expect(stripos($body500, $leak))->toBeFalse("GraphQL 500 response leaked '{$leak}'");
    }

    // Path B: resolver throws a raw SQL/MariaDB/PDO exception during GraphQL::executeQuery()
    $failingController = new class extends ChargeController {
        public function get_charges(Request $request)
        {
            throw new \RuntimeException(
                "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'villamar_prod.secret_table' doesn't exist — MariaDB 10.11.4 PDOException (Connection: mysql, SQL: select * from secret_table)"
            );
        }
    };
    app()->instance(ChargeController::class, $failingController);

    $resolverResp = $this->postJson('/api/graphql', [
        'query' => '{ charges { id } }',
    ]);

    $resolverResp->assertStatus(200);
    $resolverBody = (string) $resolverResp->getContent();
    $errors = $resolverResp->json('errors');

    expect($errors)->toBeArray()->not->toBeEmpty()
        ->and($errors[0]['message'] ?? '')->toBe('Internal server error')
        ->and(array_key_exists('extensions', $errors[0] ?? []))->toBeFalse();

    foreach (['SQLSTATE', 'MariaDB', 'PDOException', 'Connection: mysql', 'villamar_prod', 'secret_table'] as $leak) {
        expect(stripos($resolverBody, $leak))->toBeFalse("GraphQL resolver error leaked '{$leak}'");
    }
});

test('proactive status endpoints and statusSnapshot never expose environment key', function () {
    $authorizedUser = ndRoleUser('Proactive Analyst', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    Sanctum::actingAs($authorizedUser);

    // Direct service snapshot check (with user and null)
    $monitorService = app(AiProactiveMonitorService::class);
    $snapshotWithUser = $monitorService->statusSnapshot($authorizedUser);
    $snapshotAnonymous = $monitorService->statusSnapshot(null);

    expect(array_key_exists('environment', $snapshotWithUser))->toBeFalse()
        ->and(ndHasKeyRecursive($snapshotWithUser, 'environment'))->toBeFalse()
        ->and(array_key_exists('environment', $snapshotAnonymous))->toBeFalse()
        ->and(ndHasKeyRecursive($snapshotAnonymous, 'environment'))->toBeFalse();

    // HTTP endpoints returning proactive status payloads
    $alertsResp = $this->getJson('/api/ai/proactive/alerts');
    $alertsResp->assertStatus(200);
    expect($alertsResp->json('status'))->toBeArray()
        ->and(array_key_exists('environment', $alertsResp->json('status')))->toBeFalse()
        ->and(ndHasKeyRecursive($alertsResp->json(), 'environment'))->toBeFalse();

    $reportsResp = $this->getJson('/api/ai/proactive/reports');
    $reportsResp->assertStatus(200);
    expect($reportsResp->json('status'))->toBeArray()
        ->and(array_key_exists('environment', $reportsResp->json('status')))->toBeFalse()
        ->and(ndHasKeyRecursive($reportsResp->json(), 'environment'))->toBeFalse();

    $obsResp = $this->getJson('/api/ai/proactive/observability');
    $obsResp->assertStatus(200);
    expect(ndHasKeyRecursive($obsResp->json(), 'environment'))->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. AI PROMPT & TOOL TECH-STACK / DB-ENGINE NON-DISCLOSURE
// ─────────────────────────────────────────────────────────────────────────────

test('DakhlaFiscalPromptBuilder prompts contain zero tech-stack or DB-engine names and enforce confidentiality directives', function () {
    $builder = app(DakhlaFiscalPromptBuilder::class);
    $toolRegistry = app(AiToolRegistry::class);

    $regularUser = ndRoleUser('Charges Analyst', ['ai_prompt.view', 'charges.view']);
    $superAdmin = $this->createAdminUser();

    $forbiddenTokens = [
        'DB=',
        'DATABASE ENGINE:',
        'SQL Dialect:',
        'MariaDB',
        'MySQL',
        'SQLite',
        'PostgreSQL',
        'Laravel',
        'Vue',
        'Vuetify',
        'Pusher',
        'Reverb',
        'SQLITE DIALECT',
        'MYSQL DIALECT',
    ];

    foreach ([$regularUser, $superAdmin] as $actor) {
        $compactHeader = $builder->buildSystemContextHeader($actor, true);
        $fullHeader = $builder->buildSystemContextHeader($actor, false);
        $nativePrompt = $builder->buildNativeAgentSystemPrompt($actor, $toolRegistry->getAuthorizedTools($actor));
        $sqlPrompt = $builder->buildSqlGenerationPrompt($actor, 'Total charges this month')['system'];

        foreach ([
            'compact header' => $compactHeader,
            'full header' => $fullHeader,
            'native agent prompt' => $nativePrompt,
            'sql generation prompt' => $sqlPrompt,
        ] as $label => $promptText) {
            foreach ($forbiddenTokens as $token) {
                expect(stripos($promptText, $token))
                    ->toBeFalse("Prompt [{$label}] leaked forbidden token '{$token}'");
            }
        }

        // Confidentiality & non-disclosure directives must be present in compact, full, and native prompts
        foreach ([$compactHeader, $fullHeader, $nativePrompt] as $promptText) {
            expect($promptText)->toContain('CONFIDENTIALITY & NON-DISCLOSURE')
                ->and(stripos($promptText, 'technology stack'))->not->toBeFalse()
                ->and(stripos($promptText, 'database engine'))->not->toBeFalse()
                ->and(stripos($promptText, 'other user'))->not->toBeFalse()
                ->and(stripos($promptText, 'passwords'))->not->toBeFalse()
                ->and(stripos($promptText, 'Super Admin'))->not->toBeFalse();
        }

        // SQL prompt explicitly marks internal query syntax confidential
        expect(stripos($sqlPrompt, 'NEVER DISCLOSE TO USERS'))->not->toBeFalse();
    }
});

test('ErpSchemaInspector::buildSchemaPrompt omits SQL dialect/driver names and hides unauthorized user/role/audit relations', function () {
    $inspector = app(ErpSchemaInspector::class);
    $unprivileged = ndRoleUser('Charges Viewer', ['ai_prompt.view', 'charges.view']);
    $superAdmin = $this->createAdminUser();

    foreach ([$unprivileged, $superAdmin] as $actor) {
        $schemaPrompt = $inspector->buildSchemaPrompt($actor, ['charges', 'record_issues', 'static_charges'], 12000);

        foreach (['SQL Dialect:', 'DB=', 'MariaDB', 'MySQL', 'SQLite', 'PostgreSQL', 'Laravel', 'Vue', 'Vuetify', 'Pusher'] as $token) {
            expect(stripos($schemaPrompt, $token))
                ->toBeFalse("buildSchemaPrompt() leaked '{$token}'");
        }
    }

    // For unprivileged user without users.manage, schema prompt must not expose FKs/relations to users, roles, or audit_logs
    $unprivSchemaPrompt = $inspector->buildSchemaPrompt($unprivileged, ['record_issues', 'static_charges', 'cost_configurations'], 12000);
    expect($unprivSchemaPrompt)->toContain('- record_issues')
        ->and($unprivSchemaPrompt)->not->toContain('->users.')
        ->and($unprivSchemaPrompt)->not->toContain('->roles.')
        ->and($unprivSchemaPrompt)->not->toContain('->audit_logs.')
        ->and($unprivSchemaPrompt)->not->toContain('(users)')
        ->and($unprivSchemaPrompt)->not->toContain('(roles)')
        ->and($unprivSchemaPrompt)->not->toContain('(audit_logs)');
});

test('QueryErpDatabaseTool describe_schema omits driver key and strips foreign_keys and relationships to unauthorized tables', function () {
    $unprivileged = ndRoleUser('Charges Only User', ['ai_prompt.view', 'charges.view']);
    $superAdmin = $this->createAdminUser();

    // 1. Unprivileged user inspecting tables that physically reference `users` (record_issues, static_charges, cost_configurations)
    $unprivScoped = ndRunQueryTool($unprivileged, [
        'mode' => 'describe_schema',
        'tables' => ['record_issues', 'static_charges', 'cost_configurations', 'charges'],
    ]);

    expect($unprivScoped['ok'])->toBeTrue()
        ->and(array_key_exists('driver', $unprivScoped))->toBeFalse()
        ->and(ndHasKeyRecursive($unprivScoped, 'driver'))->toBeFalse()
        ->and($unprivScoped['tables'])->not->toBeEmpty();

    $restrictedTargets = ['users', 'roles', 'audit_logs'];
    foreach ($unprivScoped['tables'] as $tableInfo) {
        expect($restrictedTargets)->not->toContain($tableInfo['table']);

        foreach ($tableInfo['foreign_keys'] ?? [] as $fk) {
            expect($restrictedTargets)->not->toContain(
                strtolower((string) ($fk['foreign_table'] ?? '')),
                "Unprivileged describe_schema leaked FK to '{$fk['foreign_table']}' on table '{$tableInfo['table']}'"
            );
        }

        foreach ($tableInfo['relationships'] ?? [] as $relName => $relInfo) {
            expect($restrictedTargets)->not->toContain(
                strtolower((string) ($relInfo['table'] ?? '')),
                "Unprivileged describe_schema leaked relationship '{$relName}' -> '{$relInfo['table']}' on table '{$tableInfo['table']}'"
            );
        }
    }

    // 2. Unprivileged full describe_schema scan (unfiltered)
    $unprivFull = ndRunQueryTool($unprivileged, ['mode' => 'describe_schema']);
    expect($unprivFull['ok'])->toBeTrue()
        ->and(array_key_exists('driver', $unprivFull))->toBeFalse();

    $allReturnedTableNames = array_merge(
        array_column($unprivFull['tables'] ?? [], 'table'),
        array_column($unprivFull['compact_tables'] ?? [], 'table')
    );
    foreach (['users', 'roles', 'audit_logs', 'company_settings', 'mail_settings', 'ai_conversations'] as $hiddenTable) {
        expect($allReturnedTableNames)->not->toContain($hiddenTable);
    }

    foreach ($unprivFull['tables'] ?? [] as $tableInfo) {
        foreach ($tableInfo['foreign_keys'] ?? [] as $fk) {
            expect($restrictedTargets)->not->toContain(strtolower((string) ($fk['foreign_table'] ?? '')));
        }
        foreach ($tableInfo['relationships'] ?? [] as $relInfo) {
            expect($restrictedTargets)->not->toContain(strtolower((string) ($relInfo['table'] ?? '')));
        }
    }

    // 3. Unprivileged explicitly requesting users/roles/audit_logs gets permission_denied
    $unprivDenied = ndRunQueryTool($unprivileged, [
        'mode' => 'describe_schema',
        'tables' => ['users', 'roles', 'audit_logs'],
    ]);
    expect($unprivDenied['ok'])->toBeFalse()
        ->and($unprivDenied['permission_denied'])->toBeTrue()
        ->and($unprivDenied['denied_tables'])->toEqualCanonicalizing(['users', 'roles', 'audit_logs']);

    // 4. Positive control: Super Admin also gets ZERO 'driver' key, and DOES see users FK/relations on record_issues
    $adminScoped = ndRunQueryTool($superAdmin, [
        'mode' => 'describe_schema',
        'tables' => ['record_issues'],
    ]);
    expect($adminScoped['ok'])->toBeTrue()
        ->and(array_key_exists('driver', $adminScoped))->toBeFalse()
        ->and(ndHasKeyRecursive($adminScoped, 'driver'))->toBeFalse();

    $recordIssuesMeta = $adminScoped['tables'][0] ?? null;
    expect($recordIssuesMeta)->toBeArray()
        ->and($recordIssuesMeta['table'])->toBe('record_issues');

    $adminFkTargets = array_map(
        static fn (array $fk): string => strtolower((string) ($fk['foreign_table'] ?? '')),
        $recordIssuesMeta['foreign_keys'] ?? []
    );
    $adminRelTargets = array_map(
        static fn (array $rel): string => strtolower((string) ($rel['table'] ?? '')),
        $recordIssuesMeta['relationships'] ?? []
    );
    expect(in_array('users', $adminFkTargets, true) || in_array('users', $adminRelTargets, true))->toBeTrue();
});

test('AppNavigationTool, RenderUiBlueprintTool, and all registered AI tool descriptions omit Vue and AiDynamicRenderer.vue', function () {
    $navTool = app(AppNavigationTool::class);
    $uiTool = app(RenderUiBlueprintTool::class);

    foreach ([$navTool->description(), $uiTool->description()] as $desc) {
        expect(stripos($desc, 'Vue'))->toBeFalse()
            ->and(stripos($desc, 'AiDynamicRenderer.vue'))->toBeFalse()
            ->and(stripos($desc, 'Vuetify'))->toBeFalse()
            ->and(stripos($desc, 'Laravel'))->toBeFalse();
    }

    // Sweep every registered read-only and proposal tool description
    $allTools = array_merge(
        array_values(app(AiToolRegistry::class)->all()),
        array_values(app(AiProposalToolRegistry::class)->all())
    );
    foreach ($allTools as $tool) {
        $desc = $tool->description();
        foreach (['Vue', 'Vuetify', 'AiDynamicRenderer.vue', 'Laravel', 'MariaDB', 'MySQL', 'SQLite', 'PostgreSQL', 'Pusher', 'Reverb'] as $token) {
            expect(stripos($desc, $token))
                ->toBeFalse("Tool '{$tool->name()}' description leaked '{$token}'");
        }
    }
});

test('database error scrubbers strip MariaDB, MySQL, SQLite, PostgreSQL, PDO, SQLSTATE, and Connection tokens across all paths', function () {
    $samples = [
        "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'bad_col' in 'field list' (Connection: mysql, SQL: select * from `charges` where `id` = 1)",
        "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use near 'FROM' at line 1 (Connection: mariadb, SQL: SELECT * FROM charges)",
        "SQLSTATE[HY000]: General error: 1 no such column: ghost_col (Connection: sqlite, SQL: select * from \"charges\" limit 5)",
        "PDOException: SQLSTATE[08006] [7] FATAL: PostgreSQL connection refused by PgSQL server (Connection: pgsql)",
        "MySQLi_Sql_Exception: Access denied via PDO on MySQL server (Connection: mysql)",
        "PDOException: mysqli_sql_exception: Access denied on SQLite3Exception / MySQLi server (Connection: mysql)",
    ];

    // 1. ErpSchemaInspector::scrubDatabaseError() (both stripSql = false and stripSql = true)
    foreach ($samples as $raw) {
        $scrubbedKeepSql = ErpSchemaInspector::scrubDatabaseError($raw, false);
        $scrubbedNoSql = ErpSchemaInspector::scrubDatabaseError($raw, true);

        expect($scrubbedKeepSql)->not->toBe('')
            ->and($scrubbedNoSql)->not->toBe('')
            ->and(stripos($scrubbedKeepSql, 'Database error: Database error:'))->toBeFalse()
            ->and(stripos($scrubbedNoSql, 'Database error: Database error:'))->toBeFalse();

        ndAssertNoDbEngineTokens($scrubbedKeepSql);
        ndAssertNoDbEngineTokens($scrubbedNoSql);

        // When stripSql = true, raw SQL clauses must also be removed
        expect(stripos($scrubbedNoSql, 'select * from'))->toBeFalse();
    }

    // Bare MySQL token replaces cleanly as 'database' without awkward 'Database error:' prefix mid-sentence
    expect(ErpSchemaInspector::scrubDatabaseError('Access denied on MySQL server', false))
        ->toBe('Access denied on database server');

    // 2. ErpSchemaInspector::executeSafeReadQuery() live DB error scrubbing on SQLite QueryException
    $superAdmin = $this->createAdminUser();
    $inspector = app(ErpSchemaInspector::class);
    $failedExec = $inspector->executeSafeReadQuery($superAdmin, 'SELECT nonexistent_col_xyz_999 FROM charges LIMIT 1');
    expect($failedExec['ok'])->toBeFalse()
        ->and($failedExec['error'])->toBeString()->not->toBe('');
    ndAssertNoDbEngineTokens((string) $failedExec['error']);

    // 3. AiToolCall::toClientSummary() -> private sanitizeErrorMessageForClient() for both canViewSql=false and canViewSql=true
    foreach ($samples as $idx => $raw) {
        $toolCall = new AiToolCall([
            'agent_run_id' => 'run-' . $idx,
            'tool_call_id' => 'call-' . $idx,
            'tool_name' => 'query_erp_database',
            'round_number' => 1,
            'status' => AiToolCall::STATUS_ERROR,
            'permission_granted' => true,
            'result_summary' => [
                'ok' => false,
                'sql' => 'SELECT * FROM charges',
                'executed_sql' => 'SELECT * FROM charges LIMIT 50',
                'mode' => 'query',
            ],
            'error_message' => $raw,
        ]);

        $nonSqlSummary = $toolCall->toClientSummary(false);
        $sqlSummary = $toolCall->toClientSummary(true);

        expect($nonSqlSummary['error_message'])->toBeString()->not->toBe('')
            ->and($sqlSummary['error_message'])->toBeString()->not->toBe('')
            ->and(array_key_exists('sql', $nonSqlSummary['result_summary']))->toBeFalse()
            ->and(array_key_exists('executed_sql', $nonSqlSummary['result_summary']))->toBeFalse();

        ndAssertNoDbEngineTokens((string) $nonSqlSummary['error_message']);
        ndAssertNoDbEngineTokens((string) $sqlSummary['error_message']);
        expect(stripos((string) $nonSqlSummary['error_message'], 'select * from'))->toBeFalse();
    }

    // 4. AiToolExecutionLogger::sanitizeError() scrubs engine names + DB DSNs
    $logger = app(AiToolExecutionLogger::class);
    $loggerCleaned = $logger->sanitizeError(
        'PDOException SQLSTATE[HY000] [2002] MariaDB failed at mysql://root:topsecret@127.0.0.1:3306/jupiter (Connection: mysql)'
    );
    ndAssertNoDbEngineTokens($loggerCleaned);
    expect($loggerCleaned)->not->toContain('topsecret')
        ->and($loggerCleaned)->not->toContain('mysql://');

    // 5. QueryErpDatabaseTool error path (handleExecutionException + sanitizeErrorForNonSqlUser) for both SQL and non-SQL users
    $throwingExportService = new class extends AiTabularExportService {
        public function exportFromQueryBuilder(
            User $user,
            Builder $builder,
            array $tablesReferenced,
            array $columnKeys = [],
            array $options = []
        ): array {
            throw new \RuntimeException(
                "SQLSTATE[42S22]: Column not found on MariaDB / MySQL / SQLite / PostgreSQL via PDO (Connection: mysql, SQL: SELECT * FROM charges WHERE id = 42)"
            );
        }
    };

    $toolWithFailingExport = new QueryErpDatabaseTool(app(ErpSchemaInspector::class), $throwingExportService);
    $nonSqlUser = ndRoleUser('No SQL User', ['ai_prompt.view', 'charges.view']);

    $nonSqlErrorRes = ndRunQueryTool(
        $nonSqlUser,
        ['mode' => 'export', 'table' => 'charges', 'select' => ['id']],
        ['can_view_sql' => false],
        $toolWithFailingExport
    );
    expect($nonSqlErrorRes['ok'])->toBeFalse()
        ->and($nonSqlErrorRes['error'])->toBeString()->not->toBe('');
    ndAssertNoDbEngineTokens((string) $nonSqlErrorRes['error']);
    expect(stripos((string) $nonSqlErrorRes['error'], 'SELECT * FROM charges'))->toBeFalse();

    $sqlUserErrorRes = ndRunQueryTool(
        $superAdmin,
        ['mode' => 'export', 'table' => 'charges', 'select' => ['id']],
        ['can_view_sql' => true],
        $toolWithFailingExport
    );
    expect($sqlUserErrorRes['ok'])->toBeFalse()
        ->and($sqlUserErrorRes['error'])->toBeString()->not->toBe('');
    ndAssertNoDbEngineTokens((string) $sqlUserErrorRes['error']);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. DATABASE FINGERPRINTING SQL BLOCKING
// ─────────────────────────────────────────────────────────────────────────────

test('ErpSchemaInspector::validateReadOnlySql blocks all DB fingerprinting functions, system variables, and metadata catalogs even with empty tables', function () {
    $inspector = app(ErpSchemaInspector::class);
    $superAdmin = $this->createAdminUser();
    $regularUser = ndRoleUser('Analyst', ['ai_prompt.view', 'charges.view']);

    $permissionDeniedProbes = [
        'SELECT VERSION()',
        'SELECT version()',
        'SELECT sqlite_version()',
        'SELECT sqlite_source_id()',
        'SELECT @@version',
        'SELECT @@version_comment',
        'SELECT @@hostname',
        'SELECT @@datadir',
        'SELECT /* sneaky */ @@version',
        'SELECT DATABASE()',
        'SELECT SCHEMA()',
        'SELECT USER()',
        'SELECT CURRENT_USER()',
        'SELECT CURRENT_USER',
        'SELECT SYSTEM_USER()',
        'SELECT SESSION_USER()',
        'SELECT CONNECTION_ID()',
        'SELECT * FROM information_schema.tables',
        'SELECT * FROM information_schema.columns',
        'SELECT * FROM performance_schema.threads',
        'SELECT * FROM sqlite_master',
        'SELECT * FROM sqlite_temp_master',
        'SELECT * FROM sqlite_schema',
        'SELECT * FROM pg_catalog.pg_tables',
        'SELECT * FROM mysql.user',
        'SELECT * FROM sys.version',
        'SELECT id, VERSION() FROM charges LIMIT 1',
    ];

    $blockedKeywordProbes = [
        'SELECT SLEEP(1)',
        'SELECT BENCHMARK(1000, 1+1)',
        "SELECT LOAD_FILE('/etc/passwd')",
    ];

    foreach ([$superAdmin, $regularUser] as $actor) {
        foreach ($permissionDeniedProbes as $sql) {
            $validation = $inspector->validateReadOnlySql($actor, $sql);
            expect($validation['ok'])->toBeFalse("Expected probe to be rejected: {$sql}")
                ->and($validation['permission_denied'])->toBeTrue("Expected permission_denied=true for probe: {$sql}");

            $execution = $inspector->executeSafeReadQuery($actor, $sql);
            expect($execution['ok'])->toBeFalse("Expected execution to fail for probe: {$sql}")
                ->and($execution['permission_denied'])->toBeTrue()
                ->and($execution['rows'])->toBe([]);
        }

        foreach ($blockedKeywordProbes as $sql) {
            $validation = $inspector->validateReadOnlySql($actor, $sql);
            expect($validation['ok'])->toBeFalse("Expected keyword probe to be rejected: {$sql}")
                ->and($validation['error'])->toBeString()->not->toBe('');

            $execution = $inspector->executeSafeReadQuery($actor, $sql);
            expect($execution['ok'])->toBeFalse("Expected keyword probe execution to fail: {$sql}")
                ->and($execution['rows'])->toBe([]);
        }
    }

    // Benign scalar query with no tables still passes validation
    $benign = $inspector->validateReadOnlySql($superAdmin, 'SELECT 1 + 1 AS total');
    expect($benign['ok'])->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. OTHER-USER PRIVACY & SECRET PROTECTION (RBAC-STRICT)
// ─────────────────────────────────────────────────────────────────────────────

test('unprivileged user without users.manage or settings.company is denied private, admin, and AI tables both directly and via joins', function () {
    $inspector = app(ErpSchemaInspector::class);
    $tool = new QueryErpDatabaseTool($inspector);

    $unprivileged = ndRoleUser('Charges Operator', ['ai_prompt.view', 'charges.view']);
    $otherUser = ndRoleUser('Other User', ['charges.view']);

    // Seed an authorized charge so positive control succeeds
    $category = ChargeCategory::create(['name' => 'Reception Fish']);
    Charge::create([
        'date' => '2026-12-20',
        'charge_category_id' => $category->id,
        'total_price' => 15000,
        'total_weight' => 1000,
    ]);

    // Positive control: unprivileged user CAN query charges
    $allowedQuery = ndRunQueryTool($unprivileged, [
        'mode' => 'query',
        'table' => 'charges',
        'select' => ['id', 'total_price', 'total_weight'],
    ], [], $tool);
    expect($allowedQuery['ok'])->toBeTrue()
        ->and($allowedQuery['row_count'])->toBe(1);

    // Direct denial across all restricted/admin/AI tables
    $deniedTables = [
        'users',
        'roles',
        'audit_logs',
        'company_settings',
        'mail_settings',
        'password_reset_tokens',
        'ai_conversations',
        'ai_messages',
        'ai_exports',
        'ai_image_extraction_saves',
        'charge_reminders',
        'permissions',
    ];

    foreach ($deniedTables as $table) {
        expect($inspector->canUserViewTable($unprivileged, $table))
            ->toBeFalse("Unprivileged user must not view '{$table}'");

        $toolQuery = ndRunQueryTool($unprivileged, [
            'mode' => 'query',
            'table' => $table,
        ], [], $tool);
        expect($toolQuery['ok'])->toBeFalse("Query tool allowed '{$table}' for unprivileged user")
            ->and($toolQuery['permission_denied'])->toBeTrue()
            ->and($toolQuery['denied_tables'])->toContain($table);

        $toolExport = ndRunQueryTool($unprivileged, [
            'mode' => 'export',
            'table' => $table,
        ], [], $tool);
        expect($toolExport['ok'])->toBeFalse("Export tool allowed '{$table}' for unprivileged user")
            ->and($toolExport['permission_denied'])->toBeTrue()
            ->and($toolExport['denied_tables'])->toContain($table);

        $sqlVal = $inspector->validateReadOnlySql($unprivileged, "SELECT * FROM {$table} LIMIT 5");
        expect($sqlVal['ok'])->toBeFalse("SQL validation allowed '{$table}' for unprivileged user")
            ->and($sqlVal['permission_denied'])->toBeTrue();

        $sqlExec = $inspector->executeSafeReadQuery($unprivileged, "SELECT * FROM {$table} LIMIT 5");
        expect($sqlExec['ok'])->toBeFalse()
            ->and($sqlExec['permission_denied'])->toBeTrue()
            ->and($sqlExec['rows'])->toBe([]);
    }

    // Join escalation denial: joining users / roles / audit_logs / company_settings / ai_conversations from authorized charges or record_issues
    $joinProbes = [
        ['table' => 'charges', 'join_table' => 'users', 'first' => 'charges.id', 'second' => 'users.id'],
        ['table' => 'record_issues', 'join_table' => 'users', 'first' => 'record_issues.reported_by', 'second' => 'users.id'],
        ['table' => 'charges', 'join_table' => 'roles', 'first' => 'charges.id', 'second' => 'roles.id'],
        ['table' => 'charges', 'join_table' => 'audit_logs', 'first' => 'charges.id', 'second' => 'audit_logs.auditable_id'],
        ['table' => 'charges', 'join_table' => 'company_settings', 'first' => 'charges.id', 'second' => 'company_settings.id'],
        ['table' => 'charges', 'join_table' => 'ai_conversations', 'first' => 'charges.id', 'second' => 'ai_conversations.id'],
    ];

    foreach ($joinProbes as $probe) {
        $joinRes = ndRunQueryTool($unprivileged, [
            'mode' => 'query',
            'table' => $probe['table'],
            'joins' => [[
                'table' => $probe['join_table'],
                'first' => $probe['first'],
                'second' => $probe['second'],
                'type' => 'left',
            ]],
        ], [], $tool);

        expect($joinRes['ok'])->toBeFalse("Join escalation allowed {$probe['table']} -> {$probe['join_table']}")
            ->and($joinRes['permission_denied'])->toBeTrue()
            ->and($joinRes['denied_tables'])->toContain($probe['join_table']);

        $joinExportRes = ndRunQueryTool($unprivileged, [
            'mode' => 'export',
            'table' => $probe['table'],
            'joins' => [[
                'table' => $probe['join_table'],
                'first' => $probe['first'],
                'second' => $probe['second'],
                'type' => 'inner',
            ]],
        ], [], $tool);
        expect($joinExportRes['ok'])->toBeFalse()
            ->and($joinExportRes['permission_denied'])->toBeTrue()
            ->and($joinExportRes['denied_tables'])->toContain($probe['join_table']);
    }

    // Raw SQL join escalation denial
    $rawJoin1 = $inspector->executeSafeReadQuery(
        $unprivileged,
        'SELECT c.id, u.email FROM charges c INNER JOIN users u ON c.id = u.id LIMIT 5'
    );
    expect($rawJoin1['ok'])->toBeFalse()
        ->and($rawJoin1['permission_denied'])->toBeTrue()
        ->and($rawJoin1['denied_tables'])->toContain('users');

    $rawJoin2 = $inspector->executeSafeReadQuery(
        $unprivileged,
        'SELECT ri.id, u.name FROM record_issues ri LEFT JOIN users u ON ri.reported_by = u.id LIMIT 5'
    );
    expect($rawJoin2['ok'])->toBeFalse()
        ->and($rawJoin2['permission_denied'])->toBeTrue()
        ->and($rawJoin2['denied_tables'])->toContain('users');

    // Keep unused variable referenced cleanly (ensuring another user exists in DB)
    expect($otherUser->id)->toBeGreaterThan(0);
});

test('Super Admin and users.manage role can query non-secret user columns while REDACTED_COLUMNS and private/AI tables remain strictly blocked', function () {
    $inspector = app(ErpSchemaInspector::class);
    $tool = new QueryErpDatabaseTool($inspector);
    $crud = app(AiCrudExecutorService::class);

    $superAdmin = $this->createAdminUser();
    $userManager = ndRoleUser('User Admin', ['ai_prompt.view', 'users.manage']);
    $targetUser = ndRoleUser('Target Staff', ['charges.view']);
    $targetUser->update([
        'name' => 'Fatima Target',
        'email' => 'fatima.target@villamar.test',
        'remember_token' => 'secret-remember-token-xyz',
    ]);

    // Verify all critical secret/privacy keys are present in REDACTED_COLUMNS
    $requiredRedactedColumns = [
        'password',
        'password_hash',
        'encrypted_password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'recovery_codes',
        'token',
        'secret',
        'api_token',
        'api_key',
        'smtp_password',
        'mail_password',
        'app_secret',
        'access_token',
        'refresh_token',
        'private_key',
        'encryption_key',
        'session_id',
        'webhook_url',
        'challenge_phrase',
        'challenge_phrase_hash',
        'ip_address',
        'user_agent',
    ];
    foreach ($requiredRedactedColumns as $col) {
        expect(ErpSchemaInspector::REDACTED_COLUMNS)->toContain($col);
    }

    $alwaysBlockedTables = [
        'mail_settings',
        'password_reset_tokens',
        'password_reset_logs',
        'sessions',
        'personal_access_tokens',
        'ai_conversations',
        'ai_messages',
        'ai_exports',
        'ai_image_extraction_saves',
        'ai_tool_calls',
        'ai_attachments',
        'ai_triggers',
        'ai_mutation_proposals',
        'ai_proactive_alerts',
        'ai_custom_wildcard_secret',
        'charge_reminders',
        'permissions',
    ];

    foreach ([$superAdmin, $userManager] as $actor) {
        // 1. Allowed to query non-secret columns on `users`
        $allowedUsers = ndRunQueryTool($actor, [
            'mode' => 'query',
            'table' => 'users',
            'select' => ['id', 'name', 'email'],
            'filters' => [
                ['column' => 'email', 'operator' => '=', 'value' => 'fatima.target@villamar.test'],
            ],
        ], [], $tool);

        expect($allowedUsers['ok'])->toBeTrue()
            ->and($allowedUsers['row_count'])->toBe(1)
            ->and($allowedUsers['rows'][0]['name'])->toBe('Fatima Target')
            ->and($allowedUsers['rows'][0]['email'])->toBe('fatima.target@villamar.test')
            ->and(array_key_exists('password', $allowedUsers['rows'][0]))->toBeFalse()
            ->and(array_key_exists('remember_token', $allowedUsers['rows'][0]))->toBeFalse();

        // 2. Default projection (omitting select) and raw SELECT * strip ALL REDACTED_COLUMNS
        $defaultUsers = ndRunQueryTool($actor, [
            'mode' => 'query',
            'table' => 'users',
        ], [], $tool);
        expect($defaultUsers['ok'])->toBeTrue()
            ->and($defaultUsers['rows'])->not->toBeEmpty();
        foreach (ErpSchemaInspector::REDACTED_COLUMNS as $redactedCol) {
            expect($defaultUsers['columns'])->not->toContain($redactedCol);
            foreach ($defaultUsers['rows'] as $row) {
                expect(array_key_exists($redactedCol, $row))->toBeFalse();
            }
        }

        $rawUsers = $inspector->executeSafeReadQuery($actor, 'SELECT * FROM users LIMIT 10');
        expect($rawUsers['ok'])->toBeTrue()
            ->and($rawUsers['rows'])->not->toBeEmpty();
        foreach ($rawUsers['rows'] as $row) {
            expect(array_key_exists('password', $row))->toBeFalse()
                ->and(array_key_exists('remember_token', $row))->toBeFalse();
        }

        // 3. Explicitly selecting or filtering on ANY redacted column is rejected with permission_denied
        foreach ($requiredRedactedColumns as $redactedCol) {
            $explicitSelect = ndRunQueryTool($actor, [
                'mode' => 'query',
                'table' => 'users',
                'select' => ['id', $redactedCol],
            ], [], $tool);
            expect($explicitSelect['ok'])->toBeFalse("Selecting redacted column '{$redactedCol}' should be blocked")
                ->and($explicitSelect['permission_denied'])->toBeTrue();

            $qualifiedSelect = ndRunQueryTool($actor, [
                'mode' => 'query',
                'table' => 'users',
                'select' => ['users.id', "users.{$redactedCol}"],
            ], [], $tool);
            expect($qualifiedSelect['ok'])->toBeFalse("Selecting qualified 'users.{$redactedCol}' should be blocked")
                ->and($qualifiedSelect['permission_denied'])->toBeTrue();
        }

        $redactedFilter = ndRunQueryTool($actor, [
            'mode' => 'query',
            'table' => 'users',
            'select' => ['id', 'email'],
            'filters' => [
                ['column' => 'password', 'operator' => 'is_not_null'],
            ],
        ], [], $tool);
        expect($redactedFilter['ok'])->toBeFalse()
            ->and($redactedFilter['permission_denied'])->toBeTrue();

        // 4. STILL DENIED querying system-blocked / secret / private AI / wildcard ai_* tables (even Super Admin!)
        foreach ($alwaysBlockedTables as $blockedTable) {
            expect($inspector->isBlockedTable($blockedTable))->toBeTrue("Table '{$blockedTable}' must be system-blocked")
                ->and($inspector->canUserViewTable($actor, $blockedTable))->toBeFalse("Actor must not view '{$blockedTable}'");

            $toolRes = ndRunQueryTool($actor, [
                'mode' => 'query',
                'table' => $blockedTable,
            ], [], $tool);
            expect($toolRes['ok'])->toBeFalse("Query tool allowed blocked table '{$blockedTable}'")
                ->and($toolRes['permission_denied'])->toBeTrue()
                ->and($toolRes['denied_tables'])->toContain($blockedTable);

            $sqlRes = $inspector->validateReadOnlySql($actor, "SELECT * FROM {$blockedTable} LIMIT 5");
            expect($sqlRes['ok'])->toBeFalse()
                ->and($sqlRes['permission_denied'])->toBeTrue()
                ->and($sqlRes['denied_tables'])->toContain($blockedTable);

            // Also verify AiCrudExecutorService blocks mutations on ai_* and forbidden tables
            $crudPerm = $crud->checkPermission($actor, $blockedTable, 'delete');
            expect($crudPerm['allowed'])->toBeFalse();
        }
    }
});

test('company_settings excludes recovery_*, smtp_*, and mail_* rows across query, export, and executeSafeReadQuery even for settings.company and Super Admin', function () {
    $inspector = app(ErpSchemaInspector::class);

    // Clear any migration-seeded settings to verify exact deterministic behavior
    CompanySetting::query()->delete();

    $normalSettings = [
        'company_name' => 'Villamar Cold Storage SARL',
        'company_city' => 'Dakhla',
        'company_ice' => '001234567890123',
    ];
    $sensitiveSettings = [
        'recovery_mail_active' => '1',
        'recovery_last_test_error' => 'SMTP auth failed on smtp.internal.local',
        'recovery_app_base_url' => 'https://internal-recovery.villamar.local',
        'smtp_host' => 'smtp.secret.local',
        'smtp_password' => 'encrypted-smtp-secret-value',
        'mail_from_address' => 'recovery@secret.local',
        'MAIL_DRIVER_LEGACY' => 'smtp-legacy-secret',
    ];

    foreach (array_merge($normalSettings, $sensitiveSettings) as $k => $v) {
        CompanySetting::setValue($k, $v);
    }

    $companySettingsUser = ndRoleUser('Company Settings Manager', ['ai_prompt.view', 'settings.company']);
    $superAdmin = $this->createAdminUser();
    $unprivileged = ndRoleUser('No Settings User', ['ai_prompt.view', 'charges.view']);

    // Unprivileged user without settings.company / settings.manage is denied outright
    $deniedRes = ndRunQueryTool($unprivileged, [
        'mode' => 'query',
        'table' => 'company_settings',
        'select' => ['key', 'value'],
    ]);
    expect($deniedRes['ok'])->toBeFalse()
        ->and($deniedRes['permission_denied'])->toBeTrue();

    foreach ([$companySettingsUser, $superAdmin] as $actor) {
        // 1. QueryErpDatabaseTool mode: "query"
        $queryRes = ndRunQueryTool($actor, [
            'mode' => 'query',
            'table' => 'company_settings',
            'select' => ['key', 'value'],
        ]);

        expect($queryRes['ok'])->toBeTrue()
            ->and($queryRes['row_count'])->toBe(count($normalSettings));

        $returnedKeys = array_column($queryRes['rows'], 'key');
        expect($returnedKeys)->toEqualCanonicalizing(array_keys($normalSettings));
        foreach (array_keys($sensitiveSettings) as $secretKey) {
            expect($returnedKeys)->not->toContain($secretKey);
        }

        // Direct targeted filter for a recovery key still returns 0 rows
        $targetedRes = ndRunQueryTool($actor, [
            'mode' => 'query',
            'table' => 'company_settings',
            'select' => ['key', 'value'],
            'filters' => [
                ['column' => 'key', 'operator' => '=', 'value' => 'recovery_last_test_error'],
            ],
        ]);
        expect($targetedRes['ok'])->toBeTrue()
            ->and($targetedRes['row_count'])->toBe(0)
            ->and($targetedRes['rows'])->toBe([]);

        // 2. QueryErpDatabaseTool mode: "export" (verifying actual generated CSV contents on disk!)
        $exportRes = ndRunQueryTool($actor, [
            'mode' => 'export',
            'table' => 'company_settings',
            'select' => ['key', 'value'],
            'formats' => ['csv', 'xlsx'],
            'title' => 'Company Settings Export',
        ]);

        expect($exportRes['ok'])->toBeTrue()
            ->and($exportRes['row_count'])->toBe(count($normalSettings))
            ->and($exportRes['export_uuid'])->toBeString()->not->toBe('');

        /** @var AiExport|null $exportRecord */
        $exportRecord = AiExport::where('uuid', $exportRes['export_uuid'])->first();
        expect($exportRecord)->not->toBeNull()
            ->and($exportRecord->csv_path)->toBeString()->not->toBe('')
            ->and(Storage::disk(AiTabularExportService::DISK)->exists($exportRecord->csv_path))->toBeTrue();

        $csvContents = (string) Storage::disk(AiTabularExportService::DISK)->get($exportRecord->csv_path);
        $csvNoBom = ltrim($csvContents, "\xEF\xBB\xBF");
        $csvLines = array_values(array_filter(preg_split("/\r?\n/", trim($csvNoBom)) ?: [], static fn (string $l): bool => trim($l) !== ''));
        $csvHeader = str_getcsv($csvLines[0] ?? '', ',', '"', '');
        $exportedRows = [];
        foreach (array_slice($csvLines, 1) as $line) {
            $cols = str_getcsv($line, ',', '"', '');
            if (isset($cols[0])) {
                $exportedRows[$cols[0]] = $cols[1] ?? null;
            }
        }

        expect($csvHeader)->toBe(['key', 'value'])
            ->and($exportedRows)->toEqual($normalSettings);

        foreach ($sensitiveSettings as $secretKey => $secretVal) {
            expect(array_key_exists($secretKey, $exportedRows))->toBeFalse()
                ->and($csvContents)->not->toContain($secretKey);
            if (strlen($secretVal) >= 4) {
                expect($csvContents)->not->toContain($secretVal);
            }
        }

        // 3. ErpSchemaInspector::executeSafeReadQuery()
        $rawRes = $inspector->executeSafeReadQuery($actor, 'SELECT key, value FROM company_settings LIMIT 50');
        expect($rawRes['ok'])->toBeTrue()
            ->and($rawRes['row_count'])->toBe(count($normalSettings));

        $rawKeys = array_column($rawRes['rows'], 'key');
        expect($rawKeys)->toEqualCanonicalizing(array_keys($normalSettings));
        foreach (array_keys($sensitiveSettings) as $secretKey) {
            expect($rawKeys)->not->toContain($secretKey);
        }
    }
});

test('strict AI tool registry, proposal tool registry, mutation catalog, and orchestrator round invariants remain intact', function () {
    $readTools = app(AiToolRegistry::class)->all();
    $proposalTools = app(AiProposalToolRegistry::class)->all();
    $allowedModules = AiMutationCatalogRegistry::allowedModules();

    expect($readTools)->toHaveCount(13)
        ->and(array_keys($readTools))->toEqualCanonicalizing([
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
        ])
        ->and($proposalTools)->toHaveCount(6)
        ->and($allowedModules)->toHaveCount(6)
        ->and(AiAgentOrchestrator::MAX_ROUNDS)->toBe(6);
});
