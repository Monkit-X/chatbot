# Stage 3.1.2 — Telegram Webhook Auto-Registration Fix Report

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Stage:** 3.1.2 (Focused Bug Fix — Telegram Bot API `setWebhook` Auto-Registration on Save)

---

## 1. Root Cause Investigation

Direct code inspection of `public/dashboard/channels/js/channels.js`, `public/api/channels/config.php`, `app/Services/TelegramService.php`, and `public/api/channels/telegram/webhook.php` answered all five audit questions:

1. **Was `setWebhook` called after saving?**  
   **No.** `public/api/channels/config.php` only persisted credentials into `channel_integrations` via `ChannelIntegrationService::saveIntegration()` and immediately echoed HTTP `200` (`"Telegram integration configured successfully."`). Even though `TelegramService::setWebhook()` already existed in `app/Services/TelegramService.php` and `public/dashboard/channels/index.html` stated *"Upon saving, the platform will automatically register this webhook with Telegram API"*, `config.php` never called `setWebhook`.
2. **Was the decrypted (real) token used?**  
   No API call existed at all. After Stage 3.1.1 allowed updating `bot_id` while omitting `bot_token`, both the submitted `bot_token` and preserved `$existingForCheck['credentials_decrypted']['bot_token']` were available server-side as plaintext in `$botToken`, so `setWebhook` can use the real unmasked token directly without breaking encryption at rest.
3. **Was the full webhook URL sent?**  
   `channels.js` displayed `${window.location.origin}/api/channels/telegram/webhook.php` inside `#tgWebhookUrl`, but did not submit `webhook_url` in the `POST /api/channels/config.php` payload, and `config.php` did not resolve a webhook URL for Telegram. Furthermore, `public/api/channels/telegram/webhook.php` authenticates incoming Telegram updates via `X-Telegram-Bot-Api-Secret-Token` (or `?token=`), meaning `setWebhook` should also pass the integration's `secret_token` / `webhook_secret` so Telegram includes that header on live webhook deliveries.
4. **Was Telegram's `ok: true/false` response checked?**  
   No, and the existing `TelegramService::setWebhook()` method returned only a plain `bool`, discarding Telegram's `error_code`, `description`, and transport errors.
5. **Were Telegram failures silently swallowed?**  
   Because `setWebhook` was never called in `config.php`, every save appeared to succeed while `getWebhookInfo` continued returning `{"ok":true,"result":{"url":"","has_custom_certificate":false,"pending_update_count":0}}`.

---

## 2. Files Changed in Stage 3.1.2

| File | Change |
| --- | --- |
| `app/Services/TelegramService.php` | Added `setHttpTransport()` test hook and `setWebhookDetailed(string $botToken, string $webhookUrl, ?string $secretToken = null): array`, performing real `GET https://api.telegram.org/bot<TOKEN>/setWebhook?url=<WEBHOOK_URL>[&secret_token=...]` (or short-circuiting for `mock_`/`test_` tokens), parsing `ok`, `error_code`, `description`, cURL/HTTP status, logging outcome + scrubbed description without raw tokens, and keeping `setWebhook(): bool` backward compatible |
| `public/api/channels/config.php` | After `ChannelIntegrationService::saveIntegration()` succeeds for `channel_type === 'telegram'`, resolves/validates `webhook_url`, calls `TelegramService::setWebhookDetailed($tgBotToken, $tgWebhookUrl, $tgEffectiveSecret)`, checks `ok: true/false`, marks `health_status = 'error'` + returns `HTTP 422` (`success: false`, `webhook_registered: false`, clear error message) on failure, or marks `healthy` + returns `HTTP 200` (`webhook_registered: true`) on success |
| `public/dashboard/channels/js/channels.js` | Sends `#tgWebhookUrl` as top-level `webhook_url` in `POST /api/channels/config.php` only when `channelType === 'telegram'` |
| `tests/test_omnichannel_suite.js` | Updated legacy bogus fixture token `'123456789:ABCdefGhIJKlmNoPQRsTUVwxyZ'` to `'mock_123456789:ABCdefGhIJKlmNoPQRsTUVwxyZ'` so the local CRUD test uses the codebase's mock-token convention instead of hitting live `api.telegram.org` with dummy data |
| `tests/test_stage3_1_2_telegram_webhook.php` | Created isolated verification suite covering mocked `ok:true`/`ok:false`, token scrubbing, HTTP save + encryption + re-save, live `api.telegram.org` `ok:false` error handling, and cross-channel regression |
| `docs/STAGE_3_1_2_TELEGRAM_WEBHOOK_REGISTRATION_REPORT.md` | This completion report |

*(Repository baseline working-tree changes from Stages 1–3.1.1 were preserved untouched; zero DB migrations and zero `.env` modifications were made.)*

---

## 3. Before vs. After Behavior

| Aspect | Before Stage 3.1.2 | After Stage 3.1.2 |
| --- | --- | --- |
| `POST /api/channels/config.php` (`telegram`) | Saved encrypted credentials to MySQL and immediately returned `HTTP 200` without contacting Telegram | Saves encrypted credentials, then calls `https://api.telegram.org/bot<TOKEN>/setWebhook?url=<WEBHOOK_URL>&secret_token=<SECRET>` using the decrypted/submitted token |
| Webhook URL passed | None | Uses validated `#tgWebhookUrl` (`webhook_url` field from UI) or falls back to `https://` `APP_URL` / request host + `/api/channels/telegram/webhook.php` |
| Telegram returns `ok: false` | Never called | `config.php` records `health_status = 'error'` + `last_error`, logs safe description, returns `HTTP 422` `{ success: false, webhook_registered: false, error: "..." }`; frontend displays error toast and keeps modal open |
| Telegram returns `ok: true` | Never registered automatically | Marks `health_status = 'healthy'`, returns `HTTP 200` `{ success: true, webhook_registered: true, webhook_url: "..." }` |
| Raw token handling | Encrypted at rest via `CryptoService` | Remains encrypted at rest via `CryptoService`; scrubbed (`[REDACTED]`) from logs, DB `last_error`, and API responses |
| Messenger / Instagram / WhatsApp | Separate save flows | Untouched and unaffected |

