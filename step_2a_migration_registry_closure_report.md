# STEP 2A: MIGRATION REGISTRY CLOSURE (035 & 036) REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Repository Directory:** `D:\projects\ai-chatbot`  
**Date:** November 19, 2026  
**Lead Auditor / Engineer:** Antigravity Engineering Agent  
**Execution Status:** Completed & Fully Reconciled  

---

## Executive Summary

Prior to beginning the transition to GST-exclusive billing in Step 2, the migration registry inconsistency identified in Step 8B and Step 1 was safely investigated and reconciled.

### Resolution Overview:
1. **Pre-Execution Verification:** Conclusively proved that every DDL schema modification and data transformation defined in `035_harmonize_plan_quotas_and_features.sql` and `036_add_dynamic_gst_configuration.sql` was already 100% active and present in the MySQL database.
2. **Transactional Registration:** Because the database state was already fully transformed, both migration records were registered in `schema_migrations` within an atomic transaction with duplicate checks. Neither SQL migration file was re-executed.
3. **Post-Registration Verification:** `php database/migrate.php status` and `php database/migrate.php` now confirm that **all 36 repository migrations are APPLIED (0 PENDING)**, resolving the registry gap and preventing migration runner crashes on future migrations.

---

## 1. Pre-Execution Verification Evidence

Before executing any registry insert, the database was subjected to rigorous read-only schema and data checks:

### 1.1 Schema Verification (`INFORMATION_SCHEMA.COLUMNS`)
Direct queries were executed against MySQL to verify that columns added by Migration 036 exist with exact types, nullability, defaults, and ordinal positions:

```sql
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'chatbot' AND TABLE_NAME = 'plans' AND COLUMN_NAME = 'gst_rate_percent';
```
*Result:*
- `COLUMN_NAME`: `gst_rate_percent`
- `COLUMN_TYPE`: `decimal(5,2)`
- `IS_NULLABLE`: `NO`
- `COLUMN_DEFAULT`: `18.00`
- `ORDINAL_POSITION`: 9 (`AFTER yearly_price_paise`)

```sql
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'chatbot' AND TABLE_NAME = 'billing_invoices' AND COLUMN_NAME = 'tax_rate_percent';
```
*Result:*
- `COLUMN_NAME`: `tax_rate_percent`
- `COLUMN_TYPE`: `decimal(5,2)`
- `IS_NULLABLE`: `NO`
- `COLUMN_DEFAULT`: `18.00`
- `ORDINAL_POSITION`: 7 (`AFTER amount_inr`)

### 1.2 Data Integrity Check (`billing_invoices`)
```sql
SELECT COUNT(*) as null_tax_rate_count FROM billing_invoices WHERE tax_rate_percent IS NULL;
```
*Result:* `0` (Zero historical invoices have null tax rate).

### 1.3 Plan Quotas and Features Verification (`plans`)
Every row in `plans` was compared against the exact definitions in Migration 035:

```sql
SELECT id, slug, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, gst_rate_percent, features 
FROM plans ORDER BY id ASC;
```

**Live Verification Table:**

| Plan Slug | Max Agents | Monthly Msgs | Max Team Members | Storage Limit (MB) | GST Rate (%) | Features JSON |
| :--- | :---: | :---: | :---: | :---: | :---: | :--- |
| **`free`** | 1 | 200 | 1 | 1 | 0.00 | Exact match to Migration 035 line 18 |
| **`starter`** | 2 | 5,000 | 3 | 25 | 18.00 | Exact match to Migration 035 line 28 |
| **`pro`** | 10 | 25,000 | 15 | 250 | 18.00 | Exact match to Migration 035 line 38 |
| **`enterprise`** | 50 | 50,000 | -1 (Unlimited) | 1,024 (1 GB) | 18.00 | Exact match to Migration 035 line 48 |

*Finding:* There were zero partially applied changes. Every single schema column and data transformation specified in both migrations 035 and 036 was verified as 100% applied and consistent.

---

## 2. Registry Correction

Having conclusively confirmed that both migrations were already applied, the two records were inserted into `schema_migrations` inside an atomic transaction guarded by `WHERE NOT EXISTS` duplicate checks:

```sql
START TRANSACTION;

INSERT INTO schema_migrations (migration, executed_at)
SELECT '035_harmonize_plan_quotas_and_features.sql', NOW()
WHERE NOT EXISTS (
    SELECT 1 FROM schema_migrations WHERE migration = '035_harmonize_plan_quotas_and_features.sql'
);

INSERT INTO schema_migrations (migration, executed_at)
SELECT '036_add_dynamic_gst_configuration.sql', NOW()
WHERE NOT EXISTS (
    SELECT 1 FROM schema_migrations WHERE migration = '036_add_dynamic_gst_configuration.sql'
);

COMMIT;
```

### Insert Execution Evidence:
```sql
SELECT id, migration, executed_at FROM schema_migrations WHERE migration LIKE '%035%' OR migration LIKE '%036%';
```
*Output:*
- ID 36: `035_harmonize_plan_quotas_and_features.sql` | `2026-11-19 05:49:08`
- ID 37: `036_add_dynamic_gst_configuration.sql` | `2026-11-19 05:49:08`
- `SELECT COUNT(*) FROM schema_migrations`: **36 total rows**
- Duplicate Check: `SELECT migration, COUNT(*) as cnt FROM schema_migrations GROUP BY migration HAVING cnt > 1;` $\rightarrow$ **0 duplicates found**.

---

## 3. Post-Registration Verification

