/**
 * Context-aware warehouse / cold chamber grouping, labeling, and auto-selection helper
 * shared across Charge, Production, Shipping, Inventory, Warehouse Transfer, and Spare Parts flows.
 *
 * Stock regimes:
 *  - 'company'     : company-owned cold storage chambers (merchandise, excluding packaging)
 *  - 'third_party' : client / supplier partner chambers (merchandise, excluding packaging)
 *  - 'packaging'   : packaging / emballage chambers (merchandise with is_carton_source or PackageType)
 *  - 'spare_parts' : spare parts & MRO storekeeper warehouses (never mixed with merchandise)
 *
 * Groups chambers into:
 *  - 'linked'        : chambers linked to the active Client or Supplier
 *  - 'company'       : company-owned chambers (stock_type === 'company')
 *  - 'other_partner' : third-party chambers belonging to other clients/suppliers
 *  - 'spare_parts'   : spare parts storekeeper warehouses (only when scope includes spare_parts/all)
 */

const SPARE_PARTS_ALIASES = new Set(['spare_parts', 'spare_part', 'spare', 'spare-parts', 'mro']);
const THIRD_PARTY_ALIASES = new Set(['third_party', 'client', 'partner']);

export const MERCHANDISE_STOCK_REGIMES = Object.freeze(['company', 'third_party', 'packaging']);

const MERCHANDISE_REGIME_SET = new Set(MERCHANDISE_STOCK_REGIMES);

export const STOCK_REGIME_META = Object.freeze({
  company: Object.freeze({
    value: 'company',
    labelKey: 'company_stock',
    icon: 'mdi-domain',
    color: '#a21ee5',
  }),
  third_party: Object.freeze({
    value: 'third_party',
    labelKey: 'client_partner_stock',
    icon: 'mdi-handshake-outline',
    color: '#00838F',
  }),
  packaging: Object.freeze({
    value: 'packaging',
    labelKey: 'packaging_stock',
    icon: 'mdi-package-variant-closed',
    color: '#546E7A',
  }),
  spare_parts: Object.freeze({
    value: 'spare_parts',
    labelKey: 'spare_parts_stock',
    icon: 'mdi-tools',
    color: '#2563EB',
  }),
});

export function getStockRegimeOptions(t = defaultT) {
  const translate = typeof t === 'function' ? t : defaultT;
  return MERCHANDISE_STOCK_REGIMES.map((regime) => {
    const meta = STOCK_REGIME_META[regime];
    return {
      value: meta.value,
      title: translate(meta.labelKey),
      icon: meta.icon,
      color: meta.color,
    };
  });
}

export function getStockRegimeMeta(regime, t = defaultT) {
  const translate = typeof t === 'function' ? t : defaultT;
  const key = String(regime || '').trim().toLowerCase();
  const meta = Object.prototype.hasOwnProperty.call(STOCK_REGIME_META, key)
    ? STOCK_REGIME_META[key]
    : null;
  if (meta) {
    return {
      value: meta.value,
      title: translate(meta.labelKey),
      icon: meta.icon,
      color: meta.color,
    };
  }
  return {
    value: key,
    title: key ? translate(key) : '',
    icon: 'mdi-warehouse',
    color: '#546E7A',
  };
}

export function normalizeStockType(stockType) {
  const val = String(stockType || '').trim().toLowerCase();
  if (THIRD_PARTY_ALIASES.has(val)) return 'third_party';
  if (SPARE_PARTS_ALIASES.has(val)) return 'spare_parts';
  return 'company';
}

export function isPackagingWarehouse(warehouse) {
  if (!warehouse || typeof warehouse !== 'object') return false;
  return normalizeStockType(warehouse?.stock_type) !== 'spare_parts'
    && (Boolean(warehouse?.is_carton_source)
      || String(warehouse?.warehouse_type || '').trim().toLowerCase() === 'packagetype');
}

