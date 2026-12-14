import axios from "axios";
import { defineStore } from "pinia";
import moment from "moment";
import i18n from '@/plugins/i18n';
import { useMain } from "./Main";

function resolveEffectiveDueDate(dateVal, explicitDueDate, delayDays) {
    if (explicitDueDate) return String(explicitDueDate).slice(0, 10);
    if (!dateVal || delayDays === null || delayDays === undefined || delayDays === '') return null;
    const n = Number(delayDays);
    if (!Number.isFinite(n) || n < 0) return null;
    const m = moment(String(dateVal).slice(0, 10), 'YYYY-MM-DD', true);
    return m.isValid() ? m.add(Math.floor(n), 'days').format('YYYY-MM-DD') : null;
}

export const useSupplierInvoice = defineStore("supplierInvoice", {
    state: () => {
        return {
            loading: false,
            api_url: "/api/supplier_invoice",
            list: [],
            supplier_invoice_fetch_items: [],
            // -- View/Print page state --
            nbr_pages: 0,
            invoices_length: 0,
            allow_qr_code: false,
            allow_bg_image: true,
            use_simple_invoice: false,
            final_page_rows_nbr: 35,
            active_page_rows_nbr: 32,
            g_items: [],
            items: [],

            // -- Display mode: 'detail' or 'charge' --
            display_mode: 'detail',

            // -- Headers for DETAIL mode (detailCharges + detailProductions per line) --
            detail_headers: [
                { align: "center", title: i18n.global.t("date"), key: 'date', visible: true },
                { align: "center", title: i18n.global.t("article_type"), key: 'article_type', visible: true },
                { align: "center", title: i18n.global.t("license_plate"), key: 'license_plate', visible: true },
                { align: "center", title: i18n.global.t("rtn"), key: 'reception_tracking_number', visible: true },
                { align: "center", title: i18n.global.t("weight_kg"), key: 'total_weight', visible: true },
                { align: "center", title: i18n.global.t("unit_price_currency", { currency: useMain().currency }), key: 'unit_price', visible: true },
                { align: "center", title: i18n.global.t("price_dh", { currency: useMain().currency }), key: 'total_price', visible: true },
            ],

            // -- Headers for CHARGE mode (one row per charge / production) --
            charge_headers: [
                { align: "center", title: i18n.global.t("date"), key: 'date', visible: true },
                { align: "center", title: i18n.global.t("source"), key: 'source', visible: true },
                { align: "center", title: i18n.global.t("rtn"), key: 'reception_tracking_number', visible: true },
                { align: "center", title: i18n.global.t("category"), key: 'category_name', visible: true },
                { align: "center", title: i18n.global.t("weight_kg"), key: 'total_weight', visible: true },
                { align: "center", title: i18n.global.t("unit_price_currency", { currency: useMain().currency }), key: 'unit_price', visible: true },
                { align: "center", title: i18n.global.t("price_dh", { currency: useMain().currency }), key: 'total_price', visible: true },
            ],

            // Active headers (set dynamically based on display_mode)
            _headers: [],
            headers: [],

            grouped_headers: { align: "center", title: i18n.global.t("records_count"), key: 'records_count', visible: true },
        };
    },
    actions: {
        // -- Switch display mode and apply correct headers --
        setDisplayMode(mode) {
            this.display_mode = mode;
            if (mode === 'detail') {
                this._headers = [...this.detail_headers];
                this.headers = [...this.detail_headers];
            } else {
                this._headers = [...this.charge_headers];
                this.headers = [...this.charge_headers];
            }
            // Clear grouped items when switching modes
            this.g_items = [];
        },

        // -- Initialize headers on first load --
        initHeaders() {
            this.setDisplayMode(this.display_mode);
        },

        // -- Fetch supplier invoices by date range --
        fetchSupplierInvoices: async function (date_start, date_end) {
            this.loading = true;
            try {
                let response = await axios.get(this.api_url, {
                    params: { date_start, date_end }
                });
                this.supplier_invoice_fetch_items = response.data.supplier_invoices || [];
            } catch (error) {
                console.error("fetchSupplierInvoices error:", error);
            }
            this.loading = false;
        },

        // -- Create supplier invoice --
        createInvoice: async function ({ charge_ids, production_ids, tracking_numbers, date }) {
            try {
                let res = await axios.post(this.api_url, {
                    date,
                    tracking_numbers,
                    charge_ids: charge_ids || [],
                    production_ids: production_ids || [],
                });
                this.supplier_invoice_fetch_items.push(res.data.supplier_invoice);
                useMain().add_snackbar({
                    show: true,
                    message: i18n.global.t("invoice_created_successfully"),
                    color: "success"
                });
                return res.data.supplier_invoice;
            } catch (error) {
                console.error("createInvoice error:", error);
                useMain().add_snackbar({
                    show: true,
                    message: i18n.global.t("error"),
                    color: "error"
                });
                throw error;
            }
        },

        // -- Delete supplier invoices --
        deleteInvoices: async function (ids) {
            try {
                let res = await axios.delete(this.api_url, { params: { ids } });
                this.supplier_invoice_fetch_items = this.supplier_invoice_fetch_items.filter(
                    e => !ids.includes(e.id)
                );
                useMain().add_snackbar({
                    show: true,
                    message: i18n.global.t("delete_suppilier_invoice", {
                        supply_number: (res.data.deleted_tracking_numbers || []).toString()
                    }),
                    color: "success"
                });
            } catch (error) {
                console.error("deleteInvoices error:", error);
            }
        },

        // -- Get invoices by IDs (for view/print page) --
        getSupplierInvoicesByIds: async function (ids) {
            try {
                let res = await axios.get(this.api_url + '/supplier-invoices-by-ids', {
                    params: { ids }
                });
                let data = this.formatedSupplierInvoiceData(res.data.supplier_invoices || []);
                this.g_items = [];
                this.items = data;
                // Initialize headers if not set yet, or strip stale grouped header
                if (!this._headers.length) {
                    this.initHeaders();
                } else {
                    const groupedKey = this.grouped_headers?.key;
                    this.headers = this.headers.filter(h => h.key !== groupedKey);
                }
                return data;
            } catch (error) {
                console.error("getSupplierInvoicesByIds error:", error);
                return [];
            }
        },

        // -- Increment print counter --
        incrementPrintCounter: async function (id) {
            try {
                let res = await axios.post(this.api_url + '/increment-print-counter', { id });
                const item = this.supplier_invoice_fetch_items.find(e => e.id === id);
                if (item) item.print_counter = res.data.print_counter;
                return res.data.print_counter;
            } catch (error) {
                console.error("incrementPrintCounter error:", error);
            }
        },

        // -- Grouped items (for view page) --
        setGroupedItems: function (items) {
            this.g_items = items;
        },

        // -- Format data for view/print page --
        formatedSupplierInvoiceData: function (data) {
            const main = useMain();
            setTimeout(() => {
                this.nbr_pages = document.getElementsByClassName('_invoice_page').length;
                this.invoices_length = data.length;
            }, 100);
            return data.map(supplier_invoice => {

                // =======================================================
                //  DETAIL ITEMS (one row per detailCharge / detailProduction)
                // =======================================================
                const detailChargeItems = (supplier_invoice.charges || []).flatMap(charge => {
                    const details = charge.detail_charges || [];
                    const truckNames = (charge.trucks || []).map(t => t.registration_plate || t.name).join(', ');
                    return details.map(detail => ({
                        date: charge.date,
                        article_type: (detail.article_description && String(detail.article_description).trim()) || main.getStockableInvoiceName(detail.stockable_id, detail.stockable_type, detail),
                        license_plate: truckNames,
                        reception_tracking_number: charge.reception_tracking_number,
                        total_weight: detail.weight,
                        unit_price: detail.unit_price,
                        total_price: detail.total_price,
                    }));
                });

                const detailProductionItems = (supplier_invoice.productions || []).flatMap(production => {
                    const details = production.detail_productions || [];
                    const trackingNumbers = Array.isArray(production.reception_tracking_number)
                        ? production.reception_tracking_number.join(', ')
                        : (production.reception_tracking_number || '');
                    return details.map(detail => ({
                        date: production.date,
                        article_type: (detail.article_description && String(detail.article_description).trim()) || main.getStockableInvoiceName(detail.stockable_id, detail.stockable_type, detail),
                        license_plate: detail.truck?.registration_plate || detail.truck?.name || '',
                        reception_tracking_number: trackingNumbers,
                        total_weight: detail.weight,
                        unit_price: detail.unit_price,
                        total_price: detail.total_price,
                    }));
                });

                const detailSparePartItems = (supplier_invoice.spare_part_items || []).map(sp => ({
                    date: sp.date || supplier_invoice.date,
                    article_type: sp.part_reference ? `[${sp.part_reference}] ${sp.designation}` : (sp.designation || '-'),
                    license_plate: '-',
                    reception_tracking_number: sp.reference || sp.part_reference || '-',
                    total_weight: sp.quantity,
                    unit: sp.unit || 'pcs',
                    is_spare_part: true,
                    unit_price: sp.unit_price,
                    total_price: sp.total_price,
                }));

                // =======================================================
                //  CHARGE ITEMS (one row per charge / production parent)
                // =======================================================
                const chargeParentItems = (supplier_invoice.charges || []).map(charge => {
                    const catName = charge.charge_category ? (charge.charge_category.name || '') : '';
                    const w = parseFloat(charge.total_weight) || 0;
                    const p = parseFloat(charge.total_price) || 0;
                    return {
                        date: charge.date,
                        source: i18n.global.t('charge'),
                        reception_tracking_number: charge.reception_tracking_number,
                        category_name: catName,
                        total_weight: charge.total_weight,
                        unit_price: w > 0 ? (p / w).toFixed(2) : '0.00',
                        total_price: charge.total_price,
                    };
                });

                const productionParentItems = (supplier_invoice.productions || []).map(production => {
                    const catName = production.production_category ? (production.production_category.name || '') : '';
                    const trackingNumbers = Array.isArray(production.reception_tracking_number)
                        ? production.reception_tracking_number.join(', ')
                        : (production.reception_tracking_number || '');
                    const w = parseFloat(production.total_weight) || 0;
                    const p = parseFloat(production.total_price) || 0;
                    return {
                        date: production.date,
                        source: i18n.global.t('production'),
                        reception_tracking_number: trackingNumbers,
                        category_name: catName,
                        total_weight: production.total_weight,
                        unit_price: w > 0 ? (p / w).toFixed(2) : '0.00',
                        total_price: production.total_price,
                    };
                });

                const chargeSparePartItems = (supplier_invoice.spare_part_items || []).map(sp => ({
                    date: sp.date || supplier_invoice.date,
                    source: i18n.global.t('spare_parts_management'),
                    reception_tracking_number: sp.reference || sp.part_reference || '-',
                    category_name: sp.designation || '-',
                    total_weight: sp.quantity,
                    unit: sp.unit || 'pcs',
                    is_spare_part: true,
                    unit_price: sp.unit_price,
                    total_price: sp.total_price,
                }));

                // =======================================================
                //  Supplier names, addresses & banking / settlement metadata
                // =======================================================
                const supplierSet = new Set();
                (supplier_invoice.charges || []).forEach(c => {
                    if (c.supplier?.name) supplierSet.add(c.supplier.name);
                    (c.suppliers || []).forEach(s => supplierSet.add(s.name));
                });
                (supplier_invoice.productions || []).forEach(p => {
                    if (p.supplier?.name) supplierSet.add(p.supplier.name);
                    (p.suppliers || []).forEach(s => supplierSet.add(s.name));
                });

                const addressSet = new Set();
                (supplier_invoice.charges || []).forEach(c => {
                    if (c.supplier?.address) addressSet.add(c.supplier.address);
                    (c.suppliers || []).forEach(s => {
                        if (s.address) addressSet.add(s.address);
                    });
                });
                (supplier_invoice.productions || []).forEach(p => {
                    if (p.supplier?.address) addressSet.add(p.supplier.address);
                    (p.suppliers || []).forEach(s => {
                        if (s.address) addressSet.add(s.address);
                    });
                });

                const resolvedSupplier = supplier_invoice.supplier
                    || supplier_invoice.charges?.[0]?.supplier
                    || supplier_invoice.productions?.[0]?.supplier
                    || null;
                const rawDelay = supplier_invoice.effective_payment_delay_days
                    ?? supplier_invoice.payment_delay_days
                    ?? resolvedSupplier?.payment_delay_days;
                const effectiveDelayDays = rawDelay !== null && rawDelay !== undefined && rawDelay !== ''
                    ? Number(rawDelay)
                    : null;
                const explicitDue = supplier_invoice.effective_due_date || supplier_invoice.due_date || null;
                const effectiveDueDate = resolveEffectiveDueDate(supplier_invoice.date, explicitDue, effectiveDelayDays);
                const effectiveTotalAmount = supplier_invoice.effective_total_amount !== undefined && supplier_invoice.effective_total_amount !== null
                    ? Number(supplier_invoice.effective_total_amount)
                    : Number(supplier_invoice.total_ttc ?? supplier_invoice.total_price ?? 0);

                return {
                    id: supplier_invoice.id,
                    supplier_id: supplier_invoice.supplier_id ?? resolvedSupplier?.id ?? null,
                    date: supplier_invoice.date,
                    due_date: supplier_invoice.due_date ? String(supplier_invoice.due_date).slice(0, 10) : null,
                    payment_delay_days: supplier_invoice.payment_delay_days ?? resolvedSupplier?.payment_delay_days ?? null,
                    effective_payment_delay_days: effectiveDelayDays,
                    effective_due_date: effectiveDueDate,
                    effective_total_amount: effectiveTotalAmount,
                    paid_amount: Number(supplier_invoice.paid_amount ?? 0),
                    remaining_amount: supplier_invoice.remaining_amount !== undefined && supplier_invoice.remaining_amount !== null
                        ? Number(supplier_invoice.remaining_amount)
                        : null,
                    settlement_status: supplier_invoice.settlement_status || null,
                    days_overdue: Number(supplier_invoice.days_overdue ?? 0),
                    days_until_due: supplier_invoice.days_until_due !== undefined && supplier_invoice.days_until_due !== null
                        ? Number(supplier_invoice.days_until_due)
                        : null,
                    payment_orders_count: Number(supplier_invoice.payment_orders_count ?? 0),
                    // Both item arrays stored; SupplierInvoice.vue picks the right one
                    detail_items: [...detailChargeItems, ...detailProductionItems, ...detailSparePartItems],
                    charge_items: [...chargeParentItems, ...productionParentItems, ...chargeSparePartItems],
                    spare_part_items: supplier_invoice.spare_part_items || [],
                    total_price: supplier_invoice.total_price,
                    total_weight: supplier_invoice.total_weight,
                    type_invoice: supplier_invoice.type_invoice || 'local',
                    tax_percentage: Number(supplier_invoice.tax_percentage ?? supplier_invoice.tva_rate ?? 0),
                    tva_rate: Number(supplier_invoice.tax_percentage ?? supplier_invoice.tva_rate ?? 0),
                    tva_amount: Number(supplier_invoice.tva_amount ?? 0),
                    subtotal_ht: supplier_invoice.subtotal_ht !== null && supplier_invoice.subtotal_ht !== undefined
                        ? Number(supplier_invoice.subtotal_ht)
                        : null,
                    total_ttc: supplier_invoice.total_ttc !== null && supplier_invoice.total_ttc !== undefined
                        ? Number(supplier_invoice.total_ttc)
                        : null,
                    tracking_numbers: (supplier_invoice.tracking_numbers || []).toString(),
                    address: resolvedSupplier?.address || [...addressSet],
                    supplier: resolvedSupplier,
                    bank_name: resolvedSupplier?.bank_name || '',
                    bank_agency: resolvedSupplier?.bank_agency || '',
                    bank_account_holder: resolvedSupplier?.bank_account_holder || '',
                    rib: resolvedSupplier?.rib || '',
                    iban: resolvedSupplier?.iban || '',
                    swift_code: resolvedSupplier?.swift_code || '',
                    supplier_payment_delay_days: resolvedSupplier?.payment_delay_days ?? null,
                    supplier_name: resolvedSupplier?.name || [...supplierSet].join(', '),
                    supplier_ids: resolvedSupplier?.name || [...supplierSet].join(', '),
                };
            });
        },
    },
    getters: {
        getList: state => state.list,
        invoice_headers: (state) => {
            return state.g_items.length > 0 ? [...state._headers, state.grouped_headers] : state._headers;
        },
        getHeaders: (state) => {
            return state.headers;
        },
        getItems: function (state) {
            return state.g_items.length == 0 ? state.items : state.g_items;
        }
    }
});