---
name: sanctum-login-design
description: Design, engineer, and audit enterprise SaaS/ERP authentication, Laravel Sanctum login, forgot-password recovery with live Support Contact Cards, password reset flows, encrypted dynamic SMTP mail configuration, Super Admin account recovery centers, and client-safe responsive HTML transactional emails in Vue 3 + Vuetify 3. Use whenever building, redesigning, securing, or verifying login screens, password recovery pages, SMTP mail settings, admin resend workflows, or transactional auth email templates.
---

# Sanctum Login, Account Recovery & Transactional Email Engineering Guide

This skill codifies the permanent security, UX, visual design, transactional email, and QA standards for enterprise authentication and account recovery in **BluePrintFish / Jupiter ERP** (**Laravel 12 + Sanctum 4 + Symfony Mailer + Reverb WebSockets** on the backend; **Vue 3 + Vuetify 3 + Pinia + vue-i18n + Vuelidate** on the frontend).

It harmonizes directly with:
- **`CLAUDE.md`** — mandatory exact hex module palette and UI consistency rules.
- **`vue-vuetify-design`** — native Vuetify 3 components, deliberate Light/Dark themes, and strict EN/FR/ES parity.
- **`emil-design-eng`** — disciplined, high-craft, interruptible motion and invisible UX polish.
- **`vue-skeleton-loader`** — zero-CLS structural skeleton loading states.
- **`AddCharge` design language** — rounded outlined inputs and Rule 5 `<!-- Summary Snackbar -->` with countdown progress bar and WebSocket sync.

---

## 1. Visual & Brand Direction (Harmonized with `CLAUDE.md` & Vuetify Theme)

Authentication is the front door of the ERP. It must communicate **industrial authority, clarity, and trustworthiness** without decorative bloat or hardcoded shortcuts.

### Color System & Module Accent Discipline
Never use generic Vuetify named colors (`info`, `blue`, `teal`, `purple`) where an exact module hex applies. Always use explicit hex colors from `CLAUDE.md` alongside the Vuetify theme surface tokens (`resources/js/plugins/vuetify.js`):

| Surface / Context | Hex / Token | Usage |
|---|---|---|
| **Auth Showcase Gradient** | `linear-gradient(135deg, #0D47A1 0%, #1565C0 48%, #00838F 100%)` | Left visual brand pane on Login / Forgot / Reset screens & HTML email hero header |
| **Auth Primary Accent** | `#1565C0` (light) / `#42A5F5` (dark text/links where higher contrast is needed) | Auth inputs, primary Sign In / Update Password / Send Link buttons, field icons, status badges |
| **Company Settings Accent** | `#546E7A` (gradient `#37474F → #546E7A → #78909C`) | Support Contact configuration fields, buttons, Summary Snackbar progress bar |
| **User & Role Management Accent** | `#AD1457` (paired with `#1565C0` for mail/recovery actions) | Super Admin Mail & Recovery tab, SMTP inputs, Summary Snackbar progress bar |
| **WhatsApp Support CTA** | `#25D366` (dark hover `#1EBE5D`, high-contrast `#FFFFFF` or `#062814` text checked ≥ 4.5:1) | Primary human-escalation WhatsApp action in Support Contact Card & email footer |
| **Light Theme Surfaces** | Background `#F8FAFC`, Surface `#FFFFFF`, Subtle Surface `#F1F5F9`, Border `rgba(15,23,42,0.08)` | Clean daytime workstation readability |
| **Dark Theme Surfaces** | Background `#0B0F19`, Surface `#131B2E`, Elevated `#1A243D`, Border `rgba(255,255,255,0.10)` | Never pure `#000000` or pure `#FFFFFF`; elevated cards are lighter than canvas |
| **Semantic Exceptions** | `error` (`#DC2626` / `#EF5350`), `success` (`#059669` / `#10B981`), `warning` (`#D97706` / `#F59E0B`) | Validation alerts, Caps Lock chip, post-reset success banner, strength meter states |

### Contrast & Legibility Rules
- **WCAG AA minimum**: ≥ **4.5:1** for body text, placeholders/labels, and button copy; ≥ **3:1** for large headings, icons, and input borders in **both Light and Dark modes**.
- **Never style labels or paragraphs in ALL CAPS** (except tiny 10–11px telemetry badges/acronyms like `EN`, `FR`, `ES`, `SMTP`, `HACCP`). Sentence case maximizes word-shape legibility under stress.
- **No hardcoded UI strings**: Every title, tagline, badge, tooltip, validation message, countdown, dialog, and WhatsApp prefill message must come from all 6 locale files.

---

## 2. Backend Security Architecture (Laravel 12 + Sanctum 4)

### 2.1 Login & Token Hygiene (`POST /api/login`, `POST /api/logout`)
1. **Strict HTTP Status Codes**:
   - `201 Created`: Valid credentials + active account (`user`, `token`, bootstrap data).
   - `401 Unauthorized`: Invalid email or password (`{ "message": "email or password not correct" }`). **NEVER return HTTP `200` on failed authentication.**
   - `403 Forbidden`: Valid credentials for a deactivated user (`is_active === false`) returning `{ "message": "account_disabled", "disabled": true }`.
   - `429 Too Many Requests`: Rate limit exceeded, returning `{ "message": "...", "retry_after": <seconds> }`.
2. **Composite Brute-Force Rate Limiting**:
   - Key rate limiters by **normalized lowercase email + client IP** (`Str::lower($email) . '|' . $request->ip()`), plus a broader IP-only ceiling so distributed credential-stuffing against one user AND single-IP spraying across many users are both blocked.
   - Standard login limit: **5 failed attempts / 60 seconds**; clear the throttle bucket immediately on successful login (`RateLimiter::clear($key)`).
   - Standard forgot-password limit: **5 requests / 60 seconds** per email+IP (and IP ceiling) to prevent email bombing and SMTP quota exhaustion.
3. **Zero Demo-Credential Backdoors**:
   - Never expose unauthenticated shortcut login routes, simulated RFID/badge logins, or hardcoded default emails/passwords (`test@test.com` / `password`) in application source code or production APIs.
4. **Sanctum Token Lifespan & Clean Logout**:
   - Configure explicit token expiration in `config/sanctum.php` where policy requires bounded sessions.
   - On `POST /api/logout`, revoke the user's Sanctum token(s). On the frontend, `localStorage.removeItem('token')` and `delete axios.defaults.headers.common['Authorization']` — **never** write `'null'` or `'undefined'` to `localStorage`.

