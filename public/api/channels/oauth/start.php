<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\MetaOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('channels.manage');

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $pdo = Database::getConnection();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $input = [];
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    }

    $channelType = strtolower(trim((string) ($input['channel'] ?? ($_GET['channel'] ?? 'instagram'))));
    $botId = (int) ($input['bot_id'] ?? ($_GET['bot_id'] ?? 0));

    // Active Stage 2-3.1 Meta OAuth channels (Instagram Direct & Facebook Messenger)
    if (!in_array($channelType, ['instagram', 'messenger'], true)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'OAuth connection is currently supported for Instagram Direct and Facebook Messenger only.'
        ]);
        exit;
    }

    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Please select an AI agent before connecting this channel.']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $existing = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType);
    $existingId = $existing ? (int) $existing['id'] : null;

    // Enforce plan external-channel entitlement before starting OAuth
    SubscriptionEntitlementService::enforceExternalChannelLimit($pdo, $organizationId, $channelType, $existingId);

    if (!MetaOAuthService::isConfigured()) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'code' => 'META_APP_NOT_CONFIGURED',
            'error' => 'Meta App credentials (META_APP_ID / META_APP_SECRET) are not configured on this server yet.'
        ]);
        exit;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $redirectUri = MetaOAuthService::resolveRedirectUri($_SERVER['HTTP_HOST'] ?? null, $isHttps);

    $issued = OAuthStateService::createState(
        $pdo,
        $organizationId,
        $userId,
        $botId,
        $channelType,
        $redirectUri,
        ['initiated_at' => gmdate('Y-m-d\TH:i:s\Z')],
        false
    );

    $authUrl = $channelType === 'messenger'
        ? MetaOAuthService::buildMessengerAuthUrl($issued['state'], $redirectUri)
        : MetaOAuthService::buildInstagramAuthUrl($issued['state'], $redirectUri);

    if (!empty($_GET['redirect']) && $method === 'GET') {
        header('Location: ' . $authUrl);
        exit;
    }

    echo json_encode([
        'success' => true,
        'channel' => $channelType,
        'bot_id' => $botId,
        'auth_url' => $authUrl,
        'expires_at' => $issued['expires_at']
    ]);
} catch (Throwable $e) {
    error_log('Meta OAuth start error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to initialize Meta OAuth flow.'
    ]);
}
