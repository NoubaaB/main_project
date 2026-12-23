import axios from 'axios';

const _inFlightSingleFetches = new Map();

let _trackerBound = false;
let _reconnectSeq = 0;
let _hasConnectedOnce = false;
let _hadDropAfterConnect = false;
let _currentWsState = 'unknown';

function formatLocalDateYmd(dateObj) {
  if (!(dateObj instanceof Date) || Number.isNaN(dateObj.getTime())) return '';
  const y = dateObj.getFullYear();
  const m = String(dateObj.getMonth() + 1).padStart(2, '0');
  const day = String(dateObj.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function normalizeNonEmptyRecordData(raw) {
  if (!raw || typeof raw !== 'object') return null;
  if (Array.isArray(raw)) {
    return raw.length > 0 ? raw : null;
  }
  return Object.keys(raw).length > 0 ? raw : null;
}

function handleWsStatusEvent(event) {
  const state = event?.detail?.state;
  if (!state) return;
  _currentWsState = state;

  if (state === 'disconnected' || state === 'error') {
    if (_hasConnectedOnce) {
      _hadDropAfterConnect = true;
    }
    return;
  }

  if (state === 'connecting') {
    if (_hasConnectedOnce) {
      _hadDropAfterConnect = true;
    }
    return;
  }

  if (state === 'connected') {
    if (_hasConnectedOnce && _hadDropAfterConnect) {
      _reconnectSeq += 1;
    }
    _hasConnectedOnce = true;
    _hadDropAfterConnect = false;
  }
}

function ensureWsReconnectTracker() {
  if (_trackerBound || typeof window === 'undefined') return;
  _trackerBound = true;

  const pusherState = window.Echo?.connector?.pusher?.connection?.state;
  if (pusherState) {
    _currentWsState = pusherState;
    if (pusherState === 'connected') {
      _hasConnectedOnce = true;
    }
  }

  window.addEventListener('websocket:status', handleWsStatusEvent);
}

/**
 * Convert a Date, ISO datetime string, timestamp, or 'YYYY-MM-DD' string
 * safely to a calendar 'YYYY-MM-DD' string in local time without UTC day shift.
 *
 * @param {Date|string|number|null|undefined} val
 * @returns {string}
 */
export function normalizeYmd(val) {
  if (val === null || val === undefined || val === '') return '';

  if (val instanceof Date) {
    return formatLocalDateYmd(val);
  }

  if (typeof val === 'number' && Number.isFinite(val)) {
    return formatLocalDateYmd(new Date(val));
  }

  if (typeof val === 'object') {
    if (typeof val.toDate === 'function') {
      return formatLocalDateYmd(val.toDate());
    }
    if (typeof val.format === 'function') {
      const formatted = String(val.format('YYYY-MM-DD') || '').trim();
      if (/^\d{4}-\d{2}-\d{2}$/.test(formatted)) return formatted;
    }
    return '';
  }

  const str = String(val).trim();
  if (!str) return '';

  const prefixMatch = str.match(/^(\d{4}-\d{2}-\d{2})(?:$|[T\s])/);
  if (prefixMatch) {
    return prefixMatch[1];
  }

  const parsed = new Date(str);
  return Number.isNaN(parsed.getTime()) ? '' : formatLocalDateYmd(parsed);
}

/**
 * Check whether `dateVal` falls within `[dateRange[0], dateRange[1] || dateRange[0]]`
 * using inclusive lexicographical 'YYYY-MM-DD' bounds. Also accepts `{ start, end }`.
 *
 * @param {Date|string|number|null|undefined} dateVal
 * @param {Array<Date|string>|{start?: Date|string, end?: Date|string}|null|undefined} dateRange
 * @returns {boolean}
 */
export function isDateInRange(dateVal, dateRange) {
  const ymd = normalizeYmd(dateVal);
  if (!ymd) return false;

  if (!dateRange) return true;

  let rawStart = null;
  let rawEnd = null;
  if (Array.isArray(dateRange)) {
    if (dateRange.length === 0) return true;
    rawStart = dateRange[0];
    rawEnd = dateRange[1] ?? dateRange[0];
  } else if (typeof dateRange === 'object') {
    rawStart = dateRange.start ?? dateRange.date_start ?? null;
    rawEnd = dateRange.end ?? dateRange.date_end ?? rawStart;
  }

  let startYmd = normalizeYmd(rawStart);
  let endYmd = normalizeYmd(rawEnd || rawStart);

  if (!startYmd && !endYmd) return true;
  if (!startYmd) return ymd <= endYmd;
  if (!endYmd) endYmd = startYmd;

  if (startYmd > endYmd) {
    const tmp = startYmd;
    startYmd = endYmd;
    endYmd = tmp;
  }

  return ymd >= startYmd && ymd <= endYmd;
}

/**
 * Normalize a WebSocket `model-changed` or local `mitt` payload into a consistent structure.
 *
 * @param {Object|null|undefined} d
 * @returns {{ model: string, action: string, recordId: number, recordData: Object|null, isBulk: boolean, isBulkSummary: boolean, requiresRefresh: boolean, isLocal: boolean }}
 */
export function extractWsPayload(d) {
  if (!d || typeof d !== 'object') {
    return {
      model: '',
      action: '',
      recordId: 0,
      recordData: null,
      isBulk: true,
      isBulkSummary: false,
      requiresRefresh: false,
      isLocal: false,
    };
  }

  const rawData = d.record_data ?? d.data ?? null;
  const recordData = normalizeNonEmptyRecordData(rawData);
  const rawId = d.record_id ?? d.id ?? recordData?.id ?? 0;
  const parsedId = Number(rawId);
  const recordId = Number.isFinite(parsedId) && parsedId > 0 ? parsedId : 0;
  const action = String(d.action ?? '');
  const actionLower = action.toLowerCase();
  const source = String(recordData?.source ?? d.source ?? '').toLowerCase();
  const isBulkSummary = Boolean(recordData?.is_bulk_summary || d.is_bulk_summary);
  const requiresRefresh = Boolean(
    recordData?.requires_refresh ||
    d.requires_refresh ||
    source === 'ai_data_entry' ||
    source === 'ai_mutation'
  );
  const isBulk =
    actionLower === 'refresh' ||
    actionLower.startsWith('bulk') ||
    isBulkSummary ||
    (!recordId && (!recordData || actionLower !== 'deleted'));

  return {
    model: String(d.model ?? ''),
    action,
    recordId,
    recordData,
    isBulk,
    isBulkSummary,
    requiresRefresh,
    isLocal: Boolean(d._local),
  };
}

/**
 * Surgically patch a date-scoped reactive list in place via `.splice(...)` / `.unshift(...)`.
 *
 * @param {Array<Object>} list
 * @param {Object} d
 * @param {Object} [options]
 * @param {Array<Date|string>|{start?: Date|string, end?: Date|string}|null} [options.dateRange]
 * @param {(record: Object, prev: Object|null) => Object} [options.mapFn]
 * @param {(mapped: Object, prev: Object) => (Object|void)} [options.mergeFieldsFn]
 * @param {(record: Object) => boolean} [options.extraFilterFn]
 * @returns {{ changed: boolean, op: string, record?: Object, needsFullRefresh: boolean, needsSingleFetchId: number|null }}
 */
export function patchDateScopedList(
  list,
  d,
  { dateRange, mapFn, mergeFieldsFn, extraFilterFn } = {}
) {
  if (!Array.isArray(list)) {
    return { changed: false, op: 'invalid_list', needsFullRefresh: false, needsSingleFetchId: null };
  }

  const { action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = extractWsPayload(d);

  if (isBulk || isBulkSummary || (requiresRefresh && !recordId)) {
    return { changed: false, op: 'bulk', needsFullRefresh: true, needsSingleFetchId: null };
  }

  if (action === 'deleted') {
    if (!recordId) {
      return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
    }
    const idx = list.findIndex((x) => Number(x?.id) === recordId);
    if (idx !== -1) {
      list.splice(idx, 1);
      return { changed: true, op: 'deleted', needsFullRefresh: false, needsSingleFetchId: null };
    }
    return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
  }

  if (action === 'created' || action === 'updated') {
    if (!recordData || !recordData.date) {
      return {
        changed: false,
        op: 'missing_payload',
        needsFullRefresh: false,
        needsSingleFetchId: recordId || null,
      };
    }

    const targetId = recordId || Number(recordData.id || 0);
    const idx = targetId ? list.findIndex((x) => Number(x?.id) === targetId) : -1;
    const inRange =
      isDateInRange(recordData.date, dateRange) &&
      (!extraFilterFn || Boolean(extraFilterFn(recordData)));

    if (inRange) {
      const prev = idx !== -1 ? list[idx] : null;
      let mapped = typeof mapFn === 'function' ? mapFn(recordData, prev) : { ...recordData };
      if (typeof mergeFieldsFn === 'function' && prev) {
        const merged = mergeFieldsFn(mapped, prev);
        if (merged && typeof merged === 'object' && merged !== mapped) {
          mapped = merged;
        }
      }

      if (idx !== -1) {
        list.splice(idx, 1, mapped);
      } else {
        list.unshift(mapped);
      }

      const needsSingleFetchId = recordData._ws_details_omitted ? (targetId || null) : null;
      return {
        changed: true,
        op: idx !== -1 ? 'updated' : 'created',
        record: mapped,
        needsFullRefresh: false,
        needsSingleFetchId,
      };
    }

    if (idx !== -1) {
      list.splice(idx, 1);
      return {
        changed: true,
        op: 'removed_out_of_range',
        needsFullRefresh: false,
        needsSingleFetchId: null,
      };
    }

    return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
  }

  return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
}

/**
 * Surgically patch an unscoped management or catalog reactive list in place by numeric ID.
 *
 * @param {Array<Object>} list
 * @param {Object} d
 * @param {Object} [options]
 * @param {(record: Object, prev: Object|null) => Object} [options.mapFn]
 * @param {boolean} [options.prepend=true]
 * @param {(mapped: Object, prev: Object) => (Object|void)} [options.mergeFieldsFn]
 * @returns {{ changed: boolean, op: string, record?: Object, needsFullRefresh: boolean, needsSingleFetchId: number|null }}
 */
export function patchUnscopedList(
  list,
  d,
  { mapFn, prepend = true, mergeFieldsFn } = {}
) {
  if (!Array.isArray(list)) {
    return { changed: false, op: 'invalid_list', needsFullRefresh: false, needsSingleFetchId: null };
  }

  const { action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh } = extractWsPayload(d);

  if (isBulk || isBulkSummary || (requiresRefresh && !recordId)) {
    return { changed: false, op: 'bulk', needsFullRefresh: true, needsSingleFetchId: null };
  }

  if (action === 'deleted') {
    if (!recordId) {
      return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
    }
    const idx = list.findIndex((x) => Number(x?.id) === recordId);
    if (idx !== -1) {
      list.splice(idx, 1);
      return { changed: true, op: 'deleted', needsFullRefresh: false, needsSingleFetchId: null };
    }
    return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
  }

  if (action === 'created' || action === 'updated') {
    if (!recordData || typeof recordData !== 'object' || Array.isArray(recordData)) {
      return {
        changed: false,
        op: 'missing_payload',
        needsFullRefresh: !recordId,
        needsSingleFetchId: recordId || null,
      };
    }

    const targetId = recordId || Number(recordData.id || 0);
    if (!targetId) {
      return {
        changed: false,
        op: 'missing_id',
        needsFullRefresh: true,
        needsSingleFetchId: null,
      };
    }
    const idx = targetId ? list.findIndex((x) => Number(x?.id) === targetId) : -1;
    const prev = idx !== -1 ? list[idx] : null;
    let mapped = typeof mapFn === 'function'
      ? mapFn(recordData, prev)
      : (prev ? { ...prev, ...recordData } : { ...recordData });

    if (typeof mergeFieldsFn === 'function' && prev) {
      const merged = mergeFieldsFn(mapped, prev);
      if (merged && typeof merged === 'object' && merged !== mapped) {
        mapped = merged;
      }
    }

    if (idx !== -1) {
      list.splice(idx, 1, mapped);
    } else if (prepend) {
      list.unshift(mapped);
    } else {
      list.push(mapped);
    }

    const needsSingleFetchId = recordData._ws_details_omitted ? (targetId || null) : null;
    return {
      changed: true,
      op: idx !== -1 ? 'updated' : 'created',
      record: mapped,
      needsFullRefresh: false,
      needsSingleFetchId,
    };
  }

  return { changed: false, op: 'noop', needsFullRefresh: false, needsSingleFetchId: null };
}

function formatTrackingNumbersText(raw) {
  if (Array.isArray(raw)) return raw.filter(Boolean).join(', ');
  if (typeof raw === 'string') {
    const trimmed = raw.trim();
    if (!trimmed) return '';
    if (trimmed.startsWith('[')) {
      try {
        const parsed = JSON.parse(trimmed);
        if (Array.isArray(parsed)) return parsed.filter(Boolean).join(', ');
      } catch (e) { /* use raw */ }
    }
    return trimmed;
  }
  return '';
}

function resolveLinkedIds(recordData, targetIdsField) {
  if (!recordData || typeof recordData !== 'object') return [];
  if (targetIdsField && Array.isArray(recordData[targetIdsField])) {
    return recordData[targetIdsField].map(Number).filter((n) => Number.isFinite(n) && n > 0);
  }
  const relFallbackMap = {
    charge_ids: 'charges',
    shipping_ids: 'shippings',
    production_ids: 'productions',
  };
  const fallbackKey = targetIdsField ? relFallbackMap[targetIdsField] : null;
  if (fallbackKey && Array.isArray(recordData[fallbackKey])) {
    return recordData[fallbackKey].map((r) => Number(r?.id)).filter((n) => Number.isFinite(n) && n > 0);
  }
  return [];
}

/**
 * Surgically patch invoice linkage fields on existing operational rows (Charge / Shipping / Production)
 * when a `SupplierInvoice` or `ClientInvoice` is created, updated, or deleted.
 *
 * @param {Array<Object>} list
 * @param {Object} d
 * @param {Object} [options]
 * @param {string} [options.targetIdsField]
 * @param {string} [options.idKey]
 * @param {string} [options.relKey]
 * @param {string} [options.mappedRelKey]
 * @param {string} [options.isInvoicedKey]
 * @returns {number} Count of rows patched in place
 */
export function patchLinkedInvoiceRefs(
  list,
  d,
  { targetIdsField, idKey, relKey, mappedRelKey, isInvoicedKey } = {}
) {
  if (!Array.isArray(list) || !list.length) return 0;

  const { action, recordId, recordData, isBulk } = extractWsPayload(d);
  if (isBulk) return 0;

  const linkedIds = resolveLinkedIds(recordData, targetIdsField);
  const idsSet = new Set(linkedIds);
  const invoiceId = recordId || Number(recordData?.id || 0);
  let patchedCount = 0;

  if (action === 'deleted') {
    for (let i = 0; i < list.length; i++) {
      const item = list[i];
      if (!item) continue;
      const matchesByIdList = idsSet.size > 0 && idsSet.has(Number(item.id));
      const matchesByFk = Boolean(idKey && invoiceId && Number(item[idKey]) === invoiceId);
      if (!matchesByIdList && !matchesByFk) continue;

      const patched = { ...item };
      if (idKey) patched[idKey] = null;
      if (relKey) patched[relKey] = null;
      if (mappedRelKey) patched[mappedRelKey] = null;
      if (isInvoicedKey) patched[isInvoicedKey] = false;
      list.splice(i, 1, patched);
      patchedCount++;
    }
    return patchedCount;
  }

  if ((action === 'created' || action === 'updated') && idsSet.size > 0) {
    const trackingArr = Array.isArray(recordData?.tracking_numbers)
      ? recordData.tracking_numbers
      : (recordData?.tracking_numbers ? [recordData.tracking_numbers] : []);
    const trackingStr = formatTrackingNumbersText(recordData?.tracking_numbers) || (invoiceId ? `#${invoiceId}` : '');
    const invoiceSummary = recordData
      ? {
          id: invoiceId || recordData.id,
          date: normalizeYmd(recordData.date) || recordData.date || null,
          due_date: normalizeYmd(recordData.due_date) || recordData.due_date || null,
          tracking_numbers: trackingArr,
          type_invoice: recordData.type_invoice || 'local',
          total_price: recordData.total_price,
          total_ttc: recordData.total_ttc,
          settlement_status: recordData.settlement_status || null,
          supplier_id: recordData.supplier_id ?? null,
          client_id: recordData.client_id ?? null,
        }
      : { id: invoiceId };

    for (let i = 0; i < list.length; i++) {
      const item = list[i];
      if (!item || !idsSet.has(Number(item.id))) continue;

      const patched = { ...item };
      if (idKey) patched[idKey] = invoiceId || null;
      if (relKey) patched[relKey] = invoiceSummary;
      if (mappedRelKey) patched[mappedRelKey] = trackingStr || null;
      if (isInvoicedKey) patched[isInvoicedKey] = true;
      list.splice(i, 1, patched);
      patchedCount++;
    }
    return patchedCount;
  }

  return 0;
}

/**
 * Deduplicate concurrent single-record GET requests for the same URL while in flight.
 * Resolves to `response.data` (or `null`).
 *
 * @param {string} url
 * @param {import('axios').AxiosRequestConfig} [config]
 * @returns {Promise<any>}
 */
export function fetchSingleRecordCoalesced(url, config = undefined) {
  if (!url) return Promise.resolve(null);
  const paramSuffix = config?.params ? `::${JSON.stringify(config.params)}` : '';
  const key = `${url}${paramSuffix}`;

  if (_inFlightSingleFetches.has(key)) {
    return _inFlightSingleFetches.get(key);
  }

  const reqPromise = axios
    .get(url, config)
    .then((res) => res?.data ?? null)
    .finally(() => {
      _inFlightSingleFetches.delete(key);
    });

  _inFlightSingleFetches.set(key, reqPromise);
  return reqPromise;
}

/**
 * Ensure the global `websocket:status` reconnect sequence tracker is active
 * and return helper accessors.
 *
 * @returns {{ getSeq: () => number, hasMissedSince: (seq: number|null|undefined) => boolean, isConnected: () => boolean }}
 */
export function useWsReconnectTracker() {
  ensureWsReconnectTracker();
  return {
    getSeq: getWsReconnectSeq,
    hasMissedSince: hasMissedWsSince,
    isConnected: () => _currentWsState === 'connected',
  };
}

/**
 * Return the current WebSocket reconnect sequence number.
 * Increments ONLY when transitioning back to `'connected'` after a drop.
 *
 * @returns {number}
 */
export function getWsReconnectSeq() {
  ensureWsReconnectTracker();
  return _reconnectSeq;
}

/**
 * Return true if at least one WebSocket reconnect occurred since `seq` was recorded
 * (or if `seq` is null/undefined).
 *
 * @param {number|null|undefined} seq
 * @returns {boolean}
 */
export function hasMissedWsSince(seq) {
  ensureWsReconnectTracker();
  if (seq === null || seq === undefined) return true;
  const numSeq = Number(seq);
  if (!Number.isFinite(numSeq)) return true;
  return _reconnectSeq > numSeq;
}
