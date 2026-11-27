# Customer Settings — Step 2: Backend Audit & Gap Analysis

**Project:** Monk IT X AI Chatbot SaaS  
**Stage:** Customer Settings — Step 2 (Backend Only)  
**Date:** 2026-11-27  
**Status:** Pre-Implementation Audit (Written Prior to Code & Migration Changes)

---

## 1. Executive Summary

A full inspection of the Monk IT X backend (`app/`, `public/api/`, `database/migrations/`, and live MySQL 8.0 schema up to migration `039_security_hardening.sql`) confirms that foundational Customer Workspace modules already exist for basic organization settings, basic user profile, password updates, session-version invalidation, core team invitations/role management, notification reads, billing, and Super Admin deletion queues.

However, substantial backend gaps remain before a complete SaaS Customer Settings frontend (Step 3) can be built:

1. **RBAC Role Completeness:** Only 5 roles exist (`Owner`, `Admin`, `Manager`, `Agent`, `Viewer`); `Developer` and `Analyst` are missing, role escalation relies on ascending numeric `role_id` rather than explicit hierarchy rank, and per-member bot/agent assignment is not implemented.
2. **Workspace & Profile Media / Extended Fields:** No workspace logo upload/private serving, no user avatar upload, no `industry`/`company_size`/`billing_email`/`locale`/`currency`/`brand_primary_color`, no `phone`/`job_title`/`bio`/`preferred_language`, and no authenticated email-change OTP workflow.
3. **Notification Preferences Scope:** Only 3 workspace-level alert toggles (`lead_alerts`, `conversation_alerts`, `quota_alerts`) plus UI sound settings exist in `organization_settings.notification_preferences`; per-user scoped preferences and the full 10 customer notification categories do not exist.
4. **Session Tracking & Login History:** `SaaSAuth` tracks a single `users.session_version` counter for global logout-all, with no `user_sessions` table (no device list, no individual session revocation) and no `login_history` table.
5. **Privacy & Compliance:** No customer-initiated data export request/download pipeline and no customer-initiated non-destructive deletion request/cancellation workflow exist (`organization_deletion_requests` only serves Super Admin post-suspension purges).
6. **Customer Activity Logs:** `audit_logs` mixes customer and `admin_*` Super Admin entries in one table and is exposed only via `/api/admin/audit/index.php`; no tenant-scoped, redacted, immutable Customer Activity Log endpoint exists.

---

## 2. Existing Implementation Inventory (Verified Ground Truth)

### 2.1 Database Tables Audited
Verified live in MySQL (`chatbot`) at migration ceiling `039_security_hardening.sql` (ID 40):
- **`users`**: `id`, `name`, `email`, `password_hash`, `session_version`, `status` (`active|inactive|invited|suspended`), `email_verified_at`, `google_id`, `avatar_url`, `last_login_at`, `created_at`, `updated_at`
- **`organizations`**: `id`, `name`, `slug`, `status` (`active|suspended|trial|deleted`), `trial_used`, `onboarding_completed`, `trial_activated_at`, `deletion_requested_at`, `created_at`, `updated_at`, `deleted_at`, `deletion_approved_by`
- **`organization_settings`** (Migration `016_settings_module.sql`): `id`, `organization_id`, `support_email`, `website`, `timezone`, `date_format`, `notification_preferences` (JSON) *(143 rows across 610 orgs; fallback defaults handled in service)*
- **`roles`**: `1=Owner`, `2=Admin`, `3=Manager`, `4=Agent`, `5=Viewer`
- **`permissions`**: 29 existing keys (`dashboard.view`, `agents.*`, `knowledge.*`, `conversations.*`, `leads.*`, `team.view/manage`, `analytics.view/export`, `integrations.view/manage`, `billing.view/manage`, `settings.view/manage`, `channels.view/manage`, `automation.view/manage`)
- **`role_permissions`**: Maps roles `1..5` to the 29 permission keys (`Admin` lacks `billing.manage`; `Manager` lacks `team.*`, `settings.*`, `billing.*`, `*.delete`; `Agent` has `dashboard.view`, `conversations.*`, `leads.view/create/update`, `integrations.view`, `channels.view`, `automation.view`; `Viewer` is strictly read-only + `analytics.export`)
- **`organization_members`**: `id`, `organization_id`, `user_id`, `role_id`, `languages`, `is_available`, `max_active_chats`, `created_at`, `updated_at`
- **`organization_invitations`**: `id`, `organization_id`, `email`, `role_id`, `token_hash` (SHA-256), `invited_by_user_id`, `status` (`pending|accepted|revoked|expired`), `expires_at`, `accepted_at`
- **`email_verifications`**: `id`, `user_id`, `email`, `otp_code`, `token`, `type` (`signup_otp|email_verify|password_reset`), `attempts`, `max_attempts`, `resend_available_at`, `expires_at`, `used_at`
- **`user_notification_reads`**: `(user_id, organization_id)`, `last_read_at`, `read_ids`
- **`audit_logs`**: `id`, `organization_id`, `user_id`, `action`, `resource_type`, `resource_id`, `metadata`, `ip_address`, `user_agent`, `created_at` (contains both customer events and `admin_*` Super Admin events)
- **`organization_deletion_requests`** (Migration `028`): Super Admin 72-hour post-suspension purge queue
- **`tenant_api_tokens`**, **`bots`**, **`plans`**, **`organization_subscriptions`**, **`system_settings`**

