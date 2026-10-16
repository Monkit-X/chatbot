<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $orgId = (int) ($_GET['organization_id'] ?? 0);
        $status = trim((string) ($_GET['status'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));

        $query = '
            SELECT 
                b.id,
                b.organization_id,
                b.name,
                b.slug,
                b.status,
                b.system_prompt,
                b.welcome_message,
                b.widget_settings,
                b.created_at,
                b.updated_at,
                o.name as organization_name,
                o.slug as organization_slug,
                (SELECT public_key FROM api_keys ak WHERE ak.bot_id = b.id AND ak.status = "active" LIMIT 1) as public_key,
                (SELECT COUNT(*) FROM documents d WHERE d.bot_id = b.id) as documents_count,
                (SELECT COUNT(*) FROM conversations c WHERE c.bot_id = b.id) as conversations_count,
                (SELECT COUNT(*) FROM messages m JOIN conversations c2 ON c2.id = m.conversation_id WHERE c2.bot_id = b.id) as messages_count
            FROM bots b
            JOIN organizations o ON o.id = b.organization_id
            WHERE 1=1
        ';
        $params = [];

        if ($orgId > 0) {
            $query .= ' AND b.organization_id = ?';
            $params[] = $orgId;
        }

        if ($status !== '' && in_array($status, ['active', 'inactive'], true)) {
            $query .= ' AND b.status = ?';
            $params[] = $status;
        }

        if ($search !== '') {
            $query .= ' AND (b.name LIKE ? OR o.name LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $query .= ' ORDER BY b.id DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $agents = $stmt->fetchAll();

        // Attach domains to each bot
        foreach ($agents as &$agent) {
            $stmtDomains = $pdo->prepare('SELECT domain, verified FROM bot_domains WHERE bot_id = ?');
            $stmtDomains->execute([$agent['id']]);
            $agent['domains'] = $stmtDomains->fetchAll();
        }

        echo json_encode(['success' => true, 'agents' => $agents]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $action = (string) ($input['action'] ?? '');
        $botId = (int) ($input['bot_id'] ?? 0);

        if ($botId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid bot ID is required']);
            exit;
        }

        if ($action === 'toggle_status') {
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'inactive'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE bots SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $botId]);

            echo json_encode(['success' => true, 'message' => "Agent status updated to {$newStatus}"]);
            exit;
        }

        if ($action === 'update_prompt') {
            $prompt = (string) ($input['system_prompt'] ?? '');
            $welcome = (string) ($input['welcome_message'] ?? '');

            $stmt = $pdo->prepare('UPDATE bots SET system_prompt = ?, welcome_message = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$prompt, $welcome, $botId]);

            echo json_encode(['success' => true, 'message' => 'Agent prompt configuration updated']);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

