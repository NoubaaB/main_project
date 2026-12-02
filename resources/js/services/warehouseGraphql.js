import axios from 'axios';

/**
 * Determine whether an error came from an aborted/canceled Axios request.
 * Canceled requests MUST NEVER trigger a REST fallback.
 */
export function isCancelError(error) {
  if (!error) return false;
  if (typeof axios.isCancel === 'function' && axios.isCancel(error)) return true;
  return (
    error.code === 'ERR_CANCELED' ||
    error.name === 'CanceledError' ||
    error.name === 'AbortError' ||
    error.__CANCEL__ === true
  );
}

/**
 * Universal GraphQL Request Handler for /warehouses
 */
export async function graphqlRequest(query, variables = {}, operationName = null, configOrSignal = null) {
  const signal = configOrSignal?.signal ?? (configOrSignal && 'aborted' in configOrSignal ? configOrSignal : undefined);
  try {
    const payload = {
      query,
      variables,
    };
    if (operationName) {
      payload.operationName = operationName;
    }

    const requestConfig = signal ? { signal } : {};
    const response = await axios.post('/api/graphql', payload, requestConfig);

    if (response.data?.errors && response.data.errors.length) {
      const firstError = response.data.errors[0];
      const errorMsg = firstError.message || 'GraphQL Execution Error';
      console.error('[GraphQL Error]:', response.data.errors);
      const err = new Error(errorMsg);
      err.graphQLErrors = response.data.errors;
      throw err;
    }

    return response.data?.data;
  } catch (error) {
    if (isCancelError(error)) {
      throw error;
    }
    console.error('[GraphQL Request Failed]:', error);
    throw error;
  }
}

/**
 * Build uniform GraphQL & REST filter variables for dashboard/stock endpoints.
 */
function buildStockFilterVariables({
  date = null,
  valuation_mode = 'auto',
  stock_regime = 'all',
  stock_type = 'all',
  warehouse_ids = null,
  warehouseIds = null,
  client_id = null,
  supplier_id = null,
  search = '',
} = {}) {
  const rawWh = warehouse_ids ?? warehouseIds;
  const normalizedWhIds = Array.isArray(rawWh) && rawWh.length
    ? rawWh.map(Number).filter(n => Number.isFinite(n) && n > 0)
    : null;

  return {
    date: date || null,
    valuation_mode: valuation_mode || 'auto',
    stock_regime: stock_regime || 'all',
    stock_type: stock_type || 'all',
    warehouse_ids: normalizedWhIds && normalizedWhIds.length ? normalizedWhIds : null,
    client_id: client_id ? Number(client_id) : null,
    supplier_id: supplier_id ? Number(supplier_id) : null,
    search: (search && String(search).trim()) ? String(search).trim() : null,
  };
}

/**
 * 0. Fetch Hierarchical Stock Matrix (Chambers -> Species [-> Optional Lots])
 * Defaults to `include_lots: false` (~40-80KB instead of 2.97MB); pass `include_lots: true` for full exports.
 */
