<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\Client;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\Shipping;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalanceOperation;
use App\Services\MoroccanTaxService;
use App\Services\PlafondService;
use App\Services\Shippings\ShippingsDomainService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Server-side validated proposal builder for the Stage 4F Shippings Controlled Mutation Pilot.
 *
 * Strictly enforces:
 * - Allowlisted Shippings draft/submit/cancel/bulk actions only (never ClientInvoices/Payments/Ledger).
 * - Strict field allowlists and prohibited key guards (no invoice/payment/ledger/hard-delete/raw-SQL keys).
 * - MAD-only currency, server-side MoroccanTaxService (HT/TVA/TTC) recomputation, and financial guardrails.
 * - Client fiscal year open check, duplicate tracking detection, merchandise warehouse scope,
 *   selected_balance_id lot traceability & open stock_out checks, carrier & client plafond checks.
 * - Optimistic concurrency `target_versions` (`shipping:{id}`), dynamic high-risk elevation,
 *   stock_impact projections, and rich operational/financial previews.
 */
class ShippingsProposalBuilder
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
        'invoice_id',
        'client_invoice_id',
        'supplier_invoice_id',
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
        'shipping_id',
        'id',
        'notes',
        'reason',
    ];

    private const CANCEL_ALLOWLIST = [
        'shipping_id',
        'id',
        'reason',
        'notes',
    ];

    private MoroccanTaxService $taxService;
    private PlafondService $plafondService;

    public function __construct(
        private ShippingsDomainService $domainService,
        private AiMutationProposalService $proposalService,
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService,
        ?MoroccanTaxService $taxService = null,
        ?PlafondService $plafondService = null
    ) {
        $this->taxService = $taxService ?? app(MoroccanTaxService::class);
        $this->plafondService = $plafondService ?? app(PlafondService::class);
    }

    /**
     * Validate input, compute shipping/financial/stock impact preview + version snapshots,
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
        $moduleKey = trim((string) ($input['module_key'] ?? ShippingsMutationCatalog::MODULE_KEY));
        $actionName = trim((string) ($input['action_name'] ?? $input['action'] ?? ''));

        if (isset($input['operation_type'])) {
            $rawOp = strtolower(trim((string) $input['operation_type']));
            if ($this->guard->isProhibitedOperation($rawOp) || in_array($rawOp, ['delete', 'force_delete'], true)) {
                $this->auditService->record('prohibited_operation_blocked', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
                    'permission_granted' => false,
                    'result_status' => 'blocked',
                    'error_message' => "Operation type '{$rawOp}' is strictly prohibited in Stage 4F Shippings pilot.",
                    'request' => $request,
                ]);
                throw new InvalidArgumentException("Operation type '{$rawOp}' is strictly prohibited.");
            }
        }

        if (isset($input['table'])) {
            $rawTable = strtolower(trim((string) $input['table']));
            if ($rawTable !== '' && !in_array($rawTable, ['shippings', 'detail_shippings'], true)) {
                $this->recordScopeViolation($user, $moduleKey, $actionName, "Table '{$rawTable}' is outside the Stage 4F Shippings allowlist.", $request);
                throw new InvalidArgumentException("Table '{$rawTable}' is outside the Stage 4F Shippings allowlist.");
            }
        }

        if (isset($input['domain_service']) && trim((string) $input['domain_service']) !== ShippingsMutationCatalog::DOMAIN_SERVICE) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, 'Non-allowlisted domain_service rejected.', $request);
            throw new InvalidArgumentException('Only ShippingsDomainService is allowed in Stage 4F Shippings pilot.');
        }

        if ($moduleKey !== ShippingsMutationCatalog::MODULE_KEY) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Module '{$moduleKey}' is outside the Stage 4F Shippings allowlist.", $request);
            throw new InvalidArgumentException("Module '{$moduleKey}' is not allowlisted for Shippings proposals.");
        }

        $actionMeta = ShippingsMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Action '{$actionName}' is not in the Stage 4F Shippings allowlist.", $request);
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted in Stage 4F Shippings pilot.");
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
                'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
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
                'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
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
                    'atomicity_mode' => ["Only 'all_or_nothing' atomicity is supported in Stage 4F Shippings pilot."],
                ]);
            }

            $rawPayload = $this->extractPayload($input);
            $this->assertNoProhibitedPayloadContent($rawPayload);

            $built = match ($actionName) {
                'create_draft_shipping' => $this->buildCreateDraftShipping($rawPayload),
                'update_draft_shipping' => $this->buildUpdateDraftShipping($rawPayload),
                'submit_draft_shipping' => $this->buildSubmitDraftShipping($rawPayload),
                'cancel_draft_shipping' => $this->buildCancelDraftShipping($rawPayload),
                'bulk_create_draft_shippings' => $this->buildBulkCreateDraftShippings($rawPayload, $duplicatePolicy),
            };

            $requiredPermissions = ShippingsMutationCatalog::resolveRequiredPermissions(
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
                        'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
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
            $previewSummary['stage'] = (string) config('ai_mutations.stage', '4f_shipping_pilot');
            $previewSummary['executable'] = true;
            $previewSummary['module_key'] = ShippingsMutationCatalog::MODULE_KEY;
            $previewSummary['action_name'] = $actionName;
            $previewSummary['domain_service'] = ShippingsMutationCatalog::DOMAIN_SERVICE;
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
                'module_key' => ShippingsMutationCatalog::MODULE_KEY,
                'action_name' => $actionName,
                'operation_type' => $actionMeta['operation_type'],
                'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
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
                    'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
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
    private function buildCreateDraftShipping(array $rawPayload): array
    {
        $this->assertShippingInputAllowlist($rawPayload);

        $normalized = $this->domainService->normalizeAndComputeShipping($rawPayload);
        $header = $normalized['header'];
        $totals = $normalized['totals'];
        $warnings = $normalized['warnings'];

        $this->domainService->assertFiscalYearOpen($header['date']);

        $conflicts = $this->domainService->findDuplicateTrackingConflicts($header);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            throw ValidationException::withMessages([
                $first['field'] => [
                    "Duplicate tracking number '{$first['tracking_number']}' detected in existing shipping #{$first['shipping_id']}.",
                ],
            ]);
        }

        $clientPlafond = $this->evaluateClientPlafond(
            $header['client_id'] ?? null,
            $header['date'],
            (float) $totals['total_price'],
            'client_id',
            $warnings
        );

        $stockImpact = $this->buildStockImpactFromDetails(
            $normalized['details'],
            $normalized['stock_out_requests']
        );
        $hasStockOut = $this->hasStockOutOperation($normalized['details']);

        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);
        $isHighRisk = (float) $totals['total_ttc'] >= $highValueThreshold
            || $hasStockOut
            || !empty($clientPlafond['is_reached']);

        $risk = $isHighRisk ? AiMutationProposal::RISK_HIGH : AiMutationProposal::RISK_MEDIUM;

        $normalizedShippingPayload = $this->buildNormalizedShippingPayload($normalized);
        $shippingLines = $this->buildShippingLinesPreview($normalized['details']);
        $diffs = $this->buildCreateDiffs($header, $totals, $normalized['truck_ids'], count($normalized['details']));
        $shippingSummary = $this->buildShippingSummary(
            $header,
            $totals,
            $normalized['truck_ids'],
            $normalized['client_totals_overridden'],
            false,
            $normalized['tax']['fiscal_context'] ?? null,
            $clientPlafond
        );
        $financialSummary = $this->buildFinancialSummary($totals, $normalized['client_totals_overridden'], false, $normalized['tax']['fiscal_context'] ?? null, $clientPlafond);
        $aggregates = $this->buildAggregates(1, count($normalized['details']), $totals);

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'shippings',
                'action' => 'create',
                'date' => $header['date'],
                'shipping_category_id' => $header['shipping_category_id'],
                'client_id' => $header['client_id'],
                'direction' => $header['direction'],
                'shipping_tracking_number' => $header['shipping_tracking_number'],
            ]],
            'target_versions' => null,
            'normalized_payload' => [
                'shipping' => $normalizedShippingPayload,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Create draft shipping on %s (%d line(s), %.2f kg, %.2f MAD TTC [%s])',
                    $header['date'],
                    count($normalized['details']),
                    $totals['total_weight'],
                    $totals['total_ttc'],
                    $header['direction']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'shipping_summary' => $shippingSummary,
                'shipping_lines' => $shippingLines,
                'financial_summary' => $financialSummary,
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
    private function buildUpdateDraftShipping(array $rawPayload): array
    {
        $changesInput = $rawPayload['changes'] ?? null;
        if ($changesInput !== null && !is_array($changesInput)) {
            throw ValidationException::withMessages(['changes' => ['Changes must be an object.']]);
        }

        if (is_array($changesInput)) {
            $this->assertAllowlistedFields($rawPayload, ['shipping_id', 'id', 'changes']);
            $shipping = $this->resolveShipping($rawPayload);
            $rawChanges = $changesInput;
        } else {
            $shipping = $this->resolveShipping($rawPayload);
            $rawChanges = $rawPayload;
            unset($rawChanges['shipping_id'], $rawChanges['id']);
        }

        if (empty($rawChanges)) {
            throw ValidationException::withMessages([
                'changes' => ['At least one allowlisted field must be provided to update the draft shipping.'],
            ]);
        }

        $this->assertShippingInputAllowlist($rawChanges);
        $this->domainService->assertShippingMutable($shipping);

        if ($shipping->date) {
            $this->domainService->assertFiscalYearOpen($shipping->date->toDateString());
        }

        $hydratedInput = $this->hydrateShippingUpdateInput($shipping, $rawChanges);
        $normalized = $this->domainService->normalizeAndComputeShipping($hydratedInput, (int) $shipping->id);
        $header = $normalized['header'];
        $totals = $normalized['totals'];
        $warnings = $normalized['warnings'];

        $this->domainService->assertFiscalYearOpen($header['date']);

        $conflicts = $this->domainService->findDuplicateTrackingConflicts($header, (int) $shipping->id);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            throw ValidationException::withMessages([
                $first['field'] => [
                    "Duplicate tracking number '{$first['tracking_number']}' conflicts with shipping #{$first['shipping_id']}.",
                ],
            ]);
        }

        $clientDelta = $this->computeClientPlafondDeltaForPreview(
            $shipping,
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

        $stockImpact = $this->buildStockImpactFromDetails(
            $normalized['details'],
            $normalized['stock_out_requests']
        );
        $hasStockOut = $this->hasStockOutOperation($normalized['details']);

        $version = $this->domainService->computeShippingVersion($shipping);
        $oldTotalTtc = round((float) ($shipping->total_ttc ?? 0), 2);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);

        $isHighRisk = (float) $totals['total_ttc'] >= $highValueThreshold
            || abs((float) $totals['total_ttc'] - $oldTotalTtc) >= $highValueThreshold
            || $hasStockOut
            || !empty($clientPlafond['is_reached']);

        $risk = $isHighRisk ? AiMutationProposal::RISK_HIGH : AiMutationProposal::RISK_MEDIUM;

        $diffs = $this->buildUpdateDiffs($shipping, $header, $totals, $normalized['truck_ids'], count($normalized['details']));
        $normalizedShippingPayload = $this->buildNormalizedShippingPayload($normalized);
        $shippingLines = $this->buildShippingLinesPreview($normalized['details']);

        $shippingSummary = $this->buildShippingSummary(
            $header,
            $totals,
            $normalized['truck_ids'],
            $normalized['client_totals_overridden'],
            false,
            $normalized['tax']['fiscal_context'] ?? null,
            $clientPlafond,
            [
                'previous_subtotal_ht' => round((float) ($shipping->total_price ?? 0), 2),
                'previous_total_ttc' => $oldTotalTtc,
                'previous_total_weight_kg' => round((float) ($shipping->total_weight ?? 0), 2),
            ]
        );
        $financialSummary = $this->buildFinancialSummary(
            $totals,
            $normalized['client_totals_overridden'],
            false,
            $normalized['tax']['fiscal_context'] ?? null,
            $clientPlafond,
            [
                'previous_subtotal_ht' => round((float) ($shipping->total_price ?? 0), 2),
                'previous_total_ttc' => $oldTotalTtc,
            ]
        );
        $aggregates = $this->buildAggregates(1, count($normalized['details']), $totals);

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'shippings',
                'id' => (int) $shipping->id,
                'date' => $header['date'],
                'shipping_category_id' => $header['shipping_category_id'],
                'client_id' => $header['client_id'],
                'direction' => $header['direction'],
            ]],
            'target_versions' => [
                "shipping:{$shipping->id}" => $version,
            ],
            'normalized_payload' => [
                'shipping_id' => (int) $shipping->id,
                'shipping' => $normalizedShippingPayload,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Update draft shipping #%d (%d line(s), %.2f kg, %.2f MAD TTC)',
                    $shipping->id,
                    count($normalized['details']),
                    $totals['total_weight'],
                    $totals['total_ttc']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'shipping_summary' => $shippingSummary,
                'shipping_lines' => $shippingLines,
                'financial_summary' => $financialSummary,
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
    private function buildSubmitDraftShipping(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::SUBMIT_ALLOWLIST);
        $shipping = $this->resolveShipping($rawPayload);

        $validated = Validator::make($rawPayload, [
            'notes' => 'nullable|string|max:1000',
            'reason' => 'nullable|string|max:255',
        ])->validate();

        $this->domainService->assertShippingMutable($shipping);

        if ((bool) $shipping->allow_invoice) {
            throw ValidationException::withMessages([
                'shipping_id' => ["Shipping #{$shipping->id} has already been submitted for invoicing."],
            ]);
        }

        $activeDetails = $shipping->detailShippings()
            ->whereNull('deleted_at')
            ->with(['detailShippingCategory', 'warehouse'])
            ->orderBy('id')
            ->get();

        if ($activeDetails->isEmpty()) {
            throw ValidationException::withMessages([
                'shipping_id' => ["Shipping #{$shipping->id} has no active detail lines and cannot be submitted."],
            ]);
        }

        $dateStr = $shipping->date ? $shipping->date->toDateString() : now()->toDateString();
        $this->domainService->assertFiscalYearOpen($dateStr);

        $sumWeight = round((float) $activeDetails->sum('weight'), 2);
        $sumPrice = round((float) $activeDetails->sum(function (DetailShipping $ds): float {
            $w = (float) ($ds->weight ?? 0);
            $up = (float) ($ds->unit_price ?? 0);
            $nbr = (float) ($ds->nbr_box ?? 0);
            if ($w > 0 && $up > 0) {
                return round($w * $up, 2);
            }
            if ($nbr > 0 && $up > 0 && $w <= 0) {
                return round($nbr * $up, 2);
            }
            return 0.0;
        }), 2);

        $direction = $shipping->direction ?: 'local';
        $tax = $this->taxService->calculateTaxForAmount(
            $sumPrice,
            'shipping',
            $direction,
            $shipping->tva_rate !== null ? (float) $shipping->tva_rate : null
        );

        $totals = [
            'total_weight' => $sumWeight,
            'total_price' => $sumPrice,
            'tva_rate' => round((float) $tax['tva_rate'], 2),
            'tva_amount' => round((float) $tax['tva_amount'], 2),
            'total_ttc' => round((float) $tax['total_ttc'], 2),
        ];

        $warnings = [
            "Submitting readies shipping #{$shipping->id} for future manual client invoicing (allow_invoice=true). No ClientInvoice or payment will be created.",
        ];

        $delta = max(0.0, round($sumPrice - (float) ($shipping->total_price ?? 0), 2));
        $clientPlafond = $this->evaluateClientPlafond(
            $shipping->client_id !== null ? (int) $shipping->client_id : null,
            $dateStr,
            $delta,
            'shipping_id',
            $warnings
        );

        $version = $this->domainService->computeShippingVersion($shipping);
        $diffs = [
            ['field' => 'allow_invoice', 'before' => false, 'after' => true],
        ];
        if (abs((float) ($shipping->total_price ?? 0) - $sumPrice) > 0.01) {
            $diffs[] = ['field' => 'total_price', 'before' => (float) $shipping->total_price, 'after' => $sumPrice];
        }
        if (abs((float) ($shipping->total_ttc ?? 0) - $totals['total_ttc']) > 0.01) {
            $diffs[] = ['field' => 'total_ttc', 'before' => (float) $shipping->total_ttc, 'after' => $totals['total_ttc']];
        }

        $truckIds = $shipping->trucks()->pluck('trucks.id')->map(static fn ($id): int => (int) $id)->all();
        sort($truckIds, SORT_NUMERIC);

        $headerForSummary = [
            'date' => $dateStr,
            'shipping_category_id' => (int) $shipping->shipping_category_id,
            'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
            'direction' => $direction,
            'fishery_id' => $shipping->fishery_id !== null ? (int) $shipping->fishery_id : null,
            'ship_id' => $shipping->ship_id !== null ? (int) $shipping->ship_id : null,
            'origin_id' => $shipping->origin_id !== null ? (int) $shipping->origin_id : null,
        ];

        $shippingSummary = $this->buildShippingSummary(
            $headerForSummary,
            $totals,
            $truckIds,
            false,
            true,
            $tax['fiscal_context'] ?? null,
            $clientPlafond
        );
        $financialSummary = $this->buildFinancialSummary($totals, false, true, $tax['fiscal_context'] ?? null, $clientPlafond);
        $aggregates = $this->buildAggregates(1, $activeDetails->count(), $totals);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'shippings',
                'id' => (int) $shipping->id,
                'date' => $dateStr,
                'shipping_category_id' => (int) $shipping->shipping_category_id,
                'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
                'direction' => $direction,
            ]],
            'target_versions' => [
                "shipping:{$shipping->id}" => $version,
            ],
            'normalized_payload' => array_filter([
                'shipping_id' => (int) $shipping->id,
                'notes' => $validated['notes'] ?? null,
                'reason' => $validated['reason'] ?? null,
            ], static fn ($v) => $v !== null),
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Submit draft shipping #%d for manual invoicing (%.2f kg, %.2f MAD TTC)',
                    $shipping->id,
                    $sumWeight,
                    $totals['total_ttc']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'shipping_summary' => $shippingSummary,
                'shipping_lines' => $this->buildShippingLinesFromModels($activeDetails->all()),
                'financial_summary' => $financialSummary,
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
    private function buildCancelDraftShipping(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::CANCEL_ALLOWLIST);
        $shipping = $this->resolveShipping($rawPayload);

        $validated = Validator::make($rawPayload, [
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ])->validate();

        $this->domainService->assertShippingMutable($shipping);

        $dateStr = $shipping->date ? $shipping->date->toDateString() : now()->toDateString();
        $this->domainService->assertFiscalYearOpen($dateStr);

        $activeDetails = $shipping->detailShippings()
            ->whereNull('deleted_at')
            ->with(['detailShippingCategory', 'warehouse'])
            ->orderBy('id')
            ->get();

        $warehouseOpsCount = $activeDetails->filter(static function (DetailShipping $ds): bool {
            return (!empty($ds->warehouse_id) && !empty($ds->warehouse_operation))
                || (!empty($ds->package_type_id) && (float) ($ds->nbr_box ?? 0) > 0);
        })->count();

        $reason = $validated['reason'] ?? $validated['notes'] ?? null;
        $version = $this->domainService->computeShippingVersion($shipping);

        $warnings = [
            "Shipping #{$shipping->id} will be soft-deleted (never hard-deleted) and its primary + secondary packaging warehouse operation(s) across {$warehouseOpsCount} line(s) will be reversed.",
        ];

        $diffs = [
            ['field' => 'deleted_at', 'before' => null, 'after' => '(soft-deleted)'],
            ['field' => 'warehouse_operations_reversed', 'before' => $warehouseOpsCount, 'after' => 0],
        ];
        if ($reason !== null && trim((string) $reason) !== '') {
            $diffs[] = ['field' => 'cancellation_reason', 'before' => null, 'after' => trim((string) $reason)];
        }

        $totals = [
            'total_weight' => round((float) ($shipping->total_weight ?? 0), 2),
            'total_price' => round((float) ($shipping->total_price ?? 0), 2),
            'tva_rate' => round((float) ($shipping->tva_rate ?? 0), 2),
            'tva_amount' => round((float) ($shipping->tva_amount ?? 0), 2),
            'total_ttc' => round((float) ($shipping->total_ttc ?? 0), 2),
        ];

        $truckIds = $shipping->trucks()->pluck('trucks.id')->map(static fn ($id): int => (int) $id)->all();
        sort($truckIds, SORT_NUMERIC);

        $headerForSummary = [
            'date' => $dateStr,
            'shipping_category_id' => (int) $shipping->shipping_category_id,
            'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
            'direction' => $shipping->direction ?: 'local',
            'fishery_id' => $shipping->fishery_id !== null ? (int) $shipping->fishery_id : null,
            'ship_id' => $shipping->ship_id !== null ? (int) $shipping->ship_id : null,
            'origin_id' => $shipping->origin_id !== null ? (int) $shipping->origin_id : null,
        ];

        $shippingSummary = $this->buildShippingSummary(
            $headerForSummary,
            $totals,
            $truckIds,
            false,
            (bool) $shipping->allow_invoice,
            null,
            null
        );
        $financialSummary = $this->buildFinancialSummary($totals, false, (bool) $shipping->allow_invoice);
        $stockImpact = $this->buildReversalStockImpact($activeDetails->all());
        $aggregates = $this->buildAggregates(1, $activeDetails->count(), $totals, [
            'warehouse_operations_to_reverse' => $warehouseOpsCount,
        ]);

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'shippings',
                'id' => (int) $shipping->id,
                'date' => $dateStr,
                'shipping_category_id' => (int) $shipping->shipping_category_id,
                'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
                'direction' => $shipping->direction ?: 'local',
            ]],
            'target_versions' => [
                "shipping:{$shipping->id}" => $version,
            ],
            'normalized_payload' => array_filter([
                'shipping_id' => (int) $shipping->id,
                'reason' => $reason !== null && trim((string) $reason) !== '' ? trim((string) $reason) : null,
            ], static fn ($v) => $v !== null),
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Cancel (soft-delete) draft shipping #%d (%.2f kg, %.2f MAD TTC)',
                    $shipping->id,
                    $totals['total_weight'],
                    $totals['total_ttc']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'shipping_summary' => $shippingSummary,
                'shipping_lines' => $this->buildShippingLinesFromModels($activeDetails->all()),
                'financial_summary' => $financialSummary,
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
    private function buildBulkCreateDraftShippings(array $rawPayload, string $duplicatePolicy): array
    {
        $this->assertAllowlistedFields($rawPayload, ['items', 'records', 'defaults']);
        $items = $rawPayload['items'] ?? $rawPayload['records'] ?? null;

        $maxBulkItems = max(0, (int) config('ai_mutations.shippings.max_bulk_items', 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) config('ai_mutations.shippings.max_bulk_total_mad', 25000000);

        if (!is_array($items) || empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft shipping creation requires a non-empty items array.'],
            ]);
        }

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk proposal cannot exceed {$maxBulkItems} shipping items per request."],
            ]);
        }

        $defaults = is_array($rawPayload['defaults'] ?? null) ? $rawPayload['defaults'] : [];
        if (!empty($defaults)) {
            $this->assertShippingInputAllowlist($defaults, 'defaults');
        }

        $normalizedItems = [];
        $targetIdentifiers = [];
        $skippedItems = [];
        $seenBatchKeys = [];
        $clientAccumulated = [];
        $balanceStockOutAccumulated = [];
        $warehouseStockOutAccumulated = [];
        $warnings = [];
        $shippingLinesPreview = [];
        $stockImpactPreview = [];
        $diffs = [];

        $combinedWeight = 0.0;
        $combinedPrice = 0.0;
        $combinedTva = 0.0;
        $combinedTtc = 0.0;
        $combinedLineCount = 0;

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk shipping item must be an object.'],
                ]);
            }

            $merged = array_merge($defaults, $rawItem);
            $this->assertShippingInputAllowlist($merged, "items.{$idx}");

            try {
                $normalized = $this->domainService->normalizeAndComputeShipping($merged);
                $this->domainService->assertFiscalYearOpen($normalized['header']['date']);
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];
            $catId = (int) $header['shipping_category_id'];

            $shippingNums = is_array($header['shipping_tracking_number']) ? $header['shipping_tracking_number'] : [];
            $onpNums = is_array($header['tracking_onp_numbers']) ? $header['tracking_onp_numbers'] : [];

            $intraField = null;
            $intraTracking = null;
            foreach ($shippingNums as $num) {
                if (isset($seenBatchKeys["{$catId}:shipping:{$num}"])) {
                    $intraField = 'shipping_tracking_number';
                    $intraTracking = $num;
                    break;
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

            $dbConflicts = $this->domainService->findDuplicateTrackingConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = [
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'],
                        'reason' => 'database_duplicate',
                        'existing_shipping_id' => $first['shipping_id'],
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [
                        "Duplicate tracking number '{$first['tracking_number']}' conflicts with shipping #{$first['shipping_id']}.",
                    ],
                ]);
            }

            // Cumulative stock_out depletion across batch items
            foreach ($normalized['stock_out_requests'] as $req) {
                if (!empty($req['selected_balance_id'])) {
                    $balKey = (string) $req['selected_balance_id'];
                    $priorBalWeight = $balanceStockOutAccumulated[$balKey] ?? 0.0;
                    $projectedBalWeight = round($priorBalWeight + (float) $req['weight'], 2);

                    if ($projectedBalWeight > (float) $req['available_before'] + 0.009) {
                        $remaining = max(0.0, round((float) $req['available_before'] - $priorBalWeight, 2));
                        throw ValidationException::withMessages([
                            "items.{$idx}.details.{$req['line_index']}.weight" => [
                                sprintf(
                                    'Cumulative bulk stock_out exceeds available stock in balance #%d: requested %.2f kg, remaining %.2f kg.',
                                    $req['selected_balance_id'],
                                    $req['weight'],
                                    $remaining
                                ),
                            ],
                        ]);
                    }
                    $balanceStockOutAccumulated[$balKey] = $projectedBalWeight;
                }

                $whKey = "{$req['warehouse_id']}:{$req['stockable_type']}:{$req['stockable_id']}";
                $priorWhWeight = $warehouseStockOutAccumulated[$whKey] ?? 0.0;
                $projectedWhWeight = round($priorWhWeight + (float) $req['weight'], 2);

                if ($projectedWhWeight > (float) $req['warehouse_available_before'] + 0.009) {
                    $remaining = max(0.0, round((float) $req['warehouse_available_before'] - $priorWhWeight, 2));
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

                $warehouseStockOutAccumulated[$whKey] = $projectedWhWeight;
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

            foreach ($shippingNums as $num) {
                $seenBatchKeys["{$catId}:shipping:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            foreach ($normalized['warnings'] as $w) {
                $warnings[] = 'Item #' . ($idx + 1) . ': ' . $w;
            }

            $normalizedItems[] = $this->buildNormalizedShippingPayload($normalized);

            $targetIdentifiers[] = [
                'table' => 'shippings',
                'action' => 'create',
                'index' => $idx,
                'date' => $header['date'],
                'shipping_category_id' => $header['shipping_category_id'],
                'client_id' => $header['client_id'],
                'direction' => $header['direction'],
                'shipping_tracking_number' => $header['shipping_tracking_number'],
            ];

            $combinedWeight = round($combinedWeight + (float) $totals['total_weight'], 2);
            $combinedPrice = round($combinedPrice + (float) $totals['total_price'], 2);
            $combinedTva = round($combinedTva + (float) $totals['tva_amount'], 2);
            $combinedTtc = round($combinedTtc + (float) $totals['total_ttc'], 2);
            $combinedLineCount += count($normalized['details']);

            if (count($diffs) < 20) {
                $diffs[] = [
                    'field' => "shipping[{$idx}] ({$header['date']})",
                    'before' => null,
                    'after' => sprintf(
                        '%.2f kg, %.2f MAD TTC (%d line(s), %s)',
                        $totals['total_weight'],
                        $totals['total_ttc'],
                        count($normalized['details']),
                        $header['direction']
                    ),
                ];
            }

            if (count($shippingLinesPreview) < 50) {
                foreach ($this->buildShippingLinesPreview($normalized['details'], $idx) as $line) {
                    if (count($shippingLinesPreview) >= 50) {
                        break;
                    }
                    $shippingLinesPreview[] = $line;
                }
            }

            if (count($stockImpactPreview) < 50) {
                $itemStockImpact = $this->buildStockImpactFromDetails(
                    $normalized['details'],
                    $normalized['stock_out_requests'],
                    $idx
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
                'items' => ['All bulk shipping items match existing tracking numbers and would be skipped; nothing to create.'],
            ]);
        }

        if ($combinedTtc > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total TTC ({$combinedTtc} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $count = count($normalizedItems);
        $skipCount = count($skippedItems);
        if ($skipCount > 0) {
            $warnings[] = "{$skipCount} duplicate shipping(s) will be skipped under duplicate_policy=skip.";
        }

        $combinedTotals = [
            'total_weight' => $combinedWeight,
            'total_price' => $combinedPrice,
            'tva_rate' => $combinedPrice > 0 ? round(($combinedTva / $combinedPrice) * 100, 2) : 0.0,
            'tva_amount' => $combinedTva,
            'total_ttc' => $combinedTtc,
        ];

        $shippingSummary = [
            'currency' => 'MAD',
            'total_weight_kg' => $combinedWeight,
            'subtotal_ht' => $combinedPrice,
            'tva_amount' => $combinedTva,
            'total_ttc' => $combinedTtc,
            'allow_invoice' => false,
        ];

        $financialSummary = [
            'currency' => 'MAD',
            'subtotal_ht' => $combinedPrice,
            'tva_amount' => $combinedTva,
            'total_ttc' => $combinedTtc,
            'total_weight_kg' => $combinedWeight,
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
                    'Bulk create %d draft shipping(s)%s (%.2f kg, %.2f MAD TTC)',
                    $count,
                    $skipCount > 0 ? " ({$skipCount} duplicate(s) skipped)" : '',
                    $combinedWeight,
                    $combinedTtc
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'skipped_duplicates' => $skippedItems,
                'shipping_summary' => $shippingSummary,
                'shipping_lines' => $shippingLinesPreview,
                'financial_summary' => $financialSummary,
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
                    $k => ["Field '{$k}' is strictly prohibited in Stage 4F Shippings proposals."],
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
                        ? "Direct edits to 'allow_invoice' are prohibited; use submit_draft_shipping."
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
    private function assertShippingInputAllowlist(array $payload, string $prefix = ''): void
    {
        $this->assertAllowlistedFields($payload, ShippingsDomainService::HEADER_ALLOWLIST, $prefix);

        if (isset($payload['details']) && is_array($payload['details'])) {
            $detailPrefix = $prefix !== '' ? "{$prefix}.details" : 'details';
            foreach (array_values($payload['details']) as $idx => $detail) {
                if (!is_array($detail)) {
                    throw ValidationException::withMessages([
                        "{$detailPrefix}.{$idx}" => ['Each detail line must be an object.'],
                    ]);
                }
                $this->assertAllowlistedFields($detail, ShippingsDomainService::DETAIL_ALLOWLIST, "{$detailPrefix}.{$idx}");
            }
        }
    }

    /**
     * @param array<string, mixed> $rawPayload
     */
    private function resolveShipping(array $rawPayload): Shipping
    {
        $id = $rawPayload['shipping_id'] ?? $rawPayload['id'] ?? null;
        if ($id === null || $id === '' || !is_numeric($id) || (int) $id <= 0) {
            throw ValidationException::withMessages([
                'shipping_id' => ['Target shipping_id is required.'],
            ]);
        }

        $shipping = Shipping::withTrashed()->whereKey((int) $id)->first();
        if (!$shipping) {
            throw ValidationException::withMessages([
                'shipping_id' => ['Target shipping was not found.'],
            ]);
        }

        return $shipping;
    }

    /**
     * Hydrate omitted header/details on update_draft_shipping so both partial edits and full payloads work cleanly.
     *
     * @param array<string, mixed> $rawChanges
     * @return array<string, mixed>
     */
    private function hydrateShippingUpdateInput(Shipping $shipping, array $rawChanges): array
    {
        $base = [
            'date' => $shipping->date ? $shipping->date->toDateString() : now()->toDateString(),
            'shipping_category_id' => (int) $shipping->shipping_category_id,
            'shipping_tracking_number' => $shipping->shipping_tracking_number,
            'tracking_onp_numbers' => $shipping->tracking_onp_numbers,
            'description' => $shipping->description,
            'fishery_id' => $shipping->fishery_id !== null ? (int) $shipping->fishery_id : null,
            'ship_id' => $shipping->ship_id !== null ? (int) $shipping->ship_id : null,
            'origin_id' => $shipping->origin_id !== null ? (int) $shipping->origin_id : null,
            'direction' => $shipping->direction ?: 'local',
            'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
            'tva_rate' => $shipping->tva_rate !== null ? (float) $shipping->tva_rate : null,
            'truck_ids' => $shipping->trucks()->pluck('trucks.id')->map(static fn ($id): int => (int) $id)->all(),
        ];

        $merged = array_merge($base, $rawChanges);

        if (!array_key_exists('details', $merged)) {
            $merged['details'] = $shipping->detailShippings()
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get()
                ->map(static function (DetailShipping $ds): array {
                    $selectedBalId = null;
                    if ($ds->warehouse_operation === 'stock_out') {
                        $balOpIds = WarehouseBalanceOperation::query()
                            ->whereNull('deleted_at')
                            ->where('source_type', 'DetailShipping')
                            ->where('source_id', $ds->id)
                            ->where('weight', '>', 0)
                            ->pluck('warehouse_balance_id')
                            ->unique()
                            ->values();

                        if ($balOpIds->count() === 1) {
                            $selectedBalId = (int) $balOpIds->first();
                        }
                    }

                    return [
                        'detail_shipping_category_id' => (int) $ds->detail_shipping_category_id,
                        'article_description' => $ds->article_description,
                        'stockable_type' => $ds->stockable_type,
                        'stockable_id' => $ds->stockable_id !== null ? (int) $ds->stockable_id : null,
                        'weight' => $ds->weight !== null ? (float) $ds->weight : 0.0,
                        'unit_price' => $ds->unit_price !== null ? (float) $ds->unit_price : 0.0,
                        'package_type_id' => $ds->package_type_id !== null ? (int) $ds->package_type_id : null,
                        'nbr_box' => $ds->nbr_box !== null ? (float) $ds->nbr_box : 0.0,
                        'warehouse_id' => $ds->warehouse_id !== null ? (int) $ds->warehouse_id : null,
                        'warehouse_operation' => $ds->warehouse_operation,
                        'truck_id' => $ds->truck_id !== null ? (int) $ds->truck_id : null,
                        'selected_balance_id' => $selectedBalId,
                    ];
                })
                ->all();
        }

        return $merged;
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

    private function computeClientPlafondDeltaForPreview(Shipping $existing, ?int $newClientId, string $newDate, float $newTotalPrice): float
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
     * @return array<int, array<string, mixed>>
     */
    private function buildStockImpactFromDetails(
        array $details,
        array $stockOutRequests,
        ?int $batchIndex = null
    ): array {
        $stockOutByLine = [];
        foreach ($stockOutRequests as $req) {
            $stockOutByLine[(int) $req['line_index']] = $req;
        }

        $warehouseIds = array_values(array_unique(array_filter(array_map(
            static fn (array $d): ?int => isset($d['warehouse_id']) ? (int) $d['warehouse_id'] : null,
            $details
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
                    'selected_balance_id' => $d['selected_balance_id'] ?? null,
                    'lot_number' => $stockOutByLine[$idx]['lot_number'] ?? null,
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

            if (!empty($d['package_type_id']) && (float) ($d['nbr_box'] ?? 0) > 0) {
                $pkgEntry = [
                    'line' => $idx + 1,
                    'kind' => 'secondary_packaging_stock_out',
                    'warehouse_id' => $whId ? (int) $whId : null,
                    'warehouse_name' => $whId ? ($warehouses[(int) $whId] ?? null) : null,
                    'warehouse_operation' => 'stock_out',
                    'package_type_id' => (int) $d['package_type_id'],
                    'nbr_box' => (float) $d['nbr_box'],
                ];
                if ($batchIndex !== null) {
                    $pkgEntry['batch_index'] = $batchIndex;
                }
                $impact[] = $pkgEntry;
            }
        }

        return $impact;
    }

    /**
     * @param array<int, DetailShipping> $models
     * @return array<int, array<string, mixed>>
     */
    private function buildReversalStockImpact(array $models): array
    {
        $impact = [];
        foreach (array_values($models) as $idx => $ds) {
            if ($ds->warehouse_id && $ds->warehouse_operation && $ds->stockable_type && $ds->stockable_id) {
                $weight = round((float) ($ds->weight ?? 0), 2);
                $nbrBox = round((float) ($ds->nbr_box ?? 0), 2);
                $impact[] = [
                    'line' => $idx + 1,
                    'kind' => 'primary_stock_reversal',
                    'warehouse_id' => (int) $ds->warehouse_id,
                    'warehouse_name' => $ds->warehouse?->name,
                    'reversed_operation' => $ds->warehouse_operation,
                    'stockable_type' => $ds->stockable_type,
                    'stockable_id' => (int) $ds->stockable_id,
                    'weight_delta_kg' => $ds->warehouse_operation === 'stock_out' ? $weight : -$weight,
                    'package_count_delta' => $ds->warehouse_operation === 'stock_out' ? $nbrBox : -$nbrBox,
                ];
            }

            if ($ds->package_type_id && (float) ($ds->nbr_box ?? 0) > 0) {
                $impact[] = [
                    'line' => $idx + 1,
                    'kind' => 'secondary_packaging_reversal',
                    'warehouse_id' => $ds->warehouse_id !== null ? (int) $ds->warehouse_id : null,
                    'package_type_id' => (int) $ds->package_type_id,
                    'nbr_box_restored' => round((float) $ds->nbr_box, 2),
                ];
            }
        }

        return $impact;
    }

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private function buildNormalizedShippingPayload(array $normalized): array
    {
        $header = $normalized['header'];

        return [
            'currency' => 'MAD',
            'date' => $header['date'],
            'shipping_category_id' => $header['shipping_category_id'],
            'shipping_tracking_number' => $header['shipping_tracking_number'],
            'tracking_onp_numbers' => $header['tracking_onp_numbers'],
            'description' => $header['description'],
            'fishery_id' => $header['fishery_id'],
            'ship_id' => $header['ship_id'],
            'origin_id' => $header['origin_id'],
            'direction' => $header['direction'],
            'client_id' => $header['client_id'],
            'tva_rate' => $normalized['totals']['tva_rate'],
            'truck_ids' => $normalized['truck_ids'],
            'details' => $normalized['details'],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $details
     * @return array<int, array<string, mixed>>
     */
    private function buildShippingLinesPreview(array $details, ?int $batchIndex = null): array
    {
        $lines = [];
        foreach ($details as $lineIdx => $d) {
            $line = [
                'line' => $lineIdx + 1,
                'detail_shipping_category_id' => $d['detail_shipping_category_id'],
                'stockable_type' => $d['stockable_type'],
                'stockable_id' => $d['stockable_id'],
                'article_description' => $d['article_description'],
                'weight' => $d['weight'],
                'unit_price' => $d['unit_price'],
                'total_price' => $d['total_price'],
                'nbr_box' => $d['nbr_box'],
                'package_type_id' => $d['package_type_id'],
                'warehouse_id' => $d['warehouse_id'],
                'warehouse_operation' => $d['warehouse_operation'],
                'truck_id' => $d['truck_id'],
                'selected_balance_id' => $d['selected_balance_id'] ?? null,
            ];
            if ($batchIndex !== null) {
                $line['batch_index'] = $batchIndex;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param array<int, DetailShipping> $models
     * @return array<int, array<string, mixed>>
     */
    private function buildShippingLinesFromModels(array $models): array
    {
        $lines = [];
        foreach (array_values($models) as $lineIdx => $ds) {
            $lines[] = [
                'line' => $lineIdx + 1,
                'id' => (int) $ds->id,
                'detail_shipping_category_id' => (int) $ds->detail_shipping_category_id,
                'stockable_type' => $ds->stockable_type,
                'stockable_id' => $ds->stockable_id !== null ? (int) $ds->stockable_id : null,
                'article_description' => $ds->article_description,
                'weight' => round((float) ($ds->weight ?? 0), 2),
                'unit_price' => round((float) ($ds->unit_price ?? 0), 2),
                'total_price' => round((float) ($ds->total_price ?? 0), 2),
                'nbr_box' => round((float) ($ds->nbr_box ?? 0), 2),
                'package_type_id' => $ds->package_type_id !== null ? (int) $ds->package_type_id : null,
                'warehouse_id' => $ds->warehouse_id !== null ? (int) $ds->warehouse_id : null,
                'warehouse_operation' => $ds->warehouse_operation,
                'truck_id' => $ds->truck_id !== null ? (int) $ds->truck_id : null,
            ];
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @param array<int, int> $truckIds
     * @param array<string, mixed>|null $fiscalContext
     * @param array<string, mixed>|null $clientPlafond
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function buildShippingSummary(
        array $header,
        array $totals,
        array $truckIds,
        bool $clientTotalsOverridden,
        bool $allowInvoice,
        ?array $fiscalContext,
        ?array $clientPlafond,
        array $extra = []
    ): array {
        return array_merge($extra, [
            'currency' => 'MAD',
            'date' => $header['date'],
            'shipping_category_id' => $header['shipping_category_id'],
            'client_id' => $header['client_id'] ?? null,
            'direction' => $header['direction'] ?? 'local',
            'fishery_id' => $header['fishery_id'] ?? null,
            'ship_id' => $header['ship_id'] ?? null,
            'origin_id' => $header['origin_id'] ?? null,
            'truck_ids' => $truckIds,
            'total_weight_kg' => $totals['total_weight'],
            'subtotal_ht' => $totals['total_price'],
            'total_price_mad' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount' => $totals['tva_amount'],
            'total_ttc' => $totals['total_ttc'],
            'client_totals_overridden' => $clientTotalsOverridden,
            'allow_invoice' => $allowInvoice,
            'fiscal_context' => $fiscalContext,
            'client_plafond' => $clientPlafond,
        ]);
    }

    /**
     * @param array<string, mixed> $totals
     * @param array<string, mixed>|null $fiscalContext
     * @param array<string, mixed>|null $clientPlafond
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function buildFinancialSummary(
        array $totals,
        bool $clientTotalsOverridden,
        bool $allowInvoice,
        ?array $fiscalContext = null,
        ?array $clientPlafond = null,
        array $extra = []
    ): array {
        return array_merge($extra, [
            'currency' => 'MAD',
            'subtotal_ht' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount' => $totals['tva_amount'],
            'total_ttc' => $totals['total_ttc'],
            'total_weight_kg' => $totals['total_weight'],
            'client_totals_overridden' => $clientTotalsOverridden,
            'allow_invoice' => $allowInvoice,
            'fiscal_context' => $fiscalContext,
            'plafond' => $clientPlafond,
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
            'total_ht_mad' => $totals['total_price'],
            'total_price_mad' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount_mad' => $totals['tva_amount'],
            'total_ttc_mad' => $totals['total_ttc'],
            'total_value_mad' => $totals['total_ttc'],
            'currency' => 'MAD',
        ], $extra);
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @param array<int, int> $truckIds
     * @return array<int, array<string, mixed>>
     */
    private function buildCreateDiffs(array $header, array $totals, array $truckIds, int $lineCount): array
    {
        $diffs = [
            ['field' => 'date', 'before' => null, 'after' => $header['date']],
            ['field' => 'shipping_category_id', 'before' => null, 'after' => $header['shipping_category_id']],
            ['field' => 'client_id', 'before' => null, 'after' => $header['client_id']],
            ['field' => 'direction', 'before' => null, 'after' => $header['direction']],
            ['field' => 'detail_count', 'before' => 0, 'after' => $lineCount],
            ['field' => 'total_weight', 'before' => 0.0, 'after' => $totals['total_weight']],
            ['field' => 'total_price', 'before' => 0.0, 'after' => $totals['total_price']],
            ['field' => 'tva_rate', 'before' => null, 'after' => $totals['tva_rate']],
            ['field' => 'tva_amount', 'before' => 0.0, 'after' => $totals['tva_amount']],
            ['field' => 'total_ttc', 'before' => 0.0, 'after' => $totals['total_ttc']],
            ['field' => 'allow_invoice', 'before' => null, 'after' => false],
        ];

        if (!empty($truckIds)) {
            $diffs[] = ['field' => 'truck_ids', 'before' => [], 'after' => $truckIds];
        }

        if (!empty($header['shipping_tracking_number'])) {
            $diffs[] = [
                'field' => 'shipping_tracking_number',
                'before' => null,
                'after' => $header['shipping_tracking_number'],
            ];
        }

        return $diffs;
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @param array<int, int> $newTruckIds
     * @return array<int, array<string, mixed>>
     */
    private function buildUpdateDiffs(Shipping $shipping, array $header, array $totals, array $newTruckIds, int $newDetailCount): array
    {
        $diffs = [];

        $compareHeader = [
            'date' => $shipping->date ? $shipping->date->toDateString() : null,
            'shipping_category_id' => (int) $shipping->shipping_category_id,
            'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
            'direction' => $shipping->direction ?: 'local',
            'fishery_id' => $shipping->fishery_id !== null ? (int) $shipping->fishery_id : null,
            'ship_id' => $shipping->ship_id !== null ? (int) $shipping->ship_id : null,
            'origin_id' => $shipping->origin_id !== null ? (int) $shipping->origin_id : null,
            'description' => $shipping->description,
            'shipping_tracking_number' => $shipping->shipping_tracking_number,
            'tracking_onp_numbers' => $shipping->tracking_onp_numbers,
        ];

        foreach ($compareHeader as $field => $oldVal) {
            $newVal = $header[$field] ?? null;
            if ($oldVal != $newVal) {
                $diffs[] = ['field' => $field, 'before' => $oldVal, 'after' => $newVal];
            }
        }

        $oldTruckIds = $shipping->trucks()->pluck('trucks.id')->map(static fn ($id): int => (int) $id)->all();
        sort($oldTruckIds, SORT_NUMERIC);
        $sortedNewTruckIds = $newTruckIds;
        sort($sortedNewTruckIds, SORT_NUMERIC);
        if ($oldTruckIds !== $sortedNewTruckIds) {
            $diffs[] = ['field' => 'truck_ids', 'before' => $oldTruckIds, 'after' => $sortedNewTruckIds];
        }

        $oldCount = $shipping->detailShippings()->whereNull('deleted_at')->count();
        if ($oldCount !== $newDetailCount) {
            $diffs[] = ['field' => 'detail_count', 'before' => $oldCount, 'after' => $newDetailCount];
        }

        $numericCompare = [
            'total_weight' => round((float) ($shipping->total_weight ?? 0), 2),
            'total_price' => round((float) ($shipping->total_price ?? 0), 2),
            'tva_rate' => round((float) ($shipping->tva_rate ?? 0), 2),
            'tva_amount' => round((float) ($shipping->tva_amount ?? 0), 2),
            'total_ttc' => round((float) ($shipping->total_ttc ?? 0), 2),
        ];

        foreach ($numericCompare as $field => $oldVal) {
            $newVal = round((float) ($totals[$field] ?? 0), 2);
            if (abs($oldVal - $newVal) > 0.009) {
                $diffs[] = ['field' => $field, 'before' => $oldVal, 'after' => $newVal];
            }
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
                'domain_service' => ShippingsMutationCatalog::DOMAIN_SERVICE,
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
