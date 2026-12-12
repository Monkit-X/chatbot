<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\GoogleEmailOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\SubscriptionEntitlementService;

function gmailOAuthRedirectError(string $code, string $detail = ''): never
{
    $params = ['gm_error' => $code];
    if ($detail !== '') {
        $params['gm_msg'] = mb_substr($detail, 0, 180);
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
        $desc = trim((string) ($_GET['error_description'] ?? 'Google authorization was cancelled or denied.'));
        gmailOAuthRedirectError($err === 'access_denied' ? 'oauth_denied' : 'oauth_error', $desc);
    }

    $rawState = trim((string) ($_GET['state'] ?? ''));
    $code = trim((string) ($_GET['code'] ?? ''));
    if ($rawState === '' || $code === '') {
        gmailOAuthRedirectError('invalid_callback_params', 'Missing authorization code or state.');
    }

    // Validate single-use, unexpired, tenant-bound OAuth state + PKCE verifier
    $stateRow = OAuthStateService::consumeState($pdo, $rawState, $organizationId, 'email_gmail');
    if (!$stateRow) {
        gmailOAuthRedirectError('invalid_or_expired_state', 'OAuth session expired or already used. Please try connecting again.');
    }

    $botId = (int) ($stateRow['bot_id'] ?? 0);
    $codeVerifier = (string) ($stateRow['code_verifier'] ?? '');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $redirectUri = (string) ($stateRow['redirect_uri'] ?: GoogleEmailOAuthService::resolveRedirectUri($_SERVER['HTTP_HOST'] ?? null, $isHttps));

    SaaSAuth::requireBotAccess($botId);

    $existing = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_gmail');
    $entCheck = SubscriptionEntitlementService::getExternalChannelEntitlement(
        $pdo,
        $organizationId,
        'email_gmail',
        $existing ? (int) $existing['id'] : null
    );
    if (empty($entCheck['allowed'])) {
        gmailOAuthRedirectError('plan_upgrade_required', (string) ($entCheck['reason'] ?? 'Plan does not permit Gmail integration.'));
    }

    $tokens = GoogleEmailOAuthService::exchangeCodeForTokens($code, $codeVerifier, $redirectUri);
    $profile = GoogleEmailOAuthService::fetchMailboxProfile($tokens['access_token']);

    $mailboxEmail = $profile['email'];
    $providerUserId = $profile['provider_user_id'];
    $refreshToken = $tokens['refresh_token'];
    if (($refreshToken === null || $refreshToken === '') && $existing) {
        $refreshToken = (string) ($existing['credentials_decrypted']['refresh_token'] ?? '');
    }
    if ($refreshToken === null || $refreshToken === '') {
        gmailOAuthRedirectError('missing_refresh_token', 'Google did not issue a refresh token. Revoke existing app consent in Google Account settings and reconnect.');
    }

    $credsPayload = [
        'mailbox_email' => $mailboxEmail,
        'provider_user_id' => $providerUserId,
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
        'email_gmail',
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
                'provider' => 'gmail',
                'mailbox_email' => $mailboxEmail,
                'provider_user_id' => $providerUserId,
                'oauth_connected' => true,
            ],
        ]
    );

    ChannelEmailMailboxService::upsertMailbox(
        $pdo,
        $organizationId,
        $integrationId,
        $botId,
        'email_gmail',
        'gmail',
        $mailboxEmail,
        $providerUserId,
        ['history_id' => $profile['history_id'] !== '' ? $profile['history_id'] : null]
    );

    $hydratedInt = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_gmail', null, $integrationId);
    $mailboxRow = ChannelEmailMailboxService::findByIntegration($pdo, $organizationId, $integrationId);
    if ($hydratedInt && $mailboxRow && GoogleEmailOAuthService::getPubSubTopic() !== '') {
        (new GmailAdapter())->renewPushSubscription($pdo, $hydratedInt, $mailboxRow);
    }

    // Queue asynchronous initial baseline sync (zero blocking inside OAuth callback)
    $initJob = ChannelQueueService::enqueue(
        $pdo,
        'email_gmail',
        'email_initial_sync',
        [
            'channel_type' => 'email_gmail',
            'organization_id' => $organizationId,
            'bot_id' => $botId,
            'channel_integration_id' => $integrationId,
            'notification' => ['reason' => 'oauth_initial_sync'],
        ],
        'gm_init_' . $organizationId . '_' . $integrationId . '_' . time(),
        $organizationId,
        $integrationId
    );
    if (!empty($initJob['job_id'])) {
        ChannelQueueService::triggerWorkerAsync((int) $initJob['job_id']);
    }

    header('Location: /dashboard/channels/?' . http_build_query([
        'gm_connected' => '1',
        'gm_email' => $mailboxEmail,
    ]));
    exit;
} catch (\Throwable $e) {
    error_log('Gmail OAuth callback error: ' . $e->getMessage());
    gmailOAuthRedirectError('callback_failed', $e->getMessage());
}
