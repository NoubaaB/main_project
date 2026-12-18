# Jupiter ERP — Stage 4C Operational Readiness & Security Hardening Runbook

**Scope:** Stage 4B/4C Spare Parts AI Mutation Pilot (`stage = 4b_spare_parts_pilot`, `allowed_modules = ['spare_parts']`) and Multimodal Ingestion Subsystem  
**Infrastructure Cost Profile:** Zero paid cloud infrastructure (self-hosted Apache/Nginx + PHP-FPM, MySQL, Redis/Database Cache & Queue, Supervisor/NSSM, ClamAV, Caddy/WireGuard)  
**Default Production Posture:** **DISABLED BY DEFAULT** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, plus hardcoded `app()->environment('production')` block in [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php))

---

## 1. Production Environment & Debug Hardening

### Verified Current State vs. Production Target
Inspections of [`config/app.php`](../config/app.php) and the local host `.env` confirm the following development defaults that **must never ship to production**:

| Setting | Verified Local Host / Fallback Value | Required Production Value | Security Rationale |
|---|---|---|---|
| `APP_ENV` | `local` (`.env` & `config/app.php` fallback) | `production` | Activates Laravel production safeguards and triggers `AiMutationPermissionGuard::isExecutionGloballyAllowed()` production lock. |
| `APP_DEBUG` | `true` (`.env` & `config/app.php` L51 `(bool) env('APP_DEBUG', true)`) | `false` | Note that `config/app.php` defaults `APP_DEBUG` to `true` if omitted; `.env` **must explicitly set `APP_DEBUG=false`** to prevent stack trace, SQL, and path disclosure. |
| `APP_URL` | `http://localhost` (`.env` & `config/app.php` fallback) | `https://<erp-domain>` | Enforces HTTPS link/asset generation and aligns Sanctum/session origins. |
| `APP_KEY` | Fallback hardcoded key in `config/app.php` L109 | Unique 32-byte base64 key (`php artisan key:generate`) | Never reuse the `config/app.php` fallback key in production; protect `.env` with `0600` ownership restricted to the deploy/runtime user. |

