# PHASE 5 – STAGE 5.1: SCHEDULED DELETION SIDE-EFFECT AUDIT

**Project:** Monk IT X AI Chatbot SaaS  
**Workspace:** `D:\projects\ai-chatbot`  
**Audit Mode:** Strictly Read-Only Investigation (zero modifications to code, tests, `.env`, containers, or database records)

---

## Classification

**`NO DATA DELETION – VERIFIED`** *(with respect to real customer and application data)*

Zero real customer, tenant, or pre-existing application data was deleted during Stage 5.1 regression testing. Audit row `audit_logs.id = 4727` (`scheduled_deletion_purged`) records the **intentional, whitelist-scoped purge of a single synthetic test organization** (`organization_id = 2265`, `entity_name = "S3 due Org a6ec65ef"`, 1 synthetic bot, 1 synthetic user) created moments earlier by Group E (`E2`) of [test_phase4_scheduler_recovery.php](file:///D:/projects/ai-chatbot/tests/test_phase4_scheduler_recovery.php#L485-L537).

---

## 1. Exact Audit Event Details

Read-only inspection of `audit_logs` row `id = 4727`:

- **Row ID:** `4727`
- **Action:** `scheduled_deletion_purged`
- **Resource Type / ID:** `organization` / `2265`
- **Organization ID / User ID Columns:** `NULL` / `NULL` (set explicitly by `AdminLifecycleService::purgeDueDeletions()` at line `574`)
- **Timestamp (`created_at`):** `2026-12-18 12:12:03` (UTC) — exact execution timestamp of Stage 5.1 regression run `docker exec ... php tests/test_phase4_scheduler_recovery.php`
- **Non-Sensitive Metadata Summary:**
  - `queue_id`: `103`
  - `entity_name`: `"S3 due Org a6ec65ef"`
  - `summary`: `bots_purged = 1`, `users_purged = 1`, `files_removed = 0`, `r2_assets_deleted = 0`, `financial_records_preserved = false`, `org_row_deleted = true`
- **Prior Identical Test-Generated Audit Rows:** IDs `4575` (`2026-12-17 10:02:56`, org `2102`), `4612` (`2026-12-17 12:02:23`, org `2145`), and `4689` (`2026-12-18 07:30:27`, org `2227`) correspond directly to earlier Stage 3 / Stage 4 / Stage 5 runs of `tests/test_phase4_scheduler_recovery.php`.
- **Operation Type:** **Actual transactional permanent purge** executed against ephemeral test fixture queue row `#103` / org `2265`.

---

## 2. Scheduled Deletion Execution Path

1. **Test Trigger Path (responsible for row `4727`):**
   - `tests/test_phase4_scheduler_recovery.php` (`E2`, [L518-L522](file:///D:/projects/ai-chatbot/tests/test_phase4_scheduler_recovery.php#L518-L522)) sets `ChannelMaintenanceService::setDeletionQueueIdScope([$dueQueueId, $futureQueueId])` and calls `ChannelMaintenanceService::runDueTasks($pdo, true, ...)`.
   - `ChannelMaintenanceService::executeScheduledDeletionPurge($pdo, $onlyQueueIds)` ([ChannelMaintenanceService.php:440-466](file:///D:/projects/ai-chatbot/app/Services/Channels/ChannelMaintenanceService.php#L440-L466)) checks `$onlyQueueIds === null && !$isProduction && !$autoPurgeEnabled`; because `$onlyQueueIds` is an explicit non-null whitelist array of the two test fixture IDs, it delegates to `AdminLifecycleService::purgeDueDeletions($pdo, 50, null, $onlyQueueIds)`.
   - `AdminLifecycleService::purgeDueDeletions()` ([AdminLifecycleService.php:524-594](file:///D:/projects/ai-chatbot/app/Services/AdminLifecycleService.php#L524-L594)) runs `SELECT * FROM scheduled_deletion_queue WHERE status = "queued" AND purge_after <= UTC_TIMESTAMP() AND id IN (?, ?)`, wraps each eligible item in `$pdo->beginTransaction()` / `$pdo->commit()`, executes permanent entity deletion, updates `scheduled_deletion_queue.status = 'purged'`, and writes `audit_logs` (`organization_id = NULL`, action = `scheduled_deletion_purged`).
2. **Normal Background Scheduler Path (live daemon):**
   - `scripts/channel_worker.php` invokes `ChannelMaintenanceService::runDueTasks($pdo, true)` with `$onlyQueueIds = null`.
   - In `APP_ENV=local` without `SCHEDULED_DELETION_AUTOPURGE=true`, [ChannelMaintenanceService.php:451-464](file:///D:/projects/ai-chatbot/app/Services/Channels/ChannelMaintenanceService.php#L451-L464) **refuses auto-purge** and records `last_status = "skipped_safety_guard"`.
   - Verified in live `system_settings` (`runtime.channel_scheduler.task.scheduled_deletion_purge`, updated `2026-12-18 12:12:11`, telemetry run `2026-12-18T12:05:15Z`): `"last_status":"skipped_safety_guard"`, `"last_error":"Auto-purge skipped in APP_ENV=local without SCHEDULED_DELETION_AUTOPURGE=true (87 due item(s) preserved)."`, `"purged_count":0`, `"due_count":87`, `"safety_skipped":true`.
3. **Standalone Cron Script:** [scripts/purge_scheduled_deletions.php](file:///D:/projects/ai-chatbot/scripts/purge_scheduled_deletions.php) invokes `AdminLifecycleService::purgeDueDeletions()` only when explicitly run from CLI cron; it is not run by Stage 5.1 tests or the `channel-worker` container.

---

## 3. Potentially Affected Tables & Qualification Criteria

- **Qualification (`AdminLifecycleService::purgeDueDeletions`):** Rows in `scheduled_deletion_queue` with `status = "queued"` and `purge_after <= UTC_TIMESTAMP()` (48–72 hour retention window), filtered by `id IN ($onlyQueueIds)` when scoped.
- **Transactional Scope:** **Per-item database transaction** (`$pdo->beginTransaction()` / `commit()` / `rollBack()`), performing **permanent `DELETE` operations** (plus Qdrant vector deletion, local document/export file unlinks, and R2 asset deletion when configured; falling back to `users.status = "deleted"` anonymization on FK constraints via savepoint, and preserving `organizations` + `organization_subscriptions` if `billing_invoices` or `billing_payments` exist):
  - `permanentlyPurgeAgent()`: Qdrant `deleteByBot()`, local `documents.file_path` files, `usage_logs`, `error_logs`, `bots`.
  - `permanentlyPurgeUser()`: `email_verifications`, `user_sessions`, `login_history`, `user_notification_reads`, `user_notification_preferences`, `organization_member_bot_assignments`, `organization_members`, `users` (or soft anonymization via `SAVEPOINT sp_purge_user`).
  - `permanentlyPurgeOrganization()`: all org bots via `permanentlyPurgeAgent()`, active `runtime_assets` R2 objects, `runtime_themes`, `runtime_assets`, local `storage/exports/{orgId}` files, `channel_jobs`, `channel_oauth_states`, `channel_webhook_events`, `channel_integrations`, `webhooks`, `automation_rules`, `contacts`, `tenant_api_tokens`, `organization_invitations`, `organization_member_bot_assignments`, `user_notification_preferences`, `user_notification_reads`, `data_export_requests`, `organization_settings`, `user_sessions`, `organization_members`, `organization_onboarding`, unshared member users via `permanentlyPurgeUser()`, and (if no billing invoices/payments) `organization_subscriptions` and `organizations`.

---

## 4. Database Impact Evidence

Direct read-only queries against MySQL confirm zero real customer data loss:

1. **Test Entity Identification:** `audit_logs.id = 4727` explicitly records `entity_name: "S3 due Org a6ec65ef"`, `organization_id: 2265` — a synthetic random-suffix organization created inside `test_phase4_scheduler_recovery.php` (`S3 due Org {$suffix}`).
2. **Real Organization ID Range vs. Test Range:** Current `MAX(id)` in `organizations` is `2050`. All historical `scheduled_deletion_purged` events (`2102`, `2145`, `2227`, `2265`) lie strictly in the higher auto-increment range generated during ephemeral PHP test runs. `organizations WHERE id = 2265` count is `0` as expected after test cleanup.
3. **Pre-Existing Queue Backlog 100% Preserved:** `SELECT status, COUNT(*) FROM scheduled_deletion_queue GROUP BY status` shows **exact `87` rows in `queued` status**, matching the `due_count = 87` preserved count reported by `runtime.channel_scheduler.task.scheduled_deletion_purge` at `12:05:15Z`, and zero rows in `scheduled_deletion_queue` have `purged_at >= '2026-12-18 11:00:00'` or `queued_at >= '2026-12-18 11:00:00'`.
4. **Customer/Domain Counts Preserved:** All core customer/application tables (`organizations=635`, `users=670`, `bots=439`, `contacts=40`, `conversations=94`, `messages=920`, `leads=41`, `support_tickets=20`, `organization_slas=14`, `sla_breaches=177`) match their pre-Stage 5.1 baseline exactly.

---

## 5. Test Isolation Assessment

- **Environment & Safety Gate:** Container runs under `APP_ENV=local` without `SCHEDULED_DELETION_AUTOPURGE=true`. Check `E1` in `test_phase4_scheduler_recovery.php:475-483` specifically verifies that calling `ChannelMaintenanceService::runDueTasks($pdo, true)` without a whitelist triggers `skipped_safety_guard` and leaves all `87` pre-existing queued rows untouched.
- **Explicit Whitelist Scope (`E2`):** `ChannelMaintenanceService::setDeletionQueueIdScope([$dueQueueId, $futureQueueId])` enforces an in-memory static whitelist constraining `SELECT ... FROM scheduled_deletion_queue` strictly to `id IN ($dueQueueId, $futureQueueId)`. Neither `S3 future Org a6ec65ef` (`purge_after = +48h`) nor `S3 unrelated Org a6ec65ef` nor any of the `87` backlog items could qualify.
- **Concurrent Worker Interaction:** Even with `ai-chatbot-channel-worker-1` live, the daemon calls `runDueTasks($pdo, true)` with `$onlyQueueIds = null`, so `executeScheduledDeletionPurge` exits immediately via the non-production safety guard without touching any row.
- **Teardown Reason for Audit Retention:** `test_phase4_scheduler_recovery.php`'s `finally` block ([L609-L625](file:///D:/projects/ai-chatbot/tests/test_phase4_scheduler_recovery.php#L609-L625)) deletes `audit_logs WHERE organization_id = ?`, which does not match `audit_logs.id = 4727` because `purgeDueDeletions()` writes `organization_id = NULL` on `scheduled_deletion_purged` entries (so the audit record survives organization deletion as an immutable lifecycle log).

---

## 6. Remaining Uncertainty

None affecting customer data integrity. The only synthetic mutations remaining from the Stage 5.1 regression run are the **10 immutable `audit_logs` entries** (`id 4718`–`4726` `auth.login`, plus `id 4727` `scheduled_deletion_purged` referencing ephemeral test org `2265`), all created with `organization_id = NULL` by regression tests and harmless to customer tenants.

---

## 7. Final Conclusion

**`NO DATA DELETION – VERIFIED`**

Audit record `4727` (`scheduled_deletion_purged`, `2026-12-18 12:12:03 UTC`) was generated solely by the isolated fixture cleanup/verification step (`E2`) of `tests/test_phase4_scheduler_recovery.php` purging synthetic org `2265` (`"S3 due Org a6ec65ef"`). All 87 pre-existing queued items and all real customer/application records remain completely intact.