export function resolveWarehouseStockRegime(warehouse) {
  if (warehouse && typeof warehouse === 'object') {
    const hasRawFields = warehouse.stock_type !== undefined
      || warehouse.warehouse_type !== undefined
      || warehouse.is_carton_source !== undefined;
    if (!hasRawFields) {
      const precomputed = String(warehouse.stock_regime ?? warehouse.stockRegime ?? '').trim().toLowerCase();
      if (precomputed && Object.prototype.hasOwnProperty.call(STOCK_REGIME_META, precomputed)) {
        return precomputed;
      }
    }
  }
  if (normalizeStockType(warehouse?.stock_type) === 'spare_parts') {
    return 'spare_parts';
  }
  if (isPackagingWarehouse(warehouse)) {
    return 'packaging';
  }
  if (normalizeStockType(warehouse?.stock_type) === 'third_party') {
    return 'third_party';
  }
  return 'company';
}

export function normalizeAllowedStockRegimes(allowedRegimes) {
  if (!Array.isArray(allowedRegimes) || allowedRegimes.length === 0) {
    return [];
  }
  const normalized = [];
  const seen = new Set();
  allowedRegimes.forEach((raw) => {
    if (typeof raw !== 'string') return;
    const val = raw.trim().toLowerCase();
    if (MERCHANDISE_REGIME_SET.has(val) && !seen.has(val)) {
      seen.add(val);
      normalized.push(val);
    }
  });
  return normalized;
}

export function isSparePartsWarehouse(warehouse) {
  if (!warehouse) return false;
  return normalizeStockType(warehouse.stock_type) === 'spare_parts';
}

export function isMerchandiseWarehouse(warehouse) {
  if (!warehouse) return false;
  return normalizeStockType(warehouse.stock_type) !== 'spare_parts';
}

export function filterWarehousesByScope(warehouses = [], scope = 'merchandise') {
  const list = Array.isArray(warehouses) ? warehouses : [];
  const normalizedScope = String(scope || 'merchandise').trim().toLowerCase();
  if (normalizedScope === 'all') {
    return list;
  }
  if (SPARE_PARTS_ALIASES.has(normalizedScope)) {
    return list.filter(isSparePartsWarehouse);
  }
  if (normalizedScope === 'company') {
    return list.filter((w) => w && normalizeStockType(w.stock_type) === 'company');
  }
  if (normalizedScope === 'third_party' || normalizedScope === 'other_partner') {
    return list.filter((w) => w && normalizeStockType(w.stock_type) === 'third_party');
  }
  return list.filter(isMerchandiseWarehouse);
}

function toId(val) {
  if (val === null || val === undefined || val === '') return null;
  const n = Number(val);
  return Number.isFinite(n) ? n : null;
}

/**
 * Determine whether a warehouse is permitted under a detail category's
 * `allowed_stock_regimes` restriction.
 *
 * - Returns `true` when normalized `allowedStockRegimes` is empty (unrestricted).
 * - Otherwise returns `true` iff `resolveWarehouseStockRegime(warehouse)` is included
 *   in the normalized `allowedStockRegimes` set.
 */
export function isWarehouseAllowedByStockRegimes(warehouse, allowedStockRegimes) {
  const normalizedAllowed = normalizeAllowedStockRegimes(allowedStockRegimes);
  if (normalizedAllowed.length === 0) {
    return true;
  }
  if (!warehouse || typeof warehouse !== 'object') {
    return false;
  }
  const allowedSet = new Set(normalizedAllowed);
  return allowedSet.has(resolveWarehouseStockRegime(warehouse));
}

/**
 * Filter a warehouse list to only those matching `allowedStockRegimes`.
 *
 * - Non-mutating: never mutates `warehouses` or any warehouse item inside it.
 * - If `warehouses` is not an array, returns `[]`.
 * - If normalized `allowedStockRegimes` is empty, returns `warehouses` unchanged.
 * - If `preserveWarehouseId` is provided and exists in `warehouses` but was excluded by the
 *   regime filter, appends a shallow copy `{ ...orig, _preservedOutsideRegime: true }`
 *   so Edit forms never blank out or mutate historical rows.
 */
