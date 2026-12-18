# Jupiter ERP — Stage 6: Real-Time AI Change Intelligence & Web Push Alerts

**Scope:** Real-Time Change Intelligence Pipeline, Deterministic + Circuit-Broken Unsloth Evaluation, Generic Lock-Screen Web Push Delivery, Per-User Alert Preferences, and Observability  
**LLM Runtime:** Unsloth Studio only (ambiguous candidate evaluation only; strict JSON schema; fail-closed)  
**Default Committed Posture:** **DISABLED BY DEFAULT** — all Stage 6 runtime switches default to `false` in [`.env.example`](../.env.example), [`config/ai_proactive.php`](../config/ai_proactive.php), and `phpunit.xml`. **Read-only alerting only; zero autonomous ERP writes.**

---

## 1. End-to-End Pipeline Architecture

Stage 6 unifies ERP model change detection into a single non-blocking, fail-closed pipeline built on top of the existing after-commit observer and proactive alert center:

```text
ERP Write (Create / Update / Delete / Cancel / Status Transition)
  │
  ▼  (After-Commit only via TransactionAfterCommit; never blocks ERP transaction)
ModelChangeObserver (app/Observers/ModelChangeObserver.php)
  ├── Excludes system/AI/push/log/job/session/cache tables
  ├── Captures pre-delete snapshot + allowlisted changed fields + bulk-mute context
  │
  ▼  (Queued job; debounced & batched per table + actor; default 5s window)
Sanitize & Correlate (Allowlist-only diff + numeric/status deltas + scope context)
  │
  ▼  (Always evaluated first; zero AI cost for clear cases)
Deterministic Significance Engine
  ├── ignore           ──► Audit in `ai_change_evaluations` only (no alert, no AI)
  ├── mandatory_alert  ──► Persist `ai_proactive_alerts` directly (AI cannot suppress)
  └── ai_evaluate      ──► Check `ai_enabled` + Cache Circuit Breaker
                             ├── Circuit Open / Disabled / Timeout / Bad JSON ──► Fail-Closed (no AI-only alert)
                             └── Valid JSON Verdict (significant=true) ──► Persist `ai_proactive_alerts`
  │
  ▼  (Alert persisted FIRST; delivery channels run independently)
Recipient Resolution & Delivery Dispatch (active users with explicit server-side permissions + module/record/warehouse/scope isolation — Zero Super Admin / Admin Permission Bypass; actor excluded)
  ├── Channel 1: Reverb Private Broadcast (`App.Models.User.{id}`) ──► In-App Snackbar & Alert Center
  └── Channel 2: Generic Web Push Job (`WebPushService`)           ──► Closed-App Lock-Screen Notification
       └── Each attempt tracked idempotently in `ai_alert_deliveries`
```

### Key Architectural Separations
1. **Persistence before delivery:** Every accepted alert is written once to `ai_proactive_alerts` (category `change_intelligence`) and linked to its `ai_change_evaluations` audit row (`ai_proactive_alert_id`) before channel delivery jobs run.
2. **Independent channel retries & tracking:** Reverb in-app delivery (`reverb`) and Web Push delivery (`web_push`) are dispatched and tracked separately in `ai_alert_deliveries` with unique `idempotency_key` enforcement (`queued`, `sent`, `skipped_pref`, `skipped_quiet`, `skipped_dedup`, `skipped_read`, `failed`, `expired`).
3. **Never blocks ERP writes:** All evaluation and delivery work runs asynchronously after DB commit on the database queue; any observer, sanitizer, Unsloth, Reverb, or Web Push failure is isolated and never aborts or rolls back the originating ERP request.
4. **Direct SQL caveat:** Changes executed directly against MariaDB outside Eloquent/Laravel bypass `ModelChangeObserver`. Out-of-band SQL detection would require database binlog CDC in a future stage.

---

## 2. Mandatory Security & Privacy Safeguards

Stage 6 enforces all required security invariants:

