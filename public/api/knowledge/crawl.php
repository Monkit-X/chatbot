<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Security\RateLimiter;
use App\Services\WebScraperService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('knowledge.create');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);

    if (!is_array($input)) {
        $input = $_POST;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    RateLimiter::enforce('knowledge_crawl:' . SaaSAuth::organizationId(), 15, 300, false);

    $botId = (int) ($input['bot_id'] ?? 0);
    $url = trim((string) ($input['url'] ?? ''));
    $maxPages = max(1, min(20, (int) ($input['max_pages'] ?? 1)));

    if ($botId <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid bot_id is required'
        ]);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    if ($url === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Website URL is required'
        ]);
        exit;
    }

    $pdo = App\Database\Database::getConnection();
    \App\Services\SubscriptionEntitlementService::enforceStorageLimit($pdo, SaaSAuth::organizationId(), 10240);

    $scraper = new WebScraperService();
    $result = $scraper->crawlAndIngest($botId, $url, $maxPages);

    http_response_code(200);
    echo json_encode($result);

} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
