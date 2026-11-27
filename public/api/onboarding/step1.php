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

    $businessName = (string) ($input['business_name'] ?? '');
    $businessType = (string) ($input['business_type'] ?? 'ecommerce');
    $customType = isset($input['business_type_custom']) ? (string) $input['business_type_custom'] : null;
    $businessWebsite = isset($input['business_website']) ? (string) $input['business_website'] : null;
    $businessDescription = isset($input['business_description']) ? (string) $input['business_description'] : null;
    $businessLanguage = isset($input['business_language']) ? (string) $input['business_language'] : null;
    $supportEmail = isset($input['support_email']) ? (string) $input['support_email'] : null;

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    OnboardingService::enforceOnboardingAccess($pdo, $organizationId);

    $state = OnboardingService::saveStep1(
        $pdo,
        $organizationId,
        $businessName,
        $businessType,
        $customType,
        $businessWebsite,
        $businessDescription,
        $businessLanguage,
        $supportEmail
    );

    echo json_encode([
        'success' => true,
        'message' => 'Business details saved successfully.',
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

