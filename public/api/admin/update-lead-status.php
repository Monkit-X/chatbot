<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;

AdminAuth::requireSuperAdmin();

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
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
            'error' => 'Invalid JSON request'
        ]);
        exit;
    }

    AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId = filter_var(
        $input['lead_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $status = strtoupper(trim((string)($input['status'] ?? '')));

    if (!$leadId || $leadId < 1) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Valid lead_id is required'
        ]);
        exit;
    }

    $allowedStatuses = [
        'NEW',
        'CONTACTED',
        'QUALIFIED',
        'CONVERTED',
        'LOST'
    ];

    if (!in_array($status, $allowedStatuses, true)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid lead status',
            'allowed_statuses' => $allowedStatuses
        ]);
        exit;
    }

    $adminId = AdminAuth::adminId();

    if ($adminId < 1) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid admin session'
        ]);
        exit;
    }

    $db = Database::getConnection();

    /*
     * Fetch the lead only when the logged-in admin
     * has access to that lead's bot.
     */
    $stmt = $db->prepare(
        'SELECT
            l.id,
            l.bot_id,
            l.status
         FROM leads l
         INNER JOIN admin_bots ab
            ON ab.bot_id = l.bot_id
           AND ab.admin_id = :admin_id
         WHERE l.id = :lead_id
         LIMIT 1'
    );

    $stmt->execute([
        ':admin_id' => $adminId,
        ':lead_id' => $leadId
    ]);

    $lead = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$lead) {
        /*
         * Deliberately return the same response whether
         * the lead doesn't exist or belongs to another bot.
         * This avoids exposing cross-tenant lead information.
         */
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Lead not found'
        ]);
        exit;
    }

    $stmt = $db->prepare(
        'UPDATE leads
         SET status = :status
         WHERE id = :lead_id
           AND bot_id = :bot_id'
    );

    $stmt->execute([
        ':status' => $status,
        ':lead_id' => $leadId,
        ':bot_id' => (int) $lead['bot_id']
    ]);

    $db->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, NULL, "admin_update_lead_status", "lead", ?, ?, ?, NOW())')
        ->execute([$leadId, json_encode(['admin_id' => $adminId, 'bot_id' => (int) $lead['bot_id'], 'status' => $status]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId,
        'bot_id' => (int) $lead['bot_id'],
        'previous_status' => $lead['status'],
        'status' => $status,
        'message' => 'Lead status updated successfully'
    ]);

} catch (Throwable $e) {
    error_log('Lead status update error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Unable to update lead status'
    ]);
}
