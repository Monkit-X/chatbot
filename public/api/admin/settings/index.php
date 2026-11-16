<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$sensitiveKeys = [
    'razorpay_key_secret',
    'razorpay_webhook_secret',
    'smtp_password',
    'slack_webhook_url'
];

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    // =========================================================================
    // GET: Retrieve Platform System Settings (with Sensitive Secret Masking)
    // =========================================================================
    if ($method === 'GET') {
        $stmt = $pdo->query('SELECT setting_key, setting_value, group_name, updated_at FROM system_settings ORDER BY group_name, setting_key');
        $rows = $stmt->fetchAll();

        $grouped = [];
        $settingsMap = [];
        foreach ($rows as $row) {
            $key = $row['setting_key'];
            $val = (string) ($row['setting_value'] ?? '');

            // Mask sensitive credentials
            if (in_array($key, $sensitiveKeys, true) && $val !== '') {
                $maskedRow = $row;
                $maskedRow['setting_value'] = '••••••••••••••••';
                $grouped[$row['group_name']][] = $maskedRow;
                $settingsMap[$key] = '••••••••••••••••';
            } else {
                $grouped[$row['group_name']][] = $row;
                $settingsMap[$key] = $val;
            }
        }

        echo json_encode([
            'success' => true,
            'grouped' => $grouped,
            'settings' => $settingsMap
        ]);
        exit;
    }

    // =========================================================================
    // POST: Update Platform System Settings (Super Admin Only for Security/Billing)
    // =========================================================================
    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $settings = $input['settings'] ?? [];
        if (!is_array($settings)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Settings array required']);
            exit;
        }

        $defaultGroup = trim((string) ($input['group'] ?? 'general'));
        if ($defaultGroup === '') {
            $defaultGroup = 'general';
        }

        // Group mapping for known platform keys
        $groupMap = [
            'platform_name' => 'general',
            'platform_tagline' => 'general',
            'support_email' => 'general',
            'contact_phone' => 'general',
            'platform_website' => 'general',
            'company_address' => 'general',
            'company_logo' => 'general',
            'brand_primary_color' => 'branding',
            'brand_secondary_color' => 'branding',
            'brand_accent_color' => 'branding',
            'platform_favicon' => 'branding',
            'default_timezone' => 'preferences',
            'default_date_format' => 'preferences',
            'default_currency' => 'preferences',
            'default_language' => 'preferences',
            'default_dashboard_view' => 'preferences',
            'default_ai_agent' => 'preferences',
            'default_llm_model' => 'aimodels',
            'default_embedding_model' => 'aimodels',
            'vector_dimension' => 'aimodels',
            'llm_temperature' => 'aimodels',
            'llm_top_p' => 'aimodels',
            'llm_max_tokens' => 'aimodels',
            'llm_context_window' => 'aimodels',
            'default_free_messages_quota' => 'tenants',
            'default_free_docs_quota' => 'tenants',
            'default_storage_mb' => 'tenants',
            'allowed_origins_wildcard' => 'tenants',
            'allow_self_serve_signup' => 'tenants',
            'require_email_verify' => 'tenants',
            'webhook_retries' => 'integrations',
            'webhook_timeout' => 'integrations',
            'slack_webhook_url' => 'integrations',
            'whatsapp_phone_id' => 'integrations',
            'widget_cdn_url' => 'integrations',
            'session_timeout_minutes' => 'security',
            'enforce_2fa_for_admins' => 'security',
            'max_failed_logins' => 'security',
            'lockout_minutes' => 'security',
            'smtp_host' => 'notifications',
            'smtp_port' => 'notifications',
            'smtp_username' => 'notifications',
            'smtp_password' => 'notifications',
            'smtp_encryption' => 'notifications',
            'smtp_from_email' => 'notifications',
            'smtp_from_name' => 'notifications',
            'alert_tenant_signup' => 'notifications',
            'alert_quota_exhausted' => 'notifications',
            'razorpay_key_id' => 'billing',
            'razorpay_key_secret' => 'billing',
            'razorpay_webhook_secret' => 'billing',
            'billing_currency' => 'billing',
            'billing_tax_rate' => 'billing',
            'invoice_prefix' => 'billing',
            'billing_legal_name' => 'billing',
            'billing_address' => 'billing',
            'data_retention_days' => 'retention',
            'audit_retention_days' => 'retention',
            'log_raw_prompts' => 'retention',
            'mask_pii_telemetry' => 'retention',
            'system_status' => 'maintenance',
            'maintenance_message' => 'maintenance',
            'debug_log_level' => 'advanced',
            'vector_similarity_threshold' => 'advanced',
            'sse_timeout_seconds' => 'advanced',
            'max_upload_size_mb' => 'advanced',
            'rate_limit_rpm' => 'advanced'
        ];

        $stmt = $pdo->prepare('
            INSERT INTO system_settings (setting_key, setting_value, group_name, updated_at)
            VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ');

        $updatedKeys = [];

        foreach ($settings as $key => $val) {
            $keyStr = trim((string) $key);
            $valStr = (string) $val;

            if ($keyStr === '') {
                continue;
            }

            // Guard: If secret key was left masked (••••••••), do not overwrite with bullets
            if (in_array($keyStr, $sensitiveKeys, true)) {
                if (preg_match('/^[•*]+$/u', $valStr) || str_starts_with($valStr, '••••')) {
                    continue; // Keep existing real secret unchanged
                }
            }

            $grp = $groupMap[$keyStr] ?? $defaultGroup;
            $stmt->execute([$keyStr, $valStr, $grp]);
            $updatedKeys[] = $keyStr;
        }

        // Audit log (never log raw secrets in metadata)
        $stmtAudit = $pdo->prepare('
            INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)
            VALUES (NULL, NULL, "admin_update_system_settings", "system_settings", NULL, ?, ?, ?, NOW())
        ');
        $stmtAudit->execute([
            json_encode([
                'admin_id' => AdminAuth::adminId(),
                'updated_keys' => $updatedKeys,
                'group' => $defaultGroup
            ]),
            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            $_SERVER['HTTP_USER_AGENT'] ?? 'Admin Dashboard'
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'System settings updated successfully',
            'updated_count' => count($updatedKeys)
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
