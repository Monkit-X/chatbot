# Phase 2 — Lead Capture Forms Remediation Report (`DEF-03` & `SEC-06`)

**Project:** Monk IT X AI Chatbot SaaS  
**Repository:** `D:\projects\ai-chatbot`  
**Reference Audit:** `docs/CUSTOMER_CHANNELS_PAGE_FUNCTIONAL_AUDIT.md` (`DEF-03`, `SEC-06`)  
**Status:** Complete — All Phase 2 Automated Checks Passed (`15/15`), Zero Regressions Introduced

---

## 1. Executive Summary

Phase 2 remediated the broken Lead Capture Forms workflow (`DEF-03`) and its directly related security, RBAC, and tenant-isolation gaps (`SEC-06`) without modifying Phase 1 WhatsApp fixes or unrelated channels (`telegram`, `instagram`, `messenger`, `email_gmail`, `email_microsoft`, `slack`).

Key outcomes:
- Unified lead persistence onto a single canonical service (`App\Services\LeadCaptureService`) shared by `/api/forms/submit.php` and `/api/submit-lead.php`, eliminating duplicate ingestion pipelines while maintaining full backward compatibility for `prechat`, `callback`, and default fallback lead forms.
- Exposed published form schemas safely via `/api/widget/config.php` (`lead_form` object, omitting `organization_id`) and wired `public/widget.js` to dynamically render published Lead Capture Form fields, validate client inputs, prevent duplicate rapid submissions (`submission_token` + `409 Conflict` idempotency), and submit directly to `/api/forms/submit.php`.
- Upgraded Channels → Lead Capture Forms dashboard (`public/dashboard/channels/index.html` and `public/dashboard/channels/js/channels.js`) with an AI Agent selector (`#formsAgentSelect`), persisted agent selection (`sessionStorage` + DB `lead_forms.bot_id`), `Save Draft` (`#btnSaveFormDraft`), `Delete Form` (`#btnDeleteForm`), surfaced load/save error banners (`#formsLoadErrorBanner`), and a live Version History modal (`#formVersionsModal` wired to `#btnViewFormVersions` -> `/api/forms/versions.php`).
- Closed `SEC-06` security gaps across all form endpoints and lead assignment (`forms/index.php`, `forms/save.php`, `forms/versions.php`, `forms/submit.php`, `submit-lead.php`, `leads/assign/index.php`), adding RBAC checks, `SaaSAuth::requireBotAccess()`, `WidgetSecurity` CORS/origin validation, forged `form_id` cross-bot checks, active bot + operational subscription checks, active org-member assignee checks, and generic `500` error responses without exception leakage.
- Verified with zero database schema migrations needed: all pre-existing data counts (`lead_forms`, `lead_form_versions`, `lead_form_submissions`, `leads`, `channel_integrations`, `channel_webhook_events`, `channel_jobs`) remain intact.

---

## 2. Root Causes Identified

### `DEF-03` — Broken Lead Capture Forms Wiring & Dashboard UX
1. **Widget / Endpoint Mismatch:** `public/api/widget/config.php` omitted published `lead_forms` data, and `public/widget.js` never rendered dynamic `lead_forms` fields—always posting hardcoded lead inputs to `/api/submit-lead.php` instead of `/api/forms/submit.php`.
2. **Duplicate Lead Ingestion Paths:** `/api/forms/submit.php` and `/api/submit-lead.php` maintained separate database insertion, conversation linking, webhook dispatch, and automation trigger paths, with `/api/forms/submit.php` missing `AutomationEngine::handleEvent` and both lacking duplicate-submission protection.
3. **Missing Agent Binding & Incomplete Dashboard Controls:** Channels → Lead Capture Forms (`public/dashboard/channels/index.html` and `js/channels.js`) lacked an AI Agent selector (`bot_id`), draft save button, delete action, version history click handler (`#btnViewFormVersions`), and error banner display. `public/api/forms/index.php` also lacked a `DELETE` handler and an explicit `exists` boolean indicator.