export async function gqlGetHierarchicalStock(options = {}) {
  const signal = options?.signal;
  const includeLots = options?.include_lots !== undefined
    ? Boolean(options.include_lots)
    : (options?.includeLots !== undefined ? Boolean(options.includeLots) : false);
  const vars = {
    ...buildStockFilterVariables(options),
    include_lots: includeLots,
  };

  const lotsSelection = includeLots ? `
            lots {
              id
              date
              storage_age_days
              sejour_days
              age_category
              reception_tracking_number
              supplier_name
              origin_name
              fishery_name
              package_type_name
              package_count
              initial_weight
              remaining_weight
              unit_price
              historical_unit_price
              historical_valuation
              valuation_delta
              configured_wap
              wap_source
              wap_scope
              wap_date_start
              wap_date_end
              total_price
              stock_type
              stock_regime
              client_id
              supplier_id
              supplier_owner_id
              client_name
              partner_name
              has_sejour
              sejour_status
              sejour_daily_rate
              sejour_service_fee
              sejour_weight_unit
              sejour_amount
            }` : '';

  const query = `
    query GetHierarchicalStock(
      $date: String
      $valuation_mode: String
      $stock_regime: String
      $stock_type: String
      $warehouse_ids: [Int]
      $client_id: Int
      $supplier_id: Int
      $search: String
      $include_lots: Boolean
    ) {
      hierarchicalStock(
        date: $date
        valuation_mode: $valuation_mode
        stock_regime: $stock_regime
        stock_type: $stock_type
        warehouse_ids: $warehouse_ids
        client_id: $client_id
        supplier_id: $supplier_id
        search: $search
        include_lots: $include_lots
      ) {
        date
        is_historical
        valuation_mode
        summary {
          total_weight
          total_boxes
          total_valuation
          total_historical_valuation
          historical_valuation
          valuation_delta
          chambers_count
          species_count
          aged_lots_count
          company_chambers_count
          third_party_chambers_count
          company_weight
          third_party_weight
          company_boxes
          third_party_boxes
          company_valuation
          company_historical_valuation
          company_valuation_delta
          third_party_valuation
          client_valuation
          wap_configured_weight
          wap_configured_valuation
          wap_configured_pct
          historical_fallback_pct
          sejour_chambers_count
          company_sejour_amount
          client_sejour_amount
          total_sejour_amount
          total_manipulation_fee
          avg_stay_days
        }
        fefo_alerts {
          id
          date
          storage_age_days
          sejour_days
          age_category
          reception_tracking_number
          supplier_name
          chamber_name
          chamber_id
          species_name
          package_count
          remaining_weight
          total_price
          stock_type
          stock_regime
          partner_name
          sejour_amount
          is_critical
        }
        emballages {
          type
          name
          total_quantity
          unit
        }
        chambers {
          id
          name
          num_chambre
          category_name
          warehouse_type
          stock_type
          stock_regime
          client_id
          supplier_id
          client_name
          supplier_name
          partner_name
          partner_type
          has_sejour
          operation_service_fee
          sejour_status
          sejour_daily_rate
          sejour_service_fee
          sejour_weight_unit
          sejour_rate_start
          sejour_rate_end
          target_temperature
          temperature_status
          zone_type
          max_capacity_kg
          occupancy_percentage
          floorplan_x
          floorplan_y
          floorplan_width
          floorplan_height
          total_weight
          total_boxes
          total_valuation
          historical_valuation
          valuation_delta
          sejour_amount
          sejour_manipulation_fee
          avg_stay_days
          wap_configured_pct
          species_count
          lots_count
          species {
            stockable_id
            stockable_type
            name
            family_name
            family_color
            package_type_id
            package_name
            package_size
            total_weight
            total_boxes
            total_valuation
            historical_valuation
            valuation_delta
            avg_unit_price
            configured_wap
            wap_source
            wap_scope
            wap_date_start
            wap_date_end
            sejour_amount
            chamber_percentage
            lots_count
            ${lotsSelection}
          }
        }
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, vars, null, { signal });
    return data?.hierarchicalStock || null;
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for hierarchicalStock:', e);
    const resp = await axios.get('/api/warehouses/hierarchical-stock', {
      params: {
        ...vars,
        include_lots: includeLots ? 1 : 0,
        search: options?.search ?? '',
      },
      signal,
    });
    return resp.data;
  }
}

/**
 * 0b. Lazily Fetch Lots for a Single Chamber / Species / Package
 * Supports both `gqlGetChamberLots(warehouseId, options)` and `gqlGetChamberLots({ warehouseId, ... })`.
 */
export async function gqlGetChamberLots(warehouseIdOrOptions, options = {}) {
  const opts = (warehouseIdOrOptions && typeof warehouseIdOrOptions === 'object')
    ? warehouseIdOrOptions
    : { ...(options || {}), warehouse_id: warehouseIdOrOptions };
  const warehouseId = Number(opts.warehouse_id ?? opts.warehouseId);
  const signal = opts.signal;

  const variables = {
    warehouse_id: warehouseId,
    stockable_type: opts.stockable_type || null,
    stockable_id: opts.stockable_id ? Number(opts.stockable_id) : null,
    package_type_id: opts.package_type_id !== undefined && opts.package_type_id !== null
      ? Number(opts.package_type_id)
      : null,
    date: opts.date || null,
    valuation_mode: opts.valuation_mode || 'auto',
    search: (opts.search && String(opts.search).trim()) ? String(opts.search).trim() : null,
    status: opts.status || 'in_stock',
    page: opts.page ? Number(opts.page) : 1,
    per_page: opts.per_page ? Number(opts.per_page) : 25,
  };

  const query = `
    query GetChamberLots(
      $warehouse_id: Int!
      $stockable_type: String
      $stockable_id: Int
      $package_type_id: Int
      $date: String
      $valuation_mode: String
      $search: String
      $status: String
      $page: Int
      $per_page: Int
    ) {
      chamberLots(
        warehouse_id: $warehouse_id
        stockable_type: $stockable_type
        stockable_id: $stockable_id
        package_type_id: $package_type_id
        date: $date
        valuation_mode: $valuation_mode
        search: $search
        status: $status
        page: $page
        per_page: $per_page
      ) {
        lots {
          id
          date
          storage_age_days
          sejour_days
          age_category
          reception_tracking_number
          supplier_name
          origin_name
          fishery_name
          package_type_name
          package_count
          initial_weight
          remaining_weight
          unit_price
          historical_unit_price
          historical_valuation
          valuation_delta
          configured_wap
          wap_source
          wap_scope
          wap_date_start
          wap_date_end
          total_price
          stock_type
          stock_regime
          client_id
          supplier_id
          supplier_owner_id
          client_name
          partner_name
          has_sejour
          sejour_status
          sejour_daily_rate
          sejour_service_fee
          sejour_weight_unit
          sejour_amount
        }
        meta {
          total
          page
          per_page
          last_page
        }
        chamber {
          id
          name
          stock_type
          has_sejour
          sejour_status
          sejour_daily_rate
          sejour_service_fee
          sejour_weight_unit
        }
      }
    }
  `;

  try {
    const data = await graphqlRequest(query, variables, null, { signal });
    if (data?.chamberLots) {
      return data.chamberLots;
    }
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for chamberLots:', e);
  }

  const restParams = { ...variables };
  delete restParams.warehouse_id;
  const resp = await axios.get(`/api/warehouses/${warehouseId}/lots`, {
    params: restParams,
    signal,
  });
  return resp.data || { lots: [], meta: { total: 0, page: 1, per_page: 25, last_page: 1 }, chamber: null };
}

/**
 * 0c. Fetch Partner-First Client Chambers Summary (Sous-Traitance Directory)
 */
export async function gqlGetPartnerChambersSummary(options = {}) {
  const signal = options?.signal;
  const variables = {
    date: options.date || null,
    valuation_mode: options.valuation_mode || 'auto',
    search: (options.search && String(options.search).trim()) ? String(options.search).trim() : null,
    status: options.status || 'occupied',
    partner_id: options.partner_id ? Number(options.partner_id) : null,
    partner_type: options.partner_type || null,
    client_id: options.client_id ? Number(options.client_id) : null,
    supplier_id: options.supplier_id ? Number(options.supplier_id) : null,
    sort_by: options.sort_by || null,
    sort_dir: options.sort_dir || null,
    page: options.page ? Number(options.page) : 1,
    per_page: options.per_page ? Number(options.per_page) : 12,
  };

  const query = `
    query GetPartnerChambersSummary(
      $date: String
      $valuation_mode: String
      $search: String
      $status: String
      $partner_id: Int
      $partner_type: String
      $client_id: Int
      $supplier_id: Int
      $sort_by: String
      $sort_dir: String
      $page: Int
      $per_page: Int
    ) {
      partnerChambersSummary(
        date: $date
        valuation_mode: $valuation_mode
        search: $search
        status: $status
        partner_id: $partner_id
        partner_type: $partner_type
        client_id: $client_id
        supplier_id: $supplier_id
        sort_by: $sort_by
        sort_dir: $sort_dir
        page: $page
        per_page: $per_page
      ) {
        summary {
          partners_count
          active_partners_count
          chambers_count
          occupied_chambers_count
          total_weight
          total_boxes
          total_valuation
          total_sejour_amount
          total_manipulation_fee
          avg_stay_days
        }
        partners {
          partner_key
          partner_type
          partner_id
          partner_name
          chambers_count
          occupied_chambers_count
          total_weight
          total_boxes
          total_valuation
          total_sejour_amount
          total_manipulation_fee
          avg_stay_days
          has_sejour
          chambers {
            id
            name
            category_id
            category_name
            stock_type
            stock_regime
            client_id
            supplier_id
            client_name
            supplier_name
            partner_name
            partner_type
            has_sejour
            sejour_status
            sejour_daily_rate
            sejour_service_fee
            sejour_weight_unit
            total_weight
            total_boxes
            species_count
            lots_count
            total_valuation
            historical_valuation
            valuation_delta
            sejour_amount
            sejour_manipulation_fee
            manipulation_fee
            avg_stay_days
          }
        }
        meta {
          total
          page
          per_page
          last_page
        }
      }
    }
  `;

  try {
    const data = await graphqlRequest(query, variables, null, { signal });
    if (data?.partnerChambersSummary) {
      return data.partnerChambersSummary;
    }
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for partnerChambersSummary:', e);
  }

  const resp = await axios.get('/api/warehouses/partner-chambers-summary', {
    params: variables,
    signal,
  });
  return resp.data || { summary: {}, partners: [], meta: { total: 0, page: 1, per_page: 12, last_page: 1 } };
}

/**
 * 1. Fetch Chambers Overview
 */
export async function gqlGetChambersOverview(options = {}) {
  const signal = options?.signal;
  const vars = buildStockFilterVariables(options);
  const query = `
    query GetChambersOverview(
      $date: String
      $valuation_mode: String
      $stock_regime: String
      $stock_type: String
      $warehouse_ids: [Int]
      $client_id: Int
      $supplier_id: Int
      $search: String
    ) {
      chambersOverview(
        date: $date
        valuation_mode: $valuation_mode
        stock_regime: $stock_regime
        stock_type: $stock_type
        warehouse_ids: $warehouse_ids
        client_id: $client_id
        supplier_id: $supplier_id
        search: $search
      ) {
        id
        name
        category_name
        warehouse_type
        stock_type
        allow_production_effect
        client_id
        supplier_id
        client_name
        supplier_name
        partner_name
        partner_type
        client {
          id
          name
        }
        supplier {
          id
          name
        }
        has_sejour
        operation_service_fee
        sejour_status
        sejour_daily_rate
        sejour_service_fee
        sejour_weight_unit
        sejour_rate_start
        sejour_rate_end
        active_lots
        active_articles
        total_weight
        total_boxes
        valuation
        sejour_amount
        sejour_manipulation_fee
        avg_stay_days
        wap_configured_pct
        is_empty
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, vars, null, { signal });
    return data?.chambersOverview || [];
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for chambersOverview:', e);
    const resp = await axios.get('/api/warehouses/chambers-overview', { params: vars, signal });
    return resp.data?.chambers || [];
  }
}

