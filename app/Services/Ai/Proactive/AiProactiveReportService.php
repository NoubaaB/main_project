<?php

namespace App\Services\Ai\Proactive;

use App\Events\ModelChanged;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveReport;
use App\Models\AiProactiveRun;
use App\Models\Charge;
use App\Models\Inventory;
use App\Models\Production;
use App\Models\Shipping;
use App\Models\SparePart;
use App\Models\SparePartMovement;
use App\Models\User;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\UnslothClient;
use App\Services\InvoiceSettlementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Read-only daily ERP intelligence digest generator and permission-filtered exporter.
 */
class AiProactiveReportService
{
    public function __construct(
        private AiProactiveMonitorService $monitorService,
        private AiProactivePermissionGuard $permissionGuard,
        private InvoiceSettlementService $settlementService,
        private AiToolExecutionLogger $logger
    ) {}

    /**
     * Generate (or return existing unless $force) a read-only daily ERP summary report.
     *
     * @throws HttpException when proactive monitoring or daily reports are disabled
     */
    public function generateDailySummary(?User $actor = null, ?string $date = null, bool $force = false): AiProactiveReport
    {
        $gate = $this->monitorService->isDailyReportAllowed();
        $triggerMode = $actor ? AiProactiveRun::TRIGGER_MANUAL : AiProactiveRun::TRIGGER_SCHEDULED;

        if (!$gate['allowed']) {
            $now = now();
            AiProactiveRun::create([
                'run_uuid' => (string) Str::uuid(),
                'monitor_key' => 'daily_summary',
                'trigger_mode' => $triggerMode,
                'triggered_by_user_id' => $actor?->id,
                'status' => 'skipped_disabled',
                'alerts_detected' => 0,
                'alerts_created' => 0,
                'alerts_deduplicated' => 0,
                'duration_ms' => 0,
                'summary' => ['reason' => $gate['reason']],
                'started_at' => $now,
                'finished_at' => $now,
            ]);

            throw new HttpException(403, $gate['reason'], null, ['X-Proactive-Code' => 'proactive_disabled'], 403);
        }

        $targetCarbon = $date ? Carbon::parse($date)->startOfDay() : now()->startOfDay();
        $targetDate = $targetCarbon->toDateString();
        $periodStart = $targetCarbon->copy()->startOfDay();
        $periodEnd = $targetCarbon->copy()->endOfDay();

        $existing = AiProactiveReport::query()
            ->where('report_type', AiProactiveReport::TYPE_DAILY_SUMMARY)
            ->whereDate('report_date', $targetDate)
            ->first();

        if ($existing !== null && !$force) {
            return $existing;
        }

        $startedAt = microtime(true);
        $run = AiProactiveRun::create([
            'run_uuid' => (string) Str::uuid(),
            'monitor_key' => 'daily_summary',
            'trigger_mode' => $triggerMode,
            'triggered_by_user_id' => $actor?->id,
            'status' => AiProactiveRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        try {
            $sections = $this->collectReadOnlySections($targetDate);
            $metrics = [];
            $requiredPermissions = [];

            foreach ($sections as $key => $section) {
                $metrics[$key] = $section['metrics'] ?? [];
                $perm = trim((string) ($section['required_permission'] ?? ''));
                if ($perm !== '') {
                    $requiredPermissions[] = $perm;
                }
            }

            $title = "Jupiter ERP Daily Digest — {$targetDate}";
            $deterministicMarkdown = $this->buildDeterministicMarkdown($title, $targetDate, $sections);
            $summaryMarkdown = $deterministicMarkdown;
            $generatedVia = AiProactiveReport::GENERATED_DETERMINISTIC;

            if ((bool) config('ai_proactive.unsloth_narrative_enabled', false)) {
                $narrative = $this->tryGenerateUnslothNarrative($targetDate, $metrics);
                if ($narrative !== null) {
                    $summaryMarkdown = $narrative . "\n\n---\n\n" . $deterministicMarkdown;
                    $generatedVia = AiProactiveReport::GENERATED_UNSLOTH;
                }
            }

            $emailEnabled = (bool) config('ai_proactive.daily_report_email_enabled', false);
            $recipients = (array) config('ai_proactive.mail.recipients', []);
            $emailStatus = $emailEnabled
                ? AiProactiveReport::EMAIL_PREPARED
                : AiProactiveReport::EMAIL_DISABLED;

            $emailPayloadPreview = [
                'delivery_enabled' => $emailEnabled,
                'mode' => ($emailEnabled && !empty($recipients)) ? 'prepared' : 'prepared_only',
                'subject' => $title,
                'recipient_count' => count($recipients),
                'sections' => array_keys($sections),
                'generated_via' => $generatedVia,
            ];

            $attributes = [
                'run_id' => $run->id,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'generated_by_user_id' => $actor?->id,
                'required_permissions' => array_values(array_unique($requiredPermissions)),
                'title' => $title,
                'summary_markdown' => $summaryMarkdown,
                'sections' => $sections,
                'metrics' => $metrics,
                'email_status' => $emailStatus,
                'email_payload_preview' => $emailPayloadPreview,
                'generated_via' => $generatedVia,
            ];

            if ($existing !== null) {
                $existing->update($attributes);
                $report = $existing->fresh() ?? $existing;
            } else {
                $report = AiProactiveReport::create(array_merge([
                    'report_uuid' => (string) Str::uuid(),
                    'report_type' => AiProactiveReport::TYPE_DAILY_SUMMARY,
                    'report_date' => $targetDate,
                ], $attributes));
            }

            $durationMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));
            $run->update([
                'status' => AiProactiveRun::STATUS_COMPLETED,
                'duration_ms' => $durationMs,
                'summary' => [
                    'report_id' => (int) $report->id,
                    'report_date' => $targetDate,
                    'sections' => array_keys($sections),
                    'generated_via' => $generatedVia,
                    'email_status' => $emailStatus,
                ],
                'finished_at' => now(),
            ]);

            $this->broadcastReportToAuthorizedUsers($report, $existing !== null ? 'updated' : 'created');

            return $report;
        } catch (Throwable $e) {
            $durationMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));
            $run->update([
                'status' => AiProactiveRun::STATUS_FAILED,
                'duration_ms' => $durationMs,
                'error_message' => $this->logger->sanitizeError($e->getMessage()),
                'finished_at' => now(),
            ]);

