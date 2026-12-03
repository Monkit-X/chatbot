# FIREBASE & SMTP CONFIGURATION — COMPLETE AUDIT REPORT

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Date:** 2026-11-28  
**Stage:** Part 1 — Mandatory Pre-Implementation Audit  

---

## 1. Existing Configuration Architecture

- **Environment File:** Host `.env` at `D:\projects\ai-chatbot\.env` contains the current intended Firebase Web and SMTP credentials (`MAIL_ENABLED=true`).
- **PHP Config Loader (`app/Config/Config.php`):** Implements `Config::get(string $key, ?string $default = null)` with the following lookup order:
  1. `getenv($key)`
  2. `$_ENV[$key]`
  3. `$_SERVER[$key]`
  4. Parsed `.env` file (`self::$cache[$key]`)
  5. `$default`
- **Docker Compose (`docker-compose.yml`):** Mounts `.:/var/www/html` into the `php` service and passes `env_file: .env`. `docker/php/www.conf` sets `clear_env = no`, propagating container environment variables into PHP-FPM worker processes.
- **Nginx (`docker/nginx/default.conf`):** Routes PHP requests to `php:9000` and blocks hidden files (`location ~ /\. { deny all; }`).

---

## 2. Firebase Credential Locations

- **Server `.env`:** Contains `FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_PROJECT_ID`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_APP_ID` (`FIREBASE_MEASUREMENT_ID` is empty).
- **Public Config Endpoint (`public/api/auth/firebase-config.php`):** Reads all 6 Firebase Web fields via `Config::get()` and returns JSON `{ success, configured, config: { apiKey, authDomain, projectId, storageBucket, messagingSenderId, appId } }`. Does not expose server secrets.
- **Frontend Helper (`public/js/firebase-google-auth.js`):** Fetches `/api/auth/firebase-config.php` (`cache: 'no-store'`) and initializes `window.firebase.initializeApp(cfg)` once. Loaded by `public/login/index.html` and `public/signup/index.html`.
- **Backend Token Verifier (`app/Services/FirebaseAuthService.php` & `public/api/auth/google-login.php`):** Verifies Firebase RS256 ID tokens against Google's public X.509 certificates (`CERTS_URL`), reading `FIREBASE_PROJECT_ID` via `Config::get('FIREBASE_PROJECT_ID')`.
- **Firebase Admin SDK:** Not used. No service-account JSON or private keys exist in the repository.
- **Firebase Dynamic Links:** Not used (`page.link`, `firebasedynamiclinks.googleapis.com`, `dynamicLinkDomain`, `dynamicLinks` absent from codebase).

---

## 3. SMTP Credential Locations

- **Server `.env`:** Contains `MAIL_ENABLED`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` (`MAIL_TIMEOUT` is empty).
- **Provider Resolver (`app/Services/SystemSettingsService.php::resolveProviderConfig('smtp')`):** Reads `smtp_credentials_source` (defaults to `'env'`). When `'env'`, resolves all SMTP fields from `Config::get('MAIL_*')`.
- **Mail Transport (`app/Services/MailService.php`):** Resolves config exclusively via `SystemSettingsService::resolveProviderConfig('smtp')` and connects via `sendSmtpSocket()`.
  - Observation: `sendSmtpSocket()` currently hardcodes `$timeout = 15` instead of reading `Config::getInt('MAIL_TIMEOUT', 15)`.
  - Observation: `SystemSettingsService::resolveProviderConfig('smtp')` and `MailService.php` fall back to `'no-reply@monkitx.com'` / `'Monk IT X'` only when `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` are empty.
- **Database `system_settings`:** `smtp_credentials_source` is not set (defaults to `'env'`). Legacy test-era rows (`smtp_from_email`, `smtp_username`, encrypted `smtp_password`, `smtp_encryption`) exist in `system_settings` but are inactive because `source === 'env'`.

---

## 4. Current Configuration Precedence & Root Cause

Comparing `getenv()` inside the running `ai-chatbot-php-1` container against `/var/www/html/.env` (via SHA-1 prefix fingerprints, without printing secrets) revealed:

