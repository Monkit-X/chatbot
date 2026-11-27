# Customer Settings — Step 2.2: OTP Concurrency & Signup Mail Security Completion Report

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Customer Settings — Step 2.2 (Backend Security Hardening Only)  
**Date:** 2026-11-27  
**Acceptance Status:** **ACCEPTED WITH LIMITATIONS** *(Both confirmed defects are fixed and verified via real multi-process concurrency and stubbed/mocked mail tests; live HTTP suites that invoke `MailService` when `.env` has `MAIL_ENABLED=true` were intentionally withheld to guarantee zero external SMTP traffic, and pre-existing `sendWelcome`/`sendPasswordChangedAlert`/`sendBillingInvoice` positional `true` args remain outside Step 2.2 scope.)*

---

## 1. Preflight Audit Findings

Documented prior to any edits in `docs/STEP_2_2_OTP_MAIL_SECURITY_AUDIT.md`:
- Verified `email_verifications` schema (`PRIMARY (id)`, `idx_email_type`, `idx_token`, `idx_user_id`, `idx_expires_at`), MySQL `REPEATABLE-READ` isolation, and migration ceiling `040_customer_settings_backend.sql` (ID `41`).
- Confirmed both reported issues directly in `app/Services/SettingsService.php` (`requestEmailChange`) and `app/Services/MailService.php` (`sendSignupOtp`) plus all call sites.

---

## 2. Confirmation of Email-Change Concurrency Race

**Confirmed.** Prior to Step 2.2, `SettingsService::requestEmailChange()` executed `users` lookup, password validation, duplicate-email check, 60-second `resend_available_at` cooldown query, old OTP invalidation, `INSERT INTO email_verifications`, `pending_email` update, and `audit_logs` write outside any database transaction or `FOR UPDATE` lock. Under InnoDB `REPEATABLE-READ`, two simultaneous requests for the same user (including when no prior `email_verifications` row exists) could both pass the cooldown check and create two separate valid OTP records.

---

## 3. Exact Locking & Transaction Correction Implemented (`app/Services/SettingsService.php`)

In `SettingsService::requestEmailChange()` (lines 189–299):
1. Probed `pending_email` column availability and validated email/password inputs before starting transaction.
2. Opened `$pdo->beginTransaction()`.
3. Acquired an exclusive row lock on the stable primary account row: `SELECT id, name, email, password_hash FROM users WHERE id = :id LIMIT 1 FOR UPDATE` — serializing all concurrent requests for the same user even when zero previous `email_verifications` rows exist.
4. Executed password check, same-email check, non-enumerating duplicate email check, 60-second `resend_available_at` cooldown check, previous-row invalidation, CSPRNG 6-digit OTP generation, bcrypt hashing (`email_verifications.token`, `otp_code = NULL`, 5-min TTL, `max_attempts = 3`, 60-sec cooldown), `pending_email` update, and redacted `audit_logs` entry inside the serialized transaction.
5. Rolled back on any pre-dispatch validation/cooldown exception; otherwise committed `$pdo->commit()` **before** invoking `MailService::sendEmailChangeOtp()`, ensuring no InnoDB lock is held across slow SMTP I/O.
6. Wrapped `MailService::sendEmailChangeOtp()` in `try/catch (Throwable)` post-commit, logging only the exception class (`error_log`) so failed mail delivery never exposes OTPs or lets callers bypass the committed 60-second cooldown.

---

## 4. Concurrency Test Method & Evidence (`tests/test_step2_2_otp_concurrency_and_mail.php`)

- Spawned **two simultaneous child PHP processes** (`proc_open`) against an isolated temporary MySQL DB (`chatbot_test_step22_conc_<pid>`) on independent PDO connections, released at the exact same millisecond via a synchronized barrier file (`step22_barrier_<pid>.go`), starting with **zero** prior `email_verifications` rows for `user_id = 1`.
- **Observed Result:**
  - Outcomes sorted: strictly `['cooldown', 'issued']` (`1` succeeded, `1` blocked with `"Please wait ... seconds before requesting another email verification code."`).
  - Total stubbed dispatches across both processes: `1`.
  - Active `email_change` rows in `email_verifications`: `1`.
- Lock-release proof: `MailService::$onEmailChangeOtp` callback verified `$pdo->inTransaction() === false` AND a second independent MySQL connection (`$pdo2`) successfully acquired `SELECT id FROM users WHERE id = 2 FOR UPDATE` while mail dispatch was in progress.
- Failed dispatch test: simulated `RuntimeException` inside mail dispatch left the committed OTP & 60s `resend_available_at` intact, and an immediate follow-up `requestEmailChange()` call was rejected by the 60s cooldown.

---

## 5. Before / After Behavior

- **Before:** Concurrent `requestEmailChange` calls under `REPEATABLE-READ` could race past the unlocked cooldown check; SMTP was invoked inside the same unserialized method flow.
- **After:** Row lock `FOR UPDATE` on `users.id` serializes all concurrent issuance attempts per user; DB state commits cleanly prior to mail dispatch; cooldown cannot be bypassed on mail failure or concurrency.

