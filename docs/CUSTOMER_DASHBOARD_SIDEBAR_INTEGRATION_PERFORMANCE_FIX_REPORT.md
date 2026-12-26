# Customer Dashboard Sidebar, Integrations & Channels Repeated-Loading Remediation Report

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Date:** 2026-12-23  
**Scope:** Customer Workspace shared sidebar/topbar (`public/dashboard/components/sidebar.js`), Home Dashboard analytics script gating (`public/dashboard/js/dashboard.js`), Integrations (`public/dashboard/integrations/`), Channels & Slack Workspace display (`public/dashboard/channels/js/channels.js`), session/entitlement consumers across modules, login cache clearing (`public/login/js/login.js`), automated headless Edge CDP performance suite (`tests/test_sidebar_integration_performance.js`), and cross-stage regression verification.

---

## 1. Executive Summary

Navigating between Customer Dashboard pages previously triggered repeated blocking auth/subscription/topbar fetches, wasted Home Dashboard analytics requests on unrelated sub-pages, duplicate session/entitlement API calls per page, and full catalog reloads when switching tabs on Integrations or Channels (including repeated re-rendering of the `Slack Workspace App` card).

The root causes were resolved **without introducing SPA routing, rewriting page navigation architecture, touching `.env` or DB schemas, or storing secrets/tokens in browser storage**:

1. Added tenant-, user-, role-, permission-, and epoch-scoped short-TTL `sessionStorage` caching + in-flight promise deduplication in `public/dashboard/components/sidebar.js` for session identity, operational entitlements, topbar HTML, and closed-bell unread notification badge counts, plus instant `#app` reveal when a fresh scoped session cache entry exists.
2. Stopped `public/dashboard/js/dashboard.js` from executing Home Dashboard KPI/chart/workspace-readiness requests when loaded on non-home sub-pages (such as `team/`), and removed the unused `<script src="/dashboard/js/dashboard.js">` tag from `public/dashboard/integrations/index.html`.
3. Eliminated duplicate `/api/auth/session.php` and `/api/billing/entitlements.php` requests by reusing `window.__getSaasSession()` and `window.__getEntitlements()` in `conversations.js`, `team.js`, `automation.js`, and `billing.js`.
4. Added short-TTL (60s) tenant-scoped `sessionStorage` catalog caching, in-memory tab/modal state reuse, `AbortController` + request sequence cancellation on `pagehide` and rapid switching, and inline retry error states to `integrations.js` and `channels.js`, plus an early `coming_soon` guard for `'slack'` in `openChannelConfigModal()`.
5. Wired strict fail-safe cache invalidation (`window.__invalidateSaasCache(...)` and `monk_dash_cache_epoch`) across logout, login transitions, HTTP 401/403 API responses, profile/organization updates, role updates, and billing checkout verification.

All **12/12** headless Microsoft Edge CDP browser checks and all **160/160** PHP Stage 5.2 / Phase 1 / Phase 2 / Phase 4 monitoring regression assertions passed after the final edit.

---

## 2. Architecture & Root Cause Findings

### 2.1 Why the Sidebar Reloaded & Re-Fetched on Every Navigation
- The 13 Customer Dashboard pages are multi-page HTML documents loaded via standard `window.location.href` navigation, all including `/dashboard/components/sidebar.js`. (`public/dashboard/js/sidebar.js` is an unreferenced legacy file and was left untouched.)
- Previously, `sidebar.js` kept `__saasSession` and `__cachedEntitlements` only in volatile in-memory `window` properties, always hid `#app` (`visibility: hidden`) until session resolution completed, and refetched all four shared bootstrap resources on every page navigation:
  - `/dashboard/components/topbar.html`
  - `/api/auth/session.php`
  - `/api/billing/entitlements.php`
  - `/api/notifications/?limit=5&offset=0` (even when the notification bell dropdown was closed)

