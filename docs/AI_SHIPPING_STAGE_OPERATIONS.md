# Jupiter ERP — Controlled AI Shipping Mutation Stage Operations Runbook

**Stage / Scope:** `4f_shipping_pilot` (`allowed_modules = ['spare_parts', 'charges', 'production', 'shippings']` — **final controlled module**)  
**LLM Runtime:** Unsloth Studio only (`UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false`, zero external LLM fallback)  
**Default Production Posture:** **DISABLED BY DEFAULT** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, plus hardcoded `app()->environment('production')` lock in [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php))

---

## 1. Controlled Stage Scope & Permanent Exclusions

The Stage 4F Shipping Stage completes the controlled AI mutation sequence (`spare_parts` → `charges` → `production` → `shippings`) on top of the Stage 4A–4C foundation (proposal staging, server-computed preview, human confirmation, typed challenge, optimistic concurrency, idempotency, and tamper-evident 7-year hash-chained audit logging).

- **Stage Identifier:** `4f_shipping_pilot`
- **Allowlisted Modules:** `allowed_modules = ['spare_parts', 'charges', 'production', 'shippings']` (**final controlled module**)
- **Permanently Blocked Modules & Operations:**
  - **Direct Financial & Ledger Documents:** `client_invoices`, `supplier_invoices`, `client_payments`, `supplier_payments`, `fiscal_year_closings`, and `client_fiscal_year_closings` remain permanently blocked from AI mutations.
  - **Transfers, Inventories & Admin Tables:** `warehouse_transfers`, `inventories`, `users`, `roles`, `permissions`, `company_settings`, raw SQL, and generic Eloquent CRUD remain permanently blocked.
  - **Zero Hard Deletes:** Shipments use `SoftDeletes` (`deleted_at`) plus atomic compensation/reversal of primary and secondary packaging warehouse operations — never hard deletes.
  - **Zero Automatic Invoicing or Ledger Posting:** AI proposals never create or post `ClientInvoice`, `ClientPayment`, or accounting ledger entries automatically.
  - **Zero Autonomous Writes:** Proactive AI Agent alerts or chat suggestions may only **stage** a proposal; a human operator must review the server-computed financial, tax, plafond, and stock impact summary and explicitly confirm before execution.

---

## 2. Allowlisted Shipping Actions

All Shipping AI mutations execute exclusively through `ShippingsDomainService` behind the Stage 4A–4C proposal/confirmation pipeline:

| Action Key | Behavior & Domain Guarantees | Typed Confirmation Challenge |
|---|---|---|
| `create_draft_shipping` | Creates a new draft [`Shipping`](../app/Models/Shipping.php) (`allow_invoice = false`, `invoice_id = null`) and its [`DetailShipping`](../app/Models/DetailShipping.php) lines with server-computed HT/TVA/TTC MAD totals, client plafond validation, lot/carrier traceability, and merchandise warehouse stock & packaging effects. | Required when `total_ttc` / `total_price >= high_value_mad_threshold` or high-impact policy thresholds trigger. |
| `update_draft_shipping` | Updates mutable header/detail fields on an existing **draft** shipment (`allow_invoice = false`, `invoice_id === null`), atomically reversing prior primary and packaging warehouse operations and reapplying server-computed MAD/TVA, plafond, and stock effects under optimistic concurrency. | Required when `total_ttc` / `total_price >= high_value_mad_threshold` or high-impact policy thresholds trigger. |
| `submit_draft_shipping` | Transitions a validated draft shipment to **ready for client invoicing** (`allow_invoice = true`). Does **not** create or post a `ClientInvoice`, `ClientPayment`, or ledger entry. | **Always required** (state transition to invoicing-ready). |
| `cancel_draft_shipping` | Soft-deletes a draft shipment (`deleted_at`) and atomically reverses all linked primary (`WarehouseBalance`) and secondary packaging (`WarehouseBalanceOperation`) warehouse effects within a single DB transaction. | **Always required** (destructive state reversal). |
| `bulk_create_draft_shippings` | All-or-nothing batch creation of draft shipments (`allow_invoice = false`) with duplicate tracking rejection by default, per-client plafond & fiscal-year checks, and bounded item, MAD, weight, and box guardrails. | **Always required** (bulk operational/financial mutation). |

