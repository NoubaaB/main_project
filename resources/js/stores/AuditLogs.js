import { defineStore } from 'pinia';
import axios from 'axios';
import { useAuth, hasExplicitRolePermission } from '@/stores/Auth';

export const REDACTED_SENTINEL = '[REDACTED]';
export const MAX_DATE_RANGE_DAYS = 366;
export const ALLOWED_PER_PAGE = Object.freeze([15, 25, 50, 100]);

export const AUDIT_EXPLICIT_PERMISSIONS = Object.freeze([
  'users.manage',
  'ai.mutations.view_audit',
  'accounting.fec.view',
  'ai_prompt.view',
]);

export const AUDIT_SOURCE_PERMISSION_MAP = Object.freeze({
  general_audit: 'users.manage',
  ai_mutations: 'ai.mutations.view_audit',
  accounting_journal: 'accounting.fec.view',
  ai_tool_calls: 'ai_prompt.view',
});

// Mirrors SPEC.md Table 4.1 default-deny module permission map for general_audit
export const GENERAL_AUDIT_MODEL_PERMISSION_MAP = Object.freeze({
  Charge: ['charges.view'],
  DetailCharge: ['charges.view'],
  ChargeReminder: ['charges.view'],
  Production: ['production.view'],
  DetailProduction: ['production.view'],
  QualityControl: ['quality_control.view', 'production.view'],
  QualityControlItem: ['quality_control.view', 'production.view'],
  Shipping: ['shippings.view'],
  DetailShipping: ['shippings.view'],
  Warehouse: ['warehouses.view'],
  WarehouseBalance: ['warehouses.view'],
  WarehouseBalanceOperation: ['warehouses.view'],
  WarehouseStockReset: ['warehouses.view'],
  SejourRate: ['warehouses.view'],
  StorageInvoice: ['warehouses.storage_invoices', 'warehouses.view'],
  StorageInvoiceLine: ['warehouses.storage_invoices', 'warehouses.view'],
  WarehouseTransfer: ['warehouse_transfers.view'],
  DetailWarehouseTransfer: ['warehouse_transfers.view'],
  Inventory: ['inventory.view'],
  DetailInventory: ['inventory.view'],
  SparePart: ['spare_parts.view'],
  SparePartCategory: ['spare_parts.view'],
  SparePartMovement: ['spare_parts.view'],
  SparePartInvoiceItem: ['spare_parts.view'],
  ClientInvoice: ['client_invoices.view', 'client_invoices.settlement'],
  ClientPayment: ['client_invoices.view', 'client_invoices.settlement'],
  ClientFiscalYearClosing: ['client_invoices.view', 'client_invoices.settlement'],
  ClientFiscalYearClosingLine: ['client_invoices.view', 'client_invoices.settlement'],
  SupplierInvoice: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  SupplierPayment: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  SupplierPaymentOrder: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  SupplierPaymentOrderInvoice: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  FiscalYearClosing: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  FiscalYearClosingLine: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  OrderTransfer: ['order_transfers.view'],
  OrderTransferBeneficiary: ['order_transfers.view'],
  RapportANouveau: ['accounting.chef', 'accounting.fec.view'],
  ProfitAndLossAccount: ['accounting.chef', 'accounting.fec.view'],
  AccountingEntry: ['accounting.fec.view'],
  AccountingAccount: ['accounting.fec.view'],
  AccountingAccountMapping: ['accounting.fec.view'],
  AccountingFecSetting: ['accounting.fec.view'],
  AccountingJournal: ['accounting.fec.view'],
  AccountingOpeningBalances: ['accounting.fec.view'],
  AccountingBackfill: ['accounting.fec.view'],
  FecExport: ['accounting.fec.view'],
  AccountingFecExport: ['accounting.fec.view'],
  Workforce: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  WorkforceMovement: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  WorkforceFortnightPayment: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  FortnightActivity: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  Corporal: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  Team: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  Section: ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
  RecordIssue: ['charges.view', 'production.view', 'shippings.view', 'warehouses.view'],
  WarehouseCategory: ['settings.warehouses', 'settings.manage', 'warehouses.view'],
  ChargeCategory: ['settings.charges', 'settings.manage', 'charges.view'],
  DetailChargeCategory: ['settings.charges', 'settings.manage', 'charges.view'],
  ShippingCategory: ['settings.shippings', 'settings.manage', 'shippings.view'],
  DetailShippingCategory: ['settings.shippings', 'settings.manage', 'shippings.view'],
  ProductionCategory: ['settings.production', 'settings.manage', 'production.view'],
  DetailProductionCategory: ['settings.production', 'settings.manage', 'production.view'],
  DetailInventoryCategory: ['settings.inventory_categories', 'settings.manage', 'inventory.view'],
  WarehouseTransferCategory: ['settings.transfer_categories', 'settings.manage', 'warehouse_transfers.view'],
  FishType: ['settings.fish', 'settings.manage'],
  FishFamily: ['settings.fish', 'settings.manage'],
  FishProcessType: ['settings.fish', 'settings.manage'],
  FishTypeWap: ['settings.fish', 'settings.manage'],
  GuanoType: ['settings.guano', 'settings.manage'],
  PackageType: ['settings.packages', 'settings.manage'],
  PackageTypeComponent: ['settings.packages', 'settings.manage'],
  PackageTypeStock: ['settings.packages', 'settings.manage'],
  PackageSecondaryConfig: ['settings.packages', 'settings.manage'],
  BankName: ['settings.banks', 'settings.manage'],
  CompanySetting: ['settings.company', 'settings.manage'],
  InvoiceLayoutSetting: ['settings.company', 'settings.manage'],
  FortnightSetting: ['settings.fortnight', 'settings.manage'],
  CustomChart: ['settings.charts', 'settings.manage', 'dashboard.view'],
  CustomChartSeries: ['settings.charts', 'settings.manage', 'dashboard.view'],
  StaticCharge: ['settings.static_charges', 'settings.manage'],
  CostConfiguration: ['settings.cost_configuration', 'settings.manage'],
  Supplier: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  Client: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  MergedProvider: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  Fishery: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  Ship: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  Origin: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  Truck: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  Formula: ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
  User: ['users.manage', 'users.roles'],
  Role: ['users.manage', 'users.roles'],
  AiToolCall: ['ai_prompt.view'],
  AiAttachment: ['ai_prompt.view'],
  AiConversation: ['ai_prompt.view'],
  AiMessage: ['ai_prompt.view'],
  AiTrigger: ['ai_prompt.view'],
  AiTriggerLog: ['ai_prompt.view'],
  AiTriggerAlert: ['ai_prompt.view'],
  AiProactiveRun: ['ai_prompt.view'],
  AiProactiveReport: ['ai_prompt.view'],
  AiChangeEvaluation: ['ai_prompt.view'],
  AiProactiveAlert: ['ai_prompt.view'],
  AiMutationAuditLog: ['ai.mutations.view_audit'],
  AiMutationProposal: ['ai.mutations.view_audit'],
  AiDataEntryBatch: ['ai.mutations.view_audit'],
  AiDataEntryChunk: ['ai.mutations.view_audit'],
});

