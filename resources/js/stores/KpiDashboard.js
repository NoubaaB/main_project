import { defineStore } from 'pinia';
import axios from 'axios';
import { useAuth, hasExplicitRolePermission } from '@/stores/Auth';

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

export function getDefaultKpiFilters() {
  const now = new Date();
  const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
  return {
    date_start: formatLocalYmd(monthStart),
    date_end: formatLocalYmd(now),
    granularity: 'daily',
    warehouse_id: null,
    stock_regime: 'all',
    fiscal_year: now.getFullYear(),
  };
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

export const KPI_MODEL_PERMISSION_MAP = Object.freeze({
  Charge: ['charges.view'],
  DetailCharge: ['charges.view'],
  Production: ['production.view'],
  DetailProduction: ['production.view'],
  DetailProductionPackage: ['production.view', 'warehouses.view'],
  PackageSecondaryConfig: ['production.view'],
  PackageTypePrice: ['production.view', 'charges.view', 'shippings.view', 'warehouses.view'],
  FishTypePrice: ['production.view', 'charges.view', 'shippings.view', 'warehouses.view'],
  GuanoTypePrice: ['production.view', 'charges.view', 'shippings.view', 'warehouses.view'],
  Shipping: ['shippings.view'],
  DetailShipping: ['shippings.view'],
  Warehouse: ['warehouses.view'],
  WarehouseBalance: ['warehouses.view'],
  WarehouseBalanceOperation: ['warehouses.view'],
  StorageInvoice: ['warehouses.storage_invoices'],
  WarehouseTransfer: ['warehouse_transfers.view'],
  DetailWarehouseTransfer: ['warehouse_transfers.view'],
  ClientInvoice: ['client_invoices.view', 'client_invoices.settlement'],
  ClientPayment: ['client_invoices.settlement'],
  SupplierInvoice: ['supplier_invoices.view', 'supplier_invoices.settlement'],
  SupplierPayment: ['supplier_invoices.settlement'],
  SupplierPaymentOrder: ['supplier_invoices.view'],
  FortnightActivity: ['workforce.statistics'],
  WorkforceFortnightPayment: ['workforce.statistics'],
  SparePart: ['spare_parts.view'],
  SparePartMovement: ['spare_parts.view'],
  AccountingEntry: ['accounting.fec.view'],
  AccountingAccountMapping: ['accounting.fec.view'],
  AccountingFecSetting: ['accounting.fec.view'],
  AccountingJournal: ['accounting.fec.view'],
  CompanySetting: ['dashboard.view'],
  Role: ['dashboard.view'],
  User: ['dashboard.view'],
});

export function isRelevantKpiModelEvent(modelName, auth) {
  const normalized = String(modelName || '').split(/[\\/]/).pop().trim();
  if (!normalized) return false;
  if (!hasExplicitRolePermission(auth, 'dashboard.view')) return false;

  const requiredAny = KPI_MODEL_PERMISSION_MAP[normalized];
  if (!requiredAny || !requiredAny.length) return false;

  return requiredAny.some((perm) => hasExplicitRolePermission(auth, perm));
}

function buildOverviewQueryParams(filters, { canFilterWarehouses = true } = {}) {
  const params = {
    date_start: filters.date_start,
    date_end: filters.date_end,
    granularity: filters.granularity || 'daily',
  };
  if (filters.fiscal_year) {
    params.fiscal_year = Number(filters.fiscal_year);
  }
  if (canFilterWarehouses) {
    if (filters.warehouse_id !== null && filters.warehouse_id !== undefined && filters.warehouse_id !== '') {
      params.warehouse_id = Number(filters.warehouse_id);
    }
    if (filters.stock_regime && filters.stock_regime !== 'all') {
      params.stock_regime = filters.stock_regime;
    }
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
  if (status === 403) return 'kpi_error_forbidden';
  if (status === 422) return 'kpi_error_validation';
  return err?.message || 'kpi_error_generic';
}

let _inFlightOverviewKey = null;
let _inFlightOverviewPromise = null;
let _overviewRequestSeq = 0;

let _inFlightDrillKey = null;
let _inFlightDrillPromise = null;
let _drillRequestSeq = 0;

export function resetKpiDashboardInFlightGuards() {
  _inFlightOverviewKey = null;
  _inFlightOverviewPromise = null;
  _inFlightDrillKey = null;
  _inFlightDrillPromise = null;
}

export const useKpiDashboard = defineStore('KpiDashboard', {
  state: () => ({
    overview: null,
    loading: false,
    refreshing: false,
    error: null,
    errorStatus: null,
    stale: false,
    lastUpdatedAt: null,
    _boundUserKey: '',
    filters: getDefaultKpiFilters(),
    drillDown: {
      open: false,
      kpiId: null,
      kpiTitleKey: null,
      routeName: null,
      routeQuery: null,
      loading: false,
      error: null,
      rows: [],
      columns: [],
      meta: {
        current_page: 1,
        last_page: 1,
        per_page: 25,
        total: 0,
      },
      stream: 'all',
    },
  }),

  getters: {
    kpis: (state) => (Array.isArray(state.overview?.kpis) ? state.overview.kpis : []),
    charts: (state) => (state.overview?.charts && typeof state.overview.charts === 'object' ? state.overview.charts : {}),
    permissions: (state) => (state.overview?.permissions && typeof state.overview.permissions === 'object' ? state.overview.permissions : {}),
    availableFilters: (state) => state.overview?.available_filters || { warehouses: [], stock_regimes: [] },
    availableWarehouses: (state) => (Array.isArray(state.overview?.available_filters?.warehouses) ? state.overview.available_filters.warehouses : []),
    periodInfo: (state) => state.overview?.period || null,
    fiscalContext: (state) => state.overview?.meta?.fiscal_context || null,
    hasAnyPermittedKpi: (state) => Array.isArray(state.overview?.kpis) && state.overview.kpis.length > 0,
    canFilterWarehouses: (state) => {
      const auth = useAuth();
      return Boolean(auth.hasExplicitPermission('warehouses.view'));
    },
    dateSpanDays: (state) => {
      if (!state.filters.date_start || !state.filters.date_end) return 0;
      const start = new Date(`${state.filters.date_start}T00:00:00`);
      const end = new Date(`${state.filters.date_end}T00:00:00`);
      if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return 0;
      return Math.max(0, Math.round((end.getTime() - start.getTime()) / 86400000) + 1);
    },
  },

  actions: {
    setFilters(partial = {}) {
      const next = {
        ...this.filters,
        ...partial,
      };
      if (next.date_end) {
        const parsedYear = Number(String(next.date_end).slice(0, 4));
        if (Number.isInteger(parsedYear) && parsedYear >= 2000 && parsedYear <= 2100 && !partial.fiscal_year) {
          next.fiscal_year = parsedYear;
        }
      }
      // Enforce granularity bound matching backend validation (<= 92 days for daily)
      if (next.date_start && next.date_end) {
        const s = new Date(`${next.date_start}T00:00:00`);
        const e = new Date(`${next.date_end}T00:00:00`);
        const spanDays = Number.isNaN(s.getTime()) || Number.isNaN(e.getTime())
          ? 0
          : Math.round((e.getTime() - s.getTime()) / 86400000) + 1;
        if (spanDays > 92 && next.granularity === 'daily') {
          next.granularity = 'monthly';
        }
      }
      if (!this.canFilterWarehouses) {
        next.warehouse_id = null;
        next.stock_regime = 'all';
      }
      this.filters = next;
    },

    resetFilters() {
      this.filters = getDefaultKpiFilters();
    },

    resetState() {
      resetKpiDashboardInFlightGuards();
      _overviewRequestSeq += 1;
      _drillRequestSeq += 1;
      this.overview = null;
      this.loading = false;
      this.refreshing = false;
      this.error = null;
      this.errorStatus = null;
      this.stale = false;
      this.lastUpdatedAt = null;
      this._boundUserKey = '';
      this.filters = getDefaultKpiFilters();
      this.closeDrillDown();
    },

    syncWithAuth(auth = null) {
      const authStore = auth || useAuth();
      const hasDashboardView = Boolean(authStore?.hasExplicitPermission?.('dashboard.view'));
      const nextKey = computeAuthBindingKey(authStore);

      if (!hasDashboardView) {
        const hadData = Boolean(this.overview || this.drillDown.open || this._boundUserKey);
        this.resetState();
        return { revoked: true, changed: hadData };
      }

      if (this._boundUserKey && this._boundUserKey !== nextKey) {
        this.overview = null;
        this.error = null;
        this.errorStatus = null;
        this.stale = true;
        this.closeDrillDown();
        if (!authStore.hasExplicitPermission('warehouses.view')) {
          this.filters.warehouse_id = null;
          this.filters.stock_regime = 'all';
        }
        this._boundUserKey = nextKey;
        return { revoked: false, changed: true };
      }

      this._boundUserKey = nextKey;
      return { revoked: false, changed: false };
    },

    markStale() {
      this.stale = true;
    },

    async fetchOverview({ force = false, silent = false } = {}) {
      const auth = useAuth();
      if (!auth.hasExplicitPermission('dashboard.view')) {
        this.resetState();
        return null;
      }

      const bindingKey = computeAuthBindingKey(auth);
      if (this._boundUserKey && this._boundUserKey !== bindingKey) {
        this.overview = null;
        this.closeDrillDown();
      }
      this._boundUserKey = bindingKey;

      const canWh = Boolean(auth.hasExplicitPermission('warehouses.view'));
      if (!canWh) {
        this.filters.warehouse_id = null;
        this.filters.stock_regime = 'all';
      }

      const params = buildOverviewQueryParams(this.filters, { canFilterWarehouses: canWh });
      const requestKey = `${bindingKey}::${JSON.stringify(params)}`;

      if (_inFlightOverviewPromise && _inFlightOverviewKey === requestKey && !force) {
        return _inFlightOverviewPromise;
      }

      const seq = ++_overviewRequestSeq;
      const hadOverview = Boolean(this.overview);
      if (!silent) {
        if (hadOverview) {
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
        .get('/api/kpi/overview', {
          params,
          headers: {
            'Cache-Control': 'no-cache',
          },
        })
        .then((res) => {
          // Ignore stale responses superseded by newer filter/user request
          if (seq !== _overviewRequestSeq) return this.overview;
          const currentAuth = useAuth();
          if (!currentAuth.hasExplicitPermission('dashboard.view')) {
            this.resetState();
            return null;
          }
          if (computeAuthBindingKey(currentAuth) !== bindingKey) {
            return null;
          }

          const payload = res?.data || null;
          this.overview = payload;
          this.lastUpdatedAt = payload?.last_updated_at || new Date().toISOString();
          this.stale = false;
          this.error = null;
          this.errorStatus = null;
          return payload;
        })
        .catch((err) => {
          if (seq !== _overviewRequestSeq) return null;
          const status = Number(err?.response?.status || 0) || null;
          if (status === 401 || status === 403) {
            const currentAuth = useAuth();
            if (!currentAuth.hasExplicitPermission('dashboard.view')) {
              this.resetState();
            } else {
              this.overview = null;
            }
          }
          this.errorStatus = status;
          this.error = extractApiErrorMessage(err);
          return null;
        })
        .finally(() => {
          if (_inFlightOverviewPromise === req) {
            _inFlightOverviewPromise = null;
            _inFlightOverviewKey = null;
          }
          if (seq === _overviewRequestSeq) {
            this.loading = false;
            this.refreshing = false;
          }
        });

      _inFlightOverviewKey = requestKey;
      _inFlightOverviewPromise = req;
      return req;
    },

    openDrillDown(kpi) {
      if (!kpi?.id) return Promise.resolve(null);
      this.drillDown.open = true;
      this.drillDown.kpiId = kpi.id;
      this.drillDown.kpiTitleKey = `kpi_title_${kpi.id}`;
      this.drillDown.routeName = kpi.drill_down?.route_name || null;
      this.drillDown.routeQuery = kpi.drill_down?.query || null;
      this.drillDown.rows = [];
      this.drillDown.columns = [];
      this.drillDown.error = null;
      this.drillDown.stream = 'all';
      this.drillDown.meta = {
        current_page: 1,
        last_page: 1,
        per_page: 25,
        total: 0,
      };
      return this.fetchDrillDown(kpi.id, { page: 1, per_page: 25, stream: 'all' });
    },

    closeDrillDown() {
      _drillRequestSeq += 1;
      _inFlightDrillKey = null;
      _inFlightDrillPromise = null;
      this.drillDown = {
        open: false,
        kpiId: null,
        kpiTitleKey: null,
        routeName: null,
        routeQuery: null,
        loading: false,
        error: null,
        rows: [],
        columns: [],
        meta: {
          current_page: 1,
          last_page: 1,
          per_page: 25,
          total: 0,
        },
        stream: 'all',
      };
    },

    async fetchDrillDown(kpiId, { page = 1, per_page = 25, stream = null } = {}) {
      const auth = useAuth();
      if (!auth.hasExplicitPermission('dashboard.view')) {
        this.resetState();
        return null;
      }

      const targetId = kpiId || this.drillDown.kpiId;
      if (!targetId) return null;

      const canWh = Boolean(auth.hasExplicitPermission('warehouses.view'));
      const params = {
        date_start: this.filters.date_start,
        date_end: this.filters.date_end,
        page: Math.max(1, Number(page) || 1),
        per_page: Math.min(100, Math.max(1, Number(per_page) || 25)),
      };
      if (this.filters.fiscal_year) {
        params.fiscal_year = Number(this.filters.fiscal_year);
      }
      if (canWh) {
        if (this.filters.warehouse_id !== null && this.filters.warehouse_id !== undefined && this.filters.warehouse_id !== '') {
          params.warehouse_id = Number(this.filters.warehouse_id);
        }
        if (this.filters.stock_regime && this.filters.stock_regime !== 'all') {
          params.stock_regime = this.filters.stock_regime;
        }
      }
      if (targetId === 'operational_trading_spread') {
        params.stream = stream || this.drillDown.stream || 'all';
        this.drillDown.stream = params.stream;
      }

      const requestKey = `${targetId}::${JSON.stringify(params)}`;
      if (_inFlightDrillPromise && _inFlightDrillKey === requestKey) {
        return _inFlightDrillPromise;
      }

      const seq = ++_drillRequestSeq;
      this.drillDown.loading = true;
      this.drillDown.error = null;

      const req = axios
        .get(`/api/kpi/drill-down/${encodeURIComponent(targetId)}`, {
          params,
          headers: {
            'Cache-Control': 'no-cache',
          },
        })
        .then((res) => {
          if (seq !== _drillRequestSeq) return null;
          const payload = res?.data || {};
          const rows = Array.isArray(payload.data)
            ? payload.data
            : (Array.isArray(payload.rows) ? payload.rows : []);
          const columns = Array.isArray(payload.columns) ? payload.columns : [];
          const meta = payload.meta || {
            current_page: params.page,
            last_page: 1,
            per_page: params.per_page,
            total: rows.length,
          };
          this.drillDown.rows = rows;
          this.drillDown.columns = columns;
          this.drillDown.meta = {
            current_page: Number(meta.current_page || params.page),
            last_page: Math.max(1, Number(meta.last_page || 1)),
            per_page: Number(meta.per_page || params.per_page),
            total: Number(meta.total ?? rows.length),
          };
          if (payload.route_name) {
            this.drillDown.routeName = payload.route_name;
          } else if (payload.drill_down?.route_name) {
            this.drillDown.routeName = payload.drill_down.route_name;
            this.drillDown.routeQuery = payload.drill_down.query || this.drillDown.routeQuery;
          }
          return payload;
        })
        .catch((err) => {
          if (seq !== _drillRequestSeq) return null;
          this.drillDown.rows = [];
          this.drillDown.error = extractApiErrorMessage(err);
          return null;
        })
        .finally(() => {
          if (_inFlightDrillPromise === req) {
            _inFlightDrillPromise = null;
            _inFlightDrillKey = null;
          }
          if (seq === _drillRequestSeq) {
            this.drillDown.loading = false;
          }
        });

      _inFlightDrillKey = requestKey;
      _inFlightDrillPromise = req;
      return req;
    },
  },
});
