---
name: cold-storage-warehouse-erp
description: Frozen-fish cold-storage warehouse ERP domain and UI/backend architecture guide covering Company vs Client Custody vs Emballage/Packaging dual-UOM scopes, 4-tier hierarchy (Family -> Species/Article -> Balance Lots -> Chronological Timeline), Inventory Checkpoint baseline dots, real-time WAP & WebSocket cache sync, high-volume SQL aggregation, and BluePrintFish light/dark UX discipline.
---

# Cold-Storage Warehouse ERP Architecture & Design

Use this skill whenever designing, extending, auditing, or optimizing frozen-fish cold-storage warehouse features in BluePrintFish (Laravel backend + Vue 3 / Vuetify 3 frontend).

## 1. Three Warehouse Scopes (Strict Isolation from Spare Parts)

Always exclude `stock_type = 'spare_parts'` (MRO) from every merchandise and packaging query. Partition all cold-storage chambers into three mutually exclusive scopes:

| Scope | DB Predicate | Primary Focus | WAP Rules |
|---|---|---|---|
| `company` | `stock_type = 'company'` AND `warehouse_type != 'PackageType'` AND `is_carton_source = 0` | Company-owned frozen fish (`FishType`) & by-products (`GuanoType`) | 4-tier: Chamber Dated -> Chamber Ongoing -> Global Dated -> Global Ongoing -> Historical `unit_price` |
| `client` | `stock_type = 'third_party'` AND `warehouse_type != 'PackageType'` AND `is_carton_source = 0` | Client/Partner custody chambers (`client_id` / `supplier_id`) + Séjour daily storage accrual | Chamber-specific WAP rules ONLY (`includeGlobal = false`), else historical `unit_price` |
| `packaging` | `stock_type != 'spare_parts'` AND (`warehouse_type = 'PackageType'` OR `is_carton_source = 1`) | Cartons, master boxes, bags, & consumables (`PackageType`) | Historical `unit_price` / `total_price / initial_qty` |

## 2. Dual-UOM (Kg vs Units)

Never assume every `warehouse_balances` row is measured in kilograms:

- **`PackageType` balances** (`stockable_type` contains `PackageType`):
  - Initial quantity = `package_count`
  - Consumed quantity = `SUM(warehouse_balance_operations.package_count)`
  - Remaining quantity = `max(0, package_count - out_packages)`
  - Unit = `'units'`
  - Historical unit price = `unit_price > 0 ? unit_price : (total_price / package_count)`
- **`FishType` and `GuanoType` balances**:
  - Initial quantity = `total_weight`
  - Consumed quantity = `SUM(warehouse_balance_operations.weight)`
  - Remaining quantity = `max(0, total_weight - out_weight)`
  - Remaining boxes = `initial_weight > 0 ? round(package_count * (remaining_qty / initial_weight), 2) : 0` (when `remaining_qty > 0`, else `0`)
  - Unit = `'Kg'`
  - Historical unit price = `unit_price > 0 ? unit_price : (total_price / total_weight)`

## 3. 4-Tier Hierarchical Drill-Down

Present stock progressively instead of flat 62k-row dumps:

1. **Tier 1 — Family / Category Groups** (`GET /api/warehouses/hub/overview`):
   - `FishType`: grouped by `fish_family_id` (`group_key: "FishType:family:{id}"`, `group_type: "fish_family"`).
   - `GuanoType`: grouped under `group_key: "GuanoType:all"`, `group_type: "guano_category"`.
   - `PackageType`: grouped under `group_key: "PackageType:all"`, `group_type: "package_category"`.
   - Always compute `category_counts: { all, FishType, GuanoType, PackageType }` across all matching articles BEFORE applying the `article_category` chip filter so badge counts remain accurate while toggling categories.
2. **Tier 2 — Distinct Species / Articles** (`articles` inside each group):
   - Aggregates `balances_count`, `stock_in_qty`, `stock_out_qty`, `remaining_qty`, `remaining_boxes`, `total_valuation`, `weighted_avg_wap` (`effective_wap`), `configured_wap`, `is_wap_configured`, `wap_source`, `wap_scope`, `wap_date_start`, `wap_date_end`, `historical_avg_price`, and `warehouse_ids`.
   - Displays inline dynamic WAP pill on `FishType` rows with quick edit trigger (`POST /api/fish-types/{id}/waps`).
3. **Tier 3 — Balance Lots** (`GET /api/warehouses/hub/article-balances`):
   - Lazy-loaded on expanding Tier 2 for a specific `(stockable_type, stockable_id)` with the active hub filters.
   - Displays Lot / Tracking #, Chamber (+ Partner/Client chip), Entry Date, Source, Initial / Exited / Remaining qty, Boxes + Packaging Type, Unit Price / WAP, Total Valuation, Séjour days & amount, Status (`in_stock`, `partially_out`, `depleted`), and Operations count.
