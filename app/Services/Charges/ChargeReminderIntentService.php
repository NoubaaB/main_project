<?php

namespace App\Services\Charges;

use App\Events\ModelChanged;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Charge;
use App\Models\ChargeReminder;
use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use App\Support\TransactionAfterCommit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Deterministic multilingual parser, clarifier, and human-confirmation handler
 * for Stage 8A Charge Reminders (FR / AR / Darija / EN / ES).
 *
 * Strictly NEVER calls Unsloth/LLM to parse thresholds, units, metrics, or evaluate rules,
 * and NEVER creates a ChargeReminder row prior to explicit human confirmation.
 */
class ChargeReminderIntentService
{
    public const PROPOSAL_TTL_MINUTES = 30;
    public const CLARIFY_TTL_MINUTES = 15;

    private const CONFIRM_EXACT_TOKENS = [
        'oui', 'ok', 'okay', 'daccord', "d'accord", 'confirmer', 'confirme',
        'je confirme', 'valider', 'valide', 'yes', 'y', 'confirm', 'confirmed',
        'sure', 'proceed', 'go ahead', 'si', 'sí', 'confirmar', 'confirmo',
        'نعم', 'أه', 'اه', 'اييه', 'إيه', 'واخا', 'موافق', 'أكيد', 'أكد', 'تاكيد', 'تأكيد', 'safi',
    ];

    private const REJECT_EXACT_TOKENS = [
        'non', 'no', 'annuler', 'annule', 'cancel', 'abort', 'stop', 'nevermind',
        'cancelar', 'لا', 'بلاش', 'لغي', 'إلغاء', 'الغاء',
    ];

    private AiSegmentPermissionGuard $segmentGuard;

    public function __construct(
        private ChargeReminderPermissionGuard $permissionGuard,
        private ChargeReminderEvaluatorService $evaluator,
        ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->segmentGuard = $segmentGuard ?? app(AiSegmentPermissionGuard::class);
    }

    /**
     * Determine whether an incoming chat prompt belongs to the Stage 8A Charge Reminders workflow.
     */
    public function looksLikeChargeReminderIntent(
        string $prompt,
        ?AiConversation $conversation = null,
        ?AiMessage $replyTo = null,
        ?User $user = null
    ): bool {
        $trimmed = trim($prompt);
        if ($trimmed === '') {
            return false;
        }

        $normalized = $this->normalizeText($trimmed);

        // 1. Follow-up confirmation / rejection when an open ChargeReminder proposal exists
        if ($user !== null && ($this->isConfirmationPhrase($normalized) || $this->isRejectionPhrase($normalized))) {
            if ($this->findOpenProposalContext($user, $conversation, $replyTo) !== null) {
                return true;
            }
        }

        // 2. Explicit list or cancel reminder intents
        if ($this->matchesListRemindersIntent($normalized) || $this->matchesCancelReminderIntent($normalized)) {
            return true;
        }

        // 3. Follow-up answer to an earlier ChargeReminder clarification question
        if ($user !== null && $this->hasPendingClarification($user, $conversation, $replyTo)) {
            if ($this->looksLikeClarificationReply($normalized)) {
                return true;
            }
        }

        // 4. Preserve legacy AiTrigger aggregate watchers (daily/monthly/yearly totals without reminder keywords)
        if ($this->looksLikeLegacyAggregateTrigger($normalized)) {
            return false;
        }

        // 5. Multilingual reminder verbs + charge vocabulary
        $hasReminderCue = $this->hasReminderCue($normalized);
        $hasChargeCue = $this->hasChargeCue($normalized);

        return $hasReminderCue && $hasChargeCue;
    }

    /**
     * Handle one conversational turn deterministically and return an assistant turn payload.
     *
     * @return array{
     *   ok: bool,
     *   intent: string,
     *   language: string,
     *   content: string,
     *   ui_components: array<int, array<string, mixed>>,
     *   action_payload: ?array<string, mixed>,
     *   charge_reminder_proposal: ?array<string, mixed>,
     *   charge_reminder_event: ?array<string, mixed>,
     *   sse_event: ?string,
     *   sse_payload: ?array<string, mixed>
     * }
     *
     * @throws AuthorizationException
     */
    public function handleChatTurn(
        User $user,
        string $prompt,
        ?AiConversation $conversation = null,
        ?AiMessage $replyTo = null
    ): array {
        // Strict zero-bypass permission check (requires explicit chat access + explicit charges.view)
        $freshUser = $this->assertChatAndChargesPermission($user);

        $normalized = $this->normalizeText($prompt);
        $lang = $this->detectLanguage($normalized);
        $convKey = $this->conversationScopeKey($conversation);

        // 1. Check explicit cancel reminder #N / for charge X before generic "cancel" rejection
        if ($this->matchesCancelReminderIntent($normalized)) {
            $this->clearClarification($freshUser->id, $convKey);

            return $this->handleCancelReminderCommand($freshUser, $normalized, $lang);
        }

        // 2. Check list reminders
        if ($this->matchesListRemindersIntent($normalized)) {
            $this->clearClarification($freshUser->id, $convKey);

            return $this->handleListRemindersCommand($freshUser, $lang);
        }

        // 3. Check confirmation / cancellation of a staged awaiting_confirmation proposal
        $openProposal = $this->findOpenProposalContext($freshUser, $conversation, $replyTo);
        if ($openProposal !== null && $this->isConfirmationPhrase($normalized)) {
            $this->clearClarification($freshUser->id, $convKey);
            $confirmed = $this->confirmProposal($freshUser, (string) $openProposal['proposal_uuid'], 'ai_chat');
            $reminder = $confirmed['reminder'];
            $proposal = $confirmed['proposal'];
            $snackbar = $confirmed['snackbar'];

            $eventPayload = [
                'kind' => 'charge_reminder_event',
                'operation' => 'created',
                'reminder' => $reminder,
                'proposal' => $proposal,
                'snackbar' => $snackbar,
            ];

            return [
                'ok' => true,
                'intent' => 'charge_reminder_confirmed',
                'language' => $lang,
                'content' => $this->formatCreatedMessage($reminder, $proposal, $lang),
                'ui_components' => $this->buildReminderRouteButtons($lang),
                'action_payload' => $eventPayload,
                'charge_reminder_proposal' => $proposal,
                'charge_reminder_event' => $eventPayload,
                'sse_event' => 'charge_reminder_event',
                'sse_payload' => $eventPayload,
            ];
        }

        if ($openProposal !== null && $this->isRejectionPhrase($normalized)) {
            $this->clearClarification($freshUser->id, $convKey);
            $cancelled = $this->cancelProposal($freshUser, (string) $openProposal['proposal_uuid']);
            $proposal = $cancelled['proposal'];

            return [
                'ok' => true,
                'intent' => 'charge_reminder_proposal_cancelled',
                'language' => $lang,
                'content' => $this->formatProposalCancelledMessage($lang),
                'ui_components' => [],
                'action_payload' => $proposal,
                'charge_reminder_proposal' => $proposal,
                'charge_reminder_event' => null,
                'sse_event' => 'charge_reminder_proposal',
                'sse_payload' => ['proposal' => $proposal],
            ];
        }

        // 4. Parse create_reminder (merging pending clarification prompt if applicable)
        $effectivePrompt = $prompt;
        $effectiveLang = $lang;
        $pendingClarify = $this->getPendingClarification($freshUser->id, $convKey, $replyTo);
        if ($pendingClarify !== null && !$this->hasReminderCue($normalized)) {
            $prevPrompt = trim((string) ($pendingClarify['prompt'] ?? ''));
            if ($prevPrompt !== '') {
                $effectivePrompt = $prevPrompt . ' ' . trim($prompt);
                $effectiveLang = (string) ($pendingClarify['language'] ?? $lang);
            }
        }

        $parsed = $this->parseCreateIntent($effectivePrompt, $effectiveLang);

        if (!$parsed['ok']) {
            $this->storeClarification($freshUser->id, $convKey, [
                'prompt' => $effectivePrompt,
                'language' => $effectiveLang,
                'reason' => $parsed['reason'],
            ]);

            $clarificationPayload = [
                'kind' => 'charge_reminder_clarification',
                'reason' => $parsed['reason'],
                'language' => $effectiveLang,
            ];

            return [
                'ok' => true,
                'intent' => 'charge_reminder_clarification',
                'language' => $effectiveLang,
                'content' => $parsed['message'],
                'ui_components' => [],
                'action_payload' => $clarificationPayload,
                'charge_reminder_proposal' => null,
                'charge_reminder_event' => null,
                'sse_event' => null,
                'sse_payload' => null,
            ];
        }

        $this->clearClarification($freshUser->id, $convKey);

        /** @var Charge|null $charge */
        $charge = $parsed['charge'];
        $metric = $parsed['metric'];
        $unit = $parsed['unit'];
        $thresholdValue = $parsed['threshold_value'];
        $proposalUuid = (string) Str::uuid();

        $tempReminder = new ChargeReminder([
            'metric' => $metric,
            'operator' => ChargeReminder::OPERATOR_GTE,
            'threshold_value' => $thresholdValue,
        ]);

        $proposal = [
            'kind' => 'charge_reminder_proposal',
            'proposal_uuid' => $proposalUuid,
            'status' => 'awaiting_confirmation',
            'user_id' => (int) $freshUser->id,
            'owner_name' => (string) $freshUser->name,
            'charge_id' => $charge ? (int) $charge->id : null,
            'charge_label' => $charge ? $this->formatChargeLabel($charge, $effectiveLang) : $this->globalScopeLabel($effectiveLang),
            'scope' => $charge ? 'specific' : 'global',
            'metric' => $metric,
            'metric_label' => $this->metricLabel($metric, $effectiveLang),
            'unit' => $unit,
            'threshold_value' => $thresholdValue,
            'operator' => ChargeReminder::OPERATOR_GTE,
            'current_value' => $charge ? $tempReminder->currentValueFor($charge) : null,
            'language' => $effectiveLang,
            'natural_prompt' => trim($effectivePrompt),
            'created_reminder_id' => null,
            'created_at' => now()->toIso8601String(),
        ];

        $this->storeProposal($freshUser->id, $convKey, $proposal);

        return [
            'ok' => true,
            'intent' => 'charge_reminder_proposal',
            'language' => $effectiveLang,
            'content' => $this->formatProposalConfirmationPrompt($proposal, $parsed['converted_from_tonnes'] ?? false),
            'ui_components' => [],
            'action_payload' => $proposal,
            'charge_reminder_proposal' => $proposal,
            'charge_reminder_event' => null,
            'sse_event' => 'charge_reminder_proposal',
            'sse_payload' => ['proposal' => $proposal],
        ];
    }

