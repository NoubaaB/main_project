import { defineStore } from "pinia";
import axios from "axios";

export const DEFAULT_SUPPORT_CONTACT = {
    name: "ELBACHIR NOUBAA",
    phone: "+212 616-550828",
    whatsapp: "+212 616-550828",
    email: "bachirvillamar@gmail.com",
};

export function normalizePhoneDigits(raw) {
    return String(raw || "").replace(/[^0-9]/g, "");
}

export function buildSupportContact(settings = {}) {
    const name = String(settings.support_contact_name || "").trim() || DEFAULT_SUPPORT_CONTACT.name;
    const phone = String(settings.support_phone || "").trim() || DEFAULT_SUPPORT_CONTACT.phone;
    const whatsapp = String(settings.support_whatsapp || "").trim() || phone || DEFAULT_SUPPORT_CONTACT.whatsapp;
    const email = String(settings.support_email || "").trim() || DEFAULT_SUPPORT_CONTACT.email;
    const whatsappDigits = normalizePhoneDigits(whatsapp);
    const telHref = phone ? `tel:${phone.replace(/[^0-9+]/g, "")}` : "";
    const whatsappHref = whatsappDigits ? `https://wa.me/${whatsappDigits}` : "";

    return {
        name,
        phone,
        whatsapp,
        email,
        whatsapp_digits: whatsappDigits,
        whatsapp_url: whatsappHref,
        tel_url: telHref,
    };
}

