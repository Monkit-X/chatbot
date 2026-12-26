<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\MicrosoftEmailOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('channels.manage');

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = [];
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    }

    $botId = (int) ($input['bot_id'] ?? ($_GET['bot_id'] ?? 0));
    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id is required.']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    SaaSAuth::requireBotAccess($botId);

    $pdo = Database::getConnection();
    $existing = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_microsoft');
    SubscriptionEntitlementService::enforceExternalChannelLimit(
        $pdo,
        $organizationId,
        'email_microsoft',
        $existing ? (int) $existing['id'] : null
    );

    if (!MicrosoftEmailOAuthService::isConfigured()) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'code' => 'MS_GRAPH_NOT_CONFIGURED',
            'error' => 'Microsoft 365 Entra OAuth credentials are not configured in server environment.',
            'missing_env_vars' => MicrosoftEmailOAuthService::getMissingRequiredEnvVars(),
        ]);
        exit;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $redirectUri = MicrosoftEmailOAuthService::resolveRedirectUri($_SERVER['HTTP_HOST'] ?? null, $isHttps);

    $issued = OAuthStateService::createState(
        $pdo,
        $organizationId,
        $userId,
        $botId,
        'email_microsoft',
        $redirectUri,
        [],
        true,
        600
    );

    $authUrl = MicrosoftEmailOAuthService::buildAuthUrl(
        $issued['state'],
        (string) $issued['code_challenge'],
        $redirectUri
    );

    if (!empty($_GET['redirect']) && $method === 'GET') {
        header('Location: ' . $authUrl);
        exit;
    }

    echo json_encode([
        'success' => true,
        'auth_url' => $authUrl,
        'redirect_uri' => $redirectUri,
        'expires_at' => $issued['expires_at'],
    ]);
} catch (\Throwable $e) {
    error_log('Microsoft Email OAuth start error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to initialize Microsoft 365 OAuth flow.']);
}