---

## 3. Financial, Tax, Traceability & Warehouse Safeguards

Every Shipping proposal is validated and recomputed server-side at **both** staging time and execution time; model-supplied or client-supplied computed totals are never trusted:

1. **Server-Computed MAD / TVA (`MoroccanTaxService` — Local vs. Export 0%):**
   - Line totals (`weight`, `unit_price`, `total_price`) and shipment aggregates (`total_weight`, `total_price` HT) are recomputed deterministically in MAD from validated detail lines.
   - Tax amounts (`tva_rate`, `tva_amount`, `total_ttc`) are computed exclusively via [`MoroccanTaxService::calculateTaxForAmount()`](../app/Services/MoroccanTaxService.php) using context `'shipping'` and `direction` (`local` vs. `export` 0% TVA per Moroccan CGI rules / company setting / southern province exemptions).
2. **`selected_balance_id` Lot Traceability & `stock_out` Guards:**
   - Every `warehouse_id` is validated via [`WarehouseStockScopeRule`](../app/Rules/WarehouseStockScopeRule.php) (`SCOPE_MERCHANDISE`), strictly forbidding `spare_parts` warehouses from shipping or packaging stock operations.
   - For `stock_out` detail lines, `selected_balance_id` is verified against open merchandise `stock_in` [`WarehouseBalance`](../app/Models/WarehouseBalance.php) rows (matching warehouse/stockable constraints and available remaining weight), falling back to strict **FIFO order** (`date ASC, id ASC`) only when permitted by domain rules, recording [`WarehouseBalanceOperation`](../app/Models/WarehouseBalanceOperation.php) with `source_type = 'DetailShipping'` and calling `recalculateRemaining()`.
3. **Secondary Packaging FIFO Deduction & Atomic Reversal:**
   - When `package_type_id` and `nbr_box > 0` are present, linked components are resolved via [`PackageTypeComponent`](../app/Models/PackageTypeComponent.php) and [`PackageSecondaryConfig`](../app/Models/PackageSecondaryConfig.php) (`getConfigForPackageAndDate`) and deducted chronologically (**FIFO `date ASC, id ASC`**) from merchandise packaging `WarehouseBalance` rows (`allow_production_effect = true` or target warehouse) via `WarehouseBalanceOperation` (`source_type = 'DetailShipping'`).
   - On `update_draft_shipping` or `cancel_draft_shipping`, all `WarehouseBalance` and `WarehouseBalanceOperation` rows with `source_type = 'DetailShipping'` are deleted inside the DB transaction and every affected parent `WarehouseBalance` runs `recalculateRemaining()`, preventing orphaned stock or packaging drift.
4. **Client & Carrier Validation:**
   - Validates `client_id` against active `clients`, `shipping_category_id`, `detail_shipping_category_id`, `fishery_id`, `ship_id`, `origin_id`, `direction` (`local` | `export`), and carrier fleet associations (`truck_ids` pivot `shipping_truck` and line `truck_id`).
5. **Client Credit Plafond (`PlafondService::checkClientPlafond`) & `ClientFiscalYearClosing`:**
   - Executes [`PlafondService::checkClientPlafond()`](../app/Services/PlafondService.php) against the shipment `date` and server-computed amount; hard-blocks execution (`HTTP 422`) when `block_on_plafond` is active and surfaces explicit plafond warning banners on the proposal card when credit limits are approached or flagged.
   - Checks [`ClientFiscalYearClosing`](../app/Models/ClientFiscalYearClosing.php) against the shipment `date`; any closed client fiscal year blocks creation, update, submission, and cancellation.
6. **Duplicate Tracking & `invoice_id` Lock:**
   - Enforces duplicate `shipping_tracking_number` detection scoped by `shipping_category_id` (matching [`ShippingController::checkShippingTrackingNumberUniqueness()`](../app/Http/Controllers/ShippingController.php)); bulk batches reject duplicates all-or-nothing by default.
   - Strictly blocks draft modification, submission, or cancellation whenever `invoice_id !== null` (already linked to a [`ClientInvoice`](../app/Models/ClientInvoice.php)) or whenever draft-only operations target an already-submitted (`allow_invoice = true`) shipment.
