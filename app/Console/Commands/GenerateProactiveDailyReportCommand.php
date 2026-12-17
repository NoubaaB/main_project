<?php

namespace App\Console\Commands;

use App\Services\Ai\Proactive\AiProactiveMonitorService;
use App\Services\Ai\Proactive\AiProactiveReportService;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GenerateProactiveDailyReportCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'ai:proactive-daily-report
                            {--date= : Target report date (YYYY-MM-DD, defaults to today)}
                            {--force : Regenerate even if a daily report already exists for the date}';

    /**
     * The console command description.
     */
    protected $description = 'Generate a read-only proactive daily ERP operations digest (no email delivery unless enabled)';

    /**
     * Execute the console command.
     */
    public function handle(
        AiProactiveMonitorService $monitorService,
        AiProactiveReportService $reportService
    ): int {
        $date = $this->option('date') ? (string) $this->option('date') : null;
        $force = (bool) $this->option('force');

        $gate = $monitorService->isDailyReportAllowed();
        if (!$gate['allowed']) {
            try {
                $reportService->generateDailySummary(null, $date, $force);
            } catch (HttpException) {
                // Expected skipped_disabled audit run recorded by service
            }

            $this->warn('Proactive daily report generation is disabled: ' . $gate['reason']);
            $this->line('0 ERP/alert/report mutations performed.');

            return self::SUCCESS;
        }

        $report = $reportService->generateDailySummary(null, $date, $force);

        $this->info("Daily proactive report generated: {$report->title}");
        $this->table(
            ['Field', 'Value'],
            [
                ['Report UUID', $report->report_uuid],
                ['Date', $report->report_date?->format('Y-m-d') ?? ''],
                ['Generated Via', $report->generated_via],
                ['Email Status', $report->email_status],
                ['Sections', implode(', ', array_keys((array) $report->sections))],
            ]
        );

        return self::SUCCESS;
    }
}
