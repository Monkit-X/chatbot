<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Shared tenant-scoped workspace notification & lifecycle audit helper.
 * Extends existing `audit_logs` and `user_notification_reads` without adding new tables/columns.
 */
class NotificationService
{
    /**
     * Record a personal assignment audit/notification event when assigned_user_id changes meaningfully.
     * Prevents duplicate notifications for repeated assignment to the same agent.
     */
    public static function notifyConversationAssigned(
        PDO $pdo,
        int $organizationId,
        int $conversationId,
        int $botId,
        ?string $botName,
        int $assignedUserId,
        ?int $previousUserId,
        ?int $actorUserId,
        string $source
    ): bool {
        if ($organizationId <= 0 || $conversationId <= 0 || $botId <= 0 || $assignedUserId <= 0) {
            return false;
        }
        if ($previousUserId !== null && $previousUserId === $assignedUserId) {
            return false;
        }

        // Verify recipient is an active org member holding conversations.manage and bot access
        $stmt = $pdo->prepare(
            'SELECT u.id
             FROM organization_members om
             INNER JOIN users u ON u.id = om.user_id
             WHERE om.organization_id = ?
               AND om.user_id = ?
               AND om.member_status = "active"
               AND u.status = "active"
               AND u.deleted_at IS NULL
               AND EXISTS (
                   SELECT 1
                   FROM role_permissions rp
                   INNER JOIN permissions p ON p.id = rp.permission_id
                   WHERE rp.role_id = om.role_id
                     AND p.permission_key = "conversations.manage"
               )
             LIMIT 1'
        );
        $stmt->execute([$organizationId, $assignedUserId]);
        if (!$stmt->fetchColumn()) {
            return false;
        }

        if (!TeamService::canMemberAccessBot($pdo, $organizationId, $assignedUserId, $botId)) {
            return false;
        }

        // Duplicate prevention: inspect latest assignment/reset audit event for this conversation
        $lastStmt = $pdo->prepare(
            'SELECT action, metadata
             FROM audit_logs
             WHERE organization_id = ?
               AND resource_type = "conversation"
               AND resource_id = ?
               AND action IN ("conversation.assigned", "conversation.unassigned", "conversation.resolved", "conversation.return_to_ai")
             ORDER BY id DESC
             LIMIT 1'
        );
        $lastStmt->execute([$organizationId, $conversationId]);
        $lastRow = $lastStmt->fetch(PDO::FETCH_ASSOC);
        if ($lastRow && ($lastRow['action'] ?? '') === 'conversation.assigned') {
            $meta = json_decode((string) ($lastRow['metadata'] ?? '{}'), true);
            if (is_array($meta) && (int) ($meta['assigned_user_id'] ?? 0) === $assignedUserId) {
                return false;
            }
        }

        SettingsService::logAudit($pdo, $organizationId, $actorUserId, 'conversation.assigned', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => $botId,
            'bot_name' => $botName !== null ? mb_substr(trim($botName), 0, 120) : null,
            'assigned_user_id' => $assignedUserId,
            'previous_user_id' => $previousUserId,
            'actor_user_id' => $actorUserId,
            'source' => $source,
        ]);

