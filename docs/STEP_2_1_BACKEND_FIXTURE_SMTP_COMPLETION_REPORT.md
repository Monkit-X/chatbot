# Customer Settings — Step 2.1: Backend Test Fixture & SMTP Safety Completion Report

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Customer Settings — Step 2.1 (Backend Verification & Test-Fixture Maintenance Only)  
**Date:** 2026-11-27  
**Acceptance Status:** **ACCEPTED WITH LIMITATIONS**

---

## 1. Confirmed Cause of Original Unit Test Failure

Verified directly against `tests/test_settings_unit.php`, `database/migrations/038_add_user_session_version.sql`, live `SHOW CREATE TABLE users`, and `app/Services/SettingsService.php`:
- `tests/test_settings_unit.php` creates an isolated temporary database (`chatbot_test_settings`) whose `CREATE TABLE users` block omitted `session_version INT UNSIGNED NOT NULL DEFAULT 1`.
- `SettingsService::changePassword()` (line 527) executes `UPDATE users SET password_hash = :hash, session_version = session_version + 1, updated_at = NOW() WHERE id = :user_id` and selects `session_version`, producing `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'session_version' in 'field list'`.
- Secondary finding confirmed in preflight: once `session_version` exists, line 547 of `SettingsService::changePassword()` calls `MailService::sendPasswordChangedAlert('tarun@monkitx.com', ...)`, which would attempt an external SMTP socket under `.env` `MAIL_ENABLED=true` unless isolated in test memory.

---

## 2. Test Fixture Changes Made

In `tests/test_settings_unit.php`:
1. Added `session_version INT UNSIGNED NOT NULL DEFAULT 1` to `CREATE TABLE users` matching `038_add_user_session_version.sql` and live MySQL schema.
2. Added process-local `putenv('MAIL_ENABLED=false')` and an eager in-memory stub for `App\Services\MailService` prior to loading `vendor/autoload.php` so `SettingsService::changePassword()` executes real hashing, `session_version` increment, and audit logging without ever loading real SMTP socket transport or modifying `.env`.
3. Preserved all existing password validation, hash verification, and audit log assertions without weakening or skipping any checks.

---

## 3. Files Modified & Added

- **Modified:**
  - `tests/test_settings_unit.php` — Isolated test fixture `users.session_version` correction + eager in-memory `MailService` stub for CLI safety.
- **Added:**
  - `tests/test_step2_1_email_change_smtp_safety.php` — Dedicated isolated email-change OTP & stubbed SMTP safety test suite (`chatbot_test_smtp_safety_<pid>`).
  - `docs/STEP_2_1_BACKEND_FIXTURE_SMTP_AUDIT.md` — Preflight inspection and audit report.
  - `docs/STEP_2_1_BACKEND_FIXTURE_SMTP_COMPLETION_REPORT.md` — Final Step 2.1 completion report.
- **Untouched (Strict Boundary Compliance):** `.env`, production APIs (`public/api/*`), auth/RBAC/team/billing services, applied migrations/production schema, `public/index.html`, `public/admin/`, and customer frontend assets were **not modified**.

---

## 4. Password-Change Test Results (`tests/test_settings_unit.php`)

- **Command:** `php -d display_errors=1 /var/www/html/tests/test_settings_unit.php`
- **Exit Code:** `0`
- **Result:** **42 PASSED, 0 FAILED** *(previously 38/39 failed; fixing the exception inside the valid password-change block unblocked the 3 downstream assertions checking `password_verify()` on the new hash, rejection of old hash, and `security.password_changed` in `audit_logs`, resulting in all 42 assertions executing cleanly)*.

---

## 5. Email-Change Flow Findings

Verified from `public/api/settings/profile/request-email-change.php`, `verify-email-change.php`, `app/Services/SettingsService.php` (lines 189–398), and `app/Security/RateLimiter.php`:
- `SettingsService::requestEmailChange()` verifies `current_password`, enforces non-enumerating duplicate checks, enforces a 60-second resend cooldown (`resend_available_at`), stores ONLY `password_hash($otpCode, PASSWORD_BCRYPT)` in `email_verifications.token` (`otp_code = NULL`, `type = 'email_change'`, 5-minute TTL, `max_attempts = 3`), updates `users.pending_email` (leaving `users.email` untouched), logs only `pending_email_domain` to `audit_logs`, and calls `MailService::sendEmailChangeOtp()`.
- `SettingsService::verifyEmailChange()` serializes attempts inside `$pdo->beginTransaction()` + `SELECT ... FOR UPDATE`, enforces 5-minute expiry and 3-attempt lock (`used_at = NOW(), token = NULL`), performs constant-time `password_verify()`, commits `users.email`, clears `pending_email`, and increments `users.session_version`.
- **Minor Concurrency Observation (Documented, Not Modified in Step 2.1):** `requestEmailChange()` performs the cooldown `SELECT` and `INSERT` outside a `FOR UPDATE` DB lock; burst abuse is bounded by `RateLimiter::enforce('email_change_req:' . $userId, 5, 300, false)`.

