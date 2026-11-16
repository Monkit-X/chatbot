<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        // Single ticket view
        if (!empty($_GET['ticket_id'])) {
            $ticketId = (int) $_GET['ticket_id'];
            $stmt = $pdo->prepare('
                SELECT 
                    t.*,
                    o.name as organization_name,
                    u.name as user_name,
                    u.email as user_email,
                    a.name as assigned_admin_name
                FROM support_tickets t
                JOIN organizations o ON o.id = t.organization_id
                JOIN users u ON u.id = t.user_id
                LEFT JOIN admins a ON a.id = t.assigned_admin_id
                WHERE t.id = ?
                LIMIT 1
            ');
            $stmt->execute([$ticketId]);
            $ticket = $stmt->fetch();

            if (!$ticket) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Ticket not found']);
                exit;
            }

            // Replies
            $stmtReplies = $pdo->prepare('
                SELECT 
                    r.*,
                    CASE 
                        WHEN r.author_type = "admin" THEN (SELECT name FROM admins WHERE id = r.author_id)
                        ELSE (SELECT name FROM users WHERE id = r.author_id)
                    END as author_name
                FROM support_ticket_replies r
                WHERE r.ticket_id = ?
                ORDER BY r.id ASC
            ');
            $stmtReplies->execute([$ticketId]);
            $replies = $stmtReplies->fetchAll();

            $admins = $pdo->query('SELECT id, name, email FROM admins WHERE status = "active"')->fetchAll();

            echo json_encode([
                'success' => true,
                'ticket' => $ticket,
                'replies' => $replies,
                'admins' => $admins
            ]);
            exit;
        }

        // Tickets list
        $status = trim((string) ($_GET['status'] ?? ''));
        $priority = trim((string) ($_GET['priority'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));

        $query = '
            SELECT 
                t.*,
                o.name as organization_name,
                u.name as user_name,
                u.email as user_email,
                a.name as assigned_admin_name,
                (SELECT COUNT(*) FROM support_ticket_replies r WHERE r.ticket_id = t.id) as reply_count
            FROM support_tickets t
            JOIN organizations o ON o.id = t.organization_id
            JOIN users u ON u.id = t.user_id
            LEFT JOIN admins a ON a.id = t.assigned_admin_id
            WHERE 1=1
        ';
        $params = [];

        if ($status !== '' && in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
            $query .= ' AND t.status = ?';
            $params[] = $status;
        }

        if ($priority !== '' && in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
            $query .= ' AND t.priority = ?';
            $params[] = $priority;
        }

        if ($search !== '') {
            $query .= ' AND (t.ticket_number LIKE ? OR t.subject LIKE ? OR o.name LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $query .= ' ORDER BY CASE t.priority WHEN "urgent" THEN 1 WHEN "high" THEN 2 WHEN "medium" THEN 3 ELSE 4 END, t.id DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $tickets = $stmt->fetchAll();

        $admins = $pdo->query('SELECT id, name, email FROM admins WHERE status = "active"')->fetchAll();
        $orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY name ASC')->fetchAll();

        echo json_encode([
            'success' => true,
            'tickets' => $tickets,
            'admins' => $admins,
            'organizations' => $orgs
        ]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        // Enforce CSRF token verification for all mutating requests
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = (string) ($input['action'] ?? '');
        $ticketId = (int) ($input['ticket_id'] ?? 0);

        if ($action === 'create_ticket') {
            $orgId = (int) ($input['organization_id'] ?? 0);
            $userId = (int) ($input['user_id'] ?? 0);
            $subject = trim((string) ($input['subject'] ?? ''));
            $priority = (string) ($input['priority'] ?? 'medium');
            $category = (string) ($input['category'] ?? 'general');
            $message = trim((string) ($input['message'] ?? ''));

            if ($orgId <= 0 || $subject === '' || $message === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Organization, subject, and description are required']);
                exit;
            }

            if ($userId <= 0) {
                // Pick first user from organization
                $stmtPick = $pdo->prepare('SELECT user_id FROM organization_members WHERE organization_id = ? LIMIT 1');
                $stmtPick->execute([$orgId]);
                $userId = (int) $stmtPick->fetchColumn();
            }

            $ticketNum = 'TIK-' . strtoupper(bin2hex(random_bytes(3)));

            $pdo->beginTransaction();
            $stmt = $pdo->prepare('
                INSERT INTO support_tickets (organization_id, user_id, ticket_number, subject, category, priority, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, "open", NOW(), NOW())
            ');
            $stmt->execute([$orgId, $userId, $ticketNum, $subject, $category, $priority]);
            $newTicketId = (int) $pdo->lastInsertId();

            $stmtReply = $pdo->prepare('
                INSERT INTO support_ticket_replies (ticket_id, author_type, author_id, message, is_internal, created_at)
                VALUES (?, "admin", ?, ?, 0, NOW())
            ');
            $stmtReply->execute([$newTicketId, AdminAuth::adminId(), $message]);

            $pdo->commit();

            echo json_encode(['success' => true, 'message' => "Ticket {$ticketNum} opened", 'ticket_id' => $newTicketId]);
            exit;
        }

        if ($ticketId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid ticket ID is required']);
            exit;
        }

        if ($action === 'update_status') {
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['open', 'in_progress', 'resolved', 'closed'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $ticketId]);

            echo json_encode(['success' => true, 'message' => "Ticket status updated to {$newStatus}"]);
            exit;
        }

        if ($action === 'update_priority') {
            $newPriority = (string) ($input['priority'] ?? '');
            if (!in_array($newPriority, ['low', 'medium', 'high', 'urgent'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid priority']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE support_tickets SET priority = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newPriority, $ticketId]);

            echo json_encode(['success' => true, 'message' => "Priority changed to {$newPriority}"]);
            exit;
        }

        if ($action === 'assign') {
            $adminId = (int) ($input['admin_id'] ?? 0);
            $stmt = $pdo->prepare('UPDATE support_tickets SET assigned_admin_id = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$adminId > 0 ? $adminId : null, $ticketId]);

            echo json_encode(['success' => true, 'message' => 'Ticket assignment updated']);
            exit;
        }

        if ($action === 'update_internal_notes') {
            $notes = (string) ($input['internal_notes'] ?? '');
            $stmt = $pdo->prepare('UPDATE support_tickets SET internal_notes = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$notes, $ticketId]);

            echo json_encode(['success' => true, 'message' => 'Internal notes saved']);
            exit;
        }

        if ($action === 'reply') {
            $message = trim((string) ($input['message'] ?? ''));
            $isInternal = !empty($input['is_internal']) ? 1 : 0;

            if ($message === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Reply message cannot be empty']);
                exit;
            }

            $stmt = $pdo->prepare('
                INSERT INTO support_ticket_replies (ticket_id, author_type, author_id, message, is_internal, created_at)
                VALUES (?, "admin", ?, ?, ?, NOW())
            ');
            $stmt->execute([$ticketId, AdminAuth::adminId(), $message, $isInternal]);

            // Update ticket status to in_progress if open
            $pdo->prepare('UPDATE support_tickets SET status = "in_progress", updated_at = NOW() WHERE id = ? AND status = "open"')->execute([$ticketId]);

            echo json_encode(['success' => true, 'message' => 'Reply added successfully']);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Admin support error: ' . $e->getMessage());
    http_response_code(500);
    $isDev = in_array(getenv('APP_ENV'), ['local', 'testing'], true);
    echo json_encode([
        'success' => false,
        'error' => $isDev ? $e->getMessage() : 'An internal server error occurred'
    ]);
}

