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
    if (!SaaSAuth::hasPermission('leads.view') && !SaaSAuth::hasPermission('channels.view') && !SaaSAuth::hasPermission('agents.view')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $formId = filter_var($_GET['form_id'] ?? null, FILTER_VALIDATE_INT);
    $botId = filter_var($_GET['bot_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$formId && !$botId) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'form_id or bot_id is required']);
        exit;
    }

    if ($botId && $botId > 0) {
        SaaSAuth::requireBotAccess((int) $botId);
    }

    if ($formId) {
        $fStmt = $pdo->prepare('SELECT id, bot_id, title, version, status FROM lead_forms WHERE id = ? AND organization_id = ? LIMIT 1');
        $fStmt->execute([$formId, $organizationId]);
    } else {
        $fStmt = $pdo->prepare('SELECT id, bot_id, title, version, status FROM lead_forms WHERE bot_id = ? AND organization_id = ? LIMIT 1');
        $fStmt->execute([$botId, $organizationId]);
    }

    $form = $fStmt->fetch(PDO::FETCH_ASSOC);
    if (!$form) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Form not found']);
        exit;
    }

    SaaSAuth::requireBotAccess((int) $form['bot_id']);

    $actualFormId = (int) $form['id'];

    $vStmt = $pdo->prepare(
        'SELECT id, form_id, version, fields_schema, submit_button_text, success_message, created_at
         FROM lead_form_versions
         WHERE form_id = ?
         ORDER BY version DESC'
    );
    $vStmt->execute([$actualFormId]);
    $versions = $vStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($versions as &$v) {
        $v['id'] = (int) $v['id'];
        $v['form_id'] = (int) $v['form_id'];
        $v['version'] = (int) $v['version'];
        $v['fields_schema'] = is_string($v['fields_schema']) ? (json_decode($v['fields_schema'], true) ?: []) : $v['fields_schema'];
    }
    unset($v);

    echo json_encode([
        'success' => true,
        'form' => [
            'id' => $actualFormId,
            'title' => $form['title'],
            'current_version' => (int) $form['version'],
            'status' => $form['status']
        ],
        'versions' => $versions
    ]);

} catch (Throwable $e) {
    error_log('Form versions error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load form version history.']);
}

