<?php

namespace App\Console\Commands;

use App\Exceptions\AccountingValidationException;
use App\Services\Accounting\AccountingAutoPostingService;
use Illuminate\Console\Command;

/**
 * Idempotent Stage 8B accounting entry backfill command for an open fiscal year.
 *
 * Safeguard #11 & #15:
 * - Defaults to the current open fiscal year.
 * - Strictly blocks closed fiscal years (returns non-zero exit code, never mutates).
 * - Never posts from `Charge` directly (supplier invoice is source of truth).
 * - Idempotent: running twice creates zero duplicate entries.
 */
class BackfillAccountingEntriesCommand extends Command
{
    protected $signature = 'accounting:backfill-entries
        {--year= : Fiscal year (defaults to current open year)}
        {--opening : Also generate opening balance entries (AN) from prior year closing}
        {--dry-run : Preview counts without writing}';

    protected $description = 'Idempotently backfill deterministic CGNC accounting entries for an open fiscal year (invoices, payments, optional opening balances).';

    public function handle(AccountingAutoPostingService $autoPosting): int
    {
        $rawYear = $this->option('year');
        $year = ($rawYear !== null && $rawYear !== '') ? (int) $rawYear : (int) date('Y');

        if ($year < 2000 || $year > 2100) {
            $this->error("Exercice fiscal invalide : {$year} (attendu : 2000..2100).");
            return self::FAILURE;
        }

        $includeOpening = (bool) $this->option('opening');
        $dryRun = (bool) $this->option('dry-run');

        $modeLabel = $dryRun ? 'SIMULATION (--dry-run)' : 'EXÉCUTION';
        $this->info("Reprise comptable FEC — Exercice {$year} [{$modeLabel}] (À-Nouveaux: " . ($includeOpening ? 'oui' : 'non') . ')');

        try {
            $report = $autoPosting->backfillFiscalYear($year, null, [
                'include_opening_balances' => $includeOpening,
                'dry_run' => $dryRun,
            ]);
        } catch (AccountingValidationException $e) {
            $this->error($e->getMessage());
            foreach ($e->blockers() as $blocker) {
                $msg = is_array($blocker) ? ($blocker['message_fr'] ?? json_encode($blocker, JSON_UNESCAPED_UNICODE)) : (string) $blocker;
                $this->line("  - {$msg}");
            }
            return self::FAILURE;
        }

        $summaryPayload = [
            'fiscal_year' => (int) $report['fiscal_year'],
            'dry_run' => (bool) $report['dry_run'],
            'created_entries' => (int) $report['created_entries'],
            'skipped_existing' => (int) $report['skipped_existing'],
            'blocked_anomalies' => (int) $report['blocked_anomalies'],
            'opening_entries_created' => (int) $report['opening_entries_created'],
            'by_source' => $report['by_source'] ?? [],
        ];

        $this->table(
            ['Indicateur', 'Valeur'],
            [
                ['Exercice', (string) $summaryPayload['fiscal_year']],
                ['Mode', $summaryPayload['dry_run'] ? 'dry-run (aucune écriture enregistrée)' : 'write'],
                ['Écritures créées', (string) $summaryPayload['created_entries']],
                ['Déjà comptabilisées (ignorées)', (string) $summaryPayload['skipped_existing']],
                ['À-Nouveaux (AN) créés', (string) $summaryPayload['opening_entries_created']],
                ['Anomalies bloquées', (string) $summaryPayload['blocked_anomalies']],
            ]
        );

        if (!empty($report['anomalies'])) {
            $grouped = [];
            foreach ($report['anomalies'] as $anom) {
                $code = (string) ($anom['code'] ?? 'unknown');
                $grouped[$code] = ($grouped[$code] ?? 0) + 1;
            }
            $this->warn('Anomalies bloquées par motif :');
            foreach ($grouped as $code => $count) {
                $this->line("  - {$code} : {$count}");
            }
            $sample = array_slice($report['anomalies'], 0, 5);
            $this->line('Exemples (max 5) :');
            foreach ($sample as $anom) {
                $this->line("  * [{$anom['source_type']} #{$anom['source_id']}] {$anom['message_fr']}");
            }
        }

        $this->line(json_encode($summaryPayload, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
