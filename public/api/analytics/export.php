<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AnalyticsService;

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    
    // Check permission: analytics.export or fallback to analytics.view
    if (!SaaSAuth::hasPermission('analytics.export') && !SaaSAuth::hasPermission('analytics.view')) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Permission denied for analytics export']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $range = $_GET['range'] ?? '30d';
    $startDate = $_GET['start_date'] ?? null;
    $endDate = $_GET['end_date'] ?? null;
    $botId = !empty($_GET['bot_id']) ? (int) $_GET['bot_id'] : null;
    $channel = !empty($_GET['channel']) && $_GET['channel'] !== 'all' ? trim($_GET['channel']) : null;

    if ($botId !== null) {
        SaaSAuth::requireBotAccess($botId);
    }

    $df = AnalyticsService::resolveDateRange($pdo, $organizationId, (string) $range, $startDate, $endDate);
    $csvData = AnalyticsService::generateCsvExport($pdo, $organizationId, $df, $botId, $channel);

    $filename = 'analytics_report_' . date('Ymd_His') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel compatibility
    echo $csvData;
    exit;
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
