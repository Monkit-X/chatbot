# STEP 3 — CUSTOMER SETTINGS FRONTEND AUDIT

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Route:** `/dashboard/settings/`  
**Stage:** Customer Settings — Step 3 (Mandatory Pre-Implementation Audit)  
**Authoring Basis:** Direct repository inspection of `public/dashboard/*`, `public/api/settings/*`, `public/api/team/*`, `public/api/auth/session.php`, `app/Services/*`, and `docs/CUSTOMER_SETTINGS_API_CONTRACTS.md` **before** modifying any frontend code.

---

## 1. Existing Customer Settings Files Inventory

| File | Size | Purpose & Current State |
|---|---|---|
| `public/dashboard/settings/index.html` | 91,786 bytes (1,107 lines) | Renders 7 top horizontal tabs (`Profile & Account`, `Organization`, `AI Preferences`, `Integrations`, `Notifications`, `Security`, `Billing`) plus an 8-item sub-navigation sidebar only inside `Profile & Account`. Loads `/dashboard/css/dashboard.css`, `/dashboard/settings/settings.css`, `/dashboard/js/dashboard.js` (unnecessary KPI loader), `/dashboard/components/sidebar.js`, and `/dashboard/settings/js/settings.js`. |
| `public/dashboard/settings/settings.css` | 24,006 bytes (1,266 lines) | Custom styling for `.settings-page`, `.settings-top-nav`, `.settings-two-column-layout` (`240px 1fr`), `.settings-subnav`, `.settings-card`, `.form-grid`, `.toggle-card`, `.switch`, `.shortcuts-grid`, `.toast-container`, and breakpoints at `990px`, `768px`, `540px`. Lacks table, filter bar, modal `<dialog>`, badge/capability, and search-filter styles. |
| `public/dashboard/settings/js/settings.js` | 57,933 bytes (1,300 lines) | Monolithic IIFE bootstrapping session directly (`fetch('/api/auth/session.php')`), loading profile, organization, agents, and shortcuts summary. Contains significant `localStorage` workarounds, fake OAuth toggles, client-side blob export, `confirm()`/`alert()` deletion stubs, and missing CSRF token passing on direct `fetch()` calls (relies passively on `sidebar.js`'s `window.fetch` wrapper). |

---

## 2. Dashboard Shell, Layout & Design Tokens

Inspected across `public/dashboard/css/dashboard.css`, `public/dashboard/components/sidebar.js`, `public/dashboard/components/topbar.html`, and `public/dashboard/components/topbar.js`:

- **Layout Skeleton:** `#app` flex wrapper containing `#sidebar-container` (rendered by `sidebar.js` with `220px` fixed `--sidebar` `#111318`, collapsible to compact rail) and `#main` (`width: calc(100% - var(--sidebar-width))`, `#topbar-container` sticky `72px` header, `#content` workspace).
- **CSS Tokens (`dashboard.css :root`):**
  - `--bg: #f6f7fb`, `--surface: #ffffff`, `--border: #e7e9ef`
  - `--text: #171a21`, `--muted: #737987`
  - `--primary: #6d28d9`, `--primary-dark: #5b21b6`
  - `--success: #16803c`, `--danger: #dc2626`, `--radius: 12px`
  - Font: `Inter, ui-sans-serif, system-ui, sans-serif`
- **Shared Topbar & Notifications:** `sidebar.js` renders `#sidebar`, mounts `TOPBAR_TEMPLATE` into `#topbar-container`, updates `#pageTitle` ("Settings") and `.breadcrumb` ("Dashboard / Settings"), fetches `/api/auth/session.php` via `window.__getSaasSession()`, wraps `window.fetch` to auto-attach `X-CSRF-Token` on mutating `/api/` requests, exposes `window.getCsrfToken()`, `window.getInitials()`, `window.escapeText()`, and `window.playNotificationSound(customTone, force)` (which reads `localStorage` keys `monk_notif_sound_enabled` and `monk_notif_sound_tone`), and runs `enforceSubscriptionRouteGuard()`.
- **Shell Bug Found in `settings/index.html`:** `settings/index.html` currently includes `<script src="/dashboard/js/dashboard.js"></script>`. `dashboard.js` is the Home Overview KPI script (`init()` runs `refreshDashboard('30d')`, `loadRecentConversations()`, `loadWorkspaceReadiness()`), causing unnecessary background API calls on `/dashboard/settings/`. Note `public/dashboard/billing/index.html` omits `dashboard.js` and loads only `/dashboard/components/sidebar.js` + page script.

---

## 3. Existing Frontend Gaps, Mocked State & Broken Controls

| Existing Control / Behavior | Observed Defect / Fake Behavior | Target Step 3 Fix |
|---|---|---|
| Profile Photo (`profilePhotoInput`, `btnRemovePhoto`) | Reads FileReader DataURL into `localStorage` (`user_avatar_img_<id>`), never persists to backend. Also `accept` includes `image/svg+xml` which backend rejects. | Wire `POST /api/settings/profile/avatar.php` (`FormData` field `avatar`, `image/png,image/jpeg,image/webp`, max 2MB) and `DELETE /api/settings/profile/avatar.php`. |
| Profile Extra Fields (`phone`, `job_title`, `about`) | Only `{ name }` is sent to `profile/update.php`. `phone`, `job_title`, `about` are saved in `localStorage` (`user_profile_meta_<id>`). `profilePhoneCountry` splits country code artificially. | Send `{ name, job_title, bio, preferred_language, preferred_timezone }` to `POST /api/settings/profile/update.php`. Update phone via `POST /api/settings/profile/phone.php` with E.164 input + honest unavailable verification UI (`501 SMS_PROVIDER_UNCONFIGURED`). |
| Email Address (`profileEmail`) | Disabled input saying `"Email is managed by your organization's administrators."` | Add 2-step email change flow via `request-email-change.php` (`new_email`, `current_password`) and `verify-email-change.php` (`otp_code`), showing `pending_email`, 5m expiry, 3 max attempts, 60s cooldown, and honest SMTP status. |
| Language & Region / Preferences (`formPreferences`, `formLangRegion`) | Stores `pref_language`, `pref_default_dashboard`, `pref_default_bot`, `user_pref_theme` in `localStorage`; duplicates `timezone` & `date_format` across 3 places (`Preferences`, `Language & Region`, `Organization`). | Bind personal `preferred_language` & `preferred_timezone` cleanly to `profile/update.php`; keep Organization `locale`, `timezone`, `date_format`, `currency` in Workspace; clearly label browser-only UI theme (if retained) as `This Browser Only` without faking server sync. |
| Connected Accounts (`btnToggleGoogle`, Microsoft button) | Purely client-side DOM toggle + `showToast('Microsoft SSO authentication enabled...')` without any backend OAuth endpoint. | Remove fake Google/Microsoft OAuth toggles; keep honest deep links to `/dashboard/integrations/` and `/dashboard/channels/`. |
| API Access (`publicWidgetKeyInput`) | Hardcoded dummy `pk_live_5142e85bc...` value! | Remove hardcoded fake widget key; show honest integration/API navigation to `/dashboard/integrations/` and `/dashboard/channels/`. |
| AI Preferences (`formAiPrefs`, `btnSaveAiPrefs`) | Saves `pref_default_bot`, `pref_ai_streaming`, `pref_ai_qualify` only to `localStorage` (zero server effect). | Remove fake AI runtime toggles; preserve `/dashboard/agents/` link in Connected Modules card cleanly. |
| Organization Settings (`formOrganization`) | Only edits `name, support_email, website, timezone, date_format`. Omits `billing_email, locale, currency, industry, company_size, brand_primary_color, business_description` and logo upload/remove. Also lacks `org_slug` explanation and `created_at`/`status` details. | Add all verified extended fields + Workspace Logo `FormData` upload/delete/preview (`/api/settings/organization/logo.php`). |
| Notifications (`formNotifications`) | Only 3 checkboxes (`lead_alerts`, `conversation_alerts`, `quota_alerts`) + sound, hitting `notifications/update.php` (org-only, inaccessible to non-managers). | Connect `GET / POST /api/settings/notifications/preferences.php`: render all 10 backend categories with `in_app` & `email` toggles, unavailable `sms` column, `dispatch_capabilities` banner, sound config, and org-defaults section for `settings.manage`. |
| Security Tab (`paneTopSecurity`) | Static 3 cards ("Encrypted Active Session", Password link, Team link). No session list, no revoke, no logout-all, no login history, no security audit events. | Implement active sessions table, individual revoke + logout-all (`keep_current: true/false`) `<dialog>` confirmations, paginated login history, and scoped security events (`personal` / `organization`). |
| Data & Privacy / Delete Account (`btnExportData`, `btnTriggerDeleteAccount`) | Client-side Blob JSON of `currentUser`/`currentOrg`; native `confirm()` + fake toast/"contact administrator" for deletion. | Implement real `exports.php` (`personal` vs `privacy.manage` `workspace`), exports list, authenticated `download-export.php?id=`, and `deletion-request.php` / `cancel-deletion.php` with `"DELETE"` + current password confirmation, 72h cooling-off window, and pending-request cancellation. |
| Team & Permissions | No section in Settings (only a link inside Security card). | Add Team & Permissions summary panel showing KPIs (`overview.php`), user's own role & permissions, 7-role matrix (`roles.php`), member list with Bot Assignment modal (`members.php`, `members/bots.php`, `members/assign-bots.php`), and CTA links to `/dashboard/team/`. |
| Activity Logs | Completely missing from Customer Settings UI. | Add dedicated read-only Activity Logs panel wired to `GET /api/settings/activity/index.php` with `category`, `action`, `user_id`, `date_from`, `date_to`, `search`, Reset, pagination, and sanitized metadata preview. |

---

## 4. Session Bootstrap, Auth & CSRF Mechanism

- `GET /api/auth/session.php` returns:
  - `success`, `authenticated`, `csrf_token`
  - `user: { id, name, email }`
  - `organization: { id, name, slug, onboarding_completed }`
  - `role: { id, name }`
  - `permissions: string[]`
- `sidebar.js` exposes `window.__getSaasSession()` and `window.getCsrfToken()`, and wraps `window.fetch` so any `POST`/`PUT`/`DELETE`/`PATCH` call to `/api/...` automatically injects `X-CSRF-Token`.
- Settings JS will reuse `window.__getSaasSession()` (avoiding duplicate session requests) and additionally pass `X-CSRF-Token` explicitly on JSON and `FormData` mutations (or `_csrf_token` inside `FormData` as well for redundancy).

---

## 5. RBAC Permissions & 7-Role UI Visibility Rules

Verified backend roles (`hierarchy_rank` DESC) and effective permissions:
1. **Owner (100):** All permissions including `settings.view`, `settings.manage`, `team.view`, `team.manage`, `activity.view`, `privacy.manage`, `billing.view`, `billing.manage`, `integrations.view`, `integrations.manage`, `agents.view`.
2. **Admin (80):** Same as Owner except no `billing.manage`.
3. **Manager (60):** `team.view`, `activity.view`, `billing.view` (no `settings.view`/`settings.manage`/`privacy.manage`/`team.manage`).
4. **Developer (50):** `settings.view`, `activity.view`, `integrations.view`, `integrations.manage`, `agents.view` (no `settings.manage`, `team.view`, `privacy.manage`).
5. **Agent (40):** No `settings.*`, `team.*`, `activity.view`, or `privacy.manage`.
6. **Analyst (30):** `activity.view`, `agents.view` (no `settings.*`, `team.*`, `privacy.manage`).
7. **Viewer (10):** `agents.view`, `integrations.view` (no `settings.*`, `team.*`, `activity.view`, `privacy.manage`).

**Frontend Enforcement Rules:**
- **Always accessible (all 7 roles):** Account & Profile (`profile.php`, `profile/update.php`, `avatar.php`, `request-email-change.php`, `verify-email-change.php`, `phone.php`), Change Password (`change-password.php`), Personal Notification Preferences (`notifications/preferences.php` user scope), Active Sessions (`sessions.php`, `revoke-session.php`, `revoke-sessions.php`), Personal Login History (`login-history.php`), Personal Security Events (`events.php?scope=personal`), Personal Data Export (`exports.php?scope=personal`), Personal Account Deletion Request (`deletion-request.php?scope=user_account`).
- **Workspace Settings (`settings`):** Requires `settings.view` to load `organization.php` and view Workspace details; inputs & upload/remove logo controls enabled only with `settings.manage` (read-only banner otherwise; clear permission message when lacking `settings.view`).
- **Workspace Notification Defaults (`notifications`):** `scope=organization` controls shown/editable only when `settings.manage` is granted.
- **Team & Permissions (`team`):** Role/member overview cards & bot assignment table shown when `team.view` is granted; bot assignment edit action (`assign-bots.php`) gated on `team.manage`; users without `team.view` still see their own Role Badge + effective permissions summary cleanly without spurious 403 fetches.
- **Security Events Org Scope & Activity Logs (`security`, `activity`):** Organization Security Events tab & Workspace Activity Logs tab gated cleanly on `activity.view` (Owner, Admin, Manager, Developer, Analyst). Users without `activity.view` (Agent, Viewer) see an explicit read-only permission notice and trigger zero 403 API requests.
- **Workspace Data Export & Workspace Deletion (`privacy`):** Workspace export option requires `privacy.manage` (`can_export_workspace`); Organization Workspace deletion scope requires `Owner` (`role.name === 'Owner'` / rank 100) and clearly blocks root org 1 if applicable.

---

## 6. Feature Mapping Matrix (10 Modules)

| # | Module / Feature | Existing UI State | Backend Endpoint & Verification | Discrepancy / Gap Identified | Proposed Step 3 Frontend Implementation | Permission / Role Gate |
|---|---|---|---|---|---|---|
| 1 | **General & Workspace** | Partial (`name, support_email, website, timezone, date_format`) | `GET /api/settings/organization.php`, `POST /api/settings/organization/update.php`, `GET/POST/DELETE /api/settings/organization/logo.php` (Verified Step 2) | Missing `billing_email, locale, currency, industry, company_size, brand_primary_color, business_description`, workspace logo upload/remove/preview. No separate `company_name` column (`organizations.name` is Company/Org Name). | Extend Workspace form with all 12 fields + native color picker synced to hex input + FormData logo uploader/preview/remove (`<2MB`, PNG/JPEG/WEBP) + read-only notice if lacking `settings.manage`. | View: `settings.view`; Edit/Logo: `settings.manage` |
| 2 | **Account & Profile (Details + Avatar + Language/TZ)** | Partial (`name` via API; `job_title, bio, avatar` hacked in `localStorage`) | `GET /api/settings/profile.php`, `POST /api/settings/profile/update.php`, `GET/POST/DELETE /api/settings/profile/avatar.php` (Verified Step 2) | `localStorage` avatar & metadata; SVG accepted in HTML `<input>` even though backend rejects SVG. | Bind `name, job_title, bio, preferred_language, preferred_timezone` to `profile/update.php`; real FormData avatar upload (`PNG/JPEG/WEBP`, `<=2MB`) + DELETE removal + topbar sync. | All authenticated roles |
| 3 | **Email Change Verification (2-Step OTP)** | Email disabled/readonly; no change flow | `POST /api/settings/profile/request-email-change.php`, `POST /api/settings/profile/verify-email-change.php` (Verified Step 2 & 2.2) | Entire 2-step OTP flow missing from UI. | Interactive 2-step card/modal inside Account & Profile showing `pending_email`, password-confirmed initiation, 60s countdown notice, 5m TTL / max 3 attempts info, 6-digit numeric OTP verification, and honest SMTP delivery notice. | All authenticated roles |
| 4 | **Phone Number & Verification Honesty** | Split country dropdown + `localStorage` persistence | `POST /api/settings/profile/phone.php` (Verified Step 2; `action=request_verification` returns `501 SMS_PROVIDER_UNCONFIGURED`) | Fake country split; saved only to `localStorage`; no verified/unverified/SMS unavailable state. | Single E.164 input (`+91...`) + Clear button + status pill (`Unverified` / `None`) + explicit "SMS verification unavailable (`SMS_PROVIDER_UNCONFIGURED`)" state when `sms_provider_configured === false` (never fake SMS OTP verification). | All authenticated roles |
| 5 | **Team & Permissions Overview** | Absent (only link inside Security card) | `GET /api/team/overview.php`, `roles.php`, `members.php`, `members/bots.php`, `POST /api/team/members/assign-bots.php` (Verified Step 2) | Not integrated in Settings; users must hunt for `/dashboard/team/`. | Dedicated Team & Permissions panel showing current user's Role + effective permissions badges, workspace KPIs, 7-role hierarchy cards, member table with Bot Assignment preview & `<dialog>` bot-assignment editor (`team.manage`), plus links to `/dashboard/team/`. | Own role: all; Org team/bots: `team.view` / `team.manage` |
| 6 | **Notification Preferences** | 3 boolean toggles + sound hitting org-only `update.php` | `GET/POST /api/settings/notifications/preferences.php` + legacy `notifications/update.php` (Verified Step 2) | Only 3 of 10 categories; missing `in_app` vs `email` channel matrix and honest capability status; inaccessible to non-`settings.manage` roles. | Render all 10 verified backend categories (`lead_alerts`, `conversation_assigned`, `conversation_alerts`, `knowledge_status`, `bot_status`, `quota_alerts`, `billing_alerts`, `team_activity`, `security_alerts`, `weekly_digest`) with `In-App` + `Email` switches, read-only `SMS (Unavailable)` column, `dispatch_capabilities` status banner, sound controls (synced to `sidebar.js` bell cache), plus optional Org Defaults save for `settings.manage`. | User scope: all 7 roles; Org defaults: `settings.manage` |
| 7 | **Password Management** | Working `change-password.php` form inside Profile subnav | `POST /api/settings/security/change-password.php` (Verified Step 2) | Toggle button missing `aria-pressed`; hidden inside Profile subnav rather than linked cleanly with Security. | Preserve & upgrade accessible `type="button"` show/hide with `aria-pressed`, strength indicator, explicit validation, clearing inputs on success & error, accessible from both Account & Security. | All authenticated roles |
| 8 | **Security, Sessions, Login History & Events** | Static 3-card stub | `GET sessions.php`, `POST revoke-session.php`, `POST revoke-sessions.php`, `GET login-history.php`, `GET events.php` (Verified Step 2) | Zero live session inventory, revoke, logout-all, login history, or security event feed. | Active sessions list (`Current` badge, IP, device, last active, expires, individual Revoke `<dialog>`), "Sign Out Other Sessions" (`keep_current: true`) & "Sign Out Everywhere" (`keep_current: false`) dialogs, paginated Login History table, and Security Events table (`Personal` + `activity.view`-gated `Organization` scope). | Sessions & Personal history/events: all; Org events: `activity.view` |
| 9 | **Data Export & Non-Destructive Account Deletion** | Client-side JS Blob download; native `confirm()`/`alert()` deletion stub | `GET/POST privacy/exports.php`, `GET download-export.php?id=`, `GET/POST deletion-request.php`, `POST cancel-deletion.php` (Verified Step 2) | Fake Blob export; fake deletion alert; no workspace export or 72h cooling-off management UI. | Export generator (`Personal` sections for all; `Workspace` sections gated by `privacy.manage`) + exports status table + authenticated download link + checksum/size display. Deletion request workflow (`user_account` vs Owner-only `organization_workspace`) requiring `"DELETE"` + current password + optional reason via `<dialog>`/form, displaying 72h cooling-off window, non-destructive notice, pending requests list, and Cancel button. | Personal export/delete: all; Workspace export: `privacy.manage`; Workspace delete: `Owner` |
| 10 | **Customer Activity Logs** | Completely absent | `GET /api/settings/activity/index.php` (Verified Step 2) | No customer-scoped audit viewer in UI; backend supports `category`, `action`, `user_id`, `date_from`, `date_to`, `search`, `page`, `limit` (no `resource_type` or `result` filter). | Immutable read-only table for `activity.view` roles with exact verified filter controls (`category`, `action`, `user_id`, `date_from`, `date_to`, `search`, Reset), pagination, and expandable sanitized metadata inspector. Clear permission notice if lacking `activity.view`. | `activity.view` (`Owner, Admin, Manager, Developer, Analyst`) |

---

## 7. Backend Verification Notes & Discrepancies Documented Before Coding

1. **Notification Category Keys vs Conceptual Labels:** Backend `NotificationPreferenceService::DEFAULT_CATEGORIES` explicitly defines 10 keys: `lead_alerts`, `conversation_assigned`, `conversation_alerts`, `knowledge_status`, `bot_status`, `quota_alerts`, `billing_alerts`, `team_activity`, `security_alerts`, `weekly_digest`. UI labels and payloads will use these exact 10 backend keys without inventing unsupported keys (such as separate `api_failures` or `subscription_expiry` keys).
2. **Activity Log Filters:** `CustomerActivityLogService::listLogs()` supports `category` (`all|auth|profile|workspace|team|security|notifications|privacy|billing|api|channels|agents|automation`), `action`, `user_id`, `date_from`, `date_to`, `search`, `page`, and `limit`. No `resource_type` or `result` filter exists; UI will expose only verified filter parameters.
3. **Organization / Company Name:** Backend stores organization/company name in `organizations.name`. There is no separate `company_name` column.
4. **Notification Sound Cache & Browser Appearance:** `sidebar.js`'s `playNotificationSound()` reads `localStorage` keys `monk_notif_sound_enabled` and `monk_notif_sound_tone` for real-time bell notifications across dashboard pages. Syncing those two keys alongside DB-backed `preferences.php` is valid; all fake `localStorage` persistence (`user_profile_meta_*`, `user_avatar_img_*`, `pref_default_bot`, `pref_ai_*`, fake Google OAuth toggle, hardcoded widget key) will be removed.
5. **External Service Honesty:**
   - **Email delivery (`dispatch_capabilities.email.status`):** UI displays whether live SMTP is configured/enabled vs mock/disabled rather than assuming mail arrived.
   - **SMS / Phone OTP (`sms_provider_configured: false`, `501 SMS_PROVIDER_UNCONFIGURED`):** UI explicitly indicates SMS verification and SMS notifications are unavailable pending SMS provider configuration.
6. **Legacy Tab & Hash Compatibility:** Existing URL hashes (`#profile`, `#password`, `#preferences`, `#language`, `#organization`, `#notifications`, `#security`, `#privacy`, `#delete-account`, `#billing`, `#integrations`, `#aiprefs`, `#api-access`) plus new `#workspace`, `#team`, `#activity` will route cleanly to the consolidated category panels so bookmarks never break.

---

## 8. Modern Web Standards Applied (from `modern-web-guidance`)

- **`dialog`:** Native `<dialog>` opened via `showModal()` for destructive/security confirmations (session revocation, logout-all, workspace/account deletion, bot assignment), omitting redundant `role="dialog"` / `aria-modal`, using `overscroll-behavior: contain` on `dialog:modal` and `overflow: hidden` + `overscroll-behavior: contain` on `dialog::backdrop`, clearing `dialog.returnValue = ''` on close, and putting `autofocus` on Cancel/safe action in destructive confirmations.
- **`responsive-table`:** Semantic `<table>`/`<thead>`/`<tbody>`/`<th>` wrapped in `.table-wrapper` with `tabindex="0"`, `role="region"`, `aria-labelledby`, `@container (width < 640px)` stacked mobile cards using CSS custom property labels (`--label-N`).
- **`tabs` / Navigation:** Proper `<button type="button">` controls with `aria-selected`, non-color active border/indicator, horizontal scroll fallback on tablet/mobile or clean mobile category selector, and `hidden` panel visibility.
- **`forms` & `validate-input-after-interaction`:** `<search>` wrapper for filter bars, `autocomplete` (`name`, `email`, `tel`, `current-password`, `new-password`, `one-time-code`), `inputmode="numeric"` for 6-digit OTP, `type="button"` on all non-submit buttons including password visibility toggles with `aria-pressed`, `:user-invalid` validation without premature error flashing, and single polite `aria-live` announcement without inline `onclick` handlers.

---

## 9. Scope Boundaries & Proposed File Plan

**Files to modify (Customer Settings frontend only):**
- `public/dashboard/settings/index.html` (clean semantic upgrade + remove unused `dashboard.js` include)
- `public/dashboard/settings/settings.css` (responsive category layout, `@container` tables, `<dialog>` modals, capability badges, high-contrast `:focus-visible`, zero horizontal overflow at `1440px`, `768px`, `375px`)
- `public/dashboard/settings/js/settings.js` (core bootstrap, session/RBAC, navigation/search, shared UI helpers, Account/Profile, Email Change OTP, Phone, Password, Workspace, Notifications, Connected Modules)
- `public/dashboard/settings/js/settings-modules.js` (modular helper for Team & Permissions + Bot Assignment modal, Security Sessions/Login History/Events, Data Export & Deletion Request, and Activity Logs — clean file split avoiding a giant unmaintainable script!)

**Strictly untouched:** All backend PHP (`app/`, `public/api/`), database schema/migrations, `.env`, `public/index.html`, `public/admin/*`, and unrelated dashboard modules.
