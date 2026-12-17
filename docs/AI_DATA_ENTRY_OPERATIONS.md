# Jupiter ERP — AI Bulk Data Entry Engine Operations & Safety Runbook

**Scope:** Controlled AI Bulk Data Entry Engine (chat-described records, synthetic/test datasets in non-production, and CSV/Excel batch imports)  
**LLM Runtime:** Unsloth Studio only (`UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false`, zero external LLM fallback)  
**Default Posture:** **DISABLED BY DEFAULT** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, plus the `app()->environment('production')` guard in [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php))

---

## 1. Architecture & Safety Boundaries

The AI Bulk Data Entry Engine extends Jupiter ERP's staged mutation pipeline so authorized operators can stage, preview, confirm, and execute bulk inserts (and explicitly allowlisted duplicate-updates) with **no hard cap on total record count**, while preserving strict enterprise safeguards:

### 1.1 Non-Negotiable Security Invariants
- **Strict Metadata Allowlist Only:** Every batch targets an allowlisted table/module and allowlisted writable columns defined in server-side metadata catalogs ([`AiMutationCatalogRegistry`](../app/Services/Ai/Mutations/AiMutationCatalogRegistry.php) and the data-entry table metadata registry). Arbitrary table names, raw SQL, and unrestricted Eloquent CRUD remain permanently blocked.
- **No Hard Deletes:** `hard_delete`, `raw_sql`, and `generic_eloquent` are permanently prohibited (`AiMutationPermissionGuard::PROHIBITED_DEFAULT_OPERATIONS`). Rollback/compensation uses `SoftDeletes` and pre-update field snapshots—never physical SQL `DELETE`.
- **Single Human Confirmation Bound to Immutable Batch Digest:** The AI assistant can only **stage** a validated batch. Execution requires explicit human confirmation bound to the immutable batch UUID, SHA-256 batch hash, target table, operation, row counts, duplicate policy, and preview snapshot. Any alteration invalidates the confirmation.
- **No Secrets Exposure:** `.env` values, credentials, API keys, and internal paths are never exposed to prompts, previews, or client responses.

### 1.2 Explicit `ai.mutations.*` Opt-In Permissions (Zero Super-Admin Bypass)
Authorization is enforced by [`AiMutationPermissionGuard`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php) and [`Role`](../app/Models/Role.php):
- **Explicit Opt-In Keys (`Role::AI_MUTATION_PERMISSIONS`):**
  - `ai.mutations.propose` — stage AI mutation / data-entry batches
  - `ai.mutations.execute` — confirm and execute staged batches
  - `ai.mutations.bulk` — stage/execute bulk data-entry batches
  - `ai.mutations.high_impact` — authorize high-impact / typed-challenge batches
  - `ai.mutations.delete` — authorize soft-delete / batch compensation actions
  - `ai.mutations.view_audit` — inspect mutation audit trails
- **Zero Implicit Inheritance:** `Role::isExplicitOptInPermission()` returns `true` for all `ai.mutations.*` keys. Therefore:
  - `is_super_admin = true` **never** bypasses `ai.mutations.*` checks.
  - `ai_prompt.view` and wildcard `*.manage` flags **never** grant `ai.mutations.*`.
  - Both explicit `ai.mutations.*` permissions **and** the target domain/table permissions (e.g., `workforce.fortnight`, `workforce.create`, `spare_parts.*`, etc.) are required, and the user account must have `users.is_active = true`.
- **How a Super Admin Grants Permissions in User & Role Management:**
  1. Open **User & Role Management** in the ERP UI (requires `users.roles` / `users.manage`).
  2. Edit the target role (including a Super Admin role, if an owner/operator using that role needs AI data entry).
  3. Explicitly check the required `ai.mutations.*` permission boxes (`ai.mutations.propose`, `ai.mutations.execute`, `ai.mutations.bulk`, and optionally `ai.mutations.high_impact` / `ai.mutations.delete` / `ai.mutations.view_audit`) alongside the domain module permissions for the tables that role may modify.
  4. Save the role. `AiMutationPermissionGuard` reloads the user and role from the database on every stage, confirmation, and chunk boundary.