            throw $e;
        }
    }

    /**
     * Export a permission-filtered report in JSON, Markdown, or CSV (formula-injection hardened).
     *
     * @return array{content: string, mime: string, filename: string}
     */
    public function exportReport(AiProactiveReport $report, User $user, string $format = 'json'): array
    {
        $filtered = $this->permissionGuard->filterReportForUser($report, $user);
        $dateSlug = (string) ($filtered['report_date'] ?? now()->toDateString());
        $cleanFormat = strtolower(trim($format));

        if (in_array($cleanFormat, ['md', 'markdown'], true)) {
            return [
                'content' => (string) ($filtered['summary_markdown'] ?? ''),
                'mime' => 'text/markdown; charset=UTF-8',
                'filename' => "jupiter-daily-digest-{$dateSlug}.md",
            ];
        }

        if ($cleanFormat === 'csv') {
            $stream = fopen('php://temp', 'r+');
            if ($stream === false) {
                return [
                    'content' => '',
                    'mime' => 'text/csv; charset=UTF-8',
                    'filename' => "jupiter-daily-digest-{$dateSlug}.csv",
                ];
            }

            fputcsv($stream, ['report_date', 'section', 'metric', 'value']);

            $sections = is_array($filtered['sections'] ?? null) ? $filtered['sections'] : [];
            foreach ($sections as $sectionKey => $section) {
                $metrics = is_array($section['metrics'] ?? null) ? $section['metrics'] : [];
                foreach ($metrics as $metricKey => $metricVal) {
                    $scalar = is_scalar($metricVal)
                        ? (string) $metricVal
                        : (json_encode($metricVal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');

                    fputcsv($stream, [
                        $this->neutralizeCsvFormula($dateSlug),
                        $this->neutralizeCsvFormula((string) $sectionKey),
                        $this->neutralizeCsvFormula((string) $metricKey),
                        $this->neutralizeCsvFormula($scalar),
                    ]);
                }
            }

            rewind($stream);
            $csv = (string) stream_get_contents($stream);
            fclose($stream);

            return [
                'content' => $csv,
                'mime' => 'text/csv; charset=UTF-8',
                'filename' => "jupiter-daily-digest-{$dateSlug}.csv",
            ];
        }

        $json = json_encode($filtered, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'content' => $json === false ? '{}' : $json,
            'mime' => 'application/json; charset=UTF-8',
            'filename' => "jupiter-daily-digest-{$dateSlug}.json",
        ];
    }

    /**
     * Collect 100% read-only ERP module metrics tagged with their strict permission gates.
     *
     * @return array<string, array<string, mixed>>
     */
    private function collectReadOnlySections(string $targetDate): array
    {
        $sections = [];

        // 1. Spare Parts
        $spQuery = SparePart::query();
        if (Schema::hasColumn('spare_parts', 'is_active')) {
            $spQuery->where('is_active', true);
        }
        $totalParts = (int) (clone $spQuery)->count();
        $outOfStockParts = (int) (clone $spQuery)->where('current_stock', '<=', 0)->count();
        $lowStockParts = (int) (clone $spQuery)
            ->where('min_stock', '>', 0)
            ->whereColumn('current_stock', '<=', 'min_stock')
            ->count();
        $totalValuation = round((float) ((clone $spQuery)
            ->selectRaw('COALESCE(SUM(current_stock * unit_price), 0) as total_val')
            ->value('total_val') ?? 0), 2);
        $movementsToday = (int) SparePartMovement::query()->whereDate('date', $targetDate)->count();

        $sections['spare_parts'] = [
            'key' => 'spare_parts',
            'title' => 'Spare Parts & Storekeeper',
            'required_permission' => 'spare_parts.view',
            'metrics' => [
                'active_parts_count' => $totalParts,
                'low_stock_count' => $lowStockParts,
                'out_of_stock_count' => $outOfStockParts,
                'total_valuation_mad' => $totalValuation,
                'movements_on_date' => $movementsToday,
            ],
            'markdown' => "## Spare Parts & Storekeeper\n"
                . "- Active SKUs: {$totalParts}\n"
                . "- Low stock SKUs: {$lowStockParts} (Out of stock: {$outOfStockParts})\n"
                . "- Inventory valuation: " . number_format($totalValuation, 2, '.', ' ') . " MAD\n"
                . "- Movements on {$targetDate}: {$movementsToday}",
        ];

        // 2 & 3. Supplier & Client Invoices via InvoiceSettlementService
        $settlement = $this->settlementService->getDueAlertsSummary(null);
        $s = (array) ($settlement['summary'] ?? []);

        $supplierDue = (int) ($s['supplier_count'] ?? 0);
        $supplierOverdue = (int) ($s['supplier_overdue_count'] ?? 0);
        $supplierRemaining = round((float) ($s['supplier_total_remaining'] ?? 0), 2);

        $sections['supplier_invoices'] = [
            'key' => 'supplier_invoices',
            'title' => 'Supplier Invoices & Settlements',
            'required_permission' => 'supplier_invoices.view|supplier_invoices.settlement',
            'metrics' => [
                'due_or_overdue_count' => $supplierDue,
                'overdue_count' => $supplierOverdue,
                'due_today_count' => (int) ($s['supplier_due_today_count'] ?? 0),
                'total_remaining_mad' => $supplierRemaining,
            ],
            'markdown' => "## Supplier Invoices & Settlements\n"
                . "- Due/Overdue invoices: {$supplierDue} (Overdue: {$supplierOverdue})\n"
                . "- Outstanding balance: " . number_format($supplierRemaining, 2, '.', ' ') . ' MAD',
        ];

        $clientDue = (int) ($s['client_count'] ?? 0);
        $clientOverdue = (int) ($s['client_overdue_count'] ?? 0);
        $clientRemaining = round((float) ($s['client_total_remaining'] ?? 0), 2);

        $sections['client_invoices'] = [
            'key' => 'client_invoices',
            'title' => 'Client Invoices & Receivables',
            'required_permission' => 'client_invoices.view|client_invoices.settlement|invoices.view',
            'metrics' => [
                'due_or_overdue_count' => $clientDue,
                'overdue_count' => $clientOverdue,
                'due_today_count' => (int) ($s['client_due_today_count'] ?? 0),
                'total_remaining_mad' => $clientRemaining,
            ],
            'markdown' => "## Client Invoices & Receivables\n"
                . "- Due/Overdue invoices: {$clientDue} (Overdue: {$clientOverdue})\n"
                . "- Outstanding receivables: " . number_format($clientRemaining, 2, '.', ' ') . ' MAD',
        ];

        // 4. Inventory
        $invCutoff = Carbon::parse($targetDate)->subDays(30)->toDateString();
        $invCount30d = (int) Inventory::query()->whereDate('date', '>=', $invCutoff)->count();
        $invWeight30d = round((float) (Inventory::query()->whereDate('date', '>=', $invCutoff)->sum('total_weight') ?? 0), 2);
        $invActiveAlerts = (int) AiProactiveAlert::query()
            ->active()
            ->where('monitor_key', 'inventory_discrepancies')
            ->count();

        $sections['inventory'] = [
            'key' => 'inventory',
            'title' => 'Inventory Counts & Discrepancies',
            'required_permission' => 'inventory.view|inventories.view',
            'metrics' => [
                'counts_last_30_days' => $invCount30d,
                'counted_weight_30d_kg' => $invWeight30d,
                'active_discrepancy_alerts' => $invActiveAlerts,
            ],
            'markdown' => "## Inventory Counts & Discrepancies\n"
                . "- Inventory counts (30d): {$invCount30d}\n"
                . "- Total counted weight (30d): " . number_format($invWeight30d, 2, '.', ' ') . " kg\n"
                . "- Active discrepancy alerts: {$invActiveAlerts}",
        ];

        // 5. Charges
        $chargesDay = Charge::query()->whereDate('date', $targetDate);
        $chargesCount = (int) (clone $chargesDay)->count();
        $chargesWeight = round((float) ((clone $chargesDay)->sum('total_weight') ?? 0), 2);
        $chargesTotal = round((float) ((clone $chargesDay)->selectRaw('COALESCE(SUM(CASE WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc ELSE total_price END), 0) as amt')->value('amt') ?? 0), 2);

        $sections['charges'] = [
            'key' => 'charges',
            'title' => 'Charges & Receptions',
            'required_permission' => 'charges.view',
            'metrics' => [
                'records_on_date' => $chargesCount,
                'total_weight_kg' => $chargesWeight,
                'total_amount_mad' => $chargesTotal,
            ],
            'markdown' => "## Charges & Receptions\n"
                . "- Records on {$targetDate}: {$chargesCount}\n"
                . "- Total weight: " . number_format($chargesWeight, 2, '.', ' ') . " kg\n"
                . "- Total amount: " . number_format($chargesTotal, 2, '.', ' ') . ' MAD',
        ];

        // 6. Production
        $prodDay = Production::query()->whereDate('date', $targetDate);
        $prodCount = (int) (clone $prodDay)->count();
        $prodWeight = round((float) ((clone $prodDay)->sum('total_weight') ?? 0), 2);
        $prodTotal = round((float) ((clone $prodDay)->sum('total_price') ?? 0), 2);

        $sections['production'] = [
            'key' => 'production',
            'title' => 'Production Highlights',
            'required_permission' => 'production.view',
            'metrics' => [
                'records_on_date' => $prodCount,
                'total_weight_kg' => $prodWeight,
                'total_value_mad' => $prodTotal,
            ],
            'markdown' => "## Production Highlights\n"
                . "- Batches on {$targetDate}: {$prodCount}\n"
                . "- Total weight: " . number_format($prodWeight, 2, '.', ' ') . " kg\n"
                . "- Total value: " . number_format($prodTotal, 2, '.', ' ') . ' MAD',
        ];

        // 7. Shipping
        $shipDay = Shipping::query()->whereDate('date', $targetDate);
        $shipCount = (int) (clone $shipDay)->count();
        $shipWeight = round((float) ((clone $shipDay)->sum('total_weight') ?? 0), 2);
        $shipTotal = round((float) ((clone $shipDay)->sum('total_price') ?? 0), 2);

        $sections['shipping'] = [
            'key' => 'shipping',
            'title' => 'Shipping & Sales',
            'required_permission' => 'shippings.view',
            'metrics' => [
                'records_on_date' => $shipCount,
                'total_weight_kg' => $shipWeight,
                'total_value_mad' => $shipTotal,
            ],
            'markdown' => "## Shipping & Sales\n"
                . "- Shipments on {$targetDate}: {$shipCount}\n"
                . "- Total weight: " . number_format($shipWeight, 2, '.', ' ') . " kg\n"
                . "- Total value: " . number_format($shipTotal, 2, '.', ' ') . ' MAD',
        ];

        return $sections;
    }

    /**
     * @param array<string, array<string, mixed>> $sections
     */
    private function buildDeterministicMarkdown(string $title, string $targetDate, array $sections): string
    {
        $lines = [
            "# {$title}",
            "Date: {$targetDate} · Mode: Read-Only Digest",
            '',
        ];

        foreach ($sections as $section) {
            $md = trim((string) ($section['markdown'] ?? ''));
            if ($md !== '') {
                $lines[] = $md;
                $lines[] = '';
            }
        }

        return trim(implode("\n", $lines));
    }

    /**
     * Optional Unsloth narrative summary wrapped safely with deterministic fallback.
     *
     * @param array<string, array<string, mixed>> $metrics
     */
    private function tryGenerateUnslothNarrative(string $targetDate, array $metrics): ?string
    {
        try {
            $client = app(UnslothClient::class);
            if (!$client->isEndpointAllowed()) {
                return null;
            }

            $metricsJson = json_encode($metrics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $resp = $client->chat([
                [
                    'role' => 'system',
                    'content' => 'You are Jupiter ERP Proactive Operations Analyst. Write a concise 3-5 bullet executive summary in English using ONLY the provided aggregate numeric metrics. Do not invent numbers.',
                ],
                [
                    'role' => 'user',
                    'content' => "Date: {$targetDate}\nMetrics:\n{$metricsJson}",
                ],
            ], null, [
                'thinking_mode' => 'off',
                'temperature' => 0.2,
                'max_tokens' => 350,
            ]);

            $content = trim((string) ($resp['content'] ?? ''));

            return $content !== '' ? "## Executive Summary\n" . $content : null;
        } catch (Throwable $e) {
            Log::info('[AiProactiveReportService] Unsloth narrative skipped, using deterministic fallback: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Neutralize spreadsheet formula-injection prefixes in CSV cells.
     */
    private function neutralizeCsvFormula(string $value): string
    {
        $trimmedLeft = ltrim($value);
        if ($trimmedLeft !== '' && in_array($trimmedLeft[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Broadcast report availability strictly on per-user private channels with per-user filtered data.
     */
    private function broadcastReportToAuthorizedUsers(AiProactiveReport $report, string $action): void
    {
        $activeUsers = User::with('role')
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $u): bool => $this->permissionGuard->canUseProactiveCenter($u))
            ->values();

        foreach ($activeUsers as $user) {
            $filtered = $this->permissionGuard->filterReportForUser($report, $user);

            try {
                broadcast(new ModelChanged(
                    'AiProactiveReport',
                    $action,
                    (int) $report->id,
                    'Proactive AI Agent',
                    [
                        'id' => $filtered['id'],
                        'report_uuid' => $filtered['report_uuid'],
                        'report_date' => $filtered['report_date'],
                        'title' => $filtered['title'],
                        'email_status' => $filtered['email_status'],
                        'generated_via' => $filtered['generated_via'],
                        'authorized_section_count' => $filtered['authorized_section_count'],
                    ],
                    null,
                    'ai_prompt.view',
                    ['App.Models.User.' . $user->id]
                ));
            } catch (Throwable $e) {
                Log::warning('[AiProactiveReportService] Report broadcast failed: ' . $e->getMessage());
            }
        }
    }
}
