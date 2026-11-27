<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\CustomerActivityLogService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Activity logs are immutable.']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('activity.view');

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();

    $page = max(1, (int) ($_GET['page'] ?? 1));
    $limit = min(100, max(1, (int) ($_GET['limit'] ?? 25)));
    $filters = [
        'category' => $_GET['category'] ?? 'all',
        'action' => $_GET['action'] ?? '',
        'user_id' => isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0,
        'date_from' => $_GET['date_from'] ?? '',
        'date_to' => $_GET['date_to'] ?? '',
        'search' => $_GET['search'] ?? '',
    ];

    $result = CustomerActivityLogService::listLogs($pdo, $orgId, $filters, $page, $limit);
    echo json_encode(array_merge(['success' => true], $result));
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load workspace activity logs.']);
}
