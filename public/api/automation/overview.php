<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\BusinessHoursService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.view');

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    // 1. Total & Active Rules
    $rulesStmt = $db->prepare('
        SELECT
            COUNT(*) AS total_rules,
            SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_rules,
            COALESCE(SUM(execution_count), 0) AS total_rule_runs
        FROM automation_rules
        WHERE organization_id = :org_id
    ');
    $rulesStmt->execute([':org_id' => $organizationId]);
    $ruleStats = $rulesStmt->fetch(PDO::FETCH_ASSOC);

    // 2. Execution Stats from audit log
    $execStmt = $db->prepare('
        SELECT
            COUNT(*) AS total_executions,
            SUM(CASE WHEN status = "success" THEN 1 ELSE 0 END) AS successful_executions,
            SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) AS failed_executions,
            MAX(created_at) AS last_execution_at
        FROM automation_executions
        WHERE organization_id = :org_id
    ');
    $execStmt->execute([':org_id' => $organizationId]);
    $execStats = $execStmt->fetch(PDO::FETCH_ASSOC);

    // 3. Business hours summary
    $bizHours = BusinessHoursService::getConfig($organizationId);

    $totalExecs = (int)($execStats['total_executions'] ?? 0);
    $failedExecs = (int)($execStats['failed_executions'] ?? 0);
    $failureRate = $totalExecs > 0 ? round(($failedExecs / $totalExecs) * 100, 1) : 0.0;

    echo json_encode([
        'success' => true,
        'stats' => [
            'total_rules' => (int)($ruleStats['total_rules'] ?? 0),
            'active_rules' => (int)($ruleStats['active_rules'] ?? 0),
            'total_executions' => $totalExecs,
            'successful_executions' => (int)($execStats['successful_executions'] ?? 0),
            'failed_executions' => $failedExecs,
            'failure_rate' => $failureRate,
            'last_execution_at' => $execStats['last_execution_at'] ?? null,
            'business_hours' => [
                'is_enabled' => $bizHours['is_enabled'],
                'timezone' => $bizHours['timezone'],
                'is_currently_open' => $bizHours['is_currently_open'],
                'current_time' => $bizHours['current_time']
            ]
        ]
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load automation overview: ' . $e->getMessage()
    ]);
}
