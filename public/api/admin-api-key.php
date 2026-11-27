<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $db = Database::getConnection();

    $method = $_SERVER['REQUEST_METHOD'];

    /*
     * GET — Get API key for a bot
     */
    if ($method === 'GET') {

        $botId = isset($_GET['bot_id'])
            ? (int) $_GET['bot_id']
            : 0;

        if ($botId <= 0) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Valid bot ID is required.'
            ]);

            exit;
        }

        $stmt = $db->prepare("
            SELECT
                id,
                bot_id,
                public_key,
                status,
                created_at
            FROM api_keys
            WHERE bot_id = ?
            ORDER BY id DESC
            LIMIT 1
        ");

        $stmt->execute([$botId]);

        $key = $stmt->fetch();

        echo json_encode([
            'success' => true,
            'api_key' => $key ?: null
        ]);

        exit;
    }

    /*
     * POST — Generate / regenerate API key (Super Admin only)
     */
    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (!is_array($input)) {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid JSON request.'
            ]);

            exit;
        }

        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $botId = isset($input['bot_id'])
            ? (int) $input['bot_id']
            : 0;

        if ($botId <= 0) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Valid bot ID is required.'
            ]);

            exit;
        }

        /*
         * Verify bot exists.
         */
        $stmt = $db->prepare("
            SELECT id
            FROM bots
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->execute([$botId]);

        if (!$stmt->fetch()) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'error' => 'Bot not found.'
            ]);

            exit;
        }

        /*
         * Disable existing active keys.
         */
        $stmt = $db->prepare("
            UPDATE api_keys
            SET status = 'inactive'
            WHERE bot_id = ?
            AND status = 'active'
        ");

        $stmt->execute([$botId]);

        /*
         * Generate new public key.
         */
        $publicKey = 'pk_live_' . bin2hex(random_bytes(24));

        $stmt = $db->prepare("
            INSERT INTO api_keys (
                bot_id,
                public_key,
                status
            )
            VALUES (?, ?, 'active')
        ");

        $stmt->execute([
            $botId,
            $publicKey
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'API key generated successfully.',
            'api_key' => [
                'id' => (int) $db->lastInsertId(),
                'bot_id' => $botId,
                'public_key' => $publicKey,
                'status' => 'active'
            ]
        ]);

        exit;
    }

    /*
     * PATCH — Activate / deactivate key
     */
    if ($method === 'PATCH') {
        AdminAuth::requireSuperAdmin();

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );
        if (!is_array($input)) {
            $input = [];
        }

        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $keyId = isset($input['id'])
            ? (int) $input['id']
            : 0;

        $status = ($input['status'] ?? '') === 'active'
            ? 'active'
            : 'inactive';

        if ($keyId <= 0) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Valid API key ID is required.'
            ]);

            exit;
        }

        $stmt = $db->prepare("
            UPDATE api_keys
            SET status = ?
            WHERE id = ?
        ");

        $stmt->execute([
            $status,
            $keyId
        ]);

        $db->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, NULL, "admin_legacy_api_key_status", "api_key", ?, ?, ?, NOW())')
            ->execute([$keyId, json_encode(['admin_id' => AdminAuth::adminId(), 'status' => $status]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

        echo json_encode([
            'success' => true,
            'message' => 'API key status updated.'
        ]);

        exit;
    }

    http_response_code(405);

    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed.'
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'API key operation failed.'
    ]);
}
