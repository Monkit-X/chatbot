# Master Production Readiness Audit — Evidence Snapshot

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Audit date:** 2026-11-28  
**Mode:** Read-only. No application, environment, database, Docker, provider, or deployment changes were made for this audit.  
**Evidence limits:** Static source/configuration review and PHP workspace diagnostics only. No database or container connection, external provider call, email, build, or test suite was run.

> **Verdict: NOT READY FOR STAGING**
>
> Confirmed blockers include a live SMTP port/encryption mismatch, three PHP type diagnostics in email dispatch call sites, a production Compose file that does not configure a fresh MySQL instance, a 443 mapping to a port Nginx does not listen on, and no reproducible Composer install in the image. Current environment settings also select local/debug and payment-test modes. Secrets in the local `.env` must be handled as exposed; this report deliberately omits their values.

## 1. Executive summary

### What is implemented

- The repository contains a substantial PHP SaaS application with marketing pages, customer workspace, physical Super Admin UI, API endpoints, authentication, subscription/billing code, chatbot/RAG services, migrations, and test scripts.
- Firebase configuration is read from environment settings and served by a runtime endpoint. The backend verifies signed Firebase ID tokens against Google certificates and checks issuer, audience, expiry, email verification, and Google provider claims.
- OTP, email change, password reset, Razorpay checkout/webhook verification, document upload/ingestion, Qdrant retrieval, Ollama embeddings/chat, and several worker scripts have real implementation code.
- The code includes tenant/bot checks in the public chat path, bot-scoped Qdrant queries, and validation/access checks in the Super Admin document upload path.

### Blocking / high risks

1. **SMTP configuration is incompatible:** current `.env` sets port 587 with `MAIL_ENCRYPTION=ssl`; the transport selects implicit TLS for `ssl` and attempts an SSL handshake to port 587. Use a provider-approved matching pair, then verify connectivity from the PHP container. Historical mail errors also show DNS failures and TLS handshake failures; no current live check was performed.
2. **Email callers have PHP type errors:** diagnostics report boolean argument 5 passed where `sendRaw()` requires `?string`, at three `MailService` call sites. Welcome, password-change alert, and invoice-email calls can fail before SMTP dispatch is entered.
3. **Production Compose is not bootstrappable/reproducible from a clean checkout:** MySQL has no initialization credentials/environment; the Dockerfile does not copy/install Composer dependencies while the ignored `vendor/` folder is currently present in the workspace.
4. **Production HTTPS mapping is broken:** Compose publishes host port 443 to container 8443, while the Nginx config listens only on 8080. No TLS listener/certificate configuration was found there.
5. **Current `.env` is development/test configuration:** `APP_ENV=local`, `APP_DEBUG=true`, temporary tunnel URL, and payment test mode are present; do not use this file unchanged for production.
6. **Credential exposure:** `.env` contains SMTP, database, payment, and application-encryption credentials. Secret values were exposed in earlier tool output in this chat; treat them as compromised. Rotate SMTP and payment credentials with their providers, and plan encryption-key rotation only with a verified decrypt/re-encrypt procedure. No rotation was performed.
7. **Repository/deployment contents are not safely isolated:** there is no `.dockerignore`; the production PHP service bind-mounts the repository root. The workspace includes browser-profile data, backups/dumps, logs, test assets, screenshots, and internal reports. Git tracking/history could not be verified.
8. **Operational verification is absent:** no current DB migration state, SMTP/Firebase/Razorpay connectivity, Docker readiness, or test/build result was established.

### Production readiness classification

**NOT READY FOR STAGING.** Resolve the blockers above, provision an isolated staging environment, and verify migration, email, authentication, billing, and worker behavior before reconsidering.

## 2. Project inventory

Directory-level inventory observed in the repository:

