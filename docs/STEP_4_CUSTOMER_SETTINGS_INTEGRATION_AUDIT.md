# STEP 4 — CUSTOMER SETTINGS INTEGRATION & SECURITY PREFLIGHT AUDIT

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Route:** `/dashboard/settings/`  
**Stage:** Customer Settings — Step 4 (End-to-End Integration, Security & Acceptance QA)  
**Date:** 2026-11-27  
**Author:** Senior Backend & Security QA Engineer  

---

## 1. Executive Summary & Existing Implementation Status

Customer Settings backend and frontend implementations have been completed across Steps 2, 2.1, 2.2, and 3:
- **Step 2 (Backend Implementation):** Migration `040_customer_settings_backend.sql` executed; services implemented (`NotificationPreferenceService`, `CustomerActivityLogService`, `SecurityPrivacyService`, `SettingsService`, `TeamService`); API endpoints created under `public/api/settings/*` and `public/api/team/*`.
- **Step 2.1 (Backend Test Fixtures & SMTP Safety):** Resolved legacy `users.session_version` test fixture omissions; verified isolated email-change OTP issuance and 42/42 unit assertions with zero real SMTP dispatch.
- **Step 2.2 (OTP Concurrency & Signup Mail Security):** Hardened email-change OTP cooldown with serialized InnoDB row locking (`SELECT ... FOR UPDATE`); sanitized signup mail templates; verified 16/16 concurrency and template assertions.
- **Step 3 (Customer Settings Frontend):** Replaced legacy mock tabs in `public/dashboard/settings/` with a unified 9-section accessible shell (`profile`, `password`, `workspace`, `team`, `notifications`, `security`, `privacy`, `activity`, `modules`); implemented native `<dialog>` modals for confirmations, bot assignments, and metadata viewing; connected all forms to real backend endpoints with CSRF protection; passed 76/76 automated UI tests.

### Current Infrastructure Health Check
- **PHP-FPM Container (`ai-chatbot-php-1`):** Up and responsive on port 9000.
- **MySQL 8.0 Container (`ai-chatbot-mysql-1`):** Up and accepting queries on port 3306.
- **Nginx Container (`ai-chatbot-nginx-1`):** Up and routing HTTP requests on `http://localhost:8080`.
- **Qdrant Vector DB (`ai-chatbot-qdrant-1`):** Up on port 6333.
- **Ollama AI Service (`ai-chatbot-ollama-1`):** Up on port 11434.

This audit establishes the preflight verification baseline before authoring and executing the comprehensive Step 4 E2E Integration Suite.

---

## 2. Complete API Endpoint Mappings & Contracts Verification

Every endpoint under `/api/settings/*` and `/api/team/*` enforces:
1. `SaaSAuth::requireLogin()` via session cookie (`monkitx_saas_session`).
2. `X-CSRF-Token` (or `_csrf_token` in body/FormData) on all state-changing methods (`POST`, `PUT`, `DELETE`, `PATCH`).
3. Tenant isolation via server-side session `organization_id` (never trusts client-supplied tenant identifiers).
4. Strict RBAC permission verification based on active role permissions.

### Endpoint Inventory by Module

