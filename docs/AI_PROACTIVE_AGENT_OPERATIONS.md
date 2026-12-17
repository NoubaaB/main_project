# Jupiter ERP — Proactive AI Agent Operations & Safety Runbook

**Scope:** Proactive AI Agent Subsystem (Read-Only Scheduled & Event-Driven Monitors, Alert Center, Daily Operations Digest, and Stage 4A/4B Human-Confirmed Proposal Handoff)  
**LLM Runtime:** Unsloth Studio only (`http://192.168.1.160:8888`, no external provider fallback)  
**Default Production Posture:** **DISABLED BY DEFAULT** — all proactive execution, event hooks, daily digest generation, email delivery, and production runs default to `false`. **No autonomous ERP mutations ever.**

---

## 1. Architecture Overview & Non-Negotiable Safety Invariants

The Proactive AI Agent extends Jupiter AI from a reactive assistant into an **observational, read-only monitoring and preparation agent**. Every stage is bounded by strict fail-closed controls:

1. **Strictly Read-Only Monitors (Zero Autonomous Writes):**
   - Scheduled and event-driven monitors inspect domain state through bounded read queries and domain read services only (`spare_parts` low-stock thresholds, `client_invoices` / `supplier_invoices` overdue and due-soon settlements, and `inventories` physical-vs-theoretical variance discrepancies).
   - Monitors **never** write to operational ERP tables (`spare_parts`, `charges`, `inventories`, `client_invoices`, `supplier_invoices`, etc.). They only persist proactive metadata in dedicated tables (`ai_proactive_runs`, `ai_proactive_alerts`, `ai_proactive_alert_states`, `ai_proactive_reports`).

2. **Deduplication & Cooldown Anti-Spam:**
   - Each detected anomaly produces a deterministic fingerprint / deduplication key (monitor category + target entity/scope).
   - Re-detecting an active condition within `AI_PROACTIVE_COOLDOWN_MINUTES` (default `240` minutes) increments `occurrence_count` and refreshes `last_seen_at` on the existing alert rather than creating duplicate alert rows or flooding connected clients.
   - Event-driven triggers are additionally rate-limited by `AI_PROACTIVE_EVENT_THROTTLE_SECONDS` (default `120` seconds) so bursty domain updates coalesce safely.

3. **Permission Guard & Per-User Alert State Isolation:**
   - Access to proactive alerts, manual scans, daily reports, and proposal preparation enforces strict RBAC checks (`ai_prompt.view` plus module-level permissions matching [`routes/channels.php`](../routes/channels.php), e.g., `spare_parts.view`, `supplier_invoices.view`, `client_invoices.view`, `accounting.chef`, `inventory.view`, etc.).
   - Alert lifecycle actions (**read/unread**, **snooze 4h**, **dismiss**) are stored per-user in `ai_proactive_alert_states`, so one operator dismissing or reading an alert never hides it from other authorized operators.

4. **Private Channel WebSocket Isolation:**
   - Real-time alert notifications and scan/report updates broadcast strictly over **user-scoped private channels** (`App.Models.User.{id}`, authorized in [`routes/channels.php`](../routes/channels.php)) only to eligible, active users who hold the required permission for that alert's module.
   - Unauthorized users never receive alert payloads or summaries over public/shared channels.

5. **Daily Operations Digest & Prepared-Only Email Gate:**
   - Daily digests summarize read-only snapshots across stock/spare parts, invoices, charges, production, and shipping highlights, stored in `ai_proactive_reports` and exportable as **JSON**, **Markdown**, and **CSV**.
   - Optional Unsloth narrative enrichment (`AI_PROACTIVE_UNSLOTH_NARRATIVE_ENABLED`) is **disabled by default** and never alters underlying deterministic metrics.
   - Email dispatch is **disabled by default** (`AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED=false`). When disabled or when recipients are unconfigured, digests remain in `prepared` / `disabled` state only — **no outbound email is sent without explicit owner configuration**.

6. **Proposal Handoff into Stage 4A/4B Human Confirmation Flow:**
   - When an alert supports a remediation action (for example, a Spare Parts stock adjustment proposal under the Stage 4B Spare Parts Pilot), the agent may **stage a draft proposal** through [`AiMutationProposalService`](../app/Services/Ai/Mutations/AiMutationProposalService.php) and [`SparePartsProposalBuilder`](../app/Services/Ai/Mutations/SparePartsProposalBuilder.php).
   - Staged proposals enter the existing **Stage 4A–4C confirmation, RBAC (`AiMutationPermissionGuard`), optimistic concurrency, and domain-service execution (`AiMutationExecutionService`) pipeline**:
     - Execution requires **explicit human confirmation** in the UI (`POST /api/ai/mutations/proposals/{uuid}/confirm` + execute).
     - `AI_MUTATIONS_ENABLED=false`, `AI_MUTATIONS_EXECUTION_ALLOWED=false`, and the hardcoded `app()->environment('production')` check in [`AiMutationPermissionGuard::isExecutionGloballyAllowed()`](../app/Services/Ai/Mutations/AiMutationPermissionGuard.php) remain intact and enforced.
   - For modules outside the Stage 4B allowlist (`allowed_modules = ['spare_parts']`), alerts remain **advisory / non-executable** or link directly to the corresponding ERP module screen.

