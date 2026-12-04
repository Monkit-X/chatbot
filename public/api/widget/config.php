<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=60');

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;

WidgetSecurity::handlePreflight('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
    RateLimiter::enforce('widget_config:' . RateLimiter::getClientIp(), RateLimiter::limitFor('rate_limit_rpm', 60), 60, false);

    $apiKey = trim((string)($_GET['key'] ?? ''));

    if ($apiKey === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'API key is required',
            'enabled' => false
        ]);
        exit;
    }

    $db = Database::getConnection();

    $stmt = $db->prepare(
        'SELECT
            b.id,
            b.organization_id,
            b.name,
            b.status AS bot_status,
            b.welcome_message,
            b.widget_settings
         FROM api_keys k
         INNER JOIN bots b ON b.id = k.bot_id
         WHERE k.public_key = :public_key
           AND k.status = "active"
         LIMIT 1'
    );

    $stmt->execute([':public_key' => $apiKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid or inactive API key',
            'enabled' => false
        ]);
        exit;
    }

    WidgetSecurity::enforceCorsAndOrigin($db, (int) $row['id'], 'GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

    $settings = [];
    if (!empty($row['widget_settings']) && is_string($row['widget_settings'])) {
        $decoded = json_decode($row['widget_settings'], true);
        if (is_array($decoded)) {
            $settings = $decoded;
        }
    }

    $isSubOperational = true;
    $orgId = (int) ($row['organization_id'] ?? 0);
    if ($orgId > 0) {
        $sub = \App\Services\SubscriptionEntitlementService::getSubscription($db, $orgId);
        $isSubOperational = \App\Services\SubscriptionEntitlementService::isSubscriptionOperational($sub);
    }

    $isBotActive = ($row['bot_status'] ?? 'active') === 'active';
    $isEnabled = (isset($settings['enabled']) ? (bool)$settings['enabled'] && $isBotActive : $isBotActive) && $isSubOperational;

    // Sanitize greeting message to avoid stray punctuation such as "Hello!,."
    $rawGreeting = $settings['greeting_message'] ?? ($row['welcome_message'] ?: 'Hello! How can I assist you today?');
    $greeting = trim((string)$rawGreeting);
    $greeting = preg_replace('/Hello!\s*[,.]+\s*How can I assist you today\?/i', 'Hello! How can I assist you today?', $greeting);
    $greeting = preg_replace('/([!?.])\s*[,.]+\s*([A-Za-z])/u', '$1 $2', $greeting);
    if ($greeting === '') {
        $greeting = 'Hello! How can I assist you today?';
    }

    $rawWidth = isset($settings['widget_width']) ? (int)$settings['widget_width'] : 360;
    if ($rawWidth < 280) {
        $rawWidth = 280;
    } elseif ($rawWidth > 600) {
        $rawWidth = 600;
    }

    $rawHeight = isset($settings['widget_height']) ? (int)$settings['widget_height'] : 520;
    if ($rawHeight < 400) {
        $rawHeight = 400;
    } elseif ($rawHeight > 800) {
        $rawHeight = 800;
    }

    $config = [
        'success' => true,
        'enabled' => $isEnabled,
        'primary_color' => $settings['primary_color'] ?? '#111827',
        'position' => $settings['position'] ?? 'right',
        'launcher_text' => $settings['launcher_text'] ?? '',
        'greeting_message' => $greeting,
        'agent_name' => $settings['agent_name'] ?? ($row['name'] ?: 'AI Assistant'),
        'avatar_url' => $settings['avatar_url'] ?? '',
        'widget_width' => $rawWidth,
        'widget_height' => $rawHeight
    ];

    echo json_encode($config);

} catch (Throwable $e) {
    error_log('Widget config error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load widget configuration',
        'enabled' => false
    ]);
}
