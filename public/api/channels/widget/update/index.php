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
    if (!empty($input['handover_enabled'])) {
        SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'human_handover');
    }

    // Input sanitization & validation via WidgetSettingsService
    $stmtBotName = $db->prepare('SELECT name, welcome_message, widget_settings FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
    $stmtBotName->execute([$botId, $organizationId]);
    $botMeta = $stmtBotName->fetch(PDO::FETCH_ASSOC) ?: [];
    $previousSettings = !empty($botMeta['widget_settings']) && is_string($botMeta['widget_settings'])
        ? (json_decode($botMeta['widget_settings'], true) ?: [])
        : [];

    $rawCustomCss = array_key_exists('custom_css', $input) ? (string) $input['custom_css'] : (string) ($previousSettings['custom_css'] ?? '');
    $cssValidation = \App\Services\WidgetCssSanitizer::sanitize($rawCustomCss);
    if (!$cssValidation['valid']) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => implode(' ', $cssValidation['errors']),
            'css_errors' => $cssValidation['errors'],
            'css_warnings' => $cssValidation['warnings'],
        ]);
        exit;
    }

    if (!array_key_exists('custom_css', $input) && array_key_exists('custom_css', $previousSettings)) {
        $input['custom_css'] = $previousSettings['custom_css'];
    }
    if (!array_key_exists('custom_css_enabled', $input) && array_key_exists('custom_css_enabled', $previousSettings)) {
        $input['custom_css_enabled'] = (bool) $previousSettings['custom_css_enabled'];
    }

    $widgetSettings = \App\Services\WidgetSettingsService::normalize(
        $input,
        (string) ($botMeta['name'] ?? 'AI Assistant'),
        (string) ($botMeta['welcome_message'] ?? '')
    );
    $greetingMessage = $widgetSettings['greeting_message'];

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

    // Clean up replaced/removed widget assets that are no longer referenced by this bot
    foreach (['avatar_url', 'launcher_icon_url'] as $assetField) {
        $oldUrl = (string) ($previousSettings[$assetField] ?? '');
        $newUrl = (string) ($widgetSettings[$assetField] ?? '');
        if ($oldUrl !== '' && $oldUrl !== $newUrl && preg_match('/file=((?:avatar|launcher)_[a-f0-9]{24}\.webp)/', $oldUrl, $m)) {
            $oldFile = $m[1];
            if (\App\Services\R2StorageService::isConfigured()) {
                try {
                    \App\Services\R2StorageService::deleteObject("widget-assets/org-{$organizationId}/bot-{$botId}/{$oldFile}");
                } catch (Throwable $ignore) {
                    error_log('Widget R2 old asset cleanup warning: ' . $ignore->getMessage());
                }
            } else {
                $oldDiskPath = dirname(__DIR__, 5) . "/storage/uploads/widget/{$organizationId}/{$botId}/{$oldFile}";
                if (is_file($oldDiskPath)) {
                    @unlink($oldDiskPath);
                }
            }
        }
    }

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
        'widget_settings' => $widgetSettings,
        'css_warnings' => $cssValidation['warnings'],
    ]);

} catch (Throwable $e) {
    error_log('Widget update error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to update widget settings.'
    ]);
}