/**
 * 2. Fetch Species Overview
 */
export async function gqlGetSpeciesOverview(arg = [], extraOptions = {}) {
  const options = Array.isArray(arg) ? { ...(extraOptions || {}), warehouse_ids: arg } : (arg || {});
  const signal = options?.signal ?? extraOptions?.signal;
  const vars = buildStockFilterVariables(options);
  const query = `
    query GetSpeciesOverview(
      $date: String
      $valuation_mode: String
      $stock_regime: String
      $stock_type: String
      $warehouse_ids: [Int]
      $client_id: Int
      $supplier_id: Int
      $search: String
    ) {
      speciesOverview(
        date: $date
        valuation_mode: $valuation_mode
        stock_regime: $stock_regime
        stock_type: $stock_type
        warehouse_ids: $warehouse_ids
        client_id: $client_id
        supplier_id: $supplier_id
        search: $search
      ) {
        stockable_id
        stockable_type
        article_name
        family_name
        process_name
        total_weight
        total_boxes
        total_valuation
        company_weight
        third_party_weight
        company_valuation
        third_party_valuation
        sejour_amount
        wap
        configured_wap
        wap_source
        wap_scope
        wap_date_start
        wap_date_end
        lots_count
        active_lots_preview
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, vars, null, { signal });
    return data?.speciesOverview || [];
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for speciesOverview:', e);
    const resp = await axios.get('/api/warehouses/species-overview', { params: vars, signal });
    return resp.data?.species || [];
  }
}

/**
 * 3. Fetch Stock Par Lot (defaults `include_operations: false` per #329 contract)
 */
export async function gqlGetStockParLot({
  warehouseIds = [],
  warehouse_ids = null,
  stockableTypes = [],
  stockable_types = null,
  status = 'all',
  date = null,
  valuation_mode = 'auto',
  stock_regime = 'all',
  stock_type = 'all',
  client_id = null,
  supplier_id = null,
  dateFrom = null,
  date_from = null,
  dateTo = null,
  date_to = null,
  search = null,
  page = 1,
  perPage = 25,
  per_page = null,
  sortBy = 'date',
  sort_by = null,
  sortDir = 'desc',
  sort_dir = null,
  include_operations = false,
  includeOperations = null,
  signal = undefined,
} = {}) {
  const filterVars = buildStockFilterVariables({
    warehouse_ids: warehouse_ids ?? warehouseIds,
    date,
    valuation_mode,
    stock_regime,
    stock_type,
    client_id,
    supplier_id,
    search,
  });
  const includeOps = includeOperations !== null ? Boolean(includeOperations) : Boolean(include_operations);
  const resolvedTypes = stockable_types ?? stockableTypes;

  const opsSelection = includeOps ? `
            operations {
              id
              date
              source_type
              source_id
              weight
              package_count
              client_name
              unit_price
              total_price
            }` : '';

  const query = `
    query GetStockParLot(
      $warehouse_ids: [Int]
      $stockable_types: [String]
      $status: String
      $date: String
      $valuation_mode: String
      $stock_regime: String
      $stock_type: String
      $client_id: Int
      $supplier_id: Int
      $date_from: String
      $date_to: String
      $search: String
      $page: Int
      $per_page: Int
      $sort_by: String
      $sort_dir: String
      $include_operations: Boolean
    ) {
      stockParLot(
        warehouse_ids: $warehouse_ids
        stockable_types: $stockable_types
        status: $status
        date: $date
        valuation_mode: $valuation_mode
        stock_regime: $stock_regime
        stock_type: $stock_type
        client_id: $client_id
        supplier_id: $supplier_id
        date_from: $date_from
        date_to: $date_to
        search: $search
        page: $page
        per_page: $per_page
        sort_by: $sort_by
        sort_dir: $sort_dir
        include_operations: $include_operations
      ) {
        summary {
          total_lots
          in_stock_lots
          depleted_lots
          total_initial_weight
          total_remaining_weight
          total_exited_weight
          total_initial_boxes
          total_remaining_boxes
          total_valuation
          occupied_chambers
          company_weight
          third_party_weight
          company_valuation
          third_party_valuation
          client_valuation
          company_sejour_amount
          client_sejour_amount
          total_sejour_amount
          avg_stay_days
          wap_configured_pct
          historical_fallback_pct
        }
        pagination {
          current_page
          per_page
          total
          last_page
        }
        lots {
          lot_number
          raw_lot
          first_date
          last_date
          age_days
          sejour_days
          sejour_amount
          stock_types
          partners
          supplier_name
          fishery_name
          origin_name
          contained_types
          primary_warehouse
          initial_weight
          remaining_weight
          exited_weight
          consumption_pct
          initial_boxes
          remaining_boxes
          exited_boxes
          total_valuation
          avg_unit_price
          status
          articles_count
          species_list
          operations_count
          articles {
            id
            warehouse_id
            warehouse_name
            stock_type
            client_id
            supplier_id
            client_name
            article_name
            clean_type
            clean_source
            stockable_id
            stockable_type
            package_type_id
            fish_family
            process
            date
            initial_weight
            remaining_weight
            exited_weight
            initial_boxes
            remaining_boxes
            package_type_name
            unit_price
            historical_unit_price
            wap
            configured_wap
            wap_source
            wap_scope
            wap_date_start
            wap_date_end
            total_price
            has_sejour
            sejour_status
            sejour_daily_rate
            sejour_service_fee
            sejour_weight_unit
            sejour_days
            sejour_amount
            is_depleted
            operations_count
            ${opsSelection}
          }
        }
      }
    }
  `;
  const variables = {
    ...filterVars,
    stockable_types: resolvedTypes && resolvedTypes.length ? resolvedTypes : null,
    status: status || 'all',
    date_from: date_from ?? dateFrom ?? null,
    date_to: date_to ?? dateTo ?? null,
    page: page ? Number(page) : 1,
    per_page: Number(per_page ?? perPage ?? 25),
    sort_by: sort_by ?? sortBy ?? 'date',
    sort_dir: sort_dir ?? sortDir ?? 'desc',
    include_operations: includeOps,
  };
  try {
    const data = await graphqlRequest(query, variables, null, { signal });
    return data?.stockParLot || { lots: [], summary: null, pagination: null };
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for stockParLot:', e);
    const resp = await axios.get('/api/warehouses/stock-par-lot', {
      params: { ...variables, include_operations: includeOps ? 1 : 0 },
      signal,
    });
    return resp.data || { lots: [], summary: null, pagination: null };
  }
}

/**
 * 3b. Lazy Fetch Operations for a Single Balance Article
 */
export async function gqlGetLotBalanceOperations(balanceId, { signal } = {}) {
  const id = Number(balanceId);
  const query = `
    query GetLotArticleOperations($balance_id: Int!) {
      lotArticleOperations(balance_id: $balance_id) {
        balance_id
        operations {
          id
          date
          source_type
          source_id
          weight
          package_count
          client_name
          unit_price
          total_price
        }
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, { balance_id: id }, null, { signal });
    if (data?.lotArticleOperations) {
      return data.lotArticleOperations.operations || [];
    }
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for lotArticleOperations:', e);
  }
  const resp = await axios.get(`/api/warehouses/lot-articles/${id}/operations`, { signal });
  return resp.data?.operations || resp.data || [];
}

