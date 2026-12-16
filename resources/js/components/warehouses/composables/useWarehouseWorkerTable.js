import { ref, reactive, shallowRef, computed, watch, unref } from 'vue';
import { useWebWorkerFn } from '@vueuse/core';

/**
 * Pure, 100% self-contained Web Worker pipeline for flat table filtering,
 * cascading facet computation, multi-column sorting, and off-thread numeric totals.
 *
 * IMPORTANT: Must contain ZERO outer-scope references or imports so `@vueuse/core`
 * `useWebWorkerFn` can serialize `fn.toString()` cleanly into a Blob Web Worker.
 *
 * @param {Object} payload
 * @returns {Object}
 */
export function workerTablePipeline(payload) {
  const data = payload && typeof payload === 'object' ? payload : {};
  const rows = Array.isArray(data.rows) ? data.rows : [];
  const filterKeys = Array.isArray(data.filterKeys) ? data.filterKeys : [];
  const searchKeys = Array.isArray(data.searchKeys) ? data.searchKeys : [];
  const numKeys = Array.isArray(data.numKeys) ? data.numKeys : [];
  const searchQuery = typeof data.searchQuery === 'string' ? data.searchQuery.trim().toLowerCase() : '';
  const colFilters = data.colFilters && typeof data.colFilters === 'object' ? data.colFilters : {};
  const colSorts = Array.isArray(data.colSorts) ? data.colSorts : [];

  // Step 1: Global search across r.s (with fallback to r.f[searchKeys] if r.s omitted)
  let searchMatched;
  if (!searchQuery) {
    searchMatched = rows;
  } else {
    searchMatched = [];
    for (let i = 0; i < rows.length; i++) {
      const r = rows[i];
      if (!r) continue;
      let matched = false;
      if (Array.isArray(r.s)) {
        for (let j = 0; j < r.s.length; j++) {
          const val = r.s[j];
          if (val != null && String(val).toLowerCase().indexOf(searchQuery) !== -1) {
            matched = true;
            break;
          }
        }
      } else if (r.f && searchKeys.length > 0) {
        for (let j = 0; j < searchKeys.length; j++) {
          const sk = searchKeys[j];
          const val = r.f[sk];
          if (val != null && val !== '-' && String(val).toLowerCase().indexOf(searchQuery) !== -1) {
            matched = true;
            break;
          }
        }
      }
      if (matched) {
        searchMatched.push(r);
      }
    }
  }

  // Normalize active column filters into lookup Sets
  const activeFilterKeys = [];
  const activeFilterSets = {};
  const rawFilterKeys = Object.keys(colFilters);
  for (let i = 0; i < rawFilterKeys.length; i++) {
    const k = rawFilterKeys[i];
    const arr = colFilters[k];
    if (Array.isArray(arr) && arr.length > 0) {
      activeFilterKeys.push(k);
      const set = new Set();
      for (let j = 0; j < arr.length; j++) {
        set.add(String(arr[j]));
      }
      activeFilterSets[k] = set;
    }
  }

  // Step 2: Cascading facet options & counts per key in filterKeys
  // For each key, apply ONLY active filters from OTHER columns (otherKey !== key).
  const optionsByCol = {};
  const countsByCol = {};
  for (let fkIdx = 0; fkIdx < filterKeys.length; fkIdx++) {
    const key = filterKeys[fkIdx];
    const countMap = {};

    for (let i = 0; i < searchMatched.length; i++) {
      const r = searchMatched[i];
      if (!r) continue;
      let passOther = true;
      for (let akIdx = 0; akIdx < activeFilterKeys.length; akIdx++) {
        const otherKey = activeFilterKeys[akIdx];
        if (otherKey === key) continue;
        const cellVal = r.f && r.f[otherKey] != null ? String(r.f[otherKey]) : '';
        if (!activeFilterSets[otherKey].has(cellVal)) {
          passOther = false;
          break;
        }
      }
      if (!passOther) continue;

      const val = r.f && r.f[key] != null ? String(r.f[key]) : '';
      if (val !== '') {
        countMap[val] = (countMap[val] || 0) + 1;
      }
    }

    const sortedOpts = Object.keys(countMap).sort(function (a, b) {
      return a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true });
    });
    optionsByCol[key] = sortedOpts;
    countsByCol[key] = countMap;
  }

  // Step 3: Filter search-matched rows by ALL active colFilters
  let filtered;
  if (activeFilterKeys.length === 0) {
    filtered = searchMatched.slice();
  } else {
    filtered = [];
    for (let i = 0; i < searchMatched.length; i++) {
      const r = searchMatched[i];
      if (!r) continue;
      let passAll = true;
      for (let akIdx = 0; akIdx < activeFilterKeys.length; akIdx++) {
        const k = activeFilterKeys[akIdx];
        const cellVal = r.f && r.f[k] != null ? String(r.f[k]) : '';
        if (!activeFilterSets[k].has(cellVal)) {
          passAll = false;
          break;
        }
      }
      if (passAll) {
        filtered.push(r);
      }
    }
  }

  // Step 4: Multi-column sorting
  if (colSorts.length > 0 && filtered.length > 1) {
    filtered.sort(function (a, b) {
      for (let sIdx = 0; sIdx < colSorts.length; sIdx++) {
        const s = colSorts[sIdx];
        if (!s || !s.key) continue;
        const key = s.key;
        const desc = s.dir === 'desc';

        if (s.numeric) {
          const na = a.n && typeof a.n[key] === 'number' && isFinite(a.n[key]) ? a.n[key] : 0;
          const nb = b.n && typeof b.n[key] === 'number' && isFinite(b.n[key]) ? b.n[key] : 0;
          if (na !== nb) {
            return desc ? nb - na : na - nb;
          }
        } else {
          const sa = a.f && a.f[key] != null ? String(a.f[key]) : '';
          const sb = b.f && b.f[key] != null ? String(b.f[key]) : '';
          const cmp = sa.localeCompare(sb, undefined, { sensitivity: 'base', numeric: true });
          if (cmp !== 0) {
            return desc ? -cmp : cmp;
          }
        }
      }
      return (a.__idx || 0) - (b.__idx || 0);
    });
  }

  // Step 5: Compute numeric totals across filtered rows
  const totals = {};
  for (let kIdx = 0; kIdx < numKeys.length; kIdx++) {
    totals[numKeys[kIdx]] = 0;
  }
  for (let i = 0; i < filtered.length; i++) {
    const r = filtered[i];
    if (!r || !r.n) continue;
    for (let kIdx = 0; kIdx < numKeys.length; kIdx++) {
      const k = numKeys[kIdx];
      const v = r.n[k];
      if (typeof v === 'number' && isFinite(v)) {
        totals[k] += v;
      }
    }
  }

  const indices = new Array(filtered.length);
  for (let i = 0; i < filtered.length; i++) {
    indices[i] = filtered[i].__idx;
  }

  return {
    indices: indices,
    optionsByCol: optionsByCol,
    countsByCol: countsByCol,
    totals: totals,
    filteredCount: filtered.length,
    totalCount: rows.length,
  };
}

