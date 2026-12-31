import axios from "axios";
import { defineStore } from "pinia";
import { useSupplier } from "./Supplier";
import { useShip } from "./Ship";
import { useFishType } from "./FishType";
import { useFishFamily } from "./FishFamily";
import { usePackageType } from "./PackageType";
import { useGuanoType } from "./GuanoType";
import { useWarehouse } from "./Warehouse";
import { useFishery } from "./Fishery";
import { useOrigin } from "./Origin";
import { useChargeCategory } from "./ChargeCategory";
import { useShippingCategory } from "./ShippingCategory";
import { useClient } from "./Client";
import { useFormula } from "./Formula";
import { useTruck } from "./Truck";
import { useFishProcessType } from "./FishProcessType";
import { useProductionCategory } from "./ProductionCategory";
import { useDetailChargeCategory } from "./DetailChargeCategory";
import { useDetailShippingCategory } from "./DetailShippingCategory";
import { useDetailProductionCategory } from "./DetailProductionCategory";
import { useDetailInventoryCategory } from "./DetailInventoryCategory";
import { useWarehouseTransferCategory } from "./WarehouseTransferCategory";
import { useArchive } from "./Archive";
import { useRole } from "./Role";
import { useCompanySettings } from "./CompanySettings";
import { useCustomChart } from "./CustomChart";
import { useStaticCharge } from "./StaticCharge";
import { useQualityControl } from "./QualityControl";
import { clearAppCachesOnAuthBoundary } from "@/services/pwaCacheCleanup";

export const ACCOUNTING_FEC_PERMISSIONS = [
  'accounting.fec.view',
  'accounting.fec.validate',
  'accounting.fec.backfill',
  'accounting.fec.manage_mappings',
  'accounting.fec.export',
];

export const AI_CHAT_PERMISSIONS = [
  'ai.chat.view',
];

export const AI_TRIGGER_PERMISSIONS = [
  'ai.triggers.view',
  'ai.triggers.create',
  'ai.triggers.edit',
  'ai.triggers.delete',
];

export const AI_PROACTIVE_PERMISSIONS = [
  'ai.proactive.view',
  'ai.proactive.run',
];

export const AI_MUTATION_PERMISSIONS = [
  'ai.mutations.propose',
  'ai.mutations.execute',
  'ai.mutations.bulk',
  'ai.mutations.high_impact',
  'ai.mutations.delete',
  'ai.mutations.view_audit',
];

export const AI_BUSINESS_KNOWLEDGE_PERMISSIONS = [
  'ai.business_knowledge.view',
  'ai.business_knowledge.use',
  'ai.business_knowledge.create',
  'ai.business_knowledge.edit',
  'ai.business_knowledge.test',
  'ai.business_knowledge.approve',
  'ai.business_knowledge.archive',
];

export const EXPLICIT_OPT_IN_PERMISSIONS = [
  ...AI_CHAT_PERMISSIONS,
  ...AI_TRIGGER_PERMISSIONS,
  ...AI_PROACTIVE_PERMISSIONS,
  ...AI_MUTATION_PERMISSIONS,
  ...AI_BUSINESS_KNOWLEDGE_PERMISSIONS,
  ...ACCOUNTING_FEC_PERMISSIONS,
];

export function hasExplicitRolePermission(state, key) {
  if (!state?.user?.role || state.user.is_active === false) return false;
  return Array.isArray(state.user.role.permissions) && state.user.role.permissions.includes(key);
}

function hasExplicitAiMutationPermission(state, key) {
  return hasExplicitRolePermission(state, key);
}

let _bootstrapRefreshTimer = null;
let _bootstrapRefreshPromise = null;
let _bootstrapRefreshResolvers = [];
let _sessionExpiryPromise = null;

