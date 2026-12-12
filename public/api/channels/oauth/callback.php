<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\MetaOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\SubscriptionEntitlementService;

function metaOAuthRedirectError(string $channelType, string $code, string $detail = ''): never
{
    $prefix = $channelType === 'messenger' ? 'fb_' : 'ig_';
    $params = [$prefix . 'error' => $code];
    if ($detail !== '') {
        $params[$prefix . 'msg'] = mb_substr($detail, 0, 180);
    }
    header('Location: /dashboard/channels/?' . http_build_query($params));
    exit;
}

$channelType = 'instagram';

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('channels.manage');

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $rawState = trim((string) ($_GET['state'] ?? ''));

    // Peek unconsumed channel_type safely when available so error redirects preserve IG vs Messenger context
    if ($rawState !== '') {
        $peekStmt = $pdo->prepare(
            'SELECT channel_type FROM channel_oauth_states
             WHERE state_token_hash = ? AND organization_id = ? LIMIT 1'
        );
        $peekStmt->execute([hash('sha256', $rawState), $organizationId]);
        $peeked = strtolower(trim((string) $peekStmt->fetchColumn()));
        if (in_array($peeked, ['instagram', 'messenger'], true)) {
            $channelType = $peeked;
        }
    }

    // 1. Handle user denial / Meta OAuth error response
    if (!empty($_GET['error'])) {
        $errReason = trim((string) ($_GET['error_reason'] ?? $_GET['error']));
        $errDesc = trim((string) ($_GET['error_description'] ?? 'Meta authorization was cancelled or denied.'));
        metaOAuthRedirectError($channelType, $errReason === 'user_denied' ? 'oauth_denied' : 'oauth_error', $errDesc);
    }

    $code = trim((string) ($_GET['code'] ?? ''));
    if ($rawState === '' || $code === '') {
        metaOAuthRedirectError($channelType, 'invalid_callback_params', 'Missing authorization code or state.');
    }

    // 2. Atomically validate single-use, unexpired, tenant-bound OAuth state for Instagram or Messenger
    $stateRow = OAuthStateService::consumeState($pdo, $rawState, $organizationId, 'instagram')
        ?? OAuthStateService::consumeState($pdo, $rawState, $organizationId, 'messenger');
    if (!$stateRow) {
        metaOAuthRedirectError($channelType, 'invalid_or_expired_state', 'OAuth session expired or already used. Please try connecting again.');
    }

    $channelType = strtolower(trim((string) ($stateRow['channel_type'] ?? 'instagram')));
    $botId = (int) ($stateRow['bot_id'] ?? 0);
    $redirectUri = (string) ($stateRow['redirect_uri'] ?? MetaOAuthService::resolveRedirectUri($_SERVER['HTTP_HOST'] ?? null, true));

    // Re-verify bot ownership & plan entitlement cleanly
    SaaSAuth::requireBotAccess($botId);
    $existing = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType);
    $entCheck = SubscriptionEntitlementService::getExternalChannelEntitlement(
        $pdo,
        $organizationId,
        $channelType,
        $existing ? (int) $existing['id'] : null
    );
    if (empty($entCheck['allowed'])) {
        metaOAuthRedirectError($channelType, 'plan_upgrade_required', (string) ($entCheck['reason'] ?? "Plan does not permit {$channelType}."));
    }

    // 3. Exchange code -> short-lived user token -> long-lived user token
    $tokenInfo = MetaOAuthService::exchangeCodeForLongLivedUserToken($code, $redirectUri);
    $userToken = $tokenInfo['user_access_token'];

    // 4. Verify granted permissions strictly per channel
    $requiredScopes = $channelType === 'messenger'
        ? MetaOAuthService::REQUIRED_MESSENGER_SCOPES
        : MetaOAuthService::REQUIRED_INSTAGRAM_SCOPES;
    $permCheck = MetaOAuthService::verifyGrantedScopes($userToken, $requiredScopes);
    if (empty($permCheck['ok'])) {
        metaOAuthRedirectError(
            $channelType,
            'missing_permissions',
            'Required Meta permissions were not granted: ' . implode(', ', $permCheck['missing'])
        );
    }

    // 5A. Facebook Messenger branch (Page-based discovery, multi-Page picker, Page subscription)
    if ($channelType === 'messenger') {
        $discovery = MetaOAuthService::fetchManagedFacebookPages($userToken);
        $pages = $discovery['pages'];
        if (empty($pages)) {
            metaOAuthRedirectError(
                'messenger',
                'no_facebook_pages',
                'No managed Facebook Pages with messaging permissions were returned. Grant Page access when logging in with Facebook.'
            );
        }

        if (count($pages) > 1) {
            $encPayload = CryptoService::encryptForStorage(json_encode([
                'organization_id' => $organizationId,
                'bot_id' => $botId,
                'channel_type' => 'messenger',
                'granted_scopes' => $permCheck['granted'],
                'user_access_token' => $userToken,
                'pages' => $pages,
                'expires_at' => time() + 600,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

            $_SESSION['fb_pending_oauth_pages'] = $encPayload;
            header('Location: /dashboard/channels/?fb_select=1');
            exit;
        }

        $page = $pages[0];
        $subRes = MetaOAuthService::subscribePageAppDetailed((string) $page['page_id'], (string) $page['page_access_token']);
        $subscribed = !empty($subRes['subscribed']);
        $verifyToken = MetaOAuthService::getWebhookVerifyToken() ?: bin2hex(random_bytes(16));
        $appSecret = MetaOAuthService::getAppSecret();

        $credentialsPayload = [
            'page_id' => (string) $page['page_id'],
            'page_name' => (string) $page['page_name'],
            'picture_url' => (string) ($page['picture_url'] ?? ''),
            'page_access_token' => (string) $page['page_access_token'],
            'access_token' => (string) $page['page_access_token'],
            'user_access_token' => $userToken,
            'verify_token' => $verifyToken,
        ];
        if ($appSecret !== '') {
            $credentialsPayload['app_secret'] = $appSecret;
        }

        $integrationId = ChannelIntegrationService::saveIntegration(
            $pdo,
            $organizationId,
            $botId,
            'messenger',
            $credentialsPayload,
            $appSecret !== '' ? $appSecret : null,
            [
                'external_account_id' => (string) $page['page_id'],
                'external_account_name' => (string) $page['page_name'],
                'auth_type' => 'oauth2',
                'status' => 'active',
                'scopes' => $permCheck['granted'],
                'config' => [
                    'page_id' => (string) $page['page_id'],
                    'page_name' => (string) $page['page_name'],
                    'oauth_connected' => true,
                    'page_webhook_subscribed' => $subscribed,
                    'page_webhook_fields' => $subRes['fields'],
                    'page_webhook_error' => $subRes['error'],
                    'webhook_subscribed' => $subscribed,
                    'graph_version' => MetaOAuthService::getGraphVersion(),
                    'connected_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ],
                'token_expires_at' => null,
                'refresh_after_at' => null,
                'single_per_channel_compat' => true,
            ]
        );

        if (!$subscribed) {
            $subErr = $subRes['error'] ?: 'Page webhook subscription could not be verified automatically.';
            ChannelIntegrationService::markHealth($pdo, $integrationId, 'degraded', $subErr);
        }

        unset($_SESSION['fb_pending_oauth_pages']);
        header('Location: /dashboard/channels/?' . http_build_query([
            'fb_connected' => '1',
            'fb_page' => (string) $page['page_name'],
        ]));
        exit;
    }

    // 5B. Instagram Direct branch (Linked IG Business account discovery)
    $discovery = MetaOAuthService::fetchLinkedInstagramAccounts($userToken);
    $accounts = $discovery['accounts'];
    if (empty($accounts)) {
        $hint = ($discovery['total_pages'] > 0)
            ? 'Your Facebook Pages do not have a linked Instagram Professional (Business/Creator) account.'
            : 'No managed Facebook Pages were returned. Grant Page access when logging in with Facebook.';
        metaOAuthRedirectError('instagram', 'no_instagram_business_account', $hint);
    }

    // Multiple accounts -> store encrypted ephemeral pending selection in session and ask user to choose
    if (count($accounts) > 1) {
        $encPayload = CryptoService::encryptForStorage(json_encode([
            'organization_id' => $organizationId,
            'bot_id' => $botId,
            'granted_scopes' => $permCheck['granted'],
            'user_access_token' => $userToken,
            'accounts' => $accounts,
            'expires_at' => time() + 600,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

        $_SESSION['ig_pending_oauth_accounts'] = $encPayload;
        header('Location: /dashboard/channels/?ig_select=1');
        exit;
    }

    // Single IG account -> subscribe Page webhook and save encrypted integration immediately
    $acct = $accounts[0];
    $subRes = MetaOAuthService::subscribePageAppDetailed((string) $acct['page_id'], (string) $acct['page_access_token']);
    $subscribed = !empty($subRes['subscribed']);
    $verifyToken = MetaOAuthService::getWebhookVerifyToken() ?: bin2hex(random_bytes(16));
    $appSecret = MetaOAuthService::getAppSecret();

    $credentialsPayload = [
        'ig_id' => (string) $acct['ig_id'],
        'ig_username' => (string) $acct['ig_username'],
        'ig_name' => (string) $acct['ig_name'],
        'profile_picture_url' => (string) ($acct['profile_picture_url'] ?? ''),
        'page_id' => (string) $acct['page_id'],
        'page_name' => (string) $acct['page_name'],
        'page_access_token' => (string) $acct['page_access_token'],
        'access_token' => (string) $acct['page_access_token'],
        'user_access_token' => $userToken,
        'verify_token' => $verifyToken,
    ];
    if ($appSecret !== '') {
        $credentialsPayload['app_secret'] = $appSecret;
    }

    $integrationId = ChannelIntegrationService::saveIntegration(
        $pdo,
        $organizationId,
        $botId,
        'instagram',
        $credentialsPayload,
        $appSecret !== '' ? $appSecret : $verifyToken,
        [
            'external_account_id' => (string) $acct['ig_id'],
            'external_account_name' => !empty($acct['ig_username']) ? '@' . ltrim((string) $acct['ig_username'], '@') : (string) $acct['ig_name'],
            'auth_type' => 'oauth2',
            'status' => 'active',
            'scopes' => $permCheck['granted'],
            'config' => [
                'page_id' => (string) $acct['page_id'],
                'page_name' => (string) $acct['page_name'],
                'page_webhook_subscribed' => $subscribed,
                'page_webhook_fields' => $subRes['fields'],
                'page_webhook_error' => $subRes['error'],
                'webhook_subscribed' => $subscribed,
                'graph_version' => MetaOAuthService::getGraphVersion(),
                'connected_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            // Long-lived Page Access Tokens derived from long-lived User Tokens are non-expiring
            'token_expires_at' => null,
            'refresh_after_at' => null,
            'single_per_channel_compat' => true,
        ]
    );

    if (!$subscribed) {
        $subErr = $subRes['error'] ?: 'Page webhook subscription could not be verified automatically.';
        ChannelIntegrationService::markHealth($pdo, $integrationId, 'degraded', $subErr);
    }

    unset($_SESSION['ig_pending_oauth_accounts']);
    $uname = !empty($acct['ig_username']) ? '@' . ltrim((string) $acct['ig_username'], '@') : (string) $acct['ig_name'];
    header('Location: /dashboard/channels/?' . http_build_query([
        'ig_connected' => '1',
        'ig_account' => $uname,
    ]));
    exit;
} catch (Throwable $e) {
    error_log('Meta OAuth callback error: ' . $e->getMessage());
    metaOAuthRedirectError($channelType, 'oauth_exchange_failed', $e->getMessage());
}
