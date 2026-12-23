import axios from "axios";
import { defineStore } from "pinia";
import { useMain } from "./Main";
import i18n from '@/plugins/i18n';
import { normalizeYmd } from '@/utils/wsTablePatch';
import {
    gqlGetFortnightActivities,
    gqlGetFortnightActivitiesByDate,
    gqlGetFortnightDailyTotals,
    gqlGetFortnightSummary,
    gqlGetFortnightBreakdown,
    gqlGetWorkforceStatistics,
    gqlCreateFortnightActivity,
    gqlUpdateFortnightActivity,
    gqlDeleteFortnightActivity,
    gqlBulkDeleteFortnightActivities,
} from '@/services/appGraphql';

const YMD_RE = /^\d{4}-\d{2}-\d{2}$/;
const MAX_DATES_PER_REQUEST = 31;

// Concurrency guards so overlapping positional cell refreshes never overwrite newer
// responses or clobber a newly-switched month / workforce view.
let _fullFetchSeq = 0;
let _nonSilentFetchCount = 0;
let _dateSeq = 0;
const _dateVersions = new Map();

export function normalizeFortnightDates(dates) {
    if (!dates) return [];
    let rawList = [];
    if (typeof dates === 'string') {
        rawList = dates.split(',');
    } else if (dates instanceof Set) {
        rawList = Array.from(dates);
    } else if (Array.isArray(dates)) {
        rawList = dates;
    } else {
        rawList = [dates];
    }

    const unique = new Set();
    for (const item of rawList) {
        const ymd = normalizeYmd(item);
        if (ymd && YMD_RE.test(ymd)) {
            unique.add(ymd);
        }
    }
    return Array.from(unique).sort();
}

function normalizeWorkforceIds(workforceIds, workforceId = null) {
    const raw = [];
    if (Array.isArray(workforceIds)) {
        raw.push(...workforceIds);
    } else if (workforceIds !== null && workforceIds !== undefined && workforceIds !== '') {
        raw.push(workforceIds);
    }
    if (workforceId !== null && workforceId !== undefined && workforceId !== '') {
        raw.push(workforceId);
    }

    const seen = new Set();
    for (const item of raw) {
        const id = parseInt(item, 10);
        if (Number.isInteger(id) && id > 0) {
            seen.add(id);
        }
    }
    return Array.from(seen);
}

export function mergeActivitiesByDates(existingActivities, targetDates, fetchedActivities) {
    const dateSet = new Set(normalizeFortnightDates(targetDates));
    const current = Array.isArray(existingActivities) ? existingActivities : [];
    if (dateSet.size === 0) return [...current];

    const kept = current.filter((a) => !dateSet.has(normalizeYmd(a?.date)));

    const freshById = new Map();
    const freshNoId = [];
    for (const row of (Array.isArray(fetchedActivities) ? fetchedActivities : [])) {
        if (!row || typeof row !== 'object') continue;
        const ymd = normalizeYmd(row.date);
        if (!ymd || !dateSet.has(ymd)) continue;
        const normalizedRow = { ...row, date: ymd };
        const numId = Number(row.id);
        if (Number.isFinite(numId) && numId > 0) {
            freshById.set(numId, normalizedRow);
        } else {
            freshNoId.push(normalizedRow);
        }
    }

    const merged = [...kept, ...freshById.values(), ...freshNoId];
    merged.sort((a, b) => {
        const da = normalizeYmd(a?.date);
        const db = normalizeYmd(b?.date);
        if (da !== db) return da.localeCompare(db);
        return (Number(a?.id) || 0) - (Number(b?.id) || 0);
    });
    return merged;
}

