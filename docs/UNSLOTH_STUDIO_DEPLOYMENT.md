# Jupiter ERP — Unsloth Studio Deployment & Operations Guide

**Scope:** Dedicated self-hosted LLM inference integration between **Jupiter ERP** (`vilatksrv`) and **Unsloth Studio** (`192.168.1.160:8888`).  
**Primary Client:** [`UnslothClient`](../app/Services/Ai/UnslothClient.php) configured via [`config/services.php`](../config/services.php) (`services.unsloth`).  
**Related Runbook:** [Stage 4C Operational Readiness & Security Hardening Runbook](./AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md).

---

## 1. Verified Topology & Models

| Role | Host / Endpoint | Responsibility | Notes |
|---|---|---|---|
| **AI Inference Server** | `192.168.1.160:8888` | Hosts **Unsloth Studio** and GGUF models | OpenAI-compatible `/v1/*` API + native `/api/inference/*` runtime endpoints |
| **Jupiter ERP Server** | `vilatksrv` | Hosts Laravel API, [`UnslothClient`](../app/Services/Ai/UnslothClient.php), and `AiAgentOrchestrator` | Connects over private LAN (staging) or WireGuard/mTLS HTTPS (production) |

### Configured GGUF Models
- **Default Model:** `lmstudio-community/Qwen3.8-27B-GGUF` (`User::DEFAULT_AI_MODEL` / `UNSLOTH_STUDIO_MODEL`)
- **Available Model:** `lmstudio-community/Qwen4-35B-A3B-GGUF`

> **Important:** The `lmstudio-community/*` prefix is the **Hugging Face repository ID** of the GGUF weights served by Unsloth Studio—it does **not** indicate LM Studio software or runtime usage.

---

## 2. `LM_STUDIO_*` → `UNSLOTH_STUDIO_*` Migration Reference

Legacy **LM Studio** (`1234`, `/api/v0/*`, `/api/v1/models*`, `lms` CLI, `LmStudioClient`, and `config('services.lmstudio')`) has been **completely removed**. The Jupiter ERP runtime has **zero LM Studio fallback**, and any remaining `LM_STUDIO_*` environment variables are ignored.

| Legacy Environment Variable (Removed / Ignored) | New Environment Variable | Default / Example Value | Notes |
|---|---|---|---|
| `LM_STUDIO_URL` | `UNSLOTH_STUDIO_URL` | `http://192.168.1.160:8888` | Base root URL (no `/v1` suffix) |
| `LM_STUDIO_API_URL` | `UNSLOTH_STUDIO_API_URL` | `http://192.168.1.160:8888/v1` | OpenAI-compatible API base URL |
| `LM_STUDIO_PORT` | `UNSLOTH_STUDIO_PORT` | `8888` | Default Unsloth Studio port (`1234` removed) |
| `LM_STUDIO_API_KEY` | `UNSLOTH_STUDIO_API_KEY` | *(blank in `.env.example`)* | **No** `'lm-studio'` default fallback; empty omits `Authorization` header |
| `LM_STUDIO_MODEL` | `UNSLOTH_STUDIO_MODEL` | `lmstudio-community/Qwen3.8-27B-GGUF` | Default Hugging Face GGUF repo ID |
| `LM_STUDIO_TIMEOUT` | `UNSLOTH_STUDIO_TIMEOUT` | `180` | Request timeout in seconds (production range `120–300`) |
| `LM_STUDIO_CONNECT_TIMEOUT` | `UNSLOTH_STUDIO_CONNECT_TIMEOUT` | `10` | TCP/TLS connect timeout in seconds (max `10`) |
| `LM_STUDIO_LMS_PATH` | *(Removed — no replacement)* | — | `lms` CLI subprocess discovery completely removed |
| *(New)* | `UNSLOTH_ALLOW_EXTERNAL_PROVIDER` | `false` | Blocks non-local/non-RFC1918 endpoints unless explicitly authorized |