/**
 * Pure, 100% self-contained Web Worker pipeline for 2-tier (Group -> Articles)
 * hierarchical filtering, cascading facets, multi-column sorting, and totals.
 *
 * IMPORTANT: Must contain ZERO outer-scope references or imports so `@vueuse/core`
 * `useWebWorkerFn` can serialize `fn.toString()` cleanly into a Blob Web Worker.
 *
 * @param {Object} payload
 * @returns {Object}
 */
export function workerHierarchyPipeline(payload) {
  const data = payload && typeof payload === 'object' ? payload : {};
  const groups = Array.isArray(data.groups) ? data.groups : [];
  const groupFilterKeys = Array.isArray(data.groupFilterKeys) ? data.groupFilterKeys : [];
  const articleFilterKeys = Array.isArray(data.articleFilterKeys) ? data.articleFilterKeys : [];
  const groupNumKeys = Array.isArray(data.groupNumKeys) ? data.groupNumKeys : [];
  const articleNumKeys = Array.isArray(data.articleNumKeys) ? data.articleNumKeys : [];
  const searchQuery = typeof data.searchQuery === 'string' ? data.searchQuery.trim().toLowerCase() : '';
  const groupColFilters = data.groupColFilters && typeof data.groupColFilters === 'object' ? data.groupColFilters : {};
  const groupColSorts = Array.isArray(data.groupColSorts) ? data.groupColSorts : [];
  const articleColFilters = data.articleColFilters && typeof data.articleColFilters === 'object' ? data.articleColFilters : {};
  const articleColSorts = Array.isArray(data.articleColSorts) ? data.articleColSorts : [];

  // Normalize active group filters
  const activeGroupFilterKeys = [];
  const activeGroupFilterSets = {};
  const rawGroupKeys = Object.keys(groupColFilters);
  for (let i = 0; i < rawGroupKeys.length; i++) {
    const k = rawGroupKeys[i];
    const arr = groupColFilters[k];
    if (Array.isArray(arr) && arr.length > 0) {
      activeGroupFilterKeys.push(k);
      const set = new Set();
      for (let j = 0; j < arr.length; j++) {
        set.add(String(arr[j]));
      }
      activeGroupFilterSets[k] = set;
    }
  }

  // Normalize active article filters
  const activeArticleFilterKeys = [];
  const activeArticleFilterSets = {};
  const rawArticleKeys = Object.keys(articleColFilters);
  for (let i = 0; i < rawArticleKeys.length; i++) {
    const k = rawArticleKeys[i];
    const arr = articleColFilters[k];
    if (Array.isArray(arr) && arr.length > 0) {
      activeArticleFilterKeys.push(k);
      const set = new Set();
      for (let j = 0; j < arr.length; j++) {
        set.add(String(arr[j]));
      }
      activeArticleFilterSets[k] = set;
    }
  }
  const hasArticleFilters = activeArticleFilterKeys.length > 0;

  // Step 1: Evaluate search match per group and per article
  const preparedGroups = [];
  for (let gi = 0; gi < groups.length; gi++) {
    const g = groups[gi];
    if (!g) continue;
    const rawArticles = Array.isArray(g.articles) ? g.articles : [];

    let groupSelfSearchMatch = !searchQuery;
    if (searchQuery && Array.isArray(g.s)) {
      for (let j = 0; j < g.s.length; j++) {
        const val = g.s[j];
        if (val != null && String(val).toLowerCase().indexOf(searchQuery) !== -1) {
          groupSelfSearchMatch = true;
          break;
        }
      }
    }

    let searchMatchedArticles;
    if (!searchQuery || groupSelfSearchMatch) {
      // If no search OR group itself matches searchQuery, keep all its articles for further filtering
      searchMatchedArticles = rawArticles;
    } else {
      searchMatchedArticles = [];
      for (let ai = 0; ai < rawArticles.length; ai++) {
        const a = rawArticles[ai];
        if (!a) continue;
        let aMatch = false;
        if (Array.isArray(a.s)) {
          for (let j = 0; j < a.s.length; j++) {
            const val = a.s[j];
            if (val != null && String(val).toLowerCase().indexOf(searchQuery) !== -1) {
              aMatch = true;
              break;
            }
          }
        }
        if (aMatch) {
          searchMatchedArticles.push(a);
        }
      }
    }

    // Articles surviving BOTH search and ALL active articleColFilters
    let fullyFilteredArticles;
    if (!hasArticleFilters) {
      fullyFilteredArticles = searchMatchedArticles.slice();
    } else {
      fullyFilteredArticles = [];
      for (let ai = 0; ai < searchMatchedArticles.length; ai++) {
        const a = searchMatchedArticles[ai];
        if (!a) continue;
        let passAllA = true;
        for (let ak = 0; ak < activeArticleFilterKeys.length; ak++) {
          const k = activeArticleFilterKeys[ak];
          const cellVal = a.f && a.f[k] != null ? String(a.f[k]) : '';
          if (!activeArticleFilterSets[k].has(cellVal)) {
            passAllA = false;
            break;
          }
        }
        if (passAllA) {
          fullyFilteredArticles.push(a);
        }
      }
    }

    const passesSearchGate = groupSelfSearchMatch || searchMatchedArticles.length > 0;
    const passesSearchAndArticleFilters = hasArticleFilters
      ? fullyFilteredArticles.length > 0
      : passesSearchGate;

    preparedGroups.push({
      group: g,
      passesSearchGate: passesSearchGate,
      passesSearchAndArticleFilters: passesSearchAndArticleFilters,
      searchMatchedArticles: searchMatchedArticles,
      fullyFilteredArticles: fullyFilteredArticles,
    });
  }

  // Step 2a: Tier 1 cascading facet options & counts
  const groupOptionsByCol = {};
  const groupCountsByCol = {};
  for (let fkIdx = 0; fkIdx < groupFilterKeys.length; fkIdx++) {
    const key = groupFilterKeys[fkIdx];
    const countMap = {};

    for (let i = 0; i < preparedGroups.length; i++) {
      const pg = preparedGroups[i];
      if (!pg.passesSearchAndArticleFilters) continue;
      const g = pg.group;

      let passOtherG = true;
      for (let gkIdx = 0; gkIdx < activeGroupFilterKeys.length; gkIdx++) {
        const otherKey = activeGroupFilterKeys[gkIdx];
        if (otherKey === key) continue;
        const cellVal = g.f && g.f[otherKey] != null ? String(g.f[otherKey]) : '';
        if (!activeGroupFilterSets[otherKey].has(cellVal)) {
          passOtherG = false;
          break;
        }
      }
      if (!passOtherG) continue;

      const val = g.f && g.f[key] != null ? String(g.f[key]) : '';
      if (val !== '') {
        countMap[val] = (countMap[val] || 0) + 1;
      }
    }

    groupOptionsByCol[key] = Object.keys(countMap).sort(function (a, b) {
      return a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true });
    });
    groupCountsByCol[key] = countMap;
  }

  // Step 2b: Tier 2 cascading facet options & counts
  // Computed across searchMatchedArticles of groups passing ALL active groupColFilters + search gate,
  // filtered by OTHER active articleColFilters (otherKey !== key).
  const articleOptionsByCol = {};
  const articleCountsByCol = {};
  for (let fkIdx = 0; fkIdx < articleFilterKeys.length; fkIdx++) {
    const key = articleFilterKeys[fkIdx];
    const countMap = {};

    for (let i = 0; i < preparedGroups.length; i++) {
      const pg = preparedGroups[i];
      if (!pg.passesSearchGate) continue;
      const g = pg.group;

      let passAllG = true;
      for (let gkIdx = 0; gkIdx < activeGroupFilterKeys.length; gkIdx++) {
        const gk = activeGroupFilterKeys[gkIdx];
        const cellVal = g.f && g.f[gk] != null ? String(g.f[gk]) : '';
        if (!activeGroupFilterSets[gk].has(cellVal)) {
          passAllG = false;
          break;
        }
      }
      if (!passAllG) continue;

      const articles = pg.searchMatchedArticles;
      for (let ai = 0; ai < articles.length; ai++) {
        const a = articles[ai];
        if (!a) continue;

        let passOtherA = true;
        for (let akIdx = 0; akIdx < activeArticleFilterKeys.length; akIdx++) {
          const otherKey = activeArticleFilterKeys[akIdx];
          if (otherKey === key) continue;
          const cellVal = a.f && a.f[otherKey] != null ? String(a.f[otherKey]) : '';
          if (!activeArticleFilterSets[otherKey].has(cellVal)) {
            passOtherA = false;
            break;
          }
        }
        if (!passOtherA) continue;

        const val = a.f && a.f[key] != null ? String(a.f[key]) : '';
        if (val !== '') {
          countMap[val] = (countMap[val] || 0) + 1;
        }
      }
    }

    articleOptionsByCol[key] = Object.keys(countMap).sort(function (a, b) {
      return a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true });
    });
    articleCountsByCol[key] = countMap;
  }

  // Step 3: Filter groups by ALL active groupColFilters & search+article gate
  const kept = [];
  for (let i = 0; i < preparedGroups.length; i++) {
    const pg = preparedGroups[i];
    if (!pg.passesSearchAndArticleFilters) continue;
    const g = pg.group;

    let passAllG = true;
    for (let gkIdx = 0; gkIdx < activeGroupFilterKeys.length; gkIdx++) {
      const gk = activeGroupFilterKeys[gkIdx];
      const cellVal = g.f && g.f[gk] != null ? String(g.f[gk]) : '';
      if (!activeGroupFilterSets[gk].has(cellVal)) {
        passAllG = false;
        break;
      }
    }
    if (!passAllG) continue;

    // Step 4a: Sort surviving articles inside this group
    const sortedArticles = pg.fullyFilteredArticles.slice();
    if (articleColSorts.length > 0 && sortedArticles.length > 1) {
      sortedArticles.sort(function (a, b) {
        for (let sIdx = 0; sIdx < articleColSorts.length; sIdx++) {
          const s = articleColSorts[sIdx];
          if (!s || !s.key) continue;
          const key = s.key;
          const desc = s.dir === 'desc';

          if (s.numeric) {
            const na = a.n && typeof a.n[key] === 'number' && isFinite(a.n[key]) ? a.n[key] : 0;
            const nb = b.n && typeof b.n[key] === 'number' && isFinite(b.n[key]) ? b.n[key] : 0;
            if (na !== nb) {
              return desc ? nb - na : na - nb;
            }
          } else {
            const sa = a.f && a.f[key] != null ? String(a.f[key]) : '';
            const sb = b.f && b.f[key] != null ? String(b.f[key]) : '';
            const cmp = sa.localeCompare(sb, undefined, { sensitivity: 'base', numeric: true });
            if (cmp !== 0) {
              return desc ? -cmp : cmp;
            }
          }
        }
        return (a.__idx || 0) - (b.__idx || 0);
      });
    }

    kept.push({
      group: g,
      articles: sortedArticles,
    });
  }

  // Step 4b: Sort kept groups by groupColSorts
  if (groupColSorts.length > 0 && kept.length > 1) {
    kept.sort(function (ka, kb) {
      const a = ka.group;
      const b = kb.group;
      for (let sIdx = 0; sIdx < groupColSorts.length; sIdx++) {
        const s = groupColSorts[sIdx];
        if (!s || !s.key) continue;
        const key = s.key;
        const desc = s.dir === 'desc';

        if (s.numeric) {
          const na = a.n && typeof a.n[key] === 'number' && isFinite(a.n[key]) ? a.n[key] : 0;
          const nb = b.n && typeof b.n[key] === 'number' && isFinite(b.n[key]) ? b.n[key] : 0;
          if (na !== nb) {
            return desc ? nb - na : na - nb;
          }
        } else {
          const sa = a.f && a.f[key] != null ? String(a.f[key]) : '';
          const sb = b.f && b.f[key] != null ? String(b.f[key]) : '';
          const cmp = sa.localeCompare(sb, undefined, { sensitivity: 'base', numeric: true });
          if (cmp !== 0) {
            return desc ? -cmp : cmp;
          }
        }
      }
      return (a.__idx || 0) - (b.__idx || 0);
    });
  }

  // Step 5: Compute off-thread totals & build matchedGroups
  const groupSums = {};
  for (let kIdx = 0; kIdx < groupNumKeys.length; kIdx++) {
    groupSums[groupNumKeys[kIdx]] = 0;
  }
  const articleSums = {};
  for (let kIdx = 0; kIdx < articleNumKeys.length; kIdx++) {
    articleSums[articleNumKeys[kIdx]] = 0;
  }

  let totalArticleCount = 0;
  const matchedGroups = new Array(kept.length);

  for (let i = 0; i < kept.length; i++) {
    const item = kept[i];
    const g = item.group;
    const arts = item.articles;

    if (g.n) {
      for (let kIdx = 0; kIdx < groupNumKeys.length; kIdx++) {
        const k = groupNumKeys[kIdx];
        const v = g.n[k];
        if (typeof v === 'number' && isFinite(v)) {
          groupSums[k] += v;
        }
      }
    }

    const articleIndices = new Array(arts.length);
    for (let ai = 0; ai < arts.length; ai++) {
      const a = arts[ai];
      articleIndices[ai] = a.__idx;
      totalArticleCount++;
      if (a.n) {
        for (let kIdx = 0; kIdx < articleNumKeys.length; kIdx++) {
          const k = articleNumKeys[kIdx];
          const v = a.n[k];
          if (typeof v === 'number' && isFinite(v)) {
            articleSums[k] += v;
          }
        }
      }
    }

    matchedGroups[i] = {
      __idx: g.__idx,
      articleIndices: articleIndices,
    };
  }

  const totals = {
    groups: groupSums,
    articles: articleSums,
    groupCount: kept.length,
    articleCount: totalArticleCount,
  };
  for (let kIdx = 0; kIdx < groupNumKeys.length; kIdx++) {
    const k = groupNumKeys[kIdx];
    totals[k] = groupSums[k];
  }
  for (let kIdx = 0; kIdx < articleNumKeys.length; kIdx++) {
    const k = articleNumKeys[kIdx];
    if (totals[k] === undefined || hasArticleFilters || searchQuery) {
      totals[k] = articleSums[k];
    }
  }

  return {
    matchedGroups: matchedGroups,
    groupOptionsByCol: groupOptionsByCol,
    groupCountsByCol: groupCountsByCol,
    articleOptionsByCol: articleOptionsByCol,
    articleCountsByCol: articleCountsByCol,
    totals: totals,
  };
}

