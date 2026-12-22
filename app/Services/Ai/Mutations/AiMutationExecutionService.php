<?php

namespace App\Services\Ai\Mutations;

use App\Exceptions\ChargeConflictException;
use App\Exceptions\InsufficientSparePartStockException;
use App\Exceptions\ProductionConflictException;
use App\Exceptions\ShippingConflictException;
use App\Exceptions\SparePartConflictException;
use App\Jobs\ExecuteAiMutationProposalJob;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\Charge;
use App\Models\Client;
use App\Models\Production;
use App\Models\Section;
use App\Models\Shipping;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use App\Services\Charges\ChargesDomainService;
use App\Services\PlafondService;
use App\Services\Production\ProductionDomainService;
use App\Services\Shippings\ShippingsDomainService;
use App\Services\SpareParts\SparePartsDomainService;
use App\Support\TransactionAfterCommit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Stage 4B/4D/4E/4F transactional & queued execution engine for allowlisted Spare Parts, Charges, Production & Shippings proposals.
 *
 * Enforces all security/safety gates, optimistic concurrency (409), stock/financial/validation guards (422),
 * idempotent replay (200), chunked queued bulk execution (202), D14 all-or-nothing atomicity,
 * D13 consolidated bulk notifications, and 7-year hash-chained audit logging.
 */
class AiMutationExecutionService
{
    private ChargesDomainService $chargesDomainService;
    private ProductionDomainService $productionDomainService;
    private ShippingsDomainService $shippingsDomainService;
    private PlafondService $plafondService;

    public function __construct(
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService,
        private SparePartsDomainService $domainService,
        private AiToolExecutionLogger $logger,
        ?ChargesDomainService $chargesDomainService = null,
        ?PlafondService $plafondService = null,
        ?ProductionDomainService $productionDomainService = null,
        ?ShippingsDomainService $shippingsDomainService = null
    ) {
        $this->chargesDomainService = $chargesDomainService ?? app(ChargesDomainService::class);
        $this->plafondService = $plafondService ?? app(PlafondService::class);
        $this->productionDomainService = $productionDomainService ?? app(ProductionDomainService::class);
        $this->shippingsDomainService = $shippingsDomainService ?? app(ShippingsDomainService::class);
    }

    /**
     * Execute a confirmed proposal (synchronously or by dispatching a queued bulk job).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function execute(
        User $user,
        AiMutationProposal $proposal,
        ?Request $request = null,
        array $options = []
    ): array {
        $proposal = $proposal->fresh() ?? $proposal;

        $preCheck = $this->runPreExecutionGates($user, $proposal, $request, $options);
        if ($preCheck !== null) {
            return $preCheck;
        }

        if ((string) $proposal->module_key === DataEntryMutationCatalog::MODULE_KEY) {
            return app(AiDataEntryExecutionService::class)->executeProposal($user, $proposal, $request, $options);
        }

        $syncThreshold = (string) $proposal->module_key === TrashMutationCatalog::MODULE_KEY
            ? max(1, (int) config('ai_mutations.trash.sync_threshold', 50))
            : max(1, (int) config('ai_mutations.sync_bulk_threshold', 10));
        $shouldQueue = (bool) $proposal->is_bulk
            && (((int) $proposal->target_count > $syncThreshold) || !empty($options['async']));

        if ($shouldQueue) {
            return $this->enqueueProposal($user, $proposal, $request, $options);
        }

        return $this->executeSynchronously($user, $proposal, $request, $options);
    }

    /**
     * Execute a confirmed proposal synchronously inside a single atomic DB transaction.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function executeSynchronously(
        User $user,
        AiMutationProposal $proposal,
        ?Request $request = null,
        array $options = []
    ): array {
        if ((string) $proposal->module_key === DataEntryMutationCatalog::MODULE_KEY) {
            $proposal = $proposal->fresh() ?? $proposal;
            $preCheck = $this->runPreExecutionGates($user, $proposal, $request, $options);
            if ($preCheck !== null) {
                return $preCheck;
            }

            return app(AiDataEntryExecutionService::class)->executeProposal(
                $user,
                $proposal,
                $request,
                array_merge($options, ['force_sync' => true])
            );
        }

        return $this->runExecutionPipeline(
            $user,
            $proposal,
            AiMutationProposal::STATUS_CONFIRMED,
            $request,
            $options
        );
    }

    /**
     * Execute a queued bulk proposal from the queue worker (`ExecuteAiMutationProposalJob`).
     *
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    public function executeQueuedProposal(
        User $user,
        AiMutationProposal $proposal,
        array $auditContext = []
    ): array {
        $proposal = $proposal->fresh() ?? $proposal;

        if ($proposal->status === AiMutationProposal::STATUS_EXECUTED) {
            return $this->buildIdempotentReplayResponse($user, $proposal, null, $auditContext);
        }

        if ($proposal->status === AiMutationProposal::STATUS_CANCELLED) {
            $audit = $this->auditService->record('execution_cancelled', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => 'cancelled',
                'error_message' => 'Queued proposal was cancelled before execution.',
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'proposal_cancelled',
                'no_broadcast' => true,
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => 'Queued proposal was cancelled before execution.',
            ];
        }

        $gateCheck = $this->guard->canExecute($user, $proposal);
        if (empty($gateCheck['allowed'])) {
            $status = (int) ($gateCheck['status'] ?? 403);
            $code = (string) ($gateCheck['code'] ?? 'execution_denied');
            $reason = (string) ($gateCheck['reason'] ?? 'Execution denied.');
            $eventType = match ($code) {
                'kill_switch_blocked' => 'kill_switch_blocked',
                'execution_disabled' => 'execution_disabled_blocked',
                'execution_expired' => 'execution_expired',
                'hash_mismatch' => 'hash_mismatch',
                'scope_violation_blocked' => 'scope_violation_blocked',
                default => 'execution_denied',
            };
            $targetStatus = match ($code) {
                'execution_expired' => AiMutationProposal::STATUS_EXPIRED,
                'hash_mismatch' => AiMutationProposal::STATUS_CONFLICT,
                default => AiMutationProposal::STATUS_FAILED,
            };

            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                $targetStatus,
                $eventType,
                $code,
                $reason,
                $gateCheck['checked_permissions'] ?? [],
                null,
                $auditContext
            );

            return [
                'ok' => false,
                'status' => $status,
                'code' => $code,
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $gateCheck['missing_permissions'] ?? [],
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $reason,
            ];
        }

        if ((string) $proposal->module_key === DataEntryMutationCatalog::MODULE_KEY) {
            return app(AiDataEntryExecutionService::class)->executeQueuedProposal($user, $proposal, $auditContext);
        }

        return $this->runExecutionPipeline(
            $user,
            $proposal,
            AiMutationProposal::STATUS_QUEUED,
            null,
            ['audit_context' => $auditContext]
        );
    }

    /**
     * Handle queued worker failure or unavailable actor cleanly without emitting domain broadcasts.
     *
     * @param array<string, mixed> $auditContext
     */
    public function handleWorkerJobFailure(
        AiMutationProposal $proposal,
        ?User $actor,
        string $code,
        string $rawMessage,
        array $auditContext = [],
        string $eventType = 'execution_worker_failed'
    ): ?AiMutationAuditLog {
        $sanitizedMessage = $this->logger->sanitizeError($rawMessage);
        $fresh = $proposal->fresh() ?? $proposal;

        if (in_array($fresh->status, [
            AiMutationProposal::STATUS_EXECUTED,
            AiMutationProposal::STATUS_CANCELLED,
            AiMutationProposal::STATUS_EXPIRED,
            AiMutationProposal::STATUS_FAILED,
            AiMutationProposal::STATUS_CONFLICT,
        ], true)) {
            return null;
        }

        if ($actor !== null) {
            return $this->recordTerminalFailureState(
                $actor,
                $fresh,
                AiMutationProposal::STATUS_FAILED,
                $eventType,
                $code,
                $sanitizedMessage,
                [],
                null,
                $auditContext,
                ['worker_failure' => true]
            );
        }

        try {
            DB::transaction(function () use ($fresh, $code, $sanitizedMessage): void {
                /** @var AiMutationProposal|null $locked */
                $locked = AiMutationProposal::query()->whereKey($fresh->id)->lockForUpdate()->first();
                if (!$locked) {
                    return;
                }
                if (in_array($locked->status, [
                    AiMutationProposal::STATUS_CONFIRMED,
                    AiMutationProposal::STATUS_QUEUED,
                    AiMutationProposal::STATUS_EXECUTING,
                ], true)) {
                    $preview = is_array($locked->preview_summary) ? $locked->preview_summary : [];
                    $preview['execution_result'] = $this->logger->sanitizeArguments([
                        'ok' => false,
                        'executed' => false,
                        'rolled_back' => true,
                        'worker_failure' => true,
                        'code' => $code,
                        'message' => $sanitizedMessage,
                        'failed_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
                    ]);
                    $locked->preview_summary = $preview;
                    $locked->status = AiMutationProposal::STATUS_FAILED;
                    $locked->save();
                }
            });
        } catch (Throwable $e) {
            Log::error('[AiMutationExecutionService] Failed to transition proposal on worker failure without actor.', [
                'proposal_id' => $fresh->id,
                'proposal_uuid' => $fresh->uuid,
                'code' => $code,
                'error' => $this->logger->sanitizeError($e->getMessage()),
            ]);
        }

        Log::error('[AiMutationExecutionService] Queued mutation worker failed without actor.', [
            'proposal_id' => $fresh->id,
            'proposal_uuid' => $fresh->uuid,
            'code' => $code,
            'event_type' => $eventType,
            'message' => $sanitizedMessage,
        ]);

        return null;
    }

    /**
     * Evaluate Gates 1..9 prior to queuing or synchronous execution.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    private function runPreExecutionGates(
        User $user,
        AiMutationProposal $proposal,
        ?Request $request,
        array $options
    ): ?array {
        $auditContext = is_array($options['audit_context'] ?? null) ? $options['audit_context'] : [];

        // Gate 1: Global kill switch
        if (!$this->guard->isKillSwitchEnabled()) {
            $audit = $this->auditService->record('kill_switch_blocked', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        // Gate 1b: execution_allowed & production block
        if (!$this->guard->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

            $audit = $this->auditService->record('execution_disabled_blocked', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => 'blocked',
                'error_message' => $reason,
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        // Gate 2: Allowlist + executable flag
        if (
            !$proposal->executable
            || !$this->guard->isExecutionAllowedInCurrentStage((string) $proposal->module_key)
            || !AiMutationCatalogRegistry::isAllowlistedProposal(
                (string) $proposal->module_key,
                (string) $proposal->action_name,
                (string) $proposal->domain_service
            )
        ) {
            $audit = $this->auditService->record('scope_violation_blocked', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => 'blocked',
                'error_message' => 'Proposal is not allowlisted for execution in the current stage.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'scope_violation_blocked',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'Proposal is not allowlisted for execution in Stage 4B.',
            ];
        }

        // Gate 3: Ownership check
        if ((int) $proposal->user_id !== (int) $user->id) {
            $audit = $this->auditService->record('execution_denied', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'result_status' => 'denied',
                'error_message' => 'Cross-user execution attempt blocked.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'You do not own this proposal.',
            ];
        }

        // Gate 4: Idempotent replay if already executed (zero business DB writes)
        if ($proposal->status === AiMutationProposal::STATUS_EXECUTED) {
            return $this->buildIdempotentReplayResponse($user, $proposal, $request, $auditContext);
        }

        // Gate 5: In-flight queued/executing -> HTTP 202
        if (in_array($proposal->status, [AiMutationProposal::STATUS_QUEUED, AiMutationProposal::STATUS_EXECUTING], true)) {
            return [
                'ok' => true,
                'status' => 202,
                'already_in_flight' => true,
                'queued' => $proposal->status === AiMutationProposal::STATUS_QUEUED,
                'executing' => $proposal->status === AiMutationProposal::STATUS_EXECUTING,
                'executable' => true,
                'executed' => false,
                'proposal' => $proposal->toClientPayload(true),
                'message' => "Proposal execution is currently '{$proposal->status}'.",
            ];
        }

        // Gate 6: Must be confirmed
        if ($proposal->status !== AiMutationProposal::STATUS_CONFIRMED) {
            $isExpiredStatus = $proposal->status === AiMutationProposal::STATUS_EXPIRED;
            $message = "Proposal must be confirmed before execution (current status: '{$proposal->status}').";
            $audit = $this->auditService->record('execution_rejected', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => $isExpiredStatus ? 'expired' : 'rejected',
                'error_message' => $message,
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => $isExpiredStatus ? 'execution_expired' : 'invalid_status',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => $message,
            ];
        }

        // Gate 7: Expiry check (cleanly transition confirmed -> expired)
        if ($proposal->isExpired()) {
            $expiredProposal = $this->transitionConfirmedToExpired($proposal);
            $audit = $this->auditService->record('execution_expired', $user, array_merge($auditContext, [
                'proposal_id' => $expiredProposal->id,
                'proposal_uuid' => $expiredProposal->uuid,
                'proposal_hash' => $expiredProposal->proposal_hash,
                'agent_run_id' => $expiredProposal->agent_run_id,
                'idempotency_key' => $expiredProposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $expiredProposal->module_key,
                'action_name' => $expiredProposal->action_name,
                'domain_service' => $expiredProposal->domain_service,
                'target_count' => $expiredProposal->target_count,
                'result_status' => 'expired',
                'error_message' => 'Proposal confirmation window expired before execution.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'execution_expired',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $expiredProposal->toClientPayload(true),
                'message' => 'Proposal confirmation window has expired and can no longer be executed.',
            ];
        }

        // Gate 8: Canonical hash integrity + supplied proposal_hash check (required on HTTP requests)
        $requireSuppliedHash = $request !== null
            || !empty($options['has_proposal_hash'])
            || array_key_exists('proposal_hash', $options);

        $suppliedHash = $options['proposal_hash'] ?? ($request?->input('proposal_hash'));
        $suppliedHashMismatch = $requireSuppliedHash
            && (!is_string($suppliedHash) || trim($suppliedHash) === '' || !hash_equals((string) $proposal->proposal_hash, trim($suppliedHash)));

        if (!$proposal->verifyIntegrity() || $suppliedHashMismatch) {
            $audit = $this->auditService->record('hash_mismatch', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => 'conflict',
                'error_message' => 'Proposal hash verification failed before execution.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'hash_mismatch',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => 'Proposal hash mismatch or integrity check failed.',
            ];
        }

        // Gate 8b: Confirmation proof check (confirmed_at, acknowledged_at, scrubbed challenge_phrase)
        if (!$this->hasConfirmationProof($proposal)) {
            $audit = $this->auditService->record('execution_rejected', $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => 'rejected',
                'error_message' => 'Proposal confirmation proof is incomplete.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'confirmation_incomplete',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $proposal->toClientPayload(true),
                'message' => 'Proposal confirmation proof is incomplete; re-stage and confirm the proposal.',
            ];
        }

        // Gate 9: Fresh user + role + module permission check
        $permCheck = $this->guard->canExecute($user, $proposal);
        if (empty($permCheck['allowed'])) {
            $status = (int) ($permCheck['status'] ?? 403);
            $code = (string) ($permCheck['code'] ?? 'execution_denied');
            $eventType = match ($code) {
                'kill_switch_blocked' => 'kill_switch_blocked',
                'execution_disabled' => 'execution_disabled_blocked',
                'scope_violation_blocked' => 'scope_violation_blocked',
                'execution_expired' => 'execution_expired',
                'hash_mismatch' => 'hash_mismatch',
                default => 'execution_denied',
            };

            $audit = $this->auditService->record($eventType, $user, array_merge($auditContext, [
                'proposal_id' => $proposal->id,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'agent_run_id' => $proposal->agent_run_id,
                'idempotency_key' => $proposal->idempotency_key,
                'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                'permission_granted' => false,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'domain_service' => $proposal->domain_service,
                'target_count' => $proposal->target_count,
                'result_status' => $status === 423 ? 'blocked' : ($status === 409 ? 'conflict' : 'denied'),
                'error_message' => $permCheck['reason'] ?? 'Missing required execution permissions.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => $status,
                'code' => $code,
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                'proposal' => $proposal->toClientPayload(true),
                'message' => (string) ($permCheck['reason'] ?? 'Execution denied.'),
            ];
        }

        return null;
    }

    /**
     * Gate 10: Transition to `queued` and dispatch queued bulk job.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function enqueueProposal(
        User $user,
        AiMutationProposal $proposal,
        ?Request $request,
        array $options
    ): array {
        $auditContext = $this->buildAuditContextSnapshot($request, $options['audit_context'] ?? []);

        $txResult = DB::transaction(function () use ($user, $proposal, $request, $auditContext): array {
            /** @var AiMutationProposal|null $locked */
            $locked = AiMutationProposal::query()
                ->whereKey($proposal->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return ['missing' => true];
            }
            if ($locked->status === AiMutationProposal::STATUS_EXECUTED) {
                return ['already_executed' => true, 'proposal' => $locked];
            }
            if (in_array($locked->status, [AiMutationProposal::STATUS_QUEUED, AiMutationProposal::STATUS_EXECUTING], true)) {
                return ['already_in_flight' => true, 'proposal' => $locked];
            }
            if ($locked->status !== AiMutationProposal::STATUS_CONFIRMED) {
                return ['invalid_status' => true, 'proposal' => $locked];
            }