| Safeguard | Enforcement Mechanism |
|---|---|
| **AI is never a security authority** | Unsloth cannot select recipients, override module/record/warehouse permissions, authorize data disclosure, trigger ERP mutations, or suppress a `mandatory_alert`. AI output is untrusted, schema-validated, and bounded; deterministic rules retain final severity and disclosure authority. |
| **Zero sensitive data on lock screens** | `web_push.generic_lockscreen_mode` is hardcoded to `true` in [`config/ai_proactive.php`](../config/ai_proactive.php). Push payloads use generic localized strings (`webPush.generic.*`) with **zero** customer/supplier names, monetary amounts, invoice numbers, stock quantities, or field diffs. |
| **Zero Super Admin / Admin Permission Bypass** | Stage 6 alert authorization (`canUseProactiveCenter`, `canAccessAlert`, `canAccessAlertRecordScope`, `canAccessScopeContext`, `filterAlertsQueryForUser`, `resolveEligibleRecipientsForAlert`, `observability`, `availableModuleKeysForUser`, `showAlert`, and delivery jobs) enforces explicit effective role permissions reloaded fresh from the database (`resolveFreshActiveUser`). `is_super_admin` and Admin role names NEVER bypass `ai_prompt.view`, module permissions, warehouse/chamber/client/supplier/section/department scope, observability, or source-record navigation. |
| **Four-boundary authorization recheck** | Fresh user status, role permissions, actor exclusion, and record/warehouse/partner scope are re-verified from the database at all four boundaries: **(1) before Reverb dispatch** (`DeliverAiAlertReverbJob`), **(2) before Web Push dispatch** (`DeliverAiAlertWebPushJob`), **(3) when opening an alert** (`GET /api/ai/proactive/alerts/{alertUuid}`), and **(4) when retrieving protected alert details or navigating to the source ERP record** (`resolveAuthorizedTargetRoute` / `canAccessAlertTargetRoute`). Revoked permissions or out-of-scope access fail closed (`403` / `Access Restricted`) with zero data disclosure. |
| **Strict allowlist sanitization** | Only module-allowlisted fields are extracted; full Eloquent model serialization and nested relationships are prohibited. Secrets, passwords, remember/auth tokens, API keys, push endpoints/keys, and sensitive personal fields are stripped/redacted before evaluation or LLM prompt construction. |
| **Loop prevention & table exclusions** | System, auth, queue, cache, session, log, notification, push subscription, and all AI/proactive tables (`ai_change_evaluations`, `ai_alert_deliveries`, `ai_user_alert_preferences`, `push_subscriptions`, `ai_proactive_*`, `ai_mutation_*`, `ai_data_entry_*`, `audit_logs`, `notifications`, etc.) are excluded from change capture and blocked from AI SQL/CRUD/data-entry access. |
| **Pre-delete & semantic operation capture** | Distinguishes `created`, `updated`, `soft_deleted`, `hard_deleted`, `reference_deleted`, `cancelled`, and `status_removed` using safely captured pre-delete snapshots for key operational columns. |
| **Bulk correlation & mute protection** | Bulk operations and multi-row imports (`bulk_mute_threshold = 15`, `max_batch_size = 100`, `ModelChangeObserver` bulk-mute context) coalesce into a **single consolidated summary evaluation/alert** rather than emitting per-row notification storms. |
| **Fail-closed Unsloth circuit breaker** | Timeout (`evaluation_timeout_seconds = 20`), HTTP/connection error, malformed JSON, or repeated failures (`circuit_breaker_failure_threshold = 3`) trip a Cache-backed circuit breaker for `circuit_breaker_cooldown_seconds = 300`. While open or failing, uncertain AI-only candidates fail closed (suppressed), while deterministic `mandatory_alert` events still fire without waiting on AI. |
| **Domain push deduplication & read sync** | `domain_dedup_window_seconds` (`45s`) prevents double-notifying when existing domain services (e.g., Charges, Production, Shippings, Spare Parts bulk actions, RecordIssue, InvoiceSettlement, RapportANouveau) already emit a Web Push for the same event. Alerts already marked read or dismissed in `ai_proactive_alert_states` are skipped (`skipped_read`) before push dispatch. |