/* -------------------------------------------------------------------------- */
/* Internal Plain Snapshot & Utility Helpers (Main Thread Only)               */
/* -------------------------------------------------------------------------- */

function resolveSource(src) {
  return typeof src === 'function' ? src() : unref(src);
}

function toPlainFilters(filtersObj) {
  const out = {};
  if (!filtersObj || typeof filtersObj !== 'object') return out;
  const keys = Object.keys(filtersObj);
  for (let i = 0; i < keys.length; i++) {
    const k = keys[i];
    const arr = filtersObj[k];
    if (Array.isArray(arr) && arr.length > 0) {
      out[k] = arr.map((v) => String(v));
    }
  }
  return out;
}

function toPlainSorts(sortsArr, colMap = {}) {
  if (!Array.isArray(sortsArr)) return [];
  const out = [];
  for (let i = 0; i < sortsArr.length; i++) {
    const s = sortsArr[i];
    if (!s || !s.key) continue;
    const key = String(s.key);
    out.push({
      key,
      dir: s.dir === 'desc' ? 'desc' : 'asc',
      numeric: s.numeric !== undefined ? Boolean(s.numeric) : Boolean(colMap[key]?.numeric),
    });
  }
  return out;
}

function buildRowSnapshots(rawRows, cols, sumKeys, extraArg) {
  const filterKeys = [];
  const searchKeys = [];
  const numKeySet = new Set(Array.isArray(sumKeys) ? sumKeys.map(String) : []);
  const numericCols = [];

  for (let i = 0; i < cols.length; i++) {
    const c = cols[i];
    if (!c || !c.key) continue;
    if (c.filterable !== false) filterKeys.push(c.key);
    if (c.searchable !== false) searchKeys.push(c.key);
    if (c.numeric) {
      numKeySet.add(c.key);
      numericCols.push(c);
    } else if (numKeySet.has(c.key)) {
      numericCols.push(c);
    }
  }

  const numKeys = Array.from(numKeySet);
  const colByKey = {};
  for (let i = 0; i < cols.length; i++) {
    if (cols[i] && cols[i].key) colByKey[cols[i].key] = cols[i];
  }

  const snapshots = new Array(rawRows.length);
  for (let idx = 0; idx < rawRows.length; idx++) {
    const row = rawRows[idx];
    const f = {};
    const s = [];
    const n = {};

    for (let cIdx = 0; cIdx < cols.length; cIdx++) {
      const col = cols[cIdx];
      if (!col || !col.key) continue;
      const raw = typeof col.valueGetter === 'function'
        ? col.valueGetter(row, extraArg)
        : row?.[col.key];
      const str = raw == null ? '-' : String(raw);
      f[col.key] = str;
      if (col.searchable !== false && str !== '' && str !== '-') {
        s.push(str);
      }
    }

    for (let nkIdx = 0; nkIdx < numKeys.length; nkIdx++) {
      const k = numKeys[nkIdx];
      const col = colByKey[k];
      let numVal;
      if (col && typeof col.numGetter === 'function') {
        numVal = Number(col.numGetter(row, extraArg));
      } else {
        numVal = Number(row?.[k]);
      }
      n[k] = Number.isFinite(numVal) ? numVal : 0;
    }

    snapshots[idx] = { __idx: idx, f, s, n };
  }

  return { snapshots, filterKeys, searchKeys, numKeys };
}

