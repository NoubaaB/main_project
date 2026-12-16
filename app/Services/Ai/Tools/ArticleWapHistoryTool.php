<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\WarehouseHubService;
use App\Services\WarehouseValuationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ArticleWapHistoryTool implements AiToolInterface
{
    public function __construct(
        private WarehouseHubService $warehouseHub,
        private WarehouseValuationService $valuation
    ) {}

    public function name(): string
    {
        return 'article_wap_history';
    }

    public function description(): string
    {
        return 'Retrieve historical Weighted Average Price (WAP) series, configured WAP rules overlay, min/max/trend statistics, and volume metrics for a specific fish, guano, or packaging article (by stockable_id or article_name).';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'stockable_type' => [
                    'type' => 'string',
                    'enum' => ['FishType', 'GuanoType', 'PackageType'],
                    'description' => 'Article category type (optional if article_name is provided).',
                ],
                'stockable_id' => [
                    'type' => 'integer',
                    'description' => 'Article ID (optional if article_name is provided).',
                ],
                'article_name' => [
                    'type' => 'string',
                    'description' => 'Article name to auto-resolve against the stockable catalog when stockable_id is unknown.',
                ],
                'scope' => [
                    'type' => 'string',
                    'enum' => WarehouseHubService::VALID_SCOPES_WITH_ALL,
                    'description' => 'Warehouse scope: all (default), company, client, or packaging.',
                ],
                'warehouse_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Optional warehouse IDs filter.',
                ],
                'client_id' => [
                    'type' => 'integer',
                    'description' => 'Optional client ID filter.',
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
                    'maximum' => 60,
                    'description' => 'Max series points to return (1..60, default 36).',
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

        $stockableType = null;
        if (isset($arguments['stockable_type']) && trim((string) $arguments['stockable_type']) !== '') {
            $rawType = trim((string) $arguments['stockable_type']);
            if (!in_array($rawType, ['FishType', 'GuanoType', 'PackageType'], true)) {
                $errors[] = 'Invalid stockable_type. Allowed: FishType, GuanoType, PackageType.';
            } else {
                $stockableType = $rawType;
            }
        }

        $stockableId = isset($arguments['stockable_id']) && $arguments['stockable_id'] !== null && $arguments['stockable_id'] !== ''
            ? (int) $arguments['stockable_id']
            : null;
        if ($stockableId !== null && $stockableId <= 0) {
            $errors[] = 'stockable_id must be a positive integer.';
        }

        $articleName = isset($arguments['article_name']) ? trim((string) $arguments['article_name']) : '';
        if (($stockableId === null || $stockableId <= 0) && $articleName === '') {
            $errors[] = 'Provide either stockable_id or article_name.';
        }

        $scope = strtolower(trim((string) ($arguments['scope'] ?? 'all')));
        if (!in_array($scope, WarehouseHubService::VALID_SCOPES_WITH_ALL, true)) {
            $errors[] = 'Invalid scope. Allowed: all, company, client, packaging.';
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

        $granularity = strtolower(trim((string) ($arguments['granularity'] ?? 'monthly')));
        if (!in_array($granularity, ['daily', 'monthly', 'yearly'], true)) {
            $errors[] = 'Invalid granularity. Allowed: daily, monthly, yearly.';
        }

        $limit = max(1, min(60, (int) ($arguments['limit'] ?? 36)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'stockable_type' => $stockableType,
                'stockable_id' => $stockableId,
                'article_name' => $articleName,
                'scope' => $scope,
                'warehouse_ids' => $warehouseIds,
                'client_id' => $clientId,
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
        $resolvedType = $validatedArguments['stockable_type'] ?? 'FishType';
        $resolvedId = (int) ($validatedArguments['stockable_id'] ?? 0);
        $articleName = trim((string) ($validatedArguments['article_name'] ?? ''));

        if ($resolvedId <= 0 && $articleName !== '') {
            $resolved = $this->resolveArticleByName($articleName, $validatedArguments['stockable_type'] ?? null);
            if ($resolved === null) {
                return [
                    'ok' => false,
                    'tool_kind' => 'article_wap_history',
                    'error' => "Could not resolve any article matching '{$articleName}'.",
                ];
            }
            $resolvedType = $resolved['stockable_type'];
            $resolvedId = $resolved['stockable_id'];
        }

        $history = $this->warehouseHub->getArticleWapHistory([
            'stockable_type' => $resolvedType,
            'stockable_id' => $resolvedId,
            'scope' => $validatedArguments['scope'] ?? 'all',
            'warehouse_ids' => $validatedArguments['warehouse_ids'] ?? [],
            'client_id' => $validatedArguments['client_id'] ?? null,
            'date_start' => $validatedArguments['date_start'] ?? null,
            'date_end' => $validatedArguments['date_end'] ?? null,
            'granularity' => $validatedArguments['granularity'] ?? 'monthly',
        ]);

        $limit = (int) ($validatedArguments['limit'] ?? 36);
        $series = $history['series'] ?? [];
        $totalPoints = count($series);
        $truncated = $totalPoints > $limit;
        if ($truncated) {
            // Keep the most recent chronological buckets
            $series = array_slice($series, -$limit);
        }

        return [
            'ok' => true,
            'tool_kind' => 'article_wap_history',
            'article' => $history['article'] ?? null,
            'scope' => $history['scope'] ?? 'all',
            'granularity' => $history['granularity'] ?? 'monthly',
            'date_start' => $history['date_start'] ?? null,
            'date_end' => $history['date_end'] ?? null,
            'summary' => $history['summary'] ?? [],
            'series' => $series,
            'total_series_points' => $totalPoints,
            'row_count' => count($series),
            'truncated' => $truncated,
            'tables_referenced' => ['warehouse_balances', 'warehouse_balance_operations', 'fish_type_waps', 'fish_types', 'guano_types', 'package_types'],
        ];
    }

    /**
     * @return array{stockable_type: string, stockable_id: int}|null
     */
    private function resolveArticleByName(string $needle, ?string $preferredType): ?array
    {
        $catalog = $this->valuation->loadStockableCatalog();
        $needleLower = mb_strtolower(trim($needle), 'UTF-8');

        $buckets = match ($preferredType) {
            'FishType' => ['FishType' => $catalog['fish'] ?? []],
            'GuanoType' => ['GuanoType' => $catalog['guano'] ?? []],
            'PackageType' => ['PackageType' => $catalog['package'] ?? []],
            default => [
                'FishType' => $catalog['fish'] ?? [],
                'GuanoType' => $catalog['guano'] ?? [],
                'PackageType' => $catalog['package'] ?? [],
            ],
        };

        $bestMatch = null;
        $bestScore = 0;

        foreach ($buckets as $type => $items) {
            foreach ($items as $id => $item) {
                $candidates = array_filter([
                    (string) ($item['name'] ?? ''),
                    (string) ($item['name_fr'] ?? ''),
                ]);
                foreach ($candidates as $cand) {
                    $candLower = mb_strtolower(trim($cand), 'UTF-8');
                    if ($candLower === '') {
                        continue;
                    }
                    $score = 0;
                    if ($candLower === $needleLower) {
                        $score = 100;
                    } elseif (str_starts_with($candLower, $needleLower)) {
                        $score = 70;
                    } elseif (str_contains($candLower, $needleLower)) {
                        $score = 40;
                    }
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestMatch = ['stockable_type' => $type, 'stockable_id' => (int) $id];
                    }
                }
            }
        }

        if ($bestMatch !== null) {
            return $bestMatch;
        }

        // Cross-locale fallback across name_fr / name_en / name_es / name_in_invoice
        $tableMap = match ($preferredType) {
            'FishType' => ['FishType' => 'fish_types'],
            'GuanoType' => ['GuanoType' => 'guano_types'],
            'PackageType' => ['PackageType' => 'package_types'],
            default => [
                'FishType' => 'fish_types',
                'GuanoType' => 'guano_types',
                'PackageType' => 'package_types',
            ],
        };

        $like = '%' . $needle . '%';
        foreach ($tableMap as $type => $table) {
            $id = DB::table($table)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($like) {
                    $q->where('name_fr', 'like', $like)
                        ->orWhere('name_en', 'like', $like)
                        ->orWhere('name_es', 'like', $like)
                        ->orWhere('name_in_invoice', 'like', $like);
                })
                ->value('id');

            if ($id) {
                return ['stockable_type' => $type, 'stockable_id' => (int) $id];
            }
        }

        return null;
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
