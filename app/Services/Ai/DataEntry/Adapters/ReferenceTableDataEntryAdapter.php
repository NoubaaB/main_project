<?php

namespace App\Services\Ai\DataEntry\Adapters;

use App\Models\AiDataEntryBatch;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\Corporal;
use App\Models\Fishery;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Section;
use App\Models\Ship;
use App\Models\SparePartCategory;
use App\Models\Supplier;
use App\Models\Truck;
use App\Models\Warehouse;
use App\Models\WarehouseCategory;
use App\Services\Ai\DataEntry\DataEntryAdapterInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Config-driven metadata adapter for allowlisted ERP reference & master tables.
 *
 * Every table entry is explicitly verified against its actual Eloquent model,
 * physical DB columns, foreign keys, unique keys, and SoftDeletes support.
 */
class ReferenceTableDataEntryAdapter implements DataEntryAdapterInterface
{
    /**
     * Authoritative definition map for allowlisted reference tables.
     *
     * @var array<string, array<string, mixed>>
     */
    private const DEFINITIONS = [
        'fish_types' => [
            'model' => FishType::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.fish', 'settings.manage'],
                'update' => ['settings.fish', 'settings.manage'],
                'upsert' => ['settings.fish', 'settings.manage'],
            ],
            'unique_fields' => ['name_fr'],
            'require_any_of' => ['name_fr', 'name_en', 'name_es', 'name_in_invoice'],
            'name_alias_targets' => ['name_fr', 'name_en'],
            'fields' => [
                'name_fr' => ['type' => 'string', 'max' => 255],
                'name_en' => ['type' => 'string', 'max' => 255],
                'name_es' => ['type' => 'string', 'max' => 255],
                'name_in_invoice' => ['type' => 'string', 'max' => 255],
                'scientific_name' => ['type' => 'string', 'max' => 255],
                'description' => ['type' => 'string', 'max' => 2000],
                'process' => ['type' => 'string', 'max' => 100],
                'type' => ['type' => 'string', 'max' => 100],
                'fish_family_id' => ['type' => 'integer', 'fk' => 'fish_families.id'],
                'fish_process_type_id' => ['type' => 'integer', 'fk' => 'fish_process_types.id'],
                'productivity_color' => ['type' => 'string', 'max' => 32],
            ],
        ],
        'fish_families' => [
            'model' => FishFamily::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.fish', 'settings.manage'],
                'update' => ['settings.fish', 'settings.manage'],
                'upsert' => ['settings.fish', 'settings.manage'],
            ],
            'unique_fields' => ['name_fr'],
            'require_any_of' => ['name_fr', 'name_en', 'name_es'],
            'name_alias_targets' => ['name_fr', 'name_en'],
            'fields' => [
                'name_fr' => ['type' => 'string', 'max' => 255],
                'name_en' => ['type' => 'string', 'max' => 255],
                'name_es' => ['type' => 'string', 'max' => 255],
            ],
        ],
        'fish_process_types' => [
            'model' => FishProcessType::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.fish', 'settings.manage'],
                'update' => ['settings.fish', 'settings.manage'],
                'upsert' => ['settings.fish', 'settings.manage'],
            ],
            'unique_fields' => ['name'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'description' => ['type' => 'string', 'max' => 2000],
                'productivity_color' => ['type' => 'string', 'max' => 32],
            ],
        ],
        'package_types' => [
            'model' => PackageType::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.packages', 'settings.manage'],
                'update' => ['settings.packages', 'settings.manage'],
                'upsert' => ['settings.packages', 'settings.manage'],
            ],
            'unique_fields' => ['name_fr'],
            'require_any_of' => ['name_fr', 'name_en', 'name_es', 'name_in_invoice', 'size'],
            'name_alias_targets' => ['name_fr', 'name_en'],
            'fields' => [
                'name_fr' => ['type' => 'string', 'max' => 255],
                'name_en' => ['type' => 'string', 'max' => 255],
                'name_es' => ['type' => 'string', 'max' => 255],
                'name_in_invoice' => ['type' => 'string', 'max' => 255],
                'size' => ['type' => 'decimal', 'min' => 0],
                'description' => ['type' => 'string', 'max' => 2000],
                'type_emballage' => ['type' => 'string', 'max' => 100],
            ],
        ],
        'guano_types' => [
            'model' => GuanoType::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.guano', 'settings.manage'],
                'update' => ['settings.guano', 'settings.manage'],
                'upsert' => ['settings.guano', 'settings.manage'],
            ],
            'unique_fields' => ['name_fr'],
            'require_any_of' => ['name_fr', 'name_en', 'name_es', 'name_in_invoice'],
            'name_alias_targets' => ['name_fr', 'name_en'],
            'fields' => [
                'name_fr' => ['type' => 'string', 'max' => 255],
                'name_en' => ['type' => 'string', 'max' => 255],
                'name_es' => ['type' => 'string', 'max' => 255],
                'name_in_invoice' => ['type' => 'string', 'max' => 255],
                'scientific_name' => ['type' => 'string', 'max' => 255],
                'description' => ['type' => 'string', 'max' => 2000],
                'process' => ['type' => 'string', 'max' => 100],
            ],
        ],
        'sections' => [
            'model' => Section::class,
            'module' => 'workforce',
            'perms' => [
                'insert' => ['workforce.sections', 'workforce.create'],
                'update' => ['workforce.sections', 'workforce.edit'],
                'upsert' => ['workforce.sections', 'workforce.create', 'workforce.edit'],
            ],
            'unique_fields' => ['name'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'daily_price' => ['type' => 'decimal', 'min' => 0, 'default' => 0],
                'is_price_modifiable' => ['type' => 'boolean', 'default' => true],
            ],
        ],
        'corporals' => [
            'model' => Corporal::class,
            'module' => 'workforce',
            'perms' => [
                'insert' => ['workforce.corporals', 'workforce.create'],
                'update' => ['workforce.corporals', 'workforce.edit'],
                'upsert' => ['workforce.corporals', 'workforce.create', 'workforce.edit'],
            ],
            'unique_fields' => ['full_name'],
            'name_alias_targets' => ['full_name'],
            'fields' => [
                'full_name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'sex' => ['type' => 'string', 'max' => 32],
                'cni' => ['type' => 'string', 'max' => 64],
                'is_quinzaine' => ['type' => 'boolean', 'default' => false],
                'daily_price' => ['type' => 'decimal', 'min' => 0, 'default' => 0],
            ],
        ],
        'charge_categories' => [
            'model' => ChargeCategory::class,
            'module' => 'charges',
            'perms' => [
                'insert' => ['settings.charges', 'settings.manage'],
                'update' => ['settings.charges', 'settings.manage'],
                'upsert' => ['settings.charges', 'settings.manage'],
            ],
            'unique_fields' => ['name'],
            'require_any_of' => ['name', 'name_fr', 'name_en', 'name_es'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255],
                'name_fr' => ['type' => 'string', 'max' => 255],
                'name_en' => ['type' => 'string', 'max' => 255],
                'name_es' => ['type' => 'string', 'max' => 255],
                'description' => ['type' => 'string', 'max' => 2000],
                'enable_reception_tracking_number' => ['type' => 'boolean'],
                'enable_tracking_onp_numbers' => ['type' => 'boolean'],
                'enable_fishery_id' => ['type' => 'boolean'],
                'enable_ship_id' => ['type' => 'boolean'],
                'enable_origin_id' => ['type' => 'boolean'],
                'enable_truck_id' => ['type' => 'boolean'],
                'enable_suppliers' => ['type' => 'boolean'],
                'is_production' => ['type' => 'boolean'],
                'enable_invoices' => ['type' => 'boolean'],
            ],
        ],
        'fisheries' => [
            'model' => Fishery::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.manage'],
                'update' => ['settings.manage'],
                'upsert' => ['settings.manage'],
            ],
            'unique_fields' => ['name'],
            'require_any_of' => ['name', 'name_fr', 'name_en', 'name_es'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255],
                'name_fr' => ['type' => 'string', 'max' => 255],
                'name_en' => ['type' => 'string', 'max' => 255],
                'name_es' => ['type' => 'string', 'max' => 255],
            ],
        ],
        'origins' => [
            'model' => Origin::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.manage'],
                'update' => ['settings.manage'],
                'upsert' => ['settings.manage'],
            ],
            'unique_fields' => ['name'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'description' => ['type' => 'string', 'max' => 2000],
            ],
        ],
        'ships' => [
            'model' => Ship::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.manage'],
                'update' => ['settings.manage'],
                'upsert' => ['settings.manage'],
            ],
            'unique_fields' => ['name'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'imo_number' => ['type' => 'string', 'max' => 100],
            ],
        ],
        'trucks' => [
            'model' => Truck::class,
            'module' => 'settings',
            'perms' => [
                'insert' => ['settings.manage'],
                'update' => ['settings.manage'],
                'upsert' => ['settings.manage'],
            ],
            'unique_fields' => ['registration_plate'],
            'name_alias_targets' => ['registration_plate'],
            'fields' => [
                'registration_plate' => ['type' => 'string', 'max' => 100, 'required' => true],
            ],
        ],
        'spare_part_categories' => [
            'model' => SparePartCategory::class,
            'module' => 'spare_parts',
            'perms' => [
                'insert' => ['spare_parts.create'],
                'update' => ['spare_parts.edit'],
                'upsert' => ['spare_parts.create', 'spare_parts.edit'],
            ],
            'unique_fields' => ['name'],
            'require_any_of' => ['name', 'name_fr', 'name_en', 'name_es'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 150],
                'name_fr' => ['type' => 'string', 'max' => 150],
                'name_en' => ['type' => 'string', 'max' => 150],
                'name_es' => ['type' => 'string', 'max' => 150],
                'code' => ['type' => 'string', 'max' => 40],
                'icon' => ['type' => 'string', 'max' => 80],
                'color' => ['type' => 'string', 'max' => 32],
                'description' => ['type' => 'string', 'max' => 2000],
            ],
        ],
        'warehouse_categories' => [
            'model' => WarehouseCategory::class,
            'module' => 'warehouses',
            'perms' => [
                'insert' => ['settings.warehouses', 'settings.manage'],
                'update' => ['settings.warehouses', 'settings.manage'],
                'upsert' => ['settings.warehouses', 'settings.manage'],
            ],
            'unique_fields' => ['name'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'description' => ['type' => 'string', 'max' => 2000],
            ],
        ],
        'warehouses' => [
            'model' => Warehouse::class,
            'module' => 'warehouses',
            'perms' => [
                'insert' => ['warehouses.create'],
                'update' => ['warehouses.edit'],
                'upsert' => ['warehouses.create', 'warehouses.edit'],
            ],
            'unique_fields' => ['name'],
            'fields' => [
                'name' => ['type' => 'string', 'max' => 255, 'required' => true],
                'description' => ['type' => 'string', 'max' => 2000],
                'warehouse_category_id' => ['type' => 'integer', 'fk' => 'warehouse_categories.id'],
                'warehouse_type' => ['type' => 'enum', 'values' => ['FishType', 'GuanoType', 'PackageType']],
                'stock_type' => ['type' => 'enum', 'values' => Warehouse::STOCK_TYPES, 'default' => Warehouse::STOCK_TYPE_COMPANY],
                'client_id' => ['type' => 'integer', 'fk' => 'clients.id'],
                'supplier_id' => ['type' => 'integer', 'fk' => 'suppliers.id'],
                'has_sejour' => ['type' => 'boolean', 'default' => false],
                'operation_service_fee' => ['type' => 'decimal', 'min' => 0, 'default' => 0],
                'is_allow_price' => ['type' => 'boolean', 'default' => false],
                'allow_production_effect' => ['type' => 'boolean', 'default' => false],
                'is_carton_source' => ['type' => 'boolean', 'default' => false],
            ],
        ],
    ];

    /**
     * @var array<string, mixed>
     */
    private array $definition;

    public function __construct(
        private readonly string $table
    ) {
        $clean = strtolower(trim($table));
        if (!isset(self::DEFINITIONS[$clean])) {
            throw new InvalidArgumentException("Reference table '{$table}' is not allowlisted.");
        }
        $this->definition = self::DEFINITIONS[$clean];
    }

    /**
     * @return array<int, string>
     */
    public static function supportedTables(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public function tableName(): string
    {
        return strtolower(trim($this->table));
    }

    public function moduleKey(): string
    {
        return (string) $this->definition['module'];
    }

    public function requiredPermissions(string $operation = 'insert'): array
    {
        return $this->definition['perms'][$operation] ?? $this->definition['perms']['insert'];
    }

    public function requiredMutationPermissions(string $operation = 'insert', int $rowCount = 1): array
    {
        $perms = ['ai.mutations.propose', 'ai.mutations.execute'];
        if ($rowCount > 1) {
            $perms[] = 'ai.mutations.bulk';
        }
        $highImpactThreshold = max(1, (int) config('ai_mutations.high_impact_row_threshold', 10));
        if ($rowCount >= $highImpactThreshold) {
            $perms[] = 'ai.mutations.high_impact';
        }

        return $perms;
    }

    public function allowedOperations(): array
    {
        return [
            AiDataEntryBatch::OP_INSERT,
            AiDataEntryBatch::OP_UPSERT,
            AiDataEntryBatch::OP_UPDATE,
        ];
    }

    public function writableFieldsMetadata(): array
    {
        return $this->definition['fields'];
    }

    public function uniqueKeyFields(): array
    {
        return $this->definition['unique_fields'];
    }

    public function supportsSynthetic(): bool
    {
        return true;
    }

    public function validateAndNormalizeRow(array $row, int $rowNumber, array $context = []): array
    {
        $errors = [];
        $warnings = [];
        $operation = strtolower((string) ($context['operation_type'] ?? AiDataEntryBatch::OP_INSERT));

        // Map generic `name` / `plate` convenience aliases when target table uses localized/other columns
        $working = $row;
        if (isset($working['name']) && trim((string) $working['name']) !== '') {
            foreach (($this->definition['name_alias_targets'] ?? []) as $targetCol) {
                if (!isset($working[$targetCol]) || trim((string) $working[$targetCol]) === '') {
                    $working[$targetCol] = $working['name'];
                }
            }
        }
        if ($this->tableName() === 'trucks' && isset($working['plate']) && empty($working['registration_plate'])) {
            $working['registration_plate'] = $working['plate'];
        }

        // Normalize multi-lang name fallback for models that also have a `name` column
        if (isset($this->definition['fields']['name']) && (!isset($working['name']) || trim((string) $working['name']) === '')) {
            $fallbackName = trim((string) ($working['name_fr'] ?? $working['name_en'] ?? $working['name_es'] ?? ''));
            if ($fallbackName !== '') {
                $working['name'] = $fallbackName;
            }
        }

        $normalized = [];
        foreach ($this->definition['fields'] as $field => $meta) {
            $hasKey = array_key_exists($field, $working);
            $rawVal = $working[$field] ?? null;

            if (($rawVal === null || $rawVal === '') && $operation !== AiDataEntryBatch::OP_UPDATE && array_key_exists('default', $meta)) {
                $rawVal = $meta['default'];
                $hasKey = true;
            }

            if (!$hasKey || $rawVal === null || $rawVal === '') {
                if (!empty($meta['required']) && $operation !== AiDataEntryBatch::OP_UPDATE) {
                    $errors[$field][] = "Row {$rowNumber}: '{$field}' is required.";
                } elseif ($hasKey && $rawVal === '') {
                    $normalized[$field] = null;
                }
                continue;
            }

            $type = $meta['type'] ?? 'string';
            if ($type === 'string') {
                $str = trim((string) $rawVal);
                $max = (int) ($meta['max'] ?? 255);
                if (mb_strlen($str, 'UTF-8') > $max) {
                    $errors[$field][] = "Row {$rowNumber}: '{$field}' exceeds {$max} characters.";
                    continue;
                }
                $normalized[$field] = $str;
            } elseif ($type === 'integer') {
                if (!is_numeric($rawVal) || (int) $rawVal <= 0) {
                    $errors[$field][] = "Row {$rowNumber}: '{$field}' must be a positive integer.";
                    continue;
                }
                $intVal = (int) $rawVal;
                if (!empty($meta['fk'])) {
                    [$fkTable, $fkCol] = explode('.', (string) $meta['fk'], 2);
                    $exists = DB::table($fkTable)
                        ->where($fkCol, $intVal)
                        ->whereNull('deleted_at')
                        ->exists();
                    if (!$exists) {
                        $errors[$field][] = "Row {$rowNumber}: '{$field}' (#{$intVal}) does not exist in {$fkTable}.";
                        continue;
                    }
                }
                $normalized[$field] = $intVal;
            } elseif ($type === 'decimal') {
                if (!is_numeric($rawVal)) {
                    $errors[$field][] = "Row {$rowNumber}: '{$field}' must be numeric.";
                    continue;
                }
                $num = (float) $rawVal;
                if (!is_finite($num) || (isset($meta['min']) && $num < (float) $meta['min'])) {
                    $errors[$field][] = "Row {$rowNumber}: '{$field}' must be >= " . ($meta['min'] ?? 0) . '.';
                    continue;
                }
                $normalized[$field] = round($num, 2);
            } elseif ($type === 'boolean') {
                $boolVal = filter_var($rawVal, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($boolVal === null) {
                    $errors[$field][] = "Row {$rowNumber}: Invalid boolean value for '{$field}'.";
                    continue;
                }
                $normalized[$field] = $boolVal;
            } elseif ($type === 'enum') {
                $str = trim((string) $rawVal);
                $allowed = $meta['values'] ?? [];
                if (!in_array($str, $allowed, true)) {
                    $errors[$field][] = "Row {$rowNumber}: Invalid value '{$str}' for '{$field}'. Allowed: " . implode(', ', $allowed) . '.';
                    continue;
                }
                $normalized[$field] = $str;
            }
        }

        if ($operation !== AiDataEntryBatch::OP_UPDATE && !empty($this->definition['require_any_of'])) {
            $anyPresent = false;
            foreach ($this->definition['require_any_of'] as $candidate) {
                if (isset($normalized[$candidate]) && trim((string) $normalized[$candidate]) !== '') {
                    $anyPresent = true;
                    break;
                }
            }
            if (!$anyPresent) {
                $list = implode(', ', $this->definition['require_any_of']);
                $errors['name'][] = "Row {$rowNumber}: At least one of [{$list}] is required.";
            }
        }

        if ($this->tableName() === 'warehouses' && empty($errors)) {
            $stockType = (string) ($normalized['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY);
            if ($stockType === Warehouse::STOCK_TYPE_THIRD_PARTY && empty($normalized['client_id']) && empty($normalized['supplier_id'])) {
                $warnings[] = "Row {$rowNumber}: Third-party warehouse has no client_id or supplier_id linked.";
            }
            $normalized = Warehouse::normalizePayloadForStockType($normalized, $stockType);
        }

        if (!empty($errors)) {
            return [
                'valid' => false,
                'normalized' => [],
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        return [
            'valid' => true,
            'normalized' => $normalized,
            'errors' => [],
            'warnings' => $warnings,
        ];
    }

    public function findDuplicate(array $normalized, array $context = []): ?Model
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = $this->definition['model'];

        // Special case: spare_part_categories checks code first if supplied
        if ($this->tableName() === 'spare_part_categories' && !empty($normalized['code'])) {
            $byCode = $modelClass::query()
                ->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower((string) $normalized['code'], 'UTF-8')])
                ->first();
            if ($byCode) {
                return $byCode;
            }
        }

        // Special case: corporals checks CNI first if supplied
        if ($this->tableName() === 'corporals' && !empty($normalized['cni'])) {
            $byCni = $modelClass::query()
                ->whereRaw('LOWER(TRIM(cni)) = ?', [mb_strtolower((string) $normalized['cni'], 'UTF-8')])
                ->first();
            if ($byCni) {
                return $byCni;
            }
        }

        foreach ($this->uniqueKeyFields() as $field) {
            $val = $normalized[$field] ?? null;
            if ($val === null || trim((string) $val) === '') {
                continue;
            }

            $match = $modelClass::query()
                ->whereRaw("LOWER(TRIM({$field})) = ?", [mb_strtolower(trim((string) $val), 'UTF-8')])
                ->first();
            if ($match) {
                return $match;
            }
        }

        // Fallback name matching for multilingual tables when primary name_fr wasn't passed
        foreach (($this->definition['require_any_of'] ?? []) as $altField) {
            $val = $normalized[$altField] ?? null;
            if ($val !== null && trim((string) $val) !== '') {
                $match = $modelClass::query()
                    ->whereRaw("LOWER(TRIM({$altField})) = ?", [mb_strtolower(trim((string) $val), 'UTF-8')])
                    ->first();
                if ($match) {
                    return $match;
                }
            }
        }

        return null;
    }

    public function insertRow(array $normalized, array $context = []): Model
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = $this->definition['model'];

        return $modelClass::create($normalized);
    }

    public function updateRow(Model $existing, array $normalized, array $context = []): Model
    {
        if ($existing instanceof Warehouse && isset($normalized['stock_type'])) {
            $existing->validateStockTypeTransition((string) $normalized['stock_type']);
        }

        $allowedFields = array_keys($this->definition['fields']);
        $safePayload = array_intersect_key($normalized, array_flip($allowedFields));

        $existing->fill($safePayload);
        $existing->save();

        return $existing->fresh() ?? $existing;
    }

    public function captureBeforeSnapshot(Model $existing): array
    {
        $before = [];
        foreach (array_keys($this->definition['fields']) as $field) {
            $before[$field] = $existing->getAttribute($field);
        }

        return [
            'id' => (int) $existing->getKey(),
            'before' => $before,
        ];
    }

    public function compensateInsertedIds(array $ids): array
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = $this->definition['model'];
        $usesSoftDeletes = in_array(SoftDeletes::class, class_uses_recursive($modelClass), true);

        if (!$usesSoftDeletes) {
            return [
                'reverted_count' => 0,
                'skipped_ids' => array_values($ids),
                'errors' => ["Table '{$this->tableName()}' does not use SoftDeletes; automatic delete compensation skipped to prevent hard deletes."],
            ];
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($v) => $v > 0)));
        if (empty($cleanIds)) {
            return ['reverted_count' => 0, 'skipped_ids' => [], 'errors' => []];
        }

        $records = $modelClass::whereIn('id', $cleanIds)->get();
        $foundIds = $records->pluck('id')->map(fn ($v) => (int) $v)->all();
        $skipped = array_values(array_diff($cleanIds, $foundIds));
        $reverted = 0;

        foreach ($records as $rec) {
            $rec->delete();
            $reverted++;
        }

        return [
            'reverted_count' => $reverted,
            'skipped_ids' => $skipped,
            'errors' => [],
        ];
    }

    public function compensateUpdatedSnapshots(array $snapshots): array
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = $this->definition['model'];
        $allowedFields = array_keys($this->definition['fields']);
        $reverted = 0;
        $skipped = [];

        foreach ($snapshots as $snap) {
            $id = (int) ($snap['id'] ?? 0);
            $before = is_array($snap['before'] ?? null) ? $snap['before'] : null;
            if ($id <= 0 || $before === null) {
                continue;
            }

            $record = $modelClass::find($id);
            if (!$record) {
                $skipped[] = $id;
                continue;
            }

            $safeBefore = array_intersect_key($before, array_flip($allowedFields));
            $record->fill($safeBefore);
            $record->save();
            $reverted++;
        }

        return [
            'reverted_count' => $reverted,
            'skipped_ids' => $skipped,
            'errors' => [],
        ];
    }
}