### 1.3 Kill Switches & Environment Behavior (Local vs. Production)
Three independent switches govern activation:

| Control | `.env.example` Default | Local / Staging Behavior | Production (`APP_ENV=production`) Behavior |
|---|---|---|---|
| `AI_MUTATIONS_ENABLED` | `false` | Master kill switch. When `false`, staging, confirmation, and chunk execution return HTTP `423` (`kill_switch_disabled`). | Same fail-closed lock across all endpoints and queued jobs. |
| `AI_MUTATIONS_EXECUTION_ALLOWED` | `false` | Must be `true` (with `AI_MUTATIONS_ENABLED=true`) to execute batches synchronously or via queue workers. | Overridden by the hardcoded `app()->environment('production')` check unless explicitly lifted after production go-live sign-off. |
| `app()->environment('production')` guard | Enforced in code | Not triggered in `local` / `staging`. | `AiMutationPermissionGuard::isExecutionGloballyAllowed()` unconditionally returns `false` in `production` as a safety gate until operational readiness gates are signed off. |

---

## 2. Supported Allowlisted Tables & Domain Rules

Data-entry batches validate every row server-side against column types, required fields, foreign keys, and table-specific business rules **both** during staging and inside each execution chunk:

| Target Scope | Execution Path | Key Domain Rules Enforced |
|---|---|---|
| `fortnight_activities` | Dedicated domain adapter matching [`FortnightActivityController`](../app/Http/Controllers/FortnightActivityController.php) & [`FortnightActivity`](../app/Models/FortnightActivity.php) | **1. XOR Section/Corporal Rule:** Every row must provide **either** `section_id` **or** `corporal_id`—never both and never neither.<br>**2. Fortnight Period Auto-Derivation:** When `fortnight_period` is omitted, derives `Q1` (`day <= 15`) or `Q2` (`day > 15`) from `date`.<br>**3. Paid Fortnight Lock:** Checks `WorkforceFortnightPayment` (`workforce_id`, `year`, `month`, `fortnight_period`); if `is_paid = true`, staging/execution/compensation for that paid fortnight is rejected.<br>**4. Soft Deletes & Real-Time Broadcast:** Uses `SoftDeletes` and emits model change broadcasts so Workforce views refresh cleanly. |
| `spare_parts` | `SparePartsDomainService` / catalog adapter | Validates part identity, warehouse stock scope (`spare_parts` scope separation), positive quantities/costs, optimistic concurrency, and duplicate handling. |
| Allowlisted Reference Tables | Metadata-allowlisted reference table handlers | Non-financial, non-RBAC reference/lookup tables explicitly declared in the metadata catalog; enforces schema types, unique constraints, foreign-key existence, and `SoftDeletes` where present. |
| Existing Controlled Modules (`charges`, `production`, `shippings`) | `ChargesDomainService`, `ProductionDomainService`, `ShippingsDomainService` | Preserve server-computed MAD/TVA totals, warehouse/packaging FIFO stock rules, client plafond checks, and zero automatic invoicing/ledger posting. |

**Permanently Blocked Tables:** `users`, `roles`, `permissions`, `company_settings`, `client_invoices`, `supplier_invoices`, `client_payments`, `supplier_payments`, `fiscal_year_closings`, `client_fiscal_year_closings`, and any table not explicitly registered in the metadata allowlist.

---

## 3. Unlimited Chunked Execution, Staging, Checkpoints & Compensation

### 3.1 Environment Configuration ([`.env.example`](../.env.example))
Total record caps default to `0` (**unlimited record count**), while per-chunk runtime resource budgets keep memory, database locks, and queue workers bounded:

