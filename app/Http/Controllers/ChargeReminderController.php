<?php

namespace App\Http\Controllers;

use App\Models\Charge;
use App\Models\ChargeReminder;
use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use App\Services\Charges\ChargeReminderEvaluatorService;
use App\Services\Charges\ChargeReminderIntentService;
use App\Services\Charges\ChargeReminderPermissionGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * REST endpoints for Stage 8A Charge Reminders.
 *
 * Strictly enforces ChargeReminderPermissionGuard on every action with ZERO Admin/Super Admin bypass.
 */
class ChargeReminderController extends Controller
{
    private AiSegmentPermissionGuard $segmentGuard;

    public function __construct(
        private ChargeReminderPermissionGuard $permissionGuard,
        private ChargeReminderEvaluatorService $evaluator,
        private ChargeReminderIntentService $intentService,
        ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->segmentGuard = $segmentGuard ?? app(AiSegmentPermissionGuard::class);
    }

    /**
     * GET /api/charge-reminders
     */
    public function index(Request $request): JsonResponse
    {
        $freshUser = $this->permissionGuard->assertPermission($request->user(), 'charges.view');

        $validated = $request->validate([
            'status' => 'nullable|string|in:all,active,triggered,cancelled',
            'charge_id' => 'nullable|integer|min:1',
        ]);

        $baseQuery = ChargeReminder::query()->forUser($freshUser);
        if (!empty($validated['charge_id'])) {
            $baseQuery->where('charge_id', (int) $validated['charge_id']);
        }

        $counts = [
            'active' => (clone $baseQuery)->where('status', ChargeReminder::STATUS_ACTIVE)->count(),
            'triggered' => (clone $baseQuery)->where('status', ChargeReminder::STATUS_TRIGGERED)->count(),
            'cancelled' => (clone $baseQuery)->where('status', ChargeReminder::STATUS_CANCELLED)->count(),
        ];

        $query = ChargeReminder::query()
            ->forUser($freshUser)
            ->with(['charge', 'triggeredCharge']);

        if (!empty($validated['charge_id'])) {
            $query->where('charge_id', (int) $validated['charge_id']);
        }

        $statusFilter = $validated['status'] ?? 'all';
        if ($statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        $reminders = $query
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'triggered' THEN 1 ELSE 2 END ASC")
            ->orderByDesc('id')
            ->get()
            ->map(fn (ChargeReminder $r): array => $r->toClientPayload())
            ->values()
            ->all();

        return response()->json([
            'ok' => true,
            'reminders' => $reminders,
            'counts' => $counts,
        ]);
    }

    /**
     * POST /api/charge-reminders
     */
    public function store(Request $request): JsonResponse
    {
        $freshUser = $this->permissionGuard->assertPermission($request->user(), 'charges.view');

        $validated = $request->validate([
            'confirmed' => 'required|accepted',
            'proposal_uuid' => 'nullable|string|max:100',
            'charge_id' => 'nullable|integer|min:1',
            'metric' => 'required_without:proposal_uuid|nullable|string|in:total_weight,total_price,total_ttc',
            'threshold_value' => 'required_without:proposal_uuid|nullable|numeric|gt:0|max:99999999999999',
            'natural_prompt' => 'nullable|string|max:1000',
        ]);

        if (!empty($validated['proposal_uuid'])) {
            try {
                $confirmed = $this->intentService->confirmProposal(
                    $freshUser,
                    (string) $validated['proposal_uuid'],
                    'ai_chat'
                );

                return response()->json([
                    'ok' => true,
                    'reminder' => $confirmed['reminder'],
                    'proposal' => $confirmed['proposal'],
                    'snackbar' => $confirmed['snackbar'],
                ], 201);
            } catch (HttpException $e) {
                return response()->json([
                    'ok' => false,
                    'message' => $e->getMessage(),
                ], $e->getStatusCode());
            }
        }

        $chargeId = isset($validated['charge_id']) ? (int) $validated['charge_id'] : null;
        $charge = null;
        if ($chargeId !== null) {
            $charge = Charge::query()->whereNull('deleted_at')->find($chargeId);
            if ($charge === null) {
                throw ValidationException::withMessages([
                    'charge_id' => ["Charge #{$chargeId} does not exist or has been deleted."],
                ]);
            }
        }

        $threshold = round((float) $validated['threshold_value'], 2);
        if ($threshold <= 0.0) {
            throw ValidationException::withMessages([
                'threshold_value' => ['Threshold value must be greater than 0.'],
            ]);
        }

        $reminder = ChargeReminder::create([
            'user_id' => (int) $freshUser->id,
            'charge_id' => $chargeId,
            'metric' => (string) $validated['metric'],
            'operator' => ChargeReminder::OPERATOR_GTE,
            'threshold_value' => $threshold,
            'status' => ChargeReminder::STATUS_ACTIVE,
            'created_via' => 'api',
            'natural_prompt' => $validated['natural_prompt'] ?? null,
        ]);

        $reminder->load(['charge', 'triggeredCharge']);
        $payload = $reminder->toClientPayload($charge);
        $snackbar = $this->intentService->buildSnackbarPayload($freshUser, 'created', $payload);

        $this->intentService->broadcastReminderEvent($freshUser, 'created', $payload);

        return response()->json([
            'ok' => true,
            'reminder' => $payload,
            'snackbar' => $snackbar,
        ], 201);
    }

    /**
     * POST /api/charge-reminders/proposals/{proposalUuid}/confirm
     */
    public function confirmProposal(Request $request, string $proposalUuid): JsonResponse
    {
        $freshUser = $this->assertChatAndChargesPermission($request->user());

        try {
            $confirmed = $this->intentService->confirmProposal($freshUser, $proposalUuid, 'ai_chat');

            return response()->json([
                'ok' => true,
                'reminder' => $confirmed['reminder'],
                'proposal' => $confirmed['proposal'],
                'snackbar' => $confirmed['snackbar'],
            ], 201);
        } catch (HttpException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        }
    }

    /**
     * POST /api/charge-reminders/proposals/{proposalUuid}/cancel
     */
    public function cancelProposal(Request $request, string $proposalUuid): JsonResponse
    {
        $freshUser = $this->assertChatAndChargesPermission($request->user());

        try {
            $cancelled = $this->intentService->cancelProposal($freshUser, $proposalUuid);

            return response()->json([
                'ok' => true,
                'proposal' => $cancelled['proposal'],
            ]);
        } catch (HttpException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        }
    }

    /**
     * POST /api/charge-reminders/{reminder}/cancel
     * DELETE /api/charge-reminders/{reminder}
     */
    public function cancel(Request $request, int $reminder): JsonResponse
    {
        $freshUser = $this->permissionGuard->assertPermission($request->user(), 'charges.view');

        /** @var ChargeReminder|null $model */
        $model = ChargeReminder::query()
            ->whereNull('deleted_at')
            ->find($reminder);

        if ($model === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Charge reminder not found.',
            ], 404);
        }

        if ((int) $model->user_id !== (int) $freshUser->id) {
            return response()->json([
                'ok' => false,
                'message' => 'You do not have permission to cancel this charge reminder.',
            ], 403);
        }

        try {
            $cancelled = $this->evaluator->cancelReminder($model, $freshUser);
        } catch (HttpException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        }

        $payload = $cancelled->toClientPayload();
        $snackbar = $this->intentService->buildSnackbarPayload($freshUser, 'cancelled', $payload);

        return response()->json([
            'ok' => true,
            'reminder' => $payload,
            'snackbar' => $snackbar,
        ]);
    }

    /**
     * Assert fresh active user holds explicit `charges.view` AND explicit AI chat access
     * (`ai.chat.view` or `ai_prompt.view`), with zero Super Admin bypass.
     *
     * @throws AuthorizationException
     */
    private function assertChatAndChargesPermission(?User $user): User
    {
        $freshUser = $this->permissionGuard->assertPermission($user, 'charges.view');
        if (!$this->segmentGuard->canAccessChat($freshUser)) {
            throw new AuthorizationException(
                'You do not have explicit permission (ai.chat.view, charges.view) to perform this action.'
            );
        }

        return $freshUser;
    }
}
