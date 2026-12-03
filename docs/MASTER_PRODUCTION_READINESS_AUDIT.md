# MASTER PRODUCTION READINESS AUDIT — Monk IT X AI Chatbot SaaS

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Audit Date:** 2026-11-28  
**Audit Mode:** Strictly Read-Only (Stage 0 boundary observed; zero code, `.env`, DB, or container mutations performed)  

---

## 1. Executive Summary

- **Production Readiness Classification:** **NOT READY FOR STAGING**
- **Overall Project Status:** The application has a substantial, well-structured PHP 8.3 + MySQL 8.0 + Qdrant + Ollama + Nginx SaaS codebase with 65 database tables (migrations `001`–`040` applied), 270 PHP files (`0` lint errors), 47 frontend JS files (`0` syntax errors), encrypted DB secrets (`0` unencrypted rows), and live local health across DB, Qdrant, and Ollama (`/api/health.php` HTTP `200`). However, **critical runtime, email, Docker production packaging, and hygiene blockers** prevent safe staging or production deployment right now.

### Critical Blockers (Must Fix Before Staging/Production)
1. **P0 — Live SMTP Port/Encryption Mismatch in `.env`:** `.env` currently sets `MAIL_PORT=587` together with `MAIL_ENCRYPTION=ssl`. `MailService::sendSmtpSocket()` (`app/Services/MailService.php:492-493`) treats `ssl` as implicit TLS (`ssl://host:587`), which fails against standard STARTTLS port `587` (`tls` + `587` or `ssl` + `465`).
2. **P0 — Production Docker Compose & Image Not Reproducible / Broken HTTPS:**
   - `docker-compose.prod.yml` publishes `443:8443`, but `docker/nginx/default.conf` only listens on `8080` (no `8443` SSL server block or TLS certificates).
   - `docker-compose.prod.yml` defines `mysql`, `qdrant`, and `ollama` without initialization `environment` / `env_file` credentials.
   - `docker/php/Dockerfile` does not copy `composer.json`/`composer.lock` or run `composer install --no-dev`, relying on host-mounted `vendor/`.
3. **P0 — Missing `.dockerignore` & Root-Level Secret/Artifact Exposure Risk:** No `.dockerignore` exists, and `docker-compose.prod.yml` bind-mounts `.:/var/www/html:ro`, pulling `.env`, `tests/`, `storage/backups/`, `tmp/`, browser profiles (`temp_edge_*`), screenshots, and internal audit docs into the container context.
4. **P0 — Development/Tunnel Values in Current `.env`:** `APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=https://vip-folders-studied-pair.trycloudflare.com`, and `PAYMENT_GATEWAY_MODE=test` are active.
5. **P1 — Three Fatal `TypeError` Bugs in `MailService.php`:** `sendWelcome()` (line 240), `sendPasswordChangedAlert()` (line 271), and `sendBillingInvoice()` (line 356) pass boolean `true` as argument 5 (`?string $textBody`) to `sendRaw()` under `declare(strict_types=1)`.
6. **P1 — Missing Background Worker Services:** `bin/automation-worker.php` and `bin/sla-monitor.php` have no service/scheduler definitions in `docker-compose.yml` or `docker-compose.prod.yml`.
7. **P1 — Exposed Backup File Outside Nginx Deny Rule:** `public/api/chat-stream.php.backup` contains a hardcoded fallback password `'chatbot_password'` and does **not** match Nginx's `.backup-` deny regex (`location ~* (test\.html|\.backup-)`).

### Immediate Next Actions
1. Align `.env` SMTP `MAIL_PORT`/`MAIL_ENCRYPTION` (`587`/`tls` or `465`/`ssl`) and fix the 3 `MailService::sendRaw()` call sites.
2. Remove `public/api/chat-stream.php.backup` (and other `.backup*` files) and harden `docker/nginx/default.conf` against `.backup` / `.bak` / `.sql`.
3. Add `.dockerignore`, fix `docker/php/Dockerfile` Composer install, add TLS/HTTPS (`8443`) + worker services to `docker-compose.prod.yml`.
4. Rotate any credentials previously exposed in local `.env` / chat logs before production go-live.

---

## 2. Project Inventory

