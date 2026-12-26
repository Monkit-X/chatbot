# Gmail AI Assistant & Microsoft 365 OAuth Configuration Diagnostic Report

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Date:** 2026-12-23  
**Final Classification:** **PASS WITH DOCUMENTED LIMITATIONS**

---

## 1. Executive Summary

Investigation across `.env`, `.env.example`, `docker-compose.yml`, `app/Config/Config.php`, `GoogleEmailOAuthService.php`, `MicrosoftEmailOAuthService.php`, backend `/api/channels/*` endpoints, and the Channels frontend UI identified the exact causes behind both warnings in **Customer Dashboard -> Channels**:

1. **Microsoft 365 Email AI (`email_microsoft`) — Classification A (Genuinely Missing Environment Variables):**  
   `MS_GRAPH_CLIENT_ID`, `MS_GRAPH_CLIENT_SECRET`, `MS_GRAPH_TENANT_MODE`, `MS_GRAPH_REDIRECT_URI`, `MS_GRAPH_WEBHOOK_BASE_URL`, and `MS_GRAPH_CLIENT_STATE_SECRET` are all absent from `.env` and container environments. `MicrosoftEmailOAuthService::isConfigured()` accurately returned `false`, `/api/channels/email/microsoft/status.php` returned `ms_oauth_configured: false`, and `/api/channels/email/microsoft/oauth_start.php` returned HTTP `503 MS_GRAPH_NOT_CONFIGURED`.
2. **Gmail AI Assistant (`email_gmail`) — Mixed Container Env / Redirect URI Misconfiguration / UI-API Status Gaps (B, D, E, F):**  
   - **Environment / Container Sync:** `.env` (modified `Dec 23 07:49 UTC`) **does** contain non-empty `GOOGLE_GMAIL_CLIENT_ID`, `GOOGLE_GMAIL_CLIENT_SECRET`, `GOOGLE_GMAIL_REDIRECT_URI`, and `GOOGLE_PUBSUB_TOPIC` (valid `.apps.googleusercontent.com` and `projects/.../topics/...` formats). Because `ai-chatbot-php-1` and `ai-chatbot-channel-worker-1` have been running for 23 hours (started before `.env` was edited), `getenv('GOOGLE_GMAIL_*')` inside both containers is empty, while `Config::get()` falls back to `/var/www/html/.env` (`www-data`-readable), so `GoogleEmailOAuthService::isConfigured()` currently resolves to `true`.  
   - **Gmail Redirect URI Misconfiguration in `.env`:** `GOOGLE_GMAIL_REDIRECT_URI` is currently set to `http://localhost:8080/api/auth/google/callback`, which does **not** exist in `public/api/auth/`; the actual Gmail Channel OAuth callback endpoint is `/api/channels/email/gmail/oauth_callback.php`.  
   - **Stale Container `APP_URL`:** Inside the running containers, `getenv('APP_URL')` still holds `https://exotic-ending-much-dress.trycloudflare.com`, overriding host `.env`'s updated `APP_URL` (because `Config::get()` prioritizes `getenv()` over `.env`). That stale value affects `MicrosoftEmailOAuthService::resolveRedirectUri()` / `resolveWebhookUrl()` until containers are recreated.  
   - **UI & API Configuration Reporting Bugs Fixed:**  
     - `/api/channels/index.php` previously labeled both cards `status: "setup_required"` and `"Connect Gmail"` / `"Connect Microsoft 365"` without returning `oauth_configured`, `missing_env_vars`, or `config_warnings`.  
     - `public/dashboard/channels/js/channels.js` previously used fail-open checks (`gmStatusData?.google_oauth_configured !== false` and `msStatusData?.ms_oauth_configured !== false`), treating HTTP/network failures as configured (`true`), lacked `if (btn?.disabled) return;` on `handleStartGmailOAuth()`, and did not surface missing variable lists or callback-path mismatch warnings cleanly.

Per owner approval boundaries, **`.env`, `.env.example`, and `docker-compose.yml` were not modified**, and **zero secrets or credential values are logged or returned**.

---

## 2. Environment Variables & Docker Forwarding Audit (Boolean Status Only)

No credential or secret values were printed or stored in logs or API responses.

