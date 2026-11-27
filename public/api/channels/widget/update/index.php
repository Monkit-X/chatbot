<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// Allow channels.manage, integrations.manage, or agents.update
if (!SaaSAuth::hasPermission('channels.manage') && !SaaSAuth::hasPermission('integrations.manage') && !SaaSAuth::hasPermission('agents.update')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. Management rights required.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $botId = isset($input['bot_id']) ? (int)$input['bot_id'] : 0;

    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid Agent ID is required']);
        exit;
    }

    // Verify the bot belongs to this tenant organization
    SaaSAuth::requireBotAccess($botId);

    $db = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'widget_customization');

    // Input sanitization & validation
    $enabled = isset($input['enabled']) ? (bool)$input['enabled'] : true;
    $primaryColor = trim((string)($input['primary_color'] ?? '#111827'));
    $position = strtolower(trim((string)($input['position'] ?? 'right')));
    $launcherText = trim((string)($input['launcher_text'] ?? ''));
    $greetingMessage = trim((string)($input['greeting_message'] ?? ''));
    $agentName = trim((string)($input['agent_name'] ?? ''));
    $avatarUrl = trim((string)($input['avatar_url'] ?? ''));

    // Validate color hex
    if (!preg_match('/^#(?:[0-9a-fA-F]{3}){1,2}$/', $primaryColor)) {
        $primaryColor = '#111827';
    }

    // Validate position
    if (!in_array($position, ['right', 'left'], true)) {
        $position = 'right';
    }

    // Truncate lengths
    if (mb_strlen($launcherText) > 50) {
        $launcherText = mb_substr($launcherText, 0, 50);
    }

    if (mb_strlen($greetingMessage) > 1000) {
        $greetingMessage = mb_substr($greetingMessage, 0, 1000);
    }

    if (mb_strlen($agentName) > 100) {
        $agentName = mb_substr($agentName, 0, 100);
    }

    if (mb_strlen($avatarUrl) > 500) {
        $avatarUrl = mb_substr($avatarUrl, 0, 500);
    }

    // Validate widget dimensions (Width: 280-600, Height: 400-800)
    $widgetWidth = isset($input['widget_width']) ? (int)$input['widget_width'] : 360;
    if ($widgetWidth < 280) {
        $widgetWidth = 280;
    } elseif ($widgetWidth > 600) {
        $widgetWidth = 600;
    }

    $widgetHeight = isset($input['widget_height']) ? (int)$input['widget_height'] : 520;
    if ($widgetHeight < 400) {
        $widgetHeight = 400;
    } elseif ($widgetHeight > 800) {
        $widgetHeight = 800;
    }

    $widgetSettings = [
        'enabled' => $enabled,
        'primary_color' => $primaryColor,
        'position' => $position,
        'launcher_text' => $launcherText,
        'greeting_message' => $greetingMessage,
        'agent_name' => $agentName,
        'avatar_url' => $avatarUrl,
        'widget_width' => $widgetWidth,
        'widget_height' => $widgetHeight
    ];

    $encodedSettings = json_encode($widgetSettings);

    // Update bot widget settings and welcome_message
    $stmt = $db->prepare('
        UPDATE bots
        SET
            widget_settings = :widget_settings,
            welcome_message = :welcome_message,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :bot_id
          AND organization_id = :organization_id
    ');

    $stmt->execute([
        ':widget_settings' => $encodedSettings,
        ':welcome_message' => $greetingMessage,
        ':bot_id' => $botId,
        ':organization_id' => $organizationId
    ]);

    // Record audit log
    try {
        $stmtAudit = $db->prepare('
            INSERT INTO audit_logs (
                organization_id,
                user_id,
                action,
                resource_type,
                resource_id,
                metadata,
                ip_address,
                user_agent
            ) VALUES (
                :organization_id,
                :user_id,
                :action,
                :resource_type,
                :resource_id,
                :metadata,
                :ip_address,
                :user_agent
            )
        ');

        $stmtAudit->execute([
            ':organization_id' => $organizationId,
            ':user_id' => SaaSAuth::userId(),
            ':action' => 'channels.widget.update',
            ':resource_type' => 'bot',
            ':resource_id' => $botId,
            ':metadata' => json_encode(['settings' => $widgetSettings]),
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    } catch (Throwable $auditError) {
        error_log('Audit log error on widget update: ' . $auditError->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Widget settings updated successfully.',
        'widget_settings' => $widgetSettings
    ]);

} catch (Throwable $e) {
    error_log('Widget update error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to update widget settings.'
    ]);
}
