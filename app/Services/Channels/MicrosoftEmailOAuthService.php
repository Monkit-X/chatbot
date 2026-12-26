<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Config\Config;
use App\Security\CryptoService;
use PDO;
use RuntimeException;

/**
 * Microsoft 365 / Entra ID v2.0 OAuth 2.0 + PKCE S256 + Token Lifecycle + Mailbox Identity Validation.
 *
 * Pre-approved least-privilege delegated scopes ONLY:
 *  - offline_access
 *  - User.Read
 *  - Mail.Read
 *  - Mail.Send
 *
 * `Mail.ReadWrite`, `.All`, or broader directory/mail scopes are NEVER requested and explicitly rejected.
 */
class MicrosoftEmailOAuthService
{
    public const REQUIRED_SCOPES = [
        'offline_access',
        'User.Read',
        'Mail.Read',
        'Mail.Send',
    ];

    public const LOGIN_BASE = 'https://login.microsoftonline.com';
    public const GRAPH_API_BASE = 'https://graph.microsoft.com/v1.0';
    public const EXPECTED_CALLBACK_PATH = '/api/channels/email/microsoft/oauth_callback.php';

    /** @var callable|null */
    private static $httpTransport = null;

    /** @var int|null Optional test override for advisory GET_LOCK timeout seconds */
    private static ?int $lockWaitSecondsOverride = null;

    /**
     * Inject a mock HTTP transport for automated tests:
     * `function(string $method, string $url, array $headers = [], ?string $body = null): array{code:int, body:string, headers?:array}`
     */
    public static function setHttpTransport(?callable $transport): void
    {
        self::$httpTransport = $transport;
    }

    public static function isMockTransportActive(): bool
    {
        return self::$httpTransport !== null;
    }

    /**
     * @internal Used by automated concurrency tests to avoid slow lock timeouts.
     */
    public static function setLockWaitSeconds(?int $seconds): void
    {
        self::$lockWaitSecondsOverride = $seconds === null ? null : max(0, min(30, $seconds));
    }

    public static function getTenantMode(): string
    {
        $raw = trim((string) Config::get('MS_GRAPH_TENANT_MODE', 'common'));
        if ($raw === '') {
            return 'common';
        }
        // Allow standard Entra tenant modes (`common`, `organizations`, `consumers`) or valid GUID/domain
        if (in_array(strtolower($raw), ['common', 'organizations', 'consumers'], true)) {
            return strtolower($raw);
        }
        if (preg_match('/^[a-z0-9.\-]{3,128}$/i', $raw)) {
            return $raw;
        }
        return 'common';
    }

    public static function getClientId(): string
    {
        return trim((string) Config::get('MS_GRAPH_CLIENT_ID', ''));
    }

    public static function getClientSecret(): string
    {
        return trim((string) Config::get('MS_GRAPH_CLIENT_SECRET', ''));
    }

    public static function isConfigured(): bool
    {
        return self::getClientId() !== '' && self::getClientSecret() !== '';
    }

    /**
     * Return required server environment variable names currently empty or missing (never returns values).
     *
     * @return string[]
     */
    public static function getMissingRequiredEnvVars(): array
    {
        $missing = [];
        if (self::getClientId() === '') {
            $missing[] = 'MS_GRAPH_CLIENT_ID';
        }
        if (self::getClientSecret() === '') {
            $missing[] = 'MS_GRAPH_CLIENT_SECRET';
        }
        return $missing;
    }

