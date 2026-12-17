# Jupiter ERP — Controlled AI Charges Mutation Pilot Operations Runbook

**Stage / Scope:** `4d_charges_pilot` (`allowed_modules = ['spare_parts', 'charges']`) — **zero** Production or Shipping mutation capability  
**LLM Runtime:** Unsloth Studio only (never external LLM fallback)  
**Default Production Posture:** **DISABLED BY DEFAULT** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, plus hardcoded `app()->environment('production')` lock in [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php))

---

## 1. Controlled Pilot Scope & Non-Goals

The Stage 4D Charges Pilot extends the existing **Stage 4A–4C AI Mutation Foundation** (proposal staging, human confirmation, typed challenge, optimistic concurrency, idempotency, and tamper-evident 7-year hash-chained audit logging) to **Charges** as a strictly bounded financial pilot — **not** broad CRUD.

- **Stage Identifier:** `4d_charges_pilot`
- **Allowlisted Modules:** `allowed_modules = ['spare_parts', 'charges']`
- **Explicit Exclusions:**
  - **Zero Production or Shipping mutations** (`production`, `shipping`, `invoices`, `payments`, `fiscal_year_closings`, and raw SQL/generic Eloquent CRUD remain strictly blocked).
  - **Zero Hard Deletes:** Charges are soft-deleted/cancelled only through domain rules (`SoftDeletes` + merchandise warehouse reversal).
  - **Zero Direct Invoice, Payment, or Ledger Posting:** AI proposals never create `SupplierInvoice`, `ClientInvoice`, `SupplierPayment`, `ClientPayment`, or accounting ledger entries automatically.
  - **Zero Autonomous Writes:** Proactive AI Agent recommendations for charges may only **stage** a proposal; a human operator must inspect the server-recomputed financial summary and explicitly confirm before execution.

---

## 2. Allowlisted Charges Actions

All Charges AI mutations execute exclusively through the allowlisted `ChargesDomainService` behind the Stage 4A–4C proposal/confirmation pipeline:

| Action Key | Behavior & Domain Guarantees | Typed Confirmation Challenge |
|---|---|---|
| `create_draft_charge` | Creates a new draft `Charge` (`allow_invoice = false`) and its `DetailCharge` lines with server-recomputed MAD HT/TVA/TTC totals and merchandise warehouse validation. | Required when `total_ttc >= high_value_mad_threshold` (or high-impact policy triggers). |
| `update_draft_charge` | Updates mutable fields/lines on an existing **draft** charge (`allow_invoice = false`, not yet invoiced), preserving optimistic concurrency and recomputing MAD/TVA server-side. | Required when `total_ttc >= high_value_mad_threshold`. |
| `submit_draft_charge` | Transitions a validated draft charge to **supplier-invoicing ready** (`allow_invoice = true`). Does **not** generate or post a supplier invoice or payment. | **Always required** (state transition to invoicing-ready). |
| `cancel_draft_charge` | Soft-deletes a draft charge (`deleted_at`) and reverses linked merchandise warehouse balance/stock operations cleanly within a single DB transaction. | **Always required** (destructive state reversal). |
| `bulk_create_draft_charges` | All-or-nothing batch creation of draft charges (`allow_invoice = false`) with duplicate tracking rejection by default and bounded item/MAD guardrails. | **Always required** (bulk financial mutation). |

---

## 3. Financial Safeguards & Server-Side Invariants

Every Charges proposal is validated, recomputed, and rechecked at **both** proposal-staging time and execution time:

1. **Server-Side MAD & `MoroccanTaxService` Recomputation:**
   - Financial totals (`total_weight`, `total_price` HT, `tva_rate`, `tva_amount`, `total_ttc`, and line totals) are **never** trusted from the LLM or client payload.
   - Currency is locked to **MAD** (`MoroccanTaxService` CGI rules, e.g. 0% Hors Champ for Southern Provinces / ZAI vs. standard Moroccan TVA rates), and line/parent totals are recomputed deterministically server-side.
2. **Bounded Guardrail Limits (`.env.example` Overrides):**
   - `AI_MUTATIONS_CHARGES_MAX_SINGLE_MAD=5000000` — maximum MAD total per single charge proposal.
   - `AI_MUTATIONS_CHARGES_MAX_BULK_MAD=25000000` — maximum aggregate MAD total per bulk charges batch.
   - `AI_MUTATIONS_CHARGES_MAX_LINES=50` — maximum `DetailCharge` lines per single charge.
   - `AI_MUTATIONS_CHARGES_MAX_UNIT_PRICE_MAD=100000` — maximum MAD unit price per line.
   - `AI_MUTATIONS_CHARGES_MAX_WEIGHT_KG=500000` — maximum weight (kg) per charge/line bound.
   - `AI_MUTATIONS_CHARGES_MAX_BULK_ITEMS=200` — maximum draft charges in a `bulk_create_draft_charges` batch.
