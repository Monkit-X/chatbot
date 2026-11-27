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
        $stmt = $pdo->query('
            SELECT id, name, email, role, status, created_at, updated_at 
            FROM admins 
            ORDER BY CASE role WHEN "super_admin" THEN 1 ELSE 2 END, id ASC
        ');
        $admins = $stmt->fetchAll();

        echo json_encode([
            'success' => true,
            'current_admin' => [
                'id' => AdminAuth::adminId(),
                'name' => AdminAuth::adminName(),
                'email' => AdminAuth::adminEmail(),
                'role' => AdminAuth::adminRole(),
                'is_super_admin' => AdminAuth::isSuperAdmin()
            ],
            'admins' => $admins
        ]);
        exit;
    }

    if ($method === 'POST') {
        // Enforce strict Super Admin restriction
        // Sub-admins CANNOT invite or remove any other administrator
        AdminAuth::requireSuperAdmin();

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = (string) ($input['action'] ?? '');

        if ($action === 'invite_sub_admin') {
            $name = trim((string) ($input['name'] ?? ''));
            $email = trim(strtolower((string) ($input['email'] ?? '')));
            $password = (string) ($input['password'] ?? '');
            $role = (string) ($input['role'] ?? 'sub_admin');

            if (!in_array($role, ['sub_admin', 'super_admin'], true)) {
                $role = 'sub_admin';
            }

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid name, work email, and password (min 8 chars) are required']);
                exit;
            }

            // Check if admin already exists
            $stmtCheck = $pdo->prepare('SELECT id FROM admins WHERE email = ? LIMIT 1');
            $stmtCheck->execute([$email]);
            if ($stmtCheck->fetch()) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'An administrator with this email already exists']);
                exit;
            }

            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmtInsert = $pdo->prepare('
                INSERT INTO admins (name, email, role, password_hash, status, created_at, updated_at) 
                VALUES (?, ?, ?, ?, "active", NOW(), NOW())
            ');
            $stmtInsert->execute([$name, $email, $role, $hash]);
            $newAdminId = (int) $pdo->lastInsertId();

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_invite_sub_admin", "admin", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $newAdminId,
                json_encode([
                    'super_admin_id' => AdminAuth::adminId(),
                    'invited_email' => $email,
                    'invited_role' => $role
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Administrator {$name} invited as {$role}",
                'admin_id' => $newAdminId
            ]);
            exit;
        }

        if ($action === 'remove_admin') {
            $targetId = (int) ($input['admin_id'] ?? 0);

            if ($targetId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid admin ID is required']);
                exit;
            }

            // Cannot remove self
            if ($targetId === AdminAuth::adminId()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'You cannot remove your own administrator account']);
                exit;
            }

            $stmtCheck = $pdo->prepare('SELECT id, name, email, role FROM admins WHERE id = ? LIMIT 1');
            $stmtCheck->execute([$targetId]);
            $target = $stmtCheck->fetch();

            if (!$target) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Administrator not found']);
                exit;
            }

            // Delete admin
            $stmtDel = $pdo->prepare('DELETE FROM admins WHERE id = ?');
            $stmtDel->execute([$targetId]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_remove_sub_admin", "admin", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $targetId,
                json_encode([
                    'super_admin_id' => AdminAuth::adminId(),
                    'removed_email' => $target['email']
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode(['success' => true, 'message' => "Administrator {$target['name']} removed successfully"]);
            exit;
        }

        if ($action === 'toggle_status') {
            $targetId = (int) ($input['admin_id'] ?? 0);
            $newStatus = (string) ($input['status'] ?? '');

            if ($targetId <= 0 || !in_array($newStatus, ['active', 'inactive'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid admin ID and status (active/inactive) required']);
                exit;
            }

            if ($targetId === AdminAuth::adminId()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'You cannot deactivate your own administrator account']);
                exit;
            }

            $stmt = $pdo->prepare('
                UPDATE admins
                SET status = ?,
                    session_version = CASE WHEN ? <> "active" THEN session_version + 1 ELSE session_version END,
                    updated_at = NOW()
                WHERE id = ?
            ');
            $stmt->execute([$newStatus, $newStatus, $targetId]);

            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_toggle_status", "admin", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $targetId,
                json_encode(['super_admin_id' => AdminAuth::adminId(), 'status' => $newStatus]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode(['success' => true, 'message' => "Administrator status set to {$newStatus}"]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    error_log('Admin team error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process team management request.']);
}

