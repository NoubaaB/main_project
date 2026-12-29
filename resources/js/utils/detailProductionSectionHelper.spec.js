import { describe, it, expect } from 'vitest';
import {
  isPackageDetailProductionCategory,
  getVisibleDetailProductionSectionCategories,
  getAddableDetailProductionCategories,
} from './detailProductionSectionHelper.js';

const freezingCategories = [
  {
    id: 1,
    production_category_id: 1,
    name_en: 'Frozen Fish Output',
    name_fr: 'Poisson Congelé Produit',
    article_type: 'FishType',
  },
  {
    id: 3,
    production_category_id: 1,
    name_en: 'Package Consumed',
    name_fr: 'Emballage Consommé',
    name_es: 'Embalaje Consumido',
    article_type: 'PackageType',
  },
];

const mixedCategories = [
  { id: 1, name_en: 'Frozen Fish Output', article_type: 'FishType' },
  { id: 2, name_en: 'Guano Output', article_type: 'GuanoType' },
  { id: 3, name_en: 'Package Consumed', name_fr: 'Emballage Consommé', article_type: 'PackageType' },
  { id: 4, name_en: 'Manual Notes', article_type: 'text' },
  { id: 5, name_en: 'Legacy Packaging', article_type: ' packagetype ' },
  { id: 6, name_en: 'Upper Packaging', article_type: 'PACKAGETYPE' },
];

describe('isPackageDetailProductionCategory', () => {
  it('detects PackageType case-insensitively and ignores surrounding whitespace', () => {
    expect(isPackageDetailProductionCategory({ article_type: 'PackageType' })).toBe(true);
    expect(isPackageDetailProductionCategory({ article_type: 'packagetype' })).toBe(true);
    expect(isPackageDetailProductionCategory({ article_type: '  PACKAGETYPE  ' })).toBe(true);
    expect(isPackageDetailProductionCategory({ article_type: 'packageType' })).toBe(true);
  });

  it('returns false for FishType, GuanoType, text, and missing/nullish inputs', () => {
    expect(isPackageDetailProductionCategory({ article_type: 'FishType' })).toBe(false);
    expect(isPackageDetailProductionCategory({ article_type: 'GuanoType' })).toBe(false);
    expect(isPackageDetailProductionCategory({ article_type: 'text' })).toBe(false);
    expect(isPackageDetailProductionCategory({ article_type: '' })).toBe(false);
    expect(isPackageDetailProductionCategory({})).toBe(false);
    expect(isPackageDetailProductionCategory(null)).toBe(false);
    expect(isPackageDetailProductionCategory(undefined)).toBe(false);
  });
});

describe('getVisibleDetailProductionSectionCategories', () => {
  it('excludes PackageType (Package Consumed / Emballage Consommé) when existingDetails is empty', () => {
    const visible = getVisibleDetailProductionSectionCategories(freezingCategories, []);
    expect(visible.map((c) => c.id)).toEqual([1]);
    expect(visible[0].name_en).toBe('Frozen Fish Output');
  });

  it('excludes case-insensitive PackageType variants and keeps FishType, GuanoType, and text intact', () => {
    const visible = getVisibleDetailProductionSectionCategories(mixedCategories);
    expect(visible.map((c) => c.id)).toEqual([1, 2, 4]);
    expect(visible.map((c) => c.article_type)).toEqual(['FishType', 'GuanoType', 'text']);
  });

  it('preserves a PackageType category ONLY when existingDetails already contains rows referencing its id', () => {
    const existingDetails = [
      { id: 101, detail_production_category_id: 1, weight: 500 },
      { id: 102, detail_production_category_id: '3', weight: 10 },
    ];
    const visible = getVisibleDetailProductionSectionCategories(mixedCategories, existingDetails);
    expect(visible.map((c) => c.id)).toEqual([1, 2, 3, 4]);
    // Other PackageType categories (5, 6) without existing rows remain excluded
    expect(visible.some((c) => c.id === 5)).toBe(false);
    expect(visible.some((c) => c.id === 6)).toBe(false);
  });

  it('returns an empty array safely when allCategories is not an array or empty', () => {
    expect(getVisibleDetailProductionSectionCategories(null, [])).toEqual([]);
    expect(getVisibleDetailProductionSectionCategories(undefined)).toEqual([]);
    expect(getVisibleDetailProductionSectionCategories([])).toEqual([]);
  });
});

describe('getAddableDetailProductionCategories', () => {
  it('never offers PackageType categories in addable menus even when no sections are active', () => {
    const addable = getAddableDetailProductionCategories(freezingCategories, []);
    expect(addable.map((c) => c.id)).toEqual([1]);
  });

  it('excludes both active sections and all PackageType variants (case-insensitive)', () => {
    const addable = getAddableDetailProductionCategories(mixedCategories, [1, '4']);
    expect(addable.map((c) => c.id)).toEqual([2]);
    expect(addable[0].article_type).toBe('GuanoType');
  });

  it('still excludes PackageType even if it is not in activeSectionIds (e.g. historical category closed)', () => {
    const addable = getAddableDetailProductionCategories(freezingCategories, [1]);
    expect(addable).toEqual([]);
  });

  it('handles non-array inputs safely', () => {
    expect(getAddableDetailProductionCategories(null, [1])).toEqual([]);
    expect(getAddableDetailProductionCategories(mixedCategories, null).map((c) => c.id)).toEqual([1, 2, 4]);
  });
});
