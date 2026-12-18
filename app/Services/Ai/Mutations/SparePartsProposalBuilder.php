<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\Section;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Rules\WarehouseStockScopeRule;
use App\Services\SpareParts\SparePartsDomainService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Server-side validated proposal builder for the Stage 4B Spare Parts pilot.
 *
 * Strictly enforces:
 * - Allowlisted Spare Parts actions only (rejects deletes, raw SQL, generic eloquent, other modules).
 * - Strict field allowlists per action (rejects direct `current_stock` updates or unknown fields).
 * - Foreign-key existence & `WarehouseStockScopeRule::SCOPE_SPARE_PARTS` validation.
 * - Duplicate detection (`findCatalogDuplicates`) and stock/adjustment/reversal invariants.
 * - Optimistic concurrency version snapshots (`computePartVersion` / `computeMovementVersion`).
 * - Dynamic risk elevation and human-readable preview summary generation.
 */
class SparePartsProposalBuilder
{
    /**
     * Resolve the configured per-request bulk record cap. 0 or negative means UNLIMITED (no record-count limit).
     */
    private function resolveMaxBulkItems(): int
    {
        return max(0, (int) config('ai_mutations.spare_parts.max_bulk_items', 0));
    }

    private const ENVELOPE_KEYS = [
        'module_key',
        'action_name',
        'action',
        'payload',
        'data',
        'duplicate_policy',
        'atomicity_mode',
        'conversation_id',
        'ai_message_id',
        'agent_run_id',
        'idempotency_key',
        'expires_at',
        'summary',
    ];

    private const PROHIBITED_PAYLOAD_KEYS = [
        'hard_delete',
        'raw_sql',
        'generic_eloquent',
        'sql',
        'query',
        'eloquent',
        'force_delete',
        'supplier_invoice_id',
        'client_invoice_id',
        'created_by',
    ];

    private const CREATE_ALLOWLIST = [
        'reference',
        'oem_reference',
        'barcode',
        'name',
        'spare_part_category_id',
        'supplier_id',
        'warehouse_id',
        'bin_location',
        'brand',
        'machine_compatibility',
        'unit',
        'current_stock',
        'min_stock',
        'max_stock',
        'unit_price',
        'condition',
        'is_active',
        'notes',
    ];

    private const STOCK_IN_ALLOWLIST = [
        'spare_part_id',
        'id',
        'part_reference',
        'reference',
        'movement_reference',
        'quantity',
        'unit_cost',
        'update_unit_price',
        'supplier_id',
        'date',
        'reason',
        'notes',
    ];

    private const STOCK_OUT_ALLOWLIST = [
        'spare_part_id',
        'id',
        'part_reference',
        'reference',
        'movement_reference',
        'quantity',
        'workforce_id',
        'section_id',
        'recipient_name',
        'machine_name',
        'work_order_ref',
        'date',
        'reason',
        'notes',
    ];

    private const RETURN_ALLOWLIST = [
        'spare_part_id',
        'id',
        'part_reference',
        'reference',
        'movement_reference',
        'quantity',
        'unit_cost',
        'workforce_id',
        'section_id',
        'recipient_name',
        'machine_name',
        'work_order_ref',
        'date',
        'reason',
        'notes',
    ];

    private const ADJUST_ALLOWLIST = [
        'spare_part_id',
        'id',
        'part_reference',
        'reference',
        'movement_reference',
        'quantity',
        'new_stock',
        'direction',
        'unit_cost',
        'workforce_id',
        'section_id',
        'recipient_name',
        'machine_name',
        'work_order_ref',
        'date',
        'reason',
        'notes',
    ];

    private const REVERSE_ALLOWLIST = [
        'movement_id',
        'spare_part_movement_id',
        'id',
        'movement_reference',
        'reference',
        'voucher_reference',
        'date',
        'reason',
        'notes',
    ];

    public function __construct(
        private SparePartsDomainService $domainService,
        private AiMutationProposalService $proposalService,
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService
    ) {}

    /**
     * Validate input, compute impact preview & version snapshots, and stage a proposal
     * in `awaiting_confirmation` state (never executing business mutations).
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $context
     */
    public function propose(
        User $user,
        array $input,
        ?Request $request = null,
        array $context = []
    ): AiMutationProposal {
        $moduleKey = trim((string) ($input['module_key'] ?? SparePartsMutationCatalog::MODULE_KEY));
        $actionName = trim((string) ($input['action_name'] ?? $input['action'] ?? ''));

        if (isset($input['operation_type'])) {
            $rawOp = strtolower(trim((string) $input['operation_type']));
            if ($this->guard->isProhibitedOperation($rawOp)) {
                $this->auditService->record('prohibited_operation_blocked', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                    'permission_granted' => false,
                    'result_status' => 'blocked',
                    'error_message' => "Operation type '{$rawOp}' is strictly prohibited.",
                    'request' => $request,
                ]);
                throw new InvalidArgumentException("Operation type '{$rawOp}' is strictly prohibited.");
            }
            if (in_array($rawOp, ['delete', 'soft_delete'], true)) {
                $this->recordScopeViolation($user, $moduleKey, $actionName, 'Delete operations are not allowed in Stage 4B Spare Parts pilot.', $request);
                throw new InvalidArgumentException('Delete operations are not allowed in Stage 4B Spare Parts pilot.');
            }
        }

        if (isset($input['table'])) {
            $rawTable = strtolower(trim((string) $input['table']));
            if ($rawTable !== '' && !in_array($rawTable, ['spare_parts', 'spare_part_movements'], true)) {
                $this->recordScopeViolation($user, $moduleKey, $actionName, "Table '{$rawTable}' is outside the Stage 4B Spare Parts allowlist.", $request);
                throw new InvalidArgumentException("Table '{$rawTable}' is outside the Stage 4B Spare Parts allowlist.");
            }
        }