### `SEC-06` — Authorization, Tenant Isolation & Error Leakage
1. **Missing Permission & Ownership Checks on Form APIs:** `forms/index.php` and `forms/versions.php` lacked RBAC permission checks, and `forms/versions.php` lacked `SaaSAuth::requireBotAccess()`.
2. **Permissive Widget Form Submission:** `public/api/forms/submit.php` lacked `WidgetSecurity` CORS/origin checks, `400` malformed-JSON rejection, active bot / operational subscription checks, and strict `(int)$requestedFormId === (int)$form['id']` ownership validation (allowing a mismatched/forged `form_id`).
3. **Assignee & Exception Leaks:** `public/api/leads/assign/index.php` did not require `om.member_status = 'active'` when validating assignees, and `forms/*.php` plus `leads/assign/index.php` returned raw `$e->getMessage()` strings in `500` responses.

---

## 3. Files Inspected

- `app/Auth/SaaSAuth.php`
- `app/Security/WidgetSecurity.php`, `app/Security/RateLimiter.php`
- `app/Services/RedisService.php`
- `database/migrations/030_crm_forms_channels_and_webhooks.sql`
- `public/api/agents/index.php`
- `public/api/forms/index.php`, `save.php`, `versions.php`, `submit.php`
- `public/api/submit-lead.php`
- `public/api/leads/agents/index.php`, `public/api/leads/assign/index.php`
- `public/api/widget/config.php`
- `public/widget.js`
- `public/dashboard/channels/index.html`, `public/dashboard/channels/js/channels.js`
- `tests/test_phase6_crm_integrations.js`

---

## 4. Files Created / Modified & Exact Changes Made

| File | Action | Summary of Changes |
|---|---|---|
| `app/Services/LeadCaptureService.php` | **Created** | Canonical shared lead service: `resolveTargetBot()`, `claimSubmissionDedupLock()` (Redis `SET ... EX 45 NX` via `RedisService::command()` with MySQL 45s fallback on `lead_form_submissions`), and transactional `captureLead()` persisting `contacts`, `leads`, optional `lead_form_submissions`, `conversations.contact_id` linkage, `WebhookService::dispatch('lead.created')`, and `AutomationEngine::handleEvent('lead.created')`. |
| `public/api/forms/index.php` | **Modified** | Added RBAC view (`leads.view \|\| channels.view \|\| agents.view`) and write (`leads.update \|\| channels.manage \|\| agents.update`) checks, explicit invalid `bot_id` `422` rejection, `exists: bool` flag, CSRF-protected `DELETE` endpoint scoped via `requireBotAccess()` + `organization_id` (preserving captured CRM leads), and generic `500` error handling. |
| `public/api/forms/save.php` | **Modified** | Aligned write RBAC (`leads.update \|\| channels.manage \|\| agents.update`), rejected malformed JSON (`400`), validated `form_id` ownership (`403`), enforced field limits, duplicate-field-name rejection (`422`), non-empty dropdown/radio options, transactional draft/publish versioning in `lead_form_versions`, and generic `500` error handling. |
| `public/api/forms/versions.php` | **Modified** | Added RBAC view permission check, `SaaSAuth::requireBotAccess((int)$form['bot_id'])`, and generic `500` error handling. |
| `public/api/forms/submit.php` | **Modified** | Wired `WidgetSecurity::handlePreflight()` / `enforceCorsAndOrigin()`, malformed JSON `400` check, `LeadCaptureService::resolveTargetBot()` (active bot + operational subscription), strict `(int)$requestedFormId === (int)$form['id']` ownership guard (`403`), field type/length/option validation (`422`), duplicate submission protection (`409 Conflict`, `duplicate: true`), shared `LeadCaptureService::captureLead()`, and generic `500` error handling. |
| `public/api/submit-lead.php` | **Modified** | Refactored onto `LeadCaptureService::resolveTargetBot()`, `submission_token` deduplication (`409 Conflict`), and `LeadCaptureService::captureLead()`, removing duplicate pipeline code while preserving `prechat`, `callback`, and default `lead` form compatibility. |
| `public/api/leads/assign/index.php` | **Modified** | Enforced `AND om.member_status = 'active'` when validating assignee membership and replaced raw exception text with generic `500` error response. |
| `public/api/widget/config.php` | **Modified** | Exposed safe public `lead_form` schema when enabled and `status = 'published'` (null when draft/disabled/missing; never exposes `organization_id`). |
| `public/widget.js` | **Modified** | Added `FORMS_SUBMIT_API_URL` (`/api/forms/submit.php`), `.ai-chatbot-lead-fields-dynamic`, `hasPublishedDynamicLeadForm()`, `renderDynamicLeadFields()`, `newSubmissionToken()`, and `isSubmittingLead` lock; renders dynamic fields and submits to `/api/forms/submit.php` in `"lead"` mode when published, while preserving `"prechat"`, `"callback"`, and fallback default `"lead"` flows on `/api/submit-lead.php`. |
| `public/dashboard/channels/index.html` | **Modified** | Added `#formsAgentSelect` agent selector, `#formsLoadErrorBanner`, `#btnSaveFormDraft`, `#btnDeleteForm`, and `#formVersionsModal` modal in the Lead Capture Forms tab. |
| `public/dashboard/channels/js/channels.js` | **Modified** | Populated `#formsAgentSelect` from `/api/agents/` (`bots`), persisted selected agent in `sessionStorage`, wired `#btnViewFormVersions` -> `/api/forms/versions.php` modal rendering, wired Save Draft / Publish / Delete Form handlers, enforced unique `custom_` field names, and surfaced real load/save errors. |
| `tests/test_phase2_lead_capture_forms.php` | **Created** | 15-check end-to-end verification suite covering CRUD, versioning, widget config exposure, canonical submission, dedup (`409`), validation (`422`/`400`), paused bots, cross-tenant & RBAC isolation, assignee checks, deletion safety, legacy `/api/submit-lead.php` compatibility, and Channels overview regression. |

