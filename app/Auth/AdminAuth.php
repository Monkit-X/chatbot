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

    public static function login(int $id, string $name, string $email, string $role = 'sub_admin'): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_id'] = $id;
        $_SESSION['admin_name'] = $name;
        $_SESSION['admin_email'] = $email;
        $_SESSION['admin_role'] = $role;
    }

    public static function logout(): void
    {
        self::startSession();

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

    public static function check(): bool
    {
        self::startSession();
        return !empty($_SESSION['admin_authenticated']) && !empty($_SESSION['admin_id']);
    }

    public static function requireLogin(): void
    {
        self::startSession();

        if (
            empty($_SESSION['admin_authenticated']) ||
            empty($_SESSION['admin_id'])
        ) {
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

        if (!empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['HTTP_X_API_KEY'])) {
            return;
        }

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