        if (isset($input['domain_service']) && trim((string) $input['domain_service']) !== SparePartsMutationCatalog::DOMAIN_SERVICE) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, 'Non-allowlisted domain_service rejected.', $request);
            throw new InvalidArgumentException('Only SparePartsDomainService is allowed in Stage 4B.');
        }

        if ($moduleKey !== SparePartsMutationCatalog::MODULE_KEY) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Module '{$moduleKey}' is outside the Stage 4B Spare Parts allowlist.", $request);
            throw new InvalidArgumentException("Module '{$moduleKey}' is not allowlisted for Stage 4B AI mutations.");
        }

        $actionMeta = SparePartsMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Action '{$actionName}' is not in the Stage 4B Spare Parts allowlist.", $request);
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted in Stage 4B Spare Parts pilot.");
        }

        if (!$this->guard->isKillSwitchEnabled()) {
            $this->auditService->record('kill_switch_blocked', $user, [
                'module_key' => $moduleKey,
                'action_name' => $actionName,
                'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch.',
                'request' => $request,
            ]);
            throw new HttpException(423, 'AI mutations are disabled by the global kill switch.', null, [], 423);
        }

        // Pre-check base action permissions BEFORE querying targets to prevent ID/reference probing.
        $basePermCheck = $this->guard->canPropose($user, [
            'operation_type' => $actionMeta['operation_type'],
            'target_count' => $actionMeta['is_bulk'] ? 2 : 1,
            'is_bulk' => $actionMeta['is_bulk'],
            'risk_level' => $actionMeta['default_risk'],
            'required_permissions' => $actionMeta['required_permissions'],
        ]);
        if (!$basePermCheck['allowed']) {
            $this->auditService->record('proposal_denied', $user, [
                'module_key' => $moduleKey,
                'action_name' => $actionName,
                'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                'permissions_checked' => $basePermCheck['checked_permissions'],
                'permission_granted' => false,
                'result_status' => 'denied',
                'error_message' => $basePermCheck['reason'],
                'request' => $request,
            ]);
            throw new HttpException(403, (string) ($basePermCheck['reason'] ?? 'Missing required mutation permissions.'), null, [], 403);
        }

        try {
            $duplicatePolicy = strtolower(trim((string) ($input['duplicate_policy'] ?? 'reject')));
            if (!in_array($duplicatePolicy, $actionMeta['allowed_duplicate_policies'], true)) {
                throw ValidationException::withMessages([
                    'duplicate_policy' => [
                        "Duplicate policy '{$duplicatePolicy}' is not permitted for '{$actionName}'. Allowed: "
                        . implode(', ', $actionMeta['allowed_duplicate_policies']) . '.',
                    ],
                ]);
            }

            $atomicityMode = strtolower(trim((string) ($input['atomicity_mode'] ?? $actionMeta['atomicity_mode'])));
            if ($atomicityMode !== 'all_or_nothing') {
                throw ValidationException::withMessages([
                    'atomicity_mode' => ["Only 'all_or_nothing' atomicity is supported in Stage 4B Spare Parts pilot."],
                ]);
            }

            $rawPayload = $this->extractPayload($input);
            $this->assertNoProhibitedPayloadContent($rawPayload);

            $built = match ($actionName) {
                'create_spare_part' => $this->buildCreatePart($rawPayload),
                'update_spare_part' => $this->buildUpdatePart($rawPayload),
                'stock_in' => $this->buildStockIn($rawPayload),
                'stock_out' => $this->buildStockOut($rawPayload),
                'return_spare_part' => $this->buildReturn($rawPayload),
                'adjust_spare_part_stock' => $this->buildAdjust($rawPayload),
                'reverse_spare_part_movement' => $this->buildReverse($rawPayload),
                'bulk_create_spare_parts' => $this->buildBulkCreateParts($rawPayload, $duplicatePolicy),
                'bulk_spare_part_movements' => $this->buildBulkMovements($rawPayload),
            };

            $requiredPermissions = SparePartsMutationCatalog::resolveRequiredPermissions(
                $actionName,
                $built['normalized_payload']
            );

            $riskLevel = $built['risk_level'];
            $targetCount = (int) $built['target_count'];
            $isBulk = (bool) $actionMeta['is_bulk'];
            $highImpactThreshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
            if ($targetCount > $highImpactThreshold) {
                $riskLevel = AiMutationProposal::RISK_HIGH;
            }

            // Re-check permissions when dynamic per-direction permissions (e.g. reversal stock_in/stock_out) apply.
            if ($actionName === 'reverse_spare_part_movement') {
                $dynamicPermCheck = $this->guard->canPropose($user, [
                    'operation_type' => $actionMeta['operation_type'],
                    'target_count' => $targetCount,
                    'is_bulk' => $isBulk,
                    'risk_level' => $riskLevel,
                    'required_permissions' => $requiredPermissions,
                ]);
                if (!$dynamicPermCheck['allowed']) {
                    $this->auditService->record('proposal_denied', $user, [
                        'module_key' => $moduleKey,
                        'action_name' => $actionName,
                        'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                        'permissions_checked' => $dynamicPermCheck['checked_permissions'],
                        'permission_granted' => false,
                        'result_status' => 'denied',
                        'error_message' => $dynamicPermCheck['reason'],
                        'request' => $request,
                    ]);
                    throw new HttpException(403, (string) ($dynamicPermCheck['reason'] ?? 'Missing required mutation permissions.'), null, [], 403);
                }
            }

            $requiresChallenge = $riskLevel === AiMutationProposal::RISK_HIGH
                || $isBulk
                || $targetCount > $highImpactThreshold;

            $previewSummary = $built['preview_summary'];
            $previewSummary['stage'] = (string) config('ai_mutations.stage', '4b_spare_parts_pilot');
            $previewSummary['executable'] = true;
            $previewSummary['module_key'] = SparePartsMutationCatalog::MODULE_KEY;
            $previewSummary['action_name'] = $actionName;
            $previewSummary['domain_service'] = SparePartsMutationCatalog::DOMAIN_SERVICE;
            $previewSummary['confirmation_requirements'] = [
                'owner_only' => true,
                'checkbox_acknowledgment' => true,
                'requires_challenge' => $requiresChallenge,
                'duplicate_policy' => $duplicatePolicy,
                'atomicity_mode' => $atomicityMode,
                'required_permissions' => $requiredPermissions,
            ];
            if (!empty($input['summary']) && is_string($input['summary'])) {
                $previewSummary['operator_note'] = trim($input['summary']);
            }

            $proposalInput = [
                'module_key' => SparePartsMutationCatalog::MODULE_KEY,
                'action_name' => $actionName,
                'operation_type' => $actionMeta['operation_type'],
                'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                'risk_level' => $riskLevel,
                'is_bulk' => $isBulk,
                'atomicity_mode' => $atomicityMode,
                'duplicate_policy' => $duplicatePolicy,
                'executable' => true,
                'target_count' => $targetCount,
                'target_identifiers' => $built['target_identifiers'],
                'target_versions' => $built['target_versions'],
                'normalized_payload' => $built['normalized_payload'],
                'required_permissions' => $requiredPermissions,
                'conversation_id' => $context['conversation_id'] ?? ($input['conversation_id'] ?? null),
                'ai_message_id' => $context['ai_message_id'] ?? ($input['ai_message_id'] ?? null),
                'agent_run_id' => $context['agent_run_id'] ?? ($input['agent_run_id'] ?? null),
                'idempotency_key' => $input['idempotency_key'] ?? null,
                'expires_at' => $request !== null
                    ? null
                    : ($context['expires_at'] ?? ($input['expires_at'] ?? null)),
            ];

            return $this->proposalService->proposeAndStage($user, $proposalInput, $previewSummary, $request);
        } catch (ValidationException|InvalidArgumentException $e) {
            try {
                $this->auditService->record('proposal_validation_failed', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                    'permission_granted' => true,
                    'result_status' => 'validation_failed',
                    'error_message' => $e->getMessage(),
                    'request' => $request,
                ]);
            } catch (Throwable) {
                // Never mask validation rejection if audit write fails
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function extractPayload(array $input): array
    {
        if (array_key_exists('payload', $input)) {
            if (!is_array($input['payload'])) {
                throw ValidationException::withMessages(['payload' => ['The payload must be an object.']]);
            }

            return $input['payload'];
        }

        if (array_key_exists('data', $input)) {
            if (!is_array($input['data'])) {
                throw ValidationException::withMessages(['data' => ['The data must be an object.']]);
            }

            return $input['data'];
        }

        $payload = [];
        foreach ($input as $key => $val) {
            if (!in_array((string) $key, self::ENVELOPE_KEYS, true)) {
                $payload[$key] = $val;
            }
        }

        return $payload;
    }

    private function assertNoProhibitedPayloadContent(mixed $value, string $path = 'payload'): void
    {
        if (!is_array($value)) {
            if (is_string($value) && preg_match('/\b(?:DROP\s+TABLE|TRUNCATE\s+TABLE|DELETE\s+FROM|ALTER\s+TABLE|UPDATE\s+\w+\s+SET|INSERT\s+INTO)\b/i', $value)) {
                throw ValidationException::withMessages([
                    $path => ['Raw SQL statements are strictly prohibited in AI mutation proposals.'],
                ]);
            }

            return;
        }

        foreach ($value as $k => $v) {
            if (is_string($k) && in_array(strtolower(trim($k)), self::PROHIBITED_PAYLOAD_KEYS, true)) {
                throw ValidationException::withMessages([
                    $k => ["Field '{$k}' is strictly prohibited in Stage 4B Spare Parts proposals."],
                ]);
            }
            $this->assertNoProhibitedPayloadContent($v, is_string($k) ? "{$path}.{$k}" : $path);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $allowedKeys
     */
    private function assertAllowlistedFields(array $payload, array $allowedKeys, string $prefix = ''): void
    {
        $errors = [];
        foreach (array_keys($payload) as $key) {
            $k = (string) $key;
            if (!in_array($k, $allowedKeys, true)) {
                $errorKey = $prefix !== '' ? "{$prefix}.{$k}" : $k;
                $errors[$errorKey] = [
                    $k === 'current_stock'
                        ? "Direct edits to 'current_stock' are prohibited; stock must be changed via atomic movements."
                        : "Field '{$k}' is not allowlisted for this action.",
                ];
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildCreatePart(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::CREATE_ALLOWLIST);
        $attrs = $this->validateCreatePartAttributes($rawPayload);

        $duplicates = $this->domainService->findCatalogDuplicates($attrs);
        if (!empty($duplicates)) {
            $first = $duplicates[0];
            $errField = match ($first['match_reason']) {
                'reference', 'barcode', 'oem_reference' => $first['match_reason'],
                default => 'name',
            };
            throw ValidationException::withMessages([
                $errField => [
                    "Duplicate spare part detected ({$first['match_reason']}): {$first['reference']} ({$first['name']}).",
                ],
            ]);
        }

        $initialStock = round((float) ($attrs['current_stock'] ?? 0), 2);
        $unitPrice = round((float) ($attrs['unit_price'] ?? 0), 2);
        $openingValue = round($initialStock * $unitPrice, 2);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);

        $risk = $openingValue >= $highValueThreshold
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $changes = [];
        foreach ($attrs as $field => $val) {
            if ($val !== null && $val !== '') {
                $changes[] = [
                    'field' => $field,
                    'before' => null,
                    'after' => $val,
                ];
            }
        }

        $minStock = round((float) ($attrs['min_stock'] ?? 0), 2);
        $willTriggerLow = $initialStock <= 0 || ($minStock > 0 && $initialStock <= $minStock);

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_parts',
                'action' => 'create',
                'reference' => $attrs['reference'] ?? '(auto-generated PR-XXXX)',
                'name' => $attrs['name'],
            ]],
            'target_versions' => null,
            'normalized_payload' => [
                'attributes' => $attrs,
            ],
            'preview_summary' => [
                'summary_text' => "Create spare part '{$attrs['name']}'" . ($initialStock > 0 ? " with opening stock {$initialStock} {$attrs['unit']}" : ''),
                'changes' => $changes,
                'stock_impact' => [
                    'part_reference' => $attrs['reference'] ?? '(auto)',
                    'part_name' => $attrs['name'],
                    'unit' => $attrs['unit'],
                    'movement_type' => $initialStock > 0 ? 'stock_in' : null,
                    'stock_before' => 0.0,
                    'quantity_delta' => $initialStock,
                    'stock_after' => $initialStock,
                    'unit_cost' => $unitPrice,
                    'total_cost' => $openingValue,
                    'will_trigger_low_stock' => $willTriggerLow,
                ],
                'totals' => [
                    'items_count' => 1,
                    'opening_stock' => $initialStock,
                    'total_value_mad' => $openingValue,
                ],
                'warnings' => $willTriggerLow ? ['Opening stock is at or below minimum stock threshold.'] : [],
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildUpdatePart(array $rawPayload): array
    {
        $changesInput = $rawPayload['changes'] ?? null;
        if ($changesInput !== null && !is_array($changesInput)) {
            throw ValidationException::withMessages(['changes' => ['Changes must be an object.']]);
        }

        if (is_array($changesInput)) {
            $allowedEnvelope = ['spare_part_id', 'id', 'part_reference', 'reference', 'changes'];
            $this->assertAllowlistedFields($rawPayload, $allowedEnvelope);
            $part = $this->resolveSparePart($rawPayload);
            $rawChanges = $changesInput;
        } else {
            $targetKeys = ['spare_part_id', 'id', 'part_reference'];
            $part = $this->resolveSparePart($rawPayload);
            $rawChanges = $rawPayload;
            foreach ($targetKeys as $tk) {
                unset($rawChanges[$tk]);
            }
            // If reference was only used to resolve the part and matches the part's reference, keep if explicitly editing or remove if no other changes.
            if (array_key_exists('reference', $rawChanges) && !array_key_exists('spare_part_id', $rawPayload) && !array_key_exists('id', $rawPayload) && !array_key_exists('part_reference', $rawPayload)) {
                unset($rawChanges['reference']);
            }
        }

        if (empty($rawChanges)) {
            throw ValidationException::withMessages([
                'changes' => ['At least one allowlisted catalog field must be provided to update.'],
            ]);
        }

        $this->assertAllowlistedFields($rawChanges, SparePartsDomainService::CATALOG_UPDATE_ALLOWLIST);

        if (array_key_exists('reference', $rawChanges) && trim((string) $rawChanges['reference']) === '') {
            throw ValidationException::withMessages([
                'reference' => ['The reference field cannot be blank.'],
            ]);
        }

        $validator = Validator::make($rawChanges, [
            'reference' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('spare_parts', 'reference')->ignore($part->id)],
            'oem_reference' => 'sometimes|nullable|string|max:100',
            'barcode' => 'sometimes|nullable|string|max:100',
            'name' => 'sometimes|required|string|max:255',
            'spare_part_category_id' => 'sometimes|nullable|integer|min:1',
            'supplier_id' => 'sometimes|nullable|integer|min:1',
            'warehouse_id' => ['sometimes', 'nullable', 'integer', 'min:1', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_SPARE_PARTS)],
            'bin_location' => 'sometimes|nullable|string|max:100',
            'brand' => 'sometimes|nullable|string|max:120',
            'machine_compatibility' => 'sometimes|nullable|string|max:255',
            'unit' => ['sometimes', 'required', 'string', Rule::in(SparePart::UNITS)],
            'min_stock' => 'sometimes|nullable|numeric|min:0',
            'max_stock' => 'sometimes|nullable|numeric|min:0',
            'unit_price' => 'sometimes|nullable|numeric|min:0',
            'condition' => ['sometimes', 'required', 'string', Rule::in(SparePart::CONDITIONS)],
            'is_active' => 'sometimes|boolean',
            'notes' => 'sometimes|nullable|string|max:2000',
        ]);

        $validated = $validator->validate();
        $this->validatePartForeignKeys($validated);

        if (array_key_exists('reference', $validated)) {
            $trimmedRef = trim((string) $validated['reference']);
            if (SparePart::withTrashed()->where('reference', $trimmedRef)->where('id', '!=', $part->id)->exists()) {
                throw ValidationException::withMessages(['reference' => ['The reference has already been taken.']]);
            }
            $validated['reference'] = $trimmedRef;
        }
        if (array_key_exists('name', $validated)) {
            $validated['name'] = trim((string) $validated['name']);
        }
        foreach (['min_stock', 'max_stock', 'unit_price'] as $numField) {
            if (array_key_exists($numField, $validated) && $validated[$numField] !== null) {
                $validated[$numField] = round((float) $validated[$numField], 2);
            }
        }
        if (array_key_exists('is_active', $validated)) {
            $validated['is_active'] = (bool) $validated['is_active'];
        }

        $mergedForDupCheck = array_merge([
            'reference' => $part->reference,
            'oem_reference' => $part->oem_reference,
            'barcode' => $part->barcode,
            'name' => $part->name,
            'spare_part_category_id' => $part->spare_part_category_id,
            'warehouse_id' => $part->warehouse_id,
        ], $validated);

        $duplicates = $this->domainService->findCatalogDuplicates($mergedForDupCheck, (int) $part->id);
        if (!empty($duplicates)) {
            $first = $duplicates[0];
            $errField = match ($first['match_reason']) {
                'reference', 'barcode', 'oem_reference' => $first['match_reason'],
                default => 'name',
            };
            throw ValidationException::withMessages([
                $errField => [
                    "Update conflicts with existing spare part ({$first['match_reason']}): {$first['reference']} ({$first['name']}).",
                ],
            ]);
        }

        $version = $this->domainService->computePartVersion($part);

        $changes = [];
        foreach ($validated as $field => $newVal) {
            $changes[] = [
                'field' => $field,
                'before' => $part->{$field},
                'after' => $newVal,
            ];
        }

        $risk = (array_key_exists('unit_price', $validated) || array_key_exists('is_active', $validated))
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_parts',
                'id' => (int) $part->id,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
            ]],
            'target_versions' => [
                "part:{$part->id}" => $version,
            ],
            'normalized_payload' => [
                'spare_part_id' => (int) $part->id,
                'changes' => $validated,
            ],
            'preview_summary' => [
                'summary_text' => "Update spare part {$part->reference} ({$part->name})",
                'changes' => $changes,
                'stock_impact' => null,
                'totals' => [
                    'items_count' => 1,
                    'changed_fields_count' => count($validated),
                ],
                'warnings' => $risk === AiMutationProposal::RISK_HIGH ? ['Modifies unit_price or active status.'] : [],
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildStockIn(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::STOCK_IN_ALLOWLIST);
        $part = $this->resolveSparePart($rawPayload);
        $movPayload = $this->extractMovementVoucherData($rawPayload);

        $validated = Validator::make($movPayload, [
            'quantity' => 'required|numeric|gt:0',
            'unit_cost' => 'nullable|numeric|min:0',
            'update_unit_price' => 'nullable|boolean',
            'supplier_id' => 'nullable|integer|min:1',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ])->validate();

        $this->validateMovementForeignKeys($validated);
        $this->ensureMovementReferenceAvailable($validated['reference'] ?? null);

        $qty = round((float) $validated['quantity'], 2);
        $stockBefore = round((float) $part->current_stock, 2);
        $stockAfter = round($stockBefore + $qty, 2);
        $hasUnitCost = array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null;
        $unitCost = $hasUnitCost ? round((float) $validated['unit_cost'], 2) : round((float) $part->unit_price, 2);
        $totalCost = round($qty * $unitCost, 2);
        $updateUnitPrice = !empty($validated['update_unit_price']) && $hasUnitCost;
        $date = !empty($validated['date']) ? Carbon::parse((string) $validated['date'])->toDateString() : now()->toDateString();

        $normalizedMov = array_filter([
            'quantity' => $qty,
            'unit_cost' => $hasUnitCost ? $unitCost : null,
            'update_unit_price' => $updateUnitPrice,
            'supplier_id' => isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
            'date' => $date,
            'reference' => isset($validated['reference']) && trim((string) $validated['reference']) !== '' ? trim((string) $validated['reference']) : null,
            'reason' => $validated['reason'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ], static fn ($v) => $v !== null);

        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);
        $risk = ($totalCost >= $highValueThreshold || $updateUnitPrice)
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $version = $this->domainService->computePartVersion($part);

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_parts',
                'id' => (int) $part->id,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
            ]],
            'target_versions' => [
                "part:{$part->id}" => $version,
            ],
            'normalized_payload' => [
                'spare_part_id' => (int) $part->id,
                'movement' => $normalizedMov,
            ],
            'preview_summary' => [
                'summary_text' => "Stock-in +{$qty} " . ($part->unit ?: 'pcs') . " for {$part->reference} ({$part->name})",
                'changes' => [[
                    'field' => 'current_stock',
                    'before' => $stockBefore,
                    'after' => $stockAfter,
                ]],
                'stock_impact' => [
                    'spare_part_id' => (int) $part->id,
                    'part_reference' => (string) $part->reference,
                    'part_name' => (string) $part->name,
                    'unit' => (string) ($part->unit ?: 'pcs'),
                    'movement_type' => 'stock_in',
                    'stock_before' => $stockBefore,
                    'quantity_delta' => $qty,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'will_trigger_low_stock' => false,
                ],
                'totals' => [
                    'items_count' => 1,
                    'total_quantity' => $qty,
                    'total_cost_mad' => $totalCost,
                ],
                'warnings' => $updateUnitPrice ? ['Catalog unit_price will be updated to ' . number_format($unitCost, 2) . ' MAD.'] : [],
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildStockOut(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::STOCK_OUT_ALLOWLIST);
        $part = $this->resolveSparePart($rawPayload);
        $movPayload = $this->extractMovementVoucherData($rawPayload);

        $validated = Validator::make($movPayload, [
            'quantity' => 'required|numeric|gt:0',
            'workforce_id' => 'nullable|integer|min:1',
            'section_id' => 'nullable|integer|min:1',
            'recipient_name' => 'nullable|string|max:150',
            'machine_name' => 'nullable|string|max:150',
            'work_order_ref' => 'nullable|string|max:100',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ])->validate();

        $this->validateMovementForeignKeys($validated);
        $this->ensureMovementReferenceAvailable($validated['reference'] ?? null);

        $qty = round((float) $validated['quantity'], 2);
        $stockBefore = round((float) $part->current_stock, 2);

        if ($stockBefore < $qty) {
            throw ValidationException::withMessages([
                'quantity' => [
                    "Insufficient stock for {$part->reference} ({$part->name}): available {$stockBefore} " . ($part->unit ?: 'pcs') . ", requested {$qty}.",
                ],
            ]);
        }

        $stockAfter = round($stockBefore - $qty, 2);
        $unitCost = round((float) $part->unit_price, 2);
        $totalCost = round($qty * $unitCost, 2);
        $minStock = round((float) ($part->min_stock ?? 0), 2);
        $triggersAlert = $stockAfter <= 0 || ($minStock > 0 && $stockAfter <= $minStock);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);

        $risk = ($triggersAlert || $totalCost >= $highValueThreshold)
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $date = !empty($validated['date']) ? Carbon::parse((string) $validated['date'])->toDateString() : now()->toDateString();

        $normalizedMov = array_filter([
            'quantity' => $qty,
            'workforce_id' => isset($validated['workforce_id']) ? (int) $validated['workforce_id'] : null,
            'section_id' => isset($validated['section_id']) ? (int) $validated['section_id'] : null,
            'recipient_name' => $validated['recipient_name'] ?? null,
            'machine_name' => $validated['machine_name'] ?? null,
            'work_order_ref' => $validated['work_order_ref'] ?? null,
            'date' => $date,
            'reference' => isset($validated['reference']) && trim((string) $validated['reference']) !== '' ? trim((string) $validated['reference']) : null,
            'reason' => $validated['reason'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ], static fn ($v) => $v !== null);

        $warnings = [];
        if ($stockAfter <= 0) {
            $warnings[] = "Stock-out will deplete {$part->reference} to 0 (out_of_stock).";
        } elseif ($triggersAlert) {
            $warnings[] = "Stock-out will trigger low-stock alert (resulting {$stockAfter} <= min {$minStock}).";
        }

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_parts',
                'id' => (int) $part->id,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
            ]],
            'target_versions' => [
                "part:{$part->id}" => $this->domainService->computePartVersion($part),
            ],
            'normalized_payload' => [
                'spare_part_id' => (int) $part->id,
                'movement' => $normalizedMov,
            ],
            'preview_summary' => [
                'summary_text' => "Stock-out -{$qty} " . ($part->unit ?: 'pcs') . " from {$part->reference} ({$part->name})",
                'changes' => [[
                    'field' => 'current_stock',
                    'before' => $stockBefore,
                    'after' => $stockAfter,
                ]],
                'stock_impact' => [
                    'spare_part_id' => (int) $part->id,
                    'part_reference' => (string) $part->reference,
                    'part_name' => (string) $part->name,
                    'unit' => (string) ($part->unit ?: 'pcs'),
                    'movement_type' => 'stock_out',
                    'stock_before' => $stockBefore,
                    'quantity_delta' => -$qty,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'will_trigger_low_stock' => $triggersAlert,
                    'resulting_stock_status' => $stockAfter <= 0 ? 'out_of_stock' : ($triggersAlert ? 'low_stock' : 'in_stock'),
                ],
                'totals' => [
                    'items_count' => 1,
                    'total_quantity' => $qty,
                    'total_cost_mad' => $totalCost,
                ],
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildReturn(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::RETURN_ALLOWLIST);
        $part = $this->resolveSparePart($rawPayload);
        $movPayload = $this->extractMovementVoucherData($rawPayload);

        $validated = Validator::make($movPayload, [
            'quantity' => 'required|numeric|gt:0',
            'unit_cost' => 'nullable|numeric|min:0',
            'workforce_id' => 'nullable|integer|min:1',
            'section_id' => 'nullable|integer|min:1',
            'recipient_name' => 'nullable|string|max:150',
            'machine_name' => 'nullable|string|max:150',
            'work_order_ref' => 'nullable|string|max:100',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ])->validate();

        $this->validateMovementForeignKeys($validated);
        $this->ensureMovementReferenceAvailable($validated['reference'] ?? null);

        $qty = round((float) $validated['quantity'], 2);
        $stockBefore = round((float) $part->current_stock, 2);
        $stockAfter = round($stockBefore + $qty, 2);
        $hasUnitCost = array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null;
        $unitCost = $hasUnitCost ? round((float) $validated['unit_cost'], 2) : round((float) $part->unit_price, 2);
        $totalCost = round($qty * $unitCost, 2);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);

        $date = !empty($validated['date']) ? Carbon::parse((string) $validated['date'])->toDateString() : now()->toDateString();

        $normalizedMov = array_filter([
            'type' => 'return',
            'quantity' => $qty,
            'unit_cost' => $hasUnitCost ? $unitCost : null,
            'workforce_id' => isset($validated['workforce_id']) ? (int) $validated['workforce_id'] : null,
            'section_id' => isset($validated['section_id']) ? (int) $validated['section_id'] : null,
            'recipient_name' => $validated['recipient_name'] ?? null,
            'machine_name' => $validated['machine_name'] ?? null,
            'work_order_ref' => $validated['work_order_ref'] ?? null,
            'date' => $date,
            'reference' => isset($validated['reference']) && trim((string) $validated['reference']) !== '' ? trim((string) $validated['reference']) : null,
            'reason' => $validated['reason'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ], static fn ($v) => $v !== null);

        return [
            'risk_level' => $totalCost >= $highValueThreshold ? AiMutationProposal::RISK_HIGH : AiMutationProposal::RISK_MEDIUM,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_parts',
                'id' => (int) $part->id,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
            ]],
            'target_versions' => [
                "part:{$part->id}" => $this->domainService->computePartVersion($part),
            ],
            'normalized_payload' => [
                'spare_part_id' => (int) $part->id,
                'movement' => $normalizedMov,
            ],
            'preview_summary' => [
                'summary_text' => "Stock return +{$qty} " . ($part->unit ?: 'pcs') . " for {$part->reference} ({$part->name})",
                'changes' => [[
                    'field' => 'current_stock',
                    'before' => $stockBefore,
                    'after' => $stockAfter,
                ]],
                'stock_impact' => [
                    'spare_part_id' => (int) $part->id,
                    'part_reference' => (string) $part->reference,
                    'part_name' => (string) $part->name,
                    'unit' => (string) ($part->unit ?: 'pcs'),
                    'movement_type' => 'return',
                    'stock_before' => $stockBefore,
                    'quantity_delta' => $qty,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'will_trigger_low_stock' => false,
                ],
                'totals' => [
                    'items_count' => 1,
                    'total_quantity' => $qty,
                    'total_cost_mad' => $totalCost,
                ],
                'warnings' => [],
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildAdjust(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::ADJUST_ALLOWLIST);
        $part = $this->resolveSparePart($rawPayload);
        $movPayload = $this->extractMovementVoucherData($rawPayload);

        $validated = Validator::make($movPayload, [
            'quantity' => 'nullable|numeric|gt:0',
            'new_stock' => 'nullable|numeric|min:0',
            'direction' => ['nullable', 'string', Rule::in(['increase', 'decrease'])],
            'unit_cost' => 'nullable|numeric|min:0',
            'workforce_id' => 'nullable|integer|min:1',
            'section_id' => 'nullable|integer|min:1',
            'recipient_name' => 'nullable|string|max:150',
            'machine_name' => 'nullable|string|max:150',
            'work_order_ref' => 'nullable|string|max:100',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ])->validate();

        $this->validateMovementForeignKeys($validated);
        $this->ensureMovementReferenceAvailable($validated['reference'] ?? null);

        $stockBefore = round((float) $part->current_stock, 2);

        if (array_key_exists('new_stock', $validated) && $validated['new_stock'] !== null) {
            $stockAfter = round((float) $validated['new_stock'], 2);
            $delta = round($stockAfter - $stockBefore, 2);
            $qty = abs($delta);
        } elseif (isset($validated['quantity']) && (float) $validated['quantity'] > 0) {
            $qty = round((float) $validated['quantity'], 2);
            $dir = (string) ($validated['direction'] ?? 'increase');
            $delta = $dir === 'decrease' ? -$qty : $qty;
            $stockAfter = round($stockBefore + $delta, 2);
        } else {
            throw ValidationException::withMessages([
                'quantity' => ['Either new_stock or quantity is required for an adjustment.'],
            ]);
        }

        if ($stockAfter < 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Resulting stock cannot be negative.'],
            ]);
        }

        if (abs($delta) < 0.0001) {
            throw ValidationException::withMessages([
                'new_stock' => ['Adjusted stock must differ from current stock.'],
            ]);
        }

        $hasUnitCost = array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null;
        $unitCost = $hasUnitCost ? round((float) $validated['unit_cost'], 2) : round((float) $part->unit_price, 2);
        $totalCost = round($qty * $unitCost, 2);
        $minStock = round((float) ($part->min_stock ?? 0), 2);
        $triggersAlert = $stockAfter <= 0 || ($minStock > 0 && $stockAfter <= $minStock);
        $date = !empty($validated['date']) ? Carbon::parse((string) $validated['date'])->toDateString() : now()->toDateString();

        $normalizedMov = array_filter([
            'type' => 'adjustment',
            'quantity' => $qty,
            'new_stock' => array_key_exists('new_stock', $validated) && $validated['new_stock'] !== null ? $stockAfter : null,
            'direction' => $validated['direction'] ?? ($delta < 0 ? 'decrease' : 'increase'),
            'unit_cost' => $hasUnitCost ? $unitCost : null,
            'workforce_id' => isset($validated['workforce_id']) ? (int) $validated['workforce_id'] : null,
            'section_id' => isset($validated['section_id']) ? (int) $validated['section_id'] : null,
            'recipient_name' => $validated['recipient_name'] ?? null,
            'machine_name' => $validated['machine_name'] ?? null,
            'work_order_ref' => $validated['work_order_ref'] ?? null,
            'date' => $date,
            'reference' => isset($validated['reference']) && trim((string) $validated['reference']) !== '' ? trim((string) $validated['reference']) : null,
            'reason' => $validated['reason'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ], static fn ($v) => $v !== null);

        $signedDelta = ($delta >= 0 ? '+' : '') . $delta;

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_parts',
                'id' => (int) $part->id,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
            ]],
            'target_versions' => [
                "part:{$part->id}" => $this->domainService->computePartVersion($part),
            ],
            'normalized_payload' => [
                'spare_part_id' => (int) $part->id,
                'movement' => $normalizedMov,
            ],
            'preview_summary' => [
                'summary_text' => "Inventory adjustment ({$signedDelta} " . ($part->unit ?: 'pcs') . ") for {$part->reference} ({$part->name})",
                'changes' => [[
                    'field' => 'current_stock',
                    'before' => $stockBefore,
                    'after' => $stockAfter,
                ]],
                'stock_impact' => [
                    'spare_part_id' => (int) $part->id,
                    'part_reference' => (string) $part->reference,
                    'part_name' => (string) $part->name,
                    'unit' => (string) ($part->unit ?: 'pcs'),
                    'movement_type' => 'adjustment',
                    'stock_before' => $stockBefore,
                    'quantity_delta' => $delta,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'will_trigger_low_stock' => $triggersAlert,
                ],
                'totals' => [
                    'items_count' => 1,
                    'total_quantity' => $qty,
                    'total_cost_mad' => $totalCost,
                ],
                'warnings' => $triggersAlert ? ['Resulting stock is at or below minimum stock alert threshold.'] : [],
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildReverse(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::REVERSE_ALLOWLIST);

        $movement = $this->resolveMovement($rawPayload);
        /** @var SparePart|null $part */
        $part = SparePart::whereNull('deleted_at')->find($movement->spare_part_id);
        if (!$part) {
            throw ValidationException::withMessages([
                'movement_id' => ["Associated spare part #{$movement->spare_part_id} no longer exists."],
            ]);
        }

        $this->domainService->validateWarehouseScope($part->warehouse_id);

        if ($this->domainService->isReversalMovement($movement)) {
            throw ValidationException::withMessages([
                'movement_id' => [
                    "Movement {$movement->reference} is already a compensating reversal and cannot be reversed recursively.",
                ],
            ]);
        }

        if ($this->domainService->isMovementInvoiced($movement)) {
            throw ValidationException::withMessages([
                'movement_id' => ["Movement {$movement->reference} is linked to an invoice and cannot be reversed."],
            ]);
        }

        $reversalMarker = 'REV:' . $movement->reference;
        if (SparePartMovement::withTrashed()
            ->where('spare_part_id', $part->id)
            ->where('work_order_ref', $reversalMarker)
            ->exists()) {
            throw ValidationException::withMessages([
                'movement_id' => ["Movement {$movement->reference} has already been reversed."],
            ]);
        }

        if (
            !in_array($movement->type, SparePartMovement::TYPES, true)
            || (float) $movement->quantity <= 0
            || abs(abs((float) $movement->quantity_delta) - (float) $movement->quantity) > 0.01
        ) {
            throw ValidationException::withMessages([
                'movement_id' => ["Movement {$movement->reference} has an invalid ledger state and cannot be reversed."],
            ]);
        }

        $origDelta = round((float) $movement->quantity_delta, 2);
        $inverseDelta = round(-$origDelta, 2);
        if (abs($inverseDelta) < 0.0001) {
            throw ValidationException::withMessages([
                'movement_id' => ["Movement {$movement->reference} has zero stock delta and cannot be reversed."],
            ]);
        }

        $qty = round((float) $movement->quantity, 2);
        $stockBefore = round((float) $part->current_stock, 2);
        if ($inverseDelta < 0 && $stockBefore < abs($inverseDelta)) {
            $requiredQty = round(abs($inverseDelta), 2);
            throw ValidationException::withMessages([
                'movement_id' => [
                    "Cannot reverse movement {$movement->reference}: insufficient stock ({$stockBefore} available, {$requiredQty} required).",
                ],
            ]);
        }

        $voucherData = [
            'date' => $rawPayload['date'] ?? null,
            'reference' => $rawPayload['voucher_reference'] ?? null,
            'reason' => $rawPayload['reason'] ?? null,
            'notes' => $rawPayload['notes'] ?? null,
        ];
        if (!empty($rawPayload['movement_id']) || !empty($rawPayload['spare_part_movement_id']) || !empty($rawPayload['id'])) {
            if (!empty($rawPayload['movement_reference'])) {
                $voucherData['reference'] = $rawPayload['movement_reference'];
            }
        }

        $validated = Validator::make($voucherData, [
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ])->validate();

        $this->ensureMovementReferenceAvailable($validated['reference'] ?? null);

        $stockAfter = round($stockBefore + $inverseDelta, 2);
        $unitCost = $movement->unit_cost !== null
            ? round((float) $movement->unit_cost, 2)
            : 0.0;
        $totalCost = $movement->total_cost !== null
            ? round((float) $movement->total_cost, 2)
            : round($qty * $unitCost, 2);
        $reverseType = $movement->type === 'stock_out' ? 'return' : 'adjustment';
        $date = !empty($validated['date']) ? Carbon::parse((string) $validated['date'])->toDateString() : now()->toDateString();

        $normalizedReversal = array_filter([
            'date' => $date,
            'reference' => isset($validated['reference']) && trim((string) $validated['reference']) !== '' ? trim((string) $validated['reference']) : null,
            'reason' => $validated['reason'] ?? "Compensating reversal of {$movement->reference}",
            'notes' => $validated['notes'] ?? null,
        ], static fn ($v) => $v !== null);

        $minStock = round((float) ($part->min_stock ?? 0), 2);
        $triggersAlert = $stockAfter <= 0 || ($minStock > 0 && $stockAfter <= $minStock);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'spare_part_movements',
                'id' => (int) $movement->id,
                'reference' => (string) $movement->reference,
                'spare_part_id' => (int) $part->id,
                'part_reference' => (string) $part->reference,
            ]],
            'target_versions' => [
                "movement:{$movement->id}" => $this->domainService->computeMovementVersion($movement),
                "part:{$part->id}" => $this->domainService->computePartVersion($part),
            ],
            'normalized_payload' => [
                'movement_id' => (int) $movement->id,
                'spare_part_id' => (int) $part->id,
                'inverse_delta' => $inverseDelta,
                'original_reference' => (string) $movement->reference,
                'reversal' => $normalizedReversal,
            ],
            'preview_summary' => [
                'summary_text' => "Compensating reversal ({$reverseType}) for movement {$movement->reference} on {$part->reference}",
                'changes' => [[
                    'field' => 'current_stock',
                    'before' => $stockBefore,
                    'after' => $stockAfter,
                ]],
                'stock_impact' => [
                    'spare_part_id' => (int) $part->id,
                    'part_reference' => (string) $part->reference,
                    'part_name' => (string) $part->name,
                    'unit' => (string) ($part->unit ?: 'pcs'),
                    'movement_type' => $reverseType,
                    'reversed_movement_reference' => (string) $movement->reference,
                    'stock_before' => $stockBefore,
                    'quantity_delta' => $inverseDelta,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'will_trigger_low_stock' => $triggersAlert,
                ],
                'totals' => [
                    'items_count' => 1,
                    'total_quantity' => $qty,
                    'total_cost_mad' => $totalCost,
                ],
                'warnings' => ["Original movement {$movement->reference} remains preserved (append-only compensating reversal)."],
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildBulkCreateParts(array $rawPayload, string $duplicatePolicy): array
    {
        $this->assertAllowlistedFields($rawPayload, ['items', 'records', 'defaults']);
        $items = $rawPayload['items'] ?? $rawPayload['records'] ?? null;
        if (!is_array($items) || empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk spare parts creation requires a non-empty items array.'],
            ]);
        }
        $maxBulkItems = $this->resolveMaxBulkItems();
        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ['Bulk proposal cannot exceed ' . $maxBulkItems . ' items per request.'],
            ]);
        }

        $defaults = is_array($rawPayload['defaults'] ?? null) ? $rawPayload['defaults'] : [];
        if (!empty($defaults)) {
            $this->assertAllowlistedFields($defaults, self::CREATE_ALLOWLIST, 'defaults');
        }

        $normalizedItems = [];
        $targetIdentifiers = [];
        $skippedItems = [];
        $seenRefs = [];
        $seenBarcodes = [];
        $seenOems = [];
        $seenNameKeys = [];
        $totalOpeningStock = 0.0;
        $totalOpeningValue = 0.0;

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk item must be an object.'],
                ]);
            }

            $mergedItem = array_merge($defaults, $rawItem);
            $this->assertAllowlistedFields($mergedItem, self::CREATE_ALLOWLIST, "items.{$idx}");
            $attrs = $this->validateCreatePartAttributes($mergedItem, "items.{$idx}", $duplicatePolicy === 'skip');

            $refKey = isset($attrs['reference']) ? mb_strtolower(trim((string) $attrs['reference']), 'UTF-8') : null;
            $barcodeKey = isset($attrs['barcode']) && trim((string) $attrs['barcode']) !== ''
                ? mb_strtolower(trim((string) $attrs['barcode']), 'UTF-8')
                : null;
            $oemKey = isset($attrs['oem_reference']) && trim((string) $attrs['oem_reference']) !== ''
                ? mb_strtolower(trim((string) $attrs['oem_reference']), 'UTF-8')
                : null;
            $nameKey = mb_strtolower(trim((string) $attrs['name']), 'UTF-8')
                . '|' . ($attrs['spare_part_category_id'] ?? 'null')
                . '|' . ($attrs['warehouse_id'] ?? 'null');

            $intraReason = null;
            if ($refKey !== null && isset($seenRefs[$refKey])) {
                $intraReason = 'reference';
            } elseif ($barcodeKey !== null && isset($seenBarcodes[$barcodeKey])) {
                $intraReason = 'barcode';
            } elseif ($oemKey !== null && isset($seenOems[$oemKey])) {
                $intraReason = 'oem_reference';
            } elseif (isset($seenNameKeys[$nameKey])) {
                $intraReason = 'name_category_warehouse';
            }

            if ($intraReason !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = [
                        'index' => $idx,
                        'name' => $attrs['name'],
                        'reference' => $attrs['reference'] ?? null,
                        'reason' => "intra_batch_{$intraReason}",
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraReason}" => ["Duplicate item within bulk payload ({$intraReason}): {$attrs['name']}."],
                ]);
            }

            $dbDups = $this->domainService->findCatalogDuplicates($attrs);
            if (!empty($dbDups)) {
                $first = $dbDups[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = [
                        'index' => $idx,
                        'name' => $attrs['name'],
                        'reference' => $attrs['reference'] ?? $first['reference'],
                        'reason' => $first['match_reason'],
                        'existing_id' => $first['id'],
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}" => [
                        "Duplicate spare part detected ({$first['match_reason']}): {$first['reference']} ({$first['name']}).",
                    ],
                ]);
            }

            if ($duplicatePolicy === 'skip' && $refKey !== null) {
                $trashedMatch = SparePart::withTrashed()
                    ->whereRaw('LOWER(TRIM(reference)) = ?', [$refKey])
                    ->first(['id', 'reference']);
                if ($trashedMatch) {
                    $skippedItems[] = [
                        'index' => $idx,
                        'name' => $attrs['name'],
                        'reference' => $attrs['reference'],
                        'reason' => 'reference',
                        'existing_id' => (int) $trashedMatch->id,
                    ];
                    continue;
                }
            }

            if ($refKey !== null) {
                $seenRefs[$refKey] = true;
            }
            if ($barcodeKey !== null) {
                $seenBarcodes[$barcodeKey] = true;
            }
            if ($oemKey !== null) {
                $seenOems[$oemKey] = true;
            }
            $seenNameKeys[$nameKey] = true;

            $normalizedItems[] = $attrs;
            $targetIdentifiers[] = [
                'table' => 'spare_parts',
                'action' => 'create',
                'index' => $idx,
                'reference' => $attrs['reference'] ?? '(auto)',
                'name' => $attrs['name'],
            ];

            $qty = round((float) ($attrs['current_stock'] ?? 0), 2);
            $val = round($qty * (float) ($attrs['unit_price'] ?? 0), 2);
            $totalOpeningStock = round($totalOpeningStock + $qty, 2);
            $totalOpeningValue = round($totalOpeningValue + $val, 2);
        }

        if (empty($normalizedItems)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk items match existing spare parts and would be skipped; nothing to create.'],
            ]);
        }

        $count = count($normalizedItems);
        $skipCount = count($skippedItems);
        $highImpactThreshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);
        $risk = ($count > $highImpactThreshold || $totalOpeningValue >= $highValueThreshold)
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $warnings = [];
        if ($skipCount > 0) {
            $warnings[] = "{$skipCount} duplicate item(s) will be skipped under duplicate_policy=skip.";
        }

        return [
            'risk_level' => $risk,
            'target_count' => $count,
            'target_identifiers' => $targetIdentifiers,
            'target_versions' => null,
            'normalized_payload' => [
                'items' => $normalizedItems,
                'preview_skipped_duplicates' => $skippedItems,
            ],
            'preview_summary' => [
                'summary_text' => "Bulk create {$count} spare part(s)" . ($skipCount > 0 ? " ({$skipCount} duplicate(s) skipped)" : ''),
                'changes' => array_map(
                    static fn (array $item): array => [
                        'field' => $item['reference'] ?? $item['name'],
                        'before' => null,
                        'after' => "{$item['name']} (stock: {$item['current_stock']} {$item['unit']}, price: {$item['unit_price']} MAD)",
                    ],
                    array_slice($normalizedItems, 0, 20)
                ),
                'skipped_duplicates' => $skippedItems,
                'stock_impact' => null,
                'totals' => [
                    'items_count' => $count + $skipCount,
                    'will_create_count' => $count,
                    'will_skip_count' => $skipCount,
                    'total_opening_stock' => $totalOpeningStock,
                    'total_value_mad' => $totalOpeningValue,
                ],
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildBulkMovements(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, ['items', 'records']);
        $items = $rawPayload['items'] ?? $rawPayload['records'] ?? null;
        if (!is_array($items) || empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk spare part movements require a non-empty items array.'],
            ]);
        }
        $maxBulkItems = $this->resolveMaxBulkItems();
        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ['Bulk proposal cannot exceed ' . $maxBulkItems . ' movement items per request.'],
            ]);
        }

        $normalizedItems = [];
        $targetIdentifiers = [];
        $targetVersions = [];
        $simulatedStock = [];
        $partsById = [];
        $seenMovementRefs = [];
        $totalQty = 0.0;
        $totalCost = 0.0;
        $lowStockWarnings = [];

        $allowedItemKeys = array_values(array_unique(array_merge(
            ['type'],
            self::STOCK_IN_ALLOWLIST,
            self::STOCK_OUT_ALLOWLIST,
            self::RETURN_ALLOWLIST,
            self::ADJUST_ALLOWLIST
        )));

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk movement item must be an object.'],
                ]);
            }

            $this->assertAllowlistedFields($rawItem, $allowedItemKeys, "items.{$idx}");

            $type = strtolower(trim((string) ($rawItem['type'] ?? '')));
            if (!in_array($type, SparePartMovement::TYPES, true)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.type" => ['Movement type must be one of: stock_in, stock_out, return, adjustment.'],
                ]);
            }

            $part = $this->resolveSparePart($rawItem, "items.{$idx}");
            $partId = (int) $part->id;
            $partsById[$partId] = $part;
            if (!isset($targetVersions["part:{$partId}"])) {
                $targetVersions["part:{$partId}"] = $this->domainService->computePartVersion($part);
            }
            if (!array_key_exists($partId, $simulatedStock)) {
                $simulatedStock[$partId] = round((float) $part->current_stock, 2);
            }

            $movPayload = $this->extractMovementVoucherData($rawItem);
            $movPayload['type'] = $type;

            $rules = [
                'type' => ['required', Rule::in(SparePartMovement::TYPES)],
                'quantity' => $type === 'adjustment' ? 'nullable|numeric|gt:0' : 'required|numeric|gt:0',
                'new_stock' => 'nullable|numeric|min:0',
                'direction' => ['nullable', 'string', Rule::in(['increase', 'decrease'])],
                'unit_cost' => 'nullable|numeric|min:0',
                'update_unit_price' => 'nullable|boolean',
                'supplier_id' => 'nullable|integer|min:1',
                'workforce_id' => 'nullable|integer|min:1',
                'section_id' => 'nullable|integer|min:1',
                'recipient_name' => 'nullable|string|max:150',
                'machine_name' => 'nullable|string|max:150',
                'work_order_ref' => 'nullable|string|max:100',
                'date' => 'nullable|date',
                'reference' => 'nullable|string|max:60',
                'reason' => 'nullable|string|max:255',
                'notes' => 'nullable|string|max:2000',
            ];

            $validated = Validator::make($movPayload, $rules)->validate();
            $this->validateMovementForeignKeys($validated, "items.{$idx}");
            $this->ensureMovementReferenceAvailable($validated['reference'] ?? null, "items.{$idx}.reference");

            if (!empty($validated['reference'])) {
                $refLower = mb_strtolower(trim((string) $validated['reference']), 'UTF-8');
                if (isset($seenMovementRefs[$refLower])) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.reference" => ["Duplicate movement reference '{$validated['reference']}' inside bulk payload."],
                    ]);
                }
                $seenMovementRefs[$refLower] = true;
            }

            $before = $simulatedStock[$partId];
            if ($type === 'stock_in' || $type === 'return') {
                $qty = round((float) $validated['quantity'], 2);
                $delta = $qty;
                $after = round($before + $delta, 2);
            } elseif ($type === 'stock_out') {
                $qty = round((float) $validated['quantity'], 2);
                if ($before < $qty) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => [
                            "Insufficient projected stock for {$part->reference}: available {$before}, requested {$qty}.",
                        ],
                    ]);
                }
                $delta = -$qty;
                $after = round($before - $qty, 2);
            } else {
                if (array_key_exists('new_stock', $validated) && $validated['new_stock'] !== null) {
                    $after = round((float) $validated['new_stock'], 2);
                    $delta = round($after - $before, 2);
                    $qty = abs($delta);
                } elseif (isset($validated['quantity']) && (float) $validated['quantity'] > 0) {
                    $qty = round((float) $validated['quantity'], 2);
                    $dir = (string) ($validated['direction'] ?? 'increase');
                    $delta = $dir === 'decrease' ? -$qty : $qty;
                    $after = round($before + $delta, 2);
                } else {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => ['Either new_stock or quantity is required for an adjustment.'],
                    ]);
                }

                if ($after < 0) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.quantity" => ['Resulting stock cannot be negative.'],
                    ]);
                }
                if (abs($delta) < 0.0001) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.new_stock" => ['Adjusted stock must differ from current stock.'],
                    ]);
                }
            }

            $simulatedStock[$partId] = $after;

            $hasUnitCost = array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null;
            $unitCost = $hasUnitCost ? round((float) $validated['unit_cost'], 2) : round((float) $part->unit_price, 2);
            $itemCost = round($qty * $unitCost, 2);
            $totalQty = round($totalQty + $qty, 2);
            $totalCost = round($totalCost + $itemCost, 2);

            $date = !empty($validated['date']) ? Carbon::parse((string) $validated['date'])->toDateString() : now()->toDateString();

            $normalizedItem = array_filter([
                'spare_part_id' => $partId,
                'type' => $type,
                'quantity' => $qty,
                'new_stock' => ($type === 'adjustment' && array_key_exists('new_stock', $validated) && $validated['new_stock'] !== null) ? $after : null,
                'direction' => $type === 'adjustment' ? ($validated['direction'] ?? ($delta < 0 ? 'decrease' : 'increase')) : null,
                'unit_cost' => $hasUnitCost ? $unitCost : null,
                'update_unit_price' => $type === 'stock_in' && !empty($validated['update_unit_price']) && $hasUnitCost ? true : null,
                'supplier_id' => isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
                'workforce_id' => isset($validated['workforce_id']) ? (int) $validated['workforce_id'] : null,
                'section_id' => isset($validated['section_id']) ? (int) $validated['section_id'] : null,
                'recipient_name' => $validated['recipient_name'] ?? null,
                'machine_name' => $validated['machine_name'] ?? null,
                'work_order_ref' => $validated['work_order_ref'] ?? null,
                'date' => $date,
                'reference' => isset($validated['reference']) && trim((string) $validated['reference']) !== '' ? trim((string) $validated['reference']) : null,
                'reason' => $validated['reason'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ], static fn ($v) => $v !== null);

            $normalizedItems[] = $normalizedItem;
            $targetIdentifiers[] = [
                'table' => 'spare_parts',
                'id' => $partId,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
                'movement_type' => $type,
                'quantity' => $qty,
            ];
        }

        foreach ($simulatedStock as $partId => $finalStock) {
            $part = $partsById[$partId];
            $minStock = round((float) ($part->min_stock ?? 0), 2);
            if ($finalStock <= 0 || ($minStock > 0 && $finalStock <= $minStock)) {
                $lowStockWarnings[] = "{$part->reference} projected stock: {$finalStock} " . ($part->unit ?: 'pcs');
            }
        }

        $count = count($normalizedItems);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => $count,
            'target_identifiers' => $targetIdentifiers,
            'target_versions' => $targetVersions,
            'normalized_payload' => [
                'items' => $normalizedItems,
            ],
            'preview_summary' => [
                'summary_text' => "Bulk spare part movements ({$count} operation(s), all-or-nothing)",
                'changes' => array_map(
                    static fn (array $ident): array => [
                        'field' => "{$ident['reference']} ({$ident['movement_type']})",
                        'before' => null,
                        'after' => $ident['quantity'],
                    ],
                    array_slice($targetIdentifiers, 0, 20)
                ),
                'stock_impact' => null,
                'totals' => [
                    'items_count' => $count,
                    'distinct_parts_count' => count($partsById),
                    'total_quantity' => $totalQty,
                    'total_cost_mad' => $totalCost,
                ],
                'warnings' => $lowStockWarnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function validateCreatePartAttributes(array $raw, string $prefix = '', bool $allowExistingReference = false): array
    {
        if (array_key_exists('reference', $raw) && trim((string) $raw['reference']) === '') {
            $raw['reference'] = null;
        }

        $validator = Validator::make($raw, [
            'reference' => 'nullable|string|max:60',
            'oem_reference' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'name' => 'required|string|max:255',
            'spare_part_category_id' => 'nullable|integer|min:1',
            'supplier_id' => 'nullable|integer|min:1',
            'warehouse_id' => ['nullable', 'integer', 'min:1', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_SPARE_PARTS)],
            'bin_location' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:120',
            'machine_compatibility' => 'nullable|string|max:255',
            'unit' => ['nullable', 'string', Rule::in(SparePart::UNITS)],
            'current_stock' => 'nullable|numeric|min:0',
            'min_stock' => 'nullable|numeric|min:0',
            'max_stock' => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'condition' => ['nullable', 'string', Rule::in(SparePart::CONDITIONS)],
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            if ($prefix === '') {
                throw new ValidationException($validator);
            }
            $prefixed = [];
            foreach ($validator->errors()->messages() as $field => $msgs) {
                $prefixed["{$prefix}.{$field}"] = $msgs;
            }
            throw ValidationException::withMessages($prefixed);
        }

        $validated = $validator->validated();
        $this->validatePartForeignKeys($validated, $prefix);

        if (!empty($validated['reference'])) {
            $candidateRef = trim((string) $validated['reference']);
            if (!$allowExistingReference && SparePart::withTrashed()->where('reference', $candidateRef)->exists()) {
                $key = $prefix === '' ? 'reference' : "{$prefix}.reference";
                throw ValidationException::withMessages([$key => ['The reference has already been taken.']]);
            }
            $validated['reference'] = $candidateRef;
        }

        return [
            'reference' => $validated['reference'] ?? null,
            'oem_reference' => $validated['oem_reference'] ?? null,
            'barcode' => $validated['barcode'] ?? null,
            'name' => trim((string) $validated['name']),
            'spare_part_category_id' => isset($validated['spare_part_category_id']) ? (int) $validated['spare_part_category_id'] : null,
            'supplier_id' => isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
            'warehouse_id' => isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null,
            'bin_location' => $validated['bin_location'] ?? null,
            'brand' => $validated['brand'] ?? null,
            'machine_compatibility' => $validated['machine_compatibility'] ?? null,
            'unit' => $validated['unit'] ?? 'pcs',
            'current_stock' => round((float) ($validated['current_stock'] ?? 0), 2),
            'min_stock' => round((float) ($validated['min_stock'] ?? 0), 2),
            'max_stock' => array_key_exists('max_stock', $validated) && $validated['max_stock'] !== null
                ? round((float) $validated['max_stock'], 2)
                : null,
            'unit_price' => round((float) ($validated['unit_price'] ?? 0), 2),
            'condition' => $validated['condition'] ?? 'new',
            'is_active' => array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                ? (bool) $validated['is_active']
                : true,
            'notes' => $validated['notes'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $validated
     */
    private function validatePartForeignKeys(array $validated, string $prefix = ''): void
    {
        $p = $prefix === '' ? '' : "{$prefix}.";

        if (!empty($validated['spare_part_category_id'])) {
            if (!SparePartCategory::query()->whereKey((int) $validated['spare_part_category_id'])->exists()) {
                throw ValidationException::withMessages(["{$p}spare_part_category_id" => ['The selected spare_part_category_id does not exist.']]);
            }
        }
        if (!empty($validated['supplier_id'])) {
            if (!Supplier::query()->whereKey((int) $validated['supplier_id'])->exists()) {
                throw ValidationException::withMessages(["{$p}supplier_id" => ['The selected supplier_id does not exist.']]);
            }
        }
        if (!empty($validated['warehouse_id'])) {
            if (!Warehouse::query()->whereKey((int) $validated['warehouse_id'])->exists()) {
                throw ValidationException::withMessages(["{$p}warehouse_id" => ['The selected warehouse_id does not exist.']]);
            }
        }
    }

    /**
     * @param array<string, mixed> $validated
     */
    private function validateMovementForeignKeys(array $validated, string $prefix = ''): void
    {
        $p = $prefix === '' ? '' : "{$prefix}.";

        if (!empty($validated['supplier_id']) && !Supplier::query()->whereKey((int) $validated['supplier_id'])->exists()) {
            throw ValidationException::withMessages(["{$p}supplier_id" => ['The selected supplier_id does not exist.']]);
        }
        if (!empty($validated['section_id']) && !Section::query()->whereKey((int) $validated['section_id'])->exists()) {
            throw ValidationException::withMessages(["{$p}section_id" => ['The selected section_id does not exist.']]);
        }
        if (!empty($validated['workforce_id']) && !Workforce::query()->whereKey((int) $validated['workforce_id'])->exists()) {
            throw ValidationException::withMessages(["{$p}workforce_id" => ['The selected workforce_id does not exist.']]);
        }
    }

    private function ensureMovementReferenceAvailable(mixed $reference, string $errorField = 'movement_reference'): void
    {
        $clean = trim((string) ($reference ?? ''));
        if ($clean === '') {
            return;
        }

        if (SparePartMovement::withTrashed()->where('reference', $clean)->exists()) {
            throw ValidationException::withMessages([
                $errorField => ["Movement reference '{$clean}' has already been taken."],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $rawPayload
     */
    private function resolveSparePart(array $rawPayload, string $prefix = ''): SparePart
    {
        $p = $prefix === '' ? '' : "{$prefix}.";
        $id = $rawPayload['spare_part_id'] ?? $rawPayload['id'] ?? null;
        $ref = $rawPayload['part_reference'] ?? null;
        if ($ref === null && $id === null && isset($rawPayload['reference'])) {
            $ref = $rawPayload['reference'];
        }

        $part = null;
        if ($id !== null && $id !== '' && is_numeric($id)) {
            $part = SparePart::query()->whereKey((int) $id)->first();
        } elseif ($ref !== null && trim((string) $ref) !== '') {
            $trimmedRef = trim((string) $ref);
            $part = SparePart::query()
                ->whereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower($trimmedRef, 'UTF-8')])
                ->first();
        } else {
            throw ValidationException::withMessages([
                "{$p}spare_part_id" => ['Target spare_part_id or part_reference is required.'],
            ]);
        }

        if (!$part) {
            throw ValidationException::withMessages([
                "{$p}spare_part_id" => ['Target spare part was not found or has been archived.'],
            ]);
        }

        return $part;
    }

    /**
     * @param array<string, mixed> $rawPayload
     */
    private function resolveMovement(array $rawPayload): SparePartMovement
    {
        $id = $rawPayload['movement_id'] ?? $rawPayload['spare_part_movement_id'] ?? $rawPayload['id'] ?? null;
        $ref = $rawPayload['movement_reference'] ?? null;
        if ($ref === null && $id === null && isset($rawPayload['reference'])) {
            $ref = $rawPayload['reference'];
        }

        $movement = null;
        if ($id !== null && $id !== '' && is_numeric($id)) {
            $movement = SparePartMovement::query()->whereKey((int) $id)->first();
        } elseif ($ref !== null && trim((string) $ref) !== '') {
            $trimmedRef = trim((string) $ref);
            $movement = SparePartMovement::query()
                ->whereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower($trimmedRef, 'UTF-8')])
                ->first();
        } else {
            throw ValidationException::withMessages([
                'movement_id' => ['Target movement_id or movement_reference is required.'],
            ]);
        }

        if (!$movement) {
            throw ValidationException::withMessages([
                'movement_id' => ['Target spare part movement was not found.'],
            ]);
        }

        return $movement;
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function extractMovementVoucherData(array $rawPayload): array
    {
        $data = $rawPayload;
        $hasExplicitIdOrPartRef = !empty($rawPayload['spare_part_id'])
            || !empty($rawPayload['id'])
            || !empty($rawPayload['part_reference']);

        if (isset($rawPayload['movement_reference'])) {
            $data['reference'] = $rawPayload['movement_reference'];
        } elseif (!$hasExplicitIdOrPartRef) {
            // `reference` was used to resolve the spare part, not as a new movement voucher ref.
            unset($data['reference']);
        }

        unset($data['spare_part_id'], $data['id'], $data['part_reference'], $data['movement_reference']);

        return $data;
    }

    private function recordScopeViolation(
        User $user,
        string $moduleKey,
        string $actionName,
        string $message,
        ?Request $request
    ): void {
        try {
            $this->auditService->record('scope_violation_blocked', $user, [
                'module_key' => $moduleKey,
                'action_name' => $actionName,
                'domain_service' => SparePartsMutationCatalog::DOMAIN_SERVICE,
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => $message,
                'request' => $request,
            ]);
        } catch (Throwable) {
            // Never mask validation rejection if audit write fails
        }
    }
}
