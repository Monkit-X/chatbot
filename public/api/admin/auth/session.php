<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;

AdminAuth::startSession();

header('Content-Type: application/json');

$isAuthenticated = AdminAuth::check();

if (!$isAuthenticated) {
    echo json_encode([
        'authenticated' => false
    ]);
    exit;
}

echo json_encode([
    'authenticated' => true,
    'admin' => [
        'id' => AdminAuth::adminId(),
        'name' => AdminAuth::adminName(),
        'email' => AdminAuth::adminEmail()
    ]
]);