export const DEFAULT_MOROCCAN_CITIES = [
    // Non-TVA / 0% Hors Champ Operational Cities (Provinces du Sud & Zones Franches Art. 92-I-36 CGI)
    { city: "Dakhla", region: "Dakhla-Oued Ed-Dahab", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "southern_province" },
    { city: "Aousserd", region: "Dakhla-Oued Ed-Dahab", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "southern_province" },
    { city: "Laâyoune", region: "Laâyoune-Sakia El Hamra", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "southern_province" },
    { city: "Boujdour", region: "Laâyoune-Sakia El Hamra", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "southern_province" },
    { city: "Es-Semara", region: "Laâyoune-Sakia El Hamra", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "southern_province", aliases: ["Smara", "Es Semara"] },
    { city: "Tarfaya", region: "Laâyoune-Sakia El Hamra", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "southern_province" },
    { city: "Zone Franche Dakhla (ZAI)", region: "Dakhla-Oued Ed-Dahab", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "free_zone" },
    { city: "Zone Franche Laâyoune (ZAI)", region: "Laâyoune-Sakia El Hamra", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "free_zone" },
    { city: "Tanger Free Zone (TFZ)", region: "Tanger-Tétouan-Al Hoceïma", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "free_zone" },
    { city: "Kenitra Atlantic Free Zone", region: "Rabat-Salé-Kénitra", applies_tva: false, default_tva_rate: 0, reduced_tva_rate: 0, zone_type: "free_zone" },
    // TVA-Applied Moroccan Cities (Unified LF 2024-2026 CGI Rates: 20% Normal, 10% Reduced, 0% Export)
    { city: "Casablanca", region: "Casablanca-Settat", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Agadir", region: "Souss-Massa", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Rabat", region: "Rabat-Salé-Kénitra", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Salé", region: "Rabat-Salé-Kénitra", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Tanger", region: "Tanger-Tétouan-Al Hoceïma", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Marrakech", region: "Marrakech-Safi", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Fès", region: "Fès-Meknès", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Meknès", region: "Fès-Meknès", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Oujda", region: "Oriental", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Kénitra", region: "Rabat-Salé-Kénitra", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Tétouan", region: "Tanger-Tétouan-Al Hoceïma", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Safi", region: "Marrakech-Safi", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "El Jadida", region: "Casablanca-Settat", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Mohammedia", region: "Casablanca-Settat", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Nador", region: "Oriental", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Beni Mellal", region: "Béni Mellal-Khénifra", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Settat", region: "Casablanca-Settat", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Essaouira", region: "Marrakech-Safi", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Larache", region: "Tanger-Tétouan-Al Hoceïma", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Guelmim", region: "Guelmim-Oued Noun", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Tan-Tan", region: "Guelmim-Oued Noun", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Aït Melloul", region: "Souss-Massa", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Inzegane", region: "Souss-Massa", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Sidi Bibi", region: "Souss-Massa", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Tiznit", region: "Souss-Massa", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Ouarzazate", region: "Drâa-Tafilalet", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Khouribga", region: "Béni Mellal-Khénifra", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Berkane", region: "Oriental", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Al Hoceïma", region: "Tanger-Tétouan-Al Hoceïma", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Taza", region: "Fès-Meknès", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Errachidia", region: "Drâa-Tafilalet", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Ksar El Kebir", region: "Tanger-Tétouan-Al Hoceïma", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
    { city: "Taroudant", region: "Souss-Massa", applies_tva: true, default_tva_rate: 20, reduced_tva_rate: 10, zone_type: "standard" },
];

function stripAccents(str) {
    return String(str || "")
        .normalize("NFD")
        .replace(/[\u0300-\u036f]/g, "")
        .toLowerCase()
        .trim();
}

function normalizeCityEntry(entry) {
    if (!entry || typeof entry !== "object") return null;
    const city = String(entry.city || entry.name || "").trim();
    if (!city) return null;
    return {
        ...entry,
        city,
        name: String(entry.name || entry.city || city).trim(),
    };
}

function findCityEntry(rawInput, citiesCatalog = DEFAULT_MOROCCAN_CITIES) {
    const clean = stripAccents(rawInput);
    if (!clean) return null;
    const normalizedList = (citiesCatalog || []).map(normalizeCityEntry).filter(Boolean);
    for (const entry of normalizedList) {
        const cityNorm = stripAccents(entry.city);
        if (cityNorm === clean) return entry;
        if (Array.isArray(entry.aliases) && entry.aliases.some((a) => stripAccents(a) === clean)) {
            return entry;
        }
    }
    for (const entry of normalizedList) {
        const cityNorm = stripAccents(entry.city);
        if (cityNorm && clean.includes(cityNorm)) return entry;
        if (Array.isArray(entry.aliases) && entry.aliases.some((a) => clean.includes(stripAccents(a)))) {
            return entry;
        }
    }
    return null;
}

export function resolveCompanyCityFromSettings(settings = {}, citiesCatalog = DEFAULT_MOROCCAN_CITIES) {
    const explicit = String(settings.company_city || settings.company_origin || "").trim();
    if (explicit) {
        const matched = findCityEntry(explicit, citiesCatalog);
        return matched ? matched.city : explicit;
    }
    const textHint = [settings.rc, settings.company_address, settings.adress].filter(Boolean).join(" ");
    const hinted = findCityEntry(textHint, citiesCatalog);
    return hinted ? hinted.city : "Dakhla";
}

export function buildFiscalContext(settings = {}, citiesCatalog = DEFAULT_MOROCCAN_CITIES) {
    const cityName = resolveCompanyCityFromSettings(settings, citiesCatalog);
    const cityEntry = findCityEntry(cityName, citiesCatalog);
    const regimeMode = ["auto", "exempt_zero", "standard_tva"].includes(settings.company_tva_regime)
        ? settings.company_tva_regime
        : "auto";
    const explicitRateRaw = settings.company_tva_rate;
    const explicitRate = explicitRateRaw !== null && explicitRateRaw !== undefined && explicitRateRaw !== ""
        ? Number(explicitRateRaw)
        : null;

    let appliesTva = true;
    let defaultRate = 20;
    let reducedRate = 10;
    let regimeCode = "standard_moroccan_tva";

    if (regimeMode === "exempt_zero") {
        appliesTva = false;
        defaultRate = 0;
        reducedRate = 0;
        regimeCode = "manual_exempt_zero";
    } else if (regimeMode === "standard_tva") {
        appliesTva = true;
        defaultRate = Number.isFinite(explicitRate) && explicitRate >= 0 ? explicitRate : 20;
        reducedRate = defaultRate > 0 ? 10 : 0;
        regimeCode = "manual_standard_tva";
    } else if (cityEntry) {
        appliesTva = Boolean(cityEntry.applies_tva);
        defaultRate = appliesTva
            ? (Number.isFinite(explicitRate) && explicitRate > 0 ? explicitRate : Number(cityEntry.default_tva_rate ?? 20))
            : 0;
        reducedRate = appliesTva ? Number(cityEntry.reduced_tva_rate ?? 10) : 0;
        regimeCode = appliesTva
            ? "standard_moroccan_tva"
            : (cityEntry.zone_type === "free_zone" ? "free_zone_exempt" : "southern_province_exempt");
    } else {
        appliesTva = true;
        defaultRate = Number.isFinite(explicitRate) && explicitRate >= 0 ? explicitRate : 20;
        reducedRate = 10;
        regimeCode = "standard_moroccan_tva";
    }

    const displayRate = Number(defaultRate % 1 === 0 ? defaultRate.toFixed(0) : defaultRate.toFixed(2));
    const badgeLabel = appliesTva
        ? `${cityName} • TVA ${displayRate}%`
        : `${cityName} • 0% TVA`;

    return {
        company_city: cityName,
        company_region: cityEntry?.region || "",
        zone_type: cityEntry?.zone_type || (appliesTva ? "standard" : "southern_province"),
        applies_tva: appliesTva,
        default_tva_rate: defaultRate,
        reduced_tva_rate: reducedRate,
        export_tva_rate: 0,
        regime_code: regimeCode,
        regime_mode: regimeMode,
        badge_label: badgeLabel,
        explanation: appliesTva
            ? `Unified Moroccan CGI TVA applies in ${cityName}: ${displayRate}% standard (${reducedRate}% reduced, 0% Export).`
            : `${cityName} operates under 0% TVA / Hors Champ TVA (${cityEntry?.zone_type === "free_zone" ? "Zone Franche" : "Provinces du Sud"}, HT = Net).`,
    };
}

export const useCompanySettings = defineStore("companySettings", {
    state: () => {
        return {
            settings: {},
            fiscalContextData: null,
            moroccanCitiesList: [],
        };
    },
    actions: {
        /**
         * Fetch company settings + fiscal context from the API.
         */
        fetchSettings: async function () {
            try {
                const res = await axios.get("/api/company-settings");
                const payload = res.data || {};
                this.settings = payload.settings || {};
                if (payload.fiscal_context && typeof payload.fiscal_context === "object") {
                    this.fiscalContextData = payload.fiscal_context;
                }
                if (Array.isArray(payload.moroccan_cities) && payload.moroccan_cities.length > 0) {
                    this.moroccanCitiesList = payload.moroccan_cities.map(normalizeCityEntry).filter(Boolean);
                }
                return this.settings;
            } catch (e) {
                console.error("[CompanySettings] Failed to fetch:", e);
            }
        },

        /**
         * Update settings from API responses or WebSocket broadcast payloads.
         * Supports both flat key-value settings maps and wrapped { settings, fiscal_context, moroccan_cities }.
         */
        setSettings: function (payload) {
            if (!payload || typeof payload !== "object") return;
            const rawSettings = payload.settings && typeof payload.settings === "object"
                ? payload.settings
                : payload;

            const { fiscal_context, moroccan_cities, ...rest } = rawSettings;
            const resolvedFiscal = payload.fiscal_context || fiscal_context || null;
            const resolvedCities = Array.isArray(payload.moroccan_cities)
                ? payload.moroccan_cities
                : (Array.isArray(moroccan_cities) ? moroccan_cities : null);

            const supportFallback = payload.support && typeof payload.support === "object"
                ? {
                    ...(rest.support_contact_name === undefined && payload.support.support_contact_name !== undefined
                        ? { support_contact_name: payload.support.support_contact_name }
                        : {}),
                    ...(rest.support_phone === undefined && payload.support.support_phone !== undefined
                        ? { support_phone: payload.support.support_phone }
                        : {}),
                    ...(rest.support_whatsapp === undefined && payload.support.support_whatsapp !== undefined
                        ? { support_whatsapp: payload.support.support_whatsapp }
                        : {}),
                    ...(rest.support_email === undefined && payload.support.support_email !== undefined
                        ? { support_email: payload.support.support_email }
                        : {}),
                }
                : {};

            this.settings = { ...this.settings, ...supportFallback, ...rest };
            if (resolvedCities && resolvedCities.length > 0) {
                this.moroccanCitiesList = resolvedCities.map(normalizeCityEntry).filter(Boolean);
            }
            if (resolvedFiscal && typeof resolvedFiscal === "object") {
                this.fiscalContextData = resolvedFiscal;
            } else if (
                rest.company_city !== undefined ||
                rest.company_origin !== undefined ||
                rest.company_tva_regime !== undefined ||
                rest.company_tva_rate !== undefined
            ) {
                this.fiscalContextData = buildFiscalContext(this.settings, this.moroccanCities);
            }
        },
    },
    getters: {
        getSettings: (state) => state.settings,
        getValue: (state) => (key, defaultVal = null) => {
            return state.settings[key] ?? defaultVal;
        },
        moroccanCities: (state) => {
            const raw = Array.isArray(state.moroccanCitiesList) && state.moroccanCitiesList.length > 0
                ? state.moroccanCitiesList
                : DEFAULT_MOROCCAN_CITIES;
            return raw.map(normalizeCityEntry).filter(Boolean);
        },
        companyCity(state) {
            if (state.fiscalContextData?.company_city && !state.settings.company_city && !state.settings.company_origin) {
                return state.fiscalContextData.company_city;
            }
            return resolveCompanyCityFromSettings(state.settings, this.moroccanCities);
        },
        fiscalContext(state) {
            const computed = buildFiscalContext(state.settings, this.moroccanCities);
            if (
                state.fiscalContextData &&
                typeof state.fiscalContextData === "object" &&
                stripAccents(state.fiscalContextData.company_city) === stripAccents(computed.company_city) &&
                (state.fiscalContextData.regime_mode || "auto") === computed.regime_mode
            ) {
                return { ...computed, ...state.fiscalContextData };
            }
            return computed;
        },
        appliesTva() {
            return Boolean(this.fiscalContext.applies_tva);
        },
        defaultTvaRate() {
            return Number(this.fiscalContext.default_tva_rate || 0);
        },
        tvaBadgeLabel() {
            return this.fiscalContext.badge_label || `${this.companyCity} • ${this.appliesTva ? `TVA ${this.defaultTvaRate}%` : "0% TVA"}`;
        },
        companyName: (state) => state.settings.company_name || "",
        directorName: (state) => state.settings.director_name || "",
        directorGender: (state) => state.settings.director_gender || "male",
        companyOrigin: (state) => state.settings.company_origin || state.settings.company_city || "",
        companyAddress: (state) => state.settings.company_address || "",
        companyTvaRegime: (state) => state.settings.company_tva_regime || "auto",
        companyTvaRate: (state) => state.settings.company_tva_rate ?? "",
        swiftCode: (state) => state.settings.swift_code || "",
        phoneNumber: (state) => state.settings.phone_number || "",
        faxNumber: (state) => state.settings.fax_number || "",
        email: (state) => state.settings.email || "",
        bankName: (state) => state.settings.bank_name || "",
        bankAgency: (state) => state.settings.bank_agency || "",
        bankAccountNumber: (state) => state.settings.bank_account_number || "",
        iban: (state) => state.settings.iban || "",
        supportContactName: (state) => state.settings.support_contact_name || "",
        supportPhone: (state) => state.settings.support_phone || "",
        supportWhatsapp: (state) => state.settings.support_whatsapp || "",
        supportEmail: (state) => state.settings.support_email || "",
        supportContact: (state) => buildSupportContact(state.settings),
        capital: (state) => state.settings.capital || "",
        ice: (state) => state.settings.ice || "",
        rc: (state) => state.settings.rc || "",
        cnss: (state) => state.settings.cnss || "",
        tvaNumber: (state) => state.settings.tva_number || "",
        logoInvoiceUrl: (state) => state.settings.logo_invoice_url || "",
        logoInvoiceBodyUrl: (state) => state.settings.logo_invoice_body_url || "",
        invoiceHeaderImageUrl: (state) => state.settings.invoice_header_image_url || "",
    },
});
