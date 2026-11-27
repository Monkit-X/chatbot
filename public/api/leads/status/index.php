<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();
SaaSAuth::requirePermission('leads.update');

header('Content-Type: application/json; charset=utf-8');

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input =
        json_decode(
            file_get_contents('php://input'),
            true
        );

    if (!is_array($input)) {

        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON request'
        ]);

        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId =
        filter_var(
            $input['lead_id'] ?? null,
            FILTER_VALIDATE_INT
        );

    $status =
        strtoupper(
            trim(
                (string)(
                    $input['status'] ?? ''
                )
            )
        );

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
        'PROPOSAL',
        'CONVERTED',
        'LOST'
    ];

    if (
        !in_array(
            $status,
            $allowedStatuses,
            true
        )
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid lead status',
            'allowed_statuses' =>
                $allowedStatuses
        ]);

        exit;
    }

    $organizationId =
        SaaSAuth::organizationId();

    $db =
        Database::getConnection();

    /*
     * Organization -> Bot -> Lead
     * boundary check.
     */
    $stmt = $db->prepare(
        'SELECT
            l.id,
            l.bot_id,
            l.status
         FROM leads l
         INNER JOIN bots b
            ON b.id = l.bot_id
         WHERE l.id = :lead_id
           AND b.organization_id = :organization_id
         LIMIT 1'
    );

    $stmt->execute([
        ':lead_id' =>
            $leadId,

        ':organization_id' =>
            $organizationId
    ]);

    $lead =
        $stmt->fetch(
            PDO::FETCH_ASSOC
        );

    if (!$lead) {

        /*
         * Same response whether the lead does
         * not exist or belongs to another organization.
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
        ':status' =>
            $status,

        ':lead_id' =>
            $leadId,

        ':bot_id' =>
            (int)$lead['bot_id']
    ]);

    echo json_encode([
        'success' => true,
        'lead_id' =>
            $leadId,

        'bot_id' =>
            (int)$lead['bot_id'],

        'previous_status' =>
            $lead['status'],

        'status' =>
            $status,

        'message' =>
            'Lead status updated successfully'
    ]);

} catch (Throwable $e) {

    error_log(
        'SaaS lead status update error: ' .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' =>
            'Unable to update lead status'
    ]);
}

