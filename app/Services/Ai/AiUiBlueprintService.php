<?php

namespace App\Services\Ai;

use App\Models\User;

class AiUiBlueprintService
{
    private const SUPPORTED_TYPES = [
        'kpi_cards',
        'data_table',
        'apex_chart',
        'route_buttons',
        'comparison_grid',
        'alert_banner',
        'file_export',
        'custom_vuetify',
    ];

    private const SUPPORTED_CHART_TYPES = [
        'bar',
        'line',
        'area',
        'pie',
        'donut',
        'radialBar',
        'radar',
        'heatmap',
        'scatter',
    ];

    private const CIRCULAR_CHART_TYPES = [
        'pie',
        'donut',
        'radialBar',
    ];

    /**
     * Common invalid/hallucinated MDI icon names mapped to real Material Design Icons present in @mdi/font.
     *
     * @var array<string, string>
     */
    private const MDI_ICON_ALIASES = [
        'mdi-analytics' => 'mdi-chart-box-outline',
        'mdi-dashboard' => 'mdi-view-dashboard-outline',
        'mdi-reconcile' => 'mdi-scale-balance',
        'mdi-money' => 'mdi-cash-multiple',
        'mdi-revenue' => 'mdi-cash-check',
        'mdi-weight' => 'mdi-weight-kilogram',
        'mdi-fish-outline' => 'mdi-fish',
        'mdi-bell-ring' => 'mdi-bell-ring-outline',
        'mdi-trigger' => 'mdi-bell-alert-outline',
        'mdi-ai' => 'mdi-robot-outline',
        'mdi-report' => 'mdi-file-chart-outline',
        'mdi-excel' => 'mdi-microsoft-excel',
        'mdi-table-chart' => 'mdi-table-large',
        'mdi-chart' => 'mdi-chart-bar',
    ];

    private const ALLOWED_CUSTOM_VUETIFY_TAGS = [
        'div', 'span', 'p', 'strong', 'small',
        'v-row', 'v-col', 'v-card', 'v-card-title', 'v-card-subtitle', 'v-card-text', 'v-card-actions',
        'v-chip', 'v-icon', 'v-avatar', 'v-btn', 'v-alert', 'v-divider', 'v-progress-linear',
        'v-list', 'v-list-item', 'v-list-item-title', 'v-list-item-subtitle', 'v-table',
    ];

    public function __construct(
        private ?AppRouteCatalogService $routeCatalog = null
    ) {
        $this->routeCatalog ??= app(AppRouteCatalogService::class);
    }

    /**
     * Extract ```ui-json, ```action-json, and ```trigger-json blocks from LLM markdown output,
     * returning validated payloads plus clean prose text with those JSON fences stripped.
     *
     * @return array{
     *   clean_text: string,
     *   ui_components: array<int, array<string, mixed>>,
     *   action_payload: ?array<string, mixed>,
     *   trigger_payload: ?array<string, mixed>
     * }
     */
    public function extractAllFences(string $text, ?User $user = null): array
    {
        $uiComponents = [];
        $actionPayload = null;
        $triggerPayload = null;

        // 1. Closed special fences (supports multi-line, single-line space-separated, and direct `[` / `{`)
        $cleanText = preg_replace_callback(
            '/```(ui-json|action-json|trigger-json)(?:[ \t]*\r?\n|[ \t]+|(?=[{\[]))([\s\S]*?)```/i',
            function (array $m) use (&$uiComponents, &$actionPayload, &$triggerPayload, $user): string {
                $kind = strtolower($m[1]);
                $decoded = $this->decodeJsonLenient(trim($m[2]));
                $this->assignDecodedFencePayload($kind, $decoded, $user, $uiComponents, $actionPayload, $triggerPayload);
                return '';
            },
            $text
        ) ?? $text;

        // 2. Unclosed / truncated special fences at stream tail — recover valid JSON objects if possible & strip completely
        $cleanText = preg_replace_callback(
            '/```(ui-json|action-json|trigger-json)(?:[ \t]*\r?\n|[ \t]+|(?=[{\[]))([\s\S]*)$/i',
            function (array $m) use (&$uiComponents, &$actionPayload, &$triggerPayload, $user): string {
                $kind = strtolower($m[1]);
                $decoded = $this->decodeJsonLenient(trim($m[2]));
                $this->assignDecodedFencePayload($kind, $decoded, $user, $uiComponents, $actionPayload, $triggerPayload);
                return '';
            },
            $cleanText
        ) ?? $cleanText;

        // 3. Regular ```json fences whose root matches our Villamar UI / Action / Trigger schemas
        $cleanText = preg_replace_callback(
            '/```json(?:[ \t]*\r?\n|[ \t]+|(?=[{\[]))([\s\S]*?)```/i',
            function (array $m) use (&$uiComponents, &$actionPayload, &$triggerPayload, $user): string {
                $decoded = $this->decodeJsonLenient(trim($m[1]));
                if (!is_array($decoded)) {
                    return $m[0];
                }
                if ($this->isVillamarUiPayload($decoded)) {
                    $normalized = $this->parseAndValidate($decoded, $user);
                    if (!empty($normalized)) {
                        array_push($uiComponents, ...$normalized);
                        return '';
                    }
                }
                if ($this->isVillamarActionPayload($decoded)) {
                    $actionPayload ??= $decoded;
                    return '';
                }
                if ($this->isVillamarTriggerPayload($decoded)) {
                    $triggerPayload ??= $decoded;
                    return '';
                }
                return $m[0];
            },
            $cleanText
        ) ?? $cleanText;

        $cleanText = $this->extractBareUnfencedBlocks($cleanText, $user, $uiComponents, $actionPayload, $triggerPayload);
        $cleanText = $this->stripResidualFences($cleanText);

        return [
            'clean_text' => $cleanText,
            'ui_components' => $uiComponents,
            'action_payload' => $actionPayload,
            'trigger_payload' => $triggerPayload,
        ];
    }

