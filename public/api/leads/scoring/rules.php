<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'lead_crm');

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        SaaSAuth::requirePermission('leads.view');
        $stmt = $db->prepare('SELECT * FROM lead_scoring_rules WHERE organization_id = ? ORDER BY id ASC');
        $stmt->execute([$organizationId]);
        $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'rules' => $rules
        ]);
        exit;
    }

    if ($method === 'POST') {
        SaaSAuth::requirePermission('leads.update');
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $id = isset($input['id']) ? (int)$input['id'] : 0;
        $name = trim((string)($input['name'] ?? $input['rule_name'] ?? ''));
        $field = trim((string)($input['condition_field'] ?? $input['criteria_key'] ?? $input['field'] ?? ''));
        $operator = trim((string)($input['operator'] ?? 'equals'));
        $value = trim((string)($input['condition_value'] ?? $input['criteria_value'] ?? $input['value'] ?? ''));
        $delta = (int)($input['score_delta'] ?? 10);
        $isActive = isset($input['is_active']) ? ((bool)$input['is_active'] ? 1 : 0) : 1;

        if ($name === '' || $field === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Rule name and condition field are required']);
            exit;
        }

        if ($id > 0) {
            $stmt = $db->prepare('
                UPDATE lead_scoring_rules
                SET name = ?, condition_field = ?, operator = ?, condition_value = ?, score_delta = ?, is_active = ?, updated_at = NOW()
                WHERE id = ? AND organization_id = ?
            ');
            $stmt->execute([$name, $field, $operator, $value, $delta, $isActive, $id, $organizationId]);
            $ruleId = $id;
        } else {
            $stmt = $db->prepare('
                INSERT INTO lead_scoring_rules (organization_id, name, condition_field, operator, condition_value, score_delta, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([$organizationId, $name, $field, $operator, $value, $delta, $isActive]);
            $ruleId = (int)$db->lastInsertId();
        }

        echo json_encode([
            'success' => true,
            'rule_id' => $ruleId,
            'message' => 'Scoring rule saved successfully'
        ]);
        exit;
    }

    if ($method === 'DELETE') {
        SaaSAuth::requirePermission('leads.delete');
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid id is required']);
            exit;
        }

        $stmt = $db->prepare('DELETE FROM lead_scoring_rules WHERE id = ? AND organization_id = ?');
        $stmt->execute([$id, $organizationId]);

        echo json_encode(['success' => true, 'message' => 'Rule deleted']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to handle lead scoring rules: ' . $e->getMessage()
    ]);
}