---

## 2. Kill Switches & Safe Production Rollout Posture

All proactive capabilities ship **OFF by default** in [`.env.example`](../.env.example). Even if individual feature toggles are turned on, the global kill switch and production gate fail closed.

### Environment Configuration Reference

| Variable | Default | Purpose & Safety Behavior |
|---|---|---|
| `AI_PROACTIVE_ENABLED` | `false` | **Master kill switch.** When `false`, scheduled runs, event hooks, and manual scans fail closed without executing monitors. |
| `AI_PROACTIVE_ALLOW_IN_PRODUCTION` | `false` | **Production gate.** When `APP_ENV=production` and this flag is `false`, proactive runs are blocked even if `AI_PROACTIVE_ENABLED=true`. |
| `AI_PROACTIVE_EVENT_DRIVEN_ENABLED` | `false` | Enables throttled event-driven monitor evaluations after domain changes. Keep `false` until scheduled runs are validated. |
| `AI_PROACTIVE_DAILY_REPORT_ENABLED` | `false` | Enables scheduled daily operations digest generation (`ai:proactive-daily-report`). |
| `AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED` | `false` | Controls outbound email delivery for daily digests. When `false`, email payloads are **prepared only** (never sent). |
| `AI_PROACTIVE_UNSLOTH_NARRATIVE_ENABLED` | `false` | Enables optional Unsloth Studio executive narrative synthesis for daily digests (falls back cleanly to deterministic summary if disabled or unreachable). |
| `AI_PROACTIVE_COOLDOWN_MINUTES` | `240` | Deduplication cooldown window (minutes) before re-alerting on the same active anomaly. |
| `AI_PROACTIVE_EVENT_THROTTLE_SECONDS` | `120` | Minimum interval (seconds) between event-driven monitor scans per trigger key. |
| `AI_PROACTIVE_DAILY_REPORT_TIME` | `07:30` | Scheduled daily digest generation time (`HH:MM`, server timezone). |
| `AI_PROACTIVE_RETENTION_DAYS` | `90` | Retention horizon (days) for pruning historical proactive runs, expired/dismissed alerts, and archived digests. |
| `AI_PROACTIVE_REPORT_RECIPIENTS` | *(empty)* | Comma-separated allowlist of recipient email addresses (required in addition to `AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED=true` before any mail is sent). |

### Staged Production Rollout Sequence
1. **Stage 0 (Initial Deploy — Default):** Keep all `AI_PROACTIVE_*` flags `false`. Run migrations and verify UI Alert Center renders cleanly with the disabled-by-default guardrail banner.
2. **Stage 1 (Staging / Controlled Read-Only Verification):** Enable `AI_PROACTIVE_ENABLED=true` in staging (non-production) and trigger `php artisan ai:proactive-monitor` manually to verify thresholds, deduplication, and RBAC filtering.
3. **Stage 2 (Production Scheduled Read-Only Only):** Explicitly set `AI_PROACTIVE_ENABLED=true` and `AI_PROACTIVE_ALLOW_IN_PRODUCTION=true` while keeping `AI_PROACTIVE_EVENT_DRIVEN_ENABLED=false`, `AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED=false`, `AI_MUTATIONS_ENABLED=false`, and `AI_MUTATIONS_EXECUTION_ALLOWED=false`.
4. **Stage 3 (Daily Digest & Optional Event Hooks):** Enable `AI_PROACTIVE_DAILY_REPORT_ENABLED=true` (verify exports first with email still `false`), then optionally enable `AI_PROACTIVE_EVENT_DRIVEN_ENABLED=true` under queue/DB load monitoring.

---

## 3. Console Commands & Scheduler Cadence

### Console Commands
- **`php artisan ai:proactive-monitor`**
  - Runs the read-only proactive monitor suite (spare parts low stock, overdue/due-soon client & supplier invoices, inventory discrepancies).
  - Respects `AI_PROACTIVE_ENABLED` and `AI_PROACTIVE_ALLOW_IN_PRODUCTION` (fails closed / exits cleanly as skipped when disabled).
  - Supports bounded query limits, deduplication cooldowns, and logs an execution record to `ai_proactive_runs`.
