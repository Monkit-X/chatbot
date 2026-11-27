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
    $documentId = (int) ($input['document_id'] ?? 0);

    if ($botId <= 0) {
        $onboardingStmt = $pdo->prepare('SELECT agent_id FROM organization_onboarding WHERE organization_id = :org_id LIMIT 1');
        $onboardingStmt->execute([':org_id' => $organizationId]);
        $onboardingRow = $onboardingStmt->fetch(PDO::FETCH_ASSOC);
        if ($onboardingRow && !empty($onboardingRow['agent_id'])) {
            $botId = (int) $onboardingRow['agent_id'];
        }
    }

    if ($botId <= 0 || $documentId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id and document_id are required']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $result = OnboardingService::retryKnowledgeSource($pdo, $organizationId, $botId, $documentId);

    echo json_encode($result);
} catch (RuntimeException $e) {
    $status = stripos($e->getMessage(), 'not found') !== false || stripos($e->getMessage(), 'access denied') !== false ? 404 : 422;
    http_response_code($status);
    echo json_encode([
        'success' => false,
        'status' => 'FAILED',
        'error' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'status' => 'FAILED',
        'error' => $e->getMessage()
    ]);
}
