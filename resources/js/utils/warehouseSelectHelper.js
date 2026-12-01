/**
 * Context-aware warehouse / cold chamber grouping, labeling, and auto-selection helper
 * shared across Charge, Production, Shipping, and Warehouse Transfer detail flows.
 *
 * Groups chambers into:
 *  - 'linked'        : chambers linked to the active Client or Supplier
 *  - 'company'       : company-owned chambers (stock_type !== 'third_party')
 *  - 'other_partner' : third-party chambers belonging to other clients/suppliers
 */

function toId(val) {
  if (val === null || val === undefined || val === '') return null;
  const n = Number(val);
  return Number.isFinite(n) ? n : null;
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

  const fallbackClient = wid !== null ? resolvedMaps.warehouseToClient.get(wid) : null;
  const fallbackSupplier = wid !== null ? resolvedMaps.warehouseToSupplier.get(wid) : null;

  const wClientId = toId(warehouse.client_id) ?? toId(warehouse.client?.id) ?? toId(fallbackClient?.id);
  const wSupplierId = toId(warehouse.supplier_id) ?? toId(warehouse.supplier?.id) ?? toId(fallbackSupplier?.id);

  let ownerType = null;
  let ownerId = null;
  let ownerName = null;

  if (wClientId !== null) {
    ownerType = 'client';
    ownerId = wClientId;
    ownerName = warehouse.client?.name
      || resolvedMaps.clientsById.get(wClientId)?.name
      || fallbackClient?.name
      || `#${wClientId}`;
  } else if (wSupplierId !== null) {
    ownerType = 'supplier';
    ownerId = wSupplierId;
    ownerName = warehouse.supplier?.name
      || resolvedMaps.suppliersById.get(wSupplierId)?.name
      || fallbackSupplier?.name
      || `#${wSupplierId}`;
  }

  const rawStockType = String(warehouse.stock_type || '').toLowerCase();
  const isThirdParty = rawStockType === 'third_party'
    || rawStockType === 'client'
    || (rawStockType !== 'company' && (wClientId !== null || wSupplierId !== null));

  const matchesClient = activeClientId !== null && wClientId !== null && wClientId === activeClientId;
  const matchesSupplier = activeSupplierId !== null && wSupplierId !== null && wSupplierId === activeSupplierId;
  const isLinked = matchesClient || matchesSupplier;

  const group = isLinked ? 'linked' : (!isThirdParty ? 'company' : 'other_partner');
  const name = warehouse.name || `#${warehouse.id}`;

  const ownerKindLabel = ownerType === 'client'
    ? t('client_id')
    : (ownerType === 'supplier' ? t('supplier') : '');

  let title;
  if (group === 'company') {
    title = `${name} (${t('stock_type_company_short')})`;
  } else if (ownerName) {
    const sameName = ownerName.trim().toLowerCase() === name.trim().toLowerCase();
    title = sameName ? `${name} (${ownerKindLabel})` : `${name} — ${ownerName}`;
  } else {
    title = `${name} (${t('stock_type_third_party_short')})`;
  }

  let ownerBadgeLabel;
  if (group === 'company') {
    ownerBadgeLabel = t('company_stock');
  } else if (ownerName) {
    ownerBadgeLabel = `${ownerKindLabel}: ${ownerName}`;
  } else {
    ownerBadgeLabel = t('third_party_stock');
  }

  let shortChipTag;
  if (group === 'company') {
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
    isThirdParty ? t('third_party_stock') : t('company_stock'),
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
    stockType: isThirdParty ? 'third_party' : 'company',
    hasSejour: Boolean(warehouse.has_sejour),
    ownerType,
    ownerId,
    ownerName,
    ownerBadgeLabel,
    shortChipTag,
    clientId: wClientId,
    supplierId: wSupplierId,
    searchText,
    warehouse,
  };

  if (typeof formatItem === 'function') {
    enriched = formatItem(enriched, warehouse) || enriched;
  }

  return enriched;
}

/**
 * Build grouped Vuetify 3 autocomplete items and structured chamber arrays.
 */
export function buildGroupedWarehouseOptions(warehouses = [], options = {}) {
  const {
    clientId = null,
    supplierId = null,
    clients = [],
    suppliers = [],
    t = defaultT,
    scope = 'all',
    excludeIds = [],
    preserveOrder = false,
    formatItem = null,
  } = options;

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

  (warehouses || []).forEach((w) => {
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

    if (item.group === 'linked') {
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

  if (scope === 'all' || scope === 'linked') {
    const linkedTitle = activePartnerLabel
      ? t('chambers_linked_to_partner', { name: activePartnerLabel })
      : t('linked_chambers');
    pushSection('linked', linkedTitle, linkedChambers);
  }
  if (scope === 'all' || scope === 'company') {
    pushSection('company', t('company_stock_chambers'), companyChambers);
  }
  if (scope === 'all' || scope === 'other_partner') {
    const otherTitle = hasPartnerContext
      ? t('other_partner_chambers')
      : t('client_partner_stock');
    pushSection('other_partner', otherTitle, otherPartnerChambers);
  }

  return {
    items,
    allEnriched,
    byId,
    linkedChambers,
    companyChambers,
    otherPartnerChambers,
    activePartnerLabel,
    activeClient,
    activeSupplier,
    hasPartnerContext,
    counts: {
      all: allEnriched.length,
      linked: linkedChambers.length,
      company: companyChambers.length,
      other_partner: otherPartnerChambers.length,
    },
  };
}

/**
 * Slice a pre-built grouped warehouse result by scope ('all' | 'linked' | 'company' | 'other_partner')
 * without re-running partner enrichment.
 */
export function getScopedWarehouseItems(whData, scope = 'all', t = defaultT) {
  if (!whData) return [];
  if (scope === 'all' || !scope) return whData.items || [];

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

  if (scope === 'linked') {
    const linkedTitle = whData.activePartnerLabel
      ? t('chambers_linked_to_partner', { name: whData.activePartnerLabel })
      : t('linked_chambers');
    pushSection('linked', linkedTitle, whData.linkedChambers);
  } else if (scope === 'company') {
    pushSection('company', t('company_stock_chambers'), whData.companyChambers);
  } else if (scope === 'other_partner') {
    const otherTitle = whData.hasPartnerContext
      ? t('other_partner_chambers')
      : t('client_partner_stock');
    pushSection('other_partner', otherTitle, whData.otherPartnerChambers);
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
