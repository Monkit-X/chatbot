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

    $agentName = (string) ($input['agent_name'] ?? '');
    $workType = (string) ($input['work_type'] ?? $input['agent_work_type'] ?? 'Customer Support');
    $systemPrompt = (string) ($input['system_prompt'] ?? '');
    $welcomeMessage = isset($input['welcome_message']) ? (string) $input['welcome_message'] : null;
    $language = isset($input['language']) ? (string) $input['language'] : null;
    $model = isset($input['model']) ? (string) $input['model'] : null;

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    OnboardingService::enforceOnboardingAccess($pdo, $organizationId);

    $state = OnboardingService::saveStep2(
        $pdo,
        $organizationId,
        $userId,
        $agentName,
        $workType,
        $systemPrompt,
        $welcomeMessage,
        $language,
        $model
    );

    echo json_encode([
        'success' => true,
        'message' => 'AI Agent configured successfully.',
        'data' => $state
    ]);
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