| Module | Route / Endpoint | HTTP Method | RBAC Gate | CSRF Required | Request Body / Parameters | Key Responses & Side Effects |
|---|---|---|---|---|---|---|
| **M1: Workspace** | `/api/settings/organization.php` | `GET` | `settings.view` | No | None | `200` with organization details, locale, currency, branding. |
| **M1: Workspace** | `/api/settings/organization/update.php` | `POST` | `settings.manage` | Yes | JSON with 12 workspace fields | Updates `organizations.name` and `organization_settings`; logs audit entry. |
| **M1: Workspace** | `/api/settings/organization/logo.php` | `GET` | `dashboard.view` | No | None (reads session org) | Streams private image with `nosniff`, `Cache-Control: private`. |
| **M1: Workspace** | `/api/settings/organization/logo.php` | `POST` | `settings.manage` | Yes | `multipart/form-data` (`logo`) | Validates PNG/JPEG/WEBP <=2MB, stores in `storage/uploads/logos/`. |
| **M1: Workspace** | `/api/settings/organization/logo.php` | `DELETE` | `settings.manage` | Yes | Empty / JSON | Deletes logo file, clears `organization_settings.logo_path`. |
| **M2: Profile** | `/api/settings/profile.php` | `GET` | Authenticated | No | None | `200` with profile metadata, avatar state, honest SMS status. |
| **M2: Profile** | `/api/settings/profile/update.php` | `POST` | Authenticated | Yes | `{ name, job_title, bio, preferred_language, preferred_timezone }` | Updates `users` row. |
| **M2: Profile** | `/api/settings/profile/avatar.php` | `GET` | Authenticated | No | `?user_id=` (scoped to own org) | Streams private avatar with `nosniff`. Rejects cross-tenant `user_id` (`403`). |
| **M2: Profile** | `/api/settings/profile/avatar.php` | `POST` | Authenticated | Yes | `multipart/form-data` (`avatar`) | Validates PNG/JPEG/WEBP <=2MB, stores in `storage/uploads/avatars/`. |
| **M2: Profile** | `/api/settings/profile/avatar.php` | `DELETE` | Authenticated | Yes | Empty / JSON | Removes avatar file, clears `users.avatar_path`. |
| **M2: Profile** | `/api/settings/profile/request-email-change.php` | `POST` | Authenticated | Yes | `{ new_email, current_password }` | Enforces 60s cooldown, bcrypt OTP, 5m expiry, 3 max attempts. |
| **M2: Profile** | `/api/settings/profile/verify-email-change.php` | `POST` | Authenticated | Yes | `{ otp_code }` | Verifies bcrypt OTP, updates email, refreshes session version. |
| **M2: Profile** | `/api/settings/profile/phone.php` | `POST` | Authenticated | Yes | `{ phone }` OR `{ action: "request_verification" }` | Saves E.164 phone; returns honest `501 SMS_PROVIDER_UNCONFIGURED` on verification request. |
| **M2: Profile** | `/api/settings/security/change-password.php` | `POST` | Authenticated | Yes | `{ current_password, new_password, confirm_password }` | Verifies old password, updates hash, increments session version. |
| **M3: Team** | `/api/team/overview.php` | `GET` | `team.view` | No | None | Member counts by role and status. |
| **M3: Team** | `/api/team/roles.php` | `GET` | `team.view` | No | None | Returns 7 hierarchy roles. |
| **M3: Team** | `/api/team/members.php` | `GET` | `team.view` | No | Query filters | Returns tenant members with roles and bot assignments. |
| **M3: Team** | `/api/team/members/bots.php` | `GET` | `team.view` | No | `?user_id=` | Lists tenant bots assigned to the specified user. |
| **M3: Team** | `/api/team/members/assign-bots.php` | `POST` | `team.manage` | Yes | `{ user_id, bot_ids: [], can_manage }` | Replaces bot assignments; verifies user and bots belong strictly to tenant. |
| **M4: Notifs** | `/api/settings/notifications/preferences.php` | `GET` | Authenticated | No | `?scope=user\|organization` | Returns 10 categories, sound settings, and dispatch capabilities. |
| **M4: Notifs** | `/api/settings/notifications/preferences.php` | `POST` | Authenticated | Yes | `{ scope, categories, sound_enabled, sound_tone }` | User scope: any role. Org scope: strictly requires `settings.manage`. |
| **M5: Security** | `/api/settings/security/sessions.php` | `GET` | Authenticated | No | None | Lists active user sessions with current session badge. |
| **M5: Security** | `/api/settings/security/revoke-session.php` | `POST` | Authenticated | Yes | `{ session_id }` | Revokes specific session owned by user. |
| **M5: Security** | `/api/settings/security/revoke-sessions.php` | `POST` | Authenticated | Yes | `{ keep_current: true }` | Revokes other sessions; increments `session_version`. |
| **M5: Security** | `/api/settings/security/login-history.php` | `GET` | Authenticated | No | `?page=&limit=` | Paginated login attempts for current user. |
| **M5: Security** | `/api/settings/security/events.php` | `GET` | Authenticated | No | `?scope=personal\|organization` | Personal: any role. Org: strictly requires `activity.view`. |
| **M6: Privacy** | `/api/settings/privacy/exports.php` | `GET` | Authenticated | No | `?scope=personal\|workspace` | Lists export requests for user/org. |
| **M6: Privacy** | `/api/settings/privacy/exports.php` | `POST` | Authenticated | Yes | `{ scope: "personal"\|"workspace" }` | Personal: any role. Workspace: strictly requires `privacy.manage`. |
| **M6: Privacy** | `/api/settings/privacy/download-export.php` | `GET` | Authenticated | No | `?id=` | Streams sanitized export file. Strictly rejects cross-tenant download (`403`/`404`). |
| **M6: Privacy** | `/api/settings/privacy/deletion-request.php` | `POST` | Authenticated | Yes | `{ scope, confirmation: "DELETE", current_password, reason }` | Non-destructive 72h cooling-off request. Workspace scope strictly Owner-only. |
| **M6: Privacy** | `/api/settings/privacy/cancel-deletion.php` | `POST` | Authenticated | Yes | `{ request_id }` | Cancels pending deletion request. |
| **M7: Activity** | `/api/settings/activity/index.php` | `GET` | `activity.view` | No | `?category=&action=&user_id=&date_from=&date_to=&search=&page=&limit=` | Paginated immutable activity logs. Rejects non-GET with `405`. Redacts metadata. |