| Path | Actual role | Production relevance / sensitivity |
|---|---|---|
| `app/Auth/` | SaaS and admin session/authentication classes | Runtime-required; security-critical |
| `app/Config/` | Runtime configuration and system settings | Runtime-required; security-critical |
| `app/Database/` | PDO/database connection | Runtime-required |
| `app/Logging/`, `app/Security/` | Logging, rate limiting, widget security, crypto | Runtime-required |
| `app/Services/` | Billing, subscriptions, RAG, ingestion, Ollama, Qdrant, SMTP, settings, team, webhooks, automation, analytics and other business services | Runtime-required |
| `public/` | Nginx web root; marketing pages, login/signup/reset, `admin/`, `dashboard/`, onboarding, widget, assets, and PHP APIs | Runtime-required; only this directory should be web-served |
| `public/api/` | Auth, billing, chat/SSE, admin, dashboard modules, widget, knowledge, team, integrations and other API endpoints | Runtime-required; access control must remain server-side |
| `database/migrations/` | Ordered SQL migrations 001–040 plus seed/backfill scripts | Deployment/setup-only; apply through reviewed migration process, not by copying as runtime content |
| `database/schema.sql` | Schema/reference dump | Build/restore reference; not a substitute for checking deployed migration state |
| `docker/` | PHP-FPM, PHP and Nginx configuration | Deployment-required, but current HTTPS wiring is inconsistent |
| `docker-compose.yml`, `docker-compose.prod.yml` | Local and production service definitions | Deployment input; both need reviewed environment/health/release handling |
| `bin/` | Automation/SLA workers, backup, migration/secret scripts | Operational tools; only explicitly scheduled/approved commands belong in production |
| `scripts/` | One-off inspection, migration, reconciliation, performance and test utilities | Generally dev/ops-only; review individually before deployment |
| `tests/` and root `test_*.js`/`test_*.php` | Large bespoke browser/API/unit/e2e suite | Development/CI-only; some tests can contact services or alter databases |
| `storage/` | Runtime documents, uploads, exports, logs, caches, backups and test data | Persistent/private runtime data; never package local contents as release artifacts |
| `vendor/` | Composer dependencies currently present locally | Runtime dependency; ignored by Git and not built into the image |
| `docs/`, root reports, `reports/` | Audits, completion reports, deployment notes, performance reports | Internal documentation; not runtime-required and may disclose environment/operational details |
| `tmp/`, `temp_edge_*` | Browser user-data/cache profiles from test runs | Never deploy; potentially sensitive and bulky |
| Root screenshots, `test.pdf`, test KB text, JSON test captures, `tmp_env_check.php`, backup-suffix files | Test/debug/agent artifacts | Never deploy |
| `.git/`, `.devcontainer/` | Git metadata and developer container configuration | Never deploy as runtime content |

Important public routes/pages exist for marketing, authentication, pricing, onboarding, dashboard, admin, widget, billing, and support. This establishes presence, not successful end-to-end behavior. The physical `public/admin/` directory exists. A repository search did not find an `/admcp` route/string in `public/` or `docker/`; any external proxy rewrite or owner-specific mapping is **REQUIRES OWNER CONFIRMATION**. No rename or move was made.

## 3. Functional status matrix

| Module | Status | Evidence and observed gap | Severity |
|---|---|---|---|
| Marketing/public pages | Present; runtime behavior NOT RUN | `public/` contains marketing, pricing, FAQ, integrations, terms/privacy, login/signup/reset. No browser build or E2E suite was run. | P2 |
| Signup/email verification | Implemented, delivery unverified | Auth APIs persist OTP state and call `MailService`; actual SMTP config is mismatched and historical logs show transport failures. | P1 |
| Login/password reset | Implemented; NOT RUN | PHP endpoints and OTP/reset flows exist; external mail delivery and production session behavior not verified. | P1 |
| Firebase Google auth | Implementation present; provider readiness NOT VERIFIED | Runtime config endpoint and strict token verifier use `FIREBASE_PROJECT_ID`. Authorized domains, provider enablement, intended-project ownership and live sign-in were not checked. | P1 |
| Customer workspace/onboarding/settings | Present; NOT E2E verified | Dashboard, onboarding, team/settings/billing API directories and services exist. No live DB or browser regression run. | P2 |
| Super Admin | Present; not fully route-verified | Physical `public/admin/`, `AdminAuth`, and admin API modules exist. `/admcp` mapping not located; production role/user configuration not checked. | P1 |
| Customer chat/RAG | Implemented in source; runtime NOT VERIFIED | `public/api/chat.php` authorizes API keys or organization-owned bot sessions; `RAGService` asks Qdrant using bot ID. Ollama/Qdrant runtime/model availability not checked. | P1 |
| Document ingestion | Implemented synchronously | Upload endpoint checks size, extension/MIME/PDF header, admin assignment, and stores randomized filenames. Ingestion embeds chunks inline; no document queue service is defined in Compose, so large jobs can exceed request timeouts. | P2 |
| Billing/Razorpay | Signature and webhook code present; NOT LIVE VERIFIED | Checkout and webhook HMAC verification are in `RazorpayClient`/`BillingService`; current configured mode is test. No external order/payment/webhook was exercised. | P1 |
| Automation/SLA workers | Scripts present; deployment scheduling absent | `bin/automation-worker.php` and `bin/sla-monitor.php` exist, but no worker/scheduler service is defined in Compose. Recurrence/uptime is not established. | P1 |
| Email notifications | Partially broken | SMTP config mismatch plus three invalid `sendRaw()` calls (see Security/diagnostics). Admin integration health panel reports a default SMTP service as operational without a probe and reads legacy `SMTP_*` names, not the actual `MAIL_*` source. | P1 |
| Channels/support/webhooks/analytics | Partial source presence; NOT VERIFIED | Services and API/UI modules exist. Provider credentials, live channel delivery, queue/retry execution, and production monitoring were not verified. | P2 |

