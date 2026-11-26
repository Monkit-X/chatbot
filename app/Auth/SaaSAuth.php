<?php

namespace App\Auth;

use App\Database\Database;
use App\Services\SubscriptionEntitlementService;
use PDO;

class SaaSAuth
{
    private const SESSION_USER_ID = 'saas_user_id';
    private const SESSION_ORGANIZATION_ID = 'saas_organization_id';
    private const SESSION_ROLE_ID = 'saas_role_id';
    private const SESSION_AUTHENTICATED = 'saas_authenticated';
    private const SESSION_CSRF_TOKEN = 'saas_csrf_token';
    private const SESSION_VERSION = 'saas_session_version';

    /**
     * Request-scoped cache of the current organization's subscription
     */
    private static ?array $cachedSubscription = null;

    /**
     * Request-scoped cache of validated session version
     */
    private static ?int $verifiedSessionUserId = null;
    private static ?int $verifiedSessionVersion = null;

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
                'lifetime' => 0,
                'path' => '/',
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

        $sessionVersion = self::fetchUserSessionVersion($userId) ?? 1;

        $_SESSION[self::SESSION_USER_ID] = $userId;
        $_SESSION[self::SESSION_ORGANIZATION_ID] = $organizationId;
        $_SESSION[self::SESSION_ROLE_ID] = $roleId;
        $_SESSION[self::SESSION_AUTHENTICATED] = true;
        $_SESSION[self::SESSION_VERSION] = $sessionVersion;

        self::$verifiedSessionUserId = $userId;
        self::$verifiedSessionVersion = $sessionVersion;

        if ($remember) {
            $cookieParams = session_get_cookie_params();
            $lifetime = 30 * 86400; // 30 days
            setcookie(
                session_name(),
                session_id(),
                [
                    'expires' => time() + $lifetime,
                    'path' => $cookieParams['path'] ?? '/',
                    'domain' => $cookieParams['domain'] ?? '',
                    'secure' => (bool) ($cookieParams['secure'] ?? false),
                    'httponly' => (bool) ($cookieParams['httponly'] ?? true),
                    'samesite' => $cookieParams['samesite'] ?? 'Lax'
                ]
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
            $_SESSION[self::SESSION_AUTHENTICATED],
            $_SESSION[self::SESSION_VERSION],
            $_SESSION[self::SESSION_CSRF_TOKEN]
        );

        self::$verifiedSessionUserId = null;
        self::$verifiedSessionVersion = null;
        self::$cachedSubscription = null;

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            $cookieNames = array_unique([session_name(), 'monkitx_saas_session', 'PHPSESSID']);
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

    public static function isLoggedIn(): bool
    {
        self::startSession();

        $hasSession = !empty($_SESSION[self::SESSION_AUTHENTICATED]) &&
            !empty($_SESSION[self::SESSION_USER_ID]) &&
            !empty($_SESSION[self::SESSION_ORGANIZATION_ID]);

        if (!$hasSession) {
            return false;
        }

        if (!self::hasValidSessionVersion()) {
            self::logout();
            return false;
        }

        return true;
    }

    public static function requireLogin(): void
    {
        self::startSession();

        if (
            empty($_SESSION[self::SESSION_AUTHENTICATED]) ||
            empty($_SESSION[self::SESSION_USER_ID]) ||
            empty($_SESSION[self::SESSION_ORGANIZATION_ID]) ||
            empty($_SESSION[self::SESSION_ROLE_ID]) ||
            !self::hasValidSessionVersion()
        ) {
            if (!empty($_SESSION[self::SESSION_AUTHENTICATED])) {
                self::logout();
            }

            http_response_code(401);

            header('Content-Type: application/json');

            echo json_encode([
                'success' => false,
                'error' => 'Authentication required'
            ]);

            exit;
        }
    }

    public static function clearSessionValidationCache(): void
    {
        self::$verifiedSessionUserId = null;
        self::$verifiedSessionVersion = null;
    }

    private static function fetchUserSessionVersion(int $userId): ?int
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('SELECT session_version FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $val = $stmt->fetchColumn();
            return $val !== false ? (int) $val : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function hasValidSessionVersion(): bool
    {
        $userId = (int) ($_SESSION[self::SESSION_USER_ID] ?? 0);
        if ($userId <= 0) {
            return false;
        }

        $sessionVer = (int) ($_SESSION[self::SESSION_VERSION] ?? 1);

        if (self::$verifiedSessionUserId === $userId && self::$verifiedSessionVersion !== null) {
            return self::$verifiedSessionVersion === $sessionVer;
        }

        $dbVersion = self::fetchUserSessionVersion($userId);
        if ($dbVersion === null) {
            return false;
        }

        self::$verifiedSessionUserId = $userId;
        self::$verifiedSessionVersion = $dbVersion;

        return $dbVersion === $sessionVer;
    }

    /**
     * Clear request-scoped cached subscription (used after updates or during tests)
     */
    public static function clearSubscriptionCache(): void
    {
        self::$cachedSubscription = null;
    }

    /**
     * Resolve the current organization's subscription using request-scoped cache
     */
    public static function getSubscription(?PDO $pdo = null): array
    {
        self::requireLogin();
        $orgId = self::organizationId();

        if (self::$cachedSubscription === null || (int)(self::$cachedSubscription['organization_id'] ?? 0) !== $orgId) {
            $pdo = $pdo ?? Database::getConnection();
            self::$cachedSubscription = SubscriptionEntitlementService::getSubscription($pdo, $orgId);
        }

        return self::$cachedSubscription;
    }

    /**
     * Check if the authenticated customer's organization subscription is currently operational
     */
    public static function isSubscriptionOperational(?PDO $pdo = null): bool
    {
        if (!self::isLoggedIn()) {
            return false;
        }

        $sub = self::getSubscription($pdo);
        return SubscriptionEntitlementService::isSubscriptionOperational($sub);
    }

    /**
     * Centralized guard: Ensure authenticated customer has an active/operational subscription.
     * Rejects expired, no_plan, suspended, or inactive subscriptions with HTTP 403 JSON.
     */
    public static function requireOperationalSubscription(?PDO $pdo = null): void
    {
        self::requireLogin();

        $sub = self::getSubscription($pdo);

        if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => 'Your subscription is expired or inactive. Please select a plan to restore dashboard access.',
                'code' => 'SUBSCRIPTION_EXPIRED',
                'upgrade_required' => true,
                'upgrade_url' => '/dashboard/billing/'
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