export function mergeDailyTotalsByDates(existingDailyTotals, targetDates, fetchedDailyTotals) {
    const dateSet = new Set(normalizeFortnightDates(targetDates));
    const current = Array.isArray(existingDailyTotals) ? existingDailyTotals : [];
    if (dateSet.size === 0) return [...current];

    const kept = current.filter((dt) => !dateSet.has(normalizeYmd(dt?.date)));

    const freshRows = [];
    if (Array.isArray(fetchedDailyTotals)) {
        freshRows.push(...fetchedDailyTotals);
    } else if (fetchedDailyTotals && typeof fetchedDailyTotals === 'object') {
        for (const [k, v] of Object.entries(fetchedDailyTotals)) {
            if (v && typeof v === 'object') {
                freshRows.push({ date: v.date ?? k, ...v });
            }
        }
    }

    const freshByDate = new Map();
    for (const row of freshRows) {
        const ymd = normalizeYmd(row?.date);
        if (!ymd || !dateSet.has(ymd)) continue;
        const count = Number(row?.count ?? 0);
        if (!Number.isFinite(count) || count <= 0) continue;
        freshByDate.set(ymd, {
            ...row,
            date: ymd,
            total_price: Number(row?.total_price ?? 0),
            count,
        });
    }

    const merged = [...kept, ...freshByDate.values()];
    merged.sort((a, b) => normalizeYmd(a?.date).localeCompare(normalizeYmd(b?.date)));
    return merged;
}

function pruneOldDateVersions(currentSeq) {
    if (_dateVersions.size <= 200) return;
    const cutoff = currentSeq - 100;
    for (const [k, v] of _dateVersions.entries()) {
        if (v < cutoff) _dateVersions.delete(k);
    }
}