    /**
     * Strip any residual, unclosed, malformed, or bare unfenced ui-json / action-json / trigger-json blocks
     * (and Villamar-schema ```json blocks) so raw JSON never leaks into visible prose.
     */
    public function stripResidualFences(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Remove any closed or unclosed special fences regardless of whitespace/formatting
        $clean = preg_replace('/```(?:ui-json|action-json|trigger-json)[\s\S]*?(?:```|$)/i', '', $text) ?? $text;

        // Also remove bare unfenced ui-json / action-json / trigger-json blocks emitted without backticks
        $dummyUi = [];
        $dummyAction = null;
        $dummyTrigger = null;
        $clean = $this->extractBareUnfencedBlocks($clean, null, $dummyUi, $dummyAction, $dummyTrigger);
        $clean = preg_replace(
            '/(?:^|\n)[ \t]*(?:ui-json|action-json|trigger-json)[ \t]*\r?\n?[ \t]*[\[{][\s\S]*?(?=\r?\n\s*\r?\n\S|\z)/i',
            '',
            $clean
        ) ?? $clean;

        // Also scrub closed or trailing unclosed ```json fences if they contain our UI/action/trigger schema
        $clean = preg_replace_callback(
            '/```json(?:[ \t]*\r?\n|[ \t]+|(?=[{\[]))([\s\S]*?)(?:```|$)/i',
            function (array $m): string {
                $body = trim($m[1]);
                $decoded = $this->decodeJsonLenient($body);
                if (is_array($decoded) && (
                    $this->isVillamarUiPayload($decoded)
                    || $this->isVillamarActionPayload($decoded)
                    || $this->isVillamarTriggerPayload($decoded)
                )) {
                    return '';
                }
                if (preg_match('/"(?:type"\s*:\s*"(?:kpi_cards|data_table|apex_chart|route_buttons|comparison_grid|alert_banner|file_export|data_export|export_card|download_export|custom_vuetify)|operation"\s*:\s*"(?:insert|update|delete)|target_table"\s*:)/i', $body)) {
                    return '';
                }
                return $m[0];
            },
            $clean
        ) ?? $clean;

        $clean = AiContentSanitizer::stripLeakedToolCallXml($clean);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $clean));
    }

    /**
     * Extract & remove bare unfenced `ui-json` / `action-json` / `trigger-json` JSON blocks
     * (e.g. emitted without markdown backticks by smaller models).
     */
    private function extractBareUnfencedBlocks(
        string $text,
        ?User $user,
        array &$uiComponents,
        ?array &$actionPayload,
        ?array &$triggerPayload
    ): string {
        $pattern = '/(?:^|\n)[ \t]*(ui-json|action-json|trigger-json)[ \t]*\r?\n?[ \t]*([\[{])/i';
        $offset = 0;
        $out = '';

        while (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $fullStart = (int) $m[0][1];
            $kind = strtolower($m[1][0]);
            $jsonStart = (int) $m[2][1];

            // Preserve preceding text up to the bare tag line (keeping leading \n if needed)
            $out .= substr($text, $offset, $fullStart - $offset);

            [$jsonSlice, $endPos] = $this->extractJsonSpanOrUntilParagraph($text, $jsonStart);
            $decoded = $this->decodeJsonLenient($jsonSlice);
            $this->assignDecodedFencePayload($kind, $decoded, $user, $uiComponents, $actionPayload, $triggerPayload);

            $offset = $endPos;
        }

        $out .= substr($text, $offset);

        return $out;
    }

    /**
     * Scan from `{` or `[` to its matching closing delimiter (or blank-line/EOF boundary if malformed/unclosed).
     *
     * @return array{0: string, 1: int}
     */
    private function extractJsonSpanOrUntilParagraph(string $text, int $start): array
    {
        $len = strlen($text);
        $stack = [];
        $inString = false;
        $escaped = false;

        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($inString) {
                if ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
                continue;
            }
            if ($ch === '{' || $ch === '[') {
                $stack[] = $ch === '{' ? '}' : ']';
            } elseif ($ch === '}' || $ch === ']') {
                if (!empty($stack) && end($stack) === $ch) {
                    array_pop($stack);
                    if (empty($stack)) {
                        return [substr($text, $start, $i - $start + 1), $i + 1];
                    }
                }
            }
        }

        // Unclosed / malformed: bound by double newline + non-whitespace or EOF
        if (preg_match('/\r?\n\s*\r?\n(?=\S)/', $text, $pm, PREG_OFFSET_CAPTURE, $start)) {
            $end = (int) $pm[0][1];
            return [substr($text, $start, $end - $start), $end];
        }

        return [substr($text, $start), $len];
    }

    private function assignDecodedFencePayload(
        string $kind,
        mixed $decoded,
        ?User $user,
        array &$uiComponents,
        ?array &$actionPayload,
        ?array &$triggerPayload
    ): void {
        if ($decoded === null) {
            return;
        }
        if ($kind === 'ui-json') {
            $normalized = $this->parseAndValidate($decoded, $user);
            array_push($uiComponents, ...$normalized);
        } elseif ($kind === 'action-json' && is_array($decoded)) {
            $actionPayload = $decoded;
        } elseif ($kind === 'trigger-json' && is_array($decoded)) {
            $triggerPayload = $decoded;
        }
    }

    private function isVillamarUiPayload(array $decoded): bool
    {
        $allowedAliases = [...self::SUPPORTED_TYPES, 'chart', 'apexchart', 'table', 'kpis', 'kpi', 'buttons', 'routes', 'navigation', 'comparison', 'alert', 'banner', 'data_export', 'export_card', 'download_export'];
        if (isset($decoded['type'])) {
            $t = strtolower((string) $decoded['type']);
            return in_array($t, $allowedAliases, true);
        }
        if (array_is_list($decoded) && !empty($decoded) && is_array($decoded[0]) && isset($decoded[0]['type'])) {
            $t = strtolower((string) $decoded[0]['type']);
            return in_array($t, $allowedAliases, true);
        }

        return false;
    }

    private function isVillamarActionPayload(array $decoded): bool
    {
        $op = strtolower((string) ($decoded['operation'] ?? $decoded['action'] ?? ''));
        return in_array($op, ['insert', 'create', 'add', 'update', 'edit', 'delete', 'remove', 'bulk_insert', 'bulk_update', 'bulk_delete'], true)
            && !empty($decoded['table']);
    }

    private function isVillamarTriggerPayload(array $decoded): bool
    {
        return !empty($decoded['target_table']) && array_key_exists('threshold', $decoded) && !empty($decoded['operator']);
    }

    /**
     * Parse and validate a raw `ui-json` string or array into clean, theme-safe, renderer-ready UI components.
     *
     * @param string|array<mixed> $raw
     * @return array<int, array<string, mixed>>
     */
    public function parseAndValidate(string|array $raw, ?User $user = null): array
    {
        $decoded = is_string($raw) ? $this->decodeUiPayload($raw) : $raw;
        if (!is_array($decoded) || empty($decoded)) {
            return [];
        }

        // Single component object vs list of components
        $items = isset($decoded['type']) ? [$decoded] : array_values($decoded);
        $validated = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $normalized = $this->normalizeComponent($item, $user);
            if ($normalized !== null) {
                $validated[] = $normalized;
            }
        }

        return $validated;
    }

    /**
     * Synthesize fallback rich UI components deterministically whenever the user asks for
     * tables, charts, KPI cards, route buttons, comparisons, or dashboards (or Excel breakdown).
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $excelData
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    public function synthesizeFromData(
        string $prompt,
        array $rows = [],
        array $excelData = [],
        ?User $user = null,
        array $context = []
    ): array {
        $lower = mb_strtolower($prompt, 'UTF-8');
        $components = [];

        $wantsDashboard = (bool) preg_match('/\b(dashboard|tableau de bord|overview|summary|resum[eé]|kpi|metrics|indicateurs|statistiques)\b/iu', $lower);
        $wantsChart = $wantsDashboard || (bool) preg_match('/\b(chart|graph|graphique|diagram|histogram|plot|visual|apex|courbe|camembert|bar|pie|donut|line|area|radar|heatmap|scatter|gr[aá]fico)\b/iu', $lower);
        $wantsTable = $wantsDashboard || (bool) preg_match('/\b(table|tableau|tabla|list|liste|lista|rows|details|reconcil|breakdown|top\s+\d+|ranking|classement)\b/iu', $lower);
        $wantsComparison = (bool) preg_match('/\b(compar|vs\.?|versus|diff[eé]rence|evolution|month over month|year over year|reconcil)\b/iu', $lower);
        $wantsButtons = (bool) preg_match('/\b(button|buttons|bouton|boutons|bot[oó]n|link|links|navigate|open|go to|ouvrir|aller|ouvre|ir a|page|route|module)\b/iu', $lower);

        $workingRows = !empty($rows) ? $rows : $this->extractRowsFromExcel($excelData);

        if (!empty($workingRows)) {
            $kpis = $this->buildKpiCardsFromRows($workingRows, $user);
            if (!empty($kpis) && ($wantsDashboard || $wantsChart || count($workingRows) > 1 || count($workingRows[0] ?? []) >= 2)) {
                $components[] = $kpis;
            }

            if ($wantsComparison) {
                $comparison = $this->buildComparisonFromRows($workingRows);
                if ($comparison !== null) {
                    $components[] = $comparison;
                }
            }

            if ($wantsChart) {
                $chartType = $this->detectRequestedChartType($lower);
                $chart = $this->buildChartFromRows($workingRows, $chartType, $prompt);
                if ($chart !== null) {
                    $components[] = $chart;
                }
            }

            if ($wantsTable || (!$wantsChart && count($workingRows) > 1)) {
                $components[] = $this->buildDataTableFromRows($workingRows, $context['table_title'] ?? null);
            }
        } elseif (!empty($excelData['sheets']) && is_array($excelData['sheets'])) {
            $sheet = $excelData['sheets'][0] ?? [];
            $sheetRows = $this->extractRowsFromExcel($excelData);
            if (!empty($sheetRows)) {
                $components[] = $this->buildDataTableFromRows($sheetRows, (string) ($sheet['name'] ?? 'Excel Data'));
            }
        }

        if ($user !== null && ($wantsButtons || $wantsDashboard || empty($components))) {
            $suggestedRoutes = $this->routeCatalog->suggestRoutesForIntent($user, $prompt, 4);
            if (!empty($suggestedRoutes)) {
                $components[] = [
                    'type' => 'route_buttons',
                    'title' => 'Quick Navigation',
                    'buttons' => array_map(fn (array $r) => [
                        'label' => $r['title'],
                        'route_path' => $r['path'],
                        'route_name' => $r['name'],
                        'icon' => $this->resolveValidMdiIcon($r['icon'] ?? null, 'mdi-open-in-new'),
                        'color' => $r['color'] ?? '#42A5F5',
                        'variant' => 'tonal',
                    ], $suggestedRoutes),
                ];
            }
        }

        return $this->parseAndValidate($components, $user);
    }

    /**
     * Resolve a valid mdi-* icon string cleanly.
     */
    public function resolveValidMdiIcon(?string $icon, string $fallback = 'mdi-chart-box-outline'): string
    {
        $clean = strtolower(trim((string) ($icon ?? '')));
        if ($clean === '') {
            return $fallback;
        }
        if (!str_starts_with($clean, 'mdi-')) {
            $clean = 'mdi-' . ltrim($clean, '-');
        }
        if (isset(self::MDI_ICON_ALIASES[$clean])) {
            return self::MDI_ICON_ALIASES[$clean];
        }
        if (!preg_match('/^mdi-[a-z0-9-]+$/', $clean)) {
            return $fallback;
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeComponent(array $item, ?User $user): ?array
    {
        $type = strtolower(trim((string) ($item['type'] ?? '')));
        if ($type === 'chart' || $type === 'apexchart') {
            $type = 'apex_chart';
        } elseif ($type === 'table') {
            $type = 'data_table';
        } elseif ($type === 'kpis' || $type === 'kpi') {
            $type = 'kpi_cards';
        } elseif ($type === 'buttons' || $type === 'routes' || $type === 'navigation') {
            $type = 'route_buttons';
        } elseif ($type === 'comparison') {
            $type = 'comparison_grid';
        } elseif ($type === 'alert' || $type === 'banner') {
            $type = 'alert_banner';
        } elseif (in_array($type, ['data_export', 'export_card', 'download_export'], true)) {
            $type = 'file_export';
        }

        if (!in_array($type, self::SUPPORTED_TYPES, true)) {
            return null;
        }

        return match ($type) {
            'kpi_cards' => $this->normalizeKpiCards($item, $user),
            'data_table' => $this->normalizeDataTable($item),
            'apex_chart' => $this->normalizeApexChart($item),
            'route_buttons' => $this->normalizeRouteButtons($item, $user),
            'comparison_grid' => $this->normalizeComparisonGrid($item),
            'alert_banner' => $this->normalizeAlertBanner($item, $user),
            'file_export' => $this->normalizeFileExport($item),
            'custom_vuetify' => $this->normalizeCustomVuetifyNode($item),
        };
    }

    private function normalizeKpiCards(array $item, ?User $user): ?array
    {
        $rawCards = $item['cards'] ?? $item['items'] ?? [];
        if (!is_array($rawCards) || empty($rawCards)) {
            return null;
        }

        $cards = [];
        foreach ($rawCards as $card) {
            if (!is_array($card)) {
                continue;
            }
            $label = trim((string) ($card['label'] ?? $card['title'] ?? 'Metric'));
            $value = $card['value'] ?? 0;
            $unit = $this->normalizeUnit($card['unit'] ?? null, $label);
            $routePath = $this->sanitizeRoutePath($card['route_path'] ?? $card['path'] ?? null, $user);

            $cards[] = array_filter([
                'label' => $label,
                'value' => is_numeric($value) ? (float) $value : (string) $value,
                'formatted_value' => isset($card['formatted_value']) ? (string) $card['formatted_value'] : null,
                'unit' => $unit,
                'trend' => isset($card['trend']) ? (string) $card['trend'] : null,
                'change' => $card['change'] ?? null,
                'icon' => $this->resolveValidMdiIcon($card['icon'] ?? null, 'mdi-chart-timeline-variant'),
                'color' => $this->sanitizeColor($card['color'] ?? null, '#1E88E5'),
                'subtitle' => isset($card['subtitle']) ? (string) $card['subtitle'] : null,
                'route_path' => $routePath,
            ], fn ($v) => $v !== null);
        }

        if (empty($cards)) {
            return null;
        }

        return array_filter([
            'type' => 'kpi_cards',
            'title' => isset($item['title']) ? (string) $item['title'] : null,
            'cards' => $cards,
        ], fn ($v) => $v !== null);
    }

    private function normalizeDataTable(array $item): ?array
    {
        $rawRowsInput = $item['rows'] ?? $item['items'] ?? [];
        $rawCols = $item['columns'] ?? $item['headers'] ?? [];

        if (!is_array($rawRowsInput)) {
            $rawRowsInput = [];
        }
        $rawRows = [];
        foreach ($rawRowsInput as $row) {
            if (is_array($row)) {
                $rawRows[] = $row;
            }
        }

        // Step 1: Build $columns BEFORE normalizing rows so positional array rows map cleanly to keys
        $columns = [];
        if (is_array($rawCols) && !empty($rawCols)) {
            foreach ($rawCols as $idx => $col) {
                if (is_string($col) && trim($col) !== '') {
                    $key = trim($col);
                    $format = $this->inferColumnFormat($key, $rawRows);
                    $columns[] = array_filter([
                        'key' => $key,
                        'label' => $this->humanizeKey($key),
                        'align' => $format ? 'end' : 'start',
                        'format' => $format,
                    ], fn ($v) => $v !== null);
                } elseif (is_array($col)) {
                    $key = trim((string) ($col['key'] ?? $col['value'] ?? $col['field'] ?? ''));
                    if ($key === '') {
                        $labelOnly = trim((string) ($col['label'] ?? $col['title'] ?? ''));
                        $key = $labelOnly !== ''
                            ? strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $labelOnly))
                            : ('col_' . $idx);
                    }
                    $label = trim((string) ($col['label'] ?? $col['title'] ?? $this->humanizeKey($key)));
                    $format = $col['format'] ?? $this->inferColumnFormat($key, $rawRows);
                    $columns[] = array_filter([
                        'key' => $key,
                        'label' => $label,
                        'align' => in_array($col['align'] ?? '', ['start', 'center', 'end'], true) ? $col['align'] : ($format ? 'end' : 'start'),
                        'format' => $format,
                    ], fn ($v) => $v !== null);
                }
            }
        } elseif (!empty($rawRows)) {
            $firstRow = $rawRows[0];
            if (array_is_list($firstRow)) {
                $colCount = max(array_map('count', $rawRows));
                for ($i = 0; $i < $colCount; $i++) {
                    $key = 'col_' . $i;
                    $columns[] = [
                        'key' => $key,
                        'label' => 'Column ' . ($i + 1),
                        'align' => 'start',
                    ];
                }
            } else {
                foreach (array_keys($firstRow) as $key) {
                    $keyStr = (string) $key;
                    $format = $this->inferColumnFormat($keyStr, $rawRows);
                    $columns[] = array_filter([
                        'key' => $keyStr,
                        'label' => $this->humanizeKey($keyStr),
                        'align' => $format ? 'end' : 'start',
                        'format' => $format,
                    ], fn ($v) => $v !== null);
                }
            }
        }

        // Step 2: Convert positional array rows (`['Atlas', 1200]`) into keyed associative objects
        $rows = [];
        foreach ($rawRows as $rawRow) {
            if (array_is_list($rawRow)) {
                $assoc = [];
                foreach ($rawRow as $idx => $val) {
                    if (!isset($columns[$idx])) {
                        $genKey = 'col_' . $idx;
                        $columns[$idx] = [
                            'key' => $genKey,
                            'label' => 'Column ' . ($idx + 1),
                            'align' => 'start',
                        ];
                    }
                    $colKey = $columns[$idx]['key'];
                    $assoc[$colKey] = $val;
                }
                $rows[] = $assoc;
            } else {
                $rows[] = $rawRow;
            }
        }

        if (empty($columns) && empty($rows)) {
            return null;
        }

        return array_filter([
            'type' => 'data_table',
            'title' => isset($item['title']) ? (string) $item['title'] : null,
            'subtitle' => isset($item['subtitle']) ? (string) $item['subtitle'] : null,
            'columns' => array_values($columns),
            'rows' => array_values($rows),
            'searchable' => array_key_exists('searchable', $item) ? (bool) $item['searchable'] : true,
            'sortable' => array_key_exists('sortable', $item) ? (bool) $item['sortable'] : true,
            'page_size' => isset($item['page_size']) ? max(5, min(100, (int) $item['page_size'])) : 15,
            'summary' => isset($item['summary']) && is_array($item['summary']) ? $item['summary'] : null,
        ], fn ($v) => $v !== null);
    }

    private function normalizeApexChart(array $item): ?array
    {
        $rawChartType = (string) ($item['chart_type'] ?? $item['chartType'] ?? $item['chart']['type'] ?? 'bar');
        $chartType = $this->normalizeChartType($rawChartType);

        $categories = $item['categories'] ?? $item['labels'] ?? $item['options']['xaxis']['categories'] ?? [];
        if (!is_array($categories)) {
            $categories = [];
        }
        $categories = array_values(array_map(fn ($c) => is_scalar($c) ? (string) $c : '', $categories));

        $rawSeries = $item['series'] ?? [];
        if (!is_array($rawSeries) || empty($rawSeries)) {
            return null;
        }

        $title = isset($item['title']) ? (string) $item['title'] : null;
        $rawOptions = is_array($item['options'] ?? null) ? $item['options'] : [];

        // Extract unit hint BEFORE scrubbing any LLM-emitted string formatters
        $inferredUnit = $this->inferUnitFromChartOptions($rawOptions);
        $unit = $this->normalizeUnit($item['unit'] ?? $inferredUnit, $title ?? '');

        $cleanOptions = $this->sanitizeChartOptions($rawOptions, $chartType);

        if (in_array($chartType, self::CIRCULAR_CHART_TYPES, true)) {
            [$flatSeries, $resolvedLabels] = $this->normalizeCircularSeries($rawSeries, $categories);
            if (empty($flatSeries)) {
                return null;
            }
            $series = $flatSeries;
            $categories = $resolvedLabels;
        } else {
            $series = $this->normalizeCartesianSeries($rawSeries, $categories);
            if (empty($series)) {
                return null;
            }
        }

        return array_filter([
            'type' => 'apex_chart',
            'title' => $title,
            'subtitle' => isset($item['subtitle']) ? (string) $item['subtitle'] : null,
            'chart_type' => $chartType,
            'categories' => $categories,
            'series' => $series,
            'unit' => $unit ?? 'number',
            'stacked' => (bool) ($item['stacked'] ?? false),
            'horizontal' => (bool) ($item['horizontal'] ?? false),
            'height' => isset($item['height']) ? max(180, min(650, (int) $item['height'])) : 300,
            'options' => $cleanOptions,
        ], fn ($v) => $v !== null);
    }

    private function normalizeRouteButtons(array $item, ?User $user): ?array
    {
        $rawBtns = $item['buttons'] ?? $item['items'] ?? $item['routes'] ?? [];
        if (!is_array($rawBtns) || empty($rawBtns)) {
            return null;
        }

        $buttons = [];
        foreach ($rawBtns as $btn) {
            if (!is_array($btn)) {
                continue;
            }
            $rawPath = (string) ($btn['route_path'] ?? $btn['path'] ?? $btn['to'] ?? '');
            $rawName = (string) ($btn['route_name'] ?? $btn['name'] ?? '');

            $matched = null;
            if ($rawName !== '') {
                $matched = $this->routeCatalog->findRouteByName($rawName);
            }
            if (!$matched && $rawPath !== '') {
                $matched = $this->routeCatalog->findRouteByPath($rawPath);
            }

            if ($matched) {
                if ($user !== null && !$this->routeCatalog->isRoutePermittedForUser($user, $matched['path'])) {
                    continue;
                }
                $finalPath = $rawPath !== '' && str_starts_with($rawPath, '/') && !str_contains($rawPath, ':')
                    ? $rawPath
                    : $matched['path'];
                $buttons[] = array_filter([
                    'label' => trim((string) ($btn['label'] ?? $btn['title'] ?? $matched['title'])),
                    'route_path' => $finalPath,
                    'route_name' => $matched['name'],
                    'icon' => $this->resolveValidMdiIcon($btn['icon'] ?? $matched['icon'] ?? null, 'mdi-open-in-new'),
                    'color' => $this->sanitizeColor($btn['color'] ?? $matched['color'] ?? null, '#42A5F5'),
                    'variant' => in_array($btn['variant'] ?? '', ['flat', 'tonal', 'outlined', 'text'], true) ? $btn['variant'] : 'tonal',
                    'description' => isset($btn['description']) ? (string) $btn['description'] : null,
                ], fn ($v) => $v !== null);
            }
        }

        if (empty($buttons)) {
            return null;
        }

        return array_filter([
            'type' => 'route_buttons',
            'title' => isset($item['title']) ? (string) $item['title'] : null,
            'buttons' => $buttons,
        ], fn ($v) => $v !== null);
    }

    private function normalizeComparisonGrid(array $item): ?array
    {
        $rawRows = $item['rows'] ?? $item['items'] ?? [];
        if (!is_array($rawRows) || empty($rawRows)) {
            return null;
        }

        $rows = [];
        foreach ($rawRows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $label = trim((string) ($r['label'] ?? $r['metric'] ?? 'Metric'));
            $left = $r['left'] ?? $r['current'] ?? 0;
            $right = $r['right'] ?? $r['previous'] ?? 0;
            $delta = $r['delta'] ?? ((is_numeric($left) && is_numeric($right)) ? round((float) $left - (float) $right, 2) : null);
            $deltaPct = $r['delta_percent'] ?? ((is_numeric($left) && is_numeric($right) && (float) $right != 0.0)
                ? round((((float) $left - (float) $right) / abs((float) $right)) * 100, 2)
                : null);

            $rows[] = array_filter([
                'label' => $label,
                'left' => is_numeric($left) ? (float) $left : (string) $left,
                'right' => is_numeric($right) ? (float) $right : (string) $right,
                'delta' => $delta,
                'delta_percent' => $deltaPct,
                'unit' => $this->normalizeUnit($r['unit'] ?? null, $label),
                'better' => $r['better'] ?? null,
            ], fn ($v) => $v !== null);
        }

        if (empty($rows)) {
            return null;
        }

        return array_filter([
            'type' => 'comparison_grid',
            'title' => isset($item['title']) ? (string) $item['title'] : null,
            'left_label' => (string) ($item['left_label'] ?? 'Current'),
            'right_label' => (string) ($item['right_label'] ?? 'Baseline'),
            'rows' => $rows,
        ], fn ($v) => $v !== null);
    }

    private function normalizeAlertBanner(array $item, ?User $user): ?array
    {
        $message = trim((string) ($item['message'] ?? $item['text'] ?? ''));
        if ($message === '') {
            return null;
        }

        $variant = strtolower(trim((string) ($item['variant'] ?? $item['severity'] ?? 'info')));
        if (!in_array($variant, ['info', 'success', 'warning', 'error'], true)) {
            $variant = 'info';
        }

        $defaultIcons = [
            'info' => 'mdi-information-outline',
            'success' => 'mdi-check-circle-outline',
            'warning' => 'mdi-alert-outline',
            'error' => 'mdi-alert-circle-outline',
        ];

        $routePath = $this->sanitizeRoutePath($item['route_path'] ?? null, $user);

        return array_filter([
            'type' => 'alert_banner',
            'variant' => $variant,
            'title' => isset($item['title']) ? (string) $item['title'] : null,
            'message' => $message,
            'icon' => $this->resolveValidMdiIcon($item['icon'] ?? null, $defaultIcons[$variant]),
            'route_path' => $routePath,
            'route_label' => $routePath ? (string) ($item['route_label'] ?? 'Open') : null,
        ], fn ($v) => $v !== null);
    }

    private function normalizeFileExport(array $item): ?array
    {
        $rawUuid = trim((string) ($item['export_uuid'] ?? $item['export_id'] ?? $item['uuid'] ?? ''));
        $exportUuid = ($rawUuid !== '' && preg_match('/^[a-zA-Z0-9\-]{8,64}$/', $rawUuid))
            ? $rawUuid
            : null;

        $xlsxUrl = $this->sanitizeExportDownloadUrl($item['xlsx_url'] ?? null);
        $csvUrl = $this->sanitizeExportDownloadUrl($item['csv_url'] ?? null);

        $rawFormats = is_array($item['formats'] ?? null) ? $item['formats'] : [];
        $formats = [];
        foreach ($rawFormats as $fmt) {
            $f = strtolower(trim((string) $fmt));
            if ($f === 'xlsx' && $xlsxUrl !== null && !in_array('xlsx', $formats, true)) {
                $formats[] = 'xlsx';
            } elseif ($f === 'csv' && $csvUrl !== null && !in_array('csv', $formats, true)) {
                $formats[] = 'csv';
            }
        }
        if (empty($formats)) {
            if ($xlsxUrl !== null) {
                $formats[] = 'xlsx';
            }
            if ($csvUrl !== null) {
                $formats[] = 'csv';
            }
        }

        // Reject any file_export card without at least one verified /api/ai/exports/ download URL
        if (empty($formats)) {
            return null;
        }

        $columns = [];
        if (is_array($item['columns'] ?? null)) {
            foreach ($item['columns'] as $col) {
                if (is_scalar($col) && trim((string) $col) !== '') {
                    $columns[] = trim((string) $col);
                } elseif (is_array($col) && !empty($col['key'])) {
                    $columns[] = trim((string) $col['key']);
                }
            }
        }

        $rowCount = isset($item['row_count']) && is_numeric($item['row_count'])
            ? max(0, (int) $item['row_count'])
            : 0;
        $truncated = (bool) ($item['truncated'] ?? false);

        $title = trim((string) ($item['title'] ?? 'Data Export'));
        if ($title === '') {
            $title = 'Data Export';
        }

        $filenameBase = trim((string) ($item['filename_base'] ?? 'export'));
        if ($filenameBase === '') {
            $filenameBase = 'export';
        }

        $subtitle = isset($item['subtitle']) && trim((string) $item['subtitle']) !== ''
            ? trim((string) $item['subtitle'])
            : sprintf(
                '%s row%s · %d column%s%s',
                number_format($rowCount),
                $rowCount === 1 ? '' : 's',
                count($columns),
                count($columns) === 1 ? '' : 's',
                $truncated ? ' (capped)' : ''
            );

        $normalized = [
            'type' => 'file_export',
            'export_uuid' => $exportUuid,
            'title' => $title,
            'subtitle' => $subtitle,
            'filename_base' => $filenameBase,
            'row_count' => $rowCount,
            'truncated' => $truncated,
            'columns' => array_values($columns),
            'formats' => $formats,
            'expires_at' => isset($item['expires_at']) && is_string($item['expires_at']) && trim($item['expires_at']) !== ''
                ? trim($item['expires_at'])
                : null,
        ];

        if (in_array('xlsx', $formats, true) && $xlsxUrl !== null) {
            $normalized['xlsx_url'] = $xlsxUrl;
            if (isset($item['xlsx_size_bytes']) && is_numeric($item['xlsx_size_bytes'])) {
                $normalized['xlsx_size_bytes'] = max(0, (int) $item['xlsx_size_bytes']);
            }
        }

        if (in_array('csv', $formats, true) && $csvUrl !== null) {
            $normalized['csv_url'] = $csvUrl;
            if (isset($item['csv_size_bytes']) && is_numeric($item['csv_size_bytes'])) {
                $normalized['csv_size_bytes'] = max(0, (int) $item['csv_size_bytes']);
            }
        }

        return array_filter($normalized, static fn ($v): bool => $v !== null);
    }

    private function sanitizeExportDownloadUrl(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $clean = trim($raw);
        if ($clean === '' || !str_starts_with($clean, '/api/ai/exports/')) {
            return null;
        }
        if (str_contains($clean, '..') || preg_match('/\s/', $clean)) {
            return null;
        }
        if (!preg_match('#^/api/ai/exports/[a-zA-Z0-9\-]+/download(?:\?format=(?:xlsx|csv))?$#', $clean)) {
            return null;
        }

        return $clean;
    }

    private function normalizeCustomVuetifyNode(array $node): ?array
    {
        $tag = strtolower(trim((string) ($node['component'] ?? $node['tag'] ?? 'div')));
        if (!in_array($tag, self::ALLOWED_CUSTOM_VUETIFY_TAGS, true)) {
            $tag = 'v-card';
        }

        $props = [];
        if (!empty($node['props']) && is_array($node['props'])) {
            foreach ($node['props'] as $k => $v) {
                $kStr = (string) $k;
                // Strip dangerous event handlers, innerHTML, or javascript: URLs
                if (preg_match('/^(?:on|v-html|innerhtml|dangerously)/i', $kStr)) {
                    continue;
                }
                if (is_string($v) && preg_match('/^\s*javascript:/i', $v)) {
                    continue;
                }
                if ($kStr === 'icon' && is_string($v)) {
                    $v = $this->resolveValidMdiIcon($v);
                }
                $props[$kStr] = $v;
            }
        }

        $children = [];
        if (!empty($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $child) {
                if (is_array($child)) {
                    $normChild = $this->normalizeCustomVuetifyNode($child);
                    if ($normChild !== null) {
                        $children[] = $normChild;
                    }
                } elseif (is_scalar($child)) {
                    $children[] = (string) $child;
                }
            }
        }

        return array_filter([
            'type' => 'custom_vuetify',
            'component' => $tag,
            'props' => $props,
            'text' => isset($node['text']) ? (string) $node['text'] : null,
            'children' => $children,
        ], fn ($v) => $v !== null);
    }

    /**
     * Recursively strip ALL raw JS formatter/callback keys from ApexCharts options so frontend never throws
     * `TypeError: d is not a function` or `n.total.formatter is not a function`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function sanitizeChartOptions(array $options, string $chartType): array
    {
        $clean = [];
        foreach ($options as $key => $val) {
            $kLower = strtolower((string) $key);
            if ($kLower === 'formatter' || $kLower === 'custom') {
                continue;
            }
            if ($chartType === 'pie' && $kLower === 'donut') {
                continue;
            }
            if (is_array($val)) {
                $sub = $this->sanitizeChartOptions($val, $chartType);
                if (!empty($sub) || empty($val)) {
                    $clean[$key] = $sub;
                }
            } else {
                $clean[$key] = $val;
            }
        }

        return $clean;
    }

    private function inferUnitFromChartOptions(array $options): ?string
    {
        $json = strtolower((string) json_encode($options));
        if (str_contains($json, 'mad') || str_contains($json, 'dh') || str_contains($json, 'currency')) {
            return 'currency';
        }
        if (str_contains($json, 'kg')) {
            return 'kg';
        }
        if (str_contains($json, '%') || str_contains($json, 'percent')) {
            return 'percent';
        }

        return null;
    }

    /**
     * Flatten any circular chart series structure (`[10, 20]`, `[{name, data: [10, 20]}]`, `[{x, y}]`, etc.)
     * into flat numeric values + matching string labels.
     *
     * @return array{0: array<int, float>, 1: array<int, string>}
     */
    private function normalizeCircularSeries(array $rawSeries, array $categories): array
    {
        $values = [];
        $labels = $categories;

        $first = $rawSeries[0] ?? null;
        if (is_numeric($first)) {
            $values = array_map(fn ($v) => round((float) $v, 2), $rawSeries);
        } elseif (is_array($first) && array_key_exists('data', $first)) {
            if (count($rawSeries) === 1 && is_array($first['data'])) {
                $values = array_map(fn ($v) => round((float) (is_array($v) ? ($v['y'] ?? 0) : $v), 2), $first['data']);
            } else {
                // Multi-entry [{name: 'A', data: [120]}, {name: 'B', data: [80]}]
                $derivedLabels = [];
                foreach ($rawSeries as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $dataArr = is_array($entry['data'] ?? null) ? $entry['data'] : [$entry['data'] ?? 0];
                    $values[] = round((float) ($dataArr[0] ?? 0), 2);
                    $derivedLabels[] = (string) ($entry['name'] ?? $entry['label'] ?? ('Item ' . (count($derivedLabels) + 1)));
                }
                if (empty($labels)) {
                    $labels = $derivedLabels;
                }
            }
        } elseif (is_array($first) && (array_key_exists('y', $first) || array_key_exists('value', $first))) {
            $derivedLabels = [];
            foreach ($rawSeries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $values[] = round((float) ($entry['y'] ?? $entry['value'] ?? 0), 2);
                $derivedLabels[] = (string) ($entry['x'] ?? $entry['label'] ?? $entry['name'] ?? ('Item ' . (count($derivedLabels) + 1)));
            }
            if (empty($labels)) {
                $labels = $derivedLabels;
            }
        }

        $count = count($values);
        while (count($labels) < $count) {
            $labels[] = 'Item ' . (count($labels) + 1);
        }
        $labels = array_slice($labels, 0, $count);

        return [$values, $labels];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeCartesianSeries(array $rawSeries, array &$categories): array
    {
        $first = $rawSeries[0] ?? null;

        // Handle flat numeric array `[10, 20, 30]`
        if (is_numeric($first)) {
            return [[
                'name' => 'Value',
                'data' => array_map(fn ($v) => round((float) $v, 2), $rawSeries),
            ]];
        }

        $series = [];
        foreach ($rawSeries as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = (string) ($entry['name'] ?? ('Series ' . ($idx + 1)));
            $rawData = $entry['data'] ?? [];
            if (!is_array($rawData)) {
                continue;
            }

            $dataPoints = [];
            foreach ($rawData as $ptIdx => $pt) {
                if (is_array($pt)) {
                    if (array_key_exists('x', $pt) && array_key_exists('y', $pt)) {
                        if ($idx === 0 && !isset($categories[$ptIdx])) {
                            $categories[$ptIdx] = (string) $pt['x'];
                        }
                        $dataPoints[] = round((float) $pt['y'], 2);
                    } else {
                        $dataPoints[] = round((float) ($pt['value'] ?? $pt[1] ?? 0), 2);
                    }
                } else {
                    $dataPoints[] = round((float) $pt, 2);
                }
            }

            $series[] = [
                'name' => $name,
                'data' => $dataPoints,
            ];
        }

        return $series;
    }

    private function normalizeChartType(string $raw): string
    {
        $lower = strtolower(trim($raw));
        $map = [
            'column' => 'bar',
            'histogram' => 'bar',
            'doughnut' => 'donut',
            'radial' => 'radialBar',
            'radialbar' => 'radialBar',
            'radial_bar' => 'radialBar',
        ];
        $mapped = $map[$lower] ?? $lower;

        foreach (self::SUPPORTED_CHART_TYPES as $supported) {
            if (strtolower($supported) === strtolower($mapped)) {
                return $supported;
            }
        }

        return 'bar';
    }

    private function detectRequestedChartType(string $lowerPrompt): string
    {
        return match (true) {
            str_contains($lowerPrompt, 'donut') || str_contains($lowerPrompt, 'doughnut') => 'donut',
            str_contains($lowerPrompt, 'pie') || str_contains($lowerPrompt, 'camembert') || str_contains($lowerPrompt, 'secteur') => 'pie',
            str_contains($lowerPrompt, 'radial') || str_contains($lowerPrompt, 'gauge') || str_contains($lowerPrompt, 'jauge') => 'radialBar',
            str_contains($lowerPrompt, 'radar') => 'radar',
            str_contains($lowerPrompt, 'heatmap') => 'heatmap',
            str_contains($lowerPrompt, 'scatter') => 'scatter',
            str_contains($lowerPrompt, 'area') || str_contains($lowerPrompt, 'aire') => 'area',
            str_contains($lowerPrompt, 'line') || str_contains($lowerPrompt, 'courbe') || str_contains($lowerPrompt, 'trend') => 'line',
            default => 'bar',
        };
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function buildKpiCardsFromRows(array $rows, ?User $user): ?array
    {
        $first = $rows[0] ?? [];
        if (empty($first)) {
            return null;
        }

        $cards = [];
        if (count($rows) > 1) {
            $cards[] = [
                'label' => 'Records',
                'value' => count($rows),
                'unit' => 'number',
                'icon' => 'mdi-counter',
                'color' => '#1E88E5',
            ];
        }

        foreach (array_keys($first) as $col) {
            if (count($cards) >= 4) {
                break;
            }
            $colLower = strtolower((string) $col);
            if ($colLower === 'id' || str_ends_with($colLower, '_id')) {
                continue;
            }

            $numericVals = [];
            foreach ($rows as $row) {
                if (isset($row[$col]) && is_numeric($row[$col])) {
                    $numericVals[] = (float) $row[$col];
                }
            }
            if (count($numericVals) === 0) {
                continue;
            }

            $unit = $this->inferColumnFormat((string) $col, $rows) ?? 'number';
            $sum = round(array_sum($numericVals), 2);
            $cards[] = [
                'label' => $this->humanizeKey((string) $col),
                'value' => $sum,
                'unit' => $unit,
                'icon' => match ($unit) {
                    'currency' => 'mdi-cash-multiple',
                    'kg' => 'mdi-weight-kilogram',
                    'percent' => 'mdi-percent-outline',
                    default => 'mdi-chart-box-outline',
                },
                'color' => match ($unit) {
                    'currency' => '#2E7D32',
                    'kg' => '#00897B',
                    default => '#42A5F5',
                },
            ];
        }

        return empty($cards) ? null : [
            'type' => 'kpi_cards',
            'title' => 'Key Metrics',
            'cards' => $cards,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function buildChartFromRows(array $rows, string $chartType, string $prompt): ?array
    {
        $first = $rows[0] ?? [];
        if (empty($first)) {
            return null;
        }

        $labelCol = null;
        $numericCols = [];

        foreach (array_keys($first) as $col) {
            $colStr = (string) $col;
            $colLower = strtolower($colStr);
            if ($colLower === 'id' || str_ends_with($colLower, '_id')) {
                continue;
            }
            $isNumeric = true;
            $hasValue = false;
            foreach ($rows as $r) {
                if (isset($r[$colStr]) && $r[$colStr] !== '') {
                    $hasValue = true;
                    if (!is_numeric($r[$colStr])) {
                        $isNumeric = false;
                        break;
                    }
                }
            }
            if ($hasValue && $isNumeric) {
                $numericCols[] = $colStr;
            } elseif ($labelCol === null) {
                $labelCol = $colStr;
            }
        }

        if (empty($numericCols)) {
            return null;
        }

        $sliceRows = array_slice($rows, 0, 20);
        $categories = [];
        foreach ($sliceRows as $idx => $r) {
            $categories[] = $labelCol !== null ? (string) ($r[$labelCol] ?? ('Row ' . ($idx + 1))) : ('Row ' . ($idx + 1));
        }

        $unit = $this->inferColumnFormat($numericCols[0], $rows) ?? 'number';

        if (in_array($chartType, self::CIRCULAR_CHART_TYPES, true)) {
            $primaryCol = $numericCols[0];
            $series = array_map(fn ($r) => round((float) ($r[$primaryCol] ?? 0), 2), $sliceRows);
            return [
                'type' => 'apex_chart',
                'title' => $this->humanizeKey($primaryCol) . ' Distribution',
                'chart_type' => $chartType,
                'categories' => $categories,
                'series' => $series,
                'unit' => $unit,
            ];
        }

        $series = [];
        foreach (array_slice($numericCols, 0, 4) as $col) {
            $series[] = [
                'name' => $this->humanizeKey($col),
                'data' => array_map(fn ($r) => round((float) ($r[$col] ?? 0), 2), $sliceRows),
            ];
        }

        return [
            'type' => 'apex_chart',
            'title' => $this->humanizeKey($numericCols[0]) . ' Breakdown',
            'chart_type' => $chartType,
            'categories' => $categories,
            'series' => $series,
            'unit' => $unit,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function buildComparisonFromRows(array $rows): ?array
    {
        if (count($rows) < 2) {
            return null;
        }

        $r0 = $rows[0];
        $r1 = $rows[1];
        $compRows = [];

        foreach (array_keys($r0) as $col) {
            $colStr = (string) $col;
            if (isset($r0[$colStr], $r1[$colStr]) && is_numeric($r0[$colStr]) && is_numeric($r1[$colStr])) {
                $compRows[] = [
                    'label' => $this->humanizeKey($colStr),
                    'left' => (float) $r0[$colStr],
                    'right' => (float) $r1[$colStr],
                    'unit' => $this->inferColumnFormat($colStr, $rows) ?? 'number',
                ];
            }
        }

        if (empty($compRows)) {
            return null;
        }

        $labelKey = null;
        foreach (array_keys($r0) as $k) {
            if (!is_numeric($r0[$k] ?? null)) {
                $labelKey = $k;
                break;
            }
        }

        return [
            'type' => 'comparison_grid',
            'title' => 'Comparison',
            'left_label' => $labelKey ? (string) ($r0[$labelKey] ?? 'A') : 'Row 1',
            'right_label' => $labelKey ? (string) ($r1[$labelKey] ?? 'B') : 'Row 2',
            'rows' => $compRows,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function buildDataTableFromRows(array $rows, ?string $title = null): array
    {
        return $this->normalizeDataTable([
            'type' => 'data_table',
            'title' => $title ?: 'Results',
            'rows' => array_slice($rows, 0, 200),
            'searchable' => true,
            'sortable' => true,
            'page_size' => 15,
        ]) ?? ['type' => 'data_table', 'columns' => [], 'rows' => []];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractRowsFromExcel(array $excelData): array
    {
        if (empty($excelData)) {
            return [];
        }
        if (!empty($excelData['rows']) && is_array($excelData['rows'])) {
            return array_values(array_filter($excelData['rows'], 'is_array'));
        }
        if (!empty($excelData['sheets'][0]['rows']) && is_array($excelData['sheets'][0]['rows'])) {
            $sheet = $excelData['sheets'][0];
            $headers = is_array($sheet['headers'] ?? null) ? $sheet['headers'] : [];
            $out = [];
            foreach ($sheet['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (array_is_list($row) && !empty($headers)) {
                    $assoc = [];
                    foreach ($headers as $idx => $h) {
                        $assoc[(string) $h] = $row[$idx] ?? null;
                    }
                    $out[] = $assoc;
                } else {
                    $out[] = $row;
                }
            }
            return $out;
        }

        return [];
    }

    /**
     * @return array<int, mixed>|null
     */
    private function decodeUiPayload(string $raw): ?array
    {
        $clean = trim($raw);
        if (preg_match('/```(?:ui-json|json)?\s*\R([\s\S]*?)```/i', $clean, $m)) {
            $clean = trim($m[1]);
        }

        return $this->decodeJsonLenient($clean);
    }

    private function decodeJsonLenient(string $raw): mixed
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        // Remove trailing commas before closing brackets/braces if LLM emitted JS-style JSON
        $fixed = preg_replace('/,\s*([}\]])/', '$1', $trimmed);
        if (is_string($fixed)) {
            $decoded2 = json_decode($fixed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded2;
            }
        }

        // Attempt balanced JSON root extraction & auto-close truncated braces/brackets
        $candidate = $this->extractOrCloseBalancedJson($fixed ?? $trimmed);
        if ($candidate !== null) {
            $candidate = preg_replace('/,\s*([}\]])/', '$1', $candidate) ?? $candidate;
            $decoded3 = json_decode($candidate, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded3;
            }
        }

        return null;
    }

    private function extractOrCloseBalancedJson(string $text): ?string
    {
        $len = strlen($text);
        $start = -1;
        for ($i = 0; $i < $len; $i++) {
            if ($text[$i] === '{' || $text[$i] === '[') {
                $start = $i;
                break;
            }
        }
        if ($start === -1) {
            return null;
        }

        $stack = [];
        $inString = false;
        $escaped = false;

        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($inString) {
                if ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
                continue;
            }
            if ($ch === '{' || $ch === '[') {
                $stack[] = $ch === '{' ? '}' : ']';
            } elseif ($ch === '}' || $ch === ']') {
                if (!empty($stack) && end($stack) === $ch) {
                    array_pop($stack);
                    if (empty($stack)) {
                        return substr($text, $start, $i - $start + 1);
                    }
                }
            }
        }

        // Truncated fence: cleanly close any remaining open brackets/braces
        if (!empty($stack) && !$inString) {
            $fragment = rtrim(substr($text, $start), " \t\r\n,");
            return $fragment . implode('', array_reverse($stack));
        }

        return null;
    }

    private function normalizeUnit(?string $raw, string $hint = ''): ?string
    {
        $val = strtolower(trim((string) ($raw ?? '')));
        if (in_array($val, ['kg', 'kgs', 'weight', 'kilogram', 'kilograms'], true)) {
            return 'kg';
        }
        if (in_array($val, ['percent', '%', 'pct', 'rate'], true)) {
            return 'percent';
        }
        if (in_array($val, ['currency', 'mad', 'dh', 'dhs', 'dirham', 'money', 'price'], true)) {
            return 'currency';
        }
        if (in_array($val, ['number', 'count', 'int', 'integer', 'qty'], true)) {
            return 'number';
        }

        $hintLower = strtolower(trim($hint . ' ' . $val));
        if ($hintLower === '') {
            return null;
        }

        // Check weight/kg BEFORE currency/short codes so `weight` NEVER accidentally matches `ht`
        if (preg_match('/(?:^|[^a-z])(kg|kgs|weight|poids|peso|tonnage|biomass|kilogram|kilograms)(?:[^a-z]|$)/', $hintLower)) {
            return 'kg';
        }
        if (preg_match('/(?:^|[^a-z])(rate|taux|percent|pct|pourcentage)(?:[^a-z]|$)|%/', $hintLower)) {
            return 'percent';
        }
        if (preg_match('/(?:^|[^a-z])(price|amount|total_ttc|tva_amount|ht|net_ht|mad|dh|dhs|dirham|dirhams|cost|montant|prix|revenue|facture|balance|total_price|unit_price|subtotal)(?:[^a-z]|$)/', $hintLower)) {
            return 'currency';
        }

        return null;
    }

    private function inferColumnFormat(string $colKey, array $rows): ?string
    {
        return $this->normalizeUnit(null, $colKey);
    }

    private function sanitizeRoutePath(?string $rawPath, ?User $user): ?string
    {
        if ($rawPath === null || trim($rawPath) === '') {
            return null;
        }
        $path = trim($rawPath);
        if (!$this->routeCatalog->findRouteByPath($path)) {
            return null;
        }
        if ($user !== null && !$this->routeCatalog->isRoutePermittedForUser($user, $path)) {
            return null;
        }

        return $path;
    }

    private function sanitizeColor(?string $color, string $fallback): string
    {
        $clean = trim((string) ($color ?? ''));
        if ($clean === '') {
            return $fallback;
        }
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $clean) || preg_match('/^[a-z0-9-]+$/i', $clean)) {
            return $clean;
        }

        return $fallback;
    }

    private function humanizeKey(string $key): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $key));
    }
}
