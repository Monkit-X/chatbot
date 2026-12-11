<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;
use App\Services\WidgetSettingsService;

WidgetSecurity::handlePreflight('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('GET, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
    RateLimiter::enforce('widget_config:' . RateLimiter::getClientIp(), max(120, RateLimiter::limitFor('rate_limit_rpm', 120)), 60, false);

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
    $normalized = WidgetSettingsService::normalize(
        $settings,
        (string) ($row['name'] ?: 'AI Assistant'),
        (string) ($row['welcome_message'] ?: 'Hello! How can I assist you today?')
    );
    $normalized['enabled'] = (isset($settings['enabled']) ? (bool)$settings['enabled'] && $isBotActive : $isBotActive) && $isSubOperational;
    if (empty($normalized['custom_css_enabled'])) {
        $normalized['custom_css'] = '';
    }

    $config = array_merge(['success' => true], $normalized);
    $jsonOut = json_encode($config);
    $etag = '"' . sha1((string) $jsonOut) . '"';
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }

    echo $jsonOut;

} catch (Throwable $e) {
    error_log('Widget config error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load widget configuration',
        'enabled' => false
    ]);
}
