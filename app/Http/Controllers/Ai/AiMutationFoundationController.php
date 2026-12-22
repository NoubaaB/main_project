<?php

namespace App\Http\Controllers\Ai;

use App\Events\ModelChanged;
use App\Http\Controllers\Controller;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\ChargesProposalBuilder;
use App\Services\Ai\Mutations\DataEntryMutationCatalog;
use App\Services\Ai\Mutations\ProductionProposalBuilder;
use App\Services\Ai\Mutations\ShippingsProposalBuilder;
use App\Services\Ai\Mutations\SparePartsProposalBuilder;
use App\Services\Ai\Mutations\TrashDomainService;
use App\Services\Ai\Mutations\TrashMutationCatalog;
use App\Services\Ai\Mutations\TrashProposalBuilder;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Stage 4A-4F AI Mutation Safety Foundation, Spare Parts Pilot, Charges Pilot, Production Pilot & Shippings Pilot API controller.
 *
 * Audit logs expose strictly read-only GET access with zero PUT/PATCH/DELETE endpoints.
 */
class AiMutationFoundationController extends Controller
{
    private SparePartsProposalBuilder $sparePartsProposalBuilder;
    private ChargesProposalBuilder $chargesProposalBuilder;
    private ProductionProposalBuilder $productionProposalBuilder;
    private ShippingsProposalBuilder $shippingsProposalBuilder;
    private TrashProposalBuilder $trashProposalBuilder;
    private TrashDomainService $trashDomainService;
    private AiMutationAuditService $auditService;
    private AiDataEntryExecutionService $dataEntryExecutionService;

    public function __construct(
        private AiMutationPermissionGuard $guard,
        private AiMutationProposalService $proposalService,
        ?SparePartsProposalBuilder $sparePartsProposalBuilder = null,
        ?AiMutationAuditService $auditService = null,
        ?ChargesProposalBuilder $chargesProposalBuilder = null,
        ?ProductionProposalBuilder $productionProposalBuilder = null,
        ?ShippingsProposalBuilder $shippingsProposalBuilder = null,
        ?AiDataEntryExecutionService $dataEntryExecutionService = null,
        ?TrashProposalBuilder $trashProposalBuilder = null,
        ?TrashDomainService $trashDomainService = null
    ) {
        $this->sparePartsProposalBuilder = $sparePartsProposalBuilder ?? app(SparePartsProposalBuilder::class);
        $this->auditService = $auditService ?? app(AiMutationAuditService::class);
        $this->chargesProposalBuilder = $chargesProposalBuilder ?? app(ChargesProposalBuilder::class);
        $this->productionProposalBuilder = $productionProposalBuilder ?? app(ProductionProposalBuilder::class);
        $this->shippingsProposalBuilder = $shippingsProposalBuilder ?? app(ShippingsProposalBuilder::class);
        $this->dataEntryExecutionService = $dataEntryExecutionService ?? app(AiDataEntryExecutionService::class);
        $this->trashProposalBuilder = $trashProposalBuilder ?? app(TrashProposalBuilder::class);
        $this->trashDomainService = $trashDomainService ?? app(TrashDomainService::class);
    }

