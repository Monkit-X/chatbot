# Phase 4 Stage 4 — Final Acceptance Verification Audit (Read-Only)

**Project:** `D:\projects\ai-chatbot`  
**Audit Type:** Strictly Read-Only Verification (No code, test, Docker, `.env`, or database modifications)  
**Verification Date:** `2026-12-17` (UTC)

---

## 1. Check 1 — `system_settings` Database Count Discrepancy (`60` vs `59`)

### Summary Finding (Confirmed Fact)
No pre-existing platform setting or scheduler state was accidentally deleted. The `60` vs `59` difference was caused solely by **whether the `channel-worker` container was running or stopped when `COUNT(*) FROM system_settings` ran**, toggling the single active worker heartbeat row (`runtime.channel_worker.heartbeat`).

### Exact Evidence Observed
Live read-only MySQL inspection (`docker exec ai-chatbot-mysql-1 ... SELECT COUNT(*) FROM system_settings` while `ai-chatbot-channel-worker-1` is running):
- **Total rows right now:** **`60`**
- **Breakdown of all 60 rows:**
  1. **55 pre-existing platform settings** (baseline unchanged across Stage 2, Stage 3, and Stage 4, e.g. `id=1600 platform_favicon`, `id=1599 company_logo`, `id=146 smtp_password`, `id=145 razorpay_key_secret`, `id=94 debug_log_level`, etc.).
  2. **4 Stage 3 persistent scheduler telemetry keys** (`group_name = 'runtime'`):
     - `runtime.channel_scheduler.task.recovery_sweep` (`id=4017`)
     - `runtime.channel_scheduler.task.gmail_maintenance` (`id=4018`)
     - `runtime.channel_scheduler.task.microsoft_maintenance` (`id=4019`)
     - `runtime.channel_scheduler.task.scheduled_deletion_purge` (`id=4042`)
  3. **1 Stage 2 transient daemon heartbeat key** (`group_name = 'runtime'`):
     - `runtime.channel_worker.heartbeat` (`id=4077`, written while `channel-worker` is running and deleted cleanly on graceful `SIGTERM` shutdown by `ChannelQueueService::clearWorkerHeartbeat(null, $workerId)`).
- **Stage 4 OAuth & Renewal Cooldown Keys Present at Rest:** **`0`** (all dynamic keys `runtime.oauth_refresh_state.<provider>.<integration_id>` and `runtime.email_renewal_state.<provider>.<mailbox_id>` were cleaned up or never persisted for live integrations since `channel_email_mailboxes = 0`).

### Exact Timeline of the Count (`60` in Stage 3 vs `59` in Stage 4)
1. **Stage 3 snapshot (`task-36586`):** `SELECT COUNT(*) FROM system_settings` executed **after** `docker compose start channel-worker` + 16s warmup, when `runtime.channel_worker.heartbeat` existed -> `55 + 4 + 1 = 60`.
2. **Stage 4 snapshot (`task-36681`):** `SELECT COUNT(*) FROM system_settings` executed **after** `docker compose stop channel-worker` (`StopStatus=exited ExitCode=0`) and **before** `docker compose start channel-worker`. On `SIGTERM`, `scripts/channel_worker.php` executed `ChannelQueueService::clearWorkerHeartbeat(null, $workerId)`, deleting `runtime.channel_worker.heartbeat` -> `55 + 4 + 0 = 59`.
3. **Current live post-restart state:** After `channel-worker` restarted, `runtime.channel_worker.heartbeat` (`id=4077`) was re-inserted -> `55 + 4 + 1 = 60`.

### Test Cleanup Audit (`DELETE FROM system_settings`)
Inspected all `DELETE FROM system_settings` references across `app/`, `scripts/`, `public/`, and `tests/`:
- Stage 4 test cleanup (`tests/test_phase4_oauth_renewal_hardening.php`, lines 349, 416, 461, 474, 551, 574, 623) ONLY deletes the exact 8 dynamic runtime keys generated for temporary test `$gmIntA1/$gmIntA2/$msIntA1/$msIntA2` and `$gmMbA1/$gmMbA2/$msMbA1/$msMbA2` IDs via `EmailOAuthRenewalPolicy::deleteRuntimeState()` / `clearStatesForIntegration()`.
- No wildcard (`LIKE`) or unparameterized `DELETE` queries exist against `system_settings`.

**Check 1 Conclusion:** Count change (`60 -> 59 -> 60`) is **100% expected worker heartbeat lifecycle behavior**; zero baseline settings were lost.

---

## 2. Check 2 — Cooldown Cleanup Ownership & Tenant Isolation

