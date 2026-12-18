<?php

namespace App\Jobs;

use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeCaptureService;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeEvaluationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Debounced Change Intelligence batch evaluation job (Stage 6).
 *
 * Uses an atomic per-batch cache lock + Cache::pull() so overlapping
 * debounced dispatches are idempotent and never double-evaluate the same batch.
 */
class EvaluateAiChangeBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 15, 30];

    public int $timeout = 30;

    public function __construct(
        public string $batchKey,
        public ?string $correlationId = null
    ) {}

    public function handle(AiChangeEvaluationService $evaluationService): void
    {
        if (!$evaluationService->isRuntimeAllowed()) {
            return;
        }

        $batch = $this->pullBatchAtomically();
        if (!is_array($batch) || empty($batch['events']) || !is_array($batch['events'])) {
            return;
        }

        $correlationId = is_string($batch['correlation_id'] ?? null)
            ? $batch['correlation_id']
            : $this->correlationId;

        $evaluationService->processBatch(
            $this->batchKey,
            $batch['events'],
            $correlationId,
            $batch
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pullBatchAtomically(): ?array
    {
        $cacheKey = AiChangeCaptureService::batchCacheKey($this->batchKey);
        $markerKey = AiChangeCaptureService::dispatchMarkerKey($this->batchKey);
        $lockKey = AiChangeCaptureService::batchLockKey($this->batchKey);

        $pull = static function () use ($cacheKey, $markerKey): ?array {
            $data = Cache::pull($cacheKey);
            Cache::forget($markerKey);

            return is_array($data) ? $data : null;
        };

        try {
            $lock = Cache::lock($lockKey, 15);
            if (method_exists($lock, 'block')) {
                return $lock->block(5, $pull);
            }
        } catch (Throwable) {
            // Fall through if cache driver does not support blocking locks
        }

        return $pull();
    }
}