export function filterWarehousesByAllowedStockRegimes(
  warehouses,
  allowedStockRegimes,
  { preserveWarehouseId = null } = {}
) {
  if (!Array.isArray(warehouses)) {
    return [];
  }
  const normalizedAllowed = normalizeAllowedStockRegimes(allowedStockRegimes);
  if (normalizedAllowed.length === 0) {
    return warehouses;
  }

  const allowedSet = new Set(normalizedAllowed);
  const filtered = warehouses.filter((w) => {
    if (!w || typeof w !== 'object') return false;
    return allowedSet.has(resolveWarehouseStockRegime(w));
  });

  const preserveId = toId(preserveWarehouseId);
  if (preserveId !== null) {
    const alreadyPresent = filtered.some((w) => toId(w?.id) === preserveId);
    if (!alreadyPresent) {
      const orig = warehouses.find((w) => toId(w?.id) === preserveId);
      if (orig) {
        filtered.push({ ...orig, _preservedOutsideRegime: true });
      }
    }
  }

  return filtered;
}

function defaultT(key, params = {}) {
  let str = String(key);
  Object.entries(params || {}).forEach(([k, v]) => {
    str = str.replace(`{${k}}`, String(v ?? ''));
  });
  return str;
}

/**
 * Build lookup maps for resolving partner owners (including via partner.warehouses fallback).
 */
export function buildPartnerMaps(clients = [], suppliers = []) {
  const clientsById = new Map();
  const suppliersById = new Map();
  const warehouseToClient = new Map();
  const warehouseToSupplier = new Map();

  (clients || []).forEach((c) => {
    const cid = toId(c?.id);
    if (cid === null) return;
    clientsById.set(cid, c);
    if (Array.isArray(c.warehouses)) {
      c.warehouses.forEach((cw) => {
        const wid = toId(cw?.id ?? cw);
        if (wid !== null && !warehouseToClient.has(wid)) {
          warehouseToClient.set(wid, c);
        }
      });
    }
  });

  (suppliers || []).forEach((s) => {
    const sid = toId(s?.id);
    if (sid === null) return;
    suppliersById.set(sid, s);
    if (Array.isArray(s.warehouses)) {
      s.warehouses.forEach((sw) => {
        const wid = toId(sw?.id ?? sw);
        if (wid !== null && !warehouseToSupplier.has(wid)) {
          warehouseToSupplier.set(wid, s);
        }
      });
    }
  });

  return { clientsById, suppliersById, warehouseToClient, warehouseToSupplier };
}

/**
 * Enrich a single warehouse record with ownership, group, labels, and search metadata.
 */
