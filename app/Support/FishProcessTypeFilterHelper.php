<?php

namespace App\Support;

use App\Models\FishType;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FishProcessTypeFilterHelper
{
    public const FISH_PROCESS_TYPE_COLUMNS = 'fish_process_type:id,name,productivity_color';

    /**
     * MorphTo eager-load closure for polymorphic `stockable` relations.
     * Loads slim `fish_process_type` on FishType rows while safely ignoring
     * GuanoType, PackageType, and NULL stockables (zero RelationNotFoundException).
     */
    public static function stockableMorphWith(): Closure
    {
        return static function (MorphTo $morphTo): void {
            $morphTo->morphWith([
                FishType::class => [self::FISH_PROCESS_TYPE_COLUMNS],
            ]);
        };
    }

    /**
     * Replace scalar stockable relation entries inside an eager-load array with
     * `'<relation>' => self::stockableMorphWith()`, keeping callers' static
     * relation constants scalar-only.
     *
     * @param  array<int|string, mixed>  $relations
     * @param  string|array<int, string>  $stockableRelations
     * @return array<int|string, mixed>
     */
    public static function withStockableMorph(array $relations, string|array $stockableRelations): array
    {
        $targets = (array) $stockableRelations;
        $morphClosure = self::stockableMorphWith();
        $result = [];
        $matched = [];

        foreach ($relations as $key => $value) {
            if (is_int($key) && is_string($value) && in_array($value, $targets, true)) {
                $result[$value] = $morphClosure;
                $matched[$value] = true;
            } else {
                $result[$key] = $value;
            }
        }

        foreach ($targets as $target) {
            if (!isset($matched[$target]) && !array_key_exists($target, $result)) {
                $result[$target] = $morphClosure;
            }
        }

        return $result;
    }

    /**
     * Parse `fish_process_type_id` (int or comma-separated) and `fish_process_type_ids`
     * (array or comma-separated) from a Request into deduplicated positive integers.
     *
     * @return array<int, int>
     */
    public static function parseProcessTypeIds(Request $request): array
    {
        $ids = [];

        foreach (['fish_process_type_id', 'fish_process_type_ids'] as $param) {
            $raw = $request->input($param);
            if ($raw === null || $raw === '' || $raw === []) {
                continue;
            }

            $items = is_array($raw) ? $raw : [$raw];
            foreach ($items as $item) {
                if (is_array($item) || is_object($item) || is_bool($item) || $item === null) {
                    continue;
                }
                foreach (explode(',', (string) $item) as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '' && ctype_digit($trimmed)) {
                        $intVal = (int) $trimmed;
                        if ($intVal > 0) {
                            $ids[] = $intVal;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Constrain a detail query or HasMany relation to active detail rows pointing
     * to a non-deleted FishType whose `fish_process_type_id` matches `$processTypeIds`.
     *
     * Accepts `Builder|Relation` because `whereHas()` passes an Eloquent `Builder`
     * whereas `$query->with([$detailRelation => ...])` passes a `Relation` (`HasMany`).
     * Safe for BOTH `'FishType'` morph alias and `'App\Models\FishType'` FQCN,
     * and cross-DB safe for SQLite and MariaDB/MySQL.
     *
     * @param  array<int, int>  $processTypeIds
     */
    private static function applyDetailConstraint(
        Builder|Relation $detailQuery,
        string $detailTable,
        array $processTypeIds
    ): void {
        $stockableTypes = ['FishType', FishType::class];

        $detailQuery
            ->whereIn("{$detailTable}.stockable_type", $stockableTypes)
            ->whereExists(static function ($sub) use ($detailTable, $processTypeIds): void {
                $sub->select(DB::raw(1))
                    ->from('fish_types')
                    ->whereColumn('fish_types.id', "{$detailTable}.stockable_id")
                    ->whereNull('fish_types.deleted_at')
                    ->whereIn('fish_types.fish_process_type_id', $processTypeIds);
            });
    }

    /**
     * Filter a parent Eloquent query (Charge, Production, Shipping) to records that have
     * at least one active detail row pointing to a non-deleted FishType whose
     * `fish_process_type_id` matches `$processTypeIds`, and constrain the eager-loaded
     * `$detailRelation` so each returned parent only includes matching detail rows while
     * preserving all nested eager-loaded sub-relations (e.g. `stockable.fish_process_type`,
     * `warehouse`, `packageType`, `detail*Category`).
     *
     * Safe for BOTH `'FishType'` morph alias and `'App\Models\FishType'` FQCN,
     * and cross-DB safe for SQLite and MariaDB/MySQL.
     *
     * @param  array<int, int>  $processTypeIds
     */
    public static function applyFishProcessTypeFilter(
        Builder $query,
        string $detailRelation,
        string $detailTable,
        array $processTypeIds
    ): Builder {
        if (empty($processTypeIds)) {
            return $query;
        }

        return $query
            ->whereHas($detailRelation, static function (Builder $detailQuery) use ($detailTable, $processTypeIds): void {
                self::applyDetailConstraint($detailQuery, $detailTable, $processTypeIds);
            })
            ->with([
                $detailRelation => static function (Relation $detailQuery) use ($detailTable, $processTypeIds): void {
                    self::applyDetailConstraint($detailQuery, $detailTable, $processTypeIds);
                },
            ]);
    }

    /**
     * Build a clean Request from GraphQL query arguments, dropping null optional arguments
     * and stripping `all: false` so controllers don't treat `all: false` as `all: true`.
     *
     * @param  array<string, mixed>  $args
     */
    public static function graphqlListRequest(array $args): Request
    {
        $filtered = array_filter($args, static fn ($value): bool => $value !== null);
        if (array_key_exists('all', $filtered) && !$filtered['all']) {
            unset($filtered['all']);
        }

        return new Request($filtered);
    }
}