## 4. Hardcoded credentials and sensitive material

Actual values are intentionally omitted. “Present” below means a value exists in the working configuration; Git tracking is not established.

| File / location | Type | Classification / active? | Risk and required action |
|---|---|---|---|
| `.env:17`, `:35-43`, `:63`, `:83` | DB password, Razorpay key/secret/webhook secret, SMTP password, application encryption key | Local environment values; active when loaded by `Config`; sensitive | Treat as exposed. Rotate SMTP and payment secrets; review/re-key encryption only after data re-encryption plan. Keep out of Git, images, logs and reports. |
| `.env:8-10`, `:44-47`, `:59-67` | App/runtime/payment/mail settings | Environment configuration, not all are secrets; active in local Compose | Not production-safe as-is: local/debug, temporary URL, payment test mode; SMTP 587/SSL mismatch. Provision separate deployment environment. |
| `docker-compose.yml` | MySQL app/root credentials | Local-development defaults; active only for local compose | Never reuse in production. Use external secret injection and explicit DB initialization. |
| `app/Database/Database.php` | Fallback DB connection values | Development-safe defaults if env is missing | Production should fail closed rather than silently use development defaults. |
| `tests/` | Fixed local MySQL/container test credentials and test accounts | Test-only; some test scripts can mutate their configured DB or invoke external APIs | Never run against production; isolate credentials, DB and external-service access. |
| `docs/MASTER_PRODUCTION_READINESS_AUDIT.md` and other historical reports | Environment/project operational details | Internal docs; current report contains unmasked non-secret configuration identifiers and prior conclusions | Do not deploy/publish internal reports; review distribution and prior claims independently. |
| `public/api/admin/integrations/index.php:152-154` | Legacy `SMTP_HOST`, `SMTP_PORT`, `SMTP_FROM_EMAIL` with defaults | Active status-display code, not actual delivery configuration | Replace/align only after separate implementation approval; current panel is not a real health check. |

Static pattern checks found no PEM private-key, AWS access-key, GitHub token, or common Razorpay-live-key-shaped literal in the scanned `app/`, `bin/`, `public/`, `docker/`, `docs/`, and `tests/` paths. This is not proof of no secrets: it does not cover every file format/history, and the local `.env` is deliberately treated separately. The active application source does not contain the old Firebase project identifier searched in `app/`, `public/`, `docker/`, or `tests/`; older reports may still mention it.

## 5. Firebase audit

