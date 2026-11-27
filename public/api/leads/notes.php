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
    $userId = SaaSAuth::userId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $pdo = Database::getConnection();

    if ($method === 'POST') {
        SaaSAuth::requireCsrfToken();
    }

    if ($method === 'GET') {
        SaaSAuth::requirePermission('leads.view');
        $leadId = filter_var($_GET['lead_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$leadId || $leadId < 1) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid lead_id is required']);
            exit;
        }

        // Verify lead exists in organization (joined via bots)
        $lStmt = $pdo->prepare(
            'SELECT l.id FROM leads l
             INNER JOIN bots b ON b.id = l.bot_id
             WHERE l.id = ? AND b.organization_id = ?
             LIMIT 1'
        );
        $lStmt->execute([$leadId, $organizationId]);
        if (!$lStmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Lead not found']);
            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT ln.id, ln.note, ln.created_at, u.name AS author_name, ln.author_user_id
             FROM lead_notes ln
             LEFT JOIN users u ON u.id = ln.author_user_id
             WHERE ln.lead_id = ? AND ln.organization_id = ?
             ORDER BY ln.created_at DESC'
        );
        $stmt->execute([$leadId, $organizationId]);
        $notes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'notes' => $notes
        ]);
        exit;
    }

    if ($method === 'POST') {
        SaaSAuth::requirePermission('leads.update');
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $leadId = filter_var($input['lead_id'] ?? null, FILTER_VALIDATE_INT);
        $note = trim((string) ($input['note'] ?? ''));

        if (!$leadId || $leadId < 1 || $note === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid lead_id and non-empty note are required']);
            exit;
        }

        // Verify lead exists in organization
        $lStmt = $pdo->prepare(
            'SELECT l.id FROM leads l
             INNER JOIN bots b ON b.id = l.bot_id
             WHERE l.id = ? AND b.organization_id = ?
             LIMIT 1'
        );
        $lStmt->execute([$leadId, $organizationId]);
        if (!$lStmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Lead not found']);
            exit;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO lead_notes (lead_id, organization_id, author_user_id, note)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$leadId, $organizationId, $userId, $note]);
        $noteId = (int) $pdo->lastInsertId();

        $uStmt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $authorName = (string) $uStmt->fetchColumn() ?: 'Team Member';

        echo json_encode([
            'success' => true,
            'note' => [
                'id' => $noteId,
                'lead_id' => $leadId,
                'note' => $note,
                'author_user_id' => $userId,
                'author_name' => $authorName,
                'created_at' => date('Y-m-d H:i:s')
            ]
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

