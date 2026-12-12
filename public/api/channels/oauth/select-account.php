<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\MetaOAuthService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $input = [];
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
    }

    $channelType = strtolower(trim((string) ($input['channel'] ?? ($_GET['channel'] ?? 'instagram'))));
    if (!in_array($channelType, ['instagram', 'messenger'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Unsupported Meta account selection channel.']);
        exit;
    }

    $sessionKey = $channelType === 'messenger' ? 'fb_pending_oauth_pages' : 'ig_pending_oauth_accounts';
    $rawPending = $_SESSION[$sessionKey] ?? null;
    if (!is_string($rawPending) || $rawPending === '') {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => "No pending {$channelType} selection found."]);
        exit;
    }

    $pendingJson = CryptoService::decryptValue($rawPending);
    $pending = json_decode((string) $pendingJson, true);
    if (!is_array($pending) || (int) ($pending['organization_id'] ?? 0) !== $organizationId || (int) ($pending['expires_at'] ?? 0) < time()) {
        unset($_SESSION[$sessionKey]);
        http_response_code(410);
        echo json_encode(['success' => false, 'error' => "Pending {$channelType} selection expired. Please reconnect."]);
        exit;
    }

    if ($method === 'GET') {
        SaaSAuth::requirePermission('channels.view');
        if ($channelType === 'messenger') {
            $safePages = array_map(static function (array $p): array {
                return [
                    'page_id' => (string) ($p['page_id'] ?? ''),
                    'page_name' => (string) ($p['page_name'] ?? ''),
                    'picture_url' => (string) ($p['picture_url'] ?? ''),
                ];
            }, (array) ($pending['pages'] ?? []));

            echo json_encode([
                'success' => true,
                'channel' => 'messenger',
                'bot_id' => (int) ($pending['bot_id'] ?? 0),
                'pages' => $safePages,
            ]);
            exit;
        }

        $safeAccounts = array_map(static function (array $a): array {
            return [
                'ig_id' => (string) ($a['ig_id'] ?? ''),
                'ig_username' => (string) ($a['ig_username'] ?? ''),
                'ig_name' => (string) ($a['ig_name'] ?? ''),
                'page_id' => (string) ($a['page_id'] ?? ''),
                'page_name' => (string) ($a['page_name'] ?? ''),
                'profile_picture_url' => (string) ($a['profile_picture_url'] ?? ''),
            ];
        }, (array) ($pending['accounts'] ?? []));

        echo json_encode([
            'success' => true,
            'channel' => 'instagram',
            'bot_id' => (int) ($pending['bot_id'] ?? 0),
            'accounts' => $safeAccounts,
        ]);
        exit;
    }

    if ($method === 'POST') {
        SaaSAuth::requirePermission('channels.manage');
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $botId = !empty($input['bot_id']) ? (int) $input['bot_id'] : (int) ($pending['bot_id'] ?? 0);
        if ($botId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id is required.']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);
        $existing = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType);
        SubscriptionEntitlementService::enforceExternalChannelLimit(
            $pdo,
            $organizationId,
            $channelType,
            $existing ? (int) $existing['id'] : null
        );

        if ($channelType === 'messenger') {
            $selectedPageId = trim((string) ($input['page_id'] ?? ''));
            if ($selectedPageId === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Valid page_id is required.']);
                exit;
            }

            $chosenPage = null;
            foreach ((array) ($pending['pages'] ?? []) as $p) {
                if ((string) ($p['page_id'] ?? '') === $selectedPageId) {
                    $chosenPage = $p;
                    break;
                }
            }
            if (!$chosenPage) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Selected Facebook Page is invalid or expired.']);
                exit;
            }

            $subRes = MetaOAuthService::subscribePageAppDetailed((string) $chosenPage['page_id'], (string) $chosenPage['page_access_token']);
            $subscribed = !empty($subRes['subscribed']);
            $verifyToken = MetaOAuthService::getWebhookVerifyToken() ?: bin2hex(random_bytes(16));
            $appSecret = MetaOAuthService::getAppSecret();

            $credsPayload = [
                'page_id' => (string) $chosenPage['page_id'],
                'page_name' => (string) $chosenPage['page_name'],
                'picture_url' => (string) ($chosenPage['picture_url'] ?? ''),
                'page_access_token' => (string) $chosenPage['page_access_token'],
                'access_token' => (string) $chosenPage['page_access_token'],
                'user_access_token' => (string) ($pending['user_access_token'] ?? ''),
                'verify_token' => $verifyToken,
            ];
            if ($appSecret !== '') {
                $credsPayload['app_secret'] = $appSecret;
            }

            try {
                $integrationId = ChannelIntegrationService::saveIntegration(
                    $pdo,
                    $organizationId,
                    $botId,
                    'messenger',
                    $credsPayload,
                    $appSecret !== '' ? $appSecret : null,
                    [
                        'external_account_id' => (string) $chosenPage['page_id'],
                        'external_account_name' => (string) $chosenPage['page_name'],
                        'auth_type' => 'oauth2',
                        'status' => 'active',
                        'scopes' => (array) ($pending['granted_scopes'] ?? []),
                        'config' => [
                            'page_id' => (string) $chosenPage['page_id'],
                            'page_name' => (string) $chosenPage['page_name'],
                            'oauth_connected' => true,
                            'page_webhook_subscribed' => $subscribed,
                            'page_webhook_fields' => $subRes['fields'],
                            'page_webhook_error' => $subRes['error'],
                            'webhook_subscribed' => $subscribed,
                            'graph_version' => MetaOAuthService::getGraphVersion(),
                            'connected_at' => gmdate('Y-m-d\TH:i:s\Z'),
                        ],
                        'single_per_channel_compat' => true,
                    ]
                );
                if (!$subscribed) {
                    ChannelIntegrationService::markHealth($pdo, $integrationId, 'degraded', $subRes['error'] ?: 'Page webhook subscription could not be verified automatically.');
                }
            } catch (RuntimeException $re) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => $re->getMessage()]);
                exit;
            }

            unset($_SESSION[$sessionKey]);
            echo json_encode([
                'success' => true,
                'channel' => 'messenger',
                'integration_id' => $integrationId,
                'page_id' => (string) $chosenPage['page_id'],
                'page_name' => (string) $chosenPage['page_name'],
                'page_webhook_subscribed' => $subscribed,
                'webhook_subscribed' => $subscribed,
            ]);
            exit;
        }

        $selectedIgId = trim((string) ($input['ig_id'] ?? ''));
        if ($selectedIgId === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid ig_id is required.']);
            exit;
        }

        $chosen = null;
        foreach ((array) ($pending['accounts'] ?? []) as $acct) {
            if ((string) ($acct['ig_id'] ?? '') === $selectedIgId) {
                $chosen = $acct;
                break;
            }
        }
        if (!$chosen) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Selected Instagram account is invalid or expired.']);
            exit;
        }

        $subRes = MetaOAuthService::subscribePageAppDetailed((string) $chosen['page_id'], (string) $chosen['page_access_token']);
        $subscribed = !empty($subRes['subscribed']);
        $verifyToken = MetaOAuthService::getWebhookVerifyToken() ?: bin2hex(random_bytes(16));
        $appSecret = MetaOAuthService::getAppSecret();

        $credsPayload = [
            'ig_id' => (string) $chosen['ig_id'],
            'ig_username' => (string) $chosen['ig_username'],
            'ig_name' => (string) $chosen['ig_name'],
            'profile_picture_url' => (string) ($chosen['profile_picture_url'] ?? ''),
            'page_id' => (string) $chosen['page_id'],
            'page_name' => (string) $chosen['page_name'],
            'page_access_token' => (string) $chosen['page_access_token'],
            'access_token' => (string) $chosen['page_access_token'],
            'user_access_token' => (string) ($pending['user_access_token'] ?? ''),
            'verify_token' => $verifyToken,
        ];
        if ($appSecret !== '') {
            $credsPayload['app_secret'] = $appSecret;
        }

        try {
            $integrationId = ChannelIntegrationService::saveIntegration(
                $pdo,
                $organizationId,
                $botId,
                'instagram',
                $credsPayload,
                $appSecret !== '' ? $appSecret : $verifyToken,
                [
                    'external_account_id' => (string) $chosen['ig_id'],
                    'external_account_name' => !empty($chosen['ig_username']) ? '@' . ltrim((string) $chosen['ig_username'], '@') : (string) $chosen['ig_name'],
                    'auth_type' => 'oauth2',
                    'status' => 'active',
                    'scopes' => (array) ($pending['granted_scopes'] ?? []),
                    'config' => [
                        'page_id' => (string) $chosen['page_id'],
                        'page_name' => (string) $chosen['page_name'],
                        'page_webhook_subscribed' => $subscribed,
                        'page_webhook_fields' => $subRes['fields'],
                        'page_webhook_error' => $subRes['error'],
                        'webhook_subscribed' => $subscribed,
                        'graph_version' => MetaOAuthService::getGraphVersion(),
                        'connected_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    ],
                    'single_per_channel_compat' => true,
                ]
            );
            if (!$subscribed) {
                ChannelIntegrationService::markHealth($pdo, $integrationId, 'degraded', $subRes['error'] ?: 'Page webhook subscription could not be verified automatically.');
            }
        } catch (RuntimeException $re) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $re->getMessage()]);
            exit;
        }

        unset($_SESSION['ig_pending_oauth_accounts']);
        echo json_encode([
            'success' => true,
            'integration_id' => $integrationId,
            'ig_id' => (string) $chosen['ig_id'],
            'ig_username' => (string) $chosen['ig_username'],
            'page_webhook_subscribed' => $subscribed,
            'webhook_subscribed' => $subscribed,
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (Throwable $e) {
    error_log('Instagram select-account error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to finalize Instagram account selection.']);
}