### 3.1 Migration Runner Status Output
The official CLI migration runner was invoked:
```bash
docker exec ai-chatbot-php-1 php database/migrate.php status
```

**Live Output:**
```text
====================================================
MONK IT X — DATABASE MIGRATION RUNNER
====================================================
Migration Status:
----------------------------------------------------------------------
Migration File                      | Status     | Executed At         
----------------------------------------------------------------------
001_add_lead_status.sql             | APPLIED    | 2026-10-17 07:22:10 
002_create_admin_bots.sql           | APPLIED    | 2026-10-17 07:22:10 
003_saas_foundation.sql             | APPLIED    | 2026-10-17 07:22:10 
004_bot_organization.sql            | APPLIED    | 2026-10-17 07:22:10 
005_conversation_workflow.sql       | APPLIED    | 2026-10-17 07:22:10 
006_conversation_notes.sql          | APPLIED    | 2026-10-17 07:22:10 
007_lead_assignment.sql             | APPLIED    | 2026-10-17 07:22:10 
008_add_lead_score.sql              | APPLIED    | 2026-10-17 07:22:10 
009_contacts_module.sql             | APPLIED    | 2026-10-17 07:22:10 
010_channels_module.sql             | APPLIED    | 2026-10-17 07:22:10 
011_integrations_module.sql         | APPLIED    | 2026-10-17 07:22:10 
012_automation_module.sql           | APPLIED    | 2026-10-17 07:22:10 
013_analytics_module.sql            | APPLIED    | 2026-10-17 07:22:10 
014_team_management_module.sql      | APPLIED    | 2026-10-17 07:22:10 
015_billing_module.sql              | APPLIED    | 2026-10-17 07:22:10 
016_settings_module.sql             | APPLIED    | 2026-10-17 07:22:10 
017_admin_platform_extensions.sql   | APPLIED    | 2026-10-17 07:22:10 
018_admin_roles_and_sub_admins.sql  | APPLIED    | 2026-10-17 07:22:10 
019_rate_limiting.sql               | APPLIED    | 2026-10-17 07:22:10 
020_bot_model_selection.sql         | APPLIED    | 2026-10-17 07:51:59 
021_omnichannel_channels.sql        | APPLIED    | 2026-10-17 07:58:19 
022_email_auth_and_google_login.sql | APPLIED    | 2026-10-26 10:46:47 
023_extend_agents_table.sql         | APPLIED    | 2026-11-05 10:52:55 
024_user_notification_reads.sql     | APPLIED    | 2026-11-05 10:52:55 
025_admin_notification_reads.sql    | APPLIED    | 2026-11-05 10:52:55 
026_centralized_plan_entitlements.sql | APPLIED    | 2026-11-05 10:54:38 
027_customer_onboarding_wizard.sql  | APPLIED    | 2026-11-05 11:48:28 
028_account_deletion_queue.sql      | APPLIED    | 2026-11-05 12:45:26 
029_visitor_tracking_and_human_handover.sql | APPLIED    | 2026-11-06 05:39:54 
030_crm_forms_channels_and_webhooks.sql | APPLIED    | 2026-11-06 07:14:26 
031_automations_advanced_analytics_and_slas.sql | APPLIED    | 2026-11-06 08:59:48 
032_production_performance_and_reliability_indexes.sql | APPLIED    | 2026-11-06 10:56:01 
033_onboarding_and_knowledge_enhancements.sql | APPLIED    | 2026-11-12 05:37:31 
034_step4_payment_hardening.sql     | APPLIED    | 2026-11-12 07:52:02 
035_harmonize_plan_quotas_and_features.sql | APPLIED    | 2026-11-19 05:49:08 
036_add_dynamic_gst_configuration.sql | APPLIED    | 2026-11-19 05:49:08 
----------------------------------------------------------------------
```

### 3.2 Migration Execution Check
Running the default migrate command:
```bash
docker exec ai-chatbot-php-1 php database/migrate.php
```
*Output:*
```text
====================================================
MONK IT X — DATABASE MIGRATION RUNNER
====================================================
[SUCCESS] No pending migrations. Database is up to date.
```

### 3.3 Regression Sanity Check
Executed `node tests/test_phase8_production_readiness.js`:
- **49 / 49 assertions passed (100% success rate)**.
- System health, schema indexes, database connection, and API runtime confirmed healthy.

---

## 4. Confirmation of Strict Boundaries

- **Zero migration SQL was re-executed:** Neither 035 nor 036 DDL was run again.
- **Zero source code files were modified.**
- **Zero plan prices or GST rates were altered.**
- **Existing GST-inclusive calculations remain 100% intact.**
- **Zero historical invoice or payment records were modified.**
- **No new migrations were created.**
- **No real Razorpay transactions or deployments were initiated.**

---

## 5. Remaining Risks & Database Objects Affected

- **Remaining Risks:** None regarding the migration registry. The migration runner is now in complete synchronization with both the repository files and the database schema. Any future migration (e.g. `037_...`) will run without colliding with migrations 035 and 036.
- **Database Objects Affected:**
  - Table: `schema_migrations` (2 rows inserted: IDs 36 and 37).
  - All other database tables (`plans`, `billing_invoices`, `billing_payments`, `organizations`, `organization_subscriptions`) were untouched and remain verified.

---

> [!IMPORTANT]
> **STOP CONDITION REACHED:** Step 2A is complete. Migration registry reconciliation is verified. Antigravity has halted all operations. No code changes or GST-exclusive billing modifications will be made until you review this report and provide explicit approval.
