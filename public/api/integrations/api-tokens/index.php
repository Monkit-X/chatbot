<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\TenantApiService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if (!SaaSAuth::hasPermission('integrations.view')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. integrations.view required.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    $orgId = SaaSAuth::organizationId();

    $stmt = $db->prepare('
        SELECT
            t.id,
            t.name,
            t.token_prefix,
            t.scopes,
            t.status,
            t.last_used_at,
            t.expires_at,
            t.created_at,
            u.name as creator_name
        FROM tenant_api_tokens t
        LEFT JOIN users u ON u.id = t.created_by
        WHERE t.organization_id = :org_id
        ORDER BY t.id DESC
    ');

    $stmt->execute([':org_id' => $orgId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tokens = array_map(function ($row) {
        $scopes = json_decode((string)$row['scopes'], true);
        if (!is_array($scopes)) {
            $scopes = [];
        }

        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'token_prefix' => $row['token_prefix'],
            'scopes' => $scopes,
            'status' => $row['status'],
            'last_used_at' => $row['last_used_at'],
            'expires_at' => $row['expires_at'],
            'created_at' => $row['created_at'],
            'creator_name' => $row['creator_name'] ?: 'System'
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'tokens' => $tokens,
        'supported_scopes' => TenantApiService::SUPPORTED_SCOPES
    ]);
} catch (Throwable $e) {
    error_log('List API tokens error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load API tokens.']);
}