function sanitizeFlatPayload(payload) {
  const p = payload && typeof payload === 'object' ? payload : {};
  const rawRows = Array.isArray(p.rows) ? p.rows : [];
  const filterKeys = Array.isArray(p.filterKeys) ? p.filterKeys.map(String) : [];
  const searchKeys = Array.isArray(p.searchKeys) ? p.searchKeys.map(String) : [];
  const numKeys = Array.isArray(p.numKeys) ? p.numKeys.map(String) : [];

  const rows = rawRows.map((r, idx) => {
    const f = {};
    if (r && r.f && typeof r.f === 'object') {
      const fk = Object.keys(r.f);
      for (let i = 0; i < fk.length; i++) {
        const k = fk[i];
        f[k] = r.f[k] == null ? '' : String(r.f[k]);
      }
    }
    const n = {};
    if (r && r.n && typeof r.n === 'object') {
      const nk = Object.keys(r.n);
      for (let i = 0; i < nk.length; i++) {
        const k = nk[i];
        const v = Number(r.n[k]);
        n[k] = Number.isFinite(v) ? v : 0;
      }
    }
    const s = Array.isArray(r?.s) ? r.s.map((x) => (x == null ? '' : String(x))) : undefined;
    const snap = { __idx: Number.isFinite(Number(r?.__idx)) ? Number(r.__idx) : idx, f, n };
    if (s !== undefined) snap.s = s;
    return snap;
  });

  return {
    rows,
    filterKeys,
    searchKeys,
    numKeys,
    searchQuery: p.searchQuery != null ? String(p.searchQuery) : '',
    colFilters: toPlainFilters(p.colFilters),
    colSorts: toPlainSorts(p.colSorts),
  };
}

