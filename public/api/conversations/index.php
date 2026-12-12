<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.view');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    // 1. Calculate live dynamic counts strictly scoped by customer organization
    $countsStmt = $pdo->prepare(
        "SELECT 
            COUNT(c.id) AS count_all,
            COUNT(CASE WHEN c.status = 'open' THEN 1 END) AS count_open,
            COUNT(CASE WHEN c.status = 'resolved' THEN 1 END) AS count_resolved,
            COUNT(CASE WHEN c.assigned_user_id IS NULL THEN 1 END) AS count_unassigned,
            COUNT(CASE WHEN c.status = 'human' OR (c.status = 'open' AND c.assigned_user_id IS NOT NULL) THEN 1 END) AS count_human,
            COUNT(CASE WHEN l.id IS NOT NULL THEN 1 END) AS count_leads,
            COUNT(CASE WHEN c.is_read = 0 THEN 1 END) AS count_unread
         FROM conversations c
         INNER JOIN bots b ON b.id = c.bot_id
         LEFT JOIN (
             SELECT conversation_id, MAX(id) AS id 
             FROM leads 
             WHERE conversation_id IS NOT NULL 
             GROUP BY conversation_id
         ) l ON l.conversation_id = c.id
         WHERE b.organization_id = ?
           AND c.deleted_at IS NULL"
    );
    $countsStmt->execute([$organizationId]);
    $countsRow = $countsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $counts = [
        'all' => (int)($countsRow['count_all'] ?? 0),
        'open' => (int)($countsRow['count_open'] ?? 0),
        'resolved' => (int)($countsRow['count_resolved'] ?? 0),
        'unassigned' => (int)($countsRow['count_unassigned'] ?? 0),
        'human' => (int)($countsRow['count_human'] ?? 0),
        'leads' => (int)($countsRow['count_leads'] ?? 0),
        'unread' => (int)($countsRow['count_unread'] ?? 0)
    ];

    // 2. Build filtered conversations query
    $whereConditions = ['b.organization_id = :org_id', 'c.deleted_at IS NULL'];
    $params = [':org_id' => $organizationId];

    // Tab filter
    $tab = isset($_GET['tab']) ? strtolower(trim((string)$_GET['tab'])) : 'all';
    if ($tab === 'open') {
        $whereConditions[] = "c.status = 'open'";
    } elseif ($tab === 'resolved') {
        $whereConditions[] = "c.status = 'resolved'";
    } elseif ($tab === 'unassigned') {
        $whereConditions[] = "c.assigned_user_id IS NULL";
    } elseif ($tab === 'human') {
        $whereConditions[] = "(c.status = 'human' OR (c.status = 'open' AND c.assigned_user_id IS NOT NULL))";
    } elseif ($tab === 'leads') {
        $whereConditions[] = "lead_sub.id IS NOT NULL";
    } elseif ($tab === 'unread') {
        $whereConditions[] = "c.is_read = 0";
    }

    // Sort order (whitelisted)
    $sort = isset($_GET['sort']) ? strtolower(trim((string)$_GET['sort'])) : 'newest';
    $orderBySql = match ($sort) {
        'oldest' => 'c.updated_at ASC, c.id ASC',
        'unread' => 'c.is_read ASC, c.updated_at DESC, c.id DESC',
        default => 'c.updated_at DESC, c.id DESC',
    };

    // Channel filter
    $channel = isset($_GET['channel']) ? strtolower(trim((string)$_GET['channel'])) : 'all';
    if ($channel !== '' && $channel !== 'all') {
        if ($channel === 'website' || $channel === 'widget') {
            $whereConditions[] = "(c.channel = 'website' OR (c.channel IS NULL AND (lead_sub.source_str IS NULL OR lead_sub.source_str IN ('widget', 'website', 'website chat'))))";
        } elseif ($channel === 'whatsapp') {
            $whereConditions[] = "(c.channel = 'whatsapp' OR lead_sub.source_str LIKE '%whatsapp%')";
        } elseif ($channel === 'telegram') {
            $whereConditions[] = "(c.channel = 'telegram' OR lead_sub.source_str LIKE '%telegram%')";
        } elseif ($channel === 'messenger' || $channel === 'facebook') {
            $whereConditions[] = "(c.channel = 'messenger' OR lead_sub.source_str LIKE '%facebook%' OR lead_sub.source_str LIKE '%messenger%')";
        } else {
            $whereConditions[] = "(c.channel = :channel_param OR lead_sub.source_str LIKE :channel_param_like)";
            $params[':channel_param'] = $channel;
            $params[':channel_param_like'] = '%' . $channel . '%';
        }
    }

    // Search filter
    $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
    if ($search !== '') {
        $whereConditions[] = "(
            c.title LIKE :search_param
            OR c.external_chat_id LIKE :search_param
            OR ct.name LIKE :search_param
            OR ct.email LIKE :search_param
            OR ct.phone LIKE :search_param
            OR lead_sub.name LIKE :search_param
            OR lead_sub.email LIKE :search_param
            OR lead_sub.phone LIKE :search_param
            OR b.name LIKE :search_param
        )";
        $params[':search_param'] = '%' . $search . '%';
    }

    $whereSql = implode(' AND ', $whereConditions);

    $limitSql = '';
    if (isset($_GET['limit']) && is_numeric($_GET['limit'])) {
        $limit = max(1, min(100, (int)$_GET['limit']));
        $limitSql = " LIMIT {$limit}";
    }

    $sql = "
        SELECT
            c.id,
            c.bot_id,
            b.name AS bot_name,
            c.session_id,
            c.external_chat_id,
            c.contact_id,
            c.title,
            c.status,
            c.is_read,
            c.has_negative_feedback,
            c.negative_feedback_count,
            c.assigned_user_id,
            u.name AS assigned_user_name,
            CASE 
                WHEN ct.name IS NOT NULL AND TRIM(ct.name) != '' THEN TRIM(ct.name)
                WHEN lead_sub.id IS NOT NULL AND lead_sub.name IS NOT NULL AND TRIM(lead_sub.name) != '' 
                    THEN TRIM(lead_sub.name)
                ELSE 'Unknown Visitor'
            END AS customer_name,
            CASE 
                WHEN (ct.id IS NOT NULL AND TRIM(COALESCE(ct.name, ct.email, ct.phone, '')) != '')
                     OR lead_sub.id IS NOT NULL
                    THEN 1
                ELSE 0
            END AS is_identified,
            CASE 
                WHEN lead_sub.id IS NOT NULL THEN 1 
                ELSE 0 
            END AS has_lead,
            lead_sub.id AS lead_id,
            COALESCE(ct.email, lead_sub.email) AS lead_email,
            COALESCE(ct.phone, lead_sub.phone) AS lead_phone,
            ct.source AS contact_source,
            ct.company AS contact_company,
            lead_sub.lead_score,
            lead_sub.status AS lead_status,
            CASE
                WHEN c.channel = 'whatsapp' THEN 'WhatsApp'
                WHEN c.channel = 'telegram' THEN 'Telegram'
                WHEN c.channel = 'instagram' THEN 'Instagram'
                WHEN c.channel = 'messenger' THEN 'Facebook Messenger'
                WHEN c.channel = 'website' THEN 'Website Chat'
                ELSE COALESCE(lead_sub.channel_formatted, 'Website Chat')
            END AS channel,
            c.channel AS channel_type,
            c.window_expires_at,
            c.created_at,
            c.updated_at,
            COUNT(m.id) AS message_count,
            (
                SELECT m2.content
                FROM messages m2
                WHERE m2.conversation_id = c.id
                ORDER BY m2.id DESC
                LIMIT 1
            ) AS latest_message,
            (
                SELECT m3.role
                FROM messages m3
                WHERE m3.conversation_id = c.id
                ORDER BY m3.id DESC
                LIMIT 1
            ) AS latest_message_role
        FROM conversations c
        INNER JOIN bots b
            ON b.id = c.bot_id
        LEFT JOIN contacts ct
            ON ct.id = c.contact_id
        LEFT JOIN (
            SELECT 
                l1.conversation_id,
                l1.id,
                l1.name,
                l1.email,
                l1.phone,
                l1.lead_score,
                l1.status,
                JSON_UNQUOTE(JSON_EXTRACT(l1.metadata, '$.source')) AS source_str,
                CASE 
                    WHEN JSON_UNQUOTE(JSON_EXTRACT(l1.metadata, '$.source')) LIKE '%whatsapp%' THEN 'WhatsApp'
                    WHEN JSON_UNQUOTE(JSON_EXTRACT(l1.metadata, '$.source')) LIKE '%instagram%' THEN 'Instagram'
                    WHEN JSON_UNQUOTE(JSON_EXTRACT(l1.metadata, '$.source')) LIKE '%facebook%' THEN 'Facebook'
                    WHEN JSON_UNQUOTE(JSON_EXTRACT(l1.metadata, '$.source')) LIKE '%telegram%' THEN 'Telegram'
                    ELSE 'Website Chat'
                END AS channel_formatted
            FROM leads l1
            INNER JOIN (
                SELECT conversation_id, MAX(id) AS max_id
                FROM leads
                WHERE conversation_id IS NOT NULL
                GROUP BY conversation_id
            ) l2 ON l1.id = l2.max_id
        ) lead_sub ON lead_sub.conversation_id = c.id
        LEFT JOIN users u
            ON u.id = c.assigned_user_id
        LEFT JOIN messages m
            ON m.conversation_id = c.id
        WHERE {$whereSql}
        GROUP BY
            c.id,
            c.bot_id,
            b.name,
            c.channel,
            c.session_id,
            c.external_chat_id,
            c.contact_id,
            ct.id,
            ct.name,
            ct.email,
            ct.phone,
            ct.source,
            ct.company,
            c.title,
            c.status,
            c.is_read,
            c.has_negative_feedback,
            c.negative_feedback_count,
            c.assigned_user_id,
            u.name,
            lead_sub.id,
            lead_sub.name,
            lead_sub.email,
            lead_sub.phone,
            lead_sub.lead_score,
            lead_sub.status,
            lead_sub.channel_formatted,
            c.window_expires_at,
            c.created_at,
            c.updated_at
        ORDER BY {$orderBySql}
        {$limitSql}
    ";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();

    $conversations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($conversations as &$conversation) {
        $conversation['id'] = (int)$conversation['id'];
        $conversation['bot_id'] = (int)$conversation['bot_id'];
        $conversation['message_count'] = (int)$conversation['message_count'];
        $conversation['is_read'] = (bool)(int)($conversation['is_read'] ?? 1);
        $conversation['is_identified'] = (bool)(int)($conversation['is_identified'] ?? 0);
        $conversation['has_lead'] = (bool)$conversation['has_lead'];
        $conversation['has_negative_feedback'] = (bool)(int)($conversation['has_negative_feedback'] ?? 0);
        $conversation['negative_feedback_count'] = (int)($conversation['negative_feedback_count'] ?? 0);
        if ($conversation['lead_id'] !== null) {
            $conversation['lead_id'] = (int)$conversation['lead_id'];
        }
        if ($conversation['lead_score'] !== null) {
            $conversation['lead_score'] = (int)$conversation['lead_score'];
        }
    }
    unset($conversation);

    echo json_encode([
        'success' => true,
        'counts' => $counts,
        'conversations' => $conversations
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