- **`php artisan ai:proactive-daily-report`**
  - Generates the read-only Daily Operations Digest across stock, invoices, charges, production, and shipping highlights, persisting the report in `ai_proactive_reports`.
  - Respects `AI_PROACTIVE_DAILY_REPORT_ENABLED` and keeps email in **prepared-only** mode unless `AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED=true` and `AI_PROACTIVE_REPORT_RECIPIENTS` is populated.

### Scheduler & Queue Requirements ([`routes/console.php`](../routes/console.php))
- Ensure the host scheduler invokes `php artisan schedule:run` every minute (Linux cron or Windows Task Scheduler):
  ```cron
  * * * * * cd /var/www/jupiter && php artisan schedule:run >> /dev/null 2>&1
  ```
- Verify registered proactive schedules alongside existing jobs (`ai:evaluate-triggers`, `ai:prune-attachments`, `ai:prune-mutation-exports`) via:
  ```bash
  php artisan schedule:list
  ```
- If proactive jobs are dispatched asynchronously onto a database/Redis queue, keep a supervised queue worker running (see [`docs/AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md`](./AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md) Section 6 for Supervisor / NSSM worker configuration) and verify `php artisan queue:failed` remains empty.

---

## 4. Auditability & Telemetry Tables

Every proactive scan, alert lifecycle change, report generation, and downstream mutation proposal is auditable:

| Table | Purpose | Key Audited Fields |
|---|---|---|
| `ai_proactive_runs` | Execution ledger for every scheduled, event-driven, or manual scan | Trigger source (`scheduled` / `event` / `manual`), actor/initiator, run status (`completed` / `skipped` / `failed`), `detected_count`, `created_count`, `deduplicated_count`, duration/timestamps, error summary |
| `ai_proactive_alerts` | Canonical deduplicated anomaly records | Category (`spare_parts`, `invoices`, `inventory`), severity (`critical`, `warning`, `info`), deduplication key/fingerprint, required permission scope, data snapshot JSON, `occurrence_count`, `first_seen_at`, `last_seen_at`, `cooldown_until` |
| `ai_proactive_alert_states` | Per-user alert interaction state (isolated per operator) | `alert_id`, `user_id`, `read_at`, `dismissed_at`, `snoozed_until` |
| `ai_proactive_reports` | Stored daily operations digests | Report date/period, metrics JSON, deterministic/Unsloth summary, email status (`disabled` / `prepared` / `sent`), creator/trigger metadata |
| `audit_logs` | Application-level security & user action audit trail | User-initiated proactive actions (manual scan triggers, alert read/dismiss/snooze, report generation/exports) |
| `ai_mutation_audit_logs` | Tamper-evident hash-chained mutation audit log (Stage 4B/4C) | Any mutation proposal staged from a proactive alert, confirmation events, and domain-service execution outcomes (`php artisan ai:verify-mutation-audit`) |

---

## 5. Rollback & Incident Response Checklist

If a proactive monitor causes unexpected DB load, noisy alerts, or unexpected UI/WebSocket behavior, execute the following emergency stop procedure (Target MTTR < 60 seconds):

1. **Engage Immediate Kill Switches in `.env`:**
   ```dotenv
   AI_PROACTIVE_ENABLED=false
   AI_PROACTIVE_ALLOW_IN_PRODUCTION=false
   AI_PROACTIVE_EVENT_DRIVEN_ENABLED=false
   AI_PROACTIVE_DAILY_REPORT_ENABLED=false
   AI_PROACTIVE_DAILY_REPORT_EMAIL_ENABLED=false
   ```
2. **Flush Config Cache & Restart Workers:**
   ```bash
   php artisan config:cache
   php artisan queue:restart
   ```
   *(If config caching is not used in that environment, run `php artisan optimize:clear` followed by `php artisan queue:restart`.)*
3. **Verify Autonomous Mutations Remain Locked:**
   Confirm `AI_MUTATIONS_ENABLED=false` and `AI_MUTATIONS_EXECUTION_ALLOWED=false` in `.env`, and verify `GET /api/ai/mutations/status` reports mutations disabled.
4. **Inspect Logs & Audit State:**
   - Review recent rows in `ai_proactive_runs` for error messages, high run counts, or slow monitors.
   - Check `storage/logs/laravel.log` and `php artisan queue:failed` for failed or timed-out jobs.
   - If a staged mutation proposal was created from an alert and should not proceed, cancel it immediately in the UI or via `POST /api/ai/mutations/proposals/{uuid}/cancel` and run `php artisan ai:verify-mutation-audit --json`.
5. **Triage & Clean Rollback:**
   - Increase `AI_PROACTIVE_COOLDOWN_MINUTES` / `AI_PROACTIVE_EVENT_THROTTLE_SECONDS` or disable only the noisy sub-feature (`AI_PROACTIVE_EVENT_DRIVEN_ENABLED=false`) before re-enabling.
   - Because monitors never modify operational ERP tables, **no operational data rollback is required** after disabling proactive monitoring.