| Path | Actual Role | Module / Area | Production Required? | Sensitive? | Notes |
|---|---|---|---|---|---|---|
| `app/Auth/` (`AdminAuth.php`, `SaaSAuth.php`) | Session auth, RBAC, CSRF, `session_version` | Core Auth | **Yes** | High | Contains `SaaSAuth.php.backup-before-bot-access` (remove). |
| `app/Config/` (`Config.php`, `SystemSettingsRegistry.php`) | Env loader & 16-category settings registry | Config Engine | **Yes** | Medium | `Config::get()` checks `getenv()` before `.env`. |
| `app/Database/Database.php` | PDO MySQL connection singleton | Database | **Yes** | High | Has `'chatbot_password'` default fallback. |
| `app/Logging/Logger.php` | Structured JSON/app logging & PII masking | Telemetry | **Yes** | Low | — |
| `app/Security/` (`CryptoService.php`, `RateLimiter.php`, `WidgetSecurity.php`) | AES-256-GCM encryption, rate limits, CORS/origin | Security | **Yes** | High | `CryptoService` uses `APP_ENCRYPTION_KEY`. |
| `app/Services/` (33 service classes) | Billing, RAG, Ollama, Qdrant, Mail, Settings, Team, Webhooks, Automation, Channels | Business Logic | **Yes** | High | Core SaaS services. |
| `public/` | Nginx document root: marketing pages, `/login/`, `/signup/`, `/forgot-password/`, `/reset-password/`, `/invite/`, `/pricing/`, `/onboarding/`, `/dashboard/`, `/admin/`, `widget.js` | Frontend & APIs | **Yes** | Medium | Exclude `widget-sandbox.html`, `admin/widget-live-test.html`, `*.backup*`. |
| `public/api/` | REST & SSE endpoints (`/api/auth/*`, `/api/settings/*`, `/api/team/*`, `/api/billing/*`, `/api/admin/*`, `/api/chat.php`, `/api/chat-stream.php`, `/api/health.php`, `/api/v1/*`, `/api/widget/*`) | Backend API | **Yes** | High | `chat-stream.php.backup` must be removed. |
| `bin/` (`automation-worker.php`, `sla-monitor.php`, `backup.php`, `migrate-encrypt-secrets.php`) | CLI daemons, backups, secret encryption | Ops / Workers | **Yes (selective)** | High | Workers need Compose/cron scheduling. |
| `database/migrations/` (`001`–`040`), `database/migrate.php`, `database/schema.sql` | Schema definitions & migration runner | DB Setup | **Deploy-time only** | Low | All 40 migrations `APPLIED` in `schema_migrations`. |
| `docker/` (`nginx/default.conf`, `php/Dockerfile`, `php/php.ini`, `php/www.conf`) | Container web/PHP configuration | Infrastructure | **Yes** | Low | Missing `8443` TLS block & Composer build. |
| `docker-compose.yml`, `docker-compose.prod.yml` | Local & production Compose specs | Infrastructure | **Deploy-time** | Medium | `prod.yml` incomplete for MySQL/HTTPS/workers. |
| `vendor/` | Composer dependencies (`smalot/pdfparser`, Symfony polyfills) | Dependencies | **Yes (built)** | No | Ignored by Git; not built in `Dockerfile`. |
| `storage/` (`documents/`, `uploads/`, `exports/`, `logs/`, `cache/`, `backups/`) | Persistent runtime files, logs, caches, DB dumps | Runtime Volume | **Mount empty/persistent** | **Critical** | Never package local `storage/` contents into release. |
| `tests/`, root `test_*.js`, `scripts/` | Automated & manual test/utility scripts | Dev/CI Only | **No** | Medium | Must never be deployed. |
| `docs/`, `reports/`, root `*.md`, `*.png`, `tmp/`, `temp_edge_*`, `tmp_env_check.php` | Audits, screenshots, browser profiles, scratch files | Dev/Agent Only | **No** | Medium | Clean up / exclude via `.dockerignore`. |

---

## 3. Functional Status Matrix

