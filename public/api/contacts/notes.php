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
        $contactId = filter_var($_GET['contact_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$contactId || $contactId < 1) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid contact_id is required']);
            exit;
        }

        // Verify contact exists in organization
        $cStmt = $pdo->prepare('SELECT id FROM contacts WHERE id = ? AND organization_id = ? LIMIT 1');
        $cStmt->execute([$contactId, $organizationId]);
        if (!$cStmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Contact not found']);
            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT cn.id, cn.note, cn.created_at, u.name AS author_name, cn.author_user_id
             FROM contact_notes cn
             LEFT JOIN users u ON u.id = cn.author_user_id
             WHERE cn.contact_id = ? AND cn.organization_id = ?
             ORDER BY cn.created_at DESC'
        );
        $stmt->execute([$contactId, $organizationId]);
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

        $contactId = filter_var($input['contact_id'] ?? null, FILTER_VALIDATE_INT);
        $note = trim((string) ($input['note'] ?? ''));

        if (!$contactId || $contactId < 1 || $note === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid contact_id and non-empty note are required']);
            exit;
        }

        // Verify contact exists in organization
        $cStmt = $pdo->prepare('SELECT id FROM contacts WHERE id = ? AND organization_id = ? LIMIT 1');
        $cStmt->execute([$contactId, $organizationId]);
        if (!$cStmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Contact not found']);
            exit;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO contact_notes (contact_id, organization_id, author_user_id, note)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$contactId, $organizationId, $userId, $note]);
        $noteId = (int) $pdo->lastInsertId();

        // Get author name
        $uStmt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $authorName = (string) $uStmt->fetchColumn() ?: 'Team Member';

        echo json_encode([
            'success' => true,
            'note' => [
                'id' => $noteId,
                'contact_id' => $contactId,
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

