<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    RateLimiter::enforce('verify_invite:' . RateLimiter::getClientIp(), 30, 300, false);

    $token = trim((string) ($_GET['token'] ?? ''));
    if ($token === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invitation token is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $invitation = TeamService::verifyInvitationToken($pdo, $token);

    if (!$invitation || !$invitation['is_valid']) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'This invitation is invalid, expired, or has already been accepted.'
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'invitation' => [
            'organization_name' => $invitation['organization_name'],
            'email' => $invitation['email'],
            'role_name' => $invitation['role_name'],
            'role_description' => $invitation['role_description'],
            'expires_at' => $invitation['expires_at']
        ]
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