### 2.2 OWASP-Aligned Password Reset Lifecycle
Follow the OWASP Forgot Password Cheat Sheet and NIST SP 800-63B strictly:

1. **Cryptographic Single-Use Expiring Tokens (`password_reset_tokens`)**:
   - Generate a 64-character CSPRNG token (`Str::random(64)`).
   - Store **only** `Hash::make($plainToken)` alongside `email` and `created_at = now()` (upsert per email so issuing a new link invalidates any prior unused token).
   - Enforce server-side TTL from `mail_settings.reset_expire_minutes` (validated `5..1440`, default `60` minutes).
2. **Canonical Reset Link Origin & Host-Header Safety (`buildResetUrl`)**:
   - Resolve the reset link base URL deterministically in priority order: (1) explicit Super Admin override `mail_settings.app_base_url`, (2) `config('app.url')` when non-empty and **not** `localhost` / `127.0.0.1`, (3) live `request()->getSchemeAndHttpHost()` only when `.env` still has a localhost default (e.g., Windows XAMPP vhost `https://villamar.jupiter.local`), (4) fallback `config('app.url')`. In production, always set `APP_URL` or `mail_settings.app_base_url` explicitly so incoming `Host` / `X-Forwarded-Host` headers can never inject untrusted domains:
     ```php
     $resetUrl = rtrim($baseUrl, '/')
         . '/auth/reset-password?token=' . urlencode($plainToken)
         . '&email=' . urlencode($user->email);
     ```
3. **Three Dedicated Public Recovery Endpoints (exempt from `auth:sanctum`)**:
   - `POST /api/auth/forgot-password` (`email`, optional `locale` in `en|fr|es`):
     - Rate-limited (`5/min`).
     - Must not enumerate whether an account exists in user-facing copy (generic reassurance when account is missing; when SMTP itself is misconfigured/failing, fail gracefully without leaking SMTP credentials and guide the user to the Support Contact Card).
     - Dispatches recovery email via `DynamicMailService` with `channel = 'self_request'` only for existing, active (`is_active = true`) users.
   - `POST /api/auth/reset-password/validate` (`email`, `token`):
     - Verifies row exists, `Hash::check($token, $record->token)` matches, and token is within `reset_expire_minutes`.
     - Returns `{ valid: bool, reason: 'invalid'|'expired'|null, user_name: ?string, expires_in_minutes: ?int }` so the UI can immediately display an actionable expired/invalid state before the user types a new password.
   - `POST /api/auth/reset-password` (`email`, `token`, `password` `min:8|max:128|confirmed`, `password_confirmation`):
     - Re-validates token hash & TTL atomically (never trust a prior `/validate` call).
     - Updates `$user->password = Hash::make($password)` and rotates `$user->setRememberToken(Str::random(60))`.
     - **CRITICAL — Immediate Session/Token Revocation**: Calls `$user->tokens()->delete()` to terminate every active Sanctum token across all devices immediately.
     - Deletes the consumed row from `password_reset_tokens` (strict single-use).
     - Marks `used_at = now()` on the latest matching `password_reset_logs` record.
4. **Password Policy (NIST SP 800-63B Balanced with Enterprise Guidance)**:
   - Minimum **8 characters**; allow long passphrases up to **64–128 characters** and full Unicode/spaces.
   - Never restrict pasting into password inputs and never use low-entropy "secret questions".

### 2.3 Encrypted Database Mail Config & Dynamic Mailer (`MailSetting` + `DynamicMailService`)
1. **Encryption at Rest & Zero Serialization Leaks**:
   - Store both `mail_settings.password` and `mail_settings.api_key` in `TEXT` columns encrypted via Laravel's `'encrypted'` Eloquent cast (`Crypt::encryptString` in migrations/seeders).
   - Declare `protected $hidden = ['password', 'api_key'];` on `MailSetting` and serialize via an explicit `toSafeArray()` exposing `has_password` and `has_api_key` booleans (plus `mailer`, `webhook_url`, `app_base_url`) — **never** return plaintext or ciphertext secrets in any JSON response.
   - On `PUT /api/admin/mail-settings`, **preserve the stored `password` and `api_key`** whenever the incoming field is empty/null; only re-encrypt and overwrite when a non-empty replacement value is submitted.
   - **Zero Leak Invariant**: Public endpoints (`GET /api/public/company-logos`, `GET /api/public/company-branding`), `CompanySettingController`, and `AuthController::getData()` must return ONLY safe public branding & support contact fields (`logo_*`, `company_name`, `company_city`, `support_contact_name`, `support_phone`, `support_whatsapp`, `support_email`) — never SMTP credentials, fiscal/ICE/RIB banking secrets, or private keys.
2. **Dynamic Runtime Symfony/Laravel Transport**:
   - Build or configure a dedicated runtime mailer (`dynamic_smtp`) from the active `MailSetting` record without mutating global `.env` files:
     ```php
     config([
         'mail.mailers.dynamic_smtp' => [
             'transport'  => 'smtp',
             'host'       => $setting->host,
             'port'       => (int) $setting->port,
             'encryption' => $setting->encryption ?: null, // 'tls' for 587 STARTTLS, 'ssl' for 465 implicit TLS
             'username'   => $setting->username,
             'password'   => $setting->password, // auto-decrypted via 'encrypted' cast
             'timeout'    => 15,
         ],
     ]);
     Mail::purge('dynamic_smtp');
     ```
   - **Testability (`Mail::fake()`)**: Detect `Mail::getFacadeRoot() instanceof \Illuminate\Support\Testing\Fakes\MailFake` inside `DynamicMailService` and dispatch through the default `Mail::to(...)` facade during tests so `Mail::assertSent(PasswordResetMail::class)` and `Mail::assertSent(TestSmtpMail::class)` work reliably without live network calls.
   - **Gmail SMTP Requirements & Diagnostics**:
     - Port `587` + `encryption: 'tls'` triggers **STARTTLS**; port `465` + `encryption: 'ssl'` triggers implicit TLS.
     - Keep `from_address` aligned with the authenticated Gmail username (or verified alias) so Gmail does not rewrite or reject the sender header.
     - Wrap `send()` in `try/catch (\Throwable $e)` and inspect error messages for `535`, `Username and Password not accepted`, `BadCredentials`, or `Application-specific password` to return a structured `gmail_app_password_hint` guiding Super Admins to enable Google 2-Step Verification and generate a 16-character App Password.

