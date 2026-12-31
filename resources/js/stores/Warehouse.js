import axios from "axios";
import { defineStore } from "pinia";
import mitt from "@/plugins/mitt";
import { extractWsPayload } from "@/utils/wsTablePatch.js";
import { useClient } from "./Client";
import { useSupplier } from "./Supplier";
import { normalizeStockType } from "@/utils/warehouseSelectHelper";

let _warehouseSyncBound = false;
let _warehousesFetchInFlight = null;
let _categoriesFetchInFlight = null;

const HUB_SYNC_MODELS = new Set([
    "Warehouse",
    "WarehouseBalance",
    "WarehouseBalanceOperation",
    "StockLot",
    "StockLotMovement",
    "FishTypeWap",
    "FishTypePrice",
    "GuanoTypePrice",
    "Inventory",
    "WarehouseTransfer",
    "Charge",
    "Production",
    "DetailProduction",
    "DetailProductionPackage",
    "PackageSecondaryConfig",
    "PackageTypePrice",
    "Shipping",
    "Client",
    "SejourRate",
]);

export function isPackagingWarehouse(w) {
    return Boolean(w?.is_carton_source) || String(w?.warehouse_type || "").toLowerCase() === "packagetype";
}

export const useWarehouse = defineStore("warehouse", {
    state: () => ({
        list: [],
        categories: [],
        loading: false,
        categoriesLoading: false,
        hubVersion: 0,
        lotVersion: 0,
    }),
    actions: {
        /**
         * Ensure real-time WS listener keeps cached warehouses, categories, and partner links in sync.
         */
        initSync() {
            if (_warehouseSyncBound) return;
            _warehouseSyncBound = true;
            mitt.on("model-changed", (data) => {
                if (!data || !data.model) return;
                const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = extractWsPayload(data);
                if (HUB_SYNC_MODELS.has(model)) {
                    this.hubVersion += 1;
                    this.lotVersion += 1;
                }
                if (model === "Warehouse") {
                    if (isBulk || isBulkSummary || (requiresRefresh && !recordId)) {
                        this.fetchWarehouses();
                    } else if (action === "deleted") {
                        if (recordId) {
                            this.removeWarehouse(recordId);
                        } else {
                            this.fetchWarehouses();
                        }
                    } else if (recordData && typeof recordData === "object" && (recordId || Number(recordData.id || 0))) {
                        this.upsertWarehouse({ ...recordData, id: recordId || Number(recordData.id) });
                    } else {
                        this.fetchWarehouses();
                    }
                } else if (model === "WarehouseCategory") {
                    this.fetchCategories(true);
                } else if (model === "SejourRate") {
                    this.fetchWarehouses();
                } else if (model === "Client" && action === "deleted") {
                    if (isBulk || isBulkSummary || !recordId) {
                        this.fetchWarehouses();
                    } else {
                        this.list = this.list.map((w) =>
                            Number(w.client_id) === recordId
                                ? { ...w, client_id: null, client: null }
                                : w
                        );
                    }
                } else if (model === "Supplier" && action === "deleted") {
                    if (isBulk || isBulkSummary || !recordId) {
                        this.fetchWarehouses();
                    } else {
                        this.list = this.list.map((w) =>
                            Number(w.supplier_id) === recordId
                                ? { ...w, supplier_id: null, supplier: null }
                                : w
                        );
                    }
                }
            });
        },

        bumpLotVersion() {
            this.lotVersion += 1;
            this.hubVersion += 1;
        },

        async fetchWarehouses(params = {}) {
            this.initSync();
            const isDefaultQuery = !params || Object.keys(params).length === 0;
            if (isDefaultQuery && _warehousesFetchInFlight) {
                return _warehousesFetchInFlight;
            }
            this.loading = true;
            const task = (async () => {
                try {
                    const res = await axios.get("/api/warehouses", { params });
                    const warehouses = res.data.warehouses || [];
                    if (isDefaultQuery) {
                        this.list = warehouses;
                    }
                    return warehouses;
                } catch (e) {
                    console.error("[useWarehouse] fetch error:", e);
                    return [];
                } finally {
                    this.loading = false;
                    if (isDefaultQuery) {
                        _warehousesFetchInFlight = null;
                    }
                }
            })();
            if (isDefaultQuery) {
                _warehousesFetchInFlight = task;
            }
            return task;
        },

        async fetchCategories(force = false) {
            this.initSync();
            if (!force && Array.isArray(this.categories) && this.categories.length > 0) {
                return this.categories;
            }
            if (_categoriesFetchInFlight) {
                return _categoriesFetchInFlight;
            }
            this.categoriesLoading = true;
            _categoriesFetchInFlight = (async () => {
                try {
                    const res = await axios.get("/api/warehouse-categories");
                    this.categories = res.data.warehouse_categories || res.data.categories || [];
                    return this.categories;
                } catch (e) {
                    console.error("[useWarehouse] fetchCategories error:", e);
                    return [];
                } finally {
                    this.categoriesLoading = false;
                    _categoriesFetchInFlight = null;
                }
            })();
            return _categoriesFetchInFlight;
        },

        upsertWarehouse(warehouse) {
            if (!warehouse || !warehouse.id) return;
            const id = Number(warehouse.id);
            const idx = this.list.findIndex((w) => Number(w.id) === id);
            if (idx !== -1) {
                this.list[idx] = { ...this.list[idx], ...warehouse };
            } else {
                this.list.push(warehouse);
            }
            this._syncPartnerRelations(this.list[idx !== -1 ? idx : this.list.length - 1], false);
        },

        removeWarehouse(id) {
            const numId = Number(id);
            const existing = this.list.find((w) => Number(w.id) === numId);
            this.list = this.list.filter((w) => Number(w.id) !== numId);
            this._syncPartnerRelations(existing || { id: numId }, true);
        },

        async createWarehouse(payload) {
            this.initSync();
            const res = await axios.post("/api/warehouses", payload);
            const warehouse = res.data.warehouse;
            if (warehouse) {
                this.upsertWarehouse(warehouse);
            }
            return warehouse;
        },

        async updateWarehouse(id, payload) {
            this.initSync();
            const res = await axios.put(`/api/warehouses/${id}`, payload);
            const warehouse = res.data.warehouse;
            if (warehouse) {
                this.upsertWarehouse(warehouse);
            }
            return warehouse;
        },

        async deleteWarehouse(id) {
            this.initSync();
            await axios.delete(`/api/warehouses/${id}`);
            this.removeWarehouse(id);
        },

        _syncPartnerRelations(warehouse, removed = false) {
            if (!warehouse || !warehouse.id) return;
            try {
                const clientStore = useClient();
                if (typeof clientStore.syncWarehouseRelation === "function") {
                    clientStore.syncWarehouseRelation(warehouse, removed);
                }
            } catch (e) { /* ignore */ }
            try {
                const supplierStore = useSupplier();
                if (typeof supplierStore.syncWarehouseRelation === "function") {
                    supplierStore.syncWarehouseRelation(warehouse, removed);
                }
            } catch (e) { /* ignore */ }
        },
    },
    getters: {
        getList: (state) => state.list,
        getMinList: (state) => state.list.map((e) => ({ id: e.id, name: e.name })),
        getCategories: (state) => state.categories,
        companyWarehouses: (state) => state.list.filter((w) => normalizeStockType(w?.stock_type) === "company"),
        thirdPartyWarehouses: (state) => state.list.filter((w) => normalizeStockType(w?.stock_type) === "third_party"),
        merchandiseWarehouses: (state) => state.list.filter((w) => normalizeStockType(w?.stock_type) !== "spare_parts"),
        sparePartsWarehouses: (state) => state.list.filter((w) => normalizeStockType(w?.stock_type) === "spare_parts"),
        companyStockWarehouses: (state) =>
            state.list.filter((w) => normalizeStockType(w?.stock_type) === "company" && !isPackagingWarehouse(w)),
        clientStockWarehouses: (state) =>
            state.list.filter((w) => normalizeStockType(w?.stock_type) === "third_party" && !isPackagingWarehouse(w)),
        packagingWarehouses: (state) =>
            state.list.filter((w) => normalizeStockType(w?.stock_type) !== "spare_parts" && isPackagingWarehouse(w)),
        getByClientId: (state) => (clientId) => {
            if (!clientId) return [];
            return state.list.filter(
                (w) => normalizeStockType(w?.stock_type) !== "spare_parts" && Number(w.client_id) === Number(clientId)
            );
        },
        getBySupplierId: (state) => (supplierId) => {
            if (!supplierId) return [];
            return state.list.filter(
                (w) => normalizeStockType(w?.stock_type) !== "spare_parts" && Number(w.supplier_id) === Number(supplierId)
            );
        },
    },
});
