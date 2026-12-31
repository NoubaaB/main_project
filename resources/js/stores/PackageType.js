import axios from "axios";
import { defineStore } from "pinia";
import { normalizeYmd } from "@/utils/wsTablePatch.js";

export const VALID_PRICE_FIELDS = Object.freeze([
    "purchase_unit_price",
    "selling_unit_price",
    "production_unit_price",
]);

const FIELD_ALIAS_MAP = Object.freeze({
    purchase: "purchase_unit_price",
    selling: "selling_unit_price",
    production: "production_unit_price",
    purchase_unit_price: "purchase_unit_price",
    selling_unit_price: "selling_unit_price",
    production_unit_price: "production_unit_price",
});

let _pricesFetchInFlight = null;

export function resetPackageTypePricesInFlight() {
    _pricesFetchInFlight = null;
}

export function normalizePriceField(field) {
    if (!field || typeof field !== "string") return null;
    return FIELD_ALIAS_MAP[field.trim()] || null;
}

export function getTodayYmd() {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, "0");
    const d = String(now.getDate()).padStart(2, "0");
    return `${y}-${m}-${d}`;
}

export function round2(value) {
    const n = Number(value);
    if (!Number.isFinite(n)) return 0;
    const sign = n < 0 ? -1 : 1;
    const rounded = (sign * Math.round((Math.abs(n) + 1e-12) * 100)) / 100;
    return rounded === 0 ? 0 : rounded;
}

function toNullableNumber(value) {
    if (value === null || value === undefined || value === "") return null;
    const num = Number(value);
    return Number.isFinite(num) ? num : null;
}

export function normalizePriceRule(row) {
    if (!row || typeof row !== "object") return null;
    const id = Number(row.id || 0);
    const packageTypeId = Number(row.package_type_id || 0);
    if (!Number.isFinite(id) || id <= 0 || !Number.isFinite(packageTypeId) || packageTypeId <= 0) {
        return null;
    }
    const dateStart = normalizeYmd(row.date_start) || null;
    const dateEnd = row.date_end ? normalizeYmd(row.date_end) || null : null;
    return {
        ...row,
        id,
        package_type_id: packageTypeId,
        date_start: dateStart,
        date_end: dateEnd,
        is_ongoing: dateEnd === null,
        purchase_unit_price: toNullableNumber(row.purchase_unit_price),
        selling_unit_price: toNullableNumber(row.selling_unit_price),
        production_unit_price: toNullableNumber(row.production_unit_price),
        is_readonly: Boolean(row.is_readonly),
        notes: row.notes !== null && row.notes !== undefined ? String(row.notes) : null,
    };
}

function sortPriceRulesDesc(rows) {
    return [...rows].sort((a, b) => {
        const dsA = a.date_start || "";
        const dsB = b.date_start || "";
        if (dsA !== dsB) return dsA < dsB ? 1 : -1;
        return Number(b.id || 0) - Number(a.id || 0);
    });
}

function compareRulePriority(a, b) {
    // Returns positive if `a` beats `b`
    const aDated = a.date_end !== null && a.date_end !== undefined && a.date_end !== "";
    const bDated = b.date_end !== null && b.date_end !== undefined && b.date_end !== "";
    if (aDated !== bDated) return aDated ? 1 : -1;

    const aStart = normalizeYmd(a.date_start) || "";
    const bStart = normalizeYmd(b.date_start) || "";
    if (aStart !== bStart) return aStart > bStart ? 1 : -1;

    return Number(a.id || 0) - Number(b.id || 0);
}

/**
 * Pure deterministic resolver matching backend `PackageTypePrice::resolveRuleFromCollection`.
 * Prefers dated active rules (`date_end !== null`) over ongoing active rules (`date_end === null`),
 * then newest `date_start DESC`, then highest `id DESC`.
 * Filters per-role (`rule[field] !== null`) so dated single-role overrides inherit other roles.
 */