### Database Primary Keys & Tenant Uniqueness (`SHOW CREATE TABLE`)
- **`channel_integrations`**:
  - `id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY` (globally unique across all tenants; `fk_channel_org` binds each row to one `organization_id`, and `UNIQUE KEY uq_ci_org_bot_channel (organization_id, bot_id, channel_type)` scopes each tenant/bot channel).
- **`channel_email_mailboxes`**:
  - `id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY` (globally unique across all tenants), `UNIQUE KEY uq_cem_integration (channel_integration_id)`, `UNIQUE KEY uq_cem_provider_uid (provider, provider_user_id)`.
- **`system_settings`**:
  - `UNIQUE KEY setting_key (setting_key)`. No `organization_id` column; isolation relies on strict caller ownership verification plus globally unique PKs (`integration_id`, `mailbox_id`) and provider namespacing in `setting_key`.

### Exact Deletion SQL & Key Builders (`EmailOAuthRenewalPolicy.php`)
- `oauthStateSettingKey(string $provider, int $integrationId)`:
  - Builds `'runtime.oauth_refresh_state.' . ($provider === 'microsoft' ? 'microsoft' : 'gmail') . '.' . max(0, $integrationId)`.
- `renewalStateSettingKey(string $provider, int $mailboxId)`:
  - Builds `'runtime.email_renewal_state.' . ($provider === 'microsoft' ? 'microsoft' : 'gmail') . '.' . max(0, $mailboxId)`.
- `deleteRuntimeState(PDO $pdo, string $settingKey)`:
  - Executes parameterized exact-match SQL:
    ```sql
    DELETE FROM system_settings WHERE setting_key = ?
    ```
  - **Safety properties:**
    - Cannot match `runtime.channel_worker.heartbeat`, `runtime.channel_scheduler.task.*`, or any unrelated setting because `?` is bound to an exact scalar `runtime.oauth_refresh_state.*` or `runtime.email_renewal_state.*` key.
    - When the cooldown key does not exist, `DELETE ... WHERE setting_key = ?` deletes `0` rows with no fallback or wildcard behavior.
- `clearStatesForIntegration(PDO $pdo, string $provider, int $integrationId, ?int $mailboxId = null)`:
  - Guards `$integrationId > 0` before calling `deleteRuntimeState(..., oauthStateSettingKey($provider, $integrationId))`.
  - Guards `$mailboxId !== null && $mailboxId > 0` before calling `deleteRuntimeState(..., renewalStateSettingKey($provider, $mailboxId))`.

### Trace of Every Production Cooldown Cleanup Path

