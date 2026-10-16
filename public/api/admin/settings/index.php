<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $stmt = $pdo->query('SELECT setting_key, setting_value, group_name, updated_at FROM system_settings ORDER BY group_name, setting_key');
        $rows = $stmt->fetchAll();

        $grouped = [];
        $settingsMap = [];
        foreach ($rows as $row) {
            $grouped[$row['group_name']][] = $row;
            $settingsMap[$row['setting_key']] = $row['setting_value'];
        }

        echo json_encode([
            'success' => true,
            'grouped' => $grouped,
            'settings' => $settingsMap
        ]);
        exit;
    }

    if ($method === 'POST') {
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

        $stmt = $pdo->prepare('
            INSERT INTO system_settings (setting_key, setting_value, group_name, updated_at)
            VALUES (?, ?, "general", NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ');

        foreach ($settings as $key => $val) {
            $keyStr = trim((string) $key);
            $valStr = (string) $val;
            if ($keyStr !== '') {
                $stmt->execute([$keyStr, $valStr]);
            }
        }

        // Audit log
        $stmtAudit = $pdo->prepare('
            INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
            VALUES (NULL, NULL, "admin_update_system_settings", "system_settings", NULL, ?, ?, NOW())
        ');
        $stmtAudit->execute([
            json_encode(['admin_id' => AdminAuth::adminId(), 'updated_keys' => array_keys($settings)]),
            $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ]);

        echo json_encode(['success' => true, 'message' => 'System settings updated successfully']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

