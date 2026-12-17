<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiConversation;
use App\Models\AiDataEntryBatch;
use App\Models\AiMessage;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Support\TransactionAfterCommit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Lifecycle state-machine service for Stage 4A non-executable AI mutation proposals.
 *
 * State flow:
 *   draft -> validated -> previewed -> awaiting_confirmation -> confirmed (non-executable)
 *   (or -> expired / cancelled)
 */
class AiMutationProposalService
{
    private AiToolExecutionLogger $logger;

    public function __construct(
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService,
        ?AiToolExecutionLogger $logger = null
    ) {
        $this->logger = $logger ?? app(AiToolExecutionLogger::class);
    }

    /**
     * Create a new proposal in `draft` state.
     *
     * @param array<string, mixed> $input
     */
    public function createDraft(User $user, array $input, ?Request $request = null): AiMutationProposal
    {
        $operationType = strtolower(trim((string) ($input['operation_type'] ?? 'update')));
        $moduleKey = Str::limit(trim((string) ($input['module_key'] ?? '')), 80, '');
        $actionName = Str::limit(trim((string) ($input['action_name'] ?? '')), 80, '');
        $domainService = Str::limit(trim((string) ($input['domain_service'] ?? '')), 160, '');

        $this->assertOperationNotProhibited($operationType, $user, [
            'module_key' => $moduleKey,
            'action_name' => $actionName,
            'domain_service' => $domainService,
            'request' => $request,
        ]);

        if (!$this->guard->isKillSwitchEnabled()) {
            $this->auditService->record('kill_switch_blocked', $user, [
                'module_key' => $moduleKey,
                'action_name' => $actionName,
                'domain_service' => $domainService,
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch.',
                'request' => $request,
            ]);

            throw new HttpException(423, 'AI mutations are disabled by the global kill switch.', null, [], 423);
        }

        $targetIdentifiers = array_values((array) ($input['target_identifiers'] ?? []));
        $targetCount = array_key_exists('target_count', $input)
            ? max(0, (int) $input['target_count'])
            : count($targetIdentifiers);
        $isBulk = (bool) ($input['is_bulk'] ?? ($targetCount > 1));
        $riskLevel = $this->normalizeRiskLevel((string) ($input['risk_level'] ?? AiMutationProposal::RISK_MEDIUM));
        $requiredPermissions = $this->normalizeStringList((array) ($input['required_permissions'] ?? []));

        $permCheck = $this->guard->canPropose($user, [
            'operation_type' => $operationType,
            'target_count' => $targetCount,
            'is_bulk' => $isBulk,
            'risk_level' => $riskLevel,
            'required_permissions' => $requiredPermissions,
        ]);

        if (!$permCheck['allowed']) {
            if ($permCheck['code'] === 'kill_switch_disabled') {
                $this->auditService->record('kill_switch_blocked', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => $domainService,
                    'permissions_checked' => $permCheck['checked_permissions'],
                    'permission_granted' => false,
                    'result_status' => 'blocked',
                    'error_message' => $permCheck['reason'],
                    'request' => $request,
                ]);
                throw new HttpException(423, (string) $permCheck['reason'], null, [], 423);
            }

            if ($permCheck['code'] === 'prohibited_operation_blocked') {
                $this->auditService->record('prohibited_operation_blocked', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => $domainService,
                    'permission_granted' => false,
                    'result_status' => 'blocked',
                    'error_message' => $permCheck['reason'],
                    'request' => $request,
                ]);
                throw new InvalidArgumentException((string) $permCheck['reason']);
            }

            $this->auditService->record('proposal_denied', $user, [
                'module_key' => $moduleKey,
                'action_name' => $actionName,
                'domain_service' => $domainService,
                'permissions_checked' => $permCheck['checked_permissions'],
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => $permCheck['reason'],
                'request' => $request,
            ]);

