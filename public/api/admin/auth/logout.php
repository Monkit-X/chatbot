<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;

AdminAuth::startSession();

header('Content-Type: application/json');

AdminAuth::logout();

echo json_encode([
    'success' => true,
    'message' => 'Logged out successfully',
    'redirect' => '/admin/login/'
]);

