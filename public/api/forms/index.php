<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'DELETE') {
        if (!SaaSAuth::hasPermission('leads.update') && !SaaSAuth::hasPermission('channels.manage') && !SaaSAuth::hasPermission('agents.update')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Permission denied']);
            exit;
        }

        $rawInput = file_get_contents('php://input');
        $input = json_decode((string) $rawInput, true);
        if (!is_array($input)) {
            $input = [];
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? ($_GET['csrf_token'] ?? null)));

        $reqBotId = filter_var($input['bot_id'] ?? ($_GET['bot_id'] ?? null), FILTER_VALIDATE_INT);
        $reqFormId = filter_var($input['form_id'] ?? ($_GET['form_id'] ?? null), FILTER_VALIDATE_INT);
        if ((!$reqBotId || $reqBotId < 1) && (!$reqFormId || $reqFormId < 1)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id or form_id is required']);
            exit;
        }

        if ($reqFormId && $reqFormId > 0) {
            $fStmt = $pdo->prepare('SELECT id, bot_id FROM lead_forms WHERE id = ? AND organization_id = ? LIMIT 1');
            $fStmt->execute([$reqFormId, $organizationId]);
        } else {
            SaaSAuth::requireBotAccess((int) $reqBotId);
            $fStmt = $pdo->prepare('SELECT id, bot_id FROM lead_forms WHERE bot_id = ? AND organization_id = ? LIMIT 1');
            $fStmt->execute([(int) $reqBotId, $organizationId]);
        }
        $existingForm = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$existingForm) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Lead capture form not found']);
            exit;
        }
        SaaSAuth::requireBotAccess((int) $existingForm['bot_id']);

        $pdo->prepare('DELETE FROM lead_forms WHERE id = ? AND organization_id = ?')
            ->execute([(int) $existingForm['id'], $organizationId]);

        echo json_encode([
            'success' => true,
            'deleted' => true,
            'form_id' => (int) $existingForm['id'],
            'bot_id' => (int) $existingForm['bot_id'],
            'message' => 'Lead capture form deleted successfully.'
        ]);
        exit;
    }

    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    if (!SaaSAuth::hasPermission('leads.view') && !SaaSAuth::hasPermission('channels.view') && !SaaSAuth::hasPermission('agents.view')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }

    if (array_key_exists('bot_id', $_GET) && trim((string) $_GET['bot_id']) !== '') {
        $botId = filter_var($_GET['bot_id'], FILTER_VALIDATE_INT);
        if (!$botId || $botId < 1) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
            exit;
        }
    } else {
        // Fallback to first active bot of organization when omitted
        $bStmt = $pdo->prepare('SELECT id FROM bots WHERE organization_id = ? AND status = "active" ORDER BY id ASC LIMIT 1');
        $bStmt->execute([$organizationId]);
        $botId = (int) $bStmt->fetchColumn();
    }

    if (!$botId) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'No active chatbot found for organization']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    // Fetch form
    $stmt = $pdo->prepare(
        'SELECT id, organization_id, bot_id, title, description, submit_button_text, success_message, fields, version, status, updated_at
         FROM lead_forms
         WHERE bot_id = ? AND organization_id = ?
         LIMIT 1'
    );
    $stmt->execute([$botId, $organizationId]);
    $form = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$form) {
        // Return default form configuration
        $defaultFields = [
            [
                'id' => 'field_name',
                'name' => 'name',
                'label' => 'Full Name',
                'type' => 'text',
                'required' => true,
                'placeholder' => 'Jane Doe',
                'options' => [],
                'sort_order' => 1
            ],
            [
                'id' => 'field_email',
                'name' => 'email',
                'label' => 'Email Address',
                'type' => 'email',
                'required' => true,
                'placeholder' => 'jane@example.com',
                'options' => [],
                'sort_order' => 2
            ],
            [
                'id' => 'field_phone',
                'name' => 'phone',
                'label' => 'Phone Number',
                'type' => 'phone',
                'required' => false,
                'placeholder' => '+1 (555) 000-0000',
                'options' => [],
                'sort_order' => 3
            ],
            [
                'id' => 'field_interest',
                'name' => 'interest',
                'label' => 'Service Interested In',
                'type' => 'dropdown',
                'required' => false,
                'placeholder' => 'Select an option',
                'options' => ['General Inquiry', 'Product Demo', 'Custom Integration', 'Enterprise Support'],
                'sort_order' => 4
            ],
            [
                'id' => 'field_consent',
                'name' => 'consent',
                'label' => 'I agree to be contacted regarding my inquiry',
                'type' => 'consent',
                'required' => true,
                'placeholder' => '',
                'options' => [],
                'sort_order' => 5
            ]
        ];

        $form = [
            'id' => null,
            'exists' => false,
            'bot_id' => $botId,
            'title' => 'Get in Touch',
            'description' => 'Leave your details and an AI specialist will connect with you.',
            'submit_button_text' => 'Request Information',
            'success_message' => 'Thank you! Your inquiry has been received and a specialist will contact you shortly.',
            'fields' => $defaultFields,
            'version' => 1,
            'status' => 'draft'
        ];
    } else {
        $form['id'] = (int) $form['id'];
        $form['exists'] = true;
        $form['bot_id'] = (int) $form['bot_id'];
        $form['version'] = (int) $form['version'];
        $form['fields'] = is_string($form['fields']) ? (json_decode($form['fields'], true) ?: []) : $form['fields'];
    }

    echo json_encode([
        'success' => true,
        'form' => $form
    ]);

} catch (Throwable $e) {
    error_log('Forms index error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load lead capture form.']);
}

