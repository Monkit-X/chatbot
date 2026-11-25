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

    // Check optional authentication for authoritative current plan & trial state context
    $isAuthenticated = SaaSAuth::isLoggedIn();
    $userId = $isAuthenticated ? SaaSAuth::userId() : null;
    $orgId = $isAuthenticated ? SaaSAuth::organizationId() : null;
    $currentPlanId = null;
    $currentPlanSlug = null;
    $activePlanId = null;
    $activePlanSlug = null;
    $hasActivePlan = false;
    $sub = null;
    $subscriptionSummary = null;
    $trialSummary = null;

    if ($isAuthenticated && $orgId !== null && $orgId > 0) {
        $sub = SubscriptionEntitlementService::getSubscription($pdo, $orgId);
        $isOperational = (bool) ($sub['is_operational'] ?? SubscriptionEntitlementService::isSubscriptionOperational($sub));
        $subPlanId = !empty($sub['plan_id']) ? (int) $sub['plan_id'] : null;
        $subStatus = strtolower((string) ($sub['status'] ?? 'no_plan'));
        $hasActivePlan = ($subPlanId !== null && $subPlanId > 0 && $subStatus !== 'no_plan' && $isOperational);

        $currentPlanId = $sub['plan_id'] ?? null;
        $currentPlanSlug = $sub['plan_slug'] ?? null;
        $activePlanId = $hasActivePlan ? $subPlanId : null;
        $activePlanSlug = $hasActivePlan ? ($sub['plan_slug'] ?? null) : null;

        $subscriptionSummary = [
            'id' => $sub['subscription_id'] ?? null,
            'plan_id' => $subPlanId,
            'plan_name' => $sub['plan_name'] ?? null,
            'plan_slug' => $sub['plan_slug'] ?? null,
            'status' => $sub['status'] ?? 'no_plan',
            'billing_cycle' => $sub['billing_cycle'] ?? 'monthly',
            'is_operational' => $isOperational,
            'current_period_start' => $sub['current_period_start'] ?? null,
            'current_period_end' => $sub['current_period_end'] ?? null,
            'cancel_at_period_end' => (bool) ($sub['cancel_at_period_end'] ?? false)
        ];

        $trialSummary = [
            'is_trial' => (bool) ($sub['is_trial'] ?? false),
            'status' => $sub['status'] ?? 'no_plan',
            'trial_used' => (bool) ($sub['trial_used'] ?? false),
            'trial_eligible' => (bool) ($sub['trial_eligible'] ?? false),
            'trial_activated_at' => $sub['trial_activated_at'] ?? null,
            'trial_ends_at' => $sub['trial_ends_at'] ?? null,
            'hours_remaining' => (float) ($sub['trial_hours_remaining'] ?? 0.0)
        ];
    }

    // Enhance each plan with formatted limit descriptors, feature flags, and CTA states
    foreach ($plans as &$plan) {
        $flags = SubscriptionEntitlementService::getFeatureFlags($plan);
        $plan['flags'] = $flags;
        $plan['cta'] = [
            'monthly' => BillingService::computePlanCtaState($plan, $sub, $isAuthenticated, 'monthly'),
            'yearly' => BillingService::computePlanCtaState($plan, $sub, $isAuthenticated, 'yearly')
        ];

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
        'authenticated' => $isAuthenticated,
        'user_id' => $userId,
        'organization_id' => $orgId,
        'has_active_plan' => $hasActivePlan,
        'active_plan_id' => $activePlanId,
        'active_plan_slug' => $activePlanSlug,
        'current_plan_id' => $currentPlanId,
        'current_plan_slug' => $currentPlanSlug,
        'subscription' => $subscriptionSummary,
        'trial' => $trialSummary,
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