---

## 3. Test Infrastructure, Fixtures & Test Database Architecture

### Isolation Strategy
To ensure total independence, zero pollution of existing customer records, and deterministic execution:
1. **Dynamic Suffixing:** All generated test fixtures use a unique microsecond timestamp + random string (`suffix = Date.now() + '_' + Math.random().toString(36).slice(2)`).
2. **Dual-Tenant Provisioning:**
   - **Tenant A (Target Tenant):**
     - Organization: `Step4 Tenant A <suffix>` (`slug = step4-a-<suffix>`)
     - Subscription: Active paid plan
     - Bots: 2 test bots (`slug = step4-bot1-<suffix>`, `slug = step4-bot2-<suffix>`)
     - 7 Users (one per role):
       1. `step4_owner_a_<suffix>@step4-tenant-a.test` (Role: Owner, rank 100)
       2. `step4_admin_a_<suffix>@step4-tenant-a.test` (Role: Admin, rank 80)
       3. `step4_manager_a_<suffix>@step4-tenant-a.test` (Role: Manager, rank 60)
       4. `step4_dev_a_<suffix>@step4-tenant-a.test` (Role: Developer, rank 50)
       5. `step4_agent_a_<suffix>@step4-tenant-a.test` (Role: Agent, rank 40)
       6. `step4_analyst_a_<suffix>@step4-tenant-a.test` (Role: Analyst, rank 30)
       7. `step4_viewer_a_<suffix>@step4-tenant-a.test` (Role: Viewer, rank 10)
   - **Tenant B (Victim Tenant for Cross-Tenant Attacks):**
     - Organization: `Step4 Tenant B <suffix>` (`slug = step4-b-<suffix>`)
     - Subscription: Active paid plan
     - Bots: 1 victim bot (`slug = step4-bot-b-<suffix>`)
     - 2 Users:
       1. `step4_owner_b_<suffix>@step4-tenant-b.test` (Role: Owner, rank 100)
       2. `step4_agent_b_<suffix>@step4-tenant-b.test` (Role: Agent, rank 40)
3. **Guaranteed Teardown (`finally` Block):**
   - Teardown runs unconditionally regardless of test pass or failure.
   - Deletes all created database records in reverse dependency order:
     `account_deletion_requests`, `data_export_requests`, `user_notification_preferences`, `organization_member_bot_assignments`, `audit_logs`, `login_history`, `user_sessions`, `organization_settings`, `organization_subscriptions`, `organization_members`, `bots`, `users`, `organizations`.
   - Cleans up generated physical export files in `storage/exports/<orgId>/` and uploaded avatars/logos in `storage/uploads/`.

---

## 4. 7-Role RBAC Matrix & Isolation Enforcement Rules

### Database Role Verification
Queried from production MySQL `roles` and `role_permissions`:
- **Owner (ID 1, Rank 100):** Holds all workspace permissions: `settings.view`, `settings.manage`, `team.view`, `team.manage`, `activity.view`, `privacy.manage`, `billing.view`, `billing.manage`.
- **Admin (ID 2, Rank 80):** Same as Owner except lacking `billing.manage`. Holds `settings.view`, `settings.manage`, `team.view`, `team.manage`, `activity.view`, `privacy.manage`, `billing.view`.
- **Manager (ID 3, Rank 60):** Holds `team.view`, `activity.view`. Lacks `settings.*`, `privacy.manage`, `team.manage`, `billing.*`.
- **Developer (ID 6, Rank 50):** Holds `settings.view`, `activity.view`, `integrations.manage`. Lacks `settings.manage`, `privacy.manage`, `team.*`.
- **Agent (ID 4, Rank 40):** Holds `conversations.manage`, `leads.*`. Lacks `settings.*`, `team.*`, `activity.view`, `privacy.manage`.
- **Analyst (ID 7, Rank 30):** Holds `activity.view`, `analytics.*`. Lacks `settings.*`, `team.*`, `privacy.manage`.
- **Viewer (ID 5, Rank 10):** Read-only access to analytics/agents. Lacks `settings.*`, `team.*`, `activity.view`, `privacy.manage`.

