import { defineStore } from "pinia";
import { v4 as uuidv4 } from 'uuid';

const STORAGE_KEY = 'pinia_production_draft';

function round2(val) {
    const n = Number(val);
    if (!Number.isFinite(n)) return 0;
    return Math.round((n + Number.EPSILON) * 100) / 100;
}

function normalizePackageDetailItem(item = {}, existing = null) {
    const base = existing && typeof existing === 'object' ? existing : {};
    const merged = { ...base, ...(item && typeof item === 'object' ? item : {}) };
    const parsedNbrBox = parseFloat(merged.nbr_box);
    const safeNbrBox = Number.isFinite(parsedNbrBox) && parsedNbrBox >= 0 ? parsedNbrBox : 0;
    const rawMult = merged.multiplier !== undefined && merged.multiplier !== null && merged.multiplier !== ''
        ? parseFloat(merged.multiplier)
        : 1;
    const safeMultiplier = Number.isFinite(rawMult) && rawMult > 0 ? rawMult : 1;
    const consumedQuantity = round2(safeNbrBox * safeMultiplier);

    return {
        ...merged,
        _uid: merged._uid || uuidv4(),
        id: merged.id ?? null,
        package_type_id: merged.package_type_id !== undefined && merged.package_type_id !== null && merged.package_type_id !== ''
            ? Number(merged.package_type_id)
            : null,
        nbr_box: safeNbrBox,
        multiplier: safeMultiplier,
        consumed_quantity: consumedQuantity,
        warehouse_id: merged.warehouse_id !== undefined && merged.warehouse_id !== null && merged.warehouse_id !== ''
            ? Number(merged.warehouse_id)
            : null,
        notes: merged.notes ?? '',
    };
}

function parseBreakdownObject(val) {
    if (val && typeof val === 'object') return val;
    if (typeof val === 'string' && val.trim() !== '') {
        try {
            const parsed = JSON.parse(val);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
            return null;
        }
    }
    return null;
}