    /**
     * Return non-secret server configuration diagnostics for status APIs and admin troubleshooting.
     *
     * @return array{oauth_configured:bool,missing_env_vars:string[],tenant_mode:string,redirect_uri:string,redirect_uri_path_valid:bool,webhook_url:string,https_webhook_ready:bool,config_warnings:string[]}
     */
    public static function getConfigurationDiagnostics(?string $requestHost = null, bool $isHttps = true): array
    {
        $missing = self::getMissingRequiredEnvVars();
        $redirectUri = self::resolveRedirectUri($requestHost, $isHttps);
        $webhookUrl = self::resolveWebhookUrl($requestHost, $isHttps);
        $explicitRedirect = trim((string) Config::get('MS_GRAPH_REDIRECT_URI', ''));
        $redirectPath = (string) (parse_url($redirectUri, PHP_URL_PATH) ?? '');
        $redirectPathValid = $redirectUri !== '' && str_ends_with($redirectPath, self::EXPECTED_CALLBACK_PATH);
        $httpsWebhookReady = str_starts_with(strtolower($webhookUrl), 'https://');

        $warnings = [];
        if ($explicitRedirect !== '' && !$redirectPathValid) {
            $warnings[] = 'MS_GRAPH_REDIRECT_URI points to "' . ($redirectPath !== '' ? $redirectPath : $explicitRedirect)
                . '", expected callback path "' . self::EXPECTED_CALLBACK_PATH . '".';
        }

        return [
            'oauth_configured' => count($missing) === 0,
            'missing_env_vars' => $missing,
            'tenant_mode' => self::getTenantMode(),
            'redirect_uri' => $redirectUri,
            'redirect_uri_path_valid' => $redirectPathValid,
            'webhook_url' => $webhookUrl,
            'https_webhook_ready' => $httpsWebhookReady,
            'config_warnings' => $warnings,
        ];
    }

