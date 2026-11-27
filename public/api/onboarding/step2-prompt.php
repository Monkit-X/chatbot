<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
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

    $businessName = (string) ($input['business_name'] ?? '');
    $businessType = (string) ($input['business_type'] ?? 'ecommerce');
    $workType = (string) ($input['work_type'] ?? 'Customer Support');
    $businessDescription = isset($input['business_description']) ? (string) $input['business_description'] : null;
    $language = (string) ($input['language'] ?? 'English');

    $promptData = OnboardingService::generatePrompt(
        $businessName,
        $businessType,
        $workType,
        $businessDescription,
        $language
    );

    echo json_encode([
        'success' => true,
        'data' => $promptData
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

