import { defineStore } from "pinia";
import { useCharge } from "./Charge";
import { useShipping } from "./Shipping";
import annyang from "annyang";
import moment from "moment";
import { usePackageType } from "./PackageType";
import { useGuanoType } from "./GuanoType";
import { useFishType } from "./FishType";
import { useFishFamily } from "./FishFamily";
import { useWarehouse } from "./Warehouse";
import { useChargeCategory } from "./ChargeCategory";
import { useSupplier } from "./Supplier";
import { useTruck } from "./Truck";
import { useShippingCategory } from "./ShippingCategory";
import { useClient } from "./Client";
import i18n from '@/plugins/i18n';
import versionJson from "../version.json";

const SIDEBAR_MINI_STORAGE_KEY = 'jupiter_sidebar_mini';

function getInitialSidebarMini() {
    if (typeof window !== 'undefined' && window.innerWidth < 960) {
        return true;
    }
    try {
        const saved = localStorage.getItem(SIDEBAR_MINI_STORAGE_KEY);
        if (saved === '1' || saved === 'true') return true;
        if (saved === '0' || saved === 'false') return false;
    } catch (_) {}
    return false;
}

export const useMain = defineStore("main", {
    state: () => {
        return {
            app_version: (typeof window !== 'undefined' && window.__APP_VERSION_INFO__?.version) || versionJson.version || '1.0.2',
            app_build: (typeof window !== 'undefined' && window.__APP_VERSION_INFO__?.build) || versionJson.build || 1,
            app_build_time: (typeof window !== 'undefined' && window.__APP_VERSION_INFO__?.build_time) || versionJson.build_time || '',
            app_commit: (typeof window !== 'undefined' && window.__APP_VERSION_INFO__?.commit) || versionJson.commit || '',
            app_env: (typeof window !== 'undefined' && window.__APP_VERSION_INFO__?.env) || versionJson.env || 'production',
            sidebar_mini: getInitialSidebarMini(),
            command_drawer: false,
            not_aviable_color: "grey",
            currency: "Dh",
            currency_unit: "Dirham",
            currency_subunit: "Centime",
            currencies: [
                {
                    unit: "Dirham",
                    currency: "Dh",
                    short: "MAD",
                    subunit: "Centime",
                },
                {
                    unit: "Euro",
                    currency: "€",
                    short: "EUR",
                    subunit: "Cent"
                },
                {
                    unit: "Dollar",
                    currency: "$",
                    short: "USD",
                    subunit: "Cent"
                }
            ],
            date_format: "DD/MM/YYYY",
            is_dark: localStorage.getItem("theme") == "dark",
            langs: [
                {
                    id: 1,
                    short: "en",
                    code: "en",
                    // annyang: "en-US",
                    annyang: "fr-FR",
                },
                {
                    id: 1,
                    short: "es",
                    code: "es",
                    annyang: "es-ES",
                },
                {
                    id: 2,
                    short: "fr",
                    code: "fr",
                    annyang: "fr-FR",
                },
                // {
                //     id: 3,
                //     short: "ma",
                //     code: "ar",
                //     annyang: "ar-MA",
                // },
            ],
            lang: null,
            product_ids: [],
            warehouse_ids: [],
            package_type: usePackageType(),
            guano_type: useGuanoType(),
            fish_type: useFishType(),
            fish_family: useFishFamily(),
            warehouse: useWarehouse(),
            charge_category: useChargeCategory(),
            supplier: useSupplier(),
            client: useClient(),
            truck: useTruck(),
            snackbar: {
                show: false,
                message: "",
                color: "",
                action_command: false,
                action_command_icon_color: "",
                action_command_icon: "",
                action_command_text: ""
            }
        };
    },
    actions: {
        persistSidebarMini: function (value) {
            if (typeof window !== 'undefined' && window.innerWidth < 960) return;
            try {
                localStorage.setItem(SIDEBAR_MINI_STORAGE_KEY, value ? '1' : '0');
            } catch (_) {}
        },
        setSidebarMini: function (value) {
            const next = Boolean(value);
            this.sidebar_mini = next;
            this.persistSidebarMini(next);
        },
        toggleSidebar: function () {
            this.setSidebarMini(!this.sidebar_mini);
        },
        initData: function () {
            let language = localStorage.getItem("language");
            let lang = null;
            if (language) {
                lang = this.langs.find(l => l.code == language);
            } else {
                lang = this.langs[0];
            }
            annyang.setLanguage(lang.annyang);
            this.lang = lang;
            this.fetchAppVersion();
        },
        toggleTheme: function () {
            if (typeof document !== 'undefined') {
                document.documentElement.classList.add('theme-switching');
            }
            this.is_dark = !this.is_dark;
            const theme = this.is_dark ? "dark" : "light";
            try {
                localStorage.setItem("theme", theme);
            } catch (e) {}

            if (typeof window !== 'undefined') {
                requestAnimationFrame(() => {
                    requestAnimationFrame(() => {
                        document.documentElement.classList.remove('theme-switching');
                    });
                });
            }
        },
        fetchAppVersion: async function () {
            try {
                const res = await axios.get('/api/version');
                if (res.data && res.data.success) {
                    this.app_version = res.data.version || this.app_version;
                    this.app_build = res.data.build || this.app_build;
                    this.app_build_time = res.data.build_time || this.app_build_time;
                    this.app_commit = res.data.commit || this.app_commit;
                    this.app_env = res.data.environment || this.app_env;
                }
            } catch (e) {
                // Keep locally cached/injected version
            }
        },
        fetchData: async function (date_start, date_end, api_url, api_url_prop) {
            try {
                const res = await axios.get(api_url, {
                    params: {
                        date_start: moment(date_start).format('YYYY-MM-DD'),
                        date_end: moment(date_end).format('YYYY-MM-DD')
                    }
                })
                return res.data
            } catch (err) {
                console.error(`Error fetching ${api_url}`, err)
            }
        },
        formatNumber: function (num) {
            if (isNaN(num) || num === null || num === undefined) {
                return 0.00;
            }
            return parseFloat(parseFloat(num).toFixed(2))
        },
        formateDate: function (date) {
            return moment(date).format(this.date_format);
        },
        formateDateCustom: function (date, format) {
            return moment(date).format(format);
        },
        capitalize: function (str) {
            return str
                .split(' ')
                .map(w =>
                    w
                        .split('-')
                        .map(p => p.charAt(0).toUpperCase() + p.slice(1))
                        .join('-')
                )
                .join(' ');

        },
        formatDisplayNumber: function (num) {
            if (isNaN(num) || num === null || num === undefined) {
                return 0.00;
            }
            // Ensure num is a float
            num = parseFloat(num)

            // Format using Intl.NumberFormat with French locale
            return new Intl.NumberFormat('fr-FR', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }).format(num)
        },
        formatDisplayNumberNonFloat: function (num) {
            if (isNaN(num) || num === null || num === undefined) {
                return 0.00;
            }
            // Ensure num is a float
            num = parseFloat(num)

            // Format using Intl.NumberFormat with French locale
            return new Intl.NumberFormat('fr-FR', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 0,
            }).format(num)
        },
        escapeHtml: function (unsafe) {
            if (typeof unsafe !== 'string') return '';
            return unsafe
                .replaceAll("\n", '<br>')
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        },
        add_snackbar: function (message) {
            this.snackbar = {
                show: false,
                message: "",
                color: "",
                action_command: false,
                action_command_icon_color: "",
                action_command_icon: "",
                action_command_text: "",
                ...(message || {})
            };
        },
        getStockableName: function (stockable_id, stockable_type) {
            let type = null;
            const cleanType = String(stockable_type || '').replace(/^(App\\Models\\|App\/Models\/)/, '').trim();
            const langCode = this.lang?.code || 'fr';
            switch (cleanType) {
                case "PackageType":
                    type = (this.getPackageTypes || []).find(e => e.id == stockable_id);
                    break;
                case "FishType":
                    type = (this.getFishTypes || []).find(e => e.id == stockable_id);
                    break;
                case "GuanoType":
                    type = (this.getGuanoTypes || []).find(e => e.id == stockable_id);
                    break;
                default:
                    return (isNaN(stockable_id) && stockable_id) ? stockable_id : i18n.global.t("add_description");
            }
            if (!!type) {
                return type[`name_${langCode}`] || type.name_fr || type.name_en || type.name_es || type.name_in_invoice || type.name || "N/A";
            } else {
                return "N/A";
            }
        },
        // Returns name_in_invoice if set, otherwise falls back to localized name
        getStockableInvoiceName: function (stockable_id, stockable_type, detail = null) {
            const desc = detail && detail.article_description ? String(detail.article_description).trim() : '';
            if (desc) {
                return desc;
            }
            const langCode = this.lang?.code || 'fr';
            if (detail && detail.stockable) {
                const s = detail.stockable;
                const invName = s.name_in_invoice ? String(s.name_in_invoice).trim() : '';
                const sName = invName || s[`name_${langCode}`] || s.name_fr || s.name_en || s.name_es || s.name;
                if (sName) return sName;
            }
            let type = null;
            const cleanType = String(stockable_type || '').replace(/^(App\\Models\\|App\/Models\/)/, '').trim();
            const hasId = stockable_id !== null && stockable_id !== undefined && stockable_id !== '';
            if (hasId) {
                switch (cleanType) {
                    case "PackageType":
                        type = (this.getPackageTypes || []).find(e => e.id == stockable_id);
                        break;
                    case "FishType":
                        type = (this.getFishTypes || []).find(e => e.id == stockable_id);
                        break;
                    case "GuanoType":
                        type = (this.getGuanoTypes || []).find(e => e.id == stockable_id);
                        break;
                    default:
                        type = (this.getFishTypes || []).find(e => e.id == stockable_id)
                            || (this.getGuanoTypes || []).find(e => e.id == stockable_id)
                            || (this.getPackageTypes || []).find(e => e.id == stockable_id);
                        break;
                }
            }
            if (!!type) {
                const invName = type.name_in_invoice ? String(type.name_in_invoice).trim() : '';
                return invName || type[`name_${langCode}`] || type.name_fr || type.name_en || type.name_es || type.name;
            }
            if (detail && detail.article_type) return detail.article_type;
            if (isNaN(stockable_id) && stockable_id) return stockable_id;
            return i18n.global.t("add_description");
        },
        getTruckNames: function (truck_ids) {
            if (typeof truck_ids == "object") {
                return truck_ids.map(truck_id => {
                    const truck = this.getTrucks.find(t => t.id === truck_id);
                    return truck ? truck.registration_plate : i18n.global.t("n/a");
                }).toString()
            }
            const truck = this.getTrucks.find(t => t.id === truck_ids);
            return truck ? truck.registration_plate : i18n.global.t("n/a");
        },
        getChargeCategoryName: function (charge_category_id) {
            const charge_category = this.getChargeCataegories.find(charge_category => charge_category.id === charge_category_id);
            return charge_category ? charge_category[`name_${this.lang.code}`] : i18n.global.t("n/a");
        },
        getShippingCategoryName: function (shipping_category_id) {
            const shipping_category = this.getShippingCategories.find(cat => cat.id === shipping_category_id);
            return shipping_category ? shipping_category[`name_${this.lang.code}`] : i18n.global.t("n/a");
        },
        getSupplierName: function (supplier_id) {
            const supplier = this.getSuppliers.find(supplier => supplier.id === supplier_id);
            return supplier ? supplier.name : i18n.global.t("n/a");
        },
        getClientName: function (client_id) {
            const client = this.getClients.find(client => client.id === client_id);
            return client ? client.name : i18n.global.t("n/a");
        },
        getSupplierAddress: function (supplier_id) {
            const supplier = this.getSuppliers.find(supplier => supplier.id === supplier_id);
            return supplier ? supplier.address : i18n.global.t("n/a");
        },
        getPackageName: function (package_type_id) {
            const package_type = this.getPackageTypes.find(package_type => package_type.id === package_type_id);
            return package_type ? package_type[`name_${this.lang.code}`] : 'N/A';
        },
        getWarehouseName: function (warehouse_id) {
            const warehouse = this.getWarehouses.find(warehouse => warehouse.id === warehouse_id);
            return warehouse ? warehouse.name : 'N/A';
        },
        getStockableFishFamily: function (stockable_id, stockable_type) {
            const cleanType = String(stockable_type || '').replace(/^(App\\Models\\|App\/Models\/)/, '').trim();
            let type = (this.getFishTypes || []).find(e => e.id == stockable_id);
            let is_fish = (cleanType === "FishType");
            if (!!type && is_fish) {
                let fish_family = (this.getFishFamily || []).find(f => f.id == type.fish_family_id)
                if (!!fish_family) {
                    return fish_family[`name_${this.lang.code}`];
                }
            }
            return "N/A"
        },
        getClassificationColor: function (stockable_type) {
            const cleanType = String(stockable_type || '').replace(/^(App\\Models\\|App\/Models\/)/, '').trim();
            switch (cleanType) {
                case "FishType":
                    return "blue";
                case "GuanoType":
                    return "gray";
                case "PackageType":
                    return "green";
                default:
                    return "grey";
            }
        },
    },
    getters: {
        color_theme: (state) => {
            return state.is_dark ? '#212121' : 'white'
        },
        color_theme_reverse: (state) => {
            return !state.is_dark ? '#212121' : 'white'
        },
        mode: (state) => {
            return state.is_dark ? "dark" : "light"
        },
        is_keybaord_set: (_) => {
            const hasTouch = 'ontouchstart' in window || navigator.maxTouchPoints > 0;
            const userAgent = navigator.userAgent;

            // List of platforms that typically do not have physical keyboards
            const touchDevicePatterns = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i;

            if (hasTouch && touchDevicePatterns.test(userAgent)) {
                return false; // Likely a touch device without a physical keyboard
            }

            return true; // Default to assuming a physical keyboard is present
        },
        getTrucks: (state) => {
            return state.truck.getList;
        },
        getSuppliers: (state) => {
            return state.supplier.getList;
        },
        getClients: (state) => {
            return state.client.getList;
        },
        getChargeCataegories: (state) => {
            return state.charge_category.getList;
        },
        getShippingCategories: () => {
            const { useShippingCategory } = require('./ShippingCategory');
            return useShippingCategory().getList;
        },
        getFishTypes: (state) => {
            return state.fish_type.getList;
        },
        getPackageTypes: (state) => {
            return state.package_type.getList;
        },
        getGuanoTypes: (state) => {
            return state.guano_type.getList;
        },
        getWarehouses: (state) => {
            return state.warehouse.getList;
        },
        getFishFamily: (state) => {
            return state.fish_family.getList;
        }
    }
});

