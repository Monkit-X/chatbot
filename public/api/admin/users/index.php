<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

// Helper for relative time
function formatTimeAgo(?string $datetime): string {
    if (!$datetime) return 'Never';
    $time = strtotime($datetime);
    if (!$time) return 'Never';
    $diff = time() - $time;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return (int) ($diff / 60) . ' min ago';
    if ($diff < 86400) {
        $hrs = (int) ($diff / 3600);
        return $hrs === 1 ? '1 hour ago' : "{$hrs} hours ago";
    }
    $days = (int) ($diff / 86400);
    if ($days === 1) return '1 day ago';
    if ($days < 30) return "{$days} days ago";
    return date('M j, Y', $time);
}

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $orgId = (int) ($_GET['organization_id'] ?? 0);
        $roleId = (int) ($_GET['role_id'] ?? 0);
        $status = trim((string) ($_GET['status'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));
        $sortBy = trim((string) ($_GET['sort_by'] ?? 'last_login_desc'));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 10)));
        $offset = ($page - 1) * $perPage;

        $where = ' WHERE 1=1 ';
        $params = [];

        if ($orgId > 0) {
            $where .= ' AND om.organization_id = ?';
            $params[] = $orgId;
        }

        if ($roleId > 0) {
            $where .= ' AND om.role_id = ?';
            $params[] = $roleId;
        }

        if ($status !== '' && in_array($status, ['active', 'inactive', 'invited', 'suspended'], true)) {
            $where .= ' AND u.status = ?';
            $params[] = $status;
        }

        if ($search !== '') {
            $where .= ' AND (u.name LIKE ? OR u.email LIKE ? OR o.name LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        // Count total for pagination
        $countQuery = "
            SELECT COUNT(DISTINCT u.id) as total
            FROM users u
            LEFT JOIN organization_members om ON om.user_id = u.id
            LEFT JOIN organizations o ON o.id = om.organization_id
            LEFT JOIN roles r ON r.id = om.role_id
            {$where}
        ";
        $stmtCount = $pdo->prepare($countQuery);
        $stmtCount->execute($params);
        $totalRecords = (int) ($stmtCount->fetchColumn() ?: 0);

        // Sort mapping
        $orderBy = match ($sortBy) {
            'last_login_asc' => 'u.last_login_at ASC, u.id ASC',
            'created_desc' => 'u.id DESC',
            'created_asc' => 'u.id ASC',
            'name_asc' => 'u.name ASC',
            'name_desc' => 'u.name DESC',
            default => 'u.last_login_at IS NULL, u.last_login_at DESC, u.id DESC' // last_login_desc
        };

        $query = "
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
            {$where}
            ORDER BY {$orderBy}
            LIMIT {$perPage} OFFSET {$offset}
        ";

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $users = $stmt->fetchAll();

        foreach ($users as &$u) {
            $u['last_login_human'] = formatTimeAgo($u['last_login_at']);
            $initial = mb_strtoupper(mb_substr(trim((string) $u['name']), 0, 1));
            $u['avatar_initial'] = $initial !== '' ? $initial : 'U';
            $u['avatar_hue'] = abs(crc32((string) $u['email'])) % 360;
            if (empty($u['role_name'])) {
                $u['role_name'] = 'Member';
            }
        }

        // Roles and organizations list for filters and modals
        $roles = $pdo->query('SELECT id, name FROM roles ORDER BY id ASC')->fetchAll();
        $orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY name ASC')->fetchAll();

        echo json_encode([
            'success' => true,
            'users' => $users,
            'roles' => $roles,
            'organizations' => $orgs,
            'pagination' => [
                'total' => $totalRecords,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => max(1, (int) ceil($totalRecords / $perPage))
            ]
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
        $userId = (int) ($input['user_id'] ?? 0);

        // Action 1: Create Platform User (Super Admin only)
        if ($action === 'create') {
            AdminAuth::requireSuperAdmin();
            $name = trim((string) ($input['name'] ?? ''));
            $email = trim(strtolower((string) ($input['email'] ?? '')));
            $password = (string) ($input['password'] ?? '');
            $orgId = (int) ($input['organization_id'] ?? 0);
            $roleId = (int) ($input['role_id'] ?? 4); // Default to Agent

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8 || $orgId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid name, email, password (min 8 chars), and organization are required']);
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

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, "admin_user_create", "user", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                $newUserId,
                $newUserId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'email' => $email, 'role_id' => $roleId]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();

            echo json_encode(['success' => true, 'message' => 'User created successfully', 'user_id' => $newUserId]);
            exit;
        }

        if ($userId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid user ID is required']);
            exit;
        }

        // Action 2: Update User Name & Email (Super Admin only)
        if ($action === 'update_user') {
            AdminAuth::requireSuperAdmin();
            $name = trim((string) ($input['name'] ?? ''));
            $email = trim(strtolower((string) ($input['email'] ?? '')));

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid name and email address are required']);
                exit;
            }

            $stmtCheck = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1');
            $stmtCheck->execute([$email, $userId]);
            if ($stmtCheck->fetch()) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'This email is already in use by another user']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE users SET name = ?, email = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$name, $email, $userId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, ?, "admin_user_update", "user", ?, ?, ?, NOW())')
                ->execute([$userId, $userId, json_encode(['admin_id' => AdminAuth::adminId(), 'email' => $email]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => 'User profile updated successfully']);
            exit;
        }

        // Action 3: Update Status (Active / Inactive / Suspended) (Super Admin only)
        if ($action === 'update_status') {
            AdminAuth::requireSuperAdmin();
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'inactive', 'suspended'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('
                UPDATE users
                SET status = ?,
                    session_version = CASE WHEN ? <> "active" THEN session_version + 1 ELSE session_version END,
                    updated_at = NOW()
                WHERE id = ?
            ');
            $stmt->execute([$newStatus, $newStatus, $userId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, ?, "admin_user_status_update", "user", ?, ?, ?, NOW())')
                ->execute([$userId, $userId, json_encode(['admin_id' => AdminAuth::adminId(), 'status' => $newStatus]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => "User status updated to {$newStatus}"]);
            exit;
        }

        // Action 4: Change Role (Super Admin only)
        if ($action === 'change_role') {
            AdminAuth::requireSuperAdmin();
            $roleId = (int) ($input['role_id'] ?? 0);
            $orgId = (int) ($input['organization_id'] ?? 0);
            if ($roleId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid role ID is required']);
                exit;
            }

            if ($orgId > 0) {
                $stmt = $pdo->prepare('UPDATE organization_members SET role_id = ?, updated_at = NOW() WHERE user_id = ? AND organization_id = ?');
                $stmt->execute([$roleId, $userId, $orgId]);
            } else {
                $stmt = $pdo->prepare('UPDATE organization_members SET role_id = ?, updated_at = NOW() WHERE user_id = ?');
                $stmt->execute([$roleId, $userId]);
            }

            echo json_encode(['success' => true, 'message' => 'User role updated successfully']);
            exit;
        }

        // Action 5: Reset Password (Super Admin only)
        if ($action === 'reset_password') {
            AdminAuth::requireSuperAdmin();
            $newPassword = (string) ($input['password'] ?? '');
            if (strlen($newPassword) < 8) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Password must be at least 8 characters']);
                exit;
            }

            $hash = password_hash($newPassword, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$hash, $userId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, ?, "admin_user_reset_password", "user", ?, ?, ?, NOW())')
                ->execute([$userId, $userId, json_encode(['admin_id' => AdminAuth::adminId()]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => 'Password reset successfully']);
            exit;
        }

        // Action 6: Resend Invitation (Super Admin only)
        if ($action === 'resend_invitation') {
            AdminAuth::requireSuperAdmin();
            $stmt = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
            if (!$user) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'User not found']);
                exit;
            }

            $inviteToken = bin2hex(random_bytes(16));
            $appUrl = getenv('APP_URL') ?: 'http://localhost:8080';
            $inviteUrl = rtrim($appUrl, '/') . "/login/?invited=1&token={$inviteToken}";

            echo json_encode([
                'success' => true,
                'message' => "Invitation generated for {$user['email']}",
                'invite_link' => $inviteUrl
            ]);
            exit;
        }

        // Action 7: Change Tenant (Super Admin only)
        if ($action === 'change_tenant') {
            AdminAuth::requireSuperAdmin();
            $targetOrgId = (int) ($input['organization_id'] ?? 0);
            if ($targetOrgId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Target organization ID is required']);
                exit;
            }

            $stmtCheck = $pdo->prepare('SELECT id FROM organization_members WHERE user_id = ? LIMIT 1');
            $stmtCheck->execute([$userId]);
            if ($stmtCheck->fetch()) {
                $stmt = $pdo->prepare('UPDATE organization_members SET organization_id = ?, updated_at = NOW() WHERE user_id = ?');
                $stmt->execute([$targetOrgId, $userId]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (?, ?, 4, NOW(), NOW())');
                $stmt->execute([$targetOrgId, $userId]);
            }

            echo json_encode(['success' => true, 'message' => 'User tenant reassigned successfully']);
            exit;
        }

        // Action 8: View Login History
        if ($action === 'get_login_history') {
            $stmtHist = $pdo->prepare('
                SELECT id, action, ip_address, created_at, metadata 
                FROM audit_logs 
                WHERE user_id = ? 
                ORDER BY id DESC 
                LIMIT 10
            ');
            $stmtHist->execute([$userId]);
            $logs = $stmtHist->fetchAll();

            echo json_encode(['success' => true, 'history' => $logs]);
            exit;
        }

        // Action 9: Revoke Sessions / Force Logout (Super Admin only)
        if ($action === 'revoke_sessions' || $action === 'force_logout') {
            AdminAuth::requireSuperAdmin();
            $stmt = $pdo->prepare('UPDATE users SET session_version = session_version + 1, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$userId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, ?, "admin_user_revoke_sessions", "user", ?, ?, ?, NOW())')
                ->execute([$userId, $userId, json_encode(['admin_id' => AdminAuth::adminId()]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => 'User active sessions revoked']);
            exit;
        }

        // Action 10: Permanent Delete User (Super Admin only)
        if ($action === 'delete' || $action === 'delete_user') {
            AdminAuth::requireSuperAdmin();
            $stmtUser = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? LIMIT 1');
            $stmtUser->execute([$userId]);
            $targetUser = $stmtUser->fetch();
            if (!$targetUser) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'User not found']);
                exit;
            }

            // Protect primary admin user account
            if ($userId === 1) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'The primary administrator account is protected and cannot be deleted']);
                exit;
            }

            // Protect users matching super admin console staff emails
            $stmtAdminCheck = $pdo->prepare('SELECT id FROM admins WHERE LOWER(email) = LOWER(?) LIMIT 1');
            $stmtAdminCheck->execute([$targetUser['email']]);
            if ($stmtAdminCheck->fetch()) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Super admin staff accounts cannot be deleted from platform user management']);
                exit;
            }

            $pdo->beginTransaction();

            // Record audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_user_permanent_delete", "user", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $userId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'deleted_user_id' => $userId,
                    'deleted_user_name' => $targetUser['name'],
                    'deleted_user_email' => $targetUser['email']
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            // Permanent cascade deletion via foreign keys
            $stmtDel = $pdo->prepare('DELETE FROM users WHERE id = ?');
            $stmtDel->execute([$userId]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "User '{$targetUser['name']}' permanently deleted"
            ]);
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
    error_log('Admin users error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An internal server error occurred'
    ]);
}
