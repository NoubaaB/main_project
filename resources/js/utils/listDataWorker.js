/**
 * Unified List Data Worker module.
 * Re-exports from @/utils/filter.js as the single source of truth for all filtering, sorting, and metrics aggregation.
 */
import filterModule, {
  sanitizeWorkerPayload,
  createListWorker,
  filterWorkerFn,
  createGlobalFilterWorker,
  extractColumnOptions,
  extractAdvFilterOptions,
  getDetailMatchKey,
  filterDetailsByAdvFilter,
  filterDetailsForItem,
  computeDetailTotalsForItems,
} from './filter.js';

export {
  sanitizeWorkerPayload,
  createListWorker,
  filterWorkerFn,
  filterWorkerFn as filterSortAggregateWorker,
  createGlobalFilterWorker,
  extractColumnOptions,
  extractAdvFilterOptions,
  getDetailMatchKey,
  filterDetailsByAdvFilter,
  filterDetailsForItem,
  computeDetailTotalsForItems,
};

export default filterModule;
