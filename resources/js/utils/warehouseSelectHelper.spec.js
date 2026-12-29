import { describe, it, expect } from 'vitest';
import {
  MERCHANDISE_STOCK_REGIMES,
  STOCK_REGIME_META,
  getStockRegimeOptions,
  getStockRegimeMeta,
  isPackagingWarehouse,
  resolveWarehouseStockRegime,
  normalizeAllowedStockRegimes,
  isWarehouseAllowedByStockRegimes,
  filterWarehousesByAllowedStockRegimes,
  enrichWarehouse,
  buildGroupedWarehouseOptions,
} from './warehouseSelectHelper.js';

const sampleWarehouses = [
  { id: 1, name: 'Chambre Froide A', stock_type: 'company', warehouse_type: 'FishType', is_carton_source: false },
  { id: 2, name: 'Entrepôt Guano', stock_type: 'company', warehouse_type: 'GuanoType', is_carton_source: false },
  { id: 993, name: 'Entrepôt Emballage', stock_type: 'company', warehouse_type: 'PackageType', is_carton_source: true },
  { id: 4, name: 'Carton Source Only', stock_type: 'company', warehouse_type: 'FishType', is_carton_source: true },
  { id: 5, name: 'Package Type Only', stock_type: 'third_party', warehouse_type: 'PackageType', is_carton_source: false },
  { id: 6, name: 'Chambre Client X', stock_type: 'third_party', warehouse_type: 'FishType', client_id: 99, is_carton_source: false },
  { id: '7', name: 'Chambre Fournisseur Y', stock_type: 'partner', warehouse_type: 'FishType', supplier_id: 42, is_carton_source: false },
  { id: 8, name: 'Magasin Pièces MRO', stock_type: 'spare_parts', warehouse_type: null, is_carton_source: false },
  { id: 9, name: 'Spare Parts Misflagged Carton', stock_type: 'spare_parts', warehouse_type: 'PackageType', is_carton_source: true },
];

describe('MERCHANDISE_STOCK_REGIMES, STOCK_REGIME_META, getStockRegimeOptions, getStockRegimeMeta', () => {
  it('exposes the 3 merchandise stock regimes and 4 regime metadata entries with exact icons and colors', () => {
    expect(MERCHANDISE_STOCK_REGIMES).toEqual(['company', 'third_party', 'packaging']);
    expect(STOCK_REGIME_META.company).toEqual({
      value: 'company',
      labelKey: 'company_stock',
      icon: 'mdi-domain',
      color: '#a21ee5',
    });
    expect(STOCK_REGIME_META.third_party).toEqual({
      value: 'third_party',
      labelKey: 'client_partner_stock',
      icon: 'mdi-handshake-outline',
      color: '#00838F',
    });
    expect(STOCK_REGIME_META.packaging).toEqual({
      value: 'packaging',
      labelKey: 'packaging_stock',
      icon: 'mdi-package-variant-closed',
      color: '#546E7A',
    });
    expect(STOCK_REGIME_META.spare_parts).toEqual({
      value: 'spare_parts',
      labelKey: 'spare_parts_stock',
      icon: 'mdi-tools',
      color: '#2563EB',
    });
  });

  it('getStockRegimeOptions returns the 3 merchandise options translated via t', () => {
    const dict = {
      company_stock: 'Company Stock',
      client_partner_stock: 'Client / Partner Stock',
      packaging_stock: 'Packaging Stock',
    };
    const t = (k) => dict[k] || k;
    const options = getStockRegimeOptions(t);
    expect(options).toEqual([
      { value: 'company', title: 'Company Stock', icon: 'mdi-domain', color: '#a21ee5' },
      { value: 'third_party', title: 'Client / Partner Stock', icon: 'mdi-handshake-outline', color: '#00838F' },
      { value: 'packaging', title: 'Packaging Stock', icon: 'mdi-package-variant-closed', color: '#546E7A' },
    ]);
    expect(options.some((o) => o.value === 'spare_parts')).toBe(false);
  });

  it('getStockRegimeMeta returns translated metadata for known regimes and safe fallback for unknown', () => {
    const t = (k) => `t:${k}`;
    expect(getStockRegimeMeta('company', t)).toEqual({
      value: 'company',
      title: 't:company_stock',
      icon: 'mdi-domain',
      color: '#a21ee5',
    });
    expect(getStockRegimeMeta(' THIRD_PARTY ', t)).toEqual({
      value: 'third_party',
      title: 't:client_partner_stock',
      icon: 'mdi-handshake-outline',
      color: '#00838F',
    });
    expect(getStockRegimeMeta('packaging', t)).toEqual({
      value: 'packaging',
      title: 't:packaging_stock',
      icon: 'mdi-package-variant-closed',
      color: '#546E7A',
    });
    expect(getStockRegimeMeta('spare_parts', t)).toEqual({
      value: 'spare_parts',
      title: 't:spare_parts_stock',
      icon: 'mdi-tools',
      color: '#2563EB',
    });
    expect(getStockRegimeMeta('unknown', t)).toEqual({
      value: 'unknown',
      title: 't:unknown',
      icon: 'mdi-warehouse',
      color: '#546E7A',
    });
  });
});

