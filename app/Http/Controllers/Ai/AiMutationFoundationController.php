<?php

namespace App\Http\Controllers\Ai;

use App\Events\ModelChanged;
use App\Http\Controllers\Controller;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stage 4A AI Mutation Safety Foundation API controller.
 *
 * Strictly non-executable: no business records can ever be modified here,
 * and audit logs expose read-only GET access with zero PUT/PATCH/DELETE endpoints.
 */
class AiMutationFoundationController extends Controller
{
    public function __construct(
        private AiMutationPermissionGuard $guard,
        private AiMutationProposalService $proposalService
    ) {
    }

    /**
     * Report Stage 4A kill-switch state, stage identifier, and strict opt-in mutation permissions.
     */
    public function status(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'ok' => true,
            'enabled' => $this->guard->isKillSwitchEnabled(),
            'stage' => (string) config('ai_mutations.stage', '4a_foundation_non_executable'),
            'execution_allowed' => false,
            'high_impact_row_threshold' => (int) config('ai_mutations.high_impact_row_threshold', 10),
            'permissions' => $this->guard->getPermissionSummary($user),
        ]);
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
                $item->status === AiMutationProposal::STATUS_AWAITING_CONFIRMATION
                && $item->isExpired()
            ) {
                $this->proposalService->expireProposal($item, $user, $request);
                $item = $item->fresh() ?? $item;
            }
            $proposals[] = $item->toClientPayload(true);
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

        $proposal = AiMutationProposal::forUser($user)->where('uuid', trim($uuid))->first();
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        if (
            $proposal->status === AiMutationProposal::STATUS_AWAITING_CONFIRMATION
            && $proposal->isExpired()
        ) {
            $this->proposalService->expireProposal($proposal, $user, $request);
            $proposal = $proposal->fresh() ?? $proposal;
        }

        return response()->json([
            'ok' => true,
            'proposal' => $proposal->toClientPayload(true),
        ]);
    }

    /**
     * Confirm an owner-scoped staged proposal (non-executable in Stage 4A).
     */
    public function confirm(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = AiMutationProposal::forUser($user)->where('uuid', trim($uuid))->first();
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
            $this->broadcastProposalChange($user, 'confirmed', (int) $proposal->id, $proposalPayload);

            $result['snackbar'] = [
                'show' => true,
                'title' => 'Proposal Confirmed (Non-Executable)',
                'subtitle' => "{$proposal->module_key}.{$proposal->action_name}",
                'proposal_uuid' => $proposal->uuid,
                'audit_ref' => $result['audit_ref'] ?? null,
                'executable' => false,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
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

        $proposal = AiMutationProposal::forUser($user)->where('uuid', trim($uuid))->first();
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
            $this->broadcastProposalChange($user, 'cancelled', (int) $proposal->id, $proposalPayload);

            $result['snackbar'] = [
                'show' => true,
                'title' => 'Proposal Cancelled',
                'subtitle' => "{$proposal->module_key}.{$proposal->action_name}",
                'proposal_uuid' => $proposal->uuid,
                'audit_ref' => $result['audit_ref'] ?? null,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-close-circle-outline',
                'timestamp' => now()->toIso8601String(),
            ];
        }

        return response()->json($result, $statusCode);
    }

    /**
     * Stage 4A execution endpoint: ALWAYS returns HTTP 403 (`execution_blocked_stage_4a`).
     */
    public function execute(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $proposal = AiMutationProposal::forUser($user)->where('uuid', trim($uuid))->first();
        if (!$proposal) {
            return response()->json(['ok' => false, 'message' => 'Proposal not found.'], 404);
        }

        $result = $this->proposalService->attemptExecute($user, $proposal, $request);

        return response()->json($result, (int) ($result['status'] ?? 403));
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

    /**
     * Broadcast proposal lifecycle updates to the user's other active sessions via WebSocket.
     *
     * @param array<string, mixed> $payload
     */
    private function broadcastProposalChange(User $user, string $action, int $proposalId, array $payload): void
    {
        try {
            broadcast(new ModelChanged(
                'AiMutationProposal',
                $action,
                $proposalId,
                $user->name,
                $payload,
                $user->id,
                'ai.mutations.propose',
                ['App.Models.User.' . $user->id]
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[AiMutationFoundationController] Broadcast failed: ' . $e->getMessage());
        }
    }
}