/**
 * 4. Fetch Server-Paginated Stock Movements Journal (no limit: 4000!)
 */
export async function gqlGetStockMovementsJournal({
  warehouseIds = [],
  warehouse_ids = null,
  stockableTypes = [],
  stockable_types = null,
  stock_regime = 'all',
  stock_type = 'all',
  client_id = null,
  supplier_id = null,
  dateFrom = null,
  date_from = null,
  dateTo = null,
  date_to = null,
  type = null,
  movement_type = null,
  operation_type = null,
  search = null,
  page = 1,
  perPage = 50,
  per_page = null,
  no_pagination = false,
  signal = undefined,
} = {}) {
  const resolvedWh = warehouse_ids ?? warehouseIds;
  const resolvedTypes = stockable_types ?? stockableTypes;
  const resolvedType = movement_type ?? type ?? 'all';
  const resolvedPerPage = Number(per_page ?? perPage ?? 50);
  const resolvedPage = Number(page || 1);
  const resolvedFrom = date_from ?? dateFrom ?? null;
  const resolvedTo = date_to ?? dateTo ?? null;

  const variables = {
    warehouse_ids: Array.isArray(resolvedWh) && resolvedWh.length ? resolvedWh.map(Number) : null,
    stockable_types: Array.isArray(resolvedTypes) && resolvedTypes.length ? resolvedTypes : null,
    stock_regime: stock_regime || 'all',
    stock_type: stock_type || 'all',
    client_id: client_id ? Number(client_id) : null,
    supplier_id: supplier_id ? Number(supplier_id) : null,
    date_from: resolvedFrom,
    date_to: resolvedTo,
    movement_type: resolvedType,
    operation_type: operation_type || null,
    search: (search && String(search).trim()) ? String(search).trim() : null,
    page: resolvedPage,
    per_page: resolvedPerPage,
    no_pagination: Boolean(no_pagination),
  };

  const query = `
    query GetStockMovementsJournal(
      $warehouse_ids: [Int]
      $stockable_types: [String]
      $stock_regime: String
      $stock_type: String
      $client_id: Int
      $supplier_id: Int
      $date_from: String
      $date_to: String
      $movement_type: String
      $operation_type: String
      $search: String
      $page: Int
      $per_page: Int
      $no_pagination: Boolean
    ) {
      stockMovementsJournal(
        warehouse_ids: $warehouse_ids
        stockable_types: $stockable_types
        stock_regime: $stock_regime
        stock_type: $stock_type
        client_id: $client_id
        supplier_id: $supplier_id
        date_from: $date_from
        date_to: $date_to
        movement_type: $movement_type
        operation_type: $operation_type
        search: $search
        page: $page
        per_page: $per_page
        no_pagination: $no_pagination
      ) {
        totals {
          total_count
          total_in_weight
          total_out_weight
          net_weight
          total_in_boxes
          total_out_boxes
        }
        pagination {
          current_page
          per_page
          total
          last_page
        }
        movements {
          id
          date
          type
          action_label
          direction
          source_type
          source_id
          clean_source
          reference_number
          warehouse_id
          warehouse_name
          stockable_id
          clean_stockable_type
          article_name
          reception_tracking_number
          clean_lot_number
          lot_number
          raw_lot
          weight
          boxes
          unit_price
          total_price
          partner_name
          notes
        }
      }
    }
  `;

  try {
    const data = await graphqlRequest(query, variables, null, { signal });
    if (data?.stockMovementsJournal) {
      return data.stockMovementsJournal;
    }
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for stockMovementsJournal:', e);
  }

  const restResp = await axios.get('/api/warehouses/stock-movements-journal', {
    params: {
      ...variables,
      date_from: resolvedFrom || undefined,
      date_to: resolvedTo || undefined,
      search: variables.search || undefined,
    },
    signal,
  });
  return restResp.data || { totals: {}, pagination: { current_page: 1, per_page: resolvedPerPage, total: 0, last_page: 1 }, movements: [] };
}