| # | Action / File | Line | Key Deleted | Ownership & Authorization Verified Prior to Cleanup | Tenant / Mailbox Isolation Assessment |
|---|---|---:|---|---|---|
| 1 | **Google OAuth refresh success** (`GoogleEmailOAuthService::persistRefreshedCredentials`) | 607 | `runtime.oauth_refresh_state.gmail.<integrationId>` | Caller `refreshAccessToken()` validates `$integrationId > 0 && $orgId > 0`, re-fetches via `ChannelIntegrationService::findForOrganization($pdo, $orgId, 'email_gmail', null, $integrationId)`, and `persistRefreshedCredentials()` executes `UPDATE ... WHERE id = ? AND organization_id = ?`. | Removes ONLY that Google integration's OAuth cooldown; leaves Gmail renewal cooldown, Microsoft cooldowns, and other tenants untouched. |
| 2 | **Microsoft OAuth refresh success** (`MicrosoftEmailOAuthService::persistRefreshedCredentials`) | 690 | `runtime.oauth_refresh_state.microsoft.<integrationId>` | Caller `refreshAccessToken()` re-fetches via `ChannelIntegrationService::findForOrganization($pdo, $orgId, 'email_microsoft', null, $integrationId)` and `persistRefreshedCredentials()` executes `UPDATE ... WHERE id = ? AND organization_id = ?`. | Removes ONLY that Microsoft integration's OAuth cooldown; leaves Microsoft renewal cooldown, Gmail cooldowns, and other tenants untouched. |
| 3 | **Gmail watch renewal success** (`GmailAdapter::renewPushSubscription`) | 667 | `runtime.email_renewal_state.gmail.<mailboxId>` | Rejects cross-tenant mismatch (`$intOrgId !== $mbOrgId`) at method entry; acquires mailbox-scoped lock; updates only `$mailboxId` after 2xx valid future `expiration`. | Removes ONLY that Gmail mailbox's renewal cooldown (`$mailboxId > 0`). |
| 4 | **Microsoft Graph renewal success** (`MicrosoftEmailAdapter::renewPushSubscription`) | 632, 677 | `runtime.email_renewal_state.microsoft.<mailboxId>` | Rejects cross-tenant mismatch (`$intOrgId !== $mbOrgId`) at method entry; acquires mailbox-scoped lock; updates only `$mailboxId` after 2xx valid future `expirationDateTime`. | Removes ONLY that Microsoft mailbox's renewal cooldown (`$mailboxId > 0`). |
| 5 | **Gmail disconnect** (`public/api/channels/email/gmail/status.php` `DELETE`) | 131 | `runtime.oauth_refresh_state.gmail.<integrationId>` + `runtime.email_renewal_state.gmail.<mailboxId>` | Enforces `SaaSAuth::requireLogin()`, `requireOperationalSubscription()`, `requirePermission('channels.manage')`, and `requireCsrfToken()`. Resolves `$integration` via `findForOrganization($pdo, $organizationId, 'email_gmail')`, resolves `$mailbox` via `findByIntegration($pdo, $organizationId, $integrationId)`, deletes DB rows `WHERE ... AND organization_id = ?`, then calls `clearStatesForIntegration()`. | Strictly scoped to authenticated user's `$organizationId` integration & mailbox PKs; cannot touch any other tenant, mailbox, or provider. |
| 6 | **Microsoft disconnect** (`public/api/channels/email/microsoft/status.php` `DELETE`) | 138 | `runtime.oauth_refresh_state.microsoft.<integrationId>` + `runtime.email_renewal_state.microsoft.<mailboxId>` | Enforces `SaaSAuth::requireLogin()`, `requireOperationalSubscription()`, `requirePermission('channels.manage')`, and `requireCsrfToken()`. Resolves `$integration` & `$mailbox` scoped to `$organizationId`, deletes DB rows `WHERE ... AND organization_id = ?`, then calls `clearStatesForIntegration()`. | Strictly scoped to authenticated user's `$organizationId` integration & mailbox PKs; cannot touch Gmail, other tenants, or other mailboxes. |
| 7 | **Gmail / Microsoft OAuth connect or reconnect** (`ChannelEmailMailboxService::upsertMailbox`, called from `oauth_callback.php`) | 97, 133 | `runtime.oauth_refresh_state.<provider>.<channelIntegrationId>` + `runtime.email_renewal_state.<provider>.<mailboxId>` | Enforces cross-tenant uniqueness BEFORE upsert (`SELECT ... WHERE provider = ? AND provider_user_id = ? AND organization_id != ? AND status = "active"` throws exception). Existing-row updates scope `WHERE id = ? AND organization_id = ?`. Invoked after `OAuthStateService::consumeState()` tenant-bound state verification in `oauth_callback.php`. | Clears cooldowns only for the verified tenant's integration/mailbox (`$provider` + PK pair); rejects cross-tenant mailbox hijack before reaching cleanup. |

### Observed Non-Blocking Design Notes / Minor Residual Risks
1. **Caller-side tenant check dependency (no `organization_id` column on `system_settings`):** `EmailOAuthRenewalPolicy::deleteRuntimeState()` and `clearStatesForIntegration()` do not accept or query `$organizationId` themselves; tenant isolation depends on (a) callers validating `$organizationId` ownership beforehand (verified across all 7 production paths above), and (b) auto-increment primary keys `channel_integrations.id` and `channel_email_mailboxes.id` being globally unique. Adding an explicit `provider` allowlist assertion (rather than defaulting unrecognized strings to `'gmail'`) could harden future callers further, though current callers pass fixed literals (`'gmail'` / `'microsoft'`).
2. **Stale runtime key on `permanentlyPurgeOrganization()`:** `AdminLifecycleService::permanentlyPurgeOrganization()` deletes `channel_integrations` rows on full organization purge without deleting `runtime.oauth_refresh_state.*` / `runtime.email_renewal_state.*`. Those keys become inert orphans referencing deleted integer PKs (never reused because of `AUTO_INCREMENT`) and pose zero security or functional risk.
3. **Live external provider verification remains credential-gated:** As documented in Stage 4, live Meta, Gmail, and Microsoft OAuth/renewal API calls remain unverified in local `.env` due to missing external credentials.

---

## 3. Verification Classification

**Classification: VERIFIED — READY FOR ACCEPTANCE**

Both verification checks pass completely based on observed code, live MySQL schema/state, and execution logs:
1. The `system_settings` count variance (`60` vs `59` vs live `60`) is proven to be normal `runtime.channel_worker.heartbeat` removal during `docker compose stop channel-worker` and restoration on `start`, with zero unintended deletions of baseline settings or scheduler state.
2. Every `runtime.oauth_refresh_state.*` and `runtime.email_renewal_state.*` deletion uses parameterized exact-key SQL scoped by provider and verified tenant-owned integration/mailbox PKs, preserving full isolation from other mailboxes, other tenants, `runtime.channel_worker.heartbeat`, `runtime.channel_scheduler.task.*`, and all unrelated platform settings.

**Stopping here per read-only acceptance audit rules. No Stage 5 work started.**