### RBAC Test Matrix Across Modules

| Module / Action | Owner (100) | Admin (80) | Manager (60) | Developer (50) | Agent (40) | Analyst (30) | Viewer (10) |
|---|---|---|---|---|---|---|---|
| **View Workspace Settings** | Allowed (200) | Allowed (200) | Forbidden (403) | Allowed (200) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **Update Workspace Settings** | Allowed (200) | Allowed (200) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **Upload / Delete Org Logo** | Allowed (200) | Allowed (200) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **Personal Profile & Avatar** | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) |
| **Personal Email Change OTP** | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) |
| **Personal Notification Prefs** | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) |
| **Org Notification Defaults** | Allowed (200) | Allowed (200) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **View Team Members & Bots** | Allowed (200) | Allowed (200) | Allowed (200) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **Assign Member Bots** | Allowed (200) | Allowed (200) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **Personal Active Sessions** | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) |
| **Org Security Events** | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Forbidden (403) | Allowed (200) | Forbidden (403) |
| **Personal Data Export** | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) |
| **Workspace Data Export** | Allowed (201) | Allowed (201) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **Personal Account Deletion** | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) | Allowed (201) |
| **Workspace Deletion Request**| Allowed (201) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) | Forbidden (403) |
| **View Activity Logs** | Allowed (200) | Allowed (200) | Allowed (200) | Allowed (200) | Forbidden (403) | Allowed (200) | Forbidden (403) |

---

## 5. Tenant A vs Tenant B Isolation & Cross-Tenant Attack Vectors

To prove mathematical multi-tenant containment, the Step 4 suite executes **12 explicit direct API attack requests** from Tenant A authenticated sessions targeting Tenant B identifiers. Every single attack must be rejected with HTTP `403 Forbidden` or `404 Not Found`.

### The 12 Cross-Tenant Attack Vectors

1. **Vector 1 — Cross-Tenant Logo Retrieval:**  
   Tenant A Owner attempts `GET /api/settings/organization/logo.php?organization_id=<Tenant_B_ID>`.  
   *Expected:* Server ignores query parameter and streams Tenant A logo, or rejects with `403`.
2. **Vector 2 — Cross-Tenant Logo Deletion:**  
   Tenant A Owner attempts `DELETE /api/settings/organization/logo.php?organization_id=<Tenant_B_ID>`.  
   *Expected:* Server deletes only Tenant A logo; Tenant B logo remains intact.
3. **Vector 3 — Cross-Tenant Workspace Modification:**  
   Tenant A Owner submits `POST /api/settings/organization/update.php` attempting to alter Tenant B settings.  
   *Expected:* Update is strictly bound to session `organization_id`; Tenant B settings remain unchanged.
4. **Vector 4 — Cross-Tenant Member Enumeration:**  
   Tenant A Admin attempts `GET /api/team/members.php?organization_id=<Tenant_B_ID>`.  
   *Expected:* Returns only Tenant A members; zero Tenant B member records leaked.
5. **Vector 5 — Cross-Tenant Bot Assignment (Foreign Bot ID):**  
   Tenant A Admin attempts `POST /api/team/members/assign-bots.php` with `{ user_id: <Tenant_A_User>, bot_ids: [<Tenant_B_Bot_ID>] }`.  
   *Expected:* `400` or `404` error (`One or more bots do not belong to this organization`).
6. **Vector 6 — Cross-Tenant Bot Assignment (Foreign User ID):**  
   Tenant A Admin attempts `POST /api/team/members/assign-bots.php` with `{ user_id: <Tenant_B_User_ID>, bot_ids: [<Tenant_A_Bot_ID>] }`.  
   *Expected:* `404` or `403` error (`Member not found in this organization`).
7. **Vector 7 — Cross-Tenant Organization Notification Defaults:**  
   Tenant A Admin submits `POST /api/settings/notifications/preferences.php` with `scope=organization` targeting Tenant B.  
   *Expected:* Updates Tenant A org defaults; Tenant B defaults untouched.
8. **Vector 8 — Cross-Tenant Session Revocation:**  
   Tenant A Owner attempts `POST /api/settings/security/revoke-session.php` with `{ session_id: <Tenant_B_Session_ID> }`.  
   *Expected:* `404 Not Found` (session does not exist for this user/org); Tenant B session remains valid.
