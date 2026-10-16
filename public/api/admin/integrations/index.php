<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();

    // 1. Web Widget Infrastructure
    $totalWidgetBots = (int) $pdo->query('SELECT COUNT(*) FROM bots WHERE status = "active"')->fetchColumn();
    $totalDomains = (int) $pdo->query('SELECT COUNT(*) FROM bot_domains')->fetchColumn();
    $verifiedDomains = (int) $pdo->query('SELECT COUNT(*) FROM bot_domains WHERE verified = 1')->fetchColumn();

    // 2. Webhooks & CRM Delivery Stats
    $totalWebhooks = (int) $pdo->query('SELECT COUNT(*) FROM webhooks')->fetchColumn();
    $activeWebhooks = (int) $pdo->query('SELECT COUNT(*) FROM webhooks WHERE status = "active"')->fetchColumn();
    $totalDeliveries = (int) $pdo->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn();
    $successfulDeliveries = (int) $pdo->query('SELECT COUNT(*) FROM webhook_deliveries WHERE response_code >= 200 AND response_code < 300')->fetchColumn();
    $webhookDeliveryRate = $totalDeliveries > 0 ? round(($successfulDeliveries / $totalDeliveries) * 100, 1) : 100.0;

    // Recent deliveries
    $stmtRecentDeliveries = $pdo->query('
        SELECT 
            d.id,
            d.webhook_id,
            d.event_type as event,
            d.response_code as status_code,
            d.duration_ms as response_time_ms,
            d.delivered_at as created_at,
            w.name as webhook_name,
            w.url as target_url,
            o.name as organization_name
        FROM webhook_deliveries d
        JOIN webhooks w ON w.id = d.webhook_id
        JOIN organizations o ON o.id = w.organization_id
        ORDER BY d.id DESC
        LIMIT 10
    ');
    $recentDeliveries = $stmtRecentDeliveries->fetchAll();

    // 3. Platform Channels Directory
    $channels = [
        [
            'id' => 'widget',
            'name' => 'Web Chat Widget',
            'icon' => '💬',
            'type' => 'Client Script / Iframe',
            'status' => 'operational',
            'description' => 'Zero-dependency streaming web component embedded on customer sites.',
            'active_instances' => $totalWidgetBots,
            'details' => "{$verifiedDomains} verified domains allowlisted"
        ],
        [
            'id' => 'webhooks',
            'name' => 'Outbound Webhooks / CRM',
            'icon' => '🔗',
            'type' => 'HTTP Event Dispatcher',
            'status' => 'operational',
            'description' => 'Real-time JSON event payloads dispatched on lead capture and conversation status changes.',
            'active_instances' => $activeWebhooks,
            'details' => "{$webhookDeliveryRate}% success rate across {$totalDeliveries} deliveries"
        ],
        [
            'id' => 'whatsapp',
            'name' => 'WhatsApp Cloud API',
            'icon' => '📱',
            'type' => 'Meta Graph API',
            'status' => 'ready',
            'description' => 'Official Meta WhatsApp Business Cloud API connector for automated AI messaging.',
            'active_instances' => 0,
            'details' => 'Supports Template Messages and Inbound Webhooks'
        ],
        [
            'id' => 'telegram',
            'name' => 'Telegram Bot Platform',
            'icon' => '✈️',
            'type' => 'Telegram Bot API',
            'status' => 'ready',
            'description' => 'High-speed messaging bot connector for automated customer inquiries.',
            'active_instances' => 0,
            'details' => 'Long-polling and Webhook mode available'
        ],
        [
            'id' => 'messenger',
            'name' => 'Instagram & Messenger',
            'icon' => '📸',
            'type' => 'Meta Messenger API',
            'status' => 'beta',
            'description' => 'Direct Message (DM) automation for Instagram Business profiles and Facebook Pages.',
            'active_instances' => 0,
            'details' => 'Meta Developer App configuration required'
        ],
        [
            'id' => 'email',
            'name' => 'Inbound Email Support',
            'icon' => '✉️',
            'type' => 'SMTP / IMAP Gateway',
            'status' => 'operational',
            'description' => 'Parse incoming customer emails into conversation tickets with AI auto-drafted responses.',
            'active_instances' => 1,
            'details' => 'Connected to support@monkitx.com'
        ]
    ];

    echo json_encode([
        'success' => true,
        'channels' => $channels,
        'widget_stats' => [
            'total_bots' => $totalWidgetBots,
            'total_domains' => $totalDomains,
            'verified_domains' => $verifiedDomains
        ],
        'webhook_stats' => [
            'total_webhooks' => $totalWebhooks,
            'active_webhooks' => $activeWebhooks,
            'total_deliveries' => $totalDeliveries,
            'delivery_rate' => $webhookDeliveryRate,
            'recent_deliveries' => $recentDeliveries
        ]
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
