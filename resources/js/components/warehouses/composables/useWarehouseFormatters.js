import { computed } from 'vue';
import moment from 'moment';
import { useMain } from '@/stores/Main';
import { useI18n } from '@/plugins/i18n';
import { normalizeStockType } from '@/utils/warehouseSelectHelper';

const LOCALE_INTL_MAP = {
  fr: 'fr-FR',
  en: 'en-US',
  es: 'es-ES',
};

export function useWarehouseFormatters() {
  const main = useMain();
  const { t, te, locale } = useI18n();

  const isDark = computed(() => Boolean(main.is_dark));
  const currency = computed(() => main.currency || 'Dh');
  const activeLocale = computed(() => locale.value || main.lang?.code || 'fr');
  const intlLocale = computed(() => LOCALE_INTL_MAP[activeLocale.value] || 'fr-FR');

  function tLabel(key, fallback = '') {
    if (!key) return fallback || '';
    try {
      if (te && te(key)) {
        return t(key);
      }
    } catch {
      // ignore i18n lookup failures
    }
    return fallback || key;
  }

  function formatNumber(val, decimals = 2) {
    const num = Number(val);
    if (!Number.isFinite(num)) {
      return new Intl.NumberFormat(intlLocale.value, {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
      }).format(0);
    }
    return new Intl.NumberFormat(intlLocale.value, {
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals,
    }).format(num);
  }

  function formatInteger(val) {
    return formatNumber(val, 0);
  }

  function formatWeight(val, unit = 'Kg') {
    return `${formatNumber(val, 2)} ${unit}`;
  }

  function formatCurrency(val) {
    return `${formatNumber(val, 2)} ${currency.value}`;
  }

  function formatDate(val) {
    if (!val) return '-';
    const d = moment(val);
    if (!d.isValid()) return String(val);
    try {
      return new Intl.DateTimeFormat(intlLocale.value, {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
      }).format(d.toDate());
    } catch {
      return d.format(main.date_format || 'DD/MM/YYYY');
    }
  }

  function isCompanyChamber(item) {
    if (!item) return false;
    return normalizeStockType(item.stock_type) === 'company';
  }

  function getOwnershipMeta(item) {
    const stockType = normalizeStockType(item?.stock_type);
    if (item && stockType === 'spare_parts') {
      return {
        isCompany: false,
        isSpareParts: true,
        partnerType: null,
        label: tLabel('spare_parts_stock', 'Spare Parts Stock'),
        shortLabel: tLabel('stock_type_spare_parts_short', 'Spare Parts'),
        color: '#2563EB',
        icon: 'mdi-tools',
      };
    }
    if (!item || stockType === 'company') {
      return {
        isCompany: true,
        isSpareParts: false,
        partnerType: null,
        label: tLabel('company_stock', 'Company Stock'),
        shortLabel: tLabel('stock_type_company_short', 'Company'),
        color: '#a21ee5',
        icon: 'mdi-factory',
      };
    }
    const cName = item.client_name || item.client?.name;
    const sName = item.supplier_name || item.supplier?.name;
    const pName = item.partner_name || cName || sName;
    if (item.supplier_id && !item.client_id) {
      return {
        isCompany: false,
        isSpareParts: false,
        partnerType: 'supplier',
        label: pName ? `${tLabel('supplier', 'Supplier')}: ${pName}` : tLabel('supplier_held_stock', 'Supplier Stock'),
        shortLabel: pName || tLabel('supplier', 'Supplier'),
        color: '#E65100',
        icon: 'mdi-truck-delivery-outline',
      };
    }
    return {
      isCompany: false,
      isSpareParts: false,
      partnerType: 'client',
      label: pName ? `${tLabel('client', 'Client')}: ${pName}` : tLabel('client_held_stock', 'Client Stock'),
      shortLabel: pName || tLabel('client', 'Client'),
      color: '#00838F',
      icon: 'mdi-account-tie-outline',
    };
  }

  function formatWapDateRange(item) {
    if (!item) return '';
    if (item.wap_date_start && item.wap_date_end) {
      return `[${formatDate(item.wap_date_start)} .. ${formatDate(item.wap_date_end)}]`;
    }
    if (item.wap_date_start) {
      return `${tLabel('from_date', 'Since')} ${formatDate(item.wap_date_start)}`;
    }
    return '';
  }

  function getWapBadgeMeta(item) {
    const src = item?.wap_source || 'historical';
    const scope = item?.wap_scope || 'historical';
    const rangeText = formatWapDateRange(item);
    const scopeLabel = scope === 'chamber'
      ? tLabel('chamber_rule', 'Chamber Rule')
      : (scope === 'global' ? tLabel('global_rule', 'Global Rule') : null);

    if (src === 'ongoing') {
      return {
        source: 'ongoing',
        label: tLabel('ongoing', 'Ongoing'),
        rangeText,
        scopeLabel,
        color: '#00897B',
        icon: 'mdi-infinity',
        isConfigured: true,
      };
    }
    if (src === 'dated') {
      return {
        source: 'dated',
        label: rangeText || tLabel('dated_rule', 'Dated'),
        rangeText,
        scopeLabel,
        color: '#1E88E5',
        icon: 'mdi-calendar-range',
        isConfigured: true,
      };
    }
    if (src === 'mixed') {
      return {
        source: 'mixed',
        label: tLabel('mixed_rules', 'Mixed WAP'),
        rangeText,
        scopeLabel,
        color: '#a21ee5',
        icon: 'mdi-layers-outline',
        isConfigured: true,
      };
    }
    return {
      source: 'historical',
      label: tLabel('historical', 'Historical'),
      rangeText: '',
      scopeLabel: null,
      color: '#546E7A',
      icon: 'mdi-history',
      isConfigured: false,
    };
  }

  function getSejourBadgeMeta(item) {
    if (!item || !item.has_sejour) {
      return {
        active: false,
        status: 'none',
        label: tLabel('no_sejour', 'No Séjour'),
        color: '#546E7A',
        rateText: '',
      };
    }
    const cur = currency.value;
    const dayUnit = tLabel('days_short', 'd');
    const rate = Number(item.sejour_daily_rate || 0);
    const status = item.sejour_status || 'none';
    const statusLabel = status === 'ongoing'
      ? tLabel('sejour_ongoing', 'Ongoing')
      : (status === 'dated' ? tLabel('sejour_dated', 'Dated') : tLabel('sejour_active', 'Séjour Active'));
    return {
      active: status !== 'none',
      status,
      label: statusLabel,
      color: status === 'ongoing' ? '#00897B' : (status === 'dated' ? '#1E88E5' : '#FB8C00'),
      rateText: rate > 0 ? `${rate.toFixed(4)} ${cur}/Kg/${dayUnit}` : '',
    };
  }

  function getAgeCategoryColor(category) {
    switch (category) {
      case 'fresh': return '#00897B';
      case 'medium': return '#1E88E5';
      case 'mature': return '#FB8C00';
      case 'aged': return '#DC2626';
      default: return '#546E7A';
    }
  }

  function getAgeCategoryLabel(category) {
    switch (category) {
      case 'fresh': return tLabel('age_fresh', '< 30d');
      case 'medium': return tLabel('age_medium', '30-90d');
      case 'mature': return tLabel('age_mature', '90-180d');
      case 'aged': return tLabel('age_aged', '> 180d');
      default: return category || '-';
    }
  }

  function getEmballageIcon(type) {
    switch (type) {
      case 'Cartons': return 'mdi-package-variant-closed';
      case 'Plastiques': return 'mdi-bag-personal-outline';
      case 'Feuillard': return 'mdi-tape-measure';
      case 'Cellophane': return 'mdi-filmstrip';
      case 'Palettes': return 'mdi-pallet';
      default: return 'mdi-package-variant';
    }
  }

  function getEmballageColor(type) {
    switch (type) {
      case 'Cartons': return '#6D4C41';
      case 'Plastiques': return '#0284C7';
      case 'Feuillard': return '#E65100';
      case 'Cellophane': return '#00897B';
      case 'Palettes': return '#546E7A';
      default: return '#546E7A';
    }
  }

  function lotStatusColor(status) {
    if (status === 'in_stock') return '#00897B';
    if (status === 'partially_out') return '#FB8C00';
    return '#546E7A';
  }

  function lotStatusLabel(status) {
    if (status === 'in_stock') return tLabel('in_stock_label', 'In Stock');
    if (status === 'partially_out') return tLabel('partially_out', 'Partially Out');
    return tLabel('depleted', 'Depleted');
  }

  function ageColor(days) {
    const d = Number(days) || 0;
    if (d < 7) return '#00897B';
    if (d <= 30) return '#1E88E5';
    if (d <= 90) return '#FB8C00';
    return '#DC2626';
  }

  function getAgeClass(days) {
    const d = Number(days) || 0;
    if (d < 7) return 'age-fresh';
    if (d <= 30) return 'age-optimal';
    if (d <= 90) return 'age-warning';
    return 'age-alert';
  }

  function tIcon(cleanType) {
    if (cleanType === 'PackageType') return 'mdi-package-variant-closed';
    if (cleanType === 'GuanoType') return 'mdi-sprout';
    return 'mdi-fish';
  }

  function tColor(cleanType) {
    if (cleanType === 'PackageType') return '#6D4C41';
    if (cleanType === 'GuanoType') return '#388E3C';
    return '#00897B';
  }

  function articleTypeLabel(cleanType) {
    if (cleanType === 'FishType') return tLabel('stockable_fishtype_short', 'Fish');
    if (cleanType === 'GuanoType') return tLabel('stockable_guanotype_short', 'Guano');
    if (cleanType === 'PackageType') return tLabel('stockable_packagetype_short', 'Packaging');
    return cleanType || '';
  }

  function srcLabel(sourceType) {
    if (!sourceType) return tLabel('movement', 'Movement');
    if (sourceType.includes('Shipping')) return tLabel('src_shipping', 'Shipping');
    if (sourceType.includes('Production')) return tLabel('src_production', 'Production');
    if (sourceType.includes('Charge')) return tLabel('src_reception', 'Reception');
    if (sourceType.includes('Transfer')) return tLabel('src_transfer', 'Transfer');
    if (sourceType.includes('Inventory')) return tLabel('src_inventory', 'Inventory');
    return sourceType;
  }

  function srcColor(sourceType) {
    if (!sourceType) return '#546E7A';
    if (sourceType.includes('Shipping')) return '#4643a0';
    if (sourceType.includes('Production')) return '#00897B';
    if (sourceType.includes('Charge')) return '#42A5F5';
    if (sourceType.includes('Transfer')) return '#F9A825';
    if (sourceType.includes('Inventory')) return '#6D4C41';
    return '#546E7A';
  }

  function formatEventTitle(ev) {
    if (!ev) return '';
    const id = ev.source_id || '';
    const action = ev.event_action;
    const map = {
      inflow_charge: ['event_inflow_charge', 'Reception / Charge #{id}'],
      inflow_production: ['event_inflow_production', 'Production #{id}'],
      inflow_transfer: ['event_inflow_transfer', 'Inter-Chamber Transfer #{id}'],
      inflow_inventory: ['event_inflow_inventory', 'Inventory Calibration #{id}'],
      inflow_default: ['event_inflow_default', 'Stock In #{id}'],
      outflow_shipping: ['event_outflow_shipping', 'Client Shipping #{id}'],
      outflow_production: ['event_outflow_production', 'Production Consumption #{id}'],
      outflow_transfer: ['event_outflow_transfer', 'Outgoing Transfer #{id}'],
      outflow_reset: ['event_outflow_reset', 'Stock Reset Adjustment'],
      outflow_default: ['event_outflow_default', 'Stock Out #{id}'],
    };
    if (action && map[action]) {
      return tLabel(map[action][0], map[action][1]).replace('{id}', id);
    }
    return ev.title || '';
  }

  function directionLabel(ev) {
    if (!ev) return '';
    if (typeof ev === 'string') {
      const norm = ev.trim().toUpperCase();
      if (norm === 'IN' || norm === 'INFLOW' || norm === 'STOCK_IN') {
        return tLabel('direction_inflow', 'IN');
      }
      if (norm === 'TRANSFER' || norm === 'TRANSFERT') {
        return tLabel('direction_transfer', 'TRANSFER');
      }
      if (norm === 'OUT' || norm === 'OUTFLOW' || norm === 'STOCK_OUT') {
        return tLabel('direction_outflow', 'OUT');
      }
      return norm;
    }
    if (ev.is_inflow) return tLabel('direction_inflow', 'IN');
    if (ev.type === 'transfer') return tLabel('direction_transfer', 'TRANSFER');
    if (typeof ev.direction === 'string') return directionLabel(ev.direction);
    return tLabel('direction_outflow', 'OUT');
  }

  function voucherTypeLabel(type) {
    if (type === 'Charge') return tLabel('voucher_type_charge', 'Charge / Reception');
    if (type === 'Production') return tLabel('voucher_type_production', 'Production');
    if (type === 'Inventory') return tLabel('voucher_type_inventory', 'Inventory');
    if (type === 'Transfer') return tLabel('voucher_type_transfer', 'Transfer');
    return type || '';
  }

  function formatPartnerLabel(partner) {
    if (!partner) return '-';
    if (partner === 'Inventaire') return tLabel('partner_inventory', 'Inventory');
    if (partner === 'Usine') return tLabel('partner_factory', 'Factory');
    if (partner === 'Sortie') return tLabel('partner_outflow', 'Outflow');
    if (partner === 'Atelier de Traitement') return tLabel('partner_processing_workshop', 'Processing Workshop');
    return partner;
  }

  /**
   * Safe Blob CSV downloader (no encodeURI, avoids # truncation & memory leaks).
   */
  function exportRowsToCsv({ headers = [], rows = [], filename = 'warehouse_export.csv' }) {
    const esc = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const headerLine = headers.map(esc).join(',');
    const bodyLines = rows.map((r) => (Array.isArray(r) ? r.map(esc).join(',') : ''));
    const csvContent = '\uFEFF' + [headerLine, ...bodyLines].join('\r\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.setAttribute('href', url);
    link.setAttribute('download', filename);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  /**
   * Dynamic XLSX loader & exporter (code-splits xlsx out of initial route bundle).
   */
  async function exportRowsToXlsx({ sheets = null, data = [], sheetName = 'Stock', filename = 'warehouse_export.xlsx' }) {
    const xlsxMod = await import('xlsx');
    const XLSX = xlsxMod?.utils ? xlsxMod : (xlsxMod?.default || xlsxMod);
    const wb = XLSX.utils.book_new();
    const list = Array.isArray(sheets) && sheets.length ? sheets : [{ name: sheetName, data }];
    list.forEach((s, idx) => {
      const ws = XLSX.utils.json_to_sheet(s.data || []);
      const safeName = String(s.name || `Sheet_${idx + 1}`).slice(0, 31).replace(/[\\/?*[\]:]/g, '_');
      XLSX.utils.book_append_sheet(wb, ws, safeName);
    });
    XLSX.writeFile(wb, filename);
  }

  async function exportSingleLotToXlsx(lot) {
    if (!lot) return;
    const tracking = lot.reception_tracking_number || lot.lot_number || 'lot';
    const rows = (lot.articles || []).length
      ? lot.articles.map((art) => ({
          [tLabel('lot_number', 'Tracking No.')]: tracking,
          [tLabel('date', 'Date')]: lot.first_date || lot.date || '-',
          [tLabel('warehouse', 'Chamber')]: art.warehouse_name || lot.primary_warehouse || '-',
          [tLabel('article_type_name', 'Article')]: art.article_name || '-',
          [tLabel('fish_family', 'Family')]: art.fish_family || art.family_name || '-',
          [tLabel('remaining_weight_label', 'Remaining Weight (Kg)')]: art.remaining_weight ?? 0,
          [tLabel('package_count', 'Boxes')]: art.remaining_boxes ?? art.package_count ?? 0,
          [tLabel('wap', 'WAP')]: art.unit_price ?? 0,
          [tLabel('status', 'Status')]: lotStatusLabel(lot.status || 'in_stock'),
        }))
      : [{
          [tLabel('lot_number', 'Tracking No.')]: tracking,
          [tLabel('date', 'Date')]: lot.date || lot.first_date || '-',
          [tLabel('supplier', 'Supplier')]: lot.supplier_name || '-',
          [tLabel('remaining_weight_label', 'Remaining Weight (Kg)')]: lot.remaining_weight ?? 0,
          [tLabel('package_count', 'Boxes')]: lot.package_count ?? lot.remaining_boxes ?? 0,
          [tLabel('wap', 'WAP')]: lot.configured_wap ?? lot.unit_price ?? 0,
          [tLabel('valuation', 'Valuation')]: lot.total_price ?? lot.total_valuation ?? 0,
        }];

    await exportRowsToXlsx({
      data: rows,
      sheetName: `Lot_${String(tracking).slice(0, 24)}`,
      filename: `Lot_${String(tracking).replace(/[^a-zA-Z0-9_-]/g, '_')}.xlsx`,
    });
  }

  return {
    main,
    currency,
    isDark,
    locale: activeLocale,
    intlLocale,
    tLabel,
    formatNumber,
    formatInteger,
    formatWeight,
    formatCurrency,
    formatDate,
    isCompanyChamber,
    getOwnershipMeta,
    formatWapDateRange,
    getWapBadgeMeta,
    getSejourBadgeMeta,
    getAgeCategoryColor,
    getAgeCategoryLabel,
    getEmballageIcon,
    getEmballageColor,
    lotStatusColor,
    lotStatusLabel,
    ageColor,
    getAgeClass,
    tIcon,
    tColor,
    articleTypeLabel,
    srcLabel,
    srcColor,
    formatEventTitle,
    directionLabel,
    voucherTypeLabel,
    formatPartnerLabel,
    exportRowsToCsv,
    exportRowsToXlsx,
    exportSingleLotToXlsx,
  };
}
