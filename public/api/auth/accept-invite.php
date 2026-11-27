<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    RateLimiter::enforce('accept_invite:' . RateLimiter::getClientIp(), 20, 300, false);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    $token = trim((string) ($input['token'] ?? ''));
    $name = trim((string) ($input['name'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    if ($token === '' || $name === '' || $password === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invitation token, Full Name, and Password are required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $result = TeamService::acceptInvitation($pdo, $token, $name, $password);

    echo json_encode([
        'success' => true,
        'message' => 'Invitation accepted! You can now sign in with your email and password.',
        'user' => $result
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