| Module | Status | Evidence | Missing / Broken Work | Severity |
|---|---|---|---|---|
| **Marketing Website** (`public/index.php`, `pricing/`, `about/`, `features/`, `integrations/`, `contact/`, `faq/`, `terms/`, `privacy/`) | Implemented (static/PHP dynamic plans) | `public/index.php` loads active plans from `BillingService::getPlans()`. | Live production domain & browser E2E not verified here. | **P2** |
| **Signup / Login / OTP / Password Reset** (`public/api/auth/*`) | Implemented; **live SMTP broken** | `signup.php`, `login.php`, `send-otp.php`, `verify-otp.php` enforce OTPs & `session_version`. | `.env` has `MAIL_PORT=587` + `MAIL_ENCRYPTION=ssl` mismatch; `sendWelcome` & `sendPasswordChangedAlert` have `TypeError`. | **P0** |
| **Firebase Google Auth** (`public/api/auth/firebase-config.php`, `google-login.php`, `FirebaseAuthService.php`, `public/js/firebase-google-auth.js`) | Implemented; **external console NOT VERIFIED** | Reads `.env` `FIREBASE_*`; verifies RS256 JWTs against Google X.509 certs. | Live browser OAuth popup & Firebase Console authorized domains not verified. | **P1** |
| **Customer Workspace & Settings** (`public/dashboard/*`, `/api/settings/*`, `/api/team/*`) | Implemented | 9-section Settings UI, 7-role RBAC, 10-category notifications, sessions, exports, 72h deletion queue. | SMS verification intentionally returns `501 SMS_PROVIDER_UNCONFIGURED`. | **INFO** |
| **Billing & Razorpay** (`BillingService.php`, `BillingConfig.php`, `RazorpayClient.php`) | Implemented in `test` mode | Checkout, GST snapshots, webhook HMAC verification present. | `PAYMENT_GATEWAY_MODE=test`; live Razorpay keys & `sendBillingInvoice()` `TypeError` (line 356). | **P1** |
| **Super Admin Portal** (`public/admin/*`, `/api/admin/*`) | Implemented with health UI defect | `AdminAuth`, 16-category settings UI, tenant/user/billing/knowledge management. | `public/api/admin/integrations/index.php:152-154` reads legacy `SMTP_*` env vars and hardcodes `healthy: true`; `/admcp` route not present in repo (external proxy/owner mapping **REQUIRES OWNER CONFIRMATION**). | **P1** |
| **AI / RAG & Streaming** (`chat.php`, `chat-stream.php`, `RAGService.php`, `OllamaService.php`, `QdrantService.php`) | Implemented & locally healthy | `/api/health.php` reports Qdrant (`92ms`) & Ollama (`3 models`, `143ms`) `ok`; SSE concurrency locking hardened. | Document ingestion runs synchronously inside HTTP request (timeout risk on large PDFs); no worker queue for ingestion. | **P2** |
| **Automation & SLA Workers** (`bin/automation-worker.php`, `bin/sla-monitor.php`) | Scripts complete; **not scheduled** | CLI scripts process `AutomationEngine` & `SLAService`. | Missing worker/cron containers in `docker-compose.yml` & `docker-compose.prod.yml`. | **P1** |

---

## 4. Hardcoded Credentials & Secret Audit

*(No actual secret values are printed.)*

| File | Line | Credential / Config Type | Value Classification | Active? | Scope | Required in `.env`? | Severity | Recommended Remediation |
|---|---|---|---|---|---|---|---|---|
| `.env` | All | DB, Encryption, Razorpay, SMTP, Firebase Web | Real/Test Secrets | **Yes** | Backend & Web | Yes | **P0** | Rotate credentials exposed in prior chat/logs; switch to production values for deploy. |
| `app/Database/Database.php` | 27 | `DB_PASSWORD` default fallback (`********`) | Local dev default | Fallback | Backend | Yes (`DB_PASSWORD`) | **P1** | Fail closed in production if `DB_PASSWORD` is empty instead of falling back to dev password. |
| `bin/backup.php` | 52 | `DB_PASSWORD` default fallback (`********`) | Local dev default | Fallback | CLI Ops | Yes (`DB_PASSWORD`) | **P2** | Fail closed if `DB_PASSWORD` is missing. |
| `public/api/chat-stream.php.backup` | 91 | `DB_PASSWORD` hardcoded (`********`) | Old backup artifact | Dead file (web-reachable!) | `public/api/` | N/A | **P0** | Delete `public/api/chat-stream.php.backup` immediately; Nginx `.backup-` rule misses `.backup`. |
| `docker-compose.yml` | 33–36 | `MYSQL_USER`, `MYSQL_PASSWORD`, `MYSQL_ROOT_PASSWORD` | Local dev defaults | Active (local) | Docker | Yes (prod) | **P2** | Keep local only; parameterize in `docker-compose.prod.yml` via `.env`. |
| `database/migrations/018_admin_roles_and_sub_admins.sql` | 6 | Admin seed email (`monkitx@gmail.com`) | Seed identifier | Migration | DB | No | **INFO** | Expected migration seed; ensure production admin emails are managed securely. |
| `public/api/admin/integrations/index.php` | 152–154 | Fallback `smtp.gmail.com` / `support@monkitx.com` | Legacy fallback | Active (Admin UI) | Backend | Yes (`MAIL_*`) | **P2** | Replace legacy `SMTP_*` env reads with `SystemSettingsService::resolveProviderConfig('smtp')`. |
| `app/Services/MailService.php` & `SystemSettingsService.php` | 35–36, 1002–1003 | Fallback `no-reply@monkitx.com` / `Monk IT X` | Default sender | Fallback | Backend | Yes (`MAIL_FROM_*`) | **INFO** | Safe default when `MAIL_FROM_ADDRESS` is unset. |

