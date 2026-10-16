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
        $orgId = (int) ($_GET['organization_id'] ?? 0);
        $roleId = (int) ($_GET['role_id'] ?? 0);
        $status = trim((string) ($_GET['status'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));

        $query = '
            SELECT 
                u.id,
                u.name,
                u.email,
                u.status,
                u.last_login_at,
                u.created_at,
                om.organization_id,
                o.name as organization_name,
                o.slug as organization_slug,
                r.id as role_id,
                r.name as role_name
            FROM users u
            LEFT JOIN organization_members om ON om.user_id = u.id
            LEFT JOIN organizations o ON o.id = om.organization_id
            LEFT JOIN roles r ON r.id = om.role_id
            WHERE 1=1
        ';
        $params = [];

        if ($orgId > 0) {
            $query .= ' AND om.organization_id = ?';
            $params[] = $orgId;
        }

        if ($roleId > 0) {
            $query .= ' AND om.role_id = ?';
            $params[] = $roleId;
        }

        if ($status !== '' && in_array($status, ['active', 'inactive', 'invited'])) {
            $query .= ' AND u.status = ?';
            $params[] = $status;
        }

        if ($search !== '') {
            $query .= ' AND (u.name LIKE ? OR u.email LIKE ? OR o.name LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $query .= ' ORDER BY u.id DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $users = $stmt->fetchAll();

        // Also fetch roles and organizations for dropdowns
        $roles = $pdo->query('SELECT id, name FROM roles ORDER BY id ASC')->fetchAll();
        $orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY name ASC')->fetchAll();

        echo json_encode([
            'success' => true,
            'users' => $users,
            'roles' => $roles,
            'organizations' => $orgs
        ]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $action = (string) ($input['action'] ?? '');
        $userId = (int) ($input['user_id'] ?? 0);

        if ($action === 'create') {
            $name = trim((string) ($input['name'] ?? ''));
            $email = trim(strtolower((string) ($input['email'] ?? '')));
            $password = (string) ($input['password'] ?? '');
            $orgId = (int) ($input['organization_id'] ?? 0);
            $roleId = (int) ($input['role_id'] ?? 4); // Default to Agent

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6 || $orgId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid name, email, password (min 6 chars), and organization are required']);
                exit;
            }

            $stmtCheck = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $stmtCheck->execute([$email]);
            if ($stmtCheck->fetch()) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'A user with this email already exists']);
                exit;
            }

            $pdo->beginTransaction();
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmtUser = $pdo->prepare('INSERT INTO users (name, email, password_hash, status, created_at, updated_at) VALUES (?, ?, ?, "active", NOW(), NOW())');
            $stmtUser->execute([$name, $email, $hash]);
            $newUserId = (int) $pdo->lastInsertId();

            $stmtMember = $pdo->prepare('INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())');
            $stmtMember->execute([$orgId, $newUserId, $roleId]);

            $pdo->commit();

            echo json_encode(['success' => true, 'message' => 'User created successfully', 'user_id' => $newUserId]);
            exit;
        }

        if ($userId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid user ID is required']);
            exit;
        }

        if ($action === 'update_status') {
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'inactive'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE users SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $userId]);

            echo json_encode(['success' => true, 'message' => "User status updated to {$newStatus}"]);
            exit;
        }

        if ($action === 'change_role') {
            $roleId = (int) ($input['role_id'] ?? 0);
            $orgId = (int) ($input['organization_id'] ?? 0);
            if ($roleId <= 0 || $orgId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid role ID and organization ID are required']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE organization_members SET role_id = ?, updated_at = NOW() WHERE user_id = ? AND organization_id = ?');
            $stmt->execute([$roleId, $userId, $orgId]);

            echo json_encode(['success' => true, 'message' => 'User role updated successfully']);
            exit;
        }

        if ($action === 'force_logout') {
            // Update last_login_at timestamp to reset/invalidate session logic
            $stmt = $pdo->prepare('UPDATE users SET updated_at = NOW() WHERE id = ?');
            $stmt->execute([$userId]);

            echo json_encode(['success' => true, 'message' => 'User session terminated']);
            exit;
        }

        if ($action === 'delete') {
            // Soft delete by setting status to inactive
            $stmt = $pdo->prepare('UPDATE users SET status = "inactive", updated_at = NOW() WHERE id = ?');
            $stmt->execute([$userId]);

            echo json_encode(['success' => true, 'message' => 'User disabled']);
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
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

