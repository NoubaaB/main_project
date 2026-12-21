import axios from "axios";
import { defineStore } from "pinia";
import mitt from "@/plugins/mitt";
import { extractWsPayload } from "@/utils/wsTablePatch.js";
import { useWarehouse } from "./Warehouse";

let _supplierSyncBound = false;
let _suppliersFetchInFlight = null;

export const useSupplier = defineStore("supplier", {
    state: () => ({
        list: [],
        loading: false,
        lastCreatedWarehouse: null,
        model: {
            name: "",
            ice: "",
            country: "",
            city: "",
            address: "",
            tel: "",
            logo: null,
            state: true,
        }
    }),
    actions: {
        initSync() {
            if (_supplierSyncBound) return;
            _supplierSyncBound = true;
            mitt.on("model-changed", (data) => {
                if (!data || data.model !== "Supplier") return;
                const { action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = extractWsPayload(data);
                if (isBulk || isBulkSummary || (requiresRefresh && !recordId)) {
                    this.fetchSuppliers();
                    return;
                }
                if (action === "deleted") {
                    if (recordId) {
                        this.list = this.list.filter((s) => Number(s.id) !== recordId);
                    } else {
                        this.fetchSuppliers();
                    }
                    return;
                }
                const targetId = recordId || Number(recordData?.id || 0);
                if (!recordData || typeof recordData !== "object" || !targetId) {
                    this.fetchSuppliers();
                    return;
                }
                const s = { ...recordData, id: targetId };
                const idx = this.list.findIndex((item) => Number(item.id) === targetId);
                if (idx !== -1) {
                    this.list[idx] = { ...this.list[idx], ...s };
                } else if (action === "created") {
                    this.list.push(s);
                }
                this._syncLinkedWarehouses(s);
            });
        },
        _syncLinkedWarehouses(supplier, extraWarehouse = null) {
            try {
                const warehouseStore = useWarehouse();
                if (extraWarehouse && extraWarehouse.id) {
                    warehouseStore.upsertWarehouse(extraWarehouse);
                }
                if (supplier && Array.isArray(supplier.warehouses)) {
                    supplier.warehouses.forEach((w) => {
                        if (w && w.id) {
                            warehouseStore.upsertWarehouse({
                                ...w,
                                supplier: w.supplier || { id: supplier.id, name: supplier.name },
                            });
                        }
                    });
                }
            } catch (e) { /* ignore */ }
        },
        syncWarehouseRelation(warehouse, removed = false) {
            if (!warehouse || !warehouse.id || !Array.isArray(this.list)) return;
            const whId = Number(warehouse.id);
            const targetSupplierId = !removed && warehouse.supplier_id ? Number(warehouse.supplier_id) : null;
            this.list = this.list.map((s) => {
                const current = Array.isArray(s.warehouses) ? [...s.warehouses] : [];
                const filtered = current.filter((w) => Number(w.id) !== whId);
                if (targetSupplierId && Number(s.id) === targetSupplierId) {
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
                if (filtered.length !== current.length || (targetSupplierId && Number(s.id) === targetSupplierId)) {
                    return { ...s, warehouses: filtered };
                }
                return s;
            });
        },
        async fetchSuppliers() {
            this.initSync();
            if (_suppliersFetchInFlight) return _suppliersFetchInFlight;
            this.loading = true;
            _suppliersFetchInFlight = (async () => {
                try {
                    const res = await axios.get("/api/suppliers");
                    this.list = res.data.suppliers || [];
                    return this.list;
                } catch (e) {
                    console.error("[useSupplier] fetch error:", e);
                    return [];
                } finally {
                    this.loading = false;
                    _suppliersFetchInFlight = null;
                }
            })();
            return _suppliersFetchInFlight;
        },
        async add(name) {
            this.initSync();
            const res = await axios.post("/api/supplier", { name });
            const supplier = res.data.supplier;
            if (!this.list.find(s => Number(s.id) === Number(supplier.id))) {
                this.list.push(supplier);
            }
            this._syncLinkedWarehouses(supplier, res.data.created_warehouse || null);
            return supplier.id;
        },
        async createSupplier(payload) {
            this.initSync();
            const res = await axios.post("/api/suppliers", payload);
            const supplier = res.data.supplier;
            const createdWarehouse = res.data.created_warehouse || null;
            this.lastCreatedWarehouse = createdWarehouse;
            if (createdWarehouse && supplier) {
                const current = Array.isArray(supplier.warehouses) ? [...supplier.warehouses] : [];
                if (!current.find(w => Number(w.id) === Number(createdWarehouse.id))) {
                    current.push(createdWarehouse);
                }
                supplier.warehouses = current;
            }
            const idx = this.list.findIndex(s => Number(s.id) === Number(supplier.id));
            if (idx === -1) {
                this.list.push(supplier);
            } else {
                this.list[idx] = supplier;
            }
            this._syncLinkedWarehouses(supplier, createdWarehouse);
            return supplier;
        },
        async updateSupplier(id, payload) {
            this.initSync();
            const res = await axios.put(`/api/suppliers/${id}`, payload);
            const supplier = res.data.supplier;
            const createdWarehouse = res.data.created_warehouse || null;
            this.lastCreatedWarehouse = createdWarehouse;
            const idx = this.list.findIndex(s => Number(s.id) === Number(supplier.id));
            if (idx !== -1) {
                this.list[idx] = supplier;
            } else {
                this.list.push(supplier);
            }
            this._syncLinkedWarehouses(supplier, createdWarehouse);
            return supplier;
        },
        async deleteSupplier(id) {
            this.initSync();
            await axios.delete(`/api/suppliers/${id}`);
            const sid = Number(id);
            this.list = this.list.filter(e => Number(e.id) !== sid);
            try {
                const warehouseStore = useWarehouse();
                warehouseStore.list = (warehouseStore.list || []).map((w) =>
                    Number(w.supplier_id) === sid ? { ...w, supplier_id: null, supplier: null } : w
                );
            } catch (e) { /* ignore */ }
        },
        async checkPlafond(supplierId, date = null, amount = 0) {
            if (!supplierId) return null;
            const params = {};
            if (date) params.date = date;
            if (amount !== undefined && amount !== null) params.amount = amount;
            const res = await axios.get(`/api/suppliers/${supplierId}/check-plafond`, { params });
            return res.data;
        },
        delete(supplier) {
            this.list = this.list.filter(e => e.id != supplier.id);
        },
        update(supplier) {
            const idx = this.list.findIndex(s => Number(s.id) === Number(supplier.id));
            if (idx !== -1) this.list[idx] = { ...this.list[idx], ...supplier };
        },
        get_supplier_name_by_id(id) {
            const name = this.list.find(s => s.id == id)?.name;
            return name || 'N/A';
        }
    },
    getters: {
        getList: state => state.list,
        getMinList: state => state.list.map(e => ({ id: e.id, name: e.name }))
    }
});