function toggleSortList(listRef, key, event, colMap) {
  const col = colMap[key];
  if (col && col.sortable === false) return;
  const isMulti = Boolean(event && (event.shiftKey || event.ctrlKey || event.metaKey));
  const current = Array.isArray(listRef.value) ? listRef.value : [];
  const idx = current.findIndex((s) => s.key === key);
  const numeric = Boolean(col?.numeric);

  if (idx === -1) {
    if (isMulti) {
      listRef.value = [...current, { key, dir: 'asc', numeric }];
    } else {
      listRef.value = [{ key, dir: 'asc', numeric }];
    }
  } else if (current[idx].dir === 'asc') {
    listRef.value = current.map((s, i) => (i === idx ? { ...s, dir: 'desc' } : s));
  } else {
    listRef.value = current.filter((_, i) => i !== idx);
  }
}

/* -------------------------------------------------------------------------- */
/* Shared One-Shot Worker for Options API & Tier 3 Dynamic Maps               */
/* -------------------------------------------------------------------------- */

const workerRuntimeWindow = typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : undefined);
const sharedOneShotWorker = useWebWorkerFn(workerTablePipeline, { window: workerRuntimeWindow });
let oneShotQueue = Promise.resolve();

/**
 * Execute `workerTablePipeline` off-thread via the shared VueUse `useWebWorkerFn`
 * instance, serialized through a lightweight queue to avoid concurrent-worker
 * collisions, with automatic synchronous fallback when `Worker` is unavailable
 * or rejects (e.g., SSR, Node Vitest, CSP).
 *
 * @param {Object} payload
 * @returns {Promise<Object>}
 */
export function runOneShotTableWorker(payload) {
  const plainPayload = sanitizeFlatPayload(payload);

  const task = oneShotQueue.then(async () => {
    if (typeof Worker === 'undefined') {
      return workerTablePipeline(plainPayload);
    }
    try {
      if (sharedOneShotWorker.workerStatus.value === 'RUNNING') {
        sharedOneShotWorker.workerTerminate();
      }
      return await sharedOneShotWorker.workerFn(plainPayload);
    } catch {
      return workerTablePipeline(plainPayload);
    }
  });

  oneShotQueue = task.catch(() => {});
  return task;
}