3. **Supplier Plafond Checks (`PlafondService`):**
   - Evaluates supplier debt/credit plafond thresholds before staging and execution: blocks creation when hard plafond blocking is enabled, or surfaces explicit plafond warnings on the proposal card when warning-only mode applies.
4. **Fiscal Year Closing Lock (`FiscalYearClosing`):**
   - Rejects charge creation, updates, transitions, or cancellations targeting a closed fiscal year (`FiscalYearClosing` with `is_closed = true`).
5. **Merchandise Warehouse Scope (`WarehouseStockScopeRule::SCOPE_MERCHANDISE`):**
   - Every warehouse reference on detail lines is validated via [`WarehouseStockScopeRule`](../app/Rules/WarehouseStockScopeRule.php) (`SCOPE_MERCHANDISE`), strictly forbidding `spare_parts` warehouses from receiving merchandise charge stock operations.
6. **Duplicate Tracking Detection:**
   - Rejects duplicate reception / ONP tracking numbers (`reception_tracking_number`, `tracking_onp_numbers`) across active charges and within `bulk_create_draft_charges` batches (all-or-nothing rollback on any duplicate).
7. **Optimistic Concurrency, Proposal Hash Binding & Typed Challenge:**
   - Proposals bind an immutable payload/before-state concurrency hash (`expected_state_hash` / `proposal_hash`), expire cleanly via TTL, enforce idempotency keys, and re-verify permissions, kill switches, and target state inside the DB transaction before committing.
   - High-value proposals (`high_value_mad_threshold`), `submit_draft_charge`, `cancel_draft_charge`, and `bulk_create_draft_charges` require an explicit **typed confirmation challenge**.
8. **Tamper-Evident 7-Year Audit Trail:**
   - Every proposal, confirmation, rejection, concurrency conflict (`HTTP 409`), and execution outcome is appended to `ai_mutation_audit_logs` (`audit_retention_years = 7`), verifiable via `php artisan ai:verify-mutation-audit --json`.

---

## 4. Production Kill-Switch Posture & RBAC Gates

All mutation execution remains **fail-closed by default**:

- **Environment Switches ([`.env.example`](../.env.example)):**
  - `AI_MUTATIONS_ENABLED=false` — master kill switch blocking staging, confirmation, and execution (`HTTP 423`).
  - `AI_MUTATIONS_EXECUTION_ALLOWED=false` — secondary execution lock blocking execution while preserving read-only audit/proposal inspection.
- **Hardcoded Production Guard:**
  - [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php) returns `false` unconditionally whenever `app()->environment('production')` until explicit owner sign-off and readiness gates in [`docs/AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md`](./AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md) are completed.
- **Strict Opt-In RBAC (Zero Bypass):**
  - Requires **both** explicit `ai.mutations.*` opt-in role permissions **and** corresponding `charges.*` module permissions (`charges.view`, `charges.create`, `charges.update`, `charges.delete`, etc.).
  - `is_super_admin`, `ai_prompt.view`, and wildcard flags **never** grant `ai.mutations.*` access.

---

## 5. Rollback & Incident Response Checklist

If an anomaly, unexpected financial calculation, or unauthorized proposal attempt occurs, target **MTTR < 60 seconds**:

1. **Engage Master Kill Switches in `.env`:**
   ```dotenv
   AI_MUTATIONS_ENABLED=false
   AI_MUTATIONS_EXECUTION_ALLOWED=false
   ```
2. **Flush Config Cache & Restart Queue Workers:**
   ```bash
   php artisan config:cache
   php artisan queue:restart
   ```
   *(If config caching is disabled in that environment, run `php artisan optimize:clear` followed by `php artisan queue:restart`.)*
3. **Cancel In-Flight Proposals & Revoke Actor Permissions (if targeted):**
   - Cancel active proposals via `POST /api/ai/mutations/proposals/{uuid}/cancel` (sets `STATUS_CANCELLED` and `ai_mutation_cancelled:{uuid}` cache key).
   - Revoke `ai.mutations.*` / `charges.*` permissions on the affected role or set `users.is_active = false`.
4. **Verify Audit Chain & Status:**
   ```bash
   php artisan ai:verify-mutation-audit --json
   ```
   Confirm `GET /api/ai/mutations/status` reports `enabled: false` and `execution_allowed: false`.
5. **Reconcile & Clean Up (Only If Executed):**
   - Because AI never posts supplier invoices, payments, or ledger entries automatically, any committed draft charge can be cleanly reversed through the standard Charges soft-delete/cancellation workflow (`cancel_draft_charge` or ERP UI) and checked with `php artisan queue:failed`.
