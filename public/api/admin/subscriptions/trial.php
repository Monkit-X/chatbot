<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminSubscriptionService;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        echo json_encode([
            'success' => true,
            'trial_config' => AdminSubscriptionService::getTrialConfiguration($pdo)
        ]);
        exit;
    }

    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();
        AdminAuth::requireCsrfToken();

        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid JSON payload.']);
            exit;
        }

        $updated = AdminSubscriptionService::updateTrialConfiguration($pdo, AdminAuth::adminId(), $input);
        echo json_encode([
            'success' => true,
            'message' => 'Free trial configuration updated for future eligible activations.',
            'trial_config' => $updated
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (\RuntimeException $e) {
    $code = $e->getCode() === 404 ? 404 : 400;
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to process trial configuration.']);
}
