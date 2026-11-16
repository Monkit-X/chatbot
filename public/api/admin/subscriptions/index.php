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
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $pdo = Database::getConnection();
    $metrics = AdminSubscriptionService::getOverviewMetrics($pdo);
    $plans = AdminSubscriptionService::getAllPlans($pdo);
    $trialConfig = AdminSubscriptionService::getTrialConfiguration($pdo);
    $list = AdminSubscriptionService::listSubscriptions($pdo, $_GET);

    echo json_encode([
        'success' => true,
        'metrics' => $metrics,
        'plans' => $plans,
        'trial_config' => $trialConfig,
        'subscriptions' => $list['subscriptions'],
        'pagination' => $list['pagination']
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to load subscription data.']);
}
