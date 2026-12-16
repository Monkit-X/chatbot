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

    if ($method === 'GET') {
        SaaSAuth::requirePermission('channels.view');

        $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'messenger');
        $entitlement = SubscriptionEntitlementService::getExternalChannelEntitlement(
            $pdo,
            $organizationId,
            'messenger',
            $integration ? (int) $integration['id'] : null
        );

        $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        $webhookUrl = "{$proto}://{$host}/api/channels/messenger/webhook.php";

        if (!$integration) {
            echo json_encode([
                'success' => true,
                'configured' => false,
                'status' => 'setup_required',
                'oauth_connected' => false,
                'webhook_readiness' => 'incomplete',
                'meta_app_configured' => MetaOAuthService::isConfigured(),
                'graph_version' => MetaOAuthService::getGraphVersion(),
                'webhook_url' => $webhookUrl,
                'entitlement' => $entitlement,
                'message' => 'Facebook Messenger is not connected yet.',
            ]);
            exit;
        }

        $creds = $integration['credentials_decrypted'] ?? [];
        $token = (string) ($creds['page_access_token'] ?? ($creds['access_token'] ?? ''));
        $config = $integration['config_decoded'] ?? [];
        $healthStatus = (string) ($integration['health_status'] ?? 'healthy');
        $pageSubscribed = !empty($config['page_webhook_subscribed'] ?? ($config['webhook_subscribed'] ?? false));
        $appVerifiedAt = MetaOAuthService::getAppWebhookChallengeVerifiedAt('messenger');
        $liveEventReceived = !empty($integration['last_event_at']);

        if ($pageSubscribed && $liveEventReceived) {
            $webhookReadiness = 'live_verified';
        } elseif ($pageSubscribed && $appVerifiedAt !== null) {
            $webhookReadiness = 'callback_verified';
        } elseif ($pageSubscribed) {
            $webhookReadiness = 'page_only_unverified';
        } else {
            $webhookReadiness = 'incomplete';
        }

        echo json_encode([
            'success' => true,
            'configured' => true,
            'integration_id' => (int) $integration['id'],
            'status' => $integration['status'],
            'oauth_connected' => true,
            'health_status' => $healthStatus,
            'reconnect_required' => in_array($healthStatus, ['token_expired', 'error'], true),
            'last_error' => $integration['last_error'] ?? null,
            'last_event_at' => $integration['last_event_at'] ?? null,
            'last_health_check_at' => $integration['last_health_check_at'] ?? null,
            'bot_id' => (int) $integration['bot_id'],
            'bot_name' => $integration['bot_name'],
            'page_id' => $integration['external_account_id'] ?: ($creds['page_id'] ?? ($config['page_id'] ?? null)),
            'page_name' => $integration['external_account_name'] ?: ($creds['page_name'] ?? ($config['page_name'] ?? null)),
            'graph_version' => MetaOAuthService::getGraphVersion(),
            'page_webhook_subscribed' => $pageSubscribed,
            'page_webhook_error' => $config['page_webhook_error'] ?? null,
            'app_webhook_verified_at' => $appVerifiedAt,
            'live_webhook_received' => $liveEventReceived,
            'webhook_readiness' => $webhookReadiness,
            'scopes' => !empty($integration['scopes']) ? (json_decode((string) $integration['scopes'], true) ?: []) : [],
            'has_token' => ($token !== ''),
            'token_preview' => $token !== '' ? CryptoService::maskSecret($token, 6, 4) : null,
            'meta_app_configured' => MetaOAuthService::isConfigured(),
            'webhook_url' => $webhookUrl,
            'entitlement' => $entitlement,
            'updated_at' => $integration['updated_at'],
        ]);
        exit;
    }

    if ($method === 'POST' || $method === 'DELETE') {
        SaaSAuth::requirePermission('channels.manage');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = $method === 'DELETE' ? 'disconnect' : strtolower(trim((string) ($input['action'] ?? '')));
        $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, 'messenger');

        if ($action === 'disconnect') {
            $unsubState = 'not_connected';
            $unsubBool = false;
            $msg = 'Facebook Messenger was not connected.';

            if ($integration) {
                $creds = $integration['credentials_decrypted'] ?? [];
                $config = $integration['config_decoded'] ?? [];
                $pageId = (string) ($integration['external_account_id'] ?? ($creds['page_id'] ?? ($config['page_id'] ?? '')));
                $pageToken = (string) ($creds['page_access_token'] ?? ($creds['access_token'] ?? ''));
                $wasPageSubscribed = !empty($config['page_webhook_subscribed'] ?? ($config['webhook_subscribed'] ?? false));

                if (!$wasPageSubscribed) {
                    $unsubState = 'not_subscribed_skip';
                    $msg = 'Facebook Messenger disconnected locally (no Page webhook subscription had been created).';
                } elseif (str_starts_with($pageToken, 'mock_')) {
                    $unsubState = 'mock_token_skip';
                    $msg = 'Facebook Messenger disconnected locally (test token skipped remote Page unsubscribe).';
                } elseif ($pageId !== '' && $pageToken !== '') {
                    $unsubRes = MetaOAuthService::unsubscribePageAppDetailed($pageId, $pageToken);
                    if (!empty($unsubRes['unsubscribed'])) {
                        $unsubBool = true;
                        $unsubState = 'unsubscribed';
                        $msg = 'Facebook Messenger disconnected and Page webhook subscription removed.';
                    } else {
                        $unsubState = 'remote_unsubscribe_failed';
                        $msg = 'Facebook Messenger disconnected locally; remote Page webhook unsubscribe could not be confirmed.';
                    }
                } else {
                    $unsubState = 'missing_page_credentials';
                    $msg = 'Facebook Messenger disconnected locally (missing Page credentials for remote unsubscribe).';
                }

                $pdo->prepare('DELETE FROM channel_integrations WHERE id = ? AND organization_id = ?')
                    ->execute([(int) $integration['id'], $organizationId]);
            }
            unset($_SESSION['fb_pending_oauth_pages']);
            echo json_encode([
                'success' => true,
                'page_webhook_unsubscribed' => $unsubBool,
                'page_webhook_unsubscribe_state' => $unsubState,
                'message' => $msg,
            ]);
            exit;
        }

        if (!$integration) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Facebook Messenger is not connected.']);
            exit;
        }

        if ($action === 'check_health') {
            $creds = $integration['credentials_decrypted'] ?? [];
            $config = is_array($integration['config_decoded'] ?? null) ? $integration['config_decoded'] : [];
            $pageId = (string) ($integration['external_account_id'] ?? ($creds['page_id'] ?? ($config['page_id'] ?? '')));
            $pageToken = (string) ($creds['page_access_token'] ?? ($creds['access_token'] ?? ''));

            if (str_starts_with($pageToken, 'mock_')) {
                ChannelIntegrationService::markHealth($pdo, (int) $integration['id'], 'healthy', null);
                echo json_encode([
                    'success' => true,
                    'health_status' => 'healthy',
                    'reconnect_required' => false,
                    'page_webhook_subscribed' => !empty($config['page_webhook_subscribed'] ?? ($config['webhook_subscribed'] ?? false)),
                ]);
                exit;
            }

            $hc = MetaOAuthService::checkPageTokenHealth($pageId, $pageToken);
            if ($hc['valid']) {
                $pageCheck = $pageId !== ''
                    ? MetaOAuthService::verifyPageAppSubscription($pageId, $pageToken)
                    : ['subscribed' => false, 'subscribed_fields' => [], 'error' => 'Missing Page ID'];
                $config['page_webhook_subscribed'] = !empty($pageCheck['subscribed']);
                $config['webhook_subscribed'] = !empty($pageCheck['subscribed']);
                $config['page_webhook_fields'] = $pageCheck['subscribed_fields'];
                $config['page_webhook_error'] = $pageCheck['error'];
                $pdo->prepare('UPDATE channel_integrations SET config = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND organization_id = ?')
                    ->execute([json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', (int) $integration['id'], $organizationId]);

                $newStatus = !empty($pageCheck['subscribed']) ? 'healthy' : 'degraded';
                $newErr = !empty($pageCheck['subscribed']) ? null : ($pageCheck['error'] ?: 'Page app subscription inactive on Meta.');
                ChannelIntegrationService::markHealth($pdo, (int) $integration['id'], $newStatus, $newErr);
                echo json_encode([
                    'success' => true,
                    'health_status' => $newStatus,
                    'reconnect_required' => false,
                    'page_webhook_subscribed' => !empty($pageCheck['subscribed']),
                    'page_webhook_fields' => $pageCheck['subscribed_fields'],
                    'error' => $newErr,
                ]);
            } else {
                $newStatus = (($hc['error_code'] ?? 0) === 190 || ($hc['error_code'] ?? 0) === 401) ? 'token_expired' : 'error';
                ChannelIntegrationService::markHealth($pdo, (int) $integration['id'], $newStatus, $hc['error']);
                echo json_encode([
                    'success' => true,
                    'health_status' => $newStatus,
                    'reconnect_required' => true,
                    'error' => $hc['error'],
                ]);
            }
            exit;
        }

        if ($action === 'switch_bot') {
            $newBotId = (int) ($input['bot_id'] ?? 0);
            SaaSAuth::requireBotAccess($newBotId);
            $pdo->prepare('UPDATE channel_integrations SET bot_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND organization_id = ?')
                ->execute([$newBotId, (int) $integration['id'], $organizationId]);
            echo json_encode(['success' => true, 'message' => 'Facebook Messenger linked AI agent updated.', 'bot_id' => $newBotId]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (Throwable $e) {
    error_log('Messenger status endpoint error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process Facebook Messenger status request.']);
}