7. **Bounded Guardrail Overrides ([`.env.example`](../.env.example)):**
   - `AI_MUTATIONS_SHIPPINGS_MAX_SINGLE_MAD=5000000` — maximum MAD value per single shipping proposal.
   - `AI_MUTATIONS_SHIPPINGS_MAX_BULK_MAD=25000000` — maximum aggregate MAD value per bulk shipping batch.
   - `AI_MUTATIONS_SHIPPINGS_MAX_LINES=50` — maximum `DetailShipping` lines per single shipment.
   - `AI_MUTATIONS_SHIPPINGS_MAX_UNIT_PRICE_MAD=100000` — maximum MAD unit price per detail line.
   - `AI_MUTATIONS_SHIPPINGS_MAX_WEIGHT_KG=500000` — maximum shipped weight (kg) bound per shipment/line.
   - `AI_MUTATIONS_SHIPPINGS_MAX_BOXES=50000` — maximum boxes/packages (`nbr_box`) bound per shipment/line.
   - `AI_MUTATIONS_SHIPPINGS_MAX_BULK_ITEMS=200` — maximum draft shipments in a bulk batch.

---

## 4. Disabled-by-Default Kill Switches, RBAC & 7-Year Audit Trail

All Shipping mutation paths remain **fail-closed by default**:

- **Environment Kill Switches ([`.env.example`](../.env.example)):**
  - `AI_MUTATIONS_ENABLED=false` — master kill switch blocking staging, confirmation, and execution (`HTTP 423`).
  - `AI_MUTATIONS_EXECUTION_ALLOWED=false` — secondary execution switch blocking synchronous and queued execution while allowing read-only audit/proposal inspection.
- **Hardcoded Production Lock:**
  - [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php) returns `false` unconditionally whenever `app()->environment('production')` until all operational readiness and owner sign-off gates below are completed.
- **Strict Opt-In RBAC (Zero Bypass):**
  - Requires **both** explicit `ai.mutations.*` opt-in role permissions **and** corresponding `shipping.*` module permissions (`shipping.view`, `shipping.create`, `shipping.edit`, `shipping.delete`, etc.).
  - `is_super_admin`, `ai_prompt.view`, and wildcard shortcuts **never** bypass `ai.mutations.*` checks.
- **Optimistic Concurrency, Typed Challenge & 7-Year Hash-Chained Audit:**
  - Proposals bind immutable payload + pre-mutation state hashes (`expected_state_hash` / `proposal_hash`), enforce TTL expiry and idempotency keys, verify typed confirmation challenges for high-value/submit/cancel/bulk actions, re-check kill switches/permissions/locks inside the DB transaction, and log every lifecycle transition to `ai_mutation_audit_logs` (`audit_retention_years = 7`), verifiable via `php artisan ai:verify-mutation-audit --json`.

---

## 5. Emergency Rollback & Incident Response (< 60s MTTR)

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
3. **Cancel In-Flight Proposals & Revoke Role Permissions:**
   - Cancel pending/running proposals via `POST /api/ai/mutations/proposals/{uuid}/cancel` (`STATUS_CANCELLED` + `ai_mutation_cancelled:{uuid}` cache flag).
   - Revoke `ai.mutations.*` / `shipping.*` permissions on the affected role or deactivate the user (`users.is_active = false`).
4. **Verify Audit Chain & Runtime Status:**
   ```bash
   php artisan ai:verify-mutation-audit --json
   ```
   Confirm `GET /api/ai/mutations/status` reports `enabled: false` and `execution_allowed: false`.
5. **Reverse Any Committed Draft Shipment (If Needed):**
   - Because AI never creates `ClientInvoice`, `ClientPayment`, or ledger entries automatically, any un-invoiced draft shipment can be cancelled cleanly via `SoftDeletes` + `reverseWarehouseOperations()`, restoring primary `WarehouseBalance` and secondary packaging `WarehouseBalanceOperation` balances.

---

## 6. Remaining Production Go-Live Gates Checklist