- `public/api/auth/firebase-config.php` reads Firebase settings at request time and returns client configuration to the browser. Firebase Web API keys/project IDs are public identifiers, not server secrets; apply provider-side API restrictions.
- `app/Services/FirebaseAuthService.php` verifies RS256 signature/certificate, issuer, audience, expiry, email verification and `google.com` provider. It does not require a Firebase Admin private key.
- Both client config and backend verifier read the same `FIREBASE_PROJECT_ID` variable; the current local `.env` has one project configured. The intended production project cannot be established from repository evidence: **REQUIRES OWNER CONFIRMATION**.
- `FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_PROJECT_ID`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_MESSAGING_SENDER_ID`, and `FIREBASE_APP_ID` are present in `.env`; `FIREBASE_MEASUREMENT_ID` is absent there and present as an optional example variable.
- No old testing project identifier was found in active application code during the targeted search. Google provider enablement, authorized domains, OAuth consent/domain configuration, and live token verification are **NOT VERIFIED**.
- **Readiness:** code implemented; production Firebase setup and live sign-in are not verified.

## 6. SMTP and email audit

- Actual delivery path is `MailService::sendRaw()` → `SystemSettingsService::resolveProviderConfig('smtp')` → `Config::get('MAIL_*')` when source is `env`, or encrypted DB settings if `smtp_credentials_source=db`. The effective DB source/config was not queried.
- Current local environment has SMTP enabled, a Gmail host and username/password set, port 587, and `MAIL_ENCRYPTION=ssl`. This combination is inconsistent: code chooses implicit TLS for `ssl`, while port 587 is conventionally STARTTLS. The code only issues `STARTTLS` when encryption is `tls`. No email was sent during this audit.
- `storage/logs/mail_error.log` records historical DNS resolution failures and TLS handshake failures dated 2026-11-12 through 2026-11-25. Several old error subjects contain OTP digits; values are not reproduced here. Treat that log as sensitive and implement restricted access/retention.
- `MAIL_TIMEOUT` is read by `MailService` and present in `.env.example`, but absent from current `.env`; the code falls back to 15 seconds.
- `public/api/admin/integrations/index.php` uses legacy `SMTP_*` names, defaults the panel to “operational,” and does not probe SMTP. This can falsely report healthy status while real delivery uses `MAIL_*`.
- SMTP test/connectivity and account status are **NOT VERIFIED**. Rotate the exposed SMTP app password with the provider before enabling delivery in a shared/staging environment.

## 7. Environment variable matrix

`Present` compares the key names only in the local `.env` and `.env.example`; no secret values are included. Production necessity assumes the corresponding feature is enabled.

| Variable | Required / used by | Present `.env` / example | Secret? | Status / production note |
|---|---|---|---|---|
| `APP_ENV` | Backend | Yes / yes | No | Incorrect for production: currently local |
| `APP_DEBUG` | Backend | Yes / yes | No | Incorrect for production: currently true |
| `APP_URL` | Backend/frontend links | Yes / yes | No | Current value is a temporary tunnel URL; replace with stable HTTPS origin |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` | Backend/MySQL | Yes / yes | No (username sensitive) | Present; verify against provisioned production DB |
| `DB_PASSWORD` | Backend/MySQL | Yes / yes | Yes | Present but development default in local configuration; rotate/provision via secret manager |
| `QDRANT_HOST`, `QDRANT_PORT` | Backend/Qdrant | Yes / yes | No | Present; runtime/network not verified |
| `OLLAMA_HOST`, `OLLAMA_PORT` | Backend/Ollama | Yes / yes | No | Present; model availability/readiness not verified |
| `RAZORPAY_KEY_ID` | Billing | Yes / yes | Credential identifier | Test key in local config; production live key not provisioned/verified |
| `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET` | Billing | Yes / yes | Yes | Test values present; exposed, rotate; do not enable live payments until verified |
| `PAYMENT_GATEWAY_ENABLED` | Billing | Yes / yes | No | True locally; gate behavior and intended staging posture require owner confirmation |
| `PAYMENT_GATEWAY_MODE` | Billing | Yes / yes | No | Test; not production-ready |
| `PAYMENT_CURRENCY` | Billing | Yes / yes | No | INR configured; business confirmation required |
| `MAIL_ENABLED` | Email | Yes / yes | No | True locally; do not use until credential rotation and SMTP check |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Email | Yes / yes | Password is secret | Present; port/encryption mismatch; credentials exposed; sender/provider authorization not checked |
| `MAIL_TIMEOUT` | Email | No / yes | No | Optional fallback is 15s; configure deliberately for production |
| `MAIL_VERIFICATION_REQUIRED` | Auth | Yes / yes | No | Present; verify desired production policy |
| `FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_PROJECT_ID`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_APP_ID` | Frontend config/backend token verifier | Yes / yes | Mostly public client config | Present; intended project and provider settings require owner confirmation |
| `FIREBASE_MEASUREMENT_ID` | Optional analytics/client config | No / yes | No | Optional; not a login blocker |
| `APP_ENCRYPTION_KEY` | Encrypted DB secrets | Yes / **no** | Yes | Required when encrypted settings are used; template omission is a deployment blocker |
| `APP_KEY` | Optional preview-token signing | No / no | Yes if enabled | Not present; code path is conditional; confirm whether preview-token feature is required |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_FROM_EMAIL` | Admin integration status display | No / no | No | Legacy/mismatched aliases with in-code defaults; not the `MailService` source of truth |

