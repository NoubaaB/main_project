# Jupiter ERP — Controlled AI Production Mutation Stage Operations Runbook

**Stage / Scope:** `4e_production_pilot` (`allowed_modules = ['spare_parts', 'charges', 'production']`) — **Shipping strictly excluded**  
**LLM Runtime:** Unsloth Studio only (`UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false`, never external LLM fallback)  
**Default Production Posture:** **DISABLED BY DEFAULT** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, plus hardcoded `app()->environment('production')` lock in [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php))

---

## 1. Controlled Stage Scope & Explicit Exclusions

The Stage 4E Production Stage extends the **Stage 4A–4C AI Mutation Foundation** (proposal staging, human confirmation, typed challenge, optimistic concurrency, idempotency, and tamper-evident 7-year hash-chained audit logging) to **Production** batches behind strict domain-service allowlists and kill switches.

- **Stage Identifier:** `4e_production_pilot`
- **Allowlisted Modules:** `allowed_modules = ['spare_parts', 'charges', 'production']`
- **Explicit Exclusions:**
  - **Shipping Strictly Excluded:** `shipping` remains disabled and blocked at catalog, guard, and execution boundaries. Do not enable Shipping in `4e_production_pilot`.
  - **No Invoices, Payments, or Closings:** `supplier_invoices`, `client_invoices`, `supplier_payments`, `client_payments`, `fiscal_year_closings`, `client_fiscal_year_closings`, raw SQL, and generic Eloquent CRUD remain strictly blocked.
  - **Zero Hard Deletes:** Productions use `SoftDeletes` (`deleted_at`) plus atomic compensation/reversal of primary and secondary packaging warehouse operations — never hard deletes.
  - **Zero Automatic Invoicing or Ledger Posting:** AI proposals never generate or post `SupplierInvoice`, `ClientInvoice`, `SupplierPayment`, `ClientPayment`, or accounting ledger entries automatically.
  - **Zero Autonomous Writes:** Proactive AI Agent alerts or chat suggestions may only **stage** a proposal; a human operator must review the server-computed summary and explicitly confirm before execution.

---

## 2. Allowlisted Production Actions

All Production AI mutations execute exclusively through the allowlisted `ProductionDomainService` (`App\Services\Production\ProductionDomainService`) registered in [`ProductionMutationCatalog`](../app/Services/Ai/Mutations/ProductionMutationCatalog.php) behind the Stage 4A–4C proposal/confirmation pipeline:

| Action Key | Behavior & Domain Guarantees | Typed Confirmation Challenge |
|---|---|---|
| `create_draft_production` | Creates a new draft [`Production`](../app/Models/Production.php) (`allow_invoice = false`) and its [`DetailProduction`](../app/Models/DetailProduction.php) lines with server-computed secondary packaging costs, material equilibrium metrics, lot traceability, and merchandise warehouse effects. | Required when `total_price >= high_value_mad_threshold` or high-impact policy thresholds trigger. |
| `update_draft_production` | Updates mutable header/detail fields on an existing **draft** production (`allow_invoice = false`, not invoiced or QC-locked), reversing prior warehouse operations and reapplying server-computed stock, packaging, and equilibrium metrics under optimistic concurrency. | Required when `total_price >= high_value_mad_threshold` or high-impact policy thresholds trigger. |
| `submit_draft_production` | Transitions a validated draft production to **invoicing-ready** (`allow_invoice = true`). Does **not** create or post a supplier or client invoice, payment, or ledger entry. | **Always required** (state transition to invoicing-ready). |
| `cancel_draft_production` | Soft-deletes a draft production (`deleted_at`) and atomically reverses all linked primary (`WarehouseBalance`) and secondary packaging (`WarehouseBalanceOperation`) warehouse effects within a single DB transaction. | **Always required** (destructive state reversal). |
| `bulk_create_draft_productions` | All-or-nothing batch creation of draft productions (`allow_invoice = false`) with duplicate tracking number rejection by default and bounded item, MAD, weight, and box guardrails. | **Always required** (bulk operational/financial mutation). |

---

## 3. Equilibrium, Secondary Packaging & Lot/Bon Traceability Safeguards

Every Production proposal is validated and recomputed server-side at **both** staging time and execution time; model or client-supplied computed totals are never trusted:

1. **Server-Computed Material Equilibrium:**
   - Mirrors the ERP formula in [`ProductionController::computeEquilibrium()`](../app/Http/Controllers/ProductionController.php):
     - `fresh_reception_weight` = sum of `weight` across linked `Charge` (`detail_charges`) rows where `stockable` is `FishType` (`type = 'fresh'`).
     - `frozen_production_weight` = sum of `weight` across `detail_productions` rows where `stockable` is `FishType` (`type = 'frozen'`).
     - `guano_production_weight` = sum of `weight` across `detail_productions` rows where `stockable_type` is `GuanoType`.
     - `equilibrium = round((frozen_production_weight + guano_production_weight) - fresh_reception_weight, 2)`
     - `equilibrium_status` = `'surplus'` when `equilibrium > 0`, `'shortage'` when `equilibrium < 0`, or `'balanced'` when `0`.
