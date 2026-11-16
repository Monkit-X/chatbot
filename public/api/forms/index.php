<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $botId = filter_var($_GET['bot_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$botId || $botId < 1) {
        // Fallback to first active bot of organization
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
        $form['bot_id'] = (int) $form['bot_id'];
        $form['version'] = (int) $form['version'];
        $form['fields'] = is_string($form['fields']) ? (json_decode($form['fields'], true) ?: []) : $form['fields'];
    }

    echo json_encode([
        'success' => true,
        'form' => $form
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

