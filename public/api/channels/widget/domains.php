<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

// Allow channels.manage, integrations.manage, or agents.update
if (!SaaSAuth::hasPermission('channels.manage') && !SaaSAuth::hasPermission('integrations.manage') && !SaaSAuth::hasPermission('agents.update')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. Management rights required.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    /*
     * GET: List authorized domains for a bot
     */
    if ($method === 'GET') {
        $botId = isset($_GET['bot_id']) ? (int)$_GET['bot_id'] : 0;
        if ($botId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);

        $stmt = $db->prepare('
            SELECT id, bot_id, domain, verified, created_at
            FROM bot_domains
            WHERE bot_id = :bot_id
            ORDER BY id ASC
        ');
        $stmt->execute([':bot_id' => $botId]);
        $domains = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'bot_id' => $botId,
            'domains' => $domains
        ]);
        exit;
    }

    /*
     * POST: Add a new authorized domain
     */
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
            exit;
        }

        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $botId = isset($input['bot_id']) ? (int)$input['bot_id'] : 0;
        $rawDomain = trim((string)($input['domain'] ?? ''));

        if ($botId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);

        if ($rawDomain === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Domain name is required']);
            exit;
        }

        // Clean domain: strip protocol, paths, and ports
        $cleaned = preg_replace('#^https?://#i', '', $rawDomain);
        $cleaned = explode('/', $cleaned)[0];
        $cleaned = explode(':', $cleaned)[0];
        $cleaned = strtolower(trim($cleaned));

        if ($cleaned === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Invalid domain format']);
            exit;
        }

        // Check if already exists
        $stmtCheck = $db->prepare('
            SELECT id FROM bot_domains
            WHERE bot_id = :bot_id AND domain = :domain
            LIMIT 1
        ');
        $stmtCheck->execute([
            ':bot_id' => $botId,
            ':domain' => $cleaned
        ]);

        if ($stmtCheck->fetch()) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'Domain is already authorized for this bot']);
            exit;
        }

        $stmtInsert = $db->prepare('
            INSERT INTO bot_domains (bot_id, domain, verified)
            VALUES (:bot_id, :domain, 1)
        ');
        $stmtInsert->execute([
            ':bot_id' => $botId,
            ':domain' => $cleaned
        ]);

        $newId = (int)$db->lastInsertId();

        echo json_encode([
            'success' => true,
            'message' => "Domain {$cleaned} authorized successfully.",
            'domain' => [
                'id' => $newId,
                'bot_id' => $botId,
                'domain' => $cleaned,
                'verified' => 1,
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit;
    }

    /*
     * DELETE: Revoke domain authorization
     */
    if ($method === 'DELETE') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
            exit;
        }

        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $botId = isset($input['bot_id']) ? (int)$input['bot_id'] : 0;
        $domainId = isset($input['domain_id']) ? (int)$input['domain_id'] : 0;

        if ($botId <= 0 || $domainId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id and domain_id are required']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);

        $stmtDelete = $db->prepare('
            DELETE FROM bot_domains
            WHERE id = :id AND bot_id = :bot_id
        ');
        $stmtDelete->execute([
            ':id' => $domainId,
            ':bot_id' => $botId
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Domain removed successfully.'
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);

} catch (Throwable $e) {
    error_log('Channels widget domains error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to process domain request.'
    ]);
}

