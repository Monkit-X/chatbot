<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;

if (session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
}

AdminAuth::startSession();

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$isAuthenticated = AdminAuth::check();

if (!$isAuthenticated) {
    echo json_encode([
        'authenticated' => false
    ]);
    exit;
}

echo json_encode([
    'authenticated' => true,
    'csrf_token' => AdminAuth::csrfToken(),
    'role' => AdminAuth::adminRole(),
    'is_super_admin' => AdminAuth::isSuperAdmin(),
    'admin' => [
        'id' => AdminAuth::adminId(),
        'name' => AdminAuth::adminName(),
        'email' => AdminAuth::adminEmail(),
        'role' => AdminAuth::adminRole(),
        'is_super_admin' => AdminAuth::isSuperAdmin()
    ]
]);