*Note:* Repository scan found **0** Firebase Admin private keys (`BEGIN PRIVATE KEY`), **0** `service-account*.json`, **0** hardcoded Razorpay `rzp_live_`/`rzp_test_` keys, and **0** hardcoded `AIzaSy...` Firebase API keys in source code.

---

## 5. Firebase Audit

- **Intended Project (`.env`):** `FIREBASE_PROJECT_ID=chat-widget-54e75`, `FIREBASE_AUTH_DOMAIN=chat-widget-54e75.firebaseapp.com`, `FIREBASE_STORAGE_BUCKET=chat-widget-54e75.firebasestorage.app` (`FIREBASE_MEASUREMENT_ID` unset).
- **Frontend Target:** `public/js/firebase-google-auth.js` fetches `/api/auth/firebase-config.php` (`cache: 'no-store'`), which reads `Config::get('FIREBASE_*')`.
- **Backend Verifier Target:** `app/Services/FirebaseAuthService.php` reads `Config::get('FIREBASE_PROJECT_ID')` and verifies RS256 signatures via Google SecureToken X.509 certificates (`CERTS_URL`). No Firebase Admin SDK or private keys are used.
- **Old Testing References:** **0** old project IDs (`chatbot-167dc`) remain in `app/`, `public/`, `tests/`, or `docs/`.
- **Dynamic Links:** Not used (`0` occurrences of `page.link`, `firebasedynamiclinks`, `dynamicLinkDomain`).
- **Production Readiness:** **NOT VERIFIED externally.** Code & runtime config resolution match `.env`, but Google Sign-In provider enablement, Authorized Domains (`localhost` + production domain), and API key HTTP referrer restrictions in Firebase/Google Cloud Console are **NOT VERIFIED** (requires manual owner confirmation).

---

## 6. SMTP Audit

- **Current `.env` Configuration:** `MAIL_ENABLED=true`, `MAIL_HOST` (set, len=14), `MAIL_PORT=587`, `MAIL_USERNAME` (set, len=17), `MAIL_PASSWORD` (set, len=16), `MAIL_ENCRYPTION=ssl`, `MAIL_FROM_ADDRESS` (set, len=17), `MAIL_FROM_NAME="Monk IT X"`, `MAIL_TIMEOUT` (unset, defaults to 15s).
- **Confirmed Blocker:** `MAIL_PORT=587` with `MAIL_ENCRYPTION=ssl` is incompatible in `MailService::sendSmtpSocket()` (`$useImplicitTls = $encryption === 'ssl' || $port === 465`), which forces implicit SSL on port 587 instead of STARTTLS (`MAIL_ENCRYPTION=tls`). Live SMTP delivery with current `.env` is **NOT VERIFIED** (broken by this mismatch).
- **Confirmed Code Defects:** `MailService::sendWelcome()` (line 240), `sendPasswordChangedAlert()` (line 271), and `sendBillingInvoice()` (line 356) pass boolean `true` as `?string $textBody` to `sendRaw()`, which will throw `TypeError` at runtime.
- **Admin UI Defect:** `public/api/admin/integrations/index.php:152-165` reads `SMTP_HOST`/`SMTP_PORT`/`SMTP_FROM_EMAIL` instead of `MAIL_*` and hardcodes `healthy: true`.
- **Security Controls Preserved:** OTPs are bcrypt-hashed (`email_verifications.token`), 5-minute TTL, max 3 attempts, 60s `FOR UPDATE` cooldown, and redacted from `mail.log`.

