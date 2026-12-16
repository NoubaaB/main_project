<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\WarehouseHubService;
use App\Services\WarehouseValuationService;
use Carbon\Carbon;
use Throwable;

class WarehouseStockOverviewTool implements AiToolInterface
{
    public function __construct(
        private WarehouseHubService $warehouseHub,
        private WarehouseValuationService $valuation
    ) {}

    public function name(): string
    {
        return 'warehouse_stock_overview';
    }

    public function description(): string
    {
        return 'Retrieve cold-storage warehouse stock KPIs, active warehouses, and bounded top families/articles using exact WarehouseHubService valuation and FIFO balance calculations across company custody, client third-party custody, or packaging scopes.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => [
                    'type' => 'string',
                    'enum' => WarehouseHubService::VALID_SCOPES,
                    'description' => 'Stock scope: "company" (default), "client" (third-party custody), or "packaging" (emballage).',
                ],
                'warehouse_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Optional list of warehouse IDs to filter.',
                ],
                'article_category' => [
                    'type' => 'string',
                    'enum' => WarehouseHubService::VALID_CATEGORIES,
                    'description' => 'Article category filter: all (default), FishType, GuanoType, or PackageType.',
                ],
                'client_id' => [
                    'type' => 'integer',
                    'description' => 'Optional client ID (useful when scope is "client").',
                ],
                'status' => [
                    'type' => 'string',
                    'enum' => WarehouseHubService::VALID_STATUSES,
                    'description' => 'Lot balance status: in_stock (default), all, partially_out, or depleted.',
                ],
                'valuation_mode' => [
                    'type' => 'string',
                    'enum' => WarehouseValuationService::VALID_VALUATION_MODES,
                    'description' => 'Valuation mode: auto (default), ongoing, dated, or historical.',
                ],
                'date_start' => [
                    'type' => 'string',
                    'description' => 'Optional range start date (YYYY-MM-DD).',
                ],
                'date_end' => [
                    'type' => 'string',
                    'description' => 'Optional reference/end date (YYYY-MM-DD).',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Optional text search matching article, lot, warehouse, supplier, or client.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 50,
                    'description' => 'Max top articles to return (1..50, default 25).',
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

        $scope = strtolower(trim((string) ($arguments['scope'] ?? 'company')));
        if (!in_array($scope, WarehouseHubService::VALID_SCOPES, true)) {
            $errors[] = 'Invalid scope. Allowed: company, client, packaging.';
        }

        $articleCategory = trim((string) ($arguments['article_category'] ?? 'all'));
        if (!in_array($articleCategory, WarehouseHubService::VALID_CATEGORIES, true)) {
            $errors[] = 'Invalid article_category. Allowed: all, FishType, GuanoType, PackageType.';
        }

        $status = strtolower(trim((string) ($arguments['status'] ?? 'in_stock')));
        if (!in_array($status, WarehouseHubService::VALID_STATUSES, true)) {
            $errors[] = 'Invalid status. Allowed: in_stock, all, partially_out, depleted.';
        }

        $valuationMode = strtolower(trim((string) ($arguments['valuation_mode'] ?? 'auto')));
        if (!in_array($valuationMode, WarehouseValuationService::VALID_VALUATION_MODES, true)) {
            $errors[] = 'Invalid valuation_mode. Allowed: auto, ongoing, dated, historical.';
        }

        $warehouseIds = [];
        if (isset($arguments['warehouse_ids'])) {
            if (!is_array($arguments['warehouse_ids'])) {
                $errors[] = 'warehouse_ids must be an array of integers.';
            } else {
                $warehouseIds = $this->warehouseHub->parseWarehouseIds($arguments['warehouse_ids']);
            }
        }

        $clientId = null;
        if (isset($arguments['client_id']) && $arguments['client_id'] !== null && $arguments['client_id'] !== '') {
            $clientId = (int) $arguments['client_id'];
            if ($clientId <= 0) {
                $errors[] = 'client_id must be a positive integer.';
            }
        }

        $dateStart = $this->parseDate($arguments['date_start'] ?? null, 'date_start', $errors);
        $dateEnd = $this->parseDate($arguments['date_end'] ?? null, 'date_end', $errors);

        $search = isset($arguments['search']) ? trim((string) $arguments['search']) : '';
        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 25)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'scope' => $scope,
                'warehouse_ids' => $warehouseIds,
                'article_category' => $articleCategory,
                'client_id' => $clientId,
                'status' => $status,
                'valuation_mode' => $valuationMode,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'search' => $search,
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $limit = (int) ($validatedArguments['limit'] ?? 25);

        $overview = $this->warehouseHub->getOverview($validatedArguments);

        $allMeta = $this->valuation->loadWarehousesMeta();
        $scopedMeta = $this->warehouseHub->resolveScopedWarehouses(
            $allMeta,
            $validatedArguments['scope'],
            $validatedArguments['warehouse_ids'] ?? [],
            $validatedArguments['client_id'] ?? null
        );

        $scopedWarehouses = array_values(array_map(fn (array $wh) => [
            'id' => $wh['id'],
            'name' => $wh['name'],
            'stock_type' => $wh['stock_type'],
            'warehouse_type' => $wh['warehouse_type'],
            'client_id' => $wh['client_id'],
            'client_name' => $wh['client_name'],
            'has_sejour' => $wh['has_sejour'],
        ], $scopedMeta));

        $rawGroups = $overview['groups'] ?? [];
        $allArticles = [];
        $boundedGroups = [];
        $remainingBudget = $limit;
        $totalArticlesCount = 0;

        foreach ($rawGroups as $grp) {
            $grpArticles = $grp['articles'] ?? [];
            $totalArticlesCount += count($grpArticles);

            foreach ($grpArticles as $art) {
                $allArticles[] = $art;
            }

            if ($remainingBudget > 0) {
                $slicedArticles = array_slice($grpArticles, 0, $remainingBudget);
                $remainingBudget -= count($slicedArticles);

                $grpCopy = $grp;
                $grpCopy['articles'] = $slicedArticles;
                $boundedGroups[] = $grpCopy;
            }
        }

        usort($allArticles, static fn (array $a, array $b) => ($b['remaining_qty'] <=> $a['remaining_qty']) ?: strcmp($a['name'], $b['name']));
        $topArticles = array_slice($allArticles, 0, $limit);

        return [
            'ok' => true,
            'tool_kind' => 'warehouse_stock_overview',
            'scope' => $overview['scope'],
            'ref_date' => $overview['ref_date'],
            'date_start' => $overview['date_start'],
            'date_end' => $overview['date_end'],
            'unit' => $overview['unit'],
            'kpis' => $overview['kpis'],
            'category_counts' => $overview['category_counts'],
            'scoped_warehouses' => array_slice($scopedWarehouses, 0, 50),
            'groups' => $boundedGroups,
            'top_articles' => $topArticles,
            'total_articles_count' => $totalArticlesCount,
            'row_count' => count($topArticles),
            'truncated' => $totalArticlesCount > $limit,
            'tables_referenced' => ['warehouses', 'warehouse_balances', 'warehouse_balance_operations', 'fish_types', 'fish_families', 'guano_types', 'package_types'],
        ];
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
