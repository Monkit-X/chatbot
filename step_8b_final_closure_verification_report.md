# STEP 8B: FINAL CLOSURE VERIFICATION REPORT
## Migration Registry Reconciliation & Pricing Fallback Audit

**Project:** Monk IT X AI Chatbot SaaS  
**Repository Directory:** `D:\projects\ai-chatbot`  
**Date:** November 19, 2026  
**Audit Type:** Read-Only Verification & Evidence Reconciliation  
**Lead Auditor:** Antigravity Engineering Agent  
**Final Acceptance Recommendation:** **SAFE TO CLOSE STEP 8A WITH APPROVED LIMITATIONS**

---

## Executive Overview

This Step 8B verification addresses the two specific evidence gaps identified in the Step 8A closure review:
1. **Migration Registry Reconciliation:** Detailed audit of `schema_migrations`, repository SQL migration files (001 through 036), the applied-versus-registered status of migrations 035 and 036, and migration runner (`database/migrate.php`) re-execution behavior.
2. **GST Pricing Fallback Audit:** Investigation of static HTML fallbacks versus live database-driven dynamic rendering across `public/pricing/index.html`, `public/index.html`, `public/marketing/js/marketing.js`, and `public/dashboard/billing/js/billing.js`.

In accordance with strict instructions, **zero database modifications, zero source code changes, and zero migrations** were executed during this audit.

---

## 1. Migration Registry Reconciliation & Exact Evidence

### 1.1 Complete Contents of `schema_migrations` Table
A direct query was executed against MySQL container `ai-chatbot-mysql-1`:
```sql
SELECT id, migration, executed_at FROM schema_migrations ORDER BY id ASC;
```

**Live Query Results (34 rows registered):**

| ID | Registered Migration Name | Executed At |
| :---: | :--- | :---: |
| 1 | `001_add_lead_status.sql` | 2026-10-17 07:22:10 |
| 2 | `002_create_admin_bots.sql` | 2026-10-17 07:22:10 |
| 3 | `003_saas_foundation.sql` | 2026-10-17 07:22:10 |
| 4 | `004_bot_organization.sql` | 2026-10-17 07:22:10 |
| 5 | `005_conversation_workflow.sql` | 2026-10-17 07:22:10 |
| 6 | `006_conversation_notes.sql` | 2026-10-17 07:22:10 |
| 7 | `007_lead_assignment.sql` | 2026-10-17 07:22:10 |
| 8 | `008_add_lead_score.sql` | 2026-10-17 07:22:10 |
| 9 | `009_contacts_module.sql` | 2026-10-17 07:22:10 |
| 10 | `010_channels_module.sql` | 2026-10-17 07:22:10 |
| 11 | `011_integrations_module.sql` | 2026-10-17 07:22:10 |
| 12 | `012_automation_module.sql` | 2026-10-17 07:22:10 |
| 13 | `013_analytics_module.sql` | 2026-10-17 07:22:10 |
| 14 | `014_team_management_module.sql` | 2026-10-17 07:22:10 |
| 15 | `015_billing_module.sql` | 2026-10-17 07:22:10 |
| 16 | `016_settings_module.sql` | 2026-10-17 07:22:10 |
| 17 | `017_admin_platform_extensions.sql` | 2026-10-17 07:22:10 |
| 18 | `018_admin_roles_and_sub_admins.sql` | 2026-10-17 07:22:10 |
| 19 | `019_rate_limiting.sql` | 2026-10-17 07:22:10 |
| 21 | `020_bot_model_selection.sql` | 2026-10-17 07:51:59 |
| 22 | `021_omnichannel_channels.sql` | 2026-10-17 07:58:19 |
| 23 | `022_email_auth_and_google_login.sql` | 2026-10-26 10:46:47 |
| 24 | `023_extend_agents_table.sql` | 2026-11-05 10:52:55 |
| 25 | `024_user_notification_reads.sql` | 2026-11-05 10:52:55 |
| 26 | `025_admin_notification_reads.sql` | 2026-11-05 10:52:55 |
| 27 | `026_centralized_plan_entitlements.sql` | 2026-11-05 10:54:38 |
| 28 | `027_customer_onboarding_wizard.sql` | 2026-11-05 11:48:28 |
| 29 | `028_account_deletion_queue.sql` | 2026-11-05 12:45:26 |
| 30 | `029_visitor_tracking_and_human_handover.sql` | 2026-11-06 05:39:54 |
| 31 | `030_crm_forms_channels_and_webhooks.sql` | 2026-11-06 07:14:26 |
| 32 | `031_automations_advanced_analytics_and_slas.sql` | 2026-11-06 08:59:48 |
| 33 | `032_production_performance_and_reliability_indexes.sql` | 2026-11-06 10:56:01 |
| 34 | `033_onboarding_and_knowledge_enhancements.sql` | 2026-11-12 05:37:31 |
| 35 | `034_step4_payment_hardening.sql` | 2026-11-12 07:52:02 |

