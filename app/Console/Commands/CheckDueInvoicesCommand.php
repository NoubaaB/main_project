<?php

namespace App\Console\Commands;

use App\Services\InvoiceSettlementService;
use Illuminate\Console\Command;

class CheckDueInvoicesCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'invoices:check-due-settlements
                            {--no-broadcast : Skip real-time WebSocket and WebPush broadcasts}
                            {--dry-run : Preview due/overdue invoices without writing notifications or broadcasting}';

    /**
     * The console command description.
     */
    protected $description = 'Check supplier and client invoices for due or overdue settlements and sync notifications';

    /**
     * Execute the console command.
     */
    public function handle(InvoiceSettlementService $settlementService): int
    {
        if ($this->option('dry-run')) {
            $preview = $settlementService->getDueAlertsSummary(null);
            $summary = $preview['summary'];
            $result = [
                'created_count' => 0,
                'resolved_count' => 0,
                'summary' => $summary,
            ];
            $this->info('Due invoice settlement dry-run check completed (no notifications written).');
        } else {
            $broadcast = !$this->option('no-broadcast');
            $result = $settlementService->syncDueNotifications($broadcast);
            $summary = $result['summary'];
            $this->info('Due invoice settlement check completed.');
        }
        $this->table(
            ['Metric', 'Value'],
            [
                ['Total Due/Overdue Invoices', $summary['total_count'] ?? 0],
                ['Supplier Invoices Due', $summary['supplier_count'] ?? 0],
                ['Supplier Total Remaining (MAD)', number_format((float) ($summary['supplier_total_remaining'] ?? 0), 2)],
                ['Client Invoices Due', $summary['client_count'] ?? 0],
                ['Client Total Remaining (MAD)', number_format((float) ($summary['client_total_remaining'] ?? 0), 2)],
                ['Notifications Created', $result['created_count'] ?? 0],
                ['Settled Notifications Resolved', $result['resolved_count'] ?? 0],
            ]
        );

        return Command::SUCCESS;
    }
}
