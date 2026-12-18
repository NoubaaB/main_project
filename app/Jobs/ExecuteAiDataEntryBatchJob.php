<?php

namespace App\Jobs;

use App\Models\AiDataEntryBatch;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued chunked execution & resumable continuation job for the AI Data Entry Engine.
 */
class ExecuteAiDataEntryBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public int $timeout = 90;

    public bool $failOnTimeout = true;

    /**
     * @param array<string, mixed> $auditContext
     */
    public function __construct(
        public readonly int $batchId,
        public readonly ?int $proposalId,
        public readonly int $userId,
        public readonly array $auditContext = [],
        public readonly bool $isResume = false
    ) {
        $this->onConnection((string) config('ai_mutations.queue_connection', 'database'));
        $this->onQueue((string) config('ai_mutations.queue_name', 'ai-mutations'));
    }

    public function handle(AiDataEntryExecutionService $executionService): void
    {
        /** @var AiDataEntryBatch|null $batch */
        $batch = AiDataEntryBatch::query()->find($this->batchId);
        if (!$batch) {
            return;
        }

        /** @var AiMutationProposal|null $proposal */
        $proposal = $this->proposalId !== null
            ? AiMutationProposal::query()->find($this->proposalId)
            : ($batch->proposal_id ? AiMutationProposal::query()->find($batch->proposal_id) : null);

        /** @var User|null $user */
        $user = User::withTrashed()->with('role')->find($this->userId);

        if (!$user || $user->trashed() || $user->is_active === false) {
            $executionService->handleWorkerFailure(
                $batch,
                $proposal,
                $user,
                'actor_unavailable',
                'Actor account is inactive, deleted, or unavailable before queued data-entry batch execution.',
                $this->auditContext,
                'execution_denied'
            );

            return;
        }

        $executionService->executeQueuedBatch($user, $batch, $proposal, $this->auditContext, $this->isResume);
    }

    public function failed(Throwable $exception): void
    {
        try {
            /** @var AiDataEntryBatch|null $batch */
            $batch = AiDataEntryBatch::query()->find($this->batchId);
            if (!$batch) {
                return;
            }

            /** @var AiMutationProposal|null $proposal */
            $proposal = $this->proposalId !== null
                ? AiMutationProposal::query()->find($this->proposalId)
                : ($batch->proposal_id ? AiMutationProposal::query()->find($batch->proposal_id) : null);

            /** @var User|null $user */
            $user = User::withTrashed()->with('role')->find($this->userId);

            app(AiDataEntryExecutionService::class)->handleWorkerFailure(
                $batch,
                $proposal,
                $user,
                'worker_job_failed',
                $exception->getMessage() ?: 'Queued data-entry worker failed unexpectedly.',
                $this->auditContext,
                'execution_worker_failed'
            );
        } catch (Throwable $e) {
            Log::error('[ExecuteAiDataEntryBatchJob] Failed handler encountered an error: ' . $e->getMessage());
        }
    }
}
