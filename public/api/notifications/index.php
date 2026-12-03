<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('dashboard.view');

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // Handle POST: Mark notifications as read
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $action = $input['action'] ?? '';
        $notifId = trim((string)($input['id'] ?? ''));

        // Ensure user_notification_reads record exists
        $upsertStmt = $pdo->prepare(
            "INSERT INTO user_notification_reads (user_id, organization_id, last_read_at, read_ids)
             VALUES (?, ?, CURRENT_TIMESTAMP, '[]')
             ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP"
        );
        $upsertStmt->execute([$userId, $organizationId]);

        if ($action === 'mark_all_read') {
            $updateStmt = $pdo->prepare(
                "UPDATE user_notification_reads 
                 SET last_read_at = CURRENT_TIMESTAMP, read_ids = '[]'
                 WHERE user_id = ? AND organization_id = ?"
            );
            $updateStmt->execute([$userId, $organizationId]);

            echo json_encode(['success' => true, 'unread_count' => 0]);
            exit;
        }

        if ($action === 'mark_read' && $notifId !== '') {
            $selectStmt = $pdo->prepare(
                "SELECT read_ids FROM user_notification_reads WHERE user_id = ? AND organization_id = ?"
            );
            $selectStmt->execute([$userId, $organizationId]);
            $row = $selectStmt->fetch(PDO::FETCH_ASSOC);
            $currentIds = [];
            if ($row && !empty($row['read_ids'])) {
                $decoded = json_decode($row['read_ids'], true);
                if (is_array($decoded)) {
                    $currentIds = $decoded;
                }
            }

            if (!in_array($notifId, $currentIds, true)) {
                $currentIds[] = $notifId;
                // keep at most 200 IDs
                if (count($currentIds) > 200) {
                    $currentIds = array_slice($currentIds, -200);
                }
                $updateStmt = $pdo->prepare(
                    "UPDATE user_notification_reads 
                     SET read_ids = ? 
                     WHERE user_id = ? AND organization_id = ?"
                );
                $updateStmt->execute([json_encode($currentIds), $userId, $organizationId]);
            }

            echo json_encode(['success' => true]);
            exit;
        }

        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }

    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    // 1. Fetch Read State for Current User
    $readStmt = $pdo->prepare(
        "SELECT last_read_at, read_ids FROM user_notification_reads WHERE user_id = ? AND organization_id = ? LIMIT 1"
    );
    $readStmt->execute([$userId, $organizationId]);
    $readRow = $readStmt->fetch(PDO::FETCH_ASSOC);

    $lastReadAt = null;
    $lastReadStr = null;
    $readIds = [];
    if ($readRow) {
        if (!empty($readRow['last_read_at'])) {
            $lastReadStr = $readRow['last_read_at'];
            $lastReadAt = strtotime($readRow['last_read_at']);
        }
        if (!empty($readRow['read_ids'])) {
            $decoded = json_decode($readRow['read_ids'], true);
            if (is_array($decoded)) {
                $readIds = $decoded;
            }
        }
    }

    $limit = isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 5;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
    $unreadOnly = isset($_GET['unread_only']) ? (bool)(int)$_GET['unread_only'] : false;

    // 2. Fetch Aggregated Dynamic Notifications across all 6 core categories
    // Uses CONVERT(... USING utf8mb4) COLLATE utf8mb4_unicode_ci to guarantee uniform collation across UNION branches
    $sql = "
        SELECT * FROM (
            (SELECT 
                CONVERT(CONCAT('lead-', l.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('lead' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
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
            WHERE b.organization_id = :org_id1)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('convo-', c.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('conversation' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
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
            WHERE b.organization_id = :org_id2)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('agent-', b.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('agent' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('AI Agent Status' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT('AI Agent \"', b.name, '\" is configured and ', b.status, '.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/agents/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                b.created_at
            FROM bots b
            WHERE b.organization_id = :org_id3)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('doc-', d.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('document' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('Knowledge Base Update' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT('Document \"', d.name, '\" is ', LOWER(COALESCE(d.status, 'ready')), '.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/dashboard/knowledge/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                d.created_at
            FROM documents d
            INNER JOIN bots b ON b.id = d.bot_id
            WHERE b.organization_id = :org_id4)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('inv-', bi.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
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
            WHERE bi.organization_id = :org_id5)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('audit-bill-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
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
            WHERE al.organization_id = :org_id6 AND al.action LIKE 'billing.%')

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('audit-sec-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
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
            WHERE al.organization_id = :org_id7 
              AND (al.action LIKE 'team.%' OR al.action LIKE 'security.%' OR al.action LIKE 'profile.%' OR al.action LIKE 'organization_settings.%'))

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('delreq-', adr.id, '-', adr.status) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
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
            WHERE adr.organization_id = :org_id8)
        ) AS all_notifications
    ";

    if ($unreadOnly && $lastReadStr !== null) {
        $sql .= " WHERE created_at > :last_read_filter ";
    }

    $sql .= " ORDER BY created_at DESC LIMIT :limit OFFSET :offset";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':org_id1', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id2', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id3', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id4', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id5', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id6', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id7', $organizationId, PDO::PARAM_INT);
    $stmt->bindValue(':org_id8', $organizationId, PDO::PARAM_INT);
    if ($unreadOnly && $lastReadStr !== null) {
        $stmt->bindValue(':last_read_filter', $lastReadStr, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Count total notifications to calculate total_count and has_more
    $countSql = "
        SELECT 
            (SELECT COUNT(*) FROM leads l INNER JOIN bots b ON b.id = l.bot_id WHERE b.organization_id = :org_c1) +
            (SELECT COUNT(*) FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = :org_c2) +
            (SELECT COUNT(*) FROM documents d INNER JOIN bots b ON b.id = d.bot_id WHERE b.organization_id = :org_c3) +
            (SELECT COUNT(*) FROM bots b WHERE b.organization_id = :org_c4) +
            (SELECT COUNT(*) FROM billing_invoices bi WHERE bi.organization_id = :org_c5) +
            (SELECT COUNT(*) FROM audit_logs al WHERE al.organization_id = :org_c6 AND al.action LIKE 'billing.%') +
            (SELECT COUNT(*) FROM audit_logs al WHERE al.organization_id = :org_c7 AND (al.action LIKE 'team.%' OR al.action LIKE 'security.%' OR al.action LIKE 'profile.%' OR al.action LIKE 'organization_settings.%')) +
            (SELECT COUNT(*) FROM account_deletion_requests adr WHERE adr.organization_id = :org_c8)
        AS total_count
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->bindValue(':org_c1', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c2', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c3', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c4', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c5', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c6', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c7', $organizationId, PDO::PARAM_INT);
    $countStmt->bindValue(':org_c8', $organizationId, PDO::PARAM_INT);
    $countStmt->execute();
    $totalCount = (int)($countStmt->fetchColumn() ?: 0);

    // 4. Calculate accurate total unread count
    $totalUnreadCount = 0;
    if ($lastReadStr === null) {
        $totalUnreadCount = max(0, $totalCount - count($readIds));
    } else {
        $unreadCountSql = "
            SELECT 
                (SELECT COUNT(*) FROM leads l INNER JOIN bots b ON b.id = l.bot_id WHERE b.organization_id = :u_c1 AND l.created_at > :lr1) +
                (SELECT COUNT(*) FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = :u_c2 AND c.created_at > :lr2) +
                (SELECT COUNT(*) FROM documents d INNER JOIN bots b ON b.id = d.bot_id WHERE b.organization_id = :u_c3 AND d.created_at > :lr3) +
                (SELECT COUNT(*) FROM bots b WHERE b.organization_id = :u_c4 AND b.created_at > :lr4) +
                (SELECT COUNT(*) FROM billing_invoices bi WHERE bi.organization_id = :u_c5 AND bi.created_at > :lr5) +
                (SELECT COUNT(*) FROM audit_logs al WHERE al.organization_id = :u_c6 AND al.action LIKE 'billing.%' AND al.created_at > :lr6) +
                (SELECT COUNT(*) FROM audit_logs al WHERE al.organization_id = :u_c7 AND (al.action LIKE 'team.%' OR al.action LIKE 'security.%' OR al.action LIKE 'profile.%' OR al.action LIKE 'organization_settings.%') AND al.created_at > :lr7) +
                (SELECT COUNT(*) FROM account_deletion_requests adr WHERE adr.organization_id = :u_c8 AND COALESCE(adr.reviewed_at, adr.created_at) > :lr8)
            AS unread_count
        ";
        $uStmt = $pdo->prepare($unreadCountSql);
        $uStmt->bindValue(':u_c1', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c2', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c3', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c4', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c5', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c6', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c7', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':u_c8', $organizationId, PDO::PARAM_INT);
        $uStmt->bindValue(':lr1', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr2', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr3', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr4', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr5', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr6', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr7', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr8', $lastReadStr, PDO::PARAM_STR);
        $uStmt->execute();
        $rawUnread = (int)($uStmt->fetchColumn() ?: 0);
        $totalUnreadCount = max(0, $rawUnread - count($readIds));
    }

    // 5. Format Notifications
    $notifications = [];

    foreach ($rows as $row) {
        $createdTimestamp = strtotime($row['created_at']);
        $isUnread = true;

        if ($lastReadAt !== null && $createdTimestamp <= $lastReadAt) {
            $isUnread = false;
        }
        if (in_array($row['id'], $readIds, true)) {
            $isUnread = false;
        }

        if ($unreadOnly && !$isUnread) {
            continue; // Skip read items when unread_only requested
        }

        $notifications[] = [
            'id' => $row['id'],
            'type' => $row['type'],
            'title' => $row['title'],
            'description' => $row['description'],
            'link' => $row['link'],
            'created_at' => $row['created_at'],
            'time_ago' => formatRelativeTimeAgo($createdTimestamp),
            'unread' => $isUnread
        ];
    }

    $effectiveTotal = $unreadOnly ? $totalUnreadCount : $totalCount;
    $hasMore = ($offset + count($notifications)) < $effectiveTotal;

    echo json_encode([
        'success' => true,
        'unread_count' => $totalUnreadCount,
        'total_count' => $totalCount,
        'has_more' => $hasMore,
        'notifications' => $notifications
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

function formatRelativeTimeAgo(int $timestamp): string {
    $diff = time() - $timestamp;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) {
        $mins = (int)floor($diff / 60);
        return "{$mins} minute" . ($mins > 1 ? 's' : '') . ' ago';
    }
    if ($diff < 86400) {
        $hours = (int)floor($diff / 3600);
        return "{$hours} hour" . ($hours > 1 ? 's' : '') . ' ago';
    }
    if ($diff < 604800) {
        $days = (int)floor($diff / 86400);
        return "{$days} day" . ($days > 1 ? 's' : '') . ' ago';
    }
    return date('M j, Y', $timestamp);
}