| Variable | Container `getenv()` | Host `.env` | Status |
|---|---|---|---|
| `FIREBASE_API_KEY` | `SET (len=39, sha8=dc679906)` | `SET (len=39, sha8=668b966c)` | **MISMATCH** |
| `FIREBASE_AUTH_DOMAIN` | `SET (len=29, sha8=ccd2ff6f)` | `SET (len=33, sha8=092e90bd)` | **MISMATCH** |
| `FIREBASE_PROJECT_ID` | `SET (len=13, sha8=6de23877)` | `SET (len=17, sha8=8f42e927)` | **MISMATCH** |
| `FIREBASE_STORAGE_BUCKET` | `SET (len=33, sha8=42254547)` | `SET (len=37, sha8=d613ccda)` | **MISMATCH** |
| `FIREBASE_MESSAGING_SENDER_ID` | `SET (len=12, sha8=b67b7bbb)` | `SET (len=12, sha8=d26a28ae)` | **MISMATCH** |
| `FIREBASE_APP_ID` | `SET (len=41, sha8=a49be83b)` | `SET (len=41, sha8=224fb9b0)` | **MISMATCH** |
| `FIREBASE_MEASUREMENT_ID` | `EMPTY` | `EMPTY` | MATCH |
| `MAIL_ENABLED` | `SET (len=4, sha8=5ffe533b)` | `SET (len=4, sha8=5ffe533b)` | MATCH |
| `MAIL_HOST` | `SET (len=14, sha8=2a410cb9)` | `SET (len=14, sha8=2a410cb9)` | MATCH |
| `MAIL_PORT` | `SET (len=3, sha8=e4dd8a3f)` | `SET (len=3, sha8=e4dd8a3f)` | MATCH |
| `MAIL_USERNAME` | `SET (len=18, sha8=bfdf474b)` | `SET (len=17, sha8=111d7d7e)` | **MISMATCH** |
| `MAIL_PASSWORD` | `SET (len=16, sha8=afe42082)` | `SET (len=16, sha8=dd81ff2e)` | **MISMATCH** |
| `MAIL_ENCRYPTION` | `SET (len=3, sha8=4929fca9)` | `SET (len=3, sha8=4929fca9)` | MATCH |
| `MAIL_FROM_ADDRESS` | `SET (len=18, sha8=bfdf474b)` | `SET (len=17, sha8=111d7d7e)` | **MISMATCH** |
| `MAIL_FROM_NAME` | `SET (len=9, sha8=a0048d68)` | `SET (len=9, sha8=a0048d68)` | MATCH |
| `MAIL_TIMEOUT` | `EMPTY` | `EMPTY` | MATCH |

**Confirmed Root Cause:**  
`docker-compose.yml` injects `.env` via `env_file` only when the `php` container is created. After `.env` was updated on the host, `ai-chatbot-php-1` was not recreated, so its OS environment (`getenv()`) retained the old testing credentials. Because `Config::get()` checks `getenv()` *before* reading `.env`, PHP-FPM and PHP CLI resolved the stale container variables instead of the updated `.env`.

---

## 5. Outdated Hardcoded References

A safe repository-wide scan against the old `getenv()` credential literals found:
- **Production code (`app/`, `public/`, `bin/`, `config/`, `database/`, `docker/`):** **0** hardcoded old Firebase or SMTP credential literals.
- **Test files (`tests/`):**
  - `tests/test_firebase_google_auth.js` (lines 112–113): Hardcodes the old `FIREBASE_PROJECT_ID` (`FOUND — REDACTED`) and old `authDomain`.
  - `tests/test_firebase_google_auth.php` (line 61): Hardcodes the old `FIREBASE_PROJECT_ID` (`FOUND — REDACTED`) as its unit-test `$projectId`.

---

## 6. Files Using Old Testing Values

