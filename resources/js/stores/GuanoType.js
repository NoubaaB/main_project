import axios from "axios";
import { defineStore } from "pinia";
import { normalizeYmd } from "@/utils/wsTablePatch.js";

export const VALID_GUANO_PRICE_MODULES = Object.freeze([
    "charge",
    "production",
    "shipping",
]);

const MODULE_ALIAS_MAP = Object.freeze({
    charge: "charge",
    charges: "charge",
    production: "production",
    productions: "production",
    shipping: "shipping",
    shippings: "shipping",
});

let _pricesFetchInFlight = null;

export function resetGuanoTypePricesInFlight() {
    _pricesFetchInFlight = null;
}

export function normalizeGuanoPriceModule(module) {
    if (!module || typeof module !== "string") return null;
    return MODULE_ALIAS_MAP[module.trim().toLowerCase()] || null;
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

export function normalizeCategoryIds(raw) {
    if (raw === null || raw === undefined || raw === "") return null;
    let source = raw;
    if (typeof source === "string") {
        try {
            source = JSON.parse(source);
        } catch {
            return null;
        }
    }
    if (!Array.isArray(source) || source.length === 0) return null;
    const set = new Set();
    for (let i = 0; i < source.length; i++) {
        const n = Number(source[i]);
        if (Number.isInteger(n) && n > 0) {
            set.add(n);
        }
    }
    if (set.size === 0) return null;
    return Array.from(set).sort((a, b) => a - b);
}

export function normalizeGuanoPriceRule(row) {
    if (!row || typeof row !== "object") return null;
    const id = Number(row.id || 0);
    const guanoTypeId = Number(row.guano_type_id || 0);
    const moduleKey = normalizeGuanoPriceModule(row.module);
    const unitPrice = toNullableNumber(row.unit_price);
    if (
        !Number.isFinite(id) ||
        id <= 0 ||
        !Number.isFinite(guanoTypeId) ||
        guanoTypeId <= 0 ||
        !moduleKey ||
        unitPrice === null
    ) {
        return null;
    }

    const dateStart = normalizeYmd(row.date_start) || null;
    const dateEnd = row.date_end ? normalizeYmd(row.date_end) || null : null;
    const categoryIds = normalizeCategoryIds(row.category_ids);

    return {
        ...row,
        id,
        guano_type_id: guanoTypeId,
        module: moduleKey,
        category_ids: categoryIds,
        scope: categoryIds === null ? "global" : "categories",
        date_start: dateStart,
        date_end: dateEnd,
        is_ongoing: dateEnd === null,
        unit_price: unitPrice,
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

function getRuleTierRank(rule) {
    const isCatSpecific = Array.isArray(rule.category_ids) && rule.category_ids.length > 0;
    const isDated = rule.date_end !== null && rule.date_end !== undefined && rule.date_end !== "";
    // 4-tier priority:
    // (1) Category-specific Dated    -> rank 4
    // (2) Category-specific Ongoing  -> rank 3
    // (3) Module-wide Dated          -> rank 2
    // (4) Module-wide Ongoing        -> rank 1
    if (isCatSpecific && isDated) return 4;
    if (isCatSpecific && !isDated) return 3;
    if (!isCatSpecific && isDated) return 2;
    return 1;
}

function compareRulePriority(a, b) {
    // Returns positive if `a` beats `b`
    const tierDiff = getRuleTierRank(a) - getRuleTierRank(b);
    if (tierDiff !== 0) return tierDiff;

    const aStart = normalizeYmd(a.date_start) || "";
    const bStart = normalizeYmd(b.date_start) || "";
    if (aStart !== bStart) return aStart > bStart ? 1 : -1;

    return Number(a.id || 0) - Number(b.id || 0);
}

/**
 * Pure deterministic resolver matching backend `GuanoTypePrice::resolveRuleFromCollection` 1-to-1.
 *
 * 4-tier precedence:
 *   1. Category-specific Dated   (`categoryId` in `category_ids`, `date_end !== null`)
 *   2. Category-specific Ongoing (`categoryId` in `category_ids`, `date_end === null`)
 *   3. Module-wide Dated         (`category_ids` empty/null, `date_end !== null`)
 *   4. Module-wide Ongoing       (`category_ids` empty/null, `date_end === null`)
 *
 * Tie-break within each tier: newest `date_start DESC`, then highest `id DESC`.
 */
export function resolveGuanoPriceRuleFromList(rules, guanoTypeId, module, categoryId = null, dateStr = null) {
    if (!Array.isArray(rules) || rules.length === 0) return null;

    const gtId = Number(guanoTypeId || 0);
    if (!Number.isFinite(gtId) || gtId <= 0) return null;

    const modKey = normalizeGuanoPriceModule(module);
    if (!modKey) return null;

    const refYmd = dateStr ? normalizeYmd(dateStr) : getTodayYmd();
    if (!refYmd) return null;

    const parsedCat = categoryId !== null && categoryId !== undefined && categoryId !== "" ? Number(categoryId) : null;
    const targetCatId = parsedCat !== null && Number.isInteger(parsedCat) && parsedCat > 0 ? parsedCat : null;

    let bestRule = null;
    let bestCandidate = null;
    for (let i = 0; i < rules.length; i++) {
        const rule = rules[i];
        if (!rule || Number(rule.guano_type_id) !== gtId) continue;
        if (normalizeGuanoPriceModule(rule.module) !== modKey) continue;

        const priceVal = toNullableNumber(rule.unit_price);
        if (priceVal === null) continue;

        const ruleStart = normalizeYmd(rule.date_start);
        if (!ruleStart || ruleStart > refYmd) continue;

        const ruleEnd = rule.date_end ? normalizeYmd(rule.date_end) : null;
        if (ruleEnd !== null && ruleEnd < refYmd) continue;

        const catIds = normalizeCategoryIds(rule.category_ids);
        if (catIds !== null) {
            // Category-specific rule applies strictly when targetCatId is present in category_ids
            if (targetCatId === null || !catIds.includes(targetCatId)) continue;
        }

        const candidate = {
            ...rule,
            category_ids: catIds,
            date_start: ruleStart,
            date_end: ruleEnd,
        };

        if (!bestCandidate || compareRulePriority(candidate, bestCandidate) > 0) {
            bestCandidate = candidate;
            bestRule = rule;
        }
    }

    return bestRule;
}

export function resolveGuanoUnitPriceFromList(rules, guanoTypeId, module, categoryId = null, dateStr = null) {
    const rule = resolveGuanoPriceRuleFromList(rules, guanoTypeId, module, categoryId, dateStr);
    if (!rule) return null;
    const val = toNullableNumber(rule.unit_price);
    return val !== null ? Number(val) : null;
}

export function checkGuanoPriceMismatchFromList(rules, guanoTypeId, module, categoryId = null, dateStr = null, enteredUnitPrice = null) {
    const rule = resolveGuanoPriceRuleFromList(rules, guanoTypeId, module, categoryId, dateStr);
    const expected = rule ? toNullableNumber(rule.unit_price) : null;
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
}

export function getCurrentGuanoPricesFromList(rules, guanoTypeId, dateStr = null) {
    const refDate = dateStr ? normalizeYmd(dateStr) : getTodayYmd();
    const gtId = Number(guanoTypeId || 0);

    const buildModuleSnapshot = (mod) => {
        const rule = resolveGuanoPriceRuleFromList(rules, gtId, mod, null, refDate);
        let categoryRulesCount = 0;
        if (gtId > 0 && refDate && Array.isArray(rules)) {
            for (let i = 0; i < rules.length; i++) {
                const r = rules[i];
                if (!r || Number(r.guano_type_id) !== gtId) continue;
                if (normalizeGuanoPriceModule(r.module) !== mod) continue;
                const catIds = normalizeCategoryIds(r.category_ids);
                if (catIds === null) continue;
                const rStart = normalizeYmd(r.date_start);
                if (!rStart || rStart > refDate) continue;
                const rEnd = r.date_end ? normalizeYmd(r.date_end) : null;
                if (rEnd !== null && rEnd < refDate) continue;
                categoryRulesCount += 1;
            }
        }
        const unitPriceVal = rule ? toNullableNumber(rule.unit_price) : null;
        return {
            rule,
            unit_price: unitPriceVal !== null ? Number(unitPriceVal) : null,
            is_readonly: rule ? Boolean(rule.is_readonly) : false,
            categoryRulesCount,
        };
    };

    return {
        charge: buildModuleSnapshot("charge"),
        production: buildModuleSnapshot("production"),
        shipping: buildModuleSnapshot("shipping"),
    };
}

export const useGuanoType = defineStore("GuanoType", {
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
        addGuano: function (_guano) {
            this.list.push(_guano);
        },
        deleteGuano: function (_guano) {
            this.list = this.list.filter((e) => e.id != _guano.id);
        },
        updateGuano: function (_guano) {
            if (!_guano || !_guano.id) return;
            const index = this.list.findIndex((e) => Number(e.id) === Number(_guano.id));
            if (index !== -1) this.list.splice(index, 1, { ...this.list[index], ..._guano });
        },

        setPrices(rows) {
            const list = Array.isArray(rows) ? rows : [];
            const dedup = new Map();
            for (const row of list) {
                const normalized = normalizeGuanoPriceRule(row);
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
                .get("/api/guano-type-prices")
                .then((res) => {
                    const data = res?.data;
                    const rows =
                        data?.guano_type_prices ??
                        data?.prices ??
                        (Array.isArray(data?.data) ? data.data : Array.isArray(data) ? data : []);
                    this.setPrices(rows);
                    return this.prices;
                })
                .catch((err) => {
                    console.warn("[useGuanoType] ensurePricesLoaded failed:", err);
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

        async fetchPrices(params = {}) {
            const isDefaultQuery = !params || Object.keys(params).length === 0;
            this.pricesLoading = true;
            try {
                const res = await axios.get("/api/guano-type-prices", isDefaultQuery ? undefined : { params });
                const data = res?.data;
                const rows =
                    data?.guano_type_prices ??
                    data?.prices ??
                    (Array.isArray(data?.data) ? data.data : Array.isArray(data) ? data : []);
                if (isDefaultQuery) {
                    return this.setPrices(rows);
                }
                return sortPriceRulesDesc(rows.map(normalizeGuanoPriceRule).filter(Boolean));
            } finally {
                this.pricesLoading = false;
            }
        },

        async addPrice(payload) {
            const res = await axios.post("/api/guano-type-prices", payload);
            const saved = res?.data?.guano_type_price ?? res?.data?.data ?? res?.data;
            if (saved && saved.id) {
                this.patchPriceFromWs("created", saved.id, saved);
            }
            return saved;
        },

        async updatePrice(id, payload) {
            const res = await axios.put(`/api/guano-type-prices/${id}`, payload);
            const saved = res?.data?.guano_type_price ?? res?.data?.data ?? res?.data;
            if (saved && saved.id) {
                this.patchPriceFromWs("updated", saved.id, saved);
            }
            return saved;
        },

        async deletePrice(id) {
            const res = await axios.delete(`/api/guano-type-prices/${id}`);
            this.patchPriceFromWs("deleted", id, null);
            return res?.data;
        },

        upsertPriceFromSocket(price) {
            if (!price || typeof price !== "object") return;
            this.patchPriceFromWs("updated", price.id, price);
        },

        removePriceFromSocket(id) {
            this.patchPriceFromWs("deleted", id, null);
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
                const normalized = normalizeGuanoPriceRule({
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

        resolvePriceRule(guanoTypeId, module, categoryId = null, dateStr = null) {
            return resolveGuanoPriceRuleFromList(this.prices, guanoTypeId, module, categoryId, dateStr);
        },

        resolveUnitPrice(guanoTypeId, module, categoryId = null, dateStr = null) {
            return resolveGuanoUnitPriceFromList(this.prices, guanoTypeId, module, categoryId, dateStr);
        },

        getCurrentPricesForGuano(guanoTypeId, dateStr = null) {
            return getCurrentGuanoPricesFromList(this.prices, guanoTypeId, dateStr);
        },

        checkPriceMismatch(guanoTypeId, module, categoryId = null, dateStr = null, enteredUnitPrice = null) {
            return checkGuanoPriceMismatchFromList(this.prices, guanoTypeId, module, categoryId, dateStr, enteredUnitPrice);
        },
    },
    getters: {
        getList: (state) => state.list,
        getPricesForGuano: (state) => (guanoTypeId) => {
            const gtId = Number(guanoTypeId || 0);
            if (!gtId) return [];
            return state.prices.filter((r) => Number(r.guano_type_id) === gtId);
        },
    },
});