### 2.2 Existing Services & Endpoints Reused (Not Duplicated)
- **Auth & RBAC (`App\Auth\SaaSAuth`)**: Session management (`monkitx_saas_session`), CSRF validation (`requireCsrfToken`), `session_version` validation, `hasPermission()`, `requirePermission()`, `requireOperationalSubscription()`, `requireBotAccess()`.
- **Settings (`App\Services\SettingsService`)**:
  - `GET /api/settings/profile.php`, `POST /api/settings/profile/update.php`
  - `GET /api/settings/organization.php`, `POST /api/settings/organization/update.php`
  - `GET /api/settings/shortcuts-summary.php`
  - `POST /api/settings/notifications/update.php`
  - `POST /api/settings/security/change-password.php`, `POST /api/settings/security/revoke-sessions.php`
- **Team & Invitations (`App\Services\TeamService`)**:
  - `GET /api/team/overview.php`, `GET /api/team/roles.php`, `GET /api/team/members.php`, `GET /api/team/members/impact.php`
  - `POST /api/team/invite.php`, `GET/POST /api/team/invitations/*`, `POST /api/team/members/update-role.php`, `update-status.php`, `remove.php`, `GET/POST /api/team/availability.php`
- **Notifications**: `GET/POST /api/notifications/index.php` (topbar bell feed + read cursor)
- **Mail & Logging**: `App\Services\MailService` (respects `MAIL_ENABLED=false` safely via `SystemSettingsService::resolveProviderConfig('smtp')`), `App\Logging\Logger::redact()`, `App\Security\RateLimiter`.
- **OTP Reference Implementation**: `public/api/auth/forgot-password.php` & `verify-reset-otp.php` establish the hardened OTP standard (5-minute expiry, max 3 attempts, 60s cooldown, bcrypt hash in `token` column, `otp_code = NULL`, zero OTP exposure in logs/API responses, anti-enumeration).

---

## 3. Module-by-Module Gap Analysis

| Module | Already Implemented | Gaps Identified | Planned Backend Solution |
|---|---|---|---|
| **1. Workspace / Org Settings** | Org name, support email, website, timezone, date format (`organization_settings` + `SettingsService`). | Missing `industry`, `company_size`, `billing_email`, `locale`, `currency`, `brand_primary_color`, `business_description`, `logo_path`/`logo_mime`, secure upload/delete/serving endpoints. | Additive columns on `organization_settings` (backward-compatible with existing Migration 016 unit tests), extend `SettingsService`, add `public/api/settings/organization/logo.php` (GET/POST/DELETE) with strict private storage under `storage/uploads/orgs/`. |
| **2. Profile & Account** | Name get/update, password change, `revoke-sessions.php` (`session_version`). | Missing `phone`, `job_title`, `bio`, `preferred_language`, `preferred_timezone`, avatar upload/serving, authenticated email-change OTP (5m/3-attempt), honest phone update without fake SMS, individual session tracking & login history, user-initiated deletion request. | Additive columns on `users`; `public/api/settings/profile/avatar.php`; `request-email-change.php` + `verify-email-change.php` using `email_verifications` (`email_change`); honest E.164 phone update + `SMS_PROVIDER_UNCONFIGURED` status; `user_sessions` + `login_history` + privacy endpoints. |
| **3. Team & Access Control** | 5 roles, 29 permissions, invites, accept/resend/revoke, role/status update, last-Owner protection, impact check, availability. | Missing `Developer` and `Analyst` roles; rank check relies on numeric ID (`id <= role_id` breaks if new roles get IDs 6 & 7); `update-status.php` omits `suspended`; missing per-member bot/agent assignment; missing `activity.view` / `privacy.manage`. | Add `hierarchy_rank` to `roles`; seed `Developer` (rank 50) and `Analyst` (rank 30); add `activity.view` and `privacy.manage` permissions; create `organization_member_bot_assignments`; add `suspended` status support + self-escalation block in `TeamService` + `/api/team/members/bots.php` & `assign-bots.php`. |
| **4. Notification Preferences** | Org-level JSON (`lead_alerts`, `conversation_alerts`, `quota_alerts`, `sound_enabled`, `sound_tone`); read state; topbar feed API. | No per-user+tenant preference storage; non-admin roles blocked from setting own prefs; missing categories (`conversation_assigned`, `knowledge_status`, `bot_status`, `billing_alerts`, `team_activity`, `security_alerts`, `weekly_digest`) & channel matrix (`in_app`, `email`). | New `user_notification_preferences` table (`UNIQUE (user_id, organization_id)`), `NotificationPreferenceService`, `GET/POST /api/settings/notifications/preferences.php` returning defaults non-destructively + honest dispatch capability metadata (`email_enabled` reflects `MAIL_ENABLED`). Preserves `notifications/update.php`. |
| **5. Security & Privacy** | Password change, global `session_version` revoke, Super Admin deletion queue. | No `user_sessions`, no individual session revoke, no `login_history`, no customer security event stream, no data export request/download pipeline, no customer deletion request/cancel endpoint. | Tables `user_sessions`, `login_history`, `data_export_requests`, `account_deletion_requests`; wire session tracking into `SaaSAuth` + auth endpoints; endpoints under `public/api/settings/security/*` and `public/api/settings/privacy/*` enforcing non-destructive workflows & secret stripping. |
| **6. Customer Activity Logs** | `audit_logs` table populated across actions; admin viewer at `/api/admin/audit/index.php`. | No customer-scoped endpoint; `audit_logs` contains `admin_*` rows with `organization_id` set (risk of leaking Super Admin actions if unfiltered); metadata needs runtime secret redaction on read. | `CustomerActivityLogService` + read-only `GET /api/settings/activity/index.php` gated by `activity.view`, strictly scoped to `organization_id`, excluding `admin%`/`system_%`, filtering/pagination, and `Logger::redact()` sanitization. |

