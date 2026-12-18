<?php

namespace App\Services;

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\FiscalYearClosing;
use App\Models\Notification;
use App\Models\RapportANouveau;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RapportANouveauService
{
    public const SUPPLIER_INVOICE_PARTNER_RELATIONS = [
        'charges:id,invoice_id,supplier_id',
        'charges.detailCharges:id,charge_id,supplier_id',
        'productions:id,supplier_invoice_id,supplier_id',
    ];

    /**
     * Resolve effective invoice total (preferring total_ttc when > 0, falling back to total_price).
     */
    public static function resolveEffectiveInvoiceAmount(object $invoice): float
    {
        $ttc = isset($invoice->total_ttc) && $invoice->total_ttc !== null ? (float) $invoice->total_ttc : 0.0;
        $price = isset($invoice->total_price) && $invoice->total_price !== null ? (float) $invoice->total_price : 0.0;

        return $ttc > 0.0 ? $ttc : $price;
    }

    /**
     * Resolve unique supplier IDs for a SupplierInvoice via direct FK or linked charges/detailCharges/productions.
     *
     * @return int[]
     */
    public function resolveSupplierIdsForInvoice(SupplierInvoice $invoice): array
    {
        if ($invoice->supplier_id) {
            return [(int) $invoice->supplier_id];
        }

        $sids = [];
        foreach ($invoice->charges as $charge) {
            if ($charge->supplier_id) {
                $sids[] = (int) $charge->supplier_id;
            }
            foreach ($charge->detailCharges as $detailCharge) {
                if ($detailCharge->supplier_id) {
                    $sids[] = (int) $detailCharge->supplier_id;
                }
            }
        }
        foreach ($invoice->productions as $production) {
            if ($production->supplier_id) {
                $sids[] = (int) $production->supplier_id;
            }
        }

        return array_values(array_unique(array_filter($sids, fn ($id) => $id > 0)));
    }
    /**
     * Check whether the given fiscal year is closed for the partner type.
     */
    public function isYearClosed(string $partnerType, int $year): bool
    {
        if ($partnerType === RapportANouveau::PARTNER_CLIENT) {
            return ClientFiscalYearClosing::where('year', $year)->where('is_closed', true)->exists();
        }
        return FiscalYearClosing::where('year', $year)->where('is_closed', true)->exists();
    }

    /**
     * Compute the automatic carry-forward balance map [partner_id => float] at start of $year.
     * Priority:
     * 1) Previous closed fiscal year (Y - 1) lines (if Y - 1 is closed).
     * 2) Running historical balance from the latest closed fiscal year (or earliest RapportANouveau < Y)
     *    through year Y - 1: opening_balance + prior_invoices - prior_payments.
     */
    public function computeAutoAmountMap(string $partnerType, int $year): array
    {
        $prevYear = $year - 1;
        if ($partnerType === RapportANouveau::PARTNER_CLIENT) {
            return $this->computeClientAutoAmountMap($year, $prevYear);
        }
        return $this->computeSupplierAutoAmountMap($year, $prevYear);
    }

    public function computeAutoAmountForPartner(string $partnerType, int $partnerId, int $year): float
    {
        $map = $this->computeAutoAmountMap($partnerType, $year);
        return round((float) ($map[$partnerId] ?? 0.0), 2);
    }

    /**
     * Resolve effective carry-forward map [partner_id => float] for $year,
     * honoring manual overrides and automatic mode entries from RapportANouveau.
     */
    public function getEffectiveCarryForwardMap(string $partnerType, int $year): array
    {
        $resolved = $this->getResolvedEntriesMap($partnerType, $year);
        $out = [];
        foreach ($resolved as $pid => $info) {
            $amt = (float) ($info['effective_amount'] ?? 0.0);
            if ($amt != 0.0 || !empty($info['is_configured'])) {
                $out[(int) $pid] = round($amt, 2);
            }
        }
        return $out;
    }

    /**
     * Resolve full carry-forward & mode metadata keyed by partner_id.
     */
    public function getResolvedEntriesMap(string $partnerType, int $year): array
    {
        $autoMap = $this->computeAutoAmountMap($partnerType, $year);
        $entries = RapportANouveau::where('partner_type', $partnerType)
            ->where('year', $year)
            ->with('configuredBy:id,name')
            ->get()
            ->keyBy('partner_id');

        $allPartnerIds = collect(array_keys($autoMap))
            ->merge($entries->keys())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $out = [];
        foreach ($allPartnerIds as $pid) {
            /** @var RapportANouveau|null $row */
            $row = $entries->get($pid);
            $autoAmt = round((float) ($autoMap[$pid] ?? 0.0), 2);

            if ($row) {
                $mode = $row->mode === RapportANouveau::MODE_MANUAL
                    ? RapportANouveau::MODE_MANUAL
                    : RapportANouveau::MODE_AUTOMATIC;
                $manualAmt = $row->manual_amount !== null ? round((float) $row->manual_amount, 2) : null;
                $effectiveAmt = $mode === RapportANouveau::MODE_MANUAL
                    ? round((float) ($manualAmt ?? 0.0), 2)
                    : $autoAmt;

                $out[$pid] = [
                    'id' => (int) $row->id,
                    'partner_type' => $partnerType,
                    'partner_id' => $pid,
                    'year' => $year,
                    'mode' => $mode,
                    'is_configured' => true,
                    'auto_amount' => $autoAmt,
                    'manual_amount' => $manualAmt,
                    'effective_amount' => $effectiveAmt,
                    'label' => $row->label ?: RapportANouveau::defaultLabelForMode($mode),
                    'color' => $row->color ?: RapportANouveau::defaultColorForMode($mode),
                    'notes' => $row->notes,
                    'configured_by' => $row->configured_by,
                    'configured_by_name' => $row->configuredBy?->name,
                    'configured_at' => $row->configured_at?->toIso8601String(),
                ];
            } else {
                $out[$pid] = [
                    'id' => null,
                    'partner_type' => $partnerType,
                    'partner_id' => $pid,
                    'year' => $year,
                    'mode' => RapportANouveau::MODE_AUTOMATIC,
                    'is_configured' => false,
                    'auto_amount' => $autoAmt,
                    'manual_amount' => null,
                    'effective_amount' => $autoAmt,
                    'label' => RapportANouveau::AUTOMATIC_LABEL,
                    'color' => RapportANouveau::AUTOMATIC_COLOR,
                    'notes' => null,
                    'configured_by' => null,
                    'configured_by_name' => null,
                    'configured_at' => null,
                ];
            }
        }

        return $out;
    }

    /**
     * Build the full interactive index dataset for Supplier or Client "Le Rapport à Nouveau".
     */
    public function getIndexData(string $partnerType, int $year): array
    {
        $partners = $partnerType === RapportANouveau::PARTNER_CLIENT
            ? Client::orderBy('name')->get(['id', 'name', 'ice', 'city', 'phone'])
            : Supplier::orderBy('name')->get(['id', 'name', 'ice', 'city', 'phone']);

        $resolved = $this->getResolvedEntriesMap($partnerType, $year);
        $yearInvoices = $this->getYearInvoiceTotals($partnerType, $year);
        $yearPayments = $this->getYearPaymentTotals($partnerType, $year);

        $isYearClosed = $this->isYearClosed($partnerType, $year);
        $prevYearClosed = $this->isYearClosed($partnerType, $year - 1);

        $items = [];
        $configuredCount = 0;
        $automaticCount = 0;
        $manualCount = 0;
        $totalAutoAmount = 0.0;
        $totalEffectiveAmount = 0.0;

        foreach ($partners as $partner) {
            $pid = (int) $partner->id;
            $meta = $resolved[$pid] ?? [
                'id' => null,
                'partner_type' => $partnerType,
                'partner_id' => $pid,
                'year' => $year,
                'mode' => RapportANouveau::MODE_AUTOMATIC,
                'is_configured' => false,
                'auto_amount' => 0.0,
                'manual_amount' => null,
                'effective_amount' => 0.0,
                'label' => RapportANouveau::AUTOMATIC_LABEL,
                'color' => RapportANouveau::AUTOMATIC_COLOR,
                'notes' => null,
                'configured_by' => null,
                'configured_by_name' => null,
                'configured_at' => null,
            ];

            $yInv = round((float) ($yearInvoices[$pid] ?? 0.0), 2);
            $yPay = round((float) ($yearPayments[$pid] ?? 0.0), 2);
            $effAmt = round((float) $meta['effective_amount'], 2);
            $autoAmt = round((float) $meta['auto_amount'], 2);

            if ($meta['is_configured']) {
                $configuredCount++;
            }
            if ($meta['mode'] === RapportANouveau::MODE_MANUAL) {
                $manualCount++;
            } else {
                $automaticCount++;
            }

            $totalAutoAmount += $autoAmt;
            $totalEffectiveAmount += $effAmt;

            $items[] = array_merge($meta, [
                'partner_name' => $partner->name,
                'partner_ice' => $partner->ice,
                'partner_city' => $partner->city,
                'year_invoices' => $yInv,
                'year_payments' => $yPay,
                'current_year_balance' => round($effAmt + $yInv - $yPay, 2),
                'variance' => round($effAmt - $autoAmt, 2),
                'is_year_closed' => $isYearClosed,
            ]);
        }

        return [
            'items' => $items,
            'summary' => [
                'partner_type' => $partnerType,
                'year' => $year,
                'total_partners' => count($items),
                'configured_count' => $configuredCount,
                'automatic_count' => $automaticCount,
                'manual_count' => $manualCount,
                'total_auto_amount' => round($totalAutoAmount, 2),
                'total_effective_amount' => round($totalEffectiveAmount, 2),
                'total_variance' => round($totalEffectiveAmount - $totalAutoAmount, 2),
                'is_year_closed' => $isYearClosed,
                'prev_year_closed' => $prevYearClosed,
            ],
        ];
    }

    /**
     * Create or update a partner's Rapport à Nouveau record, set specific label & color,
     * log audit trail, broadcast real-time sync, and alert Chef Accounting.
     */
    public function upsertAndNotify(array $payload, ?User $actor = null): array
    {
        $partnerType = $payload['partner_type'];
        $partnerId = (int) $payload['partner_id'];
        $year = (int) $payload['year'];
        $mode = $payload['mode'] === RapportANouveau::MODE_MANUAL
            ? RapportANouveau::MODE_MANUAL
            : RapportANouveau::MODE_AUTOMATIC;

        $actor = $actor ?? Auth::user();
        $actorId = $actor?->id ? (int) $actor->id : null;
        $actorName = $actor?->name ?? 'System';

        $partnerName = $partnerType === RapportANouveau::PARTNER_CLIENT
            ? (Client::where('id', $partnerId)->value('name') ?: "Client #{$partnerId}")
            : (Supplier::where('id', $partnerId)->value('name') ?: "Supplier #{$partnerId}");

        $existing = RapportANouveau::withTrashed()
            ->where('partner_type', $partnerType)
            ->where('partner_id', $partnerId)
            ->where('year', $year)
            ->first();

        $oldValues = $existing && !$existing->trashed() ? $existing->toArray() : [];
        $previousMode = $existing && !$existing->trashed() ? $existing->mode : null;
        $isNew = !$existing || $existing->trashed();

        $autoAmount = $this->computeAutoAmountForPartner($partnerType, $partnerId, $year);

        $manualAmount = $existing?->manual_amount !== null ? round((float) $existing->manual_amount, 2) : null;
        if ($mode === RapportANouveau::MODE_MANUAL) {
            if (array_key_exists('manual_amount', $payload) && $payload['manual_amount'] !== null && $payload['manual_amount'] !== '') {
                $manualAmount = round((float) $payload['manual_amount'], 2);
            } elseif ($manualAmount === null) {
                $manualAmount = $autoAmount;
            }
        } elseif (array_key_exists('manual_amount', $payload) && $payload['manual_amount'] !== null && $payload['manual_amount'] !== '') {
            $manualAmount = round((float) $payload['manual_amount'], 2);
        }

        $effectiveAmount = $mode === RapportANouveau::MODE_MANUAL
            ? round((float) ($manualAmount ?? 0.0), 2)
            : $autoAmount;

        // Always enforce explicit default label & distinct color when switching Automatic <-> Manual
        // unless caller explicitly supplies a non-empty custom label or custom color matching the new mode.
        $defaultLabel = RapportANouveau::defaultLabelForMode($mode);
        $defaultColor = RapportANouveau::defaultColorForMode($mode);

        $providedLabel = isset($payload['label']) ? trim((string) $payload['label']) : '';
        if ($providedLabel === '') {
            $label = $defaultLabel;
        } else {
            // Prevent stale opposite-mode label if mode switched
            $otherDefault = RapportANouveau::defaultLabelForMode(
                $mode === RapportANouveau::MODE_MANUAL ? RapportANouveau::MODE_AUTOMATIC : RapportANouveau::MODE_MANUAL
            );
            $label = ($providedLabel === $otherDefault && $previousMode !== $mode) ? $defaultLabel : $providedLabel;
        }

        $providedColor = isset($payload['color']) ? trim((string) $payload['color']) : '';
        if ($providedColor === '') {
            $color = $defaultColor;
        } else {
            $otherColor = RapportANouveau::defaultColorForMode(
                $mode === RapportANouveau::MODE_MANUAL ? RapportANouveau::MODE_AUTOMATIC : RapportANouveau::MODE_MANUAL
            );
            $color = ($providedColor === $otherColor && $previousMode !== $mode) ? $defaultColor : $providedColor;
        }

        $record = DB::transaction(function () use (
            $existing,
            $partnerType,
            $partnerId,
            $year,
            $mode,
            $autoAmount,
            $manualAmount,
            $effectiveAmount,
            $label,
            $color,
            $payload,
            $actorId
        ) {
            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->fill([
                    'mode' => $mode,
                    'auto_amount' => $autoAmount,
                    'manual_amount' => $manualAmount,
                    'effective_amount' => $effectiveAmount,
                    'label' => $label,
                    'color' => $color,
                    'notes' => array_key_exists('notes', $payload) ? $payload['notes'] : $existing->notes,
                    'configured_by' => $actorId,
                    'configured_at' => now(),
                ])->save();
                return $existing->fresh(['configuredBy:id,name']);
            }

            $created = RapportANouveau::create([
                'partner_type' => $partnerType,
                'partner_id' => $partnerId,
                'year' => $year,
                'mode' => $mode,
                'auto_amount' => $autoAmount,
                'manual_amount' => $manualAmount,
                'effective_amount' => $effectiveAmount,
                'label' => $label,
                'color' => $color,
                'notes' => $payload['notes'] ?? null,
                'configured_by' => $actorId,
                'configured_at' => now(),
            ]);

            return $created->fresh(['configuredBy:id,name']);
        });

        $action = $isNew ? 'created' : 'updated';
        $modeChanged = $previousMode !== $mode;

        $enrichedItem = $this->buildEnrichedItem($record, $partnerName);

        // 1) Audit Log
        $this->recordAuditLog($record, $action, $actorName, $actorId, $oldValues, $record->toArray());

        // 2) Notify Chef Accounting + Broadcast real-time update
        $notifiedChefCount = $this->notifyChefAccountingAndBroadcast(
            $record,
            $action,
            $partnerName,
            $previousMode,
            $modeChanged,
            $actorName,
            $actorId,
            $enrichedItem
        );

        return [
            'rapport' => $enrichedItem,
            'action' => $action,
            'mode_changed' => $modeChanged,
            'notified_chef_count' => $notifiedChefCount,
        ];
    }

    /**
     * Recalculate automatic carry-forward values for all unconfigured or automatic partners in $year.
     */
    public function recalculateAutomaticForYear(string $partnerType, int $year, ?User $actor = null): array
    {
        $actor = $actor ?? Auth::user();
        $actorId = $actor?->id ? (int) $actor->id : null;
        $actorName = $actor?->name ?? 'System';

        $autoMap = $this->computeAutoAmountMap($partnerType, $year);
        $partners = $partnerType === RapportANouveau::PARTNER_CLIENT
            ? Client::orderBy('name')->get(['id', 'name'])
            : Supplier::orderBy('name')->get(['id', 'name']);

        $updatedCount = 0;

        DB::transaction(function () use ($partnerType, $year, $partners, $autoMap, $actorId, &$updatedCount) {
            foreach ($partners as $partner) {
                $pid = (int) $partner->id;
                $autoAmt = round((float) ($autoMap[$pid] ?? 0.0), 2);
                $row = RapportANouveau::withTrashed()
                    ->where('partner_type', $partnerType)
                    ->where('partner_id', $pid)
                    ->where('year', $year)
                    ->first();

                if (!$row || $row->trashed()) {
                    if ($autoAmt == 0.0) {
                        continue;
                    }
                    if ($row && $row->trashed()) {
                        $row->restore();
                        $row->update([
                            'mode' => RapportANouveau::MODE_AUTOMATIC,
                            'auto_amount' => $autoAmt,
                            'manual_amount' => null,
                            'effective_amount' => $autoAmt,
                            'label' => RapportANouveau::AUTOMATIC_LABEL,
                            'color' => RapportANouveau::AUTOMATIC_COLOR,
                            'configured_by' => $actorId,
                            'configured_at' => now(),
                        ]);
                    } else {
                        RapportANouveau::create([
                            'partner_type' => $partnerType,
                            'partner_id' => $pid,
                            'year' => $year,
                            'mode' => RapportANouveau::MODE_AUTOMATIC,
                            'auto_amount' => $autoAmt,
                            'manual_amount' => null,
                            'effective_amount' => $autoAmt,
                            'label' => RapportANouveau::AUTOMATIC_LABEL,
                            'color' => RapportANouveau::AUTOMATIC_COLOR,
                            'configured_by' => $actorId,
                            'configured_at' => now(),
                        ]);
                    }
                    $updatedCount++;
                } elseif ($row->mode === RapportANouveau::MODE_AUTOMATIC) {
                    $row->update([
                        'auto_amount' => $autoAmt,
                        'effective_amount' => $autoAmt,
                        'label' => $row->label ?: RapportANouveau::AUTOMATIC_LABEL,
                        'color' => $row->color ?: RapportANouveau::AUTOMATIC_COLOR,
                        'configured_by' => $actorId,
                        'configured_at' => now(),
                    ]);
                    $updatedCount++;
                } elseif ((float) $row->auto_amount !== $autoAmt) {
                    // Keep manual override untouched while refreshing auto reference
                    $row->update(['auto_amount' => $autoAmt]);
                    $updatedCount++;
                }
            }
        });

        $chefUsers = $this->resolveChefAccountingUsers($actorId);
        $chefIds = $chefUsers->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $summaryPayload = [
            'is_bulk_summary' => true,
            'partner_type' => $partnerType,
            'year' => $year,
            'mode' => RapportANouveau::MODE_AUTOMATIC,
            'label' => RapportANouveau::AUTOMATIC_LABEL,
            'color' => RapportANouveau::AUTOMATIC_COLOR,
            'updated_count' => $updatedCount,
            'notify_chef_only' => true,
            'notified_chef_ids' => $chefIds,
        ];

        if ($updatedCount > 0 && !empty($chefIds)) {
            $now = now();
            $rows = [];
            foreach ($chefIds as $cid) {
                $rows[] = [
                    'user_id' => $cid,
                    'type' => 'RapportANouveau',
                    'action' => 'updated',
                    'record_id' => 0,
                    'data' => json_encode($summaryPayload),
                    'actor_name' => $actorName,
                    'actor_id' => $actorId,
                    'permission_key' => 'accounting.chef',
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            Notification::insert($rows);

            try {
                $webPush = app(WebPushService::class);
                $pushPayload = $webPush->buildModelPayload('RapportANouveau', 'updated', 0, $actorName, $summaryPayload);
                $webPush->sendToUsers($chefIds, $pushPayload);
                $webPush->recordDomainPushDispatch($chefIds, 'RapportANouveau:updated:0');
            } catch (\Throwable $e) {
                Log::warning('[RapportANouveauService] Recalculate push failed: ' . $e->getMessage());
            }
        }

        $this->invalidateBootstrapCache();
        $extraChannels = $this->buildBroadcastChannels($partnerType, $chefIds);
        $wire = BroadcastPayloadHelper::compact('RapportANouveau', $summaryPayload);
        try {
            broadcast(new ModelChanged(
                'RapportANouveau',
                'updated',
                0,
                $actorName,
                $wire,
                $actorId,
                'accounting.chef',
                $extraChannels
            ))->toOthers();
        } catch (\Throwable $e) {
            Log::warning('[RapportANouveauService] Broadcast recalculate failed: ' . $e->getMessage());
        }

        return [
            'updated_count' => $updatedCount,
            'notified_chef_count' => count($chefIds),
            'data' => $this->getIndexData($partnerType, $year),
        ];
    }

    public function destroy(RapportANouveau $record, ?User $actor = null): array
    {
        $actor = $actor ?? Auth::user();
        $actorId = $actor?->id ? (int) $actor->id : null;
        $actorName = $actor?->name ?? 'System';

        $recordId = (int) $record->id;
        $partnerType = $record->partner_type;
        $partnerId = (int) $record->partner_id;
        $year = (int) $record->year;
        $oldValues = $record->toArray();

        $partnerName = $partnerType === RapportANouveau::PARTNER_CLIENT
            ? (Client::where('id', $partnerId)->value('name') ?: "Client #{$partnerId}")
            : (Supplier::where('id', $partnerId)->value('name') ?: "Supplier #{$partnerId}");

        DB::transaction(function () use ($record) {
            $record->delete();
        });

        $this->recordAuditLog($record, 'deleted', $actorName, $actorId, $oldValues, []);
        $this->invalidateBootstrapCache();

        $chefUsers = $this->resolveChefAccountingUsers($actorId);
        $chefIds = $chefUsers->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $autoAmt = $this->computeAutoAmountForPartner($partnerType, $partnerId, $year);
        $payload = [
            'id' => $recordId,
            'partner_type' => $partnerType,
            'partner_id' => $partnerId,
            'partner_name' => $partnerName,
            'year' => $year,
            'mode' => RapportANouveau::MODE_AUTOMATIC,
            'auto_amount' => $autoAmt,
            'effective_amount' => $autoAmt,
            'label' => RapportANouveau::AUTOMATIC_LABEL,
            'color' => RapportANouveau::AUTOMATIC_COLOR,
            'notify_chef_only' => true,
            'notified_chef_ids' => $chefIds,
        ];

        try {
            $wireData = BroadcastPayloadHelper::compact('RapportANouveau', $payload);
            $extraChannels = $this->buildBroadcastChannels($partnerType, $chefIds);
            broadcast(new ModelChanged(
                'RapportANouveau',
                'deleted',
                $recordId,
                $actorName,
                $wireData,
                $actorId,
                'accounting.chef',
                $extraChannels
            ))->toOthers();
        } catch (\Throwable $e) {
            Log::warning('[RapportANouveauService] Delete broadcast failed: ' . $e->getMessage());
        }

        return [
            'deleted_id' => $recordId,
            'partner_type' => $partnerType,
            'partner_id' => $partnerId,
            'year' => $year,
            'data' => $this->getIndexData($partnerType, $year),
        ];
    }

    /**
     * Resolve active Chef Accounting users who must be alerted when an accountant sets
     * Le Rapport à Nouveau to Automatic or Manual.
     */
    public function resolveChefAccountingUsers(?int $excludeUserId = null): Collection
    {
        $query = User::where('is_active', true)->with('role');
        if ($excludeUserId) {
            $query->where('id', '!=', $excludeUserId);
        }

        return $query->get()->filter(fn (User $u) => $this->isChefAccountingUser($u))->values();
    }

    public function isChefAccountingUser(?User $user): bool
    {
        if (!$user || !($user->is_active ?? true)) {
            return false;
        }
        $role = $user->role;
        if (!$role) {
            return false;
        }
        if ($role->is_super_admin) {
            return true;
        }
        if ($user->hasPermission('accounting.chef')) {
            return true;
        }
        $roleName = trim((string) ($role->name ?? ''));
        return (bool) preg_match('/chef\s*(comptab|account)|chief\s*account|responsable\s*comptab|accounting\s*chief/i', $roleName);
    }

    private function buildEnrichedItem(RapportANouveau $record, string $partnerName): array
    {
        $yearInvoices = $this->getYearInvoiceTotals($record->partner_type, (int) $record->year);
        $yearPayments = $this->getYearPaymentTotals($record->partner_type, (int) $record->year);
        $pid = (int) $record->partner_id;
        $yInv = round((float) ($yearInvoices[$pid] ?? 0.0), 2);
        $yPay = round((float) ($yearPayments[$pid] ?? 0.0), 2);
        $eff = round((float) $record->effective_amount, 2);

        return [
            'id' => (int) $record->id,
            'partner_type' => $record->partner_type,
            'partner_id' => $pid,
            'partner_name' => $partnerName,
            'year' => (int) $record->year,
            'mode' => $record->mode,
            'is_configured' => true,
            'auto_amount' => round((float) $record->auto_amount, 2),
            'manual_amount' => $record->manual_amount !== null ? round((float) $record->manual_amount, 2) : null,
            'effective_amount' => $eff,
            'label' => $record->label ?: RapportANouveau::defaultLabelForMode($record->mode),
            'color' => $record->color ?: RapportANouveau::defaultColorForMode($record->mode),
            'notes' => $record->notes,
            'configured_by' => $record->configured_by,
            'configured_by_name' => $record->configuredBy?->name,
            'configured_at' => $record->configured_at?->toIso8601String(),
            'year_invoices' => $yInv,
            'year_payments' => $yPay,
            'current_year_balance' => round($eff + $yInv - $yPay, 2),
            'variance' => round($eff - (float) $record->auto_amount, 2),
            'is_year_closed' => $this->isYearClosed($record->partner_type, (int) $record->year),
        ];
    }

    private function notifyChefAccountingAndBroadcast(
        RapportANouveau $record,
        string $action,
        string $partnerName,
        ?string $previousMode,
        bool $modeChanged,
        string $actorName,
        ?int $actorId,
        array $enrichedItem
    ): int {
        $chefUsers = $this->resolveChefAccountingUsers($actorId);
        $chefIds = $chefUsers->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $snapshot = array_merge($enrichedItem, [
            'previous_mode' => $previousMode,
            'mode_changed' => $modeChanged,
            'notify_chef_only' => true,
            'notified_chef_ids' => $chefIds,
        ]);

        if (!empty($chefIds)) {
            try {
                $now = now();
                $rows = [];
                foreach ($chefIds as $cid) {
                    $rows[] = [
                        'user_id' => $cid,
                        'type' => 'RapportANouveau',
                        'action' => $action,
                        'record_id' => (int) $record->id,
                        'data' => json_encode($snapshot),
                        'actor_name' => $actorName,
                        'actor_id' => $actorId,
                        'permission_key' => 'accounting.chef',
                        'read_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                Notification::insert($rows);

                $webPush = app(WebPushService::class);
                $pushPayload = $webPush->buildModelPayload('RapportANouveau', $action, (int) $record->id, $actorName, $snapshot);
                $webPush->sendToUsers($chefIds, $pushPayload);
                $webPush->recordDomainPushDispatch($chefIds, "RapportANouveau:{$action}:" . (int) $record->id);
            } catch (\Throwable $e) {
                Log::warning('[RapportANouveauService] Failed to persist/push Chef Accounting notification: ' . $e->getMessage());
            }
        }

        $this->invalidateBootstrapCache();

        try {
            $wireData = BroadcastPayloadHelper::compact('RapportANouveau', $snapshot);
            $extraChannels = $this->buildBroadcastChannels($record->partner_type, $chefIds);
            broadcast(new ModelChanged(
                'RapportANouveau',
                $action,
                (int) $record->id,
                $actorName,
                $wireData,
                $actorId,
                'accounting.chef',
                $extraChannels
            ))->toOthers();
        } catch (\Throwable $e) {
            Log::warning('[RapportANouveauService] ModelChanged broadcast failed: ' . $e->getMessage());
        }

        return count($chefIds);
    }

    private function buildBroadcastChannels(string $partnerType, array $chefIds): array
    {
        $channels = ['accounting'];
        $channels[] = $partnerType === RapportANouveau::PARTNER_CLIENT ? 'client-invoices' : 'supplier-invoices';
        foreach ($chefIds as $cid) {
            $channels[] = 'App.Models.User.' . (int) $cid;
        }
        return array_values(array_unique($channels));
    }

    private function recordAuditLog(
        RapportANouveau $record,
        string $action,
        string $actorName,
        ?int $actorId,
        array $oldValues,
        array $newValues
    ): void {
        try {
            AuditLog::create([
                'user_id' => $actorId,
                'user_name' => $actorName,
                'auditable_type' => 'RapportANouveau',
                'auditable_id' => (int) $record->id,
                'action' => $action,
                'old_values' => $action === 'created' ? null : $oldValues,
                'new_values' => $newValues,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[RapportANouveauService] Failed to create audit log: ' . $e->getMessage());
        }
    }

    private function invalidateBootstrapCache(): void
    {
        Cache::forget('auth_bootstrap_data');
        try {
            Cache::store('file')->forget('auth_bootstrap_data');
        } catch (\Throwable $ce) {
            // Ignore when file cache store isn't configured
        }
    }

    private function computeSupplierAutoAmountMap(int $year, int $prevYear): array
    {
        $prevClosing = FiscalYearClosing::where('year', $prevYear)->where('is_closed', true)->first();
        if ($prevClosing) {
            return $prevClosing->lines()->pluck('balance', 'supplier_id')
                ->map(fn ($v) => round((float) $v, 2))
                ->toArray();
        }

        // Latest closed year strictly before $year
        $latestClosed = FiscalYearClosing::where('year', '<', $year)
            ->where('is_closed', true)
            ->orderBy('year', 'desc')
            ->first();

        $baseStartYear = $latestClosed ? ((int) $latestClosed->year + 1) : null;
        $baseOpeningMap = $latestClosed
            ? $latestClosed->lines()->pluck('balance', 'supplier_id')->map(fn ($v) => (float) $v)->toArray()
            : [];

        // Resolve per-partner latest prior Rapport à Nouveau strictly after $latestClosed and strictly before $year
        $priorRans = RapportANouveau::where('partner_type', RapportANouveau::PARTNER_SUPPLIER)
            ->where('year', '<', $year)
            ->when($latestClosed, fn ($q) => $q->where('year', '>', (int) $latestClosed->year))
            ->orderBy('year', 'desc')
            ->get();

        $latestRanByPartner = [];
        foreach ($priorRans as $pr) {
            $pid = (int) $pr->partner_id;
            if (!isset($latestRanByPartner[$pid])) {
                $latestRanByPartner[$pid] = $pr;
            }
        }

        $invQuery = SupplierInvoice::whereYear('date', '<', $year)
            ->with(self::SUPPLIER_INVOICE_PARTNER_RELATIONS);
        if ($baseStartYear !== null) {
            $invQuery->whereYear('date', '>=', $baseStartYear);
        }
        $invByPartnerYear = $this->aggregateSupplierInvoicesByYear($invQuery->get());

        $payQuery = DB::table('supplier_payments')
            ->whereYear('date', '<', $year)
            ->whereNull('deleted_at');
        if ($baseStartYear !== null) {
            $payQuery->whereYear('date', '>=', $baseStartYear);
        }
        $payRows = $payQuery->get(['supplier_id', 'date', 'amount']);
        $payByPartnerYear = [];
        foreach ($payRows as $pr) {
            if (!$pr->supplier_id) {
                continue;
            }
            $sid = (int) $pr->supplier_id;
            $yr = (int) date('Y', strtotime((string) $pr->date));
            $payByPartnerYear[$sid][$yr] = ($payByPartnerYear[$sid][$yr] ?? 0.0) + (float) $pr->amount;
        }

        $ids = collect(array_keys($baseOpeningMap))
            ->merge(array_keys($latestRanByPartner))
            ->merge(array_keys($invByPartnerYear))
            ->merge(array_keys($payByPartnerYear))
            ->map(fn ($id) => (int) $id)
            ->unique();

        $result = [];
        foreach ($ids as $sid) {
            if (isset($latestRanByPartner[$sid])) {
                $ran = $latestRanByPartner[$sid];
                $startYr = (int) $ran->year;
                $bal = (float) $ran->effective_amount;
            } else {
                $startYr = $baseStartYear ?? 0;
                $bal = (float) ($baseOpeningMap[$sid] ?? 0.0);
            }

            foreach ($invByPartnerYear[$sid] ?? [] as $yr => $amt) {
                if ($yr >= $startYr && $yr < $year) {
                    $bal += $amt;
                }
            }
            foreach ($payByPartnerYear[$sid] ?? [] as $yr => $amt) {
                if ($yr >= $startYr && $yr < $year) {
                    $bal -= $amt;
                }
            }

            if ($bal != 0.0) {
                $result[$sid] = round($bal, 2);
            }
        }

        return $result;
    }

    private function computeClientAutoAmountMap(int $year, int $prevYear): array
    {
        $prevClosing = ClientFiscalYearClosing::where('year', $prevYear)->where('is_closed', true)->first();
        if ($prevClosing) {
            return $prevClosing->lines()->pluck('balance', 'client_id')
                ->map(fn ($v) => round((float) $v, 2))
                ->toArray();
        }

        $latestClosed = ClientFiscalYearClosing::where('year', '<', $year)
            ->where('is_closed', true)
            ->orderBy('year', 'desc')
            ->first();

        $baseStartYear = $latestClosed ? ((int) $latestClosed->year + 1) : null;
        $baseOpeningMap = $latestClosed
            ? $latestClosed->lines()->pluck('balance', 'client_id')->map(fn ($v) => (float) $v)->toArray()
            : [];

        $priorRans = RapportANouveau::where('partner_type', RapportANouveau::PARTNER_CLIENT)
            ->where('year', '<', $year)
            ->when($latestClosed, fn ($q) => $q->where('year', '>', (int) $latestClosed->year))
            ->orderBy('year', 'desc')
            ->get();

        $latestRanByPartner = [];
        foreach ($priorRans as $pr) {
            $pid = (int) $pr->partner_id;
            if (!isset($latestRanByPartner[$pid])) {
                $latestRanByPartner[$pid] = $pr;
            }
        }

        $invQuery = DB::table('client_invoices')
            ->whereYear('date', '<', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id');
        if ($baseStartYear !== null) {
            $invQuery->whereYear('date', '>=', $baseStartYear);
        }
        $invRows = $invQuery->get(['client_id', 'date', 'total_price', 'total_ttc']);
        $invByPartnerYear = [];
        foreach ($invRows as $ir) {
            if (!$ir->date) {
                continue;
            }
            $cid = (int) $ir->client_id;
            $yr = (int) date('Y', strtotime((string) $ir->date));
            $invByPartnerYear[$cid][$yr] = ($invByPartnerYear[$cid][$yr] ?? 0.0) + self::resolveEffectiveInvoiceAmount($ir);
        }

        $payQuery = DB::table('client_payments')
            ->whereYear('date', '<', $year)
            ->whereNull('deleted_at');
        if ($baseStartYear !== null) {
            $payQuery->whereYear('date', '>=', $baseStartYear);
        }
        $payRows = $payQuery->get(['client_id', 'date', 'amount']);
        $payByPartnerYear = [];
        foreach ($payRows as $pr) {
            if (!$pr->client_id) {
                continue;
            }
            $cid = (int) $pr->client_id;
            $yr = (int) date('Y', strtotime((string) $pr->date));
            $payByPartnerYear[$cid][$yr] = ($payByPartnerYear[$cid][$yr] ?? 0.0) + (float) $pr->amount;
        }

        $ids = collect(array_keys($baseOpeningMap))
            ->merge(array_keys($latestRanByPartner))
            ->merge(array_keys($invByPartnerYear))
            ->merge(array_keys($payByPartnerYear))
            ->map(fn ($id) => (int) $id)
            ->unique();

        $result = [];
        foreach ($ids as $cid) {
            if (isset($latestRanByPartner[$cid])) {
                $ran = $latestRanByPartner[$cid];
                $startYr = (int) $ran->year;
                $bal = (float) $ran->effective_amount;
            } else {
                $startYr = $baseStartYear ?? 0;
                $bal = (float) ($baseOpeningMap[$cid] ?? 0.0);
            }

            foreach ($invByPartnerYear[$cid] ?? [] as $yr => $amt) {
                if ($yr >= $startYr && $yr < $year) {
                    $bal += $amt;
                }
            }
            foreach ($payByPartnerYear[$cid] ?? [] as $yr => $amt) {
                if ($yr >= $startYr && $yr < $year) {
                    $bal -= $amt;
                }
            }

            if ($bal != 0.0) {
                $result[$cid] = round($bal, 2);
            }
        }

        return $result;
    }

    /**
     * Iterate over resolved supplier shares for each invoice, skipping invoices without date (when required) or suppliers.
     */
    private function iterateSupplierInvoiceShares(Collection $invoices, bool $requireDate, callable $onShare): void
    {
        foreach ($invoices as $inv) {
            if ($requireDate && !$inv->date) {
                continue;
            }
            $sids = $this->resolveSupplierIdsForInvoice($inv);
            $count = count($sids);
            if ($count === 0) {
                continue;
            }
            $share = self::resolveEffectiveInvoiceAmount($inv) / $count;
            foreach ($sids as $sid) {
                $onShare($sid, $share, $inv);
            }
        }
    }

    private function aggregateSupplierInvoicesByYear(Collection $invoices): array
    {
        $totals = [];
        $this->iterateSupplierInvoiceShares($invoices, true, function (int $sid, float $share, SupplierInvoice $inv) use (&$totals): void {
            $yr = (int) ($inv->date instanceof \Carbon\CarbonInterface
                ? $inv->date->year
                : date('Y', strtotime((string) $inv->date)));
            $totals[$sid][$yr] = ($totals[$sid][$yr] ?? 0.0) + $share;
        });

        return $totals;
    }

    /**
     * Aggregate supplier invoice totals and counts keyed by supplier ID (splitting multi-supplier fallback invoices evenly).
     *
     * @return array<int, array{total: float, count: int}>
     */
    public function aggregateSupplierInvoiceStats(Collection $invoices): array
    {
        $stats = [];
        $this->iterateSupplierInvoiceShares($invoices, false, function (int $sid, float $share) use (&$stats): void {
            if (!isset($stats[$sid])) {
                $stats[$sid] = ['total' => 0.0, 'count' => 0];
            }
            $stats[$sid]['total'] += $share;
            $stats[$sid]['count']++;
        });

        return $stats;
    }

    /**
     * Aggregate supplier invoice totals keyed by supplier ID (splitting multi-supplier fallback invoices evenly).
     *
     * @return array<int, float>
     */
    public function aggregateSupplierInvoices(Collection $invoices): array
    {
        $totals = [];
        foreach ($this->aggregateSupplierInvoiceStats($invoices) as $sid => $entry) {
            $totals[$sid] = $entry['total'];
        }

        return $totals;
    }

    /**
     * Aggregate supplier invoice totals keyed by [supplier_id][month] for monthly balance views.
     *
     * @return array<int, array<int, float>>
     */
    public function aggregateSupplierInvoicesByMonth(Collection $invoices): array
    {
        $totals = [];
        $this->iterateSupplierInvoiceShares($invoices, true, function (int $sid, float $share, SupplierInvoice $inv) use (&$totals): void {
            $month = (int) ($inv->date instanceof \Carbon\CarbonInterface
                ? $inv->date->month
                : date('m', strtotime((string) $inv->date)));
            $totals[$sid][$month] = ($totals[$sid][$month] ?? 0.0) + $share;
        });

        return $totals;
    }

    private function getYearInvoiceTotals(string $partnerType, int $year): array
    {
        if ($partnerType === RapportANouveau::PARTNER_CLIENT) {
            return DB::table('client_invoices')
                ->whereYear('date', $year)
                ->whereNull('deleted_at')
                ->whereNotNull('client_id')
                ->select(
                    'client_id',
                    DB::raw('SUM(CASE WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc ELSE COALESCE(total_price, 0) END) as total')
                )
                ->groupBy('client_id')
                ->pluck('total', 'client_id')
                ->map(fn ($v) => round((float) $v, 2))
                ->toArray();
        }

        $yearInvoices = SupplierInvoice::whereYear('date', $year)
            ->with(self::SUPPLIER_INVOICE_PARTNER_RELATIONS)
            ->get();

        return array_map(
            fn ($v) => round((float) $v, 2),
            $this->aggregateSupplierInvoices($yearInvoices)
        );
    }

    private function getYearPaymentTotals(string $partnerType, int $year): array
    {
        if ($partnerType === RapportANouveau::PARTNER_CLIENT) {
            return DB::table('client_payments')
                ->whereYear('date', $year)
                ->whereNull('deleted_at')
                ->select('client_id', DB::raw('SUM(amount) as total'))
                ->groupBy('client_id')
                ->pluck('total', 'client_id')
                ->map(fn ($v) => round((float) $v, 2))
                ->toArray();
        }

        return DB::table('supplier_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->select('supplier_id', DB::raw('SUM(amount) as total'))
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->toArray();
    }
}
