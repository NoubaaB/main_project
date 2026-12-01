import axios from 'axios';

/**
 * Universal GraphQL Request Handler for /warehouses
 */
export async function graphqlRequest(query, variables = {}, operationName = null) {
  try {
    const payload = {
      query,
      variables,
    };
    if (operationName) {
      payload.operationName = operationName;
    }

    const response = await axios.post('/api/graphql', payload);

    if (response.data.errors && response.data.errors.length) {
      const firstError = response.data.errors[0];
      const errorMsg = firstError.message || 'GraphQL Execution Error';
      console.error('[GraphQL Error]:', response.data.errors);
      const err = new Error(errorMsg);
      err.graphQLErrors = response.data.errors;
      throw err;
    }

    return response.data.data;
  } catch (error) {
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
 * 0. Fetch Hierarchical Stock Matrix (Chambers -> Species -> Lots)
 * Separates Company Stock vs Client/Partner Stock with Article-Type WAP Valuation & Séjour System metrics.
 */
export async function gqlGetHierarchicalStock(options = {}) {
  const vars = buildStockFilterVariables(options);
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
            avg_unit_price
            configured_wap
            wap_source
            wap_scope
            wap_date_start
            wap_date_end
            sejour_amount
            chamber_percentage
            lots_count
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
              configured_wap
              wap_source
              wap_scope
              wap_date_start
              wap_date_end
              total_price
              stock_type
              client_id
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
          }
        }
      }
    }
  `;
  try {
    const data = await graphqlRequest(query, vars);
    return data?.hierarchicalStock || null;
  } catch (e) {
    console.warn('[GraphQL] Falling back to REST for hierarchicalStock:', e);
    const resp = await axios.get('/api/warehouses/hierarchical-stock', {
      params: { ...vars, search: options?.search ?? '' },
    });
    return resp.data;
  }
}

/**
 * 1. Fetch Chambers Overview
 */
export async function gqlGetChambersOverview(options = {}) {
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
    const data = await graphqlRequest(query, vars);
    return data?.chambersOverview || [];
  } catch (e) {
    console.warn('[GraphQL] Falling back to REST for chambersOverview:', e);
    const resp = await axios.get('/api/warehouses/chambers-overview', { params: vars });
    return resp.data?.chambers || [];
  }
}

/**
 * 2. Fetch Species Overview
 * Accepts either legacy `warehouseIds` array or options object `{ warehouse_ids, date, valuation_mode, stock_regime, stock_type, client_id, supplier_id, search }`.
 */
export async function gqlGetSpeciesOverview(arg = []) {
  const options = Array.isArray(arg) ? { warehouse_ids: arg } : (arg || {});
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
    const data = await graphqlRequest(query, vars);
    return data?.speciesOverview || [];
  } catch (e) {
    console.warn('[GraphQL] Falling back to REST for speciesOverview:', e);
    const resp = await axios.get('/api/warehouses/species-overview', { params: vars });
    return resp.data?.species || [];
  }
}

/**
 * 3. Fetch Stock Par Lot
 */
export async function gqlGetStockParLot({
  warehouseIds = [],
  stockableTypes = [],
  status = 'all',
  date = null,
  valuation_mode = 'auto',
  stock_regime = 'all',
  stock_type = 'all',
  client_id = null,
  supplier_id = null,
  dateFrom = null,
  dateTo = null,
  search = null,
  page = 1,
  perPage = 20,
  sortBy = 'date',
  sortDir = 'desc',
} = {}) {
  const filterVars = buildStockFilterVariables({
    warehouse_ids: warehouseIds,
    date,
    valuation_mode,
    stock_regime,
    stock_type,
    client_id,
    supplier_id,
    search,
  });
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
      ) {
        summary {
          total_lots
          in_stock_lots
          depleted_lots
          total_initial_weight
          total_remaining_weight
          total_exited_weight
          total_initial_boxes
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
      }
    }
  `;
  const variables = {
    ...filterVars,
    stockable_types: stockableTypes && stockableTypes.length ? stockableTypes : null,
    status: status || 'all',
    date_from: dateFrom || null,
    date_to: dateTo || null,
    page: page ? Number(page) : 1,
    per_page: perPage ? Number(perPage) : 20,
    sort_by: sortBy || 'date',
    sort_dir: sortDir || 'desc',
  };
  try {
    const data = await graphqlRequest(query, variables);
    return data?.stockParLot || { lots: [], summary: null, pagination: null };
  } catch (e) {
    console.warn('[GraphQL] Falling back to REST for stockParLot:', e);
    const resp = await axios.get('/api/warehouses/stock-par-lot', { params: variables });
    return resp.data || { lots: [], summary: null, pagination: null };
  }
}

/**
 * 4. Fetch Stock Movements Journal
 */
