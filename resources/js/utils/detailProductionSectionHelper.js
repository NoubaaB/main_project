/**
 * Pure helpers for filtering DetailProductionCategory sections in
 * AddProduction / EditProduction (`DetailProductions.vue`).
 *
 * Package consumption is managed by the dedicated `DetailProductionPackages`
 * flow (`enable_detail_package`), so `PackageType` detail production
 * categories (e.g. "+ Package Consumed" / "+ Emballage Consommé") must never
 * appear as addable section chips, while historical productions that already
 * contain saved `detail_productions` rows for a `PackageType` category still
 * render safely on `EditProduction`.
 */

/**
 * Returns true if the given detail production category represents a
 * PackageType section (case-insensitive, trimmed).
 *
 * @param {object|null|undefined} category
 * @returns {boolean}
 */
export function isPackageDetailProductionCategory(category) {
  return String(category?.article_type || '').trim().toLowerCase() === 'packagetype';
}

/**
 * Returns the categories that should be visible in the section bar / empty
 * state for a production:
 * - All non-`PackageType` categories are always included.
 * - `PackageType` categories are EXCLUDED unless `existingDetails` already
 *   contains at least one detail row referencing `category.id` (preserving
 *   historical records on `EditProduction`).
 *
 * @param {Array<object>} allCategories
 * @param {Array<object>} [existingDetails=[]]
 * @returns {Array<object>}
 */
export function getVisibleDetailProductionSectionCategories(allCategories, existingDetails = []) {
  if (!Array.isArray(allCategories)) return [];

  const existingCategoryIds = new Set(
    (Array.isArray(existingDetails) ? existingDetails : [])
      .map((d) => d?.detail_production_category_id)
      .filter((id) => id != null && id !== '')
      .map((id) => Number(id))
      .filter((id) => Number.isFinite(id))
  );

  return allCategories.filter((cat) => {
    if (!cat) return false;
    if (!isPackageDetailProductionCategory(cat)) return true;
    if (cat.id == null || cat.id === '') return false;
    const catId = Number(cat.id);
    return Number.isFinite(catId) && existingCategoryIds.has(catId);
  });
}

/**
 * Returns the categories that can be newly added via the `+ Add Section`
 * dropdown / menus:
 * - Always excludes `PackageType` categories (never addable as new sections).
 * - Excludes categories already present in `activeSectionIds`.
 *
 * @param {Array<object>} allCategories
 * @param {Array<number|string>} [activeSectionIds=[]]
 * @returns {Array<object>}
 */
export function getAddableDetailProductionCategories(allCategories, activeSectionIds = []) {
  if (!Array.isArray(allCategories)) return [];

  const activeSet = new Set(
    (Array.isArray(activeSectionIds) ? activeSectionIds : [])
      .filter((id) => id != null && id !== '')
      .map((id) => Number(id))
      .filter((id) => Number.isFinite(id))
  );

  return allCategories.filter((cat) => {
    if (!cat) return false;
    if (isPackageDetailProductionCategory(cat)) return false;
    if (cat.id == null || cat.id === '') return true;
    return !activeSet.has(Number(cat.id));
  });
}
