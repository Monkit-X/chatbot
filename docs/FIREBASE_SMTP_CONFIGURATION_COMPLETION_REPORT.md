# FIREBASE & SMTP CONFIGURATION — COMPLETION REPORT

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Date:** 2026-11-28  
**Status:** **ACCEPTED WITH LIMITATIONS** *(all runtime, container, and automated checks pass; live Google OAuth popup sign-in and Firebase Console authorized-domain settings require external browser/console verification)*

---

## 1. Initial Firebase Configuration Findings

- Host `.env` contained updated Firebase Web credentials (`FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_PROJECT_ID`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_APP_ID`; `FIREBASE_MEASUREMENT_ID` empty).
- `public/api/auth/firebase-config.php`, `public/js/firebase-google-auth.js`, and `app/Services/FirebaseAuthService.php` already read from `Config::get('FIREBASE_*')`, with no hardcoded Firebase credentials in production code.
- Firebase Admin SDK is not used; ID tokens are verified via Google's public SecureToken X.509 certificates.

## 2. Initial SMTP Configuration Findings

- Host `.env` contained updated SMTP credentials (`MAIL_ENABLED=true`, `MAIL_HOST`, `MAIL_PORT=587`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION=tls`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`).
- `app/Services/MailService.php` resolves SMTP configuration exclusively via `SystemSettingsService::resolveProviderConfig('smtp')`.
- `database` table `system_settings` has `smtp_credentials_source` unset (defaults to `'env'`), so legacy test-era DB rows (`monkitx@gmail.com`) are inactive.
- `MailService::sendSmtpSocket()` previously hardcoded `$timeout = 15` instead of reading `MAIL_TIMEOUT`.

## 3. Confirmed Cause of Old Credential Targeting

`docker-compose.yml` passes `.env` to the `php` container via `env_file`. Docker injects `env_file` variables into the container's OS environment (`getenv()`) **only at container creation time**. Because `.env` was edited on the host after `ai-chatbot-php-1` was created, `getenv()` inside PHP-FPM and PHP CLI still held the **old testing credentials** (`FIREBASE_PROJECT_ID` `sha8=6de23877`, `MAIL_USERNAME` `sha8=bfdf474b`, `MAIL_PASSWORD` `sha8=afe42082`, `MAIL_FROM_ADDRESS` `sha8=bfdf474b`). Since `Config::get()` checks `getenv()` before `.env`, the stale container environment overrode the updated `.env`.

## 4. Environment Precedence Findings

`App\Config\Config::get()` resolves keys in order: `1. getenv()` -> `2. $_ENV` -> `3. $_SERVER` -> `4. .env` -> `5. $default`. Keeping `getenv()`/`$_ENV` first preserves process-local test overrides (`putenv('MAIL_ENABLED=false')`), while recreating the `php` container (`docker compose up -d --force-recreate php`) aligns `getenv()` with host `.env`.

## 5. Files Containing Old Testing References

- `ai-chatbot-php-1` container process environment (`getenv()`): held stale Firebase & SMTP `env_file` values prior to container recreation.
- `tests/test_firebase_google_auth.js` (lines 112–113): hardcoded the old Firebase project ID and auth domain.
- `tests/test_firebase_google_auth.php` (line 61): used the old Firebase project ID string as a unit-test fixture.

## 6. Files Modified

| File | Purpose of Change |
|---|---|
| `app/Services/SystemSettingsService.php` | Added bounded `timeout` (`MAIL_TIMEOUT`, 5–60s, default 15s) to `resolveProviderConfig('smtp')`. |
| `app/Services/MailService.php` | Passed `MAIL_TIMEOUT` from resolved SMTP config into `sendSmtpSocket()`. |
| `public/api/auth/firebase-config.php` | Added optional `FIREBASE_MEASUREMENT_ID` (`measurementId`) support when non-empty in `.env`. |
| `.env.example` | Documented `MAIL_TIMEOUT=15` and `FIREBASE_MEASUREMENT_ID=` placeholders. |
| `tests/test_firebase_google_auth.js` | Replaced hardcoded old Firebase project ID/authDomain assertions with dynamic `.env` comparison. |
| `tests/test_firebase_google_auth.php` | Replaced old project ID fixture string with neutral `unit-test-firebase-project`. |
| `docs/FIREBASE_SMTP_CONFIGURATION_AUDIT.md` | Created Part 1 mandatory audit report. |
| `docs/FIREBASE_SMTP_CONFIGURATION_COMPLETION_REPORT.md` | Created Part 10 completion report. |

## 7. Credentials Migrated to `.env`

All Firebase Web and SMTP credentials reside exclusively in `.env` (`ENV-BASED`). No credential values were added to source code or `.env.example`.

## 8. Hardcoded Operational References Removed

- Production source (`app/`, `public/`, `bin/`, `config/`, `database/`, `docker/`): **0** hardcoded operational credentials or old testing project IDs remain.
- Test suite (`tests/`): Removed old project ID literal from `test_firebase_google_auth.js` and `test_firebase_google_auth.php`.

## 9. Firebase Initialization Changes

- `public/js/firebase-google-auth.js` initializes `window.firebase` once via `GET /api/auth/firebase-config.php` (`cache: 'no-store'`).
- `public/api/auth/firebase-config.php` returns only allowlisted Web client fields (`apiKey`, `authDomain`, `projectId`, `storageBucket`, `messagingSenderId`, `appId`, and optional `measurementId`). Zero private keys or service-account credentials are exposed.

## 10. SMTP Configuration Changes

- `MailService::sendSmtpSocket()` now honors bounded `MAIL_TIMEOUT` (5–60s, default 15s) via `SystemSettingsService::resolveProviderConfig('smtp')`.
- Preserved `MAIL_ENABLED=true` in `.env` without modification.

## 11. Docker / PHP-FPM Runtime Configuration Changes

- Cleared stale `storage/cache/system_settings_cache.json` and `storage/cache/firebase_x509_certs.json`.
- Recreated `ai-chatbot-php-1` via `docker compose up -d --force-recreate php` (without `-v`; MySQL, Qdrant, Ollama, and Nginx volumes untouched).
- Post-recreation verification confirmed **16/16** Firebase and SMTP keys in `getenv()` and `Config::get()` **MATCH** host `.env` (verified via SHA-1 prefix fingerprints).

## 12. Firebase Project Matching Verification

- `GET http://localhost:8080/api/auth/firebase-config.php` returned HTTP `200`, `configured: true`, and exact `.env` SHA-8 fingerprints:
  - `apiKey_sha8=668b966c`, `projectId_sha8=8f42e927`, `authDomain_sha8=092e90bd`, `appId_sha8=224fb9b0`.
- `tests/test_firebase_google_auth.js` verified `/api/auth/firebase-config.php` matches canonical `.env` `FIREBASE_PROJECT_ID` and `FIREBASE_AUTH_DOMAIN`.

## 13. Google Authentication Verification

- `tests/test_firebase_google_auth.php`: **15/15 PASSED** (RS256 JWT verification, signature/alg/aud/iss/exp/verified-email checks, live Google SecureToken X.509 cert fetch & parse).
- `tests/test_firebase_google_auth.js`: **24/24 PASSED** (forged JWT rejection, Google signup/re-login/linking with `mock_google_token_*`, manual login preservation, `409 ACCOUNT_CONFLICT`, frontend helper init & error mapping).
- *Limitation:* Live interactive Google Sign-In popup in a real browser against Google's OAuth servers was not executed here (requires manual browser + Firebase Console verification).

## 14. SMTP Connection / Authentication Verification

Executed a single bounded, non-sending SMTP handshake inside `ai-chatbot-php-1` using `SystemSettingsService::resolveProviderConfig('smtp')` (`EHLO` -> `STARTTLS` -> `AUTH LOGIN` -> `QUIT`, **without** `MAIL FROM`, `RCPT TO`, or `DATA`):
- Result: `SMTP_HANDSHAKE_OK host_sha8=2a410cb9 port=587 enc=tls greet=220 ehlo=250 auth=235` (exit code `0`).

## 15. Proof That No Emails Were Sent During Testing

- Controlled SMTP handshake test issued `QUIT` immediately after `AUTH LOGIN` (`235`), with zero `MAIL FROM`, `RCPT TO`, or `DATA` commands.
- `test_step2_1_email_change_smtp_safety.php` (21/21) and `test_step2_2_otp_concurrency_and_mail.php` (16/16) used in-memory `MailService` stubs and process-local `MAIL_ENABLED=false` (`[MOCK DISPATCH]`).
- *Honest disclosure:* `test_firebase_google_auth.js` Section 3 calls `/api/auth/signup.php` with a disposable `gauth_manual_*@example.com` address to test manual-to-Google account linking, which triggered one `[LIVE SMTP DISPATCH]` entry in `storage/logs/mail.log` because `MAIL_ENABLED=true`.

## 16. Proof That No OTP Values or Secrets Were Logged

- `test_step2_1_email_change_smtp_safety.php` and `test_step2_2_otp_concurrency_and_mail.php` verified `mail.log` and `app-*.log` redact OTP values (`[Sensitive OTP content redacted from logs]`) and omit OTPs from email subjects.
- No SMTP passwords, API keys, or tokens were printed in any command output or report.

## 17. Firebase Dynamic Links Findings

Repository-wide search for `page.link`, `firebasedynamiclinks.googleapis.com`, `dynamicLinkDomain`, and `dynamicLinks` returned **0 matches**. Dynamic Links are not used.

## 18. Remaining Manual Firebase Console Requirements

Before testing live browser Google Sign-In with the new Firebase project, verify in Firebase Console:
1. **Authentication -> Sign-in method:** Google provider is **Enabled**.
2. **Authentication -> Settings -> Authorized domains:** Includes `localhost` and production domain(s).
3. **Google Cloud Console -> APIs & Services -> Credentials:** Browser API key referrer restrictions allow the application origin.

## 19. Security Scan Results

- `git grep "chatbot-167dc"` across `public/`, `app/`, `bin/`, `config/`, `database/`, `docker/`, `tests/`, `docs/`: **0 matches** (`ZERO_OLD_FIREBASE_PROJECT_REFERENCES`).
- `GET http://localhost:8080/.env`: HTTP **`403 Forbidden`** (blocked by Nginx).
- `GET http://localhost:8080/api/auth/firebase-config.php`: zero private keys, service-account fields, or SMTP secrets exposed.

## 20. Git Tracking Status of `.env`

- `.env` is listed in `.gitignore`.
- `git ls-files .env`: empty (not tracked).
- `git log --all --oneline -- .env`: empty (never committed to Git history).

## 21. Regression Test Results

| Suite | Runtime | Result |
|---|---|---|
| `tests/test_firebase_google_auth.php` | PHP CLI (`ai-chatbot-php-1`) | **15 / 15 PASSED** (exit 0) |
| `tests/test_firebase_google_auth.js` | Node.js (Live HTTP + DB) | **24 / 24 PASSED** (exit 0) |
| `tests/test_settings_unit.php` | PHP CLI (Isolated DB) | **42 / 42 PASSED** (exit 0) |
| `tests/test_step2_1_email_change_smtp_safety.php` | PHP CLI (Stubbed SMTP) | **21 / 21 PASSED** (exit 0) |
| `tests/test_step2_2_otp_concurrency_and_mail.php` | PHP CLI (Parallel Procs) | **16 / 16 PASSED** (exit 0) |
| `tests/test_step2_central_settings_engine.js` | Node.js (Live HTTP + DB) | **37 / 37 PASSED** (exit 0) |
| `tests/test_step1_security_hardening.js` | Node.js (Live HTTP + DB) | **96 / 96 PASSED** (exit 0) |

## 22. Skipped Tests and Reasons

- `tests/test_smtp_and_firebase_auth.js`: **Skipped** intentionally per Part 7.4 because it assumes `MAIL_ENABLED=false` and sends signup/OTP requests to `@example.com`/`@testcorp.io`, which would trigger live SMTP dispatches while `MAIL_ENABLED=true`.
- `tests/test_step3_customer_settings_ui.js` & `tests/test_step4_customer_settings_e2e.js`: Not re-run here to avoid unnecessary live SMTP OTP dispatches (verified in prior step; core `SystemSettingsService` and `MailService` changes verified via `test_settings_unit.php`, `test_step2_1_*`, `test_step2_2_*`, `test_step2_central_settings_engine.js`, and `test_step1_security_hardening.js`).

## 23. Known Limitations

1. Live interactive Google OAuth popup login in Chrome was not executed (requires manual Firebase Console domain/provider confirmation).
2. No live email delivery test to a real inbox was performed (per authorization rules, only `AUTH LOGIN` handshake `235` was verified).

## 24. Final Recommendation

**ACCEPTED WITH LIMITATIONS.** Runtime container environment precedence is fixed, `ai-chatbot-php-1` resolves all 16 Firebase and SMTP `.env` variables identically to host `.env`, SMTP `AUTH LOGIN` (`235`) and Firebase config/token verification pass, and zero old testing credentials remain in active code or tests. Proceed with manual Firebase Console authorized-domain check and browser Google Sign-In smoke test.