---

## 3. Scoped Database Schema (Stage 6 Tables)

Three scoped migrations extend the proactive subsystem without modifying existing operational ERP tables:

1. **`ai_change_evaluations`** ([`2026_12_18_010000_create_ai_change_evaluations_table.php`](../database/migrations/2026_12_18_010000_create_ai_change_evaluations_table.php))
   - Records every change-intelligence evaluation (`evaluation_uuid`, `batch_key`, `correlation_id`, `actor_user_id`, `module`, `table_name`, `operation`, `record_count`).
   - Captures decision lineage (`deterministic_decision`, `ai_invoked`, `ai_model`, `ai_verdict`, `ai_error`, `final_decision`, `severity`, `latency_ms`), `sanitized_payload`, and optional link to `ai_proactive_alert_id`.
2. **`ai_alert_deliveries`** ([`2026_12_18_010001_create_ai_alert_deliveries_table.php`](../database/migrations/2026_12_18_010001_create_ai_alert_deliveries_table.php))
   - Tracks per-user, per-device, per-channel (`reverb` | `web_push`) delivery attempts (`status`, `idempotency_key`, `attempt_count`, `skip_reason`, `error_message`, `dispatched_at`, `delivered_at`).
3. **`ai_user_alert_preferences`** ([`2026_12_18_010002_create_ai_user_alert_preferences_table.php`](../database/migrations/2026_12_18_010002_create_ai_user_alert_preferences_table.php))
   - Stores per-user channel preferences (`in_app_enabled`, `push_enabled`, `min_push_severity`), quiet hours (`quiet_hours_enabled`, `quiet_hours_start`, `quiet_hours_end`, `quiet_hours_timezone`), and muted scopes (`muted_modules`, `muted_tables`).

---

## 4. Configuration & Safe Flag Defaults

All Stage 6 runtime flags are committed as `false` in [`.env.example`](../.env.example), [`config/ai_proactive.php`](../config/ai_proactive.php), and `phpunit.xml`:

| Environment Key | Committed Default | Purpose |
|---|---|---|
| `AI_PROACTIVE_ENABLED` | `false` | Master proactive subsystem kill switch (required for Stage 6). |
| `AI_PROACTIVE_ALLOW_IN_PRODUCTION` | `false` | Explicit production gate (`APP_ENV=production` stays blocked unless `true`). |
| `AI_PROACTIVE_CHANGE_INTELLIGENCE_ENABLED` | `false` | Enables after-commit Change Intelligence evaluation jobs. |
| `AI_PROACTIVE_WEB_PUSH_ENABLED` | `false` | Enables Web Push delivery for proactive/change-intelligence alerts. |
| `AI_PROACTIVE_CHANGE_AI_ENABLED` | `false` | Enables Unsloth evaluation for ambiguous (`ai_evaluate`) candidates. |
| `AI_PROACTIVE_WEB_PUSH_MIN_SEVERITY` | `warning` | Default minimum severity eligible for Web Push (`info`, `warning`, `critical`). |
| `AI_PROACTIVE_CHANGE_DEBOUNCE_SECONDS` | `5` | Debounce window (seconds) for coalescing rapid changes per table + actor. |
| `AI_PROACTIVE_CHANGE_MAX_BATCH_SIZE` | `100` | Maximum correlated records buffered per evaluation batch. |
| `AI_PROACTIVE_CHANGE_BULK_MUTE_THRESHOLD` | `15` | Record count threshold at which changes collapse into one bulk-grouped alert. |
| `AI_PROACTIVE_CHANGE_COOLDOWN_SECONDS` | `180` | Cooldown window (seconds) for duplicate alert fingerprinting. |
| `AI_PROACTIVE_CHANGE_TIMEOUT_SECONDS` | `20` | Strict timeout (seconds) for Unsloth candidate evaluation. |
| `AI_PROACTIVE_CIRCUIT_BREAKER_THRESHOLD` | `3` | Consecutive AI failures before tripping the circuit breaker. |
| `AI_PROACTIVE_CIRCUIT_BREAKER_COOLDOWN` | `300` | Seconds the circuit breaker remains open before half-open retry. |
| `AI_PROACTIVE_CHANGE_RETENTION_DAYS` | `90` | Retention period (days) for evaluation and delivery audit records. |
| `AI_PROACTIVE_WEB_PUSH_TTL` | `3600` | Web Push message TTL in seconds. |
| `AI_PROACTIVE_WEB_PUSH_DEDUP_SECONDS` | `45` | Window (seconds) to suppress duplicate pushes overlapping domain-service pushes. |

