<?php

namespace App\Console\Commands;

use App\Services\Ai\AiTriggerEvaluatorService;
use Illuminate\Console\Command;

class EvaluateAiTriggersCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'ai:evaluate-triggers';

    /**
     * The console command description.
     */
    protected $description = 'Evaluate all active AI metric triggers and dispatch real-time notifications when thresholds match';

    /**
     * Execute the console command.
     */
    public function handle(AiTriggerEvaluatorService $evaluator): int
    {
        $summary = $evaluator->evaluateAllActive();

        $this->info(sprintf(
            'Evaluated %d active AI trigger(s): %d matched, %d notification(s) dispatched.',
            $summary['evaluated'],
            $summary['matched'],
            $summary['notified']
        ));

        return self::SUCCESS;
    }
}