describe('isPackagingWarehouse & resolveWarehouseStockRegime', () => {
  it('identifies packaging warehouses by is_carton_source or PackageType (case-insensitive) while excluding spare_parts', () => {
    expect(isPackagingWarehouse(sampleWarehouses[0])).toBe(false);
    expect(isPackagingWarehouse(sampleWarehouses[1])).toBe(false);
    expect(isPackagingWarehouse(sampleWarehouses[2])).toBe(true); // #993 PackageType + is_carton_source
    expect(isPackagingWarehouse(sampleWarehouses[3])).toBe(true); // is_carton_source only
    expect(isPackagingWarehouse(sampleWarehouses[4])).toBe(true); // PackageType only (even with third_party)
    expect(isPackagingWarehouse({ stock_type: 'company', warehouse_type: '  packagetype  ' })).toBe(true);
    expect(isPackagingWarehouse({ stock_type: 'company', is_carton_source: 1 })).toBe(true);
    expect(isPackagingWarehouse({ stock_type: 'company', is_carton_source: 0, warehouse_type: 'FishType' })).toBe(false);
    expect(isPackagingWarehouse(sampleWarehouses[5])).toBe(false);
    expect(isPackagingWarehouse(sampleWarehouses[7])).toBe(false);
    expect(isPackagingWarehouse(sampleWarehouses[8])).toBe(false); // spare_parts takes precedence
    expect(isPackagingWarehouse(null)).toBe(false);
    expect(isPackagingWarehouse(undefined)).toBe(false);
  });

  it('resolves mutually exclusive stock regimes with strict precedence: spare_parts > packaging > third_party > company', () => {
    expect(resolveWarehouseStockRegime(sampleWarehouses[0])).toBe('company');
    expect(resolveWarehouseStockRegime(sampleWarehouses[1])).toBe('company');
    expect(resolveWarehouseStockRegime(sampleWarehouses[2])).toBe('packaging');
    expect(resolveWarehouseStockRegime(sampleWarehouses[3])).toBe('packaging');
    expect(resolveWarehouseStockRegime(sampleWarehouses[4])).toBe('packaging');
    expect(resolveWarehouseStockRegime(sampleWarehouses[5])).toBe('third_party');
    expect(resolveWarehouseStockRegime(sampleWarehouses[6])).toBe('third_party');
    expect(resolveWarehouseStockRegime(sampleWarehouses[7])).toBe('spare_parts');
    expect(resolveWarehouseStockRegime(sampleWarehouses[8])).toBe('spare_parts');
    expect(resolveWarehouseStockRegime({ id: 50, name: 'Minimal Default' })).toBe('company');
    // Precomputed stock_regime on lot rows without raw warehouse columns
    expect(resolveWarehouseStockRegime({ warehouse_id: 993, stock_regime: 'packaging' })).toBe('packaging');
    expect(resolveWarehouseStockRegime({ warehouse_id: 6, stock_regime: 'third_party' })).toBe('third_party');
  });
});