### 2.4 Super Admin Account Recovery Center, Audit Logging & Real-Time Broadcast
1. **Strict Authorization Guard**:
   - Every `/api/admin/mail-settings*` (including `POST /api/admin/mail-settings/diagnose`), `/api/admin/users/{user}/send-password-reset`, and `/api/admin/users/{user}/generate-reset-link` endpoint MUST sit inside `auth:sanctum` AND explicitly enforce:
     ```php
     if (! ($request->user()?->role?->is_super_admin === true)) {
         return response()->json(['message' => 'Forbidden. Super Admin access required.'], 403);
     }
     ```
2. **Comprehensive Audit Table (`password_reset_logs`)**:
   - Track every recovery attempt (`self_request`, `admin_resend`, and `admin_manual_link`): `user_id`, `email`, `initiated_by` (admin user ID or null), `channel`, `status` (`sent` | `failed`), `error_message` (sanitized — strip credentials!), `locale` (`en` | `fr` | `es`), `expires_at`, `used_at`, `ip_address`, `created_at`.
   - Always persist a log row even when mail delivery fails (`status = 'failed'`), returning HTTP `422` to the admin with structured diagnostic flags (`smtp_port_blocked`, `gmail_app_password_hint`) while preserving audit traceability.
   - Guard admin resend and manual link generation against deactivated users (`!$user->is_active` → `422`).
3. **Real-Time WebSocket Sync (`BroadcastsModelChanges`)**:
   - Broadcast `MailSetting`, `PasswordResetLog`, and `CompanySetting` mutations via `BroadcastsModelChanges` using **sanitized safe arrays only** (never raw model attributes containing encrypted/decrypted `password` or `api_key`!) and keeping wire payloads compact (< 8.5 KB Reverb frame limit).

### 2.5 Outbound Mail Diagnostics, Multi-Transport HTTPS (Port 443) & Manual Link Fallback

On-premise ERP workstations (e.g., Windows XAMPP behind corporate/ISP routers) frequently encounter outbound raw-SMTP egress filtering while standard HTTPS `443` remains open. Engineer mail transport resilience as a first-class requirement:

#### 1. Diagnosing SMTP Failure Modes Accurately
Never treat every mail failure as a bad password. Classify exceptions explicitly in `DynamicMailService::diagnoseSmtpException()` and expose live probes via `POST /api/admin/mail-settings/diagnose`:

| Symptom / Signature | Root Cause | Backend Flag & Remediation |
|---|---|---|
| `WSAETIMEDOUT 10060`, `Connection could not be established`, `Connection timed out`, `Connection refused` on ports `587` / `465` / `2525` while `443` succeeds | **Network / Router / ISP Firewall Blocking Outbound SMTP** | Return `smtp_port_blocked: true`. Surface a firewall-blocked banner offering 1-click switch to **Gmail HTTPS Bridge (443)** (or Brevo / Resend HTTPS API) and immediate **Generate Manual Recovery Link**. |
| `[10051]` / `WSAENETUNREACH` / `Network is unreachable` on Windows PHP | **IPv6 Resolution Timeout on IPv4-Only LAN** (`AAAA` tried before `A`) | Resolve IPv4 first with `gethostbyname($host)` while preserving TLS SNI via `stream.ssl.peer_name => $originalHost` (and `cafile` pointing to `curl-ca-bundle.crt` when present). Cap SMTP `timeout => 8` and attempt a single fast fallback from `smtp.gmail.com:587` (`tls`) to `smtp.gmail.com:465` (`ssl`) on socket timeout. |
| `535`, `535-5.7.8`, `Username and Password not accepted`, `BadCredentials`, `Application-specific password` | **Gmail Auth Rejection** (TCP/TLS succeeded; normal password used or 2FA off) | Return `gmail_app_password_hint: true`. Guide Super Admin to enable Google 2-Step Verification, create a 16-character App Password, and align `from_address` with the Gmail account. |

- **Live Connectivity Probes (`POST /api/admin/mail-settings/diagnose`)**: Execute fast 2.5s socket probes for DNS `A`/`AAAA` (`smtp.gmail.com`), configured `host:port`, `smtp.gmail.com:587` (IPv4 TCP), `smtp.gmail.com:465` (IPv4 SSL), `script.google.com:443`, `api.brevo.com:443`, and `api.resend.com:443`. Return `{ checks: [{ key, label, ok, latency_ms, detail }], smtp_reachable, https_reachable, recommended_mailer, summary }` so admins see instantly when `!smtp_reachable && https_reachable`.