/**
 * 5. Fetch Analytics & Intelligence Suite (On-Demand)
 */
export async function gqlGetWarehouseAnalytics({
  warehouseIds = [],
  warehouse_ids = null,
  stockableTypes = [],
  stockable_types = null,
  article_type = null,
  stock_regime = 'all',
  stock_type = 'all',
  client_id = null,
  supplier_id = null,
  dateFrom = null,
  date_from = null,
  dateTo = null,
  date_to = null,
  granularity = 'daily',
  signal = undefined,
} = {}) {
  const resolvedWh = warehouse_ids ?? warehouseIds;
  const resolvedTypes = stockable_types ?? stockableTypes;
  const variables = {
    warehouse_ids: Array.isArray(resolvedWh) && resolvedWh.length ? resolvedWh.map(Number) : null,
    stockable_types: Array.isArray(resolvedTypes) && resolvedTypes.length ? resolvedTypes : null,
    article_type: article_type || null,
    stock_regime: stock_regime || 'all',
    stock_type: stock_type || 'all',
    client_id: client_id ? Number(client_id) : null,
    supplier_id: supplier_id ? Number(supplier_id) : null,
    date_from: date_from ?? dateFrom ?? null,
    date_to: date_to ?? dateTo ?? null,
    granularity: granularity || 'daily',
  };

  const query = `
    query GetWarehouseAnalytics(
      $warehouse_ids: [Int]
      $stockable_types: [String]
      $article_type: String
      $stock_regime: String
      $stock_type: String
      $client_id: Int
      $supplier_id: Int
      $date_from: String
      $date_to: String
      $granularity: String
    ) {
      warehouseAnalytics(
        warehouse_ids: $warehouse_ids
        stockable_types: $stockable_types
        article_type: $article_type
        stock_regime: $stock_regime
        stock_type: $stock_type
        client_id: $client_id
        supplier_id: $supplier_id
        date_from: $date_from
        date_to: $date_to
        granularity: $granularity
      ) {
        date_range {
          from
          to
          days_count
        }
        granularity
        summary {
          in_weight
          out_weight
          net_weight
          in_boxes
          out_boxes
          net_boxes
          in_valuation
          out_valuation
          net_valuation
          movements_count
          in_count
          out_count
          active_lots_count
        }
        ratios {
          destocking_rate
          daily_avg_in
          daily_avg_out
          avg_in_price
          avg_out_price
        }
        aging {
          total_lots
          total_items
          total_weight
          total_valuation
          avg_age_days
          buckets {
            fresh { key label weight valuation lots pct color }
            optimal { key label weight valuation lots pct color }
            warning { key label weight valuation lots pct color }
            alert { key label weight valuation lots pct color }
          }
        }
        timeline {
          date
          in_weight
          out_weight
          net_weight
          cumulative_net_weight
          in_boxes
          out_boxes
          in_valuation
          out_valuation
          movements_count
        }
        species {
          article_name
          stockable_type
          in_weight
          out_weight
          net_weight
          total_flow
          total_boxes
          total_valuation
          share_pct
        }
        families {
          stockable_type
          label
          color
          in_weight
          out_weight
          net_weight
          total_flow
          total_boxes
          total_valuation
          share_pct
        }
        chambers {
          warehouse_id
          name
          in_weight
          out_weight
          net_weight
          total_flow
          current_stock
          activity_pct
          movements_count
        }
        partners {
          suppliers {
            partner_name
            movements_count
            total_weight
            total_boxes
            total_valuation
          }
          clients {
            partner_name
            movements_count
            total_weight
            total_boxes
            total_valuation
          }
        }
        tracking_numbers {
          lot_number
          raw_lot
          in_weight
          out_weight
          net_weight
          movements_count
        }
      }
    }
  `;

  try {
    const data = await graphqlRequest(query, variables, null, { signal });
    if (data?.warehouseAnalytics) {
      return data.warehouseAnalytics;
    }
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for warehouseAnalytics:', e);
  }

  const resp = await axios.get('/api/warehouses/analytics', {
    params: variables,
    signal,
  });
  return resp.data || null;
}