| Variable Name | Expected Provider | Present in Host `.env` | `getenv()` in `php` & `channel-worker` | `Config::get()` in `php` & `channel-worker` | Required for OAuth Connect? |
| :--- | :--- | :---: | :---: | :---: | :--- |
| `GOOGLE_GMAIL_CLIENT_ID` | Gmail | **Yes** | No (container started before edit) | **Yes** (`.env` fallback) | **Required** |
| `GOOGLE_GMAIL_CLIENT_SECRET` | Gmail | **Yes** | No (container started before edit) | **Yes** (`.env` fallback) | **Required** |
| `GOOGLE_GMAIL_REDIRECT_URI` | Gmail | **Yes** *(wrong path)* | No | **Yes** *(wrong path)* | Recommended (`/api/channels/email/gmail/oauth_callback.php`) |
| `GOOGLE_PUBSUB_TOPIC` | Gmail | **Yes** | No | **Yes** | Optional (required for push notifications) |
| `GOOGLE_PUBSUB_PUSH_AUDIENCE` | Gmail | No | No | No | Optional (falls back to `APP_URL`/host webhook URL) |
| `GOOGLE_PUBSUB_SERVICE_ACCOUNT_EMAIL` | Gmail | No | No | No | Optional (recommended for strict OIDC sender verification) |
| `MS_GRAPH_TENANT_MODE` | Microsoft 365 | No | No | No (`common` default) | Optional (`common` default) |
| `MS_GRAPH_CLIENT_ID` | Microsoft 365 | No | No | No | **Required** |
| `MS_GRAPH_CLIENT_SECRET` | Microsoft 365 | No | No | No | **Required** |
| `MS_GRAPH_REDIRECT_URI` | Microsoft 365 | No | No | No | Optional (defaults from `APP_URL`/host) |
| `MS_GRAPH_WEBHOOK_BASE_URL` | Microsoft 365 | No | No | No | Required for live Graph push subscriptions (`https://`) |
| `MS_GRAPH_CLIENT_STATE_SECRET` | Microsoft 365 | No | No | No | Recommended HMAC pepper for Graph `clientState` |
| `APP_URL` | Shared fallback | **Yes** (`21` chars) | **Yes** *(stale 50-char URL)* | **Yes** *(stale container `getenv()` takes priority)* | Yes |

### Docker Forwarding Diagnosis
- `docker-compose.yml` uses `env_file: .env` on both `php` and `channel-worker`, and bind-mounts `.:/var/www/html`.
- `docker/php/www.conf` configures `clear_env = no`.
- Because `ai-chatbot-php-1` and `ai-chatbot-channel-worker-1` were created prior to `.env`'s update (`Up 23 hours` vs `.env` mtime `Dec 23 07:49 UTC`), Docker process `getenv()` is out of sync with host `.env`. Recreating the `php` and `channel-worker` containers (with owner approval) will synchronize `getenv()` with `.env` and clear the stale container `APP_URL`.

---

## 3. Code Fixes Implemented

### Backend Services & APIs
1. **[GoogleEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/GoogleEmailOAuthService.php)**:
   - Added `EXPECTED_CALLBACK_PATH = '/api/channels/email/gmail/oauth_callback.php'`, `getMissingRequiredEnvVars()`, and `getConfigurationDiagnostics()`.
   - Safely detects missing required keys and redirect URI callback-path mismatches without returning secrets or breaking existing `isConfigured()`.
2. **[MicrosoftEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/MicrosoftEmailOAuthService.php)**:
   - Added `EXPECTED_CALLBACK_PATH = '/api/channels/email/microsoft/oauth_callback.php'`, `getMissingRequiredEnvVars()`, and `getConfigurationDiagnostics()`.