---

## 5. Canonical Submission Contract & End-to-End Flow

1. **Dashboard Configuration:** Tenant users with write permissions (`leads.update`, `channels.manage`, or `agents.update`) select an AI Agent in `#formsAgentSelect` (`bots` owned by their organization), configure dynamic fields (`name`, `email`, `phone`, `textarea`, `dropdown`, `radio`, etc.), and either **Save Draft** (`status=draft`) or **Publish** (`status=published`, creating/incrementing rows in `lead_form_versions`) via `POST /api/forms/save.php`.
2. **Widget Hydration (`public/api/widget/config.php` -> `public/widget.js`):** Active bots with an operational subscription expose `lead_form` only when a `published` form exists with `is_enabled` enabled; draft/deleted/missing forms return `lead_form: null`.
3. **Widget Submission Dispatch:**
   - **Published Dynamic Form (`mode === "lead"` & `hasPublishedDynamicLeadForm()`):** `widget.js` renders `.ai-chatbot-lead-fields-dynamic`, prevents double-clicks with `isSubmittingLead`, attaches a client `submission_token` (`newSubmissionToken()`), and POSTs to **`/api/forms/submit.php`**.
   - **Pre-chat / Callback / Fallback Default Lead Mode:** `widget.js` continues using **`/api/submit-lead.php`** with a `submission_token`, ensuring zero regression for bots without published dynamic forms.
4. **Canonical Persistence (`LeadCaptureService::captureLead()`):** Both endpoints validate the active bot/subscription, enforce Redis (`SET ... EX 45 NX`) + MySQL 45s duplicate-replay protection (`409 Conflict`), and transactionally persist `contacts`, `leads`, optional `lead_form_submissions`, `conversations.contact_id`, `WebhookService::dispatch('lead.created')`, and `AutomationEngine::handleEvent('lead.created')`.

---

