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

    public static function requireCsrfToken(?string $providedToken = null): void
    {
        self::startSession();

        $token = $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? $providedToken
            ?? ($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
        if (!self::validateCsrfToken(is_string($token) ? $token : null)) {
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

        self::upsertTrackedSession($userId, $organizationId, $sessionVersion, $remember);
        self::logAuthAudit($organizationId, $userId, 'auth.login', 'users', $userId, [
            'device_label' => self::parseDeviceLabel($_SERVER['HTTP_USER_AGENT'] ?? null),
        ]);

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

        $sid = session_id();
        $userId = (int) ($_SESSION[self::SESSION_USER_ID] ?? 0);
        $orgId = (int) ($_SESSION[self::SESSION_ORGANIZATION_ID] ?? 0);
        if ($sid !== '' && $userId > 0) {
            self::markTrackedSessionRevoked($sid, $userId);
            if ($orgId > 0) {
                self::logAuthAudit($orgId, $userId, 'auth.logout', 'users', $userId, []);
            }
        }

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

        // Enforce scheduled platform maintenance mode on customer operational routes
        \App\Services\SystemSettingsService::enforceMaintenance(false);
    }

    public static function clearSessionValidationCache(): void
    {
        self::$verifiedSessionUserId = null;
        self::$verifiedSessionVersion = null;
    }

    public static function refreshSessionVersion(int $newVersion): void
    {
        self::startSession();
        $_SESSION[self::SESSION_VERSION] = max(1, $newVersion);
        $userId = (int) ($_SESSION[self::SESSION_USER_ID] ?? 0);
        if ($userId > 0) {
            self::$verifiedSessionUserId = $userId;
            self::$verifiedSessionVersion = max(1, $newVersion);
        }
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
        $orgId = (int) ($_SESSION[self::SESSION_ORGANIZATION_ID] ?? 0);
        if ($userId <= 0 || $orgId <= 0) {
            return false;
        }

        $sessionVer = (int) ($_SESSION[self::SESSION_VERSION] ?? 1);

        if (self::$verifiedSessionUserId === $userId && self::$verifiedSessionVersion !== null) {
            return self::$verifiedSessionVersion === $sessionVer;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'SELECT u.session_version, u.status AS user_status, o.status AS org_status, om.role_id, om.member_status
                 FROM users u
                 INNER JOIN organization_members om
                     ON om.user_id = u.id
                    AND om.organization_id = ?
                 INNER JOIN organizations o
                     ON o.id = om.organization_id
                 WHERE u.id = ?
                 LIMIT 1'
            );
            $stmt->execute([$orgId, $userId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$row) {
                return false;
            }
            $memberStatus = $row['member_status'] ?? 'active';
            if (($row['user_status'] ?? '') !== 'active' || ($row['org_status'] ?? '') !== 'active' || $memberStatus !== 'active') {
                return false;
            }

            // Check per-session revocation record when user_sessions table is present
            if (!self::isTrackedSessionActive($pdo, $userId, $orgId)) {
                return false;
            }

            $dbVersion = (int) ($row['session_version'] ?? 1);
            $_SESSION[self::SESSION_ROLE_ID] = (int) $row['role_id'];

            self::$verifiedSessionUserId = $userId;
            self::$verifiedSessionVersion = $dbVersion;

            return $dbVersion === $sessionVer;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function currentSessionIdHash(): ?string
    {
        self::startSession();
        $sid = session_id();
        return $sid !== '' ? hash('sha256', $sid) : null;
    }

    public static function parseDeviceLabel(?string $ua): string
    {
        $ua = trim((string) $ua);
        if ($ua === '') {
            return 'Unknown Client';
        }
        $browser = 'Browser';
        if (str_contains($ua, 'Edg/')) {
            $browser = 'Microsoft Edge';
        } elseif (str_contains($ua, 'Chrome/') && !str_contains($ua, 'Chromium')) {
            $browser = 'Chrome';
        } elseif (str_contains($ua, 'Firefox/')) {
            $browser = 'Firefox';
        } elseif (str_contains($ua, 'Safari/') && !str_contains($ua, 'Chrome/')) {
            $browser = 'Safari';
        } elseif (str_contains($ua, 'curl') || str_contains($ua, 'node') || str_contains($ua, 'Postman')) {
            $browser = 'API / CLI Client';
        }

        $os = 'Web';
        if (str_contains($ua, 'Windows')) {
            $os = 'Windows';
        } elseif (str_contains($ua, 'Macintosh') || str_contains($ua, 'Mac OS')) {
            $os = 'macOS';
        } elseif (str_contains($ua, 'Android')) {
            $os = 'Android';
        } elseif (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad')) {
            $os = 'iOS';
        } elseif (str_contains($ua, 'Linux')) {
            $os = 'Linux';
        }

        return "{$browser} on {$os}";
    }

    public static function recordLoginHistory(
        ?int $userId,
        ?int $organizationId,
        string $emailAttempted,
        string $status,
        string $authMethod = 'password',
        ?string $failureReason = null
    ): void {
        try {
            $pdo = Database::getConnection();
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $stmt = $pdo->prepare(
                'INSERT INTO login_history (user_id, organization_id, email_attempted, status, failure_reason, auth_method, ip_address, user_agent, device_label, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            $stmt->execute([
                $userId,
                $organizationId,
                mb_substr(trim(strtolower($emailAttempted)), 0, 255),
                $status,
                $failureReason ? mb_substr($failureReason, 0, 255) : null,
                $authMethod,
                mb_substr((string) $ip, 0, 45),
                mb_substr((string) $ua, 0, 500),
                self::parseDeviceLabel($ua),
            ]);
        } catch (\Throwable $e) {
            // Do not break login flow if history table is absent
        }
    }

    private static function upsertTrackedSession(int $userId, int $organizationId, int $sessionVersion, bool $remember): void
    {
        try {
            $sid = session_id();
            if ($sid === '') {
                return;
            }
            $sidHash = hash('sha256', $sid);
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $label = self::parseDeviceLabel($ua);
            $ttlDays = $remember ? 30 : 1;
            $expiresAt = date('Y-m-d H:i:s', time() + ($ttlDays * 86400));

            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'INSERT INTO user_sessions (user_id, organization_id, session_id_hash, session_version, ip_address, user_agent, device_label, is_revoked, last_active_at, expires_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, NOW(), ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    user_id = VALUES(user_id),
                    organization_id = VALUES(organization_id),
                    session_version = VALUES(session_version),
                    ip_address = VALUES(ip_address),
                    user_agent = VALUES(user_agent),
                    device_label = VALUES(device_label),
                    is_revoked = 0,
                    revoked_at = NULL,
                    last_active_at = NOW(),
                    expires_at = VALUES(expires_at)'
            );
            $stmt->execute([$userId, $organizationId, $sidHash, $sessionVersion, $ip, mb_substr((string) $ua, 0, 500), $label, $expiresAt]);
        } catch (\Throwable $e) {
            // Fail open only for session tracking insert if schema not yet migrated
        }
    }

    private static function markTrackedSessionRevoked(string $sessionId, int $userId): void
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = COALESCE(revoked_at, NOW()) WHERE session_id_hash = ? AND user_id = ?');
            $stmt->execute([hash('sha256', $sessionId), $userId]);
        } catch (\Throwable $e) {
            // Safe ignore
        }
    }

    private static function isTrackedSessionActive(PDO $pdo, int $userId, int $organizationId): bool
    {
        $sid = session_id();
        if ($sid === '') {
            return true;
        }
        $sidHash = hash('sha256', $sid);
        try {
            $stmt = $pdo->prepare('SELECT id, is_revoked, last_active_at FROM user_sessions WHERE session_id_hash = ? AND user_id = ? AND organization_id = ? LIMIT 1');
            $stmt->execute([$sidHash, $userId, $organizationId]);
            $sRow = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($sRow) {
                if (!empty($sRow['is_revoked'])) {
                    return false;
                }
                $lastActiveTs = !empty($sRow['last_active_at']) ? strtotime((string) $sRow['last_active_at']) : 0;
                if (time() - $lastActiveTs > 60) {
                    $pdo->prepare('UPDATE user_sessions SET last_active_at = NOW() WHERE id = ?')->execute([(int) $sRow['id']]);
                }
            }
        } catch (\Throwable $e) {
            // Safe fallback when user_sessions table does not exist in isolated DB
        }
        return true;
    }

    private static function logAuthAudit(int $organizationId, int $userId, string $action, string $resourceType, int $resourceId, array $metadata): void
    {
        try {
            $pdo = Database::getConnection();
            \App\Services\SettingsService::logAudit($pdo, $organizationId, $userId, $action, $resourceType, $resourceId, $metadata);
        } catch (\Throwable $e) {
            // Safe ignore
        }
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
