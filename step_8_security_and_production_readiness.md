# STEP 8 — SECURITY AND PRODUCTION READINESS ASSESSMENT

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Assessment Date:** 2026-11-12  
**Readiness Classification:** `READY FOR CONTROLLED STAGING` (**Blockers remain for direct Production launch**)

---

## 1. Security Audit Matrix (Workstream F)

| Severity | Component | Finding & Evidence | Remediation Status |
| :--- | :--- | :--- | :--- |
| **Critical** | `public/api/admin/{users,agents,knowledge,tenants,support,audit}` & legacy `admin-{bot,api-key,domains}.php` | Endpoints call `AdminAuth::requireLogin()` without `AdminAuth::requireSuperAdmin()` (except `tenants/index.php` `delete_tenant`) and without `AdminAuth::requireCsrfToken()`. Any active `sub_admin` can create/delete users/bots/tenants. | **Open Hardening Blockers for multi-admin production** (`admin/settings/index.php` `POST` **Fixed in Step 8**). |
| **Critical** | `public/api/auth/google-login.php` | Previously left `aud` validation empty, did not reject `email_verified=false`, and fell back null-org users into `organization_id = 1`. | **FIXED in Step 8** (enforces `email_verified`, checks `aud` vs `GOOGLE_CLIENT_ID`/`FIREBASE_PROJECT_ID`/`FIREBASE_MESSAGING_SENDER_ID`, rejects null org with `HTTP 403`). |
| **High** | `public/api/chat-stream.php:100-115` & `forms/submit.php:48-52` | Accepts numeric `bot_id` without `api_key` when `Origin` header is absent (intentionally used by internal onboarding/preview tests). External bots are enumerable by sequential ID if `api_key` is omitted. | **Documented Risk** — require signed preview token or session auth when `api_key` is omitted before exposing publicly. |
| **High** | `public/api/auth/verify-otp.php` | Lacked `RateLimiter`, lacked `type` allowlist, unconditionally set `status='active'` (allowing suspended accounts to unlock), and returned raw exception message. | **FIXED in Step 8** (`RateLimiter` 10/300s, `type` allowlist, blocks `suspended`/`deleted` accounts with `403`, generic error JSON). |
| **High** | `docker/nginx/default.conf:97` & `.backup-*` files | Nginx extension regex `$` missed `.backup-db-namespace`, `.backup-lead-phase`, `.backup-corruption` in `public/`. | **FIXED in Step 8** (`(-|$)` regex + Nginx reloaded; verified HTTP `403`). Recommend deleting stale `.backup-*` & `public/*widget*test.html` files before cutover. |
| **High** | Legacy mutating APIs (`team`, `settings`, `agents`, `leads`, `contacts`, `webhooks`, `knowledge`, `admin/users`, `admin/tenants`) | Omission of `requireCsrfToken()` on older non-billing endpoints (`SameSite=Lax` cookie mitigation applies to cross-site POSTs). | **Open Hardening Item** — roll out `X-CSRF-Token` consistently across legacy dashboard JS controllers + backend endpoints. |
| **High** | `app/Services/WebhookService.php:78-104`, `OnboardingService.php:893`, `MailService.php:454` | `WebhookService` uses `gethostbyname()` (IPv4 only, skips AAAA/IPv4-mapped IPv6, whitelists `.ngrok-free.app` etc.); `OnboardingService` and `MailService` pass TLS verify-false flags for local testing. | **Production Blocker** — enforce A+AAAA DNS SSRF checks matching `WebScraperService`, remove mock webhook host exemptions outside `local`/`testing`, enable strict TLS verification in production. |
| **High** | `public/api/channels/whatsapp/webhook.php` & `telegram/webhook.php` | WhatsApp POST omits `X-Hub-Signature-256` verification; Telegram falls back to `ORDER BY ci.id DESC LIMIT 1` when `?token=` is omitted. | **Production Blocker** — enforce Meta `X-Hub-Signature-256` and require Telegram secret token header/param without DB fallback. |
| **Medium** | `docker/php/Dockerfile`, `docker-compose.yml`, legacy `public/api/admin-*.php` & `chat.php` | `admin-login.php`, `admin-delete-document.php`, `admin-list-documents.php`, `admin-upload-document.php`, `chat.php` hardcode PDO creds; `docker-compose.yml` publishes `:6333` Qdrant & `:11434` Ollama to host. | **Production Blocker** — remove/restrict legacy `admin-*.php` & `chat.php` scripts, bind Qdrant/Ollama strictly to internal Docker network without host ports. |
| **Medium** | `public/api/knowledge/upload.php` & `admin-upload-document.php` & raw `$e->getMessage()` | `upload.php` leaked `'file'` & `'line'` (**FIXED in Step 8**). Both still allow `application/octet-stream` for `.txt`/`.md` and skip MIME check if `finfo` returns `false`. Global `App\Logging\ErrorHandler` missing and `App\Logging\Logger` unused. | **Partial Fix / Open Hardening** — reject unknown/binary `finfo` results, wire global `ErrorHandler`, route logs via `App\Logging\Logger`. |
| **Medium** | `docker/nginx/default.conf:24-44` | `add_header` inside `location ~* \.(css|js|...)$` and `/api/chat-stream.php` overrides server-level security headers; missing HTTPS/HSTS/CSP. | **Deployment Prerequisite** — add shared security header snippet across Nginx `location` blocks + TLS/HSTS at production ingress. |
| **Medium** | `public/api/admin/tenants/index.php:199`, `admin/users/index.php:307` | Falls back to `'Password123!'` when `admin_password` omitted; builds invite URL from `$_SERVER['HTTP_HOST']`. | **Hardening Item** — require random/user password & use `Config::get('APP_URL')`. |
| **Low** | `public/api/health.php`, `admin/overview.php` | Unauthenticated `/api/health.php` exposes `php_version` and queue/model counts and stays HTTP 200 when Qdrant/Ollama report degraded; `admin/overview.php` shows static `'Operational'` card for unconfigured Redis. | **Monitoring Hardening** — map critical dependency failures to HTTP `503` (or dedicated readiness endpoint) and remove unused Redis mock label. |

