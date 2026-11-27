# Customer Settings — Step 2.2: OTP Concurrency & Signup Mail Security Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Customer Settings — Step 2.2 (Backend Security Hardening Only)  
**Date:** 2026-11-27  
**Status:** Preflight Audit Complete (Written Prior to Code Modifications)

---

## 1. Git Status & Applied Migration Baseline

- Inspected `git status --short`: all prior Step 1–3, Customer Settings Step 2, and Step 2.1 uncommitted changes remain preserved; `.env` has pre-existing `MAIL_ENABLED=true`.
- Latest applied migration (`schema_migrations`): ID `41` (`040_customer_settings_backend.sql`, executed `2026-11-27 08:05:57`).
- MySQL transaction isolation level verified live: `GLOBAL = REPEATABLE-READ`, `SESSION = REPEATABLE-READ`.
- `email_verifications` schema & indexes verified live: `PRIMARY KEY (id)`, `KEY idx_email_type (email, type)`, `KEY idx_token (token)`, `KEY idx_user_id (user_id)`, `KEY idx_expires_at (expires_at)`, `type ENUM('signup_otp','email_verify','password_reset','email_change','phone_change')`.

---

## 2. Finding A — Confirmed Email-Change OTP Concurrency Race (`SettingsService::requestEmailChange`)

### Observed Code (`app/Services/SettingsService.php`, lines 189–281)
- Call sites inspected: `public/api/settings/profile/request-email-change.php` (line 41).
- Currently, `SettingsService::requestEmailChange()`:
  1. Queries `users` (`SELECT id, name, email, password_hash FROM users WHERE id = :id LIMIT 1`, line 205) with **no transaction** and **no `FOR UPDATE` lock**.
  2. Queries `email_verifications` for active cooldown (`resend_available_at`, lines 217–223) with **no lock** (and when no previous row exists, there is no row to lock regardless).
  3. Checks duplicate email in `users`, invalidates previous rows, inserts a new `email_change` OTP row (lines 246–258), updates `users.pending_email` (line 261), dispatches `MailService::sendEmailChangeOtp()` (line 266), and writes `audit_logs` (line 271) — all outside a transaction.
- **Confirmed Concurrency Defect:** Under InnoDB `REPEATABLE-READ`, two concurrent requests for the same `$userId` arriving before either inserts/commits both pass the `resend_available_at` check (including the first-issuance case where no prior `email_verifications` row exists), insert two separate `email_change` OTP rows, and trigger two outbound emails within the 60-second cooldown window.
- **Existing Protections to Preserve:** 5-minute TTL, max 3 incorrect verification attempts (`verifyEmailChange` already locks via `beginTransaction()` + `FOR UPDATE`), 60-second cooldown, bcrypt storage (`token` column, `otp_code = NULL`), anti-enumeration error text, old `users.email` untouched until verification, `session_version` bump + `refreshSessionVersion()` on verification, replay prevention, `RateLimiter::enforce('email_change_req:' . $userId, 5, 300, false)`.
- **Planned Fix:** Wrap the user lookup, password check, same-email check, 60-second cooldown check, duplicate-email check, previous-row invalidation, OTP insertion, `pending_email` update, and audit write inside `$pdo->beginTransaction()` locking the stable `users` row (`SELECT ... FROM users WHERE id = :id LIMIT 1 FOR UPDATE`), committing **before** invoking `MailService::sendEmailChangeOtp()` so no DB transaction or row lock is ever held open during SMTP socket I/O. Mail failures after commit are handled cleanly without rolling back `resend_available_at` (preventing cooldown bypass) and without leaking the OTP. No DB migration is needed.

---

## 3. Finding B — Confirmed Signup OTP Subject Exposure & Argument Misalignment (`MailService::sendSignupOtp`)

### Observed Signature & Body (`app/Services/MailService.php`, lines 17–24 & 108–132)
```php
public static function sendRaw(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    ?string $textBody = null,
    bool $redactBodyInLog = false
): array

public static function sendSignupOtp(
    string $toEmail,
    string $toName,
    string $otpCode,
    int $expiryMinutes = 15
): array {
    $subject = "Your Monk IT X Verification Code: {$otpCode}";
    ...
    $html = self::wrapTemplate($subject, $content);
    return self::sendRaw($toEmail, $toName, $subject, $html, true);
}
```

### All Observed Call Sites
1. `public/api/auth/signup.php:235` — `MailService::sendSignupOtp($email, $name, $otpCode, 15);`
2. `public/api/auth/send-otp.php:105` — `$mailResult = MailService::sendSignupOtp($email, $userName, $otpCode, 15);` *(also handles `public/api/auth/resend-verification.php` via forward)*
3. `public/api/auth/login.php:153` — `MailService::sendSignupOtp($email, $user['name'], $otpCode, 15);`

### Confirmed Defects
1. **Plaintext OTP in Email Subject:** `$subject = "Your Monk IT X Verification Code: {$otpCode}";` leaks `$otpCode` into inbox subjects as well as `MailService::logMail()` (`mail.log`) and `MailService::logMailError()` (`mail_error.log`), because both log `$subject` verbatim.
2. **Positional Argument Misalignment Under `strict_types=1`:** Passing `true` as the **5th** argument (`?string $textBody`) instead of the **6th** argument (`bool $redactBodyInLog = false`) causes a `TypeError` inside `MailService.php` (`declare(strict_types=1)`), which callers (`signup.php`, `login.php`) silently caught, and leaves `$redactBodyInLog` defaulted to `false` and `$textBody` unset!
3. **Missing HTML Escaping:** `$toName` and `$otpCode` in `sendSignupOtp` HTML body are unescaped (unlike `sendPasswordResetOtp` and `sendEmailChangeOtp`).
- **Planned Fix:** Keep exact method signature `sendSignupOtp(string $toEmail, string $toName, string $otpCode, int $expiryMinutes = 15): array` (100% compatible with all 3 callers), change subject to `'Your Monk IT X Email Verification Code'`, escape `$toName` and `$otpCode` in HTML, construct proper plain-text `$textBody`, and pass `($toEmail, $toName, $subject, $html, $textBody, true)` so `$redactBodyInLog = true` is aligned in position 6.

---

## 4. Planned Test Coverage & Safety Rules

- Do **not** alter `.env`, `MAIL_ENABLED`, SMTP credentials, production DB schema, or frontend files.
- Update `app/Services/SettingsService.php` (Fix A) and `app/Services/MailService.php` (Fix B).
- Add dedicated multi-connection/process concurrency & mail security test suite (`tests/test_step2_2_otp_concurrency_and_mail.php`) using isolated temporary DBs and stubbed/mocked mail transport proving zero external SMTP sockets and zero real emails.
- Re-run PHP lint (`php -l`) and safe regression suites (`test_settings_unit.php`, `test_step2_1_email_change_smtp_safety.php`, `verify_settings_api_live.js`, `test_step1_security_hardening.js`, `test_step2_central_settings_engine.js`, `test_step2_1_cache_sse_hardening.js`, `test_step3_super_admin_settings_ui.js`), documenting explicitly why `test_customer_settings_step2.js` and live SMTP-sending auth scripts remain excluded under `MAIL_ENABLED=true`.