2. **Server-Computed Secondary Packaging Costs:**
   - Detail lines are enriched server-side via [`SecondaryPackagingService`](../app/Services/SecondaryPackagingService.php) and [`PackageSecondaryConfig`](../app/Models/PackageSecondaryConfig.php) using the production date, computing `secondary_packaging_cost` per line and `total_secondary_packaging_cost` on the parent `Production`.
   - Line totals (`weight`, `unit_price`, `total_price`) and batch totals (`total_weight`, `total_price`) are recomputed deterministically server-side in MAD.
3. **Lot / Bon Traceability & Duplicate Detection:**
   - Preserves `charge_id` linkage, `production_type` (`intern`, `extern`, `standard`, `sous_traitance`, `guano`), `fishery_id`, `ship_id`, `origin_id`, `supplier_id`, `client_id`, `reception_tracking_number`, `tracking_onp_numbers`, and `production_tracking_number`.
   - Enforces duplicate tracking detection across active productions (scoped by `production_category_id` and tracking arrays) and rejects duplicates across bulk batches by default (all-or-nothing rollback on collision).
4. **Bounded Guardrail Limits ([`.env.example`](../.env.example) Overrides):**
   - `AI_MUTATIONS_PRODUCTION_MAX_SINGLE_MAD=5000000` — maximum total value (MAD) per single production proposal.
   - `AI_MUTATIONS_PRODUCTION_MAX_BULK_MAD=25000000` — maximum aggregate MAD value per bulk production batch.
   - `AI_MUTATIONS_PRODUCTION_MAX_LINES=50` — maximum `DetailProduction` lines per single production.
   - `AI_MUTATIONS_PRODUCTION_MAX_UNIT_PRICE_MAD=100000` — maximum MAD unit price per detail line.
   - `AI_MUTATIONS_PRODUCTION_MAX_WEIGHT_KG=500000` — maximum weight (kg) bound per production/line.
   - `AI_MUTATIONS_PRODUCTION_MAX_BOXES=50000` — maximum boxes/packages (`nbr_box`) bound per production/line.
   - `AI_MUTATIONS_PRODUCTION_MAX_BULK_ITEMS=200` — maximum draft productions in a bulk batch.

---

## 4. Warehouse `stock_in` / `stock_out` & FIFO Packaging Reversals

1. **Merchandise Warehouse Scope (`WarehouseStockScopeRule::SCOPE_MERCHANDISE`):**
   - Every `warehouse_id` on detail lines is validated via [`WarehouseStockScopeRule`](../app/Rules/WarehouseStockScopeRule.php) (`SCOPE_MERCHANDISE`), strictly forbidding `spare_parts` warehouses from receiving production or packaging stock operations.
2. **Primary `stock_in` / `stock_out` Effects:**
   - `stock_in` creates [`WarehouseBalance`](../app/Models/WarehouseBalance.php) records (`source_type = 'DetailProduction'`, `remaining_weight = weight`).
   - `stock_out` consumes open `stock_in` `WarehouseBalance` rows in strict **FIFO order** (`date ASC, id ASC`, filtered by `reception_tracking_number` when provided) by creating [`WarehouseBalanceOperation`](../app/Models/WarehouseBalanceOperation.php) deductions (`source_type = 'DetailProduction'`) and calling `recalculateRemaining()`.
3. **Secondary Packaging FIFO Stock-Out:**
   - When the detail category allows packaging (`allow_secondary_packaging`, `allow_package_type`, or `allow_nbr_box`) and `package_type_id` + `nbr_box > 0` are present, packaging components are resolved from [`PackageTypeComponent`](../app/Models/PackageTypeComponent.php) and [`PackageSecondaryConfig`](../app/Models/PackageSecondaryConfig.php) (falling back to `package_type_id`) and deducted chronologically (**FIFO `date ASC, id ASC`**) from merchandise `stock_in` balances (`allow_production_effect = true` or line warehouse, falling back to open merchandise balances if insufficient) via `WarehouseBalanceOperation` (`source_type = 'DetailProduction'`).
4. **Atomic Reversal on Update or Cancellation:**
   - On draft update or soft-delete cancellation, all `WarehouseBalance` and `WarehouseBalanceOperation` rows linked via `source_type = 'DetailProduction'` are deleted inside the DB transaction and every affected parent `WarehouseBalance` runs `recalculateRemaining()`, guaranteeing zero orphaned stock or packaging drift.

---

## 5. QC Approval & Invoice Locks

1. **Invoice Locks (`supplier_invoice_id`, `client_invoice_id`, `allow_invoice`):**
   - Draft updates and cancellations are strictly blocked if the target `Production` is already linked to a `SupplierInvoice` (`supplier_invoice_id !== null`) or `ClientInvoice` (`client_invoice_id !== null`), or has already been moved out of draft state (`allow_invoice = true` for draft-only actions).
   - Submitting a draft only sets `allow_invoice = true` after domain checks pass; it never triggers invoice creation.
