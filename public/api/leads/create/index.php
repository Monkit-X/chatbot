<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\ContactService;

header('Content-Type: application/json; charset=utf-8');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.create');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($input)) {

        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON request.'
        ]);

        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $botId = filter_var(
        $input['bot_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$botId || $botId < 1) {
        $db = Database::getConnection();
        $fallbackStmt = $db->prepare('SELECT id FROM bots WHERE organization_id = :org_id ORDER BY CASE WHEN status = "active" THEN 1 ELSE 2 END, id ASC LIMIT 1');
        $fallbackStmt->execute([':org_id' => $organizationId]);
        $botId = (int)$fallbackStmt->fetchColumn();

        if (!$botId) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'No agent found for your organization.'
            ]);
            exit;
        }
    }

    $name = trim(
        (string)($input['name'] ?? '')
    );

    $email = trim(
        (string)($input['email'] ?? '')
    );

    $phone = trim(
        (string)($input['phone'] ?? '')
    );

    $message = trim(
        (string)($input['message'] ?? '')
    );

    $source = trim(
        (string)($input['source'] ?? '')
    );

    $pageUrl = trim(
        (string)($input['page_url'] ?? '')
    );

    $status = strtoupper(
        trim((string)($input['status'] ?? 'NEW'))
    );

    $leadScore = filter_var(
        $input['lead_score'] ?? null,
        FILTER_VALIDATE_INT,
        FILTER_NULL_ON_FAILURE
    );

    $assignedUserId = filter_var(
        $input['assigned_user_id'] ?? null,
        FILTER_VALIDATE_INT,
        FILTER_NULL_ON_FAILURE
    );

    $conversationId = filter_var(
        $input['conversation_id'] ?? null,
        FILTER_VALIDATE_INT,
        FILTER_NULL_ON_FAILURE
    );

    if (
        $name === '' &&
        $email === '' &&
        $phone === ''
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'At least one contact field is required.'
        ]);

        exit;
    }

    if (
        $name !== '' &&
        mb_strlen($name) > 255
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Name is too long.'
        ]);

        exit;
    }

    if (
        $email !== '' &&
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid email address.'
        ]);

        exit;
    }

    if (
        $email !== '' &&
        mb_strlen($email) > 255
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Email is too long.'
        ]);

        exit;
    }

    if (
        $phone !== '' &&
        mb_strlen($phone) > 50
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Phone number is too long.'
        ]);

        exit;
    }

    if (
        $message !== '' &&
        mb_strlen($message) > 5000
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Message is too long.'
        ]);

        exit;
    }

    if (
        $source !== '' &&
        mb_strlen($source) > 255
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Source is too long.'
        ]);

        exit;
    }

    if (
        $pageUrl !== '' &&
        mb_strlen($pageUrl) > 2000
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Page URL is too long.'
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

    if (!in_array($status, $allowedStatuses, true)) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid lead status.',
            'allowed_statuses' => $allowedStatuses
        ]);

        exit;
    }

    if (
        $leadScore !== null &&
        ($leadScore < 0 || $leadScore > 100)
    ) {

        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Lead score must be between 0 and 100.'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    /*
     * Verify agent belongs to current organization.
     */
    $stmt = $pdo->prepare(
        'SELECT id
         FROM bots
         WHERE id = ?
           AND organization_id = ?
         LIMIT 1'
    );

    $stmt->execute([
        $botId,
        $organizationId
    ]);

    if (!$stmt->fetchColumn()) {

        http_response_code(403);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid agent.'
        ]);

        exit;
    }

    /*
     * Verify assignee belongs to current organization.
     */
    if ($assignedUserId !== null) {

        if ($assignedUserId < 1) {

            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid assignee.'
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT u.id
             FROM organization_members om
             INNER JOIN users u
                ON u.id = om.user_id
             WHERE om.organization_id = ?
               AND u.id = ?
               AND u.status = ?
             LIMIT 1'
        );

        $stmt->execute([
            $organizationId,
            $assignedUserId,
            'active'
        ]);

        if (!$stmt->fetchColumn()) {

            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid assignee.'
            ]);

            exit;
        }
    }

    /*
     * Verify conversation belongs to the selected agent
     * and therefore to the current organization.
     */
    if ($conversationId !== null) {

        if ($conversationId < 1) {

            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid conversation.'
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT c.id
             FROM conversations c
             INNER JOIN bots b
                ON b.id = c.bot_id
             WHERE c.id = ?
               AND c.bot_id = ?
               AND b.organization_id = ?
             LIMIT 1'
        );

        $stmt->execute([
            $conversationId,
            $botId,
            $organizationId
        ]);

        if (!$stmt->fetchColumn()) {

            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid conversation.'
            ]);

            exit;
        }
    }

    $metadata = [
        'message' => $message,
        'source' => $source,
        'page_url' => $pageUrl
    ];

    $contactId = ContactService::findOrCreateContact(
        $pdo,
        $organizationId,
        $name !== '' ? $name : null,
        $email !== '' ? $email : null,
        $phone !== '' ? $phone : null,
        $source !== '' ? $source : 'lead',
        $metadata
    );

    $stmt = $pdo->prepare(
        'INSERT INTO leads
            (
                bot_id,
                contact_id,
                conversation_id,
                name,
                email,
                phone,
                lead_score,
                status,
                assigned_user_id,
                metadata
            )
         VALUES
            (
                :bot_id,
                :contact_id,
                :conversation_id,
                :name,
                :email,
                :phone,
                :lead_score,
                :status,
                :assigned_user_id,
                :metadata
            )'
    );

    $stmt->execute([
        ':bot_id' => $botId,
        ':contact_id' => $contactId,
        ':conversation_id' => $conversationId,
        ':name' => $name !== '' ? $name : null,
        ':email' => $email !== '' ? $email : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':lead_score' => $leadScore,
        ':status' => $status,
        ':assigned_user_id' => $assignedUserId,
        ':metadata' => json_encode(
            $metadata,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        )
    ]);

    $leadId = (int)$pdo->lastInsertId();

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'message' => 'Lead created successfully.'
    ]);

} catch (Throwable $e) {

    error_log(
        'Lead creation error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Unable to create lead.'
    ]);
}