---

## 6. Actual `MailService` Dispatch Behavior When `MAIL_ENABLED=true`

- `.env` contains pre-existing `MAIL_ENABLED=true` and non-empty `MAIL_HOST` (`source=env`).
- In `app/Services/MailService.php`, `sendRaw()` calls `SystemSettingsService::resolveProviderConfig('smtp')`. When `MAIL_ENABLED=true` and `host` is non-empty, `sendRaw()` opens a live TCP/TLS/SSL connection via `sendSmtpSocket()` (`stream_socket_client`, line 500) during any live endpoint invocation (`request-email-change.php`, `team/invite.php`, `change-password.php`).
- **Pre-existing Side Note (Out of Step 2.1 Scope):** Unlike `sendEmailChangeOtp()` (clean subject `'Your Monk IT X Email Change Verification Code'` + `$redactBodyInLog = true`), older `MailService::sendSignupOtp()` (lines 114 & 131) places `$otpCode` in the subject and passes `true` to `$textBody` rather than `$redactBodyInLog`.

---

## 7. Stub / Mock Testing Evidence (`tests/test_step2_1_email_change_smtp_safety.php`)

- **Command:** `php -d display_errors=1 /var/www/html/tests/test_step2_1_email_change_smtp_safety.php`
- **Exit Code:** `0`
- **Result:** **21 PASSED, 0 FAILED**
- **Stub Architecture:** Eagerly defines `App\Services\MailService` before `vendor/autoload.php` (throwing `RuntimeException` if `sendRaw()` is bypassed, with no `stream_socket_client` implementation present) while setting process-local `MAIL_ENABLED=false`. Captures dispatches cleanly in `MailService::$calls` against isolated temporary DB `chatbot_test_smtp_safety_<pid>`.
- Additionally executed an isolated PHP subprocess invoking the real `MailService::sendEmailChangeOtp()` with `putenv('MAIL_ENABLED=false')`, verifying mocked return, omission of OTP from email subject, and `[Sensitive OTP content redacted from logs]` in `mail.log`.

---

## 8. Confirmation: No External SMTP Connection Attempted

- Isolated PHP suites stubbed `App\Services\MailService` cleanly before `SettingsService` or Composer loaded `app/Services/MailService.php`.
- The real `MailService` formatting check used process-local `putenv('MAIL_ENABLED=false')`, bypassing `sendSmtpSocket()` (`[MOCK DISPATCH] (MAIL_ENABLED=false)`).
- Any existing HTTP live suite paths that trigger outbound mail (`test_customer_settings_step2.js` lines 302 & 382) were withheld from execution.

---

## 9. Confirmation: No Real Email Was Sent

Inspected tail of `storage/logs/mail.log`: zero `[LIVE SMTP DISPATCH]` entries exist during the entire Step 2.1 session. Only one `[MOCK DISPATCH] (MAIL_ENABLED=false)` log line for `mocked@example.invalid` (`2026-11-27 10:07:29` UTC) was written, with OTP content redacted.

---

## 10. OTP Security Verification Results

Verified in `test_step2_1_email_change_smtp_safety.php` (`21/21 PASS`):
- Incorrect password rejected (`MailService` not called).
- Duplicate target email rejected without user enumeration (`MailService` not called).
- Plaintext OTP absent from `email_verifications.otp_code` (`NULL`), return payload, `audit_logs.metadata`, exceptions, email subject, and `mail.log`.
- `email_verifications.token` stores `$2y$` bcrypt hash matching captured OTP.
- 60-second resend cooldown enforced (`RuntimeException`, no second dispatch).
- 5-minute TTL enforced; expired OTP rejected without modifying `users.email`.
- Maximum 3 incorrect attempts enforced (`attempts = 3`, row locked `used_at IS NOT NULL, token = NULL`), old email preserved.
- Successful OTP updates `users.email`, clears `pending_email`, increments `users.session_version`, and rejects OTP replay.

---

## 11. Regression Suite Results

