import { defineStore } from 'pinia';
import { initSocket, disconnectSocket } from '@/echo.js';
import mitt from '@/plugins/mitt.js';
import i18n from '@/plugins/i18n';
import { isChefAccountingUser } from '@/utils/chefAccounting.js';
import { extractWsPayload, normalizeYmd, patchUnscopedList } from '@/utils/wsTablePatch.js';

const MODULE_PRIVATE_CHANNELS = [
    { channel: 'charges', permission: 'charges.view' },
    { channel: 'productions', permission: 'production.view' },
    { channel: 'shippings', permission: 'shippings.view' },
    { channel: 'warehouses', permission: 'warehouses.view' },
    { channel: 'spare-parts', permission: 'spare_parts.view' },
    { channel: 'workforce', permission: 'workforce.view' },
];

const WS_DEDUP_TTL_MS = 10000;
const _recentWsEvents = new Map();
const AI_SILENT_WS_MODELS = new Set([
    'AiTrigger',
    'AiProactiveAlert',
    'AiProactiveAlertState',
    'AiProactiveReport',
    'AiMutationProposal',
    'AiDataEntryBatch',
    'AiBusinessRule',
    'AiBusinessKnowledgeNote',
]);

const BOOTSTRAP_REFERENCE_MODELS = new Set([
    'FishType',
    'FishTypePrice',
    'FishFamily',
    'FishProcessType',
    'PackageType',
    'PackageTypePrice',
    'GuanoType',
    'GuanoTypePrice',
    'ChargeCategory',
    'ProductionCategory',
    'ShippingCategory',
    'DetailChargeCategory',
    'DetailProductionCategory',
    'DetailShippingCategory',
    'DetailInventoryCategory',
    'WarehouseTransferCategory',
    'WarehouseCategory',
    'Fishery',
    'Origin',
    'Ship',
    'Truck',
    'Formula',
    'QualityParameter',
    'QualityTemplate',
    'QualitySetting',
]);

function pruneDedupCache(now = Date.now()) {
    if (_recentWsEvents.size > 250) {
        for (const [k, ts] of _recentWsEvents.entries()) {
            if ((now - ts) >= WS_DEDUP_TTL_MS) {
                _recentWsEvents.delete(k);
            }
        }
    }
}

function buildAiSyncDedupKey(data) {
    if (!data || typeof data !== 'object') return '';
    const rd = (data.record_data && typeof data.record_data === 'object') ? data.record_data : {};
    const batchUuid = String(rd.batch_uuid || data.batch_uuid || '').trim();
    const proposalUuid = String(rd.proposal_uuid || data.proposal_uuid || '').trim();
    if (!batchUuid && !proposalUuid) return '';
    const model = String(data.model || '').split(/[\\/]/).pop();
    if (!model || AI_SILENT_WS_MODELS.has(model)) return '';
    const actionLower = String(data.action || '').toLowerCase();
    const stage = (
        actionLower === 'deleted' ||
        Number(rd.rolled_back_count || 0) > 0 ||
        String(rd.operation || '').toLowerCase() === 'rollback'
    )
        ? 'rollback'
        : 'apply';
    const recordId = Number(data.record_id ?? rd.id ?? 0) || 0;
    const progressSig = batchUuid
        ? (stage === 'rollback'
            ? `rb:${Number(rd.rolled_back_count || 0)}`
            : `${Number(rd.inserted_count || 0)}:${Number(rd.updated_count || 0)}:${Number(rd.rolled_back_count || 0)}`)
        : '';
    const scopeKey = batchUuid ? `batch:${batchUuid}` : `proposal:${proposalUuid}`;
    return `ai-sync|${model}|${scopeKey}|${stage}|${recordId}|${progressSig}`;
}

function buildWsDedupKey(data) {
    const rd = (data.record_data && typeof data.record_data === 'object') ? data.record_data : {};
    const updatedIds = Array.isArray(rd.updated_ids) ? rd.updated_ids.join(',') : '';
    const bulkKind = (rd.is_bulk_summary || data.is_bulk_summary)
        ? 'bulk-summary'
        : ((rd._is_bulk_part || data._is_bulk_part) ? 'bulk-part' : 'single');
    const changedFields = Array.isArray(rd.changed_fields) ? rd.changed_fields.join(',') : '';
    const sourceRef = String(rd.batch_uuid || data.batch_uuid || rd.proposal_uuid || data.proposal_uuid || '').trim();
    return [
        data.model || '',
        data.action || '',
        data.record_id ?? '',
        data.actor_id ?? '',
        data.timestamp || '',
        bulkKind,
        updatedIds,
        changedFields,
        sourceRef,
    ].join('|');
}

function isDuplicateWsEvent(data) {
    if (!data || data._local) return false;
    const now = Date.now();
    const ttl = data.timestamp ? WS_DEDUP_TTL_MS : 1500;
    const key = buildWsDedupKey(data);
    const prev = _recentWsEvents.get(key);
    if (prev && (now - prev) < ttl) {
        return true;
    }

    const aiKey = buildAiSyncDedupKey(data);
    if (aiKey) {
        const aiPrev = _recentWsEvents.get(aiKey);
        if (aiPrev && (now - aiPrev) < WS_DEDUP_TTL_MS) {
            _recentWsEvents.set(key, now);
            return true;
        }
        _recentWsEvents.set(aiKey, now);
    }

    _recentWsEvents.set(key, now);
    pruneDedupCache(now);
    return false;
}

const ACCOUNTING_FEC_WS_MODELS = new Set([
    'AccountingEntry',
    'AccountingAccount',
    'AccountingAccountMapping',
    'AccountingFecSetting',
    'AccountingFecExport',
]);

const MODEL_HEX_COLOR_MAP = Object.freeze({
    Charge: '#42A5F5',
    ChargeCategory: '#42A5F5',
    DetailChargeCategory: '#42A5F5',
    Production: '#00897B',
    ProductionCategory: '#00897B',
    DetailProductionCategory: '#00897B',
    DetailProductionPackage: '#00897B',
    Shipping: '#4643a0',
    ShippingCategory: '#4643a0',
    DetailShippingCategory: '#4643a0',
    FortnightActivity: '#42A5F5',
    FortnightSetting: '#42A5F5',
    Workforce: '#42A5F5',
    Team: '#42A5F5',
    Corporal: '#42A5F5',
    Section: '#42A5F5',
    WorkforceMovement: '#42A5F5',
    SupplierInvoice: '#E65100',
    SupplierPayment: '#E65100',
    SupplierPaymentOrder: '#E65100',
    ClientInvoice: '#00838F',
    ClientPayment: '#00838F',
    Warehouse: '#a21ee5',
    WarehouseCategory: '#a21ee5',
    WarehouseBalance: '#a21ee5',
    Inventory: '#6D4C41',
    DetailInventoryCategory: '#6D4C41',
    WarehouseTransfer: '#F9A825',
    WarehouseTransferCategory: '#F9A825',
    GuanoType: '#388E3C',
    GuanoTypePrice: '#388E3C',
    FishTypePrice: '#1565C0',
    PackageType: '#546E7A',
    PackageTypePrice: '#546E7A',
    PackageSecondaryConfig: '#546E7A',
    SparePart: '#2563EB',
    SparePartCategory: '#2563EB',
    SparePartMovement: '#2563EB',
    QualityControl: '#0E7490',
    QualityParameter: '#0E7490',
    QualityTemplate: '#0E7490',
    QualitySetting: '#0E7490',
    AiTrigger: '#42A5F5',
    AiTriggerAlert: '#42A5F5',
    AiBusinessRule: '#42A5F5',
    AiBusinessKnowledgeNote: '#42A5F5',
});

function hasExplicitWsRolePermission(auth, permissionKey) {
    if (!auth?.user || auth.user.is_active === false) return false;
    if (!permissionKey) return true;
    const perms = Array.isArray(auth.user?.role?.permissions) ? auth.user.role.permissions : [];
    return perms.includes(permissionKey);
}