    /**
     * Confirm an awaiting_confirmation Charge Reminder proposal and persist the active ChargeReminder.
     *
     * @return array{
     *   reminder: array<string, mixed>,
     *   proposal: array<string, mixed>,
     *   snackbar: array<string, mixed>
     * }
     *
     * @throws AuthorizationException|HttpException
     */
    public function confirmProposal(User $user, string $proposalUuid, string $createdVia = 'ai_chat'): array
    {
        $freshUser = $this->assertChatAndChargesPermission($user);
        $cleanUuid = trim($proposalUuid);
        if ($cleanUuid === '') {
            throw new HttpException(404, 'Charge reminder proposal not found.');
        }

        $lock = Cache::lock("charge_reminder_confirm:{$freshUser->id}:{$cleanUuid}", 10);
        if (!$lock->get()) {
            throw new HttpException(409, 'This charge reminder proposal is already being processed.');
        }

        try {
            $proposal = Cache::get($this->proposalCacheKey($freshUser->id, $cleanUuid));
            if (!is_array($proposal) || (int) ($proposal['user_id'] ?? 0) !== (int) $freshUser->id) {
                throw new HttpException(404, 'Charge reminder proposal not found or expired.');
            }

            $status = (string) ($proposal['status'] ?? '');
            if ($status === 'confirmed') {
                throw new HttpException(409, 'This charge reminder proposal has already been confirmed.');
            }
            if ($status === 'cancelled') {
                throw new HttpException(409, 'This charge reminder proposal has already been cancelled.');
            }
            if ($status === 'expired') {
                throw new HttpException(409, 'This charge reminder proposal has expired.');
            }

            $chargeId = isset($proposal['charge_id']) && $proposal['charge_id'] !== null
                ? (int) $proposal['charge_id']
                : null;
            $charge = null;

            if ($chargeId !== null) {
                $charge = Charge::query()->whereNull('deleted_at')->find($chargeId);
                if ($charge === null) {
                    throw new HttpException(422, "Charge #{$chargeId} no longer exists or was deleted.");
                }
            }

            $metric = (string) ($proposal['metric'] ?? '');
            if (!in_array($metric, ChargeReminder::METRICS, true)) {
                throw new HttpException(422, 'Invalid charge reminder metric.');
            }

            $threshold = round((float) ($proposal['threshold_value'] ?? 0), 2);
            if ($threshold <= 0.0) {
                throw new HttpException(422, 'Threshold value must be greater than 0.');
            }

            $reminder = DB::transaction(function () use ($freshUser, $chargeId, $metric, $threshold, $createdVia, $proposal): ChargeReminder {
                return ChargeReminder::create([
                    'user_id' => (int) $freshUser->id,
                    'charge_id' => $chargeId,
                    'metric' => $metric,
                    'operator' => ChargeReminder::OPERATOR_GTE,
                    'threshold_value' => $threshold,
                    'status' => ChargeReminder::STATUS_ACTIVE,
                    'created_via' => $createdVia !== '' ? $createdVia : 'ai_chat',
                    'natural_prompt' => $proposal['natural_prompt'] ?? null,
                ]);
            });

            $reminder->load(['charge', 'triggeredCharge']);
            $reminderPayload = $reminder->toClientPayload($charge);

            $proposal['status'] = 'confirmed';
            $proposal['created_reminder_id'] = (int) $reminder->id;
            $proposal['confirmed_at'] = now()->toIso8601String();

            Cache::put(
                $this->proposalCacheKey($freshUser->id, $cleanUuid),
                $proposal,
                now()->addMinutes(self::PROPOSAL_TTL_MINUTES)
            );
            $this->syncProposalInAiMessages($freshUser->id, $cleanUuid, $proposal);

            $snackbar = $this->buildSnackbarPayload($freshUser, 'created', $reminderPayload);

            $this->broadcastReminderEvent($freshUser, 'created', $reminderPayload);

            return [
                'reminder' => $reminderPayload,
                'proposal' => $proposal,
                'snackbar' => $snackbar,
            ];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Ignore lock release failures on ephemeral stores
            }
        }
    }

    /**
     * Cancel an awaiting_confirmation Charge Reminder proposal without creating a DB row.
     *
     * @return array{proposal: array<string, mixed>}
     *
     * @throws AuthorizationException|HttpException
     */
    public function cancelProposal(User $user, string $proposalUuid): array
    {
        $freshUser = $this->assertChatAndChargesPermission($user);
        $cleanUuid = trim($proposalUuid);
        if ($cleanUuid === '') {
            throw new HttpException(404, 'Charge reminder proposal not found.');
        }

        $proposal = Cache::get($this->proposalCacheKey($freshUser->id, $cleanUuid));
        if (!is_array($proposal) || (int) ($proposal['user_id'] ?? 0) !== (int) $freshUser->id) {
            throw new HttpException(404, 'Charge reminder proposal not found or expired.');
        }

        $status = (string) ($proposal['status'] ?? '');
        if ($status === 'confirmed') {
            throw new HttpException(409, 'This charge reminder proposal has already been confirmed.');
        }

        if ($status !== 'cancelled') {
            $proposal['status'] = 'cancelled';
            $proposal['cancelled_at'] = now()->toIso8601String();
            Cache::put(
                $this->proposalCacheKey($freshUser->id, $cleanUuid),
                $proposal,
                now()->addMinutes(self::PROPOSAL_TTL_MINUTES)
            );
            $this->syncProposalInAiMessages($freshUser->id, $cleanUuid, $proposal);
        }

        return ['proposal' => $proposal];
    }

    /**
     * Parse and validate a natural-language Charge Reminder creation prompt deterministically.
     *
     * @return array{
     *   ok: bool,
     *   reason?: string,
     *   message?: string,
     *   charge?: ?Charge,
     *   metric?: string,
     *   unit?: string,
     *   threshold_value?: float,
     *   converted_from_tonnes?: bool
     * }
     */
    public function parseCreateIntent(string $prompt, ?string $forcedLanguage = null): array
    {
        $normalized = $this->normalizeText($prompt);
        $lang = $forcedLanguage ?? $this->detectLanguage($normalized);

        // 1. Charge scope extraction (global vs specific charge ID / tracking ref)
        $scopeResult = $this->extractChargeScope($normalized, $lang);
        if (!$scopeResult['ok']) {
            return $scopeResult;
        }

        /** @var Charge|null $charge */
        $charge = $scopeResult['charge'];
        $textWithoutChargeToken = $scopeResult['remaining_text'];

        // 2. Metric & Unit extraction (strict, zero HT<->TTC guessing)
        $metricResult = $this->extractMetricAndUnit($textWithoutChargeToken, $lang);
        if (!$metricResult['ok']) {
            return $metricResult;
        }

        // 3. Numeric threshold extraction (> 0 strictly enforced)
        $thresholdResult = $this->extractThresholdValue(
            $textWithoutChargeToken,
            (float) $metricResult['multiplier'],
            $lang
        );
        if (!$thresholdResult['ok']) {
            return $thresholdResult;
        }

        return [
            'ok' => true,
            'charge' => $charge,
            'metric' => $metricResult['metric'],
            'unit' => $metricResult['unit'],
            'threshold_value' => $thresholdResult['value'],
            'converted_from_tonnes' => (float) $metricResult['multiplier'] > 1.0,
        ];
    }

    /**
     * Build a consistent `#42A5F5` Summary Snackbar payload for CRUD operations.
     *
     * @param array<string, mixed> $reminderPayload
     * @return array<string, mixed>
     */
    public function buildSnackbarPayload(User $actor, string $operation, array $reminderPayload): array
    {
        $chargeId = $reminderPayload['charge_id'] ?? null;
        $scopeText = $chargeId !== null ? "Charge #{$chargeId}" : 'All Charges';
        $threshold = number_format((float) ($reminderPayload['threshold_value'] ?? 0), 2, '.', ' ');
        $unit = (string) ($reminderPayload['unit'] ?? 'kg');

        return [
            'show' => true,
            'title' => $operation === 'cancelled' ? 'Charge Reminder Cancelled' : 'Charge Reminder Created',
            'subtitle' => "{$scopeText} • {$reminderPayload['metric']} >= {$threshold} {$unit}",
            'operation' => $operation,
            'reminder_id' => $reminderPayload['id'] ?? null,
            'charge_id' => $chargeId,
            'metric' => $reminderPayload['metric'] ?? null,
            'threshold_value' => $reminderPayload['threshold_value'] ?? null,
            'unit' => $unit,
            'actor_name' => (string) $actor->name,
            'color' => '#42A5F5',
            'icon' => $operation === 'cancelled' ? 'mdi-bell-off-outline' : 'mdi-bell-ring-outline',
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * Broadcast a ChargeReminder lifecycle event strictly to the owner's private channel after commit.
     *
     * @param array<string, mixed> $reminderPayload
     */
    public function broadcastReminderEvent(User $owner, string $action, array $reminderPayload): void
    {
        $userId = (int) $owner->id;
        $userName = trim((string) $owner->name) !== '' ? (string) $owner->name : 'User';
        $reminderId = (int) ($reminderPayload['id'] ?? 0);

        TransactionAfterCommit::run(null, static function () use ($userId, $userName, $action, $reminderId, $reminderPayload): void {
            try {
                broadcast(new ModelChanged(
                    'ChargeReminder',
                    $action,
                    $reminderId,
                    $userName,
                    $reminderPayload,
                    $userId,
                    'charges.view',
                    ['App.Models.User.' . $userId]
                ));
            } catch (Throwable $e) {
                Log::warning("[ChargeReminderIntentService] Broadcast failed for reminder #{$reminderId}: " . $e->getMessage());
            }
        });
    }

    /**
     * Handle listing the authenticated user's own active & triggered reminders.
     *
     * @return array<string, mixed>
     */
    private function handleListRemindersCommand(User $user, string $lang): array
    {
        $reminders = ChargeReminder::query()
            ->forUser($user)
            ->with(['charge', 'triggeredCharge'])
            ->whereIn('status', [ChargeReminder::STATUS_ACTIVE, ChargeReminder::STATUS_TRIGGERED])
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'triggered' THEN 1 ELSE 2 END ASC")
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $formatted = $reminders->map(fn (ChargeReminder $r): array => $r->toClientPayload())->values()->all();

        $rows = [];
        foreach ($formatted as $item) {
            $scope = $item['charge_id'] !== null ? ('#' . $item['charge_id']) : $this->globalScopeLabel($lang);
            $current = $item['status'] === 'triggered'
                ? ($item['triggered_value'] ?? null)
                : ($item['charge']['current_value'] ?? null);
            $rows[] = [
                'id' => '#' . $item['id'],
                'scope' => $scope,
                'metric' => $this->metricLabel((string) $item['metric'], $lang),
                'threshold' => number_format((float) $item['threshold_value'], 2, '.', ' ') . ' ' . $item['unit'],
                'current' => $current !== null ? (number_format((float) $current, 2, '.', ' ') . ' ' . $item['unit']) : '—',
                'status' => strtoupper((string) $item['status']),
            ];
        }

        $uiComponents = [];
        if (!empty($rows)) {
            $uiComponents[] = [
                'type' => 'data_table',
                'title' => $this->myRemindersTitle($lang),
                'columns' => [
                    ['key' => 'id', 'label' => 'ID'],
                    ['key' => 'scope', 'label' => $lang === 'fr' ? 'Charge' : ($lang === 'ar' ? 'الشارج' : ($lang === 'es' ? 'Carga' : 'Charge'))],
                    ['key' => 'metric', 'label' => $lang === 'fr' ? 'Métrique' : ($lang === 'ar' ? 'المؤشر' : ($lang === 'es' ? 'Métrica' : 'Metric'))],
                    ['key' => 'threshold', 'label' => $lang === 'fr' ? 'Seuil' : ($lang === 'ar' ? 'العتبة' : ($lang === 'es' ? 'Umbral' : 'Threshold'))],
                    ['key' => 'current', 'label' => $lang === 'fr' ? 'Actuel' : ($lang === 'ar' ? 'الحالي' : ($lang === 'es' ? 'Actual' : 'Current'))],
                    ['key' => 'status', 'label' => $lang === 'fr' ? 'Statut' : ($lang === 'ar' ? 'الحالة' : ($lang === 'es' ? 'Estado' : 'Status'))],
                ],
                'rows' => $rows,
            ];
        }
        $uiComponents = array_merge($uiComponents, $this->buildReminderRouteButtons($lang));

        $content = $this->formatListSummaryMessage($formatted, $lang);

        return [
            'ok' => true,
            'intent' => 'charge_reminder_list',
            'language' => $lang,
            'content' => $content,
            'ui_components' => $uiComponents,
            'action_payload' => null,
            'charge_reminder_proposal' => null,
            'charge_reminder_event' => null,
            'sse_event' => null,
            'sse_payload' => null,
        ];
    }

    /**
     * Handle cancelling a user's own reminder via chat (#N or charge X).
     *
     * @return array<string, mixed>
     */
    private function handleCancelReminderCommand(User $user, string $normalized, string $lang): array
    {
        $reminderId = null;
        $chargeId = null;
        $withoutCharge = $normalized;

        if (preg_match('/(?:charges?|الشارج|شارج|الشحنة|شحنة|cargas?)\s*(?:n[°ºo.]?|num[eé]ro|رقم|#)?\s*[:#-]?\s*(\d+)/iu', $normalized, $cm)) {
            $chargeId = (int) $cm[1];
            $withoutCharge = str_replace($cm[0], ' ', $normalized);
        }

        if (preg_match('/(?:rappel|reminder|recordatorio|تذكير|التذكير)\s*(?:n[°ºo.]?|num[eé]ro|رقم|#)?\s*[:#-]?\s*(\d+)/iu', $withoutCharge, $rm)) {
            $reminderId = (int) $rm[1];
        } elseif (preg_match('/#(\d+)\b/', $withoutCharge, $hm)) {
            $reminderId = (int) $hm[1];
        }

        if ($reminderId !== null) {
            /** @var ChargeReminder|null $target */
            $target = ChargeReminder::query()
                ->whereNull('deleted_at')
                ->whereKey($reminderId)
                ->first();

            if ($target === null || (int) $target->user_id !== (int) $user->id) {
                return [
                    'ok' => true,
                    'intent' => 'charge_reminder_not_found',
                    'language' => $lang,
                    'content' => $this->formatReminderNotFoundMessage($reminderId, $lang),
                    'ui_components' => $this->buildReminderRouteButtons($lang),
                    'action_payload' => null,
                    'charge_reminder_proposal' => null,
                    'charge_reminder_event' => null,
                    'sse_event' => null,
                    'sse_payload' => null,
                ];
            }

            if ($chargeId !== null && (int) $target->charge_id !== $chargeId) {
                return [
                    'ok' => true,
                    'intent' => 'charge_reminder_not_found',
                    'language' => $lang,
                    'content' => $this->formatReminderNotFoundMessage($reminderId, $lang),
                    'ui_components' => $this->buildReminderRouteButtons($lang),
                    'action_payload' => null,
                    'charge_reminder_proposal' => null,
                    'charge_reminder_event' => null,
                    'sse_event' => null,
                    'sse_payload' => null,
                ];
            }

            return $this->executeCancelViaChat($user, $target, $lang);
        }

        if ($chargeId !== null) {
            $matches = ChargeReminder::query()
                ->forUser($user)
                ->active()
                ->where('charge_id', $chargeId)
                ->orderByDesc('id')
                ->get();

            if ($matches->isEmpty()) {
                return [
                    'ok' => true,
                    'intent' => 'charge_reminder_not_found',
                    'language' => $lang,
                    'content' => $this->formatNoActiveForChargeMessage($chargeId, $lang),
                    'ui_components' => $this->buildReminderRouteButtons($lang),
                    'action_payload' => null,
                    'charge_reminder_proposal' => null,
                    'charge_reminder_event' => null,
                    'sse_event' => null,
                    'sse_payload' => null,
                ];
            }

            if ($matches->count() > 1) {
                $idsList = $matches->pluck('id')->map(fn ($id) => "#{$id}")->implode(', ');

                return [
                    'ok' => true,
                    'intent' => 'charge_reminder_clarification',
                    'language' => $lang,
                    'content' => $this->formatMultipleToCancelMessage($chargeId, $idsList, $lang),
                    'ui_components' => $this->buildReminderRouteButtons($lang),
                    'action_payload' => null,
                    'charge_reminder_proposal' => null,
                    'charge_reminder_event' => null,
                    'sse_event' => null,
                    'sse_payload' => null,
                ];
            }

            return $this->executeCancelViaChat($user, $matches->first(), $lang);
        }

        return [
            'ok' => true,
            'intent' => 'charge_reminder_clarification',
            'language' => $lang,
            'content' => $this->formatAskReminderIdToCancelMessage($lang),
            'ui_components' => $this->buildReminderRouteButtons($lang),
            'action_payload' => null,
            'charge_reminder_proposal' => null,
            'charge_reminder_event' => null,
            'sse_event' => null,
            'sse_payload' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function executeCancelViaChat(User $user, ChargeReminder $target, string $lang): array
    {
        try {
            $cancelled = $this->evaluator->cancelReminder($target, $user);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return [
                    'ok' => true,
                    'intent' => 'charge_reminder_already_triggered',
                    'language' => $lang,
                    'content' => $this->formatAlreadyTriggeredMessage((int) $target->id, $lang),
                    'ui_components' => $this->buildReminderRouteButtons($lang),
                    'action_payload' => null,
                    'charge_reminder_proposal' => null,
                    'charge_reminder_event' => null,
                    'sse_event' => null,
                    'sse_payload' => null,
                ];
            }
            throw $e;
        }

        $payload = $cancelled->toClientPayload();
        $snackbar = $this->buildSnackbarPayload($user, 'cancelled', $payload);
        $eventPayload = [
            'kind' => 'charge_reminder_event',
            'operation' => 'cancelled',
            'reminder' => $payload,
            'snackbar' => $snackbar,
        ];

        return [
            'ok' => true,
            'intent' => 'charge_reminder_cancelled',
            'language' => $lang,
            'content' => $this->formatCancelledSuccessMessage($payload, $lang),
            'ui_components' => $this->buildReminderRouteButtons($lang),
            'action_payload' => $eventPayload,
            'charge_reminder_proposal' => null,
            'charge_reminder_event' => $eventPayload,
            'sse_event' => 'charge_reminder_event',
            'sse_payload' => $eventPayload,
        ];
    }

    /**
     * @return array{ok: bool, charge?: ?Charge, remaining_text?: string, reason?: string, message?: string}
     */
    private function extractChargeScope(string $normalized, string $lang): array
    {
        $globalPattern = '/(?:any\s+charge|all\s+charges|every\s+charge|n\'importe\s+quelle\s+charge|toute\s+charge|toutes\s+les\s+charges|quelconque\s+charge|cualquier\s+carga|todas\s+las\s+cargas|أي\s*شارج|اي\s*شارج|أية\s*شحنة|اي\s*شحنة|أي\s*شحنة|كاع\s*لي\s*شارج|كل\s*الشحنات)/iu';
        $isGlobal = (bool) preg_match($globalPattern, $normalized);

        $specificNumeric = null;
        $specificToken = null;
        $matchedSpan = null;

        $specificPatterns = [
            '/(?:la\s+)?charges?\s*(?:n[°ºo.]?|num[eé]ro|id|#)?\s*[:#-]?\s*(\d+)/iu',
            '/(?:الشارج|شارج|الشحنة|شحنة)\s*(?:رقم|نمرة|n[°ºo.]?|id|#)?\s*[:#-]?\s*(\d+)/iu',
            '/cargas?\s*(?:n[°ºo.]?|id|#)?\s*[:#-]?\s*(\d+)/iu',
            '/(?:bon|tracking|dossier|charge)\s*(?:n[°ºo.]?|#)?\s*[:#-]\s*([A-Za-z0-9_-]{2,})/iu',
        ];

        foreach ($specificPatterns as $pattern) {
            if (preg_match($pattern, $normalized, $m)) {
                $matchedSpan = $m[0];
                $rawRef = trim((string) $m[1]);
                if (ctype_digit($rawRef)) {
                    $specificNumeric = (int) $rawRef;
                } else {
                    $specificToken = $rawRef;
                }
                break;
            }
        }

        if ($isGlobal && ($specificNumeric !== null || $specificToken !== null)) {
            return [
                'ok' => false,
                'reason' => 'ambiguous_charge_scope',
                'message' => $this->clarifyScopeMessage($lang),
            ];
        }

        if ($isGlobal) {
            $remaining = preg_replace($globalPattern, ' ', $normalized) ?? $normalized;

            return [
                'ok' => true,
                'charge' => null,
                'remaining_text' => trim($remaining),
            ];
        }

        if ($specificNumeric !== null) {
            $charge = Charge::query()->whereNull('deleted_at')->find($specificNumeric);
            if ($charge !== null) {
                $remaining = str_replace((string) $matchedSpan, ' ', $normalized);

                return [
                    'ok' => true,
                    'charge' => $charge,
                    'remaining_text' => trim($remaining),
                ];
            }

            // Fallback: exact tracking number match across active charges (preserving leading zeros)
            $trackingRef = preg_match('/(\d+)$/', (string) $matchedSpan, $tm) ? $tm[1] : (string) $specificNumeric;
            $trackingMatches = $this->findActiveChargesByTracking($trackingRef);
            if (count($trackingMatches) === 1) {
                $remaining = str_replace((string) $matchedSpan, ' ', $normalized);

                return [
                    'ok' => true,
                    'charge' => $trackingMatches[0],
                    'remaining_text' => trim($remaining),
                ];
            }

            if (count($trackingMatches) > 1) {
                $ids = implode(', ', array_map(static fn (Charge $c): string => '#' . $c->id, $trackingMatches));

                return [
                    'ok' => false,
                    'reason' => 'ambiguous_charge_tracking',
                    'message' => $this->clarifyMultipleChargesMessage((string) $specificNumeric, $ids, $lang),
                ];
            }

            return [
                'ok' => false,
                'reason' => 'charge_not_found',
                'message' => $this->chargeNotFoundMessage((string) $specificNumeric, $lang),
            ];
        }

        if ($specificToken !== null) {
            $trackingMatches = $this->findActiveChargesByTracking($specificToken);
            if (count($trackingMatches) === 1) {
                $remaining = str_replace((string) $matchedSpan, ' ', $normalized);

                return [
                    'ok' => true,
                    'charge' => $trackingMatches[0],
                    'remaining_text' => trim($remaining),
                ];
            }
            if (count($trackingMatches) > 1) {
                $ids = implode(', ', array_map(static fn (Charge $c): string => '#' . $c->id, $trackingMatches));

                return [
                    'ok' => false,
                    'reason' => 'ambiguous_charge_tracking',
                    'message' => $this->clarifyMultipleChargesMessage($specificToken, $ids, $lang),
                ];
            }

            return [
                'ok' => false,
                'reason' => 'charge_not_found',
                'message' => $this->chargeNotFoundMessage($specificToken, $lang),
            ];
        }

        return [
            'ok' => false,
            'reason' => 'missing_charge_scope',
            'message' => $this->clarifyScopeMessage($lang),
        ];
    }

    /**
     * @return array<int, Charge>
     */
    private function findActiveChargesByTracking(string $needle): array
    {
        $cleanNeedle = mb_strtolower(trim($needle), 'UTF-8');
        if ($cleanNeedle === '') {
            return [];
        }

        $candidates = Charge::query()
            ->whereNull('deleted_at')
            ->whereNotNull('reception_tracking_number')
            ->orderByDesc('id')
            ->get();

        $matches = [];
        foreach ($candidates as $charge) {
            $arr = is_array($charge->reception_tracking_number) ? $charge->reception_tracking_number : [];
            foreach ($arr as $entry) {
                if (mb_strtolower(trim((string) $entry), 'UTF-8') === $cleanNeedle) {
                    $matches[] = $charge;
                    break;
                }
            }
            if (count($matches) >= 5) {
                break;
            }
        }

        return $matches;
    }

    /**
     * @return array{ok: bool, metric?: string, unit?: string, multiplier?: float, reason?: string, message?: string}
     */
    private function extractMetricAndUnit(string $text, string $lang): array
    {
        $hasKg = (bool) preg_match('/(?:\b(?:kg|kgs|kilo|kilos|kilogram|kilograms|kilogramme|kilogrammes|poids|weight)\b|كيلوغرام|كيلو|كلغ|وزن)/iu', $text);
        $hasTonnes = (bool) preg_match('/(?:\b(?:ton|tons|tonne|tonnes|tonelada|toneladas)\b|\d+(?:[.,]\d+)?\s*t(?:\b|\s|$)|طن|طون|أطنان)/iu', $text);
        $hasWeight = $hasKg || $hasTonnes;

        $hasExplicitTtc = (bool) preg_match('/(?:\b(?:ttc|t\.t\.c|tout[\s-]+compris|toutes[\s-]+taxes[\s-]+comprises|avec[\s-]+tva|con[\s-]+iva|todo[\s-]+incluido)\b|شامل\s+الضريبة|مع\s+الضريبة|باحتساب\s+الضريبة)/iu', $text);
        $hasExplicitHt = (bool) preg_match('/(?:\b(?:ht|h\.t|hors[\s-]+taxe|hors[\s-]+taxes|sans[\s-]+tva|sin[\s-]+iva)\b|قبل\s+الضريبة|بدون\s+ضريبة|دون\s+ضريبة)/iu', $text);
        $hasPriceWord = (bool) preg_match('/(?:\b(?:dh|dhs|mad|dirham|dirhams|prix|price|montant|amount|precio|importe)\b|درهم|دراهم|دهم|سعر|ثمن|مبلغ)/iu', $text);
        $hasPrice = $hasPriceWord || $hasExplicitTtc || $hasExplicitHt;

        if ($hasWeight && $hasPrice) {
            return [
                'ok' => false,
                'reason' => 'ambiguous_metric',
                'message' => $this->clarifyMetricConflictMessage($lang),
            ];
        }

        if ($hasKg && $hasTonnes) {
            return [
                'ok' => false,
                'reason' => 'ambiguous_weight_unit',
                'message' => $this->clarifyMetricMissingMessage($lang),
            ];
        }

        if ($hasExplicitHt && $hasExplicitTtc) {
            return [
                'ok' => false,
                'reason' => 'ambiguous_ht_ttc',
                'message' => $this->clarifyHtTtcMessage($lang),
            ];
        }

        if ($hasWeight) {
            return [
                'ok' => true,
                'metric' => ChargeReminder::METRIC_WEIGHT,
                'unit' => 'kg',
                'multiplier' => $hasTonnes ? 1000.0 : 1.0,
            ];
        }

        if ($hasExplicitTtc) {
            return [
                'ok' => true,
                'metric' => ChargeReminder::METRIC_PRICE_TTC,
                'unit' => 'MAD',
                'multiplier' => 1.0,
            ];
        }

        if ($hasPrice) {
            return [
                'ok' => true,
                'metric' => ChargeReminder::METRIC_PRICE_HT,
                'unit' => 'MAD',
                'multiplier' => 1.0,
            ];
        }

        return [
            'ok' => false,
            'reason' => 'missing_metric',
            'message' => $this->clarifyMetricMissingMessage($lang),
        ];
    }

    /**
     * @return array{ok: bool, value?: float, reason?: string, message?: string}
     */
    private function extractThresholdValue(string $text, float $multiplier, string $lang): array
    {
        // Match signed numbers with comma/space thousand separators or decimals
        preg_match_all('/-?\d{1,3}(?:,\d{3})+(?:\.\d+)?|-?\d+(?:[ \x{00A0}]\d{3})*(?:[.,]\d+)?/u', $text, $matches);
        $rawTokens = $matches[0] ?? [];

        $numbers = [];
        foreach ($rawTokens as $raw) {
            $parsed = $this->parseNumericToken((string) $raw);
            if ($parsed !== null) {
                $numbers[] = $parsed;
            }
        }

        if (empty($numbers)) {
            return [
                'ok' => false,
                'reason' => 'missing_threshold',
                'message' => $this->clarifyThresholdMessage($lang),
            ];
        }

        $uniqueNumbers = [];
        foreach ($numbers as $val) {
            $key = number_format($val, 4, '.', '');
            $uniqueNumbers[$key] = $val;
        }

        if (count($uniqueNumbers) > 1) {
            return [
                'ok' => false,
                'reason' => 'ambiguous_threshold',
                'message' => $this->clarifyMultipleThresholdsMessage($lang),
            ];
        }

        $baseValue = reset($uniqueNumbers);
        $threshold = round((float) $baseValue * $multiplier, 2);

        if ($threshold <= 0.0) {
            return [
                'ok' => false,
                'reason' => 'non_positive_threshold',
                'message' => $this->invalidThresholdMessage($lang),
            ];
        }

        return [
            'ok' => true,
            'value' => $threshold,
        ];
    }

    private function parseNumericToken(string $raw): ?float
    {
        $clean = trim(str_replace("\xC2\xA0", ' ', $raw));
        if ($clean === '') {
            return null;
        }

        // Remove space thousand separators (`50 000`)
        $clean = preg_replace('/(?<=\d)\s+(?=\d{3}\b)/', '', $clean) ?? $clean;
        $clean = str_replace(' ', '', $clean);

        // Comma thousands (`50,000` or `1,250,000.50`) vs decimal comma (`10,5` or `10,25`)
        if (preg_match('/^-?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $clean)) {
            $clean = str_replace(',', '', $clean);
        } elseif (preg_match('/^-?\d+,\d{1,2}$/', $clean)) {
            $clean = str_replace(',', '.', $clean);
        } elseif (str_contains($clean, ',') && !str_contains($clean, '.')) {
            $clean = str_replace(',', '', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    private function normalizeText(string $text): string
    {
        $arabicDigits = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $asciiDigits  = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $out = str_replace($arabicDigits, $asciiDigits, $text);
        $out = str_replace(['٫', '٬', '،'], ['.', ',', ' '], $out);
        $out = preg_replace('/\s+/u', ' ', trim($out)) ?? trim($out);

        return $out;
    }

    private function detectLanguage(string $text): string
    {
        if (preg_match('/\p{Arabic}/u', $text)) {
            return 'ar';
        }

        $lower = mb_strtolower($text, 'UTF-8');

        if (preg_match('/\b(av[ií]same|recu[eé]rdame|recordatorio|recordatorios|cuando|supera|alcanza|cualquier|carga|cargas|cancelar|mis|tonelada|toneladas|peso|confirmar)\b/iu', $lower)) {
            return 'es';
        }

        if (preg_match('/[àâçéèêëîïôùûüÿœ]|(?:\b(?:préviens|previens|rappelle|rappel|rappels|quand|dépasse|depasse|atteint|toute|n\'importe|annuler|mes|oui|d\'accord|valider|hors|tout\s+compris|tonne|tonnes|poids|montant|dirham|dirhams)\b)/iu', $lower)) {
            return 'fr';
        }

        return 'en';
    }

    private function hasReminderCue(string $normalized): bool
    {
        return (bool) preg_match(
            '/(?:فكرني|فكّرني|ذكرني|ذكّرني|نبهني|نبّهني|صيفط\s*ليا|صيفطلي|علمني|أعلمني|تذكير|إشعار|اشعار|تنبيه|\b(?:remind\s+me|remind|reminder|alert\s+me|notify\s+me|rappelle-moi|rappelle\s+moi|rappel|préviens-moi|previens-moi|préviens|previens|alerte-moi|alerte\s+moi|avise-moi|notifie-moi|av[ií]same|recu[eé]rdame|recordatorio|notif[ií]came)\b)/iu',
            $normalized
        );
    }

    private function hasChargeCue(string $normalized): bool
    {
        return (bool) preg_match(
            '/(?:الشارج|شارج|الشحنة|شحنة|الشحنات|\b(?:charge|charges|carga|cargas)\b)/iu',
            $normalized
        );
    }

    private function looksLikeLegacyAggregateTrigger(string $normalized): bool
    {
        $hasAggregateCue = (bool) preg_match(
            '/\b(?:trigger|triggers|watcher|watchers|déclencheur|déclencheurs|daily|monthly|yearly|quotidien|quotidienne|mensuel|mensuelle|annuel|annuelle|par\s+jour|par\s+mois|this\s+month|this\s+year|sum\(|count\(|avg\()\b/iu',
            $normalized
        );

        if (!$hasAggregateCue) {
            return false;
        }

        // If user explicitly names a specific charge ID or "any charge" / reminder words, treat as Stage 8A reminder
        $hasSpecificChargeId = (bool) preg_match('/(?:charges?|الشارج|شارج|الشحنة|شحنة|cargas?)\s*(?:n[°ºo.]?|num[eé]ro|رقم|#)?\s*[:#-]?\s*\d+/iu', $normalized);
        $hasGlobalReminderPhrase = (bool) preg_match('/(?:any\s+charge|n\'importe\s+quelle\s+charge|toute\s+charge|cualquier\s+carga|أي\s*شارج|اي\s*شارج)/iu', $normalized);
        $hasStrongReminderVerb = (bool) preg_match('/(?:فكرني|ذكرني|نبهني|صيفط\s*ليا|rappelle-moi|préviens-moi|previens-moi|remind\s+me|recu[eé]rdame)/iu', $normalized);

        return !$hasSpecificChargeId && !$hasGlobalReminderPhrase && !$hasStrongReminderVerb;
    }

    private function matchesListRemindersIntent(string $normalized): bool
    {
        return (bool) preg_match(
            '/(?:تذكيراتي|وريني\s+التذكيرات|اعرض\s+التذكيرات|عرض\s+التذكيرات|شنو\s+التذكيرات|التذكيرات\s+ديالي|\b(?:list\s+(?:all\s+|my\s+)?(?:charge\s+)?reminders?|show\s+(?:all\s+|my\s+)?(?:charge\s+)?reminders?|view\s+my\s+(?:charge\s+)?reminders?|my\s+(?:charge\s+)?reminders?|liste[r]?\s+(?:tous\s+)?(?:mes\s+)?rappels?|voir\s+mes\s+rappels?|afficher\s+mes\s+rappels?|mes\s+rappels(?:\s+de\s+charges?)?|mis\s+recordatorios|ver\s+mis\s+recordatorios|listar\s+mis\s+recordatorios)\b)/iu',
            $normalized
        );
    }

    private function matchesCancelReminderIntent(string $normalized): bool
    {
        $hasCancelVerb = (bool) preg_match(
            '/(?:إلغاء|الغاء|حيد|لغي|ألغ|الغِ|امسح|مسح|\b(?:cancel|delete|remove|stop|annuler|annule|supprimer|supprime|désactiver|desactiver|cancelar|eliminar|anular)\b)/iu',
            $normalized
        );
        $hasReminderNoun = (bool) preg_match(
            '/(?:التذكير|تذكير|\b(?:reminder|reminders|rappel|rappels|recordatorio|recordatorios)\b)/iu',
            $normalized
        );

        return $hasCancelVerb && $hasReminderNoun;
    }

    private function isConfirmationPhrase(string $normalized): bool
    {
        $clean = mb_strtolower(trim($normalized, " \t\n\r\0\x0B.!?,;:؟،\""), 'UTF-8');
        if (in_array($clean, self::CONFIRM_EXACT_TOKENS, true)) {
            return true;
        }

        return (bool) preg_match('/^(?:oui|yes|ok|d\'accord|je\s+confirme|confirmer|valider|confirm|sí|si|نعم|اييه|واخا|موافق|أكيد)\b/iu', $clean)
            && mb_strlen($clean, 'UTF-8') <= 32
            && !$this->hasChargeCue($clean);
    }

    private function isRejectionPhrase(string $normalized): bool
    {
        $clean = mb_strtolower(trim($normalized, " \t\n\r\0\x0B.!?,;:؟،\""), 'UTF-8');
        if (in_array($clean, self::REJECT_EXACT_TOKENS, true)) {
            return true;
        }

        return (bool) preg_match('/^(?:non|no|annuler|annule|cancel|cancelar|لا|بلاش)\b/iu', $clean)
            && mb_strlen($clean, 'UTF-8') <= 24
            && !$this->hasChargeCue($clean);
    }

    private function looksLikeClarificationReply(string $normalized): bool
    {
        if (mb_strlen($normalized, 'UTF-8') > 120) {
            return false;
        }

        return (bool) preg_match(
            '/(?:\d|\b(?:kg|kilo|tonne|tonnes|ton|tons|dh|mad|ttc|ht|any|toute|charge|cualquier)\b|كيلو|طن|درهم|شارج|أي|شامل)/iu',
            $normalized
        );
    }

    private function conversationScopeKey(?AiConversation $conversation): string
    {
        return $conversation ? 'conv_' . $conversation->id : 'incognito';
    }

    private function proposalCacheKey(int $userId, string $uuid): string
    {
        return "charge_reminder_proposal:{$userId}:{$uuid}";
    }

    private function latestProposalPointerKey(int $userId, string $convKey): string
    {
        return "charge_reminder_latest:{$userId}:{$convKey}";
    }

    private function clarificationCacheKey(int $userId, string $convKey): string
    {
        return "charge_reminder_clarify:{$userId}:{$convKey}";
    }

    private function storeProposal(int $userId, string $convKey, array $proposal): void
    {
        $expiresAt = now()->addMinutes(self::PROPOSAL_TTL_MINUTES);
        Cache::put($this->proposalCacheKey($userId, (string) $proposal['proposal_uuid']), $proposal, $expiresAt);
        Cache::put($this->latestProposalPointerKey($userId, $convKey), (string) $proposal['proposal_uuid'], $expiresAt);
    }

    private function findOpenProposalContext(User $user, ?AiConversation $conversation, ?AiMessage $replyTo): ?array
    {
        $candidateUuid = null;

        if ($replyTo !== null && (int) $replyTo->user_id === (int) $user->id && is_array($replyTo->action_payload)) {
            if (($replyTo->action_payload['kind'] ?? null) === 'charge_reminder_proposal') {
                $candidateUuid = trim((string) ($replyTo->action_payload['proposal_uuid'] ?? ''));
            }
        }

        if ($candidateUuid === null && $conversation !== null) {
            /** @var AiMessage|null $latestAssistant */
            $latestAssistant = $conversation->messages()
                ->where('user_id', $user->id)
                ->where('role', 'assistant')
                ->orderByDesc('id')
                ->first();

            if ($latestAssistant !== null && is_array($latestAssistant->action_payload)) {
                if (($latestAssistant->action_payload['kind'] ?? null) === 'charge_reminder_proposal') {
                    $candidateUuid = trim((string) ($latestAssistant->action_payload['proposal_uuid'] ?? ''));
                }
            }
        }

        if ($candidateUuid === null || $candidateUuid === '') {
            $convKey = $this->conversationScopeKey($conversation);
            $pointer = Cache::get($this->latestProposalPointerKey($user->id, $convKey));
            if (is_string($pointer) && $pointer !== '') {
                $candidateUuid = $pointer;
            }
        }

        if ($candidateUuid === null || $candidateUuid === '') {
            return null;
        }

        $proposal = Cache::get($this->proposalCacheKey($user->id, $candidateUuid));
        if (!is_array($proposal) || (int) ($proposal['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }

        if (($proposal['status'] ?? '') !== 'awaiting_confirmation') {
            return null;
        }

        return $proposal;
    }

    private function storeClarification(int $userId, string $convKey, array $data): void
    {
        Cache::put($this->clarificationCacheKey($userId, $convKey), $data, now()->addMinutes(self::CLARIFY_TTL_MINUTES));
    }

    private function clearClarification(int $userId, string $convKey): void
    {
        Cache::forget($this->clarificationCacheKey($userId, $convKey));
    }

    private function hasPendingClarification(User $user, ?AiConversation $conversation, ?AiMessage $replyTo): bool
    {
        return $this->getPendingClarification($user->id, $this->conversationScopeKey($conversation), $replyTo) !== null;
    }

    private function getPendingClarification(int $userId, string $convKey, ?AiMessage $replyTo): ?array
    {
        $cached = Cache::get($this->clarificationCacheKey($userId, $convKey));
        if (is_array($cached) && !empty($cached['prompt'])) {
            return $cached;
        }

        if ($replyTo !== null && (int) $replyTo->user_id === $userId && is_array($replyTo->action_payload)) {
            if (($replyTo->action_payload['kind'] ?? null) === 'charge_reminder_clarification') {
                return ['prompt' => '', 'language' => $replyTo->action_payload['language'] ?? 'en'];
            }
        }

        return null;
    }

    private function syncProposalInAiMessages(int $userId, string $proposalUuid, array $updatedProposal): void
    {
        try {
            $messages = AiMessage::query()
                ->where('user_id', $userId)
                ->where('role', 'assistant')
                ->whereNotNull('action_payload')
                ->orderByDesc('id')
                ->limit(25)
                ->get();

            foreach ($messages as $msg) {
                $payload = $msg->action_payload;
                if (is_array($payload)
                    && ($payload['kind'] ?? null) === 'charge_reminder_proposal'
                    && ($payload['proposal_uuid'] ?? null) === $proposalUuid
                ) {
                    $msg->action_payload = $updatedProposal;
                    $msg->save();
                    break;
                }
            }
        } catch (Throwable $e) {
            Log::warning('[ChargeReminderIntentService] Failed syncing AiMessage proposal state: ' . $e->getMessage());
        }
    }

    private function buildReminderRouteButtons(string $lang): array
    {
        $label = match ($lang) {
            'fr' => 'Ouvrir Mes rappels',
            'es' => 'Abrir Mis recordatorios',
            'ar' => 'فتح تذكيراتي',
            default => 'Open My Reminders',
        };

        return [[
            'type' => 'route_buttons',
            'title' => $this->myRemindersTitle($lang),
            'buttons' => [[
                'label' => $label,
                'route_path' => '/charges/list_charge?tab=reminders',
                'icon' => 'mdi-bell-ring-outline',
                'color' => '#42A5F5',
            ]],
        ]];
    }

    private function formatChargeLabel(Charge $charge, string $lang): string
    {
        $tracking = '';
        if (is_array($charge->reception_tracking_number) && !empty($charge->reception_tracking_number)) {
            $clean = array_values(array_filter(array_map('strval', $charge->reception_tracking_number)));
            if (!empty($clean)) {
                $tracking = ' (' . implode(', ', $clean) . ')';
            }
        }

        return match ($lang) {
            'ar' => "الشارج #{$charge->id}{$tracking}",
            'es' => "Carga #{$charge->id}{$tracking}",
            default => "Charge #{$charge->id}{$tracking}",
        };
    }

    private function globalScopeLabel(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Toutes les charges (global)',
            'es' => 'Cualquier carga (global)',
            'ar' => 'أي شارج (عام)',
            default => 'Any charge (global)',
        };
    }

    private function myRemindersTitle(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Mes rappels de charges',
            'es' => 'Mis recordatorios de cargas',
            'ar' => 'تذكيرات الشارج الخاصة بي',
            default => 'My Charge Reminders',
        };
    }

    private function metricLabel(string $metric, string $lang): string
    {
        return match ($metric) {
            ChargeReminder::METRIC_WEIGHT => match ($lang) {
                'fr' => 'Poids total (kg)',
                'es' => 'Peso total (kg)',
                'ar' => 'الوزن الإجمالي (كغ)',
                default => 'Total weight (kg)',
            },
            ChargeReminder::METRIC_PRICE_TTC => match ($lang) {
                'fr' => 'Montant TTC (MAD)',
                'es' => 'Importe TTC (MAD)',
                'ar' => 'المبلغ الإجمالي مع الضريبة (درهم TTC)',
                default => 'Total TTC (MAD)',
            },
            default => match ($lang) {
                'fr' => 'Montant HT (MAD)',
                'es' => 'Importe HT (MAD)',
                'ar' => 'المبلغ الإجمالي بدون ضريبة (درهم HT)',
                default => 'Total price HT (MAD)',
            },
        };
    }

    private function formatProposalConfirmationPrompt(array $proposal, bool $convertedFromTonnes): string
    {
        $lang = (string) ($proposal['language'] ?? 'en');
        $scope = (string) $proposal['charge_label'];
        $metric = (string) $proposal['metric_label'];
        $unit = (string) $proposal['unit'];
        $threshold = number_format((float) $proposal['threshold_value'], 2, '.', ' ');
        $owner = (string) $proposal['owner_name'];

        $note = $convertedFromTonnes
            ? match ($lang) {
                'fr' => "\n- Conversion : **{$threshold} kg**",
                'es' => "\n- Conversión: **{$threshold} kg**",
                'ar' => "\n- التحويل: **{$threshold} كغ**",
                default => "\n- Converted: **{$threshold} kg**",
            }
            : '';

        return match ($lang) {
            'fr' => "Résumé du rappel à confirmer :\n- **Portée** : {$scope}\n- **Métrique** : {$metric}\n- **Seuil** : >= **{$threshold} {$unit}**{$note}\n- **Propriétaire** : {$owner}\n\nConfirmez-vous la création de ce rappel ? Répondez **oui** ou cliquez sur **Confirmer et créer**.",
            'es' => "Resumen del recordatorio a confirmar:\n- **Alcance**: {$scope}\n- **Métrica**: {$metric}\n- **Umbral**: >= **{$threshold} {$unit}**{$note}\n- **Propietario**: {$owner}\n\n¿Confirma la creación de este recordatorio? Responda **sí** o haga clic en **Confirmar y crear**.",
            'ar' => "ملخص التذكير قبل التأكيد:\n- **النطاق**: {$scope}\n- **المؤشر**: {$metric}\n- **العتبة**: >= **{$threshold} {$unit}**{$note}\n- **المالك**: {$owner}\n\nواش كتأكد إنشاء هاد التذكير؟ جاوب بـ **نعم** ولا ضغط على زر **تأكيد وإنشاء**.",
            default => "Please confirm this charge reminder:\n- **Scope**: {$scope}\n- **Metric**: {$metric}\n- **Threshold**: >= **{$threshold} {$unit}**{$note}\n- **Owner**: {$owner}\n\nReply **confirm** / **yes** or click **Confirm & Create** below to save it.",
        };
    }

    private function formatCreatedMessage(array $reminder, array $proposal, string $lang): string
    {
        $id = (int) $reminder['id'];
        $scope = (string) ($proposal['charge_label'] ?? ($reminder['charge_id'] ? "#{$reminder['charge_id']}" : 'Global'));
        $threshold = number_format((float) $reminder['threshold_value'], 2, '.', ' ');
        $unit = (string) $reminder['unit'];

        return match ($lang) {
            'fr' => "Rappel **#{$id}** activé pour **{$scope}** (>= **{$threshold} {$unit}**).",
            'es' => "Recordatorio **#{$id}** activado para **{$scope}** (>= **{$threshold} {$unit}**).",
            'ar' => "تم تفعيل التذكير **#{$id}** لـ **{$scope}** (>= **{$threshold} {$unit}**).",
            default => "Charge reminder **#{$id}** is now active for **{$scope}** (>= **{$threshold} {$unit}**).",
        };
    }

    private function formatProposalCancelledMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Création du rappel annulée. Aucun rappel n’a été enregistré.',
            'es' => 'Creación del recordatorio cancelada. No se guardó ningún recordatorio.',
            'ar' => 'تم إلغاء إنشاء التذكير. ما تسجل والو.',
            default => 'Reminder creation cancelled. Nothing was saved.',
        };
    }

    private function formatListSummaryMessage(array $reminders, string $lang): string
    {
        $count = count($reminders);
        if ($count === 0) {
            return match ($lang) {
                'fr' => 'Vous n’avez aucun rappel de charge actif ou déclenché.',
                'es' => 'No tienes recordatorios de carga activos ni activados.',
                'ar' => 'ما عندك حتى تذكير نشط أو مفعل حالياً.',
                default => 'You currently have no active or triggered charge reminders.',
            };
        }

        return match ($lang) {
            'fr' => "Voici vos **{$count}** rappel(s) de charge (actifs et déclenchés) :",
            'es' => "Aquí tiene sus **{$count}** recordatorio(s) de carga (activos y activados):",
            'ar' => "ها هما التذكيرات ديالك (**{$count}**):",
            default => "Here are your **{$count}** active and triggered charge reminder(s):",
        };
    }

    private function formatReminderNotFoundMessage(int $id, string $lang): string
    {
        return match ($lang) {
            'fr' => "Aucun rappel actif ou accessible trouvé avec l’identifiant #{$id}.",
            'es' => "No se encontró ningún recordatorio accesible con el ID #{$id}.",
            'ar' => "ما لقيناش تذكير ديالك برقم #{$id}.",
            default => "No accessible charge reminder was found with ID #{$id}.",
        };
    }

    private function formatNoActiveForChargeMessage(int $chargeId, string $lang): string
    {
        return match ($lang) {
            'fr' => "Vous n’avez aucun rappel actif pour la charge #{$chargeId}.",
            'es' => "No tiene ningún recordatorio activo para la carga #{$chargeId}.",
            'ar' => "ما عندك حتى تذكير نشط للشارج رقم #{$chargeId}.",
            default => "You have no active reminders for charge #{$chargeId}.",
        };
    }

    private function formatMultipleToCancelMessage(int $chargeId, string $idsList, string $lang): string
    {
        return match ($lang) {
            'fr' => "Plusieurs rappels actifs existent pour la charge #{$chargeId} ({$idsList}). Précisez l’identifiant à annuler (ex. « annuler rappel #N »).",
            'es' => "Existen varios recordatorios activos para la carga #{$chargeId} ({$idsList}). Indique el ID a cancelar.",
            'ar' => "كاينين بزاف ديال التذكيرات النشطة للشارج #{$chargeId} ({$idsList}). حدد رقم التذكير لي بغيتي تلغي.",
            default => "Multiple active reminders exist for charge #{$chargeId} ({$idsList}). Please specify which ID to cancel (e.g. \"cancel reminder #N\").",
        };
    }

    private function formatAskReminderIdToCancelMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Quel rappel souhaitez-vous annuler ? Précisez son numéro (ex. « annuler rappel #3 ») ou le numéro de charge.',
            'es' => '¿Qué recordatorio desea cancelar? Indique su ID (p. ej. "cancelar recordatorio #3") o el número de carga.',
            'ar' => 'إينا تذكير بغيتي تلغي؟ عطيني رقم التذكير (مثلا: إلغاء التذكير 3) أو رقم الشارج.',
            default => 'Which reminder would you like to cancel? Specify its ID (e.g. "cancel reminder #3") or charge number.',
        };
    }

    private function formatAlreadyTriggeredMessage(int $id, string $lang): string
    {
        return match ($lang) {
            'fr' => "Le rappel #{$id} a déjà été déclenché et ne peut pas être annulé.",
            'es' => "El recordatorio #{$id} ya se activó y no se puede cancelar.",
            'ar' => "التذكير #{$id} راه تفعل قبل وما يمكنش يتلغى.",
            default => "Reminder #{$id} has already been triggered and cannot be cancelled.",
        };
    }

    private function formatCancelledSuccessMessage(array $reminder, string $lang): string
    {
        $id = (int) $reminder['id'];

        return match ($lang) {
            'fr' => "Le rappel **#{$id}** a été annulé.",
            'es' => "El recordatorio **#{$id}** ha sido cancelado.",
            'ar' => "تم إلغاء التذكير **#{$id}** بنجاح.",
            default => "Charge reminder **#{$id}** has been cancelled.",
        };
    }

    private function clarifyScopeMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Pour quelle charge souhaitez-vous créer ce rappel ? Indiquez un numéro de charge précis (ex. « charge 45 ») ou précisez « toute charge » / « n’importe quelle charge ».',
            'es' => '¿Para qué carga desea crear este recordatorio? Indique un número de carga específico o "cualquier carga".',
            'ar' => 'على إينا شارج بغيتي هاد التذكير؟ حدد رقم الشارج (مثلا: الشارج رقم 12) ولا قول « أي شارج ».',
            default => 'Which charge should this reminder watch? Please specify a charge number (e.g. "charge 12") or say "any charge".',
        };
    }

    private function chargeNotFoundMessage(string $ref, string $lang): string
    {
        return match ($lang) {
            'fr' => "La charge « {$ref} » est introuvable ou supprimée. Veuillez préciser un numéro de charge actif valide.",
            'es' => "No se encontró la carga « {$ref} » o fue eliminada. Indique un número de carga activo válido.",
            'ar' => "ما لقيناش الشارج رقم « {$ref} » (ولا ممسوح). عطيني رقم شارج صحيح وموجود.",
            default => "Charge \"{$ref}\" was not found or has been deleted. Please clarify a valid active charge ID.",
        };
    }

    private function clarifyMultipleChargesMessage(string $ref, string $ids, string $lang): string
    {
        return match ($lang) {
            'fr' => "Plusieurs charges correspondent à « {$ref} » ({$ids}). Veuillez préciser l’ID exact de la charge.",
            'es' => "Varias cargas coinciden con « {$ref} » ({$ids}). Indique el ID exacto de la carga.",
            'ar' => "كاينين بزاف ديال الشارجات بهاد المرجع « {$ref} » ({$ids}). حدد رقم ID بالضبط.",
            default => "Multiple charges match \"{$ref}\" ({$ids}). Please specify the exact charge ID.",
        };
    }

    private function clarifyMetricConflictMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Votre demande contient à la fois un poids et un montant. Veuillez choisir une seule métrique : poids (`kg` / `tonnes`), montant HT (`MAD HT`) ou montant TTC (`MAD TTC`).',
            'es' => 'Su solicitud mezcla peso e importe. Indique una sola métrica: peso (`kg` / `toneladas`), importe HT (`MAD HT`) o importe TTC (`MAD TTC`).',
            'ar' => 'الطلب فيه الوزن والمبلغ بجوج. عافاك اختار حاجة وحدة: الوزن (`كيلو` / `طن`)، المبلغ HT (`درهم HT`) ولا المبلغ TTC (`درهم TTC`).',
            default => 'Your request mentions both weight and price. Please clarify one metric: weight (`kg` / `tons`), HT price (`MAD HT`), or TTC price (`MAD TTC`).',
        };
    }

    private function clarifyHtTtcMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Souhaitez-vous surveiller le montant **HT** (`total_price`) ou **TTC** (`total_ttc`) ?',
            'es' => '¿Desea vigilar el importe **HT** (`total_price`) o **TTC** (`total_ttc`)?',
            'ar' => 'واش بغيتي التذكير على المبلغ **HT** (بدون ضريبة) ولا **TTC** (شامل الضريبة)؟',
            default => 'Should the reminder monitor the **HT** (`total_price`) or **TTC** (`total_ttc`) amount?',
        };
    }

    private function clarifyMetricMissingMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Quelle unité/métrique souhaitez-vous surveiller : poids (**kg** / **tonnes**), montant **DH HT**, ou montant **DH TTC** ?',
            'es' => '¿Qué unidad/métrica desea vigilar: peso (**kg** / **toneladas**), importe **MAD HT** o **MAD TTC**?',
            'ar' => 'شنو الوحدة لي بغيتي تراقب: الوزن (**كيلو** / **طن**)، المبلغ **درهم HT**، ولا **درهم TTC**؟',
            default => 'Please specify the unit/metric to watch: weight (**kg** / **tons**), **MAD HT**, or **MAD TTC**.',
        };
    }

    private function clarifyThresholdMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Quel seuil numérique (> 0) souhaitez-vous définir pour ce rappel ?',
            'es' => '¿Qué umbral numérico (> 0) desea establecer para este recordatorio?',
            'ar' => 'شنو هو الحد/العتبة الرقمية (> 0) لي بغيتي تحدد لهاد التذكير؟',
            default => 'What numeric threshold (> 0) should trigger this reminder?',
        };
    }

    private function clarifyMultipleThresholdsMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Plusieurs valeurs numériques de seuil ont été détectées. Veuillez indiquer un seul seuil clair (> 0).',
            'es' => 'Se detectaron varios valores de umbral. Indique un único umbral claro (> 0).',
            'ar' => 'كاينين بزاف ديال الأرقام فـ الطلب. حدد قيمة واحدة واضحة (> 0).',
            default => 'Multiple threshold values were detected. Please specify one clear numeric threshold (> 0).',
        };
    }

    private function invalidThresholdMessage(string $lang): string
    {
        return match ($lang) {
            'fr' => 'Le seuil du rappel doit être strictement supérieur à 0.',
            'es' => 'El umbral del recordatorio debe ser estrictamente mayor que 0.',
            'ar' => 'العتبة خاصها تكون أكبر من 0.',
            default => 'Reminder threshold must be greater than 0.',
        };
    }

    /**
     * Assert fresh active user holds explicit `charges.view` AND explicit AI chat access
     * (`ai.chat.view` or `ai_prompt.view`), with zero Super Admin bypass.
     *
     * @throws AuthorizationException
     */
    private function assertChatAndChargesPermission(User $user): User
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
