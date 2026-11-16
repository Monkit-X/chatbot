<?php

declare(strict_types=1);

require '/var/www/html/vendor/autoload.php';

$pdo = App\Database\Database::getConnection();

// Test 1: formatStorageSize
$s0 = App\Services\SubscriptionEntitlementService::formatStorageSize(0);
$s256k = App\Services\SubscriptionEntitlementService::formatStorageSize(262144);
$s1m = App\Services\SubscriptionEntitlementService::formatStorageSize(1048576);
$s2m = App\Services\SubscriptionEntitlementService::formatStorageSize(2097152);

// Test 2: Free plan organization inside isolated transaction (zero permanent DB mutation)
$pdo->beginTransaction();
try {
    $pdo->exec("INSERT INTO organizations (name, slug, status, trial_used, onboarding_completed, created_at, updated_at) VALUES ('Temp Free Storage Test', 'temp-free-storage-" . time() . "', 'active', 1, 1, NOW(), NOW())");
    $freeOrgId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, trial_activated_at, trial_ends_at, created_at, updated_at) VALUES ({$freeOrgId}, 1, 'trialing', 'monthly', DATE_SUB(NOW(), INTERVAL 1 HOUR), DATE_ADD(NOW(), INTERVAL 71 HOUR), DATE_SUB(NOW(), INTERVAL 1 HOUR), DATE_ADD(NOW(), INTERVAL 71 HOUR), NOW(), NOW())");

    $freeQuota = App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, $freeOrgId, 0);

    // Test 3: Free plan file size rejection for 2 MB file (2097152 bytes)
    $tooBigCheck = App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, $freeOrgId, 2097152);

    // Test 4: Free plan file size acceptance for 256 KB file (262144 bytes)
    $fitCheck = App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, $freeOrgId, 262144);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo json_encode([
    's0' => $s0,
    's256k' => $s256k,
    's1m' => $s1m,
    's2m' => $s2m,
    'free_limit_mb' => $freeQuota['limit_mb'],
    'free_limit_formatted' => $freeQuota['limit_formatted'],
    'free_max_file_formatted' => $freeQuota['max_file_size_formatted'],
    'too_big_allowed' => $tooBigCheck['allowed'],
    'too_big_code' => $tooBigCheck['code'] ?? '',
    'too_big_reason' => $tooBigCheck['reason'] ?? '',
    'fit_allowed' => $fitCheck['allowed']
]);

