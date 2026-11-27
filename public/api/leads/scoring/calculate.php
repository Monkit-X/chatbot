<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\LeadQualificationService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.update');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'lead_crm');

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId = isset($input['lead_id']) ? (int)$input['lead_id'] : 0;
    $leadData = $input['lead_data'] ?? $input['lead'] ?? [];

    if ($leadId > 0) {
        $stmt = $db->prepare('
            SELECT l.*, b.organization_id
            FROM leads l
            INNER JOIN bots b ON b.id = l.bot_id
            WHERE l.id = ? AND b.organization_id = ?
            LIMIT 1
        ');
        $stmt->execute([$leadId, $organizationId]);
        $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fetched) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Lead not found or access denied']);
            exit;
        }
        $leadData = array_merge($fetched, $leadData);
    }

    $result = LeadQualificationService::calculateScore($db, $organizationId, $leadData);

    // If real lead, update lead record
    if ($leadId > 0) {
        $upd = $db->prepare('
            UPDATE leads
            SET lead_score = ?,
                status = IF(status = "NEW" AND ? = 1, "QUALIFIED", status)
            WHERE id = ?
        ');
        $upd->execute([$result['score'], $result['is_qualified'] ? 1 : 0, $leadId]);

        // If qualified, trigger automation event
        if ($result['is_qualified']) {
            AutomationEngine::handleEvent('lead.qualified', [
                'lead_id' => $leadId,
                'score' => $result['score'],
                'status' => 'QUALIFIED'
            ], $organizationId);
        }
    }

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId > 0 ? $leadId : null,
        'score' => $result['score'],
        'status' => $result['status'],
        'is_qualified' => $result['is_qualified'],
        'breakdown' => $result['breakdown']
    ]);
} catch (Throwable $e) {
    error_log('Lead score calculation error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to calculate lead score.'
    ]);
}