No separate frontend `.env` or `.dockerignore` was found. There is no `package.json`; Node environment/build variables are not established. Other DB/system settings can be stored in `system_settings` and were not read from a database during this audit.

## 8. Production deployment file manifest

| Path / group | Category | Production required? | Reason / sensitivity |
|---|---|---:|---|
| `app/`, `public/`, `composer.json`, `composer.lock` | A — runtime/source | Yes | Application, web/API and dependency definitions |
| Composer-installed `vendor/` | A — runtime artifact | Yes | Required by PHP `require vendor/autoload.php`; currently ignored and not installed by Dockerfile |
| `docker/`, reviewed production Compose/secrets, migration runner | A — deployment | Yes | Runtime configuration/entrypoint; current Compose needs fixes |
| `database/migrations/*.sql` | B — setup/deployment | Required during controlled migration | Do not auto-apply at app startup without migration review |
| `database/schema.sql` | B — reference/restore | Not normally runtime | Verify against migrations; may contain schema/data assumptions |
| `bin/automation-worker.php`, `bin/sla-monitor.php` | B — scheduled runtime | Required only if features enabled | Must be separately scheduled/monitored; not defined in Compose |
| `tests/`, root `test_*.js`, root `test_*.php`, `scripts/` | C — development/ops | No | Tests/scripts may mutate databases or contact external services |
| `.env.example` | C — template | No runtime requirement | Safe template, but omits `APP_ENCRYPTION_KEY` |
| `.env` | D — secret runtime injection only | Never commit/package/publish | Contains live local credentials/config; provision outside release image and protect |
| `.git/`, `.devcontainer/`, `vendor/` source tree, `tmp/`, `temp_edge_*` | D — never as app release | No | Git metadata, dev settings, generated dependencies/browser state |
| `storage/backups/`, SQL dumps, local `storage/documents/`, uploads, logs, exports, caches | D — private data | No local copies | Database/customer data, credentials/PII/OTP-bearing historical logs; use separately managed persistent storage |
| `public/*.backup*`, `public/**/*.bak`, `app/**/*.backup*`, `database/*.backup*` | D — backup artifacts | No | Stale source copies; Nginx has some blocking rules, but do not ship them |
| Root screenshots, test PDFs/KB files, `qdrant-collection.json`, `stream-test.json`, `tmp_env_check.php`, `reports/` | C/D — test/report artifacts | No | QA/debug/internal content; not application runtime |
| `docs/`, root audit/completion reports | F/D — manual review/internal | No | Prior reports contain operational details and conclusions not independently verified; keep out of public release |
| `public/admin/` and `/admcp` mapping | F — manual review | `public/admin/` yes; route mapping unknown | Physical portal exists; `/admcp` mapping not located in scanned source/proxy files |

This is a release classification, not a deletion instruction. No files were removed. The local `storage/` tree and browser profiles must not be copied into a production release.

## 9. Docker and infrastructure readiness

- Local Compose has PHP-FPM, Nginx, MySQL, Qdrant and Ollama; it publishes DB/Qdrant/Ollama on loopback. `env_file` is passed to PHP.
- Production Compose declares Nginx/PHP/MySQL/Qdrant/Ollama but does not define MySQL initialization environment or credentials. A fresh MySQL data volume is therefore not shown to initialize successfully.
- Production Compose maps port 443 to container port 8443; `docker/nginx/default.conf` only listens on 8080. HTTPS is not established by this configuration.
- Production PHP service mounts the repository root and storage. No `.dockerignore` exists. The PHP Dockerfile installs base extensions and Composer binary but does not copy application source or run `composer install`; successful runtime depends on a separately supplied `vendor/`.
- No worker service, scheduler, Redis, or health checks are defined. Container health, service startup ordering, model prefetch, migrations, and worker scheduling are unverified.
- `qdrant/qdrant:latest`, `ollama/ollama:latest`, and `nginx:alpine` reduce release reproducibility. Production secrets/env injection and TLS termination need an explicit deployment design.
- No container build, restart, or status query was run.

## 10. Database readiness

