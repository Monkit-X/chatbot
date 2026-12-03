<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    AdminAuth::requireLogin();

    $pdo = Database::getConnection();
    $adminId = AdminAuth::adminId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // Handle POST: Mark notifications as read for this admin
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $action = $input['action'] ?? '';
        $notifId = trim((string)($input['id'] ?? ''));

        // Ensure admin_notification_reads record exists
        $upsertStmt = $pdo->prepare(
            "INSERT INTO admin_notification_reads (admin_id, last_read_at, read_ids)
             VALUES (?, CURRENT_TIMESTAMP, '[]')
             ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP"
        );
        $upsertStmt->execute([$adminId]);

        if ($action === 'mark_all_read') {
            $updateStmt = $pdo->prepare(
                "UPDATE admin_notification_reads 
                 SET last_read_at = CURRENT_TIMESTAMP, read_ids = '[]'
                 WHERE admin_id = ?"
            );
            $updateStmt->execute([$adminId]);

            echo json_encode(['success' => true, 'unread_count' => 0]);
            exit;
        }

        if ($action === 'mark_read' && $notifId !== '') {
            $selectStmt = $pdo->prepare(
                "SELECT read_ids FROM admin_notification_reads WHERE admin_id = ?"
            );
            $selectStmt->execute([$adminId]);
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
                if (count($currentIds) > 200) {
                    $currentIds = array_slice($currentIds, -200);
                }
                $updateStmt = $pdo->prepare(
                    "UPDATE admin_notification_reads 
                     SET read_ids = ? 
                     WHERE admin_id = ?"
                );
                $updateStmt->execute([json_encode($currentIds), $adminId]);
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

    // 1. Fetch Read State for Current Admin
    $readStmt = $pdo->prepare(
        "SELECT last_read_at, read_ids FROM admin_notification_reads WHERE admin_id = ? LIMIT 1"
    );
    $readStmt->execute([$adminId]);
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

    // 2. Fetch Aggregated Dynamic Platform Notifications
    $sql = "
        SELECT * FROM (
            (SELECT 
                CONVERT(CONCAT('tenant-', o.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('tenant' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('New Tenant Registered' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT('Organization \"', o.name, '\" joined the platform.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT(CONCAT('/admin/tenants/detail.html?id=', o.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                o.created_at
            FROM organizations o)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('ticket-', st.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('ticket' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT(
                    CASE 
                        WHEN st.priority = 'urgent' THEN 'Urgent Support Ticket'
                        WHEN st.priority = 'high' THEN 'High Priority Ticket'
                        ELSE 'New Support Ticket'
                    END 
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT('[', st.ticket_number, '] ', st.subject, ' (', st.status, ') from ', COALESCE(o.name, 'Tenant')) 
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/admin/support/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                st.created_at
            FROM support_tickets st
            LEFT JOIN organizations o ON o.id = st.organization_id)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('inv-', bi.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('billing' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('Billing Invoice Event' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT('Invoice #', bi.invoice_number, ' for ', COALESCE(o.name, 'Tenant'), ' (₹', ROUND(bi.total_inr, 2), ') is ', bi.status, '.')
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/admin/billing/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                bi.created_at
            FROM billing_invoices bi
            LEFT JOIN organizations o ON o.id = bi.organization_id)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('agent-', b.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('agent' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('New AI Agent' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT('Agent \"', b.name, '\" created by ', COALESCE(o.name, 'Tenant'), '.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/admin/agents/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                b.created_at
            FROM bots b
            LEFT JOIN organizations o ON o.id = b.organization_id)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('user-', u.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('user' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('New Platform User' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(CONCAT(u.name, ' (', u.email, ') registered on platform.') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/admin/users/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                u.created_at
            FROM users u)

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('audit-', al.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT('System Security Alert' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CASE 
                        WHEN al.action = 'security.password_changed' THEN 'User password change was performed.'
                        WHEN al.action = 'admin_change_password' THEN 'Admin credentials change occurred.'
                        WHEN al.action = 'admin_tenant_suspended' THEN 'A tenant account was suspended.'
                        WHEN al.action = 'billing.payment_signature_failed' THEN 'Warning: Payment signature failure detected.'
                        WHEN al.action = 'admin_invite_sub_admin' THEN 'A new Sub Admin was invited to platform.'
                        ELSE CONCAT('System activity: ', al.action)
                    END 
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/admin/audit/' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                al.created_at
            FROM audit_logs al
            WHERE al.action IN ('security.password_changed', 'admin_change_password', 'admin_tenant_suspended', 'admin_tenant_delete', 'billing.payment_signature_failed', 'admin_invite_sub_admin', 'admin_remove_sub_admin', 'admin_override_subscription_status'))

            UNION ALL

            (SELECT 
                CONVERT(CONCAT('delreq-', adr.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id,
                CONVERT('security' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS type,
                CONVERT(
                    CASE 
                        WHEN adr.scope = 'organization_workspace' THEN 'Workspace Deletion Request'
                        ELSE 'Account Deletion Request'
                    END
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS title,
                CONVERT(
                    CONCAT(
                        COALESCE(NULLIF(TRIM(u.name), ''), u.email, 'Customer'),
                        ' requested ',
                        CASE WHEN adr.scope = 'organization_workspace' THEN 'workspace' ELSE 'account' END,
                        ' deletion for ',
                        COALESCE(o.name, 'Tenant'),
                        ' (', adr.status, ').'
                    )
                    USING utf8mb4
                ) COLLATE utf8mb4_unicode_ci AS description,
                CONVERT('/admin/tenants/?open_deletion_queue=1' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS link,
                adr.created_at
            FROM account_deletion_requests adr
            LEFT JOIN organizations o ON o.id = adr.organization_id
            LEFT JOIN users u ON u.id = adr.requested_by_user_id)
        ) AS admin_notifications
    ";

    if ($unreadOnly && $lastReadStr !== null) {
        $sql .= " WHERE created_at > :last_read_filter ";
    }

    $sql .= " ORDER BY created_at DESC LIMIT :limit OFFSET :offset";

    $stmt = $pdo->prepare($sql);
    if ($unreadOnly && $lastReadStr !== null) {
        $stmt->bindValue(':last_read_filter', $lastReadStr, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Count total notifications
    $countSql = "
        SELECT 
            (SELECT COUNT(*) FROM organizations) +
            (SELECT COUNT(*) FROM support_tickets) +
            (SELECT COUNT(*) FROM billing_invoices) +
            (SELECT COUNT(*) FROM bots) +
            (SELECT COUNT(*) FROM users) +
            (SELECT COUNT(*) FROM audit_logs WHERE action IN ('security.password_changed', 'admin_change_password', 'admin_tenant_suspended', 'admin_tenant_delete', 'billing.payment_signature_failed', 'admin_invite_sub_admin', 'admin_remove_sub_admin', 'admin_override_subscription_status')) +
            (SELECT COUNT(*) FROM account_deletion_requests)
        AS total_count
    ";
    $totalCount = (int)($pdo->query($countSql)->fetchColumn() ?: 0);

    // 4. Calculate accurate total unread count
    $totalUnreadCount = 0;
    if ($lastReadStr === null) {
        $totalUnreadCount = max(0, $totalCount - count($readIds));
    } else {
        $unreadCountSql = "
            SELECT 
                (SELECT COUNT(*) FROM organizations WHERE created_at > :lr1) +
                (SELECT COUNT(*) FROM support_tickets WHERE created_at > :lr2) +
                (SELECT COUNT(*) FROM billing_invoices WHERE created_at > :lr3) +
                (SELECT COUNT(*) FROM bots WHERE created_at > :lr4) +
                (SELECT COUNT(*) FROM users WHERE created_at > :lr5) +
                (SELECT COUNT(*) FROM audit_logs WHERE action IN ('security.password_changed', 'admin_change_password', 'admin_tenant_suspended', 'admin_tenant_delete', 'billing.payment_signature_failed', 'admin_invite_sub_admin', 'admin_remove_sub_admin', 'admin_override_subscription_status') AND created_at > :lr6) +
                (SELECT COUNT(*) FROM account_deletion_requests WHERE created_at > :lr7)
            AS unread_count
        ";
        $uStmt = $pdo->prepare($unreadCountSql);
        $uStmt->bindValue(':lr1', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr2', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr3', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr4', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr5', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr6', $lastReadStr, PDO::PARAM_STR);
        $uStmt->bindValue(':lr7', $lastReadStr, PDO::PARAM_STR);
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
            continue;
        }

        $notifications[] = [
            'id' => $row['id'],
            'type' => $row['type'],
            'title' => $row['title'],
            'description' => $row['description'],
            'link' => $row['link'],
            'created_at' => $row['created_at'],
            'time_ago' => formatAdminTimeAgo($createdTimestamp),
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

function formatAdminTimeAgo(int $timestamp): string {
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

