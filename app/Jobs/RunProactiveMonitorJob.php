<?php

namespace App\Jobs;

use App\Models\AiProactiveRun;
use App\Models\User;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued execution wrapper for read-only proactive ERP monitors.
 */
class RunProactiveMonitorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(
        public string $monitorKey = 'all',
        public string $triggerMode = AiProactiveRun::TRIGGER_SCHEDULED,
        public ?int $actorUserId = null,
        public bool $force = false,
        public ?string $sourceTable = null
    ) {}

    public function handle(AiProactiveMonitorService $monitorService): void
    {
        $gate = $this->triggerMode === AiProactiveRun::TRIGGER_EVENT
            ? $monitorService->isEventDrivenAllowed()
            : $monitorService->isRuntimeAllowed();

        if (!$gate['allowed']) {
            $monitorService->run(
                $this->monitorKey,
                $this->triggerMode,
                null,
                false,
                $this->sourceTable
            );

            return;
        }

        $actor = $this->actorUserId ? User::with('role')->find($this->actorUserId) : null;

        $monitorService->run(
            $this->monitorKey,
            $this->triggerMode,
            $actor,
            $this->force,
            $this->sourceTable
        );
    }
}