export function enrichWarehouse(warehouse, options = {}) {
  if (!warehouse) return null;
  const {
    clientId = null,
    supplierId = null,
    clients = [],
    suppliers = [],
    t = defaultT,
    maps = null,
    formatItem = null,
  } = options;

  const resolvedMaps = maps || buildPartnerMaps(clients, suppliers);
  const wid = toId(warehouse.id);
  const activeClientId = toId(clientId);
  const activeSupplierId = toId(supplierId);

  const normalizedStockType = normalizeStockType(warehouse.stock_type);
  const isSpareParts = normalizedStockType === 'spare_parts';

  const fallbackClient = !isSpareParts && wid !== null ? resolvedMaps.warehouseToClient.get(wid) : null;
  const fallbackSupplier = !isSpareParts && wid !== null ? resolvedMaps.warehouseToSupplier.get(wid) : null;

  const wClientId = isSpareParts
    ? null
    : (toId(warehouse.client_id) ?? toId(warehouse.client?.id) ?? toId(fallbackClient?.id));
  const wSupplierId = isSpareParts
    ? null
    : (toId(warehouse.supplier_id) ?? toId(warehouse.supplier?.id) ?? toId(fallbackSupplier?.id));

  let ownerType = null;
  let ownerId = null;
  let ownerName = null;

  if (!isSpareParts && wClientId !== null) {
    ownerType = 'client';
    ownerId = wClientId;
    ownerName = warehouse.client?.name
      || resolvedMaps.clientsById.get(wClientId)?.name
      || fallbackClient?.name
      || `#${wClientId}`;
  } else if (!isSpareParts && wSupplierId !== null) {
    ownerType = 'supplier';
    ownerId = wSupplierId;
    ownerName = warehouse.supplier?.name
      || resolvedMaps.suppliersById.get(wSupplierId)?.name
      || fallbackSupplier?.name
      || `#${wSupplierId}`;
  }

  const rawStockType = String(warehouse.stock_type || '').toLowerCase();
  const isThirdParty = !isSpareParts && (
    normalizedStockType === 'third_party'
    || (rawStockType !== 'company' && (wClientId !== null || wSupplierId !== null))
  );

  const matchesClient = !isSpareParts && activeClientId !== null && wClientId !== null && wClientId === activeClientId;
  const matchesSupplier = !isSpareParts && activeSupplierId !== null && wSupplierId !== null && wSupplierId === activeSupplierId;
  const isLinked = matchesClient || matchesSupplier;

  const group = isSpareParts
    ? 'spare_parts'
    : (isLinked ? 'linked' : (!isThirdParty ? 'company' : 'other_partner'));
  const name = warehouse.name || `#${warehouse.id}`;

  const ownerKindLabel = ownerType === 'client'
    ? t('client_id')
    : (ownerType === 'supplier' ? t('supplier') : '');

  let title;
  if (group === 'spare_parts') {
    title = `${name} (${t('stock_type_spare_parts_short')})`;
  } else if (group === 'company') {
    title = `${name} (${t('stock_type_company_short')})`;
  } else if (ownerName) {
    const sameName = ownerName.trim().toLowerCase() === name.trim().toLowerCase();
    title = sameName ? `${name} (${ownerKindLabel})` : `${name} — ${ownerName}`;
  } else {
    title = `${name} (${t('stock_type_third_party_short')})`;
  }

  let ownerBadgeLabel;
  if (group === 'spare_parts') {
    ownerBadgeLabel = t('spare_parts_stock');
  } else if (group === 'company') {
    ownerBadgeLabel = t('company_stock');
  } else if (ownerName) {
    ownerBadgeLabel = `${ownerKindLabel}: ${ownerName}`;
  } else {
    ownerBadgeLabel = t('third_party_stock');
  }

  let shortChipTag;
  if (group === 'spare_parts') {
    shortChipTag = t('stock_type_spare_parts_short');
  } else if (group === 'company') {
    shortChipTag = t('stock_type_company_short');
  } else if (ownerName) {
    shortChipTag = ownerName;
  } else {
    shortChipTag = t('stock_type_third_party_short');
  }

  const searchText = [
    name,
    ownerName,
    ownerKindLabel,
    isSpareParts ? t('spare_parts_stock') : (isThirdParty ? t('third_party_stock') : t('company_stock')),
    isLinked ? t('linked_chamber') : '',
  ].filter(Boolean).join(' ');

  let enriched = {
    title,
    value: warehouse.id,
    id: warehouse.id,
    name,
    group,
    isLinked,
    matchesClient,
    matchesSupplier,
    isCompany: group === 'company',
    isThirdParty,
    isSpareParts,
    stockType: isSpareParts ? 'spare_parts' : (isThirdParty ? 'third_party' : 'company'),
    stockRegime: resolveWarehouseStockRegime(warehouse),
    hasSejour: isSpareParts ? false : Boolean(warehouse.has_sejour),
    ownerType,
    ownerId,
    ownerName,
    ownerBadgeLabel,
    shortChipTag,
    clientId: wClientId,
    supplierId: wSupplierId,
    searchText,
    warehouse,
    _preservedOutsideRegime: Boolean(warehouse._preservedOutsideRegime),
  };

  if (typeof formatItem === 'function') {
    enriched = formatItem(enriched, warehouse) || enriched;
  }

  return enriched;
}