    /**
     * Report Stage 4F kill-switch state, stage identifier, allowed modules, and strict opt-in permissions.
     */
    public function status(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'ok' => true,
            'enabled' => $this->guard->isKillSwitchEnabled(),
            'stage' => (string) config('ai_mutations.stage', '4f_shipping_pilot'),
            'execution_allowed' => $this->guard->isExecutionAllowedInCurrentStage(),
            'allowed_modules' => array_values((array) config('ai_mutations.allowed_modules', ['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash'])),
            'high_impact_row_threshold' => (int) config('ai_mutations.high_impact_row_threshold', 10),
            'sync_bulk_threshold' => (int) config('ai_mutations.sync_bulk_threshold', 10),
            'high_value_mad_threshold' => (float) config('ai_mutations.high_value_mad_threshold', 10000),
            'permissions' => $this->guard->getPermissionSummary($user),
        ]);
    }

    /**
     * Stage a server-validated Spare Parts mutation proposal in `awaiting_confirmation` state.
     */
    public function proposeSpareParts(Request $request): JsonResponse
    {
        return $this->stageProposalWithBuilder(
            $request,
            fn (User $user): AiMutationProposal => $this->sparePartsProposalBuilder->propose($user, $request->all(), $request)
        );
    }

    /**
     * Stage a server-validated Charges mutation proposal in `awaiting_confirmation` state.
     */
    public function proposeCharges(Request $request): JsonResponse
    {
        return $this->stageProposalWithBuilder(
            $request,
            fn (User $user): AiMutationProposal => $this->chargesProposalBuilder->propose($user, $request->all(), $request)
        );
    }

    /**
     * Stage a server-validated Production mutation proposal in `awaiting_confirmation` state.
     */
    public function proposeProduction(Request $request): JsonResponse
    {
        return $this->stageProposalWithBuilder(
            $request,
            fn (User $user): AiMutationProposal => $this->productionProposalBuilder->propose($user, $request->all(), $request)
        );
    }

    /**
     * Stage a server-validated Shippings mutation proposal in `awaiting_confirmation` state.
     */
    public function proposeShippings(Request $request): JsonResponse
    {
        return $this->stageProposalWithBuilder(
            $request,
            fn (User $user): AiMutationProposal => $this->shippingsProposalBuilder->propose($user, $request->all(), $request)
        );
    }

    /**
     * Stage a server-validated Soft Delete or Trash Restore proposal in `awaiting_confirmation` state.
     */
    public function proposeTrash(Request $request): JsonResponse
    {
        return $this->stageProposalWithBuilder(
            $request,
            fn (User $user): AiMutationProposal => $this->trashProposalBuilder->propose($user, $request->all(), $request)
        );
    }

    /**
     * Shared error-mapping & WebSocket broadcast wrapper for module proposal builders.
     *
     * @param callable(User): AiMutationProposal $proposeFn
     */
    private function stageProposalWithBuilder(Request $request, callable $proposeFn): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $proposal = $proposeFn($user);
            $payload = $proposal->toClientPayload(true);
            $this->broadcastProposalChange($user, 'created', (int) $proposal->id, $payload);

            return response()->json([
                'ok' => true,
                'status' => 201,
                'proposal' => $payload,
            ], 201);
        } catch (HttpException $e) {
            $statusCode = $e->getStatusCode();
            $code = match ($statusCode) {
                423 => 'kill_switch_blocked',
                403 => 'proposal_denied',
                409 => 'proposal_conflict',
                default => 'proposal_blocked',
            };

            return response()->json([
                'ok' => false,
                'status' => $statusCode,
                'code' => $code,
                'message' => $e->getMessage(),
            ], $statusCode);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'status' => 422,
                'code' => 'validation_failed',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'status' => 422,
                'code' => 'invalid_proposal_input',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Paginated owner-scoped mutation proposals.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $perPage = max(1, min(50, (int) $request->input('per_page', 15)));

        $query = AiMutationProposal::forUser($user)->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->input('status')));
        }
        if ($request->filled('module_key')) {
            $query->where('module_key', trim((string) $request->input('module_key')));
        }

        $paginator = $query->paginate($perPage);

        $proposals = [];
        foreach ($paginator->items() as $item) {
            /** @var AiMutationProposal $item */
            if (
                $item->isExpired()
                && in_array($item->status, [
                    AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
                    AiMutationProposal::STATUS_CONFIRMED,
                ], true)
                && ($item->status !== AiMutationProposal::STATUS_CONFIRMED || (bool) $item->executable)
            ) {
                $this->proposalService->expireProposal($item, $user, $request);
                $item = $item->fresh() ?? $item;
            }
            $proposals[] = $this->enrichProposalPayload($item, $item->toClientPayload(true));
        }

        return response()->json([
            'ok' => true,
            'proposals' => $proposals,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Show a single owner-scoped proposal (404 if missing or owned by another user).
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = $this->findOwnedProposalOrAuditDenied($user, $uuid, 'view', $request);
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        if (
            $proposal->isExpired()
            && in_array($proposal->status, [
                AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
                AiMutationProposal::STATUS_CONFIRMED,
            ], true)
            && ($proposal->status !== AiMutationProposal::STATUS_CONFIRMED || (bool) $proposal->executable)
        ) {
            $this->proposalService->expireProposal($proposal, $user, $request);
            $proposal = $proposal->fresh() ?? $proposal;
        }

        $proposalPayload = $this->enrichProposalPayload($proposal, $proposal->toClientPayload(true));
        $response = [
            'ok' => true,
            'proposal' => $proposalPayload,
        ];
        if (isset($proposalPayload['data_entry_batch'])) {
            $response['data_entry_batch'] = $proposalPayload['data_entry_batch'];
        }

        return response()->json($response);
    }

    /**
     * Confirm an owner-scoped staged proposal (non-executable in Stage 4A).
     */
    public function confirm(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = $this->findOwnedProposalOrAuditDenied($user, $uuid, 'confirm', $request);
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        $validated = $request->validate([
            'proposal_hash' => 'sometimes|nullable|string|max:128',
            'acknowledged' => 'sometimes|boolean',
            'challenge_phrase' => 'nullable|string|max:64',
            'acknowledgment_text' => 'nullable|string|max:255',
        ]);

        $result = $this->proposalService->confirmProposal($user, $proposal, $validated, $request);
        $statusCode = (int) ($result['status'] ?? ($result['ok'] ? 200 : 400));

        if (!empty($result['ok'])) {
            $proposalPayload = is_array($result['proposal'] ?? null) ? $result['proposal'] : [];
            $proposalPayload = $this->enrichProposalPayload($proposal, $proposalPayload);
            $result['proposal'] = $proposalPayload;
            if (isset($proposalPayload['data_entry_batch'])) {
                $result['data_entry_batch'] = $proposalPayload['data_entry_batch'];
            }
            $this->broadcastProposalChange($user, 'confirmed', (int) $proposal->id, $proposalPayload);
            $isExecutable = !empty($result['executable']);

            $result['snackbar'] = [
                'show' => true,
                'title' => $isExecutable ? 'Proposal Confirmed (Ready to Execute)' : 'Proposal Confirmed (Non-Executable)',
                'subtitle' => "{$proposal->module_key}.{$proposal->action_name}",
                'proposal_uuid' => $proposal->uuid,
                'audit_ref' => $result['audit_ref'] ?? null,
                'executable' => $isExecutable,
                'actor_name' => $user->name,
                'color' => $this->resolveModuleColor((string) $proposal->module_key, $isExecutable),
                'icon' => 'mdi-shield-check',
                'timestamp' => now()->toIso8601String(),
            ];
        }

        return response()->json($result, $statusCode);
    }

    /**
     * Cancel an owner-scoped proposal.
     */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = $this->findOwnedProposalOrAuditDenied($user, $uuid, 'cancel', $request);
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);

        $result = $this->proposalService->cancelProposal(
            $user,
            $proposal,
            $validated['reason'] ?? null,
            $request
        );
        $statusCode = (int) ($result['status'] ?? ($result['ok'] ? 200 : 400));

        if (!empty($result['ok'])) {
            $proposalPayload = is_array($result['proposal'] ?? null) ? $result['proposal'] : [];
            $proposalPayload = $this->enrichProposalPayload($proposal, $proposalPayload);
            $result['proposal'] = $proposalPayload;
            if (isset($proposalPayload['data_entry_batch'])) {
                $result['data_entry_batch'] = $proposalPayload['data_entry_batch'];
            }
            $this->broadcastProposalChange($user, 'cancelled', (int) $proposal->id, $proposalPayload);

            $result['snackbar'] = [
                'show' => true,
                'title' => 'Proposal Cancelled',
                'subtitle' => "{$proposal->module_key}.{$proposal->action_name}",
                'proposal_uuid' => $proposal->uuid,
                'audit_ref' => $result['audit_ref'] ?? null,
                'actor_name' => $user->name,
                'color' => $this->resolveModuleColor((string) $proposal->module_key, (bool) $proposal->executable),
                'icon' => 'mdi-close-circle-outline',
                'timestamp' => now()->toIso8601String(),
            ];
        }

        return response()->json($result, $statusCode);
    }

    /**
     * Execute a confirmed Stage 4B allowlisted proposal (or return 403 Stage 4A block for non-executable proposals).
     */
    public function execute(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = $this->findOwnedProposalOrAuditDenied($user, $uuid, 'execute', $request);
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        $validated = $request->validate([
            'proposal_hash' => 'sometimes|nullable|string|max:128',
            'async' => 'sometimes|boolean',
        ]);

        $options = [
            'has_proposal_hash' => $request->has('proposal_hash'),
            'proposal_hash' => $validated['proposal_hash'] ?? null,
            'async' => (bool) ($validated['async'] ?? false),
        ];

        $result = $this->proposalService->attemptExecute($user, $proposal, $request, $options);

        if (is_array($result['proposal'] ?? null)) {
            $enriched = $this->enrichProposalPayload($proposal, $result['proposal']);
            $result['proposal'] = $enriched;
            if (!isset($result['data_entry_batch']) && isset($enriched['data_entry_batch'])) {
                $result['data_entry_batch'] = $enriched['data_entry_batch'];
            }
        }

        if (
            empty($result['idempotent_replay'])
            && empty($result['already_in_flight'])
            && is_array($result['proposal'] ?? null)
            && in_array($result['proposal']['status'] ?? null, [
                AiMutationProposal::STATUS_EXECUTED,
                AiMutationProposal::STATUS_QUEUED,
                AiMutationProposal::STATUS_CONFLICT,
                AiMutationProposal::STATUS_FAILED,
            ], true)
        ) {
            $this->broadcastProposalChange(
                $user,
                (string) $result['proposal']['status'],
                (int) $proposal->id,
                $result['proposal']
            );
        }

        return response()->json($result, (int) ($result['status'] ?? 403));
    }

    /**
     * Roll back an executed governed trash proposal (`soft_delete` <-> `restore`) with real-time sync.
     */
    public function rollback(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = $this->findOwnedProposalOrAuditDenied($user, $uuid, 'rollback', $request);
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        $result = $this->trashDomainService->rollbackProposal($user, $proposal, $request);

        if (!empty($result['ok']) && empty($result['idempotent_replay']) && is_array($result['proposal'] ?? null)) {
            $this->broadcastProposalChange($user, 'rolled_back', (int) $proposal->id, $result['proposal']);
        }

        return response()->json($result, (int) ($result['status'] ?? ($result['ok'] ? 200 : 422)));
    }

    private function resolveModuleColor(string $moduleKey, bool $isExecutable): string
    {
        if ($moduleKey === TrashMutationCatalog::MODULE_KEY) {
            return '#F59E0B';
        }
        if ($moduleKey === 'spare_parts' && $isExecutable) {
            return '#2563EB';
        }

        if ($moduleKey === 'production') {
            return '#00897B';
        }

        if ($moduleKey === 'shippings') {
            return '#4643a0';
        }

        if ($moduleKey === DataEntryMutationCatalog::MODULE_KEY) {
            return '#42A5F5';
        }

        return '#42A5F5';
    }

    /**
     * Attach live `data_entry_batch` metadata onto `data_entry` proposal payloads.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function enrichProposalPayload(AiMutationProposal $proposal, array $payload): array
    {
        if ((string) $proposal->module_key !== DataEntryMutationCatalog::MODULE_KEY) {
            return $payload;
        }

        if (!isset($payload['data_entry_batch'])) {
            $batch = $proposal->dataEntryBatch;
            if ($batch) {
                $payload['data_entry_batch'] = $this->dataEntryExecutionService->buildBatchStatusPayload($batch);
            }
        }

        return $payload;
    }

    /**
     * Read-only query over append-only AI mutation audit logs.
     */
    public function auditLogs(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $canViewAll = $this->guard->canViewAllAuditLogs($user);
        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));

        $query = AiMutationAuditLog::query()->orderByDesc('id');

        if ($canViewAll) {
            if ($request->filled('actor_user_id')) {
                $query->where('actor_user_id', (int) $request->input('actor_user_id'));
            }
        } else {
            $query->where('actor_user_id', (int) $user->id);
        }

        if ($request->filled('event_type')) {
            $query->where('event_type', trim((string) $request->input('event_type')));
        }
        if ($request->filled('proposal_uuid')) {
            $query->where('proposal_uuid', trim((string) $request->input('proposal_uuid')));
        }
        if ($request->filled('module_key')) {
            $query->where('module_key', trim((string) $request->input('module_key')));
        }
        if ($request->filled('result_status')) {
            $query->where('result_status', trim((string) $request->input('result_status')));
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'ok' => true,
            'can_view_all' => $canViewAll,
            'logs' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    private function findOwnedProposalOrAuditDenied(
        User $user,
        string $uuid,
        string $operation,
        Request $request
    ): ?AiMutationProposal {
        $cleanUuid = trim($uuid);
        $proposal = AiMutationProposal::forUser($user)->where('uuid', $cleanUuid)->first();
        if ($proposal) {
            return $proposal;
        }

        $otherProposal = AiMutationProposal::query()->where('uuid', $cleanUuid)->first();
        if ($otherProposal) {
            $this->auditService->record('ownership_access_denied', $user, [
                'proposal_id' => $otherProposal->id,
                'proposal_uuid' => $otherProposal->uuid,
                'proposal_hash' => $otherProposal->proposal_hash,
                'agent_run_id' => $otherProposal->agent_run_id,
                'idempotency_key' => $otherProposal->idempotency_key,
                'module_key' => $otherProposal->module_key,
                'action_name' => $otherProposal->action_name,
                'domain_service' => $otherProposal->domain_service,
                'target_count' => $otherProposal->target_count,
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => "Cross-user {$operation} attempt denied (masked as 404).",
                'request' => $request,
            ]);
        }

        return null;
    }

    /**
     * Broadcast proposal lifecycle updates to the user's other active sessions via WebSocket.
     *
     * @param array<string, mixed> $payload
     */
    private function broadcastProposalChange(User $user, string $action, int $proposalId, array $payload): void
    {
        try {
            $wirePayload = BroadcastPayloadHelper::compact('AiMutationProposal', $payload);
            broadcast(new ModelChanged(
                'AiMutationProposal',
                $action,
                $proposalId,
                $user->name,
                $wirePayload,
                $user->id,
                'ai.mutations.propose',
                ['App.Models.User.' . $user->id]
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[AiMutationFoundationController] Broadcast failed: ' . $e->getMessage());
        }
    }
}