---

## 5. Runtime Setup: VAPID, Queue Worker & Reverb

### 5.1 VAPID Keys (`config/webpush.php`)
Web Push uses `minishlink/web-push` configured via [`config/webpush.php`](../config/webpush.php):
- Configure `VAPID_SUBJECT`, `VAPID_PUBLIC_KEY`, and `VAPID_PRIVATE_KEY` in the server's private `.env` (never commit private keys to Git).
- Generate a fresh keypair when provisioning a new environment:
  ```bash
  php artisan tinker --execute="print_r(\Minishlink\WebPush\VAPID::createVapidKeys());"
  ```
- Note: [`config/webpush.php`](../config/webpush.php) sets `client_options.verify = false` for local self-signed dev servers; in production TLS environments, ensure trusted certificates and verify enabled.

### 5.2 Queue Worker & Reverb Server
1. **Queue worker** (processes debounced change evaluations and Web Push jobs on the `database` queue connection):
   ```bash
   php artisan queue:work --tries=3 --timeout=60
   ```
   (Compatible with the standard `php artisan queue:work` daemon already running in staging/local.)
2. **Laravel Reverb** (delivers private-channel `App.Models.User.{id}` real-time snackbar and Alert Center updates):
   ```bash
   php artisan reverb:start
   ```
3. **Scheduler** (periodic proactive monitors, daily digest, and pruning in [`routes/console.php`](../routes/console.php)):
   ```bash
   php artisan schedule:work
   ```

### 5.3 Device Subscription Flow (User-Initiated Only)
1. Open **AI Assistant → Proactive Alerts → Push Settings** in Jupiter ERP.
2. Click **Enable Push on This Device** (triggers a real browser `Notification.requestPermission()` prompt; never simulated).
3. Frontend [`resources/js/stores/WebPush.js`](../resources/js/stores/WebPush.js) fetches `/api/webpush/vapid-public-key`, subscribes via `registration.pushManager.subscribe()`, and posts the endpoint + `p256dh`/`auth` keys to `POST /api/webpush/subscribe`.
4. Click **Send Test Push** (`POST /api/webpush/test`) to verify delivery to the registered device, and configure minimum severity, quiet hours, or muted modules in user preferences.
5. Expired endpoints (`410 Gone` / `404`) reported by browser push services are automatically purged by [`WebPushService`](../app/Services/WebPushService.php) and marked `expired` in `ai_alert_deliveries`.

---

## 6. OS & Browser Constraints

- **HTTPS / Secure Context Required:** Browsers only expose `navigator.serviceWorker` and `PushManager` on `https://` origins with a trusted certificate (or `http://localhost` / `127.0.0.1`). Local virtual hosts such as `https://villamar.jupiter.local` require a locally trusted SSL certificate in the OS/browser trust store; untrusted self-signed certificate warnings block Service Worker registration and push delivery.
- **Headless Browsers vs. Real Browser Prompts:** Headless Chromium/Playwright environments typically deny `Notification.permission` automatically or lack a live FCM/Mozilla push service registration. Real closed-app push verification must be performed in an interactive desktop or mobile browser session with user-granted permission.
- **iOS / iPadOS Safari PWA Requirement:** On iOS and iPadOS, Web Push (`PushManager`) is **only available on iOS/iPadOS 16.4+ when the user installs Jupiter ERP to the Home Screen** (**Share → Add to Home Screen**) and launches it from the Home Screen icon in standalone PWA mode. Standard Safari tabs on iOS do not support Web Push subscriptions.
