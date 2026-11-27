<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.delete');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON request.'
        ]);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId = filter_var($input['lead_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$leadId || $leadId < 1) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Valid lead ID is required.'
        ]);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Verify lead belongs to current organization
    $stmt = $pdo->prepare(
        'SELECT l.id
         FROM leads l
         INNER JOIN bots b ON b.id = l.bot_id
         WHERE l.id = :lead_id
           AND b.organization_id = :organization_id
         LIMIT 1'
    );

    $stmt->execute([
        ':lead_id' => $leadId,
        ':organization_id' => $organizationId
    ]);

    if (!$stmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Lead not found.'
        ]);
        exit;
    }

    $stmt = $pdo->prepare('DELETE FROM leads WHERE id = :lead_id');
    $stmt->execute([':lead_id' => $leadId]);

    echo json_encode([
        'success' => true,
        'message' => 'Lead deleted successfully.'
    ]);

} catch (Throwable $e) {
    error_log('Lead deletion error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to delete lead.'
    ]);
}
