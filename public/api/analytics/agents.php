<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AnalyticsService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('analytics.view');

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $range = $_GET['range'] ?? '30d';
    $startDate = $_GET['start_date'] ?? null;
    $endDate = $_GET['end_date'] ?? null;
    $botId = !empty($_GET['bot_id']) ? (int) $_GET['bot_id'] : null;

    if ($botId !== null) {
        SaaSAuth::requireBotAccess($botId);
    }

    $status = isset($_GET['status']) ? trim((string)$_GET['status']) : 'active';

    $df = AnalyticsService::resolveDateRange($pdo, $organizationId, (string) $range, $startDate, $endDate);
    $agents = AnalyticsService::getAgentPerformance($pdo, $organizationId, $df, $botId, $status);

    echo json_encode([
        'success' => true,
        'date_range' => [
            'label' => $df['range_label'],
            'range' => $df['range'],
            'timezone' => $df['timezone'],
            'local_start' => $df['local_start'],
            'local_end' => $df['local_end']
        ],
        'agents' => $agents
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
