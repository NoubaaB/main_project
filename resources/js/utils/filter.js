import { ref, computed, toRaw, isRef } from 'vue';
import { useWebWorkerFn } from '@vueuse/core';

/**
 * Recursively unwraps Vue 3 reactive Proxies / refs / nested arrays / nested objects
 * into plain structured-clone-safe POJOs & primitives, stripping functions, symbols,
 * DOM nodes, Promises, WeakMaps/WeakSets, and Vue internals so `Worker.postMessage()`
 * NEVER throws `DataCloneError`.
 *
 * @param {*} value
 * @returns {*}
 */
export function sanitizeWorkerPayload(value) {
  const seen = new WeakMap();

  function cloneSafe(input) {
    if (input === null || input === undefined) return input;

    let current = isRef(input) ? input.value : input;
    const t = typeof current;

    if (t === 'boolean' || t === 'number' || t === 'string' || t === 'bigint') {
      return current;
    }
    if (t === 'function' || t === 'symbol' || t === 'undefined') {
      return undefined;
    }

    // Fully unwrap nested Vue reactive/readonly proxies
    while (current && typeof current === 'object') {
      const unwrapped = toRaw(current);
      if (unwrapped === current) break;
      current = unwrapped;
    }

    if (current === null || current === undefined) return current;
    if (typeof current !== 'object') {
      return typeof current === 'function' || typeof current === 'symbol' ? undefined : current;
    }

    // Strip non-cloneable platform / runtime objects
    if (
      current instanceof Promise ||
      current instanceof WeakMap ||
      current instanceof WeakSet
    ) {
      return undefined;
    }
    if (typeof Node !== 'undefined' && current instanceof Node) {
      return undefined;
    }
    if (typeof Window !== 'undefined' && current instanceof Window) {
      return undefined;
    }

    if (current instanceof Date) {
      return new Date(current.getTime());
    }
    if (current instanceof RegExp) {
      return new RegExp(current.source, current.flags);
    }
    if (current instanceof Error) {
      return { name: current.name, message: current.message };
    }
    if (ArrayBuffer.isView(current)) {
      return new current.constructor(current);
    }
    if (current instanceof ArrayBuffer) {
      return current.slice(0);
    }

    if (seen.has(current)) {
      return seen.get(current);
    }

    if (Array.isArray(current)) {
      const len = current.length;
      const outArr = new Array(len);
      seen.set(current, outArr);
      for (let i = 0; i < len; i++) {
        outArr[i] = cloneSafe(current[i]);
      }
      return outArr;
    }

    if (current instanceof Set) {
      const outSet = new Set();
      seen.set(current, outSet);
      current.forEach((entry) => {
        const sanitized = cloneSafe(entry);
        if (sanitized !== undefined) {
          outSet.add(sanitized);
        }
      });
      return outSet;
    }

    if (current instanceof Map) {
      const outMap = new Map();
      seen.set(current, outMap);
      current.forEach((v, k) => {
        const sk = cloneSafe(k);
        const sv = cloneSafe(v);
        if (sk !== undefined && sv !== undefined) {
          outMap.set(sk, sv);
        }
      });
      return outMap;
    }

    const outObj = {};
    seen.set(current, outObj);
    const keys = Object.keys(current);
    for (let i = 0; i < keys.length; i++) {
      const key = keys[i];
      if (key.startsWith('__v_')) continue;
      let propVal;
      try {
        propVal = current[key];
      } catch {
        continue;
      }
      const pt = typeof propVal;
      if (pt === 'function' || pt === 'symbol') continue;
      const sanitized = cloneSafe(propVal);
      if (sanitized !== undefined || propVal === undefined) {
        if (sanitized !== undefined) {
          outObj[key] = sanitized;
        } else if (propVal === undefined) {
          outObj[key] = undefined;
        }
      }
    }
    return outObj;
  }

  return cloneSafe(value);
}

/**
 * Self-contained pure worker function executed in Web Worker via useWebWorkerFn.
 * Must NOT reference any external closures, imports, or browser DOM variables.
 */