---

## 4. Test Results (`PASS` / `FAIL` / `BLOCKED` / `MOCKED`)

| Check / Suite | Classification | Result | Exact Details |
| --- | --- | --- | --- |
| `php -l` (`TelegramService.php`, `config.php`, `test_stage3_1_2_telegram_webhook.php`) | **PASS** | `0` syntax errors | Verified after final edit |
| `node --check` (`channels.js`, `test_omnichannel_suite.js`) | **PASS** | Exit `0` | Verified after final edit |
| `tests/test_stage3_1_2_telegram_webhook.php` Check 1 (`TelegramService::setWebhookDetailed` `ok: true`) | **PASS (MOCKED)** | Passed | Injected HTTP transport spy confirmed exact `https://api.telegram.org/bot<TOKEN>/setWebhook?url=...&secret_token=...` call with raw token and `ok: true` handling |
| `tests/test_stage3_1_2_telegram_webhook.php` Check 2 (`TelegramService::setWebhookDetailed` `ok: false`) | **PASS (MOCKED)** | Passed | Injected transport returned `ok: false` with token echoed in description; verified `ok=false` return and `[REDACTED]` scrubbing |
| `tests/test_stage3_1_2_telegram_webhook.php` Checks 3–5 (HTTP `config.php` invalid URL, initial save, re-save omitting token) | **PASS (MOCKED Telegram provider via `mock_` token)** | Passed | `422` on `javascript:` URL; `200` + `webhook_registered: true` + `enc:v1:` at rest on initial save; `200` + `bot_id` updated + decrypted token reused on re-save |
| `tests/test_stage3_1_2_telegram_webhook.php` Check 6 (LIVE `api.telegram.org` `setWebhook` on non-mock token + HTTPS URL) | **PASS (LIVE)** | Passed | Real HTTPS request sent to `api.telegram.org`; live Telegram `ok: false` response detected, marked `health_status = 'error'`, returned `HTTP 422` `{ success: false, webhook_registered: false }` with zero raw token in response or `last_error` |
| `tests/test_stage3_1_2_telegram_webhook.php` Checks 7–8 (WhatsApp save & secret masking) | **PASS** | Passed | WhatsApp returned `HTTP 200`; `GET /api/channels/config.php` emitted zero plaintext tokens |
| Live Telegram `setWebhook` returning `ok: true` with real BotFather token & public HTTPS tunnel | **BLOCKED** | Not executed | No valid BotFather token or live public HTTPS staging domain was configured/supplied in the test environment |
| `tests/test_stage3_1_1_remediation.php` | **PASS** | `32 PASS, 0 FAIL` | All Stage 3.1.1 Messenger HMAC, 24h window, OAuth/CSRF, and Telegram config regression checks passed |
| `tests/test_stage1_multichannel_foundation.php` | **PASS** | `45/45 PASSED` | Queue, dedup, worker, WhatsApp/Telegram webhook, and document-worker isolation passed |
| `tests/test_stage1_runtime_acceptance.php` | **PASS** | `24/24 PASSED` | Live daemon worker, Redis outage fallback, WhatsApp/Telegram RAG, zero secret leaks passed |
| `tests/test_stage2_instagram_direct.php` | **PASS** (`1 BLOCKED`) | `29 PASS, 0 FAIL, 1 BLOCKED` | Instagram flow unaffected; live Meta credential check blocked by placeholder `.env` App ID |
| `tests/test_stage3_1_facebook_messenger.php` | **PASS** (`1 BLOCKED`) | `30 PASS, 0 FAIL, 1 BLOCKED` | Messenger flow unaffected; live Meta credential check blocked by placeholder `.env` App ID |
| `tests/test_omnichannel_suite.js` (isolated temp tenant) | **PASS** (`MOCKED` Telegram token fixture) | `20/20 PASSED` | Legacy CRUD, token masking, WhatsApp/Telegram webhooks, and disconnect passed |

---

## 5. Confirmation That Other Channels Are Unaffected

- **Messenger & Instagram:** Neither `public/dashboard/channels/js/channels.js` (which routes IG/Messenger saves to `/api/channels/{channel}/status.php`) nor `public/api/channels/config.php` lines 114–131 / `app/Services/Channels/MetaOAuthService.php` / `webhook.php` were altered; Stage 2 (`29/29` non-Meta checks) and Stage 3.1 (`30/30` non-Meta checks) passed in full.
- **WhatsApp:** `public/api/channels/config.php` leaves the `whatsapp` branch and response untouched; Stage 1 (`45/45`, `24/24`), Stage 3.1.2 Check 7, and legacy `test_omnichannel_suite.js` (`20/20`) all passed.
- **Slack & Email:** Remain disabled / `coming_soon`.

---

## 6. Remaining Limitations

1. Telegram's Bot API strictly requires a **public `https://` URL** with a trusted TLS certificate when registering a live webhook. Saving a real BotFather token while browsing locally over `http://127.0.0.1:8080` will now truthfully surface Telegram's `ok: false` error (`Bad Request: bad webhook: HTTPS url must be provided for webhook`) instead of falsely showing success.
2. Live `ok: true` verification against `api.telegram.org` with an active BotFather token and public HTTPS callback URL was not executed here because no live BotFather token was provided.
