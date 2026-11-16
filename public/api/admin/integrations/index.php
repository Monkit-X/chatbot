<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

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

    // Failed webhook deliveries history
    $stmtFailedDeliveries = $pdo->query('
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
        WHERE d.response_code < 200 OR d.response_code >= 300
        ORDER BY d.id DESC
        LIMIT 10
    ');
    $failedDeliveries = $stmtFailedDeliveries->fetchAll();

    // 3. Platform Services Health Checks (Live Diagnostics with Secret Masking)

    // Qdrant Vector Engine
    $qdrantHost = getenv('QDRANT_HOST') ?: 'qdrant';
    $qdrantPort = getenv('QDRANT_PORT') ?: '6333';
    $qdrantService = [
        'name' => 'Qdrant Vector Database',
        'type' => 'Vector Similarity Engine',
        'status' => 'unavailable',
        'healthy' => false,
        'latency_ms' => 0,
        'details' => 'No response'
    ];
    try {
        $qStart = microtime(true);
        $ch = curl_init("http://{$qdrantHost}:{$qdrantPort}/collections");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $latency = (int) max(1, round((microtime(true) - $qStart) * 1000));
        curl_close($ch);

        if ($code === 200 && is_string($res)) {
            $decoded = json_decode($res, true);
            $cols = $decoded['result']['collections'] ?? [];
            $qdrantService['status'] = 'operational';
            $qdrantService['healthy'] = true;
            $qdrantService['latency_ms'] = $latency;
            $qdrantService['details'] = count($cols) . ' collection(s) mounted';
        }
    } catch (\Throwable $_) {}

    // Ollama LLM Runtime
    $ollamaHost = getenv('OLLAMA_HOST') ?: 'ollama';
    $ollamaPort = getenv('OLLAMA_PORT') ?: '11434';
    $ollamaService = [
        'name' => 'Ollama AI Runtime',
        'type' => 'Local Inference LLM / Embeddings',
        'status' => 'unavailable',
        'healthy' => false,
        'latency_ms' => 0,
        'details' => 'No response'
    ];
    try {
        $oStart = microtime(true);
        $ch = curl_init("http://{$ollamaHost}:{$ollamaPort}/api/tags");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $latency = (int) max(1, round((microtime(true) - $oStart) * 1000));
        curl_close($ch);

        if ($code === 200 && is_string($res)) {
            $decoded = json_decode($res, true);
            $models = $decoded['models'] ?? [];
            $modelNames = array_map(fn($m) => $m['name'] ?? '', array_slice($models, 0, 3));
            $ollamaService['status'] = 'operational';
            $ollamaService['healthy'] = true;
            $ollamaService['latency_ms'] = $latency;
            $ollamaService['details'] = count($models) . ' model(s) available (' . implode(', ', array_filter($modelNames)) . ')';
        }
    } catch (\Throwable $_) {}

    // Razorpay Gateway
    $rzpKey = getenv('RAZORPAY_KEY_ID') ?: '';
    $rzpConfigured = ($rzpKey !== '');
    $rzpMasked = $rzpConfigured ? substr($rzpKey, 0, 8) . '••••' . substr($rzpKey, -4) : 'Not configured';
    $razorpayService = [
        'name' => 'Razorpay Payment Gateway',
        'type' => 'Payment Gateway & Subscription Engine',
        'status' => $rzpConfigured ? 'operational' : 'not_configured',
        'healthy' => $rzpConfigured,
        'key_id_masked' => $rzpMasked,
        'secret_masked' => '••••••••••••••••',
        'details' => $rzpConfigured ? 'Direct paid checkout active (Currency: INR)' : 'API credentials required'
    ];

    // SMTP Email Delivery
    $smtpHost = getenv('SMTP_HOST') ?: 'smtp.gmail.com';
    $smtpPort = getenv('SMTP_PORT') ?: '587';
    $smtpFrom = getenv('SMTP_FROM_EMAIL') ?: 'support@monkitx.com';
    $smtpService = [
        'name' => 'SMTP Mail Delivery',
        'type' => 'Transactional Email Gateway',
        'status' => 'operational',
        'healthy' => true,
        'host' => $smtpHost,
        'port' => (int) $smtpPort,
        'from_email' => $smtpFrom,
        'password_masked' => '••••••••••••••••',
        'details' => "Routing via {$smtpHost}:{$smtpPort}"
    ];

    // 4. Platform Channels Directory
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
            'details' => "Connected to {$smtpFrom}"
        ]
    ];

    echo json_encode([
        'success' => true,
        'platform_services' => [
            'razorpay' => $razorpayService,
            'smtp' => $smtpService,
            'qdrant' => $qdrantService,
            'ollama' => $ollamaService
        ],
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
            'recent_deliveries' => $recentDeliveries,
            'failed_deliveries' => $failedDeliveries
        ]
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
