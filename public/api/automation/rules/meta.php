<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.view');

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'automations');

    $teamMembers = AutomationEngine::getEligibleTeamMembers($organizationId);

    $data = [
        'triggers' => AutomationEngine::SUPPORTED_TRIGGERS,
        'fields' => AutomationEngine::SUPPORTED_FIELDS,
        'condition_fields' => AutomationEngine::SUPPORTED_FIELDS,
        'operators' => AutomationEngine::SUPPORTED_OPERATORS,
        'actions' => AutomationEngine::SUPPORTED_ACTIONS,
        'channels' => ['website', 'whatsapp', 'telegram'],
        'team_members' => $teamMembers
    ];

    echo json_encode(array_merge([
        'success' => true,
        'data' => $data
    ], $data), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load automation metadata: ' . $e->getMessage()
    ]);
}