describe('normalizeAllowedStockRegimes', () => {
  it('returns empty array for null, undefined, empty array, or non-array inputs', () => {
    expect(normalizeAllowedStockRegimes(null)).toEqual([]);
    expect(normalizeAllowedStockRegimes(undefined)).toEqual([]);
    expect(normalizeAllowedStockRegimes([])).toEqual([]);
    expect(normalizeAllowedStockRegimes('company')).toEqual([]);
    expect(normalizeAllowedStockRegimes({})).toEqual([]);
  });

  it('lowercases, trims, deduplicates, and filters strictly to MERCHANDISE_STOCK_REGIMES (stripping spare_parts and invalid values)', () => {
    expect(
      normalizeAllowedStockRegimes(['Company', ' company ', 'THIRD_PARTY', 'spare_parts', 'unknown', null, 42, 'Packaging', 'packaging'])
    ).toEqual(['company', 'third_party', 'packaging']);
    expect(normalizeAllowedStockRegimes(['spare_parts', 'mro', 'invalid'])).toEqual([]);
  });
});

describe('isWarehouseAllowedByStockRegimes', () => {
  it('returns true when allowedStockRegimes is unrestricted (null, undefined, empty, non-array, or contains no valid regimes)', () => {
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[0], null)).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[2], undefined)).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[5], [])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[0], 'not-an-array')).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[0], ['spare_parts'])).toBe(true);
  });

  it('enforces mutual exclusivity between company and packaging regimes', () => {
    // company allows FishType/GuanoType company chambers, excludes #993 packaging & third_party & spare_parts
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[0], ['company'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[1], ['company'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[2], ['company'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[3], ['company'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[5], ['company'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[7], ['company'])).toBe(false);

    // packaging allows ONLY packaging chambers, excludes regular company fish/guano chambers
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[2], ['packaging'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[3], ['packaging'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[4], ['packaging'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[0], ['packaging'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[1], ['packaging'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[5], ['packaging'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[8], ['packaging'])).toBe(false);
  });

  it('allows third_party partner chambers and strictly excludes spare_parts even when all 3 merchandise regimes are allowed', () => {
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[5], ['third_party'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[6], ['third_party'])).toBe(true);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[4], ['third_party'])).toBe(false); // PackageType -> packaging
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[0], ['third_party'])).toBe(false);

    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[7], ['company', 'third_party', 'packaging'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(sampleWarehouses[8], ['company', 'third_party', 'packaging'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(null, ['company'])).toBe(false);
    expect(isWarehouseAllowedByStockRegimes(undefined, ['company'])).toBe(false);
  });
});

describe('filterWarehousesByAllowedStockRegimes', () => {
  it('returns empty array when warehouses input is not an array', () => {
    expect(filterWarehousesByAllowedStockRegimes(null, ['company'])).toEqual([]);
    expect(filterWarehousesByAllowedStockRegimes(undefined, ['company'])).toEqual([]);
    expect(filterWarehousesByAllowedStockRegimes({}, ['company'])).toEqual([]);
  });

  it('returns original warehouses array unfiltered when allowedStockRegimes is null, undefined, or empty', () => {
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, null)).toBe(sampleWarehouses);
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, undefined)).toBe(sampleWarehouses);
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, [])).toBe(sampleWarehouses);
  });

  it('filters strictly by company, third_party, packaging, and combinations while excluding spare_parts', () => {
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company']).map((w) => Number(w.id))).toEqual([1, 2]);
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['packaging']).map((w) => Number(w.id))).toEqual([993, 4, 5]);
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['third_party']).map((w) => Number(w.id))).toEqual([6, 7]);
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['COMPANY', 'packaging']).map((w) => Number(w.id))).toEqual([1, 2, 993, 4, 5]);
    expect(filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company', 'third_party', 'packaging']).map((w) => Number(w.id))).toEqual([1, 2, 993, 4, 5, 6, 7]);
  });

  it('preserves historical preserveWarehouseId outside allowed regimes with _preservedOutsideRegime flag', () => {
    const result = filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company'], {
      preserveWarehouseId: 993,
    });
    expect(result.map((w) => Number(w.id))).toEqual([1, 2, 993]);
    const preserved = result.find((w) => Number(w.id) === 993);
    expect(preserved).toBeDefined();
    expect(preserved._preservedOutsideRegime).toBe(true);
    expect(preserved.name).toBe('Entrepôt Emballage');

    const normal = result.find((w) => Number(w.id) === 1);
    expect(normal._preservedOutsideRegime).toBeUndefined();
  });

  it('supports string preserveWarehouseId and does not duplicate or tag when already inside allowed regimes', () => {
    const preservedRes = filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company'], {
      preserveWarehouseId: '7',
    });
    expect(preservedRes.map((w) => Number(w.id))).toEqual([1, 2, 7]);
    expect(preservedRes.find((w) => Number(w.id) === 7)._preservedOutsideRegime).toBe(true);

    const allowedRes = filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['third_party'], {
      preserveWarehouseId: '7',
    });
    expect(allowedRes.map((w) => Number(w.id))).toEqual([6, 7]);
    expect(allowedRes.find((w) => Number(w.id) === 7)._preservedOutsideRegime).toBeUndefined();
  });

  it('ignores empty or nonexistent preserveWarehouseId gracefully', () => {
    expect(
      filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company'], { preserveWarehouseId: '' }).map((w) => Number(w.id))
    ).toEqual([1, 2]);
    expect(
      filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company'], { preserveWarehouseId: 99999 }).map((w) => Number(w.id))
    ).toEqual([1, 2]);
  });

  it('never mutates the input warehouses array or any warehouse object inside it', () => {
    const frozenInput = sampleWarehouses.map((w) => Object.freeze({ ...w }));
    Object.freeze(frozenInput);

    const result = filterWarehousesByAllowedStockRegimes(frozenInput, ['packaging'], {
      preserveWarehouseId: 1,
    });

    expect(result.map((w) => Number(w.id))).toEqual([993, 4, 5, 1]);
    expect(result[3]._preservedOutsideRegime).toBe(true);
    expect(frozenInput[0]._preservedOutsideRegime).toBeUndefined();
    expect(result[3]).not.toBe(frozenInput[0]);
  });

  it('propagates _preservedOutsideRegime and stockRegime cleanly through enrichWarehouse and buildGroupedWarehouseOptions', () => {
    const filtered = filterWarehousesByAllowedStockRegimes(sampleWarehouses, ['company'], {
      preserveWarehouseId: 993,
    });
    const grouped = buildGroupedWarehouseOptions(filtered);

    const preservedMeta = grouped.byId.get(993);
    const allowedMeta = grouped.byId.get(1);

    expect(preservedMeta).toBeDefined();
    expect(preservedMeta._preservedOutsideRegime).toBe(true);
    expect(preservedMeta.stockRegime).toBe('packaging');
    expect(preservedMeta.warehouse._preservedOutsideRegime).toBe(true);

    expect(allowedMeta).toBeDefined();
    expect(allowedMeta._preservedOutsideRegime).toBe(false);
    expect(allowedMeta.stockRegime).toBe('company');

    const partnerEnriched = enrichWarehouse(sampleWarehouses[5]);
    expect(partnerEnriched.stockRegime).toBe('third_party');
    expect(partnerEnriched._preservedOutsideRegime).toBe(false);

    const spareEnriched = enrichWarehouse(sampleWarehouses[7]);
    expect(spareEnriched.stockRegime).toBe('spare_parts');
    expect(spareEnriched._preservedOutsideRegime).toBe(false);
  });
});