### Required Web Server & Cookie Controls
- **Document Root Isolation:** Point Apache/Nginx vhost strictly to `public/`. Block direct HTTP access to `.env`, `storage/`, `bootstrap/cache/`, `vendor/`, and `docs/`.
- **TLS & Transport:** Terminate TLS 1.2/1.3 at Nginx/Apache/Caddy (Let's Encrypt or internal enterprise CA at zero cost), redirect all HTTP (`:80`) traffic to HTTPS (`:443`), and send `Strict-Transport-Security: max-age=31536000; includeSubDomains`.
- **Session & Sanctum Hardening:** Set `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, and pin `SANCTUM_STATEFUL_DOMAINS` to the exact production hostname.
- **No Unaudited Bypass:** Even on staging, remove or disable debug tools (`Telescope`/`Clockwork`/`Ignition` dev routes) before opening to non-developers.

---

## 2. Bounded PHP Runtime Limits

### Observed Local Host Values (`php -r`) vs. Production `php.ini`
Verified directly on the local XAMPP host (`PHP 8.2.12`, loaded ini `C:\xampp\php\php.ini`):

| Directive | Observed Local Value | Required Production Value (`php.ini` — Web FPM / Apache) | Rationale |
|---|---|---|---|
| `memory_limit` | `9999999M` *(unbounded)* | `256M` (max `512M` if heavy `.xlsx` ingestion is enabled) | Prevents a single malformed spreadsheet/PDF or runaway request from exhausting host RAM and OOM-killing MySQL or workers. |
| `max_execution_time` | `0` *(infinite)* | `120` | Prevents stalled LLM/PDF requests from pinning all PHP-FPM/Apache workers indefinitely. (CLI queue workers run under CLI `max_execution_time=0` while `ExecuteAiMutationProposalJob::$timeout = 60` bounds job execution.) |
| `upload_max_filesize` | `9999999M` *(unbounded)* | `25M` | Slightly above `AiFileIngestService::MAX_SPREADSHEET_BYTES` (`20 MB`) so Laravel/service validation returns structured JSON `422` errors while rejecting oversized payloads early. |
| `post_max_size` | `9999999M` *(unbounded)* | `32M` | Accommodates `25M` upload plus multipart form metadata without opening multi-gigabyte POST bodies. |
| `opcache.enable` | `false` *(disabled)* | `1` (`On`) | Eliminates per-request PHP compilation overhead under load. Pair with `opcache.memory_consumption=128`, `opcache.interned_strings_buffer=16`, `opcache.max_accelerated_files=20000`, `opcache.validate_timestamps=0` (reload PHP-FPM on deploy). |
| `expose_php` | `1` (`On`) | `Off` | Suppresses the `X-Powered-By: PHP/...` response header. |

> **Note:** On CLI (`opcache.enable_cli=0`), leaving CLI OPcache disabled is acceptable for short-lived Artisan commands; long-running `queue:work` processes already keep compiled classes in memory until `queue:restart`.

---

## 3. Private Storage, Multimodal Ingestion Guardrails & Scheduled Retention

### Private Storage Isolation
- Verified in [`config/filesystems.php`](../config/filesystems.php): `FILESYSTEM_DISK=local` maps the `local` disk to `storage_path('app/private')` (`storage/app/private`), separate from the `public` disk (`storage/app/public`, symlinked to `public/storage`).
- [`AiFileIngestService`](../app/Services/Ai/Multimodal/AiFileIngestService.php) stores uploaded multimodal attachments exclusively on disk `local` under `ai_attachments/{$user->id}/{$uuid}.{$ext}`.
- [`config/ai_mutations.php`](../config/ai_mutations.php) configures `failed_row_export` on `disk = 'local'`, `directory = 'private/ai_mutation_exports'`, `retention_hours = 24`.
- **Host Permissions:** Ensure `storage/app/private` is owned by the web/worker service account with `0750` directory and `0640` file permissions, and never symlinked into `public/`.

### Verified Ingestion Guardrails (`AiFileIngestService`)
1. **Extension Allowlist & Blocklist:** Permits only images (`jpg, jpeg, png, webp, gif` <= `10 MB`), spreadsheets (`xlsx, xls, csv, ods` <= `20 MB`), PDF (`pdf` <= `15 MB`), and documents (`txt, md, json, xml` <= `5 MB`). Explicitly blocks executable/script extensions (`php, phtml, phar, js, html, svg, exe, dll, bat, ps1, sh, py, ...`).
2. **Magic-Byte / `finfo` Inspection:** Uses `finfo(FILEINFO_MIME_TYPE)` (`detectRealMimeType()`), rejects MIME types containing `svg`, `php`, `html`, or `javascript`, validates `%PDF-` header for PDFs, and validates OLE2 magic bytes (`\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1`) for `.xls`.
3. **Raster Image Normalization:** `prepareNormalizedImage()` rejects images exceeding `12000x12000` or `40,000,000` pixels (anti-decompression bomb) and re-encodes via GD (`MAX_IMAGE_STORE_EDGE = 1600`), stripping EXIF metadata.
4. **ZIP Bomb, Macro & XXE Defenses (`assertSafeZipArchive`):** For `.xlsx`/`.ods`, enforces `MAX_ZIP_ENTRIES = 500`, `MAX_ZIP_UNCOMPRESSED_BYTES = 64 MB`, compression ratio `<= 100` (when uncompressed `> 1 MB`), rejects path traversal (`..`, leading `/`), rejects `vbaproject`, `activex`, `/macros/`, embedded `.bin`/executables, `externallinks/`, `TargetMode="External"` in `workbook.xml.rels`, and `<!DOCTYPE` / `<!ENTITY` declarations (XXE) in archive XML and standalone `.xml` files. `PhpSpreadsheet` uses `setReadDataOnly(true)` and an `IReadFilter` capped at `10` sheets, `25,000` rows/sheet, `80` columns, `500,000` total cells, and never evaluates formulas server-side.
5. **PDF & Prompt-Injection Bounds:** Caps PDFs at `MAX_PDF_PAGES = 200`, `MAX_PDF_STREAMS = 300`, `2 MB` per stream / `20 MB` total uncompressed, `pdftotext` subprocess timeout `8s` / `262,144` bytes max output, `MAX_EXTRACTED_TEXT_CHARS = 120,000`, and tags extracted payloads with `UNTRUSTED_DATA_NOTICE`.
6. **API Rate Limiting:** [`AppServiceProvider`](../app/Providers/AppServiceProvider.php) enforces `ai-attachment-upload` (`20/min`) and `ai-attachment-read` (`120/min`) per user/IP.

### Mandatory Scheduled Retention (`routes/console.php`)
- `ai:prune-attachments` ([`PruneExpiredAiAttachmentsCommand`](../app/Console/Commands/PruneExpiredAiAttachmentsCommand.php)) — scheduled **hourly**: deletes bytes on `local` disk and `forceDelete()`s DB records where `expires_at <= now()` (30 min for `incognito`, 24h for standard) or `deleted_at <= now()->subDay()`.
- `ai:prune-mutation-exports` (`PruneExpiredAiMutationExportsCommand`) — scheduled **hourly**: deletes stale failure-export files in `private/ai_mutation_exports` older than `retention_hours` (`24` hours), preserving `.gitignore`.
- **Production Scheduler Requirement:** An OS cron entry (Linux) or Task Scheduler job (Windows) **must** invoke `php artisan schedule:run` every minute:
  ```cron
  * * * * * cd /var/www/jupiter && php artisan schedule:run >> /dev/null 2>&1
  ```
  Verify active registration on every deploy with `php artisan schedule:list`.

---

## 4. Malware Scanning Strategy (Zero Cloud Cost)

### Current Gap (Honest Assessment)
`AiFileIngestService` currently provides strong **structural, MIME, parser, and decompression-bomb defenses**, **not** antivirus/malware signature scanning. A malicious payload embedded inside an otherwise valid PDF stream, `.xls` OLE2 container, or polyglot document will not be detected by `finfo` or `ZipArchive` checks alone.

### Mandatory Pre-GA Control: Self-Hosted ClamAV (`clamdscan`)
Before enabling multimodal uploads or AI mutations for general production users, deploy self-hosted **ClamAV** at zero cloud cost:
1. **Daemon & Signatures:** Run `clamd` locally (or as a localhost sidecar container, ~1.2–1.5 GB RAM) with `freshclam` updating virus definitions at least every 4 hours.
2. **Streaming Pre-Persist Hook:** Integrate a `clamdscan --stream --fdpass --no-summary` (or Unix socket `INSTREAM`) check inside `AiFileIngestService::ingestUploadedFile()` **after** size/extension/MIME checks and **before** writing persistent records or indexing extracted text.
3. **Fail-Closed Policy in Production:**
   - Exit code `1` (`FOUND`) → reject upload immediately (`422`), unlink temporary file, write security warning log (with SHA-256 + user ID, never raw file bytes).
   - Exit code `2` or unreachable `clamd` socket → **fail closed** in `APP_ENV=production` (`503` / upload blocked) so an outage does not silently disable scanning.
4. **Operational Checks:** Alert if `freshclam` signature database age exceeds `24` hours or `clamd` ping (`PING` -> `PONG`) fails.

---

## 5. Authenticated & Encrypted Unsloth Studio Transport

### Verified Current Gaps
From [`config/services.php`](../config/services.php) (L38–51), `.env`, and [`UnslothClient`](../app/Services/Ai/UnslothClient.php):
1. **Plaintext LAN HTTP:** `.env` sets `UNSLOTH_STUDIO_URL=http://192.168.1.160:8888` and `UNSLOTH_STUDIO_API_URL=http://192.168.1.160:8888/v1`. Prompts, ERP data, and API keys traverse the LAN unencrypted.
2. **Unbounded-Scale Timeout (`9000s`):** `config/services.php` L44 and `.env` set `UNSLOTH_STUDIO_TIMEOUT=9000` (2.5 hours!). A stalled inference call can tie up a PHP worker far beyond HTTP/FPM limits.
3. **Empty Default Key:** `config/services.php` defaults `UNSLOTH_STUDIO_API_KEY` to `''` with **no** `'lm-studio'` default fallback (`UnslothClient` omits the `Authorization` header when empty). A non-empty `api_key` must be explicitly configured before production enablement.

### Required Production Transport & Credential Controls (Zero Paid Infra)
- **Encrypted Tunnel or Reverse-Proxy mTLS:**
  - Bind Unsloth Studio on the GPU host strictly to `127.0.0.1:8888` (block external direct `:8888` via `ufw`/firewall).
  - Expose it to the ERP server **only** via either:
    - **Option A (Recommended):** A **WireGuard** point-to-point tunnel between the ERP host and GPU host (`10.x.x.x` private IP) + **Caddy/Nginx** terminating HTTPS with an internal CA certificate (`https://unsloth.internal:8443/v1`), or
    - **Option B:** Nginx/Caddy on the GPU host enforcing **mutual TLS (mTLS)** client certificate authentication from the ERP server's IP only.
  - Because `UnslothClient::isEndpointAllowed()` permits RFC1918 private IPs and `*.local` hostnames, keeping `UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false` enforces that the ERP can never accidentally call a public external LLM endpoint.
- **API Key Hygiene & Rotation:** Generate a dedicated high-entropy bearer key (`openssl rand -hex 32`), store it only in host-managed `.env` (`0600`, never committed to git), require bearer verification on the GPU reverse proxy, and rotate every **90 days** (or immediately upon staff/host changes).
- **Bounded Timeouts:** Set `UNSLOTH_STUDIO_TIMEOUT=180` (acceptable production range: **`120–300` seconds**) and `UNSLOTH_STUDIO_CONNECT_TIMEOUT=5` (max `10`s) in production `.env`.

---

## 6. Queue Supervision, Timeout, Retry & Dead-Letter Policy

### Job & Queue Configuration
Verified in [`ExecuteAiMutationProposalJob`](../app/Jobs/ExecuteAiMutationProposalJob.php), [`config/ai_mutations.php`](../config/ai_mutations.php), and [`config/queue.php`](../config/queue.php):
- **Dedicated Connection & Queue:** `queue_connection = database` (or `redis`), `queue_name = ai-mutations`. Never mix `ai-mutations` with the `default` queue so bulk mutations cannot starve notifications or vice versa.
- **Hardened Job Properties (Stage 4C):**
  - `$tries = 1` (single execution attempt; prevents automatic replay of partially committed or state-sensitive mutations)
  - `$maxExceptions = 1`
  - `$timeout = 60` seconds
  - `$failOnTimeout = true`
  - `failed(Throwable $exception)` handler + inactive/deleted actor guard in `handle()` transition non-terminal proposals cleanly to `STATUS_FAILED` (`handleWorkerJobFailure()`) with audit logging and zero domain broadcasts.
- **Critical `retry_after` Invariant:**
  - `config/queue.php` defaults `DB_QUEUE_RETRY_AFTER` (and `REDIS_QUEUE_RETRY_AFTER`) to **`90` seconds** when unset.
  - In production, explicitly set **`DB_QUEUE_RETRY_AFTER=120`** (minimum `>= 120`, strictly greater than `$timeout = 60`) so the queue driver never re-queues an in-flight `ai-mutations` job while a worker is still executing or shutting down.

### Cache Store Caveat for Mid-Bulk Cancellation
- Verified in [`AiMutationProposalService::cancelProposal()`](../app/Services/Ai/Mutations/AiMutationProposalService.php) (L1028–1030) and [`AiMutationExecutionService::assertChunkExecutionGuards()`](../app/Services/Ai/Mutations/AiMutationExecutionService.php) (L2076–2098):
  - Cancelling an active proposal sets `Cache::put("ai_mutation_cancelled:{$uuid}", true, 3600)` post-commit, and the worker checks both `Cache::get(...)` and `DB::table('ai_mutation_proposals')->value('status')` before every chunk (`bulk_chunk_size = 25`).
  - **Local Gap:** `.env` currently uses `CACHE_STORE=file`. If web and queue processes run on separate hosts/containers (or isolated `storage/` paths), `file` cache keys will **not** propagate across nodes.
  - **Production Requirement:** Configure a shared cache store (**`CACHE_STORE=redis`** or **`CACHE_STORE=database`**) in production `.env` so cancellation flags propagate immediately across all web and worker processes.

### Worker Supervision (Linux Supervisor & Windows NSSM)
- **Linux (Recommended — supports `pcntl` async timeout enforcement):** `/etc/supervisor/conf.d/jupiter-ai-mutations.conf`:
  ```ini
  [program:jupiter-ai-mutations]
  process_name=%(program_name)s_%(process_num)02d
  command=php /var/www/jupiter/artisan queue:work database --queue=ai-mutations --tries=1 --timeout=60 --sleep=3 --max-time=3600
  autostart=true
  autorestart=true
  stopasgroup=true
  killasgroup=true
  user=www-data
  numprocs=1
  redirect_stderr=true
  stdout_logfile=/var/www/jupiter/storage/logs/ai-mutations-worker.log
  stopwaitsecs=75
  ```
  *(Note: `stopwaitsecs=75` exceeds `$timeout=60` so in-flight transactions finish or roll back cleanly on deploy.)*
- **Windows Server (Fallback if Linux is unavailable):** Wrap `php C:\xampp\htdocs\main_project\artisan queue:work database --queue=ai-mutations --tries=1 --timeout=60 --sleep=3` via **NSSM** with `AppRestartDelay=5000` and `AppExit Default Restart`. Note that PHP on Windows lacks `pcntl` signal interruption, making Linux Supervisor strongly preferred for strict `$timeout=60` enforcement.

### Dead-Letter (`failed_jobs`) Triage Policy
1. **Never blindly run `php artisan queue:retry`** on a failed `ExecuteAiMutationProposalJob`.
2. Inspect `failed_jobs` (`php artisan queue:failed`), the proposal row in `ai_mutation_proposals`, and `ai_mutation_audit_logs` (`event_type` = `execution_worker_failed` / `execution_denied` / `execution_failed`).
3. Confirm whether chunks already committed before failure; if the user still needs the change, issue a **fresh proposal and confirmation** in the UI rather than replaying a failed job payload.
4. Prune resolved `failed_jobs` entries older than 7–30 days (`php artisan queue:prune-failed --hours=168`) after incident review.

---

## 7. Multi-Layer Emergency Kill-Switch Runbook

Stage 4B/4C enforces **four independent stop layers** in [`AiMutationPermissionGuard`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php) and [`AiMutationExecutionService`](../app/Services/Ai/Mutations/AiMutationExecutionService.php):

| Layer | Control | Scope & Immediate Effect |
|---|---|---|
| **1. Hardcoded Production Lock** | `app()->environment('production')` in `isExecutionGloballyAllowed()` (L33–35) | Unconditionally returns `false` when `APP_ENV=production`, blocking execution even if `.env` mistakenly sets `AI_MUTATIONS_EXECUTION_ALLOWED=true`. |
| **2. Execution Toggle** | `AI_MUTATIONS_EXECUTION_ALLOWED=false` (`config/ai_mutations.php` L19) | Blocks `canExecute()` and `assertChunkExecutionGuards()` (HTTP `423`, `execution_disabled`); stops sync and queued chunk execution while leaving audit/proposal reads intact. |
| **3. Global Kill Switch** | `AI_MUTATIONS_ENABLED=false` (`config/ai_mutations.php` L15) | Blocks `canPropose()`, `canConfirm()`, `canExecute()`, and `assertChunkExecutionGuards()` (HTTP `423`, `kill_switch_disabled` / `kill_switch_blocked`). Halts new proposals, pending confirmations, and running bulk chunks. |
| **4. RBAC Revocation & Active Cancellation** | Remove `ai.mutations.*` role permissions / set `users.is_active=false`, and call `POST /api/ai/mutations/proposals/{uuid}/cancel` | `AiMutationPermissionGuard` refreshes user & role from DB on every check (zero `is_super_admin` or `ai_prompt.view` bypass). Cancellation writes `STATUS_CANCELLED` + `ai_mutation_cancelled:{uuid}` cache flag, halting queued workers at the next chunk boundary. |

### Emergency Operator Procedure (Target MTTR < 60 Seconds)
1. Set `AI_MUTATIONS_ENABLED=false` and `AI_MUTATIONS_EXECUTION_ALLOWED=false` in production `.env`.
2. Refresh config and signal all queue workers to reload cleanly:
   ```bash
   php artisan config:cache
   php artisan queue:restart
   ```
   *(If config caching is not used in that environment, run `php artisan optimize:clear` followed by `php artisan queue:restart`.)*
3. For a specific runaway bulk proposal, cancel it immediately via `POST /api/ai/mutations/proposals/{uuid}/cancel` (or deactivate the actor user / revoke their role's `ai.mutations.*` flags in the DB).
4. Verify status endpoint `GET /api/ai/mutations/status` reports disabled and run `php artisan ai:verify-mutation-audit --json` to confirm audit chain integrity during/after the incident.

---

## 8. Backup, Restore & Post-Restore Integrity Drills

### Backup Policy (Atomic DB + Private Storage)
- **Database (`DB_CONNECTION=mysql`):** Take a consistent InnoDB snapshot alongside the binlog/GTID position so `ai_mutation_proposals`, `ai_mutation_audit_logs`, `spare_parts`, and `jobs` match at the exact same transaction boundary:
  ```bash
  mysqldump --single-transaction --routines --triggers --hex-blob \
    --databases "$DB_DATABASE" | gzip -9 | age -r "$BACKUP_PUBKEY" > "/var/backups/jupiter/db-$(date -u +%Y%m%dT%H%M%SZ).sql.gz.age"
  ```
- **Private Storage Snapshot:** Archive `storage/app/private` (`ai_attachments/` and `private/ai_mutation_exports/`) at the same schedule window, encrypted before off-host transfer.
- **Retention Alignment:** [`config/ai_mutations.php`](../config/ai_mutations.php) specifies `audit_retention_years = 7`. Keep immutable/off-host audit backups & anchor logs to satisfy the 7-year retention window.

### Restore & Mandatory Post-Restore Verification
1. Put app in maintenance mode (`php artisan down`), stop `jupiter-ai-mutations` workers, and confirm `AI_MUTATIONS_ENABLED=false` and `AI_MUTATIONS_EXECUTION_ALLOWED=false` in `.env`.
2. Restore the MySQL dump and `storage/app/private` directory (preserving `0750`/`0640` permissions).
3. **Mandatory Integrity Gate (must pass before `php artisan up`):**
   ```bash
   php artisan ai:verify-mutation-audit --verify-anchor=/mnt/worm-anchors/latest-anchor.json --json
   ```
   Confirm exit code `0`, `"ok": true`, and `"anchor_verified": true`.
4. Verify `php artisan schedule:list` and `php artisan queue:failed`, then run `php artisan up`.
5. **Drill Cadence:** Execute a full staging restore + `--verify-anchor` drill **quarterly** and log the drill output for operational audit review.

---

## 9. Failure Monitoring, Alerting & External Signed Audit Chain-Head Anchoring

### Honest DBA Tamper-Evidence Limitation
As documented in [`AiMutationAuditService`](../app/Services/Ai/Mutations/AiMutationAuditService.php) (L17–21 & L154–156), the database-resident SHA-256 hash chain (`prev_hash` -> `entry_hash` computed via `computeCanonicalEntryHash()`) is **tamper-evident**, **not tamper-proof**: a privileged DBA or attacker with direct SQL write access could truncate rows, modify `ai_mutation_audit_logs`, and recompute the entire DB hash chain consistently.

### Mandatory Zero-Cost External HMAC-SHA256 Anchoring Workflow
To defeat DBA full-table rewrite or tail-truncation attacks without paid SaaS:
1. **Separate Signing Key:** Set `AI_MUTATION_AUDIT_ANCHOR_KEY` in production `.env` (`openssl rand -hex 32`), **distinct from `APP_KEY`**, so rotating `APP_KEY` never invalidates historical anchors and application key compromise does not automatically forge external anchors.
2. **Periodic Signed Export (Hourly/Daily Cron):** Export a signed chain-head checkpoint to a staging path and immediately push it to **off-host WORM / append-only storage** that neither the MySQL DBA nor the PHP app user can overwrite or delete (e.g., append-only remote SSH/rsync target, read-only/append-only NAS snapshot, or object-lock WORM storage):
   ```bash
   php artisan ai:verify-mutation-audit \
     --export-anchor="/var/spool/jupiter-anchors/anchor-$(date -u +%Y%m%dT%H%M%SZ).json" \
     --json
   ```
   *(Command refuses to write an anchor file if live chain verification fails.)*
3. **Periodic External Verification:** Run daily (and after any restore or incident) against the latest off-host WORM checkpoint:
   ```bash
   php artisan ai:verify-mutation-audit \
     --verify-anchor="/mnt/worm-anchors/latest-anchor.json" \
     --json
   ```
   Detects `anchor_signature_invalid`, `anchor_tail_truncated`, `anchor_row_missing`, `anchor_hash_mismatch`, plus per-row `invalid_entry_hash`, `timestamp_order_anomaly`, `prev_hash_expected_null`, `prev_hash_mismatch`, and `entry_hash_mismatch`.

### Alerting Rules (Self-Hosted Cron / Existing SMTP / Webhook)
Trigger immediate operator alerts on any of the following conditions:
- **P1 Security Alert:** `php artisan ai:verify-mutation-audit --verify-anchor=...` exits non-zero (`Command::FAILURE`) → trigger Section 7 Emergency Kill-Switch immediately.
- **P1 Worker/Job Alert:** Any entry appears in `failed_jobs` for queue `ai-mutations`, or `supervisorctl status jupiter-ai-mutations:*` is not `RUNNING`.
- **P2 Abuse/Anomaly Alert:** Elevated count of `ai_mutation_audit_logs` with `result_status` in (`denied`, `rejected`, `failed`) or `code` in (`hash_mismatch`, `scope_violation_blocked`, `prohibited_operation_blocked`).
- **P2 Scheduler Heartbeat:** `ai:prune-attachments` or `ai:prune-mutation-exports` fails or has not run in `> 2` hours (check `storage/logs/laravel.log` and cron logs).
- **P2 Inference Alert:** Repeated timeouts/5xx responses from Unsloth Studio in `storage/logs/laravel.log`.

---

## 10. Production Sign-Off Gate Checklist

> **MANDATORY GATE:** Production AI mutations **MUST REMAIN DISABLED** (`AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, and the hardcoded `app()->environment('production')` guard in `AiMutationPermissionGuard::isExecutionGloballyAllowed()`) until **every gate below is verified and signed off by all owners**.

| # | Pre-GA Readiness Gate | Verification Evidence / Command | Owner Role | Status | Sign-Off & Date |
|---|---|---|---|---|---|
| 1 | `APP_ENV=production`, `APP_DEBUG=false`, HTTPS `APP_URL`, fresh `APP_KEY`, `public/` docroot | `.env` inspection + HTTP 500 error-page test | Infrastructure / SysAdmin | `[ ]` Pending | |
| 2 | Production `php.ini` bounds (`memory_limit=256M`, `max_execution_time=120`, `upload_max_filesize=25M`, `post_max_size=32M`, `opcache.enable=1`, `expose_php=Off`) | `php -i` on web FPM & CLI | Infrastructure / SysAdmin | `[ ]` Pending | |
| 3 | Private storage perms (`storage/app/private` `0750`/`0640`) + OS cron running `schedule:run` every minute + `ai:prune-attachments` & `ai:prune-mutation-exports` verified | `php artisan schedule:list` + cron log | Infrastructure / SysAdmin | `[ ]` Pending | |
| 4 | Self-hosted ClamAV `clamd` + `freshclam` active & fail-closed streaming scan hook verified | EICAR test upload rejected (`422`) + `clamd` down fails closed | Security / SysAdmin | `[ ]` Pending | |
| 5 | Unsloth Studio behind TLS/mTLS or WireGuard, non-default `UNSLOTH_STUDIO_API_KEY` outside git, `UNSLOTH_STUDIO_TIMEOUT` bounded (`120-300s`) | `curl`/client handshake check + `.env` key audit | Infrastructure / Security | `[ ]` Pending | |
| 6 | Dedicated `ai-mutations` worker under Supervisor/NSSM (`$tries=1`, `$timeout=60`, `DB_QUEUE_RETRY_AFTER >= 120`, shared `redis`/`database` `CACHE_STORE`) | `supervisorctl status` + mid-bulk cancel test | Engineering / Tech Lead | `[ ]` Pending | |
| 7 | Emergency kill-switch drill (`AI_MUTATIONS_ENABLED=false` + `queue:restart` + RBAC revocation + cancel endpoint) tested end-to-end | Drill log showing `< 60s` halt | Engineering / Operations | `[ ]` Pending | |
| 8 | Atomic `mysqldump --single-transaction` + `storage/app/private` backup + full restore drill verified with `--verify-anchor` | Staging restore log + exit code `0` | DBA / SysAdmin | `[ ]` Pending | |
| 9 | Separate `AI_MUTATION_AUDIT_ANCHOR_KEY` configured + off-host WORM anchor export/verify cron + P1/P2 alerts tested | `php artisan ai:verify-mutation-audit --export-anchor=... --verify-anchor=... --json` | Security / DBA | `[ ]` Pending | |
| 10 | Explicit Spare Parts pilot RBAC opt-in roles reviewed (zero `is_super_admin` bypass) & formal go-live authorization | Role matrix review + written approval | Warehouse / Operations Owner | `[ ]` Pending | |