4. **Tier 4 — Chronological Balance Timeline** (`GET /api/warehouses/hub/balance-timeline/{balance}`):
   - Ascending ledger starting with the initial `stock_in` balance entry (`direction: 'in'`, `running_qty = initial_qty`, `running_boxes = initial_boxes`), followed by every `warehouse_balance_operations` row ordered by `date ASC, id ASC` (`direction: 'out'`), decrementing `running_qty` and `running_boxes` step-by-step and flagging `in_selected_range` against `[date_start, date_end]`.

## 4. Date Range, Historical Reconstruction & High-Volume SQL Discipline

The `warehouse_balances` table scales past 62k+ rows and `warehouse_balance_operations` grows much larger. Follow these rules on every backend hub query:

- **Never** hydrate 62k+ `WarehouseBalance` Eloquent models or run N+1 `$balance->operations()` queries.
- Use `DB::table(...)` with explicit column selects and grouped SQL aggregates on `warehouse_balance_operations`:
  - `out_before_ref` (`wbo.date <= refDateUpper`): reconstructs true `remaining_qty = max(0, initial_qty - out_before_ref)` at any historical reference date `ref_date = date_end ?: today`.
  - `out_in_range` (`wbo.date >= date_start AND wbo.date <= date_end`): reports outflows inside the selected period.
- **SQLite & MySQL Portability**:
  - Always use `WarehouseValuationService::dateUpperBound($dateYmd)` for `<=` comparisons on `DATE` columns (handles SQLite `'Y-m-d 23:59:59'` vs MySQL `'Y-m-d'`).
  - Normalize date strings via `substr((string) $row->date, 0, 10)` in PHP or driver-safe SQL expressions; never assume MySQL-only `DATE_FORMAT` / `DATEDIFF` in shared queries without checking `DB::connection()->getDriverName()`.
- **Date Range Inclusion Rule** (when `date_start` & `date_end` are both set):
  - Consider balances with `date <= dateUpperBound(date_end)`.
  - Include a balance if ANY of these hold:
    1. Entry `date` is inside `[date_start, date_end]`
    2. At least one operation occurred inside `[date_start, date_end]`
    3. `remaining_qty > 0` as of `date_end` (carried-over active stock)
  - `stock_in_qty` = entry qty if entry `date` is inside `[date_start, date_end]`, otherwise `0` (or full entry qty when no date range is set).
  - `stock_out_qty` = `out_in_range` when range is set, else `out_before_ref`.

## 5. Inventory Checkpoint Baseline Dots

- Endpoint `GET /api/warehouses/hub/inventory-markers` returns physical inventory dates from `detail_inventories` joined with `inventories` and `warehouses`, supplemented by any `warehouse_stock_resets` dates without a matching `detail_inventories` entry, scoped to the active `scope` and optional `warehouse_ids`.
- Frontend renders these dates in VCalendar as dot attributes with hover popovers (`Inventory: <Warehouse> (<count> items)`) and exposes a one-click **"Since Last Inventory"** range preset (`last_marker_date` -> `today`).

## 6. Real-Time WAP Valuation & WebSocket Cache Sync

- Always reuse `WarehouseValuationService::prepareValuationContext($refDate, $valuationMode, $warehousesMeta)` and `evaluateRowWithContext()` — never duplicate WAP precedence or Séjour rate math.
- Wrap hub reads in `WarehouseCacheService::remember(...)` so cache version `wh_stock_cache_version` automatically invalidates whenever `FishTypeWap`, `Warehouse`, `WarehouseBalance`, `WarehouseBalanceOperation`, `Inventory`, `WarehouseStockReset`, `SejourRate`, `Charge`, `Production`, `Shipping`, or `WarehouseTransfer` mutates.
- In Vue, preserve per-scope state (`company`, `client`, `packaging`) and listen to WebSocket `model-changed` events via `mitt` / `Warehouse` Pinia store `hubVersion`, refreshing overview + currently expanded Tier 3/4 rows in place and surfacing a **Rule 5 Summary Snackbar**.

## 7. Light / Dark UX & BluePrintFish Visual Discipline

- **Module Palette** (`CLAUDE.md`):
  - Hero Header: `background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%)`
  - Primary Accent / Input Color: `#a21ee5`
  - **NEVER** use `color="info"` or `class="text-info"` anywhere in Warehouse components.
- **Inputs**: Match `AddCharge` style (`variant="outlined"`, `density="compact"`, `rounded="pill"`, `color="#a21ee5"`, `hide-details` where appropriate).
- **Sticky Totals Footer**: Use `.erp-tfoot.erp-tfoot--storage-invoice` inside bounded scroll containers (`max-height: calc(100vh - 320px); overflow: auto;`).
- **Dark Theme**: Never hardcode pure white/black backgrounds or borders; use `rgb(var(--v-theme-surface))`, `rgba(var(--v-border-color), var(--v-border-opacity))`, and `.v-theme--dark` overrides, plus theme-adaptive `vue-skeleton-loader` shimmer states.
- **i18n**: Every label, status, tooltip, snackbar, and chart axis must be translated in `locals/{en,fr,es}.json` and `resources/js/locales/{en,fr,es}/app.json`.
