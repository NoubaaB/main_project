<?php

namespace App\Traits;

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Support\BroadcastPayloadHelper;
use App\Support\TransactionAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Broadcasts a ModelChanged event for real-time sync across clients.
 * Also creates persisted notifications and audit log entries.
 */
trait BroadcastsModelChanges
{
    public static function muteObserverFor(array $models): void
    {
        ModelChangeObserver::muteFor($models);
    }

    public static function unmuteObserverFor(array $models): void
    {
        ModelChangeObserver::unmuteFor($models);
    }

    public static function withoutObserverBroadcast(array $models, callable $fn): mixed
    {
        return ModelChangeObserver::withoutBroadcast($models, $fn);
    }

    public static function isObserverMuted(string $model): bool
    {
        return ModelChangeObserver::isMuted($model);
    }

    public static function compactBroadcastPayload(string $model, array $recordData): array
    {
        return BroadcastPayloadHelper::compact($model, $recordData);
    }

    /**
     * Broadcast a model change + persist notifications + audit log.
     *
     * @param string $model      e.g. 'Charge'
     * @param string $action     e.g. 'created', 'updated', 'deleted'
     * @param int    $recordId
     * @param array  $recordData The record's current data (empty on delete)
     * @param array  $oldData    Previous data (for audit trail on updates)
     */
    protected function broadcastChange(string $model, string $action, int $recordId, array $recordData = [], array $oldData = [], array $extraChannels = []): void
    {
        try {
            $user = Auth::user();
            $userName = $user?->name ?? 'System';
            $userId = $user?->id;

            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$model] ?? '';

            // Compact ONLY the wire ModelChanged payload (<8.5KB Reverb frame safety);
            // keep full $recordData / $oldData untouched for notifications and audit logs.
            $wireData = static::compactBroadcastPayload($model, $recordData);

            TransactionAfterCommit::run(null, function () use (
                $model,
                $action,
                $recordId,
                $recordData,
                $oldData,
                $extraChannels,
                $userName,
                $userId,
                $permissionKey,
                $wireData
            ): void {
                \App\Services\WarehouseCacheService::bumpIfRelevant($model);
                \App\Services\Kpi\KpiCacheService::bumpIfRelevant($model);

                try {
                    // Broadcast via WebSocket
                    broadcast(new ModelChanged(
                        $model, $action, $recordId, $userName, $wireData, $userId, $permissionKey, $extraChannels
                    ))->toOthers();

                    $this->invalidateBootstrapCache();

                    // Persist notifications for all eligible users (skip for individual items inside a >1 bulk batch)
                    if ($permissionKey && empty($recordData['_is_bulk_part'])) {
                        $this->createNotifications($model, $action, $recordId, $recordData, $userName, $userId, $permissionKey);
                    }

                    // Audit log (for all tracked modules)
                    if ($permissionKey) {
                        $this->createAuditLog($model, $action, $recordId, $userName, $userId, $oldData, $recordData);
                    }
                } catch (\Throwable $e) {
                    // Silently fail if broadcasting is not configured
                    \Log::warning('[BroadcastsModelChanges] Failed: ' . $e->getMessage());
                }
            });
        } catch (\Throwable $e) {
            // Silently fail if broadcasting is not configured
            \Log::warning('[BroadcastsModelChanges] Failed: ' . $e->getMessage());
        }
    }

    /**
     * Broadcast ONE consolidated summary notification, WebPush batch, and ModelChanged event
     * across subscribed module, warehouse, and user private channels for a bulk operation.
     */
    protected function broadcastBulkSummary(
        string $model,
        string $action,
        array $summaryData,
        bool $warehouseTouched = false
    ): void {
        try {
            $user = Auth::user();
            $actorName = $user?->name ?? 'System';
            $actorId = $user?->id;

            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$model] ?? '';

            $summaryPayload = array_merge($summaryData, [
                'is_bulk_summary' => true,
                'warehouse_touched' => $warehouseTouched,
            ]);
            $wireSummary = static::compactBroadcastPayload($model, $summaryPayload);

            TransactionAfterCommit::run(null, function () use (
                $model,
                $action,
                $warehouseTouched,
                $actorName,
                $actorId,
                $permissionKey,
                $summaryPayload,
                $wireSummary
            ): void {
                \App\Services\WarehouseCacheService::bumpIfRelevant($model);
                \App\Services\Kpi\KpiCacheService::bumpIfRelevant($model);
                if ($warehouseTouched) {
                    \App\Services\WarehouseCacheService::bumpIfRelevant('WarehouseBalance');
                    \App\Services\Kpi\KpiCacheService::bumpIfRelevant('WarehouseBalance');
                }

                try {
                    $this->invalidateBootstrapCache();

                    $query = User::where('is_active', true);
                    if ($actorId) {
                        $query->where('id', '!=', $actorId);
                    }
                    $users = $query->with('role')->get();

                    $notifications = [];
                    $eligibleUserIds = [];
                    $extraChannels = $warehouseTouched ? ['warehouses'] : [];
                    $now = now();

                    foreach ($users as $recipient) {
                        $hasModulePerm = !$permissionKey || $recipient->hasPermission($permissionKey);
                        $hasWarehousePerm = $warehouseTouched && $recipient->hasPermission('warehouses.view');
                        if (!$hasModulePerm && !$hasWarehousePerm) {
                            continue;
                        }

                        $eligibleUserIds[] = (int) $recipient->id;
                        $extraChannels[] = 'App.Models.User.' . (int) $recipient->id;

                        $notifications[] = [
                            'user_id'        => $recipient->id,
                            'type'           => $model,
                            'action'         => $action,
                            'record_id'      => 0,
                            'data'           => json_encode($summaryPayload),
                            'actor_name'     => $actorName,
                            'actor_id'       => $actorId,
                            'permission_key' => $hasModulePerm ? $permissionKey : 'warehouses.view',
                            'read_at'        => null,
                            'created_at'     => $now,
                            'updated_at'     => $now,
                        ];
                    }

                    if (!empty($notifications)) {
                        Notification::insert($notifications);

                        try {
                            $webPush = app(\App\Services\WebPushService::class);
                            $pushPayload = $webPush->buildModelPayload($model, $action, 0, $actorName, $summaryPayload);
                            $webPush->sendToUsers($eligibleUserIds, $pushPayload);
                            $webPush->recordDomainPushDispatch($eligibleUserIds, "{$model}:{$action}:0");
                        } catch (\Throwable $pe) {
                            \Log::warning('[BroadcastsModelChanges] Failed to dispatch bulk summary web push: ' . $pe->getMessage());
                        }
                    }

                    broadcast(new ModelChanged(
                        $model,
                        $action,
                        0,
                        $actorName,
                        $wireSummary,
                        $actorId,
                        $permissionKey,
                        array_values(array_unique($extraChannels))
                    ))->toOthers();
                } catch (\Throwable $e) {
                    \Log::warning('[BroadcastsModelChanges] broadcastBulkSummary failed: ' . $e->getMessage());
                }
            });
        } catch (\Throwable $e) {
            \Log::warning('[BroadcastsModelChanges] broadcastBulkSummary failed: ' . $e->getMessage());
        }
    }

    private function invalidateBootstrapCache(): void
    {
        \Illuminate\Support\Facades\Cache::forget('auth_bootstrap_data');
        try {
            \Illuminate\Support\Facades\Cache::store('file')->forget('auth_bootstrap_data');
        } catch (\Throwable $ce) {
            // Ignore if file cache store is unavailable
        }
    }

    /**
     * Create notification records for all users with the required permission.
     * Excludes the actor (they already know what they did).
     */
    private function createNotifications(
        string $model, string $action, int $recordId,
        array $data, string $actorName, ?int $actorId, string $permissionKey
    ): void {
        try {
            // Build a slim data snapshot for the notification
            $snapshot = $this->buildNotificationSnapshot($model, $data);

            // Get all active users except the actor
            $query = User::where('is_active', true);
            if ($actorId) {
                $query->where('id', '!=', $actorId);
            }
            $users = $query->with('role')->get();

            $notifications = [];
            $now = now();
            foreach ($users as $user) {
                // Check if user has permission to see this module (payments notify settlement OR view holders, matching routes/channels.php)
                $eligible = match ($model) {
                    'SupplierPayment' => $user->hasPermission('supplier_invoices.settlement') || $user->hasPermission('supplier_invoices.view'),
                    'ClientPayment'   => $user->hasPermission('client_invoices.settlement') || $user->hasPermission('client_invoices.view'),
                    'QualityControl'  => $user->hasPermission('quality_control.view') || $user->hasPermission('production.view'),
                    default           => $user->hasPermission($permissionKey),
                };
                if (!$eligible) {
                    continue;
                }

                $notifications[] = [
                    'user_id'        => $user->id,
                    'type'           => $model,
                    'action'         => $action,
                    'record_id'      => $recordId,
                    'data'           => json_encode($snapshot),
                    'actor_name'     => $actorName,
                    'actor_id'       => $actorId,
                    'permission_key' => $permissionKey,
                    'read_at'        => null,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ];
            }

            if (!empty($notifications)) {
                // Bulk insert for performance
                Notification::insert($notifications);

                // Dispatch Web Push Notification to eligible subscribed users
                try {
                    $eligibleUserIds = array_column($notifications, 'user_id');
                    if (!empty($eligibleUserIds)) {
                        $webPush = app(\App\Services\WebPushService::class);
                        $payload = $webPush->buildModelPayload($model, $action, $recordId, $actorName, $snapshot);
                        $webPush->sendToUsers($eligibleUserIds, $payload);
                        $webPush->recordDomainPushDispatch($eligibleUserIds, "{$model}:{$action}:{$recordId}");
                    }
                } catch (\Throwable $pe) {
                    \Log::warning('[BroadcastsModelChanges] Failed to dispatch web push: ' . $pe->getMessage());
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('[BroadcastsModelChanges] Failed to create notifications: ' . $e->getMessage());
        }
    }

    /**
     * Build a compact snapshot for the notification data field.
     */
    private function buildNotificationSnapshot(string $model, array $data): array
    {
        $snapshot = [];

        // Common fields
        if (isset($data['date'])) $snapshot['date'] = $data['date'];

        switch ($model) {
            case 'Charge':
                if (isset($data['reception_tracking_number'])) {
                    $trackNums = $data['reception_tracking_number'];
                    $snapshot['tracking'] = is_array($trackNums) ? implode(', ', $trackNums) : $trackNums;
                }
                if (isset($data['total_weight'])) $snapshot['weight'] = $data['total_weight'];
                if (isset($data['total_price'])) $snapshot['price'] = $data['total_price'];
                if (isset($data['charge_category']['name_fr'])) $snapshot['category'] = $data['charge_category']['name_fr'];
                if (isset($data['supplier']['name'])) $snapshot['supplier'] = $data['supplier']['name'];
                break;

            case 'Production':
                $prodTrack = $data['production_tracking_number'] ?? $data['production_tracking_numbers'] ?? null;
                if ($prodTrack !== null && $prodTrack !== '' && $prodTrack !== []) {
                    $snapshot['tracking'] = is_array($prodTrack) ? implode(', ', $prodTrack) : $prodTrack;
                }
                if (isset($data['total_weight'])) {
                    $snapshot['weight'] = $data['total_weight'];
                } elseif (isset($data['total_fresh_weight'])) {
                    $snapshot['weight'] = $data['total_fresh_weight'];
                }
                if (isset($data['total_price'])) $snapshot['price'] = $data['total_price'];
                if (isset($data['total_packaging_consumed']) && (float) $data['total_packaging_consumed'] > 0) {
                    $snapshot['total_packaging_consumed'] = $data['total_packaging_consumed'];
                }
                if (isset($data['production_category']['name_fr'])) $snapshot['category'] = $data['production_category']['name_fr'];
                break;

            case 'Shipping':
                $shipTrack = $data['shipping_tracking_number'] ?? $data['shipping_tracking_numbers'] ?? null;
                if ($shipTrack !== null && $shipTrack !== '' && $shipTrack !== []) {
                    $snapshot['tracking'] = is_array($shipTrack) ? implode(', ', $shipTrack) : $shipTrack;
                }
                if (isset($data['total_weight'])) $snapshot['weight'] = $data['total_weight'];
                if (isset($data['total_price'])) $snapshot['price'] = $data['total_price'];
                if (isset($data['client']['name'])) $snapshot['client'] = $data['client']['name'];
                break;

            case 'FortnightActivity':
                if (isset($data['price'])) $snapshot['price'] = $data['price'];
                if (isset($data['fortnight_period'])) $snapshot['fortnight_period'] = $data['fortnight_period'];
                if (!empty($data['workforce']['full_name'])) $snapshot['workforce'] = $data['workforce']['full_name'];
                if (!empty($data['section']['name'])) {
                    $snapshot['section'] = $data['section']['name'];
                    $snapshot['category'] = $data['section']['name'];
                } elseif (!empty($data['corporal']['full_name'])) {
                    $snapshot['corporal'] = $data['corporal']['full_name'];
                    $snapshot['category'] = $data['corporal']['full_name'];
                }
                break;

            case 'SupplierPayment':
                if (isset($data['amount'])) {
                    $snapshot['amount'] = $data['amount'];
                    $snapshot['price'] = $data['amount'];
                }
                if (isset($data['payment_type'])) $snapshot['payment_type'] = $data['payment_type'];
                if (!empty($data['reference'])) {
                    $snapshot['reference'] = $data['reference'];
                    $snapshot['tracking'] = $data['reference'];
                }
                if (!empty($data['bank_name'])) $snapshot['bank_name'] = $data['bank_name'];
                if (!empty($data['supplier']['name'])) $snapshot['supplier'] = $data['supplier']['name'];
                break;

            case 'ClientPayment':
                if (isset($data['amount'])) {
                    $snapshot['amount'] = $data['amount'];
                    $snapshot['price'] = $data['amount'];
                }
                if (isset($data['payment_type'])) $snapshot['payment_type'] = $data['payment_type'];
                if (!empty($data['reference'])) {
                    $snapshot['reference'] = $data['reference'];
                    $snapshot['tracking'] = $data['reference'];
                }
                if (!empty($data['bank_name'])) $snapshot['bank_name'] = $data['bank_name'];
                if (!empty($data['client']['name'])) $snapshot['client'] = $data['client']['name'];
                break;

            case 'SupplierInvoice':
            case 'ClientInvoice':
                if (isset($data['tracking_number'])) {
                    $snapshot['tracking'] = $data['tracking_number'];
                } elseif (!empty($data['tracking_numbers'])) {
                    $tns = $data['tracking_numbers'];
                    $snapshot['tracking'] = is_array($tns) ? implode(', ', $tns) : (string) $tns;
                }
                if (isset($data['total_price'])) $snapshot['price'] = $data['total_price'];
                if (isset($data['total_ttc']) && (float) $data['total_ttc'] > 0) $snapshot['total_ttc'] = $data['total_ttc'];
                if (isset($data['due_date'])) $snapshot['due_date'] = $data['due_date'];
                if (isset($data['supplier']['name'])) $snapshot['supplier'] = $data['supplier']['name'];
                if (isset($data['client']['name'])) $snapshot['client'] = $data['client']['name'];
                break;

            case 'SupplierPaymentOrder':
                if (isset($data['order_number'])) $snapshot['tracking'] = $data['order_number'];
                if (isset($data['order_number'])) $snapshot['order_number'] = $data['order_number'];
                if (isset($data['total_amount'])) $snapshot['price'] = $data['total_amount'];
                if (isset($data['total_amount'])) $snapshot['total_amount'] = $data['total_amount'];
                if (isset($data['currency'])) $snapshot['currency'] = $data['currency'];
                if (isset($data['status'])) $snapshot['status'] = $data['status'];
                if (isset($data['execution_date'])) $snapshot['execution_date'] = $data['execution_date'];
                if (isset($data['beneficiary_name'])) $snapshot['supplier'] = $data['beneficiary_name'];
                if (isset($data['beneficiary_name'])) $snapshot['beneficiary_name'] = $data['beneficiary_name'];
                break;

            case 'SupplierInvoiceDue':
            case 'ClientInvoiceDue':
                if (isset($data['invoice_number'])) $snapshot['tracking'] = $data['invoice_number'];
                if (isset($data['tracking'])) $snapshot['tracking'] = $data['tracking'];
                if (isset($data['remaining_amount'])) $snapshot['price'] = $data['remaining_amount'];
                if (isset($data['remaining_amount'])) $snapshot['remaining_amount'] = $data['remaining_amount'];
                if (isset($data['effective_total_amount'])) $snapshot['effective_total_amount'] = $data['effective_total_amount'];
                if (isset($data['paid_amount'])) $snapshot['paid_amount'] = $data['paid_amount'];
                if (isset($data['effective_due_date'])) $snapshot['due_date'] = $data['effective_due_date'];
                if (isset($data['due_date'])) $snapshot['due_date'] = $data['due_date'];
                if (isset($data['settlement_status'])) $snapshot['settlement_status'] = $data['settlement_status'];
                if (isset($data['days_overdue'])) $snapshot['days_overdue'] = $data['days_overdue'];
                if (isset($data['partner_name'])) $snapshot['partner_name'] = $data['partner_name'];
                if (isset($data['partner_rib'])) $snapshot['partner_rib'] = $data['partner_rib'];
                if (isset($data['supplier'])) $snapshot['supplier'] = $data['supplier'];
                if (isset($data['client'])) $snapshot['client'] = $data['client'];
                break;

            case 'Supplier':
            case 'Client':
                if (isset($data['name'])) $snapshot['name'] = $data['name'];
                if (isset($data['ice'])) $snapshot['ice'] = $data['ice'];
                if (isset($data['rib'])) $snapshot['rib'] = $data['rib'];
                if (isset($data['bank_name'])) $snapshot['bank_name'] = $data['bank_name'];
                if (array_key_exists('payment_delay_days', $data)) $snapshot['payment_delay_days'] = $data['payment_delay_days'];
                break;

            case 'WarehouseTransfer':
                if (isset($data['tracking_number'])) $snapshot['tracking'] = $data['tracking_number'];
                break;

            case 'Inventory':
                if (isset($data['tracking_number'])) $snapshot['tracking'] = $data['tracking_number'];
                if (isset($data['total_weight'])) $snapshot['weight'] = $data['total_weight'];
                break;

            case 'QualityControl':
                if (!empty($data['reference_code'])) {
                    $snapshot['tracking'] = $data['reference_code'];
                    $snapshot['reference_code'] = $data['reference_code'];
                } elseif (!empty($data['lot_id'])) {
                    $snapshot['tracking'] = $data['lot_id'];
                }
                if (!empty($data['inspection_date'])) $snapshot['date'] = $data['inspection_date'];
                if (!empty($data['source_type'])) $snapshot['source_type'] = $data['source_type'];
                if (!empty($data['species'])) $snapshot['species'] = $data['species'];
                if (isset($data['quantity_kg'])) $snapshot['weight'] = $data['quantity_kg'];
                if (!empty($data['overall_grade'])) $snapshot['overall_grade'] = $data['overall_grade'];
                if (!empty($data['decision'])) $snapshot['decision'] = $data['decision'];
                if (!empty($data['conformity_status'])) $snapshot['conformity_status'] = $data['conformity_status'];
                if (isset($data['conformity_score'])) $snapshot['conformity_score'] = $data['conformity_score'];
                if (!empty($data['approval_status'])) $snapshot['approval_status'] = $data['approval_status'];
                break;

            case 'QualityParameter':
            case 'QualityTemplate':
                $qName = $data['name_fr'] ?? $data['name_en'] ?? $data['name_es'] ?? $data['code'] ?? null;
                if ($qName) $snapshot['name'] = $qName;
                if (!empty($data['code'])) $snapshot['tracking'] = $data['code'];
                if (!empty($data['category'])) $snapshot['category'] = $data['category'];
                break;

            case 'QualitySetting':
                $snapshot['name'] = $data['regulatory_standard_label'] ?? 'Quality Settings';
                if (!empty($data['evaluation_mode'])) $snapshot['evaluation_mode'] = $data['evaluation_mode'];
                break;

            case 'SparePart':
                if (isset($data['reference'])) {
                    $snapshot['tracking'] = $data['reference'];
                    $snapshot['reference'] = $data['reference'];
                }
                if (isset($data['name'])) $snapshot['name'] = $data['name'];
                if (isset($data['unit_price'])) $snapshot['price'] = $data['unit_price'];
                if (isset($data['current_stock'])) $snapshot['current_stock'] = $data['current_stock'];
                if (isset($data['min_stock'])) $snapshot['min_stock'] = $data['min_stock'];
                if (isset($data['stock_status'])) $snapshot['stock_status'] = $data['stock_status'];
                if (!empty($data['category']['name_fr']) || !empty($data['category']['name'])) {
                    $snapshot['category'] = $data['category']['name_fr'] ?? $data['category']['name'];
                }
                if (!empty($data['supplier']['name'])) {
                    $snapshot['supplier'] = $data['supplier']['name'];
                }
                break;

            case 'SparePartCategory':
                $catName = $data['name_fr'] ?? $data['name'] ?? $data['name_en'] ?? $data['name_es'] ?? null;
                if ($catName) $snapshot['name'] = $catName;
                if (!empty($data['code'])) $snapshot['tracking'] = $data['code'];
                elseif ($catName) $snapshot['tracking'] = $catName;
                break;

            case 'SparePartMovement':
                if (isset($data['reference'])) {
                    $snapshot['tracking'] = $data['reference'];
                    $snapshot['reference'] = $data['reference'];
                }
                if (isset($data['type'])) $snapshot['type'] = $data['type'];
                if (isset($data['quantity'])) $snapshot['quantity'] = $data['quantity'];
                if (isset($data['total_cost'])) {
                    $snapshot['price'] = $data['total_cost'];
                    $snapshot['total_cost'] = $data['total_cost'];
                }
                if (isset($data['stock_before'])) $snapshot['stock_before'] = $data['stock_before'];
                if (isset($data['stock_after'])) $snapshot['stock_after'] = $data['stock_after'];
                if (!empty($data['supplier']['name'])) {
                    $snapshot['supplier'] = $data['supplier']['name'];
                }
                if (!empty($data['recipient_name'])) {
                    $snapshot['partner_name'] = $data['recipient_name'];
                } elseif (!empty($data['machine_name'])) {
                    $snapshot['partner_name'] = $data['machine_name'];
                }
                if (!empty($data['spare_part']['name'])) {
                    $snapshot['part_name'] = $data['spare_part']['name'];
                }
                if (!empty($data['spare_part']['reference'])) {
                    $snapshot['part_reference'] = $data['spare_part']['reference'];
                }
                break;
        }

        return $snapshot;
    }

    /**
     * Record an audit log entry for a model change.
     */
    private function createAuditLog(
        string $model, string $action, int $recordId,
        string $userName, ?int $userId,
        array $oldData, array $newData
    ): void {
        try {
            // For updates, compute only the changed fields
            $oldValues = null;
            $newValues = null;

            if ($action === 'updated' && !empty($oldData) && !empty($newData)) {
                $changed = $this->computeChangedFields($oldData, $newData);
                if (empty($changed['old']) && empty($changed['new'])) {
                    return; // No real changes
                }
                $oldValues = $changed['old'];
                $newValues = $changed['new'];
            } elseif ($action === 'created') {
                $newValues = $this->filterAuditFields($newData);
            } elseif ($action === 'deleted') {
                $oldValues = $this->filterAuditFields($oldData ?: $newData);
            }

            AuditLog::create([
                'user_id'        => $userId,
                'user_name'      => $userName,
                'auditable_type' => $model,
                'auditable_id'   => $recordId,
                'action'         => $action,
                'old_values'     => $oldValues,
                'new_values'     => $newValues,
                'created_at'     => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[BroadcastsModelChanges] Failed to create audit log: ' . $e->getMessage());
        }
    }

    /**
     * Compute only the fields that actually changed between old and new data.
     */
    private function computeChangedFields(array $old, array $new): array
    {
        // Fields to ignore in audit diff
        $ignore = ['updated_at', 'created_at', 'deleted_at', '_is_bulk_part', '_ws_details_omitted',
                    'detail_charges', 'detail_shippings',
                    'detail_productions', 'detail_production_packages', 'detail_inventories', 'detail_warehouse_transfers',
                    'charge_category', 'shipping_category', 'production_category', 'supplier',
                    'trucks', 'fishery', 'ship', 'origin', 'production', 'supplier_invoice',
                    'client', 'warehouse', 'stockable', 'package_type', 'category',
                    'invoice_items', 'invoices', 'creator', 'approver', 'payment_orders',
                    'spare_part', 'spare_parts', 'movements', 'section', 'workforce',
                    'items', 'template', 'charge', 'shipping'];

        $changedOld = [];
        $changedNew = [];

        foreach ($new as $key => $value) {
            if (in_array($key, $ignore)) continue;
            $oldVal = $old[$key] ?? null;
            if ($oldVal != $value) {
                $changedOld[$key] = $oldVal;
                $changedNew[$key] = $value;
            }
        }

        return ['old' => $changedOld, 'new' => $changedNew];
    }

    /**
     * Filter out relationship arrays and metadata from audit data.
     */
    private function filterAuditFields(array $data): array
    {
        $ignore = ['_is_bulk_part', '_ws_details_omitted',
                    'detail_charges', 'detail_shippings', 'detail_productions',
                    'detail_production_packages', 'detail_inventories', 'detail_warehouse_transfers',
                    'charge_category', 'shipping_category', 'production_category',
                    'supplier', 'trucks', 'fishery', 'ship', 'origin', 'production',
                    'supplier_invoice', 'client', 'warehouse', 'stockable', 'package_type',
                    'category', 'deleted_at', 'invoice_items', 'invoices', 'creator', 'approver', 'payment_orders',
                    'spare_part', 'spare_parts', 'movements', 'section', 'workforce',
                    'items', 'template', 'charge', 'shipping'];

        return array_diff_key($data, array_flip($ignore));
    }
}
