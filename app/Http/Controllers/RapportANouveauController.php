<?php

namespace App\Http\Controllers;

use App\Models\RapportANouveau;
use App\Models\User;
use App\Services\RapportANouveauService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RapportANouveauController extends Controller
{
    public function __construct(
        private readonly RapportANouveauService $service
    ) {
    }

    /**
     * List all partners (suppliers or clients) with their resolved Rapport à Nouveau metadata for a given year.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'partner_type' => ['required', Rule::in([RapportANouveau::PARTNER_SUPPLIER, RapportANouveau::PARTNER_CLIENT])],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $partnerType = $validated['partner_type'];
        $year = (int) ($validated['year'] ?? date('Y'));

        if (!$this->canAccess($request->user(), $partnerType, 'view')) {
            return response()->json(['message' => 'Unauthorized for this accounting module.'], 403);
        }

        return response()->json($this->service->getIndexData($partnerType, $year));
    }

    /**
     * Create or update "Le Rapport à Nouveau" for a specific partner and fiscal year.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateUpsert($request);
        $partnerType = $validated['partner_type'];
        $year = (int) $validated['year'];

        if (!$this->canAccess($request->user(), $partnerType, 'edit')) {
            return response()->json(['message' => 'Unauthorized to modify Rapport à Nouveau.'], 403);
        }

        if ($this->service->isYearClosed($partnerType, $year)) {
            return response()->json([
                'message' => "Fiscal year {$year} is already closed and cannot be modified.",
            ], 422);
        }

        $result = $this->service->upsertAndNotify($validated, $request->user());
        $indexData = $this->service->getIndexData($partnerType, $year);

        return response()->json(array_merge($result, [
            'summary' => $indexData['summary'],
        ]), $result['action'] === 'created' ? 201 : 200);
    }

    /**
     * Quick toggle / set mode (automatic or manual) for an existing or unconfigured partner/year.
     */
    public function setMode(Request $request): JsonResponse
    {
        $validated = $this->validateUpsert($request);
        $partnerType = $validated['partner_type'];
        $year = (int) $validated['year'];

        if (!$this->canAccess($request->user(), $partnerType, 'edit')) {
            return response()->json(['message' => 'Unauthorized to modify Rapport à Nouveau mode.'], 403);
        }

        if ($this->service->isYearClosed($partnerType, $year)) {
            return response()->json([
                'message' => "Fiscal year {$year} is already closed and cannot be modified.",
            ], 422);
        }

        $result = $this->service->upsertAndNotify($validated, $request->user());
        $indexData = $this->service->getIndexData($partnerType, $year);

        return response()->json(array_merge($result, [
            'summary' => $indexData['summary'],
        ]));
    }

    /**
     * Update an existing Rapport à Nouveau record's mode/values by route model binding.
     */
    public function updateMode(Request $request, RapportANouveau $rapportANouveau): JsonResponse
    {
        $partnerType = $rapportANouveau->partner_type;
        $year = (int) $rapportANouveau->year;

        if (!$this->canAccess($request->user(), $partnerType, 'edit')) {
            return response()->json(['message' => 'Unauthorized to modify Rapport à Nouveau.'], 403);
        }

        if ($this->service->isYearClosed($partnerType, $year)) {
            return response()->json([
                'message' => "Fiscal year {$year} is already closed and cannot be modified.",
            ], 422);
        }

        $validated = $request->validate([
            'mode' => ['required', Rule::in([RapportANouveau::MODE_AUTOMATIC, RapportANouveau::MODE_MANUAL])],
            'manual_amount' => ['nullable', 'numeric'],
            'label' => ['nullable', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $payload = array_merge($validated, [
            'partner_type' => $partnerType,
            'partner_id' => (int) $rapportANouveau->partner_id,
            'year' => $year,
        ]);

        $result = $this->service->upsertAndNotify($payload, $request->user());
        $indexData = $this->service->getIndexData($partnerType, $year);

        return response()->json(array_merge($result, [
            'summary' => $indexData['summary'],
        ]));
    }

    /**
     * Recompute automatic carry-forward balances for all unconfigured or automatic partners in a fiscal year.
     */
    public function recalculateAutomatic(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'partner_type' => ['required', Rule::in([RapportANouveau::PARTNER_SUPPLIER, RapportANouveau::PARTNER_CLIENT])],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        $partnerType = $validated['partner_type'];
        $year = (int) $validated['year'];

        if (!$this->canAccess($request->user(), $partnerType, 'edit')) {
            return response()->json(['message' => 'Unauthorized to recalculate Rapport à Nouveau.'], 403);
        }

        if ($this->service->isYearClosed($partnerType, $year)) {
            return response()->json([
                'message' => "Fiscal year {$year} is already closed and cannot be modified.",
            ], 422);
        }

        $result = $this->service->recalculateAutomaticForYear($partnerType, $year, $request->user());
        return response()->json($result);
    }

    /**
     * Reset / soft-delete a configured Rapport à Nouveau entry back to unconfigured automatic default.
     */
    public function destroy(Request $request, RapportANouveau $rapportANouveau): JsonResponse
    {
        $partnerType = $rapportANouveau->partner_type;
        $year = (int) $rapportANouveau->year;

        if (!$this->canAccess($request->user(), $partnerType, 'edit')) {
            return response()->json(['message' => 'Unauthorized to delete Rapport à Nouveau.'], 403);
        }

        if ($this->service->isYearClosed($partnerType, $year)) {
            return response()->json([
                'message' => "Fiscal year {$year} is already closed and cannot be modified.",
            ], 422);
        }

        $result = $this->service->destroy($rapportANouveau, $request->user());
        return response()->json($result);
    }

    private function validateUpsert(Request $request): array
    {
        $partnerType = $request->input('partner_type');
        $partnerTable = $partnerType === RapportANouveau::PARTNER_CLIENT ? 'clients' : 'suppliers';

        return $request->validate([
            'partner_type' => ['required', Rule::in([RapportANouveau::PARTNER_SUPPLIER, RapportANouveau::PARTNER_CLIENT])],
            'partner_id' => ['required', 'integer', Rule::exists($partnerTable, 'id')],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'mode' => ['required', Rule::in([RapportANouveau::MODE_AUTOMATIC, RapportANouveau::MODE_MANUAL])],
            'manual_amount' => ['nullable', 'numeric'],
            'label' => ['nullable', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function canAccess(?User $user, string $partnerType, string $capability): bool
    {
        if (!$user || !($user->is_active ?? true)) {
            return false;
        }
        if ($user->isSuperAdmin() || $user->hasPermission('accounting.chef') || $this->service->isChefAccountingUser($user)) {
            return true;
        }

        $prefix = $partnerType === RapportANouveau::PARTNER_CLIENT ? 'client_invoices' : 'supplier_invoices';
        if ($capability === 'view') {
            return $user->hasPermission("{$prefix}.view")
                || $user->hasPermission("{$prefix}.manage")
                || $user->hasPermission("{$prefix}.settlement");
        }

        return $user->hasPermission("{$prefix}.create")
            || $user->hasPermission("{$prefix}.edit")
            || $user->hasPermission("{$prefix}.manage")
            || $user->hasPermission("{$prefix}.settlement");
    }
}