/**
 * 6. Fetch Traceability Entrance Vouchers (Stage 1)
 */
export async function gqlGetTraceabilityVouchers({
  trackingNumbers = [],
  tracking_numbers = null,
  status = 'all',
  dateFrom = null,
  date_from = null,
  dateTo = null,
  date_to = null,
  signal = undefined,
} = {}) {
  const tokens = tracking_numbers ?? trackingNumbers ?? [];
  const variables = {
    tracking_numbers: tokens && tokens.length ? tokens.map(String) : null,
    status: status || 'all',
    date_from: date_from ?? dateFrom ?? null,
    date_to: date_to ?? dateTo ?? null,
  };
  const query = `
    query GetTraceabilityVouchers(
      $tracking_numbers: [String]
      $status: String
      $date_from: String
      $date_to: String
    ) {
      traceabilityVouchers(
        tracking_numbers: $tracking_numbers
        status: $status
        date_from: $date_from
        date_to: $date_to
      ) {
        key
        source_type
        parent_id
        voucher_type
        voucher_number
        date
        supplier_name
        total_weight
        remaining_weight
        exited_weight
        total_boxes
        status
        consumption_pct
        articles_count
        articles_preview
        article_types
        tracking_numbers
        balance_ids
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, variables, null, { signal });
    return data?.traceabilityVouchers || [];
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for traceabilityVouchers:', e);
    const resp = await axios.get('/api/warehouses/traceability/search-vouchers', {
      params: {
        tracking_numbers: variables.tracking_numbers ? variables.tracking_numbers.join(',') : undefined,
        status: variables.status,
        date_from: variables.date_from || undefined,
        date_to: variables.date_to || undefined,
      },
      signal,
    });
    return resp.data?.vouchers || [];
  }
}

/**
 * 7. Fetch Traceability Voucher Articles (Stage 2)
 */
export async function gqlGetTraceabilityVoucherArticles(balanceIds = [], { signal } = {}) {
  const ids = (balanceIds || []).map(Number).filter(n => Number.isFinite(n));
  const query = `
    query GetTraceabilityVoucherArticles($balance_ids: [Int]!) {
      traceabilityVoucherArticles(balance_ids: $balance_ids) {
        id
        article_name
        clean_type
        warehouse_name
        initial_weight
        remaining_weight
        remaining_boxes
        status
        wap
        total_price
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, { balance_ids: ids }, null, { signal });
    return data?.traceabilityVoucherArticles || [];
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for traceabilityVoucherArticles:', e);
    const resp = await axios.get('/api/warehouses/traceability/voucher-articles', {
      params: { balance_ids: ids.join(',') },
      signal,
    });
    return resp.data?.articles || [];
  }
}

