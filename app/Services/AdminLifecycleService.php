<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Centralized lifecycle management for Organizations, Users, and AI Agents:
 * - Status synchronization (active / trial / suspended / inactive)
 * - Pre-deletion impact summary
 * - Cascade deactivation & 48-72 hour scheduled permanent deletion queue
 * - Background permanent purge across MySQL, local files, Qdrant, and Cloudflare R2
 */
class AdminLifecycleService
{
    public const MIN_RETENTION_HOURS = 48;
    public const MAX_RETENTION_HOURS = 72;
    public const DEFAULT_RETENTION_HOURS = 72;

    public static function syncOrganizationStatus(
        PDO $pdo,
        int $orgId,
        string $newStatus,
        int $adminId,
        string $reason = ''
    ): array {
        if (!in_array($newStatus, ['active', 'suspended', 'inactive', 'trial'], true)) {
            throw new InvalidArgumentException('Invalid organization status: ' . $newStatus);
        }

        if ($orgId === 1 && in_array($newStatus, ['suspended', 'inactive'], true)) {
            throw new RuntimeException('The root platform organization cannot be suspended or deactivated.', 403);
        }

        $stmtOrg = $pdo->prepare('SELECT id, name, slug, status FROM organizations WHERE id = ? LIMIT 1');
        $stmtOrg->execute([$orgId]);
        $org = $stmtOrg->fetch(PDO::FETCH_ASSOC);
        if (!$org) {
            throw new InvalidArgumentException('Organization not found.');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE organizations SET status = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$newStatus, $orgId]);

            $syncedUsers = 0;
            $syncedAgents = 0;

            if ($newStatus === 'trial') {
                $pdo->prepare('UPDATE organization_subscriptions SET status = "trialing", suspended_at = NULL, suspension_reason = NULL, updated_at = NOW() WHERE organization_id = ?')
                    ->execute([$orgId]);
            } elseif ($newStatus === 'active') {
                $pdo->prepare('UPDATE organization_subscriptions SET status = "active", suspended_at = NULL, suspension_reason = NULL, updated_at = NOW() WHERE organization_id = ?')
                    ->execute([$orgId]);
            } else {
                // suspended or inactive
                $subReason = $reason !== '' ? $reason : ('Organization ' . $newStatus . ' by Super Admin');
                $pdo->prepare('UPDATE organization_subscriptions SET status = "suspended", suspended_at = COALESCE(suspended_at, NOW()), suspension_reason = ?, updated_at = NOW() WHERE organization_id = ?')
                    ->execute([$subReason, $orgId]);
            }

