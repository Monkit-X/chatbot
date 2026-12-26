<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\NotificationService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('dashboard.view');

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // Handle POST: Mark notifications as read / unread / all read (strictly scoped to current user & org)
    if ($method === 'POST') {
        $rawBody = file_get_contents('php://input');
        $input = json_decode((string) $rawBody, true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $action = trim((string) ($input['action'] ?? ''));
        $notifId = trim((string) ($input['id'] ?? ''));

        $res = NotificationService::updateReadState($pdo, $organizationId, $userId, $action, $notifId);
        $status = (int) ($res['http_code'] ?? 200);
        unset($res['http_code']);
        http_response_code($status);
        echo json_encode($res);
        exit;
    }

    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $limit = isset($_GET['limit']) ? max(1, min(50, (int) $_GET['limit'])) : 5;
    $offset = isset($_GET['offset']) ? max(0, (int) $_GET['offset']) : 0;
    $unreadOnly = isset($_GET['unread_only']) ? (bool) (int) $_GET['unread_only'] : false;

    $result = NotificationService::listForUser($pdo, $organizationId, $userId, $limit, $offset, $unreadOnly);
    echo json_encode($result);

} catch (Throwable $e) {
    error_log('Notifications API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load notifications.'
    ]);
}