```dotenv
# Safe defaults (disabled until explicitly enabled)
AI_MUTATIONS_ENABLED=false
AI_MUTATIONS_EXECUTION_ALLOWED=false

# 0 = unlimited total records (bounded per-chunk runtime, memory, and time budget)
AI_MUTATIONS_SPARE_PARTS_MAX_BULK_ITEMS=0
AI_MUTATIONS_CHARGES_MAX_BULK_ITEMS=0
AI_MUTATIONS_PRODUCTION_MAX_BULK_ITEMS=0
AI_MUTATIONS_SHIPPINGS_MAX_BULK_ITEMS=0

# AI Bulk Data Entry Engine (0 = unlimited total records; chunked, resumable, auditable)
AI_DATA_ENTRY_MAX_BULK_ITEMS=0
AI_DATA_ENTRY_CHUNK_SIZE=100
AI_DATA_ENTRY_SYNC_THRESHOLD=100
AI_DATA_ENTRY_PREVIEW_ROWS=20
AI_DATA_ENTRY_MAX_CHUNKS_PER_JOB=50
AI_DATA_ENTRY_CHUNK_MEMORY_MB=192
AI_DATA_ENTRY_CHUNK_TIME_BUDGET_SECONDS=45
```

- **Sync vs. Queued Dispatch:** Batches with `<= AI_DATA_ENTRY_SYNC_THRESHOLD` (default `100`) rows may execute synchronously after confirmation; larger batches (e.g., `1,000+` or `50,000+` rows) dispatch to the dedicated `ai-mutations` queue worker in bounded chunks (`AI_DATA_ENTRY_CHUNK_SIZE=100`, up to `AI_DATA_ENTRY_MAX_CHUNKS_PER_JOB=50` per job slice).
- **Preview Window:** Staging computes total counts (`total_rows`, `valid_rows`, `invalid_rows`, estimated chunks) and exposes the first `AI_DATA_ENTRY_PREVIEW_ROWS` (default `20`) rows plus itemized validation errors/warnings before confirmation.

### 3.2 Private Local Staging Storage
- Staged batch payloads, normalized row sets, and failure exports are stored exclusively on the private `local` filesystem disk (`storage/app/private`, never `public/` or web-accessible directories) with `0750`/`0640` permissions.
- Every staged batch computes a deterministic SHA-256 `batch_hash` over the target table, operation, duplicate policy, and normalized payload.
- Duplicate handling defaults to **`reject`**; operators may explicitly select **`skip`** or **`update`** (strictly restricted to allowlisted mutable columns with preview visibility).

### 3.3 Per-Chunk Transactions, Checkpoints & Honest Partial Completion
- **All-or-Nothing Per Chunk:** Each chunk executes inside its own database transaction. Kill switches, RBAC permissions, cancellation flags (`ai_mutation_cancelled:{uuid}`), memory ceiling (`AI_DATA_ENTRY_CHUNK_MEMORY_MB`), and elapsed time budget (`AI_DATA_ENTRY_CHUNK_TIME_BUDGET_SECONDS`) are re-verified before every chunk.
- **Checkpoint Persistence:** After each committed chunk, the engine persists exact counters (`completed_chunks`, `inserted`, `updated`, `skipped`, `failed`) and row-level outcomes/snapshots.
- **Honest Partial Completion Reporting:** The system never falsely claims whole-batch all-or-nothing atomicity across independent chunk transactions. If execution stops mid-batch (cancellation, chunk error, or worker budget reached), already-committed chunks remain persisted, failed rows/chunks are reported with exact line diagnostics, and the UI surfaces a partial-completion warning with **Resume** and **Rollback / Compensate** controls.

### 3.4 Idempotent Resume & Soft-Delete / Snapshot Compensation
- **Resume:** Resuming a partially completed or budget-paused batch continues from the next uncommitted chunk index using the stored checkpoint and idempotency markers, preventing duplicate re-execution of committed chunks.
- **Rollback / Compensation (Zero Hard Delete):** When feasible and permitted (e.g., target records are not locked by a downstream paid fortnight or invoice link):
  - Rows **inserted** by the batch are soft-deleted (`deleted_at` populated via `SoftDeletes`).
  - Rows **updated** by the batch (`duplicate_policy = update`) are restored to their pre-mutation field snapshots recorded at chunk execution time.
  - Physical SQL `DELETE` is never executed.