2. **Quality Control (QC) Approval Locks:**
   - Productions with linked [`QualityControl`](../app/Models/QualityControl.php) records (`qualityControls`) that have been approved/locked are protected from silent modification or cancellation through AI draft mutations.

---

## 6. Dual Supplier/Client Fiscal-Year & Plafond Checks

Because a `Production` record can reference both a `supplier_id` and a `client_id` (plus linked `charge_id`), proposals enforce **dual** counterparty governance checks at staging and execution:

1. **Dual Fiscal-Year Closing Lock:**
   - Checks **both** [`FiscalYearClosing`](../app/Models/FiscalYearClosing.php) (company/supplier fiscal year closing) and [`ClientFiscalYearClosing`](../app/Models/ClientFiscalYearClosing.php) (client fiscal year closing) against the production `date`. Any closed fiscal year blocks creation, updates, submissions, and cancellations.
2. **Dual Plafond Checks ([`PlafondService`](../app/Services/PlafondService.php)):**
   - When `supplier_id` is present, runs `PlafondService::checkSupplierPlafond()`.
   - When `client_id` is present, runs `PlafondService::checkClientPlafond()`.
   - Blocks execution when hard plafond blocking (`block_on_plafond`) is triggered (`HTTP 422`), and surfaces explicit plafond warnings on the proposal preview card when warning thresholds are reached.

---

## 7. Disabled-by-Default Kill Switches, RBAC & Audit Trail

All mutation paths remain **fail-closed by default**:

- **Environment Kill Switches ([`.env.example`](../.env.example)):**
  - `AI_MUTATIONS_ENABLED=false` — master kill switch blocking staging, confirmation, and execution (`HTTP 423`).
  - `AI_MUTATIONS_EXECUTION_ALLOWED=false` — secondary execution lock blocking execution while allowing read-only audit/proposal inspection.
- **Hardcoded Production Environment Guard:**
  - [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php) returns `false` unconditionally whenever `app()->environment('production')` until explicit owner sign-off and readiness checks in [`docs/AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md`](./AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md) are satisfied.
- **Strict Opt-In RBAC (Zero Bypass):**
  - Requires **both** explicit `ai.mutations.*` opt-in role permissions **and** corresponding `production.*` module permissions (`production.view`, `production.create`, `production.edit`, `production.delete`, etc.).
  - `is_super_admin`, `ai_prompt.view`, and wildcard flags **never** grant `ai.mutations.*` access.
- **Optimistic Concurrency, Hash Binding & 7-Year Audit Trail:**
  - Proposals bind an immutable payload and before-state concurrency hash (`expected_state_hash` / `proposal_hash`), enforce TTL expiry and idempotency keys, re-verify permissions/kill switches/target state inside the DB transaction, and append every lifecycle event to `ai_mutation_audit_logs` (`audit_retention_years = 7`), verifiable via `php artisan ai:verify-mutation-audit --json`.

---

## 8. Rollback & Incident Response Steps

If any unexpected stock effect, equilibrium mismatch, packaging cost discrepancy, or unauthorized proposal attempt occurs (target **MTTR < 60 seconds**):

1. **Engage Master Kill Switches in `.env`:**
   ```dotenv
   AI_MUTATIONS_ENABLED=false
   AI_MUTATIONS_EXECUTION_ALLOWED=false
   ```
2. **Flush Configuration Cache & Restart Queue Workers:**
   ```bash
   php artisan config:cache
   php artisan queue:restart
   ```
   *(If config caching is disabled in that environment, run `php artisan optimize:clear` followed by `php artisan queue:restart`.)*
3. **Cancel Active Proposals & Revoke Targeted Permissions:**
   - Cancel pending proposals via `POST /api/ai/mutations/proposals/{uuid}/cancel` (sets `STATUS_CANCELLED` and `ai_mutation_cancelled:{uuid}` cache key).
   - Revoke `ai.mutations.*` / `production.*` permissions on the affected role or deactivate the user (`users.is_active = false`).
4. **Verify Audit Chain Integrity & Runtime Status:**
   ```bash
   php artisan ai:verify-mutation-audit --json
   ```
   Confirm `GET /api/ai/mutations/status` reports `enabled: false` and `execution_allowed: false` (and `shipping` remains excluded from `allowed_modules`).
5. **Reverse Any Committed Draft Production (If Executed):**
   - Because AI never creates supplier/client invoices, payments, or ledger entries automatically, any committed draft production can be reversed cleanly via the standard Production cancellation/soft-delete workflow (`SoftDeletes` + `reverseWarehouseOperations()` restoring both primary `WarehouseBalance` and FIFO secondary packaging `WarehouseBalanceOperation` balances) and verified against `php artisan queue:failed`.