3. **[gmail/status.php](file:///d:/projects/ai-chatbot/public/api/channels/email/gmail/status.php)** & **[microsoft/status.php](file:///d:/projects/ai-chatbot/public/api/channels/email/microsoft/status.php)**:
   - Added non-secret `missing_env_vars`, `redirect_uri_valid`, and `config_warnings` fields to both unconnected and connected GET responses while preserving all existing fields and secret masking.
4. **[gmail/oauth_start.php](file:///d:/projects/ai-chatbot/public/api/channels/email/gmail/oauth_start.php)** & **[microsoft/oauth_start.php](file:///d:/projects/ai-chatbot/public/api/channels/email/microsoft/oauth_start.php)**:
   - Added `missing_env_vars` (names only) to HTTP `503 GOOGLE_GMAIL_NOT_CONFIGURED` / `503 MS_GRAPH_NOT_CONFIGURED` responses.
5. **[channels/index.php](file:///d:/projects/ai-chatbot/public/api/channels/index.php)**:
   - Added `oauth_configured`, `missing_env_vars`, and `config_warnings` to `email_gmail` and `email_microsoft` channel cards; sets `action_label` to `'OAuth Setup Required'` when server credentials are missing while preserving `'status' => 'setup_required'` API compatibility.

### Frontend UI & Modal Behavior
6. **[channels/index.html](file:///d:/projects/ai-chatbot/public/dashboard/channels/index.html)**:
   - Added dynamic text targets (`#gmOAuthConfigNoticeText`, `#msOAuthConfigNoticeText`) and dedicated warning boxes (`#gmConfigWarningBox`, `#msConfigWarningBox`) for non-blocking configuration warnings such as redirect URI mismatches.
7. **[channels.js](file:///d:/projects/ai-chatbot/public/dashboard/channels/js/channels.js)**:
   - Updated `renderChannelsGrid()` to clearly display server OAuth readiness (`Server OAuth: Missing (...)` / `Config Check: Callback Warning` / `Server OAuth: Ready`) on email channel cards.
   - Updated `openChannelConfigModal()` to inspect HTTP `response.ok && data.success !== false` (`_httpOk`) and enforce strict fail-closed checks (`google_oauth_configured === true`, `ms_oauth_configured === true`).
   - Renders exact missing env variable names cleanly via `textContent` and callback warnings cleanly in `#gmConfigWarningBox` / `#msConfigWarningBox`, keeps Connect buttons disabled when unconfigured or on status failure, and added `if (btn?.disabled) return;` to `handleStartGmailOAuth()`.

---

## 4. Files Modified & Created

| File | Change Type | Purpose |
| :--- | :--- | :--- |
| [GoogleEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/GoogleEmailOAuthService.php) | Modified | Added `EXPECTED_CALLBACK_PATH`, `getMissingRequiredEnvVars()`, `getConfigurationDiagnostics()` |
| [MicrosoftEmailOAuthService.php](file:///d:/projects/ai-chatbot/app/Services/Channels/MicrosoftEmailOAuthService.php) | Modified | Added `EXPECTED_CALLBACK_PATH`, `getMissingRequiredEnvVars()`, `getConfigurationDiagnostics()` |
| [gmail/status.php](file:///d:/projects/ai-chatbot/public/api/channels/email/gmail/status.php) | Modified | Exposed non-secret `missing_env_vars`, `redirect_uri_valid`, `config_warnings` |
| [gmail/oauth_start.php](file:///d:/projects/ai-chatbot/public/api/channels/email/gmail/oauth_start.php) | Modified | Included `missing_env_vars` in HTTP 503 response |
| [microsoft/status.php](file:///d:/projects/ai-chatbot/public/api/channels/email/microsoft/status.php) | Modified | Exposed non-secret `missing_env_vars`, `redirect_uri_valid`, `config_warnings` |
| [microsoft/oauth_start.php](file:///d:/projects/ai-chatbot/public/api/channels/email/microsoft/oauth_start.php) | Modified | Included `missing_env_vars` in HTTP 503 response |
| [channels/index.php](file:///d:/projects/ai-chatbot/public/api/channels/index.php) | Modified | Exposed non-secret `oauth_configured`, `missing_env_vars`, `config_warnings` on email cards |
| [channels/index.html](file:///d:/projects/ai-chatbot/public/dashboard/channels/index.html) | Modified | Added `#gmOAuthConfigNoticeText`, `#msOAuthConfigNoticeText`, `#gmConfigWarningBox`, `#msConfigWarningBox` |
| [channels.js](file:///d:/projects/ai-chatbot/public/dashboard/channels/js/channels.js) | Modified | Fixed fail-closed modal checks, click guard, dynamic missing-env notices, card OAuth labels |
| [test_email_oauth_configuration_diagnostics.php](file:///d:/projects/ai-chatbot/tests/test_email_oauth_configuration_diagnostics.php) | Created | Dedicated 11-check OAuth configuration, precedence, container, security & API suite |
| [test_email_oauth_channels_modal_cdp.js](file:///d:/projects/ai-chatbot/tests/test_email_oauth_channels_modal_cdp.js) | Created | Dedicated 7-check headless Edge CDP UI modal/card suite |

---

## 5. Tests & Exact Observed Results

All tests below ran **after final edits** using temporary database fixtures cleaned up cleanly (`0` leftover rows confirmed):

| Suite / Command | Scope & Mode | Result | Notes |
| :--- | :--- | :--- | :--- |
| `php -l` & `node --check` | Static syntax on all modified PHP/JS files & new tests | **PASS** (`exit 0`) | 0 syntax errors |
| [test_email_oauth_configuration_diagnostics.php](file:///d:/projects/ai-chatbot/tests/test_email_oauth_configuration_diagnostics.php) | Local HTTP + in-memory `Config` + service diagnostics (#1–#9) | **11/11 PASS** | Covered missing/present Gmail & Microsoft configs, redirect mismatch warning, `Config::get()` precedence, `.env` readability, zero secret exposure, invalid OAuth states |
| [test_email_oauth_channels_modal_cdp.js](file:///d:/projects/ai-chatbot/tests/test_email_oauth_channels_modal_cdp.js) | Real headless Edge CDP browser UI (#8, #10 + fail-closed checks) | **7/7 PASS** | Verified Microsoft live missing modal & disabled Connect, Gmail live ready + callback warning, simulated missing Gmail, simulated ready Microsoft, and HTTP 500 fail-closed guard |
| [test_sidebar_integration_performance.js](file:///d:/projects/ai-chatbot/tests/test_sidebar_integration_performance.js) | Headless Edge CDP regression after Channels edits | **12/12 PASS** | No regression in Channels/Sidebar/Integrations caching (`task-38928`) |
| [test_stage3_2b_gmail.php](file:///d:/projects/ai-chatbot/tests/test_stage3_2b_gmail.php) | Gmail integration suite (HTTP security + mocked Google APIs) | **30/30 PASS, 0 FAIL, 0 BLOCKED** | `oauth_start.php` returned live Google `auth_url`; external Google consent & Pub/Sub roundtrip remain mocked |
| [test_stage3_2c_microsoft_email.php](file:///d:/projects/ai-chatbot/tests/test_stage3_2c_microsoft_email.php) | Microsoft 365 integration suite (HTTP + mocked Graph APIs) | **22 PASS, 1 FAIL, 1 BLOCKED** *(24 total)* | Check #2 **BLOCKED** (`MS_GRAPH_CLIENT_ID` / `MS_GRAPH_CLIENT_SECRET` absent in `.env`). Check #21 (`ChannelMaintenanceService`) **FAILED** intermittently because live background `ai-chatbot-channel-worker-1` concurrently polled and processed the test webhook job (`job 736`) before Check #21 ran (same suite passed `23/23 + 1 BLOCKED` in `task-38851` when worker poll did not collide). |
| [test_phase4_stage5_health_monitoring.php](file:///d:/projects/ai-chatbot/tests/test_phase4_stage5_health_monitoring.php) | Health monitoring regression (`task-38928`) | **20/21 PASS, 1 FAIL** | Check #6 asserted `oauth_renewal === 'not_configured'` while asserting overall `healthy`, which differed once Gmail env vars / test state existed; checks #7–#21 all passed (`status=healthy, degraded=[]`). |

---

## 6. Live OAuth Status

- **Gmail AI Assistant:** Code + `GOOGLE_GMAIL_CLIENT_ID` / `GOOGLE_GMAIL_CLIENT_SECRET` are active via `.env` fallback and `/api/channels/email/gmail/oauth_start.php` generates valid PKCE Google OAuth URLs. **Live end-to-end Google consent/mailbox connection was NOT executed** because `GOOGLE_GMAIL_REDIRECT_URI` currently targets `/api/auth/google/callback` (404) instead of `/api/channels/email/gmail/oauth_callback.php`, and live external OAuth flows were out of scope without owner confirmation.
- **Microsoft 365 Email AI:** **Not ready for live OAuth.** Missing `MS_GRAPH_CLIENT_ID` and `MS_GRAPH_CLIENT_SECRET` in `.env`.

---

## 7. Exact Owner Actions Required

1. **Fix Gmail Redirect URI in `.env` and Google Cloud Console:**
   - Update `GOOGLE_GMAIL_REDIRECT_URI` in `.env` to:
     `http://localhost:8080/api/channels/email/gmail/oauth_callback.php` (local) or `https://<your-domain>/api/channels/email/gmail/oauth_callback.php` (staging/production).
   - Register the exact same URI in Google Cloud Console under Authorized Redirect URIs.
   - *(Optional for strict Pub/Sub push verification)* Fill `GOOGLE_PUBSUB_PUSH_AUDIENCE` and `GOOGLE_PUBSUB_SERVICE_ACCOUNT_EMAIL` in `.env`.
2. **Add Microsoft Entra ID App Credentials in `.env`:**
   - Create/use an Azure Entra App Registration with delegated permissions `User.Read`, `Mail.Read`, `Mail.Send`, `offline_access` and redirect URI `<APP_URL>/api/channels/email/microsoft/oauth_callback.php`.
   - Populate these variables in `.env`:
     - `MS_GRAPH_TENANT_MODE=common` *(or organization tenant GUID/domain)*
     - `MS_GRAPH_CLIENT_ID=<your Entra Application (client) ID>`
     - `MS_GRAPH_CLIENT_SECRET=<your Entra Client Secret value>`
     - `MS_GRAPH_REDIRECT_URI=<APP_URL>/api/channels/email/microsoft/oauth_callback.php`
     - `MS_GRAPH_WEBHOOK_BASE_URL=https://<your-public-https-domain>` *(required for live Graph webhooks)*
     - `MS_GRAPH_CLIENT_STATE_SECRET=<strong random secret>` *(recommended HMAC pepper)*
3. **Sync Docker Container Environment Variables:**
   - Recreate the PHP and worker containers so `getenv()` clears the stale `APP_URL` and picks up all `.env` changes cleanly:
     `docker compose up -d --force-recreate php channel-worker`
