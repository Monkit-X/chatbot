<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.update');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'message' => 'Method not allowed'
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        throw new RuntimeException('Invalid JSON payload');
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId = isset($input['lead_id']) ? (int) $input['lead_id'] : 0;

    $assignedUserId = array_key_exists('assigned_user_id', $input)
        ? ($input['assigned_user_id'] === null ? null : (int) $input['assigned_user_id'])
        : null;

    if ($leadId <= 0) {
        throw new RuntimeException('Invalid lead_id');
    }

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Verify lead belongs to the current organization.
    $stmt = $pdo->prepare("
        SELECT
            l.id,
            l.bot_id,
            l.assigned_user_id
        FROM leads l
        INNER JOIN bots b ON b.id = l.bot_id
        WHERE l.id = :lead_id
          AND b.organization_id = :organization_id
        LIMIT 1
    ");

    $stmt->execute([
        ':lead_id' => $leadId,
        ':organization_id' => $organizationId
    ]);

    $lead = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$lead) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Lead not found'
        ]);
        exit;
    }

    // NULL means unassign.
    // Otherwise verify the user belongs to the same organization.
    if ($assignedUserId !== null) {
        $stmt = $pdo->prepare("
            SELECT
                u.id,
                u.name,
                u.email
            FROM users u
            INNER JOIN organization_members om
                ON om.user_id = u.id
            WHERE u.id = :user_id
              AND om.organization_id = :organization_id
              AND om.member_status = 'active'
              AND u.status = 'active'
            LIMIT 1
        ");

        $stmt->execute([
            ':user_id' => $assignedUserId,
            ':organization_id' => $organizationId
        ]);

        $assignee = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$assignee) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid team member'
            ]);
            exit;
        }
    } else {
        $assignee = null;
    }

    $stmt = $pdo->prepare("
        UPDATE leads
        SET assigned_user_id = :assigned_user_id
        WHERE id = :lead_id
    ");

    $stmt->bindValue(
        ':assigned_user_id',
        $assignedUserId,
        $assignedUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT
    );

    $stmt->bindValue(':lead_id', $leadId, PDO::PARAM_INT);

    $stmt->execute();

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId,
        'assigned_user_id' => $assignedUserId,
        'assignee' => $assignee,
        'message' => $assignedUserId === null
            ? 'Lead unassigned successfully'
            : 'Lead assigned successfully'
    ]);

} catch (Throwable $e) {
    error_log('Lead assignment error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Failed to update lead assignment.'
    ]);
}