1. Running container `ai-chatbot-php-1` process environment (via Docker `env_file` snapshot prior to `.env` update).
2. `tests/test_firebase_google_auth.js` (asserts old project ID and auth domain).
3. `tests/test_firebase_google_auth.php` (uses old project ID string in unit test fixture).

---

## 7. Current Runtime Configuration Findings

- PHP-FPM (`ai-chatbot-php-1`) currently serves old Firebase Web config at `/api/auth/firebase-config.php` and authenticates SMTP with old `MAIL_USERNAME` / `MAIL_PASSWORD`.
- `.env` is ignored by `.gitignore`, not tracked in Git (`git ls-files .env` empty), never committed in Git history (`git log --all -- .env` empty), and blocked over HTTP by Nginx (`location ~ /\. { deny all; }`).

---

## 8. Files Proposed for Modification

1. `app/Config/Config.php`: Make `.env` the canonical source of truth for application configuration (or ensure `.env` overrides stale container `env_file` values when `.env` is present, while still allowing explicit process-local test overrides like `putenv('MAIL_ENABLED=false')` in PHP CLI tests if needed — specifically, recreating the `php` container with `docker compose up -d --force-recreate php` updates `getenv()` AND updating `Config::get()` or `MailService.php` `MAIL_TIMEOUT` support). *Note: Let's be careful with `test_step2_1_email_change_smtp_safety.php` which uses `putenv('MAIL_ENABLED=false')`! Because `putenv()` is used in-process by PHP tests, keeping `getenv()`/`$_ENV` highest priority in `Config::get()` AND recreating the `php` container via `docker compose up -d --force-recreate php` preserves test overrides while updating container runtime to `.env`!*
2. `app/Services/MailService.php` & `app/Services/SystemSettingsService.php`: Support `MAIL_TIMEOUT` from `.env` (bounded 5–60s, default 15s) and support optional `FIREBASE_MEASUREMENT_ID` in `public/api/auth/firebase-config.php` only if configured.
3. `.env.example`: Document `MAIL_TIMEOUT=15` and optional `FIREBASE_MEASUREMENT_ID=` as placeholders.
4. `tests/test_firebase_google_auth.js`: Read expected `FIREBASE_PROJECT_ID` and `FIREBASE_AUTH_DOMAIN` dynamically from `.env` instead of hardcoding the old project ID.
5. `tests/test_firebase_google_auth.php`: Replace old project ID literal with a neutral dummy unit-test project ID (`unit-test-firebase-project`).

---

## 9. Authentication & Email Dependencies

- **Google Sign-In:** `public/login/index.html` & `public/signup/index.html` -> `public/js/firebase-google-auth.js` -> `GET /api/auth/firebase-config.php` -> Firebase JS SDK (`signInWithPopup` / `signInWithRedirect`) -> `POST /api/auth/google-login.php` -> `App\Services\FirebaseAuthService::verifyIdToken()`.
- **Email / OTP Flows:** `signup.php`, `send-otp.php`, `verify-otp.php`, `forgot-password.php`, `request-email-change.php`, `team/invite.php`, `BillingService.php` -> `App\Services\MailService` -> `SystemSettingsService::resolveProviderConfig('smtp')` -> `MailService::sendSmtpSocket()`.

---

## 10. Potential Security Risks

1. **Stale Container Env Override:** Editing `.env` without recreating the `php` container silently routes auth and mail to old services.
2. **Nginx / Git Exposure:** Confirmed protected (`deny all` on `~ /\.` and `.gitignore` + untracked in Git).
3. **Firebase Certificate Cache:** `storage/cache/firebase_x509_certs.json` caches Google's public X.509 certs (independent of project ID, safe to keep or clear).

---

## 11. Required Manual Firebase Console Changes

For the **new** Firebase project configured in `.env`, the operator must ensure in Firebase Console:
1. **Authentication -> Sign-in method:** Google provider is **Enabled**.
2. **Authentication -> Settings -> Authorized domains:** Includes `localhost` (for local dev) and the production domain(s).
3. **Google Cloud Console -> APIs & Services -> Credentials:** Browser API key restrictions (if any) allow the application HTTP referrers.