            if (!$this->guard->isKillSwitchEnabled()) {
                return [
                    'blocked' => true,
                    'status' => 423,
                    'code' => 'kill_switch_blocked',
                    'event' => 'kill_switch_blocked',
                    'result_status' => 'blocked',
                    'message' => 'AI mutations are disabled by the global kill switch.',
                    'proposal' => $locked,
                ];
            }

            if (!$this->guard->isExecutionGloballyAllowed()) {
                $reason = app()->environment('production')
                    ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                    : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

                return [
                    'blocked' => true,
                    'status' => 423,
                    'code' => 'execution_disabled',
                    'event' => 'execution_disabled_blocked',
                    'result_status' => 'blocked',
                    'message' => $reason,
                    'proposal' => $locked,
                ];
            }

            if ($locked->isExpired()) {
                $locked = $this->transitionConfirmedToExpired($locked);

                return [
                    'expired' => true,
                    'proposal' => $locked,
                ];
            }

            if (!$locked->verifyIntegrity()) {
                return [
                    'blocked' => true,
                    'status' => 409,
                    'code' => 'hash_mismatch',
                    'event' => 'hash_mismatch',
                    'result_status' => 'conflict',
                    'message' => 'Proposal hash mismatch or integrity check failed.',
                    'proposal' => $locked,
                ];
            }

            if (!$this->hasConfirmationProof($locked)) {
                return [
                    'blocked' => true,
                    'status' => 409,
                    'code' => 'confirmation_incomplete',
                    'event' => 'execution_rejected',
                    'result_status' => 'rejected',
                    'message' => 'Proposal confirmation proof is incomplete; re-stage and confirm the proposal.',
                    'proposal' => $locked,
                ];
            }

            $permCheck = $this->guard->canExecute($user, $locked);
            if (empty($permCheck['allowed'])) {
                return [
                    'perm_denied' => true,
                    'perm_check' => $permCheck,
                    'proposal' => $locked,
                ];
            }

            $locked->status = AiMutationProposal::STATUS_QUEUED;
            $locked->save();

            $queuedProposal = $locked->fresh() ?? $locked;

            $audit = $this->auditService->record('mutation_queued', $user, array_merge($auditContext, [
                'proposal_id' => $queuedProposal->id,
                'proposal_uuid' => $queuedProposal->uuid,
                'proposal_hash' => $queuedProposal->proposal_hash,
                'agent_run_id' => $queuedProposal->agent_run_id,
                'idempotency_key' => $queuedProposal->idempotency_key,
                'permission_granted' => true,
                'module_key' => $queuedProposal->module_key,
                'action_name' => $queuedProposal->action_name,
                'domain_service' => $queuedProposal->domain_service,
                'target_count' => $queuedProposal->target_count,
                'result_status' => 'queued',
                'result_summary' => [
                    'ok' => true,
                    'status' => AiMutationProposal::STATUS_QUEUED,
                    'queued' => true,
                    'target_count' => (int) $queuedProposal->target_count,
                    'queue_connection' => (string) config('ai_mutations.queue_connection', 'database'),
                    'queue_name' => (string) config('ai_mutations.queue_name', 'ai-mutations'),
                ],
                'request' => $request,
            ]));

            $queuedId = (int) $queuedProposal->id;
            $actorId = (int) $user->id;

            TransactionAfterCommit::run(null, static function () use ($queuedId, $actorId, $auditContext): void {
                ExecuteAiMutationProposalJob::dispatch(
                    $queuedId,
                    $actorId,
                    $auditContext
                )
                    ->onConnection((string) config('ai_mutations.queue_connection', 'database'))
                    ->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
            });

