<?php

declare(strict_types=1);

require '/var/www/html/vendor/autoload.php';

$pdo = App\Database\Database::getConnection();

// Test 1: formatStorageSize
$s0 = App\Services\SubscriptionEntitlementService::formatStorageSize(0);
$s256k = App\Services\SubscriptionEntitlementService::formatStorageSize(262144);
$s1m = App\Services\SubscriptionEntitlementService::formatStorageSize(1048576);
$s2m = App\Services\SubscriptionEntitlementService::formatStorageSize(2097152);

// Test 2: Free plan organization (Org 7 has Free plan with 1 MB limit)
$freeQuota = App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, 7, 0);

// Test 3: Free plan file size rejection for 2 MB file (2097152 bytes)
$tooBigCheck = App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, 7, 2097152);

// Test 4: Free plan file size acceptance for 256 KB file (262144 bytes)
$fitCheck = App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, 7, 262144);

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

