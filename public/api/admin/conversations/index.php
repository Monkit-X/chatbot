<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();

    // Transcript reader for single conversation (audited)
    if (!empty($_GET['conversation_id'])) {
        $convId = (int) $_GET['conversation_id'];

        $stmtConv = $pdo->prepare('
            SELECT 
                c.*,
                b.name as bot_name,
                o.id as organization_id,
                o.name as organization_name
            FROM conversations c
            JOIN bots b ON b.id = c.bot_id
            JOIN organizations o ON o.id = b.organization_id
            WHERE c.id = ?
            LIMIT 1
        ');
        $stmtConv->execute([$convId]);
        $conversation = $stmtConv->fetch();

        if (!$conversation) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Conversation not found']);
            exit;
        }

        // Fetch messages
        $stmtMessages = $pdo->prepare('
            SELECT id, role as sender_type, content as message_text, created_at
            FROM messages
            WHERE conversation_id = ?
            ORDER BY id ASC
        ');
        $stmtMessages->execute([$convId]);
        $messages = $stmtMessages->fetchAll();

        // Audit this admin inspection
        $stmtAudit = $pdo->prepare('
            INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
            VALUES (?, ?, "admin_inspect_conversation", "conversation", ?, ?, ?, NOW())
        ');
        $stmtAudit->execute([
            $conversation['organization_id'],
            null,
            $convId,
            json_encode(['admin_id' => AdminAuth::adminId(), 'admin_name' => AdminAuth::adminName()]),
            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ]);

        echo json_encode([
            'success' => true,
            'conversation' => $conversation,
            'messages' => $messages
        ]);
        exit;
    }

    // Platform-wide operational list
    $orgId = (int) ($_GET['organization_id'] ?? 0);
    $botId = (int) ($_GET['bot_id'] ?? 0);
    $status = trim((string) ($_GET['status'] ?? ''));

    $query = '
        SELECT 
            c.id,
            c.bot_id,
            c.status,
            c.created_at,
            c.updated_at,
            b.name as bot_name,
            o.id as organization_id,
            o.name as organization_name,
            (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) as message_count,
            (SELECT content FROM messages m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) as last_message
        FROM conversations c
        JOIN bots b ON b.id = c.bot_id
        JOIN organizations o ON o.id = b.organization_id
        WHERE 1=1
    ';
    $params = [];

    if ($orgId > 0) {
        $query .= ' AND o.id = ?';
        $params[] = $orgId;
    }

    if ($botId > 0) {
        $query .= ' AND c.bot_id = ?';
        $params[] = $botId;
    }

    if ($status !== '' && in_array($status, ['open', 'closed', 'snoozed'], true)) {
        $query .= ' AND c.status = ?';
        $params[] = $status;
    }

    $query .= ' ORDER BY c.id DESC LIMIT 100';

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $conversations = $stmt->fetchAll();

    $orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY name ASC')->fetchAll();

    echo json_encode([
        'success' => true,
        'conversations' => $conversations,
        'organizations' => $orgs
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
