# Customer Settings — Step 2 API Contracts

All endpoints under `/api/settings/*` and `/api/team/*`:
- Authenticate via `monkitx_saas_session` (`SaaSAuth::requireLogin()`).
- Enforce `X-CSRF-Token` (or `_csrf_token` / `csrf_token`) on all state-changing `POST`/`PUT`/`PATCH`/`DELETE` requests (`403 Invalid or missing CSRF token`).
- Derive `user_id`, `organization_id`, and `role_id` exclusively from server-side verified session state (`session_version` + `user_sessions` + `member_status`).
- Never expose plaintext OTPs, password hashes, API secrets, session hashes, or internal filesystem paths.

---

## 1. Workspace / Organization Settings

### `GET /api/settings/organization.php`
- **Permission:** `settings.view` + active subscription
- **Response (`200`):** `{ success, settings: { organization_id, name, slug, status, created_at, support_email, billing_email, website, timezone, date_format, locale, currency, industry, company_size, brand_primary_color, business_description, logo_url, has_logo, notification_preferences } }`

### `POST /api/settings/organization/update.php`
- **Permission:** `settings.manage` + CSRF + active subscription
- **Body:** `{ name, support_email?, billing_email?, website?, timezone, date_format, locale?, currency?, industry?, company_size?, brand_primary_color?, business_description? }`
- **Validation:** `400` on invalid email, URL, IANA timezone, date format (`YYYY-MM-DD`, `DD/MM/YYYY`, `MM/DD/YYYY`), currency (`USD|INR|EUR|GBP|AUD|CAD|SGD|AED|JPY`), `company_size` (`1-10|11-50|51-200|201-500|500+`), 6-digit hex `brand_primary_color`.

### `GET | POST | DELETE /api/settings/organization/logo.php`
- **GET:** Requires `dashboard.view`. Rejects cross-tenant `?organization_id=` (`403`). Streams private image with `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`.
- **POST:** Requires `settings.manage` + CSRF + `multipart/form-data` (`logo`: PNG/JPEG/WEBP validated via extension, `finfo`, and `getimagesize()`, max 2MB / `max_upload_size_mb`). Or JSON `{ action: "remove" }`.
- **DELETE:** Requires `settings.manage` + CSRF. Removes stored logo file and clears `logo_path`.

---

## 2. Profile & Account Settings

### `GET /api/settings/profile.php`
- **Permission:** Authenticated user (any role)
- **Response (`200`):** `{ success, profile: { user_id, name, email, role_name, created_at, last_login_at, phone, phone_verified, pending_email, avatar_url, has_uploaded_avatar, job_title, bio, preferred_language, preferred_timezone, sms_provider_configured: false } }`

### `POST /api/settings/profile/update.php`
- **Permission:** Authenticated user + CSRF
- **Body:** `{ name, job_title?, bio?, preferred_language?, preferred_timezone? }`

### `GET | POST | DELETE /api/settings/profile/avatar.php`
- **GET:** Authenticated user (or `?user_id=` strictly belonging to the same organization; cross-tenant `403`).
- **POST / DELETE:** Authenticated user + CSRF (`avatar` PNG/JPEG/WEBP, or `{ action: "remove" }`).

### `POST /api/settings/profile/request-email-change.php`
- **Permission:** Authenticated user + CSRF + rate-limit (5/5min)
- **Body:** `{ new_email, current_password }`
- **Security:** Verifies `current_password`; rejects duplicate email without user enumeration; generates 6-digit OTP stored ONLY as `password_hash(..., PASSWORD_BCRYPT)` in `email_verifications.token` (`type='email_change'`, `otp_code=NULL`, 5-minute expiry, `max_attempts=3`, 60-second cooldown). Never returns OTP in response or logs.

### `POST /api/settings/profile/verify-email-change.php`
- **Permission:** Authenticated user + CSRF + rate-limit (10/5min)
- **Body:** `{ otp_code }`
- **Behavior:** Constant-time `password_verify`, 5-minute TTL check, atomic attempt increment (locks record at 3rd wrong attempt), updates `users.email`, clears `pending_email`, increments `session_version`, refreshes current session via `SaaSAuth::refreshSessionVersion()`.

### `POST /api/settings/profile/phone.php`
- **Permission:** Authenticated user + CSRF
- **Body:** `{ phone }` (E.164 or `""`/`null` to clear) OR `{ action: "request_verification" }`
- **External Dependency Honesty:** `action=request_verification` returns `501` `{ success: false, code: "SMS_PROVIDER_UNCONFIGURED" }`. Phone save sets `phone_verified_at = NULL` and returns `sms_provider_configured: false`.