/* -------------------------------------------------------------------------- */
/* Composable 1: Flat Table Off-Thread Filtering / Sorting / Facets / Totals  */
/* -------------------------------------------------------------------------- */

/**
 * Vue 3 composable for flat data tables powered by VueUse `useWebWorkerFn`.
 *
 * @param {Object} options
 * @param {Array|import('vue').Ref|Function} options.rows
 * @param {Array|import('vue').Ref|Function} options.columns
 * @param {string|import('vue').Ref|Function} [options.searchQuery]
 * @param {Array<string>|import('vue').Ref|Function} [options.sumKeys]
 * @param {Array<Object>} [options.defaultSort]
 */
export function useWarehouseWorkerTable({
  rows,
  columns,
  searchQuery = '',
  sumKeys = [],
  defaultSort = [],
} = {}) {
  const runtimeWindow = typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : undefined);
  const { workerFn, workerStatus, workerTerminate } = useWebWorkerFn(workerTablePipeline, { window: runtimeWindow });

  const filteredRows = shallowRef([]);
  const colFilters = reactive({});
  const colSorts = ref(Array.isArray(defaultSort) ? defaultSort.map((s) => ({ ...s })) : []);
  const filterOptions = ref({});
  const filterCounts = ref({});
  const workerTotals = ref({});
  const running = ref(false);

  const isWorkerBusy = computed(() => running.value || workerStatus.value === 'RUNNING');

  const resolvedRows = computed(() => {
    const val = resolveSource(rows);
    return Array.isArray(val) ? val : [];
  });

  const resolvedColumns = computed(() => {
    const val = resolveSource(columns);
    return Array.isArray(val) ? val : [];
  });

  const resolvedSumKeys = computed(() => {
    const val = resolveSource(sumKeys);
    return Array.isArray(val) ? val : [];
  });

  const columnMap = computed(() => {
    const map = {};
    const cols = resolvedColumns.value;
    for (let i = 0; i < cols.length; i++) {
      if (cols[i] && cols[i].key) {
        map[cols[i].key] = cols[i];
      }
    }
    return map;
  });

  const activeFilterChips = computed(() => {
    const chips = [];
    const map = columnMap.value;
    const keys = Object.keys(colFilters);
    for (let i = 0; i < keys.length; i++) {
      const key = keys[i];
      const vals = colFilters[key];
      if (Array.isArray(vals) && vals.length > 0) {
        chips.push({
          key,
          title: map[key]?.title || key,
          count: vals.length,
          values: [...vals],
        });
      }
    }
    return chips;
  });

  const activeFilterCount = computed(() => {
    let total = 0;
    const chips = activeFilterChips.value;
    for (let i = 0; i < chips.length; i++) {
      total += chips[i].count;
    }
    return total;
  });

  function filterOpts(key) {
    return filterOptions.value[key] || [];
  }

  function filterCountsFor(key) {
    return filterCounts.value[key] || {};
  }

  function toggleSort(key, event) {
    toggleSortList(colSorts, key, event, columnMap.value);
  }

  function getSortDir(key) {
    const s = colSorts.value.find((x) => x.key === key);
    return s ? s.dir : null;
  }

  function getSortIdx(key) {
    const idx = colSorts.value.findIndex((x) => x.key === key);
    return idx >= 0 ? idx + 1 : null;
  }

  function clearFilter(key) {
    delete colFilters[key];
  }

  function clearAllFilters() {
    const keys = Object.keys(colFilters);
    for (let i = 0; i < keys.length; i++) {
      delete colFilters[keys[i]];
    }
  }

  function clearSorts() {
    colSorts.value = [];
  }

  let runSeq = 0;

  function applyResult(res, rawRows) {
    if (!res) return;
    const indices = Array.isArray(res.indices) ? res.indices : [];
    const nextRows = new Array(indices.length);
    for (let i = 0; i < indices.length; i++) {
      nextRows[i] = rawRows[indices[i]];
    }
    filteredRows.value = nextRows.filter((r) => r !== undefined);
    filterOptions.value = res.optionsByCol || {};
    filterCounts.value = res.countsByCol || {};
    workerTotals.value = res.totals || {};
  }

  async function recompute() {
    const seq = ++runSeq;
    running.value = true;

    const rawRows = resolvedRows.value;
    const cols = resolvedColumns.value;
    const sKeys = resolvedSumKeys.value;
    const query = resolveSource(searchQuery);

    const { snapshots, filterKeys, searchKeys, numKeys } = buildRowSnapshots(rawRows, cols, sKeys);
    const plainPayload = {
      rows: snapshots,
      filterKeys,
      searchKeys,
      numKeys,
      searchQuery: query != null ? String(query) : '',
      colFilters: toPlainFilters(colFilters),
      colSorts: toPlainSorts(colSorts.value, columnMap.value),
    };

    let res;
    if (typeof Worker === 'undefined') {
      res = workerTablePipeline(plainPayload);
    } else {
      try {
        if (workerStatus.value === 'RUNNING') {
          workerTerminate();
        }
        res = await workerFn(plainPayload);
      } catch {
        if (seq !== runSeq) return null;
        res = workerTablePipeline(plainPayload);
      }
    }

    if (seq !== runSeq) return null;
    applyResult(res, rawRows);
    running.value = false;
    return res;
  }

  watch(
    [
      () => resolvedRows.value,
      () => resolvedRows.value.length,
      () => resolvedColumns.value,
      () => resolveSource(searchQuery),
      () => resolvedSumKeys.value,
    ],
    () => {
      recompute();
    },
    { immediate: true }
  );

  watch(colFilters, () => recompute(), { deep: true });
  watch(colSorts, () => recompute(), { deep: true });

  return {
    filteredRows,
    colFilters,
    colSorts,
    filterOptions,
    filterCounts,
    filterOpts,
    filterCountsFor,
    workerTotals,
    isWorkerBusy,
    workerStatus,
    activeFilterCount,
    activeFilterChips,
    toggleSort,
    getSortDir,
    getSortIdx,
    clearFilter,
    clearAllFilters,
    clearSorts,
    recompute,
  };
}