    public static function resolveRedirectUri(?string $requestHost = null, bool $isHttps = true): string
    {
        $configured = trim((string) Config::get('MS_GRAPH_REDIRECT_URI', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appUrl = trim((string) Config::get('APP_URL', ''));
        if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
            return rtrim($appUrl, '/') . '/api/channels/email/microsoft/oauth_callback.php';
        }
        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string) ($requestHost ?: ($_SERVER['HTTP_HOST'] ?? 'localhost:8080')));
        return "{$scheme}://{$host}/api/channels/email/microsoft/oauth_callback.php";
    }

    public static function resolveWebhookUrl(?string $requestHost = null, bool $isHttps = true): string
    {
        $base = trim((string) Config::get('MS_GRAPH_WEBHOOK_BASE_URL', ''));
        if ($base !== '' && filter_var($base, FILTER_VALIDATE_URL)) {
            return rtrim($base, '/') . '/api/channels/email/microsoft/webhook.php';
        }
        $appUrl = trim((string) Config::get('APP_URL', ''));
        if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
            return rtrim($appUrl, '/') . '/api/channels/email/microsoft/webhook.php';
        }
        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string) ($requestHost ?: ($_SERVER['HTTP_HOST'] ?? 'localhost:8080')));
        return "{$scheme}://{$host}/api/channels/email/microsoft/webhook.php";
    }

    public static function generateClientStateSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashClientState(string $clientState): string
    {
        $pepper = trim((string) Config::get('MS_GRAPH_CLIENT_STATE_SECRET', ''));
        if ($pepper !== '') {
            return hash_hmac('sha256', $clientState, $pepper);
        }
        return hash('sha256', $clientState);
    }

    public static function verifyClientStateHash(string $expectedHash, string $incomingClientState): bool
    {
        if ($expectedHash === '' || $incomingClientState === '') {
            return false;
        }
        $computed = self::hashClientState($incomingClientState);
        return hash_equals($expectedHash, $computed);
    }

    public static function buildAuthUrl(string $rawState, string $codeChallenge, string $redirectUri): string
    {
        $clientId = self::getClientId();
        if ($clientId === '') {
            throw new RuntimeException('MS_GRAPH_CLIENT_ID is not configured.');
        }

        $tenant = self::getTenantMode();
        $params = [
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'response_mode' => 'query',
            'scope' => implode(' ', self::REQUIRED_SCOPES),
            'state' => $rawState,
            'prompt' => 'consent',
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        return self::LOGIN_BASE . '/' . rawurlencode($tenant) . '/oauth2/v2.0/authorize?'
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Validate granted Entra scopes: require Mail.Read + Mail.Send + User.Read and reject unauthorized scope escalation.
     *
     * @return array<int, string>
     */
    public static function validateGrantedScopes(string $scopeString): array
    {
        $granted = array_values(array_filter(preg_split('/\s+/', trim($scopeString)) ?: []));
        $lowerGranted = array_map('strtolower', $granted);

        // Normalize Graph URL-prefixed forms (e.g. https://graph.microsoft.com/Mail.Read -> mail.read)
        $normMap = [];
        foreach ($lowerGranted as $s) {
            $short = preg_replace('#^https://graph\.microsoft\.com/#i', '', $s) ?? $s;
            $normMap[] = $short;
        }

        // Reject unauthorized scope escalation (`Mail.ReadWrite`, `*.ReadWrite*`, `*.All`, full-access scopes)
        $forbiddenPatterns = [
            'mail.readwrite',
            'mail.send.shared',
            'mail.read.shared',
            'mailboxsettings.readwrite',
            'directory.',
            '.all',
            'full_access_as_app',
        ];
        foreach ($normMap as $g) {
            foreach ($forbiddenPatterns as $bad) {
                if (str_contains($g, $bad)) {
                    throw new RuntimeException("Unauthorized Microsoft Graph scope escalation detected: {$g}");
                }
            }
        }

        $missing = [];
        foreach (['user.read', 'mail.read', 'mail.send'] as $req) {
            if (!in_array($req, $normMap, true)) {
                $missing[] = $req;
            }
        }
        if (!empty($missing)) {
            throw new RuntimeException('Missing required Microsoft Graph permissions: ' . implode(', ', $missing));
        }

        return $granted;
    }

    /**
     * Exchange OAuth authorization code + PKCE code_verifier for Entra v2.0 tokens.
     *
     * @return array{access_token:string, refresh_token:?string, expires_in:int, token_expires_at:string, refresh_after_at:string, granted_scopes:array<int, string>, id_token:?string, tid:?string, oid:?string}
     */
    public static function exchangeCodeForTokens(string $code, string $codeVerifier, string $redirectUri): array
    {
        $clientId = self::getClientId();
        $clientSecret = self::getClientSecret();
        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Microsoft Graph OAuth credentials are missing.');
        }

        $payload = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
            'scope' => implode(' ', self::REQUIRED_SCOPES),
        ];
        if ($codeVerifier !== '') {
            $payload['code_verifier'] = $codeVerifier;
        }

        $tokenUrl = self::LOGIN_BASE . '/' . rawurlencode(self::getTenantMode()) . '/oauth2/v2.0/token';
        $res = self::request(
            'POST',
            $tokenUrl,
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query($payload)
        );
        $data = json_decode($res['body'], true);
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($data) || empty($data['access_token'])) {
            $errDesc = is_array($data) ? (string) ($data['error_description'] ?? ($data['error'] ?? 'Token exchange failed')) : "HTTP {$res['code']}";
            throw new RuntimeException('Microsoft OAuth token exchange failed: ' . $errDesc);
        }

        $grantedScopes = self::validateGrantedScopes((string) ($data['scope'] ?? ''));

        $expiresIn = max(300, (int) ($data['expires_in'] ?? 3600));
        $expTs = time() + $expiresIn;
        $buffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds();
        $idToken = !empty($data['id_token']) ? (string) $data['id_token'] : null;
        $idClaims = $idToken ? self::decodeUnverifiedJwtClaims($idToken) : [];

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => !empty($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            'expires_in' => $expiresIn,
            'token_expires_at' => gmdate('Y-m-d H:i:s', $expTs),
            'refresh_after_at' => gmdate('Y-m-d H:i:s', max(time() + 60, $expTs - $buffer)),
            'granted_scopes' => $grantedScopes,
            'id_token' => $idToken,
            'tid' => !empty($idClaims['tid']) ? (string) $idClaims['tid'] : null,
            'oid' => !empty($idClaims['oid']) ? (string) $idClaims['oid'] : (!empty($idClaims['sub']) ? (string) $idClaims['sub'] : null),
        ];
    }

    /**
     * Refresh Microsoft access token using encrypted refresh_token under a MySQL advisory lock.
     *
     * @param array<string, mixed> $integration Hydrated channel_integrations row
     * @return array{ok:bool, access_token:?string, token_expired:bool, error:?string}
     */
    public static function refreshAccessToken(PDO $pdo, array $integration, bool $force = false): array
    {
        $integrationId = (int) ($integration['id'] ?? 0);
        $orgId = (int) ($integration['organization_id'] ?? 0);
        $creds = is_array($integration['credentials_decrypted'] ?? null) ? $integration['credentials_decrypted'] : [];
        $refreshToken = trim((string) ($creds['refresh_token'] ?? ''));

        if ($integrationId <= 0 || $orgId <= 0 || $refreshToken === '') {
            return ['ok' => false, 'access_token' => null, 'token_expired' => true, 'error' => 'Missing encrypted Microsoft refresh_token; reconnect required.'];
        }

        $buffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);
        $cooldownKey = EmailOAuthRenewalPolicy::oauthStateSettingKey('microsoft', $integrationId);

        // Enforce per-integration cooldown/permanent halt before acquiring lock or hitting Entra ID
        $cooldown = EmailOAuthRenewalPolicy::checkCooldown($pdo, $cooldownKey);
        if (!empty($cooldown['blocked'])) {
            $state = $cooldown['state'] ?? [];
            $isPerm = !empty($cooldown['permanent']);
            return [
                'ok' => false,
                'access_token' => null,
                'token_expired' => $isPerm,
                'permanent_failed' => $isPerm,
                'cooldown_active' => true,
                'retry_after' => (int) ($cooldown['retry_after'] ?? 0),
                'retryable' => !$isPerm,
                'error' => (string) ($state['last_error'] ?? ($isPerm ? 'Microsoft OAuth credentials permanently invalid; reconnect required.' : 'Microsoft OAuth refresh in temporary cooldown.')),
            ];
        }

        // Mock token fast-path for automated tests without external transport override
        if (self::$httpTransport === null && (str_starts_with($refreshToken, 'mock_') || str_starts_with($refreshToken, 'test_'))) {
            $newAccess = 'mock_ms_access_ref_' . bin2hex(random_bytes(4));
            $creds['access_token'] = $newAccess;
            $expTs = time() + 3600;
            $expAt = gmdate('Y-m-d H:i:s', $expTs);
            $refAt = gmdate('Y-m-d H:i:s', max(time() + 60, $expTs - $buffer));
            self::persistRefreshedCredentials($pdo, $integrationId, $orgId, $creds, $expAt, $refAt);
            return ['ok' => true, 'access_token' => $newAccess, 'token_expired' => false, 'error' => null];
        }

        $lockKey = EmailOAuthRenewalPolicy::oauthLockName('microsoft', $integrationId);
        $waitSec = self::$lockWaitSecondsOverride ?? EmailOAuthRenewalPolicy::DEFAULT_LOCK_WAIT_SECONDS;
        $lockRes = EmailOAuthRenewalPolicy::acquireAdvisoryLock($pdo, $lockKey, $waitSec);

        if (!$lockRes['acquired']) {
            if ($lockRes['status'] === 'error') {
                return [
                    'ok' => false,
                    'access_token' => null,
                    'token_expired' => false,
                    'retryable' => true,
                    'lock_error' => true,
                    'error' => 'Unable to acquire Microsoft OAuth refresh lock cleanly.',
                ];
            }

            // Lock timeout: reload DB state cleanly; never call Entra ID without lock ownership
            try {
                $fresh = ChannelIntegrationService::findForOrganization($pdo, $orgId, 'email_microsoft', null, $integrationId);
                if ($fresh) {
                    $freshExp = trim((string) ($fresh['token_expires_at'] ?? ''));
                    $freshAccess = trim((string) ($fresh['credentials_decrypted']['access_token'] ?? ''));
                    $freshHealth = (string) ($fresh['health_status'] ?? '');
                    $freshExpTs = EmailOAuthRenewalPolicy::parseUtc($freshExp);
                    if ($freshHealth !== 'token_expired' && $freshAccess !== '' && $freshExpTs !== null && $freshExpTs > (time() + $buffer)) {
                        return [
                            'ok' => true,
                            'access_token' => $freshAccess,
                            'token_expired' => false,
                            'reused_after_lock_timeout' => true,
                            'error' => null,
                        ];
                    }
                    return [
                        'ok' => false,
                        'access_token' => null,
                        'token_expired' => ($freshHealth === 'token_expired'),
                        'retryable' => ($freshHealth !== 'token_expired'),
                        'lock_timeout' => true,
                        'error' => 'Microsoft OAuth refresh lock timeout while another refresh is in progress.',
                    ];
                }
            } catch (\Throwable $reloadErr) {
                return [
                    'ok' => false,
                    'access_token' => null,
                    'token_expired' => false,
                    'retryable' => true,
                    'lock_timeout' => true,
                    'error' => 'Microsoft OAuth lock timeout and DB reload failed: ' . ChannelErrorSanitizer::sanitize($reloadErr->getMessage(), [$refreshToken], 200),
                ];
            }

            return [
                'ok' => false,
                'access_token' => null,
                'token_expired' => false,
                'retryable' => true,
                'lock_timeout' => true,
                'error' => 'Microsoft OAuth refresh lock timeout and integration unavailable.',
            ];
        }

        try {
            $cooldownInside = EmailOAuthRenewalPolicy::checkCooldown($pdo, $cooldownKey);
            if (!empty($cooldownInside['blocked'])) {
                $st = $cooldownInside['state'] ?? [];
                $isPerm = !empty($cooldownInside['permanent']);
                return [
                    'ok' => false,
                    'access_token' => null,
                    'token_expired' => $isPerm,
                    'permanent_failed' => $isPerm,
                    'cooldown_active' => true,
                    'retry_after' => (int) ($cooldownInside['retry_after'] ?? 0),
                    'retryable' => !$isPerm,
                    'error' => (string) ($st['last_error'] ?? 'Microsoft OAuth refresh cooldown active.'),
                ];
            }

            $fresh = ChannelIntegrationService::findForOrganization($pdo, $orgId, 'email_microsoft', null, $integrationId);
            if ($fresh) {
                $freshExp = trim((string) ($fresh['token_expires_at'] ?? ''));
                $freshAccess = trim((string) ($fresh['credentials_decrypted']['access_token'] ?? ''));
                $freshExpTs = EmailOAuthRenewalPolicy::parseUtc($freshExp);
                if (!$force && ($fresh['health_status'] ?? '') !== 'token_expired' && $freshExpTs !== null && $freshAccess !== '' && $freshExpTs > (time() + $buffer)) {
                    return ['ok' => true, 'access_token' => $freshAccess, 'token_expired' => false, 'error' => null];
                }
                $creds = is_array($fresh['credentials_decrypted'] ?? null) ? $fresh['credentials_decrypted'] : $creds;
                $refreshToken = trim((string) ($creds['refresh_token'] ?? $refreshToken));
            }

            $clientId = self::getClientId();
            $clientSecret = self::getClientSecret();
            if ($clientId === '' || $clientSecret === '') {
                return ['ok' => false, 'access_token' => null, 'token_expired' => false, 'error' => 'Microsoft Graph OAuth credentials are not configured.'];
            }

            $tokenUrl = self::LOGIN_BASE . '/' . rawurlencode(self::getTenantMode()) . '/oauth2/v2.0/token';
            $res = self::request(
                'POST',
                $tokenUrl,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query([
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'refresh_token' => $refreshToken,
                    'grant_type' => 'refresh_token',
                    'scope' => implode(' ', self::REQUIRED_SCOPES),
                ])
            );
            $data = json_decode($res['body'], true);

            if ($res['code'] >= 200 && $res['code'] < 300 && is_array($data) && !empty($data['access_token'])) {
                $newAccess = (string) $data['access_token'];
                $creds['access_token'] = $newAccess;
                if (!empty($data['refresh_token'])) {
                    $creds['refresh_token'] = (string) $data['refresh_token'];
                }
                $expiresIn = max(300, (int) ($data['expires_in'] ?? 3600));
                $expTs = time() + $expiresIn;
                $expAt = gmdate('Y-m-d H:i:s', $expTs);
                $refAt = gmdate('Y-m-d H:i:s', max(time() + 60, $expTs - $buffer));
                self::persistRefreshedCredentials($pdo, $integrationId, $orgId, $creds, $expAt, $refAt);
                return ['ok' => true, 'access_token' => $newAccess, 'token_expired' => false, 'error' => null];
            }

            $classified = EmailOAuthRenewalPolicy::classifyOAuthRefreshFailure(
                (int) $res['code'],
                is_array($data) ? $data : null,
                (string) $res['body'],
                is_array($res['headers'] ?? null) ? $res['headers'] : [],
                [$clientSecret, $refreshToken]
            );
            $isRevoked = $classified['token_expired'];
            $isPerm = $classified['permanent'];
            $safeErr = $classified['sanitized_error'];

            EmailOAuthRenewalPolicy::recordFailure(
                $pdo,
                $cooldownKey,
                [
                    'provider' => 'microsoft',
                    'integration_id' => $integrationId,
                    'organization_id' => $orgId,
                    'last_http_code' => (int) $res['code'],
                    'category' => $classified['category'],
                ],
                $isPerm,
                $classified['retry_after'],
                EmailOAuthRenewalPolicy::OAUTH_MIN_COOLDOWN_SECONDS,
                EmailOAuthRenewalPolicy::OAUTH_MAX_COOLDOWN_SECONDS,
                $safeErr
            );

            ChannelIntegrationService::markHealth(
                $pdo,
                $integrationId,
                $isRevoked ? 'token_expired' : 'degraded',
                ChannelErrorSanitizer::sanitize('Microsoft token refresh failed: ' . $safeErr, [$clientSecret, $refreshToken], 240)
            );
            return [
                'ok' => false,
                'access_token' => null,
                'token_expired' => $isRevoked,
                'permanent_failed' => $isPerm,
                'retryable' => !$isPerm,
                'error' => $safeErr,
            ];
        } finally {
            EmailOAuthRenewalPolicy::releaseAdvisoryLock($pdo, $lockKey);
        }
    }

    /**
     * Return a valid decrypted Microsoft access token, refreshing automatically using shared OAUTH_REFRESH_BUFFER_SECONDS.
     *
     * @param array<string, mixed> $integration
     */
    public static function ensureValidAccessToken(PDO $pdo, array $integration): string
    {
        $creds = is_array($integration['credentials_decrypted'] ?? null) ? $integration['credentials_decrypted'] : [];
        $access = trim((string) ($creds['access_token'] ?? ''));
        $expiresAt = trim((string) ($integration['token_expires_at'] ?? ''));
        $buffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);
        $needsRefresh = $access === '';
        if (!$needsRefresh && $expiresAt !== '') {
            $expTs = EmailOAuthRenewalPolicy::parseUtc($expiresAt);
            if ($expTs === null || $expTs <= (time() + $buffer)) {
                $needsRefresh = true;
            }
        }

        if ($needsRefresh) {
            $ref = self::refreshAccessToken($pdo, $integration);
            if (!empty($ref['ok']) && !empty($ref['access_token'])) {
                return (string) $ref['access_token'];
            }
            throw new RuntimeException((string) ($ref['error'] ?? 'Microsoft access token refresh failed.'), !empty($ref['token_expired']) ? 401 : 503);
        }

        return $access;
    }

    /**
     * Fetch verified Microsoft Graph user & mailbox identity via `/v1.0/me`.
     *
     * @return array{provider_user_id:string, email:string, display_name:string, tenant_id:?string}
     */
    public static function fetchMailboxProfile(string $accessToken, ?string $idToken = null, ?string $tokenTid = null): array
    {
        $res = self::request(
            'GET',
            self::GRAPH_API_BASE . '/me?' . http_build_query(['$select' => 'id,displayName,mail,userPrincipalName']),
            ['Authorization: Bearer ' . $accessToken]
        );
        $me = json_decode($res['body'], true);
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($me) || empty($me['id'])) {
            throw new RuntimeException('Failed to fetch Microsoft Graph mailbox profile.');
        }

        $mail = strtolower(trim((string) ($me['mail'] ?? '')));
        $upn = strtolower(trim((string) ($me['userPrincipalName'] ?? '')));
        $email = filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : (filter_var($upn, FILTER_VALIDATE_EMAIL) ? $upn : '');
        if ($email === '') {
            throw new RuntimeException('Microsoft account does not expose a valid primary email address.');
        }

        $claims = $idToken ? self::decodeUnverifiedJwtClaims($idToken) : [];
        $tid = $tokenTid ?: (!empty($claims['tid']) ? trim((string) $claims['tid']) : null);
        $graphId = trim((string) $me['id']);
        $oid = !empty($claims['oid']) ? trim((string) $claims['oid']) : $graphId;

        return [
            'provider_user_id' => $oid !== '' ? $oid : $graphId,
            'email' => $email,
            'display_name' => trim((string) ($me['displayName'] ?? $email)),
            'tenant_id' => $tid ?: null,
        ];
    }

    /**
     * Attempt best-effort Graph session revocation on explicit disconnect.
     * Note: Microsoft does not offer an OAuth `/revoke` endpoint for delegated v2 tokens;
     * `/me/revokeSignInSessions` revokes user refresh/session validity where consented.
     */
    public static function revokeSessionBestEffort(string $accessToken): void
    {
        $clean = trim($accessToken);
        if ($clean === '' || (str_starts_with($clean, 'mock_') && self::$httpTransport === null)) {
            return;
        }
        try {
            self::request(
                'POST',
                self::GRAPH_API_BASE . '/me/revokeSignInSessions',
                ['Authorization: Bearer ' . $clean, 'Content-Type: application/json'],
                '{}'
            );
        } catch (\Throwable $e) {
            error_log('Microsoft revokeSignInSessions warning: ' . $e->getMessage());
        }
    }

    /**
     * Delete an active Microsoft Graph webhook subscription best-effort during disconnect.
     */
    public static function deleteSubscriptionBestEffort(string $accessToken, string $subscriptionId): void
    {
        $cleanTok = trim($accessToken);
        $cleanSub = trim($subscriptionId);
        if ($cleanTok === '' || $cleanSub === '' || (str_starts_with($cleanTok, 'mock_') && self::$httpTransport === null)) {
            return;
        }
        try {
            self::request(
                'DELETE',
                self::GRAPH_API_BASE . '/subscriptions/' . rawurlencode($cleanSub),
                ['Authorization: Bearer ' . $cleanTok]
            );
        } catch (\Throwable $e) {
            error_log('Microsoft delete subscription warning: ' . $e->getMessage());
        }
    }

    /**
     * Execute HTTP request via injectable test transport or cURL.
     *
     * @param array<int, string> $headers
     * @return array{code:int, body:string, headers?:array<string, string>}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        if (self::$httpTransport !== null) {
            $res = (self::$httpTransport)($method, $url, $headers, $body);
            return [
                'code' => (int) ($res['code'] ?? 0),
                'body' => (string) ($res['body'] ?? ''),
                'headers' => is_array($res['headers'] ?? null) ? array_change_key_case($res['headers'], CASE_LOWER) : [],
            ];
        }

        $ch = curl_init($url);
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $hdrLine) use (&$respHeaders): int {
                $len = strlen($hdrLine);
                $parts = explode(':', $hdrLine, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ];
        if (!empty($headers)) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['code' => 0, 'body' => $err !== '' ? $err : 'Network request failed', 'headers' => $respHeaders];
        }
        return ['code' => $code, 'body' => (string) $raw, 'headers' => $respHeaders];
    }

    /**
     * @param array<string, mixed> $creds
     */
    private static function persistRefreshedCredentials(
        PDO $pdo,
        int $integrationId,
        int $orgId,
        array $creds,
        string $tokenExpiresAtUtc,
        string $refreshAfterAtUtc
    ): void {
        $encryptedCreds = CryptoService::encryptFields($creds, ['access_token', 'refresh_token', 'id_token', 'client_state']);
        $pdo->prepare(
            'UPDATE channel_integrations
             SET credentials = ?,
                 token_expires_at = ?,
                 refresh_after_at = ?,
                 health_status = "healthy",
                 last_error = NULL,
                 updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND organization_id = ?'
        )->execute([
            json_encode($encryptedCreds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $tokenExpiresAtUtc,
            $refreshAfterAtUtc,
            $integrationId,
            $orgId,
        ]);
        EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('microsoft', $integrationId));
    }

    /**
     * Decode claims segment of an Entra ID token received directly over TLS from token endpoint.
     *
     * @return array<string, mixed>
     */
    private static function decodeUnverifiedJwtClaims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return [];
        }
        $pad = strlen($parts[1]) % 4;
        $b64 = $parts[1] . ($pad > 0 ? str_repeat('=', 4 - $pad) : '');
        $decoded = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($decoded === false) {
            return [];
        }
        $json = json_decode($decoded, true);
        return is_array($json) ? $json : [];
    }
}