## 6. Security & Tenant Isolation Controls (`SEC-06`)

- **RBAC Enforcement:** View-only roles (`Viewer = 5`, `Analyst = 7`) can read forms and versions (`200`) when granted view permissions, and receive `403` on save/delete mutations. `Developer = 6` (`channels.manage`/`agents.update`) can manage channel forms without breaking existing role matrix semantics.
- **Tenant & Bot Isolation:** `forms/index.php`, `forms/save.php`, and `forms/versions.php` enforce session auth (`401`), CSRF tokens (`403` on state changes), `SaaSAuth::requireBotAccess()`, and `organization_id` ownership checks.
- **Public Widget Boundaries:** `/api/forms/submit.php` and `/api/submit-lead.php` enforce `WidgetSecurity::handlePreflight()` / `enforceCorsAndOrigin()`, validate active bot + operational subscription status (`403` when paused/inactive), reject mismatched/forged `form_id` (`403`), never trust client-supplied `organization_id`, and mask internal database/runtime exceptions behind generic `500` messages.
- **Assignee Integrity:** `/api/leads/assign/index.php` verifies target assignees belong to the caller's organization AND have `om.member_status = 'active'` (`400` otherwise).

---

## 7. Database Schema & Rollback Notes

- **Migrations Required:** **None.** The existing schema (`lead_forms`, `lead_form_versions`, `lead_form_submissions`, `leads`, `contacts`, `conversations`) from `database/migrations/030_crm_forms_channels_and_webhooks.sql` supports agent binding (`lead_forms.bot_id`), draft/published status, version history, and JSON submission payloads.
- **Rollback Strategy:** Non-destructive application-level revert only (`git checkout` on the 10 modified files above and remove `app/Services/LeadCaptureService.php` and `tests/test_phase2_lead_capture_forms.php`). No database table alterations or Qdrant changes occurred.

---

## 8. Phase 2 Test & Lint Results

Verified inside Docker (`ai-chatbot-php-1`) and Windows Node host after all final edits:

### A. Syntax & Lint Checks
- `node --check D:\projects\ai-chatbot\public\widget.js`: **PASS** (exit `0`)
- `node --check D:\projects\ai-chatbot\public\dashboard\channels\js\channels.js`: **PASS** (exit `0`)
- `php -l` across `LeadCaptureService.php`, `forms/{index,save,versions,submit}.php`, `submit-lead.php`, `leads/assign/index.php`, `widget/config.php`, `tests/test_phase2_lead_capture_forms.php`: **PASS** (exit `0`, 9/9 files)

### B. `tests/test_phase2_lead_capture_forms.php` — **15/15 PASSED** (exit `0`)
1. `[PASS]` Isolated test tenants A & B (and Viewer RBAC user) authenticated
2. `[PASS]` GET `/api/forms/index.php` rejects invalid explicit `bot_id` (`422`) and returns default template for valid bot (`exists=false`)
3. `[PASS]` Draft form persists cleanly, stays hidden from widget config (`lead_form=null`), and cannot receive submissions (`404`)
4. `[PASS]` Publish v1 -> edit & publish v2 increments versions, reloads persisted config, and preserves version history
5. `[PASS]` Published form exposed in `/api/widget/config.php` without org leakage and wired in `widget.js` to `/api/forms/submit.php`
6. `[PASS]` Canonical widget submission succeeds (`200`), links conversation & stores exact lead-to-form and lead-to-bot associations
7. `[PASS]` Duplicate submission blocked (`409`) for matching token & rapid replay; stored strictly once in DB
8. `[PASS]` Invalid/missing required fields (`422 validation_errors`), malformed JSON (`400`), and duplicate field names (`422`) rejected
9. `[PASS]` Paused bot rejects form submission (`403`) and disables widget `lead_form` config
10. `[PASS]` Cross-organization form/bot operations (`GET`/`POST`/`DELETE`/versions) and forged cross-bot `form_id` submissions rejected
11. `[PASS]` Multi-agent Bot A2 form & lead attribution works; invalid/suspended/cross-org assignee rejected (`400`); valid assignee saved (`200`)
12. `[PASS]` Dashboard auth/CSRF/RBAC enforced: unauth=`401`, missing CSRF=`403`, Viewer read=`200`, Viewer save/delete=`403`
13. `[PASS]` Form deletion removes `lead_forms` row, blocks widget submission (`404`), and preserves captured CRM leads
14. `[PASS]` Legacy `/api/submit-lead.php` preserves prechat/callback capture via shared `LeadCaptureService` with duplicate token guard
15. `[PASS]` Channels overview intact across `website_widget`, `whatsapp`, `telegram`, `instagram`, `messenger`, `slack`, `email_gmail`, `email_microsoft`

