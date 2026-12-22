<?php

namespace App\Console\Commands;

use App\Services\Charges\ChargeReminderEvaluatorService;
use Illuminate\Console\Command;

class CheckChargeRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'charges:check-reminders';

    /**
     * The console command description.
     */
    protected $description = 'Deterministically evaluate all active one-shot charge reminders and dispatch threshold notifications';

    /**
     * Execute the console command.
     */
    public function handle(ChargeReminderEvaluatorService $evaluator): int
    {
        $summary = $evaluator->evaluateAllActive();

        $this->info(sprintf(
            'Evaluated %d active charge reminder(s): %d triggered, %d suppressed, %d skipped.',
            $summary['evaluated'],
            $summary['triggered'],
            $summary['suppressed'],
            $summary['skipped']
        ));
        $this->line((string) json_encode($summary, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
