<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\MicrosoftEmailOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\SubscriptionEntitlementService;

function msOAuthRedirectError(string $code, string $detail = ''): never
{
    $params = ['ms_error' => $code];
    if ($detail !== '') {
        $params['ms_msg'] = mb_substr($detail, 0, 180);
    }
    header('Location: /dashboard/channels/?' . http_build_query($params));
    exit;
}

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('channels.manage');

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    if (!empty($_GET['error'])) {
        $err = trim((string) $_GET['error']);
        $desc = trim((string) ($_GET['error_description'] ?? 'Microsoft authorization was cancelled or denied.'));
        msOAuthRedirectError($err === 'access_denied' ? 'oauth_denied' : 'oauth_error', $desc);
    }

    $rawState = trim((string) ($_GET['state'] ?? ''));
    $code = trim((string) ($_GET['code'] ?? ''));
    if ($rawState === '' || $code === '') {
        msOAuthRedirectError('invalid_callback_params', 'Missing authorization code or state.');
    }

    // Validate single-use, unexpired, tenant-bound OAuth state + PKCE code_verifier
    $stateRow = OAuthStateService::consumeState($pdo, $rawState, $organizationId, 'email_microsoft');
    if (!$stateRow) {
        msOAuthRedirectError('invalid_or_expired_state', 'OAuth session expired or already used. Please try connecting again.');
    }

    $botId = (int) ($stateRow['bot_id'] ?? 0);
    $codeVerifier = (string) ($stateRow['code_verifier'] ?? '');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $redirectUri = (string) ($stateRow['redirect_uri'] ?: MicrosoftEmailOAuthService::resolveRedirectUri($_SERVER['HTTP_HOST'] ?? null, $isHttps));

    SaaSAuth::requireBotAccess($botId);

    $existing = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_microsoft');
    $entCheck = SubscriptionEntitlementService::getExternalChannelEntitlement(
        $pdo,
        $organizationId,
        'email_microsoft',
        $existing ? (int) $existing['id'] : null
    );
    if (empty($entCheck['allowed'])) {
        msOAuthRedirectError('plan_upgrade_required', (string) ($entCheck['reason'] ?? 'Plan does not permit Microsoft 365 email integration.'));
    }

    $tokens = MicrosoftEmailOAuthService::exchangeCodeForTokens($code, $codeVerifier, $redirectUri);
    $profile = MicrosoftEmailOAuthService::fetchMailboxProfile($tokens['access_token'], $tokens['id_token'], $tokens['tid']);

    $mailboxEmail = $profile['email'];
    $providerUserId = $profile['provider_user_id'];
    $tenantId = $profile['tenant_id'];
    $refreshToken = $tokens['refresh_token'];
    if (($refreshToken === null || $refreshToken === '') && $existing) {
        $refreshToken = (string) ($existing['credentials_decrypted']['refresh_token'] ?? '');
    }
    if ($refreshToken === null || $refreshToken === '') {
        msOAuthRedirectError('missing_refresh_token', 'Microsoft did not issue an offline_access refresh token. Revoke app consent in Microsoft Account settings and reconnect.');
    }

    $credsPayload = [
        'mailbox_email' => $mailboxEmail,
        'provider_user_id' => $providerUserId,
        'tenant_id' => $tenantId,
        'access_token' => $tokens['access_token'],
        'refresh_token' => $refreshToken,
    ];
    if (!empty($tokens['id_token'])) {
        $credsPayload['id_token'] = $tokens['id_token'];
    }

    $integrationId = ChannelIntegrationService::saveIntegration(
        $pdo,
        $organizationId,
        $botId,
        'email_microsoft',
        $credsPayload,
        null,
        [
            'integration_id' => $existing ? (int) $existing['id'] : 0,
            'external_account_id' => $providerUserId,
            'external_account_name' => $mailboxEmail,
            'auth_type' => 'oauth2',
            'status' => 'active',
            'scopes' => $tokens['granted_scopes'],
            'token_expires_at' => $tokens['token_expires_at'],
            'refresh_after_at' => $tokens['refresh_after_at'],
            'config' => [
                'provider' => 'microsoft',
                'mailbox_email' => $mailboxEmail,
                'provider_user_id' => $providerUserId,
                'tenant_id' => $tenantId,
                'oauth_connected' => true,
            ],
        ]
    );

    ChannelEmailMailboxService::upsertMailbox(
        $pdo,
        $organizationId,
        $integrationId,
        $botId,
        'email_microsoft',
        'microsoft',
        $mailboxEmail,
        $providerUserId,
        [
            'tenant_id' => $tenantId,
        ]
    );

    $hydratedInt = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_microsoft', null, $integrationId);
    $mailboxRow = ChannelEmailMailboxService::findByIntegration($pdo, $organizationId, $integrationId);
    if ($hydratedInt && $mailboxRow) {
        $webhookUrl = MicrosoftEmailOAuthService::resolveWebhookUrl($_SERVER['HTTP_HOST'] ?? null, $isHttps);
        if (str_starts_with(strtolower($webhookUrl), 'https://')) {
            (new MicrosoftEmailAdapter())->renewPushSubscription($pdo, $hydratedInt, $mailboxRow);
        }
    }

    $initJob = ChannelQueueService::enqueue(
        $pdo,
        'email_microsoft',
        'email_initial_sync',
        [
            'channel_type' => 'email_microsoft',
            'organization_id' => $organizationId,
            'bot_id' => $botId,
            'channel_integration_id' => $integrationId,
            'notification' => ['reason' => 'oauth_initial_sync'],
        ],
        'ms_init_' . $organizationId . '_' . $integrationId . '_' . time(),
        $organizationId,
        $integrationId
    );
    if (!empty($initJob['job_id'])) {
        ChannelQueueService::triggerWorkerAsync((int) $initJob['job_id']);
    }

    header('Location: /dashboard/channels/?' . http_build_query([
        'ms_connected' => '1',
        'ms_email' => $mailboxEmail,
    ]));
    exit;
} catch (\Throwable $e) {
    error_log('Microsoft Email OAuth callback error: ' . $e->getMessage());
    msOAuthRedirectError('callback_failed', $e->getMessage());
}