### 2.2 Why Wasted Analytics Calls Fired on Unrelated Pages
- `public/dashboard/integrations/index.html` loaded `/dashboard/js/dashboard.js` unnecessarily, and several sibling sub-pages (`team`, `agents`, `analytics`, `automation`, `leads`) also include `dashboard.js` for UI helpers.
- `dashboard.js` unconditionally ran `refreshDashboard('30d')`, `loadRecentConversations()`, and `loadWorkspaceReadiness()` on every page where it loaded, causing repeated calls to `/api/analytics/overview.php`, `/api/analytics/conversations.php`, `/api/analytics/leads.php`, `/api/analytics/channels.php`, and `/api/conversations/?limit=5`.

### 2.3 Why Integrations, Channels & Slack Repeatedly Reloaded
- `Slack Workspace App` is currently a `coming_soon` card returned inside the catalog arrays from `public/api/integrations/index.php` and `public/api/channels/index.php` (there is no separate Slack backend API).
- Neither `integrations.js` nor `channels.js` cached catalog responses across navigations or reused already-loaded state when switching tabs (`Overview` -> `Widget` -> `Overview`) or reopening config/form modals, causing the loading spinner and catalog grid (including the Slack card) to tear down and re-fetch repeatedly.
- Neither file aborted stale requests on rapid tab switches or `pagehide` navigations, and neither had duplicate-boot (`window.__monk*Booted`) guards or inline retry buttons on transient catalog load failures.

### 2.4 Scope-Key Mismatch Caught During CDP Verification
- During initial browser CDP verification (`task-38669`), `window.__getEntitlements()` compared `scopeKey` computed by `buildSessionScopeKey()` (`perms.join(',').length`) against an inline template using `permissions.length` (array element count). That mismatch caused `window.__invalidateSaasCache('all')` to run on every entitlements fetch, bumping `monk_dash_cache_epoch` and wiping all `sessionStorage` caches on every page load.
- Unifying `window.__getEntitlements()` to call `buildSessionScopeKey(...)` directly (with an FNV-1a hash over `permissions.join(',')`) and reusing `window.__saasCache.getScopeKey()` in `integrations.js` and `channels.js` resolved the cache wipe completely.

---

## 3. Changes Implemented

