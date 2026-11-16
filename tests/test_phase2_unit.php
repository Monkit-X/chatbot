<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;
use App\Services\SubscriptionEntitlementService;

$passed = 0;
$failed = 0;

function assertTest(bool $condition, string $message): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$message}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$message}\n";
    }
}

echo "================================================================\n";
echo "PHASE 2 — UNIT TEST SUITE (ENTITLEMENTS & BILLING SERVICE)\n";
echo "================================================================\n\n";

try {
    $pdo = Database::getConnection();

    // 1. Verify Plans Table Schema and Business Rules
    echo "--- 1. Plans Table & Schema Business Rules ---\n";
    $plans = BillingService::getPlans($pdo);
    assertTest(count($plans) >= 4, "At least 4 plans configured in database");

    $planMap = [];
    foreach ($plans as $p) {
        $planMap[$p['slug']] = $p;
    }

    // Free Plan rules
    $free = $planMap['free'] ?? null;
    assertTest($free !== null, "Free plan exists");
    assertTest((int)$free['price_paise'] === 0, "Free plan price_paise is 0");
    assertTest((int)$free['trial_days'] === 3, "Free plan trial_days is exactly 3");
    assertTest((bool)$free['trial_eligible'] === true, "Free plan trial_eligible is true");
    assertTest((int)$free['max_agents'] === 1, "Free plan max_agents is 1");
    assertTest((int)$free['monthly_messages_quota'] === 200, "Free plan message quota is 200");
    assertTest((int)$free['max_team_members'] === 1, "Free plan team members is 1");

    // Starter Plan rules
    $starter = $planMap['starter'] ?? null;
    assertTest($starter !== null, "Starter plan exists");
    assertTest((int)$starter['price_paise'] === 199900, "Starter price_paise is 199,900 (₹1,999)");
    assertTest((int)$starter['yearly_price_paise'] === 1999000, "Starter yearly_price_paise is 1,999,000 (₹19,990)");
    assertTest((int)$starter['trial_days'] === 0, "Starter trial_days is 0 (No Free Trial)");
    assertTest((bool)$starter['trial_eligible'] === false, "Starter trial_eligible is false");

    // Pro Plan rules
    $pro = $planMap['pro'] ?? null;
    assertTest($pro !== null, "Pro plan exists");
    assertTest((int)$pro['price_paise'] === 249900, "Pro price_paise is 249,900 (₹2,499)");
    assertTest((int)$pro['yearly_price_paise'] === 2499000, "Pro yearly_price_paise is 2,499,000 (₹24,990)");
    assertTest((int)$pro['trial_days'] === 0, "Pro trial_days is 0 (No Free Trial)");
    assertTest((bool)$pro['trial_eligible'] === false, "Pro trial_eligible is false");

    // Enterprise Plan rules
    $ent = $planMap['enterprise'] ?? null;
    assertTest($ent !== null, "Enterprise plan exists");
    assertTest((int)$ent['price_paise'] === 799900, "Enterprise price_paise is 799,900 (₹7,999)");
    assertTest((int)$ent['yearly_price_paise'] === 7999000, "Enterprise yearly_price_paise is 7,999,000 (₹79,990)");
    assertTest((int)$ent['trial_days'] === 0, "Enterprise trial_days is 0 (No Free Trial)");
    assertTest((bool)$ent['trial_eligible'] === false, "Enterprise trial_eligible is false");

    // 2. Feature Flags Mapping
    echo "\n--- 2. Entitlement Feature Flags ---\n";
    $freeFlags = SubscriptionEntitlementService::getFeatureFlags($free);
    assertTest($freeFlags['human_handover'] === false, "Free: human_handover is false");
    assertTest($freeFlags['support_tickets'] === false, "Free: support_tickets is false");
    assertTest($freeFlags['chat_translation'] === false, "Free: chat_translation is false");
    assertTest($freeFlags['advanced_analytics'] === false, "Free: advanced_analytics is false");

    $starterFlags = SubscriptionEntitlementService::getFeatureFlags($starter);
    assertTest($starterFlags['widget_customization'] === true, "Starter: widget_customization is true");
    assertTest($starterFlags['lead_capture'] === true, "Starter: lead_capture is true");
    assertTest($starterFlags['support_tickets'] === false, "Starter: support_tickets is false");

    $proFlags = SubscriptionEntitlementService::getFeatureFlags($pro);
    assertTest($proFlags['widget_customization'] === true, "Pro: widget_customization is true");
    assertTest($proFlags['lead_capture'] === true, "Pro: lead_capture is true");
    assertTest($proFlags['human_handover'] === true, "Pro: human_handover is true");
    assertTest($proFlags['support_tickets'] === true, "Pro: support_tickets is true");
    assertTest($proFlags['advanced_analytics'] === true, "Pro: advanced_analytics is true");

    $entFlags = SubscriptionEntitlementService::getFeatureFlags($ent);
    assertTest($entFlags['widget_customization'] === true, "Enterprise: widget_customization is true");
    assertTest($entFlags['lead_capture'] === true, "Enterprise: lead_capture is true");
    assertTest($entFlags['human_handover'] === true, "Enterprise: human_handover is true");
    assertTest($entFlags['support_tickets'] === true, "Enterprise: support_tickets is true");
    assertTest($entFlags['chat_translation'] === true, "Enterprise: chat_translation is true");
    assertTest($entFlags['advanced_analytics'] === true, "Enterprise: advanced_analytics is true");

    // 3. Operational Subscription State Checks
    echo "\n--- 3. Operational Subscription Status Validation ---\n";
    assertTest(SubscriptionEntitlementService::isSubscriptionOperational(['status' => 'active', 'plan_id' => 1]), "Active subscription is operational");
    assertTest(SubscriptionEntitlementService::isSubscriptionOperational([
        'status' => 'trialing',
        'plan_id' => 1,
        'trial_ends_at' => date('Y-m-d H:i:s', time() + 3600)
    ]), "Trialing subscription with future trial_ends_at is operational");
    assertTest(!SubscriptionEntitlementService::isSubscriptionOperational([
        'status' => 'trialing',
        'plan_id' => 1,
        'trial_ends_at' => date('Y-m-d H:i:s', time() - 3600)
    ]), "Trialing subscription with past trial_ends_at is NOT operational");
    assertTest(!SubscriptionEntitlementService::isSubscriptionOperational(['status' => 'expired', 'plan_id' => 1]), "Expired subscription is NOT operational");
    assertTest(!SubscriptionEntitlementService::isSubscriptionOperational(['status' => 'suspended', 'plan_id' => 1]), "Suspended subscription is NOT operational");
    assertTest(!SubscriptionEntitlementService::isSubscriptionOperational(['status' => 'canceled', 'plan_id' => 1]), "Canceled subscription is NOT operational");

    // 4. Free Plan Order Creation Rejection
    echo "\n--- 4. Direct Free Plan Order Creation Prevention ---\n";
    $freeOrderBlocked = false;
    try {
        BillingService::createCheckoutOrder($pdo, 1, 1, (int)$free['id'], 'monthly');
    } catch (\Throwable $e) {
        $freeOrderBlocked = str_contains($e->getMessage(), 'cannot be purchased through checkout');
    }
    assertTest($freeOrderBlocked, "createCheckoutOrder rejects Free plan with clear instruction to activate trial");

    // 5. Paid Plan Order Creation with Correct Paise
    echo "\n--- 5. Paid Plan Order Calculation (Monthly & Yearly) ---\n";
    $testOrgSlug = 'test-unit-order-' . bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ("Test Unit Order", ?, "active", NOW(), NOW())')->execute([$testOrgSlug]);
    $testOrgId = (int) $pdo->lastInsertId();

    try {
        $starterMonthlyOrder = BillingService::createCheckoutOrder($pdo, $testOrgId, 1, (int)$starter['id'], 'monthly');
        assertTest($starterMonthlyOrder['amount_paise'] === 199900, "Starter monthly order amount is 199,900 paise");
        assertTest($starterMonthlyOrder['interval'] === 'monthly', "Starter monthly order interval is 'monthly'");

        $starterYearlyOrder = BillingService::createCheckoutOrder($pdo, $testOrgId, 1, (int)$starter['id'], 'yearly');
        assertTest($starterYearlyOrder['amount_paise'] === 1999000, "Starter yearly order amount is 1,999,000 paise (from yearly_price_paise)");
        assertTest($starterYearlyOrder['interval'] === 'yearly', "Starter yearly order interval is 'yearly'");

        $proYearlyOrder = BillingService::createCheckoutOrder($pdo, $testOrgId, 1, (int)$pro['id'], 'yearly');
        assertTest($proYearlyOrder['amount_paise'] === 2499000, "Pro yearly order amount is 2,499,000 paise");

        $entYearlyOrder = BillingService::createCheckoutOrder($pdo, $testOrgId, 1, (int)$ent['id'], 'yearly');
        assertTest($entYearlyOrder['amount_paise'] === 7999000, "Enterprise yearly order amount is 7,999,000 paise");
    } finally {
        $pdo->prepare('DELETE FROM billing_payments WHERE organization_id = ?')->execute([$testOrgId]);
        $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$testOrgId]);
        $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$testOrgId]);
    }

} catch (\Throwable $t) {
    echo "FATAL ERROR: " . $t->getMessage() . "\n" . $t->getTraceAsString() . "\n";
    $failed++;
}

echo "\n================================================================\n";
echo "UNIT TESTS SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "================================================================\n";

exit($failed > 0 ? 1 : 0);