---

## 7. Environment Variable Matrix

| Variable Name | Required | Used By | Source File(s) | Present in `.env` | Hardcoded Elsewhere | Prod Required | Secret | Status |
|---|---|---|---|---|---|---|---|---|
| `APP_ENV` | Yes | Backend | `Config.php`, `OnboardingService.php`, `health.php` | Yes (`local`) | Default `'local'` | Yes (`production`) | No | **Incorrect (local)** |
| `APP_DEBUG` | Yes | Backend | `Config.php`, `SystemSettingsRegistry.php` | Yes (`true`) | No | Yes (`false`) | No | **Incorrect (true)** |
| `APP_URL` | Yes | Backend | `MailService.php`, `admin/users/index.php` | Yes (`trycloudflare`) | Default `localhost:8080` | Yes (prod URL) | No | **Incorrect (tunnel)** |
| `APP_ENCRYPTION_KEY` | Yes | Backend | `CryptoService.php` | Yes (len=51) | No | Yes | **Yes** | Complete (rotate if exposed) |
| `APP_KEY` | Optional | Backend | `chat.php`, `chat-stream.php` | Empty | No | Optional | **Yes** | Complete (optional) |
| `TRUSTED_PROXIES` | Recommended | Backend | `RateLimiter.php` | **No** | No | Yes (behind LB) | No | **Missing** |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE` | Yes | Backend/Ops | `Database.php`, `bin/backup.php` | Yes | Defaults (`mysql`, `3306`, `chatbot`) | Yes | No | Complete |
| `DB_USERNAME`, `DB_PASSWORD` | Yes | Backend/Ops | `Database.php`, `bin/backup.php` | Yes | **Yes (`Database.php:27`, `backup.php:52`, `chat-stream.php.backup:91`)** | Yes | **Yes** | **Hardcoded fallback** |
| `QDRANT_HOST`, `QDRANT_PORT` | Yes | Backend | `QdrantService.php`, `health.php` | Yes | Defaults (`qdrant`, `6333`) | Yes | No | Complete |
| `OLLAMA_HOST`, `OLLAMA_PORT` | Yes | Backend | `OllamaService.php`, `EmbeddingService.php` | Yes | Defaults (`ollama`, `11434`) | Yes | No | Complete |
| `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET` | Yes (billing) | Backend | `SystemSettingsService.php`, `BillingConfig.php` | Yes (test) | No | Yes (live) | **Yes** | **Test mode** |
| `PAYMENT_GATEWAY_ENABLED`, `PAYMENT_GATEWAY_MODE`, `PAYMENT_CURRENCY` | Yes | Backend | `SystemSettingsService.php`, `BillingConfig.php` | Yes (`true`, `test`, `INR`) | Defaults | Yes (`live`) | No | **Test mode** |
| `MAIL_ENABLED` | Yes | Backend | `SystemSettingsService.php`, `login.php`, `signup.php` | Yes (`true`) | Default `false` | Yes | No | Complete |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Yes | Backend | `SystemSettingsService.php`, `MailService.php` | Yes | `no-reply@monkitx.com` fallback | Yes | **Yes** | Complete (rotate if exposed) |
| `MAIL_PORT`, `MAIL_ENCRYPTION` | Yes | Backend | `SystemSettingsService.php`, `MailService.php` | Yes (`587`, `ssl`) | Defaults (`587`, `tls`) | Yes | No | **Incorrect (587+ssl mismatch)** |
| `MAIL_TIMEOUT` | No | Backend | `SystemSettingsService.php`, `MailService.php` | Empty | Default `15` | Optional | No | Complete |
| `MAIL_VERIFICATION_REQUIRED` | Yes | Backend | `login.php`, `signup.php`, `SystemSettingsService.php` | Yes (`true`) | Default `true` | Yes | No | Complete |
| `FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_PROJECT_ID`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_APP_ID` | Yes (Google Auth) | Backend & Web | `firebase-config.php`, `FirebaseAuthService.php` | Yes (`chat-widget-54e75`) | No | Yes | Partial (`apiKey` public) | Complete (console unverified) |
| `FIREBASE_MEASUREMENT_ID` | No | Web | `firebase-config.php` | Empty | No | Optional | No | Complete |
| `GOOGLE_CLIENT_ID` | Optional | Backend | `google-login.php:381` | **No** | No | Optional | No | **Missing (if raw Google OAuth used)** |
| `WHATSAPP_APP_SECRET`, `WHATSAPP_REQUIRE_SIGNATURE` | Conditional | Backend | `channels/whatsapp/webhook.php` | **No** | No | Conditional | **Yes** | **Missing (if WhatsApp used)** |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_FROM_EMAIL` | **Obsolete** | Admin UI | `public/api/admin/integrations/index.php` | No | `'smtp.gmail.com'` | Remove usage | No | **Incorrect variable names** |

---

## 8. Production Deployment File Manifest

| Path | Category | Production Required? | Reason | Sensitive? |
|---|---|---|---|---|
| `app/`, `public/` (excluding test/backup files), `vendor/` (built via Composer), `composer.json`, `composer.lock` | **A — Required for Production** | **Yes** | Application runtime, APIs, auth, services, frontend assets, dependencies. | Partial (`app/Config`, `app/Security`) |
| `bin/automation-worker.php`, `bin/sla-monitor.php`, `bin/backup.php`, `bin/migrate-encrypt-secrets.php` | **A — Required (Ops/Workers)** | **Yes (selective)** | Background queue/SLA processing, backups, encryption check. | High (`backup.php` handles DB) |
| `docker/nginx/default.conf`, `docker/php/Dockerfile`, `docker/php/php.ini`, `docker/php/www.conf`, `docker-compose.prod.yml` | **A/B — Infrastructure** | **Yes (fix first)** | Container build & runtime orchestration (requires TLS, Composer, MySQL env fixes). | Low |
| `database/migrations/`, `database/migrate.php`, `database/schema.sql` | **B — Build/Deploy-Time Only** | **Deploy-time only** | Run during release migration step; not needed in web container. | Low |
| `tests/`, root `test_*.js`, `scripts/`, `reports/`, `docs/` | **C — Dev / Testing / Docs** | **No** | Test suites, diagnostic scripts, internal audits/reports. | Medium (discloses internals) |
| `.env`, `.git/`, `.devcontainer/`, `storage/backups/`, `storage/logs/`, `storage/cache/`, `tmp/`, `temp_edge_*`, `tmp_env_check.php`, `*.png`, `customer-kb-test.txt`, `saas-kb-test.txt`, `qdrant-collection.json` | **D — Must Never Be Deployed** | **NO (CRITICAL)** | Secrets, local DB dumps, browser profiles, logs, scratch files. Inject `.env` securely on host. | **Critical** |
| `app/Auth/SaaSAuth.php.backup-before-bot-access`, `database/schema.sql.backup-lead-status`, `public/widget.js.backup-lead-phase`, `public/api/admin-bots.php.backup-db-namespace`, `public/api/admin-stats.php.backup-db-namespace`, `public/api/chat-stream.php.backup`, `public/widget-sandbox.html`, `public/admin/widget-live-test.html`, root `test_*.js` | **E — Obsolete / Duplicate / Backup** | **No — Remove** | Stale backup/sandbox files; `chat-stream.php.backup` leaks fallback password. | **Critical (`chat-stream.php.backup`)** |
| `database/seed_agents_fleet.php`, `storage/documents/*` (existing tenant docs), `public/admin/` vs `/admcp` mapping | **F — Requires Manual Review** | **Review** | Verify which `storage/documents/` belong to real tenants vs test runs; confirm `/admcp` proxy mapping if used in production. | Medium |

---

## 9. Docker & Infrastructure Readiness

- **Local Compose (`docker-compose.yml`):** Runs `nginx`, `php` (PHP 8.3-FPM), `mysql` (8.0), `qdrant`, `ollama`.
- **Production Compose (`docker-compose.prod.yml`) Gaps:**
  1. **Broken HTTPS:** Maps `443:8443`, while `docker/nginx/default.conf` only listens on `8080` with zero TLS/SSL configuration.
  2. **Unconfigured MySQL:** `mysql` service has no `environment:` or `env_file:` for `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`, `MYSQL_ROOT_PASSWORD` on a fresh volume.
  3. **Missing Composer Build:** `docker/php/Dockerfile` never copies `composer.json` or runs `composer install --no-dev --optimize-autoloader`.
  4. **Missing `.dockerignore`:** `docker-compose.prod.yml` mounts `.:/var/www/html:ro`, exposing `.env`, `tests/`, `storage/backups/`, `tmp/`, etc.
  5. **No Worker Services:** No container/supervisor/cron executes `bin/automation-worker.php` or `bin/sla-monitor.php`.
  6. **No Healthchecks:** None of the Compose services define `healthcheck:` blocks.

---

## 10. Database Readiness

- **Schema & Migrations:** 65 tables present in `chatbot`; `database/migrate.php status` confirms migrations `001` through `040` are `APPLIED` in `schema_migrations`.
- **Secret Encryption:** `bin/migrate-encrypt-secrets.php --check` confirms `0` unencrypted secrets (`system_settings`: 2 encrypted, `channel_integrations`: 52 encrypted / 5 empty, `webhooks`: 25 encrypted).
- **Risks:**
  - `app/Database/Database.php:27` and `bin/backup.php:52` fall back to `'chatbot_password'` if `DB_PASSWORD` is unset.
  - `storage/backups/` contains multiple `.sql` dumps and `backup_*` folders inside the repo tree.

---

## 11. Security Findings

| Severity | Type | Finding & Evidence | Remediation |
|---|---|---|---|
| **P0** | Secret Exposure Risk | `public/api/chat-stream.php.backup:91` contains hardcoded `'chatbot_password'` and is **not** blocked by Nginx's `.backup-` regex (`docker/nginx/default.conf:108`). | Delete all `*.backup*` files and update Nginx regex to block `\.(backup|bak|sql|orig|old)`. |
| **P0** | Broken Production TLS | `docker-compose.prod.yml:8` maps `443:8443` with no SSL listener in `docker/nginx/default.conf`. | Configure TLS termination (reverse proxy/ALB or Nginx SSL on 8443) and HSTS. |
| **P0** | Production Packaging | Missing `.dockerignore` + root bind-mount `.:/var/www/html:ro` in `docker-compose.prod.yml` exposes `.env`, `tests/`, `storage/backups/`, `tmp/`. | Add `.dockerignore`, bake application code into image without dev/test/backup files. |
| **P0** | Misconfigured Dev Env | `.env` has `APP_ENV=local`, `APP_DEBUG=true`, `trycloudflare.com` `APP_URL`, `PAYMENT_GATEWAY_MODE=test`, and `MAIL_PORT=587` + `MAIL_ENCRYPTION=ssl`. | Provision separate production `.env`; fix SMTP port/encryption; rotate exposed secrets. |
| **P1** | Runtime Crash (`TypeError`) | `MailService.php:240, 271, 356` pass `bool` `true` to `?string $textBody` in `sendRaw()`. | Pass `null, true` (`$textBody = null, $redactBodyInLog = true`). |
| **P1** | Hardcoded DB Fallback | `Database.php:27` & `bin/backup.php:52` fall back to `'chatbot_password'`. | Require `DB_PASSWORD` in production (throw exception if empty). |
| **P1** | Missing Workers | `automation-worker.php` & `sla-monitor.php` not orchestrated in Compose. | Add worker/cron containers in `docker-compose.prod.yml`. |
| **P2** | Stale Admin Health Check | `public/api/admin/integrations/index.php:152-165` reads `SMTP_*` instead of `MAIL_*` and hardcodes `healthy: true`. | Read `SystemSettingsService::resolveProviderConfig('smtp')` and report actual status. |
| **P2** | Synchronous Ingestion | `DocumentIngestionService` embeds PDFs inline during HTTP upload request. | Offload large ingestion jobs to async worker queue. |
| **P3** | Workspace Clutter | Root has `temp_edge_*`, `tmp/`, 14 `*.png` screenshots, ~20 `*.md` reports, `tmp_env_check.php`, `test_*.js`. | Clean up root workspace artifacts before release tagging. |
| **INFO** | Git `.env` Hygiene | `.env` is in `.gitignore`, untracked (`git ls-files .env` empty), and absent from Git history. | Maintain current `.gitignore` discipline. |

---

## 12. Missing & Incomplete Work

1. Fix `MailService::sendRaw()` argument mismatch in `sendWelcome()`, `sendPasswordChangedAlert()`, and `sendBillingInvoice()`.
2. Fix `.env` SMTP `MAIL_PORT=587` + `MAIL_ENCRYPTION=tls` (or `465` + `ssl`) and verify live delivery on staging.
3. Fix `public/api/admin/integrations/index.php` SMTP env variable names and health reporting.
4. Productionize `docker/php/Dockerfile`, `docker-compose.prod.yml`, `docker/nginx/default.conf`, and create `.dockerignore`.
5. Add worker orchestration for `bin/automation-worker.php` and `bin/sla-monitor.php`.
6. Verify Firebase Console settings (Google Sign-In enabled, Authorized Domains, API key referrers) and live Razorpay credentials/webhooks.
7. Confirm `/admcp` routing/proxy behavior in production (not defined in repo).

---

## 13. Production Deployment Checklist

- [ ] Rotate all secrets previously exposed in dev `.env` / chat logs (DB, SMTP, Razorpay, `APP_ENCRYPTION_KEY` via controlled re-encryption).
- [ ] Provision clean production `.env` (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<domain>`, `PAYMENT_GATEWAY_MODE=live`, `TRUSTED_PROXIES`, matching `MAIL_PORT` + `MAIL_ENCRYPTION`).
- [ ] Delete all `*.backup*`, `tmp_env_check.php`, `temp_edge_*`, `tmp/`, and root test/screenshot artifacts.
- [ ] Add `.dockerignore` and harden `docker/nginx/default.conf` (block `\.backup`, `\.sql`, `\.env`; configure HTTPS/TLS).
- [ ] Fix `MailService.php` lines 240, 271, 356 and `integrations/index.php` lines 152–165.
- [ ] Update `docker/php/Dockerfile` (`composer install --no-dev`) and `docker-compose.prod.yml` (MySQL env, worker services, healthchecks).
- [ ] Verify Firebase Console Authorized Domains and Google Sign-In provider for `chat-widget-54e75`.
- [ ] Run `database/migrate.php status` and `bin/migrate-encrypt-secrets.php --check` on staging before cutover.

---

## 14. Recommended Implementation Roadmap

*(Read-only plan — not executed.)*

- **Stage A — Critical Security & Credential Issues:** Delete `*.backup*` files (`public/api/chat-stream.php.backup`, etc.); harden `docker/nginx/default.conf` deny regex; remove `'chatbot_password'` fallback in `Database.php` & `backup.php` for production; rotate exposed secrets.
- **Stage B — Configuration & Environment Cleanup:** Fix `MAIL_PORT`/`MAIL_ENCRYPTION` pairing; create `.dockerignore`; clean root `temp_edge_*`, `tmp/`, `tmp_env_check.php`, `*.png`, `*.md` scratch files; prepare production `.env` template.
- **Stage C — Missing Backend Functionality:** Fix 3 `MailService::sendRaw()` `TypeError` calls (`MailService.php:240, 271, 356`); fix `public/api/admin/integrations/index.php:152-165` (`MAIL_*` + real status); add worker containers for `automation-worker.php` and `sla-monitor.php`.
- **Stage D — Frontend & Integration Verification:** Verify `/admcp` routing requirement with owner; verify Firebase Console Authorized Domains and live Google Sign-In in browser.
- **Stage E — Testing & Verification:** Execute full PHP/Node regression suites in an isolated staging environment; run live controlled email, Razorpay webhook, and RAG ingestion tests.
- **Stage F — Controlled Staging Readiness:** Build production Docker image (`Dockerfile` with Composer `--no-dev`), deploy `docker-compose.prod.yml` with TLS to staging, verify `/api/health.php`, workers, and backups.
- **Stage G — Production Deployment Readiness:** Final security sign-off, DNS/SSL cutover, monitoring/alerting activation, and zero-downtime release.

---

### Verification Status Summary (Stage 12)
- `php -l` across `app/`, `bin/`, `public/api/`: **PASS** (`270 / 270`, `0` failed)
- `node --check` across `public/**/*.js`: **PASS** (`47 / 47`, `0` failed)
- `bin/migrate-encrypt-secrets.php --check`: **PASS** (`0` unencrypted secrets)
- `database/migrate.php status`: **PASS** (`001`–`040` all `APPLIED`)
- `GET /api/health.php`: **PASS** (`200`, DB/Qdrant/Ollama/storage `ok`, `environment: local`)
- Live SMTP delivery (`587` + `ssl` mismatch): **NOT VERIFIED / BROKEN IN CURRENT `.env`**
- Live Firebase Google OAuth popup & Razorpay live mode: **NOT VERIFIED** (requires external console/credentials)
