<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../app/Auth/AdminAuth.php';

AdminAuth::startSession();

if (
    empty($_SESSION['admin_authenticated']) ||
    empty($_SESSION['admin_id'])
) {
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
    'admin' => [
        'id' =>
            (int) $_SESSION['admin_id'],

        'name' =>
            $_SESSION['admin_name'] ?? '',

        'email' =>
            $_SESSION['admin_email'] ?? ''
    ]
]);
