<?php

namespace App\Auth;

use App\Database\Database;
use PDO;

class SaaSAuth
{
    private const SESSION_USER_ID = 'saas_user_id';
    private const SESSION_ORGANIZATION_ID = 'saas_organization_id';
    private const SESSION_ROLE_ID = 'saas_role_id';
    private const SESSION_AUTHENTICATED = 'saas_authenticated';
    private const SESSION_CSRF_TOKEN = 'saas_csrf_token';

    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (empty($_COOKIE['monkitx_saas_session']) && !empty($_COOKIE['PHPSESSID'])) {
                session_name('PHPSESSID');
            } else {
                session_name('monkitx_saas_session');
            }

            $isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ||
                        (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => $isSecure
            ]);

            session_start();
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION[self::SESSION_CSRF_TOKEN])) {
            $_SESSION[self::SESSION_CSRF_TOKEN] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION[self::SESSION_CSRF_TOKEN];
    }

    public static function validateCsrfToken(?string $token): bool
    {
        self::startSession();
        $sessionToken = $_SESSION[self::SESSION_CSRF_TOKEN] ?? '';
        if (empty($sessionToken) || empty($token)) {
            return false;
        }
        return hash_equals($sessionToken, $token);
    }

    public static function requireCsrfToken(): void
    {
        self::startSession();

        // Allow API tokens to bypass CSRF (Authorization Bearer / X-API-KEY)
        if (!empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['HTTP_X_API_KEY'])) {
            return;
        }

        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf_token'] ?? null);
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

    public static function login(
        int $userId,
        int $organizationId,
        int $roleId,
        bool $remember = false
    ): void {
        self::startSession();

        session_regenerate_id(true);

        $_SESSION[self::SESSION_USER_ID] = $userId;
        $_SESSION[self::SESSION_ORGANIZATION_ID] = $organizationId;
        $_SESSION[self::SESSION_ROLE_ID] = $roleId;
        $_SESSION[self::SESSION_AUTHENTICATED] = true;

        if ($remember) {
            $cookieParams = session_get_cookie_params();
            $lifetime = 30 * 86400; // 30 days
            setcookie(
                session_name(),
                session_id(),
                time() + $lifetime,
                $cookieParams['path'] ?? '/',
                $cookieParams['domain'] ?? '',
                $cookieParams['secure'] ?? false,
                $cookieParams['httponly'] ?? true
            );
        }
    }

    public static function logout(): void
    {
        self::startSession();

        unset(
            $_SESSION[self::SESSION_USER_ID],
            $_SESSION[self::SESSION_ORGANIZATION_ID],
            $_SESSION[self::SESSION_ROLE_ID],
            $_SESSION[self::SESSION_AUTHENTICATED]
        );
    }

    public static function isLoggedIn(): bool
    {
        self::startSession();

        return !empty($_SESSION[self::SESSION_AUTHENTICATED]) &&
            !empty($_SESSION[self::SESSION_USER_ID]) &&
            !empty($_SESSION[self::SESSION_ORGANIZATION_ID]);
    }

    public static function requireLogin(): void
    {
        self::startSession();

        if (
            empty($_SESSION[self::SESSION_AUTHENTICATED]) ||
            empty($_SESSION[self::SESSION_USER_ID]) ||
            empty($_SESSION[self::SESSION_ORGANIZATION_ID]) ||
            empty($_SESSION[self::SESSION_ROLE_ID])
        ) {
            http_response_code(401);

            header('Content-Type: application/json');

            echo json_encode([
                'success' => false,
                'error' => 'Authentication required'
            ]);

            exit;
        }
    }

    public static function userId(): int
    {
        self::requireLogin();

        return (int) $_SESSION[self::SESSION_USER_ID];
    }

    public static function organizationId(): int
    {
        self::requireLogin();

        return (int) $_SESSION[self::SESSION_ORGANIZATION_ID];
    }

    public static function roleId(): int
    {
        self::requireLogin();

        return (int) $_SESSION[self::SESSION_ROLE_ID];
    }

    public static function hasPermission(string $permissionKey): bool
    {
        self::requireLogin();

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM organization_members om
             INNER JOIN role_permissions rp
                 ON rp.role_id = om.role_id
             INNER JOIN permissions p
                 ON p.id = rp.permission_id
             WHERE om.user_id = ?
               AND om.organization_id = ?
               AND om.role_id = ?
               AND p.permission_key = ?
             LIMIT 1'
        );

        $stmt->execute([
            self::userId(),
            self::organizationId(),
            self::roleId(),
            $permissionKey
        ]);

        return (bool) $stmt->fetchColumn();
    }

    public static function requireBotAccess(int $botId): void
    {
        self::requireLogin();

        if ($botId <= 0) {
            http_response_code(400);

            header('Content-Type: application/json');

            echo json_encode([
                'success' => false,
                'error' => 'Invalid bot ID'
            ]);

            exit;
        }

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT id
             FROM bots
             WHERE id = ?
               AND organization_id = ?
             LIMIT 1'
        );

        $stmt->execute([
            $botId,
            self::organizationId()
        ]);

        if (!$stmt->fetchColumn()) {
            http_response_code(403);

            header('Content-Type: application/json');

            echo json_encode([
                'success' => false,
                'error' => 'Bot access denied'
            ]);

            exit;
        }
    }

    public static function requirePermission(
        string $permissionKey
    ): void {
        if (!self::hasPermission($permissionKey)) {
            http_response_code(403);

            header('Content-Type: application/json');

            echo json_encode([
                'success' => false,
                'error' => 'Permission denied'
            ]);

            exit;
        }
    }
}