export const useFortnightActivity = defineStore("fortnight_activity", {
    state: () => {
        return {
            activities: [],
            dailyTotals: [],
            summary: {
                first_fortnight: { total: 0, working_days: 0 },
                second_fortnight: { total: 0, working_days: 0 },
                month_total: 0,
            },
            breakdown: { sections: [], corporals: [], workforces: [] },
            loading: false,
            main: useMain(),
        };
    },
    actions: {
        async fetchActivities(workforceIds, year, month, fortnightPeriod = null, options = {}) {
            let period = fortnightPeriod;
            let opts = options || {};
            if (fortnightPeriod && typeof fortnightPeriod === 'object') {
                opts = fortnightPeriod;
                period = null;
            }
            const silent = Boolean(opts?.silent);
            const myFullSeq = ++_fullFetchSeq;

            if (!silent) {
                _nonSilentFetchCount += 1;
                this.loading = true;
            }
            try {
                const ids = normalizeWorkforceIds(workforceIds);
                try {
                    const data = await gqlGetFortnightActivities({
                        year: year ? parseInt(year, 10) : null,
                        month: month ? parseInt(month, 10) : null,
                        workforce_ids: ids.length ? ids : null,
                        fortnight_period: period ? String(period) : null,
                    });
                    if (data && Array.isArray(data)) {
                        if (myFullSeq === _fullFetchSeq) {
                            this.activities = data;
                        }
                    } else {
                        throw new Error('GraphQL returned empty activities');
                    }
                } catch (e) {
                    console.warn('[GraphQL fallback to REST] fetchActivities:', e);
                    try {
                        const params = { year, month };
                        if (ids.length > 0) params.workforce_ids = ids;
                        if (period) params.fortnight_period = period;
                        const res = await axios.get('/api/fortnight-activities', { params });
                        if (myFullSeq === _fullFetchSeq) {
                            this.activities = res.data.activities || [];
                        }
                    } catch (err) {
                        console.error('Error fetching fortnight activities:', err);
                        if (myFullSeq === _fullFetchSeq && !silent) {
                            this.activities = [];
                        }
                    }
                }
            } finally {
                if (!silent) {
                    _nonSilentFetchCount = Math.max(0, _nonSilentFetchCount - 1);
                    if (_nonSilentFetchCount === 0) {
                        this.loading = false;
                    }
                }
            }
        },
        /**
         * Positionally refresh ONLY the specified `dates` (YYYY-MM-DD) without ever
         * toggling `this.loading`, so unaffected calendar cells stay untouched.
         *
         * @param {string|string[]|Set<string>} dates
         * @param {Object} [params]
         * @param {number|null} [params.year]
         * @param {number|null} [params.month]
         * @param {number[]|null} [params.workforceIds]
         * @param {number|null} [params.workforceId]
         * @param {string|null} [params.fortnightPeriod]
         * @param {boolean} [params.noWorkforceSelected]
         */
        async refreshDates(dates, params = {}) {
            const targetDates = normalizeFortnightDates(dates);
            if (targetDates.length === 0) {
                return {
                    mode: 'noop',
                    requestedDates: [],
                    appliedDates: [],
                    stale: false,
                    updated: false,
                };
            }

            const cleanIds = normalizeWorkforceIds(
                params?.workforceIds ?? params?.workforce_ids ?? null,
                params?.workforceId ?? params?.workforce_id ?? null
            );
            const hasExplicitOverview =
                typeof params?.noWorkforceSelected === 'boolean'
                    ? params.noWorkforceSelected
                    : (typeof params?.overview === 'boolean' ? params.overview : null);
            const isOverview = hasExplicitOverview !== null ? hasExplicitOverview : cleanIds.length === 0;
            const fortnightPeriod = params?.fortnightPeriod ?? params?.fortnight_period ?? null;

            const startFullSeq = _fullFetchSeq;
            const reqVer = ++_dateSeq;
            for (const ymd of targetDates) {
                _dateVersions.set(ymd, reqVer);
            }
            pruneOldDateVersions(reqVer);

            const chunks = [];
            for (let i = 0; i < targetDates.length; i += MAX_DATES_PER_REQUEST) {
                chunks.push(targetDates.slice(i, i + MAX_DATES_PER_REQUEST));
            }

            try {
                if (isOverview) {
                    const responses = await Promise.all(
                        chunks.map((chunk) =>
                            axios.get('/api/fortnight-activities/daily-totals', {
                                params: { dates: chunk },
                            })
                        )
                    );

                    if (startFullSeq !== _fullFetchSeq) {
                        return {
                            mode: 'overview',
                            requestedDates: targetDates,
                            appliedDates: [],
                            stale: true,
                            updated: false,
                        };
                    }

                    const freshDates = targetDates.filter((ymd) => _dateVersions.get(ymd) === reqVer);
                    if (freshDates.length === 0) {
                        return {
                            mode: 'overview',
                            requestedDates: targetDates,
                            appliedDates: [],
                            stale: true,
                            updated: false,
                        };
                    }

                    const fetchedRows = [];
                    for (const res of responses) {
                        const dt = res?.data?.daily_totals;
                        if (Array.isArray(dt)) {
                            fetchedRows.push(...dt);
                        } else if (dt && typeof dt === 'object') {
                            for (const [k, v] of Object.entries(dt)) {
                                if (v && typeof v === 'object') fetchedRows.push({ date: v.date ?? k, ...v });
                            }
                        }
                    }

                    this.dailyTotals = mergeDailyTotalsByDates(this.dailyTotals, freshDates, fetchedRows);
                    return {
                        mode: 'overview',
                        requestedDates: targetDates,
                        appliedDates: freshDates,
                        stale: false,
                        updated: true,
                        dailyTotals: this.dailyTotals,
                    };
                }

                // Workforce-selected mode
                const responses = await Promise.all(
                    chunks.map((chunk) => {
                        const reqParams = { dates: chunk };
                        if (cleanIds.length > 0) reqParams.workforce_ids = cleanIds;
                        if (fortnightPeriod) reqParams.fortnight_period = fortnightPeriod;
                        return axios.get('/api/fortnight-activities', { params: reqParams });
                    })
                );

                if (startFullSeq !== _fullFetchSeq) {
                    return {
                        mode: 'workforce',
                        requestedDates: targetDates,
                        appliedDates: [],
                        stale: true,
                        updated: false,
                    };
                }

                const freshDates = targetDates.filter((ymd) => _dateVersions.get(ymd) === reqVer);
                if (freshDates.length === 0) {
                    return {
                        mode: 'workforce',
                        requestedDates: targetDates,
                        appliedDates: [],
                        stale: true,
                        updated: false,
                    };
                }

                const fetchedActivities = [];
                for (const res of responses) {
                    const list = res?.data?.activities;
                    if (Array.isArray(list)) {
                        fetchedActivities.push(...list);
                    }
                }

                this.activities = mergeActivitiesByDates(this.activities, freshDates, fetchedActivities);
                return {
                    mode: 'workforce',
                    requestedDates: targetDates,
                    appliedDates: freshDates,
                    stale: false,
                    updated: true,
                    activities: this.activities,
                };
            } catch (err) {
                console.error('[FortnightActivity] refreshDates failed:', err);
                return {
                    mode: isOverview ? 'overview' : 'workforce',
                    requestedDates: targetDates,
                    appliedDates: [],
                    stale: false,
                    updated: false,
                    error: err,
                };
            }
        },
        async fetchSummary(params = {}, options = {}) {
            try {
                const { year, month, workforce_ids, workforce_id } = params;
                const ids = normalizeWorkforceIds(workforce_ids);
                const data = await gqlGetFortnightSummary({
                    year: parseInt(year, 10),
                    month: parseInt(month, 10),
                    workforce_ids: ids.length ? ids : null,
                    workforce_id: workforce_id ? parseInt(workforce_id, 10) : null,
                });
                if (data) {
                    this.summary = data;
                    return;
                }
                throw new Error('GraphQL returned empty summary');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] fetchSummary:', e);
                try {
                    const res = await axios.get('/api/fortnight-activities/summary', { params });
                    this.summary = res.data;
                } catch (err) {
                    console.error('Error fetching summary:', err);
                }
            }
        },
        async create(data, silent = false) {
            const upsertActivity = (act) => {
                if (!act) return;
                const actId = Number(act.id);
                const idx = Number.isFinite(actId) && actId > 0
                    ? this.activities.findIndex((a) => Number(a.id) === actId)
                    : -1;
                if (idx !== -1) {
                    this.activities[idx] = act;
                } else {
                    this.activities.push(act);
                }
            };
            try {
                const act = await gqlCreateFortnightActivity({
                    workforce_id: parseInt(data.workforce_id, 10),
                    date: data.date,
                    price: parseFloat(data.price),
                    section_id: data.section_id ? parseInt(data.section_id, 10) : null,
                    corporal_id: data.corporal_id ? parseInt(data.corporal_id, 10) : null,
                    is_fixed_price: Boolean(data.is_fixed_price),
                    fortnight_period: data.fortnight_period ? String(data.fortnight_period) : null,
                });
                if (act) {
                    upsertActivity(act);
                    if (!silent) this.main.add_snackbar({ show: true, message: i18n.global.t('activity_created'), color: 'success' });
                    return act;
                }
                throw new Error('GraphQL creation failed');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] create:', e);
                const res = await axios.post('/api/fortnight-activities', data);
                upsertActivity(res.data.activity);
                if (!silent) this.main.add_snackbar({ show: true, message: i18n.global.t('activity_created'), color: 'success' });
                return res.data.activity;
            }
        },
        async update(id, data) {
            const targetId = Number(id);
            try {
                const act = await gqlUpdateFortnightActivity({
                    id: String(id),
                    workforce_id: data.workforce_id ? parseInt(data.workforce_id, 10) : null,
                    date: data.date,
                    price: data.price !== undefined ? parseFloat(data.price) : null,
                    section_id: data.section_id ? parseInt(data.section_id, 10) : null,
                    corporal_id: data.corporal_id ? parseInt(data.corporal_id, 10) : null,
                    is_fixed_price: data.is_fixed_price !== undefined ? Boolean(data.is_fixed_price) : null,
                    fortnight_period: data.fortnight_period ? String(data.fortnight_period) : null,
                });
                if (act) {
                    const idx = this.activities.findIndex((a) => Number(a.id) === targetId);
                    if (idx !== -1) this.activities[idx] = act;
                    return act;
                }
                throw new Error('GraphQL update failed');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] update:', e);
                const res = await axios.put(`/api/fortnight-activities/${id}`, data);
                const idx = this.activities.findIndex((a) => Number(a.id) === targetId);
                if (idx !== -1) this.activities[idx] = res.data.activity;
                return res.data.activity;
            }
        },
        async remove(id) {
            const targetId = Number(id);
            try {
                const success = await gqlDeleteFortnightActivity(String(id));
                if (success) {
                    this.activities = this.activities.filter((a) => Number(a.id) !== targetId);
                    return;
                }
                throw new Error('GraphQL delete returned false');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] remove:', e);
                await axios.delete(`/api/fortnight-activities/${id}`);
                this.activities = this.activities.filter((a) => Number(a.id) !== targetId);
            }
        },
        async bulkDeleteByDate(workforceIds, date) {
            const targetYmd = normalizeYmd(date) || date;
            const cleanIds = normalizeWorkforceIds(workforceIds);
            const applyLocalDelete = () => {
                if (cleanIds.length > 0) {
                    const idSet = new Set(cleanIds);
                    this.activities = this.activities.filter((a) => {
                        const aDate = normalizeYmd(a?.date);
                        return !(idSet.has(Number(a?.workforce_id)) && aDate === targetYmd);
                    });
                } else {
                    this.activities = this.activities.filter((a) => normalizeYmd(a?.date) !== targetYmd);
                    this.dailyTotals = this.dailyTotals.filter((dt) => normalizeYmd(dt?.date) !== targetYmd);
                }
            };
            try {
                const result = await gqlBulkDeleteFortnightActivities({
                    date: targetYmd,
                    workforce_ids: cleanIds.length ? cleanIds : null,
                });
                const deletedCount = typeof result === 'number' ? result : Number(result?.deleted_count || 0);
                applyLocalDelete();
                return deletedCount;
            } catch (e) {
                console.warn('[GraphQL fallback to REST] bulkDeleteByDate:', e);
                const payload = { date: targetYmd };
                if (cleanIds.length > 0) payload.workforce_ids = cleanIds;
                const res = await axios.post('/api/fortnight-activities/bulk-delete', payload);
                applyLocalDelete();
                return res.data.deleted_count;
            }
        },
        /** Bulk delete activities across multiple dates */
        async bulkDeleteByDates(workforceIds, dates) {
            const normalizedDates = normalizeFortnightDates(dates);
            const dateSet = new Set(normalizedDates);
            const cleanIds = normalizeWorkforceIds(workforceIds);
            const applyLocalDelete = () => {
                if (cleanIds.length > 0) {
                    const idSet = new Set(cleanIds);
                    this.activities = this.activities.filter((a) => {
                        const aDate = normalizeYmd(a?.date);
                        return !(idSet.has(Number(a?.workforce_id)) && dateSet.has(aDate));
                    });
                } else {
                    this.activities = this.activities.filter((a) => !dateSet.has(normalizeYmd(a?.date)));
                    this.dailyTotals = this.dailyTotals.filter((dt) => !dateSet.has(normalizeYmd(dt?.date)));
                }
            };
            try {
                const result = await gqlBulkDeleteFortnightActivities({
                    dates: normalizedDates,
                    workforce_ids: cleanIds.length ? cleanIds : null,
                });
                const deletedCount = typeof result === 'number' ? result : Number(result?.deleted_count || 0);
                applyLocalDelete();
                return deletedCount;
            } catch (e) {
                console.warn('[GraphQL fallback to REST] bulkDeleteByDates:', e);
                const payload = { dates: normalizedDates };
                if (cleanIds.length > 0) payload.workforce_ids = cleanIds;
                const res = await axios.post('/api/fortnight-activities/bulk-delete', payload);
                applyLocalDelete();
                return res.data.deleted_count;
            }
        },
        async fetchDailyTotals(year, month, options = {}) {
            const silent = Boolean(options?.silent);
            const myFullSeq = ++_fullFetchSeq;

            if (!silent) {
                _nonSilentFetchCount += 1;
                this.loading = true;
            }
            try {
                try {
                    const data = await gqlGetFortnightDailyTotals({
                        year: parseInt(year, 10),
                        month: parseInt(month, 10),
                    });
                    if (data && Array.isArray(data)) {
                        if (myFullSeq === _fullFetchSeq) {
                            this.dailyTotals = data.map((dt) => ({
                                ...dt,
                                date: normalizeYmd(dt?.date) || dt?.date,
                            }));
                        }
                    } else {
                        throw new Error('GraphQL returned empty daily totals');
                    }
                } catch (e) {
                    console.warn('[GraphQL fallback to REST] fetchDailyTotals:', e);
                    try {
                        const res = await axios.get('/api/fortnight-activities/daily-totals', { params: { year, month } });
                        if (myFullSeq === _fullFetchSeq) {
                            this.dailyTotals = (res.data.daily_totals || []).map((dt) => ({
                                ...dt,
                                date: normalizeYmd(dt?.date) || dt?.date,
                            }));
                        }
                    } catch (err) {
                        console.error('Error fetching daily totals:', err);
                        if (myFullSeq === _fullFetchSeq && !silent) {
                            this.dailyTotals = [];
                        }
                    }
                }
            } finally {
                if (!silent) {
                    _nonSilentFetchCount = Math.max(0, _nonSilentFetchCount - 1);
                    if (_nonSilentFetchCount === 0) {
                        this.loading = false;
                    }
                }
            }
        },
        /** Fetch all activities for a specific date (used in overview detail dialog) */
        async fetchActivitiesByDate(date) {
            try {
                const data = await gqlGetFortnightActivitiesByDate(date);
                if (data && Array.isArray(data)) {
                    return data;
                }
                throw new Error('GraphQL returned empty activities for date');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] fetchActivitiesByDate:', e);
                try {
                    const res = await axios.get('/api/fortnight-activities/activities-by-date', { params: { date } });
                    return res.data.activities || [];
                } catch (err) {
                    console.error('Error fetching activities by date:', err);
                    return [];
                }
            }
        },
        async fetchBreakdown(params = {}, options = {}) {
            try {
                const { year, month, workforce_ids } = params;
                const ids = normalizeWorkforceIds(workforce_ids);
                const data = await gqlGetFortnightBreakdown({
                    year: parseInt(year, 10),
                    month: parseInt(month, 10),
                    workforce_ids: ids.length ? ids : null,
                });
                if (data) {
                    this.breakdown = data;
                    return;
                }
                throw new Error('GraphQL returned empty breakdown');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] fetchBreakdown:', e);
                try {
                    const res = await axios.get('/api/fortnight-activities/breakdown', { params });
                    this.breakdown = res.data;
                } catch (err) {
                    console.error('Error fetching breakdown:', err);
                }
            }
        },
        async fetchExportData(params = {}) {
            try {
                const res = await axios.get('/api/fortnight-activities/export', { params });
                return res.data.rows || [];
            } catch (e) {
                console.error('Error fetching export data:', e);
                return [];
            }
        },
        async fetchStatistics(params = {}) {
            try {
                const { date_start, date_end, workforce_ids, section_ids, corporal_ids } = params;
                const data = await gqlGetWorkforceStatistics({
                    date_start,
                    date_end,
                    workforce_ids: workforce_ids && workforce_ids.length ? workforce_ids.map(id => parseInt(id, 10)) : null,
                    section_ids: section_ids && section_ids.length ? section_ids.map(id => parseInt(id, 10)) : null,
                    corporal_ids: corporal_ids && corporal_ids.length ? corporal_ids.map(id => parseInt(id, 10)) : null,
                });
                if (data) {
                    return data;
                }
                throw new Error('GraphQL returned empty statistics');
            } catch (e) {
                console.warn('[GraphQL fallback to REST] fetchStatistics:', e);
                try {
                    const res = await axios.get('/api/fortnight-activities/statistics', { params });
                    return res.data;
                } catch (err) {
                    console.error('Error fetching statistics:', err);
                    return { daily: [], sections: [], corporals: [], grand_total: 0, total_activities: 0 };
                }
            }
        },
    },
    getters: {
        getActivities: state => state.activities,
        /** Group activities by date string for calendar rendering */
        activitiesByDate: state => {
            const map = {};
            state.activities.forEach(a => {
                const dateStr = normalizeYmd(a?.date) || (typeof a?.date === 'string' ? a.date.split('T')[0] : a?.date);
                if (!dateStr) return;
                if (!map[dateStr]) map[dateStr] = [];
                map[dateStr].push(a);
            });
            return map;
        },
        /** Map daily totals by date for the "all workforces" calendar view */
        dailyTotalsByDate: state => {
            const map = {};
            state.dailyTotals.forEach(dt => {
                const dateStr = normalizeYmd(dt?.date) || dt?.date;
                if (dateStr) map[dateStr] = dt;
            });
            return map;
        },
    }
});