- **Audit & Real-Time UI Sync:** Every lifecycle step (`staged`, `confirmed`, `chunk_committed`, `partial_failed`, `resumed`, `compensated`, `cancelled`) writes to the append-only `ai_mutation_audit_logs` chain (`7`-year retention), and completed/updated batches trigger real-time WebSocket updates and a Summary Snackbar for active users.

---

## 4. CSV/XLSX Security & Synthetic Data Restrictions

### 4.1 CSV/XLSX Formula Neutralization & Macro Rejection
Spreadsheet and CSV imports pass through [`AiFileIngestService`](../app/Services/Ai/Multimodal/AiFileIngestService.php) and data-entry sanitization before staging:
1. **Extension & Magic-Byte Validation:** Only allowlisted spreadsheet extensions (`xlsx`, `xls`, `csv`, `ods` `<= 20 MB`) are accepted; executable/script extensions (`php`, `js`, `html`, `svg`, `exe`, `ps1`, `sh`, etc.) are blocked and `finfo` MIME headers are verified.
2. **ZIP Bomb, Macro & XXE Rejection:** For `.xlsx`/`.ods` archives, `assertSafeZipArchive()` enforces `MAX_ZIP_ENTRIES = 500`, `MAX_ZIP_UNCOMPRESSED_BYTES = 64 MB`, `MAX_ZIP_COMPRESSION_RATIO = 100`, blocks path traversal, and rejects `vbaproject`, `activex`, `/macros/`, embedded `.bin` binaries, `externallinks/`, `TargetMode="External"`, and `<!DOCTYPE` / `<!ENTITY` XML declarations.
3. **No Server-Side Formula Evaluation & Formula Injection Neutralization:** `PhpSpreadsheet` runs with `setReadDataOnly(true)` within bounded sheet/row/cell limits (`10` sheets, `25,000` rows/sheet, `80` columns, `500,000` cells). Any cell value starting with formula-trigger characters (`=`, `+`, `-`, `@`, `\t`, `\r` — excluding valid signed numeric literals where typed numeric columns are expected) is neutralized before staging, storage, or export so CSV/Excel formula injection cannot execute.

### 4.2 Synthetic / Dummy Data Restrictions
- When an owner or developer asks the AI Assistant to generate dummy/test records (e.g., synthetic `fortnight_activities` rows for testing), the staged batch is explicitly flagged as **synthetic** (`ai_mutation_data_entry_synthetic_badge`) with a visible warning banner in the preview and an explicit marker in `ai_mutation_audit_logs`.
- **Production Hard Block:** Synthetic/dummy data generation and staging are **strictly blocked when `APP_ENV=production`**. The system must never silently fabricate financial, customer, supplier, or invoice records in production.

---

## 5. Emergency Stop & Verification Commands

1. **Immediate Halt (< 60s MTTR):**
   ```dotenv
   AI_MUTATIONS_ENABLED=false
   AI_MUTATIONS_EXECUTION_ALLOWED=false
   ```
   Then flush configuration and restart queue workers:
   ```bash
   php artisan config:cache
   php artisan queue:restart
   ```
2. **Verify Audit Chain Integrity:**
   ```bash
   php artisan ai:verify-mutation-audit --json
   ```
3. **Worker Supervision:** Ensure the dedicated `ai-mutations` queue worker runs separately from `default` (`php artisan queue:work database --queue=ai-mutations --tries=1 --timeout=60`) with `DB_QUEUE_RETRY_AFTER >= 120` and a shared `CACHE_STORE` (`database` or `redis`) so mid-batch cancellation flags propagate immediately across web and worker processes.
