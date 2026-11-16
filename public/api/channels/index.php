<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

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
    $ciStmt = $db->prepare('SELECT channel_type, status, bot_id, updated_at FROM channel_integrations WHERE organization_id = :org_id');
    $ciStmt->execute([':org_id' => $organizationId]);
    $integrationsMap = [];
    while ($r = $ciStmt->fetch(PDO::FETCH_ASSOC)) {
        $integrationsMap[$r['channel_type']] = $r;
    }

    $waActive = isset($integrationsMap['whatsapp']) && $integrationsMap['whatsapp']['status'] === 'active';
    $tgActive = isset($integrationsMap['telegram']) && $integrationsMap['telegram']['status'] === 'active';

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
            'total_conversations' => (int)$stats['total_conversations'],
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
            'configured_agents_count' => $waActive ? 1 : 0,
            'total_conversations' => 0,
            'total_leads' => 0,
            'last_activity_at' => $waActive ? $integrationsMap['whatsapp']['updated_at'] : null,
            'icon' => 'whatsapp',
            'description' => 'Deploy your AI assistant to official WhatsApp Business accounts via the Meta Cloud API for high-conversion messaging.',
            'action_label' => $waActive ? 'Manage WhatsApp' : 'Connect WhatsApp'
        ],
        [
            'id' => 'instagram',
            'name' => 'Instagram Direct',
            'type' => 'instagram',
            'category' => 'Social Media',
            'status' => 'coming_soon',
            'is_supported' => false,
            'is_connected' => false,
            'configured_agents_count' => 0,
            'total_conversations' => 0,
            'total_leads' => 0,
            'last_activity_at' => null,
            'icon' => 'instagram',
            'description' => 'Automate replies to direct messages, story mentions, and product inquiries on your brand Instagram profile.',
            'action_label' => 'Coming Soon'
        ],
        [
            'id' => 'messenger',
            'name' => 'Facebook Messenger',
            'type' => 'messenger',
            'category' => 'Social Media',
            'status' => 'coming_soon',
            'is_supported' => false,
            'is_connected' => false,
            'configured_agents_count' => 0,
            'total_conversations' => 0,
            'total_leads' => 0,
            'last_activity_at' => null,
            'icon' => 'messenger',
            'description' => 'Engage Facebook Page visitors around the clock with instant responses and interactive lead capture.',
            'action_label' => 'Coming Soon'
        ],
        [
            'id' => 'telegram',
            'name' => 'Telegram Bot',
            'type' => 'telegram',
            'category' => 'Messaging Apps',
            'status' => $tgActive ? 'active' : 'setup_required',
            'is_supported' => true,
            'is_connected' => $tgActive,
            'configured_agents_count' => $tgActive ? 1 : 0,
            'total_conversations' => 0,
            'total_leads' => 0,
            'last_activity_at' => $tgActive ? $integrationsMap['telegram']['updated_at'] : null,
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
            'id' => 'email',
            'name' => 'Email AI Assistant',
            'type' => 'email',
            'category' => 'Email & Ticketing',
            'status' => 'coming_soon',
            'is_supported' => false,
            'is_connected' => false,
            'configured_agents_count' => 0,
            'total_conversations' => 0,
            'total_leads' => 0,
            'last_activity_at' => null,
            'icon' => 'mail',
            'description' => 'Automatically draft and respond to inbound customer support emails with AI-assisted answers.',
            'action_label' => 'Coming Soon'
        ]
    ];

    echo json_encode([
        'success' => true,
        'organization_id' => $organizationId,
        'summary' => [
            'total_channels' => count($channels),
            'active_channels' => $hasActiveBot ? 1 : 0,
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