9. **Vector 9 — Cross-Tenant Organization Security Events:**  
   Tenant A Owner attempts `GET /api/settings/security/events.php?scope=organization&organization_id=<Tenant_B_ID>`.  
   *Expected:* Returns strictly Tenant A organization security events; zero Tenant B audit logs.
10. **Vector 10 — Cross-Tenant Data Export Download (IDOR):**  
    Tenant A Owner generates export in Tenant B, then attempts `GET /api/settings/privacy/download-export.php?id=<Tenant_B_Export_ID>`.  
    *Expected:* `403 Forbidden` or `404 Not Found`; export content never leaked.
11. **Vector 11 — Cross-Tenant Deletion Request Cancellation:**  
    Tenant A Owner attempts `POST /api/settings/privacy/cancel-deletion.php` with `{ request_id: <Tenant_B_Deletion_Request_ID> }`.  
    *Expected:* `404 Not Found` or `403 Forbidden`; Tenant B deletion request status remains unchanged.
12. **Vector 12 — Cross-Tenant Activity Logs Query:**  
    Tenant A Owner attempts `GET /api/settings/activity/index.php?organization_id=<Tenant_B_ID>`.  
    *Expected:* Returns strictly Tenant A audit entries; zero Tenant B audit rows returned.

---

## 6. SMTP & External Service Safety Strategy

### Policy & Safety Rules
1. **Preserve System Environment:** `.env` currently contains `MAIL_ENABLED=true`. As mandated by the project requirements, **never modify `.env`**.
2. **Domain-Level Containment:** All generated test users use disposable `.test` domains (e.g. `step4_owner_a_<suffix>@step4-tenant-a.test`). Under RFC 2606 / RFC 6761, `.test` is an officially reserved, non-routable top-level domain. No public mail exchanger exists.
3. **No External Sockets:** Tests verify backend logic without initiating outbound connections to production mail hosts.
4. **Isolated OTP Verification:** Unit tests for OTP generation, rate-limiting, and cooldown logic run in memory or against isolated test DB schemas with stubbed `MailService` transports (as verified in Step 2.1).
5. **SMS Honesty:** The system contains zero mock SMS dispatches. When phone verification is requested, the API returns HTTP `501` `{ success: false, code: "SMS_PROVIDER_UNCONFIGURED" }`. The test suite asserts this honest error code.

---

## 7. Potential Side Effects, Hazards & Risk Mitigation

| Potential Hazard | Affected Area | Mitigation & Safeguards |
|---|---|---|
| Modifying existing customer / admin accounts | `users`, `organizations` tables | All test records use isolated IDs generated at runtime with unique prefixes (`step4_*`). Root org `id=1` and existing admin/user accounts are strictly excluded from queries. |
| Leaking uploaded avatar/logo files | `storage/uploads/` | Test uploads use isolated temporary filenames. The `finally` block unlinks all uploaded test files. |
| Leaving orphaned export files | `storage/exports/` | All test export files and their parent directory (`storage/exports/<orgId>/`) are unlinked during teardown. |
| Inadvertent SMTP email transmission | Outbound mail network | Disposable `.test` domain emails used for all test accounts. |
| Unhandled database deadlock or open transaction | MySQL InnoDB engine | Every database transaction is committed or rolled back in a `try...catch...finally` block. |
| Unintended Git modifications | Repository status | Strict change control: only test files, preflight audit, and completion report are created. No backend core or frontend source files modified unless a verified defect is found. |

---

## 8. Proposed Files to Create or Touch (Strict Change Control)

### New Files to Create:
1. `docs/STEP_4_CUSTOMER_SETTINGS_INTEGRATION_AUDIT.md` (This preflight audit document).
2. `tests/test_step4_customer_settings_e2e.js` (Comprehensive E2E Integration Suite covering Modules 1–7, 7 roles, and 12 cross-tenant attack vectors).
3. `docs/STEP_4_CUSTOMER_SETTINGS_INTEGRATION_COMPLETION_REPORT.md` (Formal 21-section completion report).

### Files Subject to Narrow Defect Fixes (Only If Integration Bugs Found):
- `public/dashboard/settings/js/settings.js`
- `public/dashboard/settings/js/settings-modules.js`
- `public/dashboard/settings/index.html`
- `public/dashboard/settings/settings.css`