/**
 * 8. Fetch Traceability Pedigree Timeline (Stage 3)
 */
export async function gqlGetTraceabilityPedigreeTimeline(balanceIds = [], { signal } = {}) {
  const ids = (balanceIds || []).map(Number).filter(n => Number.isFinite(n));
  const query = `
    query GetTraceabilityPedigreeTimeline($balance_ids: [Int]!) {
      traceabilityPedigreeTimeline(balance_ids: $balance_ids) {
        status
        summary {
          tracking_numbers
          first_date
          last_date
          age_days
          initial_weight
          remaining_weight
          exited_weight
          consumption_pct
          total_boxes
          suppliers
          fisheries
          origins
          chambers
        }
        timeline {
          event_id
          event_action
          title
          type
          date
          weight
          boxes
          unit_price
          total_price
          warehouse
          partner
          lot_number
          article
          clean_type
          source_type
          source_id
          color
          icon
          is_inflow
        }
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, { balance_ids: ids }, null, { signal });
    return data?.traceabilityPedigreeTimeline || null;
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for traceabilityPedigreeTimeline:', e);
    const resp = await axios.post('/api/warehouses/traceability/pedigree-timeline', { balance_ids: ids }, { signal });
    return resp.data || null;
  }
}

/**
 * 9. Fetch Lot Traceability (Modal Dialog)
 */
export async function gqlGetLotTraceability(lotNumber, { signal } = {}) {
  const cleanLot = String(lotNumber || '').trim();
  const query = `
    query GetLotTraceability($lot_number: String!) {
      lotTraceability(lot_number: $lot_number) {
        status
        lot_number
        balances {
          id
          warehouse_id
          warehouse_name
          article_name
          total_weight
          remaining_weight
          status
        }
        articles {
          id
          article_name
          clean_type
          warehouse_name
          initial_weight
          remaining_weight
          remaining_boxes
          status
          wap
          total_price
        }
        timeline {
          event_id
          event_action
          title
          type
          date
          weight
          boxes
          unit_price
          total_price
          warehouse
          partner
          lot_number
          article
          clean_type
          source_type
          source_id
          color
          icon
          is_inflow
        }
        summary {
          tracking_numbers
          first_date
          last_date
          age_days
          initial_weight
          remaining_weight
          exited_weight
          consumption_pct
          total_boxes
          suppliers
          chambers
        }
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, { lot_number: cleanLot }, null, { signal });
    return data?.lotTraceability || null;
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for lotTraceability:', e);
    const resp = await axios.get(`/api/warehouses/lot-traceability/${encodeURIComponent(cleanLot)}`, { signal });
    return resp.data || null;
  }
}

