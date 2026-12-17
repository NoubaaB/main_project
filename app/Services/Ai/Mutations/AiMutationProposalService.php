<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

        $ttlMinutes = $isBulk
            ? max(1, (int) config('ai_mutations.bulk_proposal_ttl_minutes', 30))
            : max(1, (int) config('ai_mutations.proposal_ttl_minutes', 10));

        $expiresAt = isset($input['expires_at'])
            ? Carbon::parse((string) $input['expires_at'])->utc()->setMicrosecond(0)
            : now()->utc()->addMinutes($ttlMinutes)->setMicrosecond(0);

        $highImpactThreshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $requiresChallenge = $riskLevel === AiMutationProposal::RISK_HIGH
            || $isBulk
            || $targetCount > $highImpactThreshold;

        $challengePhrase = null;
        $challengePhraseHash = null;
        if ($requiresChallenge) {
            $challengePhrase = $this->generateChallengePhrase();
            $challengePhraseHash = hash('sha256', $challengePhrase);
        }

        $user->loadMissing('role');

        $proposal = new AiMutationProposal([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $user->role?->name ? Str::limit((string) $user->role->name, 100, '') : null,
            'conversation_id' => isset($input['conversation_id']) ? (int) $input['conversation_id'] : null,
            'ai_message_id' => isset($input['ai_message_id']) ? (int) $input['ai_message_id'] : null,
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
            'executable' => false,
            'target_count' => $targetCount,
            'target_identifiers' => $targetIdentifiers,
            'target_versions' => is_array($input['target_versions'] ?? null) ? $input['target_versions'] : null,
            'normalized_payload' => is_array($input['normalized_payload'] ?? null) ? $input['normalized_payload'] : [],
            'preview_summary' => null,
            'required_permissions' => $requiredPermissions,
            'requires_challenge' => $requiresChallenge,
            'challenge_phrase' => $challengePhrase,
            'challenge_phrase_hash' => $challengePhraseHash,
            'idempotency_key' => $idempotencyKey,
            'expires_at' => $expiresAt,
        ]);

        $proposal->proposal_hash = $proposal->computeCanonicalHash();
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
                'executable' => false,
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

        $p->status = AiMutationProposal::STATUS_VALIDATED;
        $p->executable = false;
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
            'result_summary' => ['ok' => true, 'status' => $p->status, 'executable' => false],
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
            throw new HttpException(409, 'Proposal hash integrity check failed.', null, [], 409);
        }

        $sanitizedPreview = $this->logger->sanitizeArguments(array_merge([
            'stage' => config('ai_mutations.stage', '4a_foundation_non_executable'),
            'executable' => false,
            'operation_type' => $p->operation_type,
            'target_count' => $p->target_count,
        ], $previewData));

        $p->preview_summary = $sanitizedPreview;
        $p->status = AiMutationProposal::STATUS_PREVIEWED;
        $p->executable = false;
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
            throw new HttpException(409, 'Proposal hash integrity check failed.', null, [], 409);
        }

        $p->status = AiMutationProposal::STATUS_AWAITING_CONFIRMATION;
        $p->executable = false;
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
                'executable' => false,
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

        if (!$this->guard->isKillSwitchEnabled()) {
            $audit = $this->auditService->record('kill_switch_blocked', $user, [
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
                'error_message' => 'AI mutations kill switch is disabled; pending confirmation blocked.',
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        if ((int) $p->user_id !== (int) $user->id) {
            $audit = $this->auditService->record('confirmation_denied', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'permission_granted' => false,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'result_status' => 'denied',
                'error_message' => 'Cross-user confirmation attempt blocked.',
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

        if ($p->status !== AiMutationProposal::STATUS_AWAITING_CONFIRMATION) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => $p->status === AiMutationProposal::STATUS_EXPIRED ? 'proposal_expired' : 'invalid_status',
                'executable' => false,
                'executed' => false,
                'message' => "Proposal cannot be confirmed from status '{$p->status}'.",
            ];
        }

        if ($p->isExpired()) {
            $expiredAudit = $this->expireProposal($p, $user, $request);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'proposal_expired',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $expiredAudit->audit_ref,
                'message' => 'Proposal confirmation window has expired.',
                'proposal' => $p->fresh()->toClientPayload(),
            ];
        }

        $suppliedHash = trim((string) ($confirmationInput['proposal_hash'] ?? ''));
        if (!$p->verifyIntegrity() || $suppliedHash === '' || !hash_equals((string) $p->proposal_hash, $suppliedHash)) {
            $audit = $this->auditService->record('hash_mismatch', $user, [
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
                'result_status' => 'conflict',
                'error_message' => 'Supplied proposal_hash did not match canonical server proposal_hash.',
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 409,
                'code' => 'hash_mismatch',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => 'Proposal hash mismatch or integrity check failed.',
            ];
        }

        $permCheck = $this->guard->canConfirm($user, $p);
        if (!$permCheck['allowed']) {
            $audit = $this->auditService->record('confirmation_denied', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'agent_run_id' => $p->agent_run_id,
                'idempotency_key' => $p->idempotency_key,
                'permissions_checked' => $permCheck['checked_permissions'],
                'permission_granted' => false,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'target_count' => $p->target_count,
                'result_status' => 'denied',
                'error_message' => $permCheck['reason'],
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 403,
                'code' => $permCheck['code'] ?? 'confirmation_denied',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'missing_permissions' => $permCheck['missing_permissions'] ?? [],
                'message' => $permCheck['reason'] ?? 'Missing confirmation permissions.',
            ];
        }

        $acknowledged = filter_var(
            $confirmationInput['acknowledged'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) === true;

        $challengeOk = true;
        if ($p->requires_challenge) {
            $suppliedChallenge = trim((string) ($confirmationInput['challenge_phrase'] ?? ''));
            $expectedChallengeHash = (string) ($p->challenge_phrase_hash ?? '');
            if (
                $suppliedChallenge === ''
                || $expectedChallengeHash === ''
                || !hash_equals($expectedChallengeHash, hash('sha256', $suppliedChallenge))
            ) {
                $challengeOk = false;
            }
        }

        if (!$acknowledged || !$challengeOk) {
            $reason = !$acknowledged
                ? 'Explicit acknowledgment checkbox is required before confirmation.'
                : 'Challenge phrase verification failed.';

            $audit = $this->auditService->record('challenge_failed', $user, [
                'proposal_id' => $p->id,
                'proposal_uuid' => $p->uuid,
                'proposal_hash' => $p->proposal_hash,
                'agent_run_id' => $p->agent_run_id,
                'idempotency_key' => $p->idempotency_key,
                'permissions_checked' => $permCheck['checked_permissions'],
                'permission_granted' => true,
                'module_key' => $p->module_key,
                'action_name' => $p->action_name,
                'domain_service' => $p->domain_service,
                'target_count' => $p->target_count,
                'result_status' => 'validation_failed',
                'error_message' => $reason,
                'request' => $request,
            ]);

            return [
                'ok' => false,
                'status' => 422,
                'code' => 'challenge_failed',
                'executable' => false,
                'executed' => false,
                'audit_ref' => $audit->audit_ref,
                'message' => $reason,
            ];
        }

        $acknowledgmentText = isset($confirmationInput['acknowledgment_text'])
            && trim((string) $confirmationInput['acknowledgment_text']) !== ''
            ? Str::limit(trim((string) $confirmationInput['acknowledgment_text']), 255, '')
            : null;

        /** @var array{proposal: AiMutationProposal, audit_ref: string}|array{conflict: true} $txResult */
        $txResult = DB::transaction(function () use ($p, $user, $permCheck, $acknowledgmentText, $request): array {
            /** @var AiMutationProposal|null $locked */
            $locked = AiMutationProposal::query()
                ->whereKey($p->id)
                ->lockForUpdate()
                ->first();

            if (!$locked || $locked->status !== AiMutationProposal::STATUS_AWAITING_CONFIRMATION) {
                return ['conflict' => true];
            }

            $now = now()->utc()->setMicrosecond(0);
            $locked->status = AiMutationProposal::STATUS_CONFIRMED;
            $locked->executable = false;
            $locked->confirmed_at = $now;
            $locked->acknowledged_at = $now;
            $locked->challenge_phrase = null;
            if ($acknowledgmentText !== null) {
                $locked->acknowledgment_text = $acknowledgmentText;
            }
            $locked->save();

            $audit = $this->auditService->record('proposal_confirmed_non_executable', $user, [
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
                'result_status' => 'confirmed_non_executable',
                'result_summary' => [
                    'ok' => true,
                    'status' => AiMutationProposal::STATUS_CONFIRMED,
                    'executable' => false,
                    'executed' => false,
                    'stage' => config('ai_mutations.stage', '4a_foundation_non_executable'),
                ],
                'request' => $request,
            ]);

            return [
                'proposal' => $locked->fresh(),
                'audit_ref' => $audit->audit_ref,
            ];
        });

        if (!empty($txResult['conflict'])) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'invalid_status',
                'executable' => false,
                'executed' => false,
                'message' => 'Proposal status changed concurrently and is no longer awaiting confirmation.',
            ];
        }

        /** @var AiMutationProposal $confirmed */
        $confirmed = $txResult['proposal'];

        return [
            'ok' => true,
            'status' => 200,
            'executable' => false,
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
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'executable' => false,
                'executed' => false,
                'message' => 'You do not own this proposal.',
            ];
        }

        $cancellable = [
            AiMutationProposal::STATUS_DRAFT,
            AiMutationProposal::STATUS_VALIDATED,
            AiMutationProposal::STATUS_PREVIEWED,
            AiMutationProposal::STATUS_AWAITING_CONFIRMATION,
        ];

        if (!in_array($p->status, $cancellable, true)) {
            return [
                'ok' => false,
                'status' => 409,
                'code' => 'invalid_status',
                'executable' => false,
                'executed' => false,
                'message' => "Proposal cannot be cancelled from status '{$p->status}'.",
            ];
        }

        $cleanReason = $reason !== null && trim($reason) !== ''
            ? Str::limit(trim($reason), 255, '')
            : null;

        $p->status = AiMutationProposal::STATUS_CANCELLED;
        $p->executable = false;
        $p->cancelled_at = now()->utc()->setMicrosecond(0);
        $p->cancellation_reason = $cleanReason;
        $p->challenge_phrase = null;
        $p->save();

        $audit = $this->auditService->record('proposal_cancelled', $user, [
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
            'executable' => false,
            'executed' => false,
            'audit_ref' => $audit->audit_ref,
            'proposal' => $p->fresh()->toClientPayload(),
        ];
    }

    /**
     * Stage 4A execution stub: ALWAYS blocks execution, audits `execution_blocked_stage_4a`,
     * and NEVER touches business records.
     *
     * @return array<string, mixed>
     */
    public function attemptExecute(User $user, AiMutationProposal $p, ?Request $request = null): array
    {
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
                'stage' => config('ai_mutations.stage', '4a_foundation_non_executable'),
            ],
            'error_message' => 'Stage 4A is a non-executable safety foundation. Execution is disabled until Phase 4B+.',
            'request' => $request,
        ]);

        return [
            'ok' => false,
            'status' => 403,
            'code' => 'execution_blocked_stage_4a',
            'executable' => false,
            'executed' => false,
            'audit_ref' => $audit->audit_ref,
            'message' => 'Stage 4A is a non-executable safety foundation. Execution is disabled until Phase 4B+.',
        ];
    }

    /**
     * Transition an expired awaiting_confirmation (or earlier) proposal to `expired` and log audit.
     */
    public function expireProposal(AiMutationProposal $p, User $user, ?Request $request = null): \App\Models\AiMutationAuditLog
    {
        $p->status = AiMutationProposal::STATUS_EXPIRED;
        $p->executable = false;
        $p->challenge_phrase = null;
        $p->save();

        return $this->auditService->record('confirmation_expired', $user, [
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
