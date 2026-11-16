<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('team.view');

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    $filters = [
        'search' => $_GET['search'] ?? '',
        'role_id' => isset($_GET['role_id']) ? (int) $_GET['role_id'] : 0,
        'status' => $_GET['status'] ?? ''
    ];

    $members = TeamService::getMembers($pdo, $organizationId, $filters);

    echo json_encode([
        'success' => true,
        'members' => $members,
        'count' => count($members)
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