/**
 * Build grouped Vuetify 3 autocomplete items and structured chamber arrays.
 * Defaults `scope` to `'merchandise'` so `spare_parts` warehouses are excluded unless explicitly requested.
 */
export function buildGroupedWarehouseOptions(warehouses = [], options = {}) {
  const {
    clientId = null,
    supplierId = null,
    clients = [],
    suppliers = [],
    t = defaultT,
    scope = 'merchandise',
    excludeIds = [],
    preserveOrder = false,
    formatItem = null,
  } = options;

  const normalizedScope = String(scope || 'merchandise').trim().toLowerCase();
  const stockScope = normalizedScope === 'all'
    ? 'all'
    : (SPARE_PARTS_ALIASES.has(normalizedScope) ? 'spare_parts' : 'merchandise');
  const scopedWarehouses = filterWarehousesByScope(warehouses, stockScope);

  const maps = buildPartnerMaps(clients, suppliers);
  const excludeSet = new Set((excludeIds || []).map(toId).filter(id => id !== null));

  const activeClientId = toId(clientId);
  const activeSupplierId = toId(supplierId);
  const activeClient = activeClientId !== null ? (maps.clientsById.get(activeClientId) || null) : null;
  const activeSupplier = activeSupplierId !== null ? (maps.suppliersById.get(activeSupplierId) || null) : null;
  const hasPartnerContext = activeClientId !== null || activeSupplierId !== null;

  const allEnriched = [];
  const byId = new Map();
  const linkedChambers = [];
  const companyChambers = [];
  const otherPartnerChambers = [];
  const sparePartsChambers = [];

  scopedWarehouses.forEach((w) => {
    const wid = toId(w?.id);
    if (wid === null || excludeSet.has(wid)) return;

    const item = enrichWarehouse(w, {
      clientId: activeClientId,
      supplierId: activeSupplierId,
      clients,
      suppliers,
      t,
      maps,
      formatItem,
    });
    if (!item) return;

    allEnriched.push(item);
    byId.set(wid, item);

    if (item.group === 'spare_parts') {
      sparePartsChambers.push(item);
    } else if (item.group === 'linked') {
      linkedChambers.push(item);
    } else if (item.group === 'company') {
      companyChambers.push(item);
    } else {
      otherPartnerChambers.push(item);
    }
  });

  if (!preserveOrder) {
    // Keep linked chambers stable by ID ascending so linkedChambers[0] is deterministically the primary chamber
    linkedChambers.sort((a, b) => Number(a.id) - Number(b.id));
    companyChambers.sort((a, b) => a.name.localeCompare(b.name));
    otherPartnerChambers.sort((a, b) => {
      const oa = a.ownerName || '';
      const ob = b.ownerName || '';
      const ownerCmp = oa.localeCompare(ob);
      return ownerCmp !== 0 ? ownerCmp : a.name.localeCompare(b.name);
    });
    sparePartsChambers.sort((a, b) => a.name.localeCompare(b.name));
  }

  // Resolve concise label for active partner(s)
  const linkedPartnerNames = [];
  const hasLinkedSupplier = linkedChambers.some(c => c.matchesSupplier);
  const hasLinkedClient = linkedChambers.some(c => c.matchesClient);
  if (hasLinkedSupplier && activeSupplier?.name) linkedPartnerNames.push(activeSupplier.name);
  if (hasLinkedClient && activeClient?.name && activeClient.name !== activeSupplier?.name) {
    linkedPartnerNames.push(activeClient.name);
  }
  if (!linkedPartnerNames.length) {
    if (activeSupplier?.name) linkedPartnerNames.push(activeSupplier.name);
    if (activeClient?.name && activeClient.name !== activeSupplier?.name) {
      linkedPartnerNames.push(activeClient.name);
    }
  }
  const activePartnerLabel = linkedPartnerNames.join(' / ');

  const items = [];
  const pushSection = (key, title, list) => {
    if (!list.length) return;
    items.push({
      type: 'subheader',
      value: `__subheader_${key}`,
      title,
      group: key,
      count: list.length,
      isFirst: items.length === 0,
    });
    items.push(...list);
  };

  const includeAllMerchandise = normalizedScope === 'all' || normalizedScope === 'merchandise';
  if (includeAllMerchandise || normalizedScope === 'linked') {
    const linkedTitle = activePartnerLabel
      ? t('chambers_linked_to_partner', { name: activePartnerLabel })
      : t('linked_chambers');
    pushSection('linked', linkedTitle, linkedChambers);
  }
  if (includeAllMerchandise || normalizedScope === 'company') {
    pushSection('company', t('company_stock_chambers'), companyChambers);
  }
  if (includeAllMerchandise || normalizedScope === 'other_partner') {
    const otherTitle = hasPartnerContext
      ? t('other_partner_chambers')
      : t('client_partner_stock');
    pushSection('other_partner', otherTitle, otherPartnerChambers);
  }
  if (normalizedScope === 'all' || SPARE_PARTS_ALIASES.has(normalizedScope)) {
    pushSection('spare_parts', t('spare_parts_stock'), sparePartsChambers);
  }

  return {
    items,
    allEnriched,
    byId,
    linkedChambers,
    companyChambers,
    otherPartnerChambers,
    sparePartsChambers,
    activePartnerLabel,
    activeClient,
    activeSupplier,
    hasPartnerContext,
    counts: {
      all: allEnriched.length,
      linked: linkedChambers.length,
      company: companyChambers.length,
      other_partner: otherPartnerChambers.length,
      spare_parts: sparePartsChambers.length,
    },
  };
}