function formatBulkSummarySnackbar(data) {
    const rd = (data.record_data && typeof data.record_data === 'object') ? data.record_data : {};
    const t = (key, params) => {
        try {
            if (i18n?.global?.t) {
                const res = i18n.global.t(key, params);
                if (res && res !== key) return res;
            }
        } catch {
            // ignore i18n lookup failure
        }
        return key;
    };
    const actor = data.user_name || t('system');
    const moduleKeyMap = {
        Charge: 'charges',
        Production: 'productions',
        Shipping: 'shippings',
        FortnightActivity: 'fortnight_activities',
        Workforce: 'workforces',
        Team: 'teams',
        Corporal: 'corporals',
        Section: 'sections',
        WorkforceMovement: 'workforce_movements',
        SparePart: 'spare_parts',
        SparePartCategory: 'spare_part_categories_title',
        SparePartMovement: 'spare_parts_movements_journal',
        Warehouse: 'warehouses',
        WarehouseCategory: 'warehouse_categories',
        FishType: 'fish_types',
        FishTypePrice: 'fish_price_modal_title',
        FishFamily: 'fish_families',
        FishProcessType: 'fish_process_types',
        PackageType: 'package_types',
        PackageTypePrice: 'pkg_price_modal_title',
        PackageSecondaryConfig: 'secondary_packaging_config',
        GuanoType: 'guano_types',
        GuanoTypePrice: 'guano_price_modal_title',
        ChargeCategory: 'charge_categories',
        ProductionCategory: 'production_categories',
        ShippingCategory: 'shipping_categories',
        DetailChargeCategory: 'detail_charge_categories',
        DetailProductionCategory: 'detail_production_categories',
        DetailProductionPackage: 'detail_package_section_title',
        DetailShippingCategory: 'detail_shipping_categories',
        DetailInventoryCategory: 'detail_inventory_categories',
        WarehouseTransferCategory: 'warehouse_transfer_categories',
        Fishery: 'fisheries',
        Origin: 'origins',
        Ship: 'ships',
        Truck: 'trucks',
        Client: 'clients',
        Supplier: 'suppliers',
        BankName: 'bank_names',
        Inventory: 'inventories',
        WarehouseTransfer: 'warehouse_transfers',
        SupplierInvoice: 'supplier_invoices',
        ClientInvoice: 'client_invoices',
        SupplierPayment: 'supplier_payments',
        ClientPayment: 'client_payments',
        QualityControl: 'quality_control',
        QualityParameter: 'qm_tab_parameters',
        QualityTemplate: 'qm_tab_templates',
        QualitySetting: 'qm_tab_policy',
    };
    const rawModel = String(data.model || 'record');
    const mappedKey = moduleKeyMap[rawModel];
    const moduleLabel = mappedKey ? t(mappedKey) : rawModel;

    const insertedCount = Number(rd.inserted_count ?? 0);
    const updatedCount = Number(rd.updated_count ?? (Array.isArray(rd.updated_ids) ? rd.updated_ids.length : 0));
    const deletedCount = Number(rd.deleted_count ?? 0);
    const rolledBackCount = Number(rd.rolled_back_count ?? 0);
    const affectedCount = Number(
        rd.affected_count ?? (insertedCount + updatedCount + deletedCount + rolledBackCount)
    );
    const detailUpdated = Number(rd.detail_updated_count ?? 0);
    const detailAdded = Number(rd.detail_added_count ?? 0);
    const isAiSource = rd.source === 'ai_data_entry' || rd.source === 'ai_mutation' || Boolean(rd.ai_mutation);

    const parts = [];
    if (rolledBackCount > 0) {
        parts.push(t('bulk_ws_summary_rolled_back', { count: rolledBackCount, module: moduleLabel }));
    } else if (insertedCount > 0 && updatedCount > 0) {
        parts.push(t('bulk_ws_summary_created', { count: insertedCount, module: moduleLabel }));
        parts.push(t('bulk_ws_summary_updated_count', { count: updatedCount }));
    } else if (insertedCount > 0) {
        parts.push(t('bulk_ws_summary_created', { count: insertedCount, module: moduleLabel }));
    } else if (deletedCount > 0) {
        parts.push(t('bulk_ws_summary_deleted', { count: deletedCount, module: moduleLabel }));
    } else if (updatedCount > 0) {
        parts.push(t('bulk_ws_summary_records', { count: updatedCount, module: moduleLabel }));
    } else if (affectedCount > 0) {
        parts.push(t('bulk_ws_summary_synced', { count: affectedCount, module: moduleLabel }));
    } else {
        parts.push(t('bulk_ws_summary_module_synced', { module: moduleLabel }));
    }

    if (detailUpdated > 0) parts.push(t('bulk_ws_summary_details_updated', { count: detailUpdated }));
    if (detailAdded > 0) parts.push(t('bulk_ws_summary_details_added', { count: detailAdded }));
    if (rd.warehouse_touched) parts.push(t('bulk_warehouse_synced'));

    const prefix = isAiSource ? `${t('ai_ws_summary_prefix')} • ` : '';
    return `${prefix}${actor}: ${parts.join(' • ')}`;
}

// Import all stores that can be updated via WebSocket
import { useAuth } from '@/stores/Auth';
import { useSupplier } from '@/stores/Supplier';
import { useShip } from '@/stores/Ship';
import { useClient } from '@/stores/Client';
import { useTruck } from '@/stores/Truck';
import { useFishType } from '@/stores/FishType';
import { useFishFamily } from '@/stores/FishFamily';
import { useFishProcessType } from '@/stores/FishProcessType';
import { usePackageType } from '@/stores/PackageType';
import { useGuanoType } from '@/stores/GuanoType';
import { useFishery } from '@/stores/Fishery';
import { useOrigin } from '@/stores/Origin';
import { useWarehouse } from '@/stores/Warehouse';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { useShippingCategory } from '@/stores/ShippingCategory';
import { useDetailChargeCategory } from '@/stores/DetailChargeCategory';
import { useDetailProductionCategory } from '@/stores/DetailProductionCategory';
import { useDetailShippingCategory } from '@/stores/DetailShippingCategory';
import { useFormula } from '@/stores/Formula';
import { useCorporal } from '@/stores/Corporal';
import { useSection } from '@/stores/Section';
import { useWorkforce } from '@/stores/Workforce';
import { useTeam } from '@/stores/Team';
import { useDetailInventoryCategory } from '@/stores/DetailInventoryCategory';
import { useWarehouseTransferCategory } from '@/stores/WarehouseTransferCategory';
import { useBankName } from '@/stores/BankName';
import { useCompanySettings } from '@/stores/CompanySettings';
import { useFortnightSetting } from '@/stores/FortnightSetting';
import { useCustomChart } from '@/stores/CustomChart';
import { useStaticCharge } from '@/stores/StaticCharge';
import { useNotificationCenter } from '@/stores/NotificationCenter';
import { useNotification } from '@/stores/Notification';
import { useWorkforceMovement } from '@/stores/WorkforceMovement';
import { useWebPush } from '@/stores/WebPush';
import { useRecordIssues } from '@/stores/RecordIssues';
import { useSupplierPaymentOrder } from '@/stores/SupplierPaymentOrder';
import { useSupplierInvoice } from '@/stores/SupplierInvoice';
import { useClientInvoice } from '@/stores/ClientInvoice';
import { useSupplierPayment } from '@/stores/SupplierPayment';
import { useClientPayment } from '@/stores/ClientPayment';
import { useDueInvoices } from '@/stores/DueInvoices';
import { useSparePart } from '@/stores/SparePart';
import { useQualityControl } from '@/stores/QualityControl';
import { useAccountingFec, ACCOUNTING_FEC_SOURCE_MODELS } from '@/stores/AccountingFec';

