<?php

namespace App\Console\Commands;

use App\Models\AiProactiveRun;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use Illuminate\Console\Command;

class RunProactiveMonitorsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'ai:proactive-monitor
                            {--monitor=all : Monitor key (all, low_spare_parts, overdue_invoices, inventory_discrepancies)}
                            {--force : Bypass active alert cooldown window}
                            {--dry-run : Scan read-only without writing alerts}';

    /**
     * The console command description.
     */
    protected $description = 'Run read-only proactive ERP monitors and persist deduplicated alerts';

    /**
     * Execute the console command.
     */
    public function handle(AiProactiveMonitorService $monitorService): int
    {
        $monitor = (string) $this->option('monitor');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $gate = $monitorService->isRuntimeAllowed();
        $run = $monitorService->run(
            $monitor,
            AiProactiveRun::TRIGGER_SCHEDULED,
            null,
            $force,
            null,
            $dryRun
        );

        if (!$gate['allowed'] || $run->status === 'skipped_disabled') {
            $this->warn('Proactive AI monitoring is disabled: ' . ($gate['reason'] ?? 'skipped_disabled'));
            $this->line('0 ERP/alert mutations performed.');

            return self::SUCCESS;
        }

        if ($run->status === AiProactiveRun::STATUS_FAILED) {
            $this->error('Proactive monitor run failed: ' . ($run->error_message ?? 'Unknown error'));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Proactive monitor run [%s] completed (%s).',
            $run->monitor_key,
            $dryRun ? 'dry-run' : 'live'
        ));

        $this->table(
            ['Metric', 'Value'],
            [
                ['Run UUID', $run->run_uuid],
                ['Status', $run->status],
                ['Alerts Detected', $run->alerts_detected],
                ['Alerts Created', $run->alerts_created],
                ['Alerts Deduplicated', $run->alerts_deduplicated],
                ['Duration (ms)', $run->duration_ms ?? 0],
            ]
        );

        return self::SUCCESS;
    }
}