> **MANDATORY STOP GATE:** Production AI mutations **REMAIN DISABLED BY DEFAULT** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, and the `app()->environment('production')` lock in `AiMutationPermissionGuard::isExecutionGloballyAllowed()`). Do **NOT** flip `AI_MUTATIONS_ENABLED` or `AI_MUTATIONS_EXECUTION_ALLOWED` to `true` in production until **every** gate below is verified and signed off by the responsible owner.

| # | Remaining Production Go-Live Gate | Verification Evidence / Command | Owner Role | Status | Sign-Off & Date |
|---|---|---|---|---|---|
| 1 | **Production App Hardening:** `APP_ENV=production`, `APP_DEBUG=false`, HTTPS `APP_URL`, unique `APP_KEY`, `public/` docroot isolation, secure Sanctum cookies (`SESSION_SECURE_COOKIE=true`, `SANCTUM_STATEFUL_DOMAINS` pinned) | `.env` audit + HTTP 500 error-page test + TLS check | Infrastructure / SysAdmin | `[ ]` Pending | |
| 2 | **Bounded `php.ini` Runtime:** `memory_limit=256M`, `max_execution_time=120`, `upload_max_filesize=25M`, `post_max_size=32M`, `opcache.enable=1`, `expose_php=Off` | `php -i` on web FPM & CLI | Infrastructure / SysAdmin | `[ ]` Pending | |
| 3 | **Private Storage & Scheduler Cron:** `storage/app/private` (`0750`/`0640`), OS cron running `php artisan schedule:run` every minute, `ai:prune-attachments` & `ai:prune-mutation-exports` active | `php artisan schedule:list` + cron log | Infrastructure / SysAdmin | `[ ]` Pending | |
| 4 | **Malware Scanning (ClamAV):** Self-hosted `clamd` + `freshclam` running with fail-closed streaming scan hook on multimodal uploads | EICAR upload rejected (`422`) + unreachable `clamd` fails closed (`503`) | Security / SysAdmin | `[ ]` Pending | |
| 5 | **Encrypted & Authenticated Unsloth Studio Transport:** WireGuard or mTLS HTTPS tunnel (no plaintext LAN HTTP), rotated non-empty `UNSLOTH_STUDIO_API_KEY`, `UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false`, `UNSLOTH_STUDIO_TIMEOUT` bounded (`120–300s`) | TLS/mTLS handshake check + `.env` audit | Infrastructure / Security | `[ ]` Pending | |
| 6 | **Dedicated `ai-mutations` Queue Worker & Shared Cache:** Supervisor/NSSM supervising `queue:work --queue=ai-mutations --tries=1 --timeout=60`, `DB_QUEUE_RETRY_AFTER >= 120`, shared `CACHE_STORE=redis` or `database` | `supervisorctl status` + mid-bulk cancel test | Engineering / Tech Lead | `[ ]` Pending | |
| 7 | **External Signed Audit Anchor & Alerts:** Separate `AI_MUTATION_AUDIT_ANCHOR_KEY` set, hourly/daily WORM off-host `--export-anchor` / `--verify-anchor` cron active, P1/P2 alerts tested | `php artisan ai:verify-mutation-audit --verify-anchor=... --json` (`ok: true`) | Security / DBA | `[ ]` Pending | |
| 8 | **Atomic Backup & Restore Drill:** `mysqldump --single-transaction` + `storage/app/private` backup + staging restore verified with `--verify-anchor` | Quarterly restore drill log + exit code `0` | DBA / SysAdmin | `[ ]` Pending | |
| 9 | **Emergency Kill-Switch Drill (< 60s MTTR):** Flip `AI_MUTATIONS_ENABLED=false` + `AI_MUTATIONS_EXECUTION_ALLOWED=false`, `config:cache`, `queue:restart`, cancel endpoint & RBAC revocation verified | Drill log demonstrating `< 60s` halt | Engineering / Operations | `[ ]` Pending | |
| 10 | **Shipping & Full Pilot RBAC / Domain Sign-Off:** Review explicit `ai.mutations.*` + `shipping.*` role matrix (zero `is_super_admin` bypass), verify local vs. export 0% TVA (`MoroccanTaxService`), `PlafondService` blocking, and staging E2E shipping tests before lifting the `production` code lock and enabling `.env` flags | Role matrix review + staging test report + written owner authorization | Operations / Finance Owner | `[ ]` Pending | |