---

## 4. Compatibility & Security Risks Mitigated

1. **Test Compatibility (`test_settings_unit.php`):** Creates a minimal `organization_settings` table (Migration 016 columns only) in an isolated test DB. `SettingsService` will probe/fallback cleanly for new extended columns so existing unit tests pass unmodified.
2. **Existing OTP Rules Preserved:** Email-change OTP strictly enforces 5-minute TTL, max 3 incorrect attempts (`attempts >= 3` locks record), 60-second resend cooldown, bcrypt storage (`token` column, `otp_code = NULL`), no OTP in `mail.log`/app logs/API JSON, and anti-enumeration checks.
3. **Private Upload Security (Docker Nginx vs PHP):** Nginx only serves `public/`. All uploaded logos/avatars and generated export bundles reside in `storage/` (outside `public/`) and are streamed solely via authenticated PHP endpoints after strict tenant/user authorization, `finfo` + `getimagesize()` validation (PNG/JPEG/WEBP only, no SVG), and sanitized headers (`X-Content-Type-Options: nosniff`).
4. **Role Rank Ordering:** `bots.id`/`roles.id` `1..5` remain unchanged for existing memberships (`573` Owners, `72` Admins, `1` Manager). Adding `hierarchy_rank` (`100, 80, 60, 50, 40, 30, 10`) guarantees `Developer` (ID 6, rank 50) sits cleanly between `Manager` (60) and `Agent` (40), and `Analyst` (ID 7, rank 30) sits between `Agent` (40) and `Viewer` (10).
5. **External Dependency Honesty:** With `MAIL_ENABLED=false` and no SMS gateway configured, email verification relies on `MailService`'s explicit mocked mode without failing or altering `.env`, and phone verification reports `SMS_PROVIDER_UNCONFIGURED` instead of faking SMS delivery.
6. **Non-Destructive Privacy Deletion:** Customer account/workspace deletion creates a pending request with a 72-hour cooling-off window and requires password + explicit confirmation, never purging `organizations` or financial `billing_payments`/`billing_invoices` records.

---

## 5. Planned Artifacts

- **Migration:** `database/migrations/040_customer_settings_backend.sql`
- **Services:** `app/Services/SettingsService.php` (extended), `app/Services/TeamService.php` (extended), `app/Services/NotificationPreferenceService.php`, `app/Services/SecurityPrivacyService.php`, `app/Services/CustomerActivityLogService.php`, plus session/login hooks in `app/Auth/SaaSAuth.php` and auth endpoints.
- **API Endpoints:**
  - `public/api/settings/organization/logo.php`
  - `public/api/settings/profile/avatar.php`
  - `public/api/settings/profile/request-email-change.php`, `verify-email-change.php`, `phone.php`
  - `public/api/team/members/bots.php`, `assign-bots.php`
  - `public/api/settings/notifications/preferences.php`
  - `public/api/settings/security/sessions.php`, `revoke-session.php`, `login-history.php`, `events.php`
  - `public/api/settings/privacy/exports.php`, `download-export.php`, `deletion-request.php`, `cancel-deletion.php`
  - `public/api/settings/activity/index.php`