function pad2(n) {
  return String(n).padStart(2, '0');
}

export function formatLocalYmd(date) {
  if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
    const now = new Date();
    return `${now.getFullYear()}-${pad2(now.getMonth() + 1)}-${pad2(now.getDate())}`;
  }
  return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`;
}

export function getDefaultAuditFilters() {
  const now = new Date();
  const start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 29);
  return {
    date_from: formatLocalYmd(start),
    date_to: formatLocalYmd(now),
    page: 1,
    per_page: 25,
    search: '',
    actor_id: null,
    action: null,
    entity_type: null,
    event_type: null,
    module_key: null,
    result_status: null,
    fiscal_year: null,
    journal_code: null,
    status: null,
    tool_name: null,
  };
}

export function hasAnyAuditPermission(auth) {
  if (!auth) return false;
  return AUDIT_EXPLICIT_PERMISSIONS.some((perm) => hasExplicitRolePermission(auth, perm));
}

export function computeAuthBindingKey(auth) {
  const user = auth?.user;
  if (!user || user.is_active === false || !user.role) {
    return '';
  }
  const perms = Array.isArray(user.role.permissions)
    ? [...user.role.permissions].map(String).sort().join('|')
    : '';
  return `${user.id}:${user.role.id ?? '0'}:${perms}`;
}

export function isRelevantAuditModelEvent(modelName, auth, activeSource = null) {
  const normalized = String(modelName || '').split(/[\\/]/).pop().trim();
  if (!normalized) return false;
  if (normalized === 'PasswordResetLog') return false;
  if (!hasAnyAuditPermission(auth)) return false;

  if (activeSource === 'ai_mutations') {
    return normalized === 'AiMutationAuditLog' && hasExplicitRolePermission(auth, 'ai.mutations.view_audit');
  }
  if (activeSource === 'accounting_journal') {
    return normalized === 'AccountingEntry' && hasExplicitRolePermission(auth, 'accounting.fec.view');
  }
  if (activeSource === 'ai_tool_calls') {
    return normalized === 'AiToolCall' && hasExplicitRolePermission(auth, 'ai_prompt.view');
  }
  if (activeSource === 'general_audit') {
    if (!hasExplicitRolePermission(auth, 'users.manage')) return false;
    const requiredAny = GENERAL_AUDIT_MODEL_PERMISSION_MAP[normalized];
    if (!requiredAny || !requiredAny.length) return false;
    return requiredAny.some((perm) => hasExplicitRolePermission(auth, perm));
  }

  // No specific activeSource passed: check if user is authorized for this model in any audit source
  if (normalized === 'AiMutationAuditLog' && hasExplicitRolePermission(auth, 'ai.mutations.view_audit')) {
    return true;
  }
  if (normalized === 'AccountingEntry' && hasExplicitRolePermission(auth, 'accounting.fec.view')) {
    return true;
  }
  if (normalized === 'AiToolCall' && hasExplicitRolePermission(auth, 'ai_prompt.view')) {
    return true;
  }
  if (hasExplicitRolePermission(auth, 'users.manage')) {
    const requiredAny = GENERAL_AUDIT_MODEL_PERMISSION_MAP[normalized];
    if (requiredAny && requiredAny.some((perm) => hasExplicitRolePermission(auth, perm))) {
      return true;
    }
  }
  return false;
}

function defaultFilterOptions() {
  return {
    actions: [],
    entity_types: [],
    event_types: [],
    module_keys: [],
    result_statuses: [],
    journals: [],
    fiscal_years: [],
    entry_statuses: [],
    tool_names: [],
    tool_statuses: [],
    actors_by_source: {},
  };
}

function buildLogsQueryParams(source, filters) {
  const params = {
    source,
    page: Math.max(1, Number(filters.page) || 1),
    per_page: Math.min(100, Math.max(1, Number(filters.per_page) || 25)),
  };

  if (filters.date_from) params.date_from = String(filters.date_from);
  if (filters.date_to) params.date_to = String(filters.date_to);
  if (filters.actor_id !== null && filters.actor_id !== undefined && filters.actor_id !== '') {
    const parsedActor = Number(filters.actor_id);
    if (Number.isInteger(parsedActor) && parsedActor >= 1) {
      params.actor_id = parsedActor;
    }
  }
  if (typeof filters.search === 'string' && filters.search.trim()) {
    params.search = filters.search.trim().slice(0, 80);
  }

  if (source === 'general_audit') {
    if (filters.action) params.action = filters.action;
    if (filters.entity_type) params.entity_type = filters.entity_type;
  } else if (source === 'ai_mutations') {
    if (filters.event_type) params.event_type = filters.event_type;
    if (filters.module_key) params.module_key = filters.module_key;
    if (filters.result_status) params.result_status = filters.result_status;
  } else if (source === 'accounting_journal') {
    if (filters.fiscal_year) params.fiscal_year = Number(filters.fiscal_year);
    if (filters.journal_code) params.journal_code = filters.journal_code;
    if (filters.status) params.status = filters.status;
  } else if (source === 'ai_tool_calls') {
    if (filters.tool_name) params.tool_name = filters.tool_name;
    if (filters.status) params.status = filters.status;
  }

  return params;
}

function extractApiErrorMessage(err) {
  const status = err?.response?.status;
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
  if (status === 403) return 'audit_error_forbidden';
  if (status === 404) return 'audit_error_not_found';
  if (status === 422) return 'audit_error_validation';
  return err?.message || 'audit_error_generic';
}

let _inFlightSourcesKey = null;
let _inFlightSourcesPromise = null;
let _sourcesRequestSeq = 0;

let _inFlightListKey = null;
let _inFlightListPromise = null;
let _listRequestSeq = 0;

let _inFlightDetailKey = null;
let _inFlightDetailPromise = null;
let _detailRequestSeq = 0;

export function resetAuditLogsInFlightGuards() {
  _inFlightSourcesKey = null;
  _inFlightSourcesPromise = null;
  _inFlightListKey = null;
  _inFlightListPromise = null;
  _inFlightDetailKey = null;
  _inFlightDetailPromise = null;
}

export const useAuditLogs = defineStore('AuditLogs', {
  state: () => ({
    sources: [],
    permissions: {},
    filterOptions: defaultFilterOptions(),
    activeSource: null,
    logs: [],
    meta: {
      current_page: 1,
      last_page: 1,
      per_page: 25,
      total: 0,
      date_from: null,
      date_to: null,
    },
    filters: getDefaultAuditFilters(),
    selectedLog: null,
    detailOpen: false,
    detailLoading: false,
    detailError: null,
    sourcesLoaded: false,
    loading: false,
    refreshing: false,
    error: null,
    errorStatus: null,
    stale: false,
    lastUpdatedAt: null,
    _boundUserKey: '',
  }),

  getters: {
    permittedSources: (state) => (Array.isArray(state.sources) ? state.sources : []),
    activeSourceDescriptor: (state) => {
      if (!state.activeSource || !Array.isArray(state.sources)) return null;
      return state.sources.find((s) => s.key === state.activeSource) || null;
    },
    canViewSql: (state) => Boolean(state.permissions?.['ai.view_sql']),
    actorsForActiveSource: (state) => {
      if (!state.activeSource) return [];
      const map = state.filterOptions?.actors_by_source;
      const list = map && Array.isArray(map[state.activeSource]) ? map[state.activeSource] : [];
      return list;
    },
    dateSpanDays: (state) => {
      if (!state.filters.date_from || !state.filters.date_to) return 0;
      const start = new Date(`${state.filters.date_from}T00:00:00`);
      const end = new Date(`${state.filters.date_to}T00:00:00`);
      if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return 0;
      return Math.round((end.getTime() - start.getTime()) / 86400000) + 1;
    },
    isDateRangeValid() {
      const span = this.dateSpanDays;
      return span >= 1 && span <= MAX_DATE_RANGE_DAYS;
    },
  },

  actions: {
    resetState() {
      resetAuditLogsInFlightGuards();
      _sourcesRequestSeq += 1;
      _listRequestSeq += 1;
      _detailRequestSeq += 1;

      this.sources = [];
      this.permissions = {};
      this.filterOptions = defaultFilterOptions();
      this.activeSource = null;
      this.logs = [];
      this.meta = {
        current_page: 1,
        last_page: 1,
        per_page: 25,
        total: 0,
        date_from: null,
        date_to: null,
      };
      this.filters = getDefaultAuditFilters();
      this.selectedLog = null;
      this.detailOpen = false;
      this.detailLoading = false;
      this.detailError = null;
      this.sourcesLoaded = false;
      this.loading = false;
      this.refreshing = false;
      this.error = null;
      this.errorStatus = null;
      this.stale = false;
      this.lastUpdatedAt = null;
      this._boundUserKey = '';
    },

    syncWithAuth(auth = null) {
      const authStore = auth || useAuth();
      const hasAny = hasAnyAuditPermission(authStore);
      const nextKey = computeAuthBindingKey(authStore);

      if (!hasAny) {
        const hadData = Boolean(
          this.sources.length ||
          this.logs.length ||
          this.detailOpen ||
          this._boundUserKey
        );
        this.resetState();
        return { revoked: true, changed: hadData };
      }

      if (this._boundUserKey && this._boundUserKey !== nextKey) {
        resetAuditLogsInFlightGuards();
        _sourcesRequestSeq += 1;
        _listRequestSeq += 1;
        _detailRequestSeq += 1;
        this.sources = [];
        this.permissions = {};
        this.filterOptions = defaultFilterOptions();
        this.activeSource = null;
        this.logs = [];
        this.sourcesLoaded = false;
        this.error = null;
        this.errorStatus = null;
        this.stale = true;
        this.closeDetail();
        this._boundUserKey = nextKey;
        return { revoked: false, changed: true };
      }

      this._boundUserKey = nextKey;
      return { revoked: false, changed: false };
    },

    markStale() {
      this.stale = true;
    },

    setActiveSource(sourceKey) {
      if (!sourceKey || sourceKey === this.activeSource) return;
      const allowed = this.sources.some((s) => s.key === sourceKey);
      if (!allowed) return;

      this.activeSource = sourceKey;
      this.logs = [];
      this.error = null;
      this.errorStatus = null;
      this.closeDetail();
      this.filters = {
        ...this.filters,
        page: 1,
        actor_id: null,
        action: null,
        entity_type: null,
        event_type: null,
        module_key: null,
        result_status: null,
        fiscal_year: null,
        journal_code: null,
        status: null,
        tool_name: null,
      };
    },

    setFilters(partial = {}) {
      const next = {
        ...this.filters,
        ...partial,
      };

      if (partial.per_page !== undefined) {
        const parsedPerPage = Number(partial.per_page);
        next.per_page = Number.isFinite(parsedPerPage)
          ? Math.min(100, Math.max(1, Math.round(parsedPerPage)))
          : 25;
      }

      if (partial.page === undefined) {
        next.page = 1;
      } else {
        const parsedPage = Number(partial.page);
        next.page = Number.isFinite(parsedPage) && parsedPage >= 1 ? Math.round(parsedPage) : 1;
      }

      this.filters = next;
    },

    resetFilters() {
      const keepPerPage = this.filters.per_page || 25;
      this.filters = {
        ...getDefaultAuditFilters(),
        per_page: keepPerPage,
      };
    },

    async fetchSources({ force = false } = {}) {
      const auth = useAuth();
      if (!hasAnyAuditPermission(auth)) {
        this.resetState();
        this.errorStatus = 403;
        this.error = 'audit_error_forbidden';
        return null;
      }

      const bindingKey = computeAuthBindingKey(auth);
      this._boundUserKey = bindingKey;

      if (_inFlightSourcesPromise && _inFlightSourcesKey === bindingKey && !force) {
        return _inFlightSourcesPromise;
      }

      const seq = ++_sourcesRequestSeq;
      if (!this.sourcesLoaded) {
        this.loading = true;
      }
      this.error = null;
      this.errorStatus = null;

      const req = axios
        .get('/api/audit/sources', {
          headers: { 'Cache-Control': 'no-cache' },
        })
        .then((res) => {
          if (seq !== _sourcesRequestSeq) return null;
          const currentAuth = useAuth();
          if (!hasAnyAuditPermission(currentAuth) || computeAuthBindingKey(currentAuth) !== bindingKey) {
            this.resetState();
            return null;
          }

          const payload = res?.data || {};
          const nextSources = Array.isArray(payload.sources) ? payload.sources : [];
          this.sources = nextSources;
          this.permissions = payload.permissions && typeof payload.permissions === 'object' ? payload.permissions : {};
          this.filterOptions = {
            ...defaultFilterOptions(),
            ...(payload.filter_options && typeof payload.filter_options === 'object' ? payload.filter_options : {}),
          };
          this.sourcesLoaded = true;

          if (!this.activeSource || !nextSources.some((s) => s.key === this.activeSource)) {
            this.activeSource = nextSources[0]?.key || null;
          }
          return payload;
        })
        .catch((err) => {
          if (seq !== _sourcesRequestSeq) return null;
          const status = Number(err?.response?.status || 0) || null;
          if (status === 401 || status === 403) {
            this.sources = [];
            this.logs = [];
            this.activeSource = null;
            this.sourcesLoaded = false;
            this.closeDetail();
          }
          this.errorStatus = status;
          this.error = extractApiErrorMessage(err);
          return null;
        })
        .finally(() => {
          if (_inFlightSourcesPromise === req) {
            _inFlightSourcesPromise = null;
            _inFlightSourcesKey = null;
          }
          if (seq === _sourcesRequestSeq && (!this.activeSource || this.error)) {
            this.loading = false;
          }
        });

      _inFlightSourcesKey = bindingKey;
      _inFlightSourcesPromise = req;
      return req;
    },

    async fetchLogs({ force = false, silent = false } = {}) {
      const auth = useAuth();
      if (!hasAnyAuditPermission(auth)) {
        this.resetState();
        this.errorStatus = 403;
        this.error = 'audit_error_forbidden';
        return null;
      }

      if (!this.sourcesLoaded) {
        await this.fetchSources({ force });
      }

      const source = this.activeSource;
      if (!source) {
        this.loading = false;
        this.refreshing = false;
        this.logs = [];
        return null;
      }

      const bindingKey = computeAuthBindingKey(auth);
      this._boundUserKey = bindingKey;

      const params = buildLogsQueryParams(source, this.filters);
      const requestKey = `${bindingKey}::${JSON.stringify(params)}`;

      if (_inFlightListPromise && _inFlightListKey === requestKey && !force) {
        return _inFlightListPromise;
      }

      const seq = ++_listRequestSeq;
      const hadLogs = this.logs.length > 0;
      if (!silent) {
        if (hadLogs) {
          this.refreshing = true;
        } else {
          this.loading = true;
        }
      } else {
        this.refreshing = true;
      }
      this.error = null;
      this.errorStatus = null;

      const req = axios
        .get('/api/audit/logs', {
          params,
          headers: { 'Cache-Control': 'no-cache' },
        })
        .then((res) => {
          if (seq !== _listRequestSeq) return this.logs;
          const currentAuth = useAuth();
          if (!hasAnyAuditPermission(currentAuth) || computeAuthBindingKey(currentAuth) !== bindingKey) {
            this.resetState();
            return null;
          }

          const payload = res?.data || {};
          const items = Array.isArray(payload.logs) ? payload.logs : [];
          const meta = payload.meta || {};
          this.logs = items;
          this.meta = {
            current_page: Math.max(1, Number(meta.current_page || params.page)),
            last_page: Math.max(1, Number(meta.last_page || 1)),
            per_page: Math.min(100, Math.max(1, Number(meta.per_page || params.per_page))),
            total: Math.max(0, Number(meta.total ?? items.length)),
            date_from: meta.date_from || params.date_from || null,
            date_to: meta.date_to || params.date_to || null,
          };
          this.lastUpdatedAt = payload.last_updated_at || new Date().toISOString();
          this.stale = false;
          this.error = null;
          this.errorStatus = null;
          return payload;
        })
        .catch((err) => {
          if (seq !== _listRequestSeq) return null;
          const status = Number(err?.response?.status || 0) || null;
          if (status === 401 || status === 403) {
            this.logs = [];
            this.closeDetail();
          }
          this.errorStatus = status;
          this.error = extractApiErrorMessage(err);
          return null;
        })
        .finally(() => {
          if (_inFlightListPromise === req) {
            _inFlightListPromise = null;
            _inFlightListKey = null;
          }
          if (seq === _listRequestSeq) {
            this.loading = false;
            this.refreshing = false;
          }
        });

      _inFlightListKey = requestKey;
      _inFlightListPromise = req;
      return req;
    },

    openDetail(item) {
      const source = item?.source || this.activeSource;
      const id = Number(item?.id || 0);
      if (!source || !id) return Promise.resolve(null);

      this.detailOpen = true;
      this.selectedLog = { ...item };
      this.detailError = null;
      return this.fetchDetail(source, id);
    },

    async fetchDetail(source, id) {
      const auth = useAuth();
      if (!hasAnyAuditPermission(auth)) {
        this.resetState();
        return null;
      }

      const targetSource = source || this.activeSource;
      const targetId = Number(id || 0);
      if (!targetSource || !targetId) return null;

      const bindingKey = computeAuthBindingKey(auth);
      const requestKey = `${bindingKey}::${targetSource}::${targetId}`;

      if (_inFlightDetailPromise && _inFlightDetailKey === requestKey) {
        return _inFlightDetailPromise;
      }

      const seq = ++_detailRequestSeq;
      this.detailLoading = true;
      this.detailError = null;

      const req = axios
        .get(`/api/audit/logs/${encodeURIComponent(targetSource)}/${targetId}`, {
          headers: { 'Cache-Control': 'no-cache' },
        })
        .then((res) => {
          if (seq !== _detailRequestSeq) return null;
          const currentAuth = useAuth();
          if (!hasAnyAuditPermission(currentAuth) || computeAuthBindingKey(currentAuth) !== bindingKey) {
            this.resetState();
            return null;
          }
          const log = res?.data?.log || null;
          this.selectedLog = log;
          this.detailError = null;
          return log;
        })
        .catch((err) => {
          if (seq !== _detailRequestSeq) return null;
          this.detailError = extractApiErrorMessage(err);
          return null;
        })
        .finally(() => {
          if (_inFlightDetailPromise === req) {
            _inFlightDetailPromise = null;
            _inFlightDetailKey = null;
          }
          if (seq === _detailRequestSeq) {
            this.detailLoading = false;
          }
        });

      _inFlightDetailKey = requestKey;
      _inFlightDetailPromise = req;
      return req;
    },

    closeDetail() {
      _detailRequestSeq += 1;
      _inFlightDetailKey = null;
      _inFlightDetailPromise = null;
      this.detailOpen = false;
      this.selectedLog = null;
      this.detailLoading = false;
      this.detailError = null;
    },
  },
});
