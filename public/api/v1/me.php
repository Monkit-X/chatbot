<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Security\RateLimiter;
use App\Services\SystemSettingsService;
use App\Services\TenantApiService;

header('Content-Type: application/json; charset=utf-8');
SystemSettingsService::enforceMaintenance(false);

$apiRpm = RateLimiter::limitFor('rate_limit_api_rpm', 120);
RateLimiter::enforce('api_v1:ip:' . RateLimiter::getClientIp(), $apiRpm, 60, false);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';
$auth = TenantApiService::authenticate($authHeader);

if (!$auth) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'Unauthorized. Provide a valid Bearer token in the Authorization header (e.g., Authorization: Bearer sk_live_...).'
    ]);
    exit;
}

RateLimiter::enforce('api_v1:token:' . $auth['token_id'], $apiRpm, 60, false);

echo json_encode([
    'success' => true,
    'tenant' => [
        'organization_id' => $auth['organization_id'],
        'organization_name' => $auth['organization_name']
    ],
    'token' => [
        'token_id' => $auth['token_id'],
        'name' => $auth['name'],
        'scopes' => $auth['scopes']
    ]
]);