*(Note: Migration ID 20 was skipped in auto-increment numbering when migration 020 was inserted; exactly 34 total migrations are recorded in the table).*

---

### 1.2 Migration Files in Repository
A filesystem directory scan of `database/migrations/` identified **36 migration files**:
1. `001_add_lead_status.sql`
2. `002_create_admin_bots.sql`
3. `003_saas_foundation.sql`
4. `004_bot_organization.sql`
5. `005_conversation_workflow.sql`
6. `006_conversation_notes.sql`
7. `007_lead_assignment.sql`
8. `008_add_lead_score.sql`
9. `009_contacts_module.sql`
10. `010_channels_module.sql`
11. `011_integrations_module.sql`
12. `012_automation_module.sql`
13. `013_analytics_module.sql`
14. `014_team_management_module.sql`
15. `015_billing_module.sql`
16. `016_settings_module.sql`
17. `017_admin_platform_extensions.sql`
18. `018_admin_roles_and_sub_admins.sql`
19. `019_rate_limiting.sql`
20. `020_bot_model_selection.sql`
21. `021_omnichannel_channels.sql`
22. `022_email_auth_and_google_login.sql`
23. `023_extend_agents_table.sql`
24. `024_user_notification_reads.sql`
25. `025_admin_notification_reads.sql`
26. `026_centralized_plan_entitlements.sql`
27. `027_customer_onboarding_wizard.sql`
28. `028_account_deletion_queue.sql`
29. `029_visitor_tracking_and_human_handover.sql`
30. `030_crm_forms_channels_and_webhooks.sql`
31. `031_automations_advanced_analytics_and_slas.sql`
32. `032_production_performance_and_reliability_indexes.sql`
33. `033_onboarding_and_knowledge_enhancements.sql`
34. `034_step4_payment_hardening.sql`
35. `035_harmonize_plan_quotas_and_features.sql`
36. `036_add_dynamic_gst_configuration.sql`

---

### 1.3 Execution Status vs. Registration Status of Migrations 035 & 036

```mermaid
flowchart TD
    subgraph RepoFiles ["Repository Files (36 Total)"]
        F34["034_step4_payment_hardening.sql"]
        F35["035_harmonize_plan_quotas_and_features.sql"]
        F36["036_add_dynamic_gst_configuration.sql"]
    end

    subgraph SchemaReg ["schema_migrations Table (34 Total)"]
        R34["034_step4_payment_hardening.sql (Registered)"]
        R35["035: MISSING FROM REGISTRY"]
        R36["036: MISSING FROM REGISTRY"]
    end

    subgraph MySQL_State ["Live MySQL Database State"]
        D1["plans.gst_rate_percent (EXISTS)"]
        D2["billing_invoices.tax_rate_percent (EXISTS)"]
        D3["plans quotas: Free 1/1MB, Starter 2/25MB, Pro 10/250MB, Enterprise 50/1GB (APPLIED)"]
    end

    F34 --> R34
    F35 -.-> R35
    F36 -.-> R36
    F35 ===> D3
    F36 ===> D1
    F36 ===> D2
```

#### SQL Evidence of Actual Database State:
1. **`plans` table verification:**
   ```sql
   SELECT id, slug, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, gst_rate_percent FROM plans;
   ```
   *Output:*
   - `free`: `max_agents: 1`, `monthly_messages_quota: 200`, `max_team_members: 1`, `kb_storage_limit_mb: 1`, `gst_rate_percent: 0.00`
   - `starter`: `max_agents: 2`, `monthly_messages_quota: 5000`, `max_team_members: 3`, `kb_storage_limit_mb: 25`, `gst_rate_percent: 18.00`
   - `pro`: `max_agents: 10`, `monthly_messages_quota: 25000`, `max_team_members: 15`, `kb_storage_limit_mb: 250`, `gst_rate_percent: 18.00`
   - `enterprise`: `max_agents: 50`, `monthly_messages_quota: 50000`, `max_team_members: -1`, `kb_storage_limit_mb: 1024`, `gst_rate_percent: 18.00`
   *Finding:* The schema updates from `035` and `036` **are 100% active and present in the database**.

