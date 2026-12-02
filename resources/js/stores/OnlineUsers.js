import { defineStore } from 'pinia';
import { initSocket, disconnectSocket } from '@/echo.js';
import mitt from '@/plugins/mitt.js';
import { extractWsPayload, normalizeYmd, patchUnscopedList } from '@/utils/wsTablePatch.js';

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
import { useWorkforceMovement } from '@/stores/WorkforceMovement';
import { useWebPush } from '@/stores/WebPush';
import { useRecordIssues } from '@/stores/RecordIssues';
import { useSupplierPaymentOrder } from '@/stores/SupplierPaymentOrder';
import { useSupplierInvoice } from '@/stores/SupplierInvoice';
import { useClientInvoice } from '@/stores/ClientInvoice';
import { useSupplierPayment } from '@/stores/SupplierPayment';
import { useClientPayment } from '@/stores/ClientPayment';
import { useDueInvoices } from '@/stores/DueInvoices';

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

            this._modelChannel = window.Echo.channel('model-changes')
                .listen('.model.changed', (data) => {
                    this.handleModelChange(data);
                });

            this._connected = true;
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
            }
            disconnectSocket();
            this.users = [];
            this._connected = false;
        },

        /**
         * Handle incoming model change events.
         * 1) Show snackbar notification
         * 2) Update the matching Pinia store list reactively
         * 3) Emit mitt bus event so DataTable pages (Charge, Sell) re-fetch
         */
        handleModelChange(data) {
            if (!data) return;
            const auth = useAuth();
            const isLocal = Boolean(data._local);
            const isOwnAction = isLocal || Boolean(data.actor_id && auth.user && Number(data.actor_id) === Number(auth.user.id));

            // Only show snackbar + notification to OTHER users, never for local optimistic emits or the actor
            if (!isOwnAction) {
                const actionLabels = { created: 'created', updated: 'updated', deleted: 'deleted' };
                const actionLabel = actionLabels[data.action] || data.action;
                this.showSnackbar(`${data.user_name} ${actionLabel} a ${data.model} record`, 'info');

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

            // Always update local store list for ALL users (keeps data in sync)
            this.updateLocalStore(data);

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

            // Emit event for DataTable-based pages (Charge, Sell, etc.) to patch surgically
            mitt.emit('model-changed', data);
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
         * Reactively update the Pinia store list.
         */
        updateLocalStore(data) {
            const { model, action, recordId, recordData, isBulk } = extractWsPayload(data);

            // CompanySetting is a key-value store (record_id may be 0 or null); handle before bulk guard
            if (model === 'CompanySetting') {
                try {
                    const csStore = useCompanySettings();
                    if (recordData && typeof recordData === 'object') {
                        csStore.setSettings(recordData);
                    } else {
                        csStore.fetchSettings();
                    }
                } catch (e) {
                    console.warn('[WebSocket] Failed to update CompanySettings:', e);
                }
                return;
            }

            if (model === 'WorkforceMovement') {
                this._syncWorkforceMovementStore(data);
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

            if (isBulk) {
                const fetchableStores = {
                    'Corporal': () => useCorporal(),
                    'Section': () => useSection(),
                    'Workforce': () => useWorkforce(),
                    'Team': () => useTeam(),
                    'SupplierPaymentOrder': () => useSupplierPaymentOrder(),
                };
                if (fetchableStores[model]) {
                    try {
                        const st = fetchableStores[model]();
                        if (model === 'SupplierPaymentOrder') {
                            if (st.hasFetched && typeof st.fetchOrders === 'function') {
                                st.fetchOrders(st.lastFetchParams || {}, { force: true }).catch(() => {});
                            }
                        } else if (typeof st.fetch === 'function' && Array.isArray(st.list) && st.list.length > 0) {
                            st.fetch();
                        }
                    } catch (e) { /* ignore */ }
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
