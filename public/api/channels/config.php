<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\TelegramService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $pdo = Database::getConnection();

    // 1. GET Channel Configurations
    if ($method === 'GET') {
        SaaSAuth::requirePermission('channels.view');

        $stmt = $pdo->prepare(
            'SELECT ci.id, ci.bot_id, ci.channel_type, ci.status, ci.credentials, ci.webhook_secret, ci.updated_at, b.name AS bot_name
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id
             WHERE ci.organization_id = ?'
        );
        $stmt->execute([$organizationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $configs = [];
        foreach ($rows as $row) {
            $type = $row['channel_type'];
            $creds = json_decode((string) $row['credentials'], true) ?: [];

            // Mask sensitive tokens
            if (!empty($creds['access_token'])) {
                $creds['access_token_masked'] = substr($creds['access_token'], 0, 6) . '...' . substr($creds['access_token'], -4);
                unset($creds['access_token']);
            }
            if (!empty($creds['bot_token'])) {
                $creds['bot_token_masked'] = substr($creds['bot_token'], 0, 8) . '...' . substr($creds['bot_token'], -4);
                unset($creds['bot_token']);
            }

            $configs[$type] = [
                'id' => (int) $row['id'],
                'bot_id' => (int) $row['bot_id'],
                'bot_name' => $row['bot_name'],
                'status' => $row['status'],
                'credentials' => $creds,
                'webhook_secret' => $row['webhook_secret'],
                'updated_at' => $row['updated_at']
            ];
        }

        echo json_encode([
            'success' => true,
            'configurations' => $configs
        ]);
        exit;
    }

    // 2. POST Save / Update Channel Configuration
    if ($method === 'POST') {
        SaaSAuth::requirePermission('channels.manage');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $channelType = trim((string) ($input['channel_type'] ?? ''));
        $botId = (int) ($input['bot_id'] ?? 0);
        $credentials = (array) ($input['credentials'] ?? []);

        if (!in_array($channelType, ['whatsapp', 'telegram'], true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Unsupported channel type. Supported: whatsapp, telegram']);
            exit;
        }

        if ($botId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);

        // Validation per channel
        if ($channelType === 'whatsapp') {
            $phoneId = trim((string) ($credentials['phone_number_id'] ?? ''));
            $token = trim((string) ($credentials['access_token'] ?? ''));
            $verifyToken = trim((string) ($credentials['verify_token'] ?? ''));

            if ($phoneId === '' || $token === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Phone Number ID and Access Token are required for WhatsApp.']);
                exit;
            }

            if ($verifyToken === '') {
                $verifyToken = bin2hex(random_bytes(16));
                $credentials['verify_token'] = $verifyToken;
            }
        } elseif ($channelType === 'telegram') {
            $botToken = trim((string) ($credentials['bot_token'] ?? ''));
            if ($botToken === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Telegram Bot Token is required.']);
                exit;
            }
        }

        $credsJson = json_encode($credentials);
        $webhookSecret = $credentials['verify_token'] ?? bin2hex(random_bytes(16));

        $stmt = $pdo->prepare(
            'INSERT INTO channel_integrations (organization_id, bot_id, channel_type, status, credentials, webhook_secret)
             VALUES (?, ?, ?, "active", ?, ?)
             ON DUPLICATE KEY UPDATE
                 bot_id = VALUES(bot_id),
                 status = "active",
                 credentials = VALUES(credentials),
                 webhook_secret = VALUES(webhook_secret),
                 updated_at = NOW()'
        );
        $stmt->execute([$organizationId, $botId, $channelType, $credsJson, $webhookSecret]);

        echo json_encode([
            'success' => true,
            'message' => ucfirst($channelType) . ' integration configured successfully.',
            'channel_type' => $channelType,
            'status' => 'active'
        ]);
        exit;
    }

    // 3. DELETE Disconnect Channel
    if ($method === 'DELETE') {
        SaaSAuth::requirePermission('channels.manage');

        $input = json_decode(file_get_contents('php://input'), true);
        $channelType = trim((string) ($input['channel_type'] ?? ($_GET['channel_type'] ?? '')));

        if (!in_array($channelType, ['whatsapp', 'telegram'], true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Invalid channel type.']);
            exit;
        }

        $stmt = $pdo->prepare(
            'DELETE FROM channel_integrations WHERE organization_id = ? AND channel_type = ?'
        );
        $stmt->execute([$organizationId, $channelType]);

        echo json_encode([
            'success' => true,
            'message' => ucfirst($channelType) . ' disconnected successfully.'
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