- There are 40 numbered migrations (001–040), a migration runner, schema dump, seed/backfill scripts, and several local SQL backups.
- `Database.php` uses prepared PDO configuration and persistent connections, but falls back to local development database values if environment settings are absent.
- No database was connected and no migration status/schema comparison was performed. Deployed schema version, indexes/constraints, data integrity, and tenant data state are **NOT VERIFIED**.
- `storage/backups/` contains SQL and document archives in the workspace. These are sensitive recovery artifacts and must not enter source releases or public storage.
- Do not infer the database is migrated from migration files or historical reports. Require an approved preflight, backup, migration plan, and verification in a disposable/staging DB.

## 11. Security findings

Severity is based on current static evidence; no exploit testing was performed.

### P1 — High / staging blockers

1. **SMTP account secret exposure.** `.env` contains SMTP credentials, and the credential was emitted in earlier tool output in this chat. Revoke/rotate it with the provider; update secret storage and verify with a controlled mailbox after approval.
2. **Other local secrets exposed.** DB/payment/application encryption secrets are also in `.env` and were exposed in prior tool output. Payment values are configured for test mode, but still rotate provider secrets if they remain active. Re-key application encryption only with an owner-approved data re-encryption/rollback plan.
3. **Plaintext OTPs retained in historical mail error log.** `storage/logs/mail_error.log` has historical OTP digits in email subjects. Current OTP subjects are generic in the current mail service, but old log entries remain sensitive. Apply restricted access and retention/purge procedure through an approved operations change.
4. **Mail delivery fails for current transport config.** Port 587 with implicit SSL cannot follow the expected STARTTLS flow. Historical DNS errors are additional evidence of past failures, not a current connectivity test.
5. **PHP type errors break non-OTP mail callers.** `app/Services/MailService.php:240,271,356` passes `true` as argument 5 to `sendRaw()`, whose argument 5 is `?string $textBody`; workspace diagnostics report compile/type errors. Affected methods are welcome email, password-changed alert and invoice email.
6. **Production HTTPS/DB/dependency bootstrap blockers.** See Docker section: 443 listener mismatch, absent MySQL init variables, and no Composer dependency installation.
7. **Debug/local configuration in current `.env`.** Current settings use local environment and debug mode; production Compose loads `.env` unless separately provisioned.

### P2 — Medium

1. **Misleading SMTP health panel.** `public/api/admin/integrations/index.php:152-154` reads unrelated legacy env names and reports operational defaults without a network test.
2. **No production worker/scheduler definitions.** Automation/SLA CLI workers exist but are not scheduled in Compose; enabled features can silently stop processing.
3. **No `.dockerignore`; mixed repository bind mount.** Build context/runtime mount include internal docs, test files, local temp data and repo metadata unless deployment process filters them.
4. **Historical internal audit report.** `docs/MASTER_PRODUCTION_READINESS_AUDIT.md` makes claims such as “all functional modules compile cleanly” that conflict with current PHP diagnostics. Treat it as stale supporting material, not proof.
5. **Long synchronous ingestion.** `admin-upload-document.php` performs embedding/indexing during the upload request; a multi-chunk document can exceed external-service or web request timeouts. A durable, monitored worker path is not configured.
6. **Provider/runtime health is unverified.** Qdrant/Ollama are internal unauthenticated services by design in current Compose; restrict them to a private network and verify host firewall/network policy.
7. **Historical/temporary data retention.** Browser profiles, backups, logs, and uploaded files are present in the workspace. Git tracking/history and access scope are unknown.

### P3 / informational

- `.gitignore` excludes `.env`, `vendor/`, logs, backups and `temp_edge_*`, but does not exclude root `tmp/`; it also does not replace a `.dockerignore`. Whether files are tracked is **NOT VERIFIED**.
- `.gitignore` contains stray literal entries (including punctuation/words) that can unexpectedly ignore files; review in a separate change.
- PHP workspace is configured as 8.5 while the Dockerfile uses PHP 8.3. Keep local/CI/runtime versions aligned and verify compatibility.
- The application has a large bespoke test inventory but no `package.json` or Composer test scripts in the inspected manifest; there is no single reproducible top-level test/build command evident.

### Positive controls observed (not a complete security certification)

- `SaaSAuth` and `AdminAuth` use regenerated sessions, HttpOnly/SameSite cookies, CSRF/session-version controls, and admin session validation.
- `chat.php` resolves a public API key to a bot or checks an authenticated session against `bots.organization_id`; Qdrant queries filter by `bot_id`.
- The admin upload endpoint enforces CSRF, file-size/type/header checks, assigned-bot authorization, randomized storage names, and prepared SQL.
- Razorpay checkout/webhook code verifies HMAC signatures and has webhook duplicate-event handling.