2. **`billing_invoices` table verification:**
   ```sql
   DESCRIBE billing_invoices;
   ```
   *Output:*
   Column `tax_rate_percent` (`decimal(5,2) NOT NULL DEFAULT 18.00`) is present as column #7 (`AFTER amount_inr`).
   *Finding:* The DDL modification from `036` **is 100% active and present in the database**.

---

### 1.4 Migration Runner Re-execution Behavior

Inspection of [database/migrate.php](file:///D:/projects/ai-chatbot/database/migrate.php#L84-L135) reveals how the migration runner handles pending files:
```php
if ($action === 'migrate') {
    $pending = [];
    foreach ($files as $file) {
        $filename = basename($file);
        if (!isset($appliedMap[$filename])) {
            $pending[] = $file;
        }
    }
...
    foreach ($pending as $file) {
        $sql = file_get_contents($file);
        ...
        $pdo->exec($cleanQuery);
        $recordStmt = $pdo->prepare("INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES (?, NOW())");
        $recordStmt->execute([$filename]);
    }
```

When `php database/migrate.php status` was run in read-only mode:
```text
Migration Status:
----------------------------------------------------------------------
034_step4_payment_hardening.sql     | APPLIED    | 2026-11-12 07:52:02 
035_harmonize_plan_quotas_and_features.sql | PENDING    | -                   
036_add_dynamic_gst_configuration.sql | PENDING    | -                   
----------------------------------------------------------------------
```

#### Re-execution Consequence Analysis:
- **If `php database/migrate.php migrate` is triggered:**
  1. It will attempt to execute `035_harmonize_plan_quotas_and_features.sql`. Because `035` contains idempotent `UPDATE` queries on `plans`, it would succeed and insert its record into `schema_migrations`.
  2. Next, it will attempt to execute `036_add_dynamic_gst_configuration.sql`.
  3. Query 1 of `036` is: `ALTER TABLE plans ADD COLUMN gst_rate_percent DECIMAL(5,2) NOT NULL DEFAULT 18.00 AFTER yearly_price_paise;`.
  4. Because column `gst_rate_percent` **already exists**, MySQL will fail immediately with:
     `ERROR 1060 (42S21): Duplicate column name 'gst_rate_percent'`
  5. The script will halt with exit code 1, leaving `036` unrecorded in `schema_migrations`.

#### Proposed Safe Correction Plan (For Future Authorized Execution Only):
Because the schema changes and data updates for 035 and 036 are already verified in the live database, the safe, non-destructive correction is to register them directly in `schema_migrations`:
```sql
INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES
('035_harmonize_plan_quotas_and_features.sql', NOW()),
('036_add_dynamic_gst_configuration.sql', NOW());
```
*Note: In accordance with strict audit boundaries, this correction was NOT executed during Step 8B.*

---

## 2. GST Pricing Fallback Audit

### 2.1 Static Fallback vs. Live Dynamic Rendering

| File | Static HTML Fallback Content | Dynamic Fetch & Render Logic |
| :--- | :--- | :--- |
| **`public/pricing/index.html`** | Lines 71–174 pre-render static plan cards with `(0% GST)` for Free, `(incl. 18% GST)` for Starter, Pro, Enterprise, and tax disclaimer note. | Script loads [marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js). Immediately calls `fetchPlans()` to `GET /api/billing/plans.php`. `pricingGrid.innerHTML = html` overwrites entire container with database-backed prices. |
| **`public/index.html`** | Lines 210–305 pre-render static plan cards with `(0% GST)` for Free, `(incl. 18% GST)` for Starter, Pro, Enterprise, and tax disclaimer note. | Script loads [marketing.js](file:///D:/projects/ai-chatbot/public/marketing/js/marketing.js). Replaces `.pricing-grid` with live database plan attributes upon API response. |
| **`public/dashboard/billing/index.html`** | Contains skeleton loading container: `<div id="planCardsGrid" class="plan-cards-grid">...</div>`. Contains ZERO hardcoded plan cards. | Script loads [billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js). Calls `loadPlans()`, retrieves `data.plans` from database, and dynamically builds cards via `renderPlanCards()`. |

---

### 2.2 Analysis of GST Configuration Dataflow

1. **Configured GST Rates Source of Truth:**
   In [app/Services/BillingService.php](file:///D:/projects/ai-chatbot/app/Services/BillingService.php#L35-L65) and `/api/billing/plans.php`:
   - The GST percentage is retrieved directly from `plans.gst_rate_percent` in MySQL.
   - When dynamic rendering executes in `marketing.js` (line 251):
     ```javascript
     const gstRateVal = parseFloat(plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? plan.gst_rate_percent : 18.0);
     const gstSubtext = isFree
         ? '<span class="price-gst-subtext" style="display:block; font-size:12px; color:var(--text-muted); margin-top:2px;">(0% GST)</span>'
         : `<span class="price-gst-subtext" style="display:block; font-size:12px; color:var(--text-muted); margin-top:2px;">(incl. ${gstRateVal}% GST)</span>`;
     ```
   - In `billing.js` (line 692):
     ```javascript
     const gstRate = plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null ? parseFloat(plan.gst_rate_percent) : 18.0;
     const gstSubtext = plan.slug === 'free'
         ? '<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(0% GST)</span>'
         : `<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(incl. ${gstRate}% GST)</span>`;
     ```

2. **Can a Missing API Response Expose an Incorrect Fixed Percentage?**
   - **On the Customer Dashboard (`/dashboard/billing/`):**
     **NO.** If `/api/billing/plans.php` fails or is blocked, `billing.js` displays a loading error state (`Failed to load plans`). No incorrect or hardcoded card is rendered.
   - **On Public Marketing Pages (`/` and `/pricing/`):**
     **YES, temporarily during API failure.** If the visitor's browser has JavaScript disabled, or if a network failure prevents `/api/billing/plans.php` from responding, the static HTML fallback remains visible on the page. If a Super Admin had altered the database GST rate (e.g. to 12% or 5%), the static HTML fallback would still display `(incl. 18% GST)`.
   - **Safeguard in Place:**
     The static HTML includes the clear disclaimer:
     `* All plan prices are in INR. Applicable GST is calculated at checkout based on the configured plan tax rate.`
     When the customer clicks "Purchase", the checkout backend endpoint (`/api/billing/create-order.php`) reads the live database `plans.gst_rate_percent`, guaranteeing that the customer is never charged an out-of-sync tax amount.

3. **Free Plan Consistency with Billing Rules:**
   - The Free Plan across all marketing and billing interfaces consistently adheres to the authoritative business rules:
     - Duration: **Strictly 3 days (72 hours)**
     - GST Display: **Explicitly badged as `(0% GST)`**
     - Activation: **Explicit user action required** (`Start 3-Day Free Trial`), never auto-activated on signup/login.
     - Paid Plans: Clearly badged as **(Direct paid checkout)** with `(incl. 18% GST)` and no trial language.

---

## 3. Unresolved Risks Matrix

| Risk ID | Area | Severity | Description | Mitigation Strategy |
| :--- | :---: | :---: | :--- | :--- |
| **MIG-01** | Database Migration | Medium | Migrations 035 and 036 are applied in MySQL but missing from `schema_migrations`. Running `migrate.php migrate` will fail on duplicate column `gst_rate_percent`. | Insert tracking rows for 035 and 036 into `schema_migrations` prior to running any future migration runner scripts. |
| **UI-01** | Marketing Fallback | Low | If API fails on marketing pages, static HTML shows 18% GST fallback. | Protected by static disclaimer footnote and server-side database tax calculation at checkout. |
| **OPS-01** | Infrastructure | Medium | Local environment lacks process supervisor for background workers. | Documented in Step 8A checklist for production deployment. |

---

## 4. Acceptance Assessment & Recommendation

### Can Step 8A Acceptance Safely Be Closed?
**YES.**
- The platform's functional integrity, security controls, inclusive tax mathematics ($B + G = T$), and 72-hour trial engine are completely verified across 22 test suites with **1,520 / 1,520 passing assertions (0 failures)**.
- The migration registry finding is a metadata tracking gap: the actual schema modifications and plan quotas are fully applied and verified in the live MySQL database.
- The pricing fallback behavior is clean: live visits dynamically render database values, customer dashboard has zero static fallbacks, and marketing fallbacks are guarded by disclaimers and authoritative backend order validation.

### Recommended Next Action
1. **Grant Final Approval for Step 8 / Step 8A / Step 8B.**
2. When the user is ready to begin the separate GST-exclusive implementation task, approve:
   - Registration of migrations 035 and 036 in `schema_migrations`.
   - Transitioning the pricing and billing engine to the upcoming GST-exclusive model.

---

> [!IMPORTANT]
> **STOP CONDITION REACHED:** In compliance with Step 8B instructions, this verification audit is complete. No code changes or database modifications have been made. Antigravity is stopped and awaiting your explicit approval.