/**
 * 10. Fetch Warehouses List & Categories
 */
export async function gqlGetWarehouses(filters = {}, { signal } = {}) {
  const query = `
    query GetWarehouses {
      warehouses {
        id
        name
        capacity
        stock_type
        allow_production_effect
        has_sejour
        operation_service_fee
        client_id
        supplier_id
        warehouse_category_id
        client {
          id
          name
        }
        supplier {
          id
          name
        }
        category {
          id
          name
          description
        }
        sejour_rates {
          id
          start_date
          end_date
          daily_rate_per_kg
          service_unit_price
          weight_unit
        }
        active_sejour_rate {
          id
          start_date
          end_date
          daily_rate_per_kg
          service_unit_price
          weight_unit
        }
        created_at
        updated_at
      }
      warehouseCategories {
        id
        name
        description
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, {}, null, { signal });
    return {
      warehouses: data?.warehouses || [],
      categories: data?.warehouseCategories || [],
    };
  } catch (e) {
    if (isCancelError(e)) throw e;
    console.warn('[GraphQL] Falling back to REST for warehouses:', e);
    const resp = await axios.get('/api/warehouses', { params: filters, signal });
    return {
      warehouses: resp.data?.warehouses || [],
      categories: [],
    };
  }
}

export default {
  isCancelError,
  graphqlRequest,
  gqlGetHierarchicalStock,
  gqlGetChamberLots,
  gqlGetPartnerChambersSummary,
  gqlGetChambersOverview,
  gqlGetSpeciesOverview,
  gqlGetStockParLot,
  gqlGetLotBalanceOperations,
  gqlGetStockMovementsJournal,
  gqlGetWarehouseAnalytics,
  gqlGetTraceabilityVouchers,
  gqlGetTraceabilityVoucherArticles,
  gqlGetTraceabilityPedigreeTimeline,
  gqlGetLotTraceability,
  gqlGetWarehouses,
};