---

## 6. 60-Second Cooldown Confirmation

Confirmed enforced in both `test_step2_2_otp_concurrency_and_mail.php` (simultaneous race, failed-dispatch retry blocked, and post-60s reissue succeeding) and `test_step2_1_email_change_smtp_safety.php` (`21/21 PASS`).

---

## 7. Five-Minute Expiry & Three-Attempt Limit Confirmation

Unchanged and verified: `expires_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE)` (`> 240s && <= 305s` checked), `max_attempts = 3`, `attempts = 3` permanently locks OTP (`used_at = NOW(), token = NULL`), `users.email` remains untouched until verification succeeds, and OTP replay is rejected.

---

## 8. Signup OTP Subject Correction (`app/Services/MailService.php`)

Updated `MailService::sendSignupOtp()` (lines 106–136):
- Replaced `$subject = "Your Monk IT X Verification Code: {$otpCode}";` with `$subject = 'Your Monk IT X Email Verification Code';` (zero OTP digits, tokens, or secrets in subject).
- Escaped `$toName` and `$otpCode` with `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` in HTML body.

---

## 9. Method Signature & Argument Alignment

- **Public Signature Unchanged:** `sendSignupOtp(string $toEmail, string $toName, string $otpCode, int $expiryMinutes = 15): array` — 100% backward compatible with all existing callers.
- **Internal `sendRaw()` Call Fixed:**
  - Before: `return self::sendRaw($toEmail, $toName, $subject, $html, true);` *(passed boolean `true` as 5th arg `?string $textBody` — causing `TypeError` under `strict_types=1` — while leaving 6th arg `$redactBodyInLog = false`!)*.
  - After: constructed plain-text `$textBody` containing the OTP cleanly and called `return self::sendRaw($toEmail, $toName, $subject, $html, $textBody, true);`, aligning `$htmlBody` (pos 4), `$textBody` (pos 5), and `$redactBodyInLog = true` (pos 6).

---

## 10. All Affected Call Sites

Verified via workspace grep across `app/`, `public/`, `tests/`:
1. `SettingsService::requestEmailChange()` caller: `public/api/settings/profile/request-email-change.php` (line 41).
2. `MailService::sendSignupOtp()` callers (all match unchanged 4-arg signature):
   - `public/api/auth/signup.php` (line 235)
   - `public/api/auth/send-otp.php` (line 105) *(also serves `public/api/auth/resend-verification.php`)*
   - `public/api/auth/login.php` (line 153)

---

## 11. Log-Redaction Test Results

Verified in `test_step2_2_otp_concurrency_and_mail.php` with real `MailService::sendSignupOtp()` (`619482`) under process-local `MAIL_ENABLED=false`:
- `mail.log` logged `Subject: Your Monk IT X Email Verification Code | [Sensitive OTP content redacted from logs]` — **zero OTP digits** in subject or log line.
- Application log (`app-2026-11-27.log`) contained **zero** signup OTP digits.

---

## 12. SMTP Mock / Stub Evidence

- Email-change concurrency & safety suites eagerly stubbed `App\Services\MailService` before `vendor/autoload.php` loaded (with `sendRaw()` throwing `RuntimeException` if reached), capturing dispatches strictly in memory.
- Real `MailService::sendSignupOtp()` spy verification injected capture on `self::sendRaw` in an isolated subprocess, proving `$subject === 'Your Monk IT X Email Verification Code'`, escaped HTML + plain-text bodies contain `$otpCode`, and `$redactBodyInLog === true`.
- Real `MailService::sendSignupOtp()` execution check used process-local `putenv('MAIL_ENABLED=false')` cleanly without touching `.env`.

---

## 13. Confirmation: No External SMTP Socket Opened

No live HTTP email-triggering routes were invoked during Step 2.2, and all isolated PHP processes used in-memory stubs or `putenv('MAIL_ENABLED=false')`, bypassing `sendSmtpSocket()` (`stream_socket_client`).

---

## 14. Confirmation: No Real Email Was Sent

Inspected tail of `storage/logs/mail.log`: zero `[LIVE SMTP DISPATCH]` entries were written on Step 2.2 (`10:28–10:34 UTC`); only `[MOCK DISPATCH] (MAIL_ENABLED=false)` test lines appeared.

---

## 15. Files Created & Modified

- **Modified (Production Scope — Fixes A & B only):**
  - `app/Services/SettingsService.php` (`requestEmailChange` serialized `FOR UPDATE` locking + post-commit dispatch)
  - `app/Services/MailService.php` (`sendSignupOtp` generic subject + HTML escaping + plain-text `$textBody` + `$redactBodyInLog = true` alignment)
- **Added (Tests & Docs):**
  - `tests/test_step2_2_otp_concurrency_and_mail.php`
  - `docs/STEP_2_2_OTP_MAIL_SECURITY_AUDIT.md`
  - `docs/STEP_2_2_OTP_MAIL_SECURITY_COMPLETION_REPORT.md`

---

## 16. Database or Migration Changes