## 12. Missing and incomplete work (priority order)

1. Revoke/replace exposed SMTP and payment secrets; assess and rotate application encryption key only with a data migration/rollback plan.
2. Correct SMTP port/encryption pairing, validate DNS/outbound access from the deployment network, and add an explicit, redacted mail health check. Do not send test messages until authorized.
3. Fix the three `sendRaw()` argument-order/type errors and test the affected welcome/password-change/invoice notifications.
4. Repair production Compose: DB init/secrets, HTTPS/TLS listener/termination, image build/install of locked Composer dependencies, health checks, and explicit release exclusions.
5. Replace local/debug/tunnel/test settings with a dedicated staging configuration and separately provisioned secrets.
6. Add worker/scheduler deployment and monitoring for automation/SLA; decide how long ingestion jobs should run and recover.
7. Independently validate schema/migration state and tenant/billing data behavior on a disposable staging DB.
8. Confirm intended Firebase project/provider/authorized domains and test login in staging.
9. Run a safe, isolated CI suite; identify and quarantine tests that create orders, use live SMTP, mutate DB, or depend on local services.
10. Verify Git tracking/history and secret scans using repository-native Git commands; no history rewrite or cleanup was done.
11. Remove private workspace data from release packaging; create and test a minimal deployment manifest.
12. Confirm `/admcp` routing and all external proxy/TLS behavior with the deployment owner.

## 13. Production deployment checklist

- [ ] Revoke exposed SMTP app password and rotate any still-active payment secrets.
- [ ] Establish safe `APP_ENCRYPTION_KEY` lifecycle and re-encrypt stored secret rows before any key rotation.
- [ ] Obtain owner approval for production hostname, Firebase project, payment live-mode, sender identity and data region.
- [ ] Set `APP_ENV=production`, `APP_DEBUG=false`, permanent HTTPS `APP_URL`, and least-privilege DB/service credentials.
- [ ] Configure MySQL initialization and verify backups/restore on staging.
- [ ] Fix 443/TLS routing; confirm secure cookies and HTTPS redirects at the proxy.
- [ ] Build an immutable PHP image with `composer install --no-dev` from the lock file; do not rely on workstation `vendor/`.
- [ ] Add `.dockerignore` and release allowlist; exclude `.env`, `.git`, tests, docs, backups, temp profiles, logs, screenshots and local uploads.
- [ ] Use pinned images, health checks, readiness dependencies, and a private service network.
- [ ] Provision Qdrant collection/model artifacts and confirm expected embedding dimensions/model.
- [ ] Provision monitored worker/scheduler for automation and SLA jobs; document failure recovery.
- [ ] Run migrations with an approved backup/rollback plan, then verify schema version and tenant-specific smoke tests.
- [ ] Validate OTP/email, Firebase sign-in, chat/RAG isolation, checkout/webhooks and cancellation only against dedicated staging accounts/providers.
- [ ] Run PHP diagnostics/lint, isolated unit tests, API tests, and browser tests with network/database side effects disabled or mocked.
- [ ] Verify logs redact OTPs/secrets, have access controls/retention, and health status reflects real probes.
- [ ] Obtain independent security review and deployment-owner acceptance before production.

## 14. Recommended implementation roadmap (not executed)

### Stage A — Critical secret and transport safety

- **Objective:** Contain exposed credentials and restore trustworthy email delivery.
- **Modules/files:** `.env` secret provisioning, `app/Services/MailService.php`, `public/api/auth/*`, `storage/logs/mail_error.log`.
- **Dependencies/manual actions:** Provider owner rotates SMTP/payment secrets; app owner approves encryption-key re-key plan; network owner confirms DNS/outbound mail policy.
- **Acceptance:** No old credential accepted; configuration pairing documented; no OTP/secret in logs; test message delivered to a controlled mailbox after authorization.
- **Verification:** Secret manager review, redacted config check, isolated SMTP integration test.

### Stage B — Environment and deployment configuration

- **Objective:** Make staging/prod settings explicit and fail-safe.
- **Modules/files:** `.env.example`, `docker-compose.prod.yml`, `docker/php/Dockerfile`, `docker/nginx/default.conf`, add `.dockerignore`.
- **Dependencies/manual actions:** Confirm DB, hostname, TLS termination, storage, Firebase and payment project.
- **Acceptance:** Fresh host can build/install dependencies, initialize DB safely, serve HTTPS, and has no implicit development credentials.
- **Verification:** Compose config validation and clean-room image startup on disposable infrastructure.