### Strictly Protected Files (Zero Modifications Allowed):
- `app/Auth/*`, `app/Database/*`, `app/Security/*`, `app/Services/*` (unless an integration crash is proven inside Customer Settings services)
- `database/migrations/*`
- `public/admin/*`, `/admcp*`
- `.env`

---

## 9. Detailed Step-by-Step E2E Test Execution Plan

```
[Phase 1: Preflight Audit & Setup]
  ├── Verify Docker stack health & MySQL connectivity
  ├── Author and commit docs/STEP_4_CUSTOMER_SETTINGS_INTEGRATION_AUDIT.md
  └── Confirm zero uncommitted unintended file changes

[Phase 2: Author E2E Test Suite (tests/test_step4_customer_settings_e2e.js)]
  ├── Section 1: Tenant A & Tenant B Setup (9 users, 2 orgs, 3 bots, active subscriptions)
  ├── Section 2: Module 1 — Workspace & General Settings Integration
  │     ├── Field updates (all 12 fields), validation checks
  │     ├── Logo upload (PNG <= 2MB, finfo validation), private stream serve, deletion
  │     └── Slug immutability verification
  ├── Section 3: Module 2 — Account & Profile Settings Integration
  │     ├── Profile metadata update, avatar upload/stream/delete
  │     ├── 2-step email change OTP flow (password verify, cooldown, 5m TTL, 3-attempt lock)
  │     ├── Phone E.164 save + 501 SMS_PROVIDER_UNCONFIGURED honesty
  │     └── Password change + session invalidation verification
  ├── Section 4: Module 3 — Team & Permissions Integration
  │     ├── 7 roles tested independently for view vs manage actions
  │     ├── Bot assignment preview & updates with strict tenant isolation
  │     └── Last-Owner protection and self-escalation blocks
  ├── Section 5: Module 4 — Notifications Matrix Integration
  │     ├── 10 categories loaded and saved (in_app & email channels)
  │     ├── Scope isolation (user scope vs organization scope RBAC)
  │     └── Honest dispatch capabilities verification
  ├── Section 6: Module 5 — Security & Sessions Integration
  │     ├── Active sessions listing with is_current badge
  │     ├── Single session revocation & revoke-all (keep_current: true)
  │     ├── Paginated login history retrieval
  │     └── Personal vs Organization security events (zero admin events)
  ├── Section 7: Module 6 — Data Export & Account Deletion Integration
  │     ├── Personal and workspace sanitized JSON export generation
  │     ├── Authenticated export download
  │     └── Non-destructive 72-hour cooling-off deletion request & cancellation
  ├── Section 8: Module 7 — Activity Logs Integration
  │     ├── Immutable retrieval (405 on POST/DELETE)
  │     ├── Filter checks (category, action, user_id, date range, search)
  │     └── Metadata sanitization and RBAC enforcement (activity.view)
  ├── Section 9: 12 Cross-Tenant Attack Vectors (Tenant A vs Tenant B)
  │     └── Execute and verify 403/404 rejection on all 12 attack vectors
  └── Section 10: Guaranteed Cleanup & Teardown

[Phase 3: Execute Step 4 E2E Test Suite]
  └── Run node tests/test_step4_customer_settings_e2e.js and confirm 100% pass rate

[Phase 4: Run Full Project Regression Suite]
  ├── node tests/test_step3_customer_settings_ui.js
  ├── docker exec ai-chatbot-php-1 php /var/www/html/tests/test_settings_unit.php
  ├── docker exec ai-chatbot-php-1 php /var/www/html/tests/test_step2_1_email_change_smtp_safety.php
  ├── docker exec ai-chatbot-php-1 php /var/www/html/tests/test_step2_2_otp_concurrency_and_mail.php
  ├── node tests/test_step1_security_hardening.js
  ├── node tests/test_step2_central_settings_engine.js
  ├── node tests/test_step2_1_cache_sse_hardening.js
  ├── node tests/test_step3_super_admin_settings_ui.js
  └── node tests/verify_settings_api_live.js

[Phase 5: Responsive Smoke QA Check]
  └── Verify CSS layout rules, container queries, and mobile navigation at 1440px, 768px, 375px

[Phase 6: Git Status & Change Control Verification]
  └── Confirm no unauthorized files modified

[Phase 7: Author Completion Report]
  └── Write docs/STEP_4_CUSTOMER_SETTINGS_INTEGRATION_COMPLETION_REPORT.md covering all 21 items
```

---
*End of Step 4 Preflight Audit. Proceeding to author `tests/test_step4_customer_settings_e2e.js`.*

