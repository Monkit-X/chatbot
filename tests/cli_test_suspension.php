<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\AdminSubscriptionService;

$orgId = (int)($argv[1] ?? 0);
if ($orgId <= 0) {
    exit(1);
}

$pdo = Database::getConnection();
$resolved = AdminSubscriptionService::resolveAuthoritativeSuspensionTime($pdo, $orgId);
echo $resolved ?? '';