            if (in_array($newStatus, ['suspended', 'inactive'], true)) {
                // 1. Deactivate all non-deleted AI agents in this organization
                $stmtAgents = $pdo->prepare('
                    UPDATE bots
                    SET status = "inactive", updated_at = NOW()
                    WHERE organization_id = ? AND status != "deleted"
                ');
                $stmtAgents->execute([$orgId]);
                $syncedAgents = $stmtAgents->rowCount();

                // 2. Revoke org sessions
                $pdo->prepare('DELETE FROM user_sessions WHERE organization_id = ?')->execute([$orgId]);

                // 3. Suspend/deactivate sole-org users (or users not active in another active/trial org), and bump session_version for all org members
                $pdo->prepare('
                    UPDATE users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    SET u.session_version = u.session_version + 1,
                        u.updated_at = NOW()
                    WHERE om.organization_id = ?
                ')->execute([$orgId]);

                $stmtUsers = $pdo->prepare('
                    UPDATE users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    SET u.status = ?,
                        u.updated_at = NOW()
                    WHERE om.organization_id = ?
                      AND u.status != "deleted"
                      AND NOT EXISTS (
                          SELECT 1
                          FROM organization_members om2
                          INNER JOIN organizations o2 ON o2.id = om2.organization_id
                          WHERE om2.user_id = u.id
                            AND om2.organization_id != ?
                            AND o2.status IN ("active", "trial")
                      )
                ');
                $stmtUsers->execute([$newStatus, $orgId, $orgId]);
                $syncedUsers = $stmtUsers->rowCount();
            } else {
                // active or trial -> reactivate suspended/inactive users and inactive AI agents
                $stmtUsers = $pdo->prepare('
                    UPDATE users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    SET u.status = "active",
                        u.updated_at = NOW()
                    WHERE om.organization_id = ?
                      AND u.status IN ("suspended", "inactive")
                ');
                $stmtUsers->execute([$orgId]);
                $syncedUsers = $stmtUsers->rowCount();

                $stmtAgents = $pdo->prepare('
                    UPDATE bots
                    SET status = "active", updated_at = NOW()
                    WHERE organization_id = ? AND status = "inactive"
                ');
                $stmtAgents->execute([$orgId]);
                $syncedAgents = $stmtAgents->rowCount();
            }

            $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, ?, "organization", ?, ?, ?, NOW())
            ')->execute([
                $orgId,
                'admin_tenant_' . $newStatus,
                $orgId,
                json_encode([
                    'admin_id' => $adminId,
                    'previous_status' => $org['status'],
                    'new_status' => $newStatus,
                    'reason' => $reason,
                    'synced_users_count' => $syncedUsers,
                    'synced_agents_count' => $syncedAgents,
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'message' => "Tenant status updated to {$newStatus} ({$syncedUsers} user(s) and {$syncedAgents} AI agent(s) synchronized).",
                'organization_id' => $orgId,
                'status' => $newStatus,
                'synced_users' => $syncedUsers,
                'synced_agents' => $syncedAgents,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function getDeletionSummary(PDO $pdo, string $entityType, int $entityId): array
    {
        if ($entityType === 'organization') {
            $stmt = $pdo->prepare('SELECT id, name, slug, status FROM organizations WHERE id = ? LIMIT 1');
            $stmt->execute([$entityId]);
            $org = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$org) {
                throw new InvalidArgumentException('Organization not found.');
            }

            $usersTotal = self::scalar($pdo, 'SELECT COUNT(DISTINCT user_id) FROM organization_members WHERE organization_id = ?', [$entityId]);
            $soleUsers = self::scalar($pdo, '
                SELECT COUNT(DISTINCT om.user_id)
                FROM organization_members om
                WHERE om.organization_id = ?
                  AND NOT EXISTS (
                      SELECT 1 FROM organization_members om2
                      WHERE om2.user_id = om.user_id AND om2.organization_id != ?
                  )
            ', [$entityId, $entityId]);
            $agentsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM bots WHERE organization_id = ? AND status != "deleted"', [$entityId]);
            $docsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM documents d INNER JOIN bots b ON b.id = d.bot_id WHERE b.organization_id = ?', [$entityId]);
            $convosCount = self::scalar($pdo, 'SELECT COUNT(*) FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = ?', [$entityId]);
            $leadsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM leads l INNER JOIN bots b ON b.id = l.bot_id WHERE b.organization_id = ?', [$entityId]);
            $contactsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM contacts WHERE organization_id = ?', [$entityId]);
            $r2AssetsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM runtime_assets WHERE organization_id = ? AND status = "active"', [$entityId]);
            $invoicesCount = self::scalar($pdo, 'SELECT COUNT(*) FROM billing_invoices WHERE organization_id = ?', [$entityId]);
            $paymentsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM billing_payments WHERE organization_id = ?', [$entityId]);

            return [
                'entity_type' => 'organization',
                'entity_id' => $entityId,
                'name' => $org['name'],
                'slug' => $org['slug'],
                'status' => $org['status'],
                'retention_hours' => self::DEFAULT_RETENTION_HOURS,
                'summary' => [
                    'users_associated' => $usersTotal,
                    'users_to_be_deleted' => $soleUsers,
                    'users_multi_org_detached' => max(0, $usersTotal - $soleUsers),
                    'ai_agents' => $agentsCount,
                    'knowledge_documents' => $docsCount,
                    'conversations' => $convosCount,
                    'leads' => $leadsCount,
                    'contacts' => $contactsCount,
                    'r2_assets' => $r2AssetsCount,
                    'preserved_invoices' => $invoicesCount,
                    'preserved_payments' => $paymentsCount,
                ],
            ];
        }

        if ($entityType === 'user') {
            $stmt = $pdo->prepare('SELECT id, name, email, status FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$entityId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                throw new InvalidArgumentException('User not found.');
            }

            $orgsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM organization_members WHERE user_id = ?', [$entityId]);
            $sessionsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM user_sessions WHERE user_id = ? AND is_revoked = 0', [$entityId]);

            return [
                'entity_type' => 'user',
                'entity_id' => $entityId,
                'name' => $user['name'],
                'email' => $user['email'],
                'status' => $user['status'],
                'retention_hours' => self::DEFAULT_RETENTION_HOURS,
                'summary' => [
                    'organization_memberships' => $orgsCount,
                    'active_sessions_to_revoke' => $sessionsCount,
                ],
            ];
        }

        if ($entityType === 'agent') {
            $stmt = $pdo->prepare('
                SELECT b.id, b.name, b.slug, b.status, b.organization_id, o.name AS organization_name
                FROM bots b
                LEFT JOIN organizations o ON o.id = b.organization_id
                WHERE b.id = ? LIMIT 1
            ');
            $stmt->execute([$entityId]);
            $bot = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bot) {
                throw new InvalidArgumentException('AI Agent not found.');
            }

            $docsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM documents WHERE bot_id = ?', [$entityId]);
            $convosCount = self::scalar($pdo, 'SELECT COUNT(*) FROM conversations WHERE bot_id = ?', [$entityId]);
            $leadsCount = self::scalar($pdo, 'SELECT COUNT(*) FROM leads WHERE bot_id = ?', [$entityId]);

            return [
                'entity_type' => 'agent',
                'entity_id' => $entityId,
                'name' => $bot['name'],
                'slug' => $bot['slug'],
                'organization_name' => $bot['organization_name'],
                'status' => $bot['status'],
                'retention_hours' => self::DEFAULT_RETENTION_HOURS,
                'summary' => [
                    'knowledge_documents' => $docsCount,
                    'conversations' => $convosCount,
                    'leads' => $leadsCount,
                ],
            ];
        }

        throw new InvalidArgumentException('Unsupported entity_type: ' . $entityType);
    }

    public static function queueEntityDeletion(
        PDO $pdo,
        string $entityType,
        int $entityId,
        int $adminId,
        string $reason = '',
        int $retentionHours = self::DEFAULT_RETENTION_HOURS
    ): array {
        $retentionHours = max(self::MIN_RETENTION_HOURS, min(self::MAX_RETENTION_HOURS, $retentionHours));
        $summaryData = self::getDeletionSummary($pdo, $entityType, $entityId);

        // Protect root entities
        if ($entityType === 'organization') {
            if ($entityId === 1 || strtolower((string) ($summaryData['slug'] ?? '')) === 'monkitx') {
                throw new RuntimeException('The system root organization is protected and cannot be deleted.', 403);
            }
        } elseif ($entityType === 'user') {
            if ($entityId === 1) {
                throw new RuntimeException('The primary administrator account is protected and cannot be deleted.', 403);
            }
            $stmtAdminCheck = $pdo->prepare('SELECT id FROM admins WHERE LOWER(email) = LOWER(?) LIMIT 1');
            $stmtAdminCheck->execute([(string) ($summaryData['email'] ?? '')]);
            if ($stmtAdminCheck->fetch()) {
                throw new RuntimeException('Super admin staff accounts cannot be deleted from platform user management.', 403);
            }
        } elseif ($entityType === 'agent') {
            $stmtBotOrg = $pdo->prepare('SELECT organization_id FROM bots WHERE id = ? LIMIT 1');
            $stmtBotOrg->execute([$entityId]);
            $botOrgId = (int) $stmtBotOrg->fetchColumn();
            if ($entityId === 1 && $botOrgId === 1) {
                throw new RuntimeException('The default root platform AI bot is protected and cannot be deleted.', 403);
            }
        }

        // Check if already queued
        $stmtDup = $pdo->prepare('SELECT id, purge_after FROM scheduled_deletion_queue WHERE entity_type = ? AND entity_id = ? AND status = "queued" LIMIT 1');
        $stmtDup->execute([$entityType, $entityId]);
        $existingQueue = $stmtDup->fetch(PDO::FETCH_ASSOC);
        if ($existingQueue) {
            return [
                'success' => true,
                'already_queued' => true,
                'queue_id' => (int) $existingQueue['id'],
                'purge_after' => $existingQueue['purge_after'],
                'message' => ucfirst($entityType) . ' is already in the temporary deletion queue.',
                'summary' => $summaryData['summary'],
            ];
        }

        $pdo->beginTransaction();
        try {
            $orgIdForQueue = null;

            if ($entityType === 'organization') {
                $orgIdForQueue = $entityId;

                // Cascade deactivate organization, subscription, bots, and sole-org users
                $pdo->prepare('
                    UPDATE organizations
                    SET status = "deleted", deleted_at = NOW(), deletion_approved_by = ?, updated_at = NOW()
                    WHERE id = ?
                ')->execute([$adminId, $entityId]);

                $pdo->prepare('UPDATE organization_subscriptions SET status = "canceled", updated_at = NOW() WHERE organization_id = ?')
                    ->execute([$entityId]);

                $pdo->prepare('UPDATE bots SET status = "deleted", deleted_at = NOW(), updated_at = NOW() WHERE organization_id = ? AND status != "deleted"')
                    ->execute([$entityId]);

                $pdo->prepare('DELETE FROM user_sessions WHERE organization_id = ?')->execute([$entityId]);

                $pdo->prepare('
                    UPDATE users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    SET u.session_version = u.session_version + 1,
                        u.updated_at = NOW()
                    WHERE om.organization_id = ?
                ')->execute([$entityId]);

                $pdo->prepare('
                    UPDATE users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    SET u.status = "deleted",
                        u.deleted_at = NOW(),
                        u.updated_at = NOW()
                    WHERE om.organization_id = ?
                      AND NOT EXISTS (
                          SELECT 1 FROM organization_members om2
                          WHERE om2.user_id = u.id AND om2.organization_id != ?
                      )
                ')->execute([$entityId, $entityId]);
            } elseif ($entityType === 'user') {
                $stmtOrg = $pdo->prepare('SELECT organization_id FROM organization_members WHERE user_id = ? LIMIT 1');
                $stmtOrg->execute([$entityId]);
                $orgCol = $stmtOrg->fetchColumn();
                $orgIdForQueue = $orgCol ? (int) $orgCol : null;

                $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$entityId]);
                $pdo->prepare('
                    UPDATE users
                    SET status = "deleted", deleted_at = NOW(), session_version = session_version + 1, updated_at = NOW()
                    WHERE id = ?
                ')->execute([$entityId]);
            } elseif ($entityType === 'agent') {
                $stmtOrg = $pdo->prepare('SELECT organization_id FROM bots WHERE id = ? LIMIT 1');
                $stmtOrg->execute([$entityId]);
                $orgIdForQueue = (int) ($stmtOrg->fetchColumn() ?: 0) ?: null;

                $pdo->prepare('UPDATE bots SET status = "deleted", deleted_at = NOW(), updated_at = NOW() WHERE id = ?')
                    ->execute([$entityId]);
            }

            $purgeAfter = gmdate('Y-m-d H:i:s', time() + ($retentionHours * 3600));
            $stmtIns = $pdo->prepare('
                INSERT INTO scheduled_deletion_queue (
                    entity_type, entity_id, organization_id, entity_name, entity_meta_json,
                    previous_status, status, retention_hours, queued_by_admin_id, queued_at, purge_after, reason
                ) VALUES (?, ?, ?, ?, ?, ?, "queued", ?, ?, NOW(), ?, ?)
            ');
            $stmtIns->execute([
                $entityType,
                $entityId,
                $orgIdForQueue,
                (string) $summaryData['name'],
                json_encode($summaryData['summary']),
                (string) ($summaryData['status'] ?? ''),
                $retentionHours,
                $adminId,
                $purgeAfter,
                $reason !== '' ? $reason : ('Queued for permanent deletion (' . $retentionHours . 'h retention)'),
            ]);
            $queueId = (int) $pdo->lastInsertId();

            $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, ?, ?, ?, ?, ?, NOW())
            ')->execute([
                $orgIdForQueue,
                'admin_queued_' . $entityType . '_deletion',
                $entityType,
                $entityId,
                json_encode([
                    'admin_id' => $adminId,
                    'queue_id' => $queueId,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'entity_name' => $summaryData['name'],
                    'retention_hours' => $retentionHours,
                    'purge_after' => $purgeAfter,
                    'reason' => $reason,
                    'impact_summary' => $summaryData['summary'],
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'queue_id' => $queueId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'purge_after' => $purgeAfter,
                'retention_hours' => $retentionHours,
                'summary' => $summaryData['summary'],
                'message' => ucfirst($entityType) . " '{$summaryData['name']}' deactivated and moved to deletion queue. Permanent purge scheduled in {$retentionHours} hours.",
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function cancelQueuedDeletion(PDO $pdo, int $queueId, int $adminId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM scheduled_deletion_queue WHERE id = ? AND status = "queued" LIMIT 1');
        $stmt->execute([$queueId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            throw new InvalidArgumentException('Queued deletion item not found or already processed.');
        }

        $restoreStatus = in_array((string) $item['previous_status'], ['active', 'trial', 'paused', 'inactive', 'suspended'], true)
            ? (string) $item['previous_status']
            : 'active';

        $entityType = (string) $item['entity_type'];
        $entityId = (int) $item['entity_id'];

        $pdo->beginTransaction();
        try {
            if ($entityType === 'organization') {
                $pdo->prepare('UPDATE organizations SET status = ?, deleted_at = NULL, deletion_approved_by = NULL, updated_at = NOW() WHERE id = ?')
                    ->execute([$restoreStatus === 'trial' ? 'trial' : 'active', $entityId]);
                $pdo->prepare('UPDATE organization_subscriptions SET status = "active", updated_at = NOW() WHERE organization_id = ?')
                    ->execute([$entityId]);
                $pdo->prepare('UPDATE bots SET status = "active", deleted_at = NULL, updated_at = NOW() WHERE organization_id = ? AND status = "deleted"')
                    ->execute([$entityId]);
                $pdo->prepare('
                    UPDATE users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    SET u.status = "active", u.deleted_at = NULL, u.updated_at = NOW()
                    WHERE om.organization_id = ? AND u.status = "deleted"
                ')->execute([$entityId]);
            } elseif ($entityType === 'user') {
                $pdo->prepare('UPDATE users SET status = ?, deleted_at = NULL, updated_at = NOW() WHERE id = ?')
                    ->execute([$restoreStatus === 'suspended' ? 'suspended' : 'active', $entityId]);
            } elseif ($entityType === 'agent') {
                $pdo->prepare('UPDATE bots SET status = ?, deleted_at = NULL, updated_at = NOW() WHERE id = ?')
                    ->execute([$restoreStatus === 'paused' ? 'paused' : 'active', $entityId]);
            }

            $pdo->prepare('UPDATE scheduled_deletion_queue SET status = "cancelled", cancelled_at = NOW() WHERE id = ?')
                ->execute([$queueId]);

            $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_cancelled_scheduled_deletion", ?, ?, ?, ?, NOW())
            ')->execute([
                $item['organization_id'] ?: null,
                $entityType,
                $entityId,
                json_encode(['admin_id' => $adminId, 'queue_id' => $queueId, 'restored_status' => $restoreStatus]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'message' => ucfirst($entityType) . " '{$item['entity_name']}' restored from deletion queue.",
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int, int>|null $onlyQueueIds Optional whitelist of queue IDs (used for isolated testing without sweeping unrelated rows)
     * @return array<int, array<string, mixed>>
     */
    public static function purgeDueDeletions(PDO $pdo, int $limit = 50, ?int $forceQueueId = null, ?array $onlyQueueIds = null): array
    {
        if ($forceQueueId !== null && $forceQueueId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM scheduled_deletion_queue WHERE id = ? AND status = "queued" LIMIT 1');
            $stmt->execute([$forceQueueId]);
        } elseif ($onlyQueueIds !== null) {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $onlyQueueIds), static fn(int $id): bool => $id > 0)));
            if ($cleanIds === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM scheduled_deletion_queue WHERE status = \"queued\" AND purge_after <= UTC_TIMESTAMP() AND id IN ({$placeholders}) ORDER BY purge_after ASC LIMIT ?");
            $idx = 1;
            foreach ($cleanIds as $cid) {
                $stmt->bindValue($idx++, $cid, PDO::PARAM_INT);
            }
            $stmt->bindValue($idx, max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare('SELECT * FROM scheduled_deletion_queue WHERE status = "queued" AND purge_after <= UTC_TIMESTAMP() ORDER BY purge_after ASC LIMIT ?');
            $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
        }
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        foreach ($items as $item) {
            $queueId = (int) $item['id'];
            $entityType = (string) $item['entity_type'];
            $entityId = (int) $item['entity_id'];

            $pdo->beginTransaction();
            try {
                $summary = [];
                if ($entityType === 'organization') {
                    $summary = self::permanentlyPurgeOrganization($pdo, $entityId);
                } elseif ($entityType === 'user') {
                    $summary = self::permanentlyPurgeUser($pdo, $entityId);
                } elseif ($entityType === 'agent') {
                    $summary = self::permanentlyPurgeAgent($pdo, $entityId);
                }

                $pdo->prepare('
                    UPDATE scheduled_deletion_queue
                    SET status = "purged", purged_at = UTC_TIMESTAMP(), purge_summary_json = ?
                    WHERE id = ?
                ')->execute([json_encode($summary), $queueId]);

                $pdo->prepare('
                    INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                    VALUES (NULL, NULL, "scheduled_deletion_purged", ?, ?, ?, ?, UTC_TIMESTAMP())
                ')->execute([
                    $entityType,
                    $entityId,
                    json_encode(['queue_id' => $queueId, 'entity_name' => $item['entity_name'], 'summary' => $summary]),
                    $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                ]);

                $pdo->commit();
                $results[] = ['queue_id' => $queueId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'status' => 'purged', 'summary' => $summary];
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[AdminLifecycleService] Failed purging queue #{$queueId}: " . $e->getMessage());
                $results[] = ['queue_id' => $queueId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'status' => 'error', 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    private static function permanentlyPurgeAgent(PDO $pdo, int $botId): array
    {
        $stmt = $pdo->prepare('SELECT id, organization_id FROM bots WHERE id = ? LIMIT 1');
        $stmt->execute([$botId]);
        $bot = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$bot) {
            return ['already_deleted' => true];
        }

        if (class_exists('\QdrantService')) {
            try {
                (new \QdrantService())->deleteByBot($botId);
            } catch (\Throwable $_) {}
        }

        $stmtDocs = $pdo->prepare('SELECT file_path FROM documents WHERE bot_id = ?');
        $stmtDocs->execute([$botId]);
        $filesRemoved = 0;
        foreach ($stmtDocs->fetchAll(PDO::FETCH_COLUMN) as $fp) {
            if ($fp && is_file($fp) && @unlink($fp)) {
                $filesRemoved++;
            }
        }

        $pdo->prepare('DELETE FROM usage_logs WHERE bot_id = ?')->execute([$botId]);
        $pdo->prepare('DELETE FROM error_logs WHERE bot_id = ?')->execute([$botId]);
        $pdo->prepare('DELETE FROM bots WHERE id = ?')->execute([$botId]);

        return ['bot_id' => $botId, 'files_removed' => $filesRemoved];
    }

    private static function permanentlyPurgeUser(PDO $pdo, int $userId): array
    {
        $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM login_history WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM user_notification_reads WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM user_notification_preferences WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM organization_member_bot_assignments WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM organization_members WHERE user_id = ?')->execute([$userId]);

        $pdo->exec('SAVEPOINT sp_purge_user');
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
            $pdo->exec('RELEASE SAVEPOINT sp_purge_user');
            return ['user_id' => $userId, 'user_row_deleted' => true];
        } catch (\Throwable $_) {
            $pdo->exec('ROLLBACK TO SAVEPOINT sp_purge_user');
            $pdo->prepare('UPDATE users SET status = "deleted", deleted_at = COALESCE(deleted_at, NOW()), session_version = session_version + 1 WHERE id = ?')->execute([$userId]);
            return ['user_id' => $userId, 'user_row_deleted' => false, 'anonymized' => true];
        }
    }

    private static function permanentlyPurgeOrganization(PDO $pdo, int $orgId): array
    {
        $stmtBots = $pdo->prepare('SELECT id FROM bots WHERE organization_id = ?');
        $stmtBots->execute([$orgId]);
        $botIds = array_map('intval', $stmtBots->fetchAll(PDO::FETCH_COLUMN));

        $filesRemoved = 0;
        foreach ($botIds as $bId) {
            $res = self::permanentlyPurgeAgent($pdo, $bId);
            $filesRemoved += (int) ($res['files_removed'] ?? 0);
        }

        // Delete R2 runtime assets for this organization
        $r2Deleted = 0;
        $stmtAssets = $pdo->prepare('SELECT id, object_key FROM runtime_assets WHERE organization_id = ? AND status = "active"');
        $stmtAssets->execute([$orgId]);
        foreach ($stmtAssets->fetchAll(PDO::FETCH_ASSOC) as $asset) {
            try {
                if (R2StorageService::isConfigured()) {
                    R2StorageService::deleteObject((string) $asset['object_key']);
                }
                $r2Deleted++;
            } catch (\Throwable $_) {}
        }
        $pdo->prepare('DELETE FROM runtime_themes WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM runtime_assets WHERE organization_id = ?')->execute([$orgId]);

        // Delete local export files
        $exportDir = dirname(__DIR__, 2) . '/storage/exports/' . $orgId;
        if (is_dir($exportDir)) {
            foreach (glob($exportDir . '/*') ?: [] as $f) {
                if (is_file($f)) @unlink($f);
            }
            @rmdir($exportDir);
        }

        // Collect member user IDs
        $stmtMembers = $pdo->prepare('SELECT user_id FROM organization_members WHERE organization_id = ?');
        $stmtMembers->execute([$orgId]);
        $memberUserIds = array_map('intval', $stmtMembers->fetchAll(PDO::FETCH_COLUMN));

        // Clean org-scoped operational tables
        $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM channel_oauth_states WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM channel_webhook_events WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM webhooks WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM automation_rules WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM tenant_api_tokens WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_invitations WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_member_bot_assignments WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM user_notification_preferences WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM user_notification_reads WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM data_export_requests WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_settings WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM user_sessions WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_onboarding WHERE organization_id = ?')->execute([$orgId]);

        $usersPurged = 0;
        foreach ($memberUserIds as $mUid) {
            if ($mUid <= 0) continue;
            $otherCount = self::scalar($pdo, 'SELECT COUNT(*) FROM organization_members WHERE user_id = ?', [$mUid]);
            if ($otherCount === 0) {
                self::permanentlyPurgeUser($pdo, $mUid);
                $usersPurged++;
            }
        }

        $hasFinancials = self::scalar($pdo, 'SELECT COUNT(*) FROM billing_invoices WHERE organization_id = ?', [$orgId]) > 0
            || self::scalar($pdo, 'SELECT COUNT(*) FROM billing_payments WHERE organization_id = ?', [$orgId]) > 0;

        $orgRowDeleted = false;
        if (!$hasFinancials) {
            $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$orgId]);
            $pdo->exec('SAVEPOINT sp_purge_org');
            try {
                $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$orgId]);
                $pdo->exec('RELEASE SAVEPOINT sp_purge_org');
                $orgRowDeleted = true;
            } catch (\Throwable $_) {
                $pdo->exec('ROLLBACK TO SAVEPOINT sp_purge_org');
            }
        }

        return [
            'organization_id' => $orgId,
            'bots_purged' => count($botIds),
            'users_purged' => $usersPurged,
            'files_removed' => $filesRemoved,
            'r2_assets_deleted' => $r2Deleted,
            'financial_records_preserved' => $hasFinancials,
            'org_row_deleted' => $orgRowDeleted,
        ];
    }

    private static function scalar(PDO $pdo, string $sql, array $params): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int) ($stmt->fetchColumn() ?: 0);
    }
}