**None.** No new migrations created; existing applied migrations (through `040_customer_settings_backend.sql`) and live production database schema were preserved unchanged.

---

## 17. Functional Test Results (`test_step2_2_otp_concurrency_and_mail.php`)

- **Command:** `php -d display_errors=1 /var/www/html/tests/test_step2_2_otp_concurrency_and_mail.php`
- **Exit Code:** `0`
- **Result:** **16 PASSED, 0 FAILED**

---

## 18. Regression Test Results

| Suite | Result | Exit | Notes |
|---|---|---|---|
| `tests/test_step2_2_otp_concurrency_and_mail.php` | **16 PASSED, 0 FAILED** | `0` | True 2-process concurrency + real `sendSignupOtp` argument/log tests |
| `tests/test_settings_unit.php` | **42 PASSED, 0 FAILED** | `0` | Isolated DB + stubbed `MailService` |
| `tests/test_step2_1_email_change_smtp_safety.php` | **21 PASSED, 0 FAILED** | `0` | Isolated DB + stubbed `MailService` |
| `tests/verify_settings_api_live.js` | **40 PASSED, 0 FAILED** | `0` | No email/payment calls |
| `tests/test_rate_limiting_and_csrf.js` | **17 / 17 PASSED** | `0` | Auth/CSRF/rate-limit checks |
| `tests/test_step1_security_hardening.js` | **96 / 96 PASSED** | `0` | Security, RBAC, session invalidation, signup validation (`400` pre-mail) |
| `tests/test_step2_central_settings_engine.js` | **37 / 37 PASSED** | `0` | Central engine & SMTP resolver check |
| `tests/test_step2_1_cache_sse_hardening.js` | **23 / 23 PASSED** | `0` | Cache permissions & SSE concurrency |
| `tests/test_step3_super_admin_settings_ui.js` | **65 / 65 PASSED** | `0` | Admin UI integration contracts |

*(Note: While running `task-30497` concurrently with user IDE activity around `10:30:11 UTC`, an initial run of `test_step1_security_hardening.js` hit a transient parse error in `app/Services/BillingService.php` saved cleanly 6 seconds later at `10:30:17 UTC`; `php -l BillingService.php` passed with 0 errors and the clean sequential re-run in `task-30511` passed `96/96`.)*

---

## 19. PHP Lint Results (`php -l`)

All 5 Step 2.2 modified/new PHP files + `BillingService.php` passed with `No syntax errors detected`:
- `app/Services/SettingsService.php`
- `app/Services/MailService.php`
- `tests/test_settings_unit.php`
- `tests/test_step2_1_email_change_smtp_safety.php`
- `tests/test_step2_2_otp_concurrency_and_mail.php`

---

## 20. Skipped Tests & Reasons

To honor the strict Step 2.2 zero-SMTP rule under pre-existing `.env` `MAIL_ENABLED=true`:
- `tests/test_customer_settings_step2.js` — **Skipped** (calls `/api/settings/profile/request-email-change.php` and `/api/team/invite.php`, which trigger outbound SMTP when `MAIL_ENABLED=true`).
- `tests/test_forgot_password_otp.js` & `tests/test_smtp_and_firebase_auth.js` — **Skipped** (call `/api/auth/signup.php`, `/api/auth/send-otp.php`, and `/api/auth/forgot-password.php`, which dispatch live SMTP emails under `MAIL_ENABLED=true`).
- All email-change OTP concurrency, signup OTP formatting/redaction, and verification rules were tested safely using isolated DBs and stubbed/mocked transport.

---

## 21. Git Status Summary

Verified Step 2.2 changes affect only:
- `M app/Services/SettingsService.php`
- `M app/Services/MailService.php`
- `?? tests/test_step2_2_otp_concurrency_and_mail.php`
- `?? docs/STEP_2_2_OTP_MAIL_SECURITY_AUDIT.md`
- `?? docs/STEP_2_2_OTP_MAIL_SECURITY_COMPLETION_REPORT.md`

All unrelated changes, `.env`, `public/index.html`, `public/admin/`, and customer frontend assets remain untouched.

---

## 22. Known Observations (Out of Step 2.2 Scope)

- In `app/Services/MailService.php`, three other helper methods (`sendWelcome` L238, `sendPasswordChangedAlert` L269, and `sendBillingInvoice` L354) still pass boolean `true` as the 5th positional argument (`?string $textBody`) to `sendRaw()`. Preserved untouched per Step 2.2 strict two-issue boundary; recommend aligning them cleanly in a dedicated follow-up if needed.
- Harmless PHP CLI header warnings appear when `SaaSAuth::refreshSessionVersion()` runs after `echo` inside CLI test scripts (all assertions pass).

---

## 23. Final Recommendation

Approve Step 2.2 (**ACCEPTED WITH LIMITATIONS**). Both verified security issues (email-change OTP issuance race condition and `sendSignupOtp` OTP subject leak / positional argument misalignment) are resolved cleanly without altering `.env`, production schemas, or frontend code. **Halted cleanly prior to Customer Settings Step 3 Frontend.**
