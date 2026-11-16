<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if (!SaaSAuth::hasPermission('integrations.view')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. integrations.view required.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    $orgId = SaaSAuth::organizationId();

    // 1. Webhooks stats
    $stmtWh = $db->prepare('
        SELECT
            COUNT(*) as total_webhooks,
            SUM(CASE WHEN status = "active" THEN 1 ELSE 0 END) as active_webhooks
        FROM webhooks
        WHERE organization_id = :org_id
    ');
    $stmtWh->execute([':org_id' => $orgId]);
    $whStats = $stmtWh->fetch(PDO::FETCH_ASSOC) ?: ['total_webhooks' => 0, 'active_webhooks' => 0];

    // 2. Deliveries stats
    $stmtDel = $db->prepare('
        SELECT
            COUNT(*) as total_deliveries,
            SUM(CASE WHEN status = "success" THEN 1 ELSE 0 END) as successful_deliveries,
            MAX(delivered_at) as last_delivery_at
        FROM webhook_deliveries
        WHERE organization_id = :org_id
    ');
    $stmtDel->execute([':org_id' => $orgId]);
    $delStats = $stmtDel->fetch(PDO::FETCH_ASSOC) ?: ['total_deliveries' => 0, 'successful_deliveries' => 0, 'last_delivery_at' => null];

    // 3. API Tokens stats
    $stmtTok = $db->prepare('
        SELECT
            COUNT(*) as total_tokens,
            SUM(CASE WHEN status = "active" THEN 1 ELSE 0 END) as active_tokens,
            MAX(last_used_at) as last_api_used_at
        FROM tenant_api_tokens
        WHERE organization_id = :org_id
    ');
    $stmtTok->execute([':org_id' => $orgId]);
    $tokStats = $stmtTok->fetch(PDO::FETCH_ASSOC) ?: ['total_tokens' => 0, 'active_tokens' => 0, 'last_api_used_at' => null];

    $totalWebhooks = (int)($whStats['total_webhooks'] ?? 0);
    $activeWebhooks = (int)($whStats['active_webhooks'] ?? 0);
    $totalTokens = (int)($tokStats['total_tokens'] ?? 0);
    $activeTokens = (int)($tokStats['active_tokens'] ?? 0);
    $totalDeliveries = (int)($delStats['total_deliveries'] ?? 0);
    $successfulDeliveries = (int)($delStats['successful_deliveries'] ?? 0);
    $successRate = $totalDeliveries > 0 ? round(($successfulDeliveries / $totalDeliveries) * 100, 1) : 100.0;

    $integrations = [
        [
            'id' => 'webhooks',
            'name' => 'Outgoing Webhooks',
            'category' => 'Developer & Events',
            'description' => 'Send real-time HTTP POST notifications to your backend or automation pipelines when conversations start, leads are captured, or contacts are updated.',
            'status' => $activeWebhooks > 0 ? 'active' : ($totalWebhooks > 0 ? 'configured' : 'available'),
            'connected_count' => $activeWebhooks,
            'is_native' => true,
            'icon' => 'webhook',
            'action_label' => 'Configure Webhooks',
            'tab' => 'webhooks'
        ],
        [
            'id' => 'rest_api',
            'name' => 'REST API Access',
            'category' => 'Developer & Events',
            'description' => 'Programmatically access your conversations, captured leads, customer contacts, and agent data using scoped API tokens.',
            'status' => $activeTokens > 0 ? 'active' : 'available',
            'connected_count' => $activeTokens,
            'is_native' => true,
            'icon' => 'code',
            'action_label' => 'Manage API Keys',
            'tab' => 'api_tokens'
        ],
        [
            'id' => 'zapier',
            'name' => 'Zapier',
            'category' => 'Automation',
            'description' => 'Connect your chatbot to 5,000+ apps. Trigger automated Zaps on new leads or conversation summaries.',
            'status' => 'coming_soon',
            'connected_count' => 0,
            'is_native' => false,
            'icon' => 'zapier',
            'action_label' => 'Coming Soon',
            'tab' => null
        ],
        [
            'id' => 'make',
            'name' => 'Make (Integromat)',
            'category' => 'Automation',
            'description' => 'Build visual multi-step automated workflows when visitors interact with your AI chatbots.',
            'status' => 'coming_soon',
            'connected_count' => 0,
            'is_native' => false,
            'icon' => 'make',
            'action_label' => 'Coming Soon',
            'tab' => null
        ],
        [
            'id' => 'slack',
            'name' => 'Slack Notifications',
            'category' => 'Messaging & Alerts',
            'description' => 'Receive instant alerts in your team Slack channels whenever high-value leads are captured or human handoff is requested.',
            'status' => 'coming_soon',
            'connected_count' => 0,
            'is_native' => false,
            'icon' => 'slack',
            'action_label' => 'Coming Soon',
            'tab' => null
        ],
        [
            'id' => 'hubspot',
            'name' => 'HubSpot CRM',
            'category' => 'CRM & Sales',
            'description' => 'Automatically sync captured chatbot leads and conversation transcripts directly into your HubSpot CRM pipeline.',
            'status' => 'coming_soon',
            'connected_count' => 0,
            'is_native' => false,
            'icon' => 'hubspot',
            'action_label' => 'Coming Soon',
            'tab' => null
        ],
        [
            'id' => 'salesforce',
            'name' => 'Salesforce',
            'category' => 'CRM & Sales',
            'description' => 'Create Salesforce leads, update customer records, and log AI conversations seamlessly.',
            'status' => 'coming_soon',
            'connected_count' => 0,
            'is_native' => false,
            'icon' => 'salesforce',
            'action_label' => 'Coming Soon',
            'tab' => null
        ],
        [
            'id' => 'email_alerts',
            'name' => 'Email Lead Digest',
            'category' => 'Notifications',
            'description' => 'Send instant email notifications to sales managers with lead summaries and transcripts.',
            'status' => 'coming_soon',
            'connected_count' => 0,
            'is_native' => false,
            'icon' => 'mail',
            'action_label' => 'Coming Soon',
            'tab' => null
        ]
    ];

    echo json_encode([
        'success' => true,
        'summary' => [
            'total_webhooks' => $totalWebhooks,
            'active_webhooks' => $activeWebhooks,
            'total_tokens' => $totalTokens,
            'active_tokens' => $activeTokens,
            'total_deliveries' => $totalDeliveries,
            'successful_deliveries' => $successfulDeliveries,
            'success_rate' => $successRate,
            'last_delivery_at' => $delStats['last_delivery_at'],
            'last_api_used_at' => $tokStats['last_api_used_at']
        ],
        'integrations' => $integrations
    ]);
} catch (Throwable $e) {
    error_log('Integrations overview error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load integrations summary.']);
}
