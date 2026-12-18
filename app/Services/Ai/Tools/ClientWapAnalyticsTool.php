<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\WarehouseHubService;
use Carbon\Carbon;
use Throwable;

class ClientWapAnalyticsTool implements AiToolInterface
{
    public function __construct(
        private WarehouseHubService $warehouseHub
    ) {}

    public function name(): string
    {
        return 'client_wap_analytics';
    }

    public function description(): string
    {
        return 'Compare Weighted Average Price (WAP), tonnage, and revenue across multiple clients and articles over time using WarehouseHubService (shippings and/or client custody warehouses). Supports client_ids, client_names, articles ("FishType:1"), and article_names.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'client_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Optional client IDs to analyze (defaults to most active clients if omitted).',
                ],
                'client_names' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional client names to resolve to client IDs.',
                ],
                'articles' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional article keys formatted as "FishType:1", "GuanoType:2", or "PackageType:3".',
                ],
                'article_names' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'Optional article names to resolve against the WAP analytics catalog.',
                ],
                'data_source' => [
                    'type' => 'string',
                    'enum' => WarehouseHubService::VALID_WAP_DATA_SOURCES,
                    'description' => 'Data source: all (default), shippings, or client_warehouses.',
                ],
                'date_start' => [
                    'type' => 'string',
                    'description' => 'Start date (YYYY-MM-DD). Defaults to 12 months ago.',
                ],
                'date_end' => [
                    'type' => 'string',
                    'description' => 'End date (YYYY-MM-DD). Defaults to today.',
                ],
                'granularity' => [
                    'type' => 'string',
                    'enum' => ['daily', 'monthly', 'yearly'],
                    'description' => 'Time bucket granularity: daily, monthly (default), or yearly.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 50,
                    'description' => 'Maximum summary/series entries to return (1..50, default 25).',
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['warehouses.view'];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $clientIds = [];
        if (isset($arguments['client_ids'])) {
            if (!is_array($arguments['client_ids'])) {
                $errors[] = 'client_ids must be an array of integers.';
            } else {
                $clientIds = $this->warehouseHub->parseWarehouseIds($arguments['client_ids']);
            }
        }

        $clientNames = $this->normalizeStringList($arguments['client_names'] ?? null, 'client_names', $errors);
        $articles = $this->normalizeStringList($arguments['articles'] ?? null, 'articles', $errors);
        $articleNames = $this->normalizeStringList($arguments['article_names'] ?? null, 'article_names', $errors);

        $dataSource = strtolower(trim((string) ($arguments['data_source'] ?? 'all')));
        if (!in_array($dataSource, WarehouseHubService::VALID_WAP_DATA_SOURCES, true)) {
            $errors[] = 'Invalid data_source. Allowed: all, shippings, client_warehouses.';
        }

        $dateStart = $this->parseDate($arguments['date_start'] ?? null, 'date_start', $errors);
        $dateEnd = $this->parseDate($arguments['date_end'] ?? null, 'date_end', $errors);

        $granularity = strtolower(trim((string) ($arguments['granularity'] ?? 'monthly')));
        if (!in_array($granularity, ['daily', 'monthly', 'yearly'], true)) {
            $errors[] = 'Invalid granularity. Allowed: daily, monthly, yearly.';
        }

        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 25)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'client_ids' => $clientIds,
                'client_names' => $clientNames,
                'articles' => $articles,
                'article_names' => $articleNames,
                'data_source' => $dataSource,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'granularity' => $granularity,
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $user->loadMissing('role');
        $canViewShippings = $user->isSuperAdmin() || $user->hasPermission('shippings.view');
        $requestedSource = $validatedArguments['data_source'] ?? 'all';

        if ($requestedSource === 'shippings' && !$canViewShippings) {
            return [
                'ok' => false,
                'tool_kind' => 'client_wap_analytics',
                'permission_denied' => true,
                'denied_tables' => ['shippings', 'detail_shippings'],
                'error' => 'Permission denied: shippings.view is required for shipping WAP analytics.',
            ];
        }

        $effectiveSource = $requestedSource;
        $omittedSources = [];
        if ($requestedSource === 'all' && !$canViewShippings) {
            $effectiveSource = 'client_warehouses';
            $omittedSources[] = 'shippings';
        }

        $filters = $this->warehouseHub->getWapAnalyticsFilters();

        $clientIds = $validatedArguments['client_ids'] ?? [];
        $clientNames = $validatedArguments['client_names'] ?? [];
        if (!empty($clientNames)) {
            $resolvedClientIds = $this->resolveClientNames($clientNames, $filters['clients'] ?? []);
            $clientIds = array_values(array_unique(array_merge($clientIds, $resolvedClientIds)));
            if (empty($clientIds)) {
                return [
                    'ok' => false,
                    'tool_kind' => 'client_wap_analytics',
                    'error' => 'No matching clients found for: ' . implode(', ', $clientNames) . '.',
                ];
            }
        } elseif (empty($clientIds)) {
            if ($effectiveSource === 'client_warehouses' && !empty($filters['clients']) && is_array($filters['clients'])) {
                $custodyClients = array_values(array_filter(
                    $filters['clients'],
                    static fn (array $c): bool => (int) ($c['custody_count'] ?? 0) > 0
                ));
                usort($custodyClients, static fn (array $a, array $b): int => ((int) ($b['custody_count'] ?? 0)) <=> ((int) ($a['custody_count'] ?? 0)));
                $clientIds = array_slice(array_column($custodyClients, 'id'), 0, 3);
            }
            if (empty($clientIds)) {
                $clientIds = $filters['default_client_ids'] ?? [];
            }
        }

        $articles = $validatedArguments['articles'] ?? [];
        $articleNames = $validatedArguments['article_names'] ?? [];
        if (!empty($articleNames)) {
            $resolvedArticles = $this->resolveArticleNames($articleNames, $filters['articles'] ?? []);
            $articles = array_values(array_unique(array_merge($articles, $resolvedArticles)));
            if (empty($articles)) {
                return [
                    'ok' => false,
                    'tool_kind' => 'client_wap_analytics',
                    'error' => 'No matching articles found for: ' . implode(', ', $articleNames) . '.',
                ];
            }
        } elseif (empty($articles)) {
            $articles = $filters['default_articles'] ?? [];
        }

        $analytics = $this->warehouseHub->getWapAnalytics([
            'client_ids' => $clientIds,
            'articles' => $articles,
            'data_source' => $effectiveSource,
            'date_start' => $validatedArguments['date_start'] ?? null,
            'date_end' => $validatedArguments['date_end'] ?? null,
            'granularity' => $validatedArguments['granularity'] ?? 'monthly',
        ]);

        $limit = (int) ($validatedArguments['limit'] ?? 25);

        $clientTotals = $analytics['client_totals'] ?? [];
        $summaryRows = $analytics['client_article_summary'] ?? [];
        $seriesRows = $analytics['series'] ?? [];

        $truncated = count($clientTotals) > $limit
            || count($summaryRows) > $limit
            || count($seriesRows) > $limit;

        $boundedClientTotals = array_slice($clientTotals, 0, $limit);
        $boundedSummary = array_slice($summaryRows, 0, $limit);
        $boundedSeries = array_slice($seriesRows, 0, $limit);

        $tablesReferenced = match ($effectiveSource) {
            'shippings' => ['clients', 'shippings', 'detail_shippings'],
            'client_warehouses' => ['clients', 'warehouses', 'warehouse_balances'],
            default => ['clients', 'shippings', 'detail_shippings', 'warehouses', 'warehouse_balances'],
        };

        $payload = [
            'ok' => true,
            'tool_kind' => 'client_wap_analytics',
            'data_source' => $effectiveSource,
            'granularity' => $validatedArguments['granularity'] ?? 'monthly',
            'buckets' => array_slice($analytics['buckets'] ?? [], -36),
            'kpis' => $analytics['kpis'] ?? [],
            'client_totals' => $boundedClientTotals,
            'client_article_summary' => $boundedSummary,
            'series' => $boundedSeries,
            'row_count' => count($boundedSummary),
            'truncated' => $truncated,
            'tables_referenced' => $tablesReferenced,
        ];

        if (!empty($omittedSources)) {
            $payload['omitted_sources'] = $omittedSources;
        }

        return $payload;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeStringList(mixed $raw, string $field, array &$errors): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            $errors[] = "{$field} must be an array of strings.";
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $s = trim((string) $v);
            if ($s !== '') {
                $out[] = $s;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<int, string> $names
     * @param array<int, array<string, mixed>> $clientsCatalog
     * @return array<int, int>
     */
    private function resolveClientNames(array $names, array $clientsCatalog): array
    {
        $ids = [];
        foreach ($names as $name) {
            $needle = mb_strtolower($name, 'UTF-8');
            $exactMatches = [];
            $partialMatches = [];
            foreach ($clientsCatalog as $c) {
                $cName = mb_strtolower((string) ($c['name'] ?? ''), 'UTF-8');
                if ($cName === $needle) {
                    $exactMatches[] = (int) $c['id'];
                } elseif ($cName !== '' && str_contains($cName, $needle)) {
                    $partialMatches[] = (int) $c['id'];
                }
            }
            foreach (!empty($exactMatches) ? $exactMatches : $partialMatches as $id) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * @param array<int, string> $names
     * @param array<int, array<string, mixed>> $articlesCatalog
     * @return array<int, string>
     */
    private function resolveArticleNames(array $names, array $articlesCatalog): array
    {
        $keys = [];
        foreach ($names as $name) {
            $needle = mb_strtolower($name, 'UTF-8');
            $exact = [];
            $partial = [];
            foreach ($articlesCatalog as $a) {
                $candidates = array_filter([
                    (string) ($a['name'] ?? ''),
                    (string) ($a['name_en'] ?? ''),
                    (string) ($a['name_fr'] ?? ''),
                    (string) ($a['name_es'] ?? ''),
                ]);
                $matchedExact = false;
                $matchedPartial = false;
                foreach ($candidates as $cand) {
                    $cLower = mb_strtolower($cand, 'UTF-8');
                    if ($cLower === $needle) {
                        $matchedExact = true;
                        break;
                    }
                    if (str_contains($cLower, $needle)) {
                        $matchedPartial = true;
                    }
                }
                if ($matchedExact) {
                    $exact[] = (string) $a['key'];
                } elseif ($matchedPartial) {
                    $partial[] = (string) $a['key'];
                }
            }
            foreach (!empty($exact) ? $exact : $partial as $k) {
                $keys[] = $k;
            }
        }
        return array_values(array_unique($keys));
    }

    private function parseDate(mixed $raw, string $field, array &$errors): ?string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }
        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (Throwable) {
            $errors[] = "{$field} must be a valid date (YYYY-MM-DD).";
            return null;
        }
    }
}