export const useAuth = defineStore("Auth", {
  state: () => {
    return {
      model: {
        full_name: null,
        phone: null,
        address: null,
        image: null,
        email: null,
        password: null,
        confirmPassword: null
      },
      user: null,
      token: null,
      supplier: useSupplier(),
      ship: useShip(),
      fish_type: useFishType(),
      fish_family: useFishFamily(),
      package_type: usePackageType(),
      guano_type: useGuanoType(),
      warehouse: useWarehouse(),
      fishery: useFishery(),
      origin: useOrigin(),
      charge_category: useChargeCategory(),
      sell_category: useShippingCategory(),
      client: useClient(),
      formula: useFormula(),
      truck: useTruck(),
      fish_process_type: useFishProcessType(),
      production_category: useProductionCategory(),
      detail_charge_category: useDetailChargeCategory(),
      detail_sell_category: useDetailShippingCategory(),
      detail_production_category: useDetailProductionCategory(),
      detail_inventory_category: useDetailInventoryCategory(),
      warehouse_transfer_category: useWarehouseTransferCategory(),
      role_store: useRole(),
      company_settings: useCompanySettings(),
      custom_chart: useCustomChart(),
      static_charge: useStaticCharge(),
      quality_control: useQualityControl(),
    };
  },
  actions: {
    clearLocalAuth: function () {
      this.user = null;
      this.token = null;
      try {
        if (typeof localStorage !== "undefined") {
          localStorage.removeItem("token");
        }
      } catch (_) {}
      delete axios.defaults.headers.common["Authorization"];
      return clearAppCachesOnAuthBoundary();
    },
    handleSessionExpired: async function () {
      if (_sessionExpiryPromise) {
        return _sessionExpiryPromise;
      }
      _sessionExpiryPromise = (async () => {
        try {
          await this.clearLocalAuth();
        } finally {
          _sessionExpiryPromise = null;
        }
      })();
      return _sessionExpiryPromise;
    },
    attemp: async function () {
      const storedToken = localStorage.getItem("token");
      if (!storedToken || storedToken === "null" || storedToken === "undefined") {
        await this.clearLocalAuth();
        return null;
      }
      this.token = storedToken;
      axios.defaults.headers.common["Authorization"] = `Bearer ${storedToken}`;
      try {
        const response = await axios.get("/api/me");
        this.user = response.data.user;
        // init local store
        this.init_local_store(response);
        // Load per-user archives
        const archive = useArchive();
        archive.loadForUser(this.user.id);
        return response.data;
      } catch (err) {
        await this.clearLocalAuth();
        const path = typeof window !== "undefined" ? window.location.pathname : "";
        if (path.startsWith("/auth/reset-password") || path.startsWith("/reset-password")) {
          return null;
        }
        throw err;
      }
    },
    login: async function (credentials = null) {
      const previousUserId = this.user?.id ?? null;
      const payload = {
        email: (credentials?.email ?? this.model.email ?? "").trim(),
        password: credentials?.password ?? this.model.password ?? "",
      };
      const response = await axios.post("/api/login", payload);
      if (!response?.data?.token || !response?.data?.user) {
        const err = new Error("Invalid authentication response");
        err.response = response;
        throw err;
      }
      if (previousUserId && String(previousUserId) !== String(response.data.user.id)) {
        await clearAppCachesOnAuthBoundary();
      }
      this.user = response.data.user;
      // init local store
      this.init_local_store(response);
      this.token = response.data.token;
      try {
        localStorage.setItem("token", this.token);
      } catch (_) {}
      axios.defaults.headers.common["Authorization"] = `Bearer ${this.token}`;
      // Load per-user archives
      const archive = useArchive();
      archive.loadForUser(this.user.id);
      return response.data;
    },
    init_local_store: function (response) {
      this.supplier.list = response.data.suppliers;
      this.ship.list = response.data.ships;
      this.fish_type.list = response.data.fish_types;
      if (Array.isArray(response.data.fish_type_prices)) {
        this.fish_type.setPrices(response.data.fish_type_prices);
      }
      this.fish_family.list = response.data.fish_families;
      this.package_type.list = response.data.package_types;
      if (Array.isArray(response.data.package_type_prices)) {
        this.package_type.setPrices(response.data.package_type_prices);
      }
      this.guano_type.list = response.data.guano_types;
      if (Array.isArray(response.data.guano_type_prices)) {
        this.guano_type.setPrices(response.data.guano_type_prices);
      }
      this.warehouse.list = response.data.warehouses;
      this.warehouse.categories = response.data.warehouse_categories || [];
      this.charge_category.list = response.data.charge_categories;
      this.sell_category.list = response.data.shipping_categories;
      this.client.list = response.data.clients;
      this.fishery.list = response.data.fisheries;
      this.origin.list = response.data.origins;
      this.formula.list = response.data.formulas;
      this.truck.list = response.data.trucks;
      this.fish_process_type.list = response.data.fish_process_types || [];
      this.production_category.list = response.data.production_categories || [];
      this.detail_charge_category.list = response.data.detail_charge_categories || [];
      this.detail_sell_category.list = response.data.detail_shipping_categories || [];
      this.detail_production_category.list = response.data.detail_production_categories || [];
      this.detail_inventory_category.list = response.data.detail_inventory_categories || [];
      this.warehouse_transfer_category.list = response.data.warehouse_transfer_categories || [];
      this.role_store.list = response.data.roles || [];
      // Company settings — set the cached key-value map (+ fiscal context if included)
      if (response.data.company_settings) {
        this.company_settings.setSettings({
          settings: response.data.company_settings,
          fiscal_context: response.data.fiscal_context || response.data.company_settings?.fiscal_context,
          moroccan_cities: response.data.moroccan_cities || response.data.company_settings?.moroccan_cities,
        });
      }
      // Custom charts
      this.custom_chart.list = response.data.custom_charts || [];
      // Static charges
      this.static_charge.list = response.data.static_charges || [];
      // Quality Control parameters, templates & policy settings
      this.quality_control.hydrateBootstrap({
        quality_parameters: response.data.quality_parameters,
        quality_templates: response.data.quality_templates,
        quality_settings: response.data.quality_settings,
      });
    },
    /**
     * Debounced + coalesced refresh of all bootstrap reference Pinia stores (and current user permissions)
     * via `/api/me` after bulk WebSocket / AI Data Entry updates.
     */
    refreshBootstrapLists: function ({ force = false, delayMs = 250 } = {}) {
      if (!this.token || !this.user) {
        return Promise.resolve(null);
      }

      if (_bootstrapRefreshPromise && !force) {
        return _bootstrapRefreshPromise;
      }

      const executeFetch = () => {
        if (_bootstrapRefreshTimer) {
          clearTimeout(_bootstrapRefreshTimer);
          _bootstrapRefreshTimer = null;
        }
        const pendingResolvers = _bootstrapRefreshResolvers;
        _bootstrapRefreshResolvers = [];

        const req = axios.get("/api/me")
          .then((response) => {
            if (response?.data) {
              if (response.data.user) {
                this.user = response.data.user;
              }
              this.init_local_store(response);
            }
            return response?.data ?? null;
          })
          .catch((err) => {
            console.warn("[Auth] refreshBootstrapLists failed:", err);
            return null;
          })
          .finally(() => {
            if (_bootstrapRefreshPromise === req) {
              _bootstrapRefreshPromise = null;
            }
          });

        _bootstrapRefreshPromise = req;
        req.then((val) => {
          pendingResolvers.forEach((resolve) => resolve(val));
        });
        return req;
      };

      if (force || delayMs <= 0) {
        return executeFetch();
      }

      return new Promise((resolve) => {
        _bootstrapRefreshResolvers.push(resolve);
        if (_bootstrapRefreshTimer) {
          clearTimeout(_bootstrapRefreshTimer);
        }
        _bootstrapRefreshTimer = setTimeout(() => {
          executeFetch();
        }, delayMs);
      });
    },
    set_user: function (user) {
      this.user = user;
    },
    logout: async function () {
      try {
        const isOnline = typeof navigator === "undefined" || navigator.onLine !== false;
        if (!isOnline) {
          return null;
        }
        const response = await axios.post("/api/logout", {}, { timeout: 4000 }).catch(() => null);
        return response?.data ?? null;
      } finally {
        await this.clearLocalAuth();
      }
    },
    forget_password: async function (email = null, locale = null) {
      const targetEmail = (email ?? this.model.email ?? "").trim();
      let rawLocale = locale;
      if (!rawLocale) {
        try {
          rawLocale = localStorage.getItem("language");
        } catch (_) {
          rawLocale = "en";
        }
      }
      const normalizedLocale = String(rawLocale || "en").trim().toLowerCase().slice(0, 2);
      const targetLocale = ["en", "fr", "es"].includes(normalizedLocale) ? normalizedLocale : "en";
      const response = await axios.post("/api/auth/forgot-password", {
        email: targetEmail,
        locale: targetLocale,
      });
      return response.data;
    },
    validate_reset_token: async function (email, token) {
      const response = await axios.post("/api/auth/reset-password/validate", {
        email: String(email ?? "").trim(),
        token: String(token ?? "").trim(),
      });
      return response.data;
    },
    reset_password: async function ({ email, token, password, password_confirmation } = {}) {
      const response = await axios.post("/api/auth/reset-password", {
        email: String(email ?? this.model.email ?? "").trim(),
        token: String(token ?? "").trim(),
        password: password ?? this.model.password ?? "",
        password_confirmation: password_confirmation ?? this.model.confirmPassword ?? "",
      });
      return response.data;
    },
    update: async function (payload) {
      const response = await axios.post('/api/update', payload);
      this.user = response.data.user;
      return response.data;
    },
  },
  getters: {
    getAuth: (state) => {
      return state.user;
    },
    is_auth: (state) => {
      return state.user != null;
    },
    isSuperAdmin: (state) => {
      return state.user?.role?.is_super_admin === true;
    },
    isAdmin: (state) => {
      if (state.user?.role?.is_super_admin) return true;
      return (state.user?.role?.permissions || []).includes('users.manage');
    },
    canRecoverPassword: (state) => {
      if (!state.user) return false;
      return state.user.can_recover_password !== false;
    },
    hasExplicitPermission: (state) => (key) => {
      return hasExplicitRolePermission(state, String(key || ''));
    },
    hasPermission: (state) => (key) => {
      const normalizedKey = String(key || '');
      if (
        normalizedKey.startsWith('ai.chat.') ||
        AI_CHAT_PERMISSIONS.includes(normalizedKey) ||
        normalizedKey.startsWith('ai.triggers.') ||
        AI_TRIGGER_PERMISSIONS.includes(normalizedKey) ||
        normalizedKey.startsWith('ai.proactive.') ||
        AI_PROACTIVE_PERMISSIONS.includes(normalizedKey) ||
        normalizedKey.startsWith('ai.mutations.') ||
        AI_MUTATION_PERMISSIONS.includes(normalizedKey) ||
        normalizedKey.startsWith('ai.business_knowledge.') ||
        AI_BUSINESS_KNOWLEDGE_PERMISSIONS.includes(normalizedKey) ||
        normalizedKey.startsWith('accounting.fec.') ||
        ACCOUNTING_FEC_PERMISSIONS.includes(normalizedKey) ||
        EXPLICIT_OPT_IN_PERMISSIONS.includes(normalizedKey)
      ) {
        return hasExplicitRolePermission(state, normalizedKey);
      }
      if (!state.user?.role) return false;
      if (state.user.role.is_super_admin) return true;
      const perms = state.user.role.permissions || [];
      // Master-key modules: <module>.manage grants all <module>.* sub-permissions
      const masterModules = ['settings', 'workforce', 'supplier_invoices', 'client_invoices', 'quality_control', 'users'];
      for (const mod of masterModules) {
        if (normalizedKey.startsWith(mod + '.') && normalizedKey !== mod + '.manage') {
          if (perms.includes(mod + '.manage')) return true;
        }
      }
      return perms.includes(normalizedKey);
    },
    canAccessAiChat: (state) => (
      hasExplicitRolePermission(state, 'ai.chat.view') ||
      hasExplicitRolePermission(state, 'ai_prompt.view')
    ),
    canViewAiTriggers: (state) => hasExplicitRolePermission(state, 'ai.triggers.view'),
    canCreateAiTriggers: (state) => hasExplicitRolePermission(state, 'ai.triggers.create'),
    canEditAiTriggers: (state) => hasExplicitRolePermission(state, 'ai.triggers.edit'),
    canDeleteAiTriggers: (state) => hasExplicitRolePermission(state, 'ai.triggers.delete'),
    canViewAiProactive: (state) => hasExplicitRolePermission(state, 'ai.proactive.view'),
    canRunAiProactive: (state) => (
      hasExplicitRolePermission(state, 'ai.proactive.view') &&
      hasExplicitRolePermission(state, 'ai.proactive.run')
    ),
    canAccessAnyAiSegment: (state) => (
      hasExplicitRolePermission(state, 'ai.chat.view') ||
      hasExplicitRolePermission(state, 'ai_prompt.view') ||
      hasExplicitRolePermission(state, 'ai.triggers.view') ||
      hasExplicitRolePermission(state, 'ai.proactive.view') ||
      hasExplicitRolePermission(state, 'ai.business_knowledge.view')
    ),
    allowedAiSegments: (state) => {
      const segments = [];
      if (
        hasExplicitRolePermission(state, 'ai.chat.view') ||
        hasExplicitRolePermission(state, 'ai_prompt.view')
      ) {
        segments.push('chat');
      }
      if (hasExplicitRolePermission(state, 'ai.triggers.view')) {
        segments.push('triggers');
      }
      if (hasExplicitRolePermission(state, 'ai.proactive.view')) {
        segments.push('proactive');
      }
      if (hasExplicitRolePermission(state, 'ai.business_knowledge.view')) {
        segments.push('knowledge');
      }
      return segments;
    },
    canProposeAiMutations: (state) => hasExplicitAiMutationPermission(state, 'ai.mutations.propose'),
    canExecuteAiMutations: (state) => hasExplicitAiMutationPermission(state, 'ai.mutations.execute'),
    canBulkAiMutations: (state) => hasExplicitAiMutationPermission(state, 'ai.mutations.bulk'),
    canHighImpactAiMutations: (state) => hasExplicitAiMutationPermission(state, 'ai.mutations.high_impact'),
    canDeleteAiMutations: (state) => hasExplicitAiMutationPermission(state, 'ai.mutations.delete'),
    canViewAiMutationAudit: (state) => hasExplicitAiMutationPermission(state, 'ai.mutations.view_audit'),
    canViewBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.view'),
    canUseBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.use'),
    canCreateBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.create'),
    canEditBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.edit'),
    canTestBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.test'),
    canApproveBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.approve'),
    canArchiveBusinessKnowledge: (state) => hasExplicitRolePermission(state, 'ai.business_knowledge.archive'),
    canViewAccountingFec: (state) => hasExplicitRolePermission(state, 'accounting.fec.view'),
    canValidateAccountingFec: (state) => hasExplicitRolePermission(state, 'accounting.fec.validate'),
    canBackfillAccountingFec: (state) => hasExplicitRolePermission(state, 'accounting.fec.backfill'),
    canManageAccountingFecMappings: (state) => hasExplicitRolePermission(state, 'accounting.fec.manage_mappings'),
    canExportAccountingFec: (state) => hasExplicitRolePermission(state, 'accounting.fec.export'),
    canSelectAIModel: (state) => {
      if (!state.user) return false;
      if (state.user.role?.is_super_admin === true) return true;
      if (state.user.can_select_ai_model !== null && state.user.can_select_ai_model !== undefined) {
        return Boolean(state.user.can_select_ai_model);
      }
      const perms = state.user.role?.permissions || [];
      return perms.includes('ai.select_model');
    },
    canViewAIThinking: (state) => {
      if (!state.user?.role) return false;
      if (state.user.role.is_super_admin === true) return true;
      return (state.user.role.permissions || []).includes('ai.view_thinking');
    },
    canViewAISql: (state) => {
      if (!state.user?.role) return false;
      if (state.user.role.is_super_admin === true) return true;
      return (state.user.role.permissions || []).includes('ai.view_sql');
    },
    allowedAIModels: (state) => {
      if (!state.user) return null;
      if (state.user.role?.is_super_admin === true) return null; // all models
      if (state.user.allowed_ai_models && Array.isArray(state.user.allowed_ai_models) && state.user.allowed_ai_models.length > 0) {
        return state.user.allowed_ai_models;
      }
      if (state.user.role?.allowed_ai_models && Array.isArray(state.user.role.allowed_ai_models) && state.user.role.allowed_ai_models.length > 0) {
        return state.user.role.allowed_ai_models;
      }
      return null;
    },
    defaultAIModel: (state) => {
      return state.user?.default_ai_model || state.user?.role?.default_ai_model || 'gemini-4-carbon';
    },
  }
});