### Stage C — Backend correctness and background work

- **Objective:** Correct mail type failures and ensure asynchronous business jobs run.
- **Modules/files:** `app/Services/MailService.php`, `public/api/auth/`, `app/Services/DocumentIngestionService.php`, `bin/automation-worker.php`, `bin/sla-monitor.php`.
- **Dependencies/manual actions:** Choose queue/scheduler technology and operational ownership.
- **Acceptance:** All mail methods type-check and report failures; workers start, retry, and alert; ingestion cannot remain stuck indefinitely.
- **Verification:** PHP diagnostics/lint, focused mocked mail tests, worker integration tests in staging.

### Stage D — Frontend and integration readiness

- **Objective:** Validate user-visible flows and service status.
- **Modules/files:** `public/signup/`, `public/login/`, `public/admin/`, `public/dashboard/`, `public/api/admin/integrations/index.php`, Firebase/payment UI.
- **Dependencies/manual actions:** Confirm `/admcp` routing, Firebase project/domains, sender and payment configuration.
- **Acceptance:** Signup/reset failure UX is accurate; status panels use real probes; responsive auth, billing and admin routes work on HTTPS.
- **Verification:** Browser E2E suite against a dedicated staging tenant with external effects mocked unless explicitly approved.

### Stage E — Verification and data safety

- **Objective:** Build trustworthy test and migration evidence.
- **Modules/files:** `tests/`, `database/migrations/`, `database/migrate.php`, CI/deployment scripts.
- **Dependencies/manual actions:** Disposable DB and provider test accounts.
- **Acceptance:** CI command is reproducible; tests do not touch production or send unsolicited mail; migration/rollback tested on a copy.
- **Verification:** Report actual commands/results, schema diff, backup restore, tenant isolation tests.

### Stage F — Controlled staging readiness

- **Objective:** Run full application in isolated staging with production-like wiring.
- **Modules/files:** production Compose/image, config/secrets, workers, observability.
- **Dependencies/manual actions:** Owner approves staging domain, test provider credentials, data handling and access.
- **Acceptance:** HTTPS, health checks, DB migration, auth, mail, payment test flow, AI/RAG, workers, restore and rollback all verified.
- **Verification:** Signed staging acceptance checklist and independent security review.

### Stage G — Production deployment readiness

- **Objective:** Controlled production release with rollback and operations.
- **Modules/files:** immutable release artifact, migrations, secrets, monitoring, backup/restore runbooks.
- **Dependencies/manual actions:** Business/security owner approves live payment/email and maintenance window.
- **Acceptance:** No unresolved P0/P1 findings; least privilege, secret rotation, TLS, backups, monitoring and incident contacts verified.
- **Verification:** Approved change record, deployment smoke tests and rollback rehearsal.

## Verification record

| Check | Result | Evidence / limitation |
|---|---|---|
| PHP workspace diagnostics | **FAIL** | `MailService.php` has 3 compile/type diagnostics at lines 240, 271 and 356 (`bool` passed as argument 5 where `?string` is expected). |
| PHP version | **PASS (workspace setting only)** | Workspace PHP Tools reports 8.5; Dockerfile uses PHP 8.3. Does not verify container PHP. |
| SMTP connectivity/email delivery | **NOT VERIFIED** | No connection or email attempted; historical log errors and static port/encryption mismatch reviewed. |
| Firebase login/provider/domain | **NOT VERIFIED** | No Firebase call or provider-console inspection. |
| Razorpay transaction/webhook | **NOT VERIFIED** | No external order/payment/webhook invoked. |
| Database/migration status | **NOT VERIFIED** | No DB connection or migration run. |
| Docker build/container health | **NOT RUN** | No build, restart, or container interaction. |
| Tests/frontend build | **NOT RUN** | Tests were not executed; repository includes potentially mutating/live-integration tests and no unified build/test command. |
| Git tracked-file/history check | **NOT VERIFIED** | Git CLI was unavailable in the session; `.gitignore` was inspected, but ignore rules do not prove a file is untracked. |

---

This dated evidence snapshot does not overwrite the pre-existing `docs/MASTER_PRODUCTION_READINESS_AUDIT.md`. Findings above are based on current static inspection and diagnostics; items requiring runtime/provider/database/Git evidence remain explicitly unverified.
