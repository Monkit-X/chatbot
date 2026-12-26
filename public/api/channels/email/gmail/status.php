<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\GoogleEmailOAuthService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
    $scheme = $isHttps ? 'https' : 'http';
    $webhookUrl = "{$scheme}://{$host}/api/channels/email/gmail/webhook.php";
    $redirectUri = GoogleEmailOAuthService::resolveRedirectUri($host, $isHttps);

    if ($method === 'GET') {
        SaaSAuth::requirePermission('channels.view');

        $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_gmail');
        $entitlement = SubscriptionEntitlementService::getExternalChannelEntitlement(
            $pdo,
            $organizationId,
            'email_gmail',
            $integration ? (int) $integration['id'] : null
        );

        $diag = GoogleEmailOAuthService::getConfigurationDiagnostics($host, $isHttps);

        if (!$integration) {
            echo json_encode([
                'success' => true,
                'configured' => false,
                'status' => 'setup_required',
                'oauth_connected' => false,
                'google_oauth_configured' => $diag['oauth_configured'],
                'missing_env_vars' => $diag['missing_env_vars'],
                'pubsub_topic_configured' => $diag['pubsub_topic_configured'],
                'redirect_uri' => $redirectUri,
                'redirect_uri_valid' => $diag['redirect_uri_path_valid'],
                'config_warnings' => $diag['config_warnings'],
                'webhook_url' => $webhookUrl,
                'entitlement' => $entitlement,
            ]);
            exit;
        }

        $mailbox = ChannelEmailMailboxService::findByIntegration($pdo, $organizationId, (int) $integration['id']);
        $creds = $integration['credentials_decrypted'] ?? [];
        $accessToken = (string) ($creds['access_token'] ?? '');
        $refreshToken = (string) ($creds['refresh_token'] ?? '');
        $healthStatus = (string) ($integration['health_status'] ?? 'healthy');
        $watchExpiresAt = $mailbox['watch_expires_at'] ?? null;
        $watchActive = $watchExpiresAt !== null && strtotime((string) $watchExpiresAt . ' UTC') > time();

        echo json_encode([
            'success' => true,
            'configured' => true,
            'integration_id' => (int) $integration['id'],
            'status' => $integration['status'],
            'oauth_connected' => true,
            'bot_id' => (int) $integration['bot_id'],
            'bot_name' => $integration['bot_name'],
            'mailbox_email' => $mailbox['mailbox_email'] ?? ($integration['external_account_name'] ?? ''),
            'provider_user_id' => $mailbox['provider_user_id'] ?? $integration['external_account_id'],
            'health_status' => $healthStatus,
            'reconnect_required' => in_array($healthStatus, ['token_expired', 'error'], true) || $refreshToken === '',
            'last_error' => $integration['last_error'] ?? null,
            'last_event_at' => $integration['last_event_at'] ?? null,
            'last_sync_at' => $mailbox['last_sync_at'] ?? null,
            'last_sync_error' => $mailbox['last_sync_error'] ?? null,
            'history_id' => $mailbox['history_id'] ?? null,
            'initial_sync_completed' => !empty($mailbox['initial_sync_completed']),
            'watch_expires_at' => $watchExpiresAt,
            'watch_active' => $watchActive,
            'token_expires_at' => $integration['token_expires_at'] ?? null,
            'refresh_after_at' => $integration['refresh_after_at'] ?? null,
            'scopes' => !empty($integration['scopes']) ? (json_decode((string) $integration['scopes'], true) ?: []) : [],
            'has_token' => $accessToken !== '',
            'has_refresh_token' => $refreshToken !== '',
            'token_preview' => $accessToken !== '' ? CryptoService::maskSecret($accessToken, 6, 4) : null,
            'google_oauth_configured' => $diag['oauth_configured'],
            'missing_env_vars' => $diag['missing_env_vars'],
            'pubsub_topic_configured' => $diag['pubsub_topic_configured'],
            'redirect_uri' => $redirectUri,
            'redirect_uri_valid' => $diag['redirect_uri_path_valid'],
            'config_warnings' => $diag['config_warnings'],
            'webhook_url' => $webhookUrl,
            'entitlement' => $entitlement,
        ]);
        exit;
    }

    SaaSAuth::requirePermission('channels.manage');
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'email_gmail');
    if (!$integration) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Gmail integration is not configured.']);
        exit;
    }
    $integrationId = (int) $integration['id'];
    $mailbox = ChannelEmailMailboxService::findByIntegration($pdo, $organizationId, $integrationId);

    if ($method === 'DELETE') {
        $creds = $integration['credentials_decrypted'] ?? [];
        if (!empty($creds['refresh_token'])) {
            GoogleEmailOAuthService::revokeToken((string) $creds['refresh_token']);
        } elseif (!empty($creds['access_token'])) {
            GoogleEmailOAuthService::revokeToken((string) $creds['access_token']);
        }

        $pdo->prepare('DELETE FROM channel_email_mailboxes WHERE channel_integration_id = ? AND organization_id = ?')
            ->execute([$integrationId, $organizationId]);
        $pdo->prepare('DELETE FROM channel_integrations WHERE id = ? AND organization_id = ?')
            ->execute([$integrationId, $organizationId]);
        \App\Services\Channels\EmailOAuthRenewalPolicy::clearStatesForIntegration($pdo, 'gmail', $integrationId, $mailbox ? (int) $mailbox['id'] : null);

        echo json_encode(['success' => true, 'message' => 'Gmail mailbox disconnected.', 'disconnected' => true]);
        exit;
    }

    if ($method === 'POST') {
        $action = trim((string) ($input['action'] ?? ''));

        if ($action === 'switch_bot') {
            $newBotId = (int) ($input['bot_id'] ?? 0);
            if ($newBotId <= 0) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Valid bot_id is required.']);
                exit;
            }
            SaaSAuth::requireBotAccess($newBotId);
            $pdo->prepare('UPDATE channel_integrations SET bot_id = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                ->execute([$newBotId, $integrationId, $organizationId]);
            $pdo->prepare('UPDATE channel_email_mailboxes SET bot_id = ?, updated_at = CURRENT_TIMESTAMP WHERE channel_integration_id = ? AND organization_id = ?')
                ->execute([$newBotId, $integrationId, $organizationId]);
            echo json_encode(['success' => true, 'message' => 'Gmail linked AI agent updated.', 'bot_id' => $newBotId]);
            exit;
        }

        if ($action === 'refresh_token') {
            $res = GoogleEmailOAuthService::refreshAccessToken($pdo, $integration, true);
            if (empty($res['ok'])) {
                http_response_code(!empty($res['token_expired']) ? 401 : 422);
                echo json_encode(['success' => false, 'error' => (string) ($res['error'] ?? 'Token refresh failed'), 'token_expired' => !empty($res['token_expired'])]);
                exit;
            }
            echo json_encode(['success' => true, 'message' => 'Gmail access token refreshed.']);
            exit;
        }

        if ($action === 'renew_watch') {
            if (!$mailbox) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Mailbox metadata missing.']);
                exit;
            }
            $res = (new GmailAdapter())->renewPushSubscription($pdo, $integration, $mailbox);
            if (empty($res['success'])) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => (string) ($res['error'] ?? 'Watch renewal failed')]);
                exit;
            }
            echo json_encode(['success' => true, 'message' => 'Gmail Pub/Sub watch renewed.', 'expires_at' => $res['expires_at'] ?? null]);
            exit;
        }

        if ($action === 'sync_now') {
            $job = ChannelQueueService::enqueue(
                $pdo,
                'email_gmail',
                'email_reconcile',
                [
                    'channel_type' => 'email_gmail',
                    'organization_id' => $organizationId,
                    'bot_id' => (int) $integration['bot_id'],
                    'channel_integration_id' => $integrationId,
                    'notification' => ['reason' => 'manual_sync'],
                ],
                'gm_manual_' . $organizationId . '_' . $integrationId . '_' . floor(time() / 30),
                $organizationId,
                $integrationId
            );
            if (!empty($job['job_id'])) {
                ChannelQueueService::triggerWorkerAsync((int) $job['job_id']);
            }
            echo json_encode(['success' => true, 'message' => 'Gmail sync queued.', 'queued' => true, 'job_uuid' => $job['job_uuid'] ?? null]);
            exit;
        }

        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Unsupported action.']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    error_log('Gmail status API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Gmail status request failed.']);
}