#### 2. Multi-Transport HTTPS Port `443` Architecture (`mail_settings.mailer`)
Support five transports inside `DynamicMailService::sendMailable()` — `smtp`, `google_script`, `brevo`, `resend`, and `log` — keeping `Mail::fake()` working in unit/feature tests and using Laravel's `Http::timeout(15)` client so HTTPS transports are cleanly testable with `Http::fake()`:
- **`google_script` (Gmail HTTPS Bridge — Port `443`)**: Validates `webhook_url` (`https://script.google.com/macros/s/.../exec`), renders HTML + plain text + subject from the Mailable, and POSTs JSON `{ secret, to, subject, html, text, from_name, reply_to }` via `Http::timeout(15)->acceptJson()->post(...)` (following Google's `302` redirect to `script.googleusercontent.com`). The deployed Apps Script `doPost(e)` verifies `data.secret === SECRET` and calls `GmailApp.sendEmail(data.to, data.subject, data.text || '', { htmlBody: data.html, name: data.from_name, replyTo: data.reply_to })`, delivering natively from Gmail over Port `443`.
- **`brevo` (Brevo HTTPS API — Port `443`)**: Authenticates with encrypted `api_key` via the `api-key` header and POSTs `{ sender: { name, email }, to: [{ email }], subject, htmlContent, textContent }` to `https://api.brevo.com/v3/smtp/email`.
- **`resend` (Resend HTTPS API — Port `443`)**: Authenticates with `Authorization: Bearer <api_key>` and POSTs `{ from: "Name <email>", to: [$recipientEmail], subject, html, text }` to `https://api.resend.com/emails`.
- **IPv4-First SMTP with TLS SNI (`mailer === 'smtp'`)**: When connecting to a domain hostname, resolve IPv4 first (`gethostbyname($host)`) so Windows never stalls on unreachable IPv6 `[10051]`, and always pass `'stream' => ['ssl' => ['peer_name' => $originalHost]]` so TLS certificate verification validates against the domain name rather than the IPv4 literal.

#### 3. Non-Localhost `APP_URL` Resolution for Reset Links
Local `.env` defaults (`APP_URL=http://localhost`) silently break password reset links on HTTPS LAN vhosts (`https://villamar.jupiter.local`). Always centralize URL construction in `DynamicMailService::buildResetUrl()` with explicit fallback order:
1. `mail_settings.app_base_url` (when configured by Super Admin).
2. `config('app.url')` when non-empty and not `localhost` / `127.0.0.1`.
3. Live `request()->getSchemeAndHttpHost()` during an HTTP request (prevents `http://localhost` links in local HTTPS setups).
4. Final fallback `config('app.url')`.

#### 4. Super Admin Manual Recovery Link (`admin_manual_link`) Copy / WhatsApp Fallback
Guarantee zero-downtime account recovery even if every external mail provider is offline:
- **`POST /api/admin/users/{user}/generate-reset-link`** (`{ locale }`, strict `is_super_admin` `403` guard, active user check): Generates a 64-char CSPRNG token, upserts `Hash::make($plainToken)` into `password_reset_tokens` (invalidating any prior unused token), builds the link via `buildResetUrl()`, logs a `PasswordResetLog` entry with `channel = 'admin_manual_link'` and `status = 'sent'`, broadcasts via `BroadcastsModelChanges`, and returns `{ success: true, reset_url, expires_at, expire_minutes, whatsapp_text, log, message }`.
- In the Super Admin UI (`MailRecoveryPanel.vue` and `UserRoleManagement/index.vue`), present a modal displaying the target user, single-use expiry chip (`{minutes}`), read-only copyable URL, **1-click Copy Link**, **Share via WhatsApp** (`https://wa.me/?text=<encoded whatsapp_text>`), and a Rule 5 `<!-- Summary Snackbar -->`.

---

## 3. Frontend UX Architecture (Vue 3 + Vuetify 3)

### 3.1 Split-Screen Auth Shell (`Layout.vue`)
1. **Cohesive Slot-Based Shell**:
   - Build `Layout.vue` once with a `<slot>` (defaulting to `<LoginForm :branding="branding" />`) so Login, Forgot Password, and `ResetPassword.vue` share the exact same shell, responsive breakpoints, utility bar, and branding fetch without duplicating CSS.
2. **Intentional Split-Screen Proportions**:
   - Desktop (`md="6" lg="7"` visual pane + `md="6" lg="5"` form pane) inside a centered glass/surface master card (`rounded-xl` / `rounded-3xl`).
   - Mobile/Tablet (`< 960px`): collapse cleanly into a single column prioritizing the **authentication form above the fold** (hide or compact the visual showcase on `< 600px` so mobile operators reach Email/Password without scrolling). Zero horizontal overflow at `360px`, `768px`, and `1280px`.
3. **Guest-Accessible Floating Utility Bar (Top-Right)**:
   - Provide an **EN / FR / ES language switcher** and a **Light / Dark theme toggle** directly on unauthenticated auth pages.
   - Synchronize language switches across all 3 layers (matching `SystemBar.vue`):
     ```js
     localStorage.setItem('language', langItem.code);
     this.$vuetify.locale.current = langItem.code;
     this.$i18n.locale = langItem.code;
     this.main.lang = langItem;
     ```
   - Trigger theme switches via `main.toggleTheme()` (which applies `.theme-switching` across two animation frames, syncs Vuetify via `$vuetify.theme.change(theme)`, and persists `localStorage('theme')`).
4. **Live Public Branding**:
   - Fetch `GET /api/public/company-logos` once on mount to display the real company logo (with loading placeholder and graceful fallback to `/images/white-jupiter-logo.png`), `company_name`, `company_city`, and live Support Contact fields.
   - Keep left-pane enterprise context crisp and 100% localized: plant identity + app version chip, operational status indicator, 3 concise feature cards, localized tagline, and industrial badges (`login_badge_chambers`, `login_badge_tunnels`, `login_badge_haccp`).

### 3.2 Login Form (`Form.vue`)
1. **Input Styling (`AddCharge` Design Language)**:
   - Every guest auth input follows `AddCharge`'s rounded outlined signature with comfortable touch targets:
     ```html
     <v-text-field
       v-model="auth.model.email"
       name="email"
       type="email"
       autocomplete="username"
       density="comfortable"
       variant="outlined"
       rounded="xl"
       color="#1565C0"
       prepend-inner-icon="mdi-account-circle-outline"
       hide-details="auto"
     />
     ```
   - Pair each field with a crisp external micro-label (`text-caption font-weight-bold text-medium-emphasis` + 14px `#1565C0` icon) above the input so labels stay readable even when browsers apply autofill backgrounds.
2. **Autofill, Password Managers & Keyboard Ergonomics**:
   - Use exact HTML `autocomplete` tokens: `autocomplete="username"` (or `"email"`) for identifier, `autocomplete="current-password"` for login password, `autocomplete="new-password"` for new/confirm password fields.
   - **NEVER block paste** on any credential or token field.
   - Support native `Enter` key submission via `<v-form @submit.prevent="submit">` and logical `Tab` order from Email → Password → Visibility Toggle → Remember Email → Forgot Password → Submit.
   - Provide **Show/Hide Password** (`append-inner-icon` toggling `mdi-eye-outline` / `mdi-eye-off-outline`) and **real-time Caps Lock detection**:
     ```js
     checkCapsLock(event) {
       if (event && typeof event.getModifierState === 'function') {
         this.isCapsLockOn = event.getModifierState('CapsLock');
       }
     }
     ```
     Attach to both `@keydown` and `@keyup` on every password input, rendering a compact `color="warning"` chip (`mdi-apple-keyboard-caps`) beside the password label when active.
3. **Inline Feedback & Error States (Accessible)**:
   - Render post-reset confirmation banner (`v-alert type="success" variant="tonal" rounded="xl"`) when `$route.query.reset === 'success'`, pre-filling `$route.query.email`.
   - Render inline `v-alert` (`role="alert"`, `aria-live="polite"`) for `401` invalid credentials, `403` disabled account, and `429` rate limiting.
   - On `429`, run a live 1-second countdown timer using `retry_after`, showing `$t('login_rate_limited', { seconds })` and disabling the Sign In button until `seconds === 0` (always clean up `clearInterval` in `beforeUnmount`).
   - Do **not** wipe the user's email field on a failed password attempt.
   - **Zero Fake Backdoors**: Never include demo-credential auto-fill buttons, hidden click tricks, or simulated badge login tabs.

### 3.3 Forgot Password & Company Support Contact Card
Many plant/warehouse operators do not have active inbox access during a shift, while office staff prefer instant self-service email links. Serve **both** cleanly inside the auth card via an animated view toggle (no jarring page reload):

1. **Primary Human-Escalation Block — Company Support Contact Card**:
   - Hydrated dynamically from `branding` (`support_contact_name`, `support_phone`, `support_whatsapp`, `support_email`) with safe fallback defaults when blank.
   - **WhatsApp Direct CTA**:
     - Strip all non-digit characters from `support_whatsapp` (`phone.replace(/[^\d]/g, '')`) to form `https://wa.me/<digits>?text=<encodeURIComponent($t('whatsapp_help_prefill'))>`.
     - Open safely with `target="_blank" rel="noopener noreferrer"`, styled in `#25D366` with `mdi-whatsapp`.
   - **Call Support CTA**:
     - Clean `href="tel:<sanitized_phone_with_plus>"`, `#1565C0` tonal/outlined button with `mdi-phone-outline`.
   - **One-Click Copy Phone**:
     - Copies display phone number via `navigator.clipboard.writeText()` (with textarea fallback for non-HTTPS LAN origins) and swaps icon/label to green checkmark + `$t('phone_copied')` for 2.5 seconds.
2. **Self-Service Recovery Email Form (Below Support Card)**:
   - Visual divider (`$t('or_request_reset_email')`) followed by pre-filled email `v-text-field` (`AddCharge` style) and **Send Recovery Link** button calling `auth.forget_password(email, currentLang)`.
   - **Success State**: Shows crisp non-enumerating confirmation card (`recovery_email_sent_title` + `recovery_email_sent_desc`).
   - **SMTP Unavailable Fallback**: If `mail_sent === false`, display a calm warning (`recovery_email_smtp_fallback`) pointing the user directly back up to the Support Contact Card (WhatsApp / Call) — never expose raw stack traces or SMTP credentials.

### 3.4 Reset Password Page (`ResetPassword.vue`) & Router Guard Hygiene
1. **Critical Router Guard Rule (`resources/js/router/routes.js`)**:
   - Place the guest-only redirect (`if (useAuth().is_auth) next({ name: 'index' })`) **ONLY on the `login` child route**, NOT on the parent `/auth` route!
   - Register `/auth/reset-password` (`name: 'reset_password'`) AND a top-level alias/redirect `/reset-password` → `{ name: 'reset_password', query: to.query }` so email links always work even if a stale or different user session is currently open in the browser.
2. **Four Explicit UI States**:
   - **State 1 — Validating Link**: Structural `v-skeleton-loader` matching the reset form geometry (avatar/title bone + 2 rounded input bones + button bone, zero CLS).
   - **State 2 — Invalid / Expired Link**: Distinct icon + localized title (`reset_link_expired_title` vs `reset_link_invalid_title`), calm explanation, embedded **Support Contact Card** (WhatsApp, Call, Copy), and **Back to Sign In** button.
   - **State 3 — Valid Reset Form**:
     - Read-only target email chip (`mdi-email-check-outline`) confirming which account is being updated.
     - **New Password** + **Confirm New Password** (`AddCharge` rounded-xl outlined, `autocomplete="new-password"`, visibility toggles, Caps Lock warning).
     - **4-Segment Password Strength Meter**: visual 4-bar meter (`Weak` / `Fair` / `Good` / `Strong` in error / warning / info-blue / success) paired with an explicit localized text badge (never rely on color alone). Score rewards length (`≥ 8`, `≥ 12`) AND character variety (uppercase, lowercase, number/symbol).
     - **Live 5-Item Requirement Checklist**: `req_min_8_chars`, `req_uppercase`, `req_lowercase`, `req_number_or_symbol`, `req_passwords_match` — each row transitions smoothly from neutral circle to green `mdi-check-circle` as satisfied. (**Important**: never put an unescaped `@` inside `req_number_or_symbol` or any `vue-i18n` v9+ translation string — e.g., use `(0-9, !#$%&*)` instead of `(!@#$)` — see Section 6.)
   - **State 4 — Success Confirmation**:
     - Calls `auth.clearLocalAuth()` so any old workstation token is wiped immediately.
     - Displays `password_reset_success_title` / `password_reset_success_desc` and **Proceed to Login** button navigating to `/auth/login?reset=success&email=...`.

### 3.5 Admin & Company Settings UI + Rule 5 Summary Snackbar
1. **Company Settings Support Section (`CompanySettings/index.vue`)**:
   - Styled with Company Settings `#546E7A` accent and `AddCharge` admin input style (`variant="outlined" density="compact" rounded="lg" color="#546E7A"`).
   - Fields: `support_contact_name`, `support_phone`, `support_whatsapp`, `support_email`, accompanied by a **Live Support Contact Preview Card** showing the exact WhatsApp & Call badges operators will see on Forgot Password.
   - Cached in `CompanySettings.js` Pinia store and kept live via WebSocket `'model-changed'` listeners.
2. **Super Admin Mail & Account Recovery Center (`MailRecoveryPanel.vue` inside `UserRoleManagement/index.vue`)**:
   - Strictly gated on `auth.isSuperAdmin` (both tab visibility and Users table quick-action `mdi-email-fast-outline` button, disabled when `!item.is_active`).
   - Uses `#AD1457` (URM) and `#1565C0` (Mail/Recovery) accents with `variant="outlined" density="compact" rounded`.
   - **SMTP Server Card**: Host, Port, Encryption (`tls` / `ssl` / `none`), Username, Password (shows green `mail_password_stored_badge` when `has_password === true`; placeholder clarifies leaving blank preserves stored password), From Address, From Name, Token Expiry Minutes (`5–1440`), Active toggle, Gmail App Password guidance alert, **Save**, **Test SMTP** (with recipient email + inline diagnostic banner), and **Preview Email Template** dialog (`EN` / `FR` / `ES` switcher rendering `<iframe :srcdoc="previewHtml" sandbox="allow-same-origin" />` so email styles stay completely isolated from app CSS).
   - **Account Recovery & Resend Card**: Searchable active/inactive user list with role chip, last dispatch status chip (`Sent` / `Used` / `Failed` / `Never`), email language picker (`EN`/`FR`/`ES`), confirmation dialog (`{name}`, `{email}`), and one-click Send / Resend action.
   - **Recovery Dispatch History Table**: Real-time table of `password_reset_logs` (recipient, initiator, channel badge, status badge, locale, timestamp, error detail tooltip), automatically refreshing when `mitt` emits `'model-changed'` for `MailSetting` or `PasswordResetLog`.
3. **Mandatory Rule 5 `<!-- Summary Snackbar -->` Pattern**:
   - Every admin CRUD/dispatch operation (Save Support Settings, Save SMTP Settings, Send Test Email, Send/Resend Recovery Email) MUST trigger an `AddCharge`-style Summary Snackbar:
     ```html
     <!-- Summary Snackbar -->
     <v-snackbar
       v-model="summarySnackbar.show"
       :timeout="8000"
       location="top right"
       color="surface"
       rounded="lg"
       elevation="12"
       min-width="340"
       max-width="420"
       @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }"
     >
       <v-progress-linear :model-value="snackbarProgress" color="#AD1457" height="3" class="mb-2" rounded />
       <div class="d-flex align-center mb-2">
         <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
           {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
         </v-icon>
         <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
       </div>
       <v-divider class="mb-2" />
       <div class="d-flex flex-column ga-1 text-body-2">
         <!-- Structured icon + label + bold value rows (e.g., recipient, channel, locale, host) -->
       </div>
     </v-snackbar>
     ```
   - Pair with backend `BroadcastsModelChanges` so other connected Super Admins see real-time updates without manual refresh.

---

## 4. Motion Craft & Accessibility Rules (`emil-design-eng` + WCAG 2.2)

- **Easing & Speed**:
  - Use strong ease-out (`cubic-bezier(0.23, 1, 0.32, 1)`) for entrances/exits and state changes; keep UI transitions **`140ms–240ms`** (never `> 300ms` on interactive controls; never `ease-in` on popovers or view swaps).
  - Never write `transition: all ...` — specify exact GPU-composited properties (`transform`, `opacity`).
- **Tactile Press Feedback**:
  - Primary CTA buttons and quick-action buttons respond immediately on press: `:active:not(:disabled) { transform: scale(0.97); }` with `transition: transform 140ms cubic-bezier(0.23, 1, 0.32, 1)`.
- **Natural Entrances**:
  - Never animate from `scale(0)`. Enter cards/dialogs/banners from `opacity: 0; transform: translateY(8px) scale(0.97)`.
  - Stagger left-panel feature cards gently (`40ms–60ms` apart) without ever blocking pointer or keyboard interaction.
- **No Animation on Keyboard Actions**:
  - Typing, focusing inputs, toggling Caps Lock, or pressing Tab must never feel sluggish or artificially delayed.
- **Touch & Hover Hygiene**:
  - Gate hover lift/scale transforms inside `@media (hover: hover) and (pointer: fine)` so mobile taps never get stuck in hover states.
- **Reduced Motion Compliance**:
  - Always include `@media (prefers-reduced-motion: reduce)` that disables ambient orb drift, floating transforms, and slide translations while preserving brief `opacity` fades (`150ms ease`) so state transitions remain clear.
- **Accessible Authentication (WCAG 2.2 SC 3.3.8)**:
  - Never gate login or recovery behind cognitive puzzles or distorted text CAPTCHAs. Rely on composite server-side rate limiting, password-manager-friendly `autocomplete`, and copy-paste support.
  - Keep visible high-contrast `:focus-visible` outlines on every interactive link, toggle, and button.

### Auth & Email UI Review Table (Before / After Anti-Patterns)

| Before (Defect) | After (Standard) | Why |
|---|---|---|
| Hardcoded RFID/badge tab logging in with `test@test.com` / `password` | Single real Sanctum credential form + real Forgot Password recovery | Removes critical security backdoor and production demo leakage |
| `POST /api/login` returns HTTP `200` with error JSON | Return HTTP `401` (bad creds), `403` (disabled), `429` (`retry_after`) | Proper REST semantics, cleaner Axios error handling, observability |
| `localStorage.setItem('token', null)` on logout | `localStorage.removeItem('token')` + delete Axios `Authorization` header | Prevents sending `Bearer null` on subsequent guest requests |
| `beforeEnter` guest guard on parent `/auth` route | Guard on `login` child route only; `/auth/reset-password` always accessible | Allows clicking reset links even when a stale session is active |
| `transition: all 400ms ease-in` on view switch | `transition: transform 200ms cubic-bezier(0.23, 1, 0.32, 1), opacity 200ms ease-out` | Faster perceived response, GPU-composited, interruptible |
| CSS Flexbox / Grid button in HTML password reset email | Nested `<table>` + `<!--[if mso]><v:roundrect>` bulletproof button | Classic Outlook (Word engine) ignores Flexbox and `<a>` padding |
| Transparent ghost CTA button & raw `data:image/png` logo in email | Solid `#1565C0` button + hosted HTTPS logo inside light rounded pill badge + `alt` text | Survives Outlook/Gmail dark-mode auto-inversion and Data URI stripping |
| Raw `$request->getHost()` used to build password reset URL | Canonical `rtrim(config('app.url'), '/')` | Eliminates Host Header Injection account-takeover attacks |
| Unescaped `@` in locale JSON (e.g., `"One number or symbol (!@#$)"` or `"user@domain.com"`) | Omit `@` (`"(0-9, !#$%&*)"`) or literal-escape `"{'@'}"` (or keep example emails outside `$t()`) | In `vue-i18n` v9+, raw `@` triggers linked-message syntax and throws `SyntaxError: Invalid linked format` at runtime |

---

## 5. Branded Responsive HTML Transactional Email Engineering

All transactional auth emails (`resources/views/emails/password-reset.blade.php`, `resources/views/emails/test-smtp.blade.php`) must render crisply across **Gmail (Web/iOS/Android), Apple Mail (macOS/iOS), Outlook Desktop (Windows Classic MSO + Mac), and Outlook Web**.

### 5.1 Structural & Layout Rules
1. **600px Hybrid Table Architecture**:
   - Outer wrapper `<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">` + centered inner card `width="600" style="width:100%; max-width:600px;"` wrapped in an MSO fixed-width ghost table (`<!--[if mso]><table role="presentation" width="600" align="center"><tr><td><![endif]-->`).
   - **Zero CSS Grid, zero Flexbox, zero external stylesheets.** Inline every critical layout, typography, spacing, and color rule directly on elements.
   - Keep raw rendered HTML strictly **under 102 KB** to prevent Gmail message clipping (aim for 12–28 KB).
   - Always send **multipart MIME** (HTML + clean plain-text view or fallback) so strict corporate mail filters still deliver the reset link cleanly.
2. **Hidden Preheader Text**:
   - Immediately inside `<body>`, include a hidden preheader block with `&nbsp;&zwnj;` whitespace padding (`display:none; font-size:1px; line-height:1px; max-height:0; max-width:0; opacity:0; overflow:hidden; mso-hide:all;`) containing a concise localized summary so inbox lists never pull header boilerplate or raw URLs.
3. **Typography & Live Text**:
   - Use system-safe sans-serif stack: `-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif`.
   - Keep every critical piece of information (recipient name, CTA label, expiry duration, fallback URL, support phone) as **live HTML text** — never render text inside monolithic images (spam filter trigger).

### 5.2 Bulletproof CTA Buttons (Outlook MSO + Modern Clients)
Use solid filled backgrounds (`#1565C0` with `#FFFFFF` bold text) — **never transparent ghost buttons** (borders and text invert unpredictably in Gmail/Outlook dark mode):

```html
<!--[if mso]>
<v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word"
  href="{{ $resetUrl }}"
  style="height:48px;v-text-anchor:middle;width:280px;"
  arcsize="22%" strokecolor="#1565C0" fillcolor="#1565C0">
  <w:anchorlock/>
  <center style="color:#ffffff;font-family:Segoe UI,Arial,sans-serif;font-size:15px;font-weight:bold;">
    {{ $ctaLabel }}
  </center>
</v:roundrect>
<![endif]-->
<!--[if !mso]><!-->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:0 auto;">
  <tr>
    <td align="center" bgcolor="#1565C0" style="border-radius:10px;background-color:#1565C0;">
      <a href="{{ $resetUrl }}" target="_blank" rel="noopener noreferrer"
         style="display:inline-block;padding:14px 30px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;border:1px solid #1565C0;">
        {{ $ctaLabel }}
      </a>
    </td>
  </tr>
</table>
<!--<![endif]-->
```

### 5.3 Multi-Client Dark Mode & Image Safety
1. **Color-Scheme Metadata & CSS**:
   ```html
   <meta name="color-scheme" content="light dark">
   <meta name="supported-color-schemes" content="light dark">
   ```
   Include a compact `<style>` block with `@media (prefers-color-scheme: dark)` overrides (for Apple Mail / iOS / Outlook Web) and `[data-ogsc]` / `[data-ogsb]` selectors (for Outlook Web/App) shifting outer canvas to `#0B0F19`, card body to `#131B2E`, body copy to `#E2E8F0`, and muted copy to `#94A3B8`.
2. **Hero Header Resilience**:
   - Set both `bgcolor="#1565C0"` and `background: linear-gradient(135deg, #0D47A1 0%, #1565C0 50%, #42A5F5 100%)` on the hero `<td>` so Outlook Desktop falls back cleanly to crisp ocean blue while modern clients render the Jupiter ERP gradient.
3. **Logo & Image Hygiene**:
   - Prefer public HTTPS image URLs over `data:` URIs (Classic Outlook strips Data URIs) and provide meaningful `alt="{{ $companyName }}"`.
   - Wrap logos inside a compact `#FFFFFF` rounded container (`border-radius: 10px; padding: 6px 10px;`) or subtle light halo so dark logos never disappear when Gmail/Outlook auto-inverts backgrounds.

### 5.4 Mandatory Content Hierarchy for Password Reset Emails
Render all text in the requested locale (`en`, `fr`, `es`):
1. **Branded Ocean-Blue Hero**: Company logo / monogram badge, Company Name (`Jupiter ERP — Villamar`), localized document label.
2. **Personal Greeting & Context**: Address the user by name; if `channel === 'admin_resend'`, display a subtle blue info callout noting that an administrator initiated the recovery link.
3. **Primary Bulletproof CTA**: Single unmistakable action (`Create New Password` / `Créer un nouveau mot de passe` / `Crear nueva contraseña`).
4. **Expiry & Security Pill**: Clear expiry notice (`60 min` / dynamic `$expireMinutes`) and instruction to ignore the email if they did not request it.
5. **Fallback Copy-Paste URL Box**: Subdued rounded box with explicit color `#1565C0`, `word-break: break-all; overflow-wrap: anywhere;`, and `font-size: 12px` so long tokens never trigger horizontal scrolling on mobile mail apps.
6. **Live Company Support Contact Footer**: Dynamic `support_contact_name`, clickable WhatsApp link (`https://wa.me/...`), clickable phone (`tel:...`), and support email pulled live from `CompanySetting`.

---

## 6. i18n 6-File Parity & `vue-i18n` v9+ Message Compiler Safety

Every text string across guest auth pages, recovery flows, company support settings, and Super Admin mail panels MUST exist with crisp, natural, properly accented translations in **all 6 files**:
- `locals/en.json`, `locals/es.json`, `locals/fr.json`
- `resources/js/locales/en/app.json`, `resources/js/locales/es/app.json`, `resources/js/locales/fr/app.json`

### Critical `vue-i18n` v9+ Special Character Pitfall (`@`, `|`, `{}`)
In **`vue-i18n` v9+** (`@intlify/message-compiler`), several characters have reserved message-syntax meaning and **crash rendering at runtime** if left unescaped inside translation values:
- **`@` (Linked-Message Syntax — CRITICAL)**: Any unescaped `@` is parsed as a linked-message reference (`@:key` or `@.modifier:key`). Auth/recovery locales are uniquely vulnerable because developers naturally write password symbol hints like `"One number or symbol (!@#$)"` or email examples like `"support@company.com"` inside JSON values — triggering `SyntaxError: Invalid linked format` and breaking `ResetPassword.vue` or `MailRecoveryPanel.vue` at runtime!
  - **Fix for symbol hints**: Omit `@` from example symbol lists (e.g., `"One number or symbol (0-9, !#$%&*)"`).
  - **Fix for literal `@` (when strictly needed)**: Wrap it in literal interpolation `{'@'}` (e.g., `"support{'@'}company.com"`), or keep raw email placeholders/defaults outside `$t(...)` (e.g., `placeholder="support@company.com"` or live `CompanySetting` data).
- **`|` (Pluralization Pipe)**: An unescaped `|` splits a translation into pluralization choices (`singular | plural`). If a literal vertical bar is ever needed, escape it as `{'|'}` or prefer a middot (`·`) / em-dash (`—`).
- **`{` / `}` (Interpolation Braces)**: Reserve `{param}` strictly for intentional named parameters (`{seconds}`, `{name}`, `{email}`); escape any literal brace with `{'{'}` / `{'}'}`.

### Mandatory Locale Verification Commands
1. Verify zero missing keys, zero extra keys, and valid JSON syntax across all 6 files:
   ```powershell
   node scripts/check_locales.cjs
   ```
2. Compile-check every newly added or modified locale value against `@intlify/message-compiler` (or scan for unescaped `@` / `|`) so runtime `SyntaxError: Invalid linked format` is impossible:
   ```powershell
   node -e "const fs=require('fs');const {baseCompile}=require('@intlify/message-compiler');for(const p of ['locals/en.json','locals/fr.json','locals/es.json']){const d=JSON.parse(fs.readFileSync(p,'utf8'));for(const [k,v] of Object.entries(d)){if(typeof v==='string'){try{baseCompile(v);}catch(e){console.error(p,k,e.message);process.exitCode=1;}}}}"
   ```
3. Always inspect **Spanish (`es`)** layouts explicitly — Spanish auth labels and buttons average 15–25% longer than English and catch wrapping or truncation defects first.

---

## 7. Verification & Live Chrome DevTools QA Checklist

Do not declare an auth/recovery task complete until **every** check below passes.

### 7.1 Automated Static, Build & Test Verification
- [ ] **Locale Parity**: `node scripts/check_locales.cjs` exits `0` with 0 missing / 0 extra keys across all 6 JSON files.
- [ ] **`vue-i18n` v9+ Compiler Safety**: Every added/updated auth, recovery, mail, and support locale key compiles cleanly with `@intlify/message-compiler` (zero unescaped `@` linked-format crashes in password symbol hints or example emails, and zero unintended `|` plural pipes).
- [ ] **SFC & JS Syntax**: Every touched `.vue` / `.js` file compiles cleanly with `@vue/compiler-sfc` and `esbuild`.
- [ ] **Production Bundle**: `npm run build` completes with 0 errors.
- [ ] **Backend Feature Suite**: `php artisan test --compact` passes completely, including:
  - Login `201` success, `401` invalid credentials, `403` disabled account, `429` rate limit + `retry_after`.
  - Forgot password rate limiting, hashed token creation, `Mail::fake()` assertion on `PasswordResetMail`, non-leaking responses.
  - Token validate (`valid`, `invalid`, `expired`) + password reset updating hash, revoking **all** existing Sanctum tokens, deleting single-use token, marking `password_reset_logs.used_at`.
  - Encrypted `mail_settings.password` and `mail_settings.api_key` at rest (`$raw !== $plain`), `$hidden` enforcement (`has_password` / `has_api_key`), blank secret preservation on update, zero leakage on `/api/public/company-logos` and `/api/company-settings`.
  - HTTPS `443` transports (`google_script`, `brevo`, `resend`) verified via `Http::fake()`, `smtp_port_blocked` diagnostic flag, non-localhost `buildResetUrl()` resolution, and `admin_manual_link` end-to-end reset flow.
  - Strict `403` for non-Super Admin users on all `/api/admin/mail-settings*` (including `/diagnose`), `/api/admin/users/{user}/send-password-reset`, and `/api/admin/users/{user}/generate-reset-link` endpoints; `200` + `PasswordResetLog` persistence + HTML preview for Super Admin.

### 7.2 Security & Code Audit
- [ ] Zero hardcoded demo credentials or fake badge/RFID shortcuts in `Form.vue`, `Layout.vue`, `Auth.js`, or controllers.
- [ ] `logout()` and `clearLocalAuth()` remove `localStorage.token` cleanly (no `'null'` string).
- [ ] Reset links derive from `buildResetUrl()` (`app_base_url` → non-localhost `config('app.url')` → live HTTP host fallback only when `.env` is `localhost`, never blindly trusting arbitrary unconfigured hosts in production).
- [ ] Exact hex colors from `CLAUDE.md` used everywhere (no leftover `color="info"` or `text-info`).
- [ ] Every admin CRUD / mail dispatch action shows a Rule 5 `<!-- Summary Snackbar -->` with countdown progress bar and broadcasts sanitized WebSocket updates.

### 7.3 Live Chrome DevTools QA Matrix
1. **Viewport Sweep**: Test `/auth/login`, Forgot Password view, `/auth/reset-password`, `/company-settings`, and User & Role Management → Mail & Recovery at **`360px`**, **`768px`**, and **`1280px`+**:
   - Zero horizontal overflow (`document.documentElement.scrollWidth <= window.innerWidth`).
   - Login form visible above the fold on mobile (`360px`).
2. **Theme × Locale Matrix**: Toggle **Light ↔ Dark** and **EN ↔ FR ↔ ES** on guest pages using the top-right utility bar:
   - Zero raw translation keys (`snake_case` leaks), zero clipped buttons in Spanish, WCAG AA contrast in both themes, preferences persist after page reload.
3. **Interactive Auth Flows**:
   - Bad credentials → inline `401` alert (email retained).
   - 5+ failed attempts → `429` inline banner with ticking countdown disabling submit.
   - Toggle Caps Lock while focused in password input → warning chip appears/disappears immediately.
   - Click eye icon → password reveals/hides cleanly; pasting a password works unimpeded.
   - Click **Forgot Password** → live Support Contact Card shows Company Settings contact name, valid `https://wa.me/...` link, valid `tel:...` link, working **Copy Phone** feedback, and functional self-service email form.
   - Open `/auth/reset-password?token=bad&email=x@y.com` → clean Invalid Link state with Support Contact Card (even if already signed in!).
   - Open valid reset link → strength meter updates across Weak / Fair / Good / Strong + 5 live checklist items turn green → submit → redirects to `/auth/login?reset=success&email=...` with green confirmation banner, and previous Sanctum bearer token returns `401`.
4. **Super Admin Mail & Email Template Inspection**:
   - Inspect Network tab for `GET /api/public/company-logos`, `GET /api/admin/mail-settings`, and `PUT /api/admin/mail-settings`: verify **zero plaintext SMTP passwords** ever appear in responses.
   - Open **Preview Email Template** modal across EN / FR / ES: verify clean `<iframe srcdoc>` isolation, hero gradient, bulletproof CTA, fallback URL wrapping, live support WhatsApp/phone footer, and total HTML size `< 102 KB`.
   - Trigger Save / Test / Resend → verify Rule 5 Summary Snackbar appears with countdown bar and audit history updates live via WebSocket.
5. **Accessibility & Console Hygiene**:
   - DevTools Console: **0 errors**, **0 Vue warnings**, **0 uncaught 500s**.
   - Keyboard-only walkthrough (`Tab` / `Shift+Tab` / `Enter` / `Escape`): logical order and visible focus rings throughout.
   - DevTools Rendering → emulate `prefers-reduced-motion: reduce`: verify ambient animations stop while state transitions remain clear.