### `POST /api/settings/security/change-password.php`
- **Permission:** Authenticated user + CSRF + rate-limit (10/5min)
- **Body:** `{ current_password, new_password, confirm_password }`

---

## 3. Team & Access Control

### `GET /api/team/roles.php` & `/api/team/overview.php` & `/api/team/members.php`
- **Permission:** `team.view` + active subscription
- **7 Supported Roles (ordered by `hierarchy_rank` DESC):** `Owner (100)`, `Admin (80)`, `Manager (60)`, `Developer (50)`, `Agent (40)`, `Analyst (30)`, `Viewer (10)`.

### `POST /api/team/invite.php`, `/api/team/members/update-role.php`, `/api/team/members/update-status.php`, `/api/team/members/remove.php`
- **Permission:** `team.manage` + CSRF + active subscription
- **Guards:** Hierarchy rank enforcement (non-Owner cannot invite/assign/modify roles >= own rank; only Owner may invite/modify Owner/Admin), zero self-escalation, zero self-suspension/self-removal, last-Owner protection. `update-status.php` supports `active | inactive | suspended` and immediately revokes active sessions on `inactive`/`suspended`.

### `GET /api/team/members/bots.php?user_id=...` & `POST /api/team/members/assign-bots.php`
- **Permissions:** `GET` requires `team.view`; `POST` requires `team.manage` + CSRF + active subscription.
- **POST Body:** `{ user_id, bot_ids: number[], can_manage?: boolean }`
- **Isolation:** Verifies `user_id` belongs to session `organization_id` AND every `bot_id` belongs to session `organization_id`.

---

## 4. Notification Preferences

### `GET | POST /api/settings/notifications/preferences.php`
- **Permission (user scope):** Any authenticated user (all 7 roles) + CSRF on write.
- **Permission (organization scope):** When `scope === "organization"`, requires `settings.manage` + active subscription.
- **10 Categories (`in_app` & `email` booleans):** `lead_alerts`, `conversation_assigned`, `conversation_alerts`, `knowledge_status`, `bot_status`, `quota_alerts`, `billing_alerts`, `team_activity`, `security_alerts`, `weekly_digest`, plus `sound: { sound_enabled, sound_tone }`.
- **Dispatch Capabilities:** Returns `{ in_app: active, email: configured|disabled_mock_only, sms: unconfigured }`.
- **Backward Compatibility:** `POST /api/settings/notifications/update.php` continues updating `organization_settings.notification_preferences` (`settings.manage`).

---

## 5. Security & Privacy

### `GET /api/settings/security/sessions.php`
- Lists tracked sessions (`id`, `ip_address`, `device_label`, `is_current`, `is_revoked`, `last_active_at`, `expires_at`, `created_at`) for current user + org; never leaks `session_id_hash`.

### `POST /api/settings/security/revoke-session.php` & `revoke-sessions.php`
- `revoke-session.php`: `{ session_id }` — revokes a single tracked session belonging strictly to current user + org (`404` cross-user/cross-tenant).
- `revoke-sessions.php`: `{ keep_current?: true }` — increments `session_version` and marks tracked sessions revoked.

### `GET /api/settings/security/login-history.php` & `events.php`
- `login-history.php`: Paginated login attempts (`success|failed|blocked`, `auth_method`, IP, device) for authenticated user.
- `events.php`: Security audit events (`scope=personal` for any user; `scope=organization` requires `activity.view`). Strictly excludes `admin*` and `system_*` events.

### `GET | POST /api/settings/privacy/exports.php` & `GET /api/settings/privacy/download-export.php?id=...`
- `personal` scope available to any authenticated user for own data; `workspace` scope strictly requires `privacy.manage`.
- Generates sanitized JSON export outside webroot (`storage/exports/`), strips hashes/secrets/tokens, sets 7-day expiry.

### `GET | POST /api/settings/privacy/deletion-request.php` & `POST /api/settings/privacy/cancel-deletion.php`
- **Non-Destructive:** Queues `account_deletion_requests` (`status='pending'`, 72h cooling-off window) after `current_password` + `"DELETE"` confirmation. `organization_workspace` strictly Owner-only (org 1 protected). Preserves all organizations & financial tables.

---

## 6. Customer Activity Logs

### `GET /api/settings/activity/index.php`
- **Permission:** `activity.view` + active subscription (Owner, Admin, Manager, Developer, Analyst = `200`; Agent, Viewer = `403`).
- **Immutability:** Non-GET methods return `405 Method Not Allowed`.
- **Query Params:** `page`, `limit` (max 100), `category`, `action`, `user_id`, `date_from`, `date_to`, `search`.
- **Security:** Enforces `organization_id` = session org, excludes `admin%` / `system_%`, runs `CustomerActivityLogService::sanitizeMetadata()` on every row.