export const useProduction = defineStore("production", {
    state: () => ({
        production: null,
        productions: [],
        plafondCheckResult: null,
        estimated_packaging_cost: 0,
    }),
    actions: {
        add_production(categoryId) {
            this.estimated_packaging_cost = 0;
            this.production = {
                id: uuidv4(),
                date: new Date().toISOString().substr(0, 10),
                production_category_id: categoryId || null,
                reception_tracking_number: [],
                production_tracking_number: [],
                tracking_onp_numbers: [],
                production_type: null,
                charge_id: null,
                supplier_id: null,
                client_id: null,
                fishery_id: null,
                ship_id: null,
                origin_id: null,
                truck_ids: [],
                description: '',
                details: [],
                package_details: [],
                total_price: 0,
                total_weight: 0,
                total_packaging_consumed: 0,
                total_secondary_packaging_cost: 0,
                secondary_packaging_mode: 'none',
                secondary_packaging_breakdown: null,
            };
            this._persistDraft();
        },
        add_detail(detailCategoryId) {
            if (!this.production) return;
            this.production.details.push({
                _uid: uuidv4(),
                detail_production_category_id: detailCategoryId,
                article_description: '',
                stockable_type: null,
                stockable_id: null,
                weight: null,
                unit_price: null,
                total_price: null,
                package_type_id: null,
                nbr_box: null,
                warehouse_id: null,
                warehouse_operation: null,
                truck_id: null,
            });
        },
        remove_detail(uid) {
            if (!this.production) return;
            this.production.details = this.production.details.filter(d => d._uid !== uid);
            this.recalc_totals();
        },
        recalc_totals() {
            if (!this.production) return;
            this.production.total_price = this.production.details.reduce((sum, d) => sum + (parseFloat(d.total_price) || 0), 0);
            this.production.total_weight = this.production.details.reduce((sum, d) => sum + (parseFloat(d.weight) || 0), 0);
            this._persistDraft();
        },
        add_package_detail(item = {}) {
            if (!this.production) return;
            if (!Array.isArray(this.production.package_details)) {
                this.production.package_details = [];
            }
            this.production.package_details.push(normalizePackageDetailItem(item));
            this.recalc_packaging_totals();
        },
        update_package_detail(index, item = {}) {
            if (!this.production || !Array.isArray(this.production.package_details)) return;
            let targetIdx = -1;
            if (typeof index === 'number' && Number.isInteger(index) && index >= 0 && index < this.production.package_details.length) {
                targetIdx = index;
            } else if (typeof index === 'string') {
                targetIdx = this.production.package_details.findIndex(d => d._uid === index);
            }
            if (targetIdx === -1) return;
            const updated = normalizePackageDetailItem(item, this.production.package_details[targetIdx]);
            this.production.package_details.splice(targetIdx, 1, updated);
            this.recalc_packaging_totals();
        },
        remove_package_detail(index) {
            if (!this.production || !Array.isArray(this.production.package_details)) return;
            if (typeof index === 'number' && Number.isInteger(index) && index >= 0 && index < this.production.package_details.length) {
                this.production.package_details.splice(index, 1);
            } else if (typeof index === 'string') {
                this.production.package_details = this.production.package_details.filter(d => d._uid !== index);
            }
            this.recalc_packaging_totals();
        },
        recalc_packaging_totals() {
            if (!this.production) return;
            if (!Array.isArray(this.production.package_details)) {
                this.production.package_details = [];
            }
            let totalConsumed = 0;
            this.production.package_details.forEach((row) => {
                const nbrBox = parseFloat(row.nbr_box);
                const safeNbrBox = Number.isFinite(nbrBox) && nbrBox >= 0 ? nbrBox : 0;
                const rawMult = row.multiplier !== undefined && row.multiplier !== null && row.multiplier !== ''
                    ? parseFloat(row.multiplier)
                    : 1;
                const safeMult = Number.isFinite(rawMult) && rawMult > 0 ? rawMult : 1;
                const consumed = round2(safeNbrBox * safeMult);
                row.nbr_box = safeNbrBox;
                row.multiplier = safeMult;
                row.consumed_quantity = consumed;
                totalConsumed += consumed;
            });
            this.production.total_packaging_consumed = round2(totalConsumed);
            if (this.production.package_details.length === 0) {
                this.estimated_packaging_cost = 0;
            }
            this.production.secondary_packaging_mode = this.production.package_details.length > 0 ? 'manual' : 'none';
            this._persistDraft();
        },
        sync_secondary_packaging_mode() {
            if (!this.production) return 'none';
            const hasManual = Array.isArray(this.production.package_details) && this.production.package_details.length > 0;
            const mode = hasManual ? 'manual' : 'none';
            this.production.secondary_packaging_mode = mode;
            return mode;
        },
        apply_server_secondary_packaging(serverProd) {
            if (!this.production || !serverProd || typeof serverProd !== 'object') return;
            const breakdown = parseBreakdownObject(serverProd.secondary_packaging_breakdown);
            const hasManual = (
                serverProd.secondary_packaging_mode === 'manual'
                || breakdown?.mode === 'manual'
                || (Array.isArray(this.production.package_details) && this.production.package_details.length > 0)
            );
            this.production.secondary_packaging_mode = hasManual ? 'manual' : 'none';
            if (hasManual) {
                if (serverProd.total_secondary_packaging_cost !== undefined && serverProd.total_secondary_packaging_cost !== null) {
                    this.production.total_secondary_packaging_cost = round2(serverProd.total_secondary_packaging_cost);
                } else if (breakdown && breakdown.total_cost != null) {
                    this.production.total_secondary_packaging_cost = round2(breakdown.total_cost);
                }
                this.production.secondary_packaging_breakdown = breakdown && breakdown.mode !== 'automatic' ? breakdown : null;
            } else {
                this.production.total_secondary_packaging_cost = 0;
                this.production.secondary_packaging_breakdown = null;
            }
            if (serverProd.total_packaging_consumed !== undefined && serverProd.total_packaging_consumed !== null) {
                this.production.total_packaging_consumed = round2(serverProd.total_packaging_consumed);
            }
        },
        set_estimated_packaging_cost(val) {
            const num = Number(val);
            this.estimated_packaging_cost = Number.isFinite(num) && num > 0 ? round2(num) : 0;
        },
        reset() {
            this.production = null;
            this.plafondCheckResult = null;
            this.estimated_packaging_cost = 0;
            this.clearDraft();
        },
        reset_package_details() {
            if (!this.production) return;
            this.production.package_details = [];
            this.production.total_packaging_consumed = 0;
            this.estimated_packaging_cost = 0;
            this.production.secondary_packaging_mode = 'none';
            this._persistDraft();
        },
        _persistDraft() {
            try {
                const data = { production: this.production };
                sessionStorage.setItem(STORAGE_KEY, JSON.stringify(data));
            } catch (e) { /* quota exceeded */ }
        },
        _restoreDraft() {
            try {
                const raw = sessionStorage.getItem(STORAGE_KEY);
                if (raw) {
                    const data = JSON.parse(raw);
                    if (data.production) {
                        if (!Array.isArray(data.production.package_details)) {
                            data.production.package_details = [];
                        }
                        if (data.production.total_packaging_consumed === undefined || data.production.total_packaging_consumed === null) {
                            data.production.total_packaging_consumed = 0;
                        }
                        if (data.production.total_secondary_packaging_cost === undefined || data.production.total_secondary_packaging_cost === null) {
                            data.production.total_secondary_packaging_cost = 0;
                        }
                        data.production.secondary_packaging_mode = data.production.package_details.length > 0 ? 'manual' : 'none';
                        if (data.production.secondary_packaging_breakdown === undefined) {
                            data.production.secondary_packaging_breakdown = null;
                        }
                        this.production = data.production;
                    }
                }
            } catch (e) { /* corrupted */ }
        },
        clearDraft() {
            sessionStorage.removeItem(STORAGE_KEY);
        },
    },
    getters: {
        getProduction: state => state.production,
        hasManualPackages: state => Array.isArray(state.production?.package_details) && state.production.package_details.length > 0,
        getEstimatedPackagingCost: state => round2(state.estimated_packaging_cost),
    }
});