export const useOnlineUsers = defineStore('OnlineUsers', {
    state: () => ({
        users: [],
        snackbar: {
            show: false,
            text: '',
            color: 'success',
        },
        _presenceChannel: null,
        _modelChannel: null,
        _privateChannels: {},
        _connected: false,
    }),
    getters: {
        /** Other online users (excludes the authenticated user) */
        otherUsers(state) {
            const auth = useAuth();
            const authId = auth.user?.id;
            return authId ? state.users.filter(u => Number(u.id) !== Number(authId)) : state.users;
        },
        onlineCount() { return this.otherUsers.length; },
        isConnected: (state) => state._connected,
    },
    actions: {
        connect() {
            if (this._connected) return;

            try {
                initSocket();
            } catch (e) {
                console.warn('[WebSocket] Failed to init socket:', e);
                return;
            }

            if (!window.Echo) {
                console.warn('[WebSocket] Echo not available');
                return;
            }

            this._presenceChannel = window.Echo.join('online-users')
                .here((users) => {
                    this.users = users;
                })
                .joining((user) => {
                    if (!this.users.find(u => Number(u.id) === Number(user.id))) {
                        this.users.push(user);
                    }
                    this.showSnackbar(`${user.name} connected`, 'success');
                })
                .leaving((user) => {
                    this.users = this.users.filter(u => Number(u.id) !== Number(user.id));
                    this.showSnackbar(`${user.name} disconnected`, 'warning');
                })
                .error((error) => {
                    console.error('[WebSocket] Presence channel error:', error);
                });

            this._modelChannel = window.Echo.private('model-changes')
                .listen('.model.changed', (data) => {
                    this.handleModelChange(data);
                });
            if (typeof this._modelChannel?.error === 'function') {
                this._modelChannel.error((err) => {
                    console.warn('[WebSocket] Private channel "model-changes" error:', err);
                });
            }

            this._subscribeAuthorizedChannels();
            this._connected = true;
        },

        _subscribeAuthorizedChannels() {
            if (!window.Echo) return;
            const auth = useAuth();
            const targets = [];

            if (auth.user?.id) {
                targets.push(`App.Models.User.${auth.user.id}`);
            }
            for (const entry of MODULE_PRIVATE_CHANNELS) {
                if (typeof auth.hasPermission === 'function' && auth.hasPermission(entry.permission)) {
                    targets.push(entry.channel);
                }
            }
            if (isChefAccountingUser(auth) || auth.hasPermission?.('supplier_invoices.view') || auth.hasPermission?.('client_invoices.view')) {
                targets.push('accounting');
            }
            if (hasExplicitWsRolePermission(auth, 'accounting.fec.view')) {
                targets.push('accounting-fec');
            }
            if (hasExplicitWsRolePermission(auth, 'ai.business_knowledge.view')) {
                targets.push('ai-business-knowledge');
            } else if (this._privateChannels['ai-business-knowledge']) {
                try {
                    window.Echo.leave('ai-business-knowledge');
                } catch (_) {
                    // ignore
                }
                delete this._privateChannels['ai-business-knowledge'];
            }
            if (isChefAccountingUser(auth) || auth.hasPermission?.('supplier_invoices.view') || auth.hasPermission?.('supplier_invoices.settlement')) {
                targets.push('supplier-invoices');
            }
            if (isChefAccountingUser(auth) || auth.hasPermission?.('client_invoices.view') || auth.hasPermission?.('client_invoices.settlement')) {
                targets.push('client-invoices');
            }
            if (auth.hasPermission?.('quality_control.view') || auth.hasPermission?.('production.view')) {
                targets.push('quality-control');
            }

            for (const channelName of targets) {
                if (this._privateChannels[channelName]) continue;
                try {
                    const ch = window.Echo.private(channelName)
                        .listen('.model.changed', (data) => {
                            this.handleModelChange(data);
                        });
                    if (typeof ch.error === 'function') {
                        ch.error((err) => {
                            console.warn(`[WebSocket] Private channel "${channelName}" error:`, err);
                        });
                    }
                    this._privateChannels[channelName] = ch;
                } catch (e) {
                    console.warn(`[WebSocket] Failed to subscribe private channel "${channelName}":`, e);
                }
            }
        },

        _leaveAuthorizedChannels() {
            if (!window.Echo || !this._privateChannels) return;
            for (const channelName of Object.keys(this._privateChannels)) {
                try {
                    window.Echo.leave(channelName);
                } catch (e) {
                    console.warn(`[WebSocket] Failed to leave private channel "${channelName}":`, e);
                }
            }
            this._privateChannels = {};
        },

        disconnect() {
            if (window.Echo) {
                if (this._presenceChannel) {
                    window.Echo.leave('online-users');
                    this._presenceChannel = null;
                }
                if (this._modelChannel) {
                    window.Echo.leave('model-changes');
                    this._modelChannel = null;
                }
                this._leaveAuthorizedChannels();
            }
            disconnectSocket();
            _recentWsEvents.clear();
            this.users = [];
            this._connected = false;
        },

        hasRecentAiDomainSync(data) {
            const aiKey = buildAiSyncDedupKey(data);
            if (!aiKey) return false;
            const prev = _recentWsEvents.get(aiKey);
            return Boolean(prev && (Date.now() - prev) < WS_DEDUP_TTL_MS);
        },

        markDomainSyncDedup(data) {
            const now = Date.now();
            const aiKey = buildAiSyncDedupKey(data);
            if (aiKey) {
                _recentWsEvents.set(aiKey, now);
            }
            const wsKey = buildWsDedupKey(data);
            if (wsKey) {
                _recentWsEvents.set(wsKey, now);
            }
            pruneDedupCache(now);
        },

        /**
         * Synchronize a locally-confirmed AI domain mutation (Data Entry or Stage 4B/4D/4E/4F)
         * immediately across Pinia stores and mounted/keep-alive pages, deduplicated against
         * the matching Reverb WebSocket broadcast.
         */
        syncLocalDomainModelChange(data) {
            if (!data || !data.model) return false;
            if (this.hasRecentAiDomainSync(data)) {
                return false;
            }
            this.markDomainSyncDedup(data);

            const localEvent = {
                ...data,
                _local: true,
            };

            const normalizedModel = String(localEvent.model || '').split(/[\\/]/).pop();
            if (!AI_SILENT_WS_MODELS.has(normalizedModel)) {
                this.updateLocalStore(localEvent);
            }

            mitt.emit('model-changed', localEvent);

            const rd = (localEvent.record_data && typeof localEvent.record_data === 'object') ? localEvent.record_data : {};
            if ((rd.is_bulk_summary || localEvent.is_bulk_summary) && rd.warehouse_touched && normalizedModel !== 'WarehouseBalance') {
                const wbEvent = {
                    model: 'WarehouseBalance',
                    action: 'updated',
                    record_id: 0,
                    record_data: {
                        warehouse_touched: true,
                        is_bulk_summary: true,
                        requires_refresh: true,
                        source: rd.source || 'ai_mutation',
                        ...(rd.proposal_uuid ? { proposal_uuid: rd.proposal_uuid } : {}),
                        ...(rd.batch_uuid ? { batch_uuid: rd.batch_uuid } : {}),
                    },
                    actor_id: localEvent.actor_id,
                    user_name: localEvent.user_name,
                    timestamp: localEvent.timestamp,
                    _local: true,
                };
                if (!this.hasRecentAiDomainSync(wbEvent)) {
                    this.markDomainSyncDedup(wbEvent);
                    mitt.emit('model-changed', wbEvent);
                }
            }
            return true;
        },

        /**
         * Handle incoming model change events.
         * 1) Deduplicate frames received across public & private subscribed channels
         * 2) Show consolidated snackbar / notification / WebPush (suppressing _is_bulk_part noise)
         * 3) Update the matching Pinia store list reactively
         * 4) Emit mitt bus event so DataTable pages patch surgically
         */
        handleModelChange(data) {
            if (!data) return;
            if (isDuplicateWsEvent(data)) return;

            const auth = useAuth();
            const isLocal = Boolean(data._local);
            const isOwnAction = isLocal || Boolean(data.actor_id && auth.user && Number(data.actor_id) === Number(auth.user.id));
            const rd = (data.record_data && typeof data.record_data === 'object') ? data.record_data : {};
            const isBulkPart = Boolean(rd._is_bulk_part || data._is_bulk_part);
            const isBulkSummary = Boolean(
                rd.is_bulk_summary ||
                data.is_bulk_summary ||
                ((data.model === 'Charge' || data.model === 'Production' || data.model === 'Shipping') && Number(data.record_id || 0) === 0 && data.action === 'updated')
            );
            const hasPerm = data.model === 'RapportANouveau'
                ? (isChefAccountingUser(auth, data) && data.action !== 'deleted')
                : (!data.permission_key || (typeof auth.hasPermission === 'function' && auth.hasPermission(data.permission_key)));

            const rawModel = String(data.model || '');
            const normalizedModel = rawModel.split(/[\\/]/).pop();
            const isChargeReminderModel = normalizedModel === 'ChargeReminder' || normalizedModel === 'charge_reminder';
            const isAccountingFecModel = ACCOUNTING_FEC_WS_MODELS.has(normalizedModel);
            const isBusinessKnowledgeModel = normalizedModel === 'AiBusinessRule' || normalizedModel === 'AiBusinessKnowledgeNote';
            const isAiTriggerModel = normalizedModel === 'AiTrigger' || normalizedModel === 'AiTriggerAlert';
            const isAiProactiveModel = (
                normalizedModel === 'AiProactiveAlert' ||
                normalizedModel === 'AiProactiveAlertState' ||
                normalizedModel === 'AiProactiveReport'
            );
            const isAiSilentModel = AI_SILENT_WS_MODELS.has(normalizedModel);
            const hasAccountingFecPerm = !isAccountingFecModel
                ? hasPerm
                : (
                    hasExplicitWsRolePermission(auth, 'accounting.fec.view') &&
                    (!data.permission_key || hasExplicitWsRolePermission(auth, data.permission_key))
                );
            const hasBusinessKnowledgePerm = !isBusinessKnowledgeModel
                ? hasPerm
                : (
                    hasExplicitWsRolePermission(auth, 'ai.business_knowledge.view') &&
                    (!data.permission_key || hasExplicitWsRolePermission(auth, data.permission_key))
                );
            const hasAiTriggerPerm = !isAiTriggerModel
                ? hasPerm
                : (
                    (typeof auth.canViewAiTriggers === 'boolean'
                        ? auth.canViewAiTriggers
                        : hasExplicitWsRolePermission(auth, 'ai.triggers.view')) &&
                    (!data.permission_key || hasExplicitWsRolePermission(auth, data.permission_key))
                );
            const hasAiProactivePerm = !isAiProactiveModel
                ? hasPerm
                : (
                    (typeof auth.canViewAiProactive === 'boolean'
                        ? auth.canViewAiProactive
                        : hasExplicitWsRolePermission(auth, 'ai.proactive.view')) &&
                    (!data.permission_key || hasExplicitWsRolePermission(auth, data.permission_key))
                );
            const hasChargeReminderPerm = !isChargeReminderModel
                ? hasPerm
                : (
                    hasExplicitWsRolePermission(auth, data.permission_key || 'charges.view') &&
                    hasExplicitWsRolePermission(auth, 'charges.view') &&
                    (!Array.isArray(rd.required_permissions) || rd.required_permissions.every((p) => hasExplicitWsRolePermission(auth, p)))
                );

            // Stage 8A: User-scoped ChargeReminder threshold alerts (strict owner-only, ZERO isSuperAdmin bypass, delivered even if actor === owner)
            if (isChargeReminderModel && !isLocal && (data.action === 'threshold_reached' || data.action === 'triggered')) {
                const targetUserId = rd.target_user_id ?? rd.user_id ?? data.user_id ?? null;
                const isStrictOwner = Boolean(
                    auth.user?.id &&
                    targetUserId !== null &&
                    targetUserId !== undefined &&
                    Number(targetUserId) === Number(auth.user.id)
                );
                if (isStrictOwner && hasChargeReminderPerm) {
                    const t = (key, params) => (i18n?.global?.t ? i18n.global.t(key, params) : key);
                    const metricKey = rd.metric ? `charge_reminder_metric_${rd.metric}` : 'charge_reminder_metric_total_weight';
                    const metricLabel = rd.metric_label || t(metricKey);
                    const unit = (rd.unit === 'kg' || rd.unit === 'Kg' || rd.metric === 'total_weight') ? 'Kg' : (rd.unit || 'MAD');
                    const actualVal = rd.triggered_value ?? rd.actual_value ?? rd.current_value ?? null;
                    const scopeStr = rd.charge_label || rd.charge_number || (rd.charge_id ? `${t('charge')} #${rd.charge_id}` : t('charge_reminder_scope_global'));
                    const alertTitle = rd.title || t('notification_charge_reminder');
                    const thresholdText = rd.threshold_value !== undefined && rd.threshold_value !== null
                        ? `${rd.operator || '>='} ${rd.threshold_value} ${unit}`
                        : '';
                    const actualText = actualVal !== null && actualVal !== undefined ? `${actualVal} ${unit}` : '—';
                    const alertMsg = rd.message || `${scopeStr} — ${metricLabel}: ${actualText} (${thresholdText})`;

                    this.showSnackbar(`${alertTitle}: ${alertMsg}`, '#42A5F5');

                    try {
                        const toastStore = useNotification();
                        toastStore.push({
                            title: alertTitle,
                            message: rd.message || scopeStr,
                            icon: 'mdi-bell-ring-outline',
                            color: '#42A5F5',
                            fields: [
                                { label: t('scope'), value: scopeStr, icon: 'mdi-truck-delivery-outline' },
                                { label: t('charge_reminder_metric_label'), value: metricLabel, icon: 'mdi-tune-variant' },
                                actualVal !== null && actualVal !== undefined
                                    ? { label: t('charge_reminder_current_value'), value: actualText, icon: 'mdi-chart-line' }
                                    : null,
                                thresholdText
                                    ? { label: t('charge_reminder_threshold'), value: thresholdText, icon: 'mdi-gauge' }
                                    : null,
                            ].filter(Boolean),
                            duration: 9000,
                        });
                    } catch (e) {
                        console.warn('[WebSocket] Failed to push ChargeReminder toast:', e);
                    }

                    try {
                        const notifCenter = useNotificationCenter();
                        notifCenter.handleRealtimeNotification(data);
                    } catch (e) {
                        console.warn('[WebSocket] Failed to push ChargeReminder notification:', e);
                    }

                    try {
                        const webPush = useWebPush();
                        webPush.notifyModelChange(data);
                    } catch (e) {
                        console.warn('[WebPush] Failed to trigger ChargeReminder desktop notification:', e);
                    }
                }
            } else if (!isOwnAction && !isBulkPart && !isAiSilentModel) {
                const t = (key, params) => (i18n?.global?.t ? i18n.global.t(key, params) : key);
                let shouldAlertUser = true;

                if (data.model === 'RapportANouveau') {
                    shouldAlertUser = hasPerm;
                    if (shouldAlertUser) {
                        const modeLabel = rd.label || (rd.mode === 'manual' ? 'Manuel' : 'Automatique');
                        if (isBulkSummary) {
                            this.showSnackbar(
                                t('rapport_a_nouveau_chef_recalc_alert', {
                                    actor: data.user_name || t('system'),
                                    count: Number(rd.updated_count || 0),
                                    year: rd.year || '',
                                }),
                                'info'
                            );
                        } else {
                            this.showSnackbar(
                                t('rapport_a_nouveau_chef_ws_alert', {
                                    actor: data.user_name || t('system'),
                                    label: modeLabel,
                                    partner: rd.partner_name || '',
                                    year: rd.year || '',
                                }),
                                'info'
                            );
                        }
                    }
                } else if (data.model === 'AiTriggerAlert') {
                    const targetUserId = rd.target_user_id ?? rd.user_id;
                    const isIntendedUser = !targetUserId || (Boolean(auth.user?.id) && Number(targetUserId) === Number(auth.user.id));
                    shouldAlertUser = Boolean(hasAiTriggerPerm && isIntendedUser);
                    if (shouldAlertUser) {
                        const alertTitle = rd.title || t('notification_ai_trigger_alert');
                        const valSuffix = rd.current_value !== undefined && rd.threshold !== undefined
                            ? ` (${rd.current_value}${rd.unit ? ' ' + rd.unit : ''} / ${rd.threshold}${rd.unit ? ' ' + rd.unit : ''})`
                            : '';
                        const alertText = rd.message ? `${alertTitle}: ${rd.message}${valSuffix}` : `${alertTitle}${valSuffix}`;
                        this.showSnackbar(alertText, '#42A5F5');
                        try {
                            const toastStore = useNotification();
                            toastStore.push({
                                title: alertTitle,
                                message: rd.message || '',
                                icon: 'mdi-robot-excited-outline',
                                color: '#42A5F5',
                                fields: [
                                    rd.current_value !== undefined
                                        ? { label: t('ai_trigger_current_value'), value: `${rd.current_value}${rd.unit ? ' ' + rd.unit : ''}`, icon: 'mdi-chart-line' }
                                        : null,
                                    rd.threshold !== undefined
                                        ? { label: t('ai_trigger_threshold'), value: `${rd.threshold}${rd.unit ? ' ' + rd.unit : ''}`, icon: 'mdi-gauge' }
                                        : null,
                                ].filter(Boolean),
                                duration: 9000,
                            });
                        } catch (e) {
                            console.warn('[WebSocket] Failed to push AiTriggerAlert toast:', e);
                        }
                    }
                } else if (isAccountingFecModel) {
                    shouldAlertUser = Boolean(hasAccountingFecPerm);
                    if (shouldAlertUser) {
                        const actor = data.user_name || t('system');
                        const fy = rd.fiscal_year ? ` (${rd.fiscal_year})` : '';
                        const fecLabelMap = {
                            AccountingEntry: t('fec_ws_model_entry'),
                            AccountingAccount: t('fec_ws_model_account'),
                            AccountingAccountMapping: t('fec_ws_model_mapping'),
                            AccountingFecSetting: t('fec_ws_model_setting'),
                            AccountingFecExport: t('fec_ws_model_export'),
                        };
                        const modelLabel = fecLabelMap[normalizedModel] || t('accounting_fec');
                        const refHint = rd.entry_number
                            ? ` #${rd.entry_number}`
                            : (rd.filename ? ` — ${rd.filename}` : (rd.code ? ` ${rd.code}` : ''));
                        const countHint = rd.created_entries !== undefined
                            ? ` • +${Number(rd.created_entries)}`
                            : (rd.updated_count !== undefined ? ` • ${Number(rd.updated_count)}` : '');
                        const actionLabel = data.action || 'updated';
                        this.showSnackbar(`${actor}: ${modelLabel}${refHint}${fy}${countHint} (${actionLabel})`, '#7B1FA2');
                    }
                } else if (isBulkSummary) {
                    if (hasPerm) {
                        const isAiSource = rd.source === 'ai_data_entry' || rd.source === 'ai_mutation' || rd.source === 'ai_image_extraction' || Boolean(rd.ai_mutation);
                        const bulkHex = MODEL_HEX_COLOR_MAP[normalizedModel] || '#42A5F5';
                        this.showSnackbar(formatBulkSummarySnackbar(data), isAiSource ? bulkHex : bulkHex);
                    } else {
                        shouldAlertUser = false;
                    }
                } else if (data.model === 'SparePart' || data.model === 'SparePartCategory' || data.model === 'SparePartMovement') {
                    shouldAlertUser = hasPerm;
                    if (shouldAlertUser) {
                        const actionLabels = { created: 'created', updated: 'updated', deleted: 'deleted' };
                        const actionLabel = actionLabels[data.action] || data.action;
                        const actor = data.user_name || t('system');
                        if (data.model === 'SparePartMovement') {
                            const mType = rd.type || '';
                            const refStr = rd.reference ? ` (${rd.reference})` : '';
                            const qtyStr = rd.quantity !== undefined ? ` • ${rd.quantity}` : '';
                            const partName = rd.spare_part?.name || rd.part_name || '';
                            const mTypeKey = mType ? `spare_part_movement_${mType}` : 'notification_spare_part_movement';
                            const translatedType = t(mTypeKey);
                            const label = translatedType && translatedType !== mTypeKey ? translatedType : (mType || 'Movement');
                            this.showSnackbar(
                                `${actor}: ${label}${refStr}${partName ? ` — ${partName}` : ''}${qtyStr}`,
                                '#2563EB'
                            );
                        } else if (data.model === 'SparePart') {
                            const refStr = rd.reference ? ` (${rd.reference})` : '';
                            const partLabel = rd.name ? `${rd.name}${refStr}` : (rd.reference || 'SparePart');
                            this.showSnackbar(`${actor} ${actionLabel} ${partLabel}`, '#2563EB');
                        } else {
                            const catLabel = rd.name || rd.name_en || rd.name_fr || 'SparePartCategory';
                            this.showSnackbar(`${actor} ${actionLabel} ${catLabel}`, '#2563EB');
                        }
                    }
                } else if (isChargeReminderModel) {
                    shouldAlertUser = false;
                } else {
                    shouldAlertUser = hasPerm;
                    if (shouldAlertUser) {
                        const actionLabels = { created: 'created', updated: 'updated', deleted: 'deleted' };
                        const actionLabel = actionLabels[data.action] || data.action;
                        const modelHex = MODEL_HEX_COLOR_MAP[normalizedModel] || '#42A5F5';
                        this.showSnackbar(`${data.user_name} ${actionLabel} a ${data.model} record`, modelHex);
                    }
                }

                if (shouldAlertUser) {
                    // Push to NotificationCenter for real-time notifications
                    try {
                        const notifCenter = useNotificationCenter();
                        notifCenter.handleRealtimeNotification(data);
                    } catch (e) {
                        console.warn('[WebSocket] Failed to push notification:', e);
                    }

                    // Trigger Web Push Notification / Desktop Notification
                    try {
                        const webPush = useWebPush();
                        webPush.notifyModelChange(data);
                    } catch (e) {
                        console.warn('[WebPush] Failed to trigger desktop notification:', e);
                    }
                }
            }

            // Always update local Pinia stores (both single-record patches and bulk summary refetches)
            if (!isAiSilentModel && (!isAccountingFecModel || hasAccountingFecPerm) && (!isBusinessKnowledgeModel || hasBusinessKnowledgePerm)) {
                this.updateLocalStore(data);
            }

            // Re-sync authorized private channels if Role or User permissions changed at runtime
            if ((normalizedModel === 'Role' || normalizedModel === 'User') && !isLocal) {
                try {
                    const authStore = useAuth();
                    const refreshPromise = typeof authStore.refreshBootstrapLists === 'function'
                        ? authStore.refreshBootstrapLists()
                        : Promise.resolve();
                    Promise.resolve(refreshPromise)
                        .then(() => {
                            if (this._connected) {
                                this._subscribeAuthorizedChannels();
                            }
                        })
                        .catch(() => {});
                } catch (e) {
                    console.warn('[WebSocket] Failed to refresh channels after Role/User change:', e);
                }
            }

            // RecordIssue real-time handling (notify User B / notify User A / update counts)
            if (data.model === 'RecordIssue') {
                try {
                    const recordIssues = useRecordIssues();
                    recordIssues.handleRealtimeEvent(data);
                } catch (e) {
                    console.warn('[RecordIssues] Failed to handle realtime event:', e);
                }
            }

            // Due Invoices & Payment Order real-time handling
            const dueAlertModels = [
                'SupplierInvoiceDue',
                'ClientInvoiceDue',
                'SupplierInvoice',
                'ClientInvoice',
                'SupplierPayment',
                'ClientPayment',
                'SupplierPaymentOrder',
            ];
            if (
                dueAlertModels.includes(data.model) ||
                ((data.model === 'Supplier' || data.model === 'Client') &&
                    data.record_data &&
                    data.record_data.payment_delay_days !== undefined)
            ) {
                try {
                    const dueInvoices = useDueInvoices();
                    dueInvoices.handleRealtimeEvent(data);
                } catch (e) {
                    console.warn('[DueInvoices] Failed to handle realtime event:', e);
                }
            }

            // Emit event for DataTable-based pages (Charge, Production, Shipping, Warehouses, etc.) to patch surgically.
            // Attach _isOwnAction (without setting _local) so pages refresh data while suppressing duplicate actor snackbars.
            if (
                (!isAccountingFecModel || hasAccountingFecPerm) &&
                (!isBusinessKnowledgeModel || hasBusinessKnowledgePerm) &&
                (!isAiTriggerModel || hasAiTriggerPerm) &&
                (!isAiProactiveModel || hasAiProactivePerm)
            ) {
                const emittedData = isOwnAction && !isLocal
                    ? { ...data, _isOwnAction: true }
                    : data;
                mitt.emit('model-changed', emittedData);
            }

            // If a bulk summary touched warehouses, notify Warehouse listeners once if not already WarehouseBalance
            if (isBulkSummary && rd.warehouse_touched && data.model !== 'WarehouseBalance') {
                const wbWsEvent = {
                    model: 'WarehouseBalance',
                    action: 'updated',
                    record_id: 0,
                    record_data: {
                        warehouse_touched: true,
                        is_bulk_summary: true,
                        ...(rd.requires_refresh ? { requires_refresh: true } : {}),
                        ...(rd.source ? { source: rd.source } : {}),
                        ...(rd.proposal_uuid ? { proposal_uuid: rd.proposal_uuid } : {}),
                        ...(rd.batch_uuid ? { batch_uuid: rd.batch_uuid } : {}),
                    },
                    actor_id: data.actor_id,
                    user_name: data.user_name,
                    timestamp: data.timestamp,
                    ...(isOwnAction && !isLocal ? { _isOwnAction: true } : {}),
                };
                if (!this.hasRecentAiDomainSync(wbWsEvent)) {
                    this.markDomainSyncDedup(wbWsEvent);
                    mitt.emit('model-changed', wbWsEvent);
                }
            }
        },

        _syncWorkforceAbsenceRow(workforceRecord, action = 'updated') {
            if (!workforceRecord) return;
            try {
                const wmStore = useWorkforceMovement();
                if (!Array.isArray(wmStore.absences) || wmStore.absences.length === 0) return;
                const wfId = Number(workforceRecord.id || 0);
                if (!wfId) return;
                const idx = wmStore.absences.findIndex(w => Number(w.id) === wfId);
                if (action === 'deleted') {
                    if (idx !== -1) wmStore.absences.splice(idx, 1);
                    return;
                }
                if (idx !== -1) {
                    const prev = wmStore.absences[idx];
                    const nextStatus = workforceRecord.status === 'left_company'
                        ? 'left_company'
                        : (workforceRecord.status || prev.status);
                    wmStore.absences.splice(idx, 1, {
                        ...prev,
                        full_name: workforceRecord.full_name ?? prev.full_name,
                        matricule: workforceRecord.matricule ?? prev.matricule,
                        cni: workforceRecord.cni ?? prev.cni,
                        sex: workforceRecord.sex ?? prev.sex,
                        nationality: workforceRecord.nationality ?? prev.nationality,
                        status: nextStatus,
                        db_status: workforceRecord.status ?? prev.db_status,
                        departure_date: workforceRecord.departure_date ? normalizeYmd(workforceRecord.departure_date) : prev.departure_date,
                        departure_reason: workforceRecord.departure_reason ?? prev.departure_reason,
                        return_date: workforceRecord.return_date ? normalizeYmd(workforceRecord.return_date) : prev.return_date,
                        previous_team_ids: workforceRecord.previous_team_ids ?? prev.previous_team_ids,
                        teams: Array.isArray(workforceRecord.teams)
                            ? workforceRecord.teams
                            : (nextStatus === 'left_company' ? [] : prev.teams),
                    });
                }
            } catch (e) { /* ignore */ }
        },

        _syncWorkforceMovementStore(data) {
            const { action, recordId, recordData, isBulk } = extractWsPayload(data);
            let wmStore;
            try { wmStore = useWorkforceMovement(); } catch (e) { return; }

            if (isBulk || (!recordData && action !== 'deleted')) {
                if (Array.isArray(wmStore.absences) && wmStore.absences.length > 0) {
                    wmStore.fetchAbsences().catch(() => {});
                }
                return;
            }

            const wfId = Number(recordData?.workforce_id || 0);

            // Patch open movement history dialog if viewing this worker
            if (wmStore.history?.workforce && (!wfId || Number(wmStore.history.workforce.id) === wfId)) {
                if (Array.isArray(wmStore.history.movements)) {
                    patchUnscopedList(wmStore.history.movements, {
                        action,
                        record_id: recordId,
                        record_data: recordData,
                    });
                }
            }

            // Patch cached absences row in memory by workforce_id without full HTTP refetch
            if (Array.isArray(wmStore.absences) && wmStore.absences.length > 0 && wfId) {
                const idx = wmStore.absences.findIndex(w => Number(w.id) === wfId);
                if (idx !== -1 && recordData) {
                    const prev = wmStore.absences[idx];
                    const next = {
                        ...prev,
                        latest_movement: {
                            id: recordId || recordData.id,
                            type: recordData.type,
                            start_date: normalizeYmd(recordData.start_date) || null,
                            end_date: normalizeYmd(recordData.end_date) || null,
                            days_count: recordData.days_count,
                            reason: recordData.reason,
                            notes: recordData.notes,
                            restored_teams: recordData.restored_teams,
                        },
                    };
                    if (recordData.type === 'absence') {
                        next.latest_motif = recordData.reason || prev.latest_motif;
                        if (action === 'created') {
                            next.absence_count = Number(prev.absence_count || 0) + 1;
                            next.total_absence_days = Number(prev.total_absence_days || 0) + Number(recordData.days_count || 0);
                        }
                        if (prev.status !== 'left_company') next.status = 'absent';
                    } else if (recordData.type === 'departure') {
                        next.status = 'left_company';
                        next.departure_date = normalizeYmd(recordData.start_date) || prev.departure_date;
                        next.departure_reason = recordData.reason || prev.departure_reason;
                        next.teams = [];
                        if (Array.isArray(recordData.previous_team_ids)) {
                            next.previous_team_ids = recordData.previous_team_ids;
                        }
                    } else if (recordData.type === 'return') {
                        next.status = 'active';
                        next.return_date = normalizeYmd(recordData.start_date) || prev.return_date;
                    }
                    wmStore.absences.splice(idx, 1, next);
                    wmStore.summary = {
                        total_workforces: wmStore.absences.length,
                        active_count: wmStore.absences.filter(w => w.status === 'active').length,
                        absent_count: wmStore.absences.filter(w => w.status === 'absent').length,
                        left_company_count: wmStore.absences.filter(w => w.status === 'left_company').length,
                        total_absence_incidents: wmStore.absences.reduce((s, w) => s + Number(w.absence_count || 0), 0),
                        total_absence_days: wmStore.absences.reduce((s, w) => s + Number(w.total_absence_days || 0), 0),
                    };
                }
            }
        },

        /**
         * Refresh cached Pinia stores on bulk / summary WebSocket or AI Data Entry events.
         */
        refreshStoreForBulk(model, data = {}) {
            if (!model) return;
            const auth = useAuth();

            if (BOOTSTRAP_REFERENCE_MODELS.has(model)) {
                if (typeof auth.refreshBootstrapLists === 'function') {
                    auth.refreshBootstrapLists().catch(() => {});
                }
                return;
            }

            const handlers = {
                CompanySetting: () => {
                    const csStore = useCompanySettings();
                    const rd = data?.record_data;
                    if (rd && typeof rd === 'object' && (rd.settings || rd.fiscal_context)) {
                        csStore.setSettings(rd);
                    } else if (typeof csStore.fetchSettings === 'function') {
                        csStore.fetchSettings();
                    }
                },
                Corporal: () => {
                    const st = useCorporal();
                    if (typeof st.fetch === 'function') st.fetch();
                },
                Section: () => {
                    const st = useSection();
                    if (typeof st.fetch === 'function') st.fetch();
                },
                Workforce: () => {
                    const st = useWorkforce();
                    if (typeof st.fetch === 'function') st.fetch();
                    const wm = useWorkforceMovement();
                    if (Array.isArray(wm.absences) && wm.absences.length > 0 && typeof wm.fetchAbsences === 'function') {
                        wm.fetchAbsences().catch(() => {});
                    }
                },
                Team: () => {
                    const st = useTeam();
                    if (typeof st.fetch === 'function') st.fetch();
                },
                WorkforceMovement: () => {
                    const wm = useWorkforceMovement();
                    if (Array.isArray(wm.absences) && wm.absences.length > 0 && typeof wm.fetchAbsences === 'function') {
                        wm.fetchAbsences().catch(() => {});
                    }
                },
                SupplierPaymentOrder: () => {
                    const st = useSupplierPaymentOrder();
                    if (st.hasFetched && typeof st.fetchOrders === 'function') {
                        st.fetchOrders(st.lastFetchParams || {}, { force: true }).catch(() => {});
                    }
                },
                SupplierInvoice: () => {
                    const st = useSupplierInvoice();
                    if (typeof st.handleWsUpdate === 'function') {
                        st.handleWsUpdate({ action: 'refresh', id: 0, data: data?.record_data || { is_bulk_summary: true } });
                    } else if (data?.record_data?.id) {
                        if (Array.isArray(st.supplier_invoice_fetch_items)) {
                            patchUnscopedList(st.supplier_invoice_fetch_items, data);
                        }
                        if (Array.isArray(st.list)) {
                            patchUnscopedList(st.list, data);
                        }
                    }
                },
                ClientInvoice: () => {
                    const st = useClientInvoice();
                    if (typeof st.handleWsUpdate === 'function') {
                        st.handleWsUpdate({ action: 'refresh', id: 0, data: data?.record_data || { is_bulk_summary: true } });
                    } else if (data?.record_data?.id) {
                        if (Array.isArray(st.client_invoice_fetch_items)) {
                            patchUnscopedList(st.client_invoice_fetch_items, data);
                        }
                        if (Array.isArray(st.list)) {
                            patchUnscopedList(st.list, data);
                        }
                    }
                },
                SparePart: () => {
                    const spStore = useSparePart();
                    if (typeof spStore.handleWsUpdate === 'function') {
                        spStore.handleWsUpdate({ model: 'SparePart', action: 'refresh', record_id: 0, record_data: data?.record_data || { is_bulk_summary: true } });
                    }
                    if (typeof spStore.invalidateSummary === 'function') spStore.invalidateSummary();
                },
                SparePartCategory: () => {
                    const spStore = useSparePart();
                    if (typeof spStore.handleWsUpdate === 'function') {
                        spStore.handleWsUpdate({ model: 'SparePartCategory', action: 'refresh', record_id: 0, record_data: data?.record_data || { is_bulk_summary: true } });
                    }
                },
                SparePartMovement: () => {
                    const spStore = useSparePart();
                    if (typeof spStore.handleWsUpdate === 'function') {
                        spStore.handleWsUpdate({ model: 'SparePartMovement', action: 'refresh', record_id: 0, record_data: data?.record_data || { is_bulk_summary: true } });
                    }
                    if (typeof spStore.invalidateSummary === 'function') spStore.invalidateSummary();
                },
                Warehouse: () => {
                    const st = useWarehouse();
                    if (typeof st.fetchWarehouses === 'function') st.fetchWarehouses();
                },
                WarehouseCategory: () => {
                    const st = useWarehouse();
                    if (typeof st.fetchCategories === 'function') st.fetchCategories(true);
                },
                Client: () => {
                    const st = useClient();
                    if (typeof st.fetchClients === 'function') st.fetchClients();
                },
                Supplier: () => {
                    const st = useSupplier();
                    if (typeof st.fetchSuppliers === 'function') st.fetchSuppliers();
                },
                BankName: () => {
                    const st = useBankName();
                    if (typeof st.fetchAll === 'function') st.fetchAll();
                },
                FortnightSetting: () => {
                    const st = useFortnightSetting();
                    if (typeof st.fetch === 'function') st.fetch();
                },
                CustomChart: () => {
                    const st = useCustomChart();
                    if (typeof st.fetch === 'function') st.fetch();
                },
                StaticCharge: () => {
                    const st = useStaticCharge();
                    if (typeof st.fetch === 'function') st.fetch();
                },
                QualityControl: () => {
                    const qcStore = useQualityControl();
                    if (qcStore.inspections.length > 0 && typeof qcStore.fetchInspections === 'function') {
                        qcStore.fetchInspections(qcStore.lastInspectionsParams || {}).catch(() => {});
                    }
                },
            };

            const fn = handlers[model];
            if (fn) {
                try {
                    fn();
                } catch (e) {
                    console.warn(`[WebSocket] Bulk refresh failed for ${model}:`, e);
                }
            }
        },

        /**
         * Reactively update the Pinia store list.
         */
        updateLocalStore(data) {
            const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = extractWsPayload(data);

            // CompanySetting is a key-value store (record_id may be 0 or null); handle before bulk guard
            if (model === 'CompanySetting') {
                try {
                    const csStore = useCompanySettings();
                    if (recordData && typeof recordData === 'object' && !isBulkSummary) {
                        csStore.setSettings(recordData);
                    } else {
                        csStore.fetchSettings();
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update CompanySettings:', e);
                }
                return;
            }

            // QualitySetting is a singleton policy store; handle before bulk guard
            if (model === 'QualitySetting') {
                try {
                    const qcStore = useQualityControl();
                    if (recordData && typeof recordData === 'object' && !isBulkSummary) {
                        qcStore.patchSettingFromWs(recordData);
                    } else {
                        qcStore.fetchSettings(true).catch(() => {});
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update QualitySetting:', e);
                }
                return;
            }

            if (ACCOUNTING_FEC_WS_MODELS.has(model) || ACCOUNTING_FEC_SOURCE_MODELS.has(model)) {
                try {
                    const auth = useAuth();
                    if (hasExplicitWsRolePermission(auth, 'accounting.fec.view')) {
                        useAccountingFec().handleWsUpdate(data);
                    }
                } catch (e) {
                    console.warn(`[WebSocket] Failed to update AccountingFec for ${model}:`, e);
                }
                if (ACCOUNTING_FEC_WS_MODELS.has(model)) {
                    return;
                }
            }

            if (model === 'WorkforceMovement') {
                this._syncWorkforceMovementStore(data);
                return;
            }

            if (model === 'SparePart' || model === 'SparePartCategory' || model === 'SparePartMovement') {
                try {
                    const spStore = useSparePart();
                    if (typeof spStore.handleWsUpdate === 'function') {
                        spStore.handleWsUpdate({
                            model,
                            action: (isBulk || isBulkSummary) ? 'refresh' : action,
                            record_id: (isBulk || isBulkSummary) ? 0 : recordId,
                            record_data: recordData,
                            is_bulk_summary: isBulkSummary,
                            requires_refresh: requiresRefresh,
                        });
                    }
                    if (model !== 'SparePartCategory' && typeof spStore.invalidateSummary === 'function') {
                        spStore.invalidateSummary();
                    }
                } catch (e) {
                    console.warn(`[WebSocket] Failed to update ${model}:`, e);
                }
                return;
            }

            if (model === 'SupplierPayment') {
                try {
                    const spStore = useSupplierPayment();
                    if (typeof spStore.handlePaymentWs === 'function') {
                        spStore.handlePaymentWs(data, spStore.currentYear);
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update SupplierPayment:', e);
                }
                return;
            }

            if (model === 'ClientPayment') {
                try {
                    const cpStore = useClientPayment();
                    if (typeof cpStore.handlePaymentWs === 'function') {
                        cpStore.handlePaymentWs(data, cpStore.currentYear);
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update ClientPayment:', e);
                }
                return;
            }

            if (model === 'RapportANouveau') {
                const pType = recordData?.partner_type;
                try {
                    if (!pType || pType === 'supplier') {
                        const spStore = useSupplierPayment();
                        if (typeof spStore.handleRapportANouveauWs === 'function') {
                            spStore.handleRapportANouveauWs(data);
                        }
                    }
                    if (!pType || pType === 'client') {
                        const cpStore = useClientPayment();
                        if (typeof cpStore.handleRapportANouveauWs === 'function') {
                            cpStore.handleRapportANouveauWs(data);
                        }
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to sync RapportANouveau settlement store:', e);
                }
                return;
            }

            if (isBulk || isBulkSummary || (requiresRefresh && !recordId)) {
                this.refreshStoreForBulk(model, data);
                return;
            }

            // WarehouseCategory lives on useWarehouse().categories (not .list)
            if (model === 'WarehouseCategory') {
                try {
                    const whStore = useWarehouse();
                    if (!Array.isArray(whStore.categories)) {
                        whStore.categories = [];
                    }
                    if (!recordData && action !== 'deleted') {
                        if (typeof whStore.fetchCategories === 'function') {
                            whStore.fetchCategories(true).catch(() => {});
                        }
                        return;
                    }
                    patchUnscopedList(whStore.categories, {
                        action,
                        record_id: recordId,
                        record_data: recordData,
                    });
                } catch (e) {
                    console.warn('[WebSocket] Failed to update WarehouseCategory:', e);
                }
                return;
            }

            // Map model names to their store instances
            const storeMap = {
                'Supplier': () => useSupplier(),
                'Ship': () => useShip(),
                'Client': () => useClient(),
                'Truck': () => useTruck(),
                'FishType': () => useFishType(),
                'FishFamily': () => useFishFamily(),
                'FishProcessType': () => useFishProcessType(),
                'PackageType': () => usePackageType(),
                'GuanoType': () => useGuanoType(),
                'Fishery': () => useFishery(),
                'Origin': () => useOrigin(),
                'Warehouse': () => useWarehouse(),
                'ProductionCategory': () => useProductionCategory(),
                'ChargeCategory': () => useChargeCategory(),
                'ShippingCategory': () => useShippingCategory(),
                'DetailChargeCategory': () => useDetailChargeCategory(),
                'DetailProductionCategory': () => useDetailProductionCategory(),
                'DetailShippingCategory': () => useDetailShippingCategory(),
                'DetailInventoryCategory': () => useDetailInventoryCategory(),
                'WarehouseTransferCategory': () => useWarehouseTransferCategory(),
                'BankName': () => useBankName(),
                'Formula': () => useFormula(),
                'Corporal': () => useCorporal(),
                'Section': () => useSection(),
                'Workforce': () => useWorkforce(),
                'Team': () => useTeam(),
            };

            // FortnightSetting uses a list-based store with CRUD
            if (model === 'FortnightSetting') {
                try {
                    const fsStore = useFortnightSetting();
                    fsStore.handleWsUpdate({ action, id: recordId, data: recordData });
                } catch (e) {
                    console.warn('[WebSocket] Failed to update FortnightSetting:', e);
                }
                return;
            }

            // CustomChart uses same list-based pattern
            if (model === 'CustomChart') {
                try {
                    const ccStore = useCustomChart();
                    ccStore.handleWsUpdate({ action, id: recordId, data: recordData });
                } catch (e) {
                    console.warn('[WebSocket] Failed to update CustomChart:', e);
                }
                return;
            }

            // StaticCharge uses same list-based pattern
            if (model === 'StaticCharge') {
                try {
                    const scStore = useStaticCharge();
                    scStore.handleWsUpdate({ action, id: recordId, data: recordData });
                } catch (e) {
                    console.warn('[WebSocket] Failed to update StaticCharge:', e);
                }
                return;
            }

            // Quality Control catalog & inspections real-time sync
            if (model === 'FishTypePrice') {
                try {
                    useFishType().patchPriceFromWs(action, recordId, recordData);
                } catch (e) {
                    console.warn('[WebSocket] Failed to update FishTypePrice:', e);
                }
                return;
            }

            if (model === 'PackageTypePrice') {
                try {
                    usePackageType().patchPriceFromWs(action, recordId, recordData);
                } catch (e) {
                    console.warn('[WebSocket] Failed to update PackageTypePrice:', e);
                }
                return;
            }

            if (model === 'GuanoTypePrice') {
                try {
                    useGuanoType().patchPriceFromWs(action, recordId, recordData);
                } catch (e) {
                    console.warn('[WebSocket] Failed to update GuanoTypePrice:', e);
                }
                return;
            }

            if (model === 'QualityParameter') {
                try {
                    useQualityControl().patchParameterFromWs(action, recordId, recordData);
                } catch (e) {
                    console.warn('[WebSocket] Failed to update QualityParameter:', e);
                }
                return;
            }

            if (model === 'QualityTemplate') {
                try {
                    useQualityControl().patchTemplateFromWs(action, recordId, recordData);
                } catch (e) {
                    console.warn('[WebSocket] Failed to update QualityTemplate:', e);
                }
                return;
            }

            if (model === 'QualityControl') {
                try {
                    useQualityControl().patchInspectionFromWs(action, recordId, recordData);
                } catch (e) {
                    console.warn('[WebSocket] Failed to update QualityControl:', e);
                }
                return;
            }

            // SupplierPaymentOrder real-time list sync (Rule 3)
            if (model === 'SupplierPaymentOrder') {
                try {
                    const poStore = useSupplierPaymentOrder();
                    if (typeof poStore.handleWsUpdate === 'function') {
                        poStore.handleWsUpdate({ action, record_id: recordId, record_data: recordData });
                    }
                    if (recordData && (recordData.invoice_settlement || recordData.invoice_settlements)) {
                        useSupplierPayment().applyInvoiceSettlement(data);
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update SupplierPaymentOrder:', e);
                }
                return;
            }

            // SupplierInvoice real-time cache sync (Rule 3)
            if (model === 'SupplierInvoice') {
                try {
                    const siStore = useSupplierInvoice();
                    if (typeof siStore.handleWsUpdate === 'function') {
                        siStore.handleWsUpdate({ action, id: recordId, data: recordData });
                    } else {
                        if (Array.isArray(siStore.supplier_invoice_fetch_items)) {
                            patchUnscopedList(siStore.supplier_invoice_fetch_items, data);
                        }
                        if (Array.isArray(siStore.list)) {
                            patchUnscopedList(siStore.list, data);
                        }
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update SupplierInvoice:', e);
                }
                return;
            }

            // ClientInvoice real-time cache sync (Rule 3)
            if (model === 'ClientInvoice') {
                try {
                    const ciStore = useClientInvoice();
                    if (typeof ciStore.handleWsUpdate === 'function') {
                        ciStore.handleWsUpdate({ action, id: recordId, data: recordData });
                    } else {
                        if (Array.isArray(ciStore.client_invoice_fetch_items)) {
                            patchUnscopedList(ciStore.client_invoice_fetch_items, data);
                        }
                        if (Array.isArray(ciStore.list)) {
                            patchUnscopedList(ciStore.list, data);
                        }
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update ClientInvoice:', e);
                }
                return;
            }

            const factory = storeMap[model];
            if (!factory) return;

            let store;
            try { store = factory(); } catch (e) { return; }

            if (!Array.isArray(store.list)) return;

            // Missing record_data on created/updated for relationship-backed workforce stores -> single fallback fetch
            if (!recordData && action !== 'deleted') {
                if (['Corporal', 'Section', 'Workforce', 'Team'].includes(model) && typeof store.fetch === 'function' && store.list.length > 0) {
                    try { store.fetch(); } catch (e) { /* ignore */ }
                }
                return;
            }

            try {
                const res = patchUnscopedList(store.list, {
                    action,
                    record_id: recordId,
                    record_data: recordData,
                });

                if (model === 'Workforce' && res.changed) {
                    this._syncWorkforceAbsenceRow(action === 'deleted' ? { id: recordId } : recordData, action);
                }
            } catch (e) {
                console.warn('[WebSocket] Failed to update local store:', e);
            }
        },

        showSnackbar(text, color = 'info') {
            this.snackbar = { show: true, text, color };
        },

        dismissSnackbar() {
            this.snackbar.show = false;
        },
    },
});