        return true;
    }

    /**
     * Record an unassigned human handover notification for eligible available agents/managers.
     * Excludes inactive/suspended members, non-managers/Viewers, cross-org users, and bot-restricted members.
     */
    public static function notifyUnassignedHumanHandover(
        PDO $pdo,
        int $organizationId,
        int $conversationId,
        int $botId,
        ?string $botName,
        ?int $actorUserId,
        string $source,
        ?string $previousStatus = null,
        ?int $previousAssignee = null
    ): bool {
        if ($organizationId <= 0 || $conversationId <= 0 || $botId <= 0) {
            return false;
        }

        // Prevent duplicate notifications if already sitting in unassigned human queue
        if ($previousStatus === 'human' && ($previousAssignee === null || $previousAssignee === 0)) {
            return false;
        }

        $lastStmt = $pdo->prepare(
            'SELECT action
             FROM audit_logs
             WHERE organization_id = ?
               AND resource_type = "conversation"
               AND resource_id = ?
               AND action IN ("conversation.unassigned_human_queue", "conversation.assigned", "conversation.resolved", "conversation.return_to_ai")
             ORDER BY id DESC
             LIMIT 1'
        );
        $lastStmt->execute([$organizationId, $conversationId]);
        $lastAction = (string) ($lastStmt->fetchColumn() ?: '');
        if ($lastAction === 'conversation.unassigned_human_queue') {
            return false;
        }

        // Eligible available agents & managers holding conversations.manage + Bot Assignment Option B
        $candStmt = $pdo->prepare(
            'SELECT DISTINCT u.id
             FROM organization_members om
             INNER JOIN users u ON u.id = om.user_id
             INNER JOIN roles r ON r.id = om.role_id
             WHERE om.organization_id = ?
               AND om.member_status = "active"
               AND u.status = "active"
               AND u.deleted_at IS NULL
               AND om.is_available = 1
               AND EXISTS (
                   SELECT 1
                   FROM role_permissions rp
                   INNER JOIN permissions p ON p.id = rp.permission_id
                   WHERE rp.role_id = om.role_id
                     AND p.permission_key = "conversations.manage"
               )
             ORDER BY u.id ASC'
        );
        $candStmt->execute([$organizationId]);
        $candidates = array_map('intval', $candStmt->fetchAll(PDO::FETCH_COLUMN));

        $recipientIds = [];
        foreach ($candidates as $uid) {
            if ($uid > 0 && TeamService::canMemberAccessBot($pdo, $organizationId, $uid, $botId)) {
                $recipientIds[] = $uid;
            }
        }

        SettingsService::logAudit($pdo, $organizationId, $actorUserId, 'conversation.unassigned_human_queue', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => $botId,
            'bot_name' => $botName !== null ? mb_substr(trim($botName), 0, 120) : null,
            'recipient_user_ids' => $recipientIds,
            'recipient_count' => count($recipientIds),
            'source' => $source,
        ]);

        return true;
    }

    /**
     * Parse stored `user_notification_reads` JSON ids into read vs explicit-unread override sets.
     * `"!<id>"` tokens mark an individual notification as unread even when `created_at <= last_read_at`.
     *
     * @param array<string, mixed>|null $readRow
     * @return array{last_read_at: ?int, last_read_str: ?string, read_ids: array<int, string>, unread_ids: array<int, string>}
     */
    public static function parseReadState(?array $readRow): array
    {
        $lastReadAt = null;
        $lastReadStr = null;
        $readIds = [];
        $unreadIds = [];

        if ($readRow) {
            if (!empty($readRow['last_read_at'])) {
                $lastReadStr = (string) $readRow['last_read_at'];
                $ts = strtotime($lastReadStr . ' UTC');
                $lastReadAt = $ts !== false ? $ts : strtotime($lastReadStr);
            }
            if (!empty($readRow['read_ids'])) {
                $decoded = json_decode((string) $readRow['read_ids'], true);
                if (is_array($decoded)) {
                    foreach ($decoded as $token) {
                        $tok = trim((string) $token);
                        if ($tok === '') {
                            continue;
                        }
                        if (str_starts_with($tok, '!')) {
                            $target = substr($tok, 1);
                            if ($target !== '' && !in_array($target, $unreadIds, true)) {
                                $unreadIds[] = $target;
                            }
                        } elseif (!in_array($tok, $readIds, true)) {
                            $readIds[] = $tok;
                        }
                    }
                }
            }
        }

        return [
            'last_read_at' => $lastReadAt,
            'last_read_str' => $lastReadStr,
            'read_ids' => $readIds,
            'unread_ids' => $unreadIds,
        ];
    }

    /**
     * Check whether a specific notification row is unread for a given parsed read state.
     *
     * @param array{last_read_at: ?int, last_read_str: ?string, read_ids: array<int, string>, unread_ids: array<int, string>} $state
     */
    public static function isItemUnread(string $id, string $createdAt, array $state): bool
    {
        if (in_array($id, $state['unread_ids'], true)) {
            return true;
        }
        if (in_array($id, $state['read_ids'], true)) {
            return false;
        }
        if ($state['last_read_at'] !== null) {
            $ts = strtotime($createdAt . ' UTC');
            if ($ts === false) {
                $ts = strtotime($createdAt);
            }
            if ($ts !== false && $ts <= $state['last_read_at']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Retrieve current user's notification list + accurate unread counts strictly scoped by org, user & RBAC.
     *
     * @return array<string, mixed>
     */
    public static function listForUser(
        PDO $pdo,
        int $organizationId,
        int $userId,
        int $limit = 5,
        int $offset = 0,
        bool $unreadOnly = false
    ): array {
        $limit = max(1, min(50, $limit));
        $offset = max(0, $offset);

        // Check active membership, availability, and live role permissions directly from DB
        $memStmt = $pdo->prepare(
            'SELECT om.member_status, om.is_available, om.role_id, u.status AS user_status, u.deleted_at
             FROM organization_members om
             INNER JOIN users u ON u.id = om.user_id
             WHERE om.organization_id = ? AND om.user_id = ?
             LIMIT 1'
        );
        $memStmt->execute([$organizationId, $userId]);
        $memRow = $memStmt->fetch(PDO::FETCH_ASSOC);
        $isActiveMember = $memRow
            && ($memRow['member_status'] ?? '') === 'active'
            && ($memRow['user_status'] ?? '') === 'active'
            && $memRow['deleted_at'] === null;
        $isAvailableMember = $isActiveMember && (int) ($memRow['is_available'] ?? 0) === 1;

        $rolePerms = [];
        if ($isActiveMember && !empty($memRow['role_id'])) {
            $pStmt = $pdo->prepare(
                'SELECT p.permission_key
                 FROM role_permissions rp
                 INNER JOIN permissions p ON p.id = rp.permission_id
                 WHERE rp.role_id = ?'
            );
            $pStmt->execute([(int) $memRow['role_id']]);
            $rolePerms = array_flip($pStmt->fetchAll(PDO::FETCH_COLUMN));
        }

        // Determine RBAC visibility dynamically from live role permissions (never grant Viewer extra reads)
        $permFlags = [
            'leads' => isset($rolePerms['leads.view']),
            'conversations' => isset($rolePerms['conversations.view']),
            'agents' => isset($rolePerms['agents.view']),
            'documents' => isset($rolePerms['knowledge.view']),
            'billing_inv' => isset($rolePerms['billing.view']),
            'billing_audit' => isset($rolePerms['billing.view']) || isset($rolePerms['activity.view']),
            'sec_audit' => isset($rolePerms['activity.view']) || isset($rolePerms['team.view']) || isset($rolePerms['settings.view']),
            'delreq' => isset($rolePerms['privacy.manage']) || isset($rolePerms['settings.view']),
            'convo_manage' => isset($rolePerms['conversations.manage']),
        ];

        $readStmt = $pdo->prepare(
            'SELECT last_read_at, read_ids FROM user_notification_reads WHERE user_id = ? AND organization_id = ? LIMIT 1'
        );
        $readStmt->execute([$userId, $organizationId]);
        $state = self::parseReadState($readStmt->fetch(PDO::FETCH_ASSOC) ?: null);

        $branches = [];
        $params = [];

        if ($permFlags['leads']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('lead-', l.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('lead' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('lead' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                NULL AS bot_id,
                CONVERT(
                    CASE
                        WHEN UPPER(COALESCE(l.status, '')) = 'QUALIFIED' THEN 'New Qualified Lead Captured'
                        WHEN UPPER(COALESCE(l.status, '')) = 'PROPOSAL' THEN 'Proposal Stage Lead'
                        ELSE 'New Lead / Contact Captured'
                    END
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        COALESCE(NULLIF(TRIM(l.name), ''), 'Visitor'),
                        ' captured via ',
                        COALESCE(b.name, 'Website Bot'),
                        CASE WHEN l.lead_score IS NOT NULL THEN CONCAT('. Score: ', l.lead_score) ELSE '' END
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/leads/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                l.created_at
            FROM leads l
            INNER JOIN bots b ON b.id = l.bot_id
            WHERE b.organization_id = :org_lead)";
            $params[':org_lead'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['conversations']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('convo-', c.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('conversation' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('conversation' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                c.id AS conversation_id,
                c.bot_id AS bot_id,
                CONVERT('New Conversation Started' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        CASE
                            WHEN l.id IS NOT NULL AND l.name IS NOT NULL AND TRIM(l.name) != '' THEN TRIM(l.name)
                            ELSE 'Unknown Visitor'
                        END,
                        ' started a conversation on ',
                        COALESCE(b.name, 'AI Agent')
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT(CONCAT('/dashboard/conversations/?conversation_id=', c.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                c.created_at
            FROM conversations c
            INNER JOIN bots b ON b.id = c.bot_id
            LEFT JOIN (
                SELECT l1.id, l1.conversation_id, l1.name
                FROM leads l1
                INNER JOIN (
                    SELECT conversation_id, MAX(id) AS max_id
                    FROM leads
                    WHERE conversation_id IS NOT NULL
                    GROUP BY conversation_id
                ) l2 ON l1.id = l2.max_id
            ) l ON l.conversation_id = c.id
            WHERE b.organization_id = :org_convo AND c.deleted_at IS NULL)";
            $params[':org_convo'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['agents']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('agent-', b.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('agent' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('agent' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                b.id AS bot_id,
                CONVERT('AI Agent Status' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT('AI Agent \"', b.name, '\" is configured and ', b.status, '.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/agents/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                b.created_at
            FROM bots b
            WHERE b.organization_id = :org_agent)";
            $params[':org_agent'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['documents']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('doc-', d.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('document' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('document' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                d.bot_id AS bot_id,
                CONVERT('Knowledge Base Update' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT('Document \"', d.name, '\" is ', LOWER(COALESCE(d.status, 'ready')), '.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/knowledge/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                d.created_at
            FROM documents d
            INNER JOIN bots b ON b.id = d.bot_id
            WHERE b.organization_id = :org_doc)";
            $params[':org_doc'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['billing_inv']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('inv-', bi.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                NULL AS bot_id,
                CONVERT('Usage & Billing Alert' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        'Invoice #', bi.invoice_number,
                        ' for ', COALESCE(bi.plan_name, 'Subscription'),
                        ' (₹', ROUND(bi.total_inr, 2), ') is ', bi.status, '.'
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/billing/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                bi.created_at
            FROM billing_invoices bi
            WHERE bi.organization_id = :org_inv)";
            $params[':org_inv'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['billing_audit']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('audit-bill-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                NULL AS bot_id,
                CONVERT('Usage & Billing Alert' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CASE
                        WHEN al.action = 'billing.subscription_upgraded' THEN 'Subscription plan upgraded successfully.'
                        WHEN al.action = 'billing.plan_switched_free' THEN 'Subscription plan switched to Free tier.'
                        WHEN al.action = 'billing.subscription_cancel_requested' THEN 'Subscription cancellation requested.'
                        WHEN al.action = 'billing.subscription_reactivated' THEN 'Subscription plan reactivated.'
                        WHEN al.action = 'billing.payment_signature_failed' THEN 'Billing payment signature verification failed.'
                        ELSE CONCAT('Billing activity: ', al.action)
                    END
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/billing/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                al.created_at
            FROM audit_logs al
            WHERE al.organization_id = :org_bill AND al.action LIKE 'billing.%')";
            $params[':org_bill'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['sec_audit']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('audit-sec-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                NULL AS bot_id,
                CONVERT('Team & Security Update' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CASE
                        WHEN al.action = 'security.password_changed' THEN 'Account security password was changed.'
                        WHEN al.action = 'team.member_invited' THEN 'A new team member invitation was dispatched.'
                        WHEN al.action = 'team.invitation_accepted' THEN 'A new team member accepted invitation and joined.'
                        WHEN al.action = 'team.invitation_resent' THEN 'Team member invitation was resent.'
                        WHEN al.action = 'team.invitation_revoked' THEN 'Team invitation was revoked.'
                        WHEN al.action = 'team.member_removed' THEN 'A member was removed from organization.'
                        WHEN al.action = 'team.member_role_updated' THEN 'Team member role or permissions were updated.'
                        WHEN al.action = 'team.availability_updated' THEN 'Team availability or capacity setting updated.'
                        WHEN al.action = 'profile.updated' THEN 'Organization profile details were updated.'
                        WHEN al.action = 'organization_settings.updated' THEN 'Organization settings were modified.'
                        WHEN al.action = 'notifications.updated' THEN 'Notification preferences were updated.'
                        ELSE CONCAT('Security & team update: ', al.action)
                    END
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/settings/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                al.created_at
            FROM audit_logs al
            WHERE al.organization_id = :org_sec
              AND (al.action LIKE 'team.%' OR al.action LIKE 'security.%' OR al.action LIKE 'profile.%' OR al.action LIKE 'organization_settings.%'))";
            $params[':org_sec'] = [$organizationId, PDO::PARAM_INT];
        }

        if ($permFlags['delreq']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('delreq-', adr.id, '-', adr.status) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                NULL AS conversation_id,
                NULL AS bot_id,
                CONVERT(
                    CASE
                        WHEN adr.status = 'approved' THEN 'Deletion Request Approved'
                        WHEN adr.status = 'rejected' THEN 'Deletion Request Rejected'
                        WHEN adr.status = 'cancelled' THEN 'Deletion Request Cancelled'
                        ELSE 'Deletion Request Submitted'
                    END
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        'Your ',
                        CASE WHEN adr.scope = 'organization_workspace' THEN 'workspace' ELSE 'account' END,
                        ' deletion request is ',
                        CASE
                            WHEN adr.status = 'approved' THEN 'Approved'
                            WHEN adr.status = 'rejected' THEN 'Rejected'
                            WHEN adr.status = 'cancelled' THEN 'Cancelled'
                            WHEN adr.status = 'under_review' THEN 'Under Review'
                            ELSE 'Pending'
                        END,
                        CASE
                            WHEN adr.review_notes IS NOT NULL AND TRIM(adr.review_notes) != '' THEN CONCAT(' — ', TRIM(adr.review_notes))
                            ELSE '.'
                        END
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/settings/#privacy' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                COALESCE(adr.reviewed_at, adr.created_at) AS created_at
            FROM account_deletion_requests adr
            WHERE adr.organization_id = :org_delreq)";
            $params[':org_delreq'] = [$organizationId, PDO::PARAM_INT];
        }

        // Branch 9: Personal Conversation Assignment (private to the assigned recipient only)
        if ($isActiveMember && $permFlags['convo_manage']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('assign-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('conversation' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('conversation_assigned' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                c.id AS conversation_id,
                c.bot_id AS bot_id,
                CONVERT('Conversation Assigned to You' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        'Conversation #', c.id,
                        ' on ', COALESCE(b.name, 'AI Agent'),
                        ' was assigned to you.'
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT(CONCAT('/dashboard/conversations/?conversation_id=', c.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                al.created_at
            FROM audit_logs al
            INNER JOIN conversations c ON c.id = al.resource_id AND c.deleted_at IS NULL
            INNER JOIN bots b ON b.id = c.bot_id AND b.organization_id = al.organization_id
            WHERE al.organization_id = :org_assign
              AND al.action = 'conversation.assigned'
              AND CAST(JSON_UNQUOTE(JSON_EXTRACT(al.metadata, '$.assigned_user_id')) AS UNSIGNED) = :assign_uid)";
            $params[':org_assign'] = [$organizationId, PDO::PARAM_INT];
            $params[':assign_uid'] = [$userId, PDO::PARAM_INT];
        }

        // Branch 10: Unassigned Human Handover (eligible available agents & managers + Bot Option B)
        if ($isAvailableMember && $permFlags['convo_manage']) {
            $branches[] = "(SELECT
                CONVERT(CONCAT('unassigned-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('conversation' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('conversation_unassigned_handover' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category,
                c.id AS conversation_id,
                c.bot_id AS bot_id,
                CONVERT('Unassigned Human Handover' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        'Conversation #', c.id,
                        ' on ', COALESCE(b.name, 'AI Agent'),
                        ' requires human support (all agents unavailable or at capacity).'
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT(CONCAT('/dashboard/conversations/?conversation_id=', c.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                al.created_at
            FROM audit_logs al
            INNER JOIN conversations c ON c.id = al.resource_id AND c.deleted_at IS NULL
            INNER JOIN bots b ON b.id = c.bot_id AND b.organization_id = al.organization_id
            WHERE al.organization_id = :org_unassign
              AND al.action = 'conversation.unassigned_human_queue'
              AND JSON_CONTAINS(JSON_EXTRACT(al.metadata, '$.recipient_user_ids'), CAST(:unassign_uid_json AS JSON)))";
            $params[':org_unassign'] = [$organizationId, PDO::PARAM_INT];
            $params[':unassign_uid_json'] = [json_encode($userId), PDO::PARAM_STR];
        }

        if (empty($branches)) {
            return [
                'success' => true,
                'unread_count' => 0,
                'total_count' => 0,
                'has_more' => false,
                'notifications' => [],
            ];
        }

        $unionSql = implode("\n UNION ALL \n", $branches);
        $sql = "SELECT * FROM ({$unionSql}) AS all_notifications ORDER BY created_at DESC, id DESC LIMIT 300";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $ph => [$val, $pType]) {
            $stmt->bindValue($ph, $val, $pType);
        }
        $stmt->execute();
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Enforce live Bot Assignment Option B on unassigned handover notifications
        $botAccessCache = [];
        $visibleItems = [];
        $unreadItems = [];

        foreach ($rawRows as $row) {
            if (($row['category'] ?? '') === 'conversation_unassigned_handover' && !empty($row['bot_id'])) {
                $bId = (int) $row['bot_id'];
                if (!array_key_exists($bId, $botAccessCache)) {
                    $botAccessCache[$bId] = TeamService::canMemberAccessBot($pdo, $organizationId, $userId, $bId);
                }
                if (!$botAccessCache[$bId]) {
                    continue;
                }
            }

            $id = (string) $row['id'];
            $createdAt = (string) $row['created_at'];
            $isUnread = self::isItemUnread($id, $createdAt, $state);
            $ts = strtotime($createdAt . ' UTC');
            if ($ts === false) {
                $ts = strtotime($createdAt) ?: time();
            }

            $item = [
                'id' => $id,
                'type' => (string) $row['type'],
                'category' => (string) ($row['category'] ?? $row['type']),
                'conversation_id' => $row['conversation_id'] !== null ? (int) $row['conversation_id'] : null,
                'title' => (string) $row['title'],
                'description' => (string) $row['description'],
                'link' => (string) $row['link'],
                'created_at' => $createdAt,
                'time_ago' => self::formatRelativeTimeAgo($ts),
                'unread' => $isUnread,
            ];

            $visibleItems[] = $item;
            if ($isUnread) {
                $unreadItems[] = $item;
            }
        }

        $totalCount = count($visibleItems);
        $unreadCount = count($unreadItems);
        $pool = $unreadOnly ? $unreadItems : $visibleItems;
        $paged = array_slice($pool, $offset, $limit);
        $hasMore = ($offset + count($paged)) < count($pool);

        return [
            'success' => true,
            'unread_count' => $unreadCount,
            'total_count' => $totalCount,
            'has_more' => $hasMore,
            'notifications' => $paged,
        ];
    }

    /**
     * Find a visible notification item for this user/organization (returns null for private/cross-tenant/nonexistent IDs).
     *
     * @return array<string, mixed>|null
     */
    public static function findVisibleNotification(PDO $pdo, int $organizationId, int $userId, string $notifId): ?array
    {
        $cleanId = trim($notifId);
        if ($cleanId === '' || strlen($cleanId) > 120) {
            return null;
        }

        // Reuse strict org + recipient + permission filter
        $list = self::listForUser($pdo, $organizationId, $userId, 50, 0, false);
        foreach ($list['notifications'] ?? [] as $item) {
            if ((string) ($item['id'] ?? '') === $cleanId) {
                return $item;
            }
        }

        // If outside top-50 visible slice, verify in larger window (still strictly user/org-scoped)
        if (($list['total_count'] ?? 0) > 50) {
            // Re-run bounded ID lookup via PDO without truncating unread items
            return self::findVisibleNotificationByOffsetScan($pdo, $organizationId, $userId, $cleanId);
        }

        return null;
    }

    private static function findVisibleNotificationByOffsetScan(PDO $pdo, int $organizationId, int $userId, string $cleanId): ?array
    {
        $offset = 50;
        while ($offset < 300) {
            $batch = self::listForUser($pdo, $organizationId, $userId, 50, $offset, false);
            $items = $batch['notifications'] ?? [];
            foreach ($items as $item) {
                if ((string) ($item['id'] ?? '') === $cleanId) {
                    return $item;
                }
            }
            if (empty($batch['has_more'])) {
                break;
            }
            $offset += 50;
        }
        return null;
    }

    /**
     * Perform personal read/unread update strictly scoped to current user & organization.
     *
     * @return array<string, mixed>
     */
    public static function updateReadState(
        PDO $pdo,
        int $organizationId,
        int $userId,
        string $action,
        string $notifId = ''
    ): array {
        $upsertStmt = $pdo->prepare(
            "INSERT INTO user_notification_reads (user_id, organization_id, last_read_at, read_ids)
             VALUES (?, ?, NULL, '[]')
             ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP"
        );
        $upsertStmt->execute([$userId, $organizationId]);

        if ($action === 'mark_all_read') {
            $pdo->prepare(
                "UPDATE user_notification_reads
                 SET last_read_at = UTC_TIMESTAMP(), read_ids = '[]'
                 WHERE user_id = ? AND organization_id = ?"
            )->execute([$userId, $organizationId]);

            return ['success' => true, 'unread_count' => 0, 'http_code' => 200];
        }

        if (!in_array($action, ['mark_read', 'mark_unread'], true) || trim($notifId) === '') {
            return ['success' => false, 'error' => 'Invalid action', 'http_code' => 400];
        }

        $targetItem = self::findVisibleNotification($pdo, $organizationId, $userId, $notifId);
        if ($targetItem === null) {
            return ['success' => false, 'error' => 'Notification not found', 'http_code' => 404];
        }

        $selStmt = $pdo->prepare(
            'SELECT last_read_at, read_ids FROM user_notification_reads WHERE user_id = ? AND organization_id = ? LIMIT 1'
        );
        $selStmt->execute([$userId, $organizationId]);
        $row = $selStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $state = self::parseReadState($row);

        $readIds = $state['read_ids'];
        $unreadIds = $state['unread_ids'];

        $createdTs = strtotime((string) $targetItem['created_at'] . ' UTC');
        if ($createdTs === false) {
            $createdTs = strtotime((string) $targetItem['created_at']) ?: time();
        }

        if ($action === 'mark_read') {
            $unreadIds = array_values(array_filter($unreadIds, static fn(string $x): bool => $x !== $notifId));
            if ($state['last_read_at'] === null || $createdTs > $state['last_read_at']) {
                if (!in_array($notifId, $readIds, true)) {
                    $readIds[] = $notifId;
                }
            }
        } else {
            // mark_unread
            $readIds = array_values(array_filter($readIds, static fn(string $x): bool => $x !== $notifId));
            if ($state['last_read_at'] !== null && $createdTs <= $state['last_read_at']) {
                if (!in_array($notifId, $unreadIds, true)) {
                    $unreadIds[] = $notifId;
                }
            }
        }

        $mergedTokens = [];
        foreach (array_slice($readIds, -150) as $rid) {
            $mergedTokens[] = $rid;
        }
        foreach (array_slice($unreadIds, -50) as $uidTok) {
            $mergedTokens[] = '!' . $uidTok;
        }

        $pdo->prepare(
            'UPDATE user_notification_reads SET read_ids = ? WHERE user_id = ? AND organization_id = ?'
        )->execute([json_encode($mergedTokens, JSON_UNESCAPED_SLASHES), $userId, $organizationId]);

        $fresh = self::listForUser($pdo, $organizationId, $userId, 1, 0, true);
        return [
            'success' => true,
            'unread' => ($action === 'mark_unread'),
            'unread_count' => (int) ($fresh['unread_count'] ?? 0),
            'http_code' => 200,
        ];
    }

    public static function formatRelativeTimeAgo(int $timestamp): string
    {
        $diff = max(0, time() - $timestamp);
        if ($diff < 60) {
            return 'Just now';
        }
        if ($diff < 3600) {
            $mins = (int) floor($diff / 60);
            return "{$mins} minute" . ($mins > 1 ? 's' : '') . ' ago';
        }
        if ($diff < 86400) {
            $hours = (int) floor($diff / 3600);
            return "{$hours} hour" . ($hours > 1 ? 's' : '') . ' ago';
        }
        if ($diff < 604800) {
            $days = (int) floor($diff / 86400);
            return "{$days} day" . ($days > 1 ? 's' : '') . ' ago';
        }
        return date('M j, Y', $timestamp);
    }
}