---

## 9. Cross-Channel Regression & Database Integrity Results

| Suite | Result | Details |
|---|---|---|
| `tests/test_phase1_whatsapp_security.php` | **24/24 PASS** | Exit `0`, 0 FAIL |
| `tests/test_stage1_multichannel_foundation.php` | **46/46 PASS** | Exit `0`, 0 FAIL |
| `tests/test_stage1_runtime_acceptance.php` | **24/24 PASS** | Exit `0`, 0 FAIL |
| `tests/test_stage3_1_2_telegram_webhook.php` | **8/8 PASS** | Exit `0`, 0 FAIL |
| `tests/test_stage3_1_1_remediation.php` | **32/32 PASS** | Exit `0`, 0 FAIL |
| `tests/test_stage2_instagram_direct.php` | **29 PASS, 0 FAIL, 1 BLOCKED** | Exit `0`; check #2 BLOCKED on external Meta App credentials (`Invalid Client ID`) |
| `tests/test_stage3_1_facebook_messenger.php` | **30 PASS, 0 FAIL, 1 BLOCKED** | Exit `0`; check #2 BLOCKED on external Meta App credentials (`Invalid Client ID`) |
| `tests/test_omnichannel_suite.js` | **20/20 PASS (100%)** | Exit `0`, isolated temp tenant created & cleaned (`OMNI_EXIT=0`, `CLEANUP=CLEANED`) |

### Database Baseline Verification (Post-Test)
All pre-existing record counts remain untouched after every suite completed and cleaned up temporary test fixtures:
- `lead_forms = 4`
- `lead_form_versions = 8`
- `lead_form_submissions = 4`
- `leads = 41`
- `channel_integrations = 14`
- `channel_webhook_events = 36`
- `channel_jobs = 36`

Recent `ai-chatbot-php-1` container logs (`docker logs ai-chatbot-php-1 --since 15m`) showed zero fatal errors or unexpected exceptions.

---

## 10. Limitations, Blocked Items & Manual Browser QA Checklist

- **Blocked External Checks:** Live Meta OAuth & webhook checks (#2 in `test_stage2_instagram_direct.php` and `test_stage3_1_facebook_messenger.php`) remain externally **BLOCKED** until valid Meta App credentials are configured.
- **Browser UI QA Note:** While all API contracts, RBAC, dynamic `widget.js` submission logic, JS syntax, and Channels dashboard markup/handlers were verified via automated tests and static checks, interactive browser rendering (field drag/reorder UX, Version History modal layout, and embedded widget mobile/desktop viewport styling) should undergo visual browser spot-checking:
  1. Open Customer Workspace → Channels → Lead Capture Forms and switch between AI agents in `#formsAgentSelect`.
  2. Add/reorder fields, click **Save Draft**, confirm widget preview/live site does **not** render draft forms, then click **Publish**.
  3. Click **Versions** (`#btnViewFormVersions`) and verify `#formVersionsModal` opens with version history entries.
  4. Submit the dynamic form inside an embedded `widget.js` instance (desktop & mobile widths), double-click submit rapidly to confirm `409`/single-lead creation, and confirm lead + conversation attribution in Conversations/CRM.
  5. Test **Delete Form** and verify CRM leads remain intact.
