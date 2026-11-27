<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\OnboardingService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') {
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
        $input = $_GET;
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
        echo json_encode(['success' => false, 'error' => 'Valid document_id is required']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $result = OnboardingService::deleteKnowledgeSource($pdo, $organizationId, $botId, $documentId);

    echo json_encode($result);
} catch (RuntimeException $e) {
    $code = stripos($e->getMessage(), 'access denied') !== false ? 403 : 404;
    http_response_code($code);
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