/**
 * Slice a pre-built grouped warehouse result by scope ('all' | 'merchandise' | 'linked' | 'company' | 'other_partner' | 'spare_parts')
 * without re-running partner enrichment.
 */
export function getScopedWarehouseItems(whData, scope = 'all', t = defaultT) {
  if (!whData) return [];
  const normalizedScope = String(scope || 'all').trim().toLowerCase();
  if (normalizedScope === 'all') return whData.items || [];
  if (normalizedScope === 'merchandise') {
    return (whData.items || []).filter(item => item.group !== 'spare_parts');
  }

  const items = [];
  const pushSection = (key, title, list) => {
    if (!list || !list.length) return;
    items.push({
      type: 'subheader',
      value: `__subheader_${key}`,
      title,
      group: key,
      count: list.length,
      isFirst: items.length === 0,
    });
    items.push(...list);
  };

  if (normalizedScope === 'linked') {
    const linkedTitle = whData.activePartnerLabel
      ? t('chambers_linked_to_partner', { name: whData.activePartnerLabel })
      : t('linked_chambers');
    pushSection('linked', linkedTitle, whData.linkedChambers);
  } else if (normalizedScope === 'company') {
    pushSection('company', t('company_stock_chambers'), whData.companyChambers);
  } else if (normalizedScope === 'other_partner') {
    const otherTitle = whData.hasPartnerContext
      ? t('other_partner_chambers')
      : t('client_partner_stock');
    pushSection('other_partner', otherTitle, whData.otherPartnerChambers);
  } else if (SPARE_PARTS_ALIASES.has(normalizedScope)) {
    pushSection('spare_parts', t('spare_parts_stock'), whData.sparePartsChambers);
  }

  return items;
}

/**
 * Look up enriched metadata for a warehouse ID from a prebuilt `byId` map or warehouse array.
 */