---

## 2. Workers, Monitoring & Backup Readiness (Workstream G)

- **Background Workers (`bin/automation-worker.php`, `bin/sla-monitor.php`):**
  - `bin/automation-worker.php --once` (`exit=0`) uses atomic lock claims (`AutomationEngine::processQueue`) and 5-minute stale-lock recovery.
  - `bin/sla-monitor.php --once` (`exit=0`) scanned `386` organizations in `2,851ms` without error.
  - **Gap:** `docker/php/Dockerfile` lacks `pcntl` extension (graceful signal traps inactive) and `docker-compose.yml` does **not** run continuous worker/cron containers.
- **Health & Logging (`public/api/health.php`, `storage/logs/`):**
  - Live `GET /api/health.php`: `status="healthy"`, MySQL (`19ms`), Qdrant (`26ms`), Ollama (`21ms`, 3 models), Queue (`0` pending/`0` stuck), Storage (`writable=true`).
  - `error_log = /var/log/php_errors.log` needs explicit volume/file ownership for `www-data`.
- **Backup & Recovery (`bin/backup.php`, `storage/backups/backup_20261106_111134/`):**
  - `bin/backup.php --dry-run` succeeded (`exit=0`).
  - Verified SHA-256 checksums (`sha256sum -c CHECKSUMS.sha256`): `database.sql: OK` (`2,281,789` bytes) and `storage_documents.zip: OK` (`211,944` bytes).
  - **Gap:** No `mysqldump` binary inside PHP container (uses PDO fallback lacking routines/triggers), backups are stored unencrypted on the same host filesystem, and no isolated off-server restore test was executed against a separate DB instance.

---

## 3. Explicit Production Launch Blockers

Before moving from **Controlled Staging** to **Live Production**:

1. Switch `.env` from `APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=http://localhost:8080`, `PAYMENT_GATEWAY_MODE=test` to HTTPS production domain, `APP_DEBUG=false`, strong generated secrets, and live Razorpay credentials (after staging external signoff).
2. Provision HTTPS TLS termination, HTTP->HTTPS redirect, HSTS header, and restrict Nginx `location` header inheritance; unpublish Qdrant `:6333` & Ollama `:11434` host ports.
3. Enforce WhatsApp `X-Hub-Signature-256` & strict Telegram webhook tokens, `WebScraperService`-equivalent SSRF check in `WebhookService`, and strict TLS verification in `MailService`/`OnboardingService`.
4. Install worker supervision (`systemd`/`supervisor` or dedicated Docker worker service with `pcntl`) running `bin/automation-worker.php --daemon` and cron jobs for `bin/sla-monitor.php --once` + `bin/backup.php`.
5. Configure encrypted off-server backups (S3/GCS/B2) and execute an isolated scratch-DB restore drill; delete/block `.backup-*`, legacy `admin-*.php` with hardcoded DB credentials, `public/api/chat.php`, and `public/*widget*test.html`.
6. Complete mandatory external acceptance checks (real public widget install, real cross-origin browser lead submission, real Meta/Telegram & Razorpay sandbox-to-live cutover verification).
