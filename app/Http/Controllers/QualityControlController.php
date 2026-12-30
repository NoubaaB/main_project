<?php

namespace App\Http\Controllers;

use App\Models\Charge;
use App\Models\Production;
use App\Models\QualityControl;
use App\Models\Shipping;
use App\Services\QualityControl\QualityEvaluationService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class QualityControlController extends Controller
{
    use BroadcastsModelChanges;

    public function __construct(private readonly QualityEvaluationService $evaluator)
    {
    }

    private function gradeRule(): string
    {
        return 'nullable|in:extra,a,b,non_admis';
    }

    private function detailRelations(): array
    {
        return [
            'creator:id,name,email',
            'approver:id,name,email',
            'template:id,code,name_fr,name_en,name_es,source_module,storage_type',
            'items.parameter',
            'production:id,date,production_tracking_number,reception_tracking_number,charge_id,total_weight,production_category_id,supplier_id,client_id',
            'production.productionCategory:id,name,name_fr,name_en,name_es,enable_quality_control',
            'production.supplier:id,name',
            'production.client:id,name',
            'charge:id,date,reception_tracking_number,supplier_id,total_weight,charge_category_id',
            'charge.chargeCategory:id,name,name_fr,name_en,name_es,enable_quality_control',
            'charge.supplier:id,name',
            'shipping:id,date,shipping_tracking_number,client_id,total_weight,shipping_category_id',
            'shipping.shippingCategory:id,name,name_fr,name_en,name_es,enable_quality_control',
            'shipping.client:id,name',
        ];
    }

    /**
     * Global Quality Control Hub index with filters & aggregated KPI analytics.
     */
    public function index(Request $request)
    {
        $query = QualityControl::with($this->detailRelations());
        $requestedIds = $this->parseIdsParam($request->input('ids'));

        if (!empty($requestedIds)) {
            $query->whereIn('id', $requestedIds);
        }

        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('inspection_date', [$request->input('date_start'), $request->input('date_end')]);
        } elseif ($request->filled('date_start')) {
            $query->where('inspection_date', '>=', $request->input('date_start'));
        } elseif ($request->filled('date_end')) {
            $query->where('inspection_date', '<=', $request->input('date_end'));
        }

        if ($request->filled('source_type') && $request->input('source_type') !== 'all') {
            $query->where('source_type', $request->input('source_type'));
        }
        if ($request->filled('storage_type')) {
            $storageTypes = $this->parseStringFilterList($request->input('storage_type'));
            if (count($storageTypes) === 1) {
                $query->where('storage_type', $storageTypes[0]);
            } elseif (count($storageTypes) > 1) {
                $query->whereIn('storage_type', $storageTypes);
            }
        }
        if ($request->filled('approval_status') && $request->input('approval_status') !== 'all') {
            $query->where('approval_status', $request->input('approval_status'));
        }
        if ($request->filled('conformity_status') && $request->input('conformity_status') !== 'all') {
            $query->where('conformity_status', $request->input('conformity_status'));
        }
        if ($request->filled('overall_grade') && $request->input('overall_grade') !== 'all') {
            $query->where('overall_grade', $request->input('overall_grade'));
        }
        if ($request->filled('decision') && $request->input('decision') !== 'all') {
            $query->where('decision', $request->input('decision'));
        }
        if ($request->filled('inspection_type') && $request->input('inspection_type') !== 'all') {
            $query->where('inspection_type', $request->input('inspection_type'));
        }
        if ($request->filled('production_id')) {
            $query->where('production_id', (int) $request->input('production_id'));
        }
        if ($request->filled('charge_id')) {
            $query->where('charge_id', (int) $request->input('charge_id'));
        }
        if ($request->filled('shipping_id')) {
            $query->where('shipping_id', (int) $request->input('shipping_id'));
        }
        if ($request->filled('quality_template_id')) {
            $query->where('quality_template_id', (int) $request->input('quality_template_id'));
        }
        if ($request->has('reinspection_required') && $request->input('reinspection_required') !== '' && $request->input('reinspection_required') !== null) {
            $query->where('reinspection_required', $request->boolean('reinspection_required'));
        }

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->input('search')));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(COALESCE(reference_code, "")) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(COALESCE(lot_id, "")) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(COALESCE(species, "")) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(COALESCE(inspector_name, "")) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(COALESCE(notes, "")) LIKE ?', ["%{$search}%"]);
            });
        }

        $records = $query
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->get();

        if (!empty($requestedIds)) {
            $orderMap = array_flip($requestedIds);
            $records = $records
                ->sortBy(fn (QualityControl $qc) => $orderMap[(int) $qc->id] ?? PHP_INT_MAX)
                ->values();
        }

        $kpis = $this->computeKpis($records);

        return response()->json([
            'quality_controls' => $records,
            'kpis' => $kpis,
            'summary' => $kpis,
        ]);
    }

    /**
     * Source-agnostic QC lookup for Production, Charge, or Shipping dialogs & views.
     */
    public function bySource(Request $request, string $sourceType, int $sourceId)
    {
        $sourceType = strtolower(trim($sourceType));
        if (!in_array($sourceType, ['production', 'charge', 'shipping', 'standalone'], true)) {
            return response()->json(['message' => 'Invalid source type.'], 422);
        }

        $user = $request->user();
        $requiredPerms = match ($sourceType) {
            'production' => ['quality_control.view', 'production.view'],
            'charge' => ['quality_control.view', 'charges.view'],
            'shipping' => ['quality_control.view', 'shippings.view'],
            default => ['quality_control.view'],
        };

        $allowed = false;
        if ($user) {
            foreach ($requiredPerms as $perm) {
                if ($user->hasPermission($perm)) {
                    $allowed = true;
                    break;
                }
            }
        }
        if (!$allowed) {
            return response()->json(['message' => 'You do not have permission to view quality control records for this module.'], 403);
        }

        $query = QualityControl::with($this->detailRelations());
        match ($sourceType) {
            'production' => $query->where('production_id', $sourceId),
            'charge' => $query->where('charge_id', $sourceId),
            'shipping' => $query->where('shipping_id', $sourceId),
            default => $query->where('source_type', 'standalone')->where('id', $sourceId),
        };

        $qcs = $query->orderByDesc('inspection_date')->orderByDesc('id')->get();

        return response()->json(['quality_controls' => $qcs]);
    }

    /**
     * Fetch a single QualityControl record by ID.
     */
    public function showRecord(QualityControl $qualityControl)
    {
        $qualityControl->load($this->detailRelations());

        return response()->json(['quality_control' => $qualityControl]);
    }

    /**
     * Return recent 150 source records for the "+ New Inspection" source picker.
     */
    public function sourceOptions(Request $request, string $sourceType)
    {
        $sourceType = strtolower(trim($sourceType));
        if (!in_array($sourceType, ['production', 'charge', 'shipping'], true)) {
            return response()->json(['message' => 'Invalid source type. Expected production, charge, or shipping.'], 422);
        }

        $search = strtolower(trim((string) $request->input('search', '')));
        $limit = min(200, max(10, (int) $request->input('limit', 150)));
        $options = [];

        if ($sourceType === 'production') {
            $rows = Production::with([
                'productionCategory:id,name,name_fr,name_en,name_es,enable_quality_control',
                'supplier:id,name',
                'client:id,name',
                'detailProductions.stockable',
            ])
                ->withCount('qualityControls')
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            foreach ($rows as $row) {
                $tracking = $this->formatTracking($row->production_tracking_number ?: $row->reception_tracking_number);
                $dateStr = $row->date ? $row->date->format('Y-m-d') : '';
                $catName = $row->productionCategory?->name_fr ?? $row->productionCategory?->name ?? '';
                $partner = $row->supplier?->name ?? $row->client?->name ?? null;
                $species = $this->extractSpeciesList($row->detailProductions);
                $label = trim(implode(' · ', array_filter([
                    $tracking ?: "PROD-#{$row->id}",
                    $dateStr,
                    $partner ?: $catName,
                    $row->total_weight ? number_format((float) $row->total_weight, 0, '.', ' ') . ' kg' : null,
                ])));

                if ($search !== '' && !$this->matchesSearch($search, [$label, $tracking, $catName, (string) $partner, implode(' ', $species), (string) $row->id])) {
                    continue;
                }

                $options[] = [
                    'id' => (int) $row->id,
                    'date' => $dateStr,
                    'label' => $label,
                    'tracking' => $tracking,
                    'species_list' => $species,
                    'total_weight' => (float) ($row->total_weight ?? 0),
                    'category_name' => $catName,
                    'partner_name' => $partner,
                    'enable_quality_control' => (bool) ($row->productionCategory?->enable_quality_control ?? false),
                    'qc_count' => (int) ($row->quality_controls_count ?? 0),
                ];
            }
        } elseif ($sourceType === 'charge') {
            $rows = Charge::with([
                'chargeCategory:id,name,name_fr,name_en,name_es,enable_quality_control',
                'supplier:id,name',
                'detailCharges.stockable',
            ])
                ->withCount('qualityControls')
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            foreach ($rows as $row) {
                $tracking = $this->formatTracking($row->reception_tracking_number);
                $dateStr = $row->date ? $row->date->format('Y-m-d') : '';
                $catName = $row->chargeCategory?->name_fr ?? $row->chargeCategory?->name ?? '';
                $partner = $row->supplier?->name ?? null;
                $species = $this->extractSpeciesList($row->detailCharges);
                $label = trim(implode(' · ', array_filter([
                    $tracking ?: "CHG-#{$row->id}",
                    $dateStr,
                    $partner ?: $catName,
                    $row->total_weight ? number_format((float) $row->total_weight, 0, '.', ' ') . ' kg' : null,
                ])));

                if ($search !== '' && !$this->matchesSearch($search, [$label, $tracking, $catName, (string) $partner, implode(' ', $species), (string) $row->id])) {
                    continue;
                }

                $options[] = [
                    'id' => (int) $row->id,
                    'date' => $dateStr,
                    'label' => $label,
                    'tracking' => $tracking,
                    'species_list' => $species,
                    'total_weight' => (float) ($row->total_weight ?? 0),
                    'category_name' => $catName,
                    'partner_name' => $partner,
                    'enable_quality_control' => (bool) ($row->chargeCategory?->enable_quality_control ?? false),
                    'qc_count' => (int) ($row->quality_controls_count ?? 0),
                ];
            }
        } else {
            $rows = Shipping::with([
                'shippingCategory:id,name,name_fr,name_en,name_es,enable_quality_control',
                'client:id,name',
                'detailShippings.stockable',
            ])
                ->withCount('qualityControls')
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            foreach ($rows as $row) {
                $tracking = $this->formatTracking($row->shipping_tracking_number);
                $dateStr = $row->date ? $row->date->format('Y-m-d') : '';
                $catName = $row->shippingCategory?->name_fr ?? $row->shippingCategory?->name ?? '';
                $partner = $row->client?->name ?? null;
                $species = $this->extractSpeciesList($row->detailShippings);
                $label = trim(implode(' · ', array_filter([
                    $tracking ?: "SHP-#{$row->id}",
                    $dateStr,
                    $partner ?: $catName,
                    $row->total_weight ? number_format((float) $row->total_weight, 0, '.', ' ') . ' kg' : null,
                ])));

                if ($search !== '' && !$this->matchesSearch($search, [$label, $tracking, $catName, (string) $partner, implode(' ', $species), (string) $row->id])) {
                    continue;
                }

                $options[] = [
                    'id' => (int) $row->id,
                    'date' => $dateStr,
                    'label' => $label,
                    'tracking' => $tracking,
                    'species_list' => $species,
                    'total_weight' => (float) ($row->total_weight ?? 0),
                    'category_name' => $catName,
                    'partner_name' => $partner,
                    'enable_quality_control' => (bool) ($row->shippingCategory?->enable_quality_control ?? false),
                    'qc_count' => (int) ($row->quality_controls_count ?? 0),
                ];
            }
        }

        return response()->json([
            'source_type' => $sourceType,
            'options' => $options,
        ]);
    }

    /**
     * Legacy endpoint: Get all QC records for a specific production.
     */
    public function show(Production $production)
    {
        $qcs = $production->qualityControls()
            ->with($this->detailRelations())
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->get();

        return response()->json(['quality_controls' => $qcs]);
    }

    /**
     * Create a QC record for a production, charge, shipping, or standalone inspection.
     */
    public function store(Request $request)
    {
        $resolvedSourceType = $this->resolveSourceType($request);

        $rules = array_merge($this->baseValidationRules(), [
            'source_type' => 'nullable|in:production,charge,shipping,standalone',
            'production_id' => [$resolvedSourceType === 'production' ? 'required' : 'nullable', 'integer', 'exists:productions,id'],
            'charge_id' => [$resolvedSourceType === 'charge' ? 'required' : 'nullable', 'integer', 'exists:charges,id'],
            'shipping_id' => [$resolvedSourceType === 'shipping' ? 'required' : 'nullable', 'integer', 'exists:shippings,id'],
            'quality_template_id' => 'nullable|integer|exists:quality_templates,id',
        ]);

        $data = $request->validate($rules);

        $submittedItems = is_array($data['items'] ?? null) ? $data['items'] : [];
        $hasItemsInput = $request->has('items');
        $manualDecisionOverride = $request->boolean('manual_decision_override');
        $submittedDecision = $data['decision'] ?? null;

        unset($data['items'], $data['manual_decision_override']);

        $data['source_type'] = $resolvedSourceType;
        $data['reference_code'] = QualityControl::generateReferenceCode($data['inspection_date'] ?? null);
        $data['created_by'] = $request->user()?->id;
        $data['approval_status'] = 'pending';

        if ($resolvedSourceType !== 'production') {
            $data['production_id'] = $data['production_id'] ?? null;
        }
        if ($resolvedSourceType !== 'charge') {
            $data['charge_id'] = $data['charge_id'] ?? null;
        }
        if ($resolvedSourceType !== 'shipping') {
            $data['shipping_id'] = $data['shipping_id'] ?? null;
        }

        $qc = $this->withoutObserverBroadcast(['QualityControl'], function () use (
            $data,
            $submittedItems,
            $hasItemsInput,
            $manualDecisionOverride,
            $submittedDecision
        ) {
            return DB::transaction(function () use (
                $data,
                $submittedItems,
                $hasItemsInput,
                $manualDecisionOverride,
                $submittedDecision
            ) {
                $qc = QualityControl::create($data);
                $this->evaluator->evaluateAndPersist(
                    $qc,
                    $submittedItems,
                    $hasItemsInput,
                    $manualDecisionOverride,
                    $submittedDecision
                );
                return $qc;
            });
        });

        $qc->load($this->detailRelations());
        $extraChannels = $this->resolveExtraBroadcastChannels($qc);
        $this->broadcastChange('QualityControl', 'created', $qc->id, $this->buildBroadcastPayload($qc), [], $extraChannels);

        return response()->json(['quality_control' => $qc], 201);
    }

    /**
     * Update an existing QC record.
     */
    public function update(Request $request, QualityControl $qualityControl)
    {
        $rules = array_merge($this->baseValidationRules(), [
            'source_type' => 'nullable|in:production,charge,shipping,standalone',
            'production_id' => 'nullable|integer|exists:productions,id',
            'charge_id' => 'nullable|integer|exists:charges,id',
            'shipping_id' => 'nullable|integer|exists:shippings,id',
            'quality_template_id' => 'nullable|integer|exists:quality_templates,id',
        ]);

        $data = $request->validate($rules);

        $submittedItems = is_array($data['items'] ?? null) ? $data['items'] : [];
        $hasItemsInput = $request->has('items');
        $manualDecisionOverride = $request->boolean('manual_decision_override');
        $submittedDecision = $data['decision'] ?? null;

        unset($data['items'], $data['manual_decision_override']);

        if (empty($qualityControl->reference_code)) {
            $data['reference_code'] = QualityControl::generateReferenceCode($data['inspection_date'] ?? null);
        }

        $oldData = $qualityControl->toArray();

        $this->withoutObserverBroadcast(['QualityControl'], function () use (
            $qualityControl,
            $data,
            $submittedItems,
            $hasItemsInput,
            $manualDecisionOverride,
            $submittedDecision
        ) {
            DB::transaction(function () use (
                $qualityControl,
                $data,
                $submittedItems,
                $hasItemsInput,
                $manualDecisionOverride,
                $submittedDecision
            ) {
                $qualityControl->update($data);
                $this->evaluator->evaluateAndPersist(
                    $qualityControl,
                    $submittedItems,
                    $hasItemsInput,
                    $manualDecisionOverride,
                    $submittedDecision
                );
            });
        });

        $qualityControl->refresh()->load($this->detailRelations());
        $extraChannels = $this->resolveExtraBroadcastChannels($qualityControl);
        $this->broadcastChange('QualityControl', 'updated', $qualityControl->id, $this->buildBroadcastPayload($qualityControl), $oldData, $extraChannels);

        return response()->json(['quality_control' => $qualityControl]);
    }

    /**
     * Approve / reject / request reinspection on a QC record.
     */
    public function approve(Request $request, QualityControl $qualityControl)
    {
        $data = $request->validate([
            'approval_status' => 'required|in:approved,rejected,needs_reinspection',
            'notes' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
        ]);

        $oldData = $qualityControl->toArray();
        $updateFields = [
            'approval_status' => $data['approval_status'],
            'approved_by' => $request->user()?->id,
            'approved_at' => $data['approval_status'] === 'approved' ? now() : null,
        ];

        if ($data['approval_status'] === 'needs_reinspection') {
            $updateFields['reinspection_required'] = true;
        }
        if (array_key_exists('notes', $data) && $data['notes'] !== null) {
            $updateFields['notes'] = $data['notes'];
        }
        if (array_key_exists('corrective_action', $data) && $data['corrective_action'] !== null) {
            $updateFields['corrective_action'] = $data['corrective_action'];
        }

        $this->withoutObserverBroadcast(['QualityControl'], function () use ($qualityControl, $updateFields) {
            $qualityControl->update($updateFields);
        });

        $qualityControl->refresh()->load($this->detailRelations());
        $extraChannels = $this->resolveExtraBroadcastChannels($qualityControl);
        $this->broadcastChange('QualityControl', 'updated', $qualityControl->id, $this->buildBroadcastPayload($qualityControl), $oldData, $extraChannels);

        return response()->json(['quality_control' => $qualityControl]);
    }

    /**
     * Bulk approve / reject / request reinspection on multiple QC records atomically.
     */
    public function bulkApprove(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => ['integer', Rule::exists('quality_controls', 'id')->whereNull('deleted_at')],
            'approval_status' => 'required|in:approved,rejected,needs_reinspection',
            'notes' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));
        $orderMap = array_flip($ids);
        $status = $data['approval_status'];
        $approverId = $request->user()?->id ?? auth()->id();
        $approvedAt = now();
        $trimmedNotes = isset($data['notes']) ? trim((string) $data['notes']) : '';
        $trimmedCorrective = isset($data['corrective_action']) ? trim((string) $data['corrective_action']) : '';

        $records = QualityControl::with('production:id,charge_id')
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (QualityControl $qc) => $orderMap[(int) $qc->id] ?? PHP_INT_MAX)
            ->values();

        $updatedIds = [];

        $this->withoutObserverBroadcast(['QualityControl'], function () use (
            $records,
            $status,
            $approverId,
            $approvedAt,
            $trimmedNotes,
            $trimmedCorrective,
            &$updatedIds
        ) {
            DB::transaction(function () use (
                $records,
                $status,
                $approverId,
                $approvedAt,
                $trimmedNotes,
                $trimmedCorrective,
                &$updatedIds
            ) {
                foreach ($records as $qc) {
                    $updateFields = [
                        'approval_status' => $status,
                        'approved_by' => $approverId,
                        'approved_at' => $approvedAt,
                        'reinspection_required' => $status === 'needs_reinspection',
                    ];

                    if ($trimmedNotes !== '') {
                        $existingNotes = trim((string) ($qc->notes ?? ''));
                        $updateFields['notes'] = $existingNotes !== ''
                            ? $existingNotes . "\n" . $trimmedNotes
                            : $trimmedNotes;
                    }

                    if ($trimmedCorrective !== '') {
                        $existingCorrective = trim((string) ($qc->corrective_action ?? ''));
                        $updateFields['corrective_action'] = $existingCorrective !== ''
                            ? $existingCorrective . "\n" . $trimmedCorrective
                            : $trimmedCorrective;
                    }

                    $qc->update($updateFields);
                    $updatedIds[] = (int) $qc->id;
                }
            });
        });

        $updatedRecords = QualityControl::with($this->detailRelations())
            ->whereIn('id', $updatedIds)
            ->get()
            ->sortBy(fn (QualityControl $qc) => $orderMap[(int) $qc->id] ?? PHP_INT_MAX)
            ->values();

        $updatedCount = count($updatedIds);
        $extraChannels = $this->resolveExtraBroadcastChannelsForCollection($updatedRecords);

        $this->broadcastChange(
            'QualityControl',
            'updated',
            0,
            [
                'is_bulk_summary' => true,
                'updated_count' => $updatedCount,
                'updated_ids' => $updatedIds,
                'approval_status' => $status,
            ],
            [],
            $extraChannels
        );

        return response()->json([
            'message' => "{$updatedCount} quality control record(s) updated",
            'updated_count' => $updatedCount,
            'updated_ids' => $updatedIds,
            'quality_controls' => $updatedRecords,
        ]);
    }

    /**
     * Bulk soft-delete multiple QC records atomically.
     */
    public function bulkDelete(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => ['integer', Rule::exists('quality_controls', 'id')->whereNull('deleted_at')],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));
        $orderMap = array_flip($ids);

        $records = QualityControl::with('production:id,charge_id')
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (QualityControl $qc) => $orderMap[(int) $qc->id] ?? PHP_INT_MAX)
            ->values();

        $deletedIds = $records->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $deletedCount = count($deletedIds);
        $extraChannels = $this->resolveExtraBroadcastChannelsForCollection($records);

        $this->withoutObserverBroadcast(['QualityControl'], function () use ($records) {
            DB::transaction(function () use ($records) {
                foreach ($records as $qc) {
                    $qc->delete();
                }
            });
        });

        $this->broadcastChange(
            'QualityControl',
            'deleted',
            0,
            [
                'is_bulk_summary' => true,
                'deleted_count' => $deletedCount,
                'deleted_ids' => $deletedIds,
            ],
            [],
            $extraChannels
        );

        return response()->json([
            'message' => "{$deletedCount} quality control record(s) deleted",
            'deleted_count' => $deletedCount,
            'deleted_ids' => $deletedIds,
        ]);
    }

    /**
     * Delete a QC record.
     */
    public function destroy(QualityControl $qualityControl)
    {
        $id = (int) $qualityControl->id;
        $qualityControl->loadMissing('production:id,charge_id');
        $oldData = $qualityControl->toArray();
        $productionId = $qualityControl->production_id ? (int) $qualityControl->production_id : null;
        $chargeId = $qualityControl->charge_id ? (int) $qualityControl->charge_id : ($qualityControl->production?->charge_id ? (int) $qualityControl->production->charge_id : null);
        $shippingId = $qualityControl->shipping_id ? (int) $qualityControl->shipping_id : null;
        $extraChannels = $this->resolveExtraBroadcastChannels($qualityControl);

        $this->withoutObserverBroadcast(['QualityControl'], function () use ($qualityControl) {
            $qualityControl->delete();
        });

        $payload = array_filter([
            'id' => $id,
            'reference_code' => $qualityControl->reference_code,
            'source_type' => $qualityControl->source_type,
            'production_id' => $productionId,
            'charge_id' => $chargeId,
            'shipping_id' => $shippingId,
        ], fn ($v) => $v !== null);

        $this->broadcastChange('QualityControl', 'deleted', $id, $payload, $oldData, $extraChannels);

        return response()->json(['message' => 'Quality control record deleted']);
    }

    private function baseValidationRules(): array
    {
        return [
            'lot_id' => 'nullable|string|max:255',
            'species' => 'nullable|string|max:255',
            'quantity_kg' => 'nullable|numeric|min:0',
            'catch_date' => 'nullable|date',
            'storage_type' => 'nullable|in:fresh,chilled,frozen',
            'inspection_type' => 'nullable|in:reception,pre_freezing,post_freezing,recheck,export_release',
            'inspector_name' => 'nullable|string|max:255',
            'inspection_date' => 'required|date',
            'temperature' => 'nullable|numeric',
            'skin_grade' => $this->gradeRule(),
            'eye_grade' => $this->gradeRule(),
            'gills_grade' => $this->gradeRule(),
            'abdomen_grade' => $this->gradeRule(),
            'backbone_grade' => $this->gradeRule(),
            'organs_grade' => $this->gradeRule(),
            'texture_grade' => $this->gradeRule(),
            'odor_grade' => $this->gradeRule(),
            'decision' => 'nullable|in:accepted_premium,accepted,accepted_restricted,rejected',
            'manual_decision_override' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
            'reinspection_required' => 'nullable|boolean',
            'items' => 'nullable|array',
            'items.*.quality_parameter_id' => 'nullable|integer|exists:quality_parameters,id',
            'items.*.parameter_code' => 'nullable|string|max:80',
            'items.*.check_name' => 'nullable|string|max:255',
            'items.*.value' => 'nullable',
            'items.*.numeric_value' => 'nullable|numeric',
            'items.*.boolean_value' => 'nullable|boolean',
            'items.*.result' => 'nullable|in:pass,fail,n_a',
            'items.*.status' => 'nullable|in:pass,warning,fail,n_a',
            'items.*.display_order' => 'nullable|integer|min:0|max:65000',
            'items.*.notes' => 'nullable|string|max:1000',
        ];
    }

    private function resolveSourceType(Request $request): string
    {
        $explicit = $request->input('source_type');
        if (in_array($explicit, ['production', 'charge', 'shipping', 'standalone'], true)) {
            return $explicit;
        }
        if ($request->filled('production_id')) {
            return 'production';
        }
        if ($request->filled('charge_id')) {
            return 'charge';
        }
        if ($request->filled('shipping_id')) {
            return 'shipping';
        }
        return 'production';
    }

    private function resolveExtraBroadcastChannels(QualityControl $qc): array
    {
        $channels = [];
        if ($qc->charge_id || $qc->production?->charge_id) {
            $channels[] = 'charges';
        }
        if ($qc->shipping_id) {
            $channels[] = 'shippings';
        }
        if ($qc->production_id) {
            $channels[] = 'productions';
        }
        return array_values(array_unique($channels));
    }

    private function resolveExtraBroadcastChannelsForCollection(iterable $records): array
    {
        $channels = [];
        foreach ($records as $qc) {
            foreach ($this->resolveExtraBroadcastChannels($qc) as $channel) {
                $channels[] = $channel;
            }
        }
        return array_values(array_unique($channels));
    }

    private function parseIdsParam(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $tokens = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_string($entry) && str_contains($entry, ',')) {
                    foreach (explode(',', $entry) as $part) {
                        $tokens[] = $part;
                    }
                } elseif (is_scalar($entry)) {
                    $tokens[] = $entry;
                }
            }
        } elseif (is_scalar($raw)) {
            $tokens = explode(',', (string) $raw);
        }

        $ids = [];
        foreach ($tokens as $token) {
            $trimmed = trim((string) $token);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $intVal = (int) $trimmed;
                if ($intVal > 0) {
                    $ids[] = $intVal;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function parseStringFilterList(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $values = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_scalar($entry)) {
                    foreach (explode(',', (string) $entry) as $part) {
                        $clean = strtolower(trim($part));
                        if ($clean !== '' && $clean !== 'all') {
                            $values[] = $clean;
                        }
                    }
                }
            }
        } elseif (is_scalar($raw)) {
            foreach (explode(',', (string) $raw) as $part) {
                $clean = strtolower(trim($part));
                if ($clean !== '' && $clean !== 'all') {
                    $values[] = $clean;
                }
            }
        }

        return array_values(array_unique($values));
    }

    private function buildBroadcastPayload(QualityControl $qc): array
    {
        $payload = $qc->toArray();
        $chargeId = $qc->charge_id ?? $qc->production?->charge_id;
        if ($chargeId !== null) {
            $payload['charge_id'] = (int) $chargeId;
        }
        unset($payload['production'], $payload['charge'], $payload['shipping']);
        return $payload;
    }

    /**
     * Compute hub KPIs, grade/source breakdown, defect pareto, and daily trend.
     */
    private function computeKpis($records): array
    {
        $total = $records->count();
        $passed = 0;
        $warning = 0;
        $failed = 0;
        $rejected = 0;
        $pending = 0;
        $pendingApproval = 0;
        $approved = 0;
        $reinspectionRequired = 0;
        $criticalBreaches = 0;
        $scores = [];

        $bySource = ['production' => 0, 'charge' => 0, 'shipping' => 0, 'standalone' => 0];
        $byGrade = ['extra' => 0, 'a' => 0, 'b' => 0, 'non_admis' => 0];
        $defectMap = [];
        $trendMap = [];

        foreach ($records as $qc) {
            $status = $qc->conformity_status ?: 'pending';
            match ($status) {
                'pass' => $passed++,
                'warning' => $warning++,
                'fail' => $failed++,
                default => $pending++,
            };

            if ($qc->decision === 'rejected' || $qc->approval_status === 'rejected') {
                $rejected++;
            }

            $approval = $qc->approval_status ?: 'pending';
            if ($approval === 'pending') {
                $pendingApproval++;
            } elseif ($approval === 'approved') {
                $approved++;
            }

            if ($qc->reinspection_required || $approval === 'needs_reinspection') {
                $reinspectionRequired++;
            }
            if ($qc->critical_failed) {
                $criticalBreaches++;
            }
            if ($qc->conformity_score !== null) {
                $scores[] = (float) $qc->conformity_score;
            }

            $src = $qc->source_type ?: 'production';
            if (isset($bySource[$src])) {
                $bySource[$src]++;
            }

            if ($qc->overall_grade && isset($byGrade[$qc->overall_grade])) {
                $byGrade[$qc->overall_grade]++;
            }

            $dateKey = $qc->inspection_date ? $qc->inspection_date->format('Y-m-d') : 'unknown';
            if (!isset($trendMap[$dateKey])) {
                $trendMap[$dateKey] = [
                    'date' => $dateKey,
                    'total' => 0,
                    'passed' => 0,
                    'warning' => 0,
                    'failed' => 0,
                    'score_sum' => 0.0,
                    'score_count' => 0,
                ];
            }
            $trendMap[$dateKey]['total']++;
            if ($status === 'pass') {
                $trendMap[$dateKey]['passed']++;
            } elseif ($status === 'warning') {
                $trendMap[$dateKey]['warning']++;
            } elseif ($status === 'fail') {
                $trendMap[$dateKey]['failed']++;
            }
            if ($qc->conformity_score !== null) {
                $trendMap[$dateKey]['score_sum'] += (float) $qc->conformity_score;
                $trendMap[$dateKey]['score_count']++;
            }

            foreach ($qc->items ?? [] as $item) {
                if (!in_array($item->status, ['fail', 'warning'], true)) {
                    continue;
                }
                $code = $item->parameter_code ?: ($item->check_name ?: 'unknown');
                if (!isset($defectMap[$code])) {
                    $snap = is_array($item->threshold_snapshot) ? $item->threshold_snapshot : [];
                    $defectMap[$code] = [
                        'code' => $code,
                        'name_fr' => $snap['name_fr'] ?? $item->parameter?->name_fr ?? $item->check_name ?? $code,
                        'name_en' => $snap['name_en'] ?? $item->parameter?->name_en ?? $item->check_name ?? $code,
                        'name_es' => $snap['name_es'] ?? $item->parameter?->name_es ?? $item->check_name ?? $code,
                        'category' => $snap['category'] ?? $item->parameter?->category ?? 'custom',
                        'fail_count' => 0,
                        'warning_count' => 0,
                        'total_issues' => 0,
                    ];
                }
                if ($item->status === 'fail') {
                    $defectMap[$code]['fail_count']++;
                } else {
                    $defectMap[$code]['warning_count']++;
                }
                $defectMap[$code]['total_issues']++;
            }
        }

        usort($defectMap, fn (array $a, array $b) => $b['total_issues'] <=> $a['total_issues'] ?: $b['fail_count'] <=> $a['fail_count']);
        $defectPareto = array_slice(array_values($defectMap), 0, 10);

        ksort($trendMap);
        $trend = [];
        foreach ($trendMap as $row) {
            $evaluatedDay = $row['passed'] + $row['warning'] + $row['failed'];
            $trend[] = [
                'date' => $row['date'],
                'total' => $row['total'],
                'passed' => $row['passed'],
                'warning' => $row['warning'],
                'failed' => $row['failed'],
                'avg_score' => $row['score_count'] > 0 ? round($row['score_sum'] / $row['score_count'], 2) : null,
                'pass_rate' => $evaluatedDay > 0 ? round(($row['passed'] / $evaluatedDay) * 100, 1) : 0.0,
            ];
        }

        $evaluatedTotal = $passed + $warning + $failed;
        $avgScore = !empty($scores) ? round(array_sum($scores) / count($scores), 2) : null;
        $passRate = $evaluatedTotal > 0 ? round(($passed / $evaluatedTotal) * 100, 1) : 0.0;

        return [
            'total' => $total,
            'passed' => $passed,
            'warning' => $warning,
            'failed' => $failed,
            'rejected' => $rejected,
            'pending' => $pending,
            'pending_approval' => $pendingApproval,
            'approved' => $approved,
            'reinspection_required' => $reinspectionRequired,
            'critical_breaches' => $criticalBreaches,
            'avg_score' => $avgScore,
            'pass_rate' => $passRate,
            'by_source' => $bySource,
            'by_grade' => $byGrade,
            'defect_pareto' => $defectPareto,
            'trend' => $trend,
        ];
    }

    private function formatTracking(mixed $tracking): string
    {
        if (is_array($tracking)) {
            return implode(', ', array_filter(array_map('strval', $tracking)));
        }
        return trim((string) ($tracking ?? ''));
    }

    private function extractSpeciesList($details): array
    {
        $names = [];
        foreach ($details ?? [] as $detail) {
            $stockable = $detail->stockable ?? null;
            if ($stockable) {
                $name = $stockable->name_fr ?? $stockable->name ?? $stockable->name_en ?? null;
                if ($name) {
                    $names[] = (string) $name;
                }
            }
        }
        return array_values(array_unique($names));
    }

    private function matchesSearch(string $needle, array $haystacks): bool
    {
        foreach ($haystacks as $h) {
            if ($h !== '' && str_contains(strtolower($h), $needle)) {
                return true;
            }
        }
        return false;
    }
}
