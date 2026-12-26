<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Services\Channels\SystemHealthService;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $isSuperAdmin = AdminAuth::isSuperAdmin();
    $snapshot = SystemHealthService::collect(null, [
        'include_details' => $isSuperAdmin,
    ]);

    $httpStatus = (int) ($snapshot['http_status'] ?? 200);
    http_response_code($httpStatus);

    echo json_encode([
        'success' => true,
        'status' => $snapshot['status'],
        'timestamp' => $snapshot['timestamp'],
        'app' => $snapshot['app'],
        'environment' => $snapshot['environment'],
        'php_version' => $snapshot['php_version'] ?? null,
        'checks' => $snapshot['checks'],
        'summary' => $snapshot['summary'] ?? null,
        'access_level' => $isSuperAdmin ? 'super_admin' : 'admin',
    ], JSON_UNESCAPED_SLASHES);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'status' => 'unhealthy',
        'error' => 'Failed to evaluate operational system health.',
    ]);
}
