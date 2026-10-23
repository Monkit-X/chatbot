<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\BillingService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $pdo = Database::getConnection();
    $plans = BillingService::getPlans($pdo);

    // Check optional authentication for current plan context
    $currentPlanId = null;
    $currentPlanSlug = null;
    if (SaaSAuth::isLoggedIn()) {
        $orgId = SaaSAuth::organizationId();
        if ($orgId > 0) {
            $sub = SubscriptionEntitlementService::getSubscription($pdo, $orgId);
            $currentPlanId = $sub['plan_id'] ?? null;
            $currentPlanSlug = $sub['plan_slug'] ?? null;
        }
    }

    // Enhance each plan with formatted limit descriptors & feature flags
    foreach ($plans as &$plan) {
        $flags = SubscriptionEntitlementService::getFeatureFlags($plan);
        $plan['flags'] = $flags;

        // Auto-generate standard bullet points if features is empty or needs synchronization
        $limitBullets = [
            $plan['max_agents'] === -1 ? 'Unlimited AI Agents' : ($plan['max_agents'] . ' AI Agent' . ($plan['max_agents'] === 1 ? '' : 's')),
            $plan['monthly_messages_quota'] === -1 ? 'Unlimited Messages / month' : (number_format($plan['monthly_messages_quota']) . ' Messages / month'),
            $plan['max_team_members'] === -1 ? 'Unlimited Team Members' : ($plan['max_team_members'] . ' Team Member' . ($plan['max_team_members'] === 1 ? '' : 's')),
            $plan['kb_storage_limit_mb'] === -1 ? 'Unlimited Knowledge Storage' : ($plan['kb_storage_limit_mb'] >= 1024 ? (($plan['kb_storage_limit_mb'] / 1024) . ' GB Knowledge Storage') : ($plan['kb_storage_limit_mb'] . ' MB Knowledge Storage'))
        ];

        // Filter out old limit strings from features if present, and merge with standard limit bullets
        $additionalFeatures = [];
        if (!empty($plan['features']) && is_array($plan['features'])) {
            foreach ($plan['features'] as $f) {
                if (is_string($f)) {
                    $lower = strtolower($f);
                    // Skip old hardcoded limit bullets
                    if (str_contains($lower, 'agent') || str_contains($lower, 'message') || str_contains($lower, 'member') || str_contains($lower, 'storage') || str_contains($lower, 'mb') || str_contains($lower, 'gb')) {
                        continue;
                    }
                    $additionalFeatures[] = $f;
                }
            }
        }

        $plan['display_features'] = array_merge($limitBullets, $additionalFeatures);
    }
    unset($plan);

    echo json_encode([
        'success' => true,
        'current_plan_id' => $currentPlanId,
        'current_plan_slug' => $currentPlanSlug,
        'plans' => $plans,
        'data' => $plans
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
