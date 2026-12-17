<?php

namespace App\Jobs;

use App\Events\ModelChanged;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\Mutations\AiMutationExecutionService;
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
        /** @var User|null $user */
        $user = User::query()->with('role')->find($this->userId);

        if (!$proposal || !$user) {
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
            broadcast(new ModelChanged(
                'AiMutationProposal',
                $action,
                (int) $proposal->id,
                $user->name,
                $proposalPayload,
                $user->id,
                'ai.mutations.propose',
                ['App.Models.User.' . $user->id]
            ));
        } catch (Throwable $e) {
            Log::warning('[ExecuteAiMutationProposalJob] Broadcast failed: ' . $e->getMessage());
        }
    }
}
