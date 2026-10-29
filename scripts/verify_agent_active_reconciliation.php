<?php
require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

$pdo = Database::getConnection();

echo "================================================================\n";
echo " ACTIVE AGENTS DOWNGRADE & RECONCILIATION VERIFICATION\n";
echo "================================================================\n\n";

$passed = 0;
$failed = 0;

function testAssert($condition, $message) {
    global $passed, $failed;
    if ($condition) {
        echo "  [PASS] $message\n";
        $passed++;
    } else {
        echo "  [FAIL] $message\n";
        $failed++;
    }
}

// 1. Inspect Org 43 Subscription
$sub = SubscriptionEntitlementService::getSubscription($pdo, 43);
testAssert(!empty($sub), "Organization 43 subscription resolved");
$plan = $sub['plan'] ?? [];
$maxAgents = (int)($plan['max_agents'] ?? 1);
echo "  Org 43 Plan: " . ($plan['name'] ?? 'Free') . " | max_agents: " . $maxAgents . "\n";

// Ensure Org 43 has at least 2 bots for this test
$stmt = $pdo->prepare("SELECT id, name, status, updated_at FROM bots WHERE organization_id = 43 ORDER BY id ASC");
$stmt->execute();
$bots = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "  Found " . count($bots) . " bots for Org 43.\n";

if (count($bots) < 2) {
    // Create a secondary bot if needed
    $stmt = $pdo->prepare("INSERT INTO bots (organization_id, name, slug, type, status, created_at, updated_at) VALUES (43, 'Test Excess Bot', 'test-excess-bot-" . time() . "', 'Website Chat', 'active', NOW(), NOW())");
    $stmt->execute();
    $stmt = $pdo->prepare("SELECT id, name, status, updated_at FROM bots WHERE organization_id = 43 ORDER BY id ASC");
    $stmt->execute();
    $bots = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Set both bots to 'active' to simulate downgrade state before reconciliation
$bot1Id = (int)$bots[0]['id'];
$bot2Id = (int)$bots[1]['id'];

$pdo->prepare("UPDATE bots SET status = 'active', updated_at = NOW() - INTERVAL 10 MINUTE WHERE id = ?")->execute([$bot1Id]);
$pdo->prepare("UPDATE bots SET status = 'active', updated_at = NOW() WHERE id = ?")->execute([$bot2Id]);

// Verify both are active
$stmt = $pdo->prepare("SELECT COUNT(*) FROM bots WHERE organization_id = 43 AND status = 'active'");
$stmt->execute();
$activeCountBefore = (int)$stmt->fetchColumn();
testAssert($activeCountBefore >= 2, "Set both bots to active in DB (Active count before: $activeCountBefore)");

// 2. Run reconcileActiveAgents
echo "\n--- Testing reconcileActiveAgents(Org 43) ---\n";
$reconciled = SubscriptionEntitlementService::reconcileActiveAgents($pdo, 43);
testAssert(isset($reconciled['paused_ids']), "reconcileActiveAgents returns paused_ids array");
testAssert(in_array($bot1Id, $reconciled['paused_ids']), "Older active bot ($bot1Id) was transitioned to 'paused'");

// Check DB states after reconciliation
$stmt = $pdo->prepare("SELECT id, name, status FROM bots WHERE organization_id = 43 ORDER BY id ASC");
$stmt->execute();
$botsAfter = $stmt->fetchAll(PDO::FETCH_ASSOC);
$activeAfter = 0;
$pausedAfter = 0;
foreach ($botsAfter as $b) {
    if ($b['status'] === 'active') $activeAfter++;
    if ($b['status'] === 'paused') $pausedAfter++;
    echo "    Bot {$b['id']} ({$b['name']}): status = {$b['status']}\n";
}

testAssert($activeAfter === $maxAgents, "Active bots count ($activeAfter) exactly matches plan limit ($maxAgents)");
testAssert($pausedAfter >= 1, "Excess bots count ($pausedAfter) is in paused status");

// 3. Test canActivateAgent when active limit is reached
echo "\n--- Testing canActivateAgent when active limit is reached ---\n";
$canActivate = SubscriptionEntitlementService::canActivateAgent($pdo, 43, $bot1Id);
testAssert($canActivate['allowed'] === false, "canActivateAgent blocks activation when active limit reached");
testAssert($canActivate['code'] === 'ACTIVE_AGENT_LIMIT_REACHED', "canActivateAgent returns ACTIVE_AGENT_LIMIT_REACHED");
testAssert($canActivate['upgrade_required'] === true, "canActivateAgent returns upgrade_required = true");

// 4. Test canActivateAgent after pausing the active bot
echo "\n--- Testing canActivateAgent after pausing current active bot ---\n";
$pdo->prepare("UPDATE bots SET status = 'paused' WHERE id = ?")->execute([$bot2Id]);

$canActivateNow = SubscriptionEntitlementService::canActivateAgent($pdo, 43, $bot1Id);
testAssert($canActivateNow['allowed'] === true, "canActivateAgent allows activation when active_count (0) < limit (1)");

// Activate bot 1
$pdo->prepare("UPDATE bots SET status = 'active' WHERE id = ?")->execute([$bot1Id]);

// Now try activating bot 2 again -> should be blocked
$canActivateBot2 = SubscriptionEntitlementService::canActivateAgent($pdo, 43, $bot2Id);
testAssert($canActivateBot2['allowed'] === false, "canActivateAgent blocks activation of bot 2 since bot 1 is now active");

// 5. Test canCreateAgent returns rich quota metrics
echo "\n--- Testing canCreateAgent quota metrics ---\n";
$quota = SubscriptionEntitlementService::canCreateAgent($pdo, 43);
testAssert($quota['active_agents'] === 1, "canCreateAgent returns active_agents = 1");
testAssert($quota['total_agents'] >= 2, "canCreateAgent returns total_agents >= 2");
testAssert($quota['limit'] === 1, "canCreateAgent returns limit = 1");
testAssert($quota['can_activate_more'] === false, "canCreateAgent returns can_activate_more = false");

// 6. Test reconcileActiveAgents is idempotent
echo "\n--- Testing reconcileActiveAgents idempotency ---\n";
$reconciled2 = SubscriptionEntitlementService::reconcileActiveAgents($pdo, 43);
testAssert(empty($reconciled2['paused_bot_ids']), "reconcileActiveAgents is idempotent and pauses 0 bots when already at limit");

// Final Summary
echo "\n================================================================\n";
echo " RESULTS: $passed PASSED, $failed FAILED\n";
echo "================================================================\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
