<?php

namespace App\Jobs;

use App\Events\ModelChanged;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\Mutations\AiMutationExecutionService;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued execution job for Stage 4B bulk Spare Parts mutation proposals.
 */
class ExecuteAiMutationProposalJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    /**
     * @param array<string, mixed> $auditContext
     */
    public function __construct(
        public readonly int $proposalId,
        public readonly int $userId,
        public readonly array $auditContext = []
    ) {
        $this->onConnection((string) config('ai_mutations.queue_connection', 'database'));
        $this->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
    }

    public function handle(AiMutationExecutionService $executionService): void
    {
        /** @var AiMutationProposal|null $proposal */
        $proposal = AiMutationProposal::query()->find($this->proposalId);
        if (!$proposal) {
            return;
        }

        /** @var User|null $user */
        $user = User::withTrashed()->with('role')->find($this->userId);

        if (!$user || $user->trashed() || $user->is_active === false) {
            $executionService->handleWorkerJobFailure(
                $proposal,
                $user,
                'actor_unavailable',
                'Actor account is inactive, deleted, or unavailable before queued execution.',
                $this->auditContext,
                'execution_denied'
            );

            return;
        }

        $result = $executionService->executeQueuedProposal($user, $proposal, $this->auditContext);

        if (
            !empty($result['idempotent_replay'])
            || !empty($result['no_broadcast'])
            || ($result['code'] ?? null) === 'proposal_cancelled'
        ) {
            return;
        }

        $proposalPayload = is_array($result['proposal'] ?? null)
            ? $result['proposal']
            : ($proposal->fresh()?->toClientPayload(true) ?? []);

        $action = (string) ($proposalPayload['status'] ?? (!empty($result['executed']) ? 'executed' : 'failed'));

        try {
            $wirePayload = BroadcastPayloadHelper::compact('AiMutationProposal', $proposalPayload);
            broadcast(new ModelChanged(
                'AiMutationProposal',
                $action,
                (int) $proposal->id,
                $user->name,
                $wirePayload,
                $user->id,
                'ai.mutations.propose',
                ['App.Models.User.' . $user->id]
            ));
        } catch (Throwable $e) {
            Log::warning('[ExecuteAiMutationProposalJob] Broadcast failed: ' . $e->getMessage());
        }
    }

    public function failed(Throwable $exception): void
    {
        try {
            /** @var AiMutationProposal|null $proposal */
            $proposal = AiMutationProposal::query()->find($this->proposalId);
            if (!$proposal) {
                return;
            }

            /** @var User|null $user */
            $user = User::withTrashed()->with('role')->find($this->userId);

            app(AiMutationExecutionService::class)->handleWorkerJobFailure(
                $proposal,
                $user,
                'worker_job_failed',
                $exception->getMessage() ?: 'Queued mutation worker failed unexpectedly.',
                $this->auditContext,
                'execution_worker_failed'
            );
        } catch (Throwable $e) {
            Log::error('[ExecuteAiMutationProposalJob] Failed handler encountered an error: ' . $e->getMessage());
        }
    }
}
