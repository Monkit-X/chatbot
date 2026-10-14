<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Services\TenantApiService;

header('Content-Type: application/json; charset=utf-8');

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
