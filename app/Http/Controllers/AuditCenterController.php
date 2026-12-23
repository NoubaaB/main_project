<?php

namespace App\Http\Controllers;

use App\Services\Audit\AuditLogCenterService;
use App\Services\Audit\AuditPermissionGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Stage 9C — Read-Only Audit Log Center HTTP Controller.
 *
 * Security invariants:
 * - Zero mutation or export endpoints; strictly GET-only.
 * - Zero DB writes during any GET request.
 * - Every endpoint enforces AuditPermissionGuard (zero Admin / Super Admin bypass).
 * - Every response carries `Cache-Control: no-store, private` and `Pragma: no-cache`.
 */
class AuditCenterController extends Controller
{
    public function __construct(
        private readonly AuditPermissionGuard $guard,
        private readonly AuditLogCenterService $service,
    ) {
    }

    /**
     * GET /api/audit/sources
     */
    public function sources(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertAnyAuditPermission($request->user());

            return $this->noStoreJson($this->service->getSourcesPayload($freshUser));
        } catch (AuthorizationException $e) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 403);
        }
    }

    /**
     * GET /api/audit/logs
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertAnyAuditPermission($request->user());

            $rawSource = $request->input('source');
            if (is_string($rawSource) && in_array($rawSource, AuditPermissionGuard::ALL_SOURCES, true)) {
                $this->guard->assertSourcePermission($freshUser, $rawSource);
            }

            $validated = $request->validate([
                'source' => ['nullable', 'string', 'in:general_audit,ai_mutations,accounting_journal,ai_tool_calls'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:' . AuditLogCenterService::MAX_PER_PAGE],
                'date_from' => ['nullable', 'date'],
                'date_to' => ['nullable', 'date'],
                'actor_id' => ['nullable', 'integer', 'min:1'],
                'search' => ['nullable', 'string', 'max:' . AuditLogCenterService::MAX_SEARCH_LENGTH],
                'action' => ['nullable', 'string', 'max:80'],
                'entity_type' => ['nullable', 'string', 'max:120'],
                'event_type' => ['nullable', 'string', 'max:80'],
                'module_key' => ['nullable', 'string', 'max:80'],
                'result_status' => ['nullable', 'string', 'max:80'],
                'fiscal_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
                'journal_code' => ['nullable', 'string', 'max:16'],
                'status' => ['nullable', 'string', 'max:40'],
                'tool_name' => ['nullable', 'string', 'max:100'],
            ]);

            $source = $validated['source'] ?? null;
            if ($source === null || $source === '') {
                $permitted = $this->guard->permittedSources($freshUser);
                $source = $permitted[0] ?? '';
            }

            $payload = $this->service->getLogs($freshUser, (string) $source, $validated);

            return $this->noStoreJson($payload);
        } catch (AuthorizationException $e) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (ValidationException $e) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    /**
     * GET /api/audit/logs/{source}/{id}
     */
    public function show(Request $request, string $source, int $id): JsonResponse
    {
        try {
            $freshUser = $this->guard->assertAnyAuditPermission($request->user());

            if (!in_array($source, AuditPermissionGuard::ALL_SOURCES, true)) {
                return $this->noStoreJson([
                    'ok' => false,
                    'message' => 'Unknown audit source.',
                ], 404);
            }

            $freshUser = $this->guard->assertSourcePermission($freshUser, $source);
            $log = $this->service->getLogDetail($freshUser, $source, $id);

            if ($log === null) {
                return $this->noStoreJson([
                    'ok' => false,
                    'message' => 'Audit log entry not found.',
                ], 404);
            }

            return $this->noStoreJson([
                'ok' => true,
                'source' => $source,
                'log' => $log,
            ]);
        } catch (AuthorizationException $e) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 403);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function noStoreJson(array $payload, int $status = 200): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
