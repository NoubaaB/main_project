import axios from 'axios';
import moment from 'moment';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import mitt from '@/plugins/mitt.js';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import WarehousePrintDialog from './WarehousePrintDialog.vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import {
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
} from '@/services/warehouseGraphql.js';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import tableConfigMixin from '@/utils/tableConfigMixin.js';

export default {
  name: 'WarehouseStockParLotDashboard',
  mixins: [tableConfigMixin],
  components: {
    SegmentedPillToggle,
    DatePicker,
    WarehousePrintDialog,
    TableColumnFilter,
    TableColumnManager,
  },
  data() {
    const today = moment().toDate();
    const d30 = moment().subtract(30, 'days').toDate();

    return {
      tableModuleKey: 'warehouse',
      moduleColor: '#a21ee5',
      selected: [],
      columnOrder: null,
      dragCol: null,
      dragOverCol: null,
      colWidths: {},
      colSorts: [],
      pinState: {},
      expanded: {},

      // Print Layout Customizer Modal State
      printModalOpen: false,
      printModalTargetView: 'stock_par_lot',

      // Multi-Column Header Filters for View 1 (Stock Par Lot)
      lotColFilters: {
        lot_number: [],
        status: [],
        date: [],
        supplier: [],
        chamber: [],
        species: [],
        rem_weight: [],
        boxes: [],
        valuation: [],
      },

      // Multi-Column Header Filters for View 3 (Species)
      speciesColFilters: {
        article_name: [],
        family_name: [],
        process_name: [],
        rem_weight: [],
        boxes: [],
        wap: [],
        valuation: [],
      },

      // Multi-Column Header Filters for View 4 (Movements Journal)
      journalColFilters: {
        date: [],
        direction: [],
        lot_number: [],
        article_name: [],
        warehouse_name: [],
        source_type: [],
        partner_name: [],
        weight: [],
        boxes: [],
      },

      // Warehouses
      warehouses: [],
      allWarehouses: [],
      selectedWarehouseIds: [],
      loading: false,
      fetchLoading: false,
      _refreshTimer: null,

      // View Mode: 'hierarchical_stock' (default), 'stock_par_lot', 'chambers', 'species', 'journal', 'analytics', 'traceability'
      activeViewMode: 'hierarchical_stock',
      tableDensity: localStorage.getItem('wh_table_density') || 'spacious',

      // Command Center Global Regime, Partner & Valuation Controls
      stockRegime: localStorage.getItem('wh_stock_regime') || 'all', // 'all' | 'company' | 'third_party'
      selectedPartnerKey: localStorage.getItem('wh_selected_partner') || null, // 'client:ID' | 'supplier:ID' | null
      valuationMode: localStorage.getItem('wh_valuation_mode') || 'auto', // 'auto' | 'ongoing' | 'dated' | 'historical'
      valuationDateMenu: false,
      valuationDatePickerModel: today,
      maxValuationDate: today,
      groupClientChambersByPartner: localStorage.getItem('wh_group_by_partner') !== 'false',

      // View 0: Hierarchical Stock Matrix & Modern Cold Storage WMS (Villamar)
      hierarchicalLoading: false,
      hierarchicalData: {
        date: moment().format('YYYY-MM-DD'),
        is_historical: false,
        valuation_mode: 'auto',
        summary: {
          total_weight: 0,
          total_boxes: 0,
          total_valuation: 0,
          chambers_count: 0,
          species_count: 0,
          aged_lots_count: 0,
          company_chambers_count: 0,
          third_party_chambers_count: 0,
          company_weight: 0,
          third_party_weight: 0,
          company_boxes: 0,
          third_party_boxes: 0,
          company_valuation: 0,
          third_party_valuation: 0,
          client_valuation: 0,
          wap_configured_weight: 0,
          wap_configured_valuation: 0,
          wap_configured_pct: 0,
          historical_fallback_pct: 0,
          sejour_chambers_count: 0,
          company_sejour_amount: 0,
          client_sejour_amount: 0,
          total_sejour_amount: 0,
          total_manipulation_fee: 0,
          avg_stay_days: 0,
        },
        fefo_alerts: [],
        chambers: [],
        emballages: [],
      },
      hierarchicalDisplayMode: 'table', // 'table' or 'floorplan'
      selectedFloorplanChamberId: null,
      showFefoAlertDrawer: false,
      hierarchicalDatePreset: 'today', // 'today', 'inventory_20261101', 'custom'
      hierarchicalCustomDate: '',
      hierarchicalSearch: '',
      hierarchicalStockType: 'all', // 'all', 'fish', 'guano', 'emballage'
      hierarchicalSelectedChamberId: null,
      expandedChambers: {},
      expandedSpecies: {},
      expandedPartnerGroups: {},
      showEmballageStrip: true,
      hierarchicalExportLoading: false,

      // In-Page Quick Inter-Chamber Transfer Modal
      quickTransferDialog: false,
      quickTransferForm: {
        from_warehouse_id: null,
        from_warehouse_name: '',
        to_warehouse_id: null,
        date: moment().format('YYYY-MM-DD'),
        tracking_number: '',
        species_name: '',
        max_weight: 0,
        max_boxes: 0,
        weight: 0,
        nbr_box: 0,
        stockable_id: null,
        stockable_type: 'FishType',
        package_type_id: null,
        loading: false,
      },

      // Search & Filters for Stock Par Lot
      searchQuery: '',
      filterStatus: 'in_stock', // 'in_stock', 'partially_out', 'depleted', 'all'
      filterStockableType: null, // 'FishType', 'GuanoType', 'PackageType', null
      filterStockableTypes: [], // ['FishType', 'GuanoType', 'PackageType']
      sortBy: 'date', // 'date', 'lot', 'rem_weight', 'age', 'valuation'
      serverSortDir: 'desc',

      // Dedicated View 6: 3-Stage Traceability & Chronological History state
      traceabilityCurrentStage: 1, // 1: Search & Choose Voucher, 2: Select Articles, 3: Chronological Pedigree Timeline
      traceabilityTrackingNumbers: [], // e.g. ['511', '514']
      traceabilityTrackingSearchInput: '',
      traceabilityStatus: 'all', // 'all', 'in_stock', 'partially_out', 'depleted'
      traceabilityVouchersList: [],
      traceabilityVouchersLoading: false,
      selectedTraceabilityVoucher: null, // chosen entrance voucher object
      traceabilityArticlesList: [],
      traceabilityArticlesLoading: false,
      selectedTraceabilityArticleIds: [], // balance IDs selected in Stage 2
      traceabilityTimelineData: null,
      traceabilityTimelineLoading: false,
      traceabilityTimelineFilter: 'all', // 'all', 'inflow', 'outflow', 'transfer', 'production', 'shipping'
      traceabilityTimelineSortOrder: 'asc', // 'asc' or 'desc'
      quickTraceabilityLots: [],
      // Legacy compatibility
      traceabilityLotsList: [],
      traceabilityLotsLoading: false,
      traceabilitySearch: '',
      selectedTraceabilityLotNumber: null,
      traceabilityActiveLotData: null,
      traceabilityActiveLotLoading: false,

      // View 1: Stock Par Lot state
      lots: [],
      lotsSummary: {
        total_lots: 0,
        in_stock_lots: 0,
        depleted_lots: 0,
        total_initial_weight: 0,
        total_remaining_weight: 0,
        total_exited_weight: 0,
        total_initial_boxes: 0,
        total_valuation: 0,
        occupied_chambers: 0,
        company_weight: 0,
        third_party_weight: 0,
        company_valuation: 0,
        third_party_valuation: 0,
        client_valuation: 0,
        company_sejour_amount: 0,
        client_sejour_amount: 0,
        total_sejour_amount: 0,
        avg_stay_days: 0,
        wap_configured_pct: 0,
        historical_fallback_pct: 0,
      },
      lotsPagination: {
        current_page: 1,
        per_page: 25,
        total: 0,
        last_page: 1,
      },
      lotsLoading: false,
      expandedLots: {},
      expandedArticles: {},

      // Lot Traceability Modal state
      traceabilityDialog: false,
      traceabilityLoading: false,
      selectedLotForTraceability: null,
      traceabilityData: null,

      // View 2: Chambers Overview state
      chambersList: [],
      chambersLoading: false,
      chamberSearch: '',
      chamberStockTypeFilter: 'all',

      // View 3: Species Overview state
      speciesList: [],
      speciesLoading: false,
      speciesSearch: '',
      speciesFilterType: 'all',

      // View 4: Movement Ledger (Journal) state with Full-Width VCalendar and NO pagination
      movementDateRange: { start: d30, end: today },
      calendarExpanded: true,
      activeMovementPreset: '30d',
      journalList: [],
      journalTotals: {
        total_count: 0,
        total_in_weight: 0,
        total_out_weight: 0,
        net_weight: 0,
        total_in_boxes: 0,
        total_out_boxes: 0,
      },
      journalLoading: false,
      journalFilterType: 'all', // 'all', 'in', 'out'
      journalSearch: '',
      journalPage: 1,
      journalPerPage: 50,
      journalPerPageOptions: [25, 50, 100, 250],

      // View 5: Analytics & Intelligence state
      dashChartMode: 'daily',
      analyticsDateRange: { start: d30, end: today },
      analyticsCalendarExpanded: false,
      activeAnalyticsPreset: '30d',
      analyticsLoading: false,
      analyticsGranularity: 'daily', // 'daily', 'weekly', 'monthly'
      analyticsChartType: 'area', // 'area', 'bar', 'line'
      analyticsChartMetric: 'flows', // 'flows', 'cumulative', 'valuation', 'boxes'
      analyticsSpeciesMetric: 'weight', // 'weight', 'valuation'
      analyticsAgingMetric: 'weight', // 'weight', 'valuation'
      analyticsActiveTab: 'timeline', // 'timeline', 'species', 'chambers', 'partners', 'aging'
      analyticsTableSearch: '',
      analyticsData: {
        date_range: { from: '', to: '', days_count: 30 },
        granularity: 'daily',
        summary: {
          in_weight: 0,
          out_weight: 0,
          net_weight: 0,
          in_boxes: 0,
          out_boxes: 0,
          net_boxes: 0,
          in_valuation: 0,
          out_valuation: 0,
          net_valuation: 0,
          movements_count: 0,
          in_count: 0,
          out_count: 0,
          active_lots_count: 0,
        },
        ratios: {
          destocking_rate: 0,
          daily_avg_in: 0,
          daily_avg_out: 0,
          avg_in_price: 0,
          avg_out_price: 0,
        },
        aging: {
          total_lots: 0,
          total_items: 0,
          total_weight: 0,
          total_valuation: 0,
          avg_age_days: 0,
          buckets: {
            fresh: { label: '', weight: 0, valuation: 0, lots: 0, pct: 0, color: '#00897B' },
            optimal: { label: '', weight: 0, valuation: 0, lots: 0, pct: 0, color: '#1E88E5' },
            warning: { label: '', weight: 0, valuation: 0, lots: 0, pct: 0, color: '#FB8C00' },
            alert: { label: '', weight: 0, valuation: 0, lots: 0, pct: 0, color: '#E53935' },
          },
        },
        timeline: [],
        species: [],
        families: [],
        chambers: [],
        partners: { suppliers: [], clients: [] },
        tracking_numbers: [],
      },

      // Rule 5: Summary Snackbar with Countdown Progress Bar
      summarySnackbar: {
        show: false,
        title: '',
        message: '',
        color: '#a21ee5',
        icon: 'mdi-check-circle',
        details: null,
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },

  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    lang() { return this.main.lang?.code || 'en'; },

    movementDateFrom() {
      if (!this.movementDateRange?.start) return null;
      return moment(this.movementDateRange.start).format('YYYY-MM-DD');
    },

    movementDateTo() {
      if (!this.movementDateRange?.end) return null;
      return moment(this.movementDateRange.end).format('YYYY-MM-DD');
    },

    displayMovementRangeText() {
      if (!this.movementDateFrom && !this.movementDateTo) {
        return this.tLabel('all_history', 'Tout l\'Historique');
      }
      const from = this.movementDateFrom ? this.main.formateDate(this.movementDateFrom) : '...';
      const to = this.movementDateTo ? this.main.formateDate(this.movementDateTo) : '...';
      return `${from}  ➔  ${to}`;
    },

    viewModeOptions() {
      return [
        {
          value: 'hierarchical_stock',
          label: this.tLabel('view_hierarchical_stock', 'Stock par Chambre & Espèce (Villamar)'),
          icon: 'mdi-file-tree-outline',
          badge: this.hierarchicalData?.summary?.chambers_count || null,
        },
        {
          value: 'stock_par_lot',
          label: this.tLabel('view_stock_par_lot', 'N° de Suivi de Réception'),
          icon: 'mdi-cube-outline',
          badge: this.lotsSummary.in_stock_lots || null,
        },
        {
          value: 'chambers',
          label: this.tLabel('view_chambers_overview', 'Par Chambre Froide'),
          icon: 'mdi-snowflake',
          badge: this.occupiedChambersCount || null,
        },
        {
          value: 'species',
          label: this.tLabel('view_species_overview', 'Par Espèce & Article'),
          icon: 'mdi-fish',
          badge: this.speciesList.length || null,
        },
        {
          value: 'journal',
          label: this.tLabel('view_movements_journal', 'Journal des Mouvements'),
          icon: 'mdi-book-clock-outline',
          badge: this.journalTotals.total_count || this.journalList.length || null,
        },
        {
          value: 'analytics',
          label: this.tLabel('view_stock_analytics', 'Analytique & Graphiques'),
          icon: 'mdi-chart-areaspline',
          badge: null,
        },
        {
          value: 'traceability',
          label: this.tLabel('view_traceability', 'Traçabilité & Chronologie'),
          icon: 'mdi-timeline-clock-outline',
          badge: this.traceabilityLotsList.length || null,
        },
      ];
    },

    selectedClientId() {
      if (!this.selectedPartnerKey || !String(this.selectedPartnerKey).startsWith('client:')) return null;
      const id = Number(String(this.selectedPartnerKey).split(':')[1]);
      return Number.isFinite(id) && id > 0 ? id : null;
    },

    selectedSupplierId() {
      if (!this.selectedPartnerKey || !String(this.selectedPartnerKey).startsWith('supplier:')) return null;
      const id = Number(String(this.selectedPartnerKey).split(':')[1]);
      return Number.isFinite(id) && id > 0 ? id : null;
    },

    activeValuationDate() {
      const todayStr = moment().format('YYYY-MM-DD');
      if (this.hierarchicalDatePreset === 'inventory_20261101') {
        return '2026-11-01';
      }
      if (this.hierarchicalDatePreset === 'custom' && this.hierarchicalCustomDate) {
        const parsed = moment(this.hierarchicalCustomDate).format('YYYY-MM-DD');
        return parsed > todayStr ? todayStr : parsed;
      }
      return todayStr;
    },

    isHistoricalValuationDate() {
      return this.activeValuationDate !== moment().format('YYYY-MM-DD');
    },

    stockRegimeToggleOptions() {
      const allCount = (this.allWarehouses || []).length;
      const compCount = (this.allWarehouses || []).filter(w => (w.stock_type || 'company') !== 'third_party').length;
      const clientCount = (this.allWarehouses || []).filter(w => w.stock_type === 'third_party').length;
      return [
        {
          value: 'all',
          label: this.tLabel('all_stocks', 'All Stock'),
          icon: 'mdi-layers-triple-outline',
          badge: allCount || null,
        },
        {
          value: 'company',
          label: this.tLabel('company_stock', 'Company Stock'),
          icon: 'mdi-factory',
          badge: compCount || null,
        },
        {
          value: 'third_party',
          label: this.tLabel('client_partner_stock', 'Client / Partner Stock'),
          icon: 'mdi-account-group-outline',
          badge: clientCount || null,
        },
      ];
    },

    valuationModeOptions() {
      return [
        {
          value: 'auto',
          title: this.tLabel('valuation_mode_auto', 'Auto (Active on Date)'),
          subtitle: this.tLabel('valuation_mode_auto_desc', 'Active WAP rules on selected date'),
          icon: 'mdi-auto-fix',
          color: '#a21ee5',
        },
        {
          value: 'ongoing',
          title: this.tLabel('valuation_mode_ongoing', 'Ongoing Only (En cours)'),
          subtitle: this.tLabel('valuation_mode_ongoing_desc', 'Only open-ended ongoing WAP rules'),
          icon: 'mdi-infinity',
          color: '#00897B',
        },
        {
          value: 'dated',
          title: this.tLabel('valuation_mode_dated', 'Dated Range Only'),
          subtitle: this.tLabel('valuation_mode_dated_desc', 'Only fixed start/end date WAP rules'),
          icon: 'mdi-calendar-range',
          color: '#1E88E5',
        },
        {
          value: 'historical',
          title: this.tLabel('valuation_mode_historical', 'Historical Cost'),
          subtitle: this.tLabel('valuation_mode_historical_desc', 'Original reception/production cost'),
          icon: 'mdi-history',
          color: '#78909C',
        },
      ];
    },

    valuationRuleStatusMeta() {
      const current = this.valuationModeOptions.find(m => m.value === this.valuationMode) || this.valuationModeOptions[0];
      return {
        ...current,
        date: this.activeValuationDate,
        formattedDate: this.main.formateDate(this.activeValuationDate),
        isHistorical: this.isHistoricalValuationDate,
      };
    },

    partnerFilterOptions() {
      const map = new Map();
      const chambers = [...(this.allWarehouses || []), ...(this.hierarchicalData?.chambers || []), ...(this.chambersList || [])];
      const clientsList = this.auth?.client?.list || [];
      const suppliersList = this.auth?.supplier?.list || [];

      chambers.forEach(w => {
        if (!w) return;
        const cId = w.client_id || w.client?.id;
        const cName = w.client_name || w.client?.name || clientsList.find(c => c.id === cId)?.name;
        if (cId && cName) {
          const key = `client:${cId}`;
          if (!map.has(key)) {
            map.set(key, {
              key,
              id: Number(cId),
              type: 'client',
              name: cName,
              title: `${this.tLabel('client', 'Client')}: ${cName}`,
              chambersSet: new Set(),
              color: '#00838F',
              icon: 'mdi-account-tie-outline',
            });
          }
          map.get(key).chambersSet.add(w.id);
        }

        const sId = w.supplier_id || w.supplier?.id;
        const sName = w.supplier_name || w.supplier?.name || suppliersList.find(s => s.id === sId)?.name;
        if (sId && sName) {
          const key = `supplier:${sId}`;
          if (!map.has(key)) {
            map.set(key, {
              key,
              id: Number(sId),
              type: 'supplier',
              name: sName,
              title: `${this.tLabel('supplier', 'Supplier')}: ${sName}`,
              chambersSet: new Set(),
              color: '#E65100',
              icon: 'mdi-truck-delivery-outline',
            });
          }
          map.get(key).chambersSet.add(w.id);
        }
      });

      return Array.from(map.values())
        .map(item => ({
          ...item,
          chambersCount: item.chambersSet.size,
        }))
        .sort((a, b) => a.title.localeCompare(b.title));
    },

    selectedPartnerMeta() {
      if (!this.selectedPartnerKey) return null;
      return this.partnerFilterOptions.find(p => p.key === this.selectedPartnerKey) || null;
    },

    filteredWarehouseSelectorOptions() {
      let list = this.allWarehouses || [];
      if (this.stockRegime === 'company') {
        list = list.filter(w => (w.stock_type || 'company') !== 'third_party');
      } else if (this.stockRegime === 'third_party') {
        list = list.filter(w => w.stock_type === 'third_party');
      }
      if (this.selectedClientId) {
        list = list.filter(w => Number(w.client_id || w.client?.id) === this.selectedClientId);
      } else if (this.selectedSupplierId) {
        list = list.filter(w => Number(w.supplier_id || w.supplier?.id) === this.selectedSupplierId);
      }
      return list;
    },

    effectiveFilterWarehouseIds() {
      if (this.selectedWarehouseIds && this.selectedWarehouseIds.length > 0) {
        return this.selectedWarehouseIds;
      }
      if (this.stockRegime !== 'all' || this.selectedClientId || this.selectedSupplierId) {
        const ids = (this.filteredWarehouseSelectorOptions || []).map(w => w.id);
        return ids.length ? ids : [-1];
      }
      return [];
    },

    hierarchicalSummary() {
      return this.hierarchicalData?.summary || {
        total_weight: 0,
        total_boxes: 0,
        total_valuation: 0,
        chambers_count: 0,
        species_count: 0,
        aged_lots_count: 0,
        company_chambers_count: 0,
        third_party_chambers_count: 0,
        company_weight: 0,
        third_party_weight: 0,
        company_boxes: 0,
        third_party_boxes: 0,
        company_valuation: 0,
        third_party_valuation: 0,
        client_valuation: 0,
        wap_configured_weight: 0,
        wap_configured_valuation: 0,
        wap_configured_pct: 0,
        historical_fallback_pct: 0,
        sejour_chambers_count: 0,
        company_sejour_amount: 0,
        client_sejour_amount: 0,
        total_sejour_amount: 0,
        total_manipulation_fee: 0,
        avg_stay_days: 0,
      };
    },

    commandCenterKpis() {
      const hs = this.hierarchicalSummary || {};
      const chambers = this.filteredHierarchicalChambers || [];
      const allConfiguredChambers = this.filteredWarehouseSelectorOptions || [];

      const totalConfiguredChambers = allConfiguredChambers.length || Number(hs.chambers_count || chambers.length || 0);
      const companyConfiguredCount = allConfiguredChambers.length
        ? allConfiguredChambers.filter(w => (w.stock_type || 'company') !== 'third_party').length
        : Number(hs.company_chambers_count || 0);
      const thirdPartyConfiguredCount = allConfiguredChambers.length
        ? allConfiguredChambers.filter(w => w.stock_type === 'third_party').length
        : Number(hs.third_party_chambers_count || 0);

      const occupiedChambers = Number(hs.chambers_count || chambers.filter(c => Number(c.total_weight) > 0).length || 0);
      const totalCapacityKg = chambers.reduce((s, c) => s + (Number(c.max_capacity_kg) || 0), 0)
        || allConfiguredChambers.reduce((s, w) => s + (Number(w.capacity) || 0), 0);
      const totalWeight = Number(hs.total_weight || 0);
      const capacityPct = totalCapacityKg > 0 ? Math.min(100, Math.round((totalWeight / totalCapacityKg) * 1000) / 10) : 0;

      const companyWeight = Number(hs.company_weight || 0);
      const thirdPartyWeight = Number(hs.third_party_weight || 0);
      const companyBoxes = Number(hs.company_boxes || 0);
      const thirdPartyBoxes = Number(hs.third_party_boxes || 0);

      const companyWeightPct = totalWeight > 0 ? Math.round((companyWeight / totalWeight) * 1000) / 10 : 0;
      const thirdPartyWeightPct = totalWeight > 0 ? Math.round((thirdPartyWeight / totalWeight) * 1000) / 10 : 0;

      const sejourChambersActive = chambers.filter(c => c.has_sejour);
      const ongoingSejourCount = sejourChambersActive.filter(c => c.sejour_status === 'ongoing').length;
      const datedSejourCount = sejourChambersActive.filter(c => c.sejour_status === 'dated').length;
      const companySejourChambersCount = sejourChambersActive.filter(c => (c.stock_type || 'company') !== 'third_party').length;
      const clientSejourChambersCount = sejourChambersActive.filter(c => c.stock_type === 'third_party').length;

      return {
        total_chambers: totalConfiguredChambers,
        occupied_chambers: occupiedChambers,
        company_chambers_count: Number(hs.company_chambers_count ?? companyConfiguredCount),
        third_party_chambers_count: Number(hs.third_party_chambers_count ?? thirdPartyConfiguredCount),
        company_configured_count: companyConfiguredCount,
        third_party_configured_count: thirdPartyConfiguredCount,
        capacity_pct: capacityPct,
        total_capacity_kg: totalCapacityKg,
        total_weight: totalWeight,
        total_boxes: Number(hs.total_boxes || 0),
        company_weight: companyWeight,
        third_party_weight: thirdPartyWeight,
        company_boxes: companyBoxes,
        third_party_boxes: thirdPartyBoxes,
        company_weight_pct: companyWeightPct,
        third_party_weight_pct: thirdPartyWeightPct,
        company_valuation: Number(hs.company_valuation || 0),
        company_historical_valuation: Number(hs.company_historical_valuation || 0),
        company_valuation_delta: Number(hs.company_valuation_delta || 0),
        third_party_valuation: Number(hs.third_party_valuation ?? hs.client_valuation ?? 0),
        total_valuation: Number(hs.total_valuation || 0),
        total_historical_valuation: Number(hs.total_historical_valuation ?? hs.historical_valuation ?? 0),
        valuation_delta: Number(hs.valuation_delta || 0),
        wap_configured_weight: Number(hs.wap_configured_weight || 0),
        wap_configured_valuation: Number(hs.wap_configured_valuation || 0),
        wap_configured_pct: Number(hs.wap_configured_pct || 0),
        historical_fallback_pct: Number(hs.historical_fallback_pct || 0),
        sejour_chambers_count: Number(hs.sejour_chambers_count ?? sejourChambersActive.length),
        company_sejour_chambers_count: companySejourChambersCount,
        client_sejour_chambers_count: clientSejourChambersCount,
        ongoing_sejour_count: ongoingSejourCount,
        dated_sejour_count: datedSejourCount,
        avg_stay_days: Number(hs.avg_stay_days || 0),
        company_sejour_amount: Number(hs.company_sejour_amount || 0),
        client_sejour_amount: Number(hs.client_sejour_amount || 0),
        total_sejour_amount: Number(hs.total_sejour_amount || 0),
        total_manipulation_fee: Number(hs.total_manipulation_fee || 0),
        species_count: Number(hs.species_count || 0),
        aged_lots_count: Number(hs.aged_lots_count || 0),
      };
    },

    printDialogFilterContext() {
      return {
        date: this.activeValuationDate,
        valuation_mode: this.valuationMode,
        stock_regime: this.stockRegime,
        stock_type: this.hierarchicalStockType || 'all',
        client_id: this.selectedClientId,
        supplier_id: this.selectedSupplierId,
        warehouse_ids: this.effectiveFilterWarehouseIds,
        partner_label: this.selectedPartnerMeta?.title || null,
        summary: this.commandCenterKpis,
      };
    },

    fefoAlertsList() {
      return this.hierarchicalData?.fefo_alerts || [];
    },

    selectedFloorplanChamberData() {
      if (!this.selectedFloorplanChamberId) return null;
      return (this.hierarchicalData?.chambers || []).find(c => c.id === this.selectedFloorplanChamberId) || null;
    },

    allHierarchicalChambersExpanded() {
      const chambers = this.filteredHierarchicalChambers || [];
      if (!chambers.length) return false;
      return chambers.every(c => Boolean(this.expandedChambers[c.id]));
    },

    filteredHierarchicalChambers() {
      let chambers = (this.hierarchicalData?.chambers || []);

      // Filter by stock regime
      if (this.stockRegime === 'company') {
        chambers = chambers.filter(c => (c.stock_type || 'company') !== 'third_party');
      } else if (this.stockRegime === 'third_party') {
        chambers = chambers.filter(c => c.stock_type === 'third_party');
      }

      // Filter by selected partner
      if (this.selectedClientId) {
        chambers = chambers.filter(c => Number(c.client_id) === this.selectedClientId);
      } else if (this.selectedSupplierId) {
        chambers = chambers.filter(c => Number(c.supplier_id) === this.selectedSupplierId);
      }

      // Filter by selected chamber if specified
      if (this.hierarchicalSelectedChamberId) {
        chambers = chambers.filter(c => c.id === this.hierarchicalSelectedChamberId);
      }

      // Filter by article category ('fish' | 'guano' | 'emballage') inside species rows
      if (this.hierarchicalStockType && this.hierarchicalStockType !== 'all') {
        const matchToken = this.hierarchicalStockType === 'fish'
          ? 'FishType'
          : (this.hierarchicalStockType === 'guano' ? 'GuanoType' : 'PackageType');
        chambers = chambers.map(c => {
          const matchingSpecies = (c.species || []).filter(s =>
            !s.stockable_type || String(s.stockable_type).includes(matchToken)
          );
          if (matchingSpecies.length > 0) {
            return { ...c, species: matchingSpecies };
          }
          if (this.hierarchicalStockType === 'emballage' && c.warehouse_type === 'PackageType') {
            return c;
          }
          return null;
        }).filter(Boolean);
      }

      // Filter by search query
      if (this.hierarchicalSearch && this.hierarchicalSearch.trim()) {
        const q = this.hierarchicalSearch.trim().toLowerCase();
        chambers = chambers.map(c => {
          const matchChamber = (c.name || '').toLowerCase().includes(q)
            || (c.num_chambre || '').toLowerCase().includes(q)
            || (c.partner_name || '').toLowerCase().includes(q)
            || (c.client_name || '').toLowerCase().includes(q)
            || (c.supplier_name || '').toLowerCase().includes(q);
          const filteredSpecies = (c.species || []).filter(s => {
            const matchSpecies = (s.name || '').toLowerCase().includes(q) || (s.family_name || '').toLowerCase().includes(q) || (s.package_name || '').toLowerCase().includes(q);
            const matchLots = (s.lots || []).some(l =>
              (l.reception_tracking_number || '').toLowerCase().includes(q) ||
              (l.supplier_name || '').toLowerCase().includes(q) ||
              (l.origin_name || '').toLowerCase().includes(q) ||
              (l.fishery_name || '').toLowerCase().includes(q)
            );
            return matchSpecies || matchLots;
          });

          if (matchChamber) {
            return c;
          } else if (filteredSpecies.length > 0) {
            return {
              ...c,
              species: filteredSpecies,
            };
          }
          return null;
        }).filter(Boolean);
      }

      return chambers;
    },

    companyHierarchicalChambers() {
      return (this.filteredHierarchicalChambers || []).filter(c => (c.stock_type || 'company') !== 'third_party');
    },

    thirdPartyHierarchicalChambers() {
      return (this.filteredHierarchicalChambers || []).filter(c => c.stock_type === 'third_party');
    },

    partnerGroupedHierarchicalChambers() {
      return this.groupChambersByPartner(this.thirdPartyHierarchicalChambers);
    },

    hierarchicalDisplayGroups() {
      const groups = [];
      const companyChs = this.companyHierarchicalChambers || [];
      const tpChs = this.thirdPartyHierarchicalChambers || [];

      if (this.stockRegime !== 'third_party' && companyChs.length) {
        const wSum = companyChs.reduce((s, c) => s + Number(c.total_weight || 0), 0);
        const bSum = companyChs.reduce((s, c) => s + Number(c.total_boxes || 0), 0);
        const vSum = companyChs.reduce((s, c) => s + Number(c.total_valuation || 0), 0);
        const sejSum = companyChs.reduce((s, c) => s + Number(c.sejour_amount || 0), 0);
        const wapWeighted = companyChs.reduce((s, c) => s + (Number(c.total_weight || 0) * Number(c.wap_configured_pct || 0) / 100), 0);
        groups.push({
          key: 'company',
          regime: 'company',
          title: this.tLabel('company_stock', 'Company Stock'),
          subtitle: this.tLabel('company_stock_regime_sub', 'Company-owned cold chambers with Article-Type WAP Valuation & Séjour'),
          icon: 'mdi-factory',
          color: '#a21ee5',
          chambersCount: companyChs.length,
          total_weight: wSum,
          total_boxes: bSum,
          total_valuation: vSum,
          sejour_amount: sejSum,
          wap_configured_pct: wSum > 0 ? Math.round((wapWeighted / wSum) * 1000) / 10 : 0,
          subgroups: [
            {
              key: 'company_flat',
              partnerHeader: null,
              chambers: companyChs,
            },
          ],
        });
      }

      if (this.stockRegime !== 'company' && tpChs.length) {
        const wSum = tpChs.reduce((s, c) => s + Number(c.total_weight || 0), 0);
        const bSum = tpChs.reduce((s, c) => s + Number(c.total_boxes || 0), 0);
        const vSum = tpChs.reduce((s, c) => s + Number(c.total_valuation || 0), 0);
        const sejSum = tpChs.reduce((s, c) => s + Number(c.sejour_amount || 0), 0);
        const grouped = this.groupClientChambersByPartner ? (this.partnerGroupedHierarchicalChambers || []) : [];
        groups.push({
          key: 'third_party',
          regime: 'third_party',
          title: this.tLabel('client_partner_stock', 'Client / Partner Stock'),
          subtitle: this.tLabel('client_stock_regime_sub', 'Client & supplier linked chambers grouped by partner with Séjour billing'),
          icon: 'mdi-account-group-outline',
          color: '#00838F',
          chambersCount: tpChs.length,
          partnersCount: grouped.length,
          total_weight: wSum,
          total_boxes: bSum,
          total_valuation: vSum,
          sejour_amount: sejSum,
          subgroups: this.groupClientChambersByPartner
            ? grouped.map(pg => ({ key: pg.key, partnerHeader: pg, chambers: pg.chambers }))
            : [{ key: 'tp_flat', partnerHeader: null, chambers: tpChs }],
        });
      }

      return groups;
    },

    filteredEmballages() {
      return this.hierarchicalData?.emballages || [];
    },

    statusToggleOptions() {
      return [
        { value: 'in_stock', label: this.tLabel('in_stock_label', 'En Stock'), icon: 'mdi-check-circle-outline' },
        { value: 'partially_out', label: this.tLabel('partially_out', 'En Cours'), icon: 'mdi-progress-clock' },
        { value: 'depleted', label: this.tLabel('depleted', 'Épuisé'), icon: 'mdi-archive-arrow-down-outline' },
        { value: 'all', label: this.tLabel('all', 'Tout'), icon: 'mdi-select-all' },
      ];
    },

    movementPresetOptions() {
      return [
        { value: 'today', label: this.tLabel('today', 'Aujourd\'hui') },
        { value: '7d', label: this.tLabel('last_7_days', '7j') },
        { value: 'this_month', label: this.tLabel('this_month', 'Ce Mois') },
        { value: 'last_month', label: this.tLabel('last_month', 'Mois Dernier') },
        { value: '30d', label: this.tLabel('last_30_days', '30j') },
        { value: '90d', label: this.tLabel('last_90_days', '90j') },
        { value: 'all', label: this.tLabel('all_history', 'Tout') },
      ];
    },

    journalDirectionToggleOptions() {
      return [
        { value: 'all', label: this.tLabel('all', 'Tous'), icon: 'mdi-swap-vertical' },
        { value: 'in', label: this.tLabel('movement_in', 'Entrées (IN)'), icon: 'mdi-arrow-down-bold' },
        { value: 'out', label: this.tLabel('movement_out', 'Sorties (OUT)'), icon: 'mdi-arrow-up-bold' },
      ];
    },

    speciesTypeToggleOptions() {
      return [
        { value: 'all', label: this.tLabel('all', 'Tout'), icon: 'mdi-select-all' },
        { value: 'FishType', label: this.tLabel('FishType', 'Poissons'), icon: 'mdi-fish' },
        { value: 'GuanoType', label: this.tLabel('GuanoType', 'Guano'), icon: 'mdi-sprout' },
        { value: 'PackageType', label: this.tLabel('PackageType', 'Emballages'), icon: 'mdi-package-variant-closed' },
      ];
    },

    stockableTypeOptions() {
      return [
        { label: this.tLabel('all_articles', 'Tous les Articles'), value: null },
        { label: this.tLabel('FishType', 'Poissons (Frais & Congelés)'), value: 'FishType' },
        { label: this.tLabel('GuanoType', 'Guano & Sous-produits'), value: 'GuanoType' },
        { label: this.tLabel('PackageType', 'Emballages & Cartons'), value: 'PackageType' },
      ];
    },

    sortOptions() {
      return [
        { label: this.tLabel('sort_by_date', 'Date Réception (Récents)'), value: 'date' },
        { label: this.tLabel('status', 'Statut'), value: 'status' },
        { label: this.tLabel('sort_by_rem_weight', 'Poids Restant (Décroissant)'), value: 'rem_weight' },
        { label: this.tLabel('sort_by_lot', 'N° de Suivi de Réception'), value: 'lot' },
        { label: this.tLabel('sort_by_age', 'Âge du N° de Suivi'), value: 'age' },
        { label: this.tLabel('sort_by_valuation', 'Valorisation Stock'), value: 'valuation' },
        { label: this.tLabel('package_count', 'Cartons'), value: 'boxes' },
        { label: this.tLabel('suppliers', 'Fournisseurs'), value: 'supplier' },
      ];
    },

    densityOptions() {
      return [
        { value: 'spacious', label: this.tLabel('table_density_spacious', 'Spacieux'), icon: 'mdi-view-headline' },
        { value: 'comfortable', label: this.tLabel('table_density_comfortable', 'Confortable'), icon: 'mdi-table-row' },
        { value: 'compact', label: this.tLabel('table_density_compact', 'Compact'), icon: 'mdi-table-row-height' },
      ];
    },

    articleTypeOptions() {
      return [
        {
          value: 'FishType',
          label: this.tLabel('stockable_fishtype', 'Poissons & Espèces'),
          icon: 'mdi-fish',
          color: '#a21ee5',
        },
        {
          value: 'GuanoType',
          label: this.tLabel('stockable_guanotype', 'Guano'),
          icon: 'mdi-grain',
          color: '#6D4C41',
        },
        {
          value: 'PackageType',
          label: this.tLabel('stockable_packagetype', 'Emballages & Cartons'),
          icon: 'mdi-package-variant',
          color: '#00897B',
        },
      ];
    },

    filteredTimelineEvents() {
      const list = this.traceabilityTimelineData?.timeline || this.traceabilityActiveLotData?.timeline || [];
      if (!list.length) return [];
      let res = list;
      if (this.traceabilityTimelineFilter === 'inflow') {
        res = list.filter(e => e.is_inflow);
      } else if (this.traceabilityTimelineFilter === 'outflow') {
        res = list.filter(e => !e.is_inflow && e.type !== 'transfer');
      } else if (this.traceabilityTimelineFilter === 'transfer') {
        res = list.filter(e => e.type === 'transfer');
      } else if (this.traceabilityTimelineFilter === 'shipping') {
        res = list.filter(e => e.event_action === 'outflow_shipping');
      } else if (this.traceabilityTimelineFilter === 'production') {
        res = list.filter(e => e.event_action === 'outflow_production');
      }
      if (this.traceabilityTimelineSortOrder === 'desc') {
        return [...res].reverse();
      }
      return res;
    },

    allArticlesSelectedInVoucher() {
      if (!this.traceabilityArticlesList.length) return false;
      return this.selectedTraceabilityArticleIds.length === this.traceabilityArticlesList.length;
    },

    someArticlesSelectedInVoucher() {
      return this.selectedTraceabilityArticleIds.length > 0 && !this.allArticlesSelectedInVoucher;
    },

    selectedArticlesSummary() {
      const selected = this.traceabilityArticlesList.filter(a => this.selectedTraceabilityArticleIds.includes(a.id));
      const initW = selected.reduce((sum, a) => sum + (Number(a.initial_weight) || 0), 0);
      const remW = selected.reduce((sum, a) => sum + (Number(a.remaining_weight) || 0), 0);
      const val = selected.reduce((sum, a) => sum + (Number(a.total_price) || 0), 0);
      return {
        count: selected.length,
        initial_weight: initW,
        remaining_weight: remW,
        exited_weight: Math.max(0, initW - remW),
        total_valuation: val,
      };
    },

    hasActiveFilters() {
      return Boolean(
        (this.searchQuery && this.searchQuery.trim().length > 0) ||
        this.filterStatus !== 'in_stock' ||
        (this.selectedWarehouseIds && this.selectedWarehouseIds.length > 0) ||
        this.filterStockableType ||
        (this.filterStockableTypes && this.filterStockableTypes.length > 0) ||
        this.sortBy !== 'date'
      );
    },

    activeFilterCount() {
      let count = 0;
      if (this.searchQuery && this.searchQuery.trim().length > 0) count++;
      if (this.filterStatus && this.filterStatus !== 'in_stock') count++;
      if (this.selectedWarehouseIds && this.selectedWarehouseIds.length > 0) count += this.selectedWarehouseIds.length;
      if (this.filterStockableType) count++;
      if (this.filterStockableTypes && this.filterStockableTypes.length > 0) count += this.filterStockableTypes.length;
      if (this.sortBy && this.sortBy !== 'date') count++;
      return count;
    },

    allHeaders() {
      return [
        { title: '', key: 'expand', sortable: false, width: 40, fixed: true },
        { title: this.tLabel('lot_number', 'N° Suivi Réception'), key: 'lot_number', align: 'left', sortable: true },
        { title: this.tLabel('status', 'Statut'), key: 'status', align: 'center', sortable: true },
        { title: this.tLabel('date', 'Réception & Âge'), key: 'date', align: 'center', sortable: true },
        { title: (this.tLabel('suppliers', 'Fournisseur') + ' / ' + this.tLabel('boat_fishery', 'Bateau')), key: 'supplier', align: 'left', sortable: true },
        { title: this.tLabel('chamber_location', 'Chambre Froide'), key: 'chamber', align: 'center', sortable: true },
        { title: this.tLabel('contained_species', 'Espèces / Articles'), key: 'species', align: 'left', sortable: true },
        { title: (this.tLabel('remaining', 'Solde en Stock') + ' (Kg)'), key: 'rem_weight', align: 'right', sortable: true },
        { title: this.tLabel('package_count', 'Cartons'), key: 'boxes', align: 'center', sortable: true },
        { title: (this.tLabel('total_price', 'Valeur') + ' & ' + this.tLabel('wap', 'PMP')), key: 'valuation', align: 'right', sortable: true },
        { title: this.tLabel('actions', 'Actions'), key: 'actions', align: 'center', sortable: false, fixed: true, width: 144 },
      ];
    },

    headers() {
      const all = this.allHeaders || [];
      const hiddenSet = new Set(this.hiddenColumns || []);
      if (!this.columnOrder) {
        return all.filter(h => h.fixed || !hiddenSet.has(h.key));
      }
      const map = Object.fromEntries(all.map(h => [h.key, h]));
      const fixed = all.filter(h => h.fixed);
      const ordered = this.columnOrder
        .filter(k => map[k] && !map[k].fixed && !hiddenSet.has(k))
        .map(k => map[k]);
      const pinState = this.pinState || {};
      return [
        fixed[0],
        ...ordered.filter(h => pinState[h.key] === 'left'),
        ...ordered.filter(h => !pinState[h.key]),
        ...ordered.filter(h => pinState[h.key] === 'right'),
        fixed[fixed.length - 1],
      ].filter(Boolean);
    },

    colFilteredItems() {
      return this.filteredLots || [];
    },

    selectedSet() {
      return new Set(this.selected || []);
    },

    selectAll: {
      get() {
        const total = this.filteredLots?.length || 0;
        return total > 0 && (this.selected?.length || 0) === total;
      },
      set(val) {
        if (val) {
          this.selected = (this.filteredLots || []).map(l => l.lot_number);
        } else {
          this.selected = [];
        }
      }
    },

    isAllLotsExpanded() {
      return this.lots.length > 0 && this.lots.every(l => this.expandedLots[l.lot_number]);
    },

    isAllExpanded() {
      return this.isAllLotsExpanded;
    },

    expandedLotsCount() {
      return Object.values(this.expandedLots).filter(Boolean).length;
    },

    // 1. Stock Par Lot: Filtered Lots via Header Multi-Column Filters
    filteredLots() {
      let list = this.lots || [];
      const f = this.lotColFilters;

      // 1. Lot Number
      if (f.lot_number && f.lot_number.length > 0) {
        const set = new Set(f.lot_number.map(String));
        list = list.filter(l => set.has(String(l.lot_number)));
      }

      // 2. Status
      if (f.status && f.status.length > 0) {
        const set = new Set(f.status);
        list = list.filter(l => set.has(l.status));
      }

      // 3. Reception Date
      if (f.date && f.date.length > 0) {
        const set = new Set(f.date);
        list = list.filter(l => {
          const dStr = l.first_date ? this.main.formateDate(l.first_date) : '-';
          return set.has(dStr);
        });
      }

      // 4. Supplier
      if (f.supplier && f.supplier.length > 0) {
        const set = new Set(f.supplier.map(s => String(s).toLowerCase().trim()));
        list = list.filter(l => {
          const sup = String(l.supplier_name || '').toLowerCase().trim();
          return set.has(sup);
        });
      }

      // 5. Chamber Location
      if (f.chamber && f.chamber.length > 0) {
        const set = new Set(f.chamber);
        list = list.filter(l => {
          if (set.has(l.primary_warehouse)) return true;
          if (Array.isArray(l.warehouses)) {
            return l.warehouses.some(w => set.has(typeof w === 'object' ? w.name : w));
          }
          return false;
        });
      }

      // 6. Species / Articles
      if (f.species && f.species.length > 0) {
        const set = new Set(f.species);
        list = list.filter(l => {
          return (l.species_list || []).some(sp => set.has(sp));
        });
      }

      // 7. Stock Balance Weight Tiers
      if (f.rem_weight && f.rem_weight.length > 0) {
        const set = new Set(f.rem_weight);
        list = list.filter(l => set.has(this.getWeightTier(l.remaining_weight)));
      }

      // 8. Boxes Tiers
      if (f.boxes && f.boxes.length > 0) {
        const set = new Set(f.boxes);
        list = list.filter(l => set.has(this.getBoxesTier(l.remaining_boxes)));
      }

      // 9. Valuation Tiers
      if (f.valuation && f.valuation.length > 0) {
        const set = new Set(f.valuation);
        list = list.filter(l => set.has(this.getValuationTier(l.total_valuation)));
      }

      // Apply Multi-Sort if active
      if (this.colSorts && this.colSorts.length > 0) {
        list = [...list].sort((a, b) => {
          for (const { key, dir } of this.colSorts) {
            let va, vb;
            if (key === 'lot_number') { va = a.lot_number; vb = b.lot_number; }
            else if (key === 'status') { va = a.status; vb = b.status; }
            else if (key === 'date') { va = a.first_date; vb = b.first_date; }
            else if (key === 'supplier') { va = a.supplier_name; vb = b.supplier_name; }
            else if (key === 'chamber') { va = a.primary_warehouse; vb = b.primary_warehouse; }
            else if (key === 'species') { va = (a.species_list || []).join(', '); vb = (b.species_list || []).join(', '); }
            else if (key === 'rem_weight') { va = Number(a.remaining_weight || 0); vb = Number(b.remaining_weight || 0); }
            else if (key === 'boxes') { va = Number(a.remaining_boxes || 0); vb = Number(b.remaining_boxes || 0); }
            else if (key === 'valuation') { va = Number(a.total_valuation || 0); vb = Number(b.total_valuation || 0); }
            else { va = a[key]; vb = b[key]; }

            if (va == null) va = '';
            if (vb == null) vb = '';
            if (typeof va === 'number' && typeof vb === 'number') {
              if (va !== vb) return dir === 'asc' ? va - vb : vb - va;
            } else {
              const c = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
              if (c !== 0) return dir === 'asc' ? c : -c;
            }
          }
          return 0;
        });
      }

      return list;
    },

    hasActiveLotColFilters() {
      return Object.values(this.lotColFilters).some(arr => arr && arr.length > 0);
    },

    activeLotColFiltersCount() {
      return Object.values(this.lotColFilters).filter(arr => arr && arr.length > 0).length;
    },

    pageFilteredWeight() {
      return (this.filteredLots || []).reduce((acc, l) => acc + (parseFloat(l.remaining_weight) || 0), 0);
    },

    pageFilteredValuation() {
      return (this.filteredLots || []).reduce((acc, l) => acc + (parseFloat(l.total_valuation) || 0), 0);
    },

    pageFilteredBoxes() {
      return (this.filteredLots || []).reduce((acc, l) => acc + (parseFloat(l.remaining_boxes) || 0), 0);
    },

    warehousesWithStockList() {
      return this.chambersList.filter(c => (c.total_weight > 0 || c.total_stock > 0));
    },

    occupiedChambersCount() {
      return (this.filteredChambers || []).filter(c => c.total_weight > 0).length;
    },

    companyChambersCount() {
      return (this.chambersList || []).filter(c => (c.stock_type || 'company') === 'company').length;
    },

    thirdPartyChambersCount() {
      return (this.chambersList || []).filter(c => c.stock_type === 'third_party').length;
    },

    filteredChambers() {
      let list = this.chambersList || [];
      if (this.stockRegime === 'company') {
        list = list.filter(c => (c.stock_type || 'company') !== 'third_party');
      } else if (this.stockRegime === 'third_party') {
        list = list.filter(c => c.stock_type === 'third_party');
      } else if (this.chamberStockTypeFilter && this.chamberStockTypeFilter !== 'all') {
        list = list.filter(c => (c.stock_type || 'company') === this.chamberStockTypeFilter);
      }
      if (this.selectedClientId) {
        list = list.filter(c => Number(c.client_id) === this.selectedClientId);
      } else if (this.selectedSupplierId) {
        list = list.filter(c => Number(c.supplier_id) === this.selectedSupplierId);
      }
      if (!this.chamberSearch) return list;
      const q = this.chamberSearch.toLowerCase();
      return list.filter(c => (
        (c.name && c.name.toLowerCase().includes(q)) ||
        (c.category_name && c.category_name.toLowerCase().includes(q)) ||
        (c.client_name && c.client_name.toLowerCase().includes(q)) ||
        (c.supplier_name && c.supplier_name.toLowerCase().includes(q)) ||
        (c.partner_name && c.partner_name.toLowerCase().includes(q))
      ));
    },

    companyOverviewChambers() {
      return (this.filteredChambers || []).filter(c => (c.stock_type || 'company') !== 'third_party');
    },

    thirdPartyOverviewChambers() {
      return (this.filteredChambers || []).filter(c => c.stock_type === 'third_party');
    },

    partnerGroupedOverviewChambers() {
      return this.groupChambersByPartner(this.thirdPartyOverviewChambers);
    },

    chambersOverviewSections() {
      const sections = [];
      const companyChs = this.companyOverviewChambers || [];
      const tpChs = this.thirdPartyOverviewChambers || [];

      if (this.stockRegime !== 'third_party' && companyChs.length) {
        sections.push({
          key: 'overview_company',
          regime: 'company',
          title: this.tLabel('company_stock', 'Company Stock'),
          icon: 'mdi-factory',
          color: '#a21ee5',
          chambersCount: companyChs.length,
          total_weight: companyChs.reduce((s, c) => s + Number(c.total_weight || 0), 0),
          total_boxes: companyChs.reduce((s, c) => s + Number(c.total_boxes || 0), 0),
          total_valuation: companyChs.reduce((s, c) => s + Number(c.valuation || 0), 0),
          sejour_amount: companyChs.reduce((s, c) => s + Number(c.sejour_amount || 0), 0),
          subgroups: [{ key: 'ov_co_flat', partnerHeader: null, chambers: companyChs }],
        });
      }

      if (this.stockRegime !== 'company' && tpChs.length) {
        const grouped = this.groupClientChambersByPartner ? (this.partnerGroupedOverviewChambers || []) : [];
        sections.push({
          key: 'overview_third_party',
          regime: 'third_party',
          title: this.tLabel('client_partner_stock', 'Client / Partner Stock'),
          icon: 'mdi-account-group-outline',
          color: '#00838F',
          chambersCount: tpChs.length,
          partnersCount: grouped.length,
          total_weight: tpChs.reduce((s, c) => s + Number(c.total_weight || 0), 0),
          total_boxes: tpChs.reduce((s, c) => s + Number(c.total_boxes || 0), 0),
          total_valuation: tpChs.reduce((s, c) => s + Number(c.valuation || 0), 0),
          sejour_amount: tpChs.reduce((s, c) => s + Number(c.sejour_amount || 0), 0),
          subgroups: this.groupClientChambersByPartner
            ? grouped.map(pg => ({ key: pg.key, partnerHeader: pg, chambers: pg.chambers }))
            : [{ key: 'ov_tp_flat', partnerHeader: null, chambers: tpChs }],
        });
      }

      return sections;
    },

    filteredSpecies() {
      let list = this.speciesList;
      if (this.speciesFilterType && this.speciesFilterType !== 'all') {
        list = list.filter(s => s.stockable_type === this.speciesFilterType);
      }
      if (this.speciesSearch) {
        const q = this.speciesSearch.toLowerCase();
        list = list.filter(s => (
          (s.article_name && s.article_name.toLowerCase().includes(q)) ||
          (s.family_name && s.family_name.toLowerCase().includes(q)) ||
          (s.process_name && s.process_name.toLowerCase().includes(q))
        ));
      }

      // Multi-column header filters for Species
      const f = this.speciesColFilters;
      if (f.article_name && f.article_name.length > 0) {
        const set = new Set(f.article_name);
        list = list.filter(s => set.has(s.article_name));
      }
      if (f.family_name && f.family_name.length > 0) {
        const set = new Set(f.family_name);
        list = list.filter(s => set.has(s.family_name));
      }
      if (f.process_name && f.process_name.length > 0) {
        const set = new Set(f.process_name);
        list = list.filter(s => set.has(s.process_name));
      }
      if (f.rem_weight && f.rem_weight.length > 0) {
        const set = new Set(f.rem_weight);
        list = list.filter(s => set.has(this.getWeightTier(s.total_weight)));
      }
      if (f.boxes && f.boxes.length > 0) {
        const set = new Set(f.boxes);
        list = list.filter(s => set.has(this.getBoxesTier(s.total_boxes)));
      }
      if (f.wap && f.wap.length > 0) {
        const set = new Set(f.wap);
        list = list.filter(s => set.has(this.getWapTier(s.wap)));
      }
      if (f.valuation && f.valuation.length > 0) {
        const set = new Set(f.valuation);
        list = list.filter(s => set.has(this.getValuationTier(s.total_valuation)));
      }

      return list;
    },

    hasActiveSpeciesColFilters() {
      return Object.values(this.speciesColFilters).some(arr => arr && arr.length > 0);
    },

    activeSpeciesColFiltersCount() {
      return Object.values(this.speciesColFilters).filter(arr => arr && arr.length > 0).length;
    },

    filteredJournalList() {
      let list = this.journalList;
      if (this.journalSearch) {
        const q = this.journalSearch.toLowerCase();
        list = list.filter(m => (
          (m.lot_number && String(m.lot_number).toLowerCase().includes(q)) ||
          (m.article_name && m.article_name.toLowerCase().includes(q)) ||
          (m.warehouse_name && m.warehouse_name.toLowerCase().includes(q)) ||
          (m.partner_name && m.partner_name.toLowerCase().includes(q)) ||
          (m.source_type && m.source_type.toLowerCase().includes(q)) ||
          (m.source_id && String(m.source_id).includes(q))
        ));
      }

      // Multi-column header filters for Journal
      const f = this.journalColFilters;
      if (f.date && f.date.length > 0) {
        const set = new Set(f.date);
        list = list.filter(m => {
          const dStr = m.date ? this.main.formateDate(m.date) : '-';
          return set.has(dStr);
        });
      }
      if (f.direction && f.direction.length > 0) {
        const set = new Set(f.direction);
        list = list.filter(m => set.has(m.direction));
      }
      if (f.lot_number && f.lot_number.length > 0) {
        const set = new Set(f.lot_number.map(String));
        list = list.filter(m => set.has(String(m.lot_number)));
      }
      if (f.article_name && f.article_name.length > 0) {
        const set = new Set(f.article_name);
        list = list.filter(m => set.has(m.article_name));
      }
      if (f.warehouse_name && f.warehouse_name.length > 0) {
        const set = new Set(f.warehouse_name);
        list = list.filter(m => set.has(m.warehouse_name));
      }
      if (f.source_type && f.source_type.length > 0) {
        const set = new Set(f.source_type);
        list = list.filter(m => set.has(m.source_type));
      }
      if (f.partner_name && f.partner_name.length > 0) {
        const set = new Set(f.partner_name);
        list = list.filter(m => set.has(m.partner_name));
      }
      if (f.weight && f.weight.length > 0) {
        const set = new Set(f.weight);
        list = list.filter(m => set.has(this.getWeightTier(m.weight)));
      }
      if (f.boxes && f.boxes.length > 0) {
        const set = new Set(f.boxes);
        list = list.filter(m => set.has(this.getBoxesTier(m.boxes)));
      }

      return list;
    },

    paginatedJournalList() {
      const start = (this.journalPage - 1) * this.journalPerPage;
      return this.filteredJournalList.slice(start, start + this.journalPerPage);
    },

    journalTotalPages() {
      return Math.max(1, Math.ceil(this.filteredJournalList.length / this.journalPerPage));
    },

    hasActiveJournalColFilters() {
      return Object.values(this.journalColFilters).some(arr => arr && arr.length > 0);
    },

    activeJournalColFiltersCount() {
      return Object.values(this.journalColFilters).filter(arr => arr && arr.length > 0).length;
    },

    dashChartSeries() {
      const datesMap = {};
      this.journalList.forEach(m => {
        const d = m.date ? m.date.substring(0, 10) : 'Autre';
        if (!datesMap[d]) datesMap[d] = { in: 0, out: 0 };
        if (m.direction === 'IN') datesMap[d].in += m.weight || 0;
        else datesMap[d].out += m.weight || 0;
      });
      const sortedKeys = Object.keys(datesMap).sort();
      return [
        { name: this.tLabel('movement_in', 'Entrées (IN) Kg'), data: sortedKeys.map(k => Math.round(datesMap[k].in)) },
        { name: this.tLabel('movement_out', 'Sorties (OUT) Kg'), data: sortedKeys.map(k => Math.round(datesMap[k].out)) },
      ];
    },

    dashChartOptions() {
      const datesMap = {};
      this.journalList.forEach(m => {
        const d = m.date ? m.date.substring(0, 10) : 'Autre';
        datesMap[d] = true;
      });
      const sortedKeys = Object.keys(datesMap).sort();
      return {
        chart: { type: 'area', background: 'transparent', toolbar: { show: false } },
        colors: ['#00897B', '#D32F2F'],
        dataLabels: { enabled: false },
        stroke: { curve: 'smooth', width: 2 },
        xaxis: {
          categories: sortedKeys.map(d => this.main.formateDate(d)),
          labels: { style: { colors: '#888', fontSize: '11px' } },
        },
        yaxis: {
          labels: {
            formatter: val => this.main.formatDisplayNumber(val) + ' Kg',
            style: { colors: '#888' },
          },
        },
        tooltip: { y: { formatter: val => this.main.formatDisplayNumber(val) + ' Kg' } },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    speciesPieSeries() {
      return this.speciesList.slice(0, 8).map(s => Math.round(s.total_weight));
    },

    speciesPieOptions() {
      return {
        chart: { type: 'donut', background: 'transparent' },
        labels: this.speciesList.slice(0, 8).map(s => s.article_name),
        colors: ['#a21ee5', '#00897B', '#1E88E5', '#FB8C00', '#6D4C41', '#E91E63', '#00ACC1', '#43A047'],
        dataLabels: { enabled: false },
        legend: { position: 'bottom', fontSize: '11px' },
        tooltip: { y: { formatter: val => this.main.formatDisplayNumber(val) + ' Kg' } },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    chambersBarSeries() {
      const active = this.chambersList.filter(c => c.total_weight > 0).slice(0, 10);
      return [{
        name: this.tLabel('remaining_weight_label', 'Poids en Stock (Kg)'),
        data: active.map(c => Math.round(c.total_weight)),
      }];
    },

    chambersBarOptions() {
      const active = this.chambersList.filter(c => c.total_weight > 0).slice(0, 10);
      return {
        chart: { type: 'bar', background: 'transparent', toolbar: { show: false } },
        plotOptions: { bar: { horizontal: true, borderRadius: 6, dataLabels: { position: 'top' } } },
        colors: ['#a21ee5'],
        xaxis: {
          categories: active.map(c => c.name),
          labels: { formatter: v => this.main.formatDisplayNumber(v) + ' Kg' },
        },
        dataLabels: {
          enabled: true,
          formatter: val => this.main.formatDisplayNumber(val) + ' Kg',
          style: { fontSize: '10px', colors: ['#fff'] },
          offsetX: 30,
        },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    analyticsPresetOptions() {
      return [
        { label: this.tLabel('preset_today', 'Aujourd\'hui'), value: 'today' },
        { label: '7J', value: '7d' },
        { label: '30J', value: '30d' },
        { label: this.tLabel('preset_this_month', 'Ce Mois'), value: 'this_month' },
        { label: this.tLabel('preset_last_month', 'Mois Dernier'), value: 'last_month' },
        { label: '90J', value: '90d' },
        { label: this.tLabel('preset_this_year', 'Cette Année'), value: 'this_year' },
        { label: this.tLabel('preset_all_time', 'Tout'), value: 'all' },
      ];
    },

    analyticsGranularityOptions() {
      return [
        { label: this.tLabel('daily', 'Par Jour'), value: 'daily', icon: 'mdi-calendar-today' },
        { label: this.tLabel('weekly', 'Par Semaine'), value: 'weekly', icon: 'mdi-calendar-week' },
        { label: this.tLabel('monthly', 'Par Mois'), value: 'monthly', icon: 'mdi-calendar-month' },
      ];
    },

    analyticsChartTypeOptions() {
      return [
        { label: this.tLabel('area_spline', 'Aires Spline'), value: 'area', icon: 'mdi-chart-areaspline' },
        { label: this.tLabel('bar_columns', 'Colonnes'), value: 'bar', icon: 'mdi-chart-bar' },
        { label: this.tLabel('line_curves', 'Courbes'), value: 'line', icon: 'mdi-chart-line' },
      ];
    },

    displayAnalyticsRangeText() {
      if (!this.analyticsDateRange?.start || !this.analyticsDateRange?.end) {
        return this.tLabel('select_date_range', 'Sélectionnez une période');
      }
      const s = moment(this.analyticsDateRange.start).format('DD/MM/YYYY');
      const e = moment(this.analyticsDateRange.end).format('DD/MM/YYYY');
      return s === e ? s : `${s} → ${e}`;
    },

    analyticsMetricToggleOptions() {
      return [
        { label: this.tLabel('inflow_vs_outflow', 'Flux (IN / OUT)'), value: 'flows', icon: 'mdi-swap-vertical' },
        { label: this.tLabel('cumulative_balance', 'Stock Cumulé'), value: 'cumulative', icon: 'mdi-chart-bell-curve-cumulative' },
        { label: this.tLabel('valuation_flow', 'Valorisation (Dh)'), value: 'valuation', icon: 'mdi-cash-multiple' },
        { label: this.tLabel('boxes_flow', 'Colis & Cartons'), value: 'boxes', icon: 'mdi-package-variant-closed' },
      ];
    },

    analyticsSpeciesMetricOptions() {
      return [
        { label: this.tLabel('by_weight', 'Poids (Kg)'), value: 'weight', icon: 'mdi-scale' },
        { label: this.tLabel('by_valuation', 'Valeur (Dh)'), value: 'valuation', icon: 'mdi-cash' },
      ];
    },

    analyticsAgingMetricOptions() {
      return [
        { label: this.tLabel('by_weight', 'Poids (Kg)'), value: 'weight', icon: 'mdi-scale' },
        { label: this.tLabel('by_valuation', 'Valeur (Dh)'), value: 'valuation', icon: 'mdi-cash' },
      ];
    },

    analyticsTableTabOptions() {
      return [
        { label: this.tLabel('timeline_journal', 'Flux Chronologiques'), value: 'timeline', icon: 'mdi-calendar-clock' },
        { label: this.tLabel('species_matrix', 'Matrice par Espèce'), value: 'species', icon: 'mdi-fish' },
        { label: this.tLabel('chambers_performance', 'Bilan des Chambres'), value: 'chambers', icon: 'mdi-snowflake' },
        { label: this.tLabel('partners_logistics', 'Partenaires (Fournisseurs / Clients)'), value: 'partners', icon: 'mdi-domain' },
      ];
    },

    analyticsTimelineSeries() {
      const tl = this.analyticsData?.timeline || [];
      if (this.analyticsChartMetric === 'cumulative') {
        return [{
          name: this.tLabel('cumulative_balance', 'Stock Cumulé (Kg)'),
          data: tl.map(t => Math.round(t.cumulative_net_weight)),
        }];
      }
      if (this.analyticsChartMetric === 'valuation') {
        return [
          { name: this.tLabel('financial_inflow', 'Valeur Entrées (Dh)'), data: tl.map(t => Math.round(t.in_valuation)) },
          { name: this.tLabel('financial_outflow', 'Valeur Sorties (Dh)'), data: tl.map(t => Math.round(t.out_valuation)) },
          { name: this.tLabel('net_valuation_var', 'Variation Nette (Dh)'), data: tl.map(t => Math.round(t.in_valuation - t.out_valuation)) },
        ];
      }
      if (this.analyticsChartMetric === 'boxes') {
        return [
          { name: this.tLabel('boxes_in', 'Cartons Entrants'), data: tl.map(t => Math.round(t.in_boxes)) },
          { name: this.tLabel('boxes_out', 'Cartons Sortants'), data: tl.map(t => Math.round(t.out_boxes)) },
          { name: this.tLabel('boxes_net', 'Solde Net Cartons'), data: tl.map(t => Math.round(t.in_boxes - t.out_boxes)) },
        ];
      }
      // Default: 'flows'
      return [
        { name: this.tLabel('movement_in', 'Entrées (IN) Kg'), data: tl.map(t => Math.round(t.in_weight)) },
        { name: this.tLabel('movement_out', 'Sorties (OUT) Kg'), data: tl.map(t => Math.round(t.out_weight)) },
        { name: this.tLabel('net_balance', 'Solde Net Kg'), data: tl.map(t => Math.round(t.net_weight)) },
      ];
    },

    analyticsTimelineOptions() {
      const tl = this.analyticsData?.timeline || [];
      const gran = this.analyticsGranularity || 'daily';
      const categories = tl.map(t => {
        if (!t.date) return '-';
        if (gran === 'monthly') return moment(t.date).format('MMM YYYY');
        if (gran === 'weekly') return 'Sem. ' + moment(t.date).format('DD/MM');
        return moment(t.date).format('DD/MM/YYYY');
      });

      let colors = ['#00897B', '#D32F2F', '#a21ee5'];
      if (this.analyticsChartMetric === 'cumulative') {
        colors = ['#a21ee5'];
      } else if (this.analyticsChartMetric === 'valuation') {
        colors = ['#00897B', '#E65100', '#a21ee5'];
      } else if (this.analyticsChartMetric === 'boxes') {
        colors = ['#6D4C41', '#E53935', '#a21ee5'];
      }

      const chartType = this.analyticsChartType || 'area';

      return {
        chart: {
          type: chartType,
          background: 'transparent',
          toolbar: { show: true, tools: { download: true, zoom: false, pan: false } },
          stacked: false,
        },
        colors,
        dataLabels: { enabled: false },
        stroke: { curve: 'smooth', width: chartType === 'bar' ? 0 : 2.5 },
        plotOptions: {
          bar: {
            horizontal: false,
            columnWidth: '55%',
            borderRadius: 4,
          },
        },
        fill: {
          type: chartType === 'area' ? 'gradient' : 'solid',
          gradient: {
            shadeIntensity: 1,
            opacityFrom: 0.45,
            opacityTo: 0.05,
            stops: [0, 95, 100],
          },
        },
        xaxis: {
          categories,
          labels: { style: { colors: '#888', fontSize: '11px' } },
        },
        yaxis: {
          labels: {
            formatter: val => {
              if (this.analyticsChartMetric === 'valuation') return this.main.formatDisplayNumber(val) + ' Dh';
              if (this.analyticsChartMetric === 'boxes') return this.main.formatDisplayNumber(val) + ' c';
              return this.main.formatDisplayNumber(val) + ' Kg';
            },
            style: { colors: '#888' },
          },
        },
        tooltip: {
          y: {
            formatter: val => {
              if (this.analyticsChartMetric === 'valuation') return this.main.formatDisplayNumber(val) + ' ' + this.main.currency;
              if (this.analyticsChartMetric === 'boxes') return this.main.formatDisplayNumber(val) + ' ' + this.tLabel('boxes', 'caisses');
              return this.main.formatDisplayNumber(val) + ' Kg';
            },
          },
        },
        legend: { position: 'top', horizontalAlign: 'right', fontSize: '12px', fontWeight: 600 },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    analyticsAgingDonutSeries() {
      const buckets = this.analyticsData?.aging?.buckets || {};
      const metric = this.analyticsAgingMetric || 'weight';
      const f = buckets.fresh?.[metric] || 0;
      const o = buckets.optimal?.[metric] || 0;
      const w = buckets.warning?.[metric] || 0;
      const a = buckets.alert?.[metric] || 0;
      return [Math.round(f), Math.round(o), Math.round(w), Math.round(a)];
    },

    analyticsAgingDonutOptions() {
      const isVal = this.analyticsAgingMetric === 'valuation';
      const cur = this.main?.currency || 'Dh';
      return {
        chart: { type: 'donut', background: 'transparent' },
        labels: [
          '0 - 30 j (Frais)',
          '31 - 60 j (Normal)',
          '61 - 90 j (À surveiller)',
          '> 90 j (Critique / FIFO)',
        ],
        colors: ['#00897B', '#1E88E5', '#FB8C00', '#E53935'],
        dataLabels: { enabled: false },
        legend: { position: 'bottom', fontSize: '11px', fontWeight: 600 },
        tooltip: {
          y: {
            formatter: val => (isVal ? this.main.formatDisplayNumber(val) + ' ' + cur : this.main.formatDisplayNumber(val) + ' Kg'),
          },
        },
        plotOptions: {
          pie: {
            donut: {
              size: '65%',
              labels: {
                show: true,
                name: {
                  show: true,
                  fontSize: '12px',
                  fontWeight: 600,
                  color: this.main?.is_dark ? '#AAA' : '#666',
                  offsetY: -4,
                },
                value: {
                  show: true,
                  fontSize: '16px',
                  fontWeight: 800,
                  color: this.main?.is_dark ? '#FFF' : '#111',
                  offsetY: 4,
                  formatter: val => (isVal ? this.main.formatDisplayNumber(val) + ' ' + cur : this.main.formatDisplayNumber(val) + ' Kg'),
                },
                total: {
                  show: true,
                  label: this.tLabel('total_stock_value', 'Stock Total'),
                  fontSize: '12px',
                  fontWeight: 700,
                  color: this.main?.is_dark ? '#AAA' : '#666',
                  formatter: (w) => {
                    if (w && w.globals && w.globals.seriesTotals && w.globals.seriesTotals.length) {
                      const sum = w.globals.seriesTotals.reduce((a, b) => a + b, 0);
                      return isVal ? this.main.formatDisplayNumber(sum) + ' ' + cur : this.main.formatDisplayNumber(sum) + ' Kg';
                    }
                    const aging = this.analyticsData?.aging || {};
                    const total = isVal ? aging.total_valuation : aging.total_weight;
                    return isVal ? this.main.formatDisplayNumber(total) + ' ' + cur : this.main.formatDisplayNumber(total) + ' Kg';
                  },
                },
              },
            },
          },
        },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    analyticsSpeciesDonutSeries() {
      const list = this.analyticsData?.species || [];
      const isVal = this.analyticsSpeciesMetric === 'valuation';
      const items = list.filter(s => s != null).slice(0, 8);
      const values = items.map(s => Math.round(isVal ? (Number(s?.total_valuation) || 0) : (Number(s?.total_flow) || 0)));
      return values.length ? values : [0];
    },

    analyticsSpeciesDonutOptions() {
      const list = this.analyticsData?.species || [];
      const isVal = this.analyticsSpeciesMetric === 'valuation';
      const cur = this.main?.currency || 'Dh';
      const items = list.filter(s => s != null).slice(0, 8);
      const labels = items.map((s, idx) => {
        const name = s?.article_name || s?.name || s?.label || s?.designation;
        return name ? String(name) : (this.tLabel('species', 'Espèce') + ' #' + (idx + 1));
      });
      return {
        chart: { type: 'donut', background: 'transparent' },
        labels: labels.length ? labels : [this.tLabel('no_data', 'Aucune donnée')],
        colors: ['#a21ee5', '#00897B', '#1E88E5', '#FB8C00', '#6D4C41', '#E91E63', '#00ACC1', '#43A047'],
        dataLabels: { enabled: false },
        legend: { position: 'bottom', fontSize: '11px', fontWeight: 600 },
        tooltip: {
          y: {
            formatter: val => (isVal ? this.main.formatDisplayNumber(val) + ' ' + cur : this.main.formatDisplayNumber(val) + ' Kg'),
          },
        },
        plotOptions: {
          pie: {
            donut: {
              size: '65%',
              labels: {
                show: true,
                name: {
                  show: true,
                  fontSize: '12px',
                  fontWeight: 600,
                  color: this.main?.is_dark ? '#AAA' : '#666',
                  offsetY: -4,
                },
                value: {
                  show: true,
                  fontSize: '16px',
                  fontWeight: 800,
                  color: this.main?.is_dark ? '#FFF' : '#111',
                  offsetY: 4,
                  formatter: val => (isVal ? this.main.formatDisplayNumber(val) + ' ' + cur : this.main.formatDisplayNumber(val) + ' Kg'),
                },
                total: {
                  show: true,
                  label: isVal ? this.tLabel('total_price', 'Total Valeur') : this.tLabel('total_flow', 'Total Flux'),
                  fontSize: '12px',
                  fontWeight: 700,
                  color: this.main?.is_dark ? '#AAA' : '#666',
                  formatter: (w) => {
                    if (w && w.globals && w.globals.seriesTotals && w.globals.seriesTotals.length) {
                      const sum = w.globals.seriesTotals.reduce((a, b) => a + b, 0);
                      return isVal ? this.main.formatDisplayNumber(sum) + ' ' + cur : this.main.formatDisplayNumber(sum) + ' Kg';
                    }
                    const species = this.analyticsData?.species || [];
                    const total = species.reduce((acc, s) => acc + (isVal ? (s.total_valuation || 0) : (s.total_flow || 0)), 0);
                    return isVal ? this.main.formatDisplayNumber(total) + ' ' + cur : this.main.formatDisplayNumber(total) + ' Kg';
                  },
                },
              },
            },
          },
        },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    analyticsFamilyBarSeries() {
      const list = this.analyticsData?.families || [];
      return [
        { name: this.tLabel('movement_in', 'Entrées (IN) Kg'), data: list.map(f => Math.round(f.in_weight)) },
        { name: this.tLabel('movement_out', 'Sorties (OUT) Kg'), data: list.map(f => Math.round(f.out_weight)) },
      ];
    },

    analyticsFamilyBarOptions() {
      const list = this.analyticsData?.families || [];
      return {
        chart: { type: 'bar', background: 'transparent', toolbar: { show: false } },
        plotOptions: {
          bar: { horizontal: false, columnWidth: '45%', borderRadius: 4 },
        },
        colors: ['#00897B', '#D32F2F'],
        xaxis: {
          categories: list.map(f => f.label),
          labels: { style: { fontSize: '11px' } },
        },
        yaxis: {
          labels: { formatter: v => this.main.formatDisplayNumber(v) + ' Kg' },
        },
        dataLabels: { enabled: false },
        legend: { position: 'top', horizontalAlign: 'right' },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    analyticsChambersBarSeries() {
      const list = (this.analyticsData?.chambers || []).filter(c => (c.in_weight + c.out_weight) > 0).slice(0, 10);
      return [
        { name: this.tLabel('movement_in', 'Entrées (IN) Kg'), data: list.map(c => Math.round(c.in_weight)) },
        { name: this.tLabel('movement_out', 'Sorties (OUT) Kg'), data: list.map(c => Math.round(c.out_weight)) },
      ];
    },

    analyticsChambersBarOptions() {
      const list = (this.analyticsData?.chambers || []).filter(c => (c.in_weight + c.out_weight) > 0).slice(0, 10);
      return {
        chart: { type: 'bar', background: 'transparent', toolbar: { show: false } },
        plotOptions: { bar: { horizontal: true, borderRadius: 5, dataLabels: { position: 'top' } } },
        colors: ['#00897B', '#D32F2F'],
        xaxis: {
          categories: list.map(c => c.name),
          labels: { formatter: v => this.main.formatDisplayNumber(v) + ' Kg' },
        },
        dataLabels: { enabled: false },
        legend: { position: 'top', horizontalAlign: 'right' },
        theme: { mode: this.main?.is_dark ? 'dark' : 'light' },
      };
    },

    filteredAnalyticsTimeline() {
      const list = this.analyticsData?.timeline || [];
      if (!this.analyticsTableSearch) return list;
      const q = this.analyticsTableSearch.toLowerCase();
      return list.filter(t => (t.date || '').toLowerCase().includes(q));
    },

    filteredAnalyticsSpecies() {
      const list = this.analyticsData?.species || [];
      if (!this.analyticsTableSearch) return list;
      const q = this.analyticsTableSearch.toLowerCase();
      return list.filter(s => (s.article_name || '').toLowerCase().includes(q) || (s.stockable_type || '').toLowerCase().includes(q));
    },

    filteredAnalyticsChambers() {
      const list = this.analyticsData?.chambers || [];
      if (!this.analyticsTableSearch) return list;
      const q = this.analyticsTableSearch.toLowerCase();
      return list.filter(c => (c.name || '').toLowerCase().includes(q));
    },

    filteredAnalyticsSuppliers() {
      const list = this.analyticsData?.partners?.suppliers || [];
      if (!this.analyticsTableSearch) return list;
      const q = this.analyticsTableSearch.toLowerCase();
      return list.filter(p => (p.partner_name || '').toLowerCase().includes(q));
    },

    filteredAnalyticsClients() {
      const list = this.analyticsData?.partners?.clients || [];
      if (!this.analyticsTableSearch) return list;
      const q = this.analyticsTableSearch.toLowerCase();
      return list.filter(p => (p.partner_name || '').toLowerCase().includes(q));
    },
  },

  mounted() {
    this.columnOrder = this.allHeaders.filter(h => !h.fixed).map(h => h.key);
    if (this.loadTableConfig) this.loadTableConfig();
    this.restoreCachedWarehouses();
    this.fetchAllWarehouses();
    mitt.on('model-changed', this.onModelChanged);
  },
  activated() {
    mitt.on('model-changed', this.onModelChanged);
  },
  deactivated() {
    mitt.off('model-changed', this.onModelChanged);
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onModelChanged);
    if (this._refreshTimer) clearTimeout(this._refreshTimer);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },

  methods: {
    // Safe translation label resolver
    tLabel(key, fallback) {
      if (!key) return fallback || '';
      try {
        if (this.$te && this.$te(key)) {
          return this.$t(key);
        }
      } catch (e) { }
      return fallback || key;
    },

    // Restore cached warehouse selection from localStorage (Rule 3)
    restoreCachedWarehouses() {
      try {
        const cached = localStorage.getItem('last_selected_warehouses');
        if (cached) {
          const ids = JSON.parse(cached);
          if (Array.isArray(ids) && ids.length) {
            this.selectedWarehouseIds = ids;
          }
        }
      } catch (e) {
        console.error('Error restoring cached warehouses:', e);
      }
    },
    saveCachedWarehouses() {
      try {
        localStorage.setItem('last_selected_warehouses', JSON.stringify(this.selectedWarehouseIds));
      } catch (e) {
        console.error('Error saving cached warehouses:', e);
      }
    },

    // Real-time WebSocket sync (Rule 3 & Rule 5)
    onModelChanged(d) {
      const relevantModels = [
        'Warehouse', 'WarehouseBalance', 'WarehouseBalanceOperation',
        'Client', 'Supplier', 'FishTypeWap', 'SejourRate',
        'Charge', 'Production', 'Shipping',
        'DetailCharge', 'DetailProduction', 'DetailShipping',
        'WarehouseTransfer', 'Inventory',
      ];
      if (relevantModels.includes(d.model)) {
        if (this._refreshTimer) clearTimeout(this._refreshTimer);
        this._refreshTimer = setTimeout(() => {
          this.refreshActiveView(true);
          this.triggerSummarySnackbar({
            title: this.tLabel('stock_updated_notification', 'Stock Synchronisé en Temps Réel'),
            message: `${d.model} (${d.action || this.tLabel('updated', 'mise à jour')})`,
            color: '#a21ee5',
            icon: 'mdi-sync',
          });
        }, 700);
      }
      if (['Warehouse', 'Client', 'Supplier', 'SejourRate'].includes(d.model)) {
        this.fetchAllWarehouses(false);
        if (['Client', 'Supplier'].includes(d.model)) {
          if (d.model === 'Client' && this.auth?.client?.fetchClients) this.auth.client.fetchClients();
          if (d.model === 'Supplier' && this.auth?.supplier?.fetchSuppliers) this.auth.supplier.fetchSuppliers();
        }
      }
    },

    // =========================================================================
    // COMMAND CENTER GLOBAL CONTROLS, VALUATION MODES, PARTNER GROUPING & ROUTES
    // =========================================================================
    getActiveDashboardParams() {
      return {
        date: this.activeValuationDate,
        valuation_mode: this.valuationMode || 'auto',
        stock_regime: this.stockRegime || 'all',
        stock_type: this.hierarchicalStockType || 'all',
        warehouse_ids: this.selectedWarehouseIds && this.selectedWarehouseIds.length ? this.selectedWarehouseIds : null,
        client_id: this.selectedClientId || null,
        supplier_id: this.selectedSupplierId || null,
      };
    },

    onStockRegimeChange(newRegime) {
      const normalized = ['all', 'company', 'third_party'].includes(newRegime) ? newRegime : 'all';
      this.stockRegime = normalized;
      try {
        localStorage.setItem('wh_stock_regime', normalized);
      } catch (e) { }

      if (normalized === 'company' && this.selectedPartnerKey) {
        this.selectedPartnerKey = null;
        try { localStorage.removeItem('wh_selected_partner'); } catch (e) { }
      }

      if (this.selectedWarehouseIds && this.selectedWarehouseIds.length) {
        const validIds = new Set((this.filteredWarehouseSelectorOptions || []).map(w => w.id));
        const pruned = this.selectedWarehouseIds.filter(id => validIds.has(id));
        if (pruned.length !== this.selectedWarehouseIds.length) {
          this.selectedWarehouseIds = pruned;
          this.saveCachedWarehouses();
        }
      }

      this.refreshActiveView(true);
    },

    onPartnerFilterChange(partnerKey) {
      this.selectedPartnerKey = partnerKey || null;
      try {
        if (this.selectedPartnerKey) {
          localStorage.setItem('wh_selected_partner', this.selectedPartnerKey);
        } else {
          localStorage.removeItem('wh_selected_partner');
        }
      } catch (e) { }

      if (this.selectedPartnerKey && this.stockRegime === 'company') {
        this.stockRegime = 'third_party';
        try { localStorage.setItem('wh_stock_regime', 'third_party'); } catch (e) { }
      }

      this.refreshActiveView(true);
    },

    onGlobalStockTypeChange(newType) {
      this.hierarchicalStockType = newType || 'all';
      if (newType === 'fish') this.speciesFilterType = 'FishType';
      else if (newType === 'guano') this.speciesFilterType = 'GuanoType';
      else if (newType === 'emballage') this.speciesFilterType = 'PackageType';
      else this.speciesFilterType = 'all';
      this.refreshActiveView(true);
    },

    onValuationModeChange(mode) {
      this.valuationMode = mode || 'auto';
      try {
        localStorage.setItem('wh_valuation_mode', this.valuationMode);
      } catch (e) { }
      this.refreshActiveView(true);
      const modeMeta = this.valuationModeOptions.find(m => m.value === this.valuationMode);
      this.triggerSummarySnackbar({
        title: this.tLabel('valuation_rule_mode', 'Valuation Rule Mode'),
        message: `${modeMeta?.title || this.valuationMode} (${this.main.formateDate(this.activeValuationDate)})`,
        color: modeMeta?.color || '#a21ee5',
        icon: modeMeta?.icon || 'mdi-calculator-variant-outline',
      });
    },

    onValuationDatePresetChange(preset) {
      this.hierarchicalDatePreset = preset;
      if (preset === 'today') {
        this.hierarchicalCustomDate = '';
        this.valuationDatePickerModel = moment().toDate();
        this.valuationDateMenu = false;
        this.refreshActiveView(true);
      } else if (preset === 'inventory_20261101') {
        this.hierarchicalCustomDate = '2026-11-01';
        this.valuationDatePickerModel = moment('2026-11-01').toDate();
        this.valuationDateMenu = false;
        this.refreshActiveView(true);
      }
    },

    onValuationCalendarSelect(val) {
      if (!val) {
        this.clearValuationDateToToday();
        return;
      }
      const todayStr = moment().format('YYYY-MM-DD');
      let selectedStr = moment(val).format('YYYY-MM-DD');
      if (selectedStr > todayStr) {
        selectedStr = todayStr;
      }
      this.hierarchicalCustomDate = selectedStr;
      this.hierarchicalDatePreset = selectedStr === todayStr ? 'today' : 'custom';
      this.valuationDatePickerModel = moment(selectedStr).toDate();
      this.valuationDateMenu = false;
      this.refreshActiveView(true);
    },

    clearValuationDateToToday() {
      this.hierarchicalDatePreset = 'today';
      this.hierarchicalCustomDate = '';
      this.valuationDatePickerModel = moment().toDate();
      this.valuationDateMenu = false;
      this.refreshActiveView(true);
    },

    toggleGroupByPartner(val = null) {
      this.groupClientChambersByPartner = val !== null ? Boolean(val) : !this.groupClientChambersByPartner;
      try {
        localStorage.setItem('wh_group_by_partner', this.groupClientChambersByPartner ? 'true' : 'false');
      } catch (e) { }
    },

    togglePartnerGroupExpand(partnerKey) {
      const current = this.expandedPartnerGroups[partnerKey];
      this.expandedPartnerGroups = {
        ...this.expandedPartnerGroups,
        [partnerKey]: current === undefined ? false : !current,
      };
    },

    isPartnerGroupExpanded(partnerKey) {
      return this.expandedPartnerGroups[partnerKey] !== false;
    },

    groupChambersByPartner(chambers = []) {
      const groups = new Map();
      (chambers || []).forEach(c => {
        if (!c) return;
        const cId = c.client_id || c.client?.id;
        const sId = c.supplier_id || c.supplier?.id;
        let key = 'unassigned';
        let partnerType = null;
        let partnerId = null;
        let partnerName = this.tLabel('unassigned_partner', 'Partner Chambers');

        if (cId) {
          key = `client:${cId}`;
          partnerType = 'client';
          partnerId = Number(cId);
          partnerName = c.client_name || c.client?.name || c.partner_name || `#${cId}`;
        } else if (sId) {
          key = `supplier:${sId}`;
          partnerType = 'supplier';
          partnerId = Number(sId);
          partnerName = c.supplier_name || c.supplier?.name || c.partner_name || `#${sId}`;
        } else if (c.partner_name) {
          key = `named:${c.partner_name}`;
          partnerType = c.partner_type || 'client';
          partnerName = c.partner_name;
        }

        if (!groups.has(key)) {
          groups.set(key, {
            key,
            partner_type: partnerType,
            partner_id: partnerId,
            partner_name: partnerName,
            color: partnerType === 'supplier' ? '#E65100' : '#00838F',
            icon: partnerType === 'supplier' ? 'mdi-truck-delivery-outline' : 'mdi-account-tie-outline',
            chambers_count: 0,
            sejour_chambers_count: 0,
            total_weight: 0,
            total_boxes: 0,
            total_valuation: 0,
            sejour_amount: 0,
            sejour_manipulation_fee: 0,
            chambers: [],
          });
        }

        const g = groups.get(key);
        g.chambers.push(c);
        g.chambers_count += 1;
        if (c.has_sejour) g.sejour_chambers_count += 1;
        g.total_weight += Number(c.total_weight || 0);
        g.total_boxes += Number(c.total_boxes || 0);
        g.total_valuation += Number(c.total_valuation ?? c.valuation ?? 0);
        g.sejour_amount += Number(c.sejour_amount || 0);
        g.sejour_manipulation_fee += Number(c.sejour_manipulation_fee || 0);
      });

      return Array.from(groups.values()).sort((a, b) => b.total_weight - a.total_weight);
    },

    resetCommandCenterFilters() {
      this.stockRegime = 'all';
      this.selectedPartnerKey = null;
      this.selectedWarehouseIds = [];
      this.hierarchicalStockType = 'all';
      this.speciesFilterType = 'all';
      this.hierarchicalSelectedChamberId = null;
      this.selectedFloorplanChamberId = null;
      this.hierarchicalSearch = '';
      this.hierarchicalDatePreset = 'today';
      this.hierarchicalCustomDate = '';
      this.valuationDatePickerModel = moment().toDate();
      this.valuationMode = 'auto';
      try {
        localStorage.removeItem('wh_stock_regime');
        localStorage.removeItem('wh_selected_partner');
        localStorage.setItem('wh_valuation_mode', 'auto');
      } catch (e) { }
      this.saveCachedWarehouses();
      this.refreshActiveView(true);
    },

    goToWapConfig() {
      this.$router.push({ name: 'fish_management' });
    },

    goToWarehouseSejourConfig() {
      this.$router.push({ name: 'warehouse_management' });
    },

    goToStorageInvoices() {
      this.$router.push({ name: 'storage_invoices' });
    },

    isCompanyChamber(item) {
      if (!item) return true;
      return (item.stock_type || 'company') !== 'third_party';
    },

    getOwnershipMeta(item) {
      if (!item || (item.stock_type || 'company') !== 'third_party') {
        return {
          isCompany: true,
          label: this.tLabel('company_stock', 'Company Stock'),
          shortLabel: this.tLabel('stock_type_company_short', 'Company'),
          color: '#a21ee5',
          icon: 'mdi-factory',
        };
      }
      const cName = item.client_name || item.client?.name;
      const sName = item.supplier_name || item.supplier?.name;
      const pName = item.partner_name || cName || sName;
      if (item.supplier_id && !item.client_id) {
        return {
          isCompany: false,
          partnerType: 'supplier',
          label: pName ? `${this.tLabel('supplier', 'Supplier')}: ${pName}` : this.tLabel('supplier_held_stock', 'Supplier Stock'),
          shortLabel: pName || this.tLabel('supplier', 'Supplier'),
          color: '#E65100',
          icon: 'mdi-truck-delivery-outline',
        };
      }
      return {
        isCompany: false,
        partnerType: 'client',
        label: pName ? `${this.tLabel('client', 'Client')}: ${pName}` : this.tLabel('client_held_stock', 'Client Stock'),
        shortLabel: pName || this.tLabel('client', 'Client'),
        color: '#00838F',
        icon: 'mdi-account-tie-outline',
      };
    },

    formatWapDateRange(item) {
      if (!item) return '';
      if (item.wap_date_start && item.wap_date_end) {
        return `[${this.main.formateDate(item.wap_date_start)} .. ${this.main.formateDate(item.wap_date_end)}]`;
      }
      if (item.wap_date_start) {
        return `${this.tLabel('from_date', 'Since')} ${this.main.formateDate(item.wap_date_start)}`;
      }
      return '';
    },

    getWapBadgeMeta(item) {
      const src = item?.wap_source || 'historical';
      const scope = item?.wap_scope || 'historical';
      const rangeText = this.formatWapDateRange(item);
      const scopeLabel = scope === 'chamber'
        ? this.tLabel('chamber_rule', 'Chamber Rule')
        : (scope === 'global' ? this.tLabel('global_rule', 'Global Rule') : null);

      if (src === 'ongoing') {
        return {
          source: 'ongoing',
          label: this.tLabel('ongoing', 'Ongoing'),
          rangeText,
          scopeLabel,
          color: '#00897B',
          icon: 'mdi-infinity',
          isConfigured: true,
        };
      }
      if (src === 'dated') {
        return {
          source: 'dated',
          label: rangeText || this.tLabel('dated_rule', 'Dated'),
          rangeText,
          scopeLabel,
          color: '#1E88E5',
          icon: 'mdi-calendar-range',
          isConfigured: true,
        };
      }
      if (src === 'mixed') {
        return {
          source: 'mixed',
          label: this.tLabel('mixed_rules', 'Mixed WAP'),
          rangeText,
          scopeLabel,
          color: '#a21ee5',
          icon: 'mdi-layers-outline',
          isConfigured: true,
        };
      }
      return {
        source: 'historical',
        label: this.tLabel('historical', 'Historical'),
        rangeText: '',
        scopeLabel: null,
        color: '#78909C',
        icon: 'mdi-history',
        isConfigured: false,
      };
    },

    getSejourBadgeMeta(item) {
      if (!item || !item.has_sejour) {
        return {
          active: false,
          status: 'none',
          label: this.tLabel('no_sejour', 'No Séjour'),
          color: '#9E9E9E',
          rateText: '',
        };
      }
      const cur = this.main?.currency || 'Dh';
      const rate = Number(item.sejour_daily_rate || 0);
      const status = item.sejour_status || 'none';
      const statusLabel = status === 'ongoing'
        ? this.tLabel('sejour_ongoing', 'Ongoing')
        : (status === 'dated' ? this.tLabel('sejour_dated', 'Dated') : this.tLabel('sejour_active', 'Séjour Active'));
      return {
        active: status !== 'none',
        status,
        label: statusLabel,
        color: status === 'ongoing' ? '#00897B' : (status === 'dated' ? '#1E88E5' : '#FB8C00'),
        rateText: rate > 0 ? `${rate.toFixed(4)} ${cur}/Kg/j` : '',
      };
    },

    // Trigger Rule 5 Summary Snackbar with countdown
    triggerSummarySnackbar({ title, message, color = '#a21ee5', icon = 'mdi-check-circle', details = null }) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar.title = title;
      this.summarySnackbar.message = message;
      this.summarySnackbar.color = color;
      this.summarySnackbar.icon = icon;
      this.summarySnackbar.details = details;
      this.summarySnackbar.show = true;
      this.snackbarProgress = 100;
      const step = 100 / 80;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= step;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.summarySnackbar.show = false;
        }
      }, 100);
    },

    async fetchAllWarehouses(triggerRefresh = true) {
      try {
        const { warehouses } = await gqlGetWarehouses();
        this.allWarehouses = (warehouses || []).map(w => ({
          ...w,
          title: w.name,
          value: w.id,
        }));
        if (triggerRefresh) {
          this.refreshActiveView(true);
        }
      } catch (e) {
        console.warn('fetchAllWarehouses GraphQL error, fallback to REST:', e);
        try {
          const r = await axios.get('/api/warehouses');
          this.allWarehouses = (r.data.warehouses || []).map(w => ({
            ...w,
            title: w.name,
            value: w.id,
          }));
          if (triggerRefresh) {
            this.refreshActiveView(true);
          }
        } catch (err) {
          console.error('fetchAllWarehouses fallback error:', err);
        }
      }
    },

    onWarehouseChange() {
      this.saveCachedWarehouses();
      this.refreshActiveView(true);
    },

    selectAllWarehouses() {
      const options = this.filteredWarehouseSelectorOptions || this.allWarehouses || [];
      this.selectedWarehouseIds = options.map(w => w.id);
      this.saveCachedWarehouses();
      this.refreshActiveView(true);
    },

    clearAllWarehouses() {
      this.selectedWarehouseIds = [];
      this.saveCachedWarehouses();
      this.refreshActiveView(true);
    },

    selectWarehouseDirect(id) {
      if (this.selectedWarehouseIds.includes(id)) {
        this.selectedWarehouseIds = this.selectedWarehouseIds.filter(x => x !== id);
      } else {
        this.selectedWarehouseIds.push(id);
      }
      this.saveCachedWarehouses();
      this.refreshActiveView(true);
    },

    // Date Range Presets for Movements Ledger
    setMovementPreset(preset) {
      this.activeMovementPreset = preset;
      const today = moment().toDate();

      if (preset === 'today') {
        this.movementDateRange = { start: today, end: today };
      } else if (preset === '7d') {
        this.movementDateRange = { start: moment().subtract(7, 'days').toDate(), end: today };
      } else if (preset === 'this_month') {
        this.movementDateRange = { start: moment().startOf('month').toDate(), end: moment().endOf('month').toDate() };
      } else if (preset === 'last_month') {
        this.movementDateRange = {
          start: moment().subtract(1, 'month').startOf('month').toDate(),
          end: moment().subtract(1, 'month').endOf('month').toDate(),
        };
      } else if (preset === '30d') {
        this.movementDateRange = { start: moment().subtract(30, 'days').toDate(), end: today };
      } else if (preset === '90d') {
        this.movementDateRange = { start: moment().subtract(90, 'days').toDate(), end: today };
      } else if (preset === 'all') {
        this.movementDateRange = { start: moment('2020-01-01').toDate(), end: today };
      }
      this.fetchJournal();
    },

    onMovementDateRangeChange() {
      this.activeMovementPreset = null;
      this.fetchJournal();
    },

    toggleCalendarExpand() {
      this.calendarExpanded = !this.calendarExpanded;
    },

    onViewModeChange(newMode) {
      this.activeViewMode = newMode;
      this.refreshActiveView();
    },

    refreshActiveView(refreshKpis = false) {
      if (this.activeViewMode === 'hierarchical_stock') {
        this.fetchHierarchicalStock();
        return;
      }
      if (refreshKpis) {
        this.fetchHierarchicalStock({ silent: true });
      }
      if (this.activeViewMode === 'stock_par_lot') {
        this.fetchStockParLot();
      } else if (this.activeViewMode === 'chambers') {
        this.fetchChambers();
      } else if (this.activeViewMode === 'species') {
        this.fetchSpecies();
      } else if (this.activeViewMode === 'journal') {
        this.fetchJournal();
      } else if (this.activeViewMode === 'analytics') {
        this.fetchAnalytics();
      } else if (this.activeViewMode === 'traceability') {
        if (this.traceabilityCurrentStage === 1) {
          this.fetchTraceabilityVouchers();
        } else if (this.traceabilityCurrentStage === 2 && this.selectedTraceabilityVoucher) {
          this.fetchTraceabilityVoucherArticles(this.selectedTraceabilityVoucher.balance_ids || []);
        } else if (this.traceabilityCurrentStage === 3 && this.selectedTraceabilityArticleIds.length) {
          this.generateTraceabilityTimeline();
        }
      }
    },

    // Hierarchical Stock View (Chamber -> Species/Conditioning -> Lot/BR)
    async fetchHierarchicalStock({ silent = false } = {}) {
      if (!silent) {
        this.hierarchicalLoading = true;
      }
      try {
        const params = this.getActiveDashboardParams();
        const data = await gqlGetHierarchicalStock({
          ...params,
          search: this.hierarchicalSearch || '',
        });

        if (data) {
          this.hierarchicalData = data;
          if (Object.keys(this.expandedChambers).length === 0 && data.chambers && data.chambers.length) {
            const initialMap = {};
            data.chambers.slice(0, 3).forEach(c => {
              initialMap[c.id] = true;
            });
            this.expandedChambers = initialMap;
          }
        }
      } catch (err) {
        console.error('fetchHierarchicalStock error:', err);
      } finally {
        if (!silent) {
          this.hierarchicalLoading = false;
        }
      }
    },

    onHierarchicalDatePreset(preset) {
      this.onValuationDatePresetChange(preset);
    },

    onHierarchicalCustomDateChange(val) {
      this.onValuationCalendarSelect(val);
    },

    toggleChamber(chamberId) {
      this.expandedChambers = {
        ...this.expandedChambers,
        [chamberId]: !this.expandedChambers[chamberId],
      };
    },

    toggleSpecies(speciesKey) {
      this.expandedSpecies = {
        ...this.expandedSpecies,
        [speciesKey]: !this.expandedSpecies[speciesKey],
      };
    },

    toggleExpandAllChambers() {
      const allExpanded = this.allHierarchicalChambersExpanded;
      const newExpanded = {};
      if (!allExpanded) {
        (this.filteredHierarchicalChambers || []).forEach(c => {
          newExpanded[c.id] = true;
        });
      }
      this.expandedChambers = newExpanded;
    },

    toggleExpandAllSpeciesInChamber(chamber) {
      if (!chamber || !chamber.species) return;
      const anyClosed = chamber.species.some(s => !this.expandedSpecies[`${chamber.id}_${s.stockable_id}_${s.package_type_id || 0}`]);
      const newMap = { ...this.expandedSpecies };
      chamber.species.forEach(s => {
        newMap[`${chamber.id}_${s.stockable_id}_${s.package_type_id || 0}`] = anyClosed;
      });
      this.expandedSpecies = newMap;
    },

    selectFloorplanChamber(chamber) {
      if (this.selectedFloorplanChamberId === chamber.id) {
        this.selectedFloorplanChamberId = null;
        this.hierarchicalSelectedChamberId = null;
      } else {
        this.selectedFloorplanChamberId = chamber.id;
        this.hierarchicalSelectedChamberId = chamber.id;
        this.expandedChambers = { ...this.expandedChambers, [chamber.id]: true };
      }
    },

    openQuickTransfer(lot, chamber, spec) {
      this.quickTransferForm = {
        from_warehouse_id: chamber?.id || null,
        from_warehouse_name: chamber?.name || '',
        to_warehouse_id: null,
        date: moment().format('YYYY-MM-DD'),
        tracking_number: lot?.reception_tracking_number || '',
        species_name: spec?.name || '',
        max_weight: lot?.remaining_weight || 0,
        max_boxes: lot?.package_count || 0,
        weight: lot?.remaining_weight || 0,
        nbr_box: lot?.package_count || 0,
        stockable_id: spec?.stockable_id || null,
        stockable_type: spec?.stockable_type || 'FishType',
        package_type_id: spec?.package_type_id || null,
        loading: false,
      };
      this.quickTransferDialog = true;
    },

    async submitQuickTransfer() {
      if (!this.quickTransferForm.to_warehouse_id) {
        alert(this.tLabel('select_destination_chamber', 'Veuillez sélectionner la chambre de destination.'));
        return;
      }
      if (this.quickTransferForm.weight <= 0) {
        alert(this.tLabel('enter_valid_weight', 'Veuillez saisir un poids valide supérieur à zéro.'));
        return;
      }

      this.quickTransferForm.loading = true;
      try {
        const payload = {
          date: this.quickTransferForm.date || moment().format('YYYY-MM-DD'),
          description: `Transfert rapide depuis /warehouses: ${this.quickTransferForm.tracking_number} (${this.quickTransferForm.species_name})`,
          details: [
            {
              stockable_type: this.quickTransferForm.stockable_type,
              stockable_id: this.quickTransferForm.stockable_id,
              weight: Number(this.quickTransferForm.weight),
              nbr_box: Number(this.quickTransferForm.nbr_box || 0),
              source_warehouse_id: this.quickTransferForm.from_warehouse_id,
              source_tracking_number: this.quickTransferForm.tracking_number,
              destination_warehouse_id: this.quickTransferForm.to_warehouse_id,
              package_type_id: this.quickTransferForm.package_type_id,
            }
          ]
        };

        const res = await axios.post('/api/warehouse-transfers', payload);
        this.quickTransferDialog = false;

        // Rule 5: Summary Snackbar with countdown progress bar
        const destWh = (this.allWarehouses || []).find(w => w.id === this.quickTransferForm.to_warehouse_id);
        this.triggerSummarySnackbar({
          title: this.tLabel('transfer_success_msg', 'Transfert inter-chambres effectué avec succès'),
          message: `${this.quickTransferForm.species_name} • ${this.quickTransferForm.weight} Kg (${this.quickTransferForm.nbr_box} caisses) ➔ ${destWh ? destWh.name : 'Chambre #' + this.quickTransferForm.to_warehouse_id}`,
          color: '#a21ee5',
          icon: 'mdi-swap-horizontal',
        });

        // Live refresh
        this.fetchHierarchicalStock();
      } catch (err) {
        console.error('submitQuickTransfer error:', err);
        const errMsg = err?.response?.data?.message || err.message || 'Erreur lors du transfert';
        this.triggerSummarySnackbar({
          title: this.tLabel('error', 'Erreur'),
          message: errMsg,
          color: 'error',
          icon: 'mdi-alert-circle',
        });
      } finally {
        this.quickTransferForm.loading = false;
      }
    },

    getAgeCategoryColor(category) {
      switch (category) {
        case 'fresh': return '#00897B'; // Teal <30d
        case 'medium': return '#1E88E5'; // Blue 30-90d
        case 'mature': return '#FB8C00'; // Amber 90-180d
        case 'aged': return '#E53935'; // Red >180d
        default: return '#78909C';
      }
    },

    getAgeCategoryLabel(category) {
      switch (category) {
        case 'fresh': return this.tLabel('age_fresh', '< 30j');
        case 'medium': return this.tLabel('age_medium', '30-90j');
        case 'mature': return this.tLabel('age_mature', '90-180j');
        case 'aged': return this.tLabel('age_aged', '> 180j');
        default: return category || '-';
      }
    },

    getEmballageIcon(type) {
      switch (type) {
        case 'Cartons': return 'mdi-package-variant-closed';
        case 'Plastiques': return 'mdi-bag-personal-outline';
        case 'Feuillard': return 'mdi-tape-measure';
        case 'Cellophane': return 'mdi-filmstrip';
        case 'Palettes': return 'mdi-pallet';
        default: return 'mdi-package-variant';
      }
    },

    getEmballageColor(type) {
      switch (type) {
        case 'Cartons': return '#795548';
        case 'Plastiques': return '#0288D1';
        case 'Feuillard': return '#E65100';
        case 'Cellophane': return '#00897B';
        case 'Palettes': return '#6D4C41';
        default: return '#546E7A';
      }
    },

    getLotActionSections(lot, chamber, spec) {
      return [
        {
          key: 'common',
          subheader: this.tLabel('common_actions', 'Actions Principales'),
          items: [
            {
              title: this.tLabel('view_details', 'Consulter'),
              icon: 'mdi-eye-outline',
              color: '#1E88E5',
              action: () => {
                if (lot.reception_tracking_number) {
                  this.openLotTraceabilityDrawer(lot.reception_tracking_number);
                }
              },
            },
            {
              title: this.tLabel('copy_reference', 'Copier N° Réception'),
              icon: 'mdi-content-copy',
              action: () => {
                navigator.clipboard?.writeText(lot.reception_tracking_number || '');
                this.triggerSummarySnackbar({
                  title: this.tLabel('copy_success', 'Copié dans le presse-papier'),
                  message: lot.reception_tracking_number,
                  color: '#00897B',
                  icon: 'mdi-clipboard-check',
                });
              },
            },
            {
              title: this.tLabel('transfer_to_chamber', 'Transférer Chambre'),
              icon: 'mdi-swap-horizontal',
              color: '#a21ee5',
              action: () => {
                this.openQuickTransfer(lot, chamber, spec);
              },
            },
          ],
        },
        {
          key: 'tracking',
          subheader: this.tLabel('tracking_auditing', 'Traçabilité & Qualité'),
          items: [
            {
              title: this.tLabel('lot_details_and_history', 'Chronologie Complète'),
              icon: 'mdi-timeline-text-outline',
              color: '#00897B',
              action: () => {
                this.activeViewMode = 'traceability';
                this.traceabilityTrackingSearchInput = lot.reception_tracking_number;
                this.traceabilityTrackingNumbers = [lot.reception_tracking_number];
                this.fetchTraceabilityVouchers();
              },
            },
            {
              title: this.tLabel('supplier_profile', 'Fiche Fournisseur'),
              icon: 'mdi-account-tie-outline',
              show: Boolean(lot.supplier_name && lot.supplier_name !== '-'),
              action: () => {
                this.searchQuery = lot.supplier_name;
              },
            },
          ],
        },
      ];
    },

    exportHierarchicalToExcel() {
      this.hierarchicalExportLoading = true;
      try {
        const cur = this.main?.currency || 'Dh';
        const dateStr = this.hierarchicalData?.date || this.activeValuationDate || moment().format('YYYY-MM-DD');
        const headers = [
          this.tLabel('cold_chamber', 'Cold Chamber'),
          this.tLabel('chamber_number', 'Chamber No.'),
          this.tLabel('stock_regime', 'Stock Regime'),
          this.tLabel('partner', 'Partner'),
          this.tLabel('sejour_system', 'Séjour System'),
          this.tLabel('sejour_amount', `Séjour (${cur})`),
          this.tLabel('target_temperature', 'Target Temp.'),
          this.tLabel('species_article', 'Species / Article'),
          this.tLabel('conditioning', 'Conditioning (Kg)'),
          this.tLabel('lot_number', 'Reception Tracking No.'),
          this.tLabel('entry_date', 'Entry Date'),
          this.tLabel('age_days', 'Age (Days)'),
          this.tLabel('fefo_category', 'FEFO Category'),
          this.tLabel('supplier_origin_vessel', 'Supplier / Origin / Vessel'),
          this.tLabel('package_count', 'Boxes'),
          this.tLabel('remaining_weight_label', 'Remaining Weight (Kg)'),
          this.tLabel('configured_wap_label', `Configured WAP (${cur}/Kg)`),
          this.tLabel('valuation_rule_mode', 'WAP Rule Source'),
          this.tLabel('unit_price', `Unit Price (${cur}/Kg)`),
          this.tLabel('valuation', `Total Valuation (${cur})`),
        ];

        const rows = [];
        const chambers = this.filteredHierarchicalChambers || [];

        chambers.forEach(c => {
          const ownership = this.getOwnershipMeta(c);
          const sejourMeta = this.getSejourBadgeMeta(c);
          (c.species || []).forEach(s => {
            (s.lots || []).forEach(l => {
              const partnerInfo = [l.supplier_name, l.origin_name, l.fishery_name].filter(x => x && x !== '-').join(' - ') || '-';
              const wapMeta = this.getWapBadgeMeta(l);
              rows.push([
                `"${(c.name || '').replace(/"/g, '""')}"`,
                `"${(c.num_chambre || '').replace(/"/g, '""')}"`,
                `"${ownership.isCompany ? this.tLabel('company_stock', 'Company Stock') : this.tLabel('client_partner_stock', 'Client / Partner Stock')}"`,
                `"${(c.partner_name || c.client_name || c.supplier_name || '-').replace(/"/g, '""')}"`,
                `"${sejourMeta.label}"`,
                l.sejour_amount ?? c.sejour_amount ?? 0,
                `"${c.target_temperature ? c.target_temperature + '°C' : '-'}"`,
                `"${(s.name || '').replace(/"/g, '""')}"`,
                `"${String(s.package_name || s.package_size || '').replace(/"/g, '""')}"`,
                `"${(l.reception_tracking_number || '').replace(/"/g, '""')}"`,
                l.date || '',
                l.storage_age_days ?? '',
                l.age_category ?? '',
                `"${partnerInfo.replace(/"/g, '""')}"`,
                l.package_count ?? '',
                l.remaining_weight ?? '',
                l.configured_wap ?? '',
                `"${wapMeta.label}"`,
                l.unit_price ?? '',
                l.total_price ?? '',
              ]);
            });
          });
        });

        const csvContent = '\uFEFF' + [headers.join(','), ...rows.map(r => r.join(','))].join('\r\n');
        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.setAttribute('href', url);
        link.setAttribute('download', `Stock_Hierarchique_Villamar_${dateStr}.csv`);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);

        this.triggerSummarySnackbar({
          title: this.tLabel('export_success', 'CSV Export Generated'),
          message: `${rows.length} ${this.tLabel('records', 'rows')}`,
          color: '#00897B',
          icon: 'mdi-file-excel',
        });
      } catch (err) {
        console.error('exportHierarchicalToExcel error:', err);
      } finally {
        this.hierarchicalExportLoading = false;
      }
    },

    toggleAnalyticsCalendar() {
      this.analyticsCalendarExpanded = !this.analyticsCalendarExpanded;
    },

    setAnalyticsPreset(preset) {
      this.activeAnalyticsPreset = preset;
      const today = moment().toDate();
      if (preset === 'today') {
        this.analyticsDateRange = { start: today, end: today };
      } else if (preset === '7d') {
        this.analyticsDateRange = { start: moment().subtract(7, 'days').toDate(), end: today };
      } else if (preset === '30d') {
        this.analyticsDateRange = { start: moment().subtract(30, 'days').toDate(), end: today };
      } else if (preset === 'this_month') {
        this.analyticsDateRange = { start: moment().startOf('month').toDate(), end: moment().endOf('month').toDate() };
      } else if (preset === 'last_month') {
        this.analyticsDateRange = {
          start: moment().subtract(1, 'month').startOf('month').toDate(),
          end: moment().subtract(1, 'month').endOf('month').toDate(),
        };
      } else if (preset === '90d') {
        this.analyticsDateRange = { start: moment().subtract(90, 'days').toDate(), end: today };
      } else if (preset === 'this_year') {
        this.analyticsDateRange = { start: moment().startOf('year').toDate(), end: today };
      } else if (preset === 'all') {
        this.analyticsDateRange = { start: moment('2020-01-01').toDate(), end: today };
      }
      this.fetchAnalytics();
    },

    onAnalyticsDateRangeChange() {
      this.activeAnalyticsPreset = null;
      this.fetchAnalytics();
    },

    onAnalyticsGranularityChange(gran) {
      this.analyticsGranularity = gran;
      this.fetchAnalytics();
    },

    async fetchAnalytics() {
      this.analyticsLoading = true;
      try {
        const data = await gqlGetWarehouseAnalytics({
          dateFrom: moment(this.analyticsDateRange?.start || moment().subtract(30, 'days')).format('YYYY-MM-DD'),
          dateTo: moment(this.analyticsDateRange?.end || moment()).format('YYYY-MM-DD'),
          granularity: this.analyticsGranularity || 'daily',
          warehouseIds: this.effectiveFilterWarehouseIds,
          stockableTypes: this.filterStockableTypes,
        });
        if (data) {
          this.analyticsData = data;
        } else {
          throw new Error('Empty analytics payload');
        }
      } catch (e) {
        console.warn('fetchAnalytics GraphQL error, falling back to REST:', e);
        try {
          const params = {
            date_from: moment(this.analyticsDateRange?.start || moment().subtract(30, 'days')).format('YYYY-MM-DD'),
            date_to: moment(this.analyticsDateRange?.end || moment()).format('YYYY-MM-DD'),
            granularity: this.analyticsGranularity || 'daily',
            warehouse_ids: this.effectiveFilterWarehouseIds,
          };
          const r = await axios.get('/api/warehouses/analytics', { params });
          this.analyticsData = r.data;
        } catch (err) {
          console.error('fetchAnalytics fallback error:', err);
          this.triggerSummarySnackbar({
            title: this.tLabel('error', 'Erreur'),
            message: this.tLabel('analytics_fetch_error', 'Impossible de charger les données analytiques pour cette période.'),
            color: 'error',
            icon: 'mdi-alert-circle',
          });
        }
      } finally {
        this.analyticsLoading = false;
      }
    },

    exportAnalyticsCsv() {
      try {
        const tab = this.analyticsActiveTab || 'timeline';
        let csvContent = '';
        const fileName = 'analytics_' + tab + '_' + moment().format('YYYYMMDD_HHmm') + '.csv';

        if (tab === 'timeline') {
          csvContent = 'Date;Entrees (Kg);Sorties (Kg);Solde Net (Kg);Cumul (Kg);Cartons IN;Cartons OUT;Valeur IN (Dh);Valeur OUT (Dh);Mouvements\n';
          (this.filteredAnalyticsTimeline || []).forEach(r => {
            csvContent += `"${r.date}";"${r.in_weight}";"${r.out_weight}";"${r.net_weight}";"${r.cumulative_net_weight}";"${r.in_boxes}";"${r.out_boxes}";"${r.in_valuation}";"${r.out_valuation}";"${r.movements_count}"\n`;
          });
        } else if (tab === 'species') {
          csvContent = 'Article;Famille / Type;Entrees (Kg);Sorties (Kg);Solde Net (Kg);Total Flux (Kg);Cartons;Valeur (Dh);Part (%)\n';
          (this.filteredAnalyticsSpecies || []).forEach(r => {
            csvContent += `"${r.article_name}";"${r.stockable_type}";"${r.in_weight}";"${r.out_weight}";"${r.net_weight}";"${r.total_flow}";"${r.total_boxes}";"${r.total_valuation}";"${r.share_pct}%"\n`;
          });
        } else if (tab === 'chambers') {
          csvContent = 'Chambre;Entrees (Kg);Sorties (Kg);Solde Net (Kg);Total Flux (Kg);Stock Actuel (Kg);Part Activite (%);Mouvements\n';
          (this.filteredAnalyticsChambers || []).forEach(r => {
            csvContent += `"${r.name}";"${r.in_weight}";"${r.out_weight}";"${r.net_weight}";"${r.total_flow}";"${r.current_stock}";"${r.activity_pct}%";"${r.movements_count}"\n`;
          });
        } else if (tab === 'partners') {
          csvContent = 'Partenaire;Role;Mouvements;Poids Total (Kg);Cartons;Valeur (Dh)\n';
          (this.filteredAnalyticsSuppliers || []).forEach(r => {
            csvContent += `"${r.partner_name}";"Fournisseur";"${r.movements_count}";"${r.total_weight}";"${r.total_boxes}";"${r.total_valuation}"\n`;
          });
          (this.filteredAnalyticsClients || []).forEach(r => {
            csvContent += `"${r.partner_name}";"Client / Destinataire";"${r.movements_count}";"${r.total_weight}";"${r.total_boxes}";"${r.total_valuation}"\n`;
          });
        }

        const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.setAttribute('download', fileName);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);

        this.triggerSummarySnackbar({
          title: this.tLabel('export_success', 'Exportation Réussie'),
          message: this.tLabel('analytics_exported_msg', 'Données analytiques exportées en CSV avec succès.'),
          color: 'success',
          icon: 'mdi-download-circle',
        });
      } catch (err) {
        console.error('exportAnalyticsCsv error:', err);
      }
    },

    // 1. Fetch Stock Par Lot (GraphQL with REST fallback)
    async fetchStockParLot(resetPage = false) {
      if (resetPage) this.lotsPagination.current_page = 1;
      this.lotsLoading = true;
      const baseParams = this.getActiveDashboardParams();
      const stockableList = (this.filterStockableTypes && this.filterStockableTypes.length)
        ? this.filterStockableTypes
        : (this.filterStockableType ? [this.filterStockableType] : []);
      try {
        const data = await gqlGetStockParLot({
          ...baseParams,
          warehouseIds: this.selectedWarehouseIds,
          stockableTypes: stockableList,
          status: this.filterStatus,
          search: this.searchQuery || undefined,
          page: this.lotsPagination.current_page,
          perPage: this.lotsPagination.per_page,
          sortBy: this.sortBy,
          sortDir: this.serverSortDir,
        });

        if (data && data.lots) {
          this.lots = data.lots || [];
          if (data.summary) this.lotsSummary = data.summary;
          if (data.pagination) this.lotsPagination = data.pagination;
          return;
        }

        // REST fallback if GraphQL payload is empty
        const params = {
          ...baseParams,
          warehouse_ids: this.selectedWarehouseIds,
          search: this.searchQuery || undefined,
          status: this.filterStatus,
          stockable_types: stockableList.length ? stockableList : undefined,
          page: this.lotsPagination.current_page,
          per_page: this.lotsPagination.per_page,
          sort_by: this.sortBy,
          sort_dir: this.serverSortDir,
        };
        const r = await axios.get('/api/warehouses/stock-par-lot', { params });
        this.lots = r.data.lots || [];
        this.lotsSummary = r.data.summary || this.lotsSummary;
        this.lotsPagination = r.data.pagination || this.lotsPagination;
      } catch (e) {
        console.warn('fetchStockParLot GraphQL error, fallback to REST:', e);
        try {
          const params = {
            ...baseParams,
            warehouse_ids: this.selectedWarehouseIds,
            search: this.searchQuery || undefined,
            status: this.filterStatus,
            stockable_types: stockableList.length ? stockableList : undefined,
            page: this.lotsPagination.current_page,
            per_page: this.lotsPagination.per_page,
            sort_by: this.sortBy,
            sort_dir: this.serverSortDir,
          };
          const r = await axios.get('/api/warehouses/stock-par-lot', { params });
          this.lots = r.data.lots || [];
          this.lotsSummary = r.data.summary || this.lotsSummary;
          this.lotsPagination = r.data.pagination || this.lotsPagination;
        } catch (err) {
          console.error('fetchStockParLot REST error:', err);
        }
      } finally {
        this.lotsLoading = false;
      }
    },

    setTableDensity(mode) {
      this.tableDensity = mode;
      try {
        localStorage.setItem('wh_table_density', mode);
      } catch (e) {
        console.error(e);
      }
      this.triggerSummarySnackbar({
        title: this.tLabel('table_density', 'Densité du Tableau'),
        message: `${this.tLabel('table_density_' + (mode || 'spacious'), mode || 'spacious')}`,
        color: '#a21ee5',
        icon: 'mdi-view-headline',
      });
    },

    toggleExpandAllLots() {
      if (this.isAllLotsExpanded) {
        this.collapseAllLots();
      } else {
        this.expandAllLots();
      }
    },

    toggleExpandAll() {
      this.toggleExpandAllLots();
    },

    async copyTrackingNumber(lotNumber) {
      if (!lotNumber || lotNumber === '-') return;
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(lotNumber);
        } else {
          const ta = document.createElement('textarea');
          ta.value = lotNumber;
          document.body.appendChild(ta);
          ta.select();
          document.execCommand('copy');
          document.body.removeChild(ta);
        }
        this.triggerSummarySnackbar({
          title: this.tLabel('copy_tracking_number', 'Copier'),
          message: `#${lotNumber} ${this.tLabel('tracking_number_copied', 'copié dans le presse-papiers')}`,
          color: '#a21ee5',
          icon: 'mdi-content-copy',
        });
      } catch (e) {
        console.error('Copy tracking number error:', e);
      }
    },

    resetAllFilters() {
      this.searchQuery = '';
      this.filterStatus = 'in_stock';
      this.filterStockableType = null;
      this.filterStockableTypes = [];
      this.selectedWarehouseIds = [];
      this.sortBy = 'date';
      this.serverSortDir = 'desc';
      this.saveCachedWarehouses();
      this.fetchStockParLot(true);
      this.triggerSummarySnackbar({
        title: this.tLabel('reset_all_filters', 'Réinitialisation'),
        message: this.tLabel('filters_reset_success', 'Tous les filtres ont été réinitialisés.'),
        color: '#a21ee5',
        icon: 'mdi-filter-off',
      });
    },

    onSortColumn(colKey) {
      if (this.sortBy === colKey) {
        this.serverSortDir = this.serverSortDir === 'desc' ? 'asc' : 'desc';
      } else {
        this.sortBy = colKey;
        this.serverSortDir = (colKey === 'lot' || colKey === 'supplier' || colKey === 'status') ? 'asc' : 'desc';
      }
      this.fetchStockParLot(true);
    },

    getSortIcon(colKey) {
      if (this.sortBy !== colKey) return 'mdi-swap-vertical';
      return this.serverSortDir === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down';
    },

    isSorted(colKey) {
      return this.sortBy === colKey;
    },

    hasFilter(colKey) {
      return ['lot_number', 'status', 'date', 'supplier', 'chamber', 'species', 'rem_weight', 'boxes', 'valuation'].includes(colKey);
    },

    toggleItemSelect(lotNumber) {
      const idx = this.selected.indexOf(lotNumber);
      if (idx > -1) {
        this.selected.splice(idx, 1);
      } else {
        this.selected.push(lotNumber);
      }
    },

    getSelectedItems() {
      const sel = new Set(this.selected || []);
      return (this.filteredLots || []).filter(l => sel.has(l.lot_number));
    },

    cellText(key, item) {
      if (!item) return '-';
      if (key === 'lot_number') return '#' + (item.lot_number || '');
      if (key === 'status') return this.lotStatusLabel(item.status);
      if (key === 'date') return item.first_date ? this.main.formateDate(item.first_date) : '-';
      if (key === 'supplier') return [item.supplier_name, item.fishery_name, item.origin_name].filter(x => x && x !== '-').join(' - ') || (item.supplier_name || '-');
      if (key === 'chamber') return item.primary_warehouse || '-';
      if (key === 'species') return (item.species_list || []).join(', ');
      if (key === 'rem_weight') return this.main.formatDisplayNumber(item.remaining_weight) + ' Kg';
      if (key === 'boxes') return this.main.formatDisplayNumber(item.remaining_boxes);
      if (key === 'valuation') return this.main.formatDisplayNumber(item.total_valuation) + ' ' + this.main.currency;
      return item[key] != null ? String(item[key]) : '-';
    },

    clearAllFilters() {
      this.resetAllFilters();
      this.clearAllLotColFilters();
    },

    toggleLotExpand(lotNumber) {
      this.expandedLots[lotNumber] = !this.expandedLots[lotNumber];
      this.expandedLots = { ...this.expandedLots };
      this.expanded[lotNumber] = this.expandedLots[lotNumber];
      this.expanded = { ...this.expanded };
    },

    expandAllLots() {
      const exp = {};
      (this.filteredLots || this.lots || []).forEach(l => { exp[l.lot_number] = true; });
      this.expandedLots = { ...exp };
      this.expanded = { ...exp };
    },

    collapseAllLots() {
      this.expandedLots = {};
      this.expanded = {};
    },

    toggleArticleExpand(articleId) {
      this.expandedArticles[articleId] = !this.expandedArticles[articleId];
    },

    // 2. Open Lot Traceability Drawer / Dialog
    async openTraceability(lot) {
      this.selectedLotForTraceability = lot;
      this.traceabilityDialog = true;
      this.traceabilityLoading = true;
      this.traceabilityData = null;
      try {
        const lotIdentifier = String(lot.lot_number || lot.raw_lot || lot);
        const data = await gqlGetLotTraceability(lotIdentifier);
        if (data) {
          this.traceabilityData = data;
        } else {
          throw new Error('Empty lot traceability data');
        }
      } catch (e) {
        console.warn('openTraceability GraphQL error, fallback to REST:', e);
        try {
          const lotIdentifier = encodeURIComponent(lot.lot_number || lot.raw_lot || lot);
          const r = await axios.get(`/api/warehouses/lot-traceability/${lotIdentifier}`);
          this.traceabilityData = r.data;
        } catch (err) {
          console.error('openTraceability fallback error:', err);
          this.triggerSummarySnackbar({
            title: this.tLabel('error', 'Erreur'),
            message: this.tLabel('empty_traceability_message', 'Impossible de charger la traçabilité de ce numéro de suivi.'),
            color: 'error',
            icon: 'mdi-alert-circle',
          });
        }
      } finally {
        this.traceabilityLoading = false;
      }
    },

    closeTraceability() {
      this.traceabilityDialog = false;
      this.selectedLotForTraceability = null;
      this.traceabilityData = null;
    },

    // =========================================================================
    // 2.5 REBUILT 3-STAGE CHRONOLOGICAL TRACEABILITY METHODS
    // =========================================================================

    /**
     * Stage 1: Search Entrance Vouchers matching the entered reception tracking number(s)
     */
    async fetchTraceabilityVouchers() {
      this.traceabilityVouchersLoading = true;
      try {
        const tokens = Array.isArray(this.traceabilityTrackingNumbers)
          ? this.traceabilityTrackingNumbers.filter(Boolean)
          : [];
        const vouchers = await gqlGetTraceabilityVouchers({
          trackingNumbers: tokens,
          status: this.traceabilityStatus,
        });
        this.traceabilityVouchersList = vouchers || [];

        // Build quick selection chips if not populated
        if (!this.quickTraceabilityLots.length) {
          const quick = [];
          this.traceabilityVouchersList.forEach(v => {
            (v.tracking_numbers || []).forEach(t => {
              if (t && !quick.includes(t)) quick.push(t);
            });
          });
          this.quickTraceabilityLots = quick.slice(0, 15);
        }

        // Synchronize legacy lots list
        this.traceabilityLotsList = this.traceabilityVouchersList.map(v => ({
          lot_number: (v.tracking_numbers && v.tracking_numbers[0]) || v.voucher_number,
          voucher_key: v.key,
          voucher_type: v.voucher_type,
          voucher_number: v.voucher_number,
          first_date: v.date,
          supplier_name: v.supplier_name,
          initial_weight: v.total_weight,
          remaining_weight: v.remaining_weight,
          articles_count: v.articles_count,
          status: v.status,
          types: v.article_types || [],
        }));
      } catch (e) {
        console.warn('fetchTraceabilityVouchers GraphQL error, fallback to REST:', e);
        try {
          const tokens = Array.isArray(this.traceabilityTrackingNumbers)
            ? this.traceabilityTrackingNumbers.filter(Boolean)
            : [];
          const params = {
            tracking_numbers: tokens.length ? tokens.join(',') : undefined,
            status: this.traceabilityStatus,
          };
          const r = await axios.get('/api/warehouses/traceability/search-vouchers', { params });
          this.traceabilityVouchersList = r.data.vouchers || [];

          if (!this.quickTraceabilityLots.length) {
            const quick = [];
            this.traceabilityVouchersList.forEach(v => {
              (v.tracking_numbers || []).forEach(t => {
                if (t && !quick.includes(t)) quick.push(t);
              });
            });
            this.quickTraceabilityLots = quick.slice(0, 15);
          }

          this.traceabilityLotsList = this.traceabilityVouchersList.map(v => ({
            lot_number: (v.tracking_numbers && v.tracking_numbers[0]) || v.voucher_number,
            voucher_key: v.key,
            voucher_type: v.voucher_type,
            voucher_number: v.voucher_number,
            first_date: v.date,
            supplier_name: v.supplier_name,
            initial_weight: v.total_weight,
            remaining_weight: v.remaining_weight,
            articles_count: v.articles_count,
            status: v.status,
            types: v.article_types || [],
          }));
        } catch (err) {
          console.error('fetchTraceabilityVouchers fallback error:', err);
          this.triggerSummarySnackbar({
            title: this.tLabel('error', 'Erreur'),
            message: this.tLabel('error_fetching_vouchers', 'Impossible de récupérer les bons d\'entrée.'),
            color: 'error',
            icon: 'mdi-alert-circle',
          });
        }
      } finally {
        this.traceabilityVouchersLoading = false;
      }
    },

    addTraceabilityTrackingToken(val) {
      if (!val) return;
      let tokensToAdd = [];
      if (Array.isArray(val)) {
        tokensToAdd = val.flatMap(v => String(v).split(',').map(s => s.trim()));
      } else {
        tokensToAdd = String(val).split(',').map(s => s.trim());
      }
      tokensToAdd = tokensToAdd.filter(t => t && !this.traceabilityTrackingNumbers.includes(t));
      if (tokensToAdd.length) {
        this.traceabilityTrackingNumbers = [...this.traceabilityTrackingNumbers, ...tokensToAdd];
      }
      this.traceabilityTrackingSearchInput = '';
      this.fetchTraceabilityVouchers();
    },

    removeTraceabilityTrackingToken(token) {
      this.traceabilityTrackingNumbers = this.traceabilityTrackingNumbers.filter(t => t !== token);
      this.fetchTraceabilityVouchers();
    },

    quickSelectTrackingNumber(lotNum) {
      const clean = String(lotNum).trim();
      if (!this.traceabilityTrackingNumbers.includes(clean)) {
        this.traceabilityTrackingNumbers = [clean];
      }
      this.fetchTraceabilityVouchers();
    },

    /**
     * Stage 2: User selects an entrance voucher -> load its articles
     */
    async selectTraceabilityVoucher(voucher) {
      if (!voucher) return;
      this.selectedTraceabilityVoucher = voucher;
      this.traceabilityCurrentStage = 2;
      this.traceabilityArticlesList = [];
      this.selectedTraceabilityArticleIds = [];
      this.traceabilityTimelineData = null;

      await this.fetchTraceabilityVoucherArticles(voucher.balance_ids || []);
    },

    async fetchTraceabilityVoucherArticles(balanceIds) {
      if (!balanceIds || !balanceIds.length) return;
      this.traceabilityArticlesLoading = true;
      try {
        const articles = await gqlGetTraceabilityVoucherArticles(balanceIds);
        this.traceabilityArticlesList = articles || [];

        // By default, select all articles in this voucher
        this.selectedTraceabilityArticleIds = this.traceabilityArticlesList.map(a => a.id);
      } catch (e) {
        console.warn('fetchTraceabilityVoucherArticles GraphQL error, fallback to REST:', e);
        try {
          const params = {
            balance_ids: balanceIds.join(','),
          };
          const r = await axios.get('/api/warehouses/traceability/voucher-articles', { params });
          this.traceabilityArticlesList = r.data.articles || [];
          this.selectedTraceabilityArticleIds = this.traceabilityArticlesList.map(a => a.id);
        } catch (err) {
          console.error('fetchTraceabilityVoucherArticles fallback error:', err);
          this.triggerSummarySnackbar({
            title: this.tLabel('error', 'Erreur'),
            message: this.tLabel('error_fetching_voucher_articles', 'Impossible de charger les articles de ce bon.'),
            color: 'error',
            icon: 'mdi-alert-circle',
          });
        }
      } finally {
        this.traceabilityArticlesLoading = false;
      }
    },

    toggleSelectAllArticles() {
      if (this.allArticlesSelectedInVoucher) {
        this.selectedTraceabilityArticleIds = [];
      } else {
        this.selectedTraceabilityArticleIds = this.traceabilityArticlesList.map(a => a.id);
      }
    },

    toggleSelectArticle(articleId) {
      const idx = this.selectedTraceabilityArticleIds.indexOf(articleId);
      if (idx >= 0) {
        this.selectedTraceabilityArticleIds.splice(idx, 1);
      } else {
        this.selectedTraceabilityArticleIds.push(articleId);
      }
    },

    /**
     * Stage 3: User confirms article selection -> generate chronological timeline
     */
    async generateTraceabilityTimeline() {
      if (!this.selectedTraceabilityArticleIds.length) {
        this.triggerSummarySnackbar({
          title: this.tLabel('warning', 'Attention'),
          message: this.tLabel('select_at_least_one_article', 'Veuillez sélectionner au moins un article à tracer.'),
          color: 'warning',
          icon: 'mdi-alert',
        });
        return;
      }

      this.traceabilityCurrentStage = 3;
      this.traceabilityTimelineLoading = true;
      try {
        const data = await gqlGetTraceabilityPedigreeTimeline(this.selectedTraceabilityArticleIds);
        this.traceabilityTimelineData = data;
        this.traceabilityActiveLotData = data; // Sync with legacy modal/data
      } catch (e) {
        console.warn('generateTraceabilityTimeline GraphQL error, fallback to REST:', e);
        try {
          const payload = {
            balance_ids: this.selectedTraceabilityArticleIds,
          };
          const r = await axios.post('/api/warehouses/traceability/pedigree-timeline', payload);
          this.traceabilityTimelineData = r.data;
          this.traceabilityActiveLotData = r.data;
        } catch (err) {
          console.error('generateTraceabilityTimeline fallback error:', err);
          this.triggerSummarySnackbar({
            title: this.tLabel('error', 'Erreur'),
            message: this.tLabel('error_generating_timeline', 'Impossible de générer la traçabilité chronologique.'),
            color: 'error',
            icon: 'mdi-alert-circle',
          });
        }
      } finally {
        this.traceabilityTimelineLoading = false;
      }
    },

    goToTraceabilityStage(stage) {
      if (stage === 1) {
        this.traceabilityCurrentStage = 1;
      } else if (stage === 2) {
        if (this.selectedTraceabilityVoucher) {
          this.traceabilityCurrentStage = 2;
        } else {
          this.triggerSummarySnackbar({
            title: this.tLabel('notice', 'Information'),
            message: this.tLabel('select_voucher_first', 'Veuillez d\'abord sélectionner un bon d\'entrée.'),
            color: 'info',
            icon: 'mdi-information-outline',
          });
        }
      } else if (stage === 3) {
        if (this.selectedTraceabilityArticleIds.length > 0) {
          if (!this.traceabilityTimelineData) {
            this.generateTraceabilityTimeline();
          } else {
            this.traceabilityCurrentStage = 3;
          }
        } else {
          this.triggerSummarySnackbar({
            title: this.tLabel('notice', 'Information'),
            message: this.tLabel('select_at_least_one_article', 'Veuillez sélectionner au moins un article.'),
            color: 'warning',
            icon: 'mdi-alert',
          });
        }
      }
    },

    resetTraceabilityWorkflow() {
      this.traceabilityCurrentStage = 1;
      this.selectedTraceabilityVoucher = null;
      this.traceabilityArticlesList = [];
      this.selectedTraceabilityArticleIds = [];
      this.traceabilityTimelineData = null;
    },

    toggleTraceabilityTimelineSort() {
      this.traceabilityTimelineSortOrder = this.traceabilityTimelineSortOrder === 'asc' ? 'desc' : 'asc';
    },

    setTraceabilityTimelineFilter(filter) {
      this.traceabilityTimelineFilter = filter;
    },

    switchToTraceabilityWithLot(lot) {
      const lotNumber = (typeof lot === 'object' && lot !== null) ? (lot.lot_number || lot.raw_lot) : lot;
      const clean = String(lotNumber).trim();
      this.traceabilityTrackingNumbers = [clean];
      this.activeViewMode = 'traceability';
      this.traceabilityCurrentStage = 1;
      this.selectedTraceabilityVoucher = null;
      this.traceabilityArticlesList = [];
      this.selectedTraceabilityArticleIds = [];
      this.traceabilityTimelineData = null;
      this.fetchTraceabilityVouchers();
    },

    // Legacy fallbacks for compatibility
    async fetchTraceabilityLots() {
      return this.fetchTraceabilityVouchers();
    },

    async selectTraceabilityLot(lotNumber) {
      this.quickSelectTrackingNumber(lotNumber);
    },

    toggleStockableTypeFilter(val) {
      const idx = this.filterStockableTypes.indexOf(val);
      if (idx >= 0) {
        this.filterStockableTypes.splice(idx, 1);
      } else {
        this.filterStockableTypes.push(val);
      }
      if (this.activeViewMode === 'stock_par_lot') {
        this.fetchStockParLot(true);
      } else if (this.activeViewMode === 'traceability') {
        if (this.traceabilityCurrentStage === 1) {
          this.fetchTraceabilityVouchers();
        } else if (this.traceabilityCurrentStage === 2 && this.selectedTraceabilityVoucher) {
          this.fetchTraceabilityVoucherArticles(this.selectedTraceabilityVoucher.balance_ids || []);
        } else if (this.traceabilityCurrentStage === 3 && this.selectedTraceabilityArticleIds.length) {
          this.generateTraceabilityTimeline();
        }
      }
    },

    clearStockableTypesFilter() {
      this.filterStockableTypes = [];
      if (this.activeViewMode === 'stock_par_lot') {
        this.fetchStockParLot(true);
      } else if (this.activeViewMode === 'traceability') {
        if (this.traceabilityCurrentStage === 1) {
          this.fetchTraceabilityVouchers();
        } else if (this.traceabilityCurrentStage === 2 && this.selectedTraceabilityVoucher) {
          this.fetchTraceabilityVoucherArticles(this.selectedTraceabilityVoucher.balance_ids || []);
        } else if (this.traceabilityCurrentStage === 3 && this.selectedTraceabilityArticleIds.length) {
          this.generateTraceabilityTimeline();
        }
      }
    },

    // 3. Fetch Chambers Overview
    async fetchChambers() {
      this.chambersLoading = true;
      const params = {
        ...this.getActiveDashboardParams(),
        search: this.chamberSearch || '',
      };
      try {
        const chambers = await gqlGetChambersOverview(params);
        this.chambersList = chambers || [];
      } catch (e) {
        console.warn('fetchChambers GraphQL error, fallback to REST:', e);
        try {
          const r = await axios.get('/api/warehouses/chambers-overview', { params });
          this.chambersList = r.data.chambers || [];
        } catch (err) {
          console.error('fetchChambers fallback error:', err);
        }
      } finally {
        this.chambersLoading = false;
      }
    },

    drillIntoChamber(chamber) {
      this.selectedWarehouseIds = [chamber.id];
      this.saveCachedWarehouses();
      this.activeViewMode = 'stock_par_lot';
      this.fetchStockParLot(true);
    },

    // 4. Fetch Species Overview
    async fetchSpecies() {
      this.speciesLoading = true;
      const params = {
        ...this.getActiveDashboardParams(),
        search: this.speciesSearch || '',
      };
      try {
        const species = await gqlGetSpeciesOverview(params);
        this.speciesList = species || [];
      } catch (e) {
        console.warn('fetchSpecies GraphQL error, fallback to REST:', e);
        try {
          const r = await axios.get('/api/warehouses/species-overview', { params });
          this.speciesList = r.data.species || [];
        } catch (err) {
          console.error('fetchSpecies fallback error:', err);
        }
      } finally {
        this.speciesLoading = false;
      }
    },

    filterBySpeciesLots(species) {
      this.searchQuery = species.article_name;
      this.activeViewMode = 'stock_par_lot';
      this.fetchStockParLot(true);
    },

    // 5. Fetch Movement Journal (NO PAGINATION per user requirement)
    async fetchJournal() {
      this.journalLoading = true;
      const whIds = this.effectiveFilterWarehouseIds;
      try {
        const data = await gqlGetStockMovementsJournal({
          warehouseIds: whIds,
          stockableTypes: this.filterStockableTypes,
          type: this.journalFilterType,
          search: this.journalSearch,
          limit: 4000,
        });
        this.journalList = data.movements || [];
        this.journalTotals = data.totals || {
          total_count: this.journalList.length,
          total_in_weight: 0,
          total_out_weight: 0,
          net_weight: 0,
          total_in_boxes: 0,
          total_out_boxes: 0,
        };
      } catch (e) {
        console.warn('fetchJournal GraphQL error, fallback to REST:', e);
        try {
          const params = {
            warehouse_ids: whIds,
            date_from: this.movementDateFrom || undefined,
            date_to: this.movementDateTo || undefined,
            search: this.journalSearch || undefined,
            movement_type: this.journalFilterType,
            no_pagination: true,
          };
          const r = await axios.get('/api/warehouses/stock-movements-journal', { params });
          this.journalList = r.data.movements || [];
          this.journalTotals = r.data.totals || {
            total_count: this.journalList.length,
            total_in_weight: 0,
            total_out_weight: 0,
            net_weight: 0,
            total_in_boxes: 0,
            total_out_boxes: 0,
          };
        } catch (err) {
          console.error('fetchJournal fallback error:', err);
        }
      } finally {
        this.journalLoading = false;
      }
    },

    // Helpers
    lotStatusColor(status) {
      if (status === 'in_stock') return '#00897B';
      if (status === 'partially_out') return '#FB8C00';
      return '#9E9E9E';
    },

    lotStatusLabel(status) {
      if (status === 'in_stock') return this.tLabel('in_stock_label', 'En Stock');
      if (status === 'partially_out') return this.tLabel('partially_out', 'Partiellement Sorti');
      return this.tLabel('depleted', 'Épuisé');
    },

    ageColor(days) {
      if (days < 7) return '#00897B';
      if (days <= 30) return '#1E88E5';
      if (days <= 90) return '#FB8C00';
      return '#E53935';
    },

    getAgeClass(days) {
      const d = Number(days) || 0;
      if (d < 7) return 'age-fresh';
      if (d <= 30) return 'age-optimal';
      if (d <= 90) return 'age-warning';
      return 'age-alert';
    },

    tIcon(cleanType) {
      if (cleanType === 'PackageType') return 'mdi-package-variant-closed';
      if (cleanType === 'GuanoType') return 'mdi-sprout';
      return 'mdi-fish';
    },

    tColor(cleanType) {
      if (cleanType === 'PackageType') return '#6D4C41';
      if (cleanType === 'GuanoType') return '#2E7D32';
      return '#00897B';
    },

    formatEventTitle(ev) {
      if (!ev) return '';
      const id = ev.source_id || '';
      const action = ev.event_action;
      
      if (action === 'inflow_charge') {
        return this.tLabel('event_inflow_charge', 'Entrée Réception / Charge #{id}').replace('{id}', id);
      }
      if (action === 'inflow_production') {
        return this.tLabel('event_inflow_production', 'Entrée Production #{id}').replace('{id}', id);
      }
      if (action === 'inflow_transfer') {
        return this.tLabel('event_inflow_transfer', 'Entrée Transfert Inter-Chambres #{id}').replace('{id}', id);
      }
      if (action === 'inflow_inventory') {
        return this.tLabel('event_inflow_inventory', 'Entrée Calibrage Inventaire #{id}').replace('{id}', id);
      }
      if (action === 'inflow_default') {
        return this.tLabel('event_inflow_default', 'Entrée en Stock #{id}').replace('{id}', id);
      }
      if (action === 'outflow_shipping') {
        return this.tLabel('event_outflow_shipping', 'Expédition / Vente Client #{id}').replace('{id}', id);
      }
      if (action === 'outflow_production') {
        return this.tLabel('event_outflow_production', 'Consommation Atelier Production #{id}').replace('{id}', id);
      }
      if (action === 'outflow_transfer') {
        return this.tLabel('event_outflow_transfer', 'Transfert Sortant Chambre #{id}').replace('{id}', id);
      }
      if (action === 'outflow_reset') {
        return this.tLabel('event_outflow_reset', 'Ajustement Réinitialisation Stock');
      }
      if (action === 'outflow_default') {
        return this.tLabel('event_outflow_default', 'Sortie de Stock #{id}').replace('{id}', id);
      }

      if (ev.title) {
        if (ev.title.includes('Entrée Calibrage Inventaire')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_inflow_inventory', 'Entrée Calibrage Inventaire #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Entrée Réception / Charge')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_inflow_charge', 'Entrée Réception / Charge #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Entrée Production')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_inflow_production', 'Entrée Production #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Entrée Transfert Inter-Chambres')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_inflow_transfer', 'Entrée Transfert Inter-Chambres #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Expédition / Vente Client')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_outflow_shipping', 'Expédition / Vente Client #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Consommation Atelier Production')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_outflow_production', 'Consommation Atelier Production #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Transfert Sortant Chambre')) {
          const match = ev.title.match(/#(\d+)/);
          return this.tLabel('event_outflow_transfer', 'Transfert Sortant Chambre #{id}').replace('{id}', match ? match[1] : id);
        }
        if (ev.title.includes('Ajustement Réinitialisation Stock')) {
          return this.tLabel('event_outflow_reset', 'Ajustement Réinitialisation Stock');
        }
      }

      return ev.title || '';
    },

    directionLabel(ev) {
      if (!ev) return '';
      if (ev.is_inflow) {
        return this.tLabel('direction_inflow', 'ENTRÉE');
      }
      if (ev.type === 'transfer') {
        return this.tLabel('direction_transfer', 'TRANSFERT');
      }
      return this.tLabel('direction_outflow', 'SORTIE');
    },

    voucherTypeLabel(type) {
      if (type === 'Charge') return this.tLabel('voucher_type_charge', 'Charge / Réception');
      if (type === 'Production') return this.tLabel('voucher_type_production', 'Production');
      if (type === 'Inventory') return this.tLabel('voucher_type_inventory', 'Inventaire');
      if (type === 'Transfer') return this.tLabel('voucher_type_transfer', 'Transfert');
      return type || '';
    },

    articleTypeLabel(cleanType) {
      if (cleanType === 'FishType') {
        return this.tLabel('stockable_fishtype_short', 'Poisson');
      }
      if (cleanType === 'GuanoType') {
        return this.tLabel('stockable_guanotype_short', 'Guano');
      }
      if (cleanType === 'PackageType') {
        return this.tLabel('stockable_packagetype_short', 'Emballage');
      }
      return cleanType || '';
    },

    formatPartnerLabel(partner) {
      if (!partner) return '-';
      if (partner === 'Inventaire') return this.tLabel('partner_inventory', 'Inventaire');
      if (partner === 'Usine') return this.tLabel('partner_factory', 'Usine');
      if (partner === 'Sortie') return this.tLabel('partner_outflow', 'Sortie');
      if (partner === 'Atelier de Traitement') return this.tLabel('partner_processing_workshop', 'Atelier de Traitement');
      return partner;
    },

    srcLabel(sourceType) {
      if (!sourceType) return this.tLabel('movement', 'Mouvement');
      if (sourceType.includes('Shipping')) return this.tLabel('src_shipping', 'Expédition');
      if (sourceType.includes('Production')) return this.tLabel('src_production', 'Production');
      if (sourceType.includes('Charge')) return this.tLabel('src_reception', 'Réception');
      if (sourceType.includes('Transfer')) return this.tLabel('src_transfer', 'Transfert');
      if (sourceType.includes('Inventory')) return this.tLabel('src_inventory', 'Inventaire');
      return sourceType;
    },

    srcColor(sourceType) {
      if (!sourceType) return 'grey';
      if (sourceType.includes('Shipping')) return '#372e7d';
      if (sourceType.includes('Production')) return '#00897B';
      if (sourceType.includes('Charge')) return '#1565C0';
      if (sourceType.includes('Transfer')) return '#F9A825';
      if (sourceType.includes('Inventory')) return '#6D4C41';
      return 'grey';
    },

    goToSource(article) {
      if (!article?.clean_source) return;
      const src = article.clean_source;
      const id = article.source_id;
      if (src === 'DetailCharge') this.$router.push(`/charges/view/${id}`);
      else if (src === 'DetailProduction') this.$router.push(`/productions/view/${id}`);
      else if (src === 'WarehouseTransfer') this.$router.push(`/warehouse-transfers/view/${id}`);
    },

    goToSourceOp(op) {
      if (!op?.source_type || !op?.source_id) return;
      const src = op.source_type;
      const id = op.source_id;
      if (src === 'DetailShipping') this.$router.push(`/shippings/view/${id}`);
      else if (src === 'DetailProduction') this.$router.push(`/productions/view/${id}`);
      else if (src === 'WarehouseTransfer') this.$router.push(`/warehouse-transfers/view/${id}`);
    },

    // Export to Excel / CSV
    exportToExcel() {
      const cur = this.main?.currency || 'Dh';
      const headers = [
        this.tLabel('reception_tracking_number', 'Reception Tracking No.'),
        this.tLabel('date', 'Date'),
        this.tLabel('age_days', 'Age (Days)'),
        this.tLabel('stock_regime', 'Stock Regime'),
        this.tLabel('partner', 'Partner'),
        this.tLabel('sejour_amount', `Séjour (${cur})`),
        this.tLabel('supplier', 'Supplier / Boat'),
        this.tLabel('chambers', 'Chambers'),
        this.tLabel('species', 'Species'),
        this.tLabel('initial_weight_label', 'Initial Weight (Kg)'),
        this.tLabel('remaining_weight_label', 'Remaining Weight (Kg)'),
        this.tLabel('exited_weight', 'Exited Weight (Kg)'),
        this.tLabel('destocking_rate', 'Consumption Rate (%)'),
        this.tLabel('remaining_boxes', 'Remaining Boxes'),
        this.tLabel('wap', `WAP (${cur}/Kg)`),
        this.tLabel('valuation', `Valuation (${cur})`),
        this.tLabel('status', 'Status'),
      ];
      const rows = this.lots.map(l => [
        `"${l.lot_number}"`,
        l.first_date || '',
        l.age_days,
        `"${(l.stock_types || []).includes('third_party') ? this.tLabel('client_partner_stock', 'Client / Partner Stock') : this.tLabel('company_stock', 'Company Stock')}"`,
        `"${(l.partners || []).join(', ').replace(/"/g, '""')}"`,
        l.sejour_amount ?? 0,
        `"${(l.supplier_name || '').replace(/"/g, '""')}"`,
        `"${l.warehouses.map(w => w.name).join(', ')}"`,
        `"${(l.species_list || []).join(', ')}"`,
        l.initial_weight,
        l.remaining_weight,
        l.exited_weight,
        l.consumption_pct,
        l.remaining_boxes,
        l.avg_unit_price,
        l.total_valuation,
        this.lotStatusLabel(l.status),
      ]);

      const csvContent = 'data:text/csv;charset=utf-8,\uFEFF'
        + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');

      const encodedUri = encodeURI(csvContent);
      const link = document.createElement('a');
      link.setAttribute('href', encodedUri);
      link.setAttribute('download', `Stock_Par_Suivi_Reception_${new Date().toISOString().substring(0, 10)}.csv`);
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);

      this.triggerSummarySnackbar({
        title: this.tLabel('export_excel', 'Export Excel'),
        message: `${this.lots.length} ${this.tLabel('records', 'records')}`,
        color: '#a21ee5',
        icon: 'mdi-file-excel',
      });
    },

    async openPrintDialog(view = null) {
      let target = view || this.activeViewMode || 'stock_par_lot';
      if (target === 'traceability') target = 'stock_par_lot';
      this.printModalTargetView = target;
      this.printModalOpen = true;
      await this.ensureViewDataLoaded(target);
    },

    printReport(view = null) {
      this.openPrintDialog(view);
    },

    async onPrintModalViewChange(view) {
      this.printModalTargetView = view;
      await this.ensureViewDataLoaded(view);
    },

    onPrintModalDataLoaded({ view, data, totals, summary }) {
      if (view === 'chambers' && (!this.chambersList || !this.chambersList.length)) {
        this.chambersList = data;
      } else if (view === 'species' && (!this.speciesList || !this.speciesList.length)) {
        this.speciesList = data;
      } else if (view === 'journal' && (!this.journalList || !this.journalList.length)) {
        this.journalList = data;
        if (totals) this.journalTotals = totals;
      } else if (view === 'analytics' && (!this.analyticsData || !this.analyticsData.timeline)) {
        this.analyticsData = data;
      } else if (view === 'stock_par_lot' && (!this.lots || !this.lots.length)) {
        this.lots = data;
        if (summary) this.lotsSummary = summary;
      }
    },

    async ensureViewDataLoaded(view) {
      try {
        if (view === 'stock_par_lot') {
          if (!this.lots || !this.lots.length) {
            await this.fetchStockParLot();
          }
        } else if (view === 'chambers') {
          if (!this.chambersList || !this.chambersList.length) {
            await this.fetchChambers();
          }
        } else if (view === 'species') {
          if (!this.speciesList || !this.speciesList.length) {
            await this.fetchSpecies();
          }
        } else if (view === 'journal') {
          if (!this.journalList || !this.journalList.length) {
            await this.fetchJournal();
          }
        } else if (view === 'analytics') {
          if (!this.analyticsData || !this.analyticsData.timeline || !this.analyticsData.timeline.length) {
            await this.fetchAnalytics();
          }
        } else if (view === 'traceability') {
          if (!this.traceabilityVouchersList || !this.traceabilityVouchersList.length) {
            await this.fetchTraceabilityVouchers();
          }
        }
      } catch (e) {
        console.error('[WarehouseDashboard] ensureViewDataLoaded error for ' + view, e);
      }
    },

    onDocumentPrinted({ view, columns }) {
      this.triggerSummarySnackbar({
        title: this.tLabel('print', 'Impression'),
        message: `${this.tLabel('warehouse_print_modal_title', 'Rapport')} (${columns.length} ${this.tLabel('selected_columns_count', 'colonnes')})`,
        color: '#a21ee5',
        icon: 'mdi-printer-check',
      });
    },

    // =========================================================================
    // MULTI-COLUMN FILTER METHODS & TIERS (ALL WAREHOUSE TABLES)
    // =========================================================================
    hasLotColFilter(key) {
      return Boolean(this.lotColFilters[key] && this.lotColFilters[key].length > 0);
    },
    hasSpeciesColFilter(key) {
      return Boolean(this.speciesColFilters[key] && this.speciesColFilters[key].length > 0);
    },
    hasJournalColFilter(key) {
      return Boolean(this.journalColFilters[key] && this.journalColFilters[key].length > 0);
    },

    clearLotColFilter(key) {
      if (this.lotColFilters[key]) {
        this.lotColFilters[key] = [];
      }
    },
    clearAllLotColFilters() {
      Object.keys(this.lotColFilters).forEach(k => {
        this.lotColFilters[k] = [];
      });
      this.triggerSummarySnackbar({
        title: this.tLabel('filter', 'Filtres'),
        message: this.tLabel('filters_cleared', 'Filtres de colonnes effacés'),
        color: '#a21ee5',
        icon: 'mdi-filter-off',
      });
    },

    getLotColTitle(key) {
      const titles = {
        lot_number: this.tLabel('lot_number', 'N° Suivi Réception'),
        status: this.tLabel('status', 'Statut'),
        date: this.tLabel('date', 'Date'),
        supplier: this.tLabel('suppliers', 'Fournisseur'),
        chamber: this.tLabel('chamber_location', 'Chambre Froide'),
        species: this.tLabel('contained_species', 'Espèces / Articles'),
        rem_weight: this.tLabel('remaining', 'Solde en Stock'),
        boxes: this.tLabel('package_count', 'Cartons'),
        valuation: this.tLabel('total_price', 'Valeur'),
      };
      return titles[key] || key;
    },

    formatLotColFilterDisplay(key, vals) {
      if (!vals || !vals.length) return '';
      if (key === 'status') {
        return vals.map(s => this.lotStatusLabel(s)).join(', ');
      }
      if (key === 'lot_number') {
        return vals.map(v => '#' + v).join(', ');
      }
      if (key === 'rem_weight' || key === 'boxes' || key === 'valuation') {
        const opts = this.lotFilterOpts(key);
        const map = Object.fromEntries(opts.map(o => [o.value, o.label]));
        return vals.map(v => map[v] || v).join(', ');
      }
      return vals.join(', ');
    },

    lotFilterOpts(key) {
      const items = this.lots || [];
      if (key === 'lot_number') {
        const map = {};
        items.forEach(l => {
          const val = String(l.lot_number);
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort((a, b) => a.localeCompare(b, undefined, { numeric: true })).map(v => ({
          value: v,
          label: '#' + v,
          count: map[v],
        }));
      }
      if (key === 'status') {
        const map = {};
        items.forEach(l => {
          const val = l.status || 'in_stock';
          map[val] = (map[val] || 0) + 1;
        });
        return ['in_stock', 'partially_out', 'depleted'].filter(s => map[s] != null).map(s => ({
          value: s,
          label: this.lotStatusLabel(s),
          count: map[s] || 0,
        }));
      }
      if (key === 'date') {
        const map = {};
        items.forEach(l => {
          const val = l.first_date ? this.main.formateDate(l.first_date) : '-';
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort().reverse().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'supplier') {
        const map = {};
        items.forEach(l => {
          const val = (l.supplier_name && l.supplier_name !== '-') ? l.supplier_name.trim() : '-';
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'chamber') {
        const map = {};
        items.forEach(l => {
          const val = l.primary_warehouse || '-';
          map[val] = (map[val] || 0) + 1;
          if (Array.isArray(l.warehouses)) {
            l.warehouses.forEach(w => {
              const wn = typeof w === 'object' ? w.name : w;
              if (wn && wn !== val && wn !== '-') map[wn] = (map[wn] || 0) + 1;
            });
          }
        });
        return Object.keys(map).sort().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'species') {
        const map = {};
        items.forEach(l => {
          (l.species_list || []).forEach(sp => {
            if (sp && sp !== '-') map[sp] = (map[sp] || 0) + 1;
          });
        });
        return Object.keys(map).sort().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'rem_weight') {
        const tiers = [
          { value: 'tier_gt_10k', label: '> 10 000 Kg' },
          { value: 'tier_5k_10k', label: '5 000 - 10 000 Kg' },
          { value: 'tier_1k_5k', label: '1 000 - 5 000 Kg' },
          { value: 'tier_lt_1k', label: '< 1 000 Kg' },
          { value: 'tier_zero', label: this.tLabel('zero_depleted', '0 Kg (Épuisé)') },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(l => this.getWeightTier(l.remaining_weight) === t.value).length,
        })).filter(t => t.count > 0);
      }
      if (key === 'boxes') {
        const bUnit = this.tLabel('boxes', 'cartons');
        const tiers = [
          { value: 'box_gt_1000', label: `> 1 000 ${bUnit}` },
          { value: 'box_500_1000', label: `500 - 1 000 ${bUnit}` },
          { value: 'box_100_500', label: `100 - 500 ${bUnit}` },
          { value: 'box_lt_100', label: `< 100 ${bUnit}` },
          { value: 'box_zero', label: `0 ${bUnit}` },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(l => this.getBoxesTier(l.remaining_boxes) === t.value).length,
        })).filter(t => t.count > 0);
      }
      if (key === 'valuation') {
        const tiers = [
          { value: 'val_gt_100k', label: `> 100 000 ${this.main.currency}` },
          { value: 'val_50k_100k', label: `50 000 - 100 000 ${this.main.currency}` },
          { value: 'val_10k_50k', label: `10 000 - 50 000 ${this.main.currency}` },
          { value: 'val_lt_10k', label: `< 10 000 ${this.main.currency}` },
          { value: 'val_zero', label: `0 ${this.main.currency}` },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(l => this.getValuationTier(l.total_valuation) === t.value).length,
        })).filter(t => t.count > 0);
      }
      return [];
    },

    speciesFilterOpts(key) {
      const items = this.speciesList || [];
      if (key === 'article_name' || key === 'family_name' || key === 'process_name') {
        const map = {};
        items.forEach(s => {
          const val = (s[key] && s[key] !== '-') ? s[key].trim() : '-';
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'rem_weight') {
        const tiers = [
          { value: 'tier_gt_10k', label: '> 10 000 Kg' },
          { value: 'tier_5k_10k', label: '5 000 - 10 000 Kg' },
          { value: 'tier_1k_5k', label: '1 000 - 5 000 Kg' },
          { value: 'tier_lt_1k', label: '< 1 000 Kg' },
          { value: 'tier_zero', label: '0 Kg' },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(s => this.getWeightTier(s.total_weight) === t.value).length,
        })).filter(t => t.count > 0);
      }
      if (key === 'boxes') {
        const tiers = [
          { value: 'box_gt_1000', label: '> 1 000' },
          { value: 'box_500_1000', label: '500 - 1 000' },
          { value: 'box_100_500', label: '100 - 500' },
          { value: 'box_lt_100', label: '< 100' },
          { value: 'box_zero', label: '0' },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(s => this.getBoxesTier(s.total_boxes) === t.value).length,
        })).filter(t => t.count > 0);
      }
      if (key === 'wap') {
        const tiers = [
          { value: 'wap_gt_100', label: `> 100 ${this.main.currency}/Kg` },
          { value: 'wap_50_100', label: `50 - 100 ${this.main.currency}/Kg` },
          { value: 'wap_20_50', label: `20 - 50 ${this.main.currency}/Kg` },
          { value: 'wap_lt_20', label: `< 20 ${this.main.currency}/Kg` },
          { value: 'wap_zero', label: '-' },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(s => this.getWapTier(s.wap) === t.value).length,
        })).filter(t => t.count > 0);
      }
      if (key === 'valuation') {
        const tiers = [
          { value: 'val_gt_100k', label: `> 100 000 ${this.main.currency}` },
          { value: 'val_50k_100k', label: `50 000 - 100 000 ${this.main.currency}` },
          { value: 'val_10k_50k', label: `10 000 - 50 000 ${this.main.currency}` },
          { value: 'val_lt_10k', label: `< 10 000 ${this.main.currency}` },
          { value: 'val_zero', label: `0 ${this.main.currency}` },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(s => this.getValuationTier(s.total_valuation) === t.value).length,
        })).filter(t => t.count > 0);
      }
      return [];
    },

    clearSpeciesColFilter(key) {
      if (this.speciesColFilters[key]) {
        this.speciesColFilters[key] = [];
      }
    },
    clearAllSpeciesColFilters() {
      Object.keys(this.speciesColFilters).forEach(k => {
        this.speciesColFilters[k] = [];
      });
      this.triggerSummarySnackbar({
        title: this.tLabel('filter', 'Filtres'),
        message: this.tLabel('filters_cleared', 'Filtres de colonnes effacés'),
        color: '#a21ee5',
        icon: 'mdi-filter-off',
      });
    },
    getSpeciesColTitle(key) {
      const titles = {
        article_name: this.tLabel('article_type_name', 'Espèce / Article'),
        family_name: this.tLabel('fish_family', 'Famille'),
        process_name: this.tLabel('process', 'Traitement'),
        rem_weight: this.tLabel('remaining_weight_label', 'Poids en Stock'),
        boxes: this.tLabel('package_count', 'Cartons'),
        wap: this.tLabel('wap', 'PMP'),
        valuation: this.tLabel('total_price', 'Valorisation'),
      };
      return titles[key] || key;
    },
    formatSpeciesColFilterDisplay(key, vals) {
      if (!vals || !vals.length) return '';
      if (key === 'rem_weight' || key === 'boxes' || key === 'wap' || key === 'valuation') {
        const opts = this.speciesFilterOpts(key);
        const map = Object.fromEntries(opts.map(o => [o.value, o.label]));
        return vals.map(v => map[v] || v).join(', ');
      }
      return vals.join(', ');
    },

    journalFilterOpts(key) {
      const items = this.journalList || [];
      if (key === 'direction') {
        const inLabel = this.tLabel('direction_inflow', 'IN');
        const outLabel = this.tLabel('direction_outflow', 'OUT');
        const entryLabel = this.tLabel('entry', 'Entrée');
        const exitLabel = this.tLabel('exit', 'Sortie');
        return [
          { value: 'IN', label: `${inLabel} (${entryLabel})`, count: items.filter(m => m.direction === 'IN').length },
          { value: 'OUT', label: `${outLabel} (${exitLabel})`, count: items.filter(m => m.direction === 'OUT').length },
        ].filter(t => t.count > 0);
      }
      if (key === 'date') {
        const map = {};
        items.forEach(m => {
          const val = m.date ? this.main.formateDate(m.date) : '-';
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort().reverse().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'lot_number') {
        const map = {};
        items.forEach(m => {
          const val = String(m.lot_number || '-');
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort((a, b) => a.localeCompare(b, undefined, { numeric: true })).map(v => ({
          value: v,
          label: '#' + v,
          count: map[v],
        }));
      }
      if (key === 'article_name' || key === 'warehouse_name' || key === 'partner_name') {
        const map = {};
        items.forEach(m => {
          const val = (m[key] && m[key] !== '-') ? m[key].trim() : '-';
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'source_type') {
        const map = {};
        items.forEach(m => {
          const val = this.srcLabel(m.source_type) || m.source_type || '-';
          map[val] = (map[val] || 0) + 1;
        });
        return Object.keys(map).sort().map(v => ({ value: v, label: v, count: map[v] }));
      }
      if (key === 'weight') {
        const tiers = [
          { value: 'tier_gt_10k', label: '> 10 000 Kg' },
          { value: 'tier_5k_10k', label: '5 000 - 10 000 Kg' },
          { value: 'tier_1k_5k', label: '1 000 - 5 000 Kg' },
          { value: 'tier_lt_1k', label: '< 1 000 Kg' },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(m => this.getWeightTier(m.weight) === t.value).length,
        })).filter(t => t.count > 0);
      }
      if (key === 'boxes') {
        const tiers = [
          { value: 'box_gt_1000', label: '> 1 000' },
          { value: 'box_500_1000', label: '500 - 1 000' },
          { value: 'box_100_500', label: '100 - 500' },
          { value: 'box_lt_100', label: '< 100' },
        ];
        return tiers.map(t => ({
          ...t,
          count: items.filter(m => this.getBoxesTier(m.boxes) === t.value).length,
        })).filter(t => t.count > 0);
      }
      return [];
    },

    clearJournalColFilter(key) {
      if (this.journalColFilters[key]) {
        this.journalColFilters[key] = [];
      }
    },
    clearAllJournalColFilters() {
      Object.keys(this.journalColFilters).forEach(k => {
        this.journalColFilters[k] = [];
      });
      this.triggerSummarySnackbar({
        title: this.tLabel('filter', 'Filtres'),
        message: this.tLabel('filters_cleared', 'Filtres de colonnes effacés'),
        color: '#a21ee5',
        icon: 'mdi-filter-off',
      });
    },
    getJournalColTitle(key) {
      const titles = {
        date: this.tLabel('date', 'Date'),
        direction: this.tLabel('movement_direction', 'Sens'),
        lot_number: this.tLabel('lot_number', 'N° Suivi'),
        article_name: this.tLabel('article_type_name', 'Article'),
        warehouse_name: this.tLabel('warehouse', 'Chambre'),
        source_type: this.tLabel('source_document', 'Document Source'),
        partner_name: this.tLabel('partner', 'Partenaire'),
        weight: this.tLabel('weight', 'Poids'),
        boxes: this.tLabel('package_count', 'Cartons'),
      };
      return titles[key] || key;
    },
    formatJournalColFilterDisplay(key, vals) {
      if (!vals || !vals.length) return '';
      if (key === 'lot_number') {
        return vals.map(v => '#' + v).join(', ');
      }
      if (key === 'weight' || key === 'boxes') {
        const opts = this.journalFilterOpts(key);
        const map = Object.fromEntries(opts.map(o => [o.value, o.label]));
        return vals.map(v => map[v] || v).join(', ');
      }
      return vals.join(', ');
    },

    getWeightTier(w) {
      const val = Number(w) || 0;
      if (val <= 0) return 'tier_zero';
      if (val >= 10000) return 'tier_gt_10k';
      if (val >= 5000) return 'tier_5k_10k';
      if (val >= 1000) return 'tier_1k_5k';
      return 'tier_lt_1k';
    },

    getBoxesTier(b) {
      const val = Number(b) || 0;
      if (val <= 0) return 'box_zero';
      if (val >= 1000) return 'box_gt_1000';
      if (val >= 500) return 'box_500_1000';
      if (val >= 100) return 'box_100_500';
      return 'box_lt_100';
    },

    getValuationTier(v) {
      const val = Number(v) || 0;
      if (val <= 0) return 'val_zero';
      if (val >= 100000) return 'val_gt_100k';
      if (val >= 50000) return 'val_50k_100k';
      if (val >= 10000) return 'val_10k_50k';
      return 'val_lt_10k';
    },

    getWapTier(p) {
      const val = Number(p) || 0;
      if (val <= 0) return 'wap_zero';
      if (val >= 100) return 'wap_gt_100';
      if (val >= 50) return 'wap_50_100';
      if (val >= 20) return 'wap_20_50';
      return 'wap_lt_20';
    },

    copyToClipboard(text) {
      if (!text) return;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(String(text)).then(() => {
          this.triggerSummarySnackbar({
            title: this.tLabel('copy_reference', 'Copier Référence'),
            message: this.tLabel('copy_success', 'Copié dans le presse-papiers avec succès.'),
            color: '#a21ee5',
            icon: 'mdi-check-circle'
          });
        }).catch(() => {
          this.triggerSummarySnackbar({
            title: this.tLabel('copy_reference', 'Copier Référence'),
            message: String(text),
            color: 'blue-grey',
            icon: 'mdi-content-copy'
          });
        });
      } else {
        this.triggerSummarySnackbar({
          title: this.tLabel('copy_reference', 'Copier Référence'),
          message: String(text),
          color: 'blue-grey',
          icon: 'mdi-content-copy'
        });
      }
    },

    getLotMenuSections(lot) {
      if (!lot) return [];
      const sections = [];

      // 1. Common Actions
      const commonItems = [
        {
          title: this.tLabel('lot_traceability', 'Fiche Traçabilité Complète'),
          icon: 'mdi-timeline-text-outline',
          color: '#a21ee5',
          action: () => this.openTraceability(lot)
        },
        {
          title: this.tLabel('view_traceability', 'Traçabilité Chronologique'),
          icon: 'mdi-timeline-clock-outline',
          color: '#00897B',
          action: () => this.switchToTraceabilityWithLot(lot)
        }
      ];

      const refText = lot.reception_tracking_number || lot.lot_number;
      if (refText) {
        commonItems.push({
          title: this.tLabel('copy_reference', 'Copier N° de Suivi'),
          icon: 'mdi-content-copy',
          color: 'blue-grey',
          action: () => this.copyToClipboard(refText)
        });
      }

      sections.push({
        key: 'common',
        subheader: this.tLabel('common_actions', 'Actions Communes'),
        items: commonItems
      });

      // 2. Workflows & Quality
      const workflowItems = [];
      if (lot.articles && lot.articles[0]) {
        workflowItems.push({
          title: this.tLabel('view_source', 'Voir Document Réception'),
          icon: 'mdi-open-in-new',
          color: '#1565C0',
          action: () => this.goToSource(lot.articles[0])
        });
      }

      if (workflowItems.length > 0) {
        sections.push({
          subheader: this.tLabel('workflows_quality', 'Flux & Documents'),
          items: workflowItems
        });
      }

      // 3. Tools & Export
      sections.push({
        subheader: this.tLabel('tracking_auditing', 'Outils & Données'),
        items: [
          {
            title: this.tLabel('export_excel', 'Exporter ce N° de Suivi'),
            icon: 'mdi-file-excel-outline',
            color: '#2E7D32',
            action: () => this.exportSingleLot(lot)
          }
        ]
      });

      return sections;
    },

    getLotActionSections(lot, chamber, spec) {
      return this.getLotMenuSections(lot);
    },

    exportSingleLot(lot) {
      if (!lot) return;
      try {
        const rows = (lot.articles || []).map(art => ({
          'N° Suivi': lot.reception_tracking_number || lot.lot_number,
          'Date Réception': lot.reception_date || '-',
          'Chambre': lot.chamber || '-',
          'Article': art.article_name || '-',
          'Famille': art.family_name || '-',
          'Poids Net (Kg)': art.net_weight || 0,
          'Colis': art.package_count || 0,
          'PMP': art.unit_price || 0,
          'Statut': lot.status || '-'
        }));
        if (typeof XLSX !== 'undefined') {
          const ws = XLSX.utils.json_to_sheet(rows.length ? rows : [{ 'N° Suivi': lot.reception_tracking_number || lot.lot_number }]);
          const wb = XLSX.utils.book_new();
          XLSX.utils.book_append_sheet(wb, ws, 'Lot_' + (lot.reception_tracking_number || lot.lot_number));
          XLSX.writeFile(wb, `Lot_${lot.reception_tracking_number || lot.lot_number}.xlsx`);
          this.triggerSummarySnackbar({
            title: this.tLabel('export_excel', 'Export Excel'),
            message: `Lot ${lot.reception_tracking_number || lot.lot_number} exporté avec succès.`,
            color: '#2E7D32',
            icon: 'mdi-file-excel'
          });
        }
      } catch (e) {
        console.error(e);
      }
    },
  },
};
