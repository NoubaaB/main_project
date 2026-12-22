import { defineStore } from 'pinia';
import axios from 'axios';
import {
  extractWsPayload,
  getWsReconnectSeq,
  hasMissedWsSince,
} from '@/utils/wsTablePatch.js';

export const ACCOUNTING_FEC_MODELS = new Set([
  'AccountingEntry',
  'AccountingAccount',
  'AccountingAccountMapping',
  'AccountingFecSetting',
  'AccountingFecExport',
]);

export const ACCOUNTING_FEC_SOURCE_MODELS = new Set([
  'ClientInvoice',
  'SupplierInvoice',
  'ClientPayment',
  'SupplierPayment',
  'FiscalYearClosing',
  'ClientFiscalYearClosing',
  'RapportANouveau',
]);

/**
 * Parse filename from HTTP Content-Disposition header.
 * Prefers RFC 5987 `filename*=UTF-8''...` over plain `filename="..."`.
 */
export function parseContentDispositionFilename(disposition, fallback = 'FEC.csv') {
  const raw = String(disposition || '').trim();
  if (!raw) return fallback;

  let candidate = '';
  const rfc5987Match = raw.match(/filename\*\s*=\s*(?:UTF-8''|utf-8'')?([^;\r\n]+)/i);
  if (rfc5987Match && rfc5987Match[1]) {
    candidate = rfc5987Match[1].trim().replace(/^["']|["']$/g, '');
    try {
      candidate = decodeURIComponent(candidate);
    } catch {
      // keep raw candidate if malformed percent encoding
    }
  } else {
    const quotedMatch = raw.match(/filename\s*=\s*"([^"]+)"/i);
    if (quotedMatch && quotedMatch[1]) {
      candidate = quotedMatch[1].trim();
    } else {
      const plainMatch = raw.match(/filename\s*=\s*([^;\r\n]+)/i);
      if (plainMatch && plainMatch[1]) {
        candidate = plainMatch[1].trim().replace(/^["']|["']$/g, '');
      }
    }
  }

  const sanitized = candidate.replace(/[\\/]+/g, '_').trim();
  return sanitized || fallback;
}

/**
 * Parse axios error payloads cleanly, including 422/403 responses when `responseType: 'blob'`.
 */
export async function parseBlobErrorPayload(err) {
  const status = Number(err?.response?.status || 0);
  const rawData = err?.response?.data;

  const normalizeObject = (obj) => {
    let message = '';
    if (typeof obj?.message === 'string' && obj.message.trim()) {
      message = obj.message.trim();
    } else if (obj?.errors && typeof obj.errors === 'object') {
      const firstKey = Object.keys(obj.errors)[0];
      const firstVal = firstKey ? obj.errors[firstKey] : null;
      if (Array.isArray(firstVal) && firstVal[0]) message = String(firstVal[0]);
      else if (typeof firstVal === 'string') message = firstVal;
    }
    const blockers = Array.isArray(obj?.blockers) ? obj.blockers : [];
    return {
      status,
      message: message || err?.message || 'Request failed',
      blockers,
      errors: obj?.errors || null,
      raw: obj || null,
    };
  };

  if (rawData && typeof rawData === 'object' && typeof rawData.text === 'function') {
    try {
      const txt = await rawData.text();
      if (txt) {
        const parsed = JSON.parse(txt);
        if (parsed && typeof parsed === 'object') {
          return normalizeObject(parsed);
        }
      }
      return {
        status,
        message: txt?.trim() || err?.message || 'Request failed',
        blockers: [],
        errors: null,
        raw: null,
      };
    } catch {
      return {
        status,
        message: err?.message || 'Request failed',
        blockers: [],
        errors: null,
        raw: null,
      };
    }
  }

  if (rawData && typeof rawData === 'object') {
    return normalizeObject(rawData);
  }

  return {
    status,
    message: err?.message || 'Request failed',
    blockers: [],
    errors: null,
    raw: null,
  };
}

function extractApiError(err) {
  const data = err?.response?.data;
  if (data && typeof data === 'object') {
    if (data.errors && typeof data.errors === 'object') {
      const firstKey = Object.keys(data.errors)[0];
      const firstVal = firstKey ? data.errors[firstKey] : null;
      if (Array.isArray(firstVal) && firstVal[0]) return String(firstVal[0]);
      if (typeof firstVal === 'string' && firstVal) return firstVal;
    }
    if (typeof data.message === 'string' && data.message.trim()) {
      return data.message.trim();
    }
  }
  return err?.message || 'Error';
}

const _inFlightOverview = new Map();
const _inFlightMappings = new Map();
let _inFlightAccounts = null;
let _inFlightSettings = null;

export const useAccountingFec = defineStore('accountingFec', {
  state: () => ({
    selectedYear: new Date().getFullYear(),

    // Per-year overview cache
    overview: null,
    overviewByYear: {},
    overviewLoading: false,
    overviewError: null,

    // Entries list & pagination
    entries: {
      data: [],
      current_page: 1,
      last_page: 1,
      per_page: 25,
      total: 0,
    },
    entriesCache: {},
    entriesLoading: false,
    entriesError: null,
    journals: [],

    // Chart of accounts
    accounts: [],
    accountsLoaded: false,
    accountsSeq: null,
    accountsLoading: false,

    // Versioned per-fiscal-year mappings
    mappings: [],
    allRequiredConfirmed: false,
    mappingsByYear: {},
    mappingsLoading: false,

    // Configurable FEC format settings
    settings: null,
    settingsLoaded: false,
    settingsSeq: null,
    settingsLoading: false,

    // Action states
    validatingEntryKey: null,
    reversingEntryKey: null,
    creatingManualOd: false,
    savingAccount: false,
    savingMappings: false,
    confirmingMappings: false,
    savingSettings: false,
    backfilling: false,
    generatingOpening: false,
    exporting: false,
    exportModeInFlight: null,

    // Last structured outputs
    lastExportError: null,
    lastBackfillReport: null,
    lastOpeningReport: null,
    wsVersion: 0,
  }),

  getters: {
    preview: (state) => state.overview?.preview || null,
    fiscalYearStatus: (state) => state.overview?.fiscal_year_status || { supplier_closed: false, client_closed: false, is_closed: false },
    recentExports: (state) => state.overview?.recent_exports || [],
    companyInfo: (state) => state.overview?.company || {},
    isYearClosed: (state) => Boolean(state.overview?.fiscal_year_status?.is_closed),
    activeGeneralAccounts: (state) => (state.accounts || []).filter((a) => a.is_active !== false && !a.is_auxiliary),
    activeAccounts: (state) => (state.accounts || []).filter((a) => a.is_active !== false),
  },

  actions: {
    setSelectedYear(year) {
      const y = Number(year);
      if (Number.isInteger(y) && y >= 2000 && y <= 2100) {
        this.selectedYear = y;
      }
    },

    invalidateYearCache(year = null) {
      if (year === null || year === undefined) {
        this.overviewByYear = {};
        this.entriesCache = {};
        this.mappingsByYear = {};
        return;
      }
      const y = Number(year);
      if (this.overviewByYear[y]) {
        const next = { ...this.overviewByYear };
        delete next[y];
        this.overviewByYear = next;
      }
      if (this.mappingsByYear[y]) {
        const nextM = { ...this.mappingsByYear };
        delete nextM[y];
        this.mappingsByYear = nextM;
      }
      const nextEntries = {};
      for (const [k, v] of Object.entries(this.entriesCache || {})) {
        if (!k.startsWith(`${y}|`)) {
          nextEntries[k] = v;
        }
      }
      this.entriesCache = nextEntries;
    },

    async fetchOverview(year = null, { force = false } = {}) {
      const targetYear = Number(year || this.selectedYear || new Date().getFullYear());
      const cached = this.overviewByYear[targetYear];
      if (!force && cached && !hasMissedWsSince(cached.seq)) {
        this.overview = cached.data;
        if (cached.data?.settings && !this.settings) {
          this.settings = cached.data.settings;
        }
        return cached.data;
      }

      if (!force && _inFlightOverview.has(targetYear)) {
        return _inFlightOverview.get(targetYear);
      }

      this.overviewLoading = true;
      this.overviewError = null;
      const promise = (async () => {
        try {
          const { data } = await axios.get('/api/accounting/fec/overview', {
            params: { year: targetYear },
          });
          this.overviewByYear = {
            ...this.overviewByYear,
            [targetYear]: { data, seq: getWsReconnectSeq() },
          };
          if (targetYear === Number(this.selectedYear) || year === null) {
            this.overview = data;
          }
          if (data?.settings) {
            this.settings = data.settings;
            this.settingsLoaded = true;
            this.settingsSeq = getWsReconnectSeq();
          }
          return data;
        } catch (err) {
          this.overviewError = extractApiError(err);
          throw err;
        } finally {
          _inFlightOverview.delete(targetYear);
          this.overviewLoading = false;
        }
      })();

      _inFlightOverview.set(targetYear, promise);
      return promise;
    },

    async fetchEntries(params = {}, { force = false } = {}) {
      const targetYear = Number(params.year || this.selectedYear || new Date().getFullYear());
      const journal = String(params.journal || '').trim();
      const status = String(params.status || '').trim();
      const search = String(params.search || '').trim();
      const perPage = Number(params.per_page || 25);
      const page = Number(params.page || 1);
      const cacheKey = `${targetYear}|${journal}|${status}|${search}|${perPage}|${page}`;

      const cached = this.entriesCache[cacheKey];
      if (!force && cached && !hasMissedWsSince(cached.seq)) {
        this.entries = cached.entries;
        if (Array.isArray(cached.journals) && cached.journals.length) {
          this.journals = cached.journals;
        }
        return cached.entries;
      }

      this.entriesLoading = true;
      this.entriesError = null;
      try {
        const { data } = await axios.get('/api/accounting/fec/entries', {
          params: {
            year: targetYear,
            journal: journal || undefined,
            status: status || undefined,
            search: search || undefined,
            per_page: perPage,
            page,
          },
        });
        const paginated = data?.entries || {
          data: [],
          current_page: 1,
          last_page: 1,
          per_page: perPage,
          total: 0,
        };
        this.entries = paginated;
        if (Array.isArray(data?.journals)) {
          this.journals = data.journals;
        }
        this.entriesCache = {
          ...this.entriesCache,
          [cacheKey]: {
            entries: paginated,
            journals: this.journals,
            seq: getWsReconnectSeq(),
          },
        };
        return paginated;
      } catch (err) {
        this.entriesError = extractApiError(err);
        throw err;
      } finally {
        this.entriesLoading = false;
      }
    },

    async validateEntry(fiscalYear, entryNumber) {
      const key = `${fiscalYear}:${entryNumber}`;
      this.validatingEntryKey = key;
      try {
        const { data } = await axios.post(`/api/accounting/fec/entries/${fiscalYear}/${entryNumber}/validate`);
        if (data?.entry && Array.isArray(this.entries?.data)) {
          const idx = this.entries.data.findIndex(
            (e) => Number(e.fiscal_year) === Number(fiscalYear) && Number(e.entry_number) === Number(entryNumber)
          );
          if (idx !== -1) {
            this.entries.data.splice(idx, 1, { ...this.entries.data[idx], ...data.entry });
          }
        }
        this.invalidateYearCache(fiscalYear);
        return data;
      } finally {
        if (this.validatingEntryKey === key) {
          this.validatingEntryKey = null;
        }
      }
    },

    async reverseEntry(fiscalYear, entryNumber, payload) {
      const key = `${fiscalYear}:${entryNumber}`;
      this.reversingEntryKey = key;
      try {
        const { data } = await axios.post(`/api/accounting/fec/entries/${fiscalYear}/${entryNumber}/reverse`, payload);
        this.invalidateYearCache(fiscalYear);
        return data;
      } finally {
        if (this.reversingEntryKey === key) {
          this.reversingEntryKey = null;
        }
      }
    },

    async createManualOd(payload) {
      this.creatingManualOd = true;
      try {
        const { data } = await axios.post('/api/accounting/fec/entries/manual-od', payload);
        this.invalidateYearCache(payload?.fiscal_year || this.selectedYear);
        return data;
      } finally {
        this.creatingManualOd = false;
      }
    },

    async fetchAccounts({ force = false } = {}) {
      if (!force && this.accountsLoaded && !hasMissedWsSince(this.accountsSeq)) {
        return this.accounts;
      }
      if (!force && _inFlightAccounts) {
        return _inFlightAccounts;
      }
      this.accountsLoading = true;
      _inFlightAccounts = (async () => {
        try {
          const { data } = await axios.get('/api/accounting/fec/accounts');
          this.accounts = Array.isArray(data?.accounts) ? data.accounts : [];
          if (Array.isArray(data?.journals) && data.journals.length) {
            this.journals = data.journals;
          }
          this.accountsLoaded = true;
          this.accountsSeq = getWsReconnectSeq();
          return this.accounts;
        } finally {
          _inFlightAccounts = null;
          this.accountsLoading = false;
        }
      })();
      return _inFlightAccounts;
    },

    async createAccount(payload) {
      this.savingAccount = true;
      try {
        const { data } = await axios.post('/api/accounting/fec/accounts', payload);
        if (data?.account) {
          this.accounts = [...this.accounts, data.account].sort((a, b) =>
            String(a.code || '').localeCompare(String(b.code || ''))
          );
        }
        return data;
      } finally {
        this.savingAccount = false;
      }
    },

    async updateAccount(id, payload) {
      this.savingAccount = true;
      try {
        const { data } = await axios.put(`/api/accounting/fec/accounts/${id}`, payload);
        if (data?.account) {
          const idx = this.accounts.findIndex((a) => Number(a.id) === Number(id));
          if (idx !== -1) {
            this.accounts.splice(idx, 1, data.account);
          }
        }
        this.invalidateYearCache();
        return data;
      } finally {
        this.savingAccount = false;
      }
    },

    async fetchMappings(year = null, { force = false } = {}) {
      const targetYear = Number(year || this.selectedYear || new Date().getFullYear());
      const cached = this.mappingsByYear[targetYear];
      if (!force && cached && !hasMissedWsSince(cached.seq)) {
        this.mappings = cached.mappings;
        this.allRequiredConfirmed = cached.allRequiredConfirmed;
        return cached.mappings;
      }
      if (!force && _inFlightMappings.has(targetYear)) {
        return _inFlightMappings.get(targetYear);
      }

      this.mappingsLoading = true;
      const promise = (async () => {
        try {
          const { data } = await axios.get('/api/accounting/fec/mappings', {
            params: { year: targetYear },
          });
          const list = Array.isArray(data?.mappings) ? data.mappings : [];
          const confirmed = Boolean(data?.all_required_confirmed);
          this.mappingsByYear = {
            ...this.mappingsByYear,
            [targetYear]: {
              mappings: list,
              allRequiredConfirmed: confirmed,
              seq: getWsReconnectSeq(),
            },
          };
          if (targetYear === Number(this.selectedYear) || year === null) {
            this.mappings = list;
            this.allRequiredConfirmed = confirmed;
          }
          return list;
        } finally {
          _inFlightMappings.delete(targetYear);
          this.mappingsLoading = false;
        }
      })();
      _inFlightMappings.set(targetYear, promise);
      return promise;
    },

    async saveMappings(payload) {
      this.savingMappings = true;
      try {
        const { data } = await axios.put('/api/accounting/fec/mappings', payload);
        const yr = Number(data?.fiscal_year || payload?.fiscal_year || this.selectedYear);
        const list = Array.isArray(data?.mappings) ? data.mappings : this.mappings;
        const allConf = data?.all_required_confirmed !== undefined
          ? Boolean(data.all_required_confirmed)
          : list.filter((m) => m.required !== false).every((m) => Boolean(m.is_confirmed) && m.account_is_active !== false);
        this.mappings = list;
        this.allRequiredConfirmed = allConf;
        this.mappingsByYear = {
          ...this.mappingsByYear,
          [yr]: { mappings: list, allRequiredConfirmed: allConf, seq: getWsReconnectSeq() },
        };
        this.invalidateYearCache(yr);
        return data;
      } finally {
        this.savingMappings = false;
      }
    },

    async confirmMappings(payload) {
      this.confirmingMappings = true;
      try {
        const { data } = await axios.post('/api/accounting/fec/mappings/confirm', payload);
        const yr = Number(data?.fiscal_year || payload?.fiscal_year || this.selectedYear);
        const list = Array.isArray(data?.mappings) ? data.mappings : this.mappings;
        const allConf = data?.all_required_confirmed !== undefined
          ? Boolean(data.all_required_confirmed)
          : list.filter((m) => m.required !== false).every((m) => Boolean(m.is_confirmed) && m.account_is_active !== false);
        this.mappings = list;
        this.allRequiredConfirmed = allConf;
        this.mappingsByYear = {
          ...this.mappingsByYear,
          [yr]: { mappings: list, allRequiredConfirmed: allConf, seq: getWsReconnectSeq() },
        };
        this.invalidateYearCache(yr);
        return data;
      } finally {
        this.confirmingMappings = false;
      }
    },

    async fetchSettings({ force = false } = {}) {
      if (!force && this.settingsLoaded && !hasMissedWsSince(this.settingsSeq)) {
        return this.settings;
      }
      if (!force && _inFlightSettings) {
        return _inFlightSettings;
      }
      this.settingsLoading = true;
      _inFlightSettings = (async () => {
        try {
          const { data } = await axios.get('/api/accounting/fec/settings');
          this.settings = data?.settings || null;
          this.settingsLoaded = true;
          this.settingsSeq = getWsReconnectSeq();
          return this.settings;
        } finally {
          _inFlightSettings = null;
          this.settingsLoading = false;
        }
      })();
      return _inFlightSettings;
    },

    async saveSettings(payload) {
      this.savingSettings = true;
      try {
        const { data } = await axios.put('/api/accounting/fec/settings', payload);
        if (data?.settings) {
          this.settings = data.settings;
          this.settingsLoaded = true;
          this.settingsSeq = getWsReconnectSeq();
        }
        this.invalidateYearCache();
        return data;
      } finally {
        this.savingSettings = false;
      }
    },

    async runBackfill(payload) {
      this.backfilling = true;
      try {
        const { data } = await axios.post('/api/accounting/fec/backfill', payload);
        this.lastBackfillReport = {
          fiscal_year: data?.fiscal_year ?? payload?.fiscal_year,
          dry_run: Boolean(data?.dry_run),
          report: data?.report || {},
          ran_at: new Date().toISOString(),
        };
        if (!data?.dry_run) {
          this.invalidateYearCache(payload?.fiscal_year || this.selectedYear);
        }
        return data;
      } finally {
        this.backfilling = false;
      }
    },

    async generateOpeningBalances(fiscalYear) {
      this.generatingOpening = true;
      try {
        const { data } = await axios.post('/api/accounting/fec/opening-balances', {
          fiscal_year: Number(fiscalYear),
        });
        this.lastOpeningReport = {
          fiscal_year: data?.fiscal_year ?? Number(fiscalYear),
          report: data?.report || {},
          ran_at: new Date().toISOString(),
        };
        this.invalidateYearCache(fiscalYear);
        return data;
      } finally {
        this.generatingOpening = false;
      }
    },

    async exportFec(year = null, mode = 'complete') {
      const targetYear = Number(year || this.selectedYear || new Date().getFullYear());
      const safeMode = mode === 'partial' ? 'partial' : 'complete';
      this.exporting = true;
      this.exportModeInFlight = safeMode;
      this.lastExportError = null;

      try {
        const res = await axios.get('/api/accounting/fec/export', {
          params: { year: targetYear, mode: safeMode },
          responseType: 'blob',
        });

        const contentType = String(res?.headers?.['content-type'] || '').toLowerCase();
        if (contentType.includes('application/json') && res?.data && typeof res.data.text === 'function') {
          const txt = await res.data.text();
          let parsed = null;
          try { parsed = JSON.parse(txt); } catch { /* ignore */ }
          const structured = {
            ok: false,
            status: Number(res.status || 422),
            message: parsed?.message || 'FEC export blocked',
            blockers: Array.isArray(parsed?.blockers) ? parsed.blockers : [],
            errors: parsed?.errors || null,
          };
          this.lastExportError = structured;
          return structured;
        }

        const fallbackName = safeMode === 'partial'
          ? `PARTIAL-FEC-${targetYear}.csv`
          : `FEC-${targetYear}.csv`;
        const filename = parseContentDispositionFilename(
          res?.headers?.['content-disposition'],
          fallbackName
        );

        if (typeof window !== 'undefined' && typeof document !== 'undefined' && typeof URL?.createObjectURL === 'function') {
          const blobUrl = URL.createObjectURL(res.data);
          const link = document.createElement('a');
          link.href = blobUrl;
          link.download = filename;
          document.body.appendChild(link);
          link.click();
          document.body.removeChild(link);
          setTimeout(() => {
            try {
              URL.revokeObjectURL(blobUrl);
            } catch {
              // ignore
            }
          }, 1500);
        }

        this.invalidateYearCache(targetYear);
        return {
          ok: true,
          filename,
          mode: res?.headers?.['x-fec-export-mode'] || safeMode,
          fiscal_year: targetYear,
          sha256: res?.headers?.['x-fec-file-sha256'] || res?.headers?.['x-fec-sha256'] || null,
          entry_count: res?.headers?.['x-fec-entry-count'] !== undefined ? Number(res.headers['x-fec-entry-count']) : null,
          line_count: res?.headers?.['x-fec-line-count'] !== undefined ? Number(res.headers['x-fec-line-count']) : null,
        };
      } catch (err) {
        const parsed = await parseBlobErrorPayload(err);
        const structured = {
          ok: false,
          status: parsed.status,
          message: parsed.message,
          blockers: parsed.blockers,
          errors: parsed.errors,
        };
        this.lastExportError = structured;
        return structured;
      } finally {
        this.exporting = false;
        this.exportModeInFlight = null;
      }
    },

    handleWsUpdate(data) {
      if (!data) return;
      const { model, recordData } = extractWsPayload(data);
      const normalized = String(model || '').split(/[\\/]/).pop();
      const targetYear = Number(recordData?.fiscal_year || recordData?.year || 0);

      if (normalized === 'AccountingAccount') {
        this.accountsLoaded = false;
        this.invalidateYearCache();
      } else if (normalized === 'AccountingFecSetting') {
        this.settingsLoaded = false;
        if (recordData && typeof recordData === 'object' && recordData.separator) {
          this.settings = { ...(this.settings || {}), ...recordData };
        }
        this.invalidateYearCache();
      } else if (normalized === 'AccountingAccountMapping') {
        if (targetYear > 0) this.invalidateYearCache(targetYear);
        else this.invalidateYearCache();
      } else if (normalized === 'AccountingEntry' || normalized === 'AccountingFecExport') {
        if (targetYear > 0) this.invalidateYearCache(targetYear);
        else this.invalidateYearCache();
      } else if (ACCOUNTING_FEC_SOURCE_MODELS.has(normalized)) {
        if (targetYear > 0) this.invalidateYearCache(targetYear);
        else this.invalidateYearCache();
      } else {
        return;
      }

      this.wsVersion += 1;
    },
  },
});
