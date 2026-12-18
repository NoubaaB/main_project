<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\Charge;
use App\Models\DetailCharge;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Charges\ChargesDomainService;
use App\Services\MoroccanTaxService;
use App\Services\PlafondService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Server-side validated proposal builder for the Stage 4D Charges Controlled Mutation Pilot.
 *
 * Strictly enforces:
 * - Allowlisted Charges draft/submit/cancel/bulk actions only (never Production/Shippings/Invoices/Payments).
 * - Strict field allowlists and prohibited key guards (no invoice/payment/ledger/hard-delete/raw-SQL keys).
 * - MAD-only currency, server-side MoroccanTaxService recomputation, and financial guardrails.
 * - Fiscal year open check, duplicate tracking detection, merchandise warehouse scope, and supplier plafond check.
 * - Optimistic concurrency `target_versions`, dynamic high-value risk elevation, and rich financial previews.
 */
class ChargesProposalBuilder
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
        'supplier_invoice_id',
        'client_invoice_id',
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
        'charge_id',
        'id',
        'notes',
        'reason',
    ];

    private const CANCEL_ALLOWLIST = [
        'charge_id',
        'id',
        'reason',
        'notes',
    ];

    private MoroccanTaxService $taxService;
    private PlafondService $plafondService;

    public function __construct(
        private ChargesDomainService $domainService,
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
     * Validate input, compute financial & warehouse impact preview + version snapshots,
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
        $moduleKey = trim((string) ($input['module_key'] ?? ChargesMutationCatalog::MODULE_KEY));
        $actionName = trim((string) ($input['action_name'] ?? $input['action'] ?? ''));

        if (isset($input['operation_type'])) {
            $rawOp = strtolower(trim((string) $input['operation_type']));
            if ($this->guard->isProhibitedOperation($rawOp) || in_array($rawOp, ['delete', 'force_delete'], true)) {
                $this->auditService->record('prohibited_operation_blocked', $user, [
                    'module_key' => $moduleKey,
                    'action_name' => $actionName,
                    'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
                    'permission_granted' => false,
                    'result_status' => 'blocked',
                    'error_message' => "Operation type '{$rawOp}' is strictly prohibited in Stage 4D Charges pilot.",
                    'request' => $request,
                ]);
                throw new InvalidArgumentException("Operation type '{$rawOp}' is strictly prohibited.");
            }
        }

        if (isset($input['table'])) {
            $rawTable = strtolower(trim((string) $input['table']));
            if ($rawTable !== '' && !in_array($rawTable, ['charges', 'detail_charges'], true)) {
                $this->recordScopeViolation($user, $moduleKey, $actionName, "Table '{$rawTable}' is outside the Stage 4D Charges allowlist.", $request);
                throw new InvalidArgumentException("Table '{$rawTable}' is outside the Stage 4D Charges allowlist.");
            }
        }

        if (isset($input['domain_service']) && trim((string) $input['domain_service']) !== ChargesMutationCatalog::DOMAIN_SERVICE) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, 'Non-allowlisted domain_service rejected.', $request);
            throw new InvalidArgumentException('Only ChargesDomainService is allowed in Stage 4D Charges pilot.');
        }

        if ($moduleKey !== ChargesMutationCatalog::MODULE_KEY) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Module '{$moduleKey}' is outside the Stage 4D Charges allowlist.", $request);
            throw new InvalidArgumentException("Module '{$moduleKey}' is not allowlisted for Charges proposals.");
        }

        $actionMeta = ChargesMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            $this->recordScopeViolation($user, $moduleKey, $actionName, "Action '{$actionName}' is not in the Stage 4D Charges allowlist.", $request);
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted in Stage 4D Charges pilot.");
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
                'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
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
                'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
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
                    'atomicity_mode' => ["Only 'all_or_nothing' atomicity is supported in Stage 4D Charges pilot."],
                ]);
            }

            $rawPayload = $this->extractPayload($input);
            $this->assertNoProhibitedPayloadContent($rawPayload);

            $built = match ($actionName) {
                'create_draft_charge' => $this->buildCreateDraftCharge($rawPayload),
                'update_draft_charge' => $this->buildUpdateDraftCharge($rawPayload),
                'submit_draft_charge' => $this->buildSubmitDraftCharge($rawPayload),
                'cancel_draft_charge' => $this->buildCancelDraftCharge($rawPayload),
                'bulk_create_draft_charges' => $this->buildBulkCreateDraftCharges($rawPayload, $duplicatePolicy),
            };

            $requiredPermissions = ChargesMutationCatalog::resolveRequiredPermissions(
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
                        'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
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
            $previewSummary['stage'] = (string) config('ai_mutations.stage', '4d_charges_pilot');
            $previewSummary['executable'] = true;
            $previewSummary['module_key'] = ChargesMutationCatalog::MODULE_KEY;
            $previewSummary['action_name'] = $actionName;
            $previewSummary['domain_service'] = ChargesMutationCatalog::DOMAIN_SERVICE;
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
                'module_key' => ChargesMutationCatalog::MODULE_KEY,
                'action_name' => $actionName,
                'operation_type' => $actionMeta['operation_type'],
                'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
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
                    'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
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
    private function buildCreateDraftCharge(array $rawPayload): array
    {
        $this->assertChargeInputAllowlist($rawPayload);

        $normalized = $this->domainService->normalizeAndComputeCharge($rawPayload);
        $header = $normalized['header'];
        $totals = $normalized['totals'];
        $warnings = $normalized['warnings'];

        $this->domainService->assertFiscalYearOpen($header['date']);

        $conflicts = $this->domainService->findDuplicateTrackingConflicts($header);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            throw ValidationException::withMessages([
                $first['field'] => [
                    "Duplicate tracking number '{$first['tracking_number']}' detected in existing charge #{$first['charge_id']}.",
                ],
            ]);
        }

        $plafondInfo = $this->evaluateSupplierPlafond(
            $header['supplier_id'] ?? null,
            $header['date'],
            (float) $totals['total_price'],
            'supplier_id',
            $warnings
        );

        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);
        $risk = ((float) $totals['total_ttc'] >= $highValueThreshold)
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $normalizedChargePayload = $this->buildNormalizedChargePayload($normalized);
        $chargeLines = $this->buildChargeLinesPreview($normalized['details']);
        $diffs = $this->buildCreateDiffs($header, $totals, count($normalized['details']));

        $financialSummary = [
            'currency' => 'MAD',
            'subtotal_ht' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount' => $totals['tva_amount'],
            'total_ttc' => $totals['total_ttc'],
            'total_weight_kg' => $totals['total_weight'],
            'total_weight_invoice_kg' => $totals['total_weight_invoice'],
            'client_totals_overridden' => $normalized['client_totals_overridden'],
            'allow_invoice' => false,
            'fiscal_context' => $normalized['tax']['fiscal_context'] ?? null,
            'plafond' => $plafondInfo,
        ];

        $aggregates = [
            'items_count' => 1,
            'line_items_count' => count($normalized['details']),
            'total_weight_kg' => $totals['total_weight'],
            'total_weight_invoice_kg' => $totals['total_weight_invoice'],
            'total_ht_mad' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount_mad' => $totals['tva_amount'],
            'total_ttc_mad' => $totals['total_ttc'],
            'total_value_mad' => $totals['total_ttc'],
            'currency' => 'MAD',
        ];

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'charges',
                'action' => 'create',
                'date' => $header['date'],
                'charge_category_id' => $header['charge_category_id'],
                'supplier_id' => $header['supplier_id'],
                'reception_tracking_number' => $header['reception_tracking_number'],
            ]],
            'target_versions' => null,
            'normalized_payload' => [
                'charge' => $normalizedChargePayload,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Create draft charge on %s (%d line(s), %.2f kg, %.2f MAD TTC)',
                    $header['date'],
                    count($normalized['details']),
                    $totals['total_weight'],
                    $totals['total_ttc']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'financial_summary' => $financialSummary,
                'charge_lines' => $chargeLines,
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
    private function buildUpdateDraftCharge(array $rawPayload): array
    {
        $changesInput = $rawPayload['changes'] ?? null;
        if ($changesInput !== null && !is_array($changesInput)) {
            throw ValidationException::withMessages(['changes' => ['Changes must be an object.']]);
        }

        if (is_array($changesInput)) {
            $this->assertAllowlistedFields($rawPayload, ['charge_id', 'id', 'changes']);
            $charge = $this->resolveCharge($rawPayload);
            $rawChanges = $changesInput;
        } else {
            $charge = $this->resolveCharge($rawPayload);
            $rawChanges = $rawPayload;
            unset($rawChanges['charge_id'], $rawChanges['id']);
        }

        if (empty($rawChanges)) {
            throw ValidationException::withMessages([
                'changes' => ['At least one allowlisted field must be provided to update the draft charge.'],
            ]);
        }

        $this->assertChargeInputAllowlist($rawChanges);
        $this->domainService->assertChargeMutable($charge, true);

        if ($charge->date) {
            $this->domainService->assertFiscalYearOpen($charge->date->toDateString());
        }

        $hydratedInput = $this->hydrateChargeUpdateInput($charge, $rawChanges);
        $normalized = $this->domainService->normalizeAndComputeCharge($hydratedInput);
        $header = $normalized['header'];
        $totals = $normalized['totals'];
        $warnings = $normalized['warnings'];

        $this->domainService->assertFiscalYearOpen($header['date']);

        $conflicts = $this->domainService->findDuplicateTrackingConflicts($header, (int) $charge->id);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            throw ValidationException::withMessages([
                $first['field'] => [
                    "Duplicate tracking number '{$first['tracking_number']}' conflicts with charge #{$first['charge_id']}.",
                ],
            ]);
        }

        $plafondDelta = $this->computePlafondDeltaForPreview($charge, $header['supplier_id'] ?? null, $header['date'], (float) $totals['total_price']);
        $plafondInfo = $this->evaluateSupplierPlafond(
            $header['supplier_id'] ?? null,
            $header['date'],
            $plafondDelta,
            'supplier_id',
            $warnings
        );

        $version = $this->domainService->computeChargeVersion($charge);
        $oldTotalTtc = round((float) ($charge->total_ttc ?? 0), 2);
        $highValueThreshold = (float) config('ai_mutations.high_value_mad_threshold', 10000);
        $risk = ((float) $totals['total_ttc'] >= $highValueThreshold
            || abs((float) $totals['total_ttc'] - $oldTotalTtc) >= $highValueThreshold)
            ? AiMutationProposal::RISK_HIGH
            : AiMutationProposal::RISK_MEDIUM;

        $diffs = $this->buildUpdateDiffs($charge, $header, $totals, count($normalized['details']));
        $normalizedChargePayload = $this->buildNormalizedChargePayload($normalized);
        $chargeLines = $this->buildChargeLinesPreview($normalized['details']);

        $financialSummary = [
            'currency' => 'MAD',
            'previous_subtotal_ht' => round((float) ($charge->total_price ?? 0), 2),
            'previous_total_ttc' => $oldTotalTtc,
            'subtotal_ht' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount' => $totals['tva_amount'],
            'total_ttc' => $totals['total_ttc'],
            'total_weight_kg' => $totals['total_weight'],
            'total_weight_invoice_kg' => $totals['total_weight_invoice'],
            'client_totals_overridden' => $normalized['client_totals_overridden'],
            'allow_invoice' => false,
            'fiscal_context' => $normalized['tax']['fiscal_context'] ?? null,
            'plafond' => $plafondInfo,
        ];

        $aggregates = [
            'items_count' => 1,
            'line_items_count' => count($normalized['details']),
            'total_weight_kg' => $totals['total_weight'],
            'total_weight_invoice_kg' => $totals['total_weight_invoice'],
            'total_ht_mad' => $totals['total_price'],
            'tva_rate' => $totals['tva_rate'],
            'tva_amount_mad' => $totals['tva_amount'],
            'total_ttc_mad' => $totals['total_ttc'],
            'total_value_mad' => $totals['total_ttc'],
            'currency' => 'MAD',
        ];

        return [
            'risk_level' => $risk,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'charges',
                'id' => (int) $charge->id,
                'date' => $header['date'],
                'charge_category_id' => $header['charge_category_id'],
                'supplier_id' => $header['supplier_id'],
            ]],
            'target_versions' => [
                "charge:{$charge->id}" => $version,
            ],
            'normalized_payload' => [
                'charge_id' => (int) $charge->id,
                'charge' => $normalizedChargePayload,
            ],
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Update draft charge #%d (%d line(s), %.2f kg, %.2f MAD TTC)',
                    $charge->id,
                    count($normalized['details']),
                    $totals['total_weight'],
                    $totals['total_ttc']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'financial_summary' => $financialSummary,
                'charge_lines' => $chargeLines,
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
    private function buildSubmitDraftCharge(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::SUBMIT_ALLOWLIST);
        $charge = $this->resolveCharge($rawPayload);

        $validated = Validator::make($rawPayload, [
            'notes' => 'nullable|string|max:1000',
            'reason' => 'nullable|string|max:255',
        ])->validate();

        $this->domainService->assertChargeMutable($charge, false);

        if ((bool) $charge->allow_invoice) {
            throw ValidationException::withMessages([
                'charge_id' => ["Charge #{$charge->id} has already been submitted for invoicing."],
            ]);
        }

        $activeDetails = $charge->detailCharges()->whereNull('deleted_at')->orderBy('id')->get();
        if ($activeDetails->isEmpty()) {
            throw ValidationException::withMessages([
                'charge_id' => ["Charge #{$charge->id} has no active detail lines and cannot be submitted."],
            ]);
        }

        $dateStr = $charge->date ? $charge->date->toDateString() : now()->toDateString();
        $this->domainService->assertFiscalYearOpen($dateStr);

        $sumWeight = round((float) $activeDetails->sum('weight'), 2);
        $sumWeightInvoice = round((float) $activeDetails->sum(function (DetailCharge $dc): float {
            return $dc->weight_invoice !== null ? (float) $dc->weight_invoice : (float) ($dc->weight ?? 0);
        }), 2);
        $sumPrice = round((float) $activeDetails->sum(function (DetailCharge $dc): float {
            $w = (float) ($dc->weight ?? 0);
            $up = (float) ($dc->unit_price ?? 0);
            $nbr = (float) ($dc->nbr_box ?? 0);
            if ($w > 0 && $up > 0) {
                return round($w * $up, 2);
            }
            if ($nbr > 0 && $up > 0 && $w <= 0) {
                return round($nbr * $up, 2);
            }
            return 0.0;
        }), 2);

        $tax = $this->taxService->calculateTaxForAmount(
            $sumPrice,
            'charge',
            'local',
            $charge->tva_rate !== null ? (float) $charge->tva_rate : null
        );

        $warnings = [
            "Submitting readies charge #{$charge->id} for future manual supplier invoicing (allow_invoice=true). No SupplierInvoice or payment will be created.",
        ];

        $delta = max(0.0, round($sumPrice - (float) ($charge->total_price ?? 0), 2));
        $plafondInfo = $this->evaluateSupplierPlafond(
            $charge->supplier_id,
            $dateStr,
            $delta,
            'charge_id',
            $warnings
        );

        $version = $this->domainService->computeChargeVersion($charge);
        $diffs = [
            ['field' => 'allow_invoice', 'before' => false, 'after' => true],
        ];
        if (abs((float) ($charge->total_price ?? 0) - $sumPrice) > 0.01) {
            $diffs[] = ['field' => 'total_price', 'before' => (float) $charge->total_price, 'after' => $sumPrice];
        }
        if (abs((float) ($charge->total_ttc ?? 0) - (float) $tax['total_ttc']) > 0.01) {
            $diffs[] = ['field' => 'total_ttc', 'before' => (float) $charge->total_ttc, 'after' => (float) $tax['total_ttc']];
        }

        $chargeLines = $this->buildChargeLinesFromModels($activeDetails->all());

        $financialSummary = [
            'currency' => 'MAD',
            'subtotal_ht' => $sumPrice,
            'tva_rate' => round((float) $tax['tva_rate'], 2),
            'tva_amount' => round((float) $tax['tva_amount'], 2),
            'total_ttc' => round((float) $tax['total_ttc'], 2),
            'total_weight_kg' => $sumWeight,
            'total_weight_invoice_kg' => $sumWeightInvoice,
            'client_totals_overridden' => false,
            'allow_invoice' => true,
            'fiscal_context' => $tax['fiscal_context'] ?? null,
            'plafond' => $plafondInfo,
        ];

        $aggregates = [
            'items_count' => 1,
            'line_items_count' => $activeDetails->count(),
            'total_weight_kg' => $sumWeight,
            'total_weight_invoice_kg' => $sumWeightInvoice,
            'total_ht_mad' => $sumPrice,
            'tva_rate' => round((float) $tax['tva_rate'], 2),
            'tva_amount_mad' => round((float) $tax['tva_amount'], 2),
            'total_ttc_mad' => round((float) $tax['total_ttc'], 2),
            'total_value_mad' => round((float) $tax['total_ttc'], 2),
            'currency' => 'MAD',
        ];

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'charges',
                'id' => (int) $charge->id,
                'date' => $dateStr,
                'charge_category_id' => (int) $charge->charge_category_id,
                'supplier_id' => $charge->supplier_id !== null ? (int) $charge->supplier_id : null,
            ]],
            'target_versions' => [
                "charge:{$charge->id}" => $version,
            ],
            'normalized_payload' => array_filter([
                'charge_id' => (int) $charge->id,
                'notes' => $validated['notes'] ?? null,
                'reason' => $validated['reason'] ?? null,
            ], static fn ($v) => $v !== null),
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Submit draft charge #%d for manual invoicing (%.2f MAD TTC)',
                    $charge->id,
                    (float) $tax['total_ttc']
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'financial_summary' => $financialSummary,
                'charge_lines' => $chargeLines,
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
    private function buildCancelDraftCharge(array $rawPayload): array
    {
        $this->assertAllowlistedFields($rawPayload, self::CANCEL_ALLOWLIST);
        $charge = $this->resolveCharge($rawPayload);

        $validated = Validator::make($rawPayload, [
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ])->validate();

        $this->domainService->assertChargeMutable($charge, true);

        $dateStr = $charge->date ? $charge->date->toDateString() : now()->toDateString();
        $this->domainService->assertFiscalYearOpen($dateStr);

        $activeDetails = $charge->detailCharges()->whereNull('deleted_at')->orderBy('id')->get();
        $warehouseOpsCount = $activeDetails->filter(
            static fn (DetailCharge $dc): bool => !empty($dc->warehouse_id) && !empty($dc->warehouse_operation)
        )->count();

        $reason = $validated['reason'] ?? $validated['notes'] ?? null;
        $version = $this->domainService->computeChargeVersion($charge);

        $warnings = [
            "Charge #{$charge->id} will be soft-deleted (never hard-deleted) and its {$warehouseOpsCount} warehouse operation(s) will be reversed.",
        ];

        $diffs = [
            ['field' => 'deleted_at', 'before' => null, 'after' => '(soft-deleted)'],
            ['field' => 'warehouse_operations_reversed', 'before' => $warehouseOpsCount, 'after' => 0],
        ];
        if ($reason !== null && trim((string) $reason) !== '') {
            $diffs[] = ['field' => 'cancellation_reason', 'before' => null, 'after' => trim((string) $reason)];
        }

        $totalPrice = round((float) ($charge->total_price ?? 0), 2);
        $tvaRate = round((float) ($charge->tva_rate ?? 0), 2);
        $tvaAmount = round((float) ($charge->tva_amount ?? 0), 2);
        $totalTtc = round((float) ($charge->total_ttc ?? 0), 2);
        $totalWeight = round((float) ($charge->total_weight ?? 0), 2);
        $totalWeightInvoice = round((float) ($charge->total_weight_invoice ?? 0), 2);

        $financialSummary = [
            'currency' => 'MAD',
            'subtotal_ht' => $totalPrice,
            'tva_rate' => $tvaRate,
            'tva_amount' => $tvaAmount,
            'total_ttc' => $totalTtc,
            'total_weight_kg' => $totalWeight,
            'total_weight_invoice_kg' => $totalWeightInvoice,
            'client_totals_overridden' => false,
            'allow_invoice' => (bool) $charge->allow_invoice,
        ];

        $aggregates = [
            'items_count' => 1,
            'line_items_count' => $activeDetails->count(),
            'warehouse_operations_to_reverse' => $warehouseOpsCount,
            'total_weight_kg' => $totalWeight,
            'total_weight_invoice_kg' => $totalWeightInvoice,
            'total_ht_mad' => $totalPrice,
            'tva_rate' => $tvaRate,
            'tva_amount_mad' => $tvaAmount,
            'total_ttc_mad' => $totalTtc,
            'total_value_mad' => $totalTtc,
            'currency' => 'MAD',
        ];

        return [
            'risk_level' => AiMutationProposal::RISK_HIGH,
            'target_count' => 1,
            'target_identifiers' => [[
                'table' => 'charges',
                'id' => (int) $charge->id,
                'date' => $dateStr,
                'charge_category_id' => (int) $charge->charge_category_id,
                'supplier_id' => $charge->supplier_id !== null ? (int) $charge->supplier_id : null,
            ]],
            'target_versions' => [
                "charge:{$charge->id}" => $version,
            ],
            'normalized_payload' => array_filter([
                'charge_id' => (int) $charge->id,
                'reason' => $reason !== null && trim((string) $reason) !== '' ? trim((string) $reason) : null,
            ], static fn ($v) => $v !== null),
            'preview_summary' => [
                'summary_text' => sprintf(
                    'Cancel (soft-delete) draft charge #%d (%.2f kg, %.2f MAD TTC)',
                    $charge->id,
                    $totalWeight,
                    $totalTtc
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'financial_summary' => $financialSummary,
                'charge_lines' => $this->buildChargeLinesFromModels($activeDetails->all()),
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
    private function buildBulkCreateDraftCharges(array $rawPayload, string $duplicatePolicy): array
    {
        $this->assertAllowlistedFields($rawPayload, ['items', 'records', 'defaults']);
        $items = $rawPayload['items'] ?? $rawPayload['records'] ?? null;

        $maxBulkItems = max(0, (int) config('ai_mutations.charges.max_bulk_items', 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) config('ai_mutations.charges.max_bulk_total_mad', 25000000);

        if (!is_array($items) || empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft charges creation requires a non-empty items array.'],
            ]);
        }

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk proposal cannot exceed {$maxBulkItems} charge items per request."],
            ]);
        }

        $defaults = is_array($rawPayload['defaults'] ?? null) ? $rawPayload['defaults'] : [];
        if (!empty($defaults)) {
            $this->assertChargeInputAllowlist($defaults, 'defaults');
        }

        $normalizedItems = [];
        $targetIdentifiers = [];
        $skippedItems = [];
        $seenBatchKeys = [];
        $supplierAccumulated = [];
        $warnings = [];
        $chargeLinesPreview = [];
        $diffs = [];

        $combinedWeight = 0.0;
        $combinedWeightInvoice = 0.0;
        $combinedPrice = 0.0;
        $combinedTva = 0.0;
        $combinedTtc = 0.0;
        $combinedLineCount = 0;

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk charge item must be an object.'],
                ]);
            }

            $merged = array_merge($defaults, $rawItem);
            $this->assertChargeInputAllowlist($merged, "items.{$idx}");

            try {
                $normalized = $this->domainService->normalizeAndComputeCharge($merged);
                $this->domainService->assertFiscalYearOpen($normalized['header']['date']);
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];
            $catId = (int) $header['charge_category_id'];
            $receptionNums = is_array($header['reception_tracking_number']) ? $header['reception_tracking_number'] : [];
            $onpNums = is_array($header['tracking_onp_numbers']) ? $header['tracking_onp_numbers'] : [];

            $intraReason = null;
            $intraTracking = null;
            foreach ($receptionNums as $num) {
                if (isset($seenBatchKeys["{$catId}:reception:{$num}"])) {
                    $intraReason = 'reception_tracking_number';
                    $intraTracking = $num;
                    break;
                }
            }
            if ($intraReason === null) {
                foreach ($onpNums as $num) {
                    if (isset($seenBatchKeys["{$catId}:onp:{$num}"])) {
                        $intraReason = 'tracking_onp_numbers';
                        $intraTracking = $num;
                        break;
                    }
                }
            }

            if ($intraReason !== null) {
                if ($duplicatePolicy === 'skip') {
                    $skippedItems[] = [
                        'index' => $idx,
                        'field' => $intraReason,
                        'tracking_number' => $intraTracking,
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraReason}" => ["Duplicate tracking number '{$intraTracking}' within bulk payload."],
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
                        'existing_charge_id' => $first['charge_id'],
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [
                        "Duplicate tracking number '{$first['tracking_number']}' conflicts with charge #{$first['charge_id']}.",
                    ],
                ]);
            }

            foreach ($receptionNums as $num) {
                $seenBatchKeys["{$catId}:reception:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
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

            foreach ($normalized['warnings'] as $w) {
                $warnings[] = 'Item #' . ($idx + 1) . ': ' . $w;
            }

            $normalizedItemPayload = $this->buildNormalizedChargePayload($normalized);
            $normalizedItems[] = $normalizedItemPayload;

            $targetIdentifiers[] = [
                'table' => 'charges',
                'action' => 'create',
                'index' => $idx,
                'date' => $header['date'],
                'charge_category_id' => $header['charge_category_id'],
                'supplier_id' => $header['supplier_id'],
                'reception_tracking_number' => $header['reception_tracking_number'],
            ];

            $combinedWeight = round($combinedWeight + (float) $totals['total_weight'], 2);
            $combinedWeightInvoice = round($combinedWeightInvoice + (float) $totals['total_weight_invoice'], 2);
            $combinedPrice = round($combinedPrice + (float) $totals['total_price'], 2);
            $combinedTva = round($combinedTva + (float) $totals['tva_amount'], 2);
            $combinedTtc = round($combinedTtc + (float) $totals['total_ttc'], 2);
            $combinedLineCount += count($normalized['details']);

            if (count($diffs) < 20) {
                $diffs[] = [
                    'field' => "charge[{$idx}] ({$header['date']})",
                    'before' => null,
                    'after' => sprintf('%.2f kg, %.2f MAD TTC (%d line(s))', $totals['total_weight'], $totals['total_ttc'], count($normalized['details'])),
                ];
            }

            if (count($chargeLinesPreview) < 50) {
                foreach ($this->buildChargeLinesPreview($normalized['details'], $idx) as $line) {
                    if (count($chargeLinesPreview) >= 50) {
                        break;
                    }
                    $chargeLinesPreview[] = $line;
                }
            }
        }

        if (empty($normalizedItems)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk charge items match existing tracking numbers and would be skipped; nothing to create.'],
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
            $warnings[] = "{$skipCount} duplicate charge(s) will be skipped under duplicate_policy=skip.";
        }

        $financialSummary = [
            'currency' => 'MAD',
            'subtotal_ht' => $combinedPrice,
            'tva_amount' => $combinedTva,
            'total_ttc' => $combinedTtc,
            'total_weight_kg' => $combinedWeight,
            'total_weight_invoice_kg' => $combinedWeightInvoice,
            'allow_invoice' => false,
        ];

        $aggregates = [
            'items_count' => $count + $skipCount,
            'will_create_count' => $count,
            'will_skip_count' => $skipCount,
            'line_items_count' => $combinedLineCount,
            'total_weight_kg' => $combinedWeight,
            'total_weight_invoice_kg' => $combinedWeightInvoice,
            'total_ht_mad' => $combinedPrice,
            'tva_amount_mad' => $combinedTva,
            'total_ttc_mad' => $combinedTtc,
            'total_value_mad' => $combinedTtc,
            'currency' => 'MAD',
        ];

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
                    'Bulk create %d draft charge(s)%s (%.2f kg, %.2f MAD TTC)',
                    $count,
                    $skipCount > 0 ? " ({$skipCount} duplicate(s) skipped)" : '',
                    $combinedWeight,
                    $combinedTtc
                ),
                'diffs' => $diffs,
                'changes' => $diffs,
                'skipped_duplicates' => $skippedItems,
                'financial_summary' => $financialSummary,
                'charge_lines' => $chargeLinesPreview,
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
                    $k => ["Field '{$k}' is strictly prohibited in Stage 4D Charges proposals."],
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
                        ? "Direct edits to 'allow_invoice' are prohibited; use submit_draft_charge."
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
    private function assertChargeInputAllowlist(array $payload, string $prefix = ''): void
    {
        $this->assertAllowlistedFields($payload, ChargesDomainService::HEADER_ALLOWLIST, $prefix);

        if (isset($payload['details']) && is_array($payload['details'])) {
            $detailPrefix = $prefix !== '' ? "{$prefix}.details" : 'details';
            foreach (array_values($payload['details']) as $idx => $detail) {
                if (!is_array($detail)) {
                    throw ValidationException::withMessages([
                        "{$detailPrefix}.{$idx}" => ['Each detail line must be an object.'],
                    ]);
                }
                $this->assertAllowlistedFields($detail, ChargesDomainService::DETAIL_ALLOWLIST, "{$detailPrefix}.{$idx}");
            }
        }
    }

    /**
     * @param array<string, mixed> $rawPayload
     */
    private function resolveCharge(array $rawPayload): Charge
    {
        $id = $rawPayload['charge_id'] ?? $rawPayload['id'] ?? null;
        if ($id === null || $id === '' || !is_numeric($id) || (int) $id <= 0) {
            throw ValidationException::withMessages([
                'charge_id' => ['Target charge_id is required.'],
            ]);
        }

        $charge = Charge::withTrashed()->whereKey((int) $id)->first();
        if (!$charge) {
            throw ValidationException::withMessages([
                'charge_id' => ['Target charge was not found.'],
            ]);
        }

        return $charge;
    }

    /**
     * Hydrate omitted header/details on update_draft_charge so both partial edits and full payloads work cleanly.
     *
     * @param array<string, mixed> $rawChanges
     * @return array<string, mixed>
     */
    private function hydrateChargeUpdateInput(Charge $charge, array $rawChanges): array
    {
        $base = [
            'date' => $charge->date ? $charge->date->toDateString() : now()->toDateString(),
            'charge_category_id' => (int) $charge->charge_category_id,
            'supplier_id' => $charge->supplier_id !== null ? (int) $charge->supplier_id : null,
            'fishery_id' => $charge->fishery_id !== null ? (int) $charge->fishery_id : null,
            'ship_id' => $charge->ship_id !== null ? (int) $charge->ship_id : null,
            'origin_id' => $charge->origin_id !== null ? (int) $charge->origin_id : null,
            'description' => $charge->description,
            'reception_tracking_number' => $charge->reception_tracking_number,
            'tracking_onp_numbers' => $charge->tracking_onp_numbers,
            'tva_rate' => $charge->tva_rate !== null ? (float) $charge->tva_rate : null,
            'truck_ids' => $charge->trucks()->pluck('trucks.id')->map(static fn ($id): int => (int) $id)->all(),
        ];

        $merged = array_merge($base, $rawChanges);

        if (!array_key_exists('details', $merged)) {
            $merged['details'] = $charge->detailCharges()
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get()
                ->map(static fn (DetailCharge $dc): array => [
                    'detail_charge_category_id' => (int) $dc->detail_charge_category_id,
                    'article_description' => $dc->article_description,
                    'stockable_type' => $dc->stockable_type,
                    'stockable_id' => $dc->stockable_id !== null ? (int) $dc->stockable_id : null,
                    'weight' => $dc->weight !== null ? (float) $dc->weight : 0.0,
                    'weight_invoice' => $dc->weight_invoice !== null ? (float) $dc->weight_invoice : null,
                    'unit_price' => $dc->unit_price !== null ? (float) $dc->unit_price : 0.0,
                    'package_type_id' => $dc->package_type_id !== null ? (int) $dc->package_type_id : null,
                    'nbr_box' => $dc->nbr_box !== null ? (float) $dc->nbr_box : 0.0,
                    'warehouse_id' => $dc->warehouse_id !== null ? (int) $dc->warehouse_id : null,
                    'warehouse_operation' => $dc->warehouse_operation,
                    'truck_id' => $dc->truck_id !== null ? (int) $dc->truck_id : null,
                    'supplier_id' => $dc->supplier_id !== null ? (int) $dc->supplier_id : null,
                ])
                ->all();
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

    private function computePlafondDeltaForPreview(Charge $existing, ?int $newSupplierId, string $newDate, float $newTotalPrice): float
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

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private function buildNormalizedChargePayload(array $normalized): array
    {
        $header = $normalized['header'];

        return [
            'currency' => 'MAD',
            'date' => $header['date'],
            'charge_category_id' => $header['charge_category_id'],
            'supplier_id' => $header['supplier_id'],
            'fishery_id' => $header['fishery_id'],
            'ship_id' => $header['ship_id'],
            'origin_id' => $header['origin_id'],
            'description' => $header['description'],
            'reception_tracking_number' => $header['reception_tracking_number'],
            'tracking_onp_numbers' => $header['tracking_onp_numbers'],
            'tva_rate' => $normalized['totals']['tva_rate'],
            'truck_ids' => $normalized['truck_ids'],
            'details' => $normalized['details'],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $details
     * @return array<int, array<string, mixed>>
     */
    private function buildChargeLinesPreview(array $details, ?int $batchIndex = null): array
    {
        $lines = [];
        foreach ($details as $lineIdx => $d) {
            $line = [
                'line' => $lineIdx + 1,
                'detail_charge_category_id' => $d['detail_charge_category_id'],
                'stockable_type' => $d['stockable_type'],
                'stockable_id' => $d['stockable_id'],
                'article_description' => $d['article_description'],
                'weight' => $d['weight'],
                'weight_invoice' => $d['weight_invoice'],
                'unit_price' => $d['unit_price'],
                'total_price' => $d['total_price'],
                'nbr_box' => $d['nbr_box'],
                'package_type_id' => $d['package_type_id'],
                'warehouse_id' => $d['warehouse_id'],
                'warehouse_operation' => $d['warehouse_operation'],
            ];
            if ($batchIndex !== null) {
                $line['batch_index'] = $batchIndex;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param array<int, DetailCharge> $models
     * @return array<int, array<string, mixed>>
     */
    private function buildChargeLinesFromModels(array $models): array
    {
        $lines = [];
        foreach (array_values($models) as $lineIdx => $dc) {
            $lines[] = [
                'line' => $lineIdx + 1,
                'id' => (int) $dc->id,
                'detail_charge_category_id' => (int) $dc->detail_charge_category_id,
                'stockable_type' => $dc->stockable_type,
                'stockable_id' => $dc->stockable_id !== null ? (int) $dc->stockable_id : null,
                'article_description' => $dc->article_description,
                'weight' => round((float) ($dc->weight ?? 0), 2),
                'weight_invoice' => $dc->weight_invoice !== null ? round((float) $dc->weight_invoice, 2) : null,
                'unit_price' => round((float) ($dc->unit_price ?? 0), 2),
                'total_price' => round((float) ($dc->total_price ?? 0), 2),
                'nbr_box' => round((float) ($dc->nbr_box ?? 0), 2),
                'package_type_id' => $dc->package_type_id !== null ? (int) $dc->package_type_id : null,
                'warehouse_id' => $dc->warehouse_id !== null ? (int) $dc->warehouse_id : null,
                'warehouse_operation' => $dc->warehouse_operation,
            ];
        }

        return $lines;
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
            ['field' => 'charge_category_id', 'before' => null, 'after' => $header['charge_category_id']],
            ['field' => 'supplier_id', 'before' => null, 'after' => $header['supplier_id']],
            ['field' => 'detail_count', 'before' => 0, 'after' => $lineCount],
            ['field' => 'total_weight', 'before' => 0.0, 'after' => $totals['total_weight']],
            ['field' => 'total_price', 'before' => 0.0, 'after' => $totals['total_price']],
            ['field' => 'tva_rate', 'before' => null, 'after' => $totals['tva_rate']],
            ['field' => 'tva_amount', 'before' => 0.0, 'after' => $totals['tva_amount']],
            ['field' => 'total_ttc', 'before' => 0.0, 'after' => $totals['total_ttc']],
            ['field' => 'allow_invoice', 'before' => null, 'after' => false],
        ];

        if (!empty($header['reception_tracking_number'])) {
            $diffs[] = [
                'field' => 'reception_tracking_number',
                'before' => null,
                'after' => $header['reception_tracking_number'],
            ];
        }

        return $diffs;
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $totals
     * @return array<int, array<string, mixed>>
     */
    private function buildUpdateDiffs(Charge $charge, array $header, array $totals, int $newDetailCount): array
    {
        $diffs = [];

        $compareHeader = [
            'date' => $charge->date ? $charge->date->toDateString() : null,
            'charge_category_id' => (int) $charge->charge_category_id,
            'supplier_id' => $charge->supplier_id !== null ? (int) $charge->supplier_id : null,
            'fishery_id' => $charge->fishery_id !== null ? (int) $charge->fishery_id : null,
            'ship_id' => $charge->ship_id !== null ? (int) $charge->ship_id : null,
            'origin_id' => $charge->origin_id !== null ? (int) $charge->origin_id : null,
            'description' => $charge->description,
            'reception_tracking_number' => $charge->reception_tracking_number,
            'tracking_onp_numbers' => $charge->tracking_onp_numbers,
        ];

        foreach ($compareHeader as $field => $oldVal) {
            $newVal = $header[$field] ?? null;
            if ($oldVal != $newVal) {
                $diffs[] = ['field' => $field, 'before' => $oldVal, 'after' => $newVal];
            }
        }

        $oldCount = $charge->detailCharges()->whereNull('deleted_at')->count();
        if ($oldCount !== $newDetailCount) {
            $diffs[] = ['field' => 'detail_count', 'before' => $oldCount, 'after' => $newDetailCount];
        }

        $numericCompare = [
            'total_weight' => round((float) ($charge->total_weight ?? 0), 2),
            'total_weight_invoice' => round((float) ($charge->total_weight_invoice ?? 0), 2),
            'total_price' => round((float) ($charge->total_price ?? 0), 2),
            'tva_rate' => round((float) ($charge->tva_rate ?? 0), 2),
            'tva_amount' => round((float) ($charge->tva_amount ?? 0), 2),
            'total_ttc' => round((float) ($charge->total_ttc ?? 0), 2),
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
                'domain_service' => ChargesMutationCatalog::DOMAIN_SERVICE,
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
