<?php

namespace App\Services;

use App\Models\AiProactiveAlert;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    /**
     * In-memory cache of loaded webPush.generic.* translation maps per locale.
     *
     * @var array<string, array<string, string>>
     */
    protected static array $genericTranslationCache = [];

    private const GENERIC_FALLBACK_TRANSLATIONS = [
        'en' => [
            'titleCritical' => 'Jupiter Critical Alert',
            'titleWarning' => 'Jupiter Operations Alert',
            'titleInfo' => 'Jupiter Activity Update',
            'bodyCritical' => 'A critical operational change requires your immediate review. Open Jupiter ERP to inspect details.',
            'bodyWarning' => 'A high-priority operational update requires your attention. Open Jupiter ERP to review details.',
            'bodyInfo' => 'A new operational update is available in your Alert Center. Open Jupiter ERP to view.',
            'actionOpen' => 'Open Jupiter ERP',
        ],
        'fr' => [
            'titleCritical' => 'Alerte critique Jupiter',
            'titleWarning' => 'Alerte opérationnelle Jupiter',
            'titleInfo' => 'Mise à jour d\'activité Jupiter',
            'bodyCritical' => 'Un changement opérationnel critique nécessite votre vérification immédiate. Ouvrez Jupiter ERP pour consulter les détails.',
            'bodyWarning' => 'Une mise à jour opérationnelle prioritaire nécessite votre attention. Ouvrez Jupiter ERP pour consulter les détails.',
            'bodyInfo' => 'Une nouvelle mise à jour opérationnelle est disponible dans votre centre d\'alertes. Ouvrez Jupiter ERP pour la consulter.',
            'actionOpen' => 'Ouvrir Jupiter ERP',
        ],
        'es' => [
            'titleCritical' => 'Alerta crítica de Jupiter',
            'titleWarning' => 'Alerta operativa de Jupiter',
            'titleInfo' => 'Actualización de actividad de Jupiter',
            'bodyCritical' => 'Un cambio operativo crítico requiere su revisión inmediata. Abra Jupiter ERP para consultar los detalles.',
            'bodyWarning' => 'Una actualización operativa prioritaria requiere su atención. Abra Jupiter ERP para ver los detalles.',
            'bodyInfo' => 'Hay una nueva actualización operativa disponible en su Centro de alertas. Abra Jupiter ERP para verla.',
            'actionOpen' => 'Abrir Jupiter ERP',
        ],
    ];

    protected ?WebPush $webPush = null;

    public function __construct()
    {
        $this->initWebPush();
    }

    /**
     * Initialize the Minishlink WebPush client.
     */
    protected function initWebPush(): void
    {
        try {
            $vapid = [
                'subject'    => config('webpush.vapid.subject', 'mailto:admin@dev.local'),
                'publicKey'  => config('webpush.vapid.public_key'),
                'privateKey' => config('webpush.vapid.private_key'),
            ];

            if (empty($vapid['publicKey']) || empty($vapid['privateKey'])) {
                Log::warning('[WebPushService] VAPID keys not configured properly.');
                return;
            }

            $defaultOptions = config('webpush.default_options', [
                'TTL'     => 86400,
                'urgency' => 'high',
            ]);

            $clientOptions = config('webpush.client_options', [
                'timeout' => 15,
                'verify'  => false,
            ]);

            $timeout = $clientOptions['timeout'] ?? 15;

            $this->webPush = new WebPush(
                ['VAPID' => $vapid],
                $defaultOptions,
                $timeout,
                $clientOptions
            );

            // Automatically reuse connection
            $this->webPush->setAutomaticPadding(false);
        } catch (\Throwable $e) {
            Log::warning('[WebPushService] Failed to initialize WebPush client: ' . $e->getMessage());
            $this->webPush = null;
        }
    }

    /**
     * Send Web Push notification to all active devices of a given user.
     */
    public function sendToUser(User|int $user, array $payload): int
    {
        $userId = is_numeric($user) ? (int)$user : $user->id;
        $subscriptions = PushSubscription::where('user_id', $userId)->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        return $this->sendToSubscriptions($subscriptions, $payload);
    }

    /**
     * Send Web Push notification to multiple users.
     */
    public function sendToUsers(array|Collection $userIds, array $payload, ?string $contextKey = null): int
    {
        $ids = collect($userIds)->map(fn ($u) => is_numeric($u) ? (int) $u : $u->id)->filter(fn ($id) => $id > 0)->unique()->values()->all();

        if (empty($ids)) {
            return 0;
        }

        $subscriptions = PushSubscription::whereIn('user_id', $ids)->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $report = $this->sendToSubscriptionsWithReport($subscriptions, $payload);

        $dispatchedUserIds = $subscriptions
            ->whereIn('id', $report['sent_ids'])
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (!empty($dispatchedUserIds)) {
            if ($contextKey !== null && trim($contextKey) !== '') {
                $this->recordDomainPushDispatch($dispatchedUserIds, $contextKey);
            }

            $payloadData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $model = trim((string) ($payloadData['model'] ?? ''));
            $action = trim((string) ($payloadData['action'] ?? ''));
            $recordId = (int) ($payloadData['record_id'] ?? 0);

            if ($model !== '' && $model !== 'System' && $action !== 'test') {
                $this->recordModelDomainPushContext($dispatchedUserIds, $model, $action !== '' ? $action : 'updated', $recordId);
            }
        }

        return (int) $report['sent_count'];
    }

    /**
     * Send a Web Push notification for an application model change event.
     * Only eligible users (with module permission, excluding actor) are notified.
     */
    public function sendModelChangePush(
        string $model,
        string $action,
        int $recordId,
        string $actorName,
        ?int $actorId,
        string $permissionKey,
        array $recordData = []
    ): int {
        try {
            // Find all active users except actor
            $query = User::where('is_active', true);
            if ($actorId) {
                $query->where('id', '!=', $actorId);
            }
            $users = $query->with('role')->get();

            // Filter users with permission
            $eligibleUserIds = [];
            foreach ($users as $user) {
                if (!$permissionKey || $user->hasPermission($permissionKey)) {
                    $eligibleUserIds[] = $user->id;
                }
            }

            if (empty($eligibleUserIds)) {
                return 0;
            }

            // Build payload
            $payload = $this->buildModelPayload($model, $action, $recordId, $actorName, $recordData);

            $sent = $this->sendToUsers($eligibleUserIds, $payload);
            $this->recordModelDomainPushContext($eligibleUserIds, $model, $action, $recordId);

            return $sent;
        } catch (\Throwable $e) {
            Log::warning('[WebPushService] sendModelChangePush failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Build a strictly lock-screen-safe generic Web Push payload for an AI Change Intelligence alert.
     *
     * NEVER includes client/supplier names, monetary amounts, invoice/document numbers,
     * stock balances, phone/email, or raw field diffs.
     */
    public function buildGenericAiAlertPayload(AiProactiveAlert $alert, string $locale = 'en'): array
    {
        $strings = $this->resolveGenericAlertStrings($locale);
        $severity = strtolower(trim((string) $alert->severity));
        $isCritical = in_array($severity, ['critical', 'high'], true);
        $isWarning = in_array($severity, ['warning', 'medium'], true);

        $title = $isCritical
            ? $strings['titleCritical']
            : ($isWarning ? $strings['titleWarning'] : $strings['titleInfo']);

        $body = $isCritical
            ? $strings['bodyCritical']
            : ($isWarning ? $strings['bodyWarning'] : $strings['bodyInfo']);

        $alertUuid = (string) $alert->alert_uuid;
        $clickParam = trim((string) config('ai_proactive.web_push.click_through_param', 'ai_alert')) ?: 'ai_alert';

        return [
            'title' => $title,
            'body' => $body,
            'icon' => '/pwa-192x192.png',
            'badge' => '/favicon.ico',
            'tag' => "ai-alert-{$alertUuid}",
            'renotify' => true,
            'requireInteraction' => $severity === 'critical',
            'actions' => [
                [
                    'action' => 'open',
                    'title' => $strings['actionOpen'],
                ],
            ],
            'data' => [
                'type' => 'ai_change_alert',
                'alert_uuid' => $alertUuid,
                'severity' => $severity !== '' ? $severity : 'info',
                'url' => "/?{$clickParam}={$alertUuid}",
                'timestamp' => time() * 1000,
            ],
        ];
    }

    /**
     * Record a recent domain push notification for a set of users so Stage 6 AI Web Push
     * suppresses duplicate push notifications within the configured dedup window.
     *
     * @param array<int, int|string> $userIds
     */
    public function recordDomainPushDispatch(array $userIds, string $contextKey, ?int $ttlSeconds = null): void
    {
        $cleanKey = $this->normalizeDedupKey($contextKey);
        if ($cleanKey === '') {
            return;
        }

        $ids = collect($userIds)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($ids)) {
            return;
        }

        $ttl = max(1, $ttlSeconds ?? (int) config('ai_proactive.web_push.domain_dedup_window_seconds', 45));
        $expiresAt = now()->addSeconds($ttl);
        $nowTs = time();

        $keysToRecord = $this->expandContextKeys($cleanKey);

        foreach ($ids as $userId) {
            foreach ($keysToRecord as $keyVariant) {
                Cache::put($this->domainDedupCacheKey($userId, $keyVariant), $nowTs, $expiresAt);
            }
        }
    }

    /**
     * Record canonical model/table/record context keys for a domain WebPush dispatch.
     *
     * @param array<int, int|string> $userIds
     */
    public function recordModelDomainPushContext(
        array $userIds,
        string $model,
        string $action,
        int $recordId,
        ?int $ttlSeconds = null
    ): void {
        $cleanModel = trim($model);
        $cleanAction = strtolower(trim($action)) ?: 'updated';
        if ($cleanModel === '') {
            return;
        }

        $this->recordDomainPushDispatch($userIds, "{$cleanModel}:{$cleanAction}:{$recordId}", $ttlSeconds);
    }

    /**
     * Determine whether a domain service recently pushed a Web Push notification for this user & context.
     */
    public function wasRecentlyPushedByDomain(int $userId, string $contextKey, ?int $windowSeconds = null): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $cleanKey = $this->normalizeDedupKey($contextKey);
        if ($cleanKey === '') {
            return false;
        }

        $window = max(1, $windowSeconds ?? (int) config('ai_proactive.web_push.domain_dedup_window_seconds', 45));
        $nowTs = time();

        foreach ($this->expandContextKeys($cleanKey) as $keyVariant) {
            $ts = Cache::get($this->domainDedupCacheKey($userId, $keyVariant));
            if (is_numeric($ts) && ($nowTs - (int) $ts) <= $window) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check domain push deduplication for an AiProactiveAlert using both its dedup_key
     * and its table/operation/record context.
     */
    public function wasAlertRecentlyPushedByDomain(int $userId, AiProactiveAlert $alert, ?int $windowSeconds = null): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $metrics = is_array($alert->metrics) ? $alert->metrics : [];
        $dedupKey = trim((string) ($metrics['dedup_key'] ?? ''));
        if ($dedupKey !== '' && $this->wasRecentlyPushedByDomain($userId, $dedupKey, $windowSeconds)) {
            return true;
        }

        $tableName = strtolower(trim((string) ($metrics['table_name'] ?? '')));
        if ($tableName === '' && $alert->entity_type) {
            $tableName = $this->resolveTableFromModelOrAlias((string) $alert->entity_type);
        }
        if ($tableName === '') {
            return false;
        }

        $operation = strtolower(trim((string) ($metrics['operation'] ?? 'updated')));
        $mappedActions = match ($operation) {
            'soft_deleted', 'hard_deleted', 'deleted' => ['deleted', $operation],
            'created' => ['created'],
            default => [$operation, 'updated'],
        };

        $recordId = (int) ($metrics['record_id'] ?? $alert->entity_id ?? 0);
        $recordCount = (int) ($metrics['record_count'] ?? 1);

        foreach (array_unique($mappedActions) as $act) {
            if ($recordId > 0 && $this->wasRecentlyPushedByDomain($userId, "{$tableName}:{$act}:{$recordId}", $windowSeconds)) {
                return true;
            }
            if ($recordCount > 1 && $this->wasRecentlyPushedByDomain($userId, "bulk:{$tableName}:{$act}", $windowSeconds)) {
                return true;
            }
        }

        if ($recordId > 0 && $this->wasRecentlyPushedByDomain($userId, "{$tableName}:{$recordId}", $windowSeconds)) {
            return true;
        }

        if ($recordCount > 1 && $this->wasRecentlyPushedByDomain($userId, "bulk:{$tableName}", $windowSeconds)) {
            return true;
        }

        return false;
    }

    /**
     * Build rich, informative Web Push notification payload for a model event.
     */
    public function buildModelPayload(
        string $model,
        string $action,
        int $recordId,
        string $actorName,
        array $recordData
    ): array {
        if ($model === 'charge_reminder') {
            return $this->buildGenericChargeReminderPayload($recordId, $action);
        }

        $actionPast = match (strtolower($action)) {
            'created' => 'created',
            'updated' => 'updated',
            'deleted' => 'deleted',
            default   => $action,
        };

        if (!empty($recordData['is_bulk_summary'])) {
            $count = (int) ($recordData['updated_count'] ?? count($recordData['updated_ids'] ?? []));
            $bulkDetails = [];
            if (!empty($recordData['detail_updated_count'])) {
                $dUpd = (int) $recordData['detail_updated_count'];
                $bulkDetails[] = "{$dUpd} detail" . ($dUpd === 1 ? '' : 's') . ' updated';
            }
            if (!empty($recordData['detail_added_count'])) {
                $dAdd = (int) $recordData['detail_added_count'];
                $bulkDetails[] = "{$dAdd} detail" . ($dAdd === 1 ? '' : 's') . ' added';
            }
            if (!empty($recordData['changed_fields']) && is_array($recordData['changed_fields'])) {
                $shownFields = array_slice($recordData['changed_fields'], 0, 4);
                $suffix = count($recordData['changed_fields']) > 4 ? '…' : '';
                $bulkDetails[] = 'Fields: ' . implode(', ', $shownFields) . $suffix;
            }
            if (!empty($recordData['warehouse_touched'])) {
                $bulkDetails[] = 'Stock synced';
            }

            $bulkSuffix = !empty($bulkDetails) ? ' (' . implode(' • ', $bulkDetails) . ')' : '';
            $title = "Jupiter ERP • Bulk {$model} {$actionPast}";
            $body = "{$actorName} {$actionPast} {$count} {$model} record" . ($count === 1 ? '' : 's') . $bulkSuffix;
            $url = $this->determineTargetUrl($model, $recordId, $recordData);

            return [
                'title'    => $title,
                'body'     => $body,
                'icon'     => '/images/jupiter-logo.png',
                'badge'    => '/favicon.ico',
                'tag'      => "jupiter-bulk-{$model}-{$action}",
                'renotify' => true,
                'data'     => [
                    'model'                => $model,
                    'action'               => $action,
                    'record_id'            => $recordId,
                    'actor'                => $actorName,
                    'url'                  => $url,
                    'is_bulk_summary'      => true,
                    'updated_count'        => $count,
                    'detail_updated_count' => (int) ($recordData['detail_updated_count'] ?? 0),
                    'detail_added_count'   => (int) ($recordData['detail_added_count'] ?? 0),
                    'warehouse_touched'    => !empty($recordData['warehouse_touched']),
                    'timestamp'            => time() * 1000,
                ],
            ];
        }

        // Determine specific details
        $details = [];
        if (!empty($recordData['order_number'])) {
            $details[] = 'Ref: ' . $recordData['order_number'];
        } elseif (!empty($recordData['invoice_number'])) {
            $details[] = 'Ref: ' . $recordData['invoice_number'];
        } elseif (!empty($recordData['tracking'])) {
            $details[] = 'Ref: ' . $recordData['tracking'];
        } elseif (!empty($recordData['reception_tracking_number'])) {
            $val = is_array($recordData['reception_tracking_number'])
                ? implode(', ', $recordData['reception_tracking_number'])
                : $recordData['reception_tracking_number'];
            $details[] = 'Ref: ' . $val;
        } elseif (!empty($recordData['production_tracking_number'])) {
            $val = is_array($recordData['production_tracking_number'])
                ? implode(', ', $recordData['production_tracking_number'])
                : $recordData['production_tracking_number'];
            $details[] = 'Ref: ' . $val;
        } elseif (!empty($recordData['production_tracking_numbers'])) {
            $val = is_array($recordData['production_tracking_numbers'])
                ? implode(', ', $recordData['production_tracking_numbers'])
                : $recordData['production_tracking_numbers'];
            $details[] = 'Ref: ' . $val;
        } elseif (!empty($recordData['shipping_tracking_number'])) {
            $val = is_array($recordData['shipping_tracking_number'])
                ? implode(', ', $recordData['shipping_tracking_number'])
                : $recordData['shipping_tracking_number'];
            $details[] = 'Ref: ' . $val;
        } elseif (!empty($recordData['shipping_tracking_numbers'])) {
            $val = is_array($recordData['shipping_tracking_numbers'])
                ? implode(', ', $recordData['shipping_tracking_numbers'])
                : $recordData['shipping_tracking_numbers'];
            $details[] = 'Ref: ' . $val;
        } elseif (!empty($recordData['tracking_number'])) {
            $details[] = 'Ref: ' . $recordData['tracking_number'];
        } elseif (!empty($recordData['reference'])) {
            $details[] = 'Ref: ' . $recordData['reference'];
        }

        if (!empty($recordData['weight']) || !empty($recordData['total_weight'])) {
            $w = $recordData['weight'] ?? $recordData['total_weight'];
            $details[] = number_format((float)$w, 2) . ' kg';
        }

        $currency = $recordData['currency'] ?? 'MAD';
        if (isset($recordData['remaining_amount']) && (float)$recordData['remaining_amount'] > 0) {
            $details[] = number_format((float)$recordData['remaining_amount'], 2) . " {$currency}";
        } elseif (!empty($recordData['total_amount'])) {
            $details[] = number_format((float)$recordData['total_amount'], 2) . " {$currency}";
        } elseif (!empty($recordData['amount'])) {
            $details[] = number_format((float)$recordData['amount'], 2) . " {$currency}";
        } elseif (!empty($recordData['price']) || !empty($recordData['total_price'])) {
            $p = $recordData['price'] ?? $recordData['total_price'];
            $details[] = number_format((float)$p, 2) . " {$currency}";
        }

        if (!empty($recordData['payment_type'])) {
            $details[] = ucwords(str_replace('_', ' ', (string) $recordData['payment_type']));
        }

        if (!empty($recordData['supplier'])) {
            $supName = is_array($recordData['supplier']) ? ($recordData['supplier']['name'] ?? '') : $recordData['supplier'];
            if ($supName !== '') {
                $details[] = 'Supplier: ' . $supName;
            }
        } elseif (!empty($recordData['client'])) {
            $cliName = is_array($recordData['client']) ? ($recordData['client']['name'] ?? '') : $recordData['client'];
            if ($cliName !== '') {
                $details[] = 'Client: ' . $cliName;
            }
        } elseif (!empty($recordData['partner_name'])) {
            $details[] = $recordData['partner_name'];
        }

        if (!empty($recordData['category'])) {
            $details[] = $recordData['category'];
        }

        $detailStr = !empty($details) ? ' (' . implode(' • ', $details) . ')' : '';

        if ($model === 'SupplierInvoiceDue' || $model === 'ClientInvoiceDue') {
            $daysOverdue = (int) ($recordData['days_overdue'] ?? 0);
            $statusLabel = $daysOverdue > 0 ? "Overdue +{$daysOverdue}d" : 'Due Today';
            $kindLabel = $model === 'SupplierInvoiceDue' ? 'Supplier Invoice Due' : 'Client Invoice Due';
            $title = "Jupiter ERP • {$kindLabel} ({$statusLabel})";
            $body  = "Settlement required{$detailStr}";
        } elseif ($model === 'RapportANouveau') {
            $modeRaw = $recordData['mode'] ?? 'automatic';
            $modeTag = $recordData['label'] ?? ($modeRaw === 'manual' ? 'Manuel' : 'Automatique');
            $partnerTypeLabel = ($recordData['partner_type'] ?? 'supplier') === 'client' ? 'Client' : 'Supplier';
            $yearLabel = !empty($recordData['year']) ? (' ' . $recordData['year']) : '';
            $title = "Jupiter ERP • Chef Accounting: Rapport à Nouveau ({$modeTag})";
            if (!empty($recordData['is_bulk_summary'])) {
                $cnt = (int) ($recordData['updated_count'] ?? 0);
                $body = "{$actorName} recalculated {$cnt} {$partnerTypeLabel} entries for{$yearLabel} [{$modeTag}]";
            } else {
                $effAmt = isset($recordData['effective_amount'])
                    ? (' • ' . number_format((float) $recordData['effective_amount'], 2) . " {$currency}")
                    : '';
                $pName = $recordData['partner_name'] ?? "{$partnerTypeLabel}";
                $body = "{$actorName} set {$pName}{$yearLabel} to {$modeTag}{$effAmt}";
            }
        } else {
            $title = "Jupiter ERP • {$model} {$actionPast}";
            $body  = "{$actorName} {$actionPast} a {$model} record{$detailStr}";
        }

        // Determine front-end navigation URL
        $url = $this->determineTargetUrl($model, $recordId, $recordData);

        return [
            'title'   => $title,
            'body'    => $body,
            'icon'    => '/images/jupiter-logo.png',
            'badge'   => '/favicon.ico',
            'tag'     => "jupiter-{$model}-{$recordId}",
            'renotify'=> true,
            'data'    => [
                'model'     => $model,
                'action'    => $action,
                'record_id' => $recordId,
                'actor'     => $actorName,
                'url'       => $url,
                'timestamp' => time() * 1000,
            ],
        ];
    }

    /**
     * Map model to application frontend route URL.
     */
    protected function determineTargetUrl(string $model, int $recordId, array $recordData = []): string
    {
        if (!empty($recordData['is_bulk_summary']) || $recordId <= 0) {
            return match ($model) {
                'Charge'            => '/charges/list_charge',
                'charge_reminder'   => '/charges/list_charge?tab=reminders',
                'Production'        => '/production/list',
                'Shipping'          => '/shippings/list_shipping',
                'Inventory'         => '/inventory/list',
                'WarehouseTransfer' => '/warehouse-transfers/list',
                'WarehouseBalance'  => '/warehouses',
                default             => match ($model) {
                    'SupplierInvoice', 'SupplierInvoiceDue' => '/list_supplier_invoice',
                    'SupplierPayment' => '/supplier_invoice/supplier_settlement',
                    'SupplierPaymentOrder' => '/supplier_invoice/payment_orders',
                    'ClientInvoice', 'ClientInvoiceDue' => '/list_client_invoice',
                    'ClientPayment' => '/client_invoice/client_settlement',
                    'StorageInvoice' => '/storage_invoices',
                    'OrderTransfer' => '/order_transfers_page',
                    'FortnightActivity' => '/fortnight_management',
                    'CostConfiguration' => '/cost_configuration_management',
                    'RapportANouveau'   => $this->rapportANouveauTargetUrl($recordData),
                    'SparePart'         => '/spare-parts',
                    'SparePartCategory' => '/spare-parts',
                    'SparePartMovement' => '/spare-parts',
                    default => '/',
                },
            };
        }

        return match ($model) {
            'Charge'            => "/view_charge/{$recordId}",
            'charge_reminder'   => "/charges/view_charge/{$recordId}",
            'Production'        => "/view_production/{$recordId}",
            'Shipping'          => "/view_shipping/{$recordId}",
            'Inventory'         => "/edit_inventory/{$recordId}",
            'WarehouseTransfer' => "/edit_warehouse_transfer/{$recordId}",
            'SupplierInvoice'      => "/list_supplier_invoice",
            'SupplierInvoiceDue'   => "/list_supplier_invoice",
            'SupplierPayment'      => "/supplier_invoice/supplier_settlement",
            'SupplierPaymentOrder' => "/supplier_invoice/payment_orders",
            'ClientInvoice'        => "/list_client_invoice",
            'ClientInvoiceDue'     => "/list_client_invoice",
            'ClientPayment'        => "/client_invoice/client_settlement",
            'StorageInvoice'    => "/storage_invoices",
            'OrderTransfer'     => "/order_transfers_page",
            'FortnightActivity' => "/fortnight_management",
            'CostConfiguration' => "/cost_configuration_management",
            'RapportANouveau'   => $this->rapportANouveauTargetUrl($recordData),
            'SparePart'         => '/spare-parts',
            'SparePartCategory' => '/spare-parts',
            'SparePartMovement' => '/spare-parts',
            default             => "/",
        };
    }

    protected function rapportANouveauTargetUrl(array $recordData = []): string
    {
        $base = ($recordData['partner_type'] ?? 'supplier') === 'client'
            ? '/client_invoice/list_client_invoice'
            : '/supplier_invoice/list_supplier_invoice';
        $params = ['tab' => 'rapport_a_nouveau'];
        if (!empty($recordData['year'])) {
            $params['year'] = (int) $recordData['year'];
        }
        return $base . '?' . http_build_query($params);
    }

    /**
     * Send payload to a collection of PushSubscription models and purge invalid ones.
     */
    protected function sendToSubscriptions(Collection $subscriptions, array $payload): int
    {
        $report = $this->sendToSubscriptionsWithReport($subscriptions, $payload);

        return (int) $report['sent_count'];
    }

    /**
     * Send payload to a collection of PushSubscription models, purge expired ones (404/410),
     * and return a detailed per-subscription delivery report.
     *
     * @return array{
     *   sent_ids: array<int, int>,
     *   failed: array<int, array<string, mixed>>,
     *   expired_ids: array<int, int>,
     *   sent_count: int,
     *   failed_count: int
     * }
     */
    public function sendToSubscriptionsWithReport(Collection $subscriptions, array $payload): array
    {
        $sentIds = [];
        $failed = [];
        $expiredIds = [];

        if ($subscriptions->isEmpty()) {
            return [
                'sent_ids' => [],
                'failed' => [],
                'expired_ids' => [],
                'sent_count' => 0,
                'failed_count' => 0,
            ];
        }

        if (!$this->webPush) {
            $this->initWebPush();
            if (!$this->webPush) {
                Log::warning('[WebPushService] WebPush client not available.');
                foreach ($subscriptions as $subModel) {
                    $failed[] = [
                        'subscription_id' => (int) $subModel->id,
                        'endpoint_hint' => $this->maskEndpoint((string) $subModel->endpoint),
                        'status_code' => null,
                        'expired' => false,
                        'reason' => 'WebPush client not available.',
                    ];
                }

                return [
                    'sent_ids' => [],
                    'failed' => $failed,
                    'expired_ids' => [],
                    'sent_count' => 0,
                    'failed_count' => count($failed),
                ];
            }
        }

        $payloadJson = json_encode($payload);
        $queuedCount = 0;
        $endpointToSubId = [];

        /** @var PushSubscription $subModel */
        foreach ($subscriptions as $subModel) {
            try {
                $sub = $subModel->toWebPushSubscription();
                $this->webPush->queueNotification($sub, $payloadJson);
                $endpointToSubId[(string) $subModel->endpoint] = (int) $subModel->id;
                $queuedCount++;
            } catch (\Throwable $e) {
                Log::warning("[WebPushService] Invalid subscription ID {$subModel->id}: " . $e->getMessage());
                $failed[] = [
                    'subscription_id' => (int) $subModel->id,
                    'endpoint_hint' => $this->maskEndpoint((string) $subModel->endpoint),
                    'status_code' => null,
                    'expired' => false,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        if ($queuedCount === 0) {
            return [
                'sent_ids' => [],
                'failed' => $failed,
                'expired_ids' => [],
                'sent_count' => 0,
                'failed_count' => count($failed),
            ];
        }

        try {
            foreach ($this->webPush->flush() as $report) {
                $endpoint = $report->getRequest()->getUri()->__toString();
                $subId = $endpointToSubId[$endpoint] ?? ($subscriptions->firstWhere('endpoint', $endpoint)?->id);

                if ($report->isSuccess()) {
                    if ($subId !== null) {
                        $sentIds[] = (int) $subId;
                    }
                } else {
                    $reason = (string) $report->getReason();
                    $statusCode = null;
                    if (method_exists($report, 'getResponse') && $report->getResponse() !== null) {
                        $statusCode = (int) $report->getResponse()->getStatusCode();
                    }
                    $isExpired = $report->isSubscriptionExpired() || in_array($statusCode, [404, 410], true);

                    Log::info("[WebPushService] Push failed for endpoint: {$endpoint}. Reason: {$reason}");

                    if ($isExpired && $subId !== null) {
                        $expiredIds[] = (int) $subId;
                    }

                    $failed[] = [
                        'subscription_id' => $subId !== null ? (int) $subId : null,
                        'endpoint_hint' => $this->maskEndpoint($endpoint),
                        'status_code' => $statusCode,
                        'expired' => $isExpired,
                        'reason' => $reason,
                    ];
                }
            }

            $expiredIds = array_values(array_unique($expiredIds));
            if (!empty($expiredIds)) {
                PushSubscription::whereIn('id', $expiredIds)->delete();
                Log::info('[WebPushService] Purged ' . count($expiredIds) . ' expired push subscriptions.');
            }
        } catch (\Throwable $e) {
            Log::warning('[WebPushService] Flush error: ' . $e->getMessage());
            $failed[] = [
                'subscription_id' => null,
                'endpoint_hint' => null,
                'status_code' => null,
                'expired' => false,
                'reason' => $e->getMessage(),
            ];
        }

        $sentIds = array_values(array_unique($sentIds));

        return [
            'sent_ids' => $sentIds,
            'failed' => $failed,
            'expired_ids' => $expiredIds,
            'sent_count' => count($sentIds),
            'failed_count' => count($failed),
        ];
    }

    /**
     * Load lock-screen-safe generic alert strings for the requested locale with EN fallback.
     *
     * @return array<string, string>
     */
    protected function resolveGenericAlertStrings(string $locale): array
    {
        $cleanLocale = strtolower(trim($locale));
        if (!in_array($cleanLocale, ['en', 'fr', 'es'], true)) {
            $cleanLocale = 'en';
        }

        $fallback = self::GENERIC_FALLBACK_TRANSLATIONS[$cleanLocale] ?? self::GENERIC_FALLBACK_TRANSLATIONS['en'];

        if (isset(self::$genericTranslationCache[$cleanLocale])) {
            return self::$genericTranslationCache[$cleanLocale];
        }

        $loaded = [];
        try {
            $path = base_path("locals/{$cleanLocale}.json");
            if (is_file($path)) {
                $decoded = json_decode((string) file_get_contents($path), true);
                if (is_array($decoded) && is_array($decoded['webPush']['generic'] ?? null)) {
                    $loaded = $decoded['webPush']['generic'];
                }
            }
        } catch (\Throwable) {
            $loaded = [];
        }

        $resolved = [];
        foreach ($fallback as $key => $defaultVal) {
            $val = isset($loaded[$key]) && is_string($loaded[$key]) && trim($loaded[$key]) !== ''
                ? trim($loaded[$key])
                : $defaultVal;
            $resolved[$key] = $val;
        }

        self::$genericTranslationCache[$cleanLocale] = $resolved;

        return $resolved;
    }

    protected function domainDedupCacheKey(int $userId, string $contextKey): string
    {
        return 'ai_webpush:domain_dedup:' . $userId . ':' . sha1($contextKey);
    }

    protected function normalizeDedupKey(string $contextKey): string
    {
        return strtolower(trim($contextKey));
    }

    /**
     * Expand a context key (e.g. "Charge:created:42" or "SupplierInvoiceDue:created:12")
     * into canonical model/table/record dedup keys so domain callers and Stage 6 alerts align.
     *
     * @return array<int, string>
     */
    protected function expandContextKeys(string $cleanKey): array
    {
        $keys = [$cleanKey];
        $parts = explode(':', $cleanKey);

        if (count($parts) === 3) {
            [$head, $action, $recordIdRaw] = $parts;
            $table = $this->resolveTableFromModelOrAlias($head);
            $recordId = is_numeric($recordIdRaw) ? (int) $recordIdRaw : null;

            if ($table !== '') {
                if ($recordId === 0) {
                    $keys[] = "bulk:{$table}:{$action}";
                    $keys[] = "bulk:{$table}";
                    $keys[] = "bulk:{$head}:{$action}";
                } elseif ($recordId !== null && $recordId > 0) {
                    $keys[] = "{$table}:{$action}:{$recordId}";
                    $keys[] = "{$table}:{$recordId}";
                    $keys[] = "{$head}:{$recordId}";
                }
            }
        }

        return array_values(array_unique(array_filter($keys)));
    }

    protected function resolveTableFromModelOrAlias(string $name): string
    {
        $clean = strtolower(trim($name));
        if ($clean === '') {
            return '';
        }

        $aliases = [
            'supplierinvoicedue' => 'supplier_invoices',
            'clientinvoicedue' => 'client_invoices',
            'aitriggeralert' => 'ai_triggers',
        ];
        if (isset($aliases[$clean])) {
            return $aliases[$clean];
        }

        try {
            return app(AiChangeModuleRegistry::class)->normalizeTableName($name);
        } catch (\Throwable) {
            return $clean;
        }
    }

    /**
     * Build a strictly lock-screen-safe generic Web Push payload for Stage 8A Charge Reminders.
     *
     * NEVER includes charge names, tracking numbers, amounts, weights, thresholds, or partner info.
     */
    public function buildGenericChargeReminderPayload(int $recordId, string $action = 'threshold_reached'): array
    {
        $url = $recordId > 0
            ? "/charges/view_charge/{$recordId}"
            : '/charges/list_charge?tab=reminders';

        return [
            'title' => 'Jupiter ERP • Charge Reminder',
            'body' => 'A monitored charge threshold has been reached. Open Jupiter ERP to review.',
            'icon' => '/pwa-192x192.png',
            'badge' => '/favicon.ico',
            'tag' => 'jupiter-charge-reminder-' . sha1((string) $recordId),
            'renotify' => true,
            'data' => [
                'type' => 'charge_reminder',
                'model' => 'charge_reminder',
                'action' => $action !== '' ? $action : 'threshold_reached',
                'record_id' => $recordId,
                'url' => $url,
                'timestamp' => time() * 1000,
            ],
        ];
    }

    protected function maskEndpoint(string $endpoint): ?string
    {
        $trimmed = trim($endpoint);
        if ($trimmed === '') {
            return null;
        }

        $host = parse_url($trimmed, PHP_URL_HOST) ?: 'push-endpoint';
        $tail = strlen($trimmed) > 8 ? substr($trimmed, -8) : $trimmed;

        return "{$host}…{$tail}";
    }
}