| File | Summary of Changes |
| :--- | :--- |
| [sidebar.js](file:///d:/projects/ai-chatbot/public/dashboard/components/sidebar.js) | Added duplicate-boot guard (`__monkSidebarScriptBooted`); short-TTL scoped `sessionStorage` caches (`SESSION` 15s, `ENTITLEMENTS` 60s, `TOPBAR_HTML` 600s, `NOTIF_BADGE` 15s) keyed by `uid:oid:rid:permCount:permHash` + `localStorage.monk_dash_cache_epoch`; `window.__saasCache` and `window.__invalidateSaasCache()`; instant `#app` reveal on fresh session cache; closed-bell `?unread_only=1&limit=1` badge polling; HTTP 401/403 invalidation in wrapped `window.fetch`; `pagehide` poll/abort cleanup. |
| [dashboard.js](file:///d:/projects/ai-chatbot/public/dashboard/js/dashboard.js) | Guarded `init()` in `dashboard.js` so `loadSession()`, `refreshDashboard('30d')`, `loadRecentConversations()`, and `loadWorkspaceReadiness()` execute strictly on `''` or `'/dashboard'`. |
| [integrations/index.html](file:///d:/projects/ai-chatbot/public/dashboard/integrations/index.html) | Removed unused `<script src="/dashboard/js/dashboard.js"></script>`. |
| [integrations.js](file:///d:/projects/ai-chatbot/public/dashboard/integrations/js/integrations.js) | Added `__monkIntegrationsBooted` guard; 60s scoped `sessionStorage` cache (`monk_dash_integrations_v1`); in-memory tab reuse (`webhooksLoaded`, `tokensLoaded`, `logsLoaded`) cleared on create/update/delete/rotate/test mutations; `AbortController` + sequence guards + `pagehide` abort; `api_tokens` -> `tokens` normalization; inline `#btnRetryIntegrationsLoad` retry UI. |
| [channels.js](file:///d:/projects/ai-chatbot/public/dashboard/channels/js/channels.js) | Added `__monkChannelsBooted` guard; 60s scoped `sessionStorage` cache (`monk_dash_channels_overview_v1`) invalidated on OAuth redirect params and channel save/disconnect; in-memory `channelsDirty`, `widgetDirty`, `widgetInFlightPromise`, `agentsListCache`, and `configsListDirty` reuse across tabs and modals; early `'slack'` guard in `openChannelConfigModal()`; `AbortController` + sequence guards + `pagehide` abort; inline `#btnRetryChannelsOverview` retry UI. |
| [conversations.js](file:///d:/projects/ai-chatbot/public/dashboard/conversations/js/conversations.js) | Replaced direct `/api/auth/session.php` call in `initSelfAvailabilityToggle()` with `window.__getSaasSession()`. |
| [team.js](file:///d:/projects/ai-chatbot/public/dashboard/team/js/team.js) | Reused `window.__getSaasSession()` in `checkSession()`; called `window.__invalidateSaasCache('role')` on `submitEditMember()`. |
| [automation.js](file:///d:/projects/ai-chatbot/public/dashboard/automation/js/automation.js) | Reused `window.__getEntitlements()` in `checkAutomationEntitlements()`. |
| [billing.js](file:///d:/projects/ai-chatbot/public/dashboard/billing/js/billing.js) | Called `window.__invalidateSaasCache` for `'entitlements'`, `'channels'`, `'integrations'` and `window.__getEntitlements(true)` in `verifyPayment()`. |
| [settings.js](file:///d:/projects/ai-chatbot/public/dashboard/settings/js/settings.js) | Called `window.__invalidateSaasCache('session')` on profile save and `window.__invalidateSaasCache('org')` on organization save. |
| [login.js](file:///d:/projects/ai-chatbot/public/login/js/login.js) | Added `clearDashboardNavigationCaches()` clearing `monk_dash_*` from `sessionStorage` and bumping `monk_dash_cache_epoch` on `/login/` load and before login/OTP redirect. |
| [test_sidebar_integration_performance.js](file:///d:/projects/ai-chatbot/tests/test_sidebar_integration_performance.js) | Added end-to-end headless Microsoft Edge CDP verification suite (Scenarios A–D, 12 assertions) with isolated `perf-org-*` DB fixtures and guaranteed cleanup. |

---

## 4. Security & Privacy Verification

- **No tokens or secrets cached:** Only `/api/auth/session.php` non-secret identity metadata (`user`, `organization`, `role`, `permissions`, `csrf_token` used only in the same browser tab's `sessionStorage`), `/api/billing/entitlements.php` plan/feature flags, static `topbar.html`, unread count, and already-masked `/api/integrations/` / `/api/channels/` catalog responses are stored in `sessionStorage`. No channel credentials, webhook signing secrets, API tokens, or OAuth tokens are stored unmasked in `sessionStorage` or `localStorage`.
- **Tenant & role isolation:** Every cached entry is validated against both the active `localStorage.monk_dash_cache_epoch` and exact `uid:oid:rid:permCount:permHash` scope key. Verified in CDP Scenario C (`Alice Owner` -> `Bob TenantB` shows `0` webhooks with zero Org A leakage; `Agent` -> `Viewer` role change hides `.conversation-sticky-bottom` immediately).
- **Automatic invalidation:** Logout (`__saasPerformLogout`), `/login/` arrival/redirect (`login.js`), HTTP 401/403 API responses (`sidebar.js` `window.fetch` wrapper), billing verification, profile/org saves, and role updates invalidate/bump caches reliably.

---

## 5. Before vs. After Observed Network Behavior (6-Page Tour)

Measured across `/dashboard/` -> `/dashboard/conversations/` -> `/dashboard/integrations/` -> `/dashboard/channels/` -> `/dashboard/team/` -> `/dashboard/integrations/` in headless Microsoft Edge CDP (`test_sidebar_integration_performance.js`, `task-38746`):

| Resource / Behavior | Before Fix (Baseline) | After Fix (Observed in `task-38746`) |
| :--- | :--- | :--- |
| `/dashboard/components/topbar.html` across 6-page tour | 6 requests (1 per page) | **1 request** (reused cleanly from `sessionStorage`) |
| `/api/auth/session.php` across 6-page tour | 6+ requests (plus duplicates in sub-modules) | **1 request** (shared via `__getSaasSession` + cache) |
| `/api/billing/entitlements.php` across 6-page tour | 6+ requests (1 per page) | **1 request** (reused via `__getEntitlements` + cache) |
| `/api/notifications/?limit=5&offset=0` with closed bell | 6 full 5-row fetches (1 per page) | **0** closed-bell `limit=5` fetches (single lightweight `?unread_only=1&limit=1` check) |
| `/api/analytics/*` on `Integrations`, `Team`, `Channels` | Fired on every page loading `dashboard.js` (`integrations`, `team`, etc.) | **0** on `Integrations`, **0** on `Team`, **0** on `Channels`; runs only on `/dashboard/` |
| `/api/integrations/` on return visit (`Step 3` -> `Step 6`) | Re-fetched on every visit (`visit1=1, visit2=1`) | **visit1=1, visit2=0** (rendered immediately from cache) |
| Channels tab switch (`Overview` -> `Widget` -> `Overview` -> `Widget`) | Re-fetched overview & widget every switch | **widget1=1, backToOverview=0, widget2=0**; Slack Workspace card remains rendered cleanly |

---

## 6. Verification & Regression Results

All checks below were executed **after the final edit** and observed directly:

1. **JavaScript Syntax Check (`node --check`, `task-38746`):**  
   `exit 0` across all 10 modified frontend scripts (`sidebar.js`, `integrations.js`, `channels.js`, `dashboard.js`, `conversations.js`, `team.js`, `automation.js`, `billing.js`, `settings.js`, `login.js`) and `tests/test_sidebar_integration_performance.js`.
2. **Headless Microsoft Edge CDP Performance & Functional Suite (`node tests/test_sidebar_integration_performance.js`, `task-38746`):**  
   **12/12 PASSED** (Scenarios A–D: 6-page navigation tour metrics, zero analytics/closed-bell waste, return-visit Integrations cache hit, active sidebar/user/plan/visibility with 0 JS errors, Slack card + tab-switch reuse, multi-tenant Bob Org B isolation, Agent -> Viewer role invalidation, HTTP 500 error recovery via `#btnRetryIntegrationsLoad` rendering 8 cards).
3. **Database Hygiene Check:**  
   `SELECT COUNT(*) FROM organizations WHERE slug LIKE 'perf-org-%';` returned **`0`** (all temporary fixtures cleaned up).
4. **PHP Backend & Feature Regression Suites inside `ai-chatbot-php-1` (`TEST_BASE_URL=http://nginx:8080`, `task-38757`):**
   - `tests/test_phase5_stage2a_lifecycle.php`: **14/14 PASSED**
   - `tests/test_phase5_stage2b_assignment.php`: **18/18 PASSED**
   - `tests/test_phase5_stage2c_availability_capacity.php`: **14/14 PASSED**
   - `tests/test_phase5_stage2d_pagination_outbound.php`: **17/17 PASSED**
   - `tests/test_phase5_stage2e_notifications_audit_rbac.php`: **15/15 PASSED**
   - `tests/test_phase5_stage2f_widget_handover.php`: **22/22 PASSED**
   - `tests/test_phase1_whatsapp_security.php`: **24/24 PASSED**
   - `tests/test_phase2_lead_capture_forms.php`: **15/15 PASSED**
   - `tests/test_phase4_stage5_health_monitoring.php`: **21/21 PASSED**
   - Combined PHP regression total: **160/160 PASSED, 0 FAILED** (`exit 0`).

---

## 7. Remaining Scope & Non-Changed Items

- `public/dashboard/js/sidebar.js` remains untouched as an unreferenced legacy copy; no HTML page under `public/dashboard/` loads it.
- Slack remains a `coming_soon` integration entry inside `/api/channels/` and `/api/integrations/`; no Slack backend OAuth/webhook endpoint was added outside scope.
- Pre-existing workspace modifications in unrelated files (including `public/widget.js`, `public/dashboard/conversations/index.html`, `public/dashboard/conversations/conversations.css`, `public/dashboard/channels/index.html`, `public/dashboard/channels/js/widget-customizer.js`, `public/dashboard/css/dashboard.css`, and `public/dashboard/team/index.html`) were preserved intact.