| Suite | Command | Exit | Assertion Counts | Skipped / Notes |
|---|---|---|---|---|
| `tests/test_settings_unit.php` | `php -d display_errors=1 /var/www/html/tests/test_settings_unit.php` | `0` | **42 PASSED, 0 FAILED** | Stubbed `MailService` in CLI memory |
| `tests/test_step2_1_email_change_smtp_safety.php` | `php -d display_errors=1 /var/www/html/tests/test_step2_1_email_change_smtp_safety.php` | `0` | **21 PASSED, 0 FAILED** | Stubbed `MailService` + isolated mock check |
| `tests/verify_settings_api_live.js` | `node d:\projects\ai-chatbot\tests\verify_settings_api_live.js` | `0` | **40 PASSED, 0 FAILED** | None; 0 email/payment calls |
| `tests/test_step1_security_hardening.js` | `node d:\projects\ai-chatbot\tests\test_step1_security_hardening.js` | `0` | **96 / 96 PASSED** | None; signup uses invalid 7-char pw (`400` pre-mail) |
| `tests/test_step2_central_settings_engine.js` | `node d:\projects\ai-chatbot\tests\test_step2_central_settings_engine.js` | `0` | **37 / 37 PASSED** | None; local Razorpay test order in Section G; SMTP resolved without send |
| `tests/test_step2_1_cache_sse_hardening.js` | `node d:\projects\ai-chatbot\tests\test_step2_1_cache_sse_hardening.js` | `0` | **PASS** (16/16 checks, exit `0`) | None; 0 email calls |
| `tests/test_step3_super_admin_settings_ui.js` | `node d:\projects\ai-chatbot\tests\test_step3_super_admin_settings_ui.js` | `0` | **65 / 65 PASSED** | None; confirms `btnSendTestEmail` stays disabled |
| `tests/test_customer_settings_step2.js` | *Not re-run under Step 2.1* | `N/A` | **SKIPPED (live mail safety)** | Pre-inspection found live HTTP calls to `/api/settings/profile/request-email-change.php` (L302) & `/api/team/invite.php` (L382) which trigger live SMTP under pre-existing `MAIL_ENABLED=true`. Previously passed `85/85` in Step 2; email-change OTP covered via `test_step2_1_email_change_smtp_safety.php`. |

---

## 12. PHP Lint Results (`php -l`)

- `tests/test_settings_unit.php`: `No syntax errors detected`
- `tests/test_step2_1_email_change_smtp_safety.php`: `No syntax errors detected`

---

## 13. Git Status Summary

- **Step 2.1 changes only:** `M tests/test_settings_unit.php` (`+27 lines`), `?? tests/test_step2_1_email_change_smtp_safety.php`, `?? docs/STEP_2_1_BACKEND_FIXTURE_SMTP_AUDIT.md`, `?? docs/STEP_2_1_BACKEND_FIXTURE_SMTP_COMPLETION_REPORT.md`.
- `.env`, `public/index.html`, `public/admin/`, `public/dashboard/`, and production backend PHP files were preserved completely unchanged from pre-Step-2.1 state.

---

## 14. Known Limitations & Unresolved Review Items

1. **Live Suite Constraint under `MAIL_ENABLED=true`:** While `.env` keeps `MAIL_ENABLED=true`, live HTTP test paths calling `request-email-change.php` or `team/invite.php` (`test_customer_settings_step2.js`) will attempt real SMTP dispatches and therefore remain skipped in non-mail regression runs unless executed in a mock-mail test environment.
2. **Non-blocking Initiation Lock Note:** `SettingsService::requestEmailChange()` does not wrap cooldown check + OTP insert in a `FOR UPDATE` DB transaction (relying on `RateLimiter` 5/5m at endpoint level).
3. **Out-of-Scope Pre-Existing Note (`MailService::sendSignupOtp`):** Pre-existing signup OTP mail helper places `$otpCode` in email subject and misaligns positional `$textBody`/`$redactBodyInLog` parameters.
4. **Harmless CLI Session Notice:** Calling `SaaSAuth::refreshSessionVersion()` from PHP CLI unit tests after `echo` triggers benign PHP session header warnings (`42/42` and `21/21` assertions unaffected).

---

## 15. Final Recommendation

Approve Step 2.1 (**ACCEPTED WITH LIMITATIONS**). Optional hardening before or alongside Step 3: add `FOR UPDATE` locking around `SettingsService::requestEmailChange()`, fix `MailService::sendSignupOtp()` positional parameters, and consider adding a `--skip-mail` mode or Mailpit/stub override for `test_customer_settings_step2.js` in automated CI. **Halted prior to Customer Settings Step 3 Frontend.**