            return [
                'queued' => true,
                'proposal' => $queuedProposal,
                'audit_ref' => $audit->audit_ref,
            ];
        });

        if (!empty($txResult['already_executed'])) {
            return $this->buildIdempotentReplayResponse($user, $txResult['proposal'], $request, $auditContext);
        }
        if (!empty($txResult['already_in_flight'])) {
            /** @var AiMutationProposal $inFlight */
            $inFlight = $txResult['proposal'];
            return [
                'ok' => true,
                'status' => 202,
                'already_in_flight' => true,
                'queued' => $inFlight->status === AiMutationProposal::STATUS_QUEUED,
                'executing' => $inFlight->status === AiMutationProposal::STATUS_EXECUTING,
                'executable' => true,
                'executed' => false,
                'proposal' => $inFlight->toClientPayload(true),
                'message' => 'Proposal execution is already in progress.',
            ];
        }
        if (!empty($txResult['expired'])) {
            /** @var AiMutationProposal $expiredProp */
            $expiredProp = $txResult['proposal'];
            $audit = $this->auditService->record('execution_expired', $user, array_merge($auditContext, [
                'proposal_id' => $expiredProp->id,
                'proposal_uuid' => $expiredProp->uuid,
                'proposal_hash' => $expiredProp->proposal_hash,
                'agent_run_id' => $expiredProp->agent_run_id,
                'idempotency_key' => $expiredProp->idempotency_key,
                'permission_granted' => false,
                'module_key' => $expiredProp->module_key,
                'action_name' => $expiredProp->action_name,
                'domain_service' => $expiredProp->domain_service,
                'target_count' => $expiredProp->target_count,
                'result_status' => 'expired',
                'error_message' => 'Proposal confirmation window expired before queuing.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'execution_expired',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $expiredProp->toClientPayload(true),
                'message' => 'Proposal confirmation window has expired and can no longer be executed.',
            ];
        }
        if (!empty($txResult['blocked'])) {
            /** @var AiMutationProposal $blockedProp */
            $blockedProp = $txResult['proposal'];
            $audit = $this->auditService->record((string) $txResult['event'], $user, array_merge($auditContext, [
                'proposal_id' => $blockedProp->id,
                'proposal_uuid' => $blockedProp->uuid,
                'proposal_hash' => $blockedProp->proposal_hash,
                'agent_run_id' => $blockedProp->agent_run_id,
                'idempotency_key' => $blockedProp->idempotency_key,
                'permission_granted' => false,
                'module_key' => $blockedProp->module_key,
                'action_name' => $blockedProp->action_name,
                'domain_service' => $blockedProp->domain_service,
                'target_count' => $blockedProp->target_count,
                'result_status' => (string) $txResult['result_status'],
                'error_message' => (string) $txResult['message'],
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => (int) $txResult['status'],
                'code' => (string) $txResult['code'],
                'executable' => (bool) $blockedProp->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => $blockedProp->toClientPayload(true),
                'message' => (string) $txResult['message'],
            ];
        }
        if (!empty($txResult['perm_denied'])) {
            /** @var AiMutationProposal $deniedProp */
            $deniedProp = $txResult['proposal'];
            $permCheck = $txResult['perm_check'];
            $status = (int) ($permCheck['status'] ?? 403);
            $code = (string) ($permCheck['code'] ?? 'execution_denied');
            $eventType = match ($code) {
                'kill_switch_blocked' => 'kill_switch_blocked',
                'execution_disabled' => 'execution_disabled_blocked',
                'scope_violation_blocked' => 'scope_violation_blocked',
                'execution_expired' => 'execution_expired',
                'hash_mismatch' => 'hash_mismatch',
                default => 'execution_denied',
            };

            $audit = $this->auditService->record($eventType, $user, array_merge($auditContext, [
                'proposal_id' => $deniedProp->id,
                'proposal_uuid' => $deniedProp->uuid,
                'proposal_hash' => $deniedProp->proposal_hash,
                'agent_run_id' => $deniedProp->agent_run_id,
                'idempotency_key' => $deniedProp->idempotency_key,
                'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                'permission_granted' => false,
                'module_key' => $deniedProp->module_key,
                'action_name' => $deniedProp->action_name,
                'domain_service' => $deniedProp->domain_service,
                'target_count' => $deniedProp->target_count,
                'result_status' => $status === 423 ? 'blocked' : ($status === 409 ? 'conflict' : 'denied'),
                'error_message' => $permCheck['reason'] ?? 'Missing required execution permissions.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => $status,
                'code' => $code,
                'executable' => (bool) $deniedProp->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                'proposal' => $deniedProp->toClientPayload(true),
                'message' => (string) ($permCheck['reason'] ?? 'Execution denied.'),
            ];
        }
        if (empty($txResult['queued'])) {
            /** @var AiMutationProposal $snap */
            $snap = $txResult['proposal'] ?? $proposal;
            $audit = $this->auditService->record('execution_rejected', $user, array_merge($auditContext, [
                'proposal_id' => $snap->id,
                'proposal_uuid' => $snap->uuid,
                'proposal_hash' => $snap->proposal_hash,
                'agent_run_id' => $snap->agent_run_id,
                'idempotency_key' => $snap->idempotency_key,
                'permission_granted' => false,
                'module_key' => $snap->module_key,
                'action_name' => $snap->action_name,
                'domain_service' => $snap->domain_service,
                'target_count' => $snap->target_count,
                'result_status' => 'rejected',
                'error_message' => 'Proposal could not be queued because its status changed concurrently.',
                'request' => $request,
            ]));

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'invalid_status',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'Proposal could not be queued because its status changed concurrently.',
            ];
        }

        /** @var AiMutationProposal $queuedProposal */
        $queuedProposal = $txResult['proposal'];
        $auditRef = (string) $txResult['audit_ref'];
        $queuedModuleKey = (string) $queuedProposal->module_key;
        $moduleLabel = match ($queuedModuleKey) {
            ChargesMutationCatalog::MODULE_KEY => 'charges',
            ProductionMutationCatalog::MODULE_KEY => 'production',
            ShippingsMutationCatalog::MODULE_KEY => 'shippings',
            default => 'spare parts',
        };
        $queuedColor = match ($queuedModuleKey) {
            ChargesMutationCatalog::MODULE_KEY => '#42A5F5',
            ProductionMutationCatalog::MODULE_KEY => '#00897B',
            ShippingsMutationCatalog::MODULE_KEY => '#4643a0',
            default => '#2563EB',
        };

        return [
            'ok' => true,
            'status' => 202,
            'queued' => true,
            'executable' => true,
            'executed' => false,
            'audit_ref' => $auditRef,
            'proposal' => $queuedProposal->toClientPayload(true),
            'message' => "Bulk {$moduleLabel} action queued ({$queuedProposal->target_count} item(s)).",
            'snackbar' => [
                'show' => true,
                'title' => 'Bulk Mutation Queued',
                'subtitle' => "{$queuedProposal->action_name} ({$queuedProposal->target_count} items)",
                'proposal_uuid' => $queuedProposal->uuid,
                'audit_ref' => $auditRef,
                'executable' => true,
                'executed' => false,
                'queued' => true,
                'actor_name' => $user->name,
                'color' => $queuedColor,
                'icon' => 'mdi-progress-clock',
                'timestamp' => now()->toIso8601String(),
            ],
        ];
    }

    /**
     * Gate 11: Shared transactional executor for both sync and queued execution paths.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function runExecutionPipeline(
        User $user,
        AiMutationProposal $proposal,
        string $expectedEntryStatus,
        ?Request $request,
        array $options
    ): array {
        $auditContext = $this->buildAuditContextSnapshot($request, $options['audit_context'] ?? []);

        try {
            $txResult = DB::transaction(function () use ($user, $proposal, $expectedEntryStatus, $request, $auditContext): array {
                /** @var AiMutationProposal|null $locked */
                $locked = AiMutationProposal::query()
                    ->whereKey($proposal->id)
                    ->lockForUpdate()
                    ->first();

                if (!$locked) {
                    throw new HttpException(404, 'Proposal not found.', null, ['X-Mutation-Code' => 'target_not_found'], 404);
                }

                if ($locked->status === AiMutationProposal::STATUS_EXECUTED) {
                    return ['already_executed' => true, 'proposal' => $locked];
                }

                if ($locked->status === AiMutationProposal::STATUS_CANCELLED) {
                    throw new HttpException(409, 'Proposal was cancelled before execution started.', null, ['X-Mutation-Code' => 'proposal_cancelled'], 409);
                }

                if ($locked->status !== $expectedEntryStatus) {
                    throw new HttpException(
                        409,
                        "Proposal cannot be executed from concurrent status '{$locked->status}'.",
                        null,
                        ['X-Mutation-Code' => 'invalid_status'],
                        409
                    );
                }

                if (!$this->guard->isKillSwitchEnabled()) {
                    throw new HttpException(
                        423,
                        'AI mutations are disabled by the global kill switch.',
                        null,
                        ['X-Mutation-Code' => 'kill_switch_blocked'],
                        423
                    );
                }

                if (!$this->guard->isExecutionGloballyAllowed()) {
                    $reason = app()->environment('production')
                        ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                        : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

                    throw new HttpException(
                        423,
                        $reason,
                        null,
                        ['X-Mutation-Code' => 'execution_disabled'],
                        423
                    );
                }

                if ((int) $locked->user_id !== (int) $user->id) {
                    throw new HttpException(
                        403,
                        'You do not own this proposal.',
                        null,
                        ['X-Mutation-Code' => 'ownership_mismatch'],
                        403
                    );
                }

                if ($locked->isExpired()) {
                    throw new HttpException(
                        409,
                        'Proposal confirmation window has expired and can no longer be executed.',
                        null,
                        ['X-Mutation-Code' => 'execution_expired'],
                        409
                    );
                }

                if (!$locked->verifyIntegrity()) {
                    throw new HttpException(
                        409,
                        'Proposal integrity verification failed.',
                        null,
                        ['X-Mutation-Code' => 'hash_mismatch'],
                        409
                    );
                }

                if (!$this->hasConfirmationProof($locked)) {
                    throw new HttpException(
                        409,
                        'Proposal confirmation proof is incomplete.',
                        null,
                        ['X-Mutation-Code' => 'confirmation_incomplete'],
                        409
                    );
                }

                $permCheck = $this->guard->canExecute($user, $locked);
                if (empty($permCheck['allowed'])) {
                    $permStatus = (int) ($permCheck['status'] ?? 403);
                    $permCode = (string) ($permCheck['code'] ?? 'execution_denied');

                    throw new HttpException(
                        $permStatus,
                        (string) ($permCheck['reason'] ?? 'Execution denied.'),
                        null,
                        ['X-Mutation-Code' => $permCode],
                        $permStatus
                    );
                }

                $locked->status = AiMutationProposal::STATUS_EXECUTING;
                $locked->save();

                $outcome = $this->dispatchDomainAction($user, $locked);

                $executedAt = now()->utc()->setMicrosecond(0)->toIso8601String();
                $executionResult = array_merge($outcome['execution_result'], [
                    'ok' => true,
                    'executed' => true,
                    'action_name' => $locked->action_name,
                    'module_key' => $locked->module_key,
                    'domain_service' => $locked->domain_service,
                    'atomicity_mode' => $locked->atomicity_mode,
                    'duplicate_policy' => $locked->duplicate_policy,
                    'confirmed_at' => $locked->confirmed_at?->toIso8601String(),
                    'executed_at' => $executedAt,
                ]);

                $audit = $this->auditService->record('mutation_executed', $user, array_merge($auditContext, [
                    'proposal_id' => $locked->id,
                    'proposal_uuid' => $locked->uuid,
                    'proposal_hash' => $locked->proposal_hash,
                    'agent_run_id' => $locked->agent_run_id,
                    'idempotency_key' => $locked->idempotency_key,
                    'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                    'permission_granted' => true,
                    'module_key' => $locked->module_key,
                    'action_name' => $locked->action_name,
                    'domain_service' => $locked->domain_service,
                    'target_type' => $outcome['target_type'] ?? 'SparePart',
                    'target_id' => isset($outcome['target_id']) ? (string) $outcome['target_id'] : null,
                    'target_count' => (int) ($outcome['affected_count'] ?? 1),
                    'before_snapshot' => $outcome['before_snapshot'],
                    'after_snapshot' => $outcome['after_snapshot'],
                    'result_status' => 'executed',
                    'result_summary' => array_merge($executionResult, [
                        'conversation_id' => $locked->conversation_id,
                        'ai_message_id' => $locked->ai_message_id,
                        'confirmed_at' => $locked->confirmed_at?->toIso8601String(),
                    ]),
                    'request' => $request,
                ]));

                $executionResult['audit_ref'] = $audit->audit_ref;

                $previewSummary = is_array($locked->preview_summary) ? $locked->preview_summary : [];
                $previewSummary['execution_result'] = $executionResult;

                $locked->preview_summary = $previewSummary;
                $locked->status = AiMutationProposal::STATUS_EXECUTED;
                $locked->save();

                return [
                    'executed' => true,
                    'proposal' => $locked->fresh(),
                    'audit_ref' => $audit->audit_ref,
                    'execution_result' => $executionResult,
                    'realtime_sync' => $outcome['realtime_sync'] ?? null,
                    'entity_meta' => $outcome['entity_meta'] ?? null,
                    'before_snapshot' => $outcome['before_snapshot'] ?? [],
                    'after_snapshot' => $outcome['after_snapshot'] ?? [],
                    'single_broadcasts' => $outcome['single_broadcasts'] ?? [],
                    'bulk_summary' => $outcome['bulk_summary'] ?? null,
                    'message' => (string) ($outcome['message'] ?? 'Spare parts action executed successfully.'),
                ];
            });

            if (!empty($txResult['already_executed'])) {
                return $this->buildIdempotentReplayResponse($user, $txResult['proposal'], $request, $auditContext);
            }

            /** @var AiMutationProposal $executedProposal */
            $executedProposal = $txResult['proposal'];
            $executionResult = $txResult['execution_result'];
            $auditRef = (string) $txResult['audit_ref'];
            $executedModuleKey = (string) $executedProposal->module_key;
            $isTrash = $executedModuleKey === TrashMutationCatalog::MODULE_KEY;
            $isCharges = $executedModuleKey === ChargesMutationCatalog::MODULE_KEY;
            $isProduction = $executedModuleKey === ProductionMutationCatalog::MODULE_KEY;
            $isShippings = $executedModuleKey === ShippingsMutationCatalog::MODULE_KEY;
            $broadcaster = match ($executedModuleKey) {
                ChargesMutationCatalog::MODULE_KEY => $this->chargesDomainService,
                ProductionMutationCatalog::MODULE_KEY => $this->productionDomainService,
                ShippingsMutationCatalog::MODULE_KEY => $this->shippingsDomainService,
                default => $this->domainService,
            };

            if ($isTrash && is_array($txResult['realtime_sync'] ?? null) && is_array($txResult['entity_meta'] ?? null)) {
                app(TrashDomainService::class)->dispatchPostCommitEffects(
                    $user,
                    $txResult['realtime_sync'],
                    $txResult['entity_meta'],
                    is_array($txResult['before_snapshot'] ?? null) ? $txResult['before_snapshot'] : [],
                    is_array($txResult['after_snapshot'] ?? null) ? $txResult['after_snapshot'] : []
                );
            }

            // Post-commit WebSocket / Notification / AuditLog dispatch (DB transaction is already committed).
            // Pass $toOthers = false so the actor's own SPA tab (where AI Assistant ran the HTTP call)
            // also receives the real-time domain ModelChanged event to sync open/keep-alive module pages.
            $aiWireMeta = [
                'source' => 'ai_mutation',
                'ai_mutation' => true,
                'proposal_uuid' => (string) $executedProposal->uuid,
            ];

            foreach ($txResult['single_broadcasts'] as $b) {
                $broadcaster->broadcastChangeAsActor(
                    $user,
                    $b['model'],
                    $b['action'],
                    (int) $b['record_id'],
                    $b['after'],
                    $b['before'],
                    [],
                    false,
                    $aiWireMeta
                );
            }

            if (is_array($txResult['bulk_summary'])) {
                $bs = $txResult['bulk_summary'];
                $bulkSummaryData = array_merge($bs['summary_data'], [
                    'is_bulk_summary' => true,
                    'requires_refresh' => true,
                    'source' => 'ai_mutation',
                    'ai_mutation' => true,
                    'proposal_uuid' => (string) $executedProposal->uuid,
                ]);
                $broadcaster->dispatchBulkConsolidatedSummary(
                    $user,
                    $bs['model_name'],
                    $bs['action'],
                    $bulkSummaryData,
                    $bs['audit_records'],
                    false
                );
                if (($isCharges || $isProduction || $isShippings) && !empty($bs['summary_data']['warehouse_touched'])) {
                    $broadcaster->broadcastChangeAsActor($user, 'WarehouseBalance', 'updated', 0, [
                        'is_bulk_summary' => true,
                        'requires_refresh' => true,
                        'warehouse_touched' => true,
                        'source' => 'ai_mutation',
                        'ai_mutation' => true,
                        'proposal_uuid' => (string) $executedProposal->uuid,
                    ], [], [], false);
                }
            }

            $isTrashRestore = $isTrash && strtolower((string) $executedProposal->operation_type) === 'restore';
            $responsePayload = [
                'ok' => true,
                'status' => 200,
                'executable' => true,
                'executed' => true,
                'queued' => false,
                'idempotent_replay' => false,
                'audit_ref' => $auditRef,
                'execution_result' => $executionResult,
                'proposal' => $executedProposal->toClientPayload(true),
                'message' => $txResult['message'],
                'snackbar' => [
                    'show' => true,
                    'title' => match (true) {
                        $isTrashRestore => 'Records Restored from Trash',
                        $isTrash => 'Records Moved to Trash',
                        $isCharges => 'Charges Action Executed',
                        $isProduction => 'Production Action Executed',
                        $isShippings => 'Shippings Action Executed',
                        default => 'Spare Parts Action Executed',
                    },
                    'subtitle' => $txResult['message'],
                    'proposal_uuid' => $executedProposal->uuid,
                    'audit_ref' => $auditRef,
                    'executable' => true,
                    'executed' => true,
                    'actor_name' => $user->name,
                    'color' => match (true) {
                        $isTrashRestore => '#10B981',
                        $isTrash => '#F59E0B',
                        $isCharges => '#42A5F5',
                        $isProduction => '#00897B',
                        $isShippings => '#4643a0',
                        default => '#2563EB',
                    },
                    'icon' => match (true) {
                        $isTrashRestore => 'mdi-restore',
                        $isTrash => 'mdi-delete-outline',
                        $isCharges => 'mdi-receipt-text-check',
                        $isProduction => 'mdi-factory',
                        $isShippings => 'mdi-truck-fast-outline',
                        default => 'mdi-wrench-check',
                    },
                    'timestamp' => now()->toIso8601String(),
                ],
            ];

            if (is_array($txResult['realtime_sync'] ?? null)) {
                $responsePayload['realtime_sync'] = $txResult['realtime_sync'];
            }

            return $responsePayload;
        } catch (ShippingConflictException $e) {
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_CONFLICT,
                'execution_conflict',
                'concurrency_conflict',
                $sanitizedMsg,
                [],
                $request,
                $auditContext,
                [
                    'shipping_id' => $e->shippingId,
                    'expected_version' => $e->expectedVersion,
                    'actual_version' => $e->actualVersion,
                ]
            );

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'concurrency_conflict',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'shipping_id' => $e->shippingId,
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $sanitizedMsg,
            ];
        } catch (ProductionConflictException $e) {
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_CONFLICT,
                'execution_conflict',
                'concurrency_conflict',
                $sanitizedMsg,
                [],
                $request,
                $auditContext,
                [
                    'production_id' => $e->productionId,
                    'expected_version' => $e->expectedVersion,
                    'actual_version' => $e->actualVersion,
                ]
            );

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'concurrency_conflict',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'production_id' => $e->productionId,
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $sanitizedMsg,
            ];
        } catch (ChargeConflictException $e) {
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_CONFLICT,
                'execution_conflict',
                'concurrency_conflict',
                $sanitizedMsg,
                [],
                $request,
                $auditContext,
                [
                    'charge_id' => $e->chargeId,
                    'expected_version' => $e->expectedVersion,
                    'actual_version' => $e->actualVersion,
                ]
            );

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'concurrency_conflict',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'charge_id' => $e->chargeId,
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $sanitizedMsg,
            ];
        } catch (SparePartConflictException $e) {
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_CONFLICT,
                'execution_conflict',
                'spare_part_version_conflict',
                $e->getMessage(),
                [],
                $request,
                $auditContext,
                [
                    'spare_part_id' => $e->sparePartId,
                    'expected_version' => $e->expectedVersion,
                    'actual_version' => $e->actualVersion,
                ]
            );

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'spare_part_version_conflict',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'spare_part_id' => $e->sparePartId,
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $e->getMessage(),
            ];
        } catch (InsufficientSparePartStockException $e) {
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_FAILED,
                'execution_failed',
                'insufficient_spare_part_stock',
                $sanitizedMsg,
                [],
                $request,
                $auditContext,
                $e->toArray()
            );

            return [
                'ok' => false,
                'status' => 422,
                'code' => 'insufficient_spare_part_stock',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'errors' => $e->toArray()['errors'] ?? [],
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $sanitizedMsg,
            ];
        } catch (ValidationException $e) {
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_FAILED,
                'execution_failed',
                'validation_failed',
                $sanitizedMsg,
                [],
                $request,
                $auditContext,
                ['errors' => $e->errors()]
            );

            return [
                'ok' => false,
                'status' => 422,
                'code' => 'validation_failed',
                'executable' => true,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'errors' => $e->errors(),
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $sanitizedMsg,
            ];
        } catch (HttpException $e) {
            $statusCode = $e->getStatusCode();
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $headerCode = $e->getHeaders()['X-Mutation-Code'] ?? null;

            $code = is_string($headerCode) && $headerCode !== ''
                ? $headerCode
                : match ($statusCode) {
                    423 => 'kill_switch_blocked',
                    403 => 'execution_denied',
                    404 => 'target_not_found',
                    default => 'execution_aborted',
                };

            $eventType = match ($code) {
                'kill_switch_blocked' => 'kill_switch_blocked',
                'execution_disabled' => 'execution_disabled_blocked',
                'scope_violation_blocked' => 'scope_violation_blocked',
                'execution_expired' => 'execution_expired',
                'hash_mismatch' => 'hash_mismatch',
                'proposal_cancelled' => 'execution_cancelled',
                'confirmation_incomplete', 'invalid_status' => 'execution_rejected',
                'ownership_mismatch', 'execution_denied', 'inactive_user', 'missing_role', 'prohibited_operation_blocked' => 'execution_denied',
                default => match ($statusCode) {
                    423 => 'kill_switch_blocked',
                    403 => 'execution_denied',
                    default => 'execution_failed',
                },
            };

            $fresh = $proposal->fresh() ?? $proposal;
            $targetStatus = match (true) {
                $fresh->status === AiMutationProposal::STATUS_CANCELLED || $code === 'proposal_cancelled' => AiMutationProposal::STATUS_CANCELLED,
                $code === 'execution_expired' => AiMutationProposal::STATUS_EXPIRED,
                $code === 'hash_mismatch' || $statusCode === 409 => AiMutationProposal::STATUS_CONFLICT,
                default => AiMutationProposal::STATUS_FAILED,
            };

            $audit = $this->recordTerminalFailureState(
                $user,
                $fresh,
                $targetStatus,
                $eventType,
                $code,
                $sanitizedMsg,
                [],
                $request,
                $auditContext
            );

            $response = [
                'ok' => false,
                'status' => $statusCode,
                'code' => $code,
                'executable' => (bool) $fresh->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => ($fresh->fresh() ?? $fresh)->toClientPayload(true),
                'message' => $sanitizedMsg !== '' ? $sanitizedMsg : 'Execution aborted.',
            ];

            if ($code === 'proposal_cancelled') {
                $response['no_broadcast'] = true;
            }

            return $response;
        } catch (Throwable $e) {
            $sanitizedMsg = $this->logger->sanitizeError($e->getMessage());
            $audit = $this->recordTerminalFailureState(
                $user,
                $proposal,
                AiMutationProposal::STATUS_FAILED,
                'execution_failed',
                'execution_failed',
                $sanitizedMsg !== '' ? $sanitizedMsg : 'Execution failed unexpectedly.',
                [],
                $request,
                $auditContext
            );

            return [
                'ok' => false,
                'status' => 422,
                'code' => 'execution_failed',
                'executable' => (bool) $proposal->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'proposal' => ($proposal->fresh() ?? $proposal)->toClientPayload(true),
                'message' => $sanitizedMsg !== '' ? $sanitizedMsg : 'Execution failed.',
            ];
        }
    }

    /**
     * Dispatch the exact allowlisted SparePartsDomainService, ChargesDomainService, ProductionDomainService, or ShippingsDomainService method(s) inside an active transaction.
     *
     * @return array<string, mixed>
     */
    private function dispatchDomainAction(User $user, AiMutationProposal $proposal): array
    {
        $moduleKey = trim((string) $proposal->module_key);
        $actionName = (string) $proposal->action_name;
        $payload = is_array($proposal->normalized_payload) ? $proposal->normalized_payload : [];
        $targetVersions = is_array($proposal->target_versions) ? $proposal->target_versions : [];

        if ($moduleKey === TrashMutationCatalog::MODULE_KEY) {
            return app(TrashDomainService::class)->executeAction($user, $proposal);
        }

        if ($moduleKey === ShippingsMutationCatalog::MODULE_KEY) {
            return match ($actionName) {
                'create_draft_shipping' => $this->execCreateDraftShipping($user, $payload),
                'update_draft_shipping' => $this->execUpdateDraftShipping($user, $payload, $targetVersions),
                'submit_draft_shipping' => $this->execSubmitDraftShipping($user, $payload, $targetVersions),
                'cancel_draft_shipping' => $this->execCancelDraftShipping($user, $payload, $targetVersions),
                'bulk_create_draft_shippings' => $this->execBulkCreateDraftShippings($user, $proposal, $payload),
                default => throw new RuntimeException("Unsupported Shippings action '{$actionName}'."),
            };
        }

        if ($moduleKey === ProductionMutationCatalog::MODULE_KEY) {
            return match ($actionName) {
                'create_draft_production' => $this->execCreateDraftProduction($user, $payload),
                'update_draft_production' => $this->execUpdateDraftProduction($user, $payload, $targetVersions),
                'submit_draft_production' => $this->execSubmitDraftProduction($user, $payload, $targetVersions),
                'cancel_draft_production' => $this->execCancelDraftProduction($user, $payload, $targetVersions),
                'bulk_create_draft_productions' => $this->execBulkCreateDraftProductions($user, $proposal, $payload),
                default => throw new RuntimeException("Unsupported Production action '{$actionName}'."),
            };
        }

        if ($moduleKey === ChargesMutationCatalog::MODULE_KEY) {
            return match ($actionName) {
                'create_draft_charge' => $this->execCreateDraftCharge($user, $payload),
                'update_draft_charge' => $this->execUpdateDraftCharge($user, $payload, $targetVersions),
                'submit_draft_charge' => $this->execSubmitDraftCharge($user, $payload, $targetVersions),
                'cancel_draft_charge' => $this->execCancelDraftCharge($user, $payload, $targetVersions),
                'bulk_create_draft_charges' => $this->execBulkCreateDraftCharges($user, $proposal, $payload),
                default => throw new RuntimeException("Unsupported Charges action '{$actionName}'."),
            };
        }

        return match ($actionName) {
            'create_spare_part' => $this->execCreateSparePart($user, $payload),
            'update_spare_part' => $this->execUpdateSparePart($user, $payload, $targetVersions),
            'stock_in' => $this->execStockIn($user, $payload, $targetVersions),
            'stock_out' => $this->execStockOut($user, $payload, $targetVersions),
            'return_spare_part' => $this->execReturnOrAdjust($user, $payload, $targetVersions, 'return'),
            'adjust_spare_part_stock' => $this->execReturnOrAdjust($user, $payload, $targetVersions, 'adjustment'),
            'reverse_spare_part_movement' => $this->execReverseMovement($user, $payload, $targetVersions),
            'bulk_create_spare_parts' => $this->execBulkCreateParts($user, $proposal, $payload),
            'bulk_spare_part_movements' => $this->execBulkMovements($user, $proposal, $payload, $targetVersions),
            default => throw new RuntimeException("Unsupported Spare Parts action '{$actionName}'."),
        };
    }

    private function resolveExpectedShippingVersion(array $targetVersions, int $shippingId): ?string
    {
        $raw = $targetVersions["shipping:{$shippingId}"]
            ?? $targetVersions['shipping']
            ?? $targetVersions[(string) $shippingId]
            ?? $targetVersions[0]
            ?? null;

        return $raw !== null && trim((string) $raw) !== '' ? (string) $raw : null;
    }

    private function execCreateDraftShipping(User $user, array $payload): array
    {
        $shipInput = is_array($payload['shipping'] ?? null) ? $payload['shipping'] : $payload;

        $res = $this->shippingsDomainService->createDraftShipping($shipInput, $user, [
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Shipping $shipping */
        $shipping = $res['shipping'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);
        $after = $res['after'] ?? $shipping->toArray();

        $broadcasts = [[
            'model' => 'Shipping',
            'action' => 'created',
            'record_id' => (int) $shipping->id,
            'before' => [],
            'after' => $after,
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $shipping->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Shipping',
            'target_id' => (int) $shipping->id,
            'affected_count' => 1,
            'before_snapshot' => null,
            'after_snapshot' => $after,
            'single_broadcasts' => $broadcasts,
            'message' => sprintf(
                'Created draft shipping #%d (%s, %.2f kg, %.2f MAD TTC).',
                $shipping->id,
                $shipping->date ? $shipping->date->toDateString() : '',
                (float) ($shipping->total_weight ?? 0),
                (float) ($shipping->total_ttc ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'created_count' => 1,
                'shipping_id' => (int) $shipping->id,
                'total_weight' => (float) ($shipping->total_weight ?? 0),
                'total_price' => (float) ($shipping->total_price ?? 0),
                'tva_rate' => (float) ($shipping->tva_rate ?? 0),
                'tva_amount' => (float) ($shipping->tva_amount ?? 0),
                'total_ttc' => (float) ($shipping->total_ttc ?? 0),
                'allow_invoice' => (bool) $shipping->allow_invoice,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execUpdateDraftShipping(User $user, array $payload, array $targetVersions): array
    {
        $shippingId = (int) ($payload['shipping_id'] ?? 0);
        /** @var Shipping|null $shipping */
        $shipping = Shipping::withTrashed()->find($shippingId);
        if (!$shipping) {
            throw new HttpException(404, "Target shipping #{$shippingId} was not found.", null, [], 404);
        }

        $shipInput = is_array($payload['shipping'] ?? null) ? $payload['shipping'] : [];
        $expectedVersion = $this->resolveExpectedShippingVersion($targetVersions, $shippingId);

        $res = $this->shippingsDomainService->updateDraftShipping($shipping, $shipInput, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Shipping $updated */
        $updated = $res['shipping'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);

        $broadcasts = [[
            'model' => 'Shipping',
            'action' => 'updated',
            'record_id' => (int) $updated->id,
            'before' => $res['before'],
            'after' => $res['after'],
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $updated->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Shipping',
            'target_id' => (int) $updated->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => $broadcasts,
            'message' => sprintf(
                'Updated draft shipping #%d (%.2f kg, %.2f MAD TTC).',
                $updated->id,
                (float) ($updated->total_weight ?? 0),
                (float) ($updated->total_ttc ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'shipping_id' => (int) $updated->id,
                'total_weight' => (float) ($updated->total_weight ?? 0),
                'total_price' => (float) ($updated->total_price ?? 0),
                'tva_rate' => (float) ($updated->tva_rate ?? 0),
                'tva_amount' => (float) ($updated->tva_amount ?? 0),
                'total_ttc' => (float) ($updated->total_ttc ?? 0),
                'allow_invoice' => (bool) $updated->allow_invoice,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execSubmitDraftShipping(User $user, array $payload, array $targetVersions): array
    {
        $shippingId = (int) ($payload['shipping_id'] ?? 0);
        /** @var Shipping|null $shipping */
        $shipping = Shipping::withTrashed()->find($shippingId);
        if (!$shipping) {
            throw new HttpException(404, "Target shipping #{$shippingId} was not found.", null, [], 404);
        }

        $expectedVersion = $this->resolveExpectedShippingVersion($targetVersions, $shippingId);

        $res = $this->shippingsDomainService->submitDraftShipping($shipping, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Shipping $submitted */
        $submitted = $res['shipping'];

        return [
            'target_type' => 'Shipping',
            'target_id' => (int) $submitted->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => [[
                'model' => 'Shipping',
                'action' => 'updated',
                'record_id' => (int) $submitted->id,
                'before' => $res['before'],
                'after' => $res['after'],
            ]],
            'message' => sprintf(
                'Submitted draft shipping #%d for manual invoicing (%.2f kg, %.2f MAD TTC).',
                $submitted->id,
                (float) ($submitted->total_weight ?? 0),
                (float) ($submitted->total_ttc ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'shipping_id' => (int) $submitted->id,
                'total_weight' => (float) ($submitted->total_weight ?? 0),
                'total_price' => (float) ($submitted->total_price ?? 0),
                'tva_rate' => (float) ($submitted->tva_rate ?? 0),
                'tva_amount' => (float) ($submitted->tva_amount ?? 0),
                'total_ttc' => (float) ($submitted->total_ttc ?? 0),
                'allow_invoice' => (bool) $submitted->allow_invoice,
            ],
        ];
    }

    private function execCancelDraftShipping(User $user, array $payload, array $targetVersions): array
    {
        $shippingId = (int) ($payload['shipping_id'] ?? 0);
        /** @var Shipping|null $shipping */
        $shipping = Shipping::withTrashed()->find($shippingId);
        if (!$shipping) {
            throw new HttpException(404, "Target shipping #{$shippingId} was not found.", null, [], 404);
        }

        $reason = isset($payload['reason']) && trim((string) $payload['reason']) !== ''
            ? trim((string) $payload['reason'])
            : null;
        $expectedVersion = $this->resolveExpectedShippingVersion($targetVersions, $shippingId);

        $res = $this->shippingsDomainService->cancelDraftShipping($shipping, $user, $reason, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Shipping $cancelled */
        $cancelled = $res['shipping'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);

        $broadcasts = [[
            'model' => 'Shipping',
            'action' => 'deleted',
            'record_id' => (int) $cancelled->id,
            'before' => $res['before'],
            'after' => $res['before'],
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $cancelled->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Shipping',
            'target_id' => (int) $cancelled->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => [
                'deleted' => true,
                'shipping_id' => (int) $cancelled->id,
                'cancellation_reason' => $reason,
            ],
            'single_broadcasts' => $broadcasts,
            'message' => "Cancelled (soft-deleted) draft shipping #{$cancelled->id}.",
            'execution_result' => [
                'affected_count' => 1,
                'deleted_count' => 1,
                'shipping_id' => (int) $cancelled->id,
                'deleted' => true,
                'reason' => $reason,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execBulkCreateDraftShippings(User $user, AiMutationProposal $proposal, array $payload): array
    {
        $this->assertChunkExecutionGuards($user, $proposal);

        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft shipping creation requires a non-empty items array.'],
            ]);
        }

        $duplicatePolicy = strtolower(trim((string) ($proposal->duplicate_policy ?: 'reject')));
        if (!in_array($duplicatePolicy, ['reject', 'skip'], true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => ["Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: reject, skip."],
            ]);
        }

        $guardrails = (array) config('ai_mutations.shippings', []);
        $maxBulkItems = max(0, (int) ($guardrails['max_bulk_items'] ?? 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) ($guardrails['max_bulk_total_mad'] ?? 25000000);

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk draft shipping creation cannot exceed {$maxBulkItems} items per request."],
            ]);
        }

        $skippedDuplicates = [];
        if ($duplicatePolicy === 'skip' && is_array($payload['preview_skipped_duplicates'] ?? null)) {
            foreach ($payload['preview_skipped_duplicates'] as $skippedItem) {
                if (is_array($skippedItem)) {
                    $skippedDuplicates[] = $skippedItem;
                }
            }
        }

        $itemsToCreate = [];
        $seenBatchKeys = [];
        $clientAccumulated = [];
        $balanceStockOutAccumulated = [];
        $warehouseStockOutAccumulated = [];
        $combinedWeight = 0.0;
        $combinedPrice = 0.0;
        $combinedTva = 0.0;
        $combinedTtc = 0.0;

        foreach ($items as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk shipping item must be an object.'],
                ]);
            }

            if (array_key_exists('allow_invoice', $rawItem) || array_key_exists('invoice_id', $rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.allow_invoice" => ['Direct setting of allow_invoice or invoice_id is prohibited.'],
                ]);
            }

            try {
                $normalized = $this->shippingsDomainService->normalizeAndComputeShipping($rawItem);
                $this->shippingsDomainService->assertFiscalYearOpen($normalized['header']['date']);
            } catch (ValidationException $e) {
                $prefixed = [];
                foreach ($e->errors() as $field => $messages) {
                    $prefixed["items.{$idx}.{$field}"] = $messages;
                }
                throw ValidationException::withMessages($prefixed);
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];

            $catId = (int) $header['shipping_category_id'];
            $shippingNums = is_array($header['shipping_tracking_number']) ? $header['shipping_tracking_number'] : [];
            $onpNums = is_array($header['tracking_onp_numbers']) ? $header['tracking_onp_numbers'] : [];

            $intraConflict = null;
            foreach ($shippingNums as $num) {
                if (isset($seenBatchKeys["{$catId}:shipping:{$num}"])) {
                    $intraConflict = ['field' => 'shipping_tracking_number', 'tracking_number' => $num];
                    break;
                }
            }
            if ($intraConflict === null) {
                foreach ($onpNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:onp:{$num}"])) {
                        $intraConflict = ['field' => 'tracking_onp_numbers', 'tracking_number' => $num];
                        break;
                    }
                }
            }

            if ($intraConflict !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => $intraConflict['field'],
                        'tracking_number' => $intraConflict['tracking_number'],
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraConflict['field']}" => [
                        "Duplicate tracking number '{$intraConflict['tracking_number']}' within bulk payload.",
                    ],
                ]);
            }

            $dbConflicts = $this->shippingsDomainService->findDuplicateTrackingConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = array_filter([
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'] ?? null,
                        'reason' => 'database_duplicate',
                        'existing_shipping_id' => $first['shipping_id'],
                    ], static fn ($v) => $v !== null);
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [
                        "Duplicate tracking number '{$first['tracking_number']}' conflicts with existing shipping #{$first['shipping_id']}.",
                    ],
                ]);
            }

            // Cumulative stock_out depletion across batch items (balance-level + warehouse-level)
            foreach ($normalized['stock_out_requests'] as $req) {
                if (!empty($req['selected_balance_id'])) {
                    $balKey = (string) $req['selected_balance_id'];
                    $priorBalWeight = $balanceStockOutAccumulated[$balKey] ?? 0.0;
                    $projectedBalWeight = round($priorBalWeight + (float) $req['weight'], 2);

                    if ($projectedBalWeight > (float) $req['available_before'] + 0.009) {
                        $remaining = max(0.0, round((float) $req['available_before'] - $priorBalWeight, 2));
                        throw ValidationException::withMessages([
                            "items.{$idx}.details.{$req['line_index']}.weight" => [
                                sprintf(
                                    'Cumulative bulk stock_out exceeds available stock in balance #%d: requested %.2f kg, remaining %.2f kg.',
                                    $req['selected_balance_id'],
                                    $req['weight'],
                                    $remaining
                                ),
                            ],
                        ]);
                    }
                    $balanceStockOutAccumulated[$balKey] = $projectedBalWeight;
                }

                $whKey = "{$req['warehouse_id']}:{$req['stockable_type']}:{$req['stockable_id']}";
                $priorWhWeight = $warehouseStockOutAccumulated[$whKey] ?? 0.0;
                $projectedWhWeight = round($priorWhWeight + (float) $req['weight'], 2);

                if ($projectedWhWeight > (float) $req['warehouse_available_before'] + 0.009) {
                    $remaining = max(0.0, round((float) $req['warehouse_available_before'] - $priorWhWeight, 2));
                    throw ValidationException::withMessages([
                        "items.{$idx}.details.{$req['line_index']}.weight" => [
                            sprintf(
                                'Cumulative bulk stock_out exceeds available stock in warehouse #%d for %s #%d: requested %.2f kg, remaining %.2f kg.',
                                $req['warehouse_id'],
                                $req['stockable_type'],
                                $req['stockable_id'],
                                $req['weight'],
                                $remaining
                            ),
                        ],
                    ]);
                }

                $warehouseStockOutAccumulated[$whKey] = $projectedWhWeight;
            }

            if (!empty($header['client_id'])) {
                $cliId = (int) $header['client_id'];
                $client = Client::query()->whereNull('deleted_at')->find($cliId);
                if ($client && $client->enable_plafond && $client->block_on_plafond) {
                    $mode = $client->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$cliId}:{$dateObj->year}"
                        : "{$cliId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $clientAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkClientPlafond($client, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.client_id" => [
                                $plafondCheck['message'] ?: "Cumulative client plafond exceeded for client #{$cliId}.",
                            ],
                        ]);
                    }
                    $clientAccumulated[$periodKey] = $projectedDelta;
                }
            }

            foreach ($shippingNums as $num) {
                $seenBatchKeys["{$catId}:shipping:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            $combinedWeight = round($combinedWeight + (float) $totals['total_weight'], 2);
            $combinedPrice = round($combinedPrice + (float) $totals['total_price'], 2);
            $combinedTva = round($combinedTva + (float) $totals['tva_amount'], 2);
            $combinedTtc = round($combinedTtc + (float) $totals['total_ttc'], 2);

            $itemsToCreate[] = $rawItem;
        }

        if (empty($itemsToCreate)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk shipping items matched existing tracking numbers and were skipped; nothing to create.'],
            ]);
        }

        if ($combinedTtc > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total TTC ({$combinedTtc} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $chunkSize = max(1, (int) config('ai_mutations.bulk_chunk_size', 25));
        $chunks = array_chunk($itemsToCreate, $chunkSize);

        $createdIds = [];
        $auditRecords = [];
        $afterSnapshots = [];
        $warehouseTouched = false;

        foreach ($chunks as $chunk) {
            $this->assertChunkExecutionGuards($user, $proposal);

            foreach ($chunk as $rawItem) {
                $res = $this->shippingsDomainService->createDraftShipping($rawItem, $user, [
                    'use_transaction' => false,
                    'skip_broadcast' => true,
                    'skip_audit_log' => true,
                ]);

                /** @var Shipping $created */
                $created = $res['shipping'];
                $createdIds[] = (int) $created->id;
                if (!empty($res['warehouse_touched'])) {
                    $warehouseTouched = true;
                }

                $afterSnapshots[] = [
                    'id' => (int) $created->id,
                    'date' => $created->date ? $created->date->toDateString() : null,
                    'total_weight' => (float) ($created->total_weight ?? 0),
                    'total_price' => (float) ($created->total_price ?? 0),
                    'tva_rate' => (float) ($created->tva_rate ?? 0),
                    'tva_amount' => (float) ($created->tva_amount ?? 0),
                    'total_ttc' => (float) ($created->total_ttc ?? 0),
                    'allow_invoice' => (bool) $created->allow_invoice,
                ];

                $auditRecords[] = [
                    'model' => 'Shipping',
                    'action' => 'created',
                    'record_id' => (int) $created->id,
                    'old_data' => [],
                    'new_data' => $res['after'],
                ];
            }
        }

        $createdCount = count($createdIds);
        $skippedCount = count($skippedDuplicates);

        $summaryData = [
            'action_name' => 'bulk_create_draft_shippings',
            'proposal_uuid' => $proposal->uuid,
            'updated_ids' => $createdIds,
            'created_ids' => $createdIds,
            'updated_count' => $createdCount,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'affected_count' => $createdCount,
            'total_weight' => $combinedWeight,
            'total_price' => $combinedPrice,
            'tva_amount' => $combinedTva,
            'total_ttc' => $combinedTtc,
            'currency' => (string) ($guardrails['currency'] ?? 'MAD'),
            'warehouse_touched' => $warehouseTouched,
        ];

        return [
            'target_type' => 'Shipping',
            'target_id' => $createdIds[0] ?? null,
            'affected_count' => $createdCount,
            'before_snapshot' => [],
            'after_snapshot' => $afterSnapshots,
            'single_broadcasts' => [],
            'bulk_summary' => [
                'model_name' => 'Shipping',
                'action' => 'created',
                'summary_data' => $summaryData,
                'audit_records' => $auditRecords,
            ],
            'message' => "Bulk created {$createdCount} draft shipping(s)" . ($skippedCount > 0 ? " ({$skippedCount} duplicate(s) skipped)" : '') . '.',
            'execution_result' => [
                'affected_count' => $createdCount,
                'created_count' => $createdCount,
                'skipped_count' => $skippedCount,
                'shipping_ids' => $createdIds,
                'skipped_duplicates' => $skippedDuplicates,
                'totals' => [
                    'total_weight' => $combinedWeight,
                    'total_price' => $combinedPrice,
                    'tva_amount' => $combinedTva,
                    'total_ttc' => $combinedTtc,
                ],
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function resolveExpectedProductionVersion(array $targetVersions, int $productionId): ?string
    {
        $raw = $targetVersions["production:{$productionId}"]
            ?? $targetVersions['production']
            ?? $targetVersions[(string) $productionId]
            ?? $targetVersions[0]
            ?? null;

        return $raw !== null && trim((string) $raw) !== '' ? (string) $raw : null;
    }

    private function execCreateDraftProduction(User $user, array $payload): array
    {
        $prodInput = is_array($payload['production'] ?? null) ? $payload['production'] : $payload;

        $res = $this->productionDomainService->createDraftProduction($prodInput, $user, [
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Production $production */
        $production = $res['production'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);
        $after = $res['after'] ?? $production->toArray();

        $broadcasts = [[
            'model' => 'Production',
            'action' => 'created',
            'record_id' => (int) $production->id,
            'before' => [],
            'after' => $after,
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $production->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Production',
            'target_id' => (int) $production->id,
            'affected_count' => 1,
            'before_snapshot' => null,
            'after_snapshot' => $after,
            'single_broadcasts' => $broadcasts,
            'message' => sprintf(
                'Created draft production #%d (%s, %.2f kg, %.2f MAD).',
                $production->id,
                $production->date ? $production->date->toDateString() : '',
                (float) ($production->total_weight ?? 0),
                (float) ($production->total_price ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'created_count' => 1,
                'production_id' => (int) $production->id,
                'total_weight' => (float) ($production->total_weight ?? 0),
                'total_price' => (float) ($production->total_price ?? 0),
                'total_secondary_packaging_cost' => (float) ($production->total_secondary_packaging_cost ?? 0),
                'equilibrium' => (float) ($production->equilibrium ?? 0),
                'equilibrium_status' => (string) ($production->equilibrium_status ?? 'balanced'),
                'allow_invoice' => (bool) $production->allow_invoice,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execUpdateDraftProduction(User $user, array $payload, array $targetVersions): array
    {
        $productionId = (int) ($payload['production_id'] ?? 0);
        /** @var Production|null $production */
        $production = Production::withTrashed()->find($productionId);
        if (!$production) {
            throw new HttpException(404, "Target production #{$productionId} was not found.", null, [], 404);
        }

        $prodInput = is_array($payload['production'] ?? null) ? $payload['production'] : [];
        $expectedVersion = $this->resolveExpectedProductionVersion($targetVersions, $productionId);

        $res = $this->productionDomainService->updateDraftProduction($production, $prodInput, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Production $updated */
        $updated = $res['production'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);

        $broadcasts = [[
            'model' => 'Production',
            'action' => 'updated',
            'record_id' => (int) $updated->id,
            'before' => $res['before'],
            'after' => $res['after'],
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $updated->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Production',
            'target_id' => (int) $updated->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => $broadcasts,
            'message' => sprintf(
                'Updated draft production #%d (%.2f kg, %.2f MAD).',
                $updated->id,
                (float) ($updated->total_weight ?? 0),
                (float) ($updated->total_price ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'production_id' => (int) $updated->id,
                'total_weight' => (float) ($updated->total_weight ?? 0),
                'total_price' => (float) ($updated->total_price ?? 0),
                'total_secondary_packaging_cost' => (float) ($updated->total_secondary_packaging_cost ?? 0),
                'equilibrium' => (float) ($updated->equilibrium ?? 0),
                'equilibrium_status' => (string) ($updated->equilibrium_status ?? 'balanced'),
                'allow_invoice' => (bool) $updated->allow_invoice,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execSubmitDraftProduction(User $user, array $payload, array $targetVersions): array
    {
        $productionId = (int) ($payload['production_id'] ?? 0);
        /** @var Production|null $production */
        $production = Production::withTrashed()->find($productionId);
        if (!$production) {
            throw new HttpException(404, "Target production #{$productionId} was not found.", null, [], 404);
        }

        $expectedVersion = $this->resolveExpectedProductionVersion($targetVersions, $productionId);

        $res = $this->productionDomainService->submitDraftProduction($production, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Production $submitted */
        $submitted = $res['production'];

        return [
            'target_type' => 'Production',
            'target_id' => (int) $submitted->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => [[
                'model' => 'Production',
                'action' => 'updated',
                'record_id' => (int) $submitted->id,
                'before' => $res['before'],
                'after' => $res['after'],
            ]],
            'message' => sprintf(
                'Submitted draft production #%d for manual invoicing (%.2f kg, %.2f MAD).',
                $submitted->id,
                (float) ($submitted->total_weight ?? 0),
                (float) ($submitted->total_price ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'production_id' => (int) $submitted->id,
                'total_weight' => (float) ($submitted->total_weight ?? 0),
                'total_price' => (float) ($submitted->total_price ?? 0),
                'total_secondary_packaging_cost' => (float) ($submitted->total_secondary_packaging_cost ?? 0),
                'equilibrium' => (float) ($submitted->equilibrium ?? 0),
                'equilibrium_status' => (string) ($submitted->equilibrium_status ?? 'balanced'),
                'allow_invoice' => (bool) $submitted->allow_invoice,
            ],
        ];
    }

    private function execCancelDraftProduction(User $user, array $payload, array $targetVersions): array
    {
        $productionId = (int) ($payload['production_id'] ?? 0);
        /** @var Production|null $production */
        $production = Production::withTrashed()->find($productionId);
        if (!$production) {
            throw new HttpException(404, "Target production #{$productionId} was not found.", null, [], 404);
        }

        $reason = isset($payload['reason']) && trim((string) $payload['reason']) !== ''
            ? trim((string) $payload['reason'])
            : null;
        $expectedVersion = $this->resolveExpectedProductionVersion($targetVersions, $productionId);

        $res = $this->productionDomainService->cancelDraftProduction($production, $user, $reason, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Production $cancelled */
        $cancelled = $res['production'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);

        $broadcasts = [[
            'model' => 'Production',
            'action' => 'deleted',
            'record_id' => (int) $cancelled->id,
            'before' => $res['before'],
            'after' => $res['before'],
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $cancelled->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Production',
            'target_id' => (int) $cancelled->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => [
                'deleted' => true,
                'production_id' => (int) $cancelled->id,
                'cancellation_reason' => $reason,
            ],
            'single_broadcasts' => $broadcasts,
            'message' => "Cancelled (soft-deleted) draft production #{$cancelled->id}.",
            'execution_result' => [
                'affected_count' => 1,
                'deleted_count' => 1,
                'production_id' => (int) $cancelled->id,
                'deleted' => true,
                'reason' => $reason,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execBulkCreateDraftProductions(User $user, AiMutationProposal $proposal, array $payload): array
    {
        $this->assertChunkExecutionGuards($user, $proposal);

        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft production creation requires a non-empty items array.'],
            ]);
        }

        $duplicatePolicy = strtolower(trim((string) ($proposal->duplicate_policy ?: 'reject')));
        if (!in_array($duplicatePolicy, ['reject', 'skip'], true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => ["Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: reject, skip."],
            ]);
        }

        $guardrails = (array) config('ai_mutations.production', []);
        $maxBulkItems = max(0, (int) ($guardrails['max_bulk_items'] ?? 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) ($guardrails['max_bulk_total_mad'] ?? 25000000);

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk draft production creation cannot exceed {$maxBulkItems} items per request."],
            ]);
        }

        $skippedDuplicates = [];
        if ($duplicatePolicy === 'skip' && is_array($payload['preview_skipped_duplicates'] ?? null)) {
            foreach ($payload['preview_skipped_duplicates'] as $skippedItem) {
                if (is_array($skippedItem)) {
                    $skippedDuplicates[] = $skippedItem;
                }
            }
        }

        $itemsToCreate = [];
        $seenBatchKeys = [];
        $seenChargeIds = [];
        $supplierAccumulated = [];
        $clientAccumulated = [];
        $stockOutAccumulated = [];
        $combinedWeight = 0.0;
        $combinedPrice = 0.0;
        $combinedSecondaryCost = 0.0;

        foreach ($items as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk production item must be an object.'],
                ]);
            }

            if (
                array_key_exists('allow_invoice', $rawItem)
                || array_key_exists('supplier_invoice_id', $rawItem)
                || array_key_exists('client_invoice_id', $rawItem)
            ) {
                throw ValidationException::withMessages([
                    "items.{$idx}.allow_invoice" => ['Direct setting of allow_invoice, supplier_invoice_id, or client_invoice_id is prohibited.'],
                ]);
            }

            try {
                $normalized = $this->productionDomainService->normalizeAndComputeProduction($rawItem);
                $this->productionDomainService->assertFiscalYearsOpen(
                    $normalized['header']['date'],
                    $normalized['header']['charge_id'] ?? null
                );
            } catch (ValidationException $e) {
                $prefixed = [];
                foreach ($e->errors() as $field => $messages) {
                    $prefixed["items.{$idx}.{$field}"] = $messages;
                }
                throw ValidationException::withMessages($prefixed);
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];

            $itemChargeId = $header['charge_id'] ?? null;
            if ($itemChargeId !== null && isset($seenChargeIds[(int) $itemChargeId])) {
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => 'charge_id',
                        'charge_id' => (int) $itemChargeId,
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.charge_id" => ["Duplicate charge_id '#{$itemChargeId}' within bulk payload."],
                ]);
            }

            $catId = (int) $header['production_category_id'];
            $prodNums = is_array($header['production_tracking_number']) ? $header['production_tracking_number'] : [];
            $receptionNums = is_array($header['reception_tracking_number']) ? $header['reception_tracking_number'] : [];
            $onpNums = is_array($header['tracking_onp_numbers']) ? $header['tracking_onp_numbers'] : [];

            $intraConflict = null;
            foreach ($prodNums as $num) {
                if (isset($seenBatchKeys["{$catId}:production:{$num}"])) {
                    $intraConflict = ['field' => 'production_tracking_number', 'tracking_number' => $num];
                    break;
                }
            }
            if ($intraConflict === null) {
                foreach ($receptionNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:reception:{$num}"])) {
                        $intraConflict = ['field' => 'reception_tracking_number', 'tracking_number' => $num];
                        break;
                    }
                }
            }
            if ($intraConflict === null) {
                foreach ($onpNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:onp:{$num}"])) {
                        $intraConflict = ['field' => 'tracking_onp_numbers', 'tracking_number' => $num];
                        break;
                    }
                }
            }

            if ($intraConflict !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => $intraConflict['field'],
                        'tracking_number' => $intraConflict['tracking_number'],
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraConflict['field']}" => [
                        "Duplicate tracking number '{$intraConflict['tracking_number']}' within bulk payload.",
                    ],
                ]);
            }

            $dbConflicts = $this->productionDomainService->findDuplicateConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = array_filter([
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'] ?? null,
                        'charge_id' => $first['charge_id'] ?? null,
                        'reason' => 'database_duplicate',
                        'existing_production_id' => $first['production_id'],
                    ], static fn ($v) => $v !== null);
                    continue;
                }

                $msg = $first['field'] === 'charge_id'
                    ? "Charge #{$first['charge_id']} conflicts with existing production #{$first['production_id']}."
                    : "Duplicate tracking number '{$first['tracking_number']}' conflicts with existing production #{$first['production_id']}.";
                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [$msg],
                ]);
            }

            // Cumulative stock_out depletion across batch items
            foreach ($normalized['stock_out_requests'] as $req) {
                $stockKey = "{$req['warehouse_id']}:{$req['stockable_type']}:{$req['stockable_id']}:" . ($req['tracking_number'] ?? '');
                $priorWeight = $stockOutAccumulated[$stockKey] ?? 0.0;
                $projectedWeight = round($priorWeight + (float) $req['weight'], 2);

                if ($projectedWeight > (float) $req['available_before'] + 0.009) {
                    $remaining = max(0.0, round((float) $req['available_before'] - $priorWeight, 2));
                    throw ValidationException::withMessages([
                        "items.{$idx}.details.{$req['line_index']}.weight" => [
                            sprintf(
                                'Cumulative bulk stock_out exceeds available stock in warehouse #%d for %s #%d: requested %.2f kg, remaining %.2f kg.',
                                $req['warehouse_id'],
                                $req['stockable_type'],
                                $req['stockable_id'],
                                $req['weight'],
                                $remaining
                            ),
                        ],
                    ]);
                }

                $stockOutAccumulated[$stockKey] = $projectedWeight;
            }

            if (!empty($header['supplier_id'])) {
                $supId = (int) $header['supplier_id'];
                $supplier = Supplier::query()->whereNull('deleted_at')->find($supId);
                if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                    $mode = $supplier->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$supId}:{$dateObj->year}"
                        : "{$supId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $supplierAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkSupplierPlafond($supplier, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.supplier_id" => [
                                $plafondCheck['message'] ?: "Cumulative supplier plafond exceeded for supplier #{$supId}.",
                            ],
                        ]);
                    }
                    $supplierAccumulated[$periodKey] = $projectedDelta;
                }
            }

            if (!empty($header['client_id'])) {
                $cliId = (int) $header['client_id'];
                $client = Client::query()->whereNull('deleted_at')->find($cliId);
                if ($client && $client->enable_plafond && $client->block_on_plafond) {
                    $mode = $client->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$cliId}:{$dateObj->year}"
                        : "{$cliId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $clientAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkClientPlafond($client, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.client_id" => [
                                $plafondCheck['message'] ?: "Cumulative client plafond exceeded for client #{$cliId}.",
                            ],
                        ]);
                    }
                    $clientAccumulated[$periodKey] = $projectedDelta;
                }
            }

            if ($itemChargeId !== null) {
                $seenChargeIds[(int) $itemChargeId] = true;
            }
            foreach ($prodNums as $num) {
                $seenBatchKeys["{$catId}:production:{$num}"] = true;
            }
            foreach ($receptionNums as $num) {
                $seenBatchKeys["{$catId}:reception:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            $combinedWeight = round($combinedWeight + (float) $totals['total_weight'], 2);
            $combinedPrice = round($combinedPrice + (float) $totals['total_price'], 2);
            $combinedSecondaryCost = round($combinedSecondaryCost + (float) $totals['total_secondary_packaging_cost'], 2);

            $itemsToCreate[] = $rawItem;
        }

        if (empty($itemsToCreate)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk production items matched existing tracking numbers or charge_ids and were skipped; nothing to create.'],
            ]);
        }

        if ($combinedPrice > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total price ({$combinedPrice} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $chunkSize = max(1, (int) config('ai_mutations.bulk_chunk_size', 25));
        $chunks = array_chunk($itemsToCreate, $chunkSize);

        $createdIds = [];
        $auditRecords = [];
        $afterSnapshots = [];
        $warehouseTouched = false;

        foreach ($chunks as $chunk) {
            $this->assertChunkExecutionGuards($user, $proposal);

            foreach ($chunk as $rawItem) {
                $res = $this->productionDomainService->createDraftProduction($rawItem, $user, [
                    'use_transaction' => false,
                    'skip_broadcast' => true,
                    'skip_audit_log' => true,
                ]);

                /** @var Production $created */
                $created = $res['production'];
                $createdIds[] = (int) $created->id;
                if (!empty($res['warehouse_touched'])) {
                    $warehouseTouched = true;
                }

                $afterSnapshots[] = [
                    'id' => (int) $created->id,
                    'date' => $created->date ? $created->date->toDateString() : null,
                    'total_weight' => (float) ($created->total_weight ?? 0),
                    'total_price' => (float) ($created->total_price ?? 0),
                    'equilibrium' => (float) ($created->equilibrium ?? 0),
                    'equilibrium_status' => (string) ($created->equilibrium_status ?? 'balanced'),
                    'allow_invoice' => (bool) $created->allow_invoice,
                ];

                $auditRecords[] = [
                    'model' => 'Production',
                    'action' => 'created',
                    'record_id' => (int) $created->id,
                    'old_data' => [],
                    'new_data' => $res['after'],
                ];
            }
        }

        $createdCount = count($createdIds);
        $skippedCount = count($skippedDuplicates);

        $summaryData = [
            'action_name' => 'bulk_create_draft_productions',
            'proposal_uuid' => $proposal->uuid,
            'updated_ids' => $createdIds,
            'created_ids' => $createdIds,
            'updated_count' => $createdCount,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'affected_count' => $createdCount,
            'total_weight' => $combinedWeight,
            'total_price' => $combinedPrice,
            'total_secondary_packaging_cost' => $combinedSecondaryCost,
            'currency' => (string) ($guardrails['currency'] ?? 'MAD'),
            'warehouse_touched' => $warehouseTouched,
        ];

        return [
            'target_type' => 'Production',
            'target_id' => $createdIds[0] ?? null,
            'affected_count' => $createdCount,
            'before_snapshot' => [],
            'after_snapshot' => $afterSnapshots,
            'single_broadcasts' => [],
            'bulk_summary' => [
                'model_name' => 'Production',
                'action' => 'created',
                'summary_data' => $summaryData,
                'audit_records' => $auditRecords,
            ],
            'message' => "Bulk created {$createdCount} draft production(s)" . ($skippedCount > 0 ? " ({$skippedCount} duplicate(s) skipped)" : '') . '.',
            'execution_result' => [
                'affected_count' => $createdCount,
                'created_count' => $createdCount,
                'skipped_count' => $skippedCount,
                'production_ids' => $createdIds,
                'skipped_duplicates' => $skippedDuplicates,
                'totals' => [
                    'total_weight' => $combinedWeight,
                    'total_price' => $combinedPrice,
                    'total_secondary_packaging_cost' => $combinedSecondaryCost,
                ],
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function resolveExpectedChargeVersion(array $targetVersions, int $chargeId): ?string
    {
        $raw = $targetVersions["charge:{$chargeId}"]
            ?? $targetVersions['charge']
            ?? $targetVersions[(string) $chargeId]
            ?? $targetVersions[0]
            ?? null;

        return $raw !== null && trim((string) $raw) !== '' ? (string) $raw : null;
    }

    private function execCreateDraftCharge(User $user, array $payload): array
    {
        $chargeInput = is_array($payload['charge'] ?? null) ? $payload['charge'] : $payload;

        $res = $this->chargesDomainService->createDraftCharge($chargeInput, $user, [
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Charge $charge */
        $charge = $res['charge'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);
        $after = $res['after'] ?? $charge->toArray();

        $broadcasts = [[
            'model' => 'Charge',
            'action' => 'created',
            'record_id' => (int) $charge->id,
            'before' => [],
            'after' => $after,
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $charge->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Charge',
            'target_id' => (int) $charge->id,
            'affected_count' => 1,
            'before_snapshot' => null,
            'after_snapshot' => $after,
            'single_broadcasts' => $broadcasts,
            'message' => sprintf(
                'Created draft charge #%d (%s, %.2f MAD TTC).',
                $charge->id,
                $charge->date ? $charge->date->toDateString() : '',
                (float) ($charge->total_ttc ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'created_count' => 1,
                'charge_id' => (int) $charge->id,
                'total_price' => (float) ($charge->total_price ?? 0),
                'tva_rate' => (float) ($charge->tva_rate ?? 0),
                'tva_amount' => (float) ($charge->tva_amount ?? 0),
                'total_ttc' => (float) ($charge->total_ttc ?? 0),
                'total_weight' => (float) ($charge->total_weight ?? 0),
                'allow_invoice' => (bool) $charge->allow_invoice,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execUpdateDraftCharge(User $user, array $payload, array $targetVersions): array
    {
        $chargeId = (int) ($payload['charge_id'] ?? 0);
        /** @var Charge|null $charge */
        $charge = Charge::withTrashed()->find($chargeId);
        if (!$charge) {
            throw new HttpException(404, "Target charge #{$chargeId} was not found.", null, [], 404);
        }

        $chargeInput = is_array($payload['charge'] ?? null) ? $payload['charge'] : [];
        $expectedVersion = $this->resolveExpectedChargeVersion($targetVersions, $chargeId);

        $res = $this->chargesDomainService->updateDraftCharge($charge, $chargeInput, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Charge $updated */
        $updated = $res['charge'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);

        $broadcasts = [[
            'model' => 'Charge',
            'action' => 'updated',
            'record_id' => (int) $updated->id,
            'before' => $res['before'],
            'after' => $res['after'],
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $updated->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Charge',
            'target_id' => (int) $updated->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => $broadcasts,
            'message' => sprintf(
                'Updated draft charge #%d (%.2f MAD TTC).',
                $updated->id,
                (float) ($updated->total_ttc ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'charge_id' => (int) $updated->id,
                'total_price' => (float) ($updated->total_price ?? 0),
                'tva_rate' => (float) ($updated->tva_rate ?? 0),
                'tva_amount' => (float) ($updated->tva_amount ?? 0),
                'total_ttc' => (float) ($updated->total_ttc ?? 0),
                'total_weight' => (float) ($updated->total_weight ?? 0),
                'allow_invoice' => (bool) $updated->allow_invoice,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execSubmitDraftCharge(User $user, array $payload, array $targetVersions): array
    {
        $chargeId = (int) ($payload['charge_id'] ?? 0);
        /** @var Charge|null $charge */
        $charge = Charge::withTrashed()->find($chargeId);
        if (!$charge) {
            throw new HttpException(404, "Target charge #{$chargeId} was not found.", null, [], 404);
        }

        $expectedVersion = $this->resolveExpectedChargeVersion($targetVersions, $chargeId);

        $res = $this->chargesDomainService->submitDraftCharge($charge, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Charge $submitted */
        $submitted = $res['charge'];

        return [
            'target_type' => 'Charge',
            'target_id' => (int) $submitted->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => [[
                'model' => 'Charge',
                'action' => 'updated',
                'record_id' => (int) $submitted->id,
                'before' => $res['before'],
                'after' => $res['after'],
            ]],
            'message' => sprintf(
                'Submitted draft charge #%d for manual invoicing (%.2f MAD TTC).',
                $submitted->id,
                (float) ($submitted->total_ttc ?? 0)
            ),
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'charge_id' => (int) $submitted->id,
                'total_price' => (float) ($submitted->total_price ?? 0),
                'tva_rate' => (float) ($submitted->tva_rate ?? 0),
                'tva_amount' => (float) ($submitted->tva_amount ?? 0),
                'total_ttc' => (float) ($submitted->total_ttc ?? 0),
                'total_weight' => (float) ($submitted->total_weight ?? 0),
                'allow_invoice' => (bool) $submitted->allow_invoice,
            ],
        ];
    }

    private function execCancelDraftCharge(User $user, array $payload, array $targetVersions): array
    {
        $chargeId = (int) ($payload['charge_id'] ?? 0);
        /** @var Charge|null $charge */
        $charge = Charge::withTrashed()->find($chargeId);
        if (!$charge) {
            throw new HttpException(404, "Target charge #{$chargeId} was not found.", null, [], 404);
        }

        $reason = isset($payload['reason']) && trim((string) $payload['reason']) !== ''
            ? trim((string) $payload['reason'])
            : null;
        $expectedVersion = $this->resolveExpectedChargeVersion($targetVersions, $chargeId);

        $res = $this->chargesDomainService->cancelDraftCharge($charge, $user, $reason, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'skip_broadcast' => true,
            'skip_audit_log' => true,
        ]);

        /** @var Charge $cancelled */
        $cancelled = $res['charge'];
        $warehouseTouched = (bool) ($res['warehouse_touched'] ?? false);

        $broadcasts = [[
            'model' => 'Charge',
            'action' => 'deleted',
            'record_id' => (int) $cancelled->id,
            'before' => $res['before'],
            'after' => $res['before'],
        ]];
        if ($warehouseTouched) {
            $broadcasts[] = [
                'model' => 'WarehouseBalance',
                'action' => 'updated',
                'record_id' => (int) $cancelled->id,
                'before' => [],
                'after' => [],
            ];
        }

        return [
            'target_type' => 'Charge',
            'target_id' => (int) $cancelled->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => [
                'deleted' => true,
                'charge_id' => (int) $cancelled->id,
                'cancellation_reason' => $reason,
            ],
            'single_broadcasts' => $broadcasts,
            'message' => "Cancelled (soft-deleted) draft charge #{$cancelled->id}.",
            'execution_result' => [
                'affected_count' => 1,
                'deleted_count' => 1,
                'charge_id' => (int) $cancelled->id,
                'deleted' => true,
                'reason' => $reason,
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execBulkCreateDraftCharges(User $user, AiMutationProposal $proposal, array $payload): array
    {
        $this->assertChunkExecutionGuards($user, $proposal);

        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft charge creation requires a non-empty items array.'],
            ]);
        }

        $duplicatePolicy = strtolower(trim((string) ($proposal->duplicate_policy ?: 'reject')));
        if (!in_array($duplicatePolicy, ['reject', 'skip'], true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => ["Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: reject, skip."],
            ]);
        }

        $guardrails = (array) config('ai_mutations.charges', []);
        $maxBulkItems = max(0, (int) ($guardrails['max_bulk_items'] ?? 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) ($guardrails['max_bulk_total_mad'] ?? 25000000);

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk draft charge creation cannot exceed {$maxBulkItems} items per request."],
            ]);
        }

        $skippedDuplicates = [];
        if ($duplicatePolicy === 'skip' && is_array($payload['preview_skipped_duplicates'] ?? null)) {
            foreach ($payload['preview_skipped_duplicates'] as $skippedItem) {
                if (is_array($skippedItem)) {
                    $skippedDuplicates[] = $skippedItem;
                }
            }
        }

        $itemsToCreate = [];
        $seenBatchKeys = [];
        $supplierAccumulated = [];
        $combinedWeight = 0.0;
        $combinedWeightInvoice = 0.0;
        $combinedPrice = 0.0;
        $combinedTva = 0.0;
        $combinedTtc = 0.0;

        foreach ($items as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk charge item must be an object.'],
                ]);
            }

            if (array_key_exists('allow_invoice', $rawItem) || array_key_exists('invoice_id', $rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.allow_invoice" => ['Direct setting of allow_invoice or invoice_id is prohibited.'],
                ]);
            }

            try {
                $normalized = $this->chargesDomainService->normalizeAndComputeCharge($rawItem);
                $this->chargesDomainService->assertFiscalYearOpen($normalized['header']['date']);
            } catch (ValidationException $e) {
                $prefixed = [];
                foreach ($e->errors() as $field => $messages) {
                    $prefixed["items.{$idx}.{$field}"] = $messages;
                }
                throw ValidationException::withMessages($prefixed);
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];
            $catId = (int) $header['charge_category_id'];
            $receptionNums = is_array($header['reception_tracking_number']) ? $header['reception_tracking_number'] : [];
            $onpNums = is_array($header['tracking_onp_numbers']) ? $header['tracking_onp_numbers'] : [];

            $intraConflict = null;
            foreach ($receptionNums as $num) {
                if (isset($seenBatchKeys["{$catId}:reception:{$num}"])) {
                    $intraConflict = ['field' => 'reception_tracking_number', 'tracking_number' => $num];
                    break;
                }
            }
            if ($intraConflict === null) {
                foreach ($onpNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:onp:{$num}"])) {
                        $intraConflict = ['field' => 'tracking_onp_numbers', 'tracking_number' => $num];
                        break;
                    }
                }
            }

            if ($intraConflict !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => $intraConflict['field'],
                        'tracking_number' => $intraConflict['tracking_number'],
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraConflict['field']}" => [
                        "Duplicate tracking number '{$intraConflict['tracking_number']}' within bulk payload.",
                    ],
                ]);
            }

            $dbConflicts = $this->chargesDomainService->findDuplicateTrackingConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'],
                        'reason' => 'database_duplicate',
                        'existing_charge_id' => $first['charge_id'],
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [
                        "Duplicate tracking number '{$first['tracking_number']}' conflicts with existing charge #{$first['charge_id']}.",
                    ],
                ]);
            }

            foreach ($receptionNums as $num) {
                $seenBatchKeys["{$catId}:reception:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            if (!empty($header['supplier_id'])) {
                $supId = (int) $header['supplier_id'];
                $supplier = Supplier::query()->whereNull('deleted_at')->find($supId);
                if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                    $mode = $supplier->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$supId}:{$dateObj->year}"
                        : "{$supId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $supplierAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkSupplierPlafond($supplier, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.supplier_id" => [
                                $plafondCheck['message'] ?: "Cumulative supplier plafond exceeded for supplier #{$supId}.",
                            ],
                        ]);
                    }
                    $supplierAccumulated[$periodKey] = $projectedDelta;
                }
            }

            $combinedWeight = round($combinedWeight + (float) $totals['total_weight'], 2);
            $combinedWeightInvoice = round($combinedWeightInvoice + (float) $totals['total_weight_invoice'], 2);
            $combinedPrice = round($combinedPrice + (float) $totals['total_price'], 2);
            $combinedTva = round($combinedTva + (float) $totals['tva_amount'], 2);
            $combinedTtc = round($combinedTtc + (float) $totals['total_ttc'], 2);

            $itemsToCreate[] = $rawItem;
        }

        if (empty($itemsToCreate)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk charge items matched existing tracking numbers and were skipped; nothing to create.'],
            ]);
        }

        if ($combinedTtc > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total TTC ({$combinedTtc} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $chunkSize = max(1, (int) config('ai_mutations.bulk_chunk_size', 25));
        $chunks = array_chunk($itemsToCreate, $chunkSize);

        $createdIds = [];
        $auditRecords = [];
        $afterSnapshots = [];
        $warehouseTouched = false;

        foreach ($chunks as $chunk) {
            $this->assertChunkExecutionGuards($user, $proposal);

            foreach ($chunk as $rawItem) {
                $res = $this->chargesDomainService->createDraftCharge($rawItem, $user, [
                    'use_transaction' => false,
                    'skip_broadcast' => true,
                    'skip_audit_log' => true,
                ]);

                /** @var Charge $created */
                $created = $res['charge'];
                $createdIds[] = (int) $created->id;
                if (!empty($res['warehouse_touched'])) {
                    $warehouseTouched = true;
                }

                $afterSnapshots[] = [
                    'id' => (int) $created->id,
                    'date' => $created->date ? $created->date->toDateString() : null,
                    'total_price' => (float) ($created->total_price ?? 0),
                    'total_ttc' => (float) ($created->total_ttc ?? 0),
                    'allow_invoice' => (bool) $created->allow_invoice,
                ];

                $auditRecords[] = [
                    'model' => 'Charge',
                    'action' => 'created',
                    'record_id' => (int) $created->id,
                    'old_data' => [],
                    'new_data' => $res['after'],
                ];
            }
        }

        $createdCount = count($createdIds);
        $skippedCount = count($skippedDuplicates);

        $summaryData = [
            'action_name' => 'bulk_create_draft_charges',
            'proposal_uuid' => $proposal->uuid,
            'updated_ids' => $createdIds,
            'created_ids' => $createdIds,
            'updated_count' => $createdCount,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'affected_count' => $createdCount,
            'total_weight' => $combinedWeight,
            'total_weight_invoice' => $combinedWeightInvoice,
            'total_price' => $combinedPrice,
            'tva_amount' => $combinedTva,
            'total_ttc' => $combinedTtc,
            'currency' => (string) ($guardrails['currency'] ?? 'MAD'),
            'warehouse_touched' => $warehouseTouched,
        ];

        return [
            'target_type' => 'Charge',
            'target_id' => $createdIds[0] ?? null,
            'affected_count' => $createdCount,
            'before_snapshot' => [],
            'after_snapshot' => $afterSnapshots,
            'single_broadcasts' => [],
            'bulk_summary' => [
                'model_name' => 'Charge',
                'action' => 'created',
                'summary_data' => $summaryData,
                'audit_records' => $auditRecords,
            ],
            'message' => "Bulk created {$createdCount} draft charge(s)" . ($skippedCount > 0 ? " ({$skippedCount} duplicate(s) skipped)" : '') . '.',
            'execution_result' => [
                'affected_count' => $createdCount,
                'created_count' => $createdCount,
                'skipped_count' => $skippedCount,
                'charge_ids' => $createdIds,
                'skipped_duplicates' => $skippedDuplicates,
                'totals' => [
                    'total_weight' => $combinedWeight,
                    'total_weight_invoice' => $combinedWeightInvoice,
                    'total_price' => $combinedPrice,
                    'tva_amount' => $combinedTva,
                    'total_ttc' => $combinedTtc,
                ],
                'warehouse_touched' => $warehouseTouched,
            ],
        ];
    }

    private function execCreateSparePart(User $user, array $payload): array
    {
        $attrs = is_array($payload['attributes'] ?? null) ? $payload['attributes'] : [];
        $res = $this->domainService->createPart($attrs, $user, [
            'use_transaction' => false,
            'suppress_broadcast' => true,
            'enforce_duplicate_guard' => true,
            'duplicate_policy' => 'reject',
        ]);

        /** @var SparePart $part */
        $part = $res['spare_part'];
        /** @var SparePartMovement|null $opening */
        $opening = $res['opening_movement'] ?? null;

        $broadcasts = [[
            'model' => 'SparePart',
            'action' => 'created',
            'record_id' => (int) $part->id,
            'before' => [],
            'after' => $res['after'] ?? $part->toArray(),
        ]];
        if ($opening) {
            $broadcasts[] = [
                'model' => 'SparePartMovement',
                'action' => 'created',
                'record_id' => (int) $opening->id,
                'before' => [],
                'after' => $opening->toArray(),
            ];
        }

        return [
            'target_type' => 'SparePart',
            'target_id' => (int) $part->id,
            'affected_count' => 1,
            'before_snapshot' => null,
            'after_snapshot' => $res['after'] ?? $part->toArray(),
            'single_broadcasts' => $broadcasts,
            'message' => "Created spare part {$part->reference} ({$part->name}).",
            'execution_result' => [
                'affected_count' => 1,
                'created_count' => 1,
                'spare_part_id' => (int) $part->id,
                'spare_part_reference' => (string) $part->reference,
                'opening_movement_id' => $opening ? (int) $opening->id : null,
                'opening_movement_reference' => $opening ? (string) $opening->reference : null,
                'references' => array_values(array_filter([$part->reference, $opening?->reference])),
            ],
        ];
    }

    private function execUpdateSparePart(User $user, array $payload, array $targetVersions): array
    {
        $partId = (int) ($payload['spare_part_id'] ?? 0);
        /** @var SparePart|null $part */
        $part = SparePart::whereNull('deleted_at')->find($partId);
        if (!$part) {
            throw new HttpException(404, "Target spare part #{$partId} was not found.", null, [], 404);
        }

        $changes = is_array($payload['changes'] ?? null) ? $payload['changes'] : [];
        $expectedVersion = $targetVersions["part:{$partId}"] ?? ($targetVersions[(string) $partId] ?? null);

        $res = $this->domainService->updatePart($part, $changes, $user, [
            'expected_version' => $expectedVersion,
            'strict_allowlist' => true,
            'use_transaction' => false,
            'suppress_broadcast' => true,
        ]);

        /** @var SparePart $updated */
        $updated = $res['spare_part'];

        return [
            'target_type' => 'SparePart',
            'target_id' => (int) $updated->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => [[
                'model' => 'SparePart',
                'action' => 'updated',
                'record_id' => (int) $updated->id,
                'before' => $res['before'],
                'after' => $res['after'],
            ]],
            'message' => "Updated spare part {$updated->reference} ({$updated->name}).",
            'execution_result' => [
                'affected_count' => 1,
                'updated_count' => 1,
                'spare_part_id' => (int) $updated->id,
                'spare_part_reference' => (string) $updated->reference,
                'references' => [(string) $updated->reference],
            ],
        ];
    }

    private function execStockIn(User $user, array $payload, array $targetVersions): array
    {
        $partId = (int) ($payload['spare_part_id'] ?? 0);
        /** @var SparePart|null $part */
        $part = SparePart::whereNull('deleted_at')->find($partId);
        if (!$part) {
            throw new HttpException(404, "Target spare part #{$partId} was not found.", null, [], 404);
        }

        $movementData = is_array($payload['movement'] ?? null) ? $payload['movement'] : [];
        $expectedVersion = $targetVersions["part:{$partId}"] ?? ($targetVersions[(string) $partId] ?? null);

        $res = $this->domainService->recordStockIn($part, $movementData, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'suppress_broadcast' => true,
        ]);

        return $this->formatSingleMovementOutcome($res, 'Stock-in');
    }

    private function execStockOut(User $user, array $payload, array $targetVersions): array
    {
        $partId = (int) ($payload['spare_part_id'] ?? 0);
        /** @var SparePart|null $part */
        $part = SparePart::whereNull('deleted_at')->find($partId);
        if (!$part) {
            throw new HttpException(404, "Target spare part #{$partId} was not found.", null, [], 404);
        }

        $movementData = is_array($payload['movement'] ?? null) ? $payload['movement'] : [];
        $expectedVersion = $targetVersions["part:{$partId}"] ?? ($targetVersions[(string) $partId] ?? null);

        $res = $this->domainService->recordStockOut($part, $movementData, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'suppress_broadcast' => true,
        ]);

        return $this->formatSingleMovementOutcome($res, 'Stock-out');
    }

    private function execReturnOrAdjust(User $user, array $payload, array $targetVersions, string $type): array
    {
        $partId = (int) ($payload['spare_part_id'] ?? 0);
        /** @var SparePart|null $part */
        $part = SparePart::whereNull('deleted_at')->find($partId);
        if (!$part) {
            throw new HttpException(404, "Target spare part #{$partId} was not found.", null, [], 404);
        }

        $movementData = is_array($payload['movement'] ?? null) ? $payload['movement'] : [];
        $movementData['type'] = $type;
        $expectedVersion = $targetVersions["part:{$partId}"] ?? ($targetVersions[(string) $partId] ?? null);

        $res = $this->domainService->recordAdjustmentOrReturn($part, $movementData, $user, [
            'expected_version' => $expectedVersion,
            'use_transaction' => false,
            'suppress_broadcast' => true,
        ]);

        return $this->formatSingleMovementOutcome($res, $type === 'return' ? 'Stock return' : 'Stock adjustment');
    }

    private function execReverseMovement(User $user, array $payload, array $targetVersions): array
    {
        $movementId = (int) ($payload['movement_id'] ?? 0);
        /** @var SparePartMovement|null $movement */
        $movement = SparePartMovement::whereNull('deleted_at')->find($movementId);
        if (!$movement || $movement->deleted_at !== null) {
            throw new HttpException(404, "Target movement #{$movementId} was not found.", null, [], 404);
        }

        if (
            array_key_exists('spare_part_id', $payload)
            && $payload['spare_part_id'] !== null
            && (int) $movement->spare_part_id !== (int) $payload['spare_part_id']
        ) {
            throw ValidationException::withMessages([
                'spare_part_id' => ["Movement #{$movementId} does not belong to spare part #{$payload['spare_part_id']}."],
            ]);
        }

        $partId = (int) $movement->spare_part_id;
        $reversalInput = is_array($payload['reversal'] ?? null) ? $payload['reversal'] : [];

        $res = $this->domainService->recordCompensatingReversal($movement, $reversalInput, $user, [
            'expected_movement_version' => $targetVersions["movement:{$movementId}"] ?? null,
            'expected_part_version' => $targetVersions["part:{$partId}"] ?? null,
            'use_transaction' => false,
            'suppress_broadcast' => true,
        ]);

        return $this->formatSingleMovementOutcome($res, "Reversal of {$movement->reference}");
    }

    private function execBulkCreateParts(User $user, AiMutationProposal $proposal, array $payload): array
    {
        $this->assertChunkExecutionGuards($user, $proposal);

        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        $duplicatePolicy = strtolower(trim((string) ($proposal->duplicate_policy ?: 'reject')));

        $skippedRefs = [];
        if ($duplicatePolicy === 'skip' && is_array($payload['preview_skipped_duplicates'] ?? null)) {
            foreach ($payload['preview_skipped_duplicates'] as $skippedItem) {
                if (is_array($skippedItem)) {
                    $skippedRefs[] = (string) ($skippedItem['reference'] ?? $skippedItem['name'] ?? 'duplicate');
                } elseif (is_string($skippedItem) && trim($skippedItem) !== '') {
                    $skippedRefs[] = trim($skippedItem);
                }
            }
        }

        $itemsToCreate = [];
        $seenRefs = [];
        $seenBarcodes = [];
        $seenOems = [];
        $seenNameKeys = [];

        foreach ($items as $idx => $rawAttrs) {
            if (!is_array($rawAttrs)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk spare part item must be an object.'],
                ]);
            }

            $attrs = $this->validateBulkCreateItemAttributes($rawAttrs, $idx);

            $refKey = isset($attrs['reference']) && $attrs['reference'] !== null
                ? mb_strtolower(trim((string) $attrs['reference']), 'UTF-8')
                : null;
            $barcodeKey = isset($attrs['barcode']) && trim((string) $attrs['barcode']) !== ''
                ? mb_strtolower(trim((string) $attrs['barcode']), 'UTF-8')
                : null;
            $oemKey = isset($attrs['oem_reference']) && trim((string) $attrs['oem_reference']) !== ''
                ? mb_strtolower(trim((string) $attrs['oem_reference']), 'UTF-8')
                : null;
            $nameKey = mb_strtolower(trim((string) $attrs['name']), 'UTF-8')
                . '|' . ($attrs['spare_part_category_id'] ?? 'null')
                . '|' . ($attrs['warehouse_id'] ?? 'null');

            $intraReason = null;
            if ($refKey !== null && isset($seenRefs[$refKey])) {
                $intraReason = 'reference';
            } elseif ($barcodeKey !== null && isset($seenBarcodes[$barcodeKey])) {
                $intraReason = 'barcode';
            } elseif ($oemKey !== null && isset($seenOems[$oemKey])) {
                $intraReason = 'oem_reference';
            } elseif (isset($seenNameKeys[$nameKey])) {
                $intraReason = 'name_category_warehouse';
            }

            if ($intraReason !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedRefs[] = (string) ($attrs['reference'] ?? $attrs['name'] ?? 'duplicate');
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraReason}" => ["Duplicate item within bulk payload ({$intraReason}): {$attrs['name']}."],
                ]);
            }

            $dbDuplicates = $this->domainService->findCatalogDuplicates($attrs);
            if (!empty($dbDuplicates)) {
                $first = $dbDuplicates[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedRefs[] = (string) ($attrs['reference'] ?? $first['reference'] ?? $attrs['name'] ?? 'duplicate');
                    continue;
                }

                $errorField = match ($first['match_reason']) {
                    'reference', 'barcode', 'oem_reference' => $first['match_reason'],
                    default => 'name',
                };

                throw ValidationException::withMessages([
                    "items.{$idx}.{$errorField}" => [
                        "Duplicate spare part detected ({$first['match_reason']}): {$first['reference']} ({$first['name']}).",
                    ],
                ]);
            }

            if (!empty($attrs['reference'])) {
                $candidateRef = trim((string) $attrs['reference']);
                if (SparePart::withTrashed()->where('reference', $candidateRef)->exists()) {
                    if ($duplicatePolicy === 'skip') {
                        $skippedRefs[] = $candidateRef;
                        continue;
                    }

                    throw ValidationException::withMessages([
                        "items.{$idx}.reference" => ['The reference has already been taken.'],
                    ]);
                }
            }

            if ($refKey !== null) {
                $seenRefs[$refKey] = true;
            }
            if ($barcodeKey !== null) {
                $seenBarcodes[$barcodeKey] = true;
            }
            if ($oemKey !== null) {
                $seenOems[$oemKey] = true;
            }
            $seenNameKeys[$nameKey] = true;

            $itemsToCreate[] = $attrs;
        }

        $chunkSize = max(1, (int) config('ai_mutations.bulk_chunk_size', 25));
        $chunks = array_chunk($itemsToCreate, $chunkSize);

        $createdIds = [];
        $createdRefs = [];
        $openingMovementIds = [];
        $auditRecords = [];
        $beforeSnapshots = [];
        $afterSnapshots = [];

        foreach ($chunks as $chunk) {
            $this->assertChunkExecutionGuards($user, $proposal);

            foreach ($chunk as $attrs) {
                $res = $this->domainService->createPart($attrs, $user, [
                    'use_transaction' => false,
                    'suppress_broadcast' => true,
                    'enforce_duplicate_guard' => true,
                    'duplicate_policy' => $duplicatePolicy,
                ]);

                /** @var SparePart|null $part */
                $part = $res['spare_part'] ?? null;
                if (!empty($res['skipped'])) {
                    $skippedRefs[] = $part?->reference ?? ($attrs['reference'] ?? $attrs['name'] ?? 'duplicate');
                    continue;
                }

                if ($part) {
                    $createdIds[] = (int) $part->id;
                    $createdRefs[] = (string) $part->reference;
                    $afterSnapshots[] = ['id' => (int) $part->id, 'reference' => $part->reference, 'current_stock' => $part->current_stock];
                    $auditRecords[] = [
                        'model' => 'SparePart',
                        'action' => 'created',
                        'record_id' => (int) $part->id,
                        'old_data' => [],
                        'new_data' => $res['after'] ?? $part->toArray(),
                    ];
                }

                /** @var SparePartMovement|null $opening */
                $opening = $res['opening_movement'] ?? null;
                if ($opening) {
                    $openingMovementIds[] = (int) $opening->id;
                    $auditRecords[] = [
                        'model' => 'SparePartMovement',
                        'action' => 'created',
                        'record_id' => (int) $opening->id,
                        'old_data' => [],
                        'new_data' => $opening->toArray(),
                    ];
                }
            }
        }

        $createdCount = count($createdIds);
        $skippedCount = count($skippedRefs);
        $affectedCount = $createdCount;

        $summaryData = [
            'action_name' => 'bulk_create_spare_parts',
            'proposal_uuid' => $proposal->uuid,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'affected_count' => $affectedCount,
            'created_ids' => $createdIds,
            'references' => array_slice($createdRefs, 0, 20),
            'warehouse_touched' => false,
        ];

        return [
            'target_type' => 'SparePart',
            'target_id' => $createdIds[0] ?? null,
            'affected_count' => $affectedCount,
            'before_snapshot' => $beforeSnapshots,
            'after_snapshot' => $afterSnapshots,
            'single_broadcasts' => [],
            'bulk_summary' => [
                'model_name' => 'SparePart',
                'action' => 'created',
                'summary_data' => $summaryData,
                'audit_records' => $auditRecords,
            ],
            'message' => "Bulk created {$createdCount} spare part(s)" . ($skippedCount > 0 ? " ({$skippedCount} duplicate(s) skipped)" : '') . '.',
            'execution_result' => [
                'affected_count' => $affectedCount,
                'created_count' => $createdCount,
                'skipped_count' => $skippedCount,
                'spare_part_ids' => $createdIds,
                'opening_movement_ids' => $openingMovementIds,
                'references' => $createdRefs,
                'skipped_references' => $skippedRefs,
            ],
        ];
    }

    private function execBulkMovements(
        User $user,
        AiMutationProposal $proposal,
        array $payload,
        array $targetVersions
    ): array {
        $this->assertChunkExecutionGuards($user, $proposal);

        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk spare part movements require a non-empty items array.'],
            ]);
        }

        // Collect all distinct target spare_part_id values and sort ascending for deadlock-free locking.
        $uniquePartIds = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk movement item must be an object.'],
                ]);
            }

            $partId = (int) ($item['spare_part_id'] ?? 0);
            if ($partId <= 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.spare_part_id" => ['Target spare_part_id is required.'],
                ]);
            }
            $uniquePartIds[$partId] = $partId;
        }

        $uniquePartIds = array_values($uniquePartIds);
        sort($uniquePartIds, SORT_NUMERIC);

        /** @var \Illuminate\Support\Collection<int, SparePart> $lockedParts */
        $lockedParts = SparePart::query()
            ->whereNull('deleted_at')
            ->whereIn('id', $uniquePartIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $simulatedStock = [];
        foreach ($uniquePartIds as $partId) {
            /** @var SparePart|null $part */
            $part = $lockedParts->get($partId);
            if (!$part) {
                throw new HttpException(404, "Target spare part #{$partId} was not found.", null, [], 404);
            }

            $this->domainService->validateWarehouseScope($part->warehouse_id);

            $expectedVersion = $targetVersions["part:{$partId}"] ?? ($targetVersions[(string) $partId] ?? null);
            if ($expectedVersion !== null && $expectedVersion !== '') {
                $actualVersion = $this->domainService->computePartVersion($part);
                if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                    throw new SparePartConflictException(
                        (int) $part->id,
                        (string) $expectedVersion,
                        $actualVersion
                    );
                }
            }

            $simulatedStock[$partId] = round((float) $part->current_stock, 2);
        }

        // Full pre-write validation & cumulative stock simulation across the entire batch BEFORE any write.
        $seenMovementRefs = [];
        foreach ($items as $idx => $item) {
            $partId = (int) $item['spare_part_id'];
            /** @var SparePart $part */
            $part = $lockedParts->get($partId);
            $type = strtolower(trim((string) ($item['type'] ?? '')));

            if (!in_array($type, SparePartMovement::TYPES, true)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.type" => ["Unsupported bulk movement type '{$type}'."],
                ]);
            }

            $typePermission = SparePartsMutationCatalog::resolveMovementTypePermission($type);
            if (!$user->hasPermission($typePermission)) {
                throw new HttpException(
                    403,
                    "Missing required permission '{$typePermission}' for movement type '{$type}'.",
                    null,
                    ['X-Mutation-Code' => 'execution_denied'],
                    403
                );
            }

            if (!empty($item['supplier_id']) && !Supplier::query()->whereKey((int) $item['supplier_id'])->exists()) {
                throw ValidationException::withMessages([
                    "items.{$idx}.supplier_id" => ['The selected supplier_id does not exist.'],
                ]);
            }
            if (!empty($item['section_id']) && !Section::query()->whereKey((int) $item['section_id'])->exists()) {
                throw ValidationException::withMessages([
                    "items.{$idx}.section_id" => ['The selected section_id does not exist.'],
                ]);
            }
            if (!empty($item['workforce_id']) && !Workforce::query()->whereKey((int) $item['workforce_id'])->exists()) {
                throw ValidationException::withMessages([
                    "items.{$idx}.workforce_id" => ['The selected workforce_id does not exist.'],
                ]);
            }

            if (array_key_exists('unit_cost', $item) && $item['unit_cost'] !== null && $item['unit_cost'] !== '') {
                if (!is_numeric($item['unit_cost']) || (float) $item['unit_cost'] < 0) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.unit_cost" => ['Unit cost must be a non-negative number.'],
                    ]);
                }
            }

            $ref = isset($item['reference']) ? trim((string) $item['reference']) : '';
            if ($ref !== '') {
                $refLower = mb_strtolower($ref, 'UTF-8');
                if (isset($seenMovementRefs[$refLower])) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.reference" => ["Duplicate movement reference '{$ref}' inside bulk payload."],
                    ]);
                }
                if (SparePartMovement::withTrashed()->where('reference', $ref)->exists()) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.reference" => ["Movement reference '{$ref}' has already been taken."],
                    ]);
                }
                $seenMovementRefs[$refLower] = true;
            }

            $stockBefore = $simulatedStock[$partId];

            if ($type === 'stock_in' || $type === 'return') {
                if (!isset($item['quantity']) || !is_numeric($item['quantity']) || (float) $item['quantity'] <= 0) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => ["Quantity must be greater than zero for {$type}."],
                    ]);
                }
                $qty = round((float) $item['quantity'], 2);
                $simulatedStock[$partId] = round($stockBefore + $qty, 2);
            } elseif ($type === 'stock_out') {
                if (!isset($item['quantity']) || !is_numeric($item['quantity']) || (float) $item['quantity'] <= 0) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => ['Quantity must be greater than zero for stock-out.'],
                    ]);
                }
                $qty = round((float) $item['quantity'], 2);
                if ($stockBefore < $qty) {
                    throw new InsufficientSparePartStockException(
                        $stockBefore,
                        $qty,
                        (string) $part->reference,
                        (string) $part->name,
                        (string) ($part->unit ?: 'pcs')
                    );
                }
                $simulatedStock[$partId] = round($stockBefore - $qty, 2);
            } else {
                // adjustment
                if (array_key_exists('new_stock', $item) && $item['new_stock'] !== null && $item['new_stock'] !== '') {
                    if (!is_numeric($item['new_stock'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.new_stock" => ['The new_stock value must be numeric.'],
                        ]);
                    }
                    $stockAfter = round((float) $item['new_stock'], 2);
                    $delta = round($stockAfter - $stockBefore, 2);
                } elseif (isset($item['quantity']) && is_numeric($item['quantity']) && (float) $item['quantity'] > 0) {
                    $qty = round((float) $item['quantity'], 2);
                    $dir = (string) ($item['direction'] ?? 'increase');
                    if (!in_array($dir, ['increase', 'decrease'], true)) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.direction" => ['Adjustment direction must be increase or decrease.'],
                        ]);
                    }
                    $delta = $dir === 'decrease' ? -$qty : $qty;
                    $stockAfter = round($stockBefore + $delta, 2);
                } else {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => ['Either new_stock or quantity is required for an adjustment.'],
                    ]);
                }

                if ($stockAfter < 0) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => ['Resulting stock cannot be negative.'],
                    ]);
                }

                if (abs($delta) < 0.0001) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.new_stock" => ['Adjusted stock must differ from current stock.'],
                    ]);
                }

                $simulatedStock[$partId] = $stockAfter;
            }
        }

        $chunkSize = max(1, (int) config('ai_mutations.bulk_chunk_size', 25));
        $chunks = array_chunk($items, $chunkSize);

        // Track evolving part versions inside this single atomic transaction so sequential
        // movements on the same SKU succeed while pre-batch external writes still trigger 409.
        $currentPartVersions = $targetVersions;

        $movementIds = [];
        $movementRefs = [];
        $partIds = [];
        $lowStockAlerts = [];
        $auditRecords = [];
        $beforeSnapshots = [];
        $afterSnapshots = [];

        foreach ($chunks as $chunk) {
            $this->assertChunkExecutionGuards($user, $proposal);

            foreach ($chunk as $item) {
                $partId = (int) $item['spare_part_id'];
                /** @var SparePart|null $part */
                $part = $lockedParts->get($partId) ?? SparePart::whereNull('deleted_at')->find($partId);
                if (!$part) {
                    throw new HttpException(404, "Target spare part #{$partId} was not found.", null, [], 404);
                }

                $type = strtolower(trim((string) ($item['type'] ?? '')));
                $expectedVersion = $currentPartVersions["part:{$partId}"] ?? ($currentPartVersions[(string) $partId] ?? null);
                $opts = [
                    'expected_version' => $expectedVersion,
                    'use_transaction' => false,
                    'suppress_broadcast' => true,
                ];

                if ($type === 'stock_in') {
                    $res = $this->domainService->recordStockIn($part, $item, $user, $opts);
                } elseif ($type === 'stock_out') {
                    $res = $this->domainService->recordStockOut($part, $item, $user, $opts);
                } else {
                    $res = $this->domainService->recordAdjustmentOrReturn($part, $item, $user, $opts);
                }

                /** @var SparePart $updatedPart */
                $updatedPart = $res['spare_part'];
                /** @var SparePartMovement $movement */
                $movement = $res['movement'];

                $lockedParts->put($partId, $updatedPart);
                $currentPartVersions["part:{$partId}"] = $this->domainService->computePartVersion($updatedPart);
                $partIds[$partId] = $partId;
                $movementIds[] = (int) $movement->id;
                $movementRefs[] = (string) $movement->reference;

                if (!empty($res['low_stock_alert'])) {
                    $lowStockAlerts[$partId] = (string) $updatedPart->reference;
                }

                $beforeSnapshots[] = [
                    'spare_part_id' => $partId,
                    'reference' => $updatedPart->reference,
                    'stock_before' => $movement->stock_before,
                ];
                $afterSnapshots[] = [
                    'spare_part_id' => $partId,
                    'movement_id' => (int) $movement->id,
                    'movement_reference' => $movement->reference,
                    'stock_after' => $movement->stock_after,
                ];

                $auditRecords[] = [
                    'model' => 'SparePartMovement',
                    'action' => 'created',
                    'record_id' => (int) $movement->id,
                    'old_data' => [],
                    'new_data' => $movement->toArray(),
                ];
                $auditRecords[] = [
                    'model' => 'SparePart',
                    'action' => 'updated',
                    'record_id' => (int) $updatedPart->id,
                    'old_data' => $res['before'],
                    'new_data' => $res['after'],
                ];
            }
        }

        $count = count($movementIds);
        $uniqueExecutedPartIds = array_values($partIds);
        $alertRefs = array_values($lowStockAlerts);

        $summaryData = [
            'action_name' => 'bulk_spare_part_movements',
            'proposal_uuid' => $proposal->uuid,
            'movement_count' => $count,
            'affected_count' => $count,
            'spare_part_ids' => $uniqueExecutedPartIds,
            'movement_ids' => $movementIds,
            'references' => array_slice($movementRefs, 0, 20),
            'low_stock_alerts' => $alertRefs,
            'warehouse_touched' => false,
        ];

        return [
            'target_type' => 'SparePartMovement',
            'target_id' => $movementIds[0] ?? null,
            'affected_count' => $count,
            'before_snapshot' => $beforeSnapshots,
            'after_snapshot' => $afterSnapshots,
            'single_broadcasts' => [],
            'bulk_summary' => [
                'model_name' => 'SparePartMovement',
                'action' => 'created',
                'summary_data' => $summaryData,
                'audit_records' => $auditRecords,
            ],
            'message' => "Executed {$count} spare part movement(s) across " . count($uniqueExecutedPartIds) . ' SKU(s).',
            'execution_result' => [
                'affected_count' => $count,
                'movement_count' => $count,
                'spare_part_ids' => $uniqueExecutedPartIds,
                'movement_ids' => $movementIds,
                'references' => $movementRefs,
                'low_stock_alerts' => $alertRefs,
            ],
        ];
    }

    /**
     * Re-verify kill switch, execution_allowed, cancellation, expiry, integrity, and fresh user permissions before every chunk.
     */
    private function assertChunkExecutionGuards(User $user, AiMutationProposal $proposal): void
    {
        if (!$this->guard->isKillSwitchEnabled()) {
            throw new HttpException(
                423,
                'AI mutations kill switch was disabled during bulk execution.',
                null,
                ['X-Mutation-Code' => 'kill_switch_blocked'],
                423
            );
        }

        if (!$this->guard->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

            throw new HttpException(
                423,
                $reason,
                null,
                ['X-Mutation-Code' => 'execution_disabled'],
                423
            );
        }

        if (Cache::get("ai_mutation_cancelled:{$proposal->uuid}")) {
            throw new HttpException(
                409,
                'Bulk proposal was cancelled.',
                null,
                ['X-Mutation-Code' => 'proposal_cancelled'],
                409
            );
        }

        $dbStatus = (string) DB::table('ai_mutation_proposals')
            ->where('id', $proposal->id)
            ->value('status');

        if ($dbStatus === AiMutationProposal::STATUS_CANCELLED) {
            throw new HttpException(
                409,
                'Bulk proposal was cancelled.',
                null,
                ['X-Mutation-Code' => 'proposal_cancelled'],
                409
            );
        }

        if ($proposal->isExpired()) {
            throw new HttpException(
                409,
                'Proposal confirmation window has expired during bulk execution.',
                null,
                ['X-Mutation-Code' => 'execution_expired'],
                409
            );
        }

        if (!$proposal->verifyIntegrity()) {
            throw new HttpException(
                409,
                'Proposal integrity verification failed during bulk execution.',
                null,
                ['X-Mutation-Code' => 'hash_mismatch'],
                409
            );
        }

        $permCheck = $this->guard->canExecute($user, $proposal);
        if (empty($permCheck['allowed'])) {
            $status = (int) ($permCheck['status'] ?? 403);
            $code = (string) ($permCheck['code'] ?? 'execution_denied');
            throw new HttpException(
                $status,
                (string) ($permCheck['reason'] ?? 'Bulk execution permission check failed.'),
                null,
                ['X-Mutation-Code' => $code],
                $status
            );
        }
    }

    /**
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private function formatSingleMovementOutcome(array $res, string $label): array
    {
        /** @var SparePart $part */
        $part = $res['spare_part'];
        /** @var SparePartMovement $movement */
        $movement = $res['movement'];
        $lowStockAlert = (bool) ($res['low_stock_alert'] ?? false);

        return [
            'target_type' => 'SparePartMovement',
            'target_id' => (int) $movement->id,
            'affected_count' => 1,
            'before_snapshot' => $res['before'],
            'after_snapshot' => $res['after'],
            'single_broadcasts' => [
                [
                    'model' => 'SparePartMovement',
                    'action' => 'created',
                    'record_id' => (int) $movement->id,
                    'before' => [],
                    'after' => $movement->toArray(),
                ],
                [
                    'model' => 'SparePart',
                    'action' => 'updated',
                    'record_id' => (int) $part->id,
                    'before' => $res['before'],
                    'after' => $res['after'],
                ],
            ],
            'message' => "{$label} {$movement->reference} recorded for {$part->reference} (stock: {$movement->stock_before} -> {$movement->stock_after}).",
            'execution_result' => [
                'affected_count' => 1,
                'movement_count' => 1,
                'spare_part_id' => (int) $part->id,
                'spare_part_reference' => (string) $part->reference,
                'movement_id' => (int) $movement->id,
                'movement_reference' => (string) $movement->reference,
                'movement_type' => (string) $movement->type,
                'stock_before' => (float) $movement->stock_before,
                'quantity_delta' => (float) $movement->quantity_delta,
                'stock_after' => (float) $movement->stock_after,
                'total_cost' => (float) $movement->total_cost,
                'low_stock_alert' => $lowStockAlert,
                'references' => [(string) $movement->reference, (string) $part->reference],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    private function buildIdempotentReplayResponse(
        User $user,
        AiMutationProposal $proposal,
        ?Request $request,
        array $auditContext
    ): array {
        $existingResult = is_array($proposal->preview_summary['execution_result'] ?? null)
            ? $proposal->preview_summary['execution_result']
            : [];

        $audit = $this->auditService->record('execution_idempotent_replay', $user, array_merge($auditContext, [
            'proposal_id' => $proposal->id,
            'proposal_uuid' => $proposal->uuid,
            'proposal_hash' => $proposal->proposal_hash,
            'agent_run_id' => $proposal->agent_run_id,
            'idempotency_key' => $proposal->idempotency_key,
            'permission_granted' => true,
            'module_key' => $proposal->module_key,
            'action_name' => $proposal->action_name,
            'domain_service' => $proposal->domain_service,
            'target_count' => (int) $proposal->target_count,
            'result_status' => 'replayed',
            'result_summary' => array_merge($existingResult, ['idempotent_replay' => true]),
            'request' => $request,
        ]));

        return [
            'ok' => true,
            'status' => 200,
            'executable' => true,
            'executed' => true,
            'queued' => false,
            'idempotent_replay' => true,
            'audit_ref' => $audit->audit_ref,
            'execution_result' => $existingResult,
            'proposal' => $proposal->toClientPayload(true),
            'message' => 'Proposal was already executed; returning cached authoritative result without re-running.',
        ];
    }

    /**
     * Persist terminal conflict/failed status on the proposal outside the rolled-back transaction and record audit.
     *
     * @param array<int, string> $permissionsChecked
     * @param array<string, mixed> $auditContext
     * @param array<string, mixed> $extraResult
     */
    private function recordTerminalFailureState(
        User $user,
        AiMutationProposal $proposal,
        string $targetStatus,
        string $eventType,
        string $code,
        string $message,
        array $permissionsChecked,
        ?Request $request,
        array $auditContext,
        array $extraResult = []
    ): \App\Models\AiMutationAuditLog {
        try {
            DB::transaction(function () use ($proposal, $targetStatus, $code, $message, $extraResult): void {
                /** @var AiMutationProposal|null $locked */
                $locked = AiMutationProposal::query()->whereKey($proposal->id)->lockForUpdate()->first();
                if (!$locked) {
                    return;
                }
                if (in_array($locked->status, [AiMutationProposal::STATUS_CONFIRMED, AiMutationProposal::STATUS_QUEUED, AiMutationProposal::STATUS_EXECUTING], true)) {
                    $preview = is_array($locked->preview_summary) ? $locked->preview_summary : [];
                    $preview['execution_result'] = $this->logger->sanitizeArguments(array_merge($extraResult, [
                        'ok' => false,
                        'executed' => false,
                        'rolled_back' => true,
                        'code' => $code,
                        'message' => $message,
                        'failed_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
                    ]));
                    $locked->preview_summary = $preview;
                    if ($targetStatus === AiMutationProposal::STATUS_EXPIRED) {
                        $locked->challenge_phrase = null;
                    }
                    if ($locked->status !== $targetStatus) {
                        $locked->status = $targetStatus;
                    }
                    $locked->save();
                }
            });
        } catch (Throwable) {
            // Do not mask original error if status transition was blocked (e.g. already terminal)
        }

        $resultStatus = match (true) {
            $targetStatus === AiMutationProposal::STATUS_EXPIRED => 'expired',
            $targetStatus === AiMutationProposal::STATUS_CONFLICT => 'conflict',
            $targetStatus === AiMutationProposal::STATUS_CANCELLED => 'cancelled',
            in_array($eventType, ['kill_switch_blocked', 'execution_disabled_blocked', 'scope_violation_blocked'], true) => 'blocked',
            default => 'failed',
        };

        return $this->auditService->record($eventType, $user, array_merge($auditContext, [
            'proposal_id' => $proposal->id,
            'proposal_uuid' => $proposal->uuid,
            'proposal_hash' => $proposal->proposal_hash,
            'agent_run_id' => $proposal->agent_run_id,
            'idempotency_key' => $proposal->idempotency_key,
            'permissions_checked' => $permissionsChecked,
            'permission_granted' => false,
            'module_key' => $proposal->module_key,
            'action_name' => $proposal->action_name,
            'domain_service' => $proposal->domain_service,
            'target_count' => $proposal->target_count,
            'result_status' => $resultStatus,
            'result_summary' => array_merge($extraResult, [
                'ok' => false,
                'code' => $code,
                'rolled_back' => true,
            ]),
            'error_message' => $message,
            'request' => $request,
        ]));
    }

    /**
     * Validate a single bulk_create_spare_parts item's attributes, enum values, bounds, FKs, and warehouse scope.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function validateBulkCreateItemAttributes(array $raw, int $idx): array
    {
        if (array_key_exists('reference', $raw) && trim((string) $raw['reference']) === '') {
            $raw['reference'] = null;
        }

        $validator = Validator::make($raw, [
            'reference' => 'nullable|string|max:60',
            'oem_reference' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'name' => 'required|string|max:255',
            'spare_part_category_id' => 'nullable|integer|min:1',
            'supplier_id' => 'nullable|integer|min:1',
            'warehouse_id' => 'nullable|integer|min:1',
            'bin_location' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:120',
            'machine_compatibility' => 'nullable|string|max:255',
            'unit' => ['nullable', 'string', Rule::in(SparePart::UNITS)],
            'current_stock' => 'nullable|numeric|min:0',
            'min_stock' => 'nullable|numeric|min:0',
            'max_stock' => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'condition' => ['nullable', 'string', Rule::in(SparePart::CONDITIONS)],
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            $prefixed = [];
            foreach ($validator->errors()->messages() as $field => $msgs) {
                $prefixed["items.{$idx}.{$field}"] = $msgs;
            }
            throw ValidationException::withMessages($prefixed);
        }

        $validated = $validator->validated();
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;

        try {
            $this->domainService->validateWarehouseScope($warehouseId);
        } catch (ValidationException $e) {
            $prefixed = [];
            foreach ($e->errors() as $field => $msgs) {
                $prefixed["items.{$idx}.{$field}"] = $msgs;
            }
            throw ValidationException::withMessages($prefixed);
        }

        if (!empty($validated['spare_part_category_id']) && !SparePartCategory::query()->whereKey((int) $validated['spare_part_category_id'])->exists()) {
            throw ValidationException::withMessages([
                "items.{$idx}.spare_part_category_id" => ['The selected spare_part_category_id does not exist.'],
            ]);
        }
        if (!empty($validated['supplier_id']) && !Supplier::query()->whereKey((int) $validated['supplier_id'])->exists()) {
            throw ValidationException::withMessages([
                "items.{$idx}.supplier_id" => ['The selected supplier_id does not exist.'],
            ]);
        }
        if ($warehouseId !== null && !Warehouse::query()->whereKey($warehouseId)->exists()) {
            throw ValidationException::withMessages([
                "items.{$idx}.warehouse_id" => ['The selected warehouse_id does not exist.'],
            ]);
        }

        $normalized = $raw;
        $normalized['name'] = trim((string) $validated['name']);
        $normalized['reference'] = isset($validated['reference']) && trim((string) $validated['reference']) !== ''
            ? trim((string) $validated['reference'])
            : null;
        $normalized['spare_part_category_id'] = isset($validated['spare_part_category_id']) ? (int) $validated['spare_part_category_id'] : null;
        $normalized['supplier_id'] = isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null;
        $normalized['warehouse_id'] = $warehouseId;
        $normalized['unit'] = $validated['unit'] ?? 'pcs';
        $normalized['condition'] = $validated['condition'] ?? 'new';
        $normalized['current_stock'] = round((float) ($validated['current_stock'] ?? 0), 2);
        $normalized['min_stock'] = round((float) ($validated['min_stock'] ?? 0), 2);
        $normalized['max_stock'] = array_key_exists('max_stock', $validated) && $validated['max_stock'] !== null
            ? round((float) $validated['max_stock'], 2)
            : null;
        $normalized['unit_price'] = round((float) ($validated['unit_price'] ?? 0), 2);

        return $normalized;
    }

    private function hasConfirmationProof(AiMutationProposal $proposal): bool
    {
        if ($proposal->confirmed_at === null || $proposal->acknowledged_at === null) {
            return false;
        }

        if ($proposal->requires_challenge) {
            return $proposal->challenge_phrase === null && !empty($proposal->challenge_phrase_hash);
        }

        return true;
    }

    private function transitionConfirmedToExpired(AiMutationProposal $proposal): AiMutationProposal
    {
        $updated = DB::transaction(static function () use ($proposal): AiMutationProposal {
            /** @var AiMutationProposal|null $locked */
            $locked = AiMutationProposal::query()->whereKey($proposal->id)->lockForUpdate()->first();
            if (!$locked) {
                return $proposal;
            }
            if ($locked->status === AiMutationProposal::STATUS_CONFIRMED) {
                $locked->status = AiMutationProposal::STATUS_EXPIRED;
                $locked->challenge_phrase = null;
                $locked->save();
            }

            return $locked->fresh() ?? $locked;
        });

        return $updated;
    }

    /**
     * Capture safe IP/UA metadata upfront so queued worker execution keeps request provenance.
     *
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function buildAuditContextSnapshot(?Request $request, array $existing = []): array
    {
        $ctx = $existing;
        if ($request !== null) {
            if (!isset($ctx['client_ip']) && $request->ip()) {
                $ctx['client_ip'] = (string) $request->ip();
            }
            if (!isset($ctx['user_agent_hash']) && $request->userAgent()) {
                $ctx['user_agent_hash'] = hash('sha256', (string) $request->userAgent());
            }
        }

        return $ctx;
    }
}
