<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\GoogleEmailOAuthService;
use App\Services\Channels\MicrosoftEmailOAuthService;
use App\Services\SubscriptionEntitlementService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

// Allow channels.view or integrations.view or agents.view
if (!SaaSAuth::hasPermission('channels.view') && !SaaSAuth::hasPermission('integrations.view') && !SaaSAuth::hasPermission('agents.view')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    // 1. Get bot statistics for this organization
    $stmt = $db->prepare('
        SELECT
            COUNT(DISTINCT b.id) as total_bots,
            COUNT(DISTINCT CASE WHEN b.status = "active" AND k.status = "active" THEN b.id END) as active_bots,
            COUNT(DISTINCT c.id) as total_conversations,
            COUNT(DISTINCT l.id) as total_leads,
            MAX(c.created_at) as last_conversation_at
        FROM bots b
        LEFT JOIN api_keys k ON k.bot_id = b.id AND k.status = "active"
        LEFT JOIN conversations c ON c.bot_id = b.id
        LEFT JOIN leads l ON l.bot_id = b.id
        WHERE b.organization_id = :organization_id
    ');

    $stmt->execute([':organization_id' => $organizationId]);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
        'total_bots' => 0,
        'active_bots' => 0,
        'total_conversations' => 0,
        'total_leads' => 0,
        'last_conversation_at' => null
    ];

    $hasActiveBot = (int)$stats['active_bots'] > 0;
    $hasAnyBot = (int)$stats['total_bots'] > 0;

    $widgetStatus = 'inactive';
    if ($hasActiveBot) {
        $widgetStatus = 'active';
    } elseif ($hasAnyBot) {
        $widgetStatus = 'setup_required';
    }

    // 2. Fetch active omnichannel integrations
    $ciStmt = $db->prepare('SELECT id, channel_type, external_account_id, external_account_name, health_status, last_error, last_event_at, status, bot_id, updated_at FROM channel_integrations WHERE organization_id = :org_id');
    $ciStmt->execute([':org_id' => $organizationId]);
    $integrationsMap = [];
    while ($r = $ciStmt->fetch(PDO::FETCH_ASSOC)) {
        $integrationsMap[$r['channel_type']] = $r;
    }

    // Per-channel conversation stats (isolated strictly to organization bots)
    $chConvStmt = $db->prepare(
        'SELECT c.channel, COUNT(c.id) AS total_convs, MAX(c.updated_at) AS last_at
         FROM conversations c
         INNER JOIN bots b ON b.id = c.bot_id
         WHERE b.organization_id = :org_id AND c.deleted_at IS NULL
         GROUP BY c.channel'
    );
    $chConvStmt->execute([':org_id' => $organizationId]);
    $channelConvStats = [];
    while ($cr = $chConvStmt->fetch(PDO::FETCH_ASSOC)) {
        $channelConvStats[strtolower((string) $cr['channel'])] = [
            'count' => (int) $cr['total_convs'],
            'last_at' => $cr['last_at'],
        ];
    }

    $extEntitlement = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId);
    $waEnt = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId, 'whatsapp', isset($integrationsMap['whatsapp']) ? (int) $integrationsMap['whatsapp']['id'] : null);
    $tgEnt = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId, 'telegram', isset($integrationsMap['telegram']) ? (int) $integrationsMap['telegram']['id'] : null);
    $igEnt = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId, 'instagram', isset($integrationsMap['instagram']) ? (int) $integrationsMap['instagram']['id'] : null);
    $fbEnt = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId, 'messenger', isset($integrationsMap['messenger']) ? (int) $integrationsMap['messenger']['id'] : null);
    $gmEnt = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId, 'email_gmail', isset($integrationsMap['email_gmail']) ? (int) $integrationsMap['email_gmail']['id'] : null);
    $msEnt = SubscriptionEntitlementService::getExternalChannelEntitlement($db, $organizationId, 'email_microsoft', isset($integrationsMap['email_microsoft']) ? (int) $integrationsMap['email_microsoft']['id'] : null);

    $waActive = isset($integrationsMap['whatsapp']) && $integrationsMap['whatsapp']['status'] === 'active';
    $tgActive = isset($integrationsMap['telegram']) && $integrationsMap['telegram']['status'] === 'active';
    $igRow = $integrationsMap['instagram'] ?? null;
    $igActive = $igRow && $igRow['status'] === 'active';
    $igHealth = $igRow ? (string) ($igRow['health_status'] ?? 'healthy') : 'healthy';
    $igReconnect = $igActive && in_array($igHealth, ['token_expired', 'error'], true);

    $fbRow = $integrationsMap['messenger'] ?? null;
    $fbActive = $fbRow && $fbRow['status'] === 'active';
    $fbHealth = $fbRow ? (string) ($fbRow['health_status'] ?? 'healthy') : 'healthy';
    $fbReconnect = $fbActive && in_array($fbHealth, ['token_expired', 'error'], true);

    $gmDiag = GoogleEmailOAuthService::getConfigurationDiagnostics();
    $gmRow = $integrationsMap['email_gmail'] ?? null;
    $gmActive = $gmRow && $gmRow['status'] === 'active';
    $gmHealth = $gmRow ? (string) ($gmRow['health_status'] ?? 'healthy') : 'healthy';
    $gmReconnect = $gmActive && in_array($gmHealth, ['token_expired', 'error'], true);
    $gmMailbox = null;
    if ($gmRow) {
        $mbStmt = $db->prepare('SELECT mailbox_email, watch_expires_at, last_sync_at FROM channel_email_mailboxes WHERE channel_integration_id = :int_id AND organization_id = :org_id LIMIT 1');
        $mbStmt->execute([':int_id' => (int) $gmRow['id'], ':org_id' => $organizationId]);
        $gmMailbox = $mbStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $msDiag = MicrosoftEmailOAuthService::getConfigurationDiagnostics();
    $msRow = $integrationsMap['email_microsoft'] ?? null;
    $msActive = $msRow && $msRow['status'] === 'active';
    $msHealth = $msRow ? (string) ($msRow['health_status'] ?? 'healthy') : 'healthy';
    $msReconnect = $msActive && in_array($msHealth, ['token_expired', 'error'], true);
    $msMailbox = null;
    if ($msRow) {
        $msMbStmt = $db->prepare('SELECT mailbox_email, subscription_expires_at, last_sync_at FROM channel_email_mailboxes WHERE channel_integration_id = :int_id AND organization_id = :org_id LIMIT 1');
        $msMbStmt->execute([':int_id' => (int) $msRow['id'], ':org_id' => $organizationId]);
        $msMailbox = $msMbStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $activeChannelsCount = ($hasActiveBot ? 1 : 0) + ($waActive ? 1 : 0) + ($tgActive ? 1 : 0) + ($igActive ? 1 : 0) + ($fbActive ? 1 : 0) + ($gmActive ? 1 : 0) + ($msActive ? 1 : 0);

    $channels = [
        [
            'id' => 'website_widget',
            'name' => 'Website Chatbot Widget',
            'type' => 'website_widget',
            'category' => 'Live Chat & Web',
            'status' => $widgetStatus,
            'is_supported' => true,
            'is_connected' => $hasActiveBot,
            'configured_agents_count' => (int)$stats['total_bots'],
            'total_conversations' => $channelConvStats['website']['count'] ?? (int)$stats['total_conversations'],
            'total_leads' => (int)$stats['total_leads'],
            'last_activity_at' => $stats['last_conversation_at'],
            'icon' => 'globe',
            'description' => 'Embed an AI conversational widget directly on your website to assist visitors 24/7 and capture qualified leads in real time.',
            'action_label' => 'Configure Widget'
        ],
        [
            'id' => 'whatsapp',
            'name' => 'WhatsApp Business',
            'type' => 'whatsapp',
            'category' => 'Messaging Apps',
            'status' => $waActive ? 'active' : 'setup_required',
            'is_supported' => true,
            'is_connected' => $waActive,
            'entitled' => !empty($waEnt['allowed']),
            'entitlement_reason' => $waEnt['reason'] ?? null,
            'configured_agents_count' => $waActive ? 1 : 0,
            'total_conversations' => $channelConvStats['whatsapp']['count'] ?? 0,
            'total_leads' => 0,
            'last_activity_at' => $waActive ? ($channelConvStats['whatsapp']['last_at'] ?? $integrationsMap['whatsapp']['updated_at']) : null,
            'icon' => 'whatsapp',
            'description' => 'Deploy your AI assistant to official WhatsApp Business accounts via the Meta Cloud API for high-conversion messaging.',
            'action_label' => $waActive ? 'Manage WhatsApp' : 'Connect WhatsApp'
        ],
        [
            'id' => 'instagram',
            'name' => 'Instagram Direct',
            'type' => 'instagram',
            'category' => 'Social Media',
            'status' => $igReconnect ? 'error' : ($igActive ? 'active' : 'setup_required'),
            'health_status' => $igHealth,
            'reconnect_required' => $igReconnect,
            'external_account_name' => $igRow['external_account_name'] ?? null,
            'is_supported' => true,
            'is_connected' => $igActive,
            'entitled' => !empty($igEnt['allowed']),
            'entitlement_reason' => $igEnt['reason'] ?? null,
            'configured_agents_count' => $igActive ? 1 : 0,
            'total_conversations' => $channelConvStats['instagram']['count'] ?? 0,
            'total_leads' => 0,
            'last_activity_at' => $igActive ? ($igRow['last_event_at'] ?? ($channelConvStats['instagram']['last_at'] ?? $igRow['updated_at'])) : null,
            'icon' => 'instagram',
            'description' => 'Connect your Instagram Professional account via Meta Facebook Login to answer customer direct messages with AI and human handover.',
            'action_label' => $igReconnect ? 'Reconnect Instagram' : ($igActive ? 'Manage Instagram' : 'Connect Instagram')
        ],
        [
            'id' => 'messenger',
            'name' => 'Facebook Messenger',
            'type' => 'messenger',
            'category' => 'Social Media',
            'status' => $fbReconnect ? 'error' : ($fbActive ? 'active' : 'setup_required'),
            'health_status' => $fbHealth,
            'reconnect_required' => $fbReconnect,
            'external_account_name' => $fbRow['external_account_name'] ?? null,
            'is_supported' => true,
            'is_connected' => $fbActive,
            'entitled' => !empty($fbEnt['allowed']),
            'entitlement_reason' => $fbEnt['reason'] ?? null,
            'configured_agents_count' => $fbActive ? 1 : 0,
            'total_conversations' => $channelConvStats['messenger']['count'] ?? 0,
            'total_leads' => 0,
            'last_activity_at' => $fbActive ? ($fbRow['last_event_at'] ?? ($channelConvStats['messenger']['last_at'] ?? $fbRow['updated_at'])) : null,
            'icon' => 'messenger',
            'description' => 'Connect a Facebook Page via Meta OAuth to answer Messenger inquiries automatically with AI and human handover.',
            'action_label' => $fbReconnect ? 'Reconnect Page' : ($fbActive ? 'Manage Messenger' : 'Connect Messenger')
        ],
        [
            'id' => 'telegram',
            'name' => 'Telegram Bot',
            'type' => 'telegram',
            'category' => 'Messaging Apps',
            'status' => $tgActive ? 'active' : 'setup_required',
            'is_supported' => true,
            'is_connected' => $tgActive,
            'entitled' => !empty($tgEnt['allowed']),
            'entitlement_reason' => $tgEnt['reason'] ?? null,
            'configured_agents_count' => $tgActive ? 1 : 0,
            'total_conversations' => $channelConvStats['telegram']['count'] ?? 0,
            'total_leads' => 0,
            'last_activity_at' => $tgActive ? ($channelConvStats['telegram']['last_at'] ?? $integrationsMap['telegram']['updated_at']) : null,
            'icon' => 'telegram',
            'description' => 'Connect a Telegram bot token to provide support in group chats and private customer direct messages.',
            'action_label' => $tgActive ? 'Manage Telegram' : 'Connect Telegram'
        ],
        [
            'id' => 'slack',
            'name' => 'Slack Workspace App',
            'type' => 'slack',
            'category' => 'Team Collaboration',
            'status' => 'coming_soon',
            'is_supported' => false,
            'is_connected' => false,
            'configured_agents_count' => 0,
            'total_conversations' => 0,
            'total_leads' => 0,
            'last_activity_at' => null,
            'icon' => 'slack',
            'description' => 'Integrate internal workspace helpdesk and knowledge base bots directly into Slack channels.',
            'action_label' => 'Coming Soon'
        ],
        [
            'id' => 'email_gmail',
            'name' => 'Gmail AI Assistant',
            'type' => 'email_gmail',
            'category' => 'Email & Ticketing',
            'status' => $gmReconnect ? 'error' : ($gmActive ? 'active' : 'setup_required'),
            'health_status' => $gmHealth,
            'reconnect_required' => $gmReconnect,
            'external_account_name' => $gmMailbox['mailbox_email'] ?? ($gmRow['external_account_name'] ?? null),
            'mailbox_email' => $gmMailbox['mailbox_email'] ?? ($gmRow['external_account_name'] ?? null),
            'watch_expires_at' => $gmMailbox['watch_expires_at'] ?? null,
            'last_sync_at' => $gmMailbox['last_sync_at'] ?? null,
            'is_supported' => true,
            'is_connected' => $gmActive,
            'oauth_configured' => $gmDiag['oauth_configured'],
            'missing_env_vars' => $gmDiag['missing_env_vars'],
            'config_warnings' => $gmDiag['config_warnings'],
            'entitled' => !empty($gmEnt['allowed']),
            'entitlement_reason' => $gmEnt['reason'] ?? null,
            'configured_agents_count' => $gmActive ? 1 : 0,
            'total_conversations' => $channelConvStats['email_gmail']['count'] ?? 0,
            'total_leads' => 0,
            'last_activity_at' => $gmActive ? ($gmRow['last_event_at'] ?? ($gmMailbox['last_sync_at'] ?? ($channelConvStats['email_gmail']['last_at'] ?? $gmRow['updated_at']))) : null,
            'icon' => 'mail',
            'description' => 'Connect your Gmail mailbox directly via Google OAuth to auto-reply to support emails in their original threads.',
            'action_label' => $gmReconnect ? 'Reconnect Gmail' : ($gmActive ? 'Manage Gmail' : ($gmDiag['oauth_configured'] ? 'Connect Gmail' : 'OAuth Setup Required'))
        ],
        [
            'id' => 'email_microsoft',
            'name' => 'Microsoft 365 Email AI',
            'type' => 'email_microsoft',
            'category' => 'Email & Ticketing',
            'status' => $msReconnect ? 'error' : ($msActive ? 'active' : 'setup_required'),
            'health_status' => $msHealth,
            'reconnect_required' => $msReconnect,
            'external_account_name' => $msMailbox['mailbox_email'] ?? ($msRow['external_account_name'] ?? null),
            'mailbox_email' => $msMailbox['mailbox_email'] ?? ($msRow['external_account_name'] ?? null),
            'subscription_expires_at' => $msMailbox['subscription_expires_at'] ?? null,
            'last_sync_at' => $msMailbox['last_sync_at'] ?? null,
            'is_supported' => true,
            'is_connected' => $msActive,
            'oauth_configured' => $msDiag['oauth_configured'],
            'missing_env_vars' => $msDiag['missing_env_vars'],
            'config_warnings' => $msDiag['config_warnings'],
            'entitled' => !empty($msEnt['allowed']),
            'entitlement_reason' => $msEnt['reason'] ?? null,
            'configured_agents_count' => $msActive ? 1 : 0,
            'total_conversations' => $channelConvStats['email_microsoft']['count'] ?? 0,
            'total_leads' => 0,
            'last_activity_at' => $msActive ? ($msRow['last_event_at'] ?? ($msMailbox['last_sync_at'] ?? ($channelConvStats['email_microsoft']['last_at'] ?? $msRow['updated_at']))) : null,
            'icon' => 'mail',
            'description' => 'Connect Microsoft 365 / Outlook mailboxes directly via Entra OAuth for threaded AI customer support.',
            'action_label' => $msReconnect ? 'Reconnect Microsoft 365' : ($msActive ? 'Manage Microsoft 365' : ($msDiag['oauth_configured'] ? 'Connect Microsoft 365' : 'OAuth Setup Required'))
        ]
    ];

    echo json_encode([
        'success' => true,
        'organization_id' => $organizationId,
        'entitlement' => $extEntitlement,
        'summary' => [
            'total_channels' => count($channels),
            'active_channels' => $activeChannelsCount,
            'total_conversations' => (int)$stats['total_conversations'],
            'total_leads' => (int)$stats['total_leads'],
            'last_activity_at' => $stats['last_conversation_at']
        ],
        'channels' => $channels
    ]);

} catch (Throwable $e) {
    error_log('Channels list error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load channels.'
    ]);
}
