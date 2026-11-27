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

    $url = isset($input['url']) ? (string) $input['url'] : null;

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    OnboardingService::enforceOnboardingAccess($pdo, $organizationId);

    $state = OnboardingService::skipWebsiteStep($pdo, $organizationId, $url);

    echo json_encode([
        'success' => true,
        'message' => 'Website connection skipped. You can connect it later from Dashboard Settings.',
        'data' => $state
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

