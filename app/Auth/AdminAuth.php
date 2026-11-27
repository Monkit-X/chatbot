<?php

namespace App\Auth;

class AdminAuth
{
    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (empty($_COOKIE['monkitx_admin_session']) && !empty($_COOKIE['PHPSESSID'])) {
                session_name('PHPSESSID');
            } else {
                session_name('monkitx_admin_session');
            }

            $isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ||
                        (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => $isSecure
            ]);
            session_start();
        }
    }

    private static ?int $verifiedAdminId = null;
    private static ?int $verifiedAdminVersion = null;
    private static ?string $verifiedAdminRole = null;

    public static function login(int $id, string $name, string $email, string $role = 'sub_admin', int $sessionVersion = 1): void
    {
        self::startSession();
        session_regenerate_id(true);

        try {
            $pdo = \App\Database\Database::getConnection();
            $stmt = $pdo->prepare('SELECT session_version FROM admins WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $dbVer = $stmt->fetchColumn();
            if ($dbVer !== false) {
                $sessionVersion = max(1, (int) $dbVer);
            }
            $pdo->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = ?')->execute([$id]);
        } catch (\Throwable) {
            // Keep login resilient if last_login_at is unavailable
        }

        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_id'] = $id;
        $_SESSION['admin_name'] = $name;
        $_SESSION['admin_email'] = $email;
        $_SESSION['admin_role'] = $role;
        $_SESSION['admin_session_version'] = $sessionVersion;
        $_SESSION['admin_last_activity'] = time();

        self::$verifiedAdminId = $id;
        self::$verifiedAdminVersion = $sessionVersion;
        self::$verifiedAdminRole = $role;
    }

    public static function clearSessionValidationCache(): void
    {
        self::$verifiedAdminId = null;
        self::$verifiedAdminVersion = null;
        self::$verifiedAdminRole = null;
    }

    public static function refreshSessionVersion(int $newVersion): void
    {
        self::startSession();
        $_SESSION['admin_session_version'] = max(1, $newVersion);
        $_SESSION['admin_last_activity'] = time();
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id > 0) {
            self::$verifiedAdminId = $id;
            self::$verifiedAdminVersion = max(1, $newVersion);
        }
    }

    public static function logout(): void
    {
        self::startSession();

        self::clearSessionValidationCache();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            $cookieNames = array_unique([session_name(), 'monkitx_admin_session', 'PHPSESSID']);
            foreach ($cookieNames as $cookieName) {
                if (!$cookieName) continue;
                setcookie($cookieName, '', [
                    'expires' => time() - 42000,
                    'path' => $params['path'] ?? '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool) ($params['secure'] ?? false),
                    'httponly' => (bool) ($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?? 'Lax'
                ]);
                unset($_COOKIE[$cookieName]);
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    private static function getInactivityTimeoutSeconds(): int
    {
        $minutes = \App\Services\SystemSettingsService::getInteger('session_timeout_minutes', 1440);
        if ($minutes < 5) {
            $minutes = 1440;
        }
        return min(43200, $minutes) * 60;
    }

    private static function hasValidAdminSession(): bool
    {
        if (empty($_SESSION['admin_authenticated']) || empty($_SESSION['admin_id'])) {
            return false;
        }

        $adminId = (int) $_SESSION['admin_id'];
        $sessionVer = (int) ($_SESSION['admin_session_version'] ?? 1);
        $lastActivity = (int) ($_SESSION['admin_last_activity'] ?? time());

        if ((time() - $lastActivity) > self::getInactivityTimeoutSeconds()) {
            return false;
        }

        if (self::$verifiedAdminId === $adminId && self::$verifiedAdminVersion !== null) {
            if (self::$verifiedAdminVersion !== $sessionVer) {
                return false;
            }
            $_SESSION['admin_last_activity'] = time();
            return true;
        }

        try {
            $pdo = \App\Database\Database::getConnection();
            $stmt = $pdo->prepare('SELECT status, role, session_version FROM admins WHERE id = ? LIMIT 1');
            $stmt->execute([$adminId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$row || ($row['status'] ?? '') !== 'active') {
                return false;
            }

            $dbVer = (int) ($row['session_version'] ?? 1);
            if ($dbVer !== $sessionVer) {
                return false;
            }

            $_SESSION['admin_role'] = (string) ($row['role'] ?? ($_SESSION['admin_role'] ?? 'sub_admin'));
            $_SESSION['admin_last_activity'] = time();
            self::$verifiedAdminId = $adminId;
            self::$verifiedAdminVersion = $dbVer;
            self::$verifiedAdminRole = $_SESSION['admin_role'];

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function check(): bool
    {
        self::startSession();
        if (empty($_SESSION['admin_authenticated']) || empty($_SESSION['admin_id'])) {
            return false;
        }
        if (!self::hasValidAdminSession()) {
            self::logout();
            return false;
        }
        return true;
    }

    public static function requireLogin(): void
    {
        self::startSession();

        if (!self::hasValidAdminSession()) {
            if (!empty($_SESSION['admin_authenticated'])) {
                self::logout();
            }
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => 'Admin authentication required'
            ]);
            exit;
        }
    }

    public static function adminId(): int
    {
        self::startSession();
        return (int) ($_SESSION['admin_id'] ?? 0);
    }

    public static function adminName(): string
    {
        self::startSession();
        return (string) ($_SESSION['admin_name'] ?? 'Super Admin');
    }

    public static function adminEmail(): string
    {
        self::startSession();
        return (string) ($_SESSION['admin_email'] ?? '');
    }

    public static function adminRole(): string
    {
        self::startSession();
        return (string) ($_SESSION['admin_role'] ?? 'sub_admin');
    }

    public static function isSuperAdmin(): bool
    {
        return self::adminRole() === 'super_admin';
    }

    public static function requireSuperAdmin(): void
    {
        self::requireLogin();

        if (!self::isSuperAdmin()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => 'Permission denied: Only Super Admin can perform this action'
            ]);
            exit;
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['admin_csrf_token'])) {
            $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['admin_csrf_token'];
    }

    public static function validateCsrfToken(?string $token): bool
    {
        self::startSession();
        $sessionToken = $_SESSION['admin_csrf_token'] ?? '';
        if (empty($sessionToken) || empty($token)) {
            return false;
        }
        return hash_equals($sessionToken, $token);
    }

    public static function requireCsrfToken(?string $token = null): void
    {
        self::startSession();

        if ($token === null || $token === '') {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
        }
        if (!self::validateCsrfToken($token)) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => 'Invalid or missing CSRF token'
            ]);
            exit;
        }
    }
}

if (!class_exists('AdminAuth', false)) {
    class_alias(\App\Auth\AdminAuth::class, 'AdminAuth');
}
