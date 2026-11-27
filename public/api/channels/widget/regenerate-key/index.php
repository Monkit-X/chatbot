<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// Require manage permissions
if (!SaaSAuth::hasPermission('channels.manage') && !SaaSAuth::hasPermission('integrations.manage') && !SaaSAuth::hasPermission('agents.update')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. Management rights required.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $botId = isset($input['bot_id']) ? (int)$input['bot_id'] : 0;

    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid Agent ID is required']);
        exit;
    }

    // Verify tenant ownership of this bot
    SaaSAuth::requireBotAccess($botId);

    $db = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    // 1. Deactivate old active keys for this bot
    $stmtDeactivate = $db->prepare('
        UPDATE api_keys
        SET status = "inactive"
        WHERE bot_id = :bot_id
          AND status = "active"
    ');
    $stmtDeactivate->execute([':bot_id' => $botId]);

    // 2. Generate new active public key
    $newPublicKey = 'pk_live_' . bin2hex(random_bytes(24));

    $stmtInsert = $db->prepare('
        INSERT INTO api_keys (bot_id, public_key, status)
        VALUES (:bot_id, :public_key, "active")
    ');
    $stmtInsert->execute([
        ':bot_id' => $botId,
        ':public_key' => $newPublicKey
    ]);

    $newKeyId = (int)$db->lastInsertId();

    // 3. Build new embed code
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
    $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $baseUrl = "{$scheme}://{$host}";
    $embedCode = "<!-- Monk IT X AI Chatbot Widget -->\n<script src=\"{$baseUrl}/widget.js\" data-key=\"{$newPublicKey}\"></script>";

    // 4. Record audit log
    try {
        $stmtAudit = $db->prepare('
            INSERT INTO audit_logs (
                organization_id,
                user_id,
                action,
                resource_type,
                resource_id,
                metadata,
                ip_address,
                user_agent
            ) VALUES (
                :organization_id,
                :user_id,
                :action,
                :resource_type,
                :resource_id,
                :metadata,
                :ip_address,
                :user_agent
            )
        ');

        $stmtAudit->execute([
            ':organization_id' => $organizationId,
            ':user_id' => SaaSAuth::userId(),
            ':action' => 'channels.widget.key_regenerated',
            ':resource_type' => 'api_key',
            ':resource_id' => $newKeyId,
            ':metadata' => json_encode(['bot_id' => $botId]),
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    } catch (Throwable $auditError) {
        error_log('Audit log error on key regenerate: ' . $auditError->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'New API key generated. Previous keys have been deactivated.',
        'api_key' => [
            'id' => $newKeyId,
            'public_key' => $newPublicKey,
            'status' => 'active'
        ],
        'embed_code' => $embedCode
    ]);

} catch (Throwable $e) {
    error_log('Key regenerate error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to regenerate API key.'
    ]);
}