### Code & Cache Key Changes
- **Service Class:** `App\Services\Ai\LmStudioClient` → `App\Services\Ai\UnslothClient` (registered as a singleton in [`AppServiceProvider`](../app/Providers/AppServiceProvider.php)).
- **User Model Helper:** `User::allAiModelsWithLiveLmStudio()` → `User::allAiModelsWithLiveUnsloth()`.
- **Cache Keys:** `unsloth.llm_models`, `unsloth.known_live_model_ids`, `unsloth.instance_aliases`, `unsloth.capabilities.*`, `unsloth.capabilities_index`.
- **Removed Endpoints / Binaries:** `/api/v1/models`, `/api/v1/models/load`, `/api/v1/models/unload`, `/api/v0/models`, port `1234`, and `lms` CLI.

---

## 3. Unsloth Studio Startup & Tool-Calling Requirements

> [!WARNING]
> **Do NOT start Unsloth Studio with `--disable-tools`!**  
> Starting Unsloth Studio with `--disable-tools` suppresses server-side tool schemas and tool-call parsing in the inference engine and causes `GET /api/inference/status` to report `"supports_tools": false`.

- **Required Startup Posture:** Launch Unsloth Studio **without `--disable-tools`** whenever Jupiter ERP native agent workflows are used (including [`QueryErpDatabaseTool`](../app/Services/Ai/Tools/QueryErpDatabaseTool.php), `SparePartsInventoryTool`, `WarehouseStockOverviewTool`, `ProposeSparePartMutationTool`, and other tools orchestrated by [`AiAgentOrchestrator`](../app/Services/Ai/Agent/AiAgentOrchestrator.php)).
- **Dynamic Runtime Inspection (No App-Code Assumption):** Jupiter ERP **never assumes tools are disabled in application code**. Instead, [`UnslothClient::detectModelCapabilities()`](../app/Services/Ai/UnslothClient.php) and model catalog enrichment dynamically inspect `supports_tools` returned by Unsloth Studio's `GET /api/inference/status` (and model metadata):
  - When `supports_tools` is `true`, [`AiAssistantController`](../app/Http/Controllers/Ai/AiAssistantController.php) and `AiAgentOrchestrator` enable native OpenAI function/tool calling.
  - If Unsloth Studio was mistakenly launched with `--disable-tools`, `GET /api/inference/status` reports `supports_tools: false` and native tool calling is automatically withheld for that model.

### Unsloth Studio Endpoints Consumed by `UnslothClient`
| Purpose | Endpoint | Method |
|---|---|---|
| OpenAI-compatible model catalog | `{UNSLOTH_STUDIO_API_URL}/models` (`/v1/models`) | `GET` |
| Native catalog fallback | `{UNSLOTH_STUDIO_URL}/api/inference/models` | `GET` |
| Live runtime state & capabilities (`supports_tools`, vision, reasoning, context) | `{UNSLOTH_STUDIO_URL}/api/inference/status` | `GET` |
| On-demand model loading & progress polling | `{UNSLOTH_STUDIO_URL}/api/inference/load`, `/api/inference/load-progress` | `POST` / `GET` |
| Model unloading (VRAM guardrail) | `{UNSLOTH_STUDIO_URL}/api/inference/unload` | `POST` |
| Chat & JSON completions (sync & SSE stream) | `{UNSLOTH_STUDIO_API_URL}/chat/completions` | `POST` |

---

## 4. Security Posture (Staging LAN vs. Production)

### Staging / Internal LAN Only
- Plaintext LAN HTTP (`http://192.168.1.160:8888` and `http://192.168.1.160:8888/v1`) is **strictly staging / internal-LAN-only**. Prompts, ERP context, and bearer tokens are unencrypted on the wire over HTTP.

### Mandatory Production Controls
1. **TLS / Encrypted Transport (Zero Paid Infra):**
   - Bind Unsloth Studio on the GPU host strictly to `127.0.0.1:8888` and block external direct access to `:8888` at the host firewall (`ufw`/iptables).
   - Expose it to `vilatksrv` only through **Caddy/Nginx with HTTPS + mutual TLS (mTLS)** or a **WireGuard point-to-point tunnel** terminating HTTPS on an internal private address (e.g., `https://unsloth.internal:8443/v1`).
