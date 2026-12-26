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
            COUNT(CASE WHEN c.status = 'human' THEN 1 END) AS count_human,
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
        $whereConditions[] = "c.status = 'human'";
    } elseif ($tab === 'leads') {
        $whereConditions[] = "lead_sub.id IS NOT NULL";
    } elseif ($tab === 'unread') {
        $whereConditions[] = "c.is_read = 0";
    }

    // Sort order (whitelisted)
    $rawSort = isset($_GET['sort']) ? strtolower(trim((string)$_GET['sort'])) : 'newest';
    $sort = in_array($rawSort, ['newest', 'oldest', 'unread'], true) ? $rawSort : 'newest';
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
        } elseif ($channel === 'email') {
            $whereConditions[] = "c.channel IN ('email_gmail', 'email_microsoft', 'email')";
        } else {
            $whereConditions[] = "(c.channel = :channel_param OR lead_sub.source_str LIKE :channel_param_like)";
            $params[':channel_param'] = $channel;
            $params[':channel_param_like'] = '%' . $channel . '%';
        }
    }

    // Search filter
    $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
    if ($search !== '') {
        $searchLike = '%' . $search . '%';
        $searchColumns = [
            'c.title',
            'c.external_chat_id',
            'ct.name',
            'ct.email',
            'ct.phone',
            'lead_sub.name',
            'lead_sub.email',
            'lead_sub.phone',
            'b.name',
        ];
        $searchParts = [];
        foreach ($searchColumns as $idx => $colExpr) {
            $ph = ':search_param_' . ($idx + 1);
            $searchParts[] = "{$colExpr} LIKE {$ph}";
            $params[$ph] = $searchLike;
        }
        $whereConditions[] = '(' . implode(' OR ', $searchParts) . ')';
    }

    // Pagination settings (bounded server-side limit + keyset cursor or page fallback)
    $defaultLimit = 25;
    $maxLimit = 100;
    $limit = $defaultLimit;
    if (isset($_GET['limit']) && $_GET['limit'] !== '') {
        if (!is_numeric($_GET['limit']) || (int)$_GET['limit'] < 1) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid limit parameter.'
            ]);
            exit;
        }
        $limit = max(1, min($maxLimit, (int)$_GET['limit']));
    }

    $rawCursor = isset($_GET['cursor']) ? trim((string)$_GET['cursor']) : '';
    $page = 1;
    if ($rawCursor === '' && isset($_GET['page']) && $_GET['page'] !== '') {
        if (!is_numeric($_GET['page']) || (int)$_GET['page'] < 1) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid page parameter.'
            ]);
            exit;
        }
        $page = max(1, (int)$_GET['page']);
    }

    $whereSql = implode(' AND ', $whereConditions);

    $sharedJoinsSql = "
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
    ";

    $countFilteredStmt = $pdo->prepare("SELECT COUNT(*) {$sharedJoinsSql} WHERE {$whereSql}");
    foreach ($params as $k => $v) {
        $countFilteredStmt->bindValue($k, $v);
    }
    $countFilteredStmt->execute();
    $totalFiltered = (int)$countFilteredStmt->fetchColumn();

    $listWhereConditions = $whereConditions;
    $listParams = $params;
    $paginationMode = 'cursor';
    $offset = 0;

    if ($rawCursor !== '') {
        $b64 = strtr($rawCursor, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decodedCursorJson = base64_decode($b64, true);
        $cursorData = is_string($decodedCursorJson) ? json_decode($decodedCursorJson, true) : null;
        if (
            !is_array($cursorData)
            || ($cursorData['s'] ?? '') !== $sort
            || empty($cursorData['u'])
            || !isset($cursorData['i'])
            || !is_numeric($cursorData['i'])
            || (int)$cursorData['i'] <= 0
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$cursorData['u'])
        ) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid pagination cursor.'
            ]);
            exit;
        }

        $curUpdatedAt = (string)$cursorData['u'];
        $curId = (int)$cursorData['i'];

        if ($sort === 'oldest') {
            $listWhereConditions[] = '(c.updated_at > :cur_u1 OR (c.updated_at = :cur_u2 AND c.id > :cur_i))';
            $listParams[':cur_u1'] = $curUpdatedAt;
            $listParams[':cur_u2'] = $curUpdatedAt;
            $listParams[':cur_i'] = $curId;
        } elseif ($sort === 'unread') {
            if (!isset($cursorData['r']) || !in_array((int)$cursorData['r'], [0, 1], true)) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => 'Invalid pagination cursor.'
                ]);
                exit;
            }
            $curRead = (int)$cursorData['r'];
            $listWhereConditions[] = '(c.is_read > :cur_r1 OR (c.is_read = :cur_r2 AND (c.updated_at < :cur_u1 OR (c.updated_at = :cur_u2 AND c.id < :cur_i))))';
            $listParams[':cur_r1'] = $curRead;
            $listParams[':cur_r2'] = $curRead;
            $listParams[':cur_u1'] = $curUpdatedAt;
            $listParams[':cur_u2'] = $curUpdatedAt;
            $listParams[':cur_i'] = $curId;
        } else {
            $listWhereConditions[] = '(c.updated_at < :cur_u1 OR (c.updated_at = :cur_u2 AND c.id < :cur_i))';
            $listParams[':cur_u1'] = $curUpdatedAt;
            $listParams[':cur_u2'] = $curUpdatedAt;
            $listParams[':cur_i'] = $curId;
        }
    } elseif ($page > 1) {
        $paginationMode = 'page';
        $offset = ($page - 1) * $limit;
    }

    $listWhereSql = implode(' AND ', $listWhereConditions);
    $fetchLimit = $limit + 1;
    $limitSql = $offset > 0 ? " LIMIT {$fetchLimit} OFFSET {$offset}" : " LIMIT {$fetchLimit}";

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
                WHEN c.channel = 'email_gmail' THEN 'Gmail'
                WHEN c.channel = 'email_microsoft' THEN 'Microsoft 365'
                WHEN c.channel = 'website' THEN 'Website Chat'
                ELSE COALESCE(lead_sub.channel_formatted, 'Website Chat')
            END AS channel,
            c.channel AS channel_type,
            c.window_expires_at,
            c.created_at,
            c.updated_at,
            (
                SELECT COUNT(*)
                FROM messages m
                WHERE m.conversation_id = c.id
            ) AS message_count,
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
        {$sharedJoinsSql}
        LEFT JOIN users u
            ON u.id = c.assigned_user_id
        WHERE {$listWhereSql}
        ORDER BY {$orderBySql}
        {$limitSql}
    ";

    $stmt = $pdo->prepare($sql);
    foreach ($listParams as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    $conversations = $hasMore ? array_slice($rows, 0, $limit) : $rows;

    $nextCursor = null;
    if ($hasMore && !empty($conversations)) {
        $lastRow = $conversations[count($conversations) - 1];
        $cursorPayload = [
            's' => $sort,
            'u' => (string)$lastRow['updated_at'],
            'i' => (int)$lastRow['id'],
        ];
        if ($sort === 'unread') {
            $cursorPayload['r'] = (int)($lastRow['is_read'] ?? 1);
        }
        $nextCursor = rtrim(strtr(base64_encode(json_encode($cursorPayload)), '+/', '-_'), '=');
    }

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

    $totalPages = $totalFiltered > 0 ? (int)ceil($totalFiltered / $limit) : 1;

    echo json_encode([
        'success' => true,
        'counts' => $counts,
        'conversations' => $conversations,
        'pagination' => [
            'mode' => $paginationMode,
            'limit' => $limit,
            'max_limit' => $maxLimit,
            'page' => $page,
            'total' => $totalFiltered,
            'total_pages' => $totalPages,
            'returned' => count($conversations),
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
            'next_page' => ($paginationMode === 'page' && $hasMore) ? ($page + 1) : null,
            'sort' => $sort,
        ]
    ]);

} catch (Throwable $e) {
    error_log('Conversations list error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load conversations.'
    ]);
}
