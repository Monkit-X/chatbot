<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('dashboard.view');

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    // Enforce support tickets feature entitlement
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'support_tickets');

    if ($method === 'GET') {
        // Single ticket details
        if (!empty($_GET['ticket_id'])) {
            $ticketId = (int) $_GET['ticket_id'];

            // Tenant isolation: ensure ticket belongs to this customer organization (explicit columns exclude admin internal_notes)
            $tStmt = $pdo->prepare(
                'SELECT
                    t.id,
                    t.organization_id,
                    t.user_id,
                    t.ticket_number,
                    t.subject,
                    t.category,
                    t.priority,
                    t.status,
                    t.created_at,
                    t.updated_at,
                    u.name as customer_name,
                    u.email as customer_email
                 FROM support_tickets t
                 JOIN users u ON u.id = t.user_id
                 WHERE t.id = ? AND t.organization_id = ?
                 LIMIT 1'
            );
            $tStmt->execute([$ticketId, $organizationId]);
            $ticket = $tStmt->fetch(PDO::FETCH_ASSOC);

            if (!$ticket) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Support ticket not found']);
                exit;
            }

            // Fetch replies (strictly exclude is_internal = 1 admin internal notes)
            $rStmt = $pdo->prepare(
                'SELECT 
                    r.id,
                    r.ticket_id,
                    r.author_type,
                    r.author_id,
                    r.message,
                    r.created_at,
                    CASE 
                        WHEN r.author_type = "admin" THEN (SELECT name FROM admins WHERE id = r.author_id)
                        ELSE (SELECT name FROM users WHERE id = r.author_id)
                    END as author_name
                 FROM support_ticket_replies r
                 WHERE r.ticket_id = ? AND r.is_internal = 0
                 ORDER BY r.id ASC'
            );
            $rStmt->execute([$ticketId]);
            $replies = $rStmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'ticket' => $ticket,
                'replies' => $replies
            ]);
            exit;
        }

        // List customer tickets
        $status = trim((string) ($_GET['status'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));

        $query = '
            SELECT 
                t.id,
                t.organization_id,
                t.user_id,
                t.ticket_number,
                t.subject,
                t.category,
                t.priority,
                t.status,
                t.created_at,
                t.updated_at,
                u.name as user_name,
                (SELECT COUNT(*) FROM support_ticket_replies r WHERE r.ticket_id = t.id AND r.is_internal = 0) as reply_count
            FROM support_tickets t
            JOIN users u ON u.id = t.user_id
            WHERE t.organization_id = :org_id
        ';
        $params = ['org_id' => $organizationId];

        if ($status !== '' && in_array($status, ['open', 'in_progress', 'waiting_on_customer', 'resolved', 'closed'], true)) {
            $query .= ' AND t.status = :status';
            $params['status'] = $status;
        }

        if ($search !== '') {
            $query .= ' AND (t.ticket_number LIKE :search OR t.subject LIKE :search)';
            $params['search'] = "%{$search}%";
        }

        $query .= ' ORDER BY t.id DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'tickets' => $tickets
        ]);
        exit;
    }

    if ($method === 'POST') {
        if (!SaaSAuth::hasPermission('conversations.manage') && !SaaSAuth::hasPermission('settings.manage')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Permission denied. Support management rights required.']);
            exit;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = trim((string) ($input['action'] ?? 'create_ticket'));

        if ($action === 'create_ticket') {
            $subject = trim((string) ($input['subject'] ?? ''));
            $description = trim((string) ($input['description'] ?? $input['message'] ?? ''));
            $category = trim((string) ($input['category'] ?? 'general'));
            $priority = trim((string) ($input['priority'] ?? 'medium'));

            if ($subject === '' || $description === '') {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => 'Subject and detailed description are required'
                ]);
                exit;
            }

            if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
                $priority = 'medium';
            }

            // Generate unique ticket number
            $ticketNumber = 'TICK-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $tStmt = $pdo->prepare(
                'INSERT INTO support_tickets 
                    (organization_id, user_id, ticket_number, subject, category, priority, status)
                 VALUES 
                    (?, ?, ?, ?, ?, ?, "open")'
            );
            $tStmt->execute([
                $organizationId,
                $userId,
                $ticketNumber,
                $subject,
                $category,
                $priority
            ]);
            $ticketId = (int) $pdo->lastInsertId();

            // Insert initial message into replies
            $rStmt = $pdo->prepare(
                'INSERT INTO support_ticket_replies 
                    (ticket_id, author_type, author_id, message, is_internal)
                 VALUES 
                    (?, "user", ?, ?, 0)'
            );
            $rStmt->execute([$ticketId, $userId, $description]);

            \App\Services\WebhookService::dispatch('ticket.created', [
                'ticket_id' => $ticketId,
                'ticket_number' => $ticketNumber,
                'subject' => $subject,
                'category' => $category,
                'priority' => $priority,
                'user_id' => $userId,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z')
            ], $organizationId);

            echo json_encode([
                'success' => true,
                'ticket_id' => $ticketId,
                'ticket_number' => $ticketNumber,
                'message' => 'Support ticket created successfully'
            ]);
            exit;
        }

        if ($action === 'reply') {
            $ticketId = (int) ($input['ticket_id'] ?? 0);
            $message = trim((string) ($input['message'] ?? ''));

            if ($ticketId <= 0 || $message === '') {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => 'Valid ticket_id and message are required'
                ]);
                exit;
            }

            // Tenant security check: ticket must belong to this organization
            $vStmt = $pdo->prepare('SELECT id, status FROM support_tickets WHERE id = ? AND organization_id = ? LIMIT 1');
            $vStmt->execute([$ticketId, $organizationId]);
            $ticket = $vStmt->fetch(PDO::FETCH_ASSOC);

            if (!$ticket) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'error' => 'Ticket not found or access denied'
                ]);
                exit;
            }

            // Insert reply
            $rStmt = $pdo->prepare(
                'INSERT INTO support_ticket_replies 
                    (ticket_id, author_type, author_id, message, is_internal)
                 VALUES 
                    (?, "user", ?, ?, 0)'
            );
            $rStmt->execute([$ticketId, $userId, $message]);
            $replyId = (int) $pdo->lastInsertId();

            // When customer replies, set status back to open if it was waiting_on_customer or resolved
            $newStatus = ($ticket['status'] === 'waiting_on_customer' || $ticket['status'] === 'resolved') ? 'open' : $ticket['status'];
            $uStmt = $pdo->prepare('UPDATE support_tickets SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $uStmt->execute([$newStatus, $ticketId]);

            echo json_encode([
                'success' => true,
                'reply_id' => $replyId,
                'status' => $newStatus,
                'message' => 'Reply posted successfully'
            ]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);

} catch (Throwable $e) {
    error_log('Support API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to process support request.'
    ]);
}

