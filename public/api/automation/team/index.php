<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Services\AutomationEngine;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.view');

    $organizationId = SaaSAuth::organizationId();
    $members = AutomationEngine::getEligibleTeamMembers($organizationId);

    echo json_encode([
        'success' => true,
        'members' => $members
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load team members: ' . $e->getMessage()
    ]);
}