export function getWarehouseMeta(warehouseId, sourceOrMap, options = {}) {
  const wid = toId(warehouseId);
  if (wid === null) return null;
  if (sourceOrMap instanceof Map) {
    return sourceOrMap.get(wid) || null;
  }
  if (Array.isArray(sourceOrMap)) {
    const raw = sourceOrMap.find(w => toId(w?.id) === wid);
    return raw ? enrichWarehouse(raw, options) : null;
  }
  return null;
}

/**
 * Build quick scope filter pills for Chamber selection UI.
 */
export function getScopeFilterPills(counts = {}, options = {}) {
  const {
    hasPartnerContext = false,
    t = defaultT,
    showLinkedPill = true,
  } = options;

  const pills = [
    {
      value: 'all',
      label: t('chamber_scope_all'),
      count: counts.all || 0,
      icon: 'mdi-view-grid-outline',
    },
  ];

  if (showLinkedPill && (hasPartnerContext || (counts.linked || 0) > 0)) {
    pills.push({
      value: 'linked',
      label: t('chamber_scope_linked'),
      count: counts.linked || 0,
      icon: 'mdi-star-outline',
    });
  }

  pills.push(
    {
      value: 'company',
      label: t('chamber_scope_company'),
      count: counts.company || 0,
      icon: 'mdi-domain',
    },
    {
      value: 'other_partner',
      label: hasPartnerContext ? t('chamber_scope_other_clients') : t('client_partner_stock'),
      count: counts.other_partner || 0,
      icon: 'mdi-account-group-outline',
    },
  );

  return pills;
}

/**
 * Return consistent badge styling matching CLAUDE.md module hex colors.
 */
export function getGroupBadgeStyle(item, moduleHex = '#42A5F5') {
  if (!item) return { color: moduleHex, icon: 'mdi-warehouse' };
  if (item.group === 'spare_parts' || item.stockType === 'spare_parts' || item.isSpareParts) {
    return { color: '#2563EB', icon: 'mdi-tools' };
  }
  if (item.group === 'linked') {
    return { color: moduleHex, icon: 'mdi-star' };
  }
  if (item.group === 'company') {
    return { color: '#a21ee5', icon: 'mdi-domain' };
  }
  if (item.ownerType === 'supplier') {
    return { color: '#E65100', icon: 'mdi-truck-delivery-outline' };
  }
  return { color: '#00838F', icon: 'mdi-account-tie' };
}

/**
 * Determine whether the primary linked chamber should be auto-selected for a section's form.
 * Never overwrites a manually chosen or edited line's warehouse_id.
 */
export function resolveAutoWarehouseUpdate({
  currentWarehouseId = null,
  linkedChambers = [],
  autoSelectedId = null,
  manualSelected = false,
  userCleared = false,
  forcePartnerChanged = false,
} = {}) {
  const currentId = toId(currentWarehouseId);
  const autoId = toId(autoSelectedId);
  const primaryId = toId(linkedChambers?.[0]?.value ?? linkedChambers?.[0]?.id);

  // Never override manual selection or edited rows
  if (manualSelected) {
    return { shouldUpdate: false, nextWarehouseId: currentWarehouseId, nextAutoSelectedId: autoId };
  }

  // Case 1: Empty field
  if (currentId === null) {
    if (userCleared && !forcePartnerChanged) {
      return { shouldUpdate: false, nextWarehouseId: null, nextAutoSelectedId: null };
    }
    if (primaryId !== null) {
      return { shouldUpdate: true, nextWarehouseId: primaryId, nextAutoSelectedId: primaryId };
    }
    return { shouldUpdate: false, nextWarehouseId: null, nextAutoSelectedId: null };
  }

  // Case 2: Partner changed while previous choice was our auto-selection
  if (forcePartnerChanged && autoId !== null && currentId === autoId) {
    if (primaryId !== currentId) {
      return { shouldUpdate: true, nextWarehouseId: primaryId, nextAutoSelectedId: primaryId };
    }
  }

  return { shouldUpdate: false, nextWarehouseId: currentWarehouseId, nextAutoSelectedId: autoId };
}
