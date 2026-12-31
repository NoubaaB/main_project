import axios from "axios";
import { defineStore } from "pinia";
import { normalizeYmd } from "@/utils/wsTablePatch.js";

export const VALID_FISH_PRICE_MODULES = Object.freeze([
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

export function resetFishTypePricesInFlight() {
    _pricesFetchInFlight = null;
}

export function normalizeFishPriceModule(module) {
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

export function normalizeFishPriceRule(row) {
    if (!row || typeof row !== "object") return null;
    const id = Number(row.id || 0);
    const fishTypeId = Number(row.fish_type_id || 0);
    const moduleKey = normalizeFishPriceModule(row.module);
    const unitPrice = toNullableNumber(row.unit_price);
    if (
        !Number.isFinite(id) ||
        id <= 0 ||
        !Number.isFinite(fishTypeId) ||
        fishTypeId <= 0 ||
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
        fish_type_id: fishTypeId,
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
 * Pure deterministic resolver matching backend `FishTypePrice::resolveRuleFromCollection` 1-to-1.
 *
 * 4-tier precedence:
 *   1. Category-specific Dated   (`categoryId` in `category_ids`, `date_end !== null`)
 *   2. Category-specific Ongoing (`categoryId` in `category_ids`, `date_end === null`)
 *   3. Module-wide Dated         (`category_ids` empty/null, `date_end !== null`)
 *   4. Module-wide Ongoing       (`category_ids` empty/null, `date_end === null`)
 *
 * Tie-break within each tier: newest `date_start DESC`, then highest `id DESC`.
 */
export function resolveFishPriceRuleFromList(rules, fishTypeId, module, categoryId = null, dateStr = null) {
    if (!Array.isArray(rules) || rules.length === 0) return null;

    const ftId = Number(fishTypeId || 0);
    if (!Number.isFinite(ftId) || ftId <= 0) return null;

    const modKey = normalizeFishPriceModule(module);
    if (!modKey) return null;

    const refYmd = dateStr ? normalizeYmd(dateStr) : getTodayYmd();
    if (!refYmd) return null;

    const parsedCat = categoryId !== null && categoryId !== undefined && categoryId !== "" ? Number(categoryId) : null;
    const targetCatId = parsedCat !== null && Number.isInteger(parsedCat) && parsedCat > 0 ? parsedCat : null;

    let bestRule = null;
    let bestCandidate = null;
    for (let i = 0; i < rules.length; i++) {
        const rule = rules[i];
        if (!rule || Number(rule.fish_type_id) !== ftId) continue;
        if (normalizeFishPriceModule(rule.module) !== modKey) continue;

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

export const useFishType = defineStore("fish_types", {
    state: () => {
        return {
            list: [],
            model: {
                name_fr: "",
                name_en: "",
                name_es: "",
                name_in_invoice: "",
                scientific_name: "",
                image: "",
                description: "",
                process: "",
                type: null,
                fish_family_id: null,
                fish_process_type_id: null,
                productivity_color: "#1E88E5",
            },
            prices: [],
            pricesLoaded: false,
            pricesLoading: false,
            priceVersion: 0,
        };
    },
    actions: {
        addFishType: function (fish_type) {
            this.list.push(fish_type);
        },
        deleteFishType: function (fish_type) {
            this.list = this.list.filter((e) => e.id != fish_type.id);
        },
        updateFishType: function (fish_type) {
            if (!fish_type || !fish_type.id) return;
            const index = this.list.findIndex((e) => Number(e.id) === Number(fish_type.id));
            if (index !== -1) this.list.splice(index, 1, { ...this.list[index], ...fish_type });
        },

        setPrices(rows) {
            const list = Array.isArray(rows) ? rows : [];
            const dedup = new Map();
            for (const row of list) {
                const normalized = normalizeFishPriceRule(row);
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
                .get("/api/fish-type-prices")
                .then((res) => {
                    const data = res?.data;
                    const rows =
                        data?.fish_type_prices ??
                        data?.prices ??
                        (Array.isArray(data?.data) ? data.data : Array.isArray(data) ? data : []);
                    this.setPrices(rows);
                    return this.prices;
                })
                .catch((err) => {
                    console.warn("[useFishType] ensurePricesLoaded failed:", err);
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
                const normalized = normalizeFishPriceRule({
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

        resolvePriceRule(fishTypeId, module, categoryId = null, dateStr = null) {
            return resolveFishPriceRuleFromList(this.prices, fishTypeId, module, categoryId, dateStr);
        },

        resolveUnitPrice(fishTypeId, module, categoryId = null, dateStr = null) {
            const rule = this.resolvePriceRule(fishTypeId, module, categoryId, dateStr);
            if (!rule) return null;
            const val = toNullableNumber(rule.unit_price);
            return val !== null ? Number(val) : null;
        },

        getCurrentPricesForFish(fishTypeId, dateStr = null) {
            const refDate = dateStr ? normalizeYmd(dateStr) : getTodayYmd();
            const ftId = Number(fishTypeId || 0);

            const buildModuleSnapshot = (mod) => {
                const rule = this.resolvePriceRule(ftId, mod, null, refDate);
                let categoryRulesCount = 0;
                if (ftId > 0 && refDate && Array.isArray(this.prices)) {
                    for (let i = 0; i < this.prices.length; i++) {
                        const r = this.prices[i];
                        if (!r || Number(r.fish_type_id) !== ftId) continue;
                        if (normalizeFishPriceModule(r.module) !== mod) continue;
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
        },

        checkPriceMismatch(fishTypeId, module, categoryId, dateStr, enteredUnitPrice) {
            const rule = this.resolvePriceRule(fishTypeId, module, categoryId, dateStr);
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
        },
    },
    getters: {
        getList: (state) => state.list,
        getPricesForFish: (state) => (fishTypeId) => {
            const ftId = Number(fishTypeId || 0);
            if (!ftId) return [];
            return state.prices.filter((r) => Number(r.fish_type_id) === ftId);
        },
    },
});
