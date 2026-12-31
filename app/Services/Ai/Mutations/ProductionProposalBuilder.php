<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\Client;
use App\Models\DetailProduction;
use App\Models\Production;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PlafondService;
use App\Services\Production\ProductionDomainService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Server-side validated proposal builder for the Stage 4E Production Controlled Mutation Pilot.
 *
 * Strictly enforces:
 * - Allowlisted Production draft/submit/cancel/bulk actions only (never Shippings/Invoices/Payments).
 * - Strict field allowlists and prohibited key guards (no invoice/payment/ledger/hard-delete/raw-SQL keys).
 * - MAD-only currency, server-side line totals, SecondaryPackagingService costs, and equilibrium recomputation.
 * - Fiscal year open checks (supplier + client), duplicate tracking & 1-to-1 charge_id detection,
 *   merchandise warehouse scope & stock_out availability checks, and supplier/client plafond checks.
 * - Optimistic concurrency `target_versions` (`production:{id}`), dynamic high-risk elevation,
 *   stock_impact projections, and rich operational previews.
 */
class ProductionProposalBuilder
{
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
        'supplier_invoice_id',
        'client_invoice_id',
        'invoice_id',
        'payment_id',
        'ledger_entry',
        'hard_delete',
        'force_delete',
        'raw_sql',
        'generic_eloquent',
        'sql',
        'query',
        'eloquent',
        'created_by',
    ];

    private const SUBMIT_ALLOWLIST = [
        'production_id',
        'id',
        'notes',
        'reason',
    ];

    private const CANCEL_ALLOWLIST = [
        'production_id',
        'id',
        'reason',
        'notes',
    ];

    private const YIELD_SURPLUS_THRESHOLD_PCT = 115.0;

    private PlafondService $plafondService;

    public function __construct(
        private ProductionDomainService $domainService,
        private AiMutationProposalService $proposalService,
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService,
        ?PlafondService $plafondService = null
    ) {
        $this->plafondService = $plafondService ?? app(PlafondService::class);
    }

    /**
     * Validate input, compute production/stock impact preview + version snapshots,
     * and stage an executable proposal in `awaiting_confirmation` state.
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
        $moduleKey = trim((string) ($input['module_key'] ?? ProductionMutationCatalog::MODULE_KEY));
        $actionName = trim((string) ($input['action_name'] ?? $input['action'] ?? ''));

        if (isset($input['operation_type'])) {
            $rawOp = strtolower(trim((string) $input['operation_type']));
            if ($this->guard->isProhibitedOperation($rawOp) || in_array($rawOp, ['delete', 'force_delete'], true)) {
                $this->auditService->record('prohibited_operation_blocked', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
                    'permission_granted' => false,
                    'result_status' => 'blocked',
                    'error_message' => "Operation type '{$rawOp}' is strictly prohibited in Stage 4E Production pilot.",
                    'request' => $request,
                ]);
                throw new InvalidArgumentException("Operation type '{$rawOp}' is strictly prohibited.");
            }
        }

        if (isset($input['table'])) {
            $rawTable = strtolower(trim((string) $input['table']));
            if ($rawTable !== '' && !in_array($rawTable, ['productions', 'detail_productions'], true)) {
                $this->recordScopeViolation($user, $moduleKey, $actionName, "Table '{$rawTable}' is outside the Stage 4E Production allowlist.", $request);
                throw new InvalidArgumentException("Table '{$rawTable}' is outside the Stage 4E Production allowlist.");
            }
        }

        if (isset($input['domain_service']) && trim((string) $input['domain_service']) !== ProductionMutationCatalog::DOMAIN_SERVICE) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, 'Non-allowlisted domain_service rejected.', $request);
            throw new InvalidArgumentException('Only ProductionDomainService is allowed in Stage 4E Production pilot.');
        }

        if ($moduleKey !== ProductionMutationCatalog::MODULE_KEY) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Module '{$moduleKey}' is outside the Stage 4E Production allowlist.", $request);
            throw new InvalidArgumentException("Module '{$moduleKey}' is not allowlisted for Production proposals.");
        }

        $actionMeta = ProductionMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Action '{$actionName}' is not in the Stage 4E Production allowlist.", $request);
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted in Stage 4E Production pilot.");
        }

        if (isset($input['operation_type'])) {
            $rawOp = strtolower(trim((string) $input['operation_type']));
            if ($rawOp !== '' && $rawOp !== $actionMeta['operation_type']) {
                $this->recordScopeViolation(
                    $user,
                    $moduleKey,
                    $actionName,
                    "Operation type '{$rawOp}' does not match allowlisted action '{$actionName}'.",
                    $request
                );
                throw new InvalidArgumentException("Operation type '{$rawOp}' is not valid for '{$actionName}'.");
            }
        }

        if (!$this->guard->isKillSwitchEnabled()) {
            $this->auditService->record('kill_switch_blocked', $user, [
                'module_key' => $moduleKey,
                'action_name' => $actionName,
                'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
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
                'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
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
                    'atomicity_mode' => ["Only 'all_or_nothing' atomicity is supported in Stage 4E Production pilot."],
                ]);
            }

            $rawPayload = $this->extractPayload($input);
            $this->assertNoProhibitedPayloadContent($rawPayload);

            $built = match ($actionName) {
                'create_draft_production' => $this->buildCreateDraftProduction($rawPayload),
                'update_draft_production' => $this->buildUpdateDraftProduction($rawPayload),
                'submit_draft_production' => $this->buildSubmitDraftProduction($rawPayload),
                'cancel_draft_production' => $this->buildCancelDraftProduction($rawPayload),
                'bulk_create_draft_productions' => $this->buildBulkCreateDraftProductions($rawPayload, $duplicatePolicy),
            };

            $requiredPermissions = ProductionMutationCatalog::resolveRequiredPermissions(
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

            if ($riskLevel !== $actionMeta['default_risk']) {
                $elevatedPermCheck = $this->guard->canPropose($user, [
                    'operation_type' => $actionMeta['operation_type'],
                    'target_count' => $targetCount,
                    'is_bulk' => $isBulk,
                    'risk_level' => $riskLevel,
                    'required_permissions' => $requiredPermissions,
                ]);
                if (!$elevatedPermCheck['allowed']) {
                    $this->auditService->record('proposal_denied', $user, [
                        'module_key' => $moduleKey,
                        'action_name' => $actionName,
                        'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
                        'permissions_checked' => $elevatedPermCheck['checked_permissions'],
                        'permission_granted' => false,
                        'result_status' => 'denied',
                        'error_message' => $elevatedPermCheck['reason'],
                        'request' => $request,
                    ]);
                    throw new HttpException(403, (string) ($elevatedPermCheck['reason'] ?? 'Missing high-impact mutation permissions.'), null, [], 403);
                }
            }

            $requiresChallenge = $riskLevel === AiMutationProposal::RISK_HIGH
                || $isBulk
                || $targetCount > $highImpactThreshold;

            $previewSummary = $built['preview_summary'];
            $previewSummary['stage'] = (string) config('ai_mutations.stage', '4e_production_pilot');
            $previewSummary['executable'] = true;
            $previewSummary['module_key'] = ProductionMutationCatalog::MODULE_KEY;
            $previewSummary['action_name'] = $actionName;
            $previewSummary['domain_service'] = ProductionMutationCatalog::DOMAIN_SERVICE;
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
                'module_key' => ProductionMutationCatalog::MODULE_KEY,
                'action_name' => $actionName,
                'operation_type' => $actionMeta['operation_type'],
                'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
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
                    'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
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
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildCreateDraftProduction(array $rawPayload): array
    {
        $this->assertProductionInputAllowlist($rawPayload);

        $normalized = $this->domainService->normalizeAndComputeProduction($rawPayload);
        $header = $normalized['header'];
        $totals = $normalized['totals'];
        $warnings = $normalized['warnings'];

        $this->domainService->assertFiscalYearsOpen($header['date'], $header['charge_id'] ?? null);

        $conflicts = $this->domainService->findDuplicateConflicts($header);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            $msg = $first['field'] === 'charge_id'
                ? "Charge #{$first['charge_id']} is already linked to existing production #{$first['production_id']}."
                : "Duplicate tracking number '{$first['tracking_number']}' detected in existing production #{$first['production_id']}.";
            throw ValidationException::withMessages([
                $first['field'] => [$msg],
            ]);
        }

        $supplierPlafond = $this->evaluateSupplierPlafond(
            $header['supplier_id'] ?? null,
            $header['date'],
            (float) $totals['total_price'],
            'supplier_id',
            $warnings
        );

        $clientPlafond = $this->evaluateClientPlafond(
            $header['client_id'] ?? null,
            $header['date'],
            (float) $totals['total_price'],
            'client_id',
            $warnings
        );

        $yieldPct = $this->evaluateYieldSurplus($totals, $warnings);
        $stockImpact = $this->buildStockImpactFromDetails(
            $normalized['details'],
            $normalized['stock_out_requests'],
            $header['reception_tracking_number'][0] ?? null,
            null,
            $normalized['package_details'] ?? []
        );
        $hasStockOut = $this->hasStockOutOperation($normalized['details']);

        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);
        $isHighRisk = (float) $totals['total_price'] >= $highValueThreshold
            || $hasStockOut
            || !empty($supplierPlafond['is_reached'])
            || !empty($clientPlafond['is_reached'])
            || ($yieldPct !== null && $yieldPct > self::YIELD_SURPLUS_THRESHOLD_PCT);

        $risk = $isHighRisk ? AiMutationProposal::RISK_HIGH : AiMutationProposal::RISK_MEDIUM;

        $normalizedProductionPayload = $this->buildNormalizedProductionPayload($normalized);
        $productionLines = $this->buildProductionLinesPreview($normalized['details']);
        $diffs = $this->buildCreateDiffs($header, $totals, count($normalized['details']));
        $productionSummary = $this->buildProductionSummary(
            $header,
            $totals,
            $normalized['client_totals_overridden'],
            false,
            $yieldPct,
            $supplierPlafond,
            $clientPlafond
        );

        $aggregates = $this->buildAggregates(
            1,
            count($normalized['details']),
            $totals
        );

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'productions',
                'action' => 'create',
                'date' => $header['date'],
                'production_category_id' => $header['production_category_id'],
                'charge_id' => $header['charge_id'],
                'supplier_id' => $header['supplier_id'],
                'client_id' => $header['client_id'],
                'production_tracking_number' => $header['production_tracking_number'],
            ]],
            'target_versions' => null,
            'normalized_payload' => [
                'production' => $normalizedProductionPayload,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Create draft production on %s (%d line(s), %.2f kg, %.2f MAD, equilibrium %+.2f kg [%s])',
                    $header['date'],
                    count($normalized['details']),
                    $totals['total_weight'],
                    $totals['total_price'],
                    $totals['equilibrium'],
                    $totals['equilibrium_status']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'production_summary' => $productionSummary,
                'production_lines' => $productionLines,
                'stock_impact' => $stockImpact,
                'aggregates' => $aggregates,
                'totals' => $aggregates,
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildUpdateDraftProduction(array $rawPayload): array
    {
        $changesInput = $rawPayload['changes'] ?? null;
        if ($changesInput !== null && !is_array($changesInput)) {
            throw ValidationException::withMessages(['changes' => ['Changes must be an object.']]);
        }

        if (is_array($changesInput)) {
            $this->assertAllowlistedFields($rawPayload, ['production_id', 'id', 'changes']);
            $production = $this->resolveProduction($rawPayload);
            $rawChanges = $changesInput;
        } else {
            $production = $this->resolveProduction($rawPayload);
            $rawChanges = $rawPayload;
            unset($rawChanges['production_id'], $rawChanges['id']);
        }

        if (empty($rawChanges)) {
            throw ValidationException::withMessages([
                'changes' => ['At least one allowlisted field must be provided to update the draft production.'],
            ]);
        }

        $this->assertProductionInputAllowlist($rawChanges);
        $this->domainService->assertProductionMutable($production, true);

        if ($production->date) {
            $this->domainService->assertFiscalYearsOpen($production->date->toDateString(), $production->charge_id);
        }

        $hydratedInput = $this->hydrateProductionUpdateInput($production, $rawChanges);
        $normalized = $this->domainService->normalizeAndComputeProduction($hydratedInput, (int) $production->id);
        $header = $normalized['header'];
        $totals = $normalized['totals'];
        $warnings = $normalized['warnings'];

        $this->domainService->assertFiscalYearsOpen($header['date'], $header['charge_id'] ?? null);

        $conflicts = $this->domainService->findDuplicateConflicts($header, (int) $production->id);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            $msg = $first['field'] === 'charge_id'
                ? "Charge #{$first['charge_id']} conflicts with existing production #{$first['production_id']}."
                : "Duplicate tracking number '{$first['tracking_number']}' conflicts with production #{$first['production_id']}.";
            throw ValidationException::withMessages([
                $first['field'] => [$msg],
            ]);
        }

        $supplierDelta = $this->computeSupplierPlafondDeltaForPreview(
            $production,
            $header['supplier_id'] ?? null,
            $header['date'],
            (float) $totals['total_price']
        );
        $supplierPlafond = $this->evaluateSupplierPlafond(
            $header['supplier_id'] ?? null,
            $header['date'],
            $supplierDelta,
            'supplier_id',
            $warnings
        );

        $clientDelta = $this->computeClientPlafondDeltaForPreview(
            $production,
            $header['client_id'] ?? null,
            $header['date'],
            (float) $totals['total_price']
        );
        $clientPlafond = $this->evaluateClientPlafond(
            $header['client_id'] ?? null,
            $header['date'],
            $clientDelta,
            'client_id',
            $warnings
        );

        $yieldPct = $this->evaluateYieldSurplus($totals, $warnings);
        $stockImpact = $this->buildStockImpactFromDetails(
            $normalized['details'],
            $normalized['stock_out_requests'],
            $header['reception_tracking_number'][0] ?? null,
            null,
            $normalized['package_details'] ?? []
        );
        $hasStockOut = $this->hasStockOutOperation($normalized['details']);

        $version = $this->domainService->computeProductionVersion($production);
        $oldTotalPrice = round((float) ($production->total_price ?? 0), 2);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);

        $isHighRisk = (float) $totals['total_price'] >= $highValueThreshold
            || abs((float) $totals['total_price'] - $oldTotalPrice) >= $highValueThreshold
            || $hasStockOut
            || !empty($supplierPlafond['is_reached'])
            || !empty($clientPlafond['is_reached'])
            || ($yieldPct !== null && $yieldPct > self::YIELD_SURPLUS_THRESHOLD_PCT);

        $risk = $isHighRisk ? AiMutationProposal::RISK_HIGH : AiMutationProposal::RISK_MEDIUM;

        $diffs = $this->buildUpdateDiffs($production, $header, $totals, count($normalized['details']));
        $normalizedProductionPayload = $this->buildNormalizedProductionPayload($normalized);
        $productionLines = $this->buildProductionLinesPreview($normalized['details']);
        $productionSummary = $this->buildProductionSummary(
            $header,
            $totals,
            $normalized['client_totals_overridden'],
            false,
            $yieldPct,
            $supplierPlafond,
            $clientPlafond,
            [
                'previous_total_price_mad' => $oldTotalPrice,
                'previous_total_weight_kg' => round((float) ($production->total_weight ?? 0), 2),
                'previous_secondary_packaging_cost_mad' => round((float) ($production->total_secondary_packaging_cost ?? 0), 2),
            ]
        );

        $aggregates = $this->buildAggregates(
            1,
            count($normalized['details']),
            $totals
        );

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'productions',
                'id' => (int) $production->id,
                'date' => $header['date'],
                'production_category_id' => $header['production_category_id'],
                'charge_id' => $header['charge_id'],
                'supplier_id' => $header['supplier_id'],
                'client_id' => $header['client_id'],
            ]],
            'target_versions' => [
                "production:{$production->id}" => $version,
            ],
            'normalized_payload' => [
                'production_id' => (int) $production->id,
                'production' => $normalizedProductionPayload,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Update draft production #%d (%d line(s), %.2f kg, %.2f MAD, equilibrium %+.2f kg [%s])',
                    $production->id,
                    count($normalized['details']),
                    $totals['total_weight'],
                    $totals['total_price'],
                    $totals['equilibrium'],
                    $totals['equilibrium_status']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'production_summary' => $productionSummary,
                'production_lines' => $productionLines,
                'stock_impact' => $stockImpact,
                'aggregates' => $aggregates,
                'totals' => $aggregates,
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildSubmitDraftProduction(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::SUBMIT_ALLOWLIST);
        $production = $this->resolveProduction($rawPayload);

        $validated = Validator::make($rawPayload, [
            'notes' => 'nullable|string|max:1000',
            'reason' => 'nullable|string|max:255',
        ])->validate();

        $this->domainService->assertProductionMutable($production, false);

        if ((bool) $production->allow_invoice) {
            throw ValidationException::withMessages([
                'production_id' => ["Production #{$production->id} has already been submitted for invoicing."],
            ]);
        }

        $activeDetails = $production->detailProductions()
            ->whereNull('deleted_at')
            ->with(['stockable', 'detailProductionCategory', 'warehouse'])
            ->orderBy('id')
            ->get();

        if ($activeDetails->isEmpty()) {
            throw ValidationException::withMessages([
                'production_id' => ["Production #{$production->id} has no active detail lines and cannot be submitted."],
            ]);
        }

        $dateStr = $production->date ? $production->date->toDateString() : now()->toDateString();
        $this->domainService->assertFiscalYearsOpen($dateStr, $production->charge_id);

        $sumWeight = round((float) $activeDetails->sum('weight'), 2);
        $sumPrice = round((float) $activeDetails->sum(function (DetailProduction $dp): float {
            $w = (float) ($dp->weight ?? 0);
            $up = (float) ($dp->unit_price ?? 0);
            $nbr = (float) ($dp->nbr_box ?? 0);
            if ($w > 0 && $up > 0) {
                return round($w * $up, 2);
            }
            if ($nbr > 0 && $up > 0 && $w <= 0) {
                return round($nbr * $up, 2);
            }
            return 0.0;
        }), 2);
        $hasManualPackages = $production->detailProductionPackages()->whereNull('deleted_at')->exists();
        $sumSecondaryCost = $hasManualPackages
            ? round((float) ($production->total_secondary_packaging_cost ?? 0), 2)
            : 0.0;

        $equilibrium = $this->computeEquilibriumFromModel($production, $activeDetails);

        $warnings = [
            "Submitting readies production #{$production->id} for future manual supplier/client invoicing (allow_invoice=true). No invoice or payment will be created.",
        ];

        $delta = max(0.0, round($sumPrice - (float) ($production->total_price ?? 0), 2));
        $supplierPlafond = $this->evaluateSupplierPlafond(
            $production->supplier_id !== null ? (int) $production->supplier_id : null,
            $dateStr,
            $delta,
            'production_id',
            $warnings
        );
        $clientPlafond = $this->evaluateClientPlafond(
            $production->client_id !== null ? (int) $production->client_id : null,
            $dateStr,
            $delta,
            'production_id',
            $warnings
        );

        $totals = [
            'total_weight' => $sumWeight,
            'total_price' => $sumPrice,
            'total_secondary_packaging_cost' => $sumSecondaryCost,
            'fresh_reception_weight' => $equilibrium['fresh_reception_weight'],
            'frozen_production_weight' => $equilibrium['frozen_production_weight'],
            'guano_production_weight' => $equilibrium['guano_production_weight'],
            'equilibrium' => $equilibrium['equilibrium'],
            'equilibrium_status' => $equilibrium['equilibrium_status'],
        ];
        $yieldPct = $this->evaluateYieldSurplus($totals, $warnings);

        $version = $this->domainService->computeProductionVersion($production);
        $diffs = [
            ['field' => 'allow_invoice', 'before' => false, 'after' => true],
        ];
        if (abs((float) ($production->total_price ?? 0) - $sumPrice) > 0.01) {
            $diffs[] = ['field' => 'total_price', 'before' => (float) $production->total_price, 'after' => $sumPrice];
        }
        if (abs((float) ($production->total_weight ?? 0) - $sumWeight) > 0.01) {
            $diffs[] = ['field' => 'total_weight', 'before' => (float) $production->total_weight, 'after' => $sumWeight];
        }

        $headerForSummary = [
            'date' => $dateStr,
            'production_category_id' => (int) $production->production_category_id,
            'production_type' => $production->production_type,
            'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
            'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
            'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
        ];

        $productionSummary = $this->buildProductionSummary(
            $headerForSummary,
            $totals,
            false,
            true,
            $yieldPct,
            $supplierPlafond,
            $clientPlafond
        );
        $aggregates = $this->buildAggregates(1, $activeDetails->count(), $totals);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'productions',
                'id' => (int) $production->id,
                'date' => $dateStr,
                'production_category_id' => (int) $production->production_category_id,
                'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
                'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
                'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
            ]],
            'target_versions' => [
                "production:{$production->id}" => $version,
            ],
            'normalized_payload' => array_filter([
                'production_id' => (int) $production->id,
                'notes' => $validated['notes'] ?? null,
                'reason' => $validated['reason'] ?? null,
            ], static fn ($v) => $v !== null),
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Submit draft production #%d for manual invoicing (%.2f kg, %.2f MAD)',
                    $production->id,
                    $sumWeight,
                    $sumPrice
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'production_summary' => $productionSummary,
                'production_lines' => $this->buildProductionLinesFromModels($activeDetails->all()),
                'stock_impact' => [],
                'aggregates' => $aggregates,
                'totals' => $aggregates,
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildCancelDraftProduction(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::CANCEL_ALLOWLIST);
        $production = $this->resolveProduction($rawPayload);

        $validated = Validator::make($rawPayload, [
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ])->validate();

        $this->domainService->assertProductionMutable($production, true);

        $dateStr = $production->date ? $production->date->toDateString() : now()->toDateString();
        $this->domainService->assertFiscalYearsOpen($dateStr, $production->charge_id);

        $activeDetails = $production->detailProductions()
            ->whereNull('deleted_at')
            ->with(['detailProductionCategory', 'warehouse'])
            ->orderBy('id')
            ->get();

        $activePackages = $production->detailProductionPackages()
            ->whereNull('deleted_at')
            ->with(['packageType', 'warehouse'])
            ->orderBy('id')
            ->get();

        $warehouseOpsCount = $activeDetails->filter(static function (DetailProduction $dp): bool {
            return !empty($dp->warehouse_id) && !empty($dp->warehouse_operation);
        })->count() + $activePackages->count();

        $reason = $validated['reason'] ?? $validated['notes'] ?? null;
        $version = $this->domainService->computeProductionVersion($production);

        $warnings = [
            "Production #{$production->id} will be soft-deleted (never hard-deleted) and its primary + secondary packaging warehouse operation(s) across {$warehouseOpsCount} line(s) will be reversed.",
        ];

        $diffs = [
            ['field' => 'deleted_at', 'before' => null, 'after' => '(soft-deleted)'],
            ['field' => 'warehouse_operations_reversed', 'before' => $warehouseOpsCount, 'after' => 0],
        ];
        if ($reason !== null && trim((string) $reason) !== '') {
            $diffs[] = ['field' => 'cancellation_reason', 'before' => null, 'after' => trim((string) $reason)];
        }

        $totals = [
            'total_weight' => round((float) ($production->total_weight ?? 0), 2),
            'total_price' => round((float) ($production->total_price ?? 0), 2),
            'total_secondary_packaging_cost' => round((float) ($production->total_secondary_packaging_cost ?? 0), 2),
            'fresh_reception_weight' => round((float) ($production->fresh_reception_weight ?? 0), 2),
            'frozen_production_weight' => round((float) ($production->frozen_production_weight ?? 0), 2),
            'guano_production_weight' => round((float) ($production->guano_production_weight ?? 0), 2),
            'equilibrium' => round((float) ($production->equilibrium ?? 0), 2),
            'equilibrium_status' => (string) ($production->equilibrium_status ?? 'balanced'),
        ];

        $headerForSummary = [
            'date' => $dateStr,
            'production_category_id' => (int) $production->production_category_id,
            'production_type' => $production->production_type,
            'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
            'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
            'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
        ];

        $productionSummary = $this->buildProductionSummary(
            $headerForSummary,
            $totals,
            false,
            (bool) $production->allow_invoice,
            null,
            null,
            null
        );

        $stockImpact = $this->buildReversalStockImpact($activeDetails->all(), $activePackages->all());
        $aggregates = $this->buildAggregates(1, $activeDetails->count(), $totals, [
            'warehouse_operations_to_reverse' => $warehouseOpsCount,
        ]);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'productions',
                'id' => (int) $production->id,
                'date' => $dateStr,
                'production_category_id' => (int) $production->production_category_id,
                'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
                'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
                'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
            ]],
            'target_versions' => [
                "production:{$production->id}" => $version,
            ],
            'normalized_payload' => array_filter([
                'production_id' => (int) $production->id,
                'reason' => $reason !== null && trim((string) $reason) !== '' ? trim((string) $reason) : null,
            ], static fn ($v) => $v !== null),
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Cancel (soft-delete) draft production #%d (%.2f kg, %.2f MAD)',
                    $production->id,
                    $totals['total_weight'],
                    $totals['total_price']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'production_summary' => $productionSummary,
                'production_lines' => $this->buildProductionLinesFromModels($activeDetails->all()),
                'stock_impact' => $stockImpact,
                'aggregates' => $aggregates,
                'totals' => $aggregates,
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array<string, mixed>
     */
    private function buildBulkCreateDraftProductions(array $rawPayload, string $duplicatePolicy): array
    {
        $this->assertAllowlistedFields($rawPayload, ['items', 'records', 'defaults']);
        $items = $rawPayload['items'] ?? $rawPayload['records'] ?? null;

        $maxBulkItems = max(0, (int) config('ai_mutations.production.max_bulk_items', 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) config('ai_mutations.production.max_bulk_total_mad', 25000000);

        if (!is_array($items) || empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft production creation requires a non-empty items array.'],
            ]);
        }

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk proposal cannot exceed {$maxBulkItems} production items per request."],
            ]);
        }

        $defaults = is_array($rawPayload['defaults'] ?? null) ? $rawPayload['defaults'] : [];
        if (!empty($defaults)) {
            $this->assertProductionInputAllowlist($defaults, 'defaults');
        }

        $normalizedItems = [];
        $targetIdentifiers = [];
        $skippedItems = [];
        $seenBatchKeys = [];
        $seenChargeIds = [];
        $supplierAccumulated = [];
        $clientAccumulated = [];
        $stockOutAccumulated = [];
        $warnings = [];
        $productionLinesPreview = [];
        $stockImpactPreview = [];
        $diffs = [];

        $combinedWeight = 0.0;
        $combinedPrice = 0.0;
        $combinedSecondaryCost = 0.0;
        $combinedFresh = 0.0;
        $combinedFrozen = 0.0;
        $combinedGuano = 0.0;
        $combinedLineCount = 0;

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk production item must be an object.'],
                ]);
            }

            $merged = array_merge($defaults, $rawItem);
            $this->assertProductionInputAllowlist($merged, "items.{$idx}");

            try {
                $normalized = $this->domainService->normalizeAndComputeProduction($merged);
                $this->domainService->assertFiscalYearsOpen(
                    $normalized['header']['date'],
                    $normalized['header']['charge_id'] ?? null
                );
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];
            $catId = (int) $header['production_category_id'];

            $itemChargeId = $header['charge_id'] ?? null;
            if ($itemChargeId !== null && isset($seenChargeIds[(int) $itemChargeId])) {
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = [
                        'index' => $idx,
                        'field' => 'charge_id',
                        'charge_id' => (int) $itemChargeId,
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.charge_id" => ["Duplicate charge_id '#{$itemChargeId}' within bulk payload."],
                ]);
            }

            $prodNums = is_array($header['production_tracking_number']) ? $header['production_tracking_number'] : [];
            $receptionNums = is_array($header['reception_tracking_number']) ? $header['reception_tracking_number'] : [];
            $onpNums = is_array($header['tracking_onp_numbers']) ? $header['tracking_onp_numbers'] : [];

            $intraField = null;
            $intraTracking = null;
            foreach ($prodNums as $num) {
                if (isset($seenBatchKeys["{$catId}:production:{$num}"])) {
                    $intraField = 'production_tracking_number';
                    $intraTracking = $num;
                    break;
                }
            }
            if ($intraField === null) {
                foreach ($receptionNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:reception:{$num}"])) {
                        $intraField = 'reception_tracking_number';
                        $intraTracking = $num;
                        break;
                    }
                }
            }
            if ($intraField === null) {
                foreach ($onpNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:onp:{$num}"])) {
                        $intraField = 'tracking_onp_numbers';
                        $intraTracking = $num;
                        break;
                    }
                }
            }

            if ($intraField !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = [
                        'index' => $idx,
                        'field' => $intraField,
                        'tracking_number' => $intraTracking,
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraField}" => ["Duplicate tracking number '{$intraTracking}' within bulk payload."],
                ]);
            }

            $dbConflicts = $this->domainService->findDuplicateConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = array_filter([
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'] ?? null,
                        'charge_id' => $first['charge_id'] ?? null,
                        'reason' => 'database_duplicate',
                        'existing_production_id' => $first['production_id'],
                    ], static fn ($v) => $v !== null);
                    continue;
                }

                $msg = $first['field'] === 'charge_id'
                    ? "Charge #{$first['charge_id']} conflicts with existing production #{$first['production_id']}."
                    : "Duplicate tracking number '{$first['tracking_number']}' conflicts with production #{$first['production_id']}.";
                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [$msg],
                ]);
            }

            // Cumulative stock_out depletion across batch items
            foreach ($normalized['stock_out_requests'] as $req) {
                $stockKey = "{$req['warehouse_id']}:{$req['stockable_type']}:{$req['stockable_id']}:" . ($req['tracking_number'] ?? '');
                $priorWeight = $stockOutAccumulated[$stockKey] ?? 0.0;
                $projectedWeight = round($priorWeight + (float) $req['weight'], 2);

                if ($projectedWeight > (float) $req['available_before'] + 0.009) {
                    $remaining = max(0.0, round((float) $req['available_before'] - $priorWeight, 2));
                    throw ValidationException::withMessages([
                        "items.{$idx}.details.{$req['line_index']}.weight" => [
                            sprintf(
                                'Cumulative bulk stock_out exceeds available stock in warehouse #%d for %s #%d: requested %.2f kg, remaining %.2f kg.',
                                $req['warehouse_id'],
                                $req['stockable_type'],
                                $req['stockable_id'],
                                $req['weight'],
                                $remaining
                            ),
                        ],
                    ]);
                }

                $stockOutAccumulated[$stockKey] = $projectedWeight;
            }

            if (!empty($header['supplier_id'])) {
                $supId = (int) $header['supplier_id'];
                $supplier = Supplier::query()->whereNull('deleted_at')->find($supId);
                if ($supplier && $supplier->enable_plafond) {
                    $mode = $supplier->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$supId}:{$dateObj->year}"
                        : "{$supId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $supplierAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkSupplierPlafond($supplier, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.supplier_id" => [
                                $plafondCheck['message'] ?: "Cumulative supplier plafond exceeded for supplier #{$supId}.",
                            ],
                        ]);
                    }
                    if (!empty($plafondCheck['is_reached']) && !empty($plafondCheck['message'])) {
                        $warnings[] = 'Item #' . ($idx + 1) . ': ' . $plafondCheck['message'];
                    }
                    $supplierAccumulated[$periodKey] = $projectedDelta;
                }
            }

            if (!empty($header['client_id'])) {
                $cliId = (int) $header['client_id'];
                $client = Client::query()->whereNull('deleted_at')->find($cliId);
                if ($client && $client->enable_plafond) {
                    $mode = $client->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$cliId}:{$dateObj->year}"
                        : "{$cliId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $clientAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkClientPlafond($client, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.client_id" => [
                                $plafondCheck['message'] ?: "Cumulative client plafond exceeded for client #{$cliId}.",
                            ],
                        ]);
                    }
                    if (!empty($plafondCheck['is_reached']) && !empty($plafondCheck['message'])) {
                        $warnings[] = 'Item #' . ($idx + 1) . ': ' . $plafondCheck['message'];
                    }
                    $clientAccumulated[$periodKey] = $projectedDelta;
                }
            }

            if ($itemChargeId !== null) {
                $seenChargeIds[(int) $itemChargeId] = true;
            }
            foreach ($prodNums as $num) {
                $seenBatchKeys["{$catId}:production:{$num}"] = true;
            }
            foreach ($receptionNums as $num) {
                $seenBatchKeys["{$catId}:reception:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            $itemWarnings = $normalized['warnings'];
            $this->evaluateYieldSurplus($totals, $itemWarnings);
            foreach ($itemWarnings as $w) {
                $warnings[] = 'Item #' . ($idx + 1) . ': ' . $w;
            }

            $normalizedItems[] = $this->buildNormalizedProductionPayload($normalized);

            $targetIdentifiers[] = [
                'table' => 'productions',
                'action' => 'create',
                'index' => $idx,
                'date' => $header['date'],
                'production_category_id' => $header['production_category_id'],
                'charge_id' => $header['charge_id'],
                'supplier_id' => $header['supplier_id'],
                'client_id' => $header['client_id'],
                'production_tracking_number' => $header['production_tracking_number'],
            ];

            $combinedWeight = round($combinedWeight + (float) $totals['total_weight'], 2);
            $combinedPrice = round($combinedPrice + (float) $totals['total_price'], 2);
            $combinedSecondaryCost = round($combinedSecondaryCost + (float) $totals['total_secondary_packaging_cost'], 2);
            $combinedFresh = round($combinedFresh + (float) $totals['fresh_reception_weight'], 2);
            $combinedFrozen = round($combinedFrozen + (float) $totals['frozen_production_weight'], 2);
            $combinedGuano = round($combinedGuano + (float) $totals['guano_production_weight'], 2);
            $combinedLineCount += count($normalized['details']);

            if (count($diffs) < 20) {
                $diffs[] = [
                    'field' => "production[{$idx}] ({$header['date']})",
                    'before' => null,
                    'after' => sprintf(
                        '%.2f kg, %.2f MAD (%d line(s), eq %+.2f kg)',
                        $totals['total_weight'],
                        $totals['total_price'],
                        count($normalized['details']),
                        $totals['equilibrium']
                    ),
                ];
            }

            if (count($productionLinesPreview) < 50) {
                foreach ($this->buildProductionLinesPreview($normalized['details'], $idx) as $line) {
                    if (count($productionLinesPreview) >= 50) {
                        break;
                    }
                    $productionLinesPreview[] = $line;
                }
            }

            if (count($stockImpactPreview) < 50) {
                $itemStockImpact = $this->buildStockImpactFromDetails(
                    $normalized['details'],
                    $normalized['stock_out_requests'],
                    $header['reception_tracking_number'][0] ?? null,
                    $idx,
                    $normalized['package_details'] ?? []
                );
                foreach ($itemStockImpact as $impact) {
                    if (count($stockImpactPreview) >= 50) {
                        break;
                    }
                    $stockImpactPreview[] = $impact;
                }
            }
        }

        if (empty($normalizedItems)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk production items match existing tracking numbers or charge_ids and would be skipped; nothing to create.'],
            ]);
        }

        if ($combinedPrice > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total price ({$combinedPrice} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $count = count($normalizedItems);
        $skipCount = count($skippedItems);
        if ($skipCount > 0) {
            $warnings[] = "{$skipCount} duplicate production(s) will be skipped under duplicate_policy=skip.";
        }

        $combinedEquilibrium = round(($combinedFrozen + $combinedGuano) - $combinedFresh, 2);
        $combinedEquilibriumStatus = $combinedEquilibrium > 0
            ? 'surplus'
            : ($combinedEquilibrium < 0 ? 'shortage' : 'balanced');

        $combinedTotals = [
            'total_weight' => $combinedWeight,
            'total_price' => $combinedPrice,
            'total_secondary_packaging_cost' => $combinedSecondaryCost,
            'fresh_reception_weight' => $combinedFresh,
            'frozen_production_weight' => $combinedFrozen,
            'guano_production_weight' => $combinedGuano,
            'equilibrium' => $combinedEquilibrium,
            'equilibrium_status' => $combinedEquilibriumStatus,
        ];

        $productionSummary = [
            'currency' => 'MAD',
            'total_weight_kg' => $combinedWeight,
            'total_price_mad' => $combinedPrice,
            'total_secondary_packaging_cost_mad' => $combinedSecondaryCost,
            'fresh_reception_weight_kg' => $combinedFresh,
            'frozen_production_weight_kg' => $combinedFrozen,
            'guano_production_weight_kg' => $combinedGuano,
            'equilibrium_kg' => $combinedEquilibrium,
            'equilibrium_status' => $combinedEquilibriumStatus,
            'allow_invoice' => false,
        ];

        $aggregates = $this->buildAggregates($count, $combinedLineCount, $combinedTotals, [
            'items_count' => $count + $skipCount,
            'will_create_count' => $count,
            'will_skip_count' => $skipCount,
        ]);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => $count,
            'target_identifiers' => $targetIdentifiers,
            'target_versions' => null,
            'normalized_payload' => [
                'items' => $normalizedItems,
                'preview_skipped_duplicates' => $skippedItems,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Bulk create %d draft production(s)%s (%.2f kg, %.2f MAD)',
                    $count,
                    $skipCount > 0 ? " ({$skipCount} duplicate(s) skipped)" : '',
                    $combinedWeight,
                    $combinedPrice
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'skipped_duplicates' => $skippedItems,
                'production_summary' => $productionSummary,
                'production_lines' => $productionLinesPreview,
                'stock_impact' => $stockImpactPreview,
                'aggregates' => $aggregates,
                'totals' => $aggregates,
                'warnings' => $warnings,
                'validation_errors' => [],
            ],
        ];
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
                    $k => ["Field '{$k}' is strictly prohibited in Stage 4E Production proposals."],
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
                    $k === 'allow_invoice'
                        ? "Direct edits to 'allow_invoice' are prohibited; use submit_draft_production."
                        : "Field '{$k}' is not allowlisted for this action.",
                ];
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertProductionInputAllowlist(array $payload, string $prefix = ''): void
    {
        $this->assertAllowlistedFields($payload, ProductionDomainService::HEADER_ALLOWLIST, $prefix);

        if (isset($payload['details']) && is_array($payload['details'])) {
            $detailPrefix = $prefix !== '' ? "{$prefix}.details" : 'details';
            foreach (array_values($payload['details']) as $idx => $detail) {
                if (!is_array($detail)) {
                    throw ValidationException::withMessages([
                        "{$detailPrefix}.{$idx}" => ['Each detail line must be an object.'],
                    ]);
                }
                $this->assertAllowlistedFields($detail, ProductionDomainService::DETAIL_ALLOWLIST, "{$detailPrefix}.{$idx}");
            }
        }

        if (isset($payload['package_details']) && is_array($payload['package_details'])) {
            $pkgPrefix = $prefix !== '' ? "{$prefix}.package_details" : 'package_details';
            $pkgAllowlist = ['package_type_id', 'nbr_box', 'multiplier', 'warehouse_id', 'notes'];
            foreach (array_values($payload['package_details']) as $idx => $pkg) {
                if (!is_array($pkg)) {
                    throw ValidationException::withMessages([
                        "{$pkgPrefix}.{$idx}" => ['Each package detail line must be an object.'],
                    ]);
                }
                $this->assertAllowlistedFields($pkg, $pkgAllowlist, "{$pkgPrefix}.{$idx}");
            }
        }
    }

    /**
     * @param array<string, mixed> $rawPayload
     */
    private function resolveProduction(array $rawPayload): Production
    {
        $id = $rawPayload['production_id'] ?? $rawPayload['id'] ?? null;
        if ($id === null || $id === '' || !is_numeric($id) || (int) $id <= 0) {
            throw ValidationException::withMessages([
                'production_id' => ['Target production_id is required.'],
            ]);
        }

        $production = Production::withTrashed()->whereKey((int) $id)->first();
        if (!$production) {
            throw ValidationException::withMessages([
                'production_id' => ['Target production was not found.'],
            ]);
        }

        return $production;
    }

    /**
     * Hydrate omitted header/details on update_draft_production so both partial edits and full payloads work cleanly.
     *
     * @param array<string, mixed> $rawChanges
     * @return array<string, mixed>
     */
    private function hydrateProductionUpdateInput(Production $production, array $rawChanges): array
    {
        $base = [
            'date' => $production->date ? $production->date->toDateString() : now()->toDateString(),
            'production_category_id' => (int) $production->production_category_id,
            'reception_tracking_number' => $production->reception_tracking_number,
            'tracking_onp_numbers' => $production->tracking_onp_numbers,
            'production_tracking_number' => $production->production_tracking_number,
            'production_type' => $production->production_type,
            'fishery_id' => $production->fishery_id !== null ? (int) $production->fishery_id : null,
            'ship_id' => $production->ship_id !== null ? (int) $production->ship_id : null,
            'origin_id' => $production->origin_id !== null ? (int) $production->origin_id : null,
            'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
            'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
            'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
        ];

        $merged = array_merge($base, $rawChanges);

        if (!array_key_exists('details', $merged)) {
            $merged['details'] = $production->detailProductions()
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get()
                ->map(static fn (DetailProduction $dp): array => [
                    'detail_production_category_id' => (int) $dp->detail_production_category_id,
                    'article_description' => $dp->article_description,
                    'stockable_type' => $dp->stockable_type,
                    'stockable_id' => $dp->stockable_id !== null ? (int) $dp->stockable_id : null,
                    'weight' => $dp->weight !== null ? (float) $dp->weight : 0.0,
                    'unit_price' => $dp->unit_price !== null ? (float) $dp->unit_price : 0.0,
                    'package_type_id' => $dp->package_type_id !== null ? (int) $dp->package_type_id : null,
                    'nbr_box' => $dp->nbr_box !== null ? (float) $dp->nbr_box : 0.0,
                    'warehouse_id' => $dp->warehouse_id !== null ? (int) $dp->warehouse_id : null,
                    'warehouse_operation' => $dp->warehouse_operation,
                    'truck_id' => $dp->truck_id !== null ? (int) $dp->truck_id : null,
                ])
                ->all();
        }

        if (!array_key_exists('package_details', $merged)) {
            $existingPackages = $production->detailProductionPackages()
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get();
            if ($existingPackages->isNotEmpty()) {
                $merged['package_details'] = $existingPackages
                    ->map(static fn ($pkg): array => [
                        'package_type_id' => (int) $pkg->package_type_id,
                        'nbr_box' => $pkg->nbr_box !== null ? (float) $pkg->nbr_box : 0.0,
                        'multiplier' => $pkg->multiplier !== null ? (float) $pkg->multiplier : 1.0,
                        'warehouse_id' => $pkg->warehouse_id !== null ? (int) $pkg->warehouse_id : null,
                        'notes' => $pkg->notes,
                    ])
                    ->all();
            }
        }

        return $merged;
    }

    /**
     * @param array<int, string> $warnings
     * @return array<string, mixed>|null
     */
    private function evaluateSupplierPlafond(
        ?int $supplierId,
        string $date,
        float $newAmount,
        string $errorField,
        array &$warnings
    ): ?array {
        if ($supplierId === null || $supplierId <= 0) {
            return null;
        }

        $supplier = Supplier::query()->whereNull('deleted_at')->find($supplierId);
        if (!$supplier) {
            return null;
        }

        $check = $this->plafondService->checkSupplierPlafond($supplier, $date, $newAmount);
        if (!empty($check['is_blocked'])) {
            throw ValidationException::withMessages([
                $errorField => [$check['message'] ?: "Supplier #{$supplierId} plafond reached; operation is blocked."],
            ]);
        }

        if (!empty($check['is_reached']) && !empty($check['message'])) {
            $warnings[] = (string) $check['message'];
        }

        return $check;
    }

    /**
     * @param array<int, string> $warnings
     * @return array<string, mixed>|null
     */
    private function evaluateClientPlafond(
        ?int $clientId,
        string $date,
        float $newAmount,
        string $errorField,
        array &$warnings
    ): ?array {
        if ($clientId === null || $clientId <= 0) {
            return null;
        }

        $client = Client::query()->whereNull('deleted_at')->find($clientId);
        if (!$client) {
            return null;
        }

        $check = $this->plafondService->checkClientPlafond($client, $date, $newAmount);
        if (!empty($check['is_blocked'])) {
            throw ValidationException::withMessages([
                $errorField => [$check['message'] ?: "Client #{$clientId} plafond reached; operation is blocked."],
            ]);
        }

        if (!empty($check['is_reached']) && !empty($check['message'])) {
            $warnings[] = (string) $check['message'];
        }

        return $check;
    }

    private function computeSupplierPlafondDeltaForPreview(Production $existing, ?int $newSupplierId, string $newDate, float $newTotalPrice): float
    {
        if ($newSupplierId === null || (int) $existing->supplier_id !== (int) $newSupplierId || !$existing->date) {
            return round($newTotalPrice, 2);
        }

        $supplier = Supplier::query()->whereNull('deleted_at')->find($newSupplierId);
        if (!$supplier) {
            return round($newTotalPrice, 2);
        }

        $oldDate = Carbon::parse($existing->date);
        $targetDate = Carbon::parse($newDate);
        $mode = $supplier->plafond_mode ?: 'monthly';

        $samePeriod = $mode === 'yearly'
            ? ((int) $oldDate->year === (int) $targetDate->year)
            : ((int) $oldDate->year === (int) $targetDate->year && (int) $oldDate->month === (int) $targetDate->month);

        if (!$samePeriod) {
            return round($newTotalPrice, 2);
        }

        return max(0.0, round($newTotalPrice - (float) ($existing->total_price ?? 0), 2));
    }

    private function computeClientPlafondDeltaForPreview(Production $existing, ?int $newClientId, string $newDate, float $newTotalPrice): float
    {
        if ($newClientId === null || (int) $existing->client_id !== (int) $newClientId || !$existing->date) {
            return round($newTotalPrice, 2);
        }

        $client = Client::query()->whereNull('deleted_at')->find($newClientId);
        if (!$client) {
            return round($newTotalPrice, 2);
        }

        $oldDate = Carbon::parse($existing->date);
        $targetDate = Carbon::parse($newDate);
        $mode = $client->plafond_mode ?: 'monthly';

        $samePeriod = $mode === 'yearly'
            ? ((int) $oldDate->year === (int) $targetDate->year)
            : ((int) $oldDate->year === (int) $targetDate->year && (int) $oldDate->month === (int) $targetDate->month);

        if (!$samePeriod) {
            return round($newTotalPrice, 2);
        }

        return max(0.0, round($newTotalPrice - (float) ($existing->total_price ?? 0), 2));
    }

    /**
     * @param array<string, mixed> $totals
     * @param array<int, string> $warnings
     */
    private function evaluateYieldSurplus(array $totals, array &$warnings): ?float
    {
        $freshWeight = (float) ($totals['fresh_reception_weight'] ?? 0);
        if ($freshWeight <= 0) {
            return null;
        }

        $outputWeight = (float) ($totals['frozen_production_weight'] ?? 0) + (float) ($totals['guano_production_weight'] ?? 0);
        $yieldPct = round(($outputWeight / $freshWeight) * 100, 2);

        if ($yieldPct > self::YIELD_SURPLUS_THRESHOLD_PCT) {
            $warnings[] = sprintf(
                'Production yield (%.2f%%: %.2f kg output vs %.2f kg fresh reception) exceeds 115%% threshold; elevated to high risk.',
                $yieldPct,
                $outputWeight,
                $freshWeight
            );
        }

        return $yieldPct;
    }

    /**
     * @param array<int, array<string, mixed>> $details
     */
    private function hasStockOutOperation(array $details): bool
    {
        foreach ($details as $d) {
            if (($d['warehouse_operation'] ?? null) === 'stock_out') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $details
     * @param array<int, array<string, mixed>> $stockOutRequests
     * @param array<int, array<string, mixed>> $packageDetails
     * @return array<int, array<string, mixed>>
     */
    private function buildStockImpactFromDetails(
        array $details,
        array $stockOutRequests,
        ?string $lotNumber,
        ?int $batchIndex = null,
        array $packageDetails = []
    ): array {
        $stockOutByLine = [];
        foreach ($stockOutRequests as $req) {
            $stockOutByLine[(int) $req['line_index']] = $req;
        }

        $warehouseIds = array_values(array_unique(array_filter(array_merge(
            array_map(
                static fn (array $d): ?int => isset($d['warehouse_id']) ? (int) $d['warehouse_id'] : null,
                $details
            ),
            array_map(
                static fn (array $p): ?int => isset($p['warehouse_id']) ? (int) $p['warehouse_id'] : null,
                $packageDetails
            )
        ))));
        $warehouses = !empty($warehouseIds)
            ? Warehouse::query()->whereIn('id', $warehouseIds)->pluck('name', 'id')->all()
            : [];

        $impact = [];
        foreach ($details as $idx => $d) {
            $whId = $d['warehouse_id'] ?? null;
            $whOp = $d['warehouse_operation'] ?? null;
            $sType = $d['stockable_type'] ?? null;
            $sId = $d['stockable_id'] ?? null;

            if ($whId && $whOp && $sType && $sId) {
                $weight = (float) ($d['weight'] ?? 0);
                $nbrBox = (float) ($d['nbr_box'] ?? 0);
                $entry = [
                    'line' => $idx + 1,
                    'kind' => 'primary_stock',
                    'warehouse_id' => (int) $whId,
                    'warehouse_name' => $warehouses[(int) $whId] ?? null,
                    'warehouse_operation' => $whOp,
                    'stockable_type' => $sType,
                    'stockable_id' => (int) $sId,
                    'lot_number' => $lotNumber,
                    'weight_delta_kg' => $whOp === 'stock_out' ? -$weight : $weight,
                    'package_count_delta' => $whOp === 'stock_out' ? -$nbrBox : $nbrBox,
                ];
                if ($whOp === 'stock_out' && isset($stockOutByLine[$idx])) {
                    $availBefore = (float) $stockOutByLine[$idx]['available_before'];
                    $entry['available_before_kg'] = $availBefore;
                    $entry['projected_after_kg'] = max(0.0, round($availBefore - $weight, 2));
                }
                if ($batchIndex !== null) {
                    $entry['batch_index'] = $batchIndex;
                }
                $impact[] = $entry;
            }
        }

        foreach ($packageDetails as $pIdx => $pkg) {
            $pWhId = isset($pkg['warehouse_id']) && $pkg['warehouse_id'] !== null ? (int) $pkg['warehouse_id'] : null;
            $pkgEntry = [
                'line' => $pIdx + 1,
                'kind' => 'manual_packaging_stock_out',
                'warehouse_id' => $pWhId,
                'warehouse_name' => $pWhId ? ($warehouses[$pWhId] ?? null) : null,
                'warehouse_operation' => 'stock_out',
                'package_type_id' => (int) $pkg['package_type_id'],
                'nbr_box' => (float) ($pkg['nbr_box'] ?? 0),
                'multiplier' => (float) ($pkg['multiplier'] ?? 1),
                'consumed_quantity' => (float) ($pkg['consumed_quantity'] ?? (($pkg['nbr_box'] ?? 0) * ($pkg['multiplier'] ?? 1))),
            ];
            if ($batchIndex !== null) {
                $pkgEntry['batch_index'] = $batchIndex;
            }
            $impact[] = $pkgEntry;
        }

        return $impact;
    }

    /**
     * @param array<int, DetailProduction> $models
     * @param array<int, \App\Models\DetailProductionPackage> $packageModels
     * @return array<int, array<string, mixed>>
     */
    private function buildReversalStockImpact(array $models, array $packageModels = []): array
    {
        $impact = [];
        foreach (array_values($models) as $idx => $dp) {
            if ($dp->warehouse_id && $dp->warehouse_operation && $dp->stockable_type && $dp->stockable_id) {
                $weight = round((float) ($dp->weight ?? 0), 2);
                $nbrBox = round((float) ($dp->nbr_box ?? 0), 2);
                $impact[] = [
                    'line' => $idx + 1,
                    'kind' => 'primary_stock_reversal',
                    'warehouse_id' => (int) $dp->warehouse_id,
                    'warehouse_name' => $dp->warehouse?->name,
                    'reversed_operation' => $dp->warehouse_operation,
                    'stockable_type' => $dp->stockable_type,
                    'stockable_id' => (int) $dp->stockable_id,
                    'weight_delta_kg' => $dp->warehouse_operation === 'stock_out' ? $weight : -$weight,
                    'package_count_delta' => $dp->warehouse_operation === 'stock_out' ? $nbrBox : -$nbrBox,
                ];
            }
        }

        foreach (array_values($packageModels) as $pIdx => $pkg) {
            $impact[] = [
                'line' => $pIdx + 1,
                'kind' => 'manual_packaging_reversal',
                'warehouse_id' => $pkg->warehouse_id !== null ? (int) $pkg->warehouse_id : null,
                'warehouse_name' => $pkg->warehouse?->name,
                'package_type_id' => (int) $pkg->package_type_id,
                'consumed_quantity_restored' => round((float) ($pkg->consumed_quantity ?? $pkg->nbr_box ?? 0), 2),
            ];
        }

        return $impact;
    }

    /**
     * @param \Illuminate\Support\Collection<int, DetailProduction> $activeDetails
     * @return array<string, mixed>
     */
    private function computeEquilibriumFromModel(Production $production, $activeDetails): array
    {
        $production->loadMissing(['charge.detailCharges.stockable']);

        $freshWeight = 0.0;
        if ($production->charge && $production->charge->detailCharges) {
            foreach ($production->charge->detailCharges as $dc) {
                if ($dc->deleted_at !== null) {
                    continue;
                }
                if (str_contains((string) $dc->stockable_type, 'FishType') && $dc->stockable && $dc->stockable->type === 'fresh') {
                    $freshWeight += (float) $dc->weight;
                }
            }
        }

        $frozenWeight = 0.0;
        $guanoWeight = 0.0;
        foreach ($activeDetails as $dp) {
            $st = (string) ($dp->stockable_type ?? '');
            if (str_contains($st, 'FishType') && $dp->stockable && $dp->stockable->type === 'frozen') {
                $frozenWeight += (float) $dp->weight;
            } elseif (str_contains($st, 'GuanoType')) {
                $guanoWeight += (float) $dp->weight;
            }
        }

        $freshWeight = round($freshWeight, 2);
        $frozenWeight = round($frozenWeight, 2);
        $guanoWeight = round($guanoWeight, 2);
        $equilibrium = round(($frozenWeight + $guanoWeight) - $freshWeight, 2);
        $status = $equilibrium > 0 ? 'surplus' : ($equilibrium < 0 ? 'shortage' : 'balanced');

        return [
            'fresh_reception_weight' => $freshWeight,
            'frozen_production_weight' => $frozenWeight,
            'guano_production_weight' => $guanoWeight,
            'equilibrium' => $equilibrium,
            'equilibrium_status' => $status,
        ];
    }

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private function buildNormalizedProductionPayload(array $normalized): array
    {
        $header = $normalized['header'];

        $payload = [
            'currency' => 'MAD',
            'date' => $header['date'],
            'production_category_id' => $header['production_category_id'],
            'reception_tracking_number' => $header['reception_tracking_number'],
            'tracking_onp_numbers' => $header['tracking_onp_numbers'],
            'production_tracking_number' => $header['production_tracking_number'],
            'production_type' => $header['production_type'],
            'fishery_id' => $header['fishery_id'],
            'ship_id' => $header['ship_id'],
            'origin_id' => $header['origin_id'],
            'charge_id' => $header['charge_id'],
            'supplier_id' => $header['supplier_id'],
            'client_id' => $header['client_id'],
            'details' => $normalized['details'],
        ];

        if (!empty($normalized['package_details'])) {
            $payload['package_details'] = $normalized['package_details'];
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $details
     * @return array<int, array<string, mixed>>
     */
    private function buildProductionLinesPreview(array $details, ?int $batchIndex = null): array
    {
        $lines = [];
        foreach ($details as $lineIdx => $d) {
            $line = [
                'line' => $lineIdx + 1,
                'detail_production_category_id' => $d['detail_production_category_id'],
                'stockable_type' => $d['stockable_type'],
                'stockable_id' => $d['stockable_id'],
                'article_description' => $d['article_description'],
                'weight' => $d['weight'],
                'unit_price' => $d['unit_price'],
                'total_price' => $d['total_price'],
                'secondary_packaging_cost' => $d['secondary_packaging_cost'],
                'nbr_box' => $d['nbr_box'],
                'package_type_id' => $d['package_type_id'],
                'warehouse_id' => $d['warehouse_id'],
                'warehouse_operation' => $d['warehouse_operation'],
                'truck_id' => $d['truck_id'],
            ];
            if ($batchIndex !== null) {
                $line['batch_index'] = $batchIndex;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param array<int, DetailProduction> $models
     * @return array<int, array<string, mixed>>
     */
    private function buildProductionLinesFromModels(array $models): array
    {
        $lines = [];
        foreach (array_values($models) as $lineIdx => $dp) {
            $lines[] = [
                'line' => $lineIdx + 1,
                'id' => (int) $dp->id,
                'detail_production_category_id' => (int) $dp->detail_production_category_id,
                'stockable_type' => $dp->stockable_type,
                'stockable_id' => $dp->stockable_id !== null ? (int) $dp->stockable_id : null,
                'article_description' => $dp->article_description,
                'weight' => round((float) ($dp->weight ?? 0), 2),
                'unit_price' => round((float) ($dp->unit_price ?? 0), 2),
                'total_price' => round((float) ($dp->total_price ?? 0), 2),
                'secondary_packaging_cost' => round((float) ($dp->secondary_packaging_cost ?? 0), 2),
                'nbr_box' => round((float) ($dp->nbr_box ?? 0), 2),
                'package_type_id' => $dp->package_type_id !== null ? (int) $dp->package_type_id : null,
                'warehouse_id' => $dp->warehouse_id !== null ? (int) $dp->warehouse_id : null,
                'warehouse_operation' => $dp->warehouse_operation,
                'truck_id' => $dp->truck_id !== null ? (int) $dp->truck_id : null,
            ];
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @param array<string, mixed>|null $supplierPlafond
     * @param array<string, mixed>|null $clientPlafond
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function buildProductionSummary(
        array $header,
        array $totals,
        bool $clientTotalsOverridden,
        bool $allowInvoice,
        ?float $yieldPct,
        ?array $supplierPlafond,
        ?array $clientPlafond,
        array $extra = []
    ): array {
        return array_merge($extra, [
            'currency' => 'MAD',
            'date' => $header['date'],
            'production_category_id' => $header['production_category_id'],
            'production_type' => $header['production_type'] ?? null,
            'charge_id' => $header['charge_id'] ?? null,
            'supplier_id' => $header['supplier_id'] ?? null,
            'client_id' => $header['client_id'] ?? null,
            'total_weight_kg' => $totals['total_weight'],
            'total_price_mad' => $totals['total_price'],
            'total_secondary_packaging_cost_mad' => $totals['total_secondary_packaging_cost'],
            'fresh_reception_weight_kg' => $totals['fresh_reception_weight'],
            'frozen_production_weight_kg' => $totals['frozen_production_weight'],
            'guano_production_weight_kg' => $totals['guano_production_weight'],
            'equilibrium_kg' => $totals['equilibrium'],
            'equilibrium_status' => $totals['equilibrium_status'],
            'yield_percent' => $yieldPct,
            'client_totals_overridden' => $clientTotalsOverridden,
            'allow_invoice' => $allowInvoice,
            'supplier_plafond' => $supplierPlafond,
            'client_plafond' => $clientPlafond,
        ]);
    }

    /**
     * @param array<string, mixed> $totals
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function buildAggregates(int $itemsCount, int $lineItemsCount, array $totals, array $extra = []): array
    {
        return array_merge([
            'items_count' => $itemsCount,
            'line_items_count' => $lineItemsCount,
            'total_weight_kg' => $totals['total_weight'],
            'total_price_mad' => $totals['total_price'],
            'total_value_mad' => $totals['total_price'],
            'total_secondary_packaging_cost_mad' => $totals['total_secondary_packaging_cost'],
            'fresh_reception_weight_kg' => $totals['fresh_reception_weight'],
            'frozen_production_weight_kg' => $totals['frozen_production_weight'],
            'guano_production_weight_kg' => $totals['guano_production_weight'],
            'equilibrium_kg' => $totals['equilibrium'],
            'equilibrium_status' => $totals['equilibrium_status'],
            'currency' => 'MAD',
        ], $extra);
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @return array<int, array<string, mixed>>
     */
    private function buildCreateDiffs(array $header, array $totals, int $lineCount): array
    {
        $diffs = [
            ['field' => 'date', 'before' => null, 'after' => $header['date']],
            ['field' => 'production_category_id', 'before' => null, 'after' => $header['production_category_id']],
            ['field' => 'charge_id', 'before' => null, 'after' => $header['charge_id']],
            ['field' => 'supplier_id', 'before' => null, 'after' => $header['supplier_id']],
            ['field' => 'client_id', 'before' => null, 'after' => $header['client_id']],
            ['field' => 'detail_count', 'before' => 0, 'after' => $lineCount],
            ['field' => 'total_weight', 'before' => 0.0, 'after' => $totals['total_weight']],
            ['field' => 'total_price', 'before' => 0.0, 'after' => $totals['total_price']],
            ['field' => 'total_secondary_packaging_cost', 'before' => 0.0, 'after' => $totals['total_secondary_packaging_cost']],
            ['field' => 'equilibrium', 'before' => 0.0, 'after' => $totals['equilibrium']],
            ['field' => 'equilibrium_status', 'before' => null, 'after' => $totals['equilibrium_status']],
            ['field' => 'allow_invoice', 'before' => null, 'after' => false],
        ];

        if (!empty($header['production_tracking_number'])) {
            $diffs[] = [
                'field' => 'production_tracking_number',
                'before' => null,
                'after' => $header['production_tracking_number'],
            ];
        }

        return $diffs;
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @return array<int, array<string, mixed>>
     */
    private function buildUpdateDiffs(Production $production, array $header, array $totals, int $newDetailCount): array
    {
        $diffs = [];

        $compareHeader = [
            'date' => $production->date ? $production->date->toDateString() : null,
            'production_category_id' => (int) $production->production_category_id,
            'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
            'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
            'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
            'production_type' => $production->production_type,
            'fishery_id' => $production->fishery_id !== null ? (int) $production->fishery_id : null,
            'ship_id' => $production->ship_id !== null ? (int) $production->ship_id : null,
            'origin_id' => $production->origin_id !== null ? (int) $production->origin_id : null,
            'reception_tracking_number' => $production->reception_tracking_number,
            'tracking_onp_numbers' => $production->tracking_onp_numbers,
            'production_tracking_number' => $production->production_tracking_number,
        ];

        foreach ($compareHeader as $field => $oldVal) {
            $newVal = $header[$field] ?? null;
            if ($oldVal != $newVal) {
                $diffs[] = ['field' => $field, 'before' => $oldVal, 'after' => $newVal];
            }
        }

        $oldCount = $production->detailProductions()->whereNull('deleted_at')->count();
        if ($oldCount !== $newDetailCount) {
            $diffs[] = ['field' => 'detail_count', 'before' => $oldCount, 'after' => $newDetailCount];
        }

        $numericCompare = [
            'total_weight' => round((float) ($production->total_weight ?? 0), 2),
            'total_price' => round((float) ($production->total_price ?? 0), 2),
            'total_secondary_packaging_cost' => round((float) ($production->total_secondary_packaging_cost ?? 0), 2),
            'fresh_reception_weight' => round((float) ($production->fresh_reception_weight ?? 0), 2),
            'frozen_production_weight' => round((float) ($production->frozen_production_weight ?? 0), 2),
            'guano_production_weight' => round((float) ($production->guano_production_weight ?? 0), 2),
            'equilibrium' => round((float) ($production->equilibrium ?? 0), 2),
        ];

        foreach ($numericCompare as $field => $oldVal) {
            $newVal = round((float) ($totals[$field] ?? 0), 2);
            if (abs($oldVal - $newVal) > 0.009) {
                $diffs[] = ['field' => $field, 'before' => $oldVal, 'after' => $newVal];
            }
        }

        if ((string) ($production->equilibrium_status ?? '') !== (string) ($totals['equilibrium_status'] ?? '')) {
            $diffs[] = [
                'field' => 'equilibrium_status',
                'before' => $production->equilibrium_status,
                'after' => $totals['equilibrium_status'],
            ];
        }

        return $diffs;
    }

    private function prefixValidationException(ValidationException $e, string $prefix): ValidationException
    {
        $prefixed = [];
        foreach ($e->errors() as $field => $messages) {
            $prefixed["{$prefix}.{$field}"] = $messages;
        }

        return ValidationException::withMessages($prefixed);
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
                'domain_service' => ProductionMutationCatalog::DOMAIN_SERVICE,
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