/* -------------------------------------------------------------------------- */
/* Composable 2: 2-Tier Hierarchy (Group -> Articles) Off-Thread Worker       */
/* -------------------------------------------------------------------------- */

/**
 * Vue 3 composable for 2-tier (Group -> Articles) hierarchical warehouse tables
 * powered by VueUse `useWebWorkerFn`.
 *
 * @param {Object} options
 * @param {Array|import('vue').Ref|Function} options.groups
 * @param {Array|import('vue').Ref|Function} options.groupColumns
 * @param {Array|import('vue').Ref|Function} options.articleColumns
 * @param {Array<string>|import('vue').Ref|Function} [options.groupSumKeys]
 * @param {Array<string>|import('vue').Ref|Function} [options.articleSumKeys]
 * @param {string|import('vue').Ref|Function} [options.searchQuery]
 */
export function useWarehouseHierarchyWorker({
  groups,
  groupColumns,
  articleColumns,
  groupSumKeys = [],
  articleSumKeys = [],
  searchQuery = '',
} = {}) {
  const runtimeWindow = typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : undefined);
  const { workerFn, workerStatus, workerTerminate } = useWebWorkerFn(workerHierarchyPipeline, { window: runtimeWindow });

  const filteredGroups = shallowRef([]);
  const groupColFilters = reactive({});
  const groupColSorts = ref([]);
  const articleColFilters = reactive({});
  const articleColSorts = ref([]);
  const groupFilterOptions = ref({});
  const groupFilterCounts = ref({});
  const articleFilterOptions = ref({});
  const articleFilterCounts = ref({});
  const workerTotals = ref({ groups: {}, articles: {}, groupCount: 0, articleCount: 0 });
  const running = ref(false);

  const isWorkerBusy = computed(() => running.value || workerStatus.value === 'RUNNING');

  const resolvedGroups = computed(() => {
    const val = resolveSource(groups);
    return Array.isArray(val) ? val : [];
  });

  const resolvedGroupColumns = computed(() => {
    const val = resolveSource(groupColumns);
    return Array.isArray(val) ? val : [];
  });

  const resolvedArticleColumns = computed(() => {
    const val = resolveSource(articleColumns);
    return Array.isArray(val) ? val : [];
  });

  const resolvedGroupSumKeys = computed(() => {
    const val = resolveSource(groupSumKeys);
    return Array.isArray(val) ? val : [];
  });

  const resolvedArticleSumKeys = computed(() => {
    const val = resolveSource(articleSumKeys);
    return Array.isArray(val) ? val : [];
  });

  const groupColumnMap = computed(() => {
    const map = {};
    const cols = resolvedGroupColumns.value;
    for (let i = 0; i < cols.length; i++) {
      if (cols[i] && cols[i].key) map[cols[i].key] = cols[i];
    }
    return map;
  });

  const articleColumnMap = computed(() => {
    const map = {};
    const cols = resolvedArticleColumns.value;
    for (let i = 0; i < cols.length; i++) {
      if (cols[i] && cols[i].key) map[cols[i].key] = cols[i];
    }
    return map;
  });

  const activeFilterChips = computed(() => {
    const chips = [];
    const gMap = groupColumnMap.value;
    const aMap = articleColumnMap.value;

    const gKeys = Object.keys(groupColFilters);
    for (let i = 0; i < gKeys.length; i++) {
      const key = gKeys[i];
      const vals = groupColFilters[key];
      if (Array.isArray(vals) && vals.length > 0) {
        chips.push({
          key,
          tier: 'group',
          chipKey: `group:${key}`,
          title: gMap[key]?.title || key,
          count: vals.length,
          values: [...vals],
        });
      }
    }

    const aKeys = Object.keys(articleColFilters);
    for (let i = 0; i < aKeys.length; i++) {
      const key = aKeys[i];
      const vals = articleColFilters[key];
      if (Array.isArray(vals) && vals.length > 0) {
        chips.push({
          key,
          tier: 'article',
          chipKey: `article:${key}`,
          title: aMap[key]?.title || key,
          count: vals.length,
          values: [...vals],
        });
      }
    }

    return chips;
  });

  const activeFilterCount = computed(() => {
    let total = 0;
    const chips = activeFilterChips.value;
    for (let i = 0; i < chips.length; i++) {
      total += chips[i].count;
    }
    return total;
  });

  function groupFilterOpts(key) {
    return groupFilterOptions.value[key] || [];
  }

  function groupFilterCountsFor(key) {
    return groupFilterCounts.value[key] || {};
  }

  function articleFilterOpts(key) {
    return articleFilterOptions.value[key] || [];
  }

  function articleFilterCountsFor(key) {
    return articleFilterCounts.value[key] || {};
  }

  function toggleGroupSort(key, event) {
    toggleSortList(groupColSorts, key, event, groupColumnMap.value);
  }

  function getGroupSortDir(key) {
    const s = groupColSorts.value.find((x) => x.key === key);
    return s ? s.dir : null;
  }

  function getGroupSortIdx(key) {
    const idx = groupColSorts.value.findIndex((x) => x.key === key);
    return idx >= 0 ? idx + 1 : null;
  }

  function toggleArticleSort(key, event) {
    toggleSortList(articleColSorts, key, event, articleColumnMap.value);
  }

  function getArticleSortDir(key) {
    const s = articleColSorts.value.find((x) => x.key === key);
    return s ? s.dir : null;
  }

  function getArticleSortIdx(key) {
    const idx = articleColSorts.value.findIndex((x) => x.key === key);
    return idx >= 0 ? idx + 1 : null;
  }

  function clearFilter(key, tier) {
    if (tier === 'group') {
      delete groupColFilters[key];
      return;
    }
    if (tier === 'article') {
      delete articleColFilters[key];
      return;
    }
    const str = String(key || '');
    if (str.startsWith('group:')) {
      delete groupColFilters[str.slice(6)];
    } else if (str.startsWith('article:')) {
      delete articleColFilters[str.slice(8)];
    } else {
      delete groupColFilters[str];
      delete articleColFilters[str];
    }
  }

  function clearAllFilters() {
    const gKeys = Object.keys(groupColFilters);
    for (let i = 0; i < gKeys.length; i++) {
      delete groupColFilters[gKeys[i]];
    }
    const aKeys = Object.keys(articleColFilters);
    for (let i = 0; i < aKeys.length; i++) {
      delete articleColFilters[aKeys[i]];
    }
  }

  let runSeq = 0;

  function applyResult(res, rawGroups) {
    if (!res) return;
    const matched = Array.isArray(res.matchedGroups) ? res.matchedGroups : [];
    const nextGroups = [];

    for (let i = 0; i < matched.length; i++) {
      const mg = matched[i];
      const origGroup = rawGroups[mg.__idx];
      if (!origGroup) continue;
      const rawArticles = Array.isArray(origGroup.articles) ? origGroup.articles : [];
      const aIndices = Array.isArray(mg.articleIndices) ? mg.articleIndices : [];
      const nextArticles = [];
      for (let j = 0; j < aIndices.length; j++) {
        const art = rawArticles[aIndices[j]];
        if (art) nextArticles.push(art);
      }
      nextGroups.push({
        ...origGroup,
        articles: nextArticles,
      });
    }

    filteredGroups.value = nextGroups;
    groupFilterOptions.value = res.groupOptionsByCol || {};
    groupFilterCounts.value = res.groupCountsByCol || {};
    articleFilterOptions.value = res.articleOptionsByCol || {};
    articleFilterCounts.value = res.articleCountsByCol || {};
    workerTotals.value = res.totals || { groups: {}, articles: {}, groupCount: 0, articleCount: 0 };
  }

  async function recompute() {
    const seq = ++runSeq;
    running.value = true;

    const rawGroups = resolvedGroups.value;
    const gCols = resolvedGroupColumns.value;
    const aCols = resolvedArticleColumns.value;
    const gSum = resolvedGroupSumKeys.value;
    const aSum = resolvedArticleSumKeys.value;
    const query = resolveSource(searchQuery);

    const groupSnapInfo = buildRowSnapshots(rawGroups, gCols, gSum);

    // Build article filter/num key metadata once and snapshot each group's articles
    const aFilterKeys = [];
    const aNumKeySet = new Set(Array.isArray(aSum) ? aSum.map(String) : []);
    for (let i = 0; i < aCols.length; i++) {
      const c = aCols[i];
      if (!c || !c.key) continue;
      if (c.filterable !== false) aFilterKeys.push(c.key);
      if (c.numeric) aNumKeySet.add(c.key);
    }
    const aNumKeys = Array.from(aNumKeySet);

    const groupSnapshots = new Array(rawGroups.length);
    for (let gi = 0; gi < rawGroups.length; gi++) {
      const g = rawGroups[gi];
      const rawArticles = Array.isArray(g?.articles) ? g.articles : [];
      const { snapshots: artSnaps } = buildRowSnapshots(rawArticles, aCols, aNumKeys, g);
      groupSnapshots[gi] = {
        ...groupSnapInfo.snapshots[gi],
        articles: artSnaps,
      };
    }

    const plainPayload = {
      groups: groupSnapshots,
      groupFilterKeys: groupSnapInfo.filterKeys,
      articleFilterKeys: aFilterKeys,
      groupNumKeys: groupSnapInfo.numKeys,
      articleNumKeys: aNumKeys,
      searchQuery: query != null ? String(query) : '',
      groupColFilters: toPlainFilters(groupColFilters),
      groupColSorts: toPlainSorts(groupColSorts.value, groupColumnMap.value),
      articleColFilters: toPlainFilters(articleColFilters),
      articleColSorts: toPlainSorts(articleColSorts.value, articleColumnMap.value),
    };

    let res;
    if (typeof Worker === 'undefined') {
      res = workerHierarchyPipeline(plainPayload);
    } else {
      try {
        if (workerStatus.value === 'RUNNING') {
          workerTerminate();
        }
        res = await workerFn(plainPayload);
      } catch {
        if (seq !== runSeq) return null;
        res = workerHierarchyPipeline(plainPayload);
      }
    }

    if (seq !== runSeq) return null;
    applyResult(res, rawGroups);
    running.value = false;
    return res;
  }

  watch(
    [
      () => resolvedGroups.value,
      () => resolvedGroups.value.length,
      () => resolvedGroupColumns.value,
      () => resolvedArticleColumns.value,
      () => resolveSource(searchQuery),
      () => resolvedGroupSumKeys.value,
      () => resolvedArticleSumKeys.value,
    ],
    () => {
      recompute();
    },
    { immediate: true }
  );

  watch(groupColFilters, () => recompute(), { deep: true });
  watch(groupColSorts, () => recompute(), { deep: true });
  watch(articleColFilters, () => recompute(), { deep: true });
  watch(articleColSorts, () => recompute(), { deep: true });

  return {
    filteredGroups,
    groupColFilters,
    groupColSorts,
    articleColFilters,
    articleColSorts,
    groupFilterOpts,
    groupFilterCountsFor,
    articleFilterOpts,
    articleFilterCountsFor,
    workerTotals,
    isWorkerBusy,
    workerStatus,
    activeFilterCount,
    activeFilterChips,
    toggleGroupSort,
    getGroupSortDir,
    getGroupSortIdx,
    toggleArticleSort,
    getArticleSortDir,
    getArticleSortIdx,
    clearFilter,
    clearAllFilters,
    recompute,
  };
}
