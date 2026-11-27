<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../vendor/autoload.php';

if (!\App\Auth\AdminAuth::check()) {
    http_response_code(401);

    echo json_encode([
        'success' => false,
        'authenticated' => false
    ]);

    exit;
}

echo json_encode([
    'success' => true,
    'authenticated' => true,
    'csrf_token' => \App\Auth\AdminAuth::csrfToken(),
    'admin' => [
        'id' => \App\Auth\AdminAuth::adminId(),
        'name' => \App\Auth\AdminAuth::adminName(),
        'email' => \App\Auth\AdminAuth::adminEmail(),
        'role' => \App\Auth\AdminAuth::adminRole(),
        'is_super_admin' => \App\Auth\AdminAuth::isSuperAdmin()
    ]
]);