export async function gqlGetStockMovementsJournal({
  warehouseIds = [],
  stockableTypes = [],
  type = null,
  search = null,
  limit = 200,
} = {}) {
  const query = `
    query GetStockMovementsJournal(
      $warehouse_ids: [Int]
      $stockable_types: [String]
      $type: String
      $search: String
      $limit: Int
    ) {
      stockMovementsJournal(
        warehouse_ids: $warehouse_ids
        stockable_types: $stockable_types
        type: $type
        search: $search
        limit: $limit
      ) {
        totals {
          total_count
          total_in_weight
          total_out_weight
          net_weight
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
  const data = await graphqlRequest(query, {
    warehouse_ids: warehouseIds && warehouseIds.length ? warehouseIds.map(Number) : null,
    stockable_types: stockableTypes && stockableTypes.length ? stockableTypes : null,
    type: type || null,
    search: search || null,
    limit: limit || 200,
  });
  return data?.stockMovementsJournal || { totals: {}, movements: [] };
}

/**
 * 5. Fetch Analytics & Intelligence Suite
 */
export async function gqlGetWarehouseAnalytics({
  warehouseIds = [],
  stockableTypes = [],
  dateFrom = null,
  dateTo = null,
  granularity = 'day',
} = {}) {
  const query = `
    query GetWarehouseAnalytics(
      $warehouse_ids: [Int]
      $stockable_types: [String]
      $date_from: String
      $date_to: String
      $granularity: String
    ) {
      warehouseAnalytics(
        warehouse_ids: $warehouse_ids
        stockable_types: $stockable_types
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
          turnover_ratio_weight
          turnover_ratio_value
          out_to_in_weight_pct
        }
        aging {
          total_lots
          total_items
          total_weight
          total_valuation
          avg_age_days
          buckets {
            fresh { key label weight valuation lots lots_count pct color }
            optimal { key label weight valuation lots lots_count pct color }
            warning { key label weight valuation lots lots_count pct color }
            alert { key label weight valuation lots lots_count pct color }
          }
        }
        timeline {
          label
          in_weight
          out_weight
          net_weight
          in_boxes
          out_boxes
          in_valuation
          out_valuation
          movements_count
        }
        species {
          name
          weight
          boxes
          valuation
          pct_weight
          pct_valuation
        }
        families {
          name
          weight
          boxes
          valuation
          pct_weight
        }
        chambers {
          name
          weight
          boxes
          valuation
          pct_weight
        }
        partners {
          name
          weight
          boxes
          valuation
          pct_weight
        }
        tracking_numbers {
          name
          weight
          boxes
          valuation
          pct_weight
        }
      }
    }
  `;
  const data = await graphqlRequest(query, {
    warehouse_ids: warehouseIds && warehouseIds.length ? warehouseIds.map(Number) : null,
    stockable_types: stockableTypes && stockableTypes.length ? stockableTypes : null,
    date_from: dateFrom || null,
    date_to: dateTo || null,
    granularity: granularity || 'day',
  });
  return data?.warehouseAnalytics || null;
}

/**
 * 6. Fetch Traceability Entrance Vouchers (Stage 1)
 */
export async function gqlGetTraceabilityVouchers({
  trackingNumbers = [],
  status = 'all',
  dateFrom = null,
  dateTo = null,
} = {}) {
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
  const data = await graphqlRequest(query, {
    tracking_numbers: trackingNumbers && trackingNumbers.length ? trackingNumbers.map(String) : null,
    status: status || 'all',
    date_from: dateFrom || null,
    date_to: dateTo || null,
  });
  return data?.traceabilityVouchers || [];
}

/**
 * 7. Fetch Traceability Voucher Articles (Stage 2)
 */
export async function gqlGetTraceabilityVoucherArticles(balanceIds = []) {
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
  const data = await graphqlRequest(query, {
    balance_ids: balanceIds.map(Number),
  });
  return data?.traceabilityVoucherArticles || [];
}

/**
 * 8. Fetch Traceability Pedigree Timeline (Stage 3)
 */
export async function gqlGetTraceabilityPedigreeTimeline(balanceIds = []) {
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
  const data = await graphqlRequest(query, {
    balance_ids: balanceIds.map(Number),
  });
  return data?.traceabilityPedigreeTimeline || null;
}

/**
 * 9. Fetch Lot Traceability (Modal Dialog)
 */
export async function gqlGetLotTraceability(lotNumber) {
  const query = `
    query GetLotTraceability($lot_number: String!) {
      lotTraceability(lot_number: $lot_number) {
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
  const data = await graphqlRequest(query, {
    lot_number: String(lotNumber),
  });
  return data?.lotTraceability || null;
}

/**
 * 10. Fetch Warehouses List & Categories
 */
export async function gqlGetWarehouses(filters = {}) {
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
    const data = await graphqlRequest(query);
    return {
      warehouses: data?.warehouses || [],
      categories: data?.warehouseCategories || [],
    };
  } catch (e) {
    console.warn('[GraphQL] Falling back to REST for warehouses:', e);
    const resp = await axios.get('/api/warehouses', { params: filters });
    return {
      warehouses: resp.data?.warehouses || [],
      categories: [],
    };
  }
}

export default {
  graphqlRequest,
  gqlGetHierarchicalStock,
  gqlGetChambersOverview,
  gqlGetSpeciesOverview,
  gqlGetStockParLot,
  gqlGetStockMovementsJournal,
  gqlGetWarehouseAnalytics,
  gqlGetTraceabilityVouchers,
  gqlGetTraceabilityVoucherArticles,
  gqlGetTraceabilityPedigreeTimeline,
  gqlGetLotTraceability,
  gqlGetWarehouses,
};