export function filterWorkerFn(payload) {
  function toNumericId(val) {
    if (val === null || val === undefined || val === '') return null;
    const n = Number(val);
    return Number.isFinite(n) ? n : null;
  }

  function toSafeNum(val) {
    if (val === null || val === undefined || val === '') return 0;
    const n = Number(val);
    return Number.isFinite(n) ? n : 0;
  }

  function round2(val) {
    const n = toSafeNum(val);
    const rounded = Math.round(n * 100) / 100;
    return Object.is(rounded, -0) ? 0 : rounded;
  }

  function getDetailMatchKeyLocal(dc, idx) {
    return dc && dc.id != null && dc.id !== '' ? String(dc.id) : '__idx_' + idx;
  }

  function toNumericIdSet(arr) {
    const set = new Set();
    if (!Array.isArray(arr)) return set;
    for (let i = 0; i < arr.length; i++) {
      const n = toNumericId(arr[i]);
      if (n !== null) set.add(n);
    }
    return set;
  }

  function normalizeStockableType(type) {
    if (!type) return 'text';
    if (typeof type !== 'string') return '';
    if (type.includes('FishType')) return 'FishType';
    if (type.includes('GuanoType')) return 'GuanoType';
    if (type.includes('PackageType')) return 'PackageType';
    if (type.toLowerCase() === 'text') return 'text';
    return type;
  }

  const lang = payload && payload.langCode ? payload.langCode : 'en';
  const mType = payload && payload.moduleType ? payload.moduleType : 'charge';
  const af = payload && payload.advFilter ? payload.advFilter : null;

  // Build FishProcessType lookup upfront so even empty-items payloads preserve selected chips
  const procLookup = {};
  const fishProcessTypesLookup = payload && Array.isArray(payload.fishProcessTypes) ? payload.fishProcessTypes : [];
  for (let i = 0; i < fishProcessTypesLookup.length; i++) {
    const p = fishProcessTypesLookup[i];
    const pid = toNumericId(p && p.id);
    if (pid !== null) {
      procLookup[pid] = {
        id: pid,
        name: p['name_' + lang] || p.name || ('#' + pid),
        productivity_color: p.productivity_color || null,
      };
    }
  }

  // Normalize all active advanced filter sets upfront (used by both empty-items guard and detail matching)
  const rawArticleTypes = af ? (
    Array.isArray(af.articleTypes) && af.articleTypes.length > 0
      ? af.articleTypes
      : (af.articleType ? [af.articleType] : [])
  ) : [];
  const selectedArticleTypesSet = new Set();
  for (let i = 0; i < rawArticleTypes.length; i++) {
    const t = rawArticleTypes[i];
    if (t !== null && t !== undefined && String(t).trim() !== '') {
      selectedArticleTypesSet.add(normalizeStockableType(String(t)));
    }
  }
  const selectedWarehouses = toNumericIdSet(af && af.warehouses);
  const selectedFishFamilies = toNumericIdSet(af && af.fishFamilies);
  const selectedFishProcessTypes = toNumericIdSet(af && af.fishProcessTypes);
  const selectedFishTypes = toNumericIdSet(af && af.fishTypes);
  const selectedGuanoTypes = toNumericIdSet(af && af.guanoTypes);
  const selectedPackageTypes = toNumericIdSet(af && af.packageTypes);
  const selectedFishFreshFrozen = new Set();
  if (af && Array.isArray(af.fishFreshFrozen)) {
    for (let i = 0; i < af.fishFreshFrozen.length; i++) {
      const v = af.fishFreshFrozen[i];
      if (v !== null && v !== undefined && String(v).trim() !== '') {
        selectedFishFreshFrozen.add(String(v).toLowerCase());
      }
    }
  }

  const hasArticleTypes = selectedArticleTypesSet.size > 0;
  const hasWarehouses = selectedWarehouses.size > 0;
  const hasFishFamilies = selectedFishFamilies.size > 0;
  const hasFishFreshFrozen = selectedFishFreshFrozen.size > 0;
  const hasFishProcessTypes = selectedFishProcessTypes.size > 0;
  const hasFishTypes = selectedFishTypes.size > 0;
  const hasGuanoTypes = selectedGuanoTypes.size > 0;
  const hasPackageTypes = selectedPackageTypes.size > 0;

  const isAdvFilterActive = Boolean(
    hasArticleTypes ||
    hasWarehouses ||
    hasFishFamilies ||
    hasFishFreshFrozen ||
    hasFishProcessTypes ||
    hasFishTypes ||
    hasGuanoTypes ||
    hasPackageTypes
  );

  function parseJsonObjSafe(val) {
    if (val && typeof val === 'object') return val;
    if (typeof val === 'string' && val.trim() !== '') {
      try {
        const parsed = JSON.parse(val);
        return parsed && typeof parsed === 'object' ? parsed : null;
      } catch (e) {
        return null;
      }
    }
    return null;
  }

  if (!payload || !Array.isArray(payload.items) || payload.items.length === 0) {
    const preservedEmptyProcOpts = [];
    selectedFishProcessTypes.forEach(function (selPid) {
      const rawTitle = (procLookup[selPid] && procLookup[selPid].name) || ('#' + selPid);
      preservedEmptyProcOpts.push({
        value: selPid,
        title: rawTitle + ' (0)',
        rawTitle: rawTitle,
        count: 0,
      });
    });
    preservedEmptyProcOpts.sort(function (a, b) {
      return a.rawTitle.localeCompare(b.rawTitle);
    });

    const emptySecStats = mType === 'production'
      ? {
          components: [],
          grandTotal: 0,
          totalBoxes: 0,
          manualCount: 0,
          autoCount: 0,
          noneCount: 0,
        }
      : null;

    return {
      filteredIds: [],
      hasDetailFilter: isAdvFilterActive,
      filteredDetailIdsByParent: isAdvFilterActive ? {} : null,
      filteredDetailStatsByParent: isAdvFilterActive ? {} : null,
      detailStatsByParent: {},
      detailTotals: {
        totalWeight: 0,
        totalWeightInvoice: 0,
        totalPrice: 0,
        totalSecondaryPackagingCost: 0,
        totalBoxes: 0,
        matchedDetailCount: 0,
        totalDetailCount: 0,
        isDetailFiltered: isAdvFilterActive,
      },
      totals: {
        totalWeight: 0,
        totalWeightInvoice: 0,
        totalPrice: 0,
        totalSecondaryPackagingCost: 0,
        totalInvoiced: 0,
        totalNotInvoiced: 0,
        totalInvoiceWeight: 0,
        totalInvoicePrice: 0,
      },
      categoryStats: [],
      chartBuckets: {},
      secondaryPackagingStats: emptySecStats,
      filterOptions: {},
      filterOptionCounts: {},
      advFilterOptions: {
        articleTypes: [],
        warehouses: [],
        fishFamilies: [],
        fishFreshFrozen: [],
        fishProcessTypes: preservedEmptyProcOpts,
        fishTypes: [],
        guanoTypes: [],
        packageTypes: [],
      },
    };
  }

  // 1. Categories lookup
  const catMap = {};
  if (Array.isArray(payload.cats)) {
    for (let i = 0; i < payload.cats.length; i++) {
      const c = payload.cats[i];
      if (c && c.id != null) {
        const label = c['name_' + lang] || c.name || ('#' + c.id);
        const cid = toNumericId(c.id);
        if (cid !== null) catMap[cid] = label;
        catMap[c.id] = label;
      }
    }
  }
  function catName(id, embeddedCat) {
    const cid = toNumericId(id);
    if (cid !== null && catMap[cid]) return catMap[cid];
    if (catMap[id]) return catMap[id];
    if (embeddedCat && typeof embeddedCat === 'object') {
      const embLabel = embeddedCat['name_' + lang] || embeddedCat.name;
      if (embLabel) return embLabel;
    }
    return '#' + id;
  }

  // 2. Reference lookups keyed by Number(id)
  const fishTypeMap = {};
  const ftLookup = {};
  const fishTypesLookup = Array.isArray(payload.fishTypes) ? payload.fishTypes : [];
  for (let i = 0; i < fishTypesLookup.length; i++) {
    const ft = fishTypesLookup[i];
    const ftId = toNumericId(ft && ft.id);
    if (ftId !== null) {
      ftLookup[ftId] = ft;
      fishTypeMap[ftId] = ft['name_' + lang] || ft.name || ('#' + ftId);
    }
  }

  const famLookup = {};
  const fishFamiliesLookup = Array.isArray(payload.fishFamilies) ? payload.fishFamilies : [];
  for (let i = 0; i < fishFamiliesLookup.length; i++) {
    const f = fishFamiliesLookup[i];
    const fid = toNumericId(f && f.id);
    if (fid !== null) {
      famLookup[fid] = f['name_' + lang] || f.name || ('#' + fid);
    }
  }

  const guanoTypeMap = {};
  const gtLookup = {};
  const guanoTypesLookup = Array.isArray(payload.guanoTypes) ? payload.guanoTypes : [];
  for (let i = 0; i < guanoTypesLookup.length; i++) {
    const gt = guanoTypesLookup[i];
    const gid = toNumericId(gt && gt.id);
    if (gid !== null) {
      gtLookup[gid] = gt;
      guanoTypeMap[gid] = gt['name_' + lang] || gt.name || ('#' + gid);
    }
  }

  const packageTypeMap = {};
  const ptLookup = {};
  const packageTypesLookup = Array.isArray(payload.packageTypes) ? payload.packageTypes : [];
  for (let i = 0; i < packageTypesLookup.length; i++) {
    const pt = packageTypesLookup[i];
    const pid = toNumericId(pt && pt.id);
    if (pid !== null) {
      ptLookup[pid] = pt;
      packageTypeMap[pid] = pt['name_' + lang] || pt.name || ('#' + pid);
    }
  }

  const whLookup = {};
  const warehousesLookup = Array.isArray(payload.warehouses) ? payload.warehouses : [];
  for (let i = 0; i < warehousesLookup.length; i++) {
    const w = warehousesLookup[i];
    const wid = toNumericId(w && w.id);
    if (wid !== null) {
      whLookup[wid] = w['name_' + lang] || w.name || ('#' + wid);
    }
  }

  function getStockableName(id, type, stockableObj) {
    const norm = normalizeStockableType(type);
    const numId = toNumericId(id);
    let mapped = '';
    if (numId !== null) {
      if (norm === 'FishType') mapped = fishTypeMap[numId] || '';
      else if (norm === 'GuanoType') mapped = guanoTypeMap[numId] || '';
      else if (norm === 'PackageType') mapped = packageTypeMap[numId] || '';
    }
    if (mapped) return mapped;
    if (stockableObj && typeof stockableObj === 'object') {
      return stockableObj['name_' + lang] || stockableObj.name || '';
    }
    return '';
  }

  function getItemDetails(it) {
    if (!it) return [];
    if (mType === 'charge' && Array.isArray(it.detail_charges)) return it.detail_charges;
    if (mType === 'production' && Array.isArray(it.detail_productions)) return it.detail_productions;
    if (mType === 'shipping' && Array.isArray(it.detail_shippings)) return it.detail_shippings;
    return it.detail_charges || it.detail_productions || it.detail_shippings || [];
  }

  function resolveFishMeta(dc) {
    const stockable = dc && dc.stockable && typeof dc.stockable === 'object' ? dc.stockable : null;
    const rawStockableId =
      dc && dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
        ? dc.stockable_id
        : (stockable && stockable.id !== undefined && stockable.id !== null ? stockable.id : null);
    const stockableId = toNumericId(rawStockableId);
    const storeFt = stockableId !== null ? (ftLookup[stockableId] || null) : null;

    const rawFamilyId =
      stockable && stockable.fish_family_id !== undefined && stockable.fish_family_id !== null
        ? stockable.fish_family_id
        : (storeFt && storeFt.fish_family_id !== undefined && storeFt.fish_family_id !== null ? storeFt.fish_family_id : null);
    const familyId = toNumericId(rawFamilyId);

    const rawFreshFrozen =
      stockable && stockable.type !== undefined && stockable.type !== null && stockable.type !== ''
        ? stockable.type
        : (storeFt && storeFt.type !== undefined && storeFt.type !== null && storeFt.type !== '' ? storeFt.type : null);
    const freshFrozen = rawFreshFrozen !== null ? String(rawFreshFrozen).toLowerCase() : null;

    const stockableProcObj =
      stockable && stockable.fish_process_type && typeof stockable.fish_process_type === 'object'
        ? stockable.fish_process_type
        : null;
    const storeProcObj =
      storeFt && storeFt.fish_process_type && typeof storeFt.fish_process_type === 'object'
        ? storeFt.fish_process_type
        : null;

    const rawProcessTypeId =
      stockable && stockable.fish_process_type_id !== undefined && stockable.fish_process_type_id !== null
        ? stockable.fish_process_type_id
        : (stockableProcObj && stockableProcObj.id !== undefined && stockableProcObj.id !== null)
          ? stockableProcObj.id
          : (storeFt && storeFt.fish_process_type_id !== undefined && storeFt.fish_process_type_id !== null)
            ? storeFt.fish_process_type_id
            : (storeProcObj && storeProcObj.id !== undefined && storeProcObj.id !== null)
              ? storeProcObj.id
              : null;
    const processTypeId = toNumericId(rawProcessTypeId);

    const processTypeName =
      (stockableProcObj && (stockableProcObj['name_' + lang] || stockableProcObj.name)) ||
      (processTypeId !== null && procLookup[processTypeId] ? procLookup[processTypeId].name : '') ||
      (storeProcObj && (storeProcObj['name_' + lang] || storeProcObj.name)) ||
      '';

    return {
      stockableId: stockableId,
      familyId: familyId,
      freshFrozen: freshFrozen,
      processTypeId: processTypeId,
      processTypeName: processTypeName,
      stockable: stockable || storeFt || null,
    };
  }

  // 3. Cell Text Resolver (universal across all modules)
  function cellText(key, item) {
    if (!item) return '-';
    if (key === 'charge_category_id' || key === 'production_category_id' || key === 'shipping_category_id' || key === 'category_id') {
      return catName(item[key]);
    }
    if (key === 'date') {
      if (!item.date) return '-';
      return typeof item.date === 'string' ? item.date.slice(0, 10) : String(item.date);
    }
    if (key === 'production_type') {
      return item.production_type || '-';
    }
    if (key === 'reception_tracking_number') {
      if (Array.isArray(item.reception_tracking_number)) return item.reception_tracking_number.join(', ') || '-';
      return item.reception_tracking_number ? String(item.reception_tracking_number) : '-';
    }
    if (key === 'tracking_onp_numbers') {
      if (Array.isArray(item.tracking_onp_numbers)) return item.tracking_onp_numbers.join(', ') || '-';
      return item.tracking_onp_numbers ? String(item.tracking_onp_numbers) : '-';
    }
    if (key === '_suppliers') {
      return item._suppliers || (item.supplier && item.supplier.name) || '-';
    }
    if (key === '_clients') {
      return item._clients || (item.client && item.client.name) || '-';
    }
    if (key === '_client_name') {
      return item._client_name || (item.client && item.client.name) || '-';
    }
    if (key === '_supplier_name') {
      return item._supplier_name || (item.supplier && item.supplier.name) || '-';
    }
    if (key === '_tracking') {
      return item._tracking || '-';
    }
    if (key === '_trucks') {
      return item._trucks || '-';
    }
    if (key === '_ship') {
      return item._ship || '-';
    }
    if (key === '_origin') {
      return item._origin || '-';
    }
    if (key === '_fishery') {
      return item._fishery || '-';
    }
    if (key === '_invoice_state') {
      return item._invoice_state || '-';
    }
    if (key === '_qc_status') {
      return item._qc_status != null && String(item._qc_status).trim() !== ''
        ? String(item._qc_status)
        : '-';
    }
    if (key === '_price_status') {
      return item._price_status != null && String(item._price_status).trim() !== ''
        ? String(item._price_status)
        : '-';
    }
    const v = item[key];
    return v == null ? '-' : String(v);
  }

  // 4. PRECOMPUTE FILTER OPTIONS FROM THE FULL DATASET (payload.items)
  // Options are extracted from payload.items so selecting an item NEVER causes options to vanish.
  const filterOptions = {};
  const filterOptionCounts = {};
  const allKeys = payload.allHeaderKeys || [];
  for (let k = 0; k < allKeys.length; k++) {
    const key = allKeys[k];
    if (key === 'expand' || key === 'actions' || key === '__checkbox') continue;
    const countMap = {};
    for (let i = 0; i < payload.items.length; i++) {
      const val = cellText(key, payload.items[i]);
      if (val != null && val !== '' && val !== '-') {
        countMap[val] = (countMap[val] || 0) + 1;
      }
    }
    filterOptions[key] = Object.keys(countMap).sort(function (a, b) {
      return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
    });
    filterOptionCounts[key] = countMap;
  }

  // 5. Search Filtering (distinguishes parent-level match vs detail-only match)
  function detailMatchesQuerySingle(dc, q) {
    if (!dc || !q) return false;
    if (dc.article_description && String(dc.article_description).toLowerCase().includes(q)) return true;
    const normType = normalizeStockableType(dc.stockable_type);
    if (dc.stockable_type) {
      const sName = getStockableName(dc.stockable_id, dc.stockable_type, dc.stockable);
      if (sName && sName.toLowerCase().includes(q)) return true;
    }
    if (normType === 'FishType') {
      const meta = resolveFishMeta(dc);
      if (meta.processTypeName && String(meta.processTypeName).toLowerCase().includes(q)) return true;
      if (
        meta.processTypeId !== null &&
        procLookup[meta.processTypeId] &&
        procLookup[meta.processTypeId].name.toLowerCase().includes(q)
      ) {
        return true;
      }
    }
    if (dc.warehouse && typeof dc.warehouse === 'object') {
      const whObjName = dc.warehouse['name_' + lang] || dc.warehouse.name;
      if (whObjName && String(whObjName).toLowerCase().includes(q)) return true;
      if (dc.warehouse.name && String(dc.warehouse.name).toLowerCase().includes(q)) return true;
    }
    const rawWhId =
      dc.warehouse_id !== undefined && dc.warehouse_id !== null && dc.warehouse_id !== ''
        ? dc.warehouse_id
        : (dc.warehouse && typeof dc.warehouse === 'object' ? dc.warehouse.id : null);
    const dcWhId = toNumericId(rawWhId);
    if (dcWhId !== null && whLookup[dcWhId] && String(whLookup[dcWhId]).toLowerCase().includes(q)) {
      return true;
    }
    return false;
  }

  function detailMatchesQuery(dcs, q) {
    for (let i = 0; i < dcs.length; i++) {
      if (detailMatchesQuerySingle(dcs[i], q)) return true;
    }
    return false;
  }

  function parentMatchesQuery(it, q) {
    if (!it || !q) return false;
    if (mType === 'charge') {
      const cat = (
        it.charge_category_id != null
          ? (catName(it.charge_category_id, it.charge_category) || '')
          : (it.charge_category ? (it.charge_category['name_' + lang] || it.charge_category.name || '') : '')
      ).toLowerCase();
      const date = (it.date ? String(it.date) : '').toLowerCase();
      const tr = (Array.isArray(it.reception_tracking_number) ? it.reception_tracking_number.join(' ') : String(it.reception_tracking_number || '')).toLowerCase();
      const onp = (Array.isArray(it.tracking_onp_numbers) ? it.tracking_onp_numbers.join(' ') : String(it.tracking_onp_numbers || '')).toLowerCase();
      const sup = String(it._suppliers || (it.supplier && it.supplier.name) || '').toLowerCase();
      const ship = String(it._ship || (it.ship && (it.ship['name_' + lang] || it.ship.name)) || '').toLowerCase();
      const origin = String(it._origin || (it.origin && (it.origin['name_' + lang] || it.origin.name)) || '').toLowerCase();
      const fishery = String(it._fishery || (it.fishery && (it.fishery['name_' + lang] || it.fishery.name)) || '').toLowerCase();
      const qc = String(it._qc_status || '').toLowerCase();
      const priceStatus = it._price_status && it._price_status !== '-'
        ? String(it._price_status).toLowerCase()
        : '';
      return Boolean(
        cat.includes(q) ||
        date.includes(q) ||
        tr.includes(q) ||
        onp.includes(q) ||
        sup.includes(q) ||
        ship.includes(q) ||
        origin.includes(q) ||
        fishery.includes(q) ||
        qc.includes(q) ||
        (priceStatus && priceStatus.includes(q))
      );
    } else if (mType === 'production') {
      if (it.date && String(it.date).toLowerCase().includes(q)) return true;
      if (it.production_category_id != null && catName(it.production_category_id, it.production_category).toLowerCase().includes(q)) return true;
      if (it.production_category && (it.production_category['name_' + lang] || it.production_category.name)) {
        const pcName = String(it.production_category['name_' + lang] || it.production_category.name).toLowerCase();
        if (pcName.includes(q)) return true;
      }
      if (it.production_type && String(it.production_type).toLowerCase().includes(q)) return true;
      if (it._tracking && String(it._tracking).toLowerCase().includes(q)) return true;
      if (it._charge && String(it._charge).toLowerCase().includes(q)) return true;
      if (it._suppliers && String(it._suppliers).toLowerCase().includes(q)) return true;
      if (it.supplier && it.supplier.name && String(it.supplier.name).toLowerCase().includes(q)) return true;
      if (it.client && it.client.name && String(it.client.name).toLowerCase().includes(q)) return true;
      if (it._invoice_state && String(it._invoice_state).toLowerCase().includes(q)) return true;
      if (it._qc_status && String(it._qc_status).toLowerCase().includes(q)) return true;
      if (it._price_status && it._price_status !== '-' && String(it._price_status).toLowerCase().includes(q)) return true;
      return false;
    } else if (mType === 'shipping') {
      if (it.date && String(it.date).toLowerCase().includes(q)) return true;
      if (it.shipping_category_id != null && catName(it.shipping_category_id, it.shipping_category).toLowerCase().includes(q)) return true;
      if (it.shipping_category && (it.shipping_category['name_' + lang] || it.shipping_category.name)) {
        const scName = String(it.shipping_category['name_' + lang] || it.shipping_category.name).toLowerCase();
        if (scName.includes(q)) return true;
      }
      if (it._clients && String(it._clients).toLowerCase().includes(q)) return true;
      if (it.client && it.client.name && String(it.client.name).toLowerCase().includes(q)) return true;
      if (it._tracking && String(it._tracking).toLowerCase().includes(q)) return true;
      if (it._origin && String(it._origin).toLowerCase().includes(q)) return true;
      if (it.direction && String(it.direction).toLowerCase().includes(q)) return true;
      if (it._trucks && String(it._trucks).toLowerCase().includes(q)) return true;
      if (it._invoice_state && String(it._invoice_state).toLowerCase().includes(q)) return true;
      if (it._qc_status && String(it._qc_status).toLowerCase().includes(q)) return true;
      if (it._price_status && it._price_status !== '-' && String(it._price_status).toLowerCase().includes(q)) return true;
      return false;
    } else {
      for (let k = 0; k < allKeys.length; k++) {
        const val = cellText(allKeys[k], it);
        if (val && String(val).toLowerCase().includes(q)) return true;
      }
      return false;
    }
  }

  let items = payload.items;
  const normalizedSearchQuery =
    payload.searchQuery && typeof payload.searchQuery === 'string'
      ? payload.searchQuery.trim().toLowerCase()
      : '';
  const hasSearchQuery = normalizedSearchQuery.length > 0;
  const detailOnlySearchItems = new Set();

  if (hasSearchQuery) {
    const q = normalizedSearchQuery;
    items = items.filter(function (it) {
      if (parentMatchesQuery(it, q)) {
        return true;
      }
      if (mType === 'charge' || mType === 'production' || mType === 'shipping') {
        if (detailMatchesQuery(getItemDetails(it), q)) {
          detailOnlySearchItems.add(it);
          return true;
        }
      }
      return false;
    });
  }

  // 6. Advanced Filters (pure single-detail evaluator shared by parent filter & detail-level output)
  function detailMatchesAdvFilter(dc) {
    if (!dc) return false;

    // 1. Warehouse filter check
    const rawWhId =
      dc.warehouse_id !== undefined && dc.warehouse_id !== null && dc.warehouse_id !== ''
        ? dc.warehouse_id
        : (dc.warehouse && typeof dc.warehouse === 'object' ? dc.warehouse.id : null);
    const dcWhId = toNumericId(rawWhId);
    if (hasWarehouses && (dcWhId === null || !selectedWarehouses.has(dcWhId))) {
      return false;
    }

    const normType = normalizeStockableType(dc.stockable_type);

    // 2. Article Types filter check (multi-filter supported)
    if (hasArticleTypes && !selectedArticleTypesSet.has(normType)) {
      return false;
    }

    // 3. Sub-filter checks
    if (normType === 'FishType') {
      const meta = resolveFishMeta(dc);
      if (hasFishFamilies && (meta.familyId === null || !selectedFishFamilies.has(meta.familyId))) {
        return false;
      }
      if (hasFishFreshFrozen && (!meta.freshFrozen || !selectedFishFreshFrozen.has(meta.freshFrozen))) {
        return false;
      }
      if (hasFishProcessTypes && (meta.processTypeId === null || !selectedFishProcessTypes.has(meta.processTypeId))) {
        return false;
      }
      if (hasFishTypes && (meta.stockableId === null || !selectedFishTypes.has(meta.stockableId))) {
        return false;
      }
      if (hasGuanoTypes) {
        return false;
      }
      if (hasPackageTypes) {
        const rawPkgId =
          dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
            ? dc.package_type_id
            : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
        const pkgId = toNumericId(rawPkgId);
        if (pkgId === null || !selectedPackageTypes.has(pkgId)) {
          return false;
        }
      }
    } else if (normType === 'GuanoType') {
      const rawGId =
        dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
          ? dc.stockable_id
          : (dc.stockable && typeof dc.stockable === 'object' ? dc.stockable.id : null);
      const gId = toNumericId(rawGId);
      if (hasGuanoTypes && (gId === null || !selectedGuanoTypes.has(gId))) {
        return false;
      }
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes) {
        return false;
      }
      if (hasPackageTypes) {
        const rawPkgId =
          dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
            ? dc.package_type_id
            : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
        const pkgId = toNumericId(rawPkgId);
        if (pkgId === null || !selectedPackageTypes.has(pkgId)) {
          return false;
        }
      }
    } else if (normType === 'PackageType') {
      const rawSId =
        dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
          ? dc.stockable_id
          : (dc.stockable && typeof dc.stockable === 'object' ? dc.stockable.id : null);
      const rawPkgId =
        dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
          ? dc.package_type_id
          : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
      const sId = toNumericId(rawSId);
      const pkgId = toNumericId(rawPkgId);
      const isStockableMatch = sId !== null && selectedPackageTypes.has(sId);
      const isPkgFieldMatch = pkgId !== null && selectedPackageTypes.has(pkgId);
      if (hasPackageTypes && !isStockableMatch && !isPkgFieldMatch) {
        return false;
      }
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes || hasGuanoTypes) {
        return false;
      }
    } else {
      // 'text', null/empty stockable_type, or any non-fish type
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes || hasGuanoTypes || hasPackageTypes) {
        return false;
      }
    }

    return true;
  }

  if (isAdvFilterActive) {
    items = items.filter(function (it) {
      const dcs = getItemDetails(it);
      if (!dcs.length) return false;

      for (let i = 0; i < dcs.length; i++) {
        if (detailMatchesAdvFilter(dcs[i])) {
          return true;
        }
      }
      return false;
    });
  }

  // 7. Column Filters
  const colFilters = payload.colFilters || {};
  const activeColFilterKeys = Object.keys(colFilters).filter(function (k) {
    return Array.isArray(colFilters[k]) && colFilters[k].length > 0;
  });
  if (activeColFilterKeys.length > 0) {
    items = items.filter(function (it) {
      for (let i = 0; i < activeColFilterKeys.length; i++) {
        const k = activeColFilterKeys[i];
        const val = cellText(k, it);
        if (!colFilters[k].includes(val)) return false;
      }
      return true;
    });
  }

  // 8. Multi-column Sorting
  const sorts = payload.colSorts || [];
  if (sorts.length > 0) {
    items = items.slice();
    items.sort(function (a, b) {
      for (let i = 0; i < sorts.length; i++) {
        const s = sorts[i];
        const key = s.key;
        const dir = s.dir;
        let va = a[key];
        let vb = b[key];
        if (va == null || typeof va === 'object') {
          va = cellText(key, a);
        }
        if (vb == null || typeof vb === 'object') {
          vb = cellText(key, b);
        }
        if (va == null) va = '';
        if (vb == null) vb = '';

        const numA = Number(va);
        const numB = Number(vb);
        const isNum = !isNaN(numA) && !isNaN(numB) && va !== '' && vb !== '';
        if (isNum) {
          if (numA !== numB) return dir === 'asc' ? numA - numB : numB - numA;
        } else {
          const c = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
          if (c !== 0) return dir === 'asc' ? c : -c;
        }
      }
      return 0;
    });
  }

  // 9. Aggregates and Totals
  let totalWeight = 0;
  let totalWeightInvoice = 0;
  let totalPrice = 0;
  let totalSecondaryPackagingCost = 0;
  let totalInvoiced = 0;
  let totalNotInvoiced = 0;
  let totalInvoiceWeight = 0;
  let totalInvoicePrice = 0;

  let anyDetailOnlySearchMatch = false;
  if (hasSearchQuery && detailOnlySearchItems.size > 0) {
    for (let i = 0; i < items.length; i++) {
      if (detailOnlySearchItems.has(items[i])) {
        anyDetailOnlySearchMatch = true;
        break;
      }
    }
  }
  const hasDetailFilter = Boolean(isAdvFilterActive || anyDetailOnlySearchMatch);

  const categoryStatsMap = {};
  const chartBuckets = {};
  const detailStatsByParent = {};
  const filteredDetailIdsByParent = hasDetailFilter ? {} : null;

  let detailTotalWeight = 0;
  let detailTotalWeightInvoice = 0;
  let detailTotalPrice = 0;
  let detailTotalSecondaryPackagingCost = 0;
  let detailTotalBoxes = 0;
  let detailMatchedCount = 0;
  let detailTotalCount = 0;

  const secPkgCompMap = mType === 'production' ? {} : null;
  let secPkgManualCount = 0;
  let secPkgNoneCount = 0;
  let secPkgTotalBoxes = 0;
  let secPkgDirectCostSum = 0;

  function resolveProductionSecPkgMode(prod, breakdown) {
    if (!prod) return 'none';
    if (Array.isArray(prod.detail_production_packages) && prod.detail_production_packages.length > 0) {
      return 'manual';
    }
    if (prod.secondary_packaging_mode === 'manual') {
      return 'manual';
    }
    if (breakdown && breakdown.mode === 'manual' && Array.isArray(breakdown.components) && breakdown.components.length > 0) {
      return 'manual';
    }
    return 'none';
  }

  function addSecPkgComponent(key, name, unit, qte, totalCost, unitPrice, isCustom, packageTypeId) {
    if (!secPkgCompMap || !key) return;
    const safeQte = toSafeNum(qte);
    const safeCost = toSafeNum(totalCost);
    if (safeQte <= 0 && safeCost <= 0) return;
    const resolvedUnit = unit || '';
    if (!secPkgCompMap[key]) {
      secPkgCompMap[key] = {
        key: key,
        name: name || key,
        unit: resolvedUnit,
        qte: 0,
        total_cost: 0,
        unit_price: toSafeNum(unitPrice),
        is_custom: Boolean(isCustom),
        package_type_id: packageTypeId != null ? toNumericId(packageTypeId) : null,
      };
    } else {
      if (resolvedUnit && !secPkgCompMap[key].unit) secPkgCompMap[key].unit = resolvedUnit;
      if (name && secPkgCompMap[key].name === key) secPkgCompMap[key].name = name;
      if (packageTypeId != null && secPkgCompMap[key].package_type_id == null) {
        secPkgCompMap[key].package_type_id = toNumericId(packageTypeId);
      }
    }
    secPkgCompMap[key].qte += safeQte;
    secPkgCompMap[key].total_cost += safeCost;
    if (secPkgCompMap[key].qte > 0) {
      secPkgCompMap[key].unit_price = secPkgCompMap[key].total_cost / secPkgCompMap[key].qte;
    } else if (toSafeNum(unitPrice) > 0 && secPkgCompMap[key].unit_price === 0) {
      secPkgCompMap[key].unit_price = toSafeNum(unitPrice);
    }
  }

  for (let i = 0; i < items.length; i++) {
    const item = items[i];
    const w = Number(item.total_weight || 0);
    const wi = Number(item.total_weight_invoice ?? item._total_weight_invoice ?? item.total_weight ?? 0);
    const p = Number(item.total_price || 0);
    const spc = Number(item.total_secondary_packaging_cost || 0);

    totalWeight += w;
    totalWeightInvoice += wi;
    totalPrice += p;
    totalSecondaryPackagingCost += spc;

    // Unified per-parent detail stats + filtered detail totals (always populated for every surviving item)
    const dcs = getItemDetails(item);
    const parentKey = String(item.id);
    const detailOnlySearchForItem = hasSearchQuery && detailOnlySearchItems.has(item);
    const isParentDetailNarrowed = Boolean(isAdvFilterActive || detailOnlySearchForItem);
    const matchedKeys = hasDetailFilter ? [] : null;
    let matchedCnt = 0;
    let dWeight = 0;
    let dWeightInvoice = 0;
    let dPrice = 0;
    let dBoxes = 0;
    let dSecPackCost = 0;

    if (!isParentDetailNarrowed && dcs.length === 0) {
      // Legacy empty-detail fallback ONLY when unfiltered on detail level and rawDetails is empty
      dWeight = toSafeNum(item.total_weight);
      const rawParentWi =
        item.total_weight_invoice !== null && item.total_weight_invoice !== undefined && item.total_weight_invoice !== ''
          ? item.total_weight_invoice
          : (item._total_weight_invoice !== null && item._total_weight_invoice !== undefined && item._total_weight_invoice !== ''
              ? item._total_weight_invoice
              : item.total_weight);
      dWeightInvoice = mType === 'charge' ? toSafeNum(rawParentWi) : 0;
      dPrice = toSafeNum(item.total_price);
      dSecPackCost = mType === 'production' ? toSafeNum(item.total_secondary_packaging_cost) : 0;
    } else {
      for (let d = 0; d < dcs.length; d++) {
        const dc = dcs[d];
        if (!dc) continue;
        const okAdv = !isAdvFilterActive || detailMatchesAdvFilter(dc);
        const okSearch = !detailOnlySearchForItem || detailMatchesQuerySingle(dc, normalizedSearchQuery);
        if (okAdv && okSearch) {
          matchedCnt++;
          if (matchedKeys !== null) {
            matchedKeys.push(getDetailMatchKeyLocal(dc, d));
          }
          const dw = toSafeNum(dc.weight);
          const dwi = mType === 'charge'
            ? (dc.weight_invoice !== null && dc.weight_invoice !== undefined && dc.weight_invoice !== ''
                ? toSafeNum(dc.weight_invoice)
                : dw)
            : 0;
          const rawBoxes = dc.nbr_box !== undefined && dc.nbr_box !== null && dc.nbr_box !== ''
            ? dc.nbr_box
            : dc.package_count;
          const db = toSafeNum(rawBoxes);
          const dp = (dc.total_price !== null && dc.total_price !== undefined && dc.total_price !== '')
            ? toSafeNum(dc.total_price)
            : ((dw > 0 ? dw : db) * toSafeNum(dc.unit_price));
          const dsc = mType === 'production'
            ? toSafeNum(dc.secondary_packaging_cost)
            : 0;

          dWeight += dw;
          dWeightInvoice += dwi;
          dPrice += dp;
          dBoxes += db;
          dSecPackCost += dsc;
        }
      }
      // Manual secondary packaging productions store authoritative cost at production level
      const isManualMode = mType === 'production' && (
        item.secondary_packaging_mode === 'manual' ||
        (Array.isArray(item.detail_production_packages) && item.detail_production_packages.length > 0)
      );
      if (mType === 'production' && (!isParentDetailNarrowed || isManualMode) && dSecPackCost === 0 && toSafeNum(item.total_secondary_packaging_cost) > 0) {
        dSecPackCost = toSafeNum(item.total_secondary_packaging_cost);
      }
    }

    const rWeight = round2(dWeight);
    const rWeightInvoice = round2(dWeightInvoice);
    const rPrice = round2(dPrice);
    const rBoxes = round2(dBoxes);
    const rSecPackCost = round2(dSecPackCost);

    const parentDetailStat = {
      matchedCount: matchedCnt,
      totalCount: dcs.length,
      weight: rWeight,
      weightInvoice: rWeightInvoice,
      price: rPrice,
      boxes: rBoxes,
      secondaryPackagingCost: rSecPackCost,
      isDetailNarrowed: isParentDetailNarrowed,
    };

    detailStatsByParent[parentKey] = parentDetailStat;
    if (filteredDetailIdsByParent !== null) {
      filteredDetailIdsByParent[parentKey] = matchedKeys;
    }

    detailTotalWeight += rWeight;
    detailTotalWeightInvoice += rWeightInvoice;
    detailTotalPrice += rPrice;
    detailTotalSecondaryPackagingCost += rSecPackCost;
    detailTotalBoxes += rBoxes;
    detailMatchedCount += matchedCnt;
    detailTotalCount += dcs.length;

    if (item._is_invoiced) {
      totalInvoiced++;
      totalInvoiceWeight += w;
      totalInvoicePrice += p;
    } else {
      totalNotInvoiced++;
    }

    if (mType === 'charge') {
      const catId = item.charge_category_id;
      if (catId != null) {
        if (!categoryStatsMap[catId]) {
          categoryStatsMap[catId] = {
            id: catId,
            name: catName(catId),
            weight: 0,
            weightInvoice: 0,
            price: 0,
            count: 0,
          };
        }
        categoryStatsMap[catId].weight += w;
        categoryStatsMap[catId].weightInvoice += wi;
        categoryStatsMap[catId].price += p;
        categoryStatsMap[catId].count++;
      }
    } else if (mType === 'production') {
      const catId = item.production_category_id;
      if (catId != null) {
        if (!categoryStatsMap[catId]) {
          categoryStatsMap[catId] = {
            id: catId,
            name: catName(catId),
            weight: 0,
            price: 0,
            invoiceWeight: 0,
            invoicePrice: 0,
            count: 0,
          };
        }
        categoryStatsMap[catId].weight += w;
        categoryStatsMap[catId].price += p;
        if (item._is_invoiced) {
          categoryStatsMap[catId].invoiceWeight += w;
          categoryStatsMap[catId].invoicePrice += p;
        }
        categoryStatsMap[catId].count++;
      }

      if (secPkgCompMap) {
        const breakdown = parseJsonObjSafe(item.secondary_packaging_breakdown);
        const mode = resolveProductionSecPkgMode(item, breakdown);
        if (mode === 'manual') {
          secPkgManualCount++;
          const manualBreakdown =
            breakdown &&
            breakdown.mode !== 'automatic' &&
            Array.isArray(breakdown.components) &&
            breakdown.components.length > 0
              ? breakdown
              : null;
          if (manualBreakdown) {
            secPkgTotalBoxes += toSafeNum(manualBreakdown.nbr_box);
            secPkgDirectCostSum += toSafeNum(
              manualBreakdown.total_cost != null ? manualBreakdown.total_cost : item.total_secondary_packaging_cost
            );
            for (let cIdx = 0; cIdx < manualBreakdown.components.length; cIdx++) {
              const c = manualBreakdown.components[cIdx];
              if (!c) continue;
              const k = c.key || c.name;
              const q = toSafeNum(c.qte);
              const up = toSafeNum(c.unit_price !== undefined ? c.unit_price : c.price);
              const tc = (c.total_cost !== undefined && c.total_cost !== null) ? toSafeNum(c.total_cost) : (q * up);
              addSecPkgComponent(k, c.name || k, c.unit || '', q, tc, up, c.is_custom, c.package_type_id);
            }
          } else {
            const pkgRows = Array.isArray(item.detail_production_packages) ? item.detail_production_packages : [];
            for (let pIdx = 0; pIdx < pkgRows.length; pIdx++) {
              const pr = pkgRows[pIdx];
              if (!pr) continue;
              const b = toSafeNum(pr.nbr_box);
              const multRaw = toSafeNum(pr.multiplier);
              const mult = multRaw > 0 ? multRaw : 1;
              const qty = pr.consumed_quantity !== undefined && pr.consumed_quantity !== null
                ? toSafeNum(pr.consumed_quantity)
                : (b * mult);
              secPkgTotalBoxes += b;
              const pid = toNumericId(pr.package_type_id);
              const pt = (pr.package_type && typeof pr.package_type === 'object')
                ? pr.package_type
                : (pid !== null ? ptLookup[pid] : null);
              const pName = pt
                ? (pt['name_' + lang] || pt.name || pt.name_fr || pt.name_en || ('#' + pid))
                : ('#' + (pid !== null ? pid : pIdx));
              const up = toSafeNum(pr.unit_price);
              const tc = (pr.total_cost !== undefined && pr.total_cost !== null) ? toSafeNum(pr.total_cost) : (qty * up);
              addSecPkgComponent('pkg_' + (pid !== null ? pid : pIdx), pName, 'pcs', qty, tc, up, true, pid);
            }
            secPkgDirectCostSum += toSafeNum(item.total_secondary_packaging_cost);
          }
        } else {
          secPkgNoneCount++;
        }
      }
    } else if (mType === 'shipping') {
      const catId = item.shipping_category_id;
      if (catId != null) {
        if (!categoryStatsMap[catId]) {
          categoryStatsMap[catId] = { id: catId, name: catName(catId), weight: 0, price: 0, count: 0 };
        }
        categoryStatsMap[catId].weight += w;
        categoryStatsMap[catId].price += p;
        categoryStatsMap[catId].count++;
      }
    }

    // Chart Buckets
    const dStr = typeof item.date === 'string' ? item.date.slice(0, 10) : '';
    let bKey = dStr;
    if (payload.chartMode === 'monthly') {
      bKey = dStr ? dStr.slice(0, 7) : '';
    } else if (payload.chartMode === 'yearly') {
      bKey = dStr ? dStr.slice(0, 4) : '';
    }
    if (bKey) {
      if (!chartBuckets[bKey]) chartBuckets[bKey] = { w: 0, p: 0 };
      chartBuckets[bKey].w += w;
      chartBuckets[bKey].p += p;
    }
  }

  const filteredIds = items.map(function (it) {
    return it.id;
  });

  // 10. Dynamic Cascading Advanced Filter Options from datatable records (payload.items)
  const articleTypeCounts = {};
  const warehouseCounts = {};
  const fishDetails = [];
  const guanoDetails = [];
  const packageDetails = [];
  const procNameFromDetails = {};

  for (let i = 0; i < payload.items.length; i++) {
    const it = payload.items[i];
    const dcs = getItemDetails(it);
    for (let d = 0; d < dcs.length; d++) {
      const dc = dcs[d];
      if (!dc) continue;
      const normType = normalizeStockableType(dc.stockable_type);
      articleTypeCounts[normType] = (articleTypeCounts[normType] || 0) + 1;

      const whId = toNumericId(dc.warehouse_id);
      if (whId !== null) {
        warehouseCounts[whId] = (warehouseCounts[whId] || 0) + 1;
      }

      if (normType === 'FishType') {
        const meta = resolveFishMeta(dc);
        if (meta.processTypeId !== null && meta.processTypeName && !procNameFromDetails[meta.processTypeId]) {
          procNameFromDetails[meta.processTypeId] = meta.processTypeName;
        }
        fishDetails.push({
          stockableId: meta.stockableId,
          familyId: meta.familyId,
          freshFrozen: meta.freshFrozen,
          processTypeId: meta.processTypeId,
          warehouseId: whId,
          stockable: meta.stockable,
        });
      } else if (normType === 'GuanoType') {
        const gId = toNumericId(dc.stockable_id);
        guanoDetails.push({
          stockableId: gId,
          warehouseId: whId,
          stockable: dc.stockable || (gId !== null ? gtLookup[gId] : null) || null,
        });
      } else if (normType === 'PackageType') {
        const pId = toNumericId(dc.stockable_id);
        packageDetails.push({
          packageTypeId: pId,
          warehouseId: whId,
          stockable: dc.stockable || (pId !== null ? ptLookup[pId] : null) || null,
        });
      }

      const rowPkgId = toNumericId(dc.package_type_id);
      if (rowPkgId !== null && normType !== 'PackageType') {
        packageDetails.push({
          packageTypeId: rowPkgId,
          warehouseId: whId,
          stockable: ptLookup[rowPkgId] || null,
        });
      }
    }
  }

  const artTypeTitles = {
    FishType: { en: 'Fish', fr: 'Poisson', es: 'Pescado', icon: 'mdi-fish' },
    GuanoType: { en: 'Guano', fr: 'Guano', es: 'Guano', icon: 'mdi-leaf' },
    PackageType: { en: 'Packaging', fr: 'Emballage', es: 'Embalaje', icon: 'mdi-package-variant-closed' },
    text: { en: 'Text', fr: 'Texte', es: 'Texto', icon: 'mdi-format-text' },
  };
  const advArticleTypeOptions = [];
  const knownTypes = ['FishType', 'GuanoType', 'PackageType', 'text'];
  for (let k = 0; k < knownTypes.length; k++) {
    const t = knownTypes[k];
    const c = articleTypeCounts[t] || 0;
    if (c > 0) {
      const meta = artTypeTitles[t] || { en: t, fr: t, es: t, icon: 'mdi-cube-outline' };
      const rawTitle = meta[lang] || meta.en || t;
      advArticleTypeOptions.push({
        value: t,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
        icon: meta.icon,
      });
    }
  }

  const advWarehouseOptions = [];
  for (const wId in warehouseCounts) {
    const c = warehouseCounts[wId];
    if (c > 0) {
      const numId = Number(wId);
      const rawTitle = whLookup[numId] || ('#' + numId);
      advWarehouseOptions.push({
        value: numId,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advWarehouseOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const famCounts = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (fd.familyId !== null) famCounts[fd.familyId] = (famCounts[fd.familyId] || 0) + 1;
  }
  const advFishFamilyOptions = [];
  for (const fid in famCounts) {
    const c = famCounts[fid];
    if (c > 0) {
      const numId = Number(fid);
      const rawTitle = famLookup[numId] || ('#' + numId);
      advFishFamilyOptions.push({
        value: numId,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advFishFamilyOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const stateCounts = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (hasFishFamilies && (fd.familyId === null || !selectedFishFamilies.has(fd.familyId))) continue;
    if (fd.freshFrozen) stateCounts[fd.freshFrozen] = (stateCounts[fd.freshFrozen] || 0) + 1;
  }
  const stateLabels = {
    fresh: { en: 'Fresh', fr: 'Frais', es: 'Fresco' },
    frozen: { en: 'Frozen', fr: 'Congelé', es: 'Congelado' },
  };
  const advFishFreshFrozenOptions = [];
  ['fresh', 'frozen'].forEach(function (st) {
    const c = stateCounts[st] || 0;
    if (c > 0) {
      const lbl = stateLabels[st] ? (stateLabels[st][lang] || stateLabels[st].en) : st;
      advFishFreshFrozenOptions.push({
        value: st,
        title: lbl + ' (' + c + ')',
        rawTitle: lbl,
        count: c,
        icon: st === 'frozen' ? 'mdi-snowflake' : 'mdi-water',
      });
    }
  });

  const procCounts = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (hasFishFamilies && (fd.familyId === null || !selectedFishFamilies.has(fd.familyId))) continue;
    if (hasFishFreshFrozen && (!fd.freshFrozen || !selectedFishFreshFrozen.has(fd.freshFrozen))) continue;
    if (fd.processTypeId !== null) procCounts[fd.processTypeId] = (procCounts[fd.processTypeId] || 0) + 1;
  }
  const advFishProcessTypeOptions = [];
  const seenProcIds = new Set();
  for (const pid in procCounts) {
    const c = procCounts[pid];
    if (c > 0) {
      const numId = Number(pid);
      seenProcIds.add(numId);
      const rawTitle = (procLookup[numId] && procLookup[numId].name) || procNameFromDetails[numId] || ('#' + numId);
      advFishProcessTypeOptions.push({
        value: numId,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  selectedFishProcessTypes.forEach(function (selPid) {
    if (!seenProcIds.has(selPid)) {
      seenProcIds.add(selPid);
      const rawTitle = (procLookup[selPid] && procLookup[selPid].name) || procNameFromDetails[selPid] || ('#' + selPid);
      advFishProcessTypeOptions.push({
        value: selPid,
        title: rawTitle + ' (0)',
        rawTitle: rawTitle,
        count: 0,
      });
    }
  });
  advFishProcessTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const fishTypeCounts = {};
  const fishStockableFallback = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (hasFishFamilies && (fd.familyId === null || !selectedFishFamilies.has(fd.familyId))) continue;
    if (hasFishFreshFrozen && (!fd.freshFrozen || !selectedFishFreshFrozen.has(fd.freshFrozen))) continue;
    if (hasFishProcessTypes && (fd.processTypeId === null || !selectedFishProcessTypes.has(fd.processTypeId))) continue;
    if (fd.stockableId !== null) {
      fishTypeCounts[fd.stockableId] = (fishTypeCounts[fd.stockableId] || 0) + 1;
      if (!fishStockableFallback[fd.stockableId] && fd.stockable) {
        fishStockableFallback[fd.stockableId] = fd.stockable;
      }
    }
  }
  const advFishTypeOptions = [];
  for (const ftId in fishTypeCounts) {
    const c = fishTypeCounts[ftId];
    if (c > 0) {
      const numId = Number(ftId);
      const ft = ftLookup[numId] || fishStockableFallback[numId] || null;
      const famId = ft ? toNumericId(ft.fish_family_id) : null;
      const famName = famId !== null ? (famLookup[famId] || '') : '';
      const ftTypeKey = ft && ft.type ? String(ft.type).toLowerCase() : '';
      const stateLbl = ftTypeKey ? (stateLabels[ftTypeKey] ? (stateLabels[ftTypeKey][lang] || ftTypeKey) : ftTypeKey) : '';
      const rawTitle = ft ? (ft['name_' + lang] || ft.name || ('#' + numId)) : ('#' + numId);
      const subParts = [];
      if (famName) subParts.push(famName);
      if (stateLbl) subParts.push(stateLbl);
      if (ft && ft.scientific_name) subParts.push(ft.scientific_name);
      advFishTypeOptions.push({
        value: numId,
        title: rawTitle,
        subtitle: subParts.join(' • '),
        rawTitle: rawTitle,
        count: c,
        scientific_name: ft ? (ft.scientific_name || null) : null,
      });
    }
  }
  advFishTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const guanoCounts = {};
  for (let i = 0; i < guanoDetails.length; i++) {
    const gd = guanoDetails[i];
    if (hasWarehouses && (gd.warehouseId === null || !selectedWarehouses.has(gd.warehouseId))) continue;
    if (gd.stockableId !== null) guanoCounts[gd.stockableId] = (guanoCounts[gd.stockableId] || 0) + 1;
  }
  const advGuanoTypeOptions = [];
  for (const gid in guanoCounts) {
    const c = guanoCounts[gid];
    if (c > 0) {
      const numId = Number(gid);
      const gt = gtLookup[numId];
      const rawTitle = gt ? (gt['name_' + lang] || gt.name || ('#' + numId)) : ('#' + numId);
      advGuanoTypeOptions.push({
        value: numId,
        title: rawTitle,
        subtitle: gt ? (gt.scientific_name || '') : '',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advGuanoTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const packageCounts = {};
  for (let i = 0; i < packageDetails.length; i++) {
    const pd = packageDetails[i];
    if (hasWarehouses && (pd.warehouseId === null || !selectedWarehouses.has(pd.warehouseId))) continue;
    if (pd.packageTypeId !== null) packageCounts[pd.packageTypeId] = (packageCounts[pd.packageTypeId] || 0) + 1;
  }
  const advPackageTypeOptions = [];
  for (const pid in packageCounts) {
    const c = packageCounts[pid];
    if (c > 0) {
      const numId = Number(pid);
      const pt = ptLookup[numId];
      const rawTitle = pt ? (pt['name_' + lang] || pt.name || ('#' + numId)) : ('#' + numId);
      const subParts = [];
      if (pt && pt.type_emballage) subParts.push(pt.type_emballage);
      if (pt && pt.size) subParts.push(pt.size + 'kg');
      advPackageTypeOptions.push({
        value: numId,
        title: rawTitle,
        subtitle: subParts.join(' • '),
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advPackageTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const dynamicAdvOptionsResult = {
    articleTypes: advArticleTypeOptions,
    warehouses: advWarehouseOptions,
    fishFamilies: advFishFamilyOptions,
    fishFreshFrozen: advFishFreshFrozenOptions,
    fishProcessTypes: advFishProcessTypeOptions,
    fishTypes: advFishTypeOptions,
    guanoTypes: advGuanoTypeOptions,
    packageTypes: advPackageTypeOptions,
  };

  const filteredDetailStatsByParent = hasDetailFilter ? detailStatsByParent : null;

  let finalSecPkgStats = null;
  if (secPkgCompMap) {
    const rawList = Object.values(secPkgCompMap);
    const finalizedComponents = [];
    let calcTotal = 0;
    for (let idx = 0; idx < rawList.length; idx++) {
      const c = rawList[idx];
      const qteR = Math.round(toSafeNum(c.qte) * 1000) / 1000;
      const costR = round2(c.total_cost);
      if (qteR <= 0 && costR <= 0) continue;
      const upR = qteR > 0
        ? Math.round((costR / qteR) * 10000) / 10000
        : Math.round(toSafeNum(c.unit_price) * 10000) / 10000;
      calcTotal += costR;
      finalizedComponents.push({
        key: c.key,
        name: c.name || c.key,
        unit: c.unit || '',
        qte: qteR,
        total_cost: costR,
        unit_price: upR,
        is_custom: Boolean(c.is_custom),
        package_type_id: c.package_type_id != null ? c.package_type_id : null,
      });
    }
    finalizedComponents.sort(function (a, b) {
      if (b.total_cost !== a.total_cost) return b.total_cost - a.total_cost;
      if (b.qte !== a.qte) return b.qte - a.qte;
      return String(a.name || a.key || '').localeCompare(String(b.name || b.key || ''));
    });
    const grandTotal = Math.max(round2(calcTotal), round2(secPkgDirectCostSum));
    finalSecPkgStats = {
      components: finalizedComponents,
      grandTotal: grandTotal,
      totalBoxes: round2(secPkgTotalBoxes),
      manualCount: secPkgManualCount,
      autoCount: 0,
      noneCount: secPkgNoneCount,
    };
  }

  return {
    filteredIds: filteredIds,
    hasDetailFilter: hasDetailFilter,
    filteredDetailIdsByParent: filteredDetailIdsByParent,
    filteredDetailStatsByParent: filteredDetailStatsByParent,
    detailStatsByParent: detailStatsByParent,
    detailTotals: {
      totalWeight: round2(detailTotalWeight),
      totalWeightInvoice: round2(detailTotalWeightInvoice),
      totalPrice: round2(detailTotalPrice),
      totalSecondaryPackagingCost: round2(detailTotalSecondaryPackagingCost),
      totalBoxes: round2(detailTotalBoxes),
      matchedDetailCount: detailMatchedCount,
      totalDetailCount: detailTotalCount,
      isDetailFiltered: hasDetailFilter,
    },
    totals: {
      totalWeight: totalWeight,
      totalWeightInvoice: totalWeightInvoice,
      totalPrice: totalPrice,
      totalSecondaryPackagingCost: totalSecondaryPackagingCost,
      totalInvoiced: totalInvoiced,
      totalNotInvoiced: totalNotInvoiced,
      totalInvoiceWeight: totalInvoiceWeight,
      totalInvoicePrice: totalInvoicePrice,
    },
    categoryStats: Object.values(categoryStatsMap),
    chartBuckets: chartBuckets,
    secondaryPackagingStats: finalSecPkgStats,
    filterOptions: filterOptions,
    filterOptionCounts: filterOptionCounts,
    advFilterOptions: dynamicAdvOptionsResult,
  };
}

/**
 * Creates a global worker using @vueuse/core's useWebWorkerFn.
 * Sanitizes payloads to avoid DataCloneError and falls back synchronously if unsupported.
 */
export function createGlobalFilterWorker(options = {}) {
  const runtimeWindow =
    options && options.window !== undefined
      ? options.window
      : (typeof window !== 'undefined'
          ? window
          : (typeof globalThis !== 'undefined' ? globalThis : undefined));

  let workerFn = null;
  try {
    const res = useWebWorkerFn(filterWorkerFn, { window: runtimeWindow });
    workerFn = res.workerFn;
  } catch (e) {
    console.warn('[GlobalFilter] Web Worker initialization failed, fallback to synchronous mode:', e);
  }

  return async function runFilter(payload) {
    const plainPayload = sanitizeWorkerPayload(payload);
    if (typeof Worker !== 'undefined' && workerFn) {
      try {
        return await workerFn(plainPayload);
      } catch (err) {
        console.warn('[GlobalFilter] Worker execution error, running fallback sync:', err);
        return filterWorkerFn(plainPayload);
      }
    }
    return filterWorkerFn(plainPayload);
  };
}

/**
 * Synchronous column options extractor.
 * Can be used by any component to extract all distinct column values from the base dataset.
 */
export function extractColumnOptions(items, allKeys, cellTextFn) {
  const options = {};
  const counts = {};
  if (!Array.isArray(items) || !Array.isArray(allKeys)) {
    return { options, counts };
  }

  for (let k = 0; k < allKeys.length; k++) {
    const key = allKeys[k];
    if (key === 'expand' || key === 'actions' || key === '__checkbox') continue;
    const countMap = {};
    for (let i = 0; i < items.length; i++) {
      const it = items[i];
      const val = cellTextFn
        ? cellTextFn(key, it)
        : (it && it[key] != null && String(it[key]).trim() !== '' ? String(it[key]) : '-');
      if (val != null && val !== '' && val !== '-') {
        countMap[val] = (countMap[val] || 0) + 1;
      }
    }
    options[key] = Object.keys(countMap).sort((a, b) => {
      return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
    });
    counts[key] = countMap;
  }

  return { options, counts };
}

/**
 * Stateful List Worker following the `useWarehouseWorkerTable.js` Gold Standard:
 * - Passes `{ window: runtimeWindow }` to `useWebWorkerFn(filterWorkerFn, { window: runtimeWindow })`
 * - Deep-sanitizes all payloads via `sanitizeWorkerPayload()` (zero `DataCloneError`)
 * - Monotonic `runSeq` stale-response immunity + non-blocking cancellation
 * - Superseded/terminated calls resolve to `null` WITHOUT running sync main-thread fallback
 * - Clean synchronous fallback ONLY on genuine worker failures when `seq === runSeq` (or when `Worker` is unavailable)
 */
export function createListWorker(options = {}) {
  const runtimeWindow =
    options && options.window !== undefined
      ? options.window
      : (typeof window !== 'undefined'
          ? window
          : (typeof globalThis !== 'undefined' ? globalThis : undefined));

  const { workerFn, workerStatus, workerTerminate } = useWebWorkerFn(filterWorkerFn, {
    window: runtimeWindow,
  });

  const running = ref(false);
  const isRunning = computed(() => running.value || workerStatus.value === 'RUNNING');

  const CANCELLED_SENTINEL = Symbol('LIST_WORKER_CANCELLED');
  let runSeq = 0;
  let debounceTimer = null;
  let activeDebounceCancel = null;
  let activeWorkerCancel = null;

  function clearPendingDebounce() {
    if (debounceTimer) {
      clearTimeout(debounceTimer);
      debounceTimer = null;
    }
    if (activeDebounceCancel) {
      const cancel = activeDebounceCancel;
      activeDebounceCancel = null;
      cancel();
    }
  }

  function cancelInFlightWorker() {
    if (activeWorkerCancel) {
      const cancel = activeWorkerCancel;
      activeWorkerCancel = null;
      cancel();
    }
  }

  function isWorkerAvailable() {
    if (options && options.window && Object.prototype.hasOwnProperty.call(options.window, 'Worker')) {
      return typeof options.window.Worker === 'function';
    }
    return typeof Worker !== 'undefined';
  }

  async function runImmediate(payload, seq) {
    if (seq !== runSeq) return null;

    const plainPayload = sanitizeWorkerPayload(payload);
    if (seq !== runSeq) return null;

    let res;
    if (!isWorkerAvailable()) {
      res = filterWorkerFn(plainPayload);
    } else {
      try {
        if (workerStatus.value === 'RUNNING') {
          try {
            workerTerminate();
          } catch {
            /* silent */
          }
        }
        if (seq !== runSeq) return null;

        res = await new Promise((resolve, reject) => {
          let settled = false;
          const cancelFn = () => {
            if (settled) return;
            settled = true;
            resolve(CANCELLED_SENTINEL);
          };
          activeWorkerCancel = cancelFn;

          let workerPromise;
          try {
            workerPromise = workerFn(plainPayload);
          } catch (syncErr) {
            if (activeWorkerCancel === cancelFn) activeWorkerCancel = null;
            if (!settled) {
              settled = true;
              reject(syncErr);
            }
            return;
          }

          Promise.resolve(workerPromise).then(
            (val) => {
              if (activeWorkerCancel === cancelFn) activeWorkerCancel = null;
              if (!settled) {
                settled = true;
                resolve(val);
              }
            },
            (err) => {
              if (activeWorkerCancel === cancelFn) activeWorkerCancel = null;
              if (!settled) {
                settled = true;
                reject(err);
              }
            }
          );
        });
      } catch {
        // CRITICAL: If superseded or terminated, NEVER run sync fallback on main thread!
        if (seq !== runSeq) return null;
        try {
          res = filterWorkerFn(plainPayload);
        } catch (fallbackErr) {
          console.error('[createListWorker] Local fallback error:', fallbackErr);
          res = null;
        }
      }
    }

    if (res === CANCELLED_SENTINEL || seq !== runSeq) return null;
    if (seq === runSeq) {
      running.value = false;
    }
    return res;
  }

  async function run(payload, debounceMs = 0) {
    const seq = ++runSeq;
    clearPendingDebounce();
    cancelInFlightWorker();
    if (workerStatus.value === 'RUNNING') {
      try {
        workerTerminate();
      } catch {
        /* silent */
      }
    }
    running.value = true;

    if (debounceMs > 0) {
      const proceeded = await new Promise((resolve) => {
        let settled = false;
        const cancelDebounce = () => {
          if (settled) return;
          settled = true;
          resolve(false);
        };
        activeDebounceCancel = cancelDebounce;
        debounceTimer = setTimeout(() => {
          debounceTimer = null;
          if (activeDebounceCancel === cancelDebounce) activeDebounceCancel = null;
          if (!settled) {
            settled = true;
            resolve(true);
          }
        }, debounceMs);
      });

      if (!proceeded || seq !== runSeq) {
        return null;
      }
    }

    try {
      return await runImmediate(payload, seq);
    } finally {
      if (seq === runSeq) {
        running.value = false;
      }
    }
  }

  function terminate() {
    runSeq += 1;
    clearPendingDebounce();
    cancelInFlightWorker();
    try {
      workerTerminate();
    } catch {
      /* silent */
    }
    running.value = false;
  }

  return {
    run,
    execute: run,
    terminate,
    status: workerStatus,
    workerStatus,
    isRunning,
    filterSortAggregateLocal: filterWorkerFn,
  };
}

export function extractAdvFilterOptions(items, advFilter, lookups, lang) {
  if (!lang) lang = 'en';
  if (!advFilter) advFilter = {};

  function toNumericId(val) {
    if (val === null || val === undefined || val === '') return null;
    const n = Number(val);
    return Number.isFinite(n) ? n : null;
  }

  function toNumericIdSet(arr) {
    const set = new Set();
    if (!Array.isArray(arr)) return set;
    for (let i = 0; i < arr.length; i++) {
      const n = toNumericId(arr[i]);
      if (n !== null) set.add(n);
    }
    return set;
  }

  const fishFamiliesLookup = lookups?.fishFamilies || [];
  const fishTypesLookup = lookups?.fishTypes || [];
  const fishProcessTypesLookup = lookups?.fishProcessTypes || [];
  const guanoTypesLookup = lookups?.guanoTypes || [];
  const packageTypesLookup = lookups?.packageTypes || [];
  const warehousesLookup = lookups?.warehouses || [];

  const procLookup = {};
  for (let i = 0; i < fishProcessTypesLookup.length; i++) {
    const p = fishProcessTypesLookup[i];
    const pid = toNumericId(p && p.id);
    if (pid !== null) {
      procLookup[pid] = {
        id: pid,
        name: p['name_' + lang] || p.name || ('#' + pid),
        productivity_color: p.productivity_color || null,
      };
    }
  }

  const selectedWarehouses = toNumericIdSet(advFilter.warehouses);
  const selectedFishFamilies = toNumericIdSet(advFilter.fishFamilies);
  const selectedFishProcessTypes = toNumericIdSet(advFilter.fishProcessTypes);
  const selectedFishFreshFrozen = new Set();
  if (Array.isArray(advFilter.fishFreshFrozen)) {
    for (let i = 0; i < advFilter.fishFreshFrozen.length; i++) {
      const v = advFilter.fishFreshFrozen[i];
      if (v !== null && v !== undefined && String(v).trim() !== '') {
        selectedFishFreshFrozen.add(String(v).toLowerCase());
      }
    }
  }

  const hasWarehouses = selectedWarehouses.size > 0;
  const hasFishFamilies = selectedFishFamilies.size > 0;
  const hasFishFreshFrozen = selectedFishFreshFrozen.size > 0;
  const hasFishProcessTypes = selectedFishProcessTypes.size > 0;

  if (!items || !Array.isArray(items) || items.length === 0) {
    const preservedEmptyProcOpts = [];
    selectedFishProcessTypes.forEach(function (selPid) {
      const rawTitle = (procLookup[selPid] && procLookup[selPid].name) || ('#' + selPid);
      preservedEmptyProcOpts.push({
        value: selPid,
        title: rawTitle + ' (0)',
        rawTitle: rawTitle,
        count: 0,
      });
    });
    preservedEmptyProcOpts.sort(function (a, b) {
      return a.rawTitle.localeCompare(b.rawTitle);
    });

    return {
      articleTypes: [],
      warehouses: [],
      fishFamilies: [],
      fishFreshFrozen: [],
      fishProcessTypes: preservedEmptyProcOpts,
      fishTypes: [],
      guanoTypes: [],
      packageTypes: [],
    };
  }

  const famLookup = {};
  for (let i = 0; i < fishFamiliesLookup.length; i++) {
    const f = fishFamiliesLookup[i];
    const fid = toNumericId(f && f.id);
    if (fid !== null) famLookup[fid] = f['name_' + lang] || f.name || ('#' + fid);
  }
  const gtLookup = {};
  for (let i = 0; i < guanoTypesLookup.length; i++) {
    const g = guanoTypesLookup[i];
    const gid = toNumericId(g && g.id);
    if (gid !== null) gtLookup[gid] = g;
  }
  const ptLookup = {};
  for (let i = 0; i < packageTypesLookup.length; i++) {
    const p = packageTypesLookup[i];
    const pid = toNumericId(p && p.id);
    if (pid !== null) ptLookup[pid] = p;
  }
  const whLookup = {};
  for (let i = 0; i < warehousesLookup.length; i++) {
    const w = warehousesLookup[i];
    const wid = toNumericId(w && w.id);
    if (wid !== null) whLookup[wid] = w['name_' + lang] || w.name || ('#' + wid);
  }
  const ftLookup = {};
  for (let i = 0; i < fishTypesLookup.length; i++) {
    const ft = fishTypesLookup[i];
    const ftId = toNumericId(ft && ft.id);
    if (ftId !== null) ftLookup[ftId] = ft;
  }

  function normalizeStockableType(type) {
    if (!type) return 'text';
    if (typeof type !== 'string') return '';
    if (type.includes('FishType')) return 'FishType';
    if (type.includes('GuanoType')) return 'GuanoType';
    if (type.includes('PackageType')) return 'PackageType';
    if (type.toLowerCase() === 'text') return 'text';
    return type;
  }

  function resolveFishMeta(dc) {
    const stockable = dc && dc.stockable && typeof dc.stockable === 'object' ? dc.stockable : null;
    const rawStockableId =
      dc && dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
        ? dc.stockable_id
        : (stockable && stockable.id !== undefined && stockable.id !== null ? stockable.id : null);
    const stockableId = toNumericId(rawStockableId);
    const storeFt = stockableId !== null ? (ftLookup[stockableId] || null) : null;

    const rawFamilyId =
      stockable && stockable.fish_family_id !== undefined && stockable.fish_family_id !== null
        ? stockable.fish_family_id
        : (storeFt && storeFt.fish_family_id !== undefined && storeFt.fish_family_id !== null ? storeFt.fish_family_id : null);
    const familyId = toNumericId(rawFamilyId);

    const rawFreshFrozen =
      stockable && stockable.type !== undefined && stockable.type !== null && stockable.type !== ''
        ? stockable.type
        : (storeFt && storeFt.type !== undefined && storeFt.type !== null && storeFt.type !== '' ? storeFt.type : null);
    const freshFrozen = rawFreshFrozen !== null ? String(rawFreshFrozen).toLowerCase() : null;

    const stockableProcObj =
      stockable && stockable.fish_process_type && typeof stockable.fish_process_type === 'object'
        ? stockable.fish_process_type
        : null;
    const storeProcObj =
      storeFt && storeFt.fish_process_type && typeof storeFt.fish_process_type === 'object'
        ? storeFt.fish_process_type
        : null;

    const rawProcessTypeId =
      stockable && stockable.fish_process_type_id !== undefined && stockable.fish_process_type_id !== null
        ? stockable.fish_process_type_id
        : (stockableProcObj && stockableProcObj.id !== undefined && stockableProcObj.id !== null)
          ? stockableProcObj.id
          : (storeFt && storeFt.fish_process_type_id !== undefined && storeFt.fish_process_type_id !== null)
            ? storeFt.fish_process_type_id
            : (storeProcObj && storeProcObj.id !== undefined && storeProcObj.id !== null)
              ? storeProcObj.id
              : null;
    const processTypeId = toNumericId(rawProcessTypeId);

    const processTypeName =
      (stockableProcObj && (stockableProcObj['name_' + lang] || stockableProcObj.name)) ||
      (processTypeId !== null && procLookup[processTypeId] ? procLookup[processTypeId].name : '') ||
      (storeProcObj && (storeProcObj['name_' + lang] || storeProcObj.name)) ||
      '';

    return {
      stockableId: stockableId,
      familyId: familyId,
      freshFrozen: freshFrozen,
      processTypeId: processTypeId,
      processTypeName: processTypeName,
      stockable: stockable || storeFt || null,
    };
  }

  const articleTypeCounts = {};
  const warehouseCounts = {};
  const fishDetails = [];
  const guanoDetails = [];
  const packageDetails = [];
  const procNameFromDetails = {};

  for (let i = 0; i < items.length; i++) {
    const it = items[i];
    if (!it) continue;
    const dcs = it.detail_charges || it.detail_productions || it.detail_shippings || [];
    for (let d = 0; d < dcs.length; d++) {
      const dc = dcs[d];
      if (!dc) continue;
      const normType = normalizeStockableType(dc.stockable_type);
      articleTypeCounts[normType] = (articleTypeCounts[normType] || 0) + 1;

      const whId = toNumericId(dc.warehouse_id);
      if (whId !== null) {
        warehouseCounts[whId] = (warehouseCounts[whId] || 0) + 1;
      }

      if (normType === 'FishType') {
        const meta = resolveFishMeta(dc);
        if (meta.processTypeId !== null && meta.processTypeName && !procNameFromDetails[meta.processTypeId]) {
          procNameFromDetails[meta.processTypeId] = meta.processTypeName;
        }
        fishDetails.push({
          stockableId: meta.stockableId,
          familyId: meta.familyId,
          freshFrozen: meta.freshFrozen,
          processTypeId: meta.processTypeId,
          warehouseId: whId,
          stockable: meta.stockable,
        });
      } else if (normType === 'GuanoType') {
        const gId = toNumericId(dc.stockable_id);
        guanoDetails.push({
          stockableId: gId,
          warehouseId: whId,
          stockable: dc.stockable || (gId !== null ? gtLookup[gId] : null) || null,
        });
      } else if (normType === 'PackageType') {
        const pId = toNumericId(dc.stockable_id);
        packageDetails.push({
          packageTypeId: pId,
          warehouseId: whId,
          stockable: dc.stockable || (pId !== null ? ptLookup[pId] : null) || null,
        });
      }

      const rowPkgId = toNumericId(dc.package_type_id);
      if (rowPkgId !== null && normType !== 'PackageType') {
        packageDetails.push({
          packageTypeId: rowPkgId,
          warehouseId: whId,
          stockable: ptLookup[rowPkgId] || null,
        });
      }
    }
  }

  const artTypeTitles = {
    FishType: { en: 'Fish', fr: 'Poisson', es: 'Pescado', icon: 'mdi-fish' },
    GuanoType: { en: 'Guano', fr: 'Guano', es: 'Guano', icon: 'mdi-leaf' },
    PackageType: { en: 'Packaging', fr: 'Emballage', es: 'Embalaje', icon: 'mdi-package-variant-closed' },
    text: { en: 'Text', fr: 'Texte', es: 'Texto', icon: 'mdi-format-text' },
  };
  const advArticleTypeOptions = [];
  const knownTypes = ['FishType', 'GuanoType', 'PackageType', 'text'];
  for (let k = 0; k < knownTypes.length; k++) {
    const t = knownTypes[k];
    const c = articleTypeCounts[t] || 0;
    if (c > 0) {
      const meta = artTypeTitles[t] || { en: t, fr: t, es: t, icon: 'mdi-cube-outline' };
      const rawTitle = meta[lang] || meta.en || t;
      advArticleTypeOptions.push({
        value: t,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
        icon: meta.icon,
      });
    }
  }

  const advWarehouseOptions = [];
  for (const wId in warehouseCounts) {
    const c = warehouseCounts[wId];
    if (c > 0) {
      const numId = Number(wId);
      const rawTitle = whLookup[numId] || ('#' + numId);
      advWarehouseOptions.push({
        value: numId,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advWarehouseOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const famCounts = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (fd.familyId !== null) famCounts[fd.familyId] = (famCounts[fd.familyId] || 0) + 1;
  }
  const advFishFamilyOptions = [];
  for (const fid in famCounts) {
    const c = famCounts[fid];
    if (c > 0) {
      const numId = Number(fid);
      const rawTitle = famLookup[numId] || ('#' + numId);
      advFishFamilyOptions.push({
        value: numId,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advFishFamilyOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const stateCounts = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (hasFishFamilies && (fd.familyId === null || !selectedFishFamilies.has(fd.familyId))) continue;
    if (fd.freshFrozen) stateCounts[fd.freshFrozen] = (stateCounts[fd.freshFrozen] || 0) + 1;
  }
  const stateLabels = {
    fresh: { en: 'Fresh', fr: 'Frais', es: 'Fresco' },
    frozen: { en: 'Frozen', fr: 'Congelé', es: 'Congelado' },
  };
  const advFishFreshFrozenOptions = [];
  ['fresh', 'frozen'].forEach(function (st) {
    const c = stateCounts[st] || 0;
    if (c > 0) {
      const lbl = stateLabels[st] ? (stateLabels[st][lang] || stateLabels[st].en) : st;
      advFishFreshFrozenOptions.push({
        value: st,
        title: lbl + ' (' + c + ')',
        rawTitle: lbl,
        count: c,
        icon: st === 'frozen' ? 'mdi-snowflake' : 'mdi-water',
      });
    }
  });

  const procCounts = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (hasFishFamilies && (fd.familyId === null || !selectedFishFamilies.has(fd.familyId))) continue;
    if (hasFishFreshFrozen && (!fd.freshFrozen || !selectedFishFreshFrozen.has(fd.freshFrozen))) continue;
    if (fd.processTypeId !== null) procCounts[fd.processTypeId] = (procCounts[fd.processTypeId] || 0) + 1;
  }
  const advFishProcessTypeOptions = [];
  const seenProcIds = new Set();
  for (const pid in procCounts) {
    const c = procCounts[pid];
    if (c > 0) {
      const numId = Number(pid);
      seenProcIds.add(numId);
      const rawTitle = (procLookup[numId] && procLookup[numId].name) || procNameFromDetails[numId] || ('#' + numId);
      advFishProcessTypeOptions.push({
        value: numId,
        title: rawTitle + ' (' + c + ')',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  selectedFishProcessTypes.forEach(function (selPid) {
    if (!seenProcIds.has(selPid)) {
      seenProcIds.add(selPid);
      const rawTitle = (procLookup[selPid] && procLookup[selPid].name) || procNameFromDetails[selPid] || ('#' + selPid);
      advFishProcessTypeOptions.push({
        value: selPid,
        title: rawTitle + ' (0)',
        rawTitle: rawTitle,
        count: 0,
      });
    }
  });
  advFishProcessTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const fishTypeCounts = {};
  const fishStockableFallback = {};
  for (let i = 0; i < fishDetails.length; i++) {
    const fd = fishDetails[i];
    if (hasWarehouses && (fd.warehouseId === null || !selectedWarehouses.has(fd.warehouseId))) continue;
    if (hasFishFamilies && (fd.familyId === null || !selectedFishFamilies.has(fd.familyId))) continue;
    if (hasFishFreshFrozen && (!fd.freshFrozen || !selectedFishFreshFrozen.has(fd.freshFrozen))) continue;
    if (hasFishProcessTypes && (fd.processTypeId === null || !selectedFishProcessTypes.has(fd.processTypeId))) continue;
    if (fd.stockableId !== null) {
      fishTypeCounts[fd.stockableId] = (fishTypeCounts[fd.stockableId] || 0) + 1;
      if (!fishStockableFallback[fd.stockableId] && fd.stockable) {
        fishStockableFallback[fd.stockableId] = fd.stockable;
      }
    }
  }
  const advFishTypeOptions = [];
  for (const ftId in fishTypeCounts) {
    const c = fishTypeCounts[ftId];
    if (c > 0) {
      const numId = Number(ftId);
      const ft = ftLookup[numId] || fishStockableFallback[numId] || null;
      const famId = ft ? toNumericId(ft.fish_family_id) : null;
      const famName = famId !== null ? (famLookup[famId] || '') : '';
      const ftTypeKey = ft && ft.type ? String(ft.type).toLowerCase() : '';
      const stateLbl = ftTypeKey ? (stateLabels[ftTypeKey] ? (stateLabels[ftTypeKey][lang] || ftTypeKey) : ftTypeKey) : '';
      const rawTitle = ft ? (ft['name_' + lang] || ft.name || ('#' + numId)) : ('#' + numId);
      const subParts = [];
      if (famName) subParts.push(famName);
      if (stateLbl) subParts.push(stateLbl);
      if (ft && ft.scientific_name) subParts.push(ft.scientific_name);
      advFishTypeOptions.push({
        value: numId,
        title: rawTitle,
        subtitle: subParts.join(' • '),
        rawTitle: rawTitle,
        count: c,
        scientific_name: ft ? (ft.scientific_name || null) : null,
      });
    }
  }
  advFishTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const guanoCounts = {};
  for (let i = 0; i < guanoDetails.length; i++) {
    const gd = guanoDetails[i];
    if (hasWarehouses && (gd.warehouseId === null || !selectedWarehouses.has(gd.warehouseId))) continue;
    if (gd.stockableId !== null) guanoCounts[gd.stockableId] = (guanoCounts[gd.stockableId] || 0) + 1;
  }
  const advGuanoTypeOptions = [];
  for (const gid in guanoCounts) {
    const c = guanoCounts[gid];
    if (c > 0) {
      const numId = Number(gid);
      const gt = gtLookup[numId];
      const rawTitle = gt ? (gt['name_' + lang] || gt.name || ('#' + numId)) : ('#' + numId);
      advGuanoTypeOptions.push({
        value: numId,
        title: rawTitle,
        subtitle: gt ? (gt.scientific_name || '') : '',
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advGuanoTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  const packageCounts = {};
  for (let i = 0; i < packageDetails.length; i++) {
    const pd = packageDetails[i];
    if (hasWarehouses && (pd.warehouseId === null || !selectedWarehouses.has(pd.warehouseId))) continue;
    if (pd.packageTypeId !== null) packageCounts[pd.packageTypeId] = (packageCounts[pd.packageTypeId] || 0) + 1;
  }
  const advPackageTypeOptions = [];
  for (const pid in packageCounts) {
    const c = packageCounts[pid];
    if (c > 0) {
      const numId = Number(pid);
      const pt = ptLookup[numId];
      const rawTitle = pt ? (pt['name_' + lang] || pt.name || ('#' + numId)) : ('#' + numId);
      const subParts = [];
      if (pt && pt.type_emballage) subParts.push(pt.type_emballage);
      if (pt && pt.size) subParts.push(pt.size + 'kg');
      advPackageTypeOptions.push({
        value: numId,
        title: rawTitle,
        subtitle: subParts.join(' • '),
        rawTitle: rawTitle,
        count: c,
      });
    }
  }
  advPackageTypeOptions.sort(function (a, b) { return b.count - a.count || a.rawTitle.localeCompare(b.rawTitle); });

  return {
    articleTypes: advArticleTypeOptions,
    warehouses: advWarehouseOptions,
    fishFamilies: advFishFamilyOptions,
    fishFreshFrozen: advFishFreshFrozenOptions,
    fishProcessTypes: advFishProcessTypeOptions,
    fishTypes: advFishTypeOptions,
    guanoTypes: advGuanoTypeOptions,
    packageTypes: advPackageTypeOptions,
  };
}

/**
 * Derives a stable string match key for a detail row so numeric REST IDs (11),
 * GraphQL string IDs ("11"), and unsaved/id-less rows ("__idx_0") match identically
 * between the Web Worker output and UI components.
 *
 * @param {object|null|undefined} dc
 * @param {number} idx
 * @returns {string}
 */
export function getDetailMatchKey(dc, idx) {
  return dc && dc.id != null && dc.id !== '' ? String(dc.id) : '__idx_' + idx;
}

/**
 * Synchronous detail-level advanced filter fallback with exact 1:1 parity
 * to `detailMatchesAdvFilter` inside `filterWorkerFn`.
 * Used by list components when a newly WS-patched or toggled row needs immediate
 * detail filtering before the off-main-thread Web Worker resolves.
 *
 * @param {Array<object>} details
 * @param {object|null|undefined} advFilter
 * @param {object} [lookups]
 * @param {Array<object>} [lookups.fishTypes]
 * @param {Array<object>} [lookups.fishProcessTypes]
 * @returns {Array<object>}
 */
export function filterDetailsByAdvFilter(details, advFilter, lookups = {}) {
  if (!Array.isArray(details) || details.length === 0) return [];
  const af = advFilter && typeof advFilter === 'object' ? advFilter : null;
  if (!af) return details.slice();

  function toNumericId(val) {
    if (val === null || val === undefined || val === '') return null;
    const n = Number(val);
    return Number.isFinite(n) ? n : null;
  }

  function toNumericIdSet(arr) {
    const set = new Set();
    if (!Array.isArray(arr)) return set;
    for (let i = 0; i < arr.length; i++) {
      const n = toNumericId(arr[i]);
      if (n !== null) set.add(n);
    }
    return set;
  }

  function normalizeStockableType(type) {
    if (!type) return 'text';
    if (typeof type !== 'string') return '';
    if (type.includes('FishType')) return 'FishType';
    if (type.includes('GuanoType')) return 'GuanoType';
    if (type.includes('PackageType')) return 'PackageType';
    if (type.toLowerCase() === 'text') return 'text';
    return type;
  }

  const rawArticleTypes = Array.isArray(af.articleTypes) && af.articleTypes.length > 0
    ? af.articleTypes
    : (af.articleType ? [af.articleType] : []);
  const selectedArticleTypesSet = new Set();
  for (let i = 0; i < rawArticleTypes.length; i++) {
    const t = rawArticleTypes[i];
    if (t !== null && t !== undefined && String(t).trim() !== '') {
      selectedArticleTypesSet.add(normalizeStockableType(String(t)));
    }
  }

  const selectedWarehouses = toNumericIdSet(af.warehouses);
  const selectedFishFamilies = toNumericIdSet(af.fishFamilies);
  const selectedFishProcessTypes = toNumericIdSet(af.fishProcessTypes);
  const selectedFishTypes = toNumericIdSet(af.fishTypes);
  const selectedGuanoTypes = toNumericIdSet(af.guanoTypes);
  const selectedPackageTypes = toNumericIdSet(af.packageTypes);
  const selectedFishFreshFrozen = new Set();
  if (Array.isArray(af.fishFreshFrozen)) {
    for (let i = 0; i < af.fishFreshFrozen.length; i++) {
      const v = af.fishFreshFrozen[i];
      if (v !== null && v !== undefined && String(v).trim() !== '') {
        selectedFishFreshFrozen.add(String(v).toLowerCase());
      }
    }
  }

  const hasArticleTypes = selectedArticleTypesSet.size > 0;
  const hasWarehouses = selectedWarehouses.size > 0;
  const hasFishFamilies = selectedFishFamilies.size > 0;
  const hasFishFreshFrozen = selectedFishFreshFrozen.size > 0;
  const hasFishProcessTypes = selectedFishProcessTypes.size > 0;
  const hasFishTypes = selectedFishTypes.size > 0;
  const hasGuanoTypes = selectedGuanoTypes.size > 0;
  const hasPackageTypes = selectedPackageTypes.size > 0;

  const isAdvFilterActive = Boolean(
    hasArticleTypes ||
    hasWarehouses ||
    hasFishFamilies ||
    hasFishFreshFrozen ||
    hasFishProcessTypes ||
    hasFishTypes ||
    hasGuanoTypes ||
    hasPackageTypes
  );

  if (!isAdvFilterActive) return details.slice();

  const ftLookup = {};
  const fishTypesLookup = lookups && Array.isArray(lookups.fishTypes) ? lookups.fishTypes : [];
  for (let i = 0; i < fishTypesLookup.length; i++) {
    const ft = fishTypesLookup[i];
    const ftId = toNumericId(ft && ft.id);
    if (ftId !== null) ftLookup[ftId] = ft;
  }

  function resolveFishMeta(dc) {
    const stockable = dc && dc.stockable && typeof dc.stockable === 'object' ? dc.stockable : null;
    const rawStockableId =
      dc && dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
        ? dc.stockable_id
        : (stockable && stockable.id !== undefined && stockable.id !== null ? stockable.id : null);
    const stockableId = toNumericId(rawStockableId);
    const storeFt = stockableId !== null ? (ftLookup[stockableId] || null) : null;

    const rawFamilyId =
      stockable && stockable.fish_family_id !== undefined && stockable.fish_family_id !== null
        ? stockable.fish_family_id
        : (storeFt && storeFt.fish_family_id !== undefined && storeFt.fish_family_id !== null ? storeFt.fish_family_id : null);
    const familyId = toNumericId(rawFamilyId);

    const rawFreshFrozen =
      stockable && stockable.type !== undefined && stockable.type !== null && stockable.type !== ''
        ? stockable.type
        : (storeFt && storeFt.type !== undefined && storeFt.type !== null && storeFt.type !== '' ? storeFt.type : null);
    const freshFrozen = rawFreshFrozen !== null ? String(rawFreshFrozen).toLowerCase() : null;

    const stockableProcObj =
      stockable && stockable.fish_process_type && typeof stockable.fish_process_type === 'object'
        ? stockable.fish_process_type
        : null;
    const storeProcObj =
      storeFt && storeFt.fish_process_type && typeof storeFt.fish_process_type === 'object'
        ? storeFt.fish_process_type
        : null;

    const rawProcessTypeId =
      stockable && stockable.fish_process_type_id !== undefined && stockable.fish_process_type_id !== null
        ? stockable.fish_process_type_id
        : (stockableProcObj && stockableProcObj.id !== undefined && stockableProcObj.id !== null)
          ? stockableProcObj.id
          : (storeFt && storeFt.fish_process_type_id !== undefined && storeFt.fish_process_type_id !== null)
            ? storeFt.fish_process_type_id
            : (storeProcObj && storeProcObj.id !== undefined && storeProcObj.id !== null)
              ? storeProcObj.id
              : null;
    const processTypeId = toNumericId(rawProcessTypeId);

    return {
      stockableId,
      familyId,
      freshFrozen,
      processTypeId,
    };
  }

  function detailMatches(dc) {
    if (!dc) return false;

    const rawWhId =
      dc.warehouse_id !== undefined && dc.warehouse_id !== null && dc.warehouse_id !== ''
        ? dc.warehouse_id
        : (dc.warehouse && typeof dc.warehouse === 'object' ? dc.warehouse.id : null);
    const dcWhId = toNumericId(rawWhId);
    if (hasWarehouses && (dcWhId === null || !selectedWarehouses.has(dcWhId))) {
      return false;
    }

    const normType = normalizeStockableType(dc.stockable_type);

    if (hasArticleTypes && !selectedArticleTypesSet.has(normType)) {
      return false;
    }

    if (normType === 'FishType') {
      const meta = resolveFishMeta(dc);
      if (hasFishFamilies && (meta.familyId === null || !selectedFishFamilies.has(meta.familyId))) {
        return false;
      }
      if (hasFishFreshFrozen && (!meta.freshFrozen || !selectedFishFreshFrozen.has(meta.freshFrozen))) {
        return false;
      }
      if (hasFishProcessTypes && (meta.processTypeId === null || !selectedFishProcessTypes.has(meta.processTypeId))) {
        return false;
      }
      if (hasFishTypes && (meta.stockableId === null || !selectedFishTypes.has(meta.stockableId))) {
        return false;
      }
      if (hasGuanoTypes) {
        return false;
      }
      if (hasPackageTypes) {
        const rawPkgId =
          dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
            ? dc.package_type_id
            : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
        const pkgId = toNumericId(rawPkgId);
        if (pkgId === null || !selectedPackageTypes.has(pkgId)) {
          return false;
        }
      }
    } else if (normType === 'GuanoType') {
      const rawGId =
        dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
          ? dc.stockable_id
          : (dc.stockable && typeof dc.stockable === 'object' ? dc.stockable.id : null);
      const gId = toNumericId(rawGId);
      if (hasGuanoTypes && (gId === null || !selectedGuanoTypes.has(gId))) {
        return false;
      }
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes) {
        return false;
      }
      if (hasPackageTypes) {
        const rawPkgId =
          dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
            ? dc.package_type_id
            : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
        const pkgId = toNumericId(rawPkgId);
        if (pkgId === null || !selectedPackageTypes.has(pkgId)) {
          return false;
        }
      }
    } else if (normType === 'PackageType') {
      const rawSId =
        dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
          ? dc.stockable_id
          : (dc.stockable && typeof dc.stockable === 'object' ? dc.stockable.id : null);
      const rawPkgId =
        dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
          ? dc.package_type_id
          : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
      const sId = toNumericId(rawSId);
      const pkgId = toNumericId(rawPkgId);
      const isStockableMatch = sId !== null && selectedPackageTypes.has(sId);
      const isPkgFieldMatch = pkgId !== null && selectedPackageTypes.has(pkgId);
      if (hasPackageTypes && !isStockableMatch && !isPkgFieldMatch) {
        return false;
      }
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes || hasGuanoTypes) {
        return false;
      }
    } else {
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes || hasGuanoTypes || hasPackageTypes) {
        return false;
      }
    }

    return true;
  }

  const out = [];
  for (let i = 0; i < details.length; i++) {
    if (detailMatches(details[i])) {
      out.push(details[i]);
    }
  }
  return out;
}

/**
 * Internal helper that builds reusable lookup tables & predicates for synchronous
 * detail-level filtering and detail-totals aggregation with exact 1:1 parity to `filterWorkerFn`.
 */
function _buildSyncDetailContext(options = {}) {
  const lang = options && options.lang ? options.lang : 'en';
  const explicitModuleType = options && options.moduleType ? options.moduleType : null;
  const af = options && options.advFilter && typeof options.advFilter === 'object' ? options.advFilter : null;
  const lookups = options && options.lookups && typeof options.lookups === 'object' ? options.lookups : {};
  const normalizedSearchQuery =
    options && typeof options.searchQuery === 'string'
      ? options.searchQuery.trim().toLowerCase()
      : '';
  const hasSearchQuery = normalizedSearchQuery.length > 0;

  function toNumericId(val) {
    if (val === null || val === undefined || val === '') return null;
    const n = Number(val);
    return Number.isFinite(n) ? n : null;
  }

  function toSafeNum(val) {
    if (val === null || val === undefined || val === '') return 0;
    const n = Number(val);
    return Number.isFinite(n) ? n : 0;
  }

  function round2(val) {
    const n = toSafeNum(val);
    const rounded = Math.round(n * 100) / 100;
    return Object.is(rounded, -0) ? 0 : rounded;
  }

  function toNumericIdSet(arr) {
    const set = new Set();
    if (!Array.isArray(arr)) return set;
    for (let i = 0; i < arr.length; i++) {
      const n = toNumericId(arr[i]);
      if (n !== null) set.add(n);
    }
    return set;
  }

  function normalizeStockableType(type) {
    if (!type) return 'text';
    if (typeof type !== 'string') return '';
    if (type.includes('FishType')) return 'FishType';
    if (type.includes('GuanoType')) return 'GuanoType';
    if (type.includes('PackageType')) return 'PackageType';
    if (type.toLowerCase() === 'text') return 'text';
    return type;
  }

  const rawArticleTypes = af
    ? (Array.isArray(af.articleTypes) && af.articleTypes.length > 0
        ? af.articleTypes
        : (af.articleType ? [af.articleType] : []))
    : [];
  const selectedArticleTypesSet = new Set();
  for (let i = 0; i < rawArticleTypes.length; i++) {
    const t = rawArticleTypes[i];
    if (t !== null && t !== undefined && String(t).trim() !== '') {
      selectedArticleTypesSet.add(normalizeStockableType(String(t)));
    }
  }
  const selectedWarehouses = toNumericIdSet(af && af.warehouses);
  const selectedFishFamilies = toNumericIdSet(af && af.fishFamilies);
  const selectedFishProcessTypes = toNumericIdSet(af && af.fishProcessTypes);
  const selectedFishTypes = toNumericIdSet(af && af.fishTypes);
  const selectedGuanoTypes = toNumericIdSet(af && af.guanoTypes);
  const selectedPackageTypes = toNumericIdSet(af && af.packageTypes);
  const selectedFishFreshFrozen = new Set();
  if (af && Array.isArray(af.fishFreshFrozen)) {
    for (let i = 0; i < af.fishFreshFrozen.length; i++) {
      const v = af.fishFreshFrozen[i];
      if (v !== null && v !== undefined && String(v).trim() !== '') {
        selectedFishFreshFrozen.add(String(v).toLowerCase());
      }
    }
  }

  const hasArticleTypes = selectedArticleTypesSet.size > 0;
  const hasWarehouses = selectedWarehouses.size > 0;
  const hasFishFamilies = selectedFishFamilies.size > 0;
  const hasFishFreshFrozen = selectedFishFreshFrozen.size > 0;
  const hasFishProcessTypes = selectedFishProcessTypes.size > 0;
  const hasFishTypes = selectedFishTypes.size > 0;
  const hasGuanoTypes = selectedGuanoTypes.size > 0;
  const hasPackageTypes = selectedPackageTypes.size > 0;

  const isAdvFilterActive = Boolean(
    hasArticleTypes ||
    hasWarehouses ||
    hasFishFamilies ||
    hasFishFreshFrozen ||
    hasFishProcessTypes ||
    hasFishTypes ||
    hasGuanoTypes ||
    hasPackageTypes
  );

  // Reference lookups keyed by Number(id)
  const catMap = {};
  const catsLookup = Array.isArray(lookups.cats) ? lookups.cats : [];
  for (let i = 0; i < catsLookup.length; i++) {
    const c = catsLookup[i];
    if (c && c.id != null) {
      const label = c['name_' + lang] || c.name || ('#' + c.id);
      const cid = toNumericId(c.id);
      if (cid !== null) catMap[cid] = label;
      catMap[c.id] = label;
    }
  }
  function catName(id, embeddedCat) {
    const cid = toNumericId(id);
    if (cid !== null && catMap[cid]) return catMap[cid];
    if (catMap[id]) return catMap[id];
    if (embeddedCat && typeof embeddedCat === 'object') {
      const embLabel = embeddedCat['name_' + lang] || embeddedCat.name;
      if (embLabel) return embLabel;
    }
    return '#' + id;
  }

  const procLookup = {};
  const fishProcessTypesLookup = Array.isArray(lookups.fishProcessTypes) ? lookups.fishProcessTypes : [];
  for (let i = 0; i < fishProcessTypesLookup.length; i++) {
    const p = fishProcessTypesLookup[i];
    const pid = toNumericId(p && p.id);
    if (pid !== null) {
      procLookup[pid] = {
        id: pid,
        name: p['name_' + lang] || p.name || ('#' + pid),
        productivity_color: p.productivity_color || null,
      };
    }
  }

  const fishTypeMap = {};
  const ftLookup = {};
  const fishTypesLookup = Array.isArray(lookups.fishTypes) ? lookups.fishTypes : [];
  for (let i = 0; i < fishTypesLookup.length; i++) {
    const ft = fishTypesLookup[i];
    const ftId = toNumericId(ft && ft.id);
    if (ftId !== null) {
      ftLookup[ftId] = ft;
      fishTypeMap[ftId] = ft['name_' + lang] || ft.name || ('#' + ftId);
    }
  }

  const guanoTypeMap = {};
  const guanoTypesLookup = Array.isArray(lookups.guanoTypes) ? lookups.guanoTypes : [];
  for (let i = 0; i < guanoTypesLookup.length; i++) {
    const gt = guanoTypesLookup[i];
    const gid = toNumericId(gt && gt.id);
    if (gid !== null) {
      guanoTypeMap[gid] = gt['name_' + lang] || gt.name || ('#' + gid);
    }
  }

  const packageTypeMap = {};
  const packageTypesLookup = Array.isArray(lookups.packageTypes) ? lookups.packageTypes : [];
  for (let i = 0; i < packageTypesLookup.length; i++) {
    const pt = packageTypesLookup[i];
    const pid = toNumericId(pt && pt.id);
    if (pid !== null) {
      packageTypeMap[pid] = pt['name_' + lang] || pt.name || ('#' + pid);
    }
  }

  const whLookup = {};
  const warehousesLookup = Array.isArray(lookups.warehouses) ? lookups.warehouses : [];
  for (let i = 0; i < warehousesLookup.length; i++) {
    const w = warehousesLookup[i];
    const wid = toNumericId(w && w.id);
    if (wid !== null) {
      whLookup[wid] = w['name_' + lang] || w.name || ('#' + wid);
    }
  }

  function getStockableName(id, type, stockableObj) {
    const norm = normalizeStockableType(type);
    const numId = toNumericId(id);
    let mapped = '';
    if (numId !== null) {
      if (norm === 'FishType') mapped = fishTypeMap[numId] || '';
      else if (norm === 'GuanoType') mapped = guanoTypeMap[numId] || '';
      else if (norm === 'PackageType') mapped = packageTypeMap[numId] || '';
    }
    if (mapped) return mapped;
    if (stockableObj && typeof stockableObj === 'object') {
      return stockableObj['name_' + lang] || stockableObj.name || '';
    }
    return '';
  }

  function resolveFishMeta(dc) {
    const stockable = dc && dc.stockable && typeof dc.stockable === 'object' ? dc.stockable : null;
    const rawStockableId =
      dc && dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
        ? dc.stockable_id
        : (stockable && stockable.id !== undefined && stockable.id !== null ? stockable.id : null);
    const stockableId = toNumericId(rawStockableId);
    const storeFt = stockableId !== null ? (ftLookup[stockableId] || null) : null;

    const rawFamilyId =
      stockable && stockable.fish_family_id !== undefined && stockable.fish_family_id !== null
        ? stockable.fish_family_id
        : (storeFt && storeFt.fish_family_id !== undefined && storeFt.fish_family_id !== null ? storeFt.fish_family_id : null);
    const familyId = toNumericId(rawFamilyId);

    const rawFreshFrozen =
      stockable && stockable.type !== undefined && stockable.type !== null && stockable.type !== ''
        ? stockable.type
        : (storeFt && storeFt.type !== undefined && storeFt.type !== null && storeFt.type !== '' ? storeFt.type : null);
    const freshFrozen = rawFreshFrozen !== null ? String(rawFreshFrozen).toLowerCase() : null;

    const stockableProcObj =
      stockable && stockable.fish_process_type && typeof stockable.fish_process_type === 'object'
        ? stockable.fish_process_type
        : null;
    const storeProcObj =
      storeFt && storeFt.fish_process_type && typeof storeFt.fish_process_type === 'object'
        ? storeFt.fish_process_type
        : null;

    const rawProcessTypeId =
      stockable && stockable.fish_process_type_id !== undefined && stockable.fish_process_type_id !== null
        ? stockable.fish_process_type_id
        : (stockableProcObj && stockableProcObj.id !== undefined && stockableProcObj.id !== null)
          ? stockableProcObj.id
          : (storeFt && storeFt.fish_process_type_id !== undefined && storeFt.fish_process_type_id !== null)
            ? storeFt.fish_process_type_id
            : (storeProcObj && storeProcObj.id !== undefined && storeProcObj.id !== null)
              ? storeProcObj.id
              : null;
    const processTypeId = toNumericId(rawProcessTypeId);

    const processTypeName =
      (stockableProcObj && (stockableProcObj['name_' + lang] || stockableProcObj.name)) ||
      (processTypeId !== null && procLookup[processTypeId] ? procLookup[processTypeId].name : '') ||
      (storeProcObj && (storeProcObj['name_' + lang] || storeProcObj.name)) ||
      '';

    return {
      stockableId,
      familyId,
      freshFrozen,
      processTypeId,
      processTypeName,
    };
  }

  function detailMatchesAdvFilter(dc) {
    if (!dc) return false;

    const rawWhId =
      dc.warehouse_id !== undefined && dc.warehouse_id !== null && dc.warehouse_id !== ''
        ? dc.warehouse_id
        : (dc.warehouse && typeof dc.warehouse === 'object' ? dc.warehouse.id : null);
    const dcWhId = toNumericId(rawWhId);
    if (hasWarehouses && (dcWhId === null || !selectedWarehouses.has(dcWhId))) {
      return false;
    }

    const normType = normalizeStockableType(dc.stockable_type);

    if (hasArticleTypes && !selectedArticleTypesSet.has(normType)) {
      return false;
    }

    if (normType === 'FishType') {
      const meta = resolveFishMeta(dc);
      if (hasFishFamilies && (meta.familyId === null || !selectedFishFamilies.has(meta.familyId))) {
        return false;
      }
      if (hasFishFreshFrozen && (!meta.freshFrozen || !selectedFishFreshFrozen.has(meta.freshFrozen))) {
        return false;
      }
      if (hasFishProcessTypes && (meta.processTypeId === null || !selectedFishProcessTypes.has(meta.processTypeId))) {
        return false;
      }
      if (hasFishTypes && (meta.stockableId === null || !selectedFishTypes.has(meta.stockableId))) {
        return false;
      }
      if (hasGuanoTypes) {
        return false;
      }
      if (hasPackageTypes) {
        const rawPkgId =
          dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
            ? dc.package_type_id
            : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
        const pkgId = toNumericId(rawPkgId);
        if (pkgId === null || !selectedPackageTypes.has(pkgId)) {
          return false;
        }
      }
    } else if (normType === 'GuanoType') {
      const rawGId =
        dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
          ? dc.stockable_id
          : (dc.stockable && typeof dc.stockable === 'object' ? dc.stockable.id : null);
      const gId = toNumericId(rawGId);
      if (hasGuanoTypes && (gId === null || !selectedGuanoTypes.has(gId))) {
        return false;
      }
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes) {
        return false;
      }
      if (hasPackageTypes) {
        const rawPkgId =
          dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
            ? dc.package_type_id
            : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
        const pkgId = toNumericId(rawPkgId);
        if (pkgId === null || !selectedPackageTypes.has(pkgId)) {
          return false;
        }
      }
    } else if (normType === 'PackageType') {
      const rawSId =
        dc.stockable_id !== undefined && dc.stockable_id !== null && dc.stockable_id !== ''
          ? dc.stockable_id
          : (dc.stockable && typeof dc.stockable === 'object' ? dc.stockable.id : null);
      const rawPkgId =
        dc.package_type_id !== undefined && dc.package_type_id !== null && dc.package_type_id !== ''
          ? dc.package_type_id
          : (dc.package_type && typeof dc.package_type === 'object' ? dc.package_type.id : null);
      const sId = toNumericId(rawSId);
      const pkgId = toNumericId(rawPkgId);
      const isStockableMatch = sId !== null && selectedPackageTypes.has(sId);
      const isPkgFieldMatch = pkgId !== null && selectedPackageTypes.has(pkgId);
      if (hasPackageTypes && !isStockableMatch && !isPkgFieldMatch) {
        return false;
      }
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes || hasGuanoTypes) {
        return false;
      }
    } else {
      if (hasFishFamilies || hasFishFreshFrozen || hasFishProcessTypes || hasFishTypes || hasGuanoTypes || hasPackageTypes) {
        return false;
      }
    }

    return true;
  }

  function detailMatchesQuerySingle(dc, q) {
    if (!dc || !q) return false;
    if (dc.article_description && String(dc.article_description).toLowerCase().includes(q)) return true;
    const normType = normalizeStockableType(dc.stockable_type);
    if (dc.stockable_type) {
      const sName = getStockableName(dc.stockable_id, dc.stockable_type, dc.stockable);
      if (sName && sName.toLowerCase().includes(q)) return true;
    }
    if (normType === 'FishType') {
      const meta = resolveFishMeta(dc);
      if (meta.processTypeName && String(meta.processTypeName).toLowerCase().includes(q)) return true;
      if (
        meta.processTypeId !== null &&
        procLookup[meta.processTypeId] &&
        procLookup[meta.processTypeId].name.toLowerCase().includes(q)
      ) {
        return true;
      }
    }
    if (dc.warehouse && typeof dc.warehouse === 'object') {
      const whObjName = dc.warehouse['name_' + lang] || dc.warehouse.name;
      if (whObjName && String(whObjName).toLowerCase().includes(q)) return true;
      if (dc.warehouse.name && String(dc.warehouse.name).toLowerCase().includes(q)) return true;
    }
    const rawWhId =
      dc.warehouse_id !== undefined && dc.warehouse_id !== null && dc.warehouse_id !== ''
        ? dc.warehouse_id
        : (dc.warehouse && typeof dc.warehouse === 'object' ? dc.warehouse.id : null);
    const dcWhId = toNumericId(rawWhId);
    if (dcWhId !== null && whLookup[dcWhId] && String(whLookup[dcWhId]).toLowerCase().includes(q)) {
      return true;
    }
    return false;
  }

  function resolveModuleType(item) {
    if (explicitModuleType) return explicitModuleType;
    if (item && Array.isArray(item.detail_charges)) return 'charge';
    if (item && Array.isArray(item.detail_productions)) return 'production';
    if (item && Array.isArray(item.detail_shippings)) return 'shipping';
    return 'charge';
  }

  function getItemDetails(it, mType) {
    if (!it) return [];
    if (mType === 'charge' && Array.isArray(it.detail_charges)) return it.detail_charges;
    if (mType === 'production' && Array.isArray(it.detail_productions)) return it.detail_productions;
    if (mType === 'shipping' && Array.isArray(it.detail_shippings)) return it.detail_shippings;
    return it.detail_charges || it.detail_productions || it.detail_shippings || [];
  }

  function parentMatchesQuery(it, mType, q) {
    if (!it || !q) return false;
    if (mType === 'charge') {
      const cat = (
        it.charge_category_id != null
          ? (catName(it.charge_category_id, it.charge_category) || '')
          : (it.charge_category ? (it.charge_category['name_' + lang] || it.charge_category.name || '') : '')
      ).toLowerCase();
      const date = (it.date ? String(it.date) : '').toLowerCase();
      const tr = (Array.isArray(it.reception_tracking_number) ? it.reception_tracking_number.join(' ') : String(it.reception_tracking_number || '')).toLowerCase();
      const onp = (Array.isArray(it.tracking_onp_numbers) ? it.tracking_onp_numbers.join(' ') : String(it.tracking_onp_numbers || '')).toLowerCase();
      const sup = String(it._suppliers || (it.supplier && it.supplier.name) || '').toLowerCase();
      const ship = String(it._ship || (it.ship && (it.ship['name_' + lang] || it.ship.name)) || '').toLowerCase();
      const origin = String(it._origin || (it.origin && (it.origin['name_' + lang] || it.origin.name)) || '').toLowerCase();
      const fishery = String(it._fishery || (it.fishery && (it.fishery['name_' + lang] || it.fishery.name)) || '').toLowerCase();
      const qc = String(it._qc_status || '').toLowerCase();
      const priceStatus = it._price_status && it._price_status !== '-'
        ? String(it._price_status).toLowerCase()
        : '';
      return Boolean(
        cat.includes(q) ||
        date.includes(q) ||
        tr.includes(q) ||
        onp.includes(q) ||
        sup.includes(q) ||
        ship.includes(q) ||
        origin.includes(q) ||
        fishery.includes(q) ||
        qc.includes(q) ||
        (priceStatus && priceStatus.includes(q))
      );
    } else if (mType === 'production') {
      if (it.date && String(it.date).toLowerCase().includes(q)) return true;
      if (it.production_category_id != null && catName(it.production_category_id, it.production_category).toLowerCase().includes(q)) return true;
      if (it.production_category && (it.production_category['name_' + lang] || it.production_category.name)) {
        const pcName = String(it.production_category['name_' + lang] || it.production_category.name).toLowerCase();
        if (pcName.includes(q)) return true;
      }
      if (it.production_type && String(it.production_type).toLowerCase().includes(q)) return true;
      if (it._tracking && String(it._tracking).toLowerCase().includes(q)) return true;
      if (it._charge && String(it._charge).toLowerCase().includes(q)) return true;
      if (it._suppliers && String(it._suppliers).toLowerCase().includes(q)) return true;
      if (it.supplier && it.supplier.name && String(it.supplier.name).toLowerCase().includes(q)) return true;
      if (it.client && it.client.name && String(it.client.name).toLowerCase().includes(q)) return true;
      if (it._invoice_state && String(it._invoice_state).toLowerCase().includes(q)) return true;
      if (it._qc_status && String(it._qc_status).toLowerCase().includes(q)) return true;
      if (it._price_status && it._price_status !== '-' && String(it._price_status).toLowerCase().includes(q)) return true;
      return false;
    } else if (mType === 'shipping') {
      if (it.date && String(it.date).toLowerCase().includes(q)) return true;
      if (it.shipping_category_id != null && catName(it.shipping_category_id, it.shipping_category).toLowerCase().includes(q)) return true;
      if (it.shipping_category && (it.shipping_category['name_' + lang] || it.shipping_category.name)) {
        const scName = String(it.shipping_category['name_' + lang] || it.shipping_category.name).toLowerCase();
        if (scName.includes(q)) return true;
      }
      if (it._clients && String(it._clients).toLowerCase().includes(q)) return true;
      if (it.client && it.client.name && String(it.client.name).toLowerCase().includes(q)) return true;
      if (it._tracking && String(it._tracking).toLowerCase().includes(q)) return true;
      if (it._origin && String(it._origin).toLowerCase().includes(q)) return true;
      if (it.direction && String(it.direction).toLowerCase().includes(q)) return true;
      if (it._trucks && String(it._trucks).toLowerCase().includes(q)) return true;
      if (it._invoice_state && String(it._invoice_state).toLowerCase().includes(q)) return true;
      if (it._qc_status && String(it._qc_status).toLowerCase().includes(q)) return true;
      if (it._price_status && it._price_status !== '-' && String(it._price_status).toLowerCase().includes(q)) return true;
      return false;
    }
    return false;
  }

  function evaluateItem(item) {
    if (!item || typeof item !== 'object') {
      return {
        details: [],
        matchedCount: 0,
        totalCount: 0,
        isDetailNarrowed: false,
        weight: 0,
        weightInvoice: 0,
        price: 0,
        boxes: 0,
        secondaryPackagingCost: 0,
      };
    }

    const mType = resolveModuleType(item);
    const rawDetails = getItemDetails(item, mType);
    const detailOnlySearchForItem =
      hasSearchQuery && !parentMatchesQuery(item, mType, normalizedSearchQuery);
    const isDetailNarrowed = Boolean(isAdvFilterActive || detailOnlySearchForItem);

    const matchedDetails = [];
    let dWeight = 0;
    let dWeightInvoice = 0;
    let dPrice = 0;
    let dBoxes = 0;
    let dSecPackCost = 0;

    if (!isDetailNarrowed && rawDetails.length === 0) {
      dWeight = toSafeNum(item.total_weight);
      const rawParentWi =
        item.total_weight_invoice !== null && item.total_weight_invoice !== undefined && item.total_weight_invoice !== ''
          ? item.total_weight_invoice
          : (item._total_weight_invoice !== null && item._total_weight_invoice !== undefined && item._total_weight_invoice !== ''
              ? item._total_weight_invoice
              : item.total_weight);
      dWeightInvoice = mType === 'charge' ? toSafeNum(rawParentWi) : 0;
      dPrice = toSafeNum(item.total_price);
      dSecPackCost = mType === 'production' ? toSafeNum(item.total_secondary_packaging_cost) : 0;
    } else {
      for (let d = 0; d < rawDetails.length; d++) {
        const dc = rawDetails[d];
        if (!dc) continue;
        const okAdv = !isAdvFilterActive || detailMatchesAdvFilter(dc);
        const okSearch = !detailOnlySearchForItem || detailMatchesQuerySingle(dc, normalizedSearchQuery);
        if (okAdv && okSearch) {
          matchedDetails.push(dc);
          const dw = toSafeNum(dc.weight);
          const dwi = mType === 'charge'
            ? (dc.weight_invoice !== null && dc.weight_invoice !== undefined && dc.weight_invoice !== ''
                ? toSafeNum(dc.weight_invoice)
                : dw)
            : 0;
          const rawBoxes = dc.nbr_box !== undefined && dc.nbr_box !== null && dc.nbr_box !== ''
            ? dc.nbr_box
            : dc.package_count;
          const db = toSafeNum(rawBoxes);
          const dp = (dc.total_price !== null && dc.total_price !== undefined && dc.total_price !== '')
            ? toSafeNum(dc.total_price)
            : ((dw > 0 ? dw : db) * toSafeNum(dc.unit_price));
          const dsc = mType === 'production'
            ? toSafeNum(dc.secondary_packaging_cost)
            : 0;

          dWeight += dw;
          dWeightInvoice += dwi;
          dPrice += dp;
          dBoxes += db;
          dSecPackCost += dsc;
        }
      }
      const isManualMode = mType === 'production' && (
        item.secondary_packaging_mode === 'manual' ||
        (Array.isArray(item.detail_production_packages) && item.detail_production_packages.length > 0)
      );
      if (mType === 'production' && (!isDetailNarrowed || isManualMode) && dSecPackCost === 0 && toSafeNum(item.total_secondary_packaging_cost) > 0) {
        dSecPackCost = toSafeNum(item.total_secondary_packaging_cost);
      }
    }

    return {
      details: matchedDetails,
      matchedCount: matchedDetails.length,
      totalCount: rawDetails.length,
      isDetailNarrowed,
      weight: round2(dWeight),
      weightInvoice: round2(dWeightInvoice),
      price: round2(dPrice),
      boxes: round2(dBoxes),
      secondaryPackagingCost: round2(dSecPackCost),
    };
  }

  return {
    isAdvFilterActive,
    toSafeNum,
    round2,
    evaluateItem,
  };
}

/**
 * Synchronous per-item detail filter & metrics helper with 1:1 parity to `filterWorkerFn`.
 * Handles both `advFilter` and detail-only `searchQuery` narrowing without mutating `item`.
 *
 * @param {object|null|undefined} item
 * @param {object} [options]
 * @param {'charge'|'production'|'shipping'} [options.moduleType]
 * @param {object|null} [options.advFilter]
 * @param {string} [options.searchQuery]
 * @param {object} [options.lookups]
 * @param {string} [options.lang]
 * @returns {{ details: Array<object>, matchedCount: number, totalCount: number, isDetailNarrowed: boolean, weight: number, weightInvoice: number, price: number, boxes: number, secondaryPackagingCost: number }}
 */
export function filterDetailsForItem(item, options = {}) {
  const ctx = _buildSyncDetailContext(options);
  return ctx.evaluateItem(item);
}

/**
 * Synchronous aggregate detail totals calculator across an array of parent items with 1:1 parity
 * to `filterWorkerFn`'s `detailTotals`.
 *
 * Fast path: when `options.detailStatsByParent` is provided and contains `String(item.id)`,
 * sums directly from the precomputed worker stats in O(N) without re-traversing details.
 * Otherwise evaluates missing items via `filterDetailsForItem` with a shared lookup context.
 *
 * @param {Array<object>} items
 * @param {object} [options]
 * @param {'charge'|'production'|'shipping'} [options.moduleType]
 * @param {object|null} [options.advFilter]
 * @param {string} [options.searchQuery]
 * @param {object} [options.lookups]
 * @param {string} [options.lang]
 * @param {Record<string, object>|null} [options.detailStatsByParent]
 * @returns {{ totalWeight: number, totalWeightInvoice: number, totalPrice: number, totalSecondaryPackagingCost: number, totalBoxes: number, matchedDetailCount: number, totalDetailCount: number, isDetailFiltered: boolean }}
 */
export function computeDetailTotalsForItems(items, options = {}) {
  const af = options && options.advFilter && typeof options.advFilter === 'object' ? options.advFilter : null;
  const statsMap =
    options && options.detailStatsByParent && typeof options.detailStatsByParent === 'object'
      ? options.detailStatsByParent
      : null;

  function toSafeNumLocal(val) {
    if (val === null || val === undefined || val === '') return 0;
    const n = Number(val);
    return Number.isFinite(n) ? n : 0;
  }

  function round2Local(val) {
    const n = toSafeNumLocal(val);
    const rounded = Math.round(n * 100) / 100;
    return Object.is(rounded, -0) ? 0 : rounded;
  }

  function hasNonEmptyStringArray(arr) {
    if (!Array.isArray(arr) || arr.length === 0) return false;
    for (let i = 0; i < arr.length; i++) {
      const v = arr[i];
      if (v !== null && v !== undefined && String(v).trim() !== '') return true;
    }
    return false;
  }

  function hasNonEmptyNumericIdArray(arr) {
    if (!Array.isArray(arr) || arr.length === 0) return false;
    for (let i = 0; i < arr.length; i++) {
      const v = arr[i];
      if (v !== null && v !== undefined && v !== '' && Number.isFinite(Number(v))) return true;
    }
    return false;
  }

  const isAdvFilterActiveQuick = Boolean(
    af && (
      hasNonEmptyStringArray(af.articleTypes) ||
      (af.articleType !== null && af.articleType !== undefined && String(af.articleType).trim() !== '') ||
      hasNonEmptyNumericIdArray(af.warehouses) ||
      hasNonEmptyNumericIdArray(af.fishFamilies) ||
      hasNonEmptyStringArray(af.fishFreshFrozen) ||
      hasNonEmptyNumericIdArray(af.fishProcessTypes) ||
      hasNonEmptyNumericIdArray(af.fishTypes) ||
      hasNonEmptyNumericIdArray(af.guanoTypes) ||
      hasNonEmptyNumericIdArray(af.packageTypes)
    )
  );

  if (!Array.isArray(items) || items.length === 0) {
    return {
      totalWeight: 0,
      totalWeightInvoice: 0,
      totalPrice: 0,
      totalSecondaryPackagingCost: 0,
      totalBoxes: 0,
      matchedDetailCount: 0,
      totalDetailCount: 0,
      isDetailFiltered: isAdvFilterActiveQuick,
    };
  }

  let totalWeight = 0;
  let totalWeightInvoice = 0;
  let totalPrice = 0;
  let totalSecondaryPackagingCost = 0;
  let totalBoxes = 0;
  let matchedDetailCount = 0;
  let totalDetailCount = 0;
  let anyNarrowed = isAdvFilterActiveQuick;
  let lazyCtx = null;

  for (let i = 0; i < items.length; i++) {
    const item = items[i];
    if (!item || typeof item !== 'object') continue;
    const parentKey = item.id !== null && item.id !== undefined && item.id !== '' ? String(item.id) : null;
    const precomputed =
      parentKey !== null &&
      statsMap !== null &&
      Object.prototype.hasOwnProperty.call(statsMap, parentKey)
        ? statsMap[parentKey]
        : null;

    if (precomputed) {
      totalWeight += toSafeNumLocal(precomputed.weight);
      totalWeightInvoice += toSafeNumLocal(precomputed.weightInvoice);
      totalPrice += toSafeNumLocal(precomputed.price);
      totalSecondaryPackagingCost += toSafeNumLocal(precomputed.secondaryPackagingCost);
      totalBoxes += toSafeNumLocal(precomputed.boxes);
      matchedDetailCount += toSafeNumLocal(precomputed.matchedCount);
      totalDetailCount += toSafeNumLocal(precomputed.totalCount);
      if (precomputed.isDetailNarrowed) {
        anyNarrowed = true;
      }
    } else {
      if (!lazyCtx) {
        lazyCtx = _buildSyncDetailContext(options);
      }
      const stats = lazyCtx.evaluateItem(item);
      totalWeight += stats.weight;
      totalWeightInvoice += stats.weightInvoice;
      totalPrice += stats.price;
      totalSecondaryPackagingCost += stats.secondaryPackagingCost;
      totalBoxes += stats.boxes;
      matchedDetailCount += stats.matchedCount;
      totalDetailCount += stats.totalCount;
      if (stats.isDetailNarrowed) {
        anyNarrowed = true;
      }
    }
  }

  return {
    totalWeight: round2Local(totalWeight),
    totalWeightInvoice: round2Local(totalWeightInvoice),
    totalPrice: round2Local(totalPrice),
    totalSecondaryPackagingCost: round2Local(totalSecondaryPackagingCost),
    totalBoxes: round2Local(totalBoxes),
    matchedDetailCount,
    totalDetailCount,
    isDetailFiltered: Boolean(anyNarrowed),
  };
}

export default {
  sanitizeWorkerPayload,
  filterWorkerFn,
  createListWorker,
  createGlobalFilterWorker,
  extractColumnOptions,
  extractAdvFilterOptions,
  getDetailMatchKey,
  filterDetailsByAdvFilter,
  filterDetailsForItem,
  computeDetailTotalsForItems,
};
