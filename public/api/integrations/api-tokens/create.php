<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Services\TenantApiService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if (!SaaSAuth::hasPermission('integrations.manage')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. integrations.manage required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON input.']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $pdo = \App\Database\Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($pdo, $orgId, 'api_access');

    $name = trim((string)($input['name'] ?? ''));
    $scopes = $input['scopes'] ?? [];
    $expiresAt = !empty($input['expires_at']) ? trim((string)$input['expires_at']) : null;

    if ($name === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Token name or description is required.']);
        exit;
    }

    if (mb_strlen($name) > 150) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Token name cannot exceed 150 characters.']);
        exit;
    }

    if (!is_array($scopes) || empty($scopes)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'At least one permission scope must be selected.']);
        exit;
    }

    $orgId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    $tokenData = TenantApiService::createToken(
        $orgId,
        $name,
        $scopes,
        $expiresAt,
        $userId
    );

    echo json_encode([
        'success' => true,
        'message' => 'API token created successfully. Store this secret key now as it will not be displayed again.',
        'token' => $tokenData
    ]);
} catch (Throwable $e) {
    error_log('Create API token error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to generate API token.']);
}
