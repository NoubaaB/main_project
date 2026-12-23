import axios from "axios";
import { defineStore } from "pinia";
import mitt from "@/plugins/mitt";
import { extractWsPayload } from "@/utils/wsTablePatch.js";
import { useWarehouse } from "./Warehouse";

let _clientSyncBound = false;
let _clientsFetchInFlight = null;

export const useClient = defineStore("client", {
    state: () => ({
        list: [],
        loading: false,
        lastCreatedWarehouse: null,
        model: {
            name: "",
            total_paid: 0.00,
            total_non_paid: ""
        }
    }),
    actions: {
        initSync() {
            if (_clientSyncBound) return;
            _clientSyncBound = true;
            mitt.on("model-changed", (data) => {
                if (!data || data.model !== "Client") return;
                const { action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = extractWsPayload(data);
                if (isBulk || isBulkSummary || (requiresRefresh && !recordId)) {
                    this.fetchClients();
                    return;
                }
                if (action === "deleted") {
                    if (recordId) {
                        this.list = this.list.filter((c) => Number(c.id) !== recordId);
                    } else {
                        this.fetchClients();
                    }
                    return;
                }
                const targetId = recordId || Number(recordData?.id || 0);
                if (!recordData || typeof recordData !== "object" || !targetId) {
                    this.fetchClients();
                    return;
                }
                const c = { ...recordData, id: targetId };
                const idx = this.list.findIndex((item) => Number(item.id) === targetId);
                if (idx !== -1) {
                    this.list[idx] = { ...this.list[idx], ...c };
                } else if (action === "created") {
                    this.list.push(c);
                }
                this._syncLinkedWarehouses(c);
            });
        },
        _syncLinkedWarehouses(client, extraWarehouse = null) {
            try {
                const warehouseStore = useWarehouse();
                if (extraWarehouse && extraWarehouse.id) {
                    warehouseStore.upsertWarehouse(extraWarehouse);
                }
                if (client && Array.isArray(client.warehouses)) {
                    client.warehouses.forEach((w) => {
                        if (w && w.id) {
                            warehouseStore.upsertWarehouse({
                                ...w,
                                client: w.client || { id: client.id, name: client.name },
                            });
                        }
                    });
                }
            } catch (e) { /* ignore */ }
        },
        syncWarehouseRelation(warehouse, removed = false) {
            if (!warehouse || !warehouse.id || !Array.isArray(this.list)) return;
            const whId = Number(warehouse.id);
            const targetClientId = !removed && warehouse.client_id ? Number(warehouse.client_id) : null;
            this.list = this.list.map((c) => {
                const current = Array.isArray(c.warehouses) ? [...c.warehouses] : [];
                const filtered = current.filter((w) => Number(w.id) !== whId);
                if (targetClientId && Number(c.id) === targetClientId) {
                    filtered.push({
                        id: warehouse.id,
                        name: warehouse.name,
                        client_id: warehouse.client_id,
                        supplier_id: warehouse.supplier_id,
                        stock_type: warehouse.stock_type,
                        has_sejour: warehouse.has_sejour,
                        warehouse_category_id: warehouse.warehouse_category_id,
                        warehouse_type: warehouse.warehouse_type,
                    });
                }
                if (filtered.length !== current.length || (targetClientId && Number(c.id) === targetClientId)) {
                    return { ...c, warehouses: filtered };
                }
                return c;
            });
        },
        async fetchClients() {
            this.initSync();
            if (_clientsFetchInFlight) return _clientsFetchInFlight;
            this.loading = true;
            _clientsFetchInFlight = (async () => {
                try {
                    const res = await axios.get("/api/clients");
                    this.list = res.data.clients || [];
                    return this.list;
                } catch (e) {
                    console.error("[useClient] fetch error:", e);
                    return [];
                } finally {
                    this.loading = false;
                    _clientsFetchInFlight = null;
                }
            })();
            return _clientsFetchInFlight;
        },
        async add(name) {
            this.initSync();
            const res = await axios.post("/api/clients", { name });
            const client = res.data.client;
            if (!this.list.find(c => Number(c.id) === Number(client.id))) {
                this.list.push(client);
            }
            this._syncLinkedWarehouses(client, res.data.created_warehouse || null);
            return client.id;
        },
        async createClient(payload) {
            this.initSync();
            const res = await axios.post("/api/clients", payload);
            const client = res.data.client;
            const createdWarehouse = res.data.created_warehouse || null;
            this.lastCreatedWarehouse = createdWarehouse;
            if (createdWarehouse && client) {
                const current = Array.isArray(client.warehouses) ? [...client.warehouses] : [];
                if (!current.find(w => Number(w.id) === Number(createdWarehouse.id))) {
                    current.push(createdWarehouse);
                }
                client.warehouses = current;
            }
            const idx = this.list.findIndex(c => Number(c.id) === Number(client.id));
            if (idx === -1) {
                this.list.push(client);
            } else {
                this.list[idx] = client;
            }
            this._syncLinkedWarehouses(client, createdWarehouse);
            return client;
        },
        async updateClient(id, payload) {
            this.initSync();
            const res = await axios.put(`/api/clients/${id}`, payload);
            const client = res.data.client;
            const createdWarehouse = res.data.created_warehouse || null;
            this.lastCreatedWarehouse = createdWarehouse;
            const idx = this.list.findIndex(c => Number(c.id) === Number(client.id));
            if (idx !== -1) {
                this.list[idx] = client;
            } else {
                this.list.push(client);
            }
            this._syncLinkedWarehouses(client, createdWarehouse);
            return client;
        },
        async deleteClient(id) {
            this.initSync();
            await axios.delete(`/api/clients/${id}`);
            const cid = Number(id);
            this.list = this.list.filter(e => Number(e.id) !== cid);
            try {
                const warehouseStore = useWarehouse();
                warehouseStore.list = (warehouseStore.list || []).map((w) =>
                    Number(w.client_id) === cid ? { ...w, client_id: null, client: null } : w
                );
            } catch (e) { /* ignore */ }
        },
        async checkPlafond(clientId, date = null, amount = 0) {
            if (!clientId) return null;
            const params = {};
            if (date) params.date = date;
            if (amount !== undefined && amount !== null) params.amount = amount;
            const res = await axios.get(`/api/clients/${clientId}/check-plafond`, { params });
            return res.data;
        },
        delete(client) {
            this.list = this.list.filter(e => e.id != client.id);
        },
        update(client) {
            const idx = this.list.findIndex(c => Number(c.id) === Number(client.id));
            if (idx !== -1) this.list[idx] = { ...this.list[idx], ...client };
        },
        getName(id) {
            return this.list.find(e => e.id == id)?.name || '';
        },
        get_client_name_by_id(id) {
            const client = this.list.find(c => c.id == id);
            return client ? client.name : 'N/A';
        }
    },
    getters: {
        getList: state => state.list,
        getMinList: state => state.list.map(e => ({ id: e.id, name: e.name }))
    }
});
