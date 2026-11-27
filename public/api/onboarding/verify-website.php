<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\OnboardingService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('agents.create');
    SaaSAuth::requireCsrfToken();

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    OnboardingService::enforceOnboardingAccess($pdo, $organizationId);

    $botId = (int) ($input['bot_id'] ?? 0);
    $url = trim((string) ($input['url'] ?? $input['website_url'] ?? ''));

    if ($botId <= 0) {
        $onboardingStmt = $pdo->prepare('SELECT agent_id FROM organization_onboarding WHERE organization_id = :org_id LIMIT 1');
        $onboardingStmt->execute([':org_id' => $organizationId]);
        $onboardingRow = $onboardingStmt->fetch(PDO::FETCH_ASSOC);
        if ($onboardingRow && !empty($onboardingRow['agent_id'])) {
            $botId = (int) $onboardingRow['agent_id'];
        }
    }

    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'verified' => false, 'status' => 'failed', 'error' => 'Valid bot_id is required']);
        exit;
    }

    $result = OnboardingService::verifyWebsiteInstallation($pdo, $organizationId, $botId, $url);

    http_response_code($result['success'] ? 200 : 422);
    echo json_encode($result);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'verified' => false,
        'status' => 'failed',
        'error' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'verified' => false,
        'status' => 'failed',
        'error' => $e->getMessage()
    ]);
}