export function resolvePriceRuleFromList(rules, packageTypeId, dateStr, field) {
    if (!Array.isArray(rules) || rules.length === 0) return null;
    const pkgId = Number(packageTypeId || 0);
    if (!Number.isFinite(pkgId) || pkgId <= 0) return null;

    const fieldKey = normalizePriceField(field);
    if (!fieldKey) return null;

    const refYmd = dateStr ? normalizeYmd(dateStr) : getTodayYmd();
    if (!refYmd) return null;

    let bestRule = null;
    for (let i = 0; i < rules.length; i++) {
        const rule = rules[i];
        if (!rule || Number(rule.package_type_id) !== pkgId) continue;

        const fieldVal = toNullableNumber(rule[fieldKey]);
        if (fieldVal === null) continue;

        const ruleStart = normalizeYmd(rule.date_start);
        if (!ruleStart || ruleStart > refYmd) continue;

        const ruleEnd = rule.date_end ? normalizeYmd(rule.date_end) : null;
        if (ruleEnd !== null && ruleEnd < refYmd) continue;

        if (!bestRule || compareRulePriority(rule, bestRule) > 0) {
            bestRule = rule;
        }
    }

    return bestRule;
}

export const usePackageType = defineStore("PackageType", {
    state: () => {
        return {
            list: [],
            model: {
                name: "",
                size: "",
                description: "",
                type_emballage: null,
            },
            prices: [],
            pricesLoaded: false,
            pricesLoading: false,
            priceVersion: 0,
        };
    },
    actions: {
        addPackage: function (_package) {
            this.list.push(_package);
        },
        deletePackage: function (_package) {
            this.list = this.list.filter((e) => e.id != _package.id);
        },
        updatePackage: function (_package) {
            if (!_package || !_package.id) return;
            const idx = this.list.findIndex((e) => Number(e.id) === Number(_package.id));
            if (idx !== -1) {
                this.list.splice(idx, 1, { ...this.list[idx], ..._package });
            }
        },

        setPrices(rows) {
            const list = Array.isArray(rows) ? rows : [];
            const dedup = new Map();
            for (const row of list) {
                const normalized = normalizePriceRule(row);
                if (normalized) {
                    dedup.set(normalized.id, normalized);
                }
            }
            this.prices = sortPriceRulesDesc(Array.from(dedup.values()));
            this.pricesLoaded = true;
            this.priceVersion += 1;
            return this.prices;
        },

        async ensurePricesLoaded(force = false) {
            if (!force && this.pricesLoaded) {
                return this.prices;
            }
            if (!force && _pricesFetchInFlight) {
                return _pricesFetchInFlight;
            }
            this.pricesLoading = true;
            const req = axios
                .get("/api/package-type-prices")
                .then((res) => {
                    const data = res?.data;
                    const rows =
                        data?.package_type_prices ??
                        data?.prices ??
                        (Array.isArray(data?.data) ? data.data : Array.isArray(data) ? data : []);
                    this.setPrices(rows);
                    return this.prices;
                })
                .catch((err) => {
                    console.warn("[usePackageType] ensurePricesLoaded failed:", err);
                    return this.prices;
                })
                .finally(() => {
                    this.pricesLoading = false;
                    if (_pricesFetchInFlight === req) {
                        _pricesFetchInFlight = null;
                    }
                });
            _pricesFetchInFlight = req;
            return req;
        },

        patchPriceFromWs(action, recordId, recordData) {
            let resolvedAction = action;
            let resolvedId = recordId;
            let resolvedData = recordData;
            if (action && typeof action === "object") {
                resolvedAction = action.action;
                resolvedId = action.record_id ?? action.id ?? action.record_data?.id;
                resolvedData = action.record_data ?? action.data ?? null;
            }

            const act = String(resolvedAction || "").toLowerCase();
            const targetId = Number(resolvedId || resolvedData?.id || 0);

            if (act === "refresh" || act.startsWith("bulk")) {
                this.ensurePricesLoaded(true).catch(() => {});
                return;
            }

            if (act === "deleted") {
                if (!targetId) return;
                const before = this.prices.length;
                const next = this.prices.filter((r) => Number(r.id) !== targetId);
                if (next.length !== before) {
                    this.prices = next;
                    this.priceVersion += 1;
                }
                return;
            }

            if (act === "created" || act === "updated") {
                if (!resolvedData || typeof resolvedData !== "object") {
                    this.ensurePricesLoaded(true).catch(() => {});
                    return;
                }
                const normalized = normalizePriceRule({
                    ...resolvedData,
                    id: targetId || resolvedData.id,
                });
                if (!normalized) return;

                const idx = this.prices.findIndex((r) => Number(r.id) === normalized.id);
                const next = [...this.prices];
                if (idx !== -1) {
                    next.splice(idx, 1, { ...next[idx], ...normalized });
                } else {
                    next.push(normalized);
                }
                this.prices = sortPriceRulesDesc(next);
                this.pricesLoaded = true;
                this.priceVersion += 1;
            }
        },

        resolvePriceRule(packageTypeId, dateStr, field) {
            return resolvePriceRuleFromList(this.prices, packageTypeId, dateStr, field);
        },

        resolveUnitPrice(packageTypeId, dateStr, field) {
            const fieldKey = normalizePriceField(field);
            if (!fieldKey) return null;
            const rule = this.resolvePriceRule(packageTypeId, dateStr, fieldKey);
            if (!rule) return null;
            const val = toNullableNumber(rule[fieldKey]);
            return val !== null ? Number(val) : null;
        },

        getCurrentPricesForPackage(packageTypeId, dateStr = null) {
            const refDate = dateStr ? normalizeYmd(dateStr) : getTodayYmd();
            const purchaseRule = this.resolvePriceRule(packageTypeId, refDate, "purchase_unit_price");
            const sellingRule = this.resolvePriceRule(packageTypeId, refDate, "selling_unit_price");
            const productionRule = this.resolvePriceRule(packageTypeId, refDate, "production_unit_price");
            return {
                purchase: purchaseRule ? Number(purchaseRule.purchase_unit_price) : null,
                selling: sellingRule ? Number(sellingRule.selling_unit_price) : null,
                production: productionRule ? Number(productionRule.production_unit_price) : null,
                purchaseIsReadonly: Boolean(purchaseRule?.is_readonly),
                sellingIsReadonly: Boolean(sellingRule?.is_readonly),
                productionIsReadonly: Boolean(productionRule?.is_readonly),
                purchaseRule,
                sellingRule,
                productionRule,
            };
        },

        checkPriceMismatch(packageTypeId, dateStr, field, enteredUnitPrice) {
            const fieldKey = normalizePriceField(field);
            const rule = fieldKey ? this.resolvePriceRule(packageTypeId, dateStr, fieldKey) : null;
            const expected = rule ? toNullableNumber(rule[fieldKey]) : null;
            const is_readonly = rule ? Boolean(rule.is_readonly) : false;
            const actual = toNullableNumber(enteredUnitPrice);

            if (expected === null || actual === null) {
                return {
                    expected,
                    is_readonly,
                    mismatch: false,
                    diff: null,
                    direction: null,
                    rule,
                };
            }

            const expectedRounded = round2(expected);
            const actualRounded = round2(actual);
            const diffCents = Math.round(actualRounded * 100) - Math.round(expectedRounded * 100);
            const mismatch = Math.abs(diffCents) >= 1;
            const diff = mismatch ? round2(actual - expected) : 0;
            const direction = mismatch ? (diffCents > 0 ? "higher" : "lower") : null;

            return {
                expected,
                is_readonly,
                mismatch,
                diff,
                direction,
                rule,
            };
        },
    },
    getters: {
        getList: (state) => state.list,
        getPricesForPackage: (state) => (packageTypeId) => {
            const pkgId = Number(packageTypeId || 0);
            if (!pkgId) return [];
            return state.prices.filter((r) => Number(r.package_type_id) === pkgId);
        },
    },
});