2. **Non-Empty, Rotated API Key Outside Git:**
   - Never put a real `UNSLOTH_STUDIO_API_KEY` in `.env.example` or git history.
   - `config/services.php` defaults `UNSLOTH_STUDIO_API_KEY` to `''` with **no** `'lm-studio'` fallback; when empty, `UnslothClient` omits the `Authorization` header.
   - In production, generate a high-entropy key (`openssl rand -hex 32`), store it only in host-managed `.env` (`0600`), enforce bearer validation on the GPU reverse proxy, and rotate every **90 days**.
3. **Bounded Timeouts:**
   - Set `UNSLOTH_STUDIO_TIMEOUT=180` (acceptable production range: **`120–300` seconds**) and `UNSLOTH_STUDIO_CONNECT_TIMEOUT=10` (recommended `5–10` seconds) so stalled inference requests cannot pin PHP-FPM/Apache workers.
4. **Private-Network Endpoint Guardrail (`UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false`):**
   - Keep `UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false` in all environments. `UnslothClient::isEndpointAllowed()` restricts both `url` and `api_url` to `localhost`, `127.0.0.1`, `::1`, `*.local`, and RFC1918 private IPv4 ranges so ERP data can never be routed to an external/public LLM provider.
5. **AI Mutation Safety Switches:**
   - Keep `AI_MUTATIONS_ENABLED=false` and `AI_MUTATIONS_EXECUTION_ALLOWED=false` unless explicitly authorized per the [Stage 4C Operational Readiness Runbook](./AI_MUTATION_STAGE4C_OPERATIONAL_READINESS.md).

---

## 5. Health Verification & Fail-Closed Behavior

### Verification Endpoints

1. **Unsloth Studio OpenAI Catalog (`GET /v1/models`):**
   ```bash
   curl -sS -H "Authorization: Bearer $UNSLOTH_STUDIO_API_KEY" \
     http://192.168.1.160:8888/v1/models
   ```
   Verify HTTP `200` and that `lmstudio-community/Qwen3.8-27B-GGUF` (and/or `lmstudio-community/Qwen4-35B-A3B-GGUF`) is present.

2. **Unsloth Studio Runtime & Tool-Calling Status (`GET /api/inference/status`):**
   ```bash
   curl -sS -H "Authorization: Bearer $UNSLOTH_STUDIO_API_KEY" \
     http://192.168.1.160:8888/api/inference/status
   ```
   Verify the loaded model state and confirm `"supports_tools": true` when native agent tools are expected.

3. **Jupiter ERP Authorized Models & Status (`GET /api/ai/models`):**
   Authenticated Sanctum endpoint (`middleware: check.permission:ai_prompt.view`; append `?refresh=1` to bypass the 30s model catalog cache):
   ```bash
   curl -sS -H "Authorization: Bearer $SANCTUM_TOKEN" \
     "https://<erp-host>/api/ai/models?refresh=1"
   ```
   Verify `"ok": true`, `"online": true`, `"default_model"`, and per-model `"is_loaded"` / `"supports_tools"` flags.

4. **Programmatic Check (`UnslothClient::healthCheck()`):**
   Returns `online`, `backend: 'unsloth'`, `url`, `api_url`, `default_model`, `models_count`, `loaded_models`, and `error`.

### Fail-Closed Behavior When Unsloth Is Unreachable
When Unsloth Studio is down, unreachable, blocked by `UNSLOTH_ALLOW_EXTERNAL_PROVIDER=false`, or returns zero non-embedding LLM models:
- **`UnslothClient::healthCheck()` fails closed:** Returns `'online' => false`, `'backend' => 'unsloth'`, `'models_count' => 0`, `'loaded_models' => []`, and a descriptive `'error'` message (never reports `online: true` with zero models).
- **`GET /api/ai/models` surfaces offline state cleanly:** Returns `"online": false` with the discovery `"error"` message and marks the fallback model entry with `"is_loaded": false`, `"state": "not-loaded"`, `"supports_tools": false`, `"capabilities_detected": false`, and `"tag": "Fallback"`.
- **No Silent Legacy or External Fallback:** Inference, model load/unload, and native agent tool loops fail cleanly with explicit errors rather than falling back to port `1234`, `lms` CLI, or an unapproved external provider.
