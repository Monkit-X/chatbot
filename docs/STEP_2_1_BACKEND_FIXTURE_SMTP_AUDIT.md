# Customer Settings — Step 2.1: Backend Fixture & SMTP Safety Preflight Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Customer Settings — Step 2.1 (Backend Verification & Test-Fixture Maintenance Only)  
**Date:** 2026-11-27  
**Status:** Preflight Inspection Complete (Written Prior to Test Modifications)

---

## 1. Git Status & Environment Baseline

- Inspected `git status --short` prior to any edits: existing Step 1–3 and Customer Settings Step 2 working-tree changes remain intact; no frontend files, `.env`, or production database schemas were touched.
- `.env` pre-existing mail configuration (`Config::getBool('MAIL_ENABLED', false)`): confirmed `MAIL_ENABLED=true` and `MAIL_HOST` non-empty (`source=env`). Secrets and credentials were never printed.

---

## 2. Root Cause Confirmation: `tests/test_settings_unit.php` (`38/39` Failure)

- **Exact Failing Assertion:** `Valid password change threw exception (SQLSTATE[42S22]: Column not found: 1054 Unknown column 'session_version' in 'field list')`.
- **Fixture Inspection (`tests/test_settings_unit.php`, lines 41–50):**
  - The isolated temporary database (`chatbot_test_settings`) defines `CREATE TABLE users` with only `id`, `name`, `email`, `password_hash`, `status`, `last_login_at`, `created_at`, `updated_at`.
  - It predates Migration `038_add_user_session_version.sql`, which added:
    ```sql
    ALTER TABLE `users`
        ADD COLUMN `session_version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `password_hash`;
    ```
  - Verified live MySQL `SHOW CREATE TABLE users` confirms production schema has `session_version int unsigned NOT NULL DEFAULT '1'`.
- **Production Logic Inspected (`app/Services/SettingsService.php`, lines 527–556):**
  - `SettingsService::changePassword()` updates `password_hash = :hash, session_version = session_version + 1, updated_at = NOW()` and reads back `SELECT session_version FROM users WHERE id = :user_id LIMIT 1`.
  - **Additional SMTP Discovery inside `test_settings_unit.php`:** Line 547 of `SettingsService::changePassword()` also invokes `MailService::sendPasswordChangedAlert($userData['email'], ...)` (`tarun@monkitx.com` in the unit fixture). Once `session_version` is fixed in the fixture, running `test_settings_unit.php` directly inside the container where `.env` has `MAIL_ENABLED=true` would attempt an external SMTP connection unless the isolated unit test overrides process-local `MAIL_ENABLED=false` or stubs `App\Services\MailService` in memory!

---

## 3. Email-Change & `MailService` Inspection Findings

Inspected `public/api/settings/profile/request-email-change.php`, `verify-email-change.php`, `app/Services/SettingsService.php` (lines 189–398), `app/Services/MailService.php` (lines 17–200 & 474–623), and `app/Config/Config.php`:

| Verification Question | Observed Finding |
|---|---|
| 1. Does email-change initiation invoke `MailService`? | **Yes.** `SettingsService::requestEmailChange()` calls `MailService::sendEmailChangeOtp($newEmail, $name, $otpCode, 5)` on line 266. |
| 2. Would transport attempt live SMTP when `MAIL_ENABLED=true`? | **Yes.** `MailService::sendRaw()` resolves `SystemSettingsService::resolveProviderConfig('smtp')`. When `MAIL_ENABLED=true` and `host` is non-empty, line 67 invokes `self::sendSmtpSocket()` (`stream_socket_client`, line 500). `Config::get()` prioritizes `getenv()` over `.env`, allowing isolated unit tests to prevent live socket calls cleanly without altering `.env`. |
| 3. Are OTPs stored only as secure hashes? | **Yes.** Line 244 hashes the 6-digit CSPRNG OTP using `password_hash($otpCode, PASSWORD_BCRYPT)` and stores it in `email_verifications.token`, leaving `otp_code = NULL`. |
| 4. Do plaintext OTPs appear in DB, responses, logs, exceptions, or subjects? | **No** for email-change: `otp_code` is `NULL`; `request-email-change.php` returns only `pending_email`, `expires_in_minutes`, `cooldown_seconds`, `max_attempts`; `audit_logs` records only `pending_email_domain`; `sendEmailChangeOtp()` sets subject `'Your Monk IT X Email Change Verification Code'` (no OTP) and passes `$redactBodyInLog = true` (`[Sensitive OTP content redacted from logs]` in mock mode). *(Pre-existing side note outside Step 2.1 change scope: older `MailService::sendSignupOtp()` on lines 114 & 131 puts `$otpCode` in subject and passes `true` as `$textBody` instead of `$redactBodyInLog`.)* |
| 5. Are 5-minute expiry and max 3 incorrect attempts enforced? | **Yes.** `requestEmailChange()` inserts `expires_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE)` and `max_attempts = 3`. `verifyEmailChange()` enforces expiry (`is_expired`) and `min(3, max(1, max_attempts))`, locking the row (`used_at = NOW(), token = NULL`) on the 3rd failure. |
| 6. Is 60-second resend cooldown enforced? | **Yes.** `requestEmailChange()` checks `resend_available_at` (`DATE_ADD(NOW(), INTERVAL 60 SECOND)`) and throws `RuntimeException` -> HTTP `429`. |
| 7. Does old account email remain unchanged until verification succeeds? | **Yes.** Only `users.pending_email` is set during request; `users.email` is updated inside `verifyEmailChange()`'s transaction after `password_verify()` succeeds. |
| 8. Can existing email addresses be enumerated? | **No.** Duplicate check (lines 233–237) returns generic `'Unable to use this email address. Please try a different email.'` without revealing account IDs or ownership details. |
| 9. Can repeated/concurrent requests bypass OTP restrictions? | **Verification is serialized; Initiation has a minor non-blocking lock gap.** `verifyEmailChange()` wraps check + attempt count + consumption inside `$pdo->beginTransaction()` + `SELECT ... FOR UPDATE`. However, `requestEmailChange()` (lines 217–259) checks `resend_available_at` and inserts the new OTP row outside a `FOR UPDATE` transaction (bounded in the API layer by `RateLimiter::enforce('email_change_req:' . $userId, 5, 300, false)`). Documented for review without modifying production code in Step 2.1. |

---

## 4. Regression Suite Side-Effect Inspection

Before running Section 4 regressions under pre-existing `MAIL_ENABLED=true`:
- **`tests/test_settings_unit.php`**: After adding `session_version` to its isolated `users` table, line 547 of `SettingsService::changePassword()` would attempt SMTP to `tarun@monkitx.com` unless process-local `putenv('MAIL_ENABLED=false')` or an in-memory `MailService` stub is applied inside the unit test file.
- **`tests/test_customer_settings_step2.js`**: **Triggers real SMTP connections** on line 302 (`POST /api/settings/profile/request-email-change.php`) and line 382 (`POST /api/team/invite.php`) when `MAIL_ENABLED=true`. Per Section 4 rules ("do not trigger external side effects" and "do not modify unrelated tests to obtain passing results"), this live script must **not** be executed directly while `MAIL_ENABLED=true` is active in `.env`. Email-change + OTP + `MailService` stub safety will be tested safely in a new isolated unit test (`tests/test_step2_1_email_change_smtp_safety.php`), while existing safe suites are verified below.
- **Pending inspection confirmation:** `verify_settings_api_live.js`, `test_step1_security_hardening.js`, `test_step2_central_settings_engine.js`, `test_step2_1_cache_sse_hardening.js`, and `test_step3_super_admin_settings_ui.js` are being scanned concurrently for any email/payment side effects prior to execution.