            throw new HttpException(403, (string) ($permCheck['reason'] ?? 'Missing required mutation permissions.'), null, [], 403);
        }

        if ($moduleKey === '' || $actionName === '' || $domainService === '') {
            throw new InvalidArgumentException('Proposal requires module_key, action_name, and domain_service.');
        }

        $idempotencyKey = isset($input['idempotency_key']) && trim((string) $input['idempotency_key']) !== ''
            ? Str::limit(trim((string) $input['idempotency_key']), 100, '')
            : null;

        if ($idempotencyKey !== null) {
            $duplicate = AiMutationProposal::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->exists();
            if ($duplicate) {
                throw new InvalidArgumentException("Duplicate proposal idempotency_key '{$idempotencyKey}'.");
            }
        }

        $conversationId = isset($input['conversation_id']) && trim((string) $input['conversation_id']) !== ''
            ? (int) $input['conversation_id']
            : null;
        $aiMessageId = isset($input['ai_message_id']) && trim((string) $input['ai_message_id']) !== ''
            ? (int) $input['ai_message_id']
            : null;

        if ($conversationId !== null) {
            $ownsConversation = AiConversation::query()
                ->whereKey($conversationId)
                ->where('user_id', $user->id)
                ->exists();

            if (!$ownsConversation) {
                $this->auditService->record('proposal_denied', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => $domainService,
                    'permission_granted' => false,
                    'result_status' => 'denied',
                    'error_message' => 'Conversation does not belong to the authenticated user.',
                    'request' => $request,
                ]);
                throw new HttpException(403, 'Conversation does not belong to the authenticated user.', null, [], 403);
            }
        }

        if ($aiMessageId !== null) {
            /** @var AiMessage|null $msg */
            $msg = AiMessage::query()->with('conversation')->find($aiMessageId);
            $validMessage = $msg !== null
                && $msg->conversation !== null
                && (int) $msg->conversation->user_id === (int) $user->id
                && ($conversationId === null || (int) $msg->conversation_id === $conversationId);

            if (!$validMessage) {
                $this->auditService->record('proposal_denied', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => $domainService,
                    'permission_granted' => false,
                    'result_status' => 'denied',
                    'error_message' => 'Message does not belong to the authenticated user.',
                    'request' => $request,
                ]);
                throw new HttpException(403, 'Message does not belong to the authenticated user.', null, [], 403);
            }
        }

        $ttlMinutes = $isBulk
            ? max(1, (int) config('ai_mutations.bulk_proposal_ttl_minutes', 30))
            : max(1, (int) config('ai_mutations.proposal_ttl_minutes', 10));

        $maxExpiresAt = now()->utc()->addMinutes($ttlMinutes)->setMicrosecond(0);
        $rawExpiresAt = $input['expires_at'] ?? null;
        if ($rawExpiresAt !== null && (!is_string($rawExpiresAt) || trim($rawExpiresAt) !== '')) {
            try {
                $parsed = Carbon::parse($rawExpiresAt)->utc()->setMicrosecond(0);
            } catch (Throwable) {
                throw new InvalidArgumentException('Invalid expires_at timestamp.');
            }
            $expiresAt = $parsed->gt($maxExpiresAt) ? $maxExpiresAt : $parsed;
        } else {
            $expiresAt = $maxExpiresAt;
        }

        $highImpactThreshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $requiresChallenge = $riskLevel === AiMutationProposal::RISK_HIGH
            || $isBulk
            || $targetCount > $highImpactThreshold;

        $permFingerprint = $this->guard->computePermissionFingerprint($user);

        $executable = (bool) ($input['executable'] ?? false)
            && AiMutationCatalogRegistry::isAllowlistedProposal($moduleKey, $actionName, $domainService);

        $proposal = new AiMutationProposal([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $user->role?->name ? Str::limit((string) $user->role->name, 100, '') : null,
            'conversation_id' => $conversationId,
            'ai_message_id' => $aiMessageId,
            'agent_run_id' => isset($input['agent_run_id']) && trim((string) $input['agent_run_id']) !== ''
                ? Str::limit(trim((string) $input['agent_run_id']), 36, '')
                : null,
            'module_key' => $moduleKey,
            'action_name' => $actionName,
            'operation_type' => Str::limit($operationType, 32, ''),
            'domain_service' => $domainService,
            'risk_level' => $riskLevel,
            'is_bulk' => $isBulk,
            'atomicity_mode' => Str::limit(trim((string) ($input['atomicity_mode'] ?? 'all_or_nothing')), 24, ''),
            'duplicate_policy' => Str::limit(trim((string) ($input['duplicate_policy'] ?? 'reject')), 16, ''),
            'status' => AiMutationProposal::STATUS_DRAFT,
            'executable' => $executable,
            'target_count' => $targetCount,
            'target_identifiers' => $targetIdentifiers,
            'target_versions' => is_array($input['target_versions'] ?? null) ? $input['target_versions'] : null,
            'normalized_payload' => is_array($input['normalized_payload'] ?? null) ? $input['normalized_payload'] : [],
            'preview_summary' => null,
            'required_permissions' => $requiredPermissions,
            'requires_challenge' => $requiresChallenge,
            'challenge_phrase' => null,
            'challenge_phrase_hash' => null,
            'idempotency_key' => $idempotencyKey,
            'expires_at' => $expiresAt,
        ]);

        $proposal->proposal_hash = $proposal->computeCanonicalHash();

        if ($requiresChallenge) {
            $challengePhrase = $this->generateChallengePhrase();
            $proposal->challenge_phrase = $challengePhrase;
            $proposal->challenge_phrase_hash = $proposal->computeBoundChallengeHash($challengePhrase, $permFingerprint);
        }

        $proposal->save();

        $this->auditService->record('proposal_draft_created', $user, [
            'proposal_id' => $proposal->id,
            'proposal_uuid' => $proposal->uuid,
            'proposal_hash' => $proposal->proposal_hash,
            'agent_run_id' => $proposal->agent_run_id,
            'idempotency_key' => $proposal->idempotency_key,
            'permissions_checked' => $permCheck['checked_permissions'],
            'permission_granted' => true,
            'module_key' => $proposal->module_key,
            'action_name' => $proposal->action_name,
            'domain_service' => $proposal->domain_service,
            'target_count' => $proposal->target_count,
            'after_snapshot' => $proposal->normalized_payload,
            'result_status' => 'ok',
            'result_summary' => [
                'ok' => true,
                'status' => $proposal->status,
                'executable' => $executable,
                'requires_challenge' => $proposal->requires_challenge,
            ],
            'request' => $request,
        ]);

        return $proposal->fresh();
    }

    /**
     * Transition a proposal from `draft` -> `validated`.
     */
    public function validateProposal(AiMutationProposal $p, User $user, ?Request $request = null): AiMutationProposal
    {
        $this->assertOperationNotProhibited((string) $p->operation_type, $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'request' => $request,
        ]);

        $this->assertOwnedBy($p, $user);

        if ($p->status !== AiMutationProposal::STATUS_DRAFT) {
            throw new LogicException("Proposal '{$p->uuid}' must be in draft status to validate (current: {$p->status}).");
        }

        if ($p->isExpired()) {
            $this->expireProposal($p, $user, $request);
            throw new HttpException(409, 'Proposal has expired.', null, [], 409);
        }

        if (!$p->verifyIntegrity()) {
            $this->auditService->record('hash_mismatch', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'permission_granted' => false,
                'result_status' => 'conflict',
                'error_message' => 'Proposal integrity verification failed during validation.',
                'request' => $request,
            ]);
            throw new HttpException(409, 'Proposal hash integrity check failed.', null, [], 409);
        }

        $isExecutable = (bool) $p->executable;
        $p->status = AiMutationProposal::STATUS_VALIDATED;
        $p->validated_at = now()->utc()->setMicrosecond(0);
        $p->save();

        $this->auditService->record('proposal_validated', $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'agent_run_id' => $p->agent_run_id,
            'idempotency_key' => $p->idempotency_key,
            'permission_granted' => true,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'target_count' => $p->target_count,
            'result_status' => 'ok',
            'result_summary' => ['ok' => true, 'status' => $p->status, 'executable' => $isExecutable],
            'request' => $request,
        ]);

        return $p->fresh();
    }

    /**
     * Transition a proposal from `validated` -> `previewed` and attach dry-run preview summary.
     *
     * @param array<string, mixed> $previewData
     */
    public function buildPreview(
        AiMutationProposal $p,
        array $previewData,
        User $user,
        ?Request $request = null
    ): AiMutationProposal {
        $this->assertOperationNotProhibited((string) $p->operation_type, $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'request' => $request,
        ]);

        $this->assertOwnedBy($p, $user);

        if ($p->status !== AiMutationProposal::STATUS_VALIDATED) {
            throw new LogicException("Proposal '{$p->uuid}' must be in validated status to preview (current: {$p->status}).");
        }

        if ($p->isExpired()) {
            $this->expireProposal($p, $user, $request);
            throw new HttpException(409, 'Proposal has expired.', null, [], 409);
        }

        if (!$p->verifyIntegrity()) {
            $this->auditService->record('hash_mismatch', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'permission_granted' => false,
                'result_status' => 'conflict',
                'error_message' => 'Proposal integrity verification failed during preview.',
                'request' => $request,
            ]);
            throw new HttpException(409, 'Proposal hash integrity check failed.', null, [], 409);
        }

        $isExecutable = (bool) $p->executable;
        $sanitizedPreview = $this->logger->sanitizeArguments(array_merge([
            'stage' => config('ai_mutations.stage', '4b_spare_parts_pilot'),
            'executable' => $isExecutable,
            'operation_type' => $p->operation_type,
            'target_count' => $p->target_count,
        ], $previewData));

        if ($p->requires_challenge && $p->preview_summary !== null) {
            $newPhrase = $this->generateChallengePhrase();
            $p->challenge_phrase = $newPhrase;
            $p->challenge_phrase_hash = $p->computeBoundChallengeHash(
                $newPhrase,
                $this->guard->computePermissionFingerprint($user)
            );
        }

        $p->preview_summary = $sanitizedPreview;
        $p->status = AiMutationProposal::STATUS_PREVIEWED;
        $p->previewed_at = now()->utc()->setMicrosecond(0);
        $p->save();

        $this->auditService->record('proposal_previewed', $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'agent_run_id' => $p->agent_run_id,
            'idempotency_key' => $p->idempotency_key,
            'permission_granted' => true,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'target_count' => $p->target_count,
            'result_status' => 'ok',
            'result_summary' => $sanitizedPreview,
            'request' => $request,
        ]);

        return $p->fresh();
    }

    /**
     * Pre-confirmation re-preview helper that refreshes preview_summary, previewed_at,
     * and rotates the single-use bound challenge phrase when requires_challenge is true.
     *
     * @param array<string, mixed> $previewData
     */
    public function rePreview(
        AiMutationProposal $p,
        array $previewData,
        User $user,
        ?Request $request = null
    ): AiMutationProposal {
        $this->assertOperationNotProhibited((string) $p->operation_type, $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'request' => $request,
        ]);

        $this->assertOwnedBy($p, $user);

        if (!in_array($p->status, [AiMutationProposal::STATUS_PREVIEWED, AiMutationProposal::STATUS_AWAITING_CONFIRMATION], true)) {
            throw new LogicException("Proposal '{$p->uuid}' must be in previewed or awaiting_confirmation status to re-preview (current: {$p->status}).");
        }

        if ($p->isExpired()) {
            $this->expireProposal($p, $user, $request);
            throw new HttpException(409, 'Proposal has expired.', null, [], 409);
        }

        if (!$p->verifyIntegrity()) {
            $this->auditService->record('hash_mismatch', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'permission_granted' => false,
                'result_status' => 'conflict',
                'error_message' => 'Proposal integrity verification failed during re-preview.',
                'request' => $request,
            ]);
            throw new HttpException(409, 'Proposal hash integrity check failed.', null, [], 409);
        }

        $isExecutable = (bool) $p->executable;
        $sanitizedPreview = $this->logger->sanitizeArguments(array_merge([
            'stage' => config('ai_mutations.stage', '4b_spare_parts_pilot'),
            'executable' => $isExecutable,
            'operation_type' => $p->operation_type,
            'target_count' => $p->target_count,
        ], $previewData));

        $p->preview_summary = $sanitizedPreview;
        $p->previewed_at = now()->utc()->setMicrosecond(0);

        if ($p->requires_challenge) {
            $newPhrase = $this->generateChallengePhrase();
            $p->challenge_phrase = $newPhrase;
            $p->challenge_phrase_hash = $p->computeBoundChallengeHash(
                $newPhrase,
                $this->guard->computePermissionFingerprint($user)
            );
        }

        AiMutationProposal::allowingChallengeRotation(static fn () => $p->save());

        $this->auditService->record('proposal_previewed', $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'agent_run_id' => $p->agent_run_id,
            'idempotency_key' => $p->idempotency_key,
            'permission_granted' => true,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'target_count' => $p->target_count,
            'result_status' => 'ok',
            'result_summary' => $sanitizedPreview,
            'request' => $request,
        ]);

        return $p->fresh();
    }

    /**
     * Transition a proposal from `previewed` -> `awaiting_confirmation`.
     */
    public function markAwaitingConfirmation(
        AiMutationProposal $p,
        User $user,
        ?Request $request = null
    ): AiMutationProposal {
        $this->assertOperationNotProhibited((string) $p->operation_type, $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'request' => $request,
        ]);

        $this->assertOwnedBy($p, $user);

        if ($p->status !== AiMutationProposal::STATUS_PREVIEWED) {
            throw new LogicException("Proposal '{$p->uuid}' must be in previewed status to stage confirmation (current: {$p->status}).");
        }

        if ($p->isExpired()) {
            $this->expireProposal($p, $user, $request);
            throw new HttpException(409, 'Proposal has expired.', null, [], 409);
        }

        if (!$p->verifyIntegrity()) {
            $this->auditService->record('hash_mismatch', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'permission_granted' => false,
                'result_status' => 'conflict',
                'error_message' => 'Proposal integrity verification failed while staging confirmation.',
                'request' => $request,
            ]);
            throw new HttpException(409, 'Proposal hash integrity check failed.', null, [], 409);
        }

        $isExecutable = (bool) $p->executable;
        $p->status = AiMutationProposal::STATUS_AWAITING_CONFIRMATION;
        $p->save();

        $this->auditService->record('proposal_awaiting_confirmation', $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'agent_run_id' => $p->agent_run_id,
            'idempotency_key' => $p->idempotency_key,
            'permission_granted' => true,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'target_count' => $p->target_count,
            'result_status' => 'ok',
            'result_summary' => [
                'ok' => true,
                'status' => $p->status,
                'executable' => $isExecutable,
                'requires_challenge' => $p->requires_challenge,
            ],
            'request' => $request,
        ]);

        return $p->fresh();
    }

    /**
     * Convenience lifecycle helper: Draft -> Validated -> Previewed -> Awaiting Confirmation.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $previewData
     */
    public function proposeAndStage(
        User $user,
        array $input,
        array $previewData = [],
        ?Request $request = null
    ): AiMutationProposal {
        $proposal = $this->createDraft($user, $input, $request);
        $proposal = $this->validateProposal($proposal, $user, $request);
        $proposal = $this->buildPreview($proposal, $previewData, $user, $request);

        return $this->markAwaitingConfirmation($proposal, $user, $request);
    }

    /**
     * Confirm a staged proposal in Stage 4A (non-executable: never runs business mutations).
     *
     * @param array<string, mixed> $confirmationInput
     * @return array<string, mixed>
     */
    public function confirmProposal(
        User $user,
        AiMutationProposal $p,
        array $confirmationInput,
        ?Request $request = null
    ): array {
        $this->assertOperationNotProhibited((string) $p->operation_type, $user, [
            'proposal_id' => $p->id,
            'proposal_uuid' => $p->uuid,
            'proposal_hash' => $p->proposal_hash,
            'module_key' => $p->module_key,
            'action_name' => $p->action_name,
            'domain_service' => $p->domain_service,
            'request' => $request,
        ]);

        $suppliedHash = trim((string) ($confirmationInput['proposal_hash'] ?? ''));
        $acknowledged = filter_var(
            $confirmationInput['acknowledged'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) === true;
        $suppliedChallenge = trim((string) ($confirmationInput['challenge_phrase'] ?? ''));
        $acknowledgmentText = isset($confirmationInput['acknowledgment_text'])
            && trim((string) $confirmationInput['acknowledgment_text']) !== ''
            ? Str::limit(trim((string) $confirmationInput['acknowledgment_text']), 255, '')
            : null;

        /** @var array<string, mixed> $txResult */
        $txResult = DB::transaction(function () use (
            $p,
            $user,
            $suppliedHash,
            $acknowledged,
            $suppliedChallenge,
            $acknowledgmentText,
            $request
        ): array {
            /** @var AiMutationProposal|null $locked */
            $locked = AiMutationProposal::query()
                ->whereKey($p->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return [
                    'rejected' => true,
                    'status' => 404,
                    'code' => 'proposal_not_found',
                    'audit_event' => 'confirmation_rejected',
                    'result_status' => 'rejected',
                    'message' => 'Proposal not found.',
                    'error_message' => 'Proposal no longer exists.',
                    'proposal_snapshot' => $p,
                ];
            }

            // 1. Global kill switch
            if (!$this->guard->isKillSwitchEnabled()) {
                return [
                    'rejected' => true,
                    'status' => 423,
                    'code' => 'kill_switch_blocked',
                    'audit_event' => 'kill_switch_blocked',
                    'result_status' => 'blocked',
                    'message' => 'AI mutations are disabled by the global kill switch.',
                    'error_message' => 'AI mutations kill switch is disabled; pending confirmation blocked.',
                    'proposal_snapshot' => $locked,
                ];
            }

            // 2. Owner match
            if ((int) $locked->user_id !== (int) $user->id) {
                return [
                    'rejected' => true,
                    'status' => 403,
                    'code' => 'ownership_mismatch',
                    'audit_event' => 'confirmation_denied',
                    'result_status' => 'denied',
                    'message' => 'You do not own this proposal.',
                    'error_message' => 'Cross-user confirmation attempt blocked.',
                    'proposal_snapshot' => $locked,
                ];
            }

            // 3. Status must be awaiting_confirmation
            if ($locked->status !== AiMutationProposal::STATUS_AWAITING_CONFIRMATION) {
                $isAlreadyExpired = $locked->status === AiMutationProposal::STATUS_EXPIRED;

                return [
                    'rejected' => true,
                    'status' => 409,
                    'code' => $isAlreadyExpired ? 'proposal_expired' : 'invalid_status',
                    'audit_event' => $isAlreadyExpired ? 'confirmation_expired' : 'confirmation_rejected',
                    'result_status' => $isAlreadyExpired ? 'expired' : 'rejected',
                    'message' => "Proposal cannot be confirmed from status '{$locked->status}'.",
                    'error_message' => $isAlreadyExpired
                        ? 'Proposal already expired before confirmation.'
                        : "Proposal cannot be confirmed from status '{$locked->status}'.",
                    'proposal_snapshot' => $locked,
                    'include_proposal' => $isAlreadyExpired,
                ];
            }

            // 4. Expiry check (persist STATUS_EXPIRED + scrub challenge_phrase inside TX)
            if ($locked->isExpired()) {
                $locked->status = AiMutationProposal::STATUS_EXPIRED;
                $locked->challenge_phrase = null;
                $locked->save();

                return [
                    'rejected' => true,
                    'status' => 409,
                    'code' => 'proposal_expired',
                    'audit_event' => 'confirmation_expired',
                    'result_status' => 'expired',
                    'message' => 'Proposal confirmation window has expired.',
                    'error_message' => 'Proposal expired before confirmation completed.',
                    'proposal_snapshot' => $locked->fresh() ?? $locked,
                    'include_proposal' => true,
                ];
            }

            // 5. Canonical integrity & supplied proposal_hash check
            if (
                !$locked->verifyIntegrity()
                || $suppliedHash === ''
                || !hash_equals((string) $locked->proposal_hash, $suppliedHash)
            ) {
                return [
                    'rejected' => true,
                    'status' => 409,
                    'code' => 'hash_mismatch',
                    'audit_event' => 'hash_mismatch',
                    'result_status' => 'conflict',
                    'message' => 'Proposal hash mismatch or integrity check failed.',
                    'error_message' => 'Supplied proposal_hash did not match canonical server proposal_hash.',
                    'proposal_snapshot' => $locked,
                ];
            }

            // 6. Fresh DB permissions & guard check
            $permCheck = $this->guard->canConfirm($user, $locked);
            if (empty($permCheck['allowed'])) {
                $permCode = (string) ($permCheck['code'] ?? 'confirmation_denied');
                $auditEvent = match ($permCode) {
                    'kill_switch_disabled' => 'kill_switch_blocked',
                    'proposal_expired' => 'confirmation_expired',
                    'hash_mismatch' => 'hash_mismatch',
                    default => 'confirmation_denied',
                };
                $httpStatus = match ($permCode) {
                    'kill_switch_disabled' => 423,
                    'proposal_expired', 'hash_mismatch' => 409,
                    default => 403,
                };
                $outCode = $permCode === 'kill_switch_disabled' ? 'kill_switch_blocked' : $permCode;

                return [
                    'rejected' => true,
                    'status' => $httpStatus,
                    'code' => $outCode,
                    'audit_event' => $auditEvent,
                    'result_status' => $httpStatus === 423 ? 'blocked' : ($httpStatus === 409 ? 'conflict' : 'denied'),
                    'message' => (string) ($permCheck['reason'] ?? 'Missing confirmation permissions.'),
                    'error_message' => (string) ($permCheck['reason'] ?? 'Missing confirmation permissions.'),
                    'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                    'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                    'proposal_snapshot' => $locked,
                ];
            }

            // 7. Explicit acknowledgment checkbox
            if (!$acknowledged) {
                return [
                    'rejected' => true,
                    'status' => 422,
                    'code' => 'challenge_failed',
                    'audit_event' => 'challenge_failed',
                    'result_status' => 'validation_failed',
                    'permission_granted' => true,
                    'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                    'message' => 'Explicit acknowledgment checkbox is required before confirmation.',
                    'error_message' => 'Explicit acknowledgment checkbox is required before confirmation.',
                    'proposal_snapshot' => $locked,
                ];
            }

            // 8. Bound single-use challenge phrase verification
            if ($locked->requires_challenge) {
                $storedPhrase = $locked->challenge_phrase;
                $expectedChallengeHash = (string) ($locked->challenge_phrase_hash ?? '');

                if (
                    $storedPhrase === null
                    || trim((string) $storedPhrase) === ''
                    || $suppliedChallenge === ''
                    || $expectedChallengeHash === ''
                ) {
                    return [
                        'rejected' => true,
                        'status' => 422,
                        'code' => 'challenge_failed',
                        'audit_event' => 'challenge_failed',
                        'result_status' => 'validation_failed',
                        'permission_granted' => true,
                        'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                        'message' => 'Challenge phrase verification failed.',
                        'error_message' => 'Challenge phrase verification failed.',
                        'proposal_snapshot' => $locked,
                    ];
                }

                $permFingerprint = $this->guard->computePermissionFingerprint($user);
                $computedBoundHash = $locked->computeBoundChallengeHash($suppliedChallenge, $permFingerprint);

                if (!hash_equals($expectedChallengeHash, $computedBoundHash)) {
                    $phraseMatchesDb = hash_equals(trim((string) $storedPhrase), $suppliedChallenge);
                    $reason = $phraseMatchesDb
                        ? 'Challenge phrase matched, but proposal context or actor permissions changed since staging. Please re-stage or re-preview the proposal.'
                        : 'Challenge phrase verification failed.';

                    return [
                        'rejected' => true,
                        'status' => 422,
                        'code' => 'challenge_failed',
                        'audit_event' => 'challenge_failed',
                        'result_status' => 'validation_failed',
                        'permission_granted' => true,
                        'permissions_checked' => $permCheck['checked_permissions'] ?? [],
                        'message' => $reason,
                        'error_message' => $reason,
                        'proposal_snapshot' => $locked,
                    ];
                }
            }

            // Passed all checks inside lock: transition atomically and scrub challenge_phrase
            $now = now()->utc()->setMicrosecond(0);
            $isExecutable = (bool) $locked->executable;
            $locked->status = AiMutationProposal::STATUS_CONFIRMED;
            $locked->confirmed_at = $now;
            $locked->acknowledged_at = $now;
            $locked->challenge_phrase = null;
            if ($acknowledgmentText !== null) {
                $locked->acknowledgment_text = $acknowledgmentText;
            }
            $locked->save();

            $eventType = $isExecutable
                ? 'proposal_confirmed'
                : 'proposal_confirmed_non_executable';

            $audit = $this->auditService->record($eventType, $user, [
                'proposal_id' => $locked->id,
                'proposal_uuid' => $locked->uuid,
                'proposal_hash' => $locked->proposal_hash,
                'agent_run_id' => $locked->agent_run_id,
                'idempotency_key' => $locked->idempotency_key,
                'permissions_checked' => $permCheck['checked_permissions'],
                'permission_granted' => true,
                'module_key' => $locked->module_key,
                'action_name' => $locked->action_name,
                'domain_service' => $locked->domain_service,
                'target_count' => $locked->target_count,
                'before_snapshot' => $locked->preview_summary,
                'after_snapshot' => null,
                'result_status' => $isExecutable ? 'confirmed' : 'confirmed_non_executable',
                'result_summary' => [
                    'ok' => true,
                    'status' => AiMutationProposal::STATUS_CONFIRMED,
                    'executable' => $isExecutable,
                    'executed' => false,
                    'stage' => config('ai_mutations.stage', '4b_spare_parts_pilot'),
                ],
                'request' => $request,
            ]);

            return [
                'rejected' => false,
                'proposal' => $locked->fresh(),
                'audit_ref' => $audit->audit_ref,
                'executable' => $isExecutable,
            ];
        });

        if (!empty($txResult['rejected'])) {
            /** @var AiMutationProposal $snap */
            $snap = $txResult['proposal_snapshot'];

            $audit = $this->auditService->record((string) $txResult['audit_event'], $user, [
                'proposal_id' => $snap->id,
                'proposal_uuid' => $snap->uuid,
                'proposal_hash' => $snap->proposal_hash,
                'agent_run_id' => $snap->agent_run_id,
                'idempotency_key' => $snap->idempotency_key,
                'permissions_checked' => $txResult['permissions_checked'] ?? [],
                'permission_granted' => (bool) ($txResult['permission_granted'] ?? false),
                'module_key' => $snap->module_key,
                'action_name' => $snap->action_name,
                'domain_service' => $snap->domain_service,
                'target_count' => $snap->target_count,
                'result_status' => (string) ($txResult['result_status'] ?? 'rejected'),
                'error_message' => (string) ($txResult['error_message'] ?? $txResult['message']),
                'request' => $request,
            ]);

            $response = [
                'ok' => false,
                'status' => (int) $txResult['status'],
                'code' => (string) $txResult['code'],
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => (string) $txResult['message'],
            ];

            if (!empty($txResult['missing_permissions'])) {
                $response['missing_permissions'] = $txResult['missing_permissions'];
            }
            if (!empty($txResult['include_proposal'])) {
                $response['proposal'] = $snap->toClientPayload();
            }

            return $response;
        }

        /** @var AiMutationProposal $confirmed */
        $confirmed = $txResult['proposal'];
        $isExecutable = (bool) $confirmed->executable;

        return [
            'ok' => true,
            'status' => 200,
            'executable' => $isExecutable,
            'executed' => false,
            'audit_ref' => $txResult['audit_ref'],
            'proposal' => $confirmed->toClientPayload(),
        ];
    }

    /**
     * Cancel an active (non-confirmed) proposal.
     *
     * @return array<string, mixed>
     */
    public function cancelProposal(
        User $user,
        AiMutationProposal $p,
        ?string $reason = null,
        ?Request $request = null
    ): array {
        if ((int) $p->user_id !== (int) $user->id) {
            $audit = $this->auditService->record('cancellation_denied', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'agent_run_id' => $p->agent_run_id,
                'idempotency_key' => $p->idempotency_key,
                'permission_granted' => false,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'target_count' => $p->target_count,
                'result_status' => 'denied',
                'error_message' => 'Cross-user cancellation attempt blocked.',
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'You do not own this proposal.',
            ];
        }

        $cancellable = [
            AiMutationProposal::STATUS_DRAFT,
            AiMutationProposal::STATUS_VALIDATED,
            AiMutationProposal::STATUS_PREVIEWED,
            AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
            AiMutationProposal::STATUS_QUEUED,
        ];
        if ((string) $p->module_key === DataEntryMutationCatalog::MODULE_KEY) {
            $cancellable[] = AiMutationProposal::STATUS_EXECUTING;
        }

        $cleanReason = $reason !== null && trim($reason) !== ''
            ? Str::limit(trim($reason), 255, '')
            : null;

        $txResult = DB::transaction(function () use ($p, $cancellable, $cleanReason): array {
            /** @var AiMutationProposal|null $locked */
            $locked = AiMutationProposal::query()
                ->whereKey($p->id)
                ->lockForUpdate()
                ->first();

            $lockedCancellable = $cancellable;
            if (
                $locked
                && (string) $locked->module_key === DataEntryMutationCatalog::MODULE_KEY
                && !in_array(AiMutationProposal::STATUS_EXECUTING, $lockedCancellable, true)
            ) {
                $lockedCancellable[] = AiMutationProposal::STATUS_EXECUTING;
            }

            if (!$locked || !in_array($locked->status, $lockedCancellable, true)) {
                return [
                    'ok' => false,
                    'status' => $locked?->status ?? $p->status,
                    'snapshot' => $locked ?? $p,
                ];
            }

            $locked->status = AiMutationProposal::STATUS_CANCELLED;
            $locked->cancelled_at = now()->utc()->setMicrosecond(0);
            $locked->cancellation_reason = $cleanReason;
            $locked->challenge_phrase = null;
            $locked->save();

            /** @var AiDataEntryBatch|null $linkedBatch */
            $linkedBatch = AiDataEntryBatch::query()
                ->where('proposal_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($linkedBatch && !in_array($linkedBatch->status, [
                AiDataEntryBatch::STATUS_COMPLETED,
                AiDataEntryBatch::STATUS_ROLLED_BACK,
                AiDataEntryBatch::STATUS_CANCELLED,
            ], true)) {
                $linkedBatch->status = AiDataEntryBatch::STATUS_CANCELLED;
                if ($linkedBatch->finished_at === null) {
                    $linkedBatch->finished_at = now()->utc()->setMicrosecond(0);
                }
                $linkedBatch->save();
            }

            return [
                'ok' => true,
                'proposal' => $locked->fresh(),
            ];
        });

        if (empty($txResult['ok'])) {
            /** @var AiMutationProposal $snap */
            $snap = $txResult['snapshot'];
            $audit = $this->auditService->record('cancellation_rejected', $user, [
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
                'error_message' => "Proposal cannot be cancelled from status '{$txResult['status']}'.",
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'invalid_status',
                'executable' => (bool) $p->executable,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => "Proposal cannot be cancelled from status '{$txResult['status']}'.",
            ];
        }

        /** @var AiMutationProposal $cancelled */
        $cancelled = $txResult['proposal'];
        $cancelledUuid = (string) $cancelled->uuid;

        TransactionAfterCommit::run(null, static function () use ($cancelledUuid): void {
            Cache::put("ai_mutation_cancelled:{$cancelledUuid}", true, 3600);
        });

        $audit = $this->auditService->record('proposal_cancelled', $user, [
            'proposal_id' => $cancelled->id,
            'proposal_uuid' => $cancelled->uuid,
            'proposal_hash' => $cancelled->proposal_hash,
            'agent_run_id' => $cancelled->agent_run_id,
            'idempotency_key' => $cancelled->idempotency_key,
            'permission_granted' => true,
            'module_key' => $cancelled->module_key,
            'action_name' => $cancelled->action_name,
            'domain_service' => $cancelled->domain_service,
            'target_count' => $cancelled->target_count,
            'result_status' => 'cancelled',
            'result_summary' => [
                'ok' => true,
                'status' => AiMutationProposal::STATUS_CANCELLED,
                'reason' => $cleanReason,
            ],
            'request' => $request,
        ]);

        return [
            'ok' => true,
            'status' => 200,
            'executable' => (bool) $cancelled->executable,
            'executed' => false,
            'audit_ref' => $audit->audit_ref,
            'proposal' => $cancelled->toClientPayload(),
        ];
    }

    /**
     * Execute a confirmed proposal if executable & allowlisted (Stage 4B Spare Parts pilot);
     * otherwise preserve the strict Stage 4A 403 block.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function attemptExecute(
        User $user,
        AiMutationProposal $p,
        ?Request $request = null,
        array $options = []
    ): array {
        $isAllowlisted = (bool) $p->executable
            && AiMutationCatalogRegistry::isAllowlistedProposal(
                (string) $p->module_key,
                (string) $p->action_name,
                (string) $p->domain_service
            );

        if (!$isAllowlisted) {
            $audit = $this->auditService->record('execution_blocked_stage_4a', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'agent_run_id' => $p->agent_run_id,
                'idempotency_key' => $p->idempotency_key,
                'permission_granted' => false,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'target_count' => $p->target_count,
                'result_status' => 'blocked',
                'result_summary' => [
                    'ok' => false,
                    'code' => 'execution_blocked_stage_4a',
                    'executable' => false,
                    'executed' => false,
                    'stage' => config('ai_mutations.stage', '4b_spare_parts_pilot'),
                ],
                'error_message' => 'Stage 4A is a non-executable safety foundation. Execution is disabled for non-pilot modules.',
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => 'execution_blocked_stage_4a',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'Stage 4A is a non-executable safety foundation. Execution is disabled for this module/proposal.',
            ];
        }

        return app(AiMutationExecutionService::class)->execute($user, $p, $request, $options);
    }

    /**
     * Transition an expired awaiting_confirmation (or earlier/active) proposal to `expired` and log audit.
     */
    public function expireProposal(AiMutationProposal $p, User $user, ?Request $request = null): AiMutationAuditLog
    {
        $expirableStatuses = [
            AiMutationProposal::STATUS_DRAFT,
            AiMutationProposal::STATUS_VALIDATED,
            AiMutationProposal::STATUS_PREVIEWED,
            AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
            AiMutationProposal::STATUS_CONFIRMED,
            AiMutationProposal::STATUS_QUEUED,
        ];

        $txResult = DB::transaction(static function () use ($p, $expirableStatuses): array {
            /** @var AiMutationProposal|null $locked */
            $locked = AiMutationProposal::query()
                ->whereKey($p->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return [
                    'transitioned' => false,
                    'already_expired' => false,
                    'proposal' => $p,
                ];
            }

            if ($locked->status === AiMutationProposal::STATUS_EXPIRED) {
                return [
                    'transitioned' => false,
                    'already_expired' => true,
                    'proposal' => $locked,
                ];
            }

            if (
                !in_array($locked->status, $expirableStatuses, true)
                || ($locked->status === AiMutationProposal::STATUS_CONFIRMED && !$locked->executable)
            ) {
                return [
                    'transitioned' => false,
                    'already_expired' => false,
                    'proposal' => $locked,
                ];
            }

            $locked->status = AiMutationProposal::STATUS_EXPIRED;
            $locked->challenge_phrase = null;
            $locked->save();

            return [
                'transitioned' => true,
                'already_expired' => false,
                'proposal' => $locked->fresh() ?? $locked,
            ];
        });

        /** @var AiMutationProposal $proposal */
        $proposal = $txResult['proposal'];

        if (!empty($txResult['already_expired']) || empty($txResult['transitioned'])) {
            $existingAudit = AiMutationAuditLog::query()
                ->where('proposal_id', $proposal->id)
                ->whereIn('event_type', ['confirmation_expired', 'execution_expired'])
                ->orderByDesc('id')
                ->first();

            if ($existingAudit) {
                return $existingAudit;
            }
        }

        return $this->auditService->record('confirmation_expired', $user, [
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
            'result_status' => 'expired',
            'error_message' => 'Proposal expired before confirmation completed.',
            'request' => $request,
        ]);
    }

    /**
     * @param array<string, mixed> $auditContext
     */
    private function assertOperationNotProhibited(string $operationType, User $user, array $auditContext = []): void
    {
        if (!$this->guard->isProhibitedOperation($operationType)) {
            return;
        }

        $message = "Operation type '{$operationType}' is strictly prohibited in AI mutations.";
        $this->auditService->record('prohibited_operation_blocked', $user, array_merge($auditContext, [
            'permission_granted' => false,
            'result_status' => 'blocked',
            'error_message' => $message,
        ]));

        throw new InvalidArgumentException($message);
    }

    private function assertOwnedBy(AiMutationProposal $p, User $user): void
    {
        if ((int) $p->user_id !== (int) $user->id) {
            throw new HttpException(403, 'You do not own this proposal.', null, [], 403);
        }
    }

    private function normalizeRiskLevel(string $riskLevel): string
    {
        $clean = strtolower(trim($riskLevel));

        return in_array($clean, [
            AiMutationProposal::RISK_LOW,
            AiMutationProposal::RISK_MEDIUM,
            AiMutationProposal::RISK_HIGH,
        ], true) ? $clean : AiMutationProposal::RISK_MEDIUM;
    }

    /**
     * @param array<int|string, mixed> $items
     * @return array<int, string>
     */
    private function normalizeStringList(array $items): array
    {
        $clean = [];
        foreach ($items as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return array_values(array_unique($clean));
    }

    private function generateChallengePhrase(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $maxIndex = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }

        return 'CONFIRM-' . $code;
    }
}
