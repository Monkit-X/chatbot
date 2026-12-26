<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Config\Config;
use App\Security\CryptoService;
use App\Services\RedisService;
use PDO;
use RuntimeException;

/**
 * Google Workspace Gmail API OAuth 2.0 + PKCE + Token Refresh + Cloud Pub/Sub OIDC JWT Verification.
 *
 * Pre-approved least-privilege scopes ONLY:
 *  - openid
 *  - email
 *  - https://www.googleapis.com/auth/gmail.readonly
 *  - https://www.googleapis.com/auth/gmail.send
 *
 * Note: Production external users require Google OAuth App Verification + annual CASA Tier 2
 * assessment because `gmail.readonly` is a Restricted Scope when stored/processed server-side.
 */
class GoogleEmailOAuthService
{
    public const REQUIRED_SCOPES = [
        'openid',
        'email',
        'https://www.googleapis.com/auth/gmail.readonly',
        'https://www.googleapis.com/auth/gmail.send',
    ];

    public const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    public const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const USERINFO_ENDPOINT = 'https://openidconnect.googleapis.com/v1/userinfo';
    public const GMAIL_API_BASE = 'https://gmail.googleapis.com/gmail/v1';
    public const GOOGLE_JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    public const REVOKE_ENDPOINT = 'https://oauth2.googleapis.com/revoke';
    public const EXPECTED_CALLBACK_PATH = '/api/channels/email/gmail/oauth_callback.php';

    /** @var callable|null */
    private static $httpTransport = null;

    /** @var int|null Optional test override for advisory GET_LOCK timeout seconds */
    private static ?int $lockWaitSecondsOverride = null;

    /** @var array<string, mixed>|null */
    private static ?array $jwksOverride = null;

    /** @var array{expires_at:int, keys:array<int, array<string, mixed>>}|null */
    private static ?array $jwksMemCache = null;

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

    /**
     * Inject mock JWKS payload (`['keys' => [...]]`) for OIDC JWT verification tests.
     *
     * @param array<string, mixed>|null $jwks
     */
    public static function setJwksOverride(?array $jwks): void
    {
        self::$jwksOverride = $jwks;
        self::$jwksMemCache = null;
    }

    public static function getClientId(): string
    {
        return trim((string) Config::get('GOOGLE_GMAIL_CLIENT_ID', ''));
    }

    public static function getClientSecret(): string
    {
        return trim((string) Config::get('GOOGLE_GMAIL_CLIENT_SECRET', ''));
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
            $missing[] = 'GOOGLE_GMAIL_CLIENT_ID';
        }
        if (self::getClientSecret() === '') {
            $missing[] = 'GOOGLE_GMAIL_CLIENT_SECRET';
        }
        return $missing;
    }

    /**
     * Return non-secret server configuration diagnostics for status APIs and admin troubleshooting.
     *
     * @return array{oauth_configured:bool,missing_env_vars:string[],pubsub_topic_configured:bool,redirect_uri:string,redirect_uri_path_valid:bool,config_warnings:string[]}
     */
    public static function getConfigurationDiagnostics(?string $requestHost = null, bool $isHttps = true): array
    {
        $missing = self::getMissingRequiredEnvVars();
        $redirectUri = self::resolveRedirectUri($requestHost, $isHttps);
        $explicitRedirect = trim((string) Config::get('GOOGLE_GMAIL_REDIRECT_URI', ''));
        $redirectPath = (string) (parse_url($redirectUri, PHP_URL_PATH) ?? '');
        $redirectPathValid = $redirectUri !== '' && str_ends_with($redirectPath, self::EXPECTED_CALLBACK_PATH);

        $warnings = [];
        if ($explicitRedirect !== '' && !$redirectPathValid) {
            $warnings[] = 'GOOGLE_GMAIL_REDIRECT_URI points to "' . ($redirectPath !== '' ? $redirectPath : $explicitRedirect)
                . '", expected callback path "' . self::EXPECTED_CALLBACK_PATH . '".';
        }

        return [
            'oauth_configured' => count($missing) === 0,
            'missing_env_vars' => $missing,
            'pubsub_topic_configured' => self::getPubSubTopic() !== '',
            'redirect_uri' => $redirectUri,
            'redirect_uri_path_valid' => $redirectPathValid,
            'config_warnings' => $warnings,
        ];
    }

    public static function getPubSubTopic(): string
    {
        return trim((string) Config::get('GOOGLE_PUBSUB_TOPIC', ''));
    }

    public static function getPubSubServiceAccountEmail(): string
    {
        return trim((string) Config::get('GOOGLE_PUBSUB_SERVICE_ACCOUNT_EMAIL', ''));
    }

    public static function resolveRedirectUri(?string $requestHost = null, bool $isHttps = true): string
    {
        $configured = trim((string) Config::get('GOOGLE_GMAIL_REDIRECT_URI', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appUrl = trim((string) Config::get('APP_URL', ''));
        if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
            return rtrim($appUrl, '/') . '/api/channels/email/gmail/oauth_callback.php';
        }
        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string) ($requestHost ?: ($_SERVER['HTTP_HOST'] ?? 'localhost:8080')));
        return "{$scheme}://{$host}/api/channels/email/gmail/oauth_callback.php";
    }

    public static function resolvePubSubAudience(?string $requestHost = null, bool $isHttps = true): string
    {
        $configured = trim((string) Config::get('GOOGLE_PUBSUB_PUSH_AUDIENCE', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appUrl = trim((string) Config::get('APP_URL', ''));
        if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
            return rtrim($appUrl, '/') . '/api/channels/email/gmail/webhook.php';
        }
        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string) ($requestHost ?: ($_SERVER['HTTP_HOST'] ?? 'localhost:8080')));
        return "{$scheme}://{$host}/api/channels/email/gmail/webhook.php";
    }

    public static function buildAuthUrl(string $rawState, string $codeChallenge, string $redirectUri): string
    {
        $clientId = self::getClientId();
        if ($clientId === '') {
            throw new RuntimeException('GOOGLE_GMAIL_CLIENT_ID is not configured.');
        }

        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', self::REQUIRED_SCOPES),
            'state' => $rawState,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        return self::AUTH_ENDPOINT . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchange OAuth authorization code + PKCE verifier and verify minimum required Gmail scopes.
     *
     * @return array{access_token:string, refresh_token:?string, expires_in:int, token_expires_at:string, refresh_after_at:string, granted_scopes:array<int, string>, id_token:?string}
     */
    public static function exchangeCodeForTokens(string $code, string $codeVerifier, string $redirectUri): array
    {
        $clientId = self::getClientId();
        $clientSecret = self::getClientSecret();
        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Google Gmail OAuth credentials are missing.');
        }

        $payload = [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ];
        if ($codeVerifier !== '') {
            $payload['code_verifier'] = $codeVerifier;
        }

        $res = self::request(
            'POST',
            self::TOKEN_ENDPOINT,
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query($payload)
        );
        $data = json_decode($res['body'], true);
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($data) || empty($data['access_token'])) {
            $errDesc = is_array($data) ? (string) ($data['error_description'] ?? ($data['error'] ?? 'Token exchange failed')) : "HTTP {$res['code']}";
            throw new RuntimeException('Google OAuth token exchange failed: ' . $errDesc);
        }

        $grantedScopes = array_values(array_filter(explode(' ', trim((string) ($data['scope'] ?? '')))));
        $missing = [];
        foreach (['https://www.googleapis.com/auth/gmail.readonly', 'https://www.googleapis.com/auth/gmail.send'] as $req) {
            if (!in_array($req, $grantedScopes, true)) {
                $missing[] = $req;
            }
        }
        if (!empty($missing)) {
            throw new RuntimeException('Missing required Gmail permissions: ' . implode(', ', $missing));
        }

        $expiresIn = max(300, (int) ($data['expires_in'] ?? 3600));
        $expTs = time() + $expiresIn;
        $buffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds();

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => !empty($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            'expires_in' => $expiresIn,
            'token_expires_at' => gmdate('Y-m-d H:i:s', $expTs),
            'refresh_after_at' => gmdate('Y-m-d H:i:s', max(time() + 60, $expTs - $buffer)),
            'granted_scopes' => $grantedScopes,
            'id_token' => !empty($data['id_token']) ? (string) $data['id_token'] : null,
        ];
    }

    /**
     * Refresh an OAuth access token using stored encrypted refresh_token with lock protection against concurrent stampede.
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
            return ['ok' => false, 'access_token' => null, 'token_expired' => true, 'error' => 'Missing encrypted Gmail refresh_token; reconnect required.'];
        }

        $buffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);
        $cooldownKey = EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $integrationId);

        // Enforce per-integration cooldown/permanent halt before acquiring locks or hitting Google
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
                'error' => (string) ($state['last_error'] ?? ($isPerm ? 'Gmail OAuth credentials permanently invalid; reconnect required.' : 'Gmail OAuth refresh in temporary cooldown.')),
            ];
        }

        // Mock token fast-path for isolated test suites without external HTTP transport
        if (self::$httpTransport === null && (str_starts_with($refreshToken, 'mock_') || str_starts_with($refreshToken, 'test_'))) {
            $newAccess = 'mock_gm_access_ref_' . bin2hex(random_bytes(4));
            $creds['access_token'] = $newAccess;
            $expTs = time() + 3600;
            $expAt = gmdate('Y-m-d H:i:s', $expTs);
            $refAt = gmdate('Y-m-d H:i:s', max(time() + 60, $expTs - $buffer));
            self::persistRefreshedCredentials($pdo, $integrationId, $orgId, $creds, $expAt, $refAt);
            return ['ok' => true, 'access_token' => $newAccess, 'token_expired' => false, 'error' => null];
        }

        $lockKey = EmailOAuthRenewalPolicy::oauthLockName('gmail', $integrationId);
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
                    'error' => 'Unable to acquire Gmail OAuth refresh lock cleanly.',
                ];
            }

            // Lock timeout: safely reload DB state; never call Google while lock is unowned
            try {
                $fresh = ChannelIntegrationService::findForOrganization($pdo, $orgId, 'email_gmail', null, $integrationId);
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
                        'error' => 'Gmail OAuth refresh lock timeout while another refresh is in progress.',
                    ];
                }
            } catch (\Throwable $reloadErr) {
                return [
                    'ok' => false,
                    'access_token' => null,
                    'token_expired' => false,
                    'retryable' => true,
                    'lock_timeout' => true,
                    'error' => 'Gmail OAuth lock timeout and DB reload failed: ' . ChannelErrorSanitizer::sanitize($reloadErr->getMessage(), [$refreshToken], 200),
                ];
            }

            return [
                'ok' => false,
                'access_token' => null,
                'token_expired' => false,
                'retryable' => true,
                'lock_timeout' => true,
                'error' => 'Gmail OAuth refresh lock timeout and integration unavailable.',
            ];
        }

        try {
            // Re-check cooldown & token freshness inside lock in case a sibling just refreshed/failed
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
                    'error' => (string) ($st['last_error'] ?? 'Gmail OAuth refresh cooldown active.'),
                ];
            }

            $fresh = ChannelIntegrationService::findForOrganization($pdo, $orgId, 'email_gmail', null, $integrationId);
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
                return ['ok' => false, 'access_token' => null, 'token_expired' => false, 'error' => 'Google OAuth credentials are not configured.'];
            }

            $res = self::request(
                'POST',
                self::TOKEN_ENDPOINT,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query([
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'refresh_token' => $refreshToken,
                    'grant_type' => 'refresh_token',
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
                    'provider' => 'gmail',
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
                ChannelErrorSanitizer::sanitize('Gmail token refresh failed: ' . $safeErr, [$clientSecret, $refreshToken], 240)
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
     * Ensure an active usable access_token from integration row (refreshing proactively when near expiry).
     */
    public static function ensureValidAccessToken(PDO $pdo, array $integration): string
    {
        $creds = is_array($integration['credentials_decrypted'] ?? null) ? $integration['credentials_decrypted'] : [];
        $accessToken = trim((string) ($creds['access_token'] ?? ''));
        $expiresAt = trim((string) ($integration['token_expires_at'] ?? ''));
        $buffer = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);

        $needsRefresh = ($accessToken === '');
        if ($expiresAt !== '') {
            $expTs = EmailOAuthRenewalPolicy::parseUtc($expiresAt);
            if ($expTs === null || $expTs <= (time() + $buffer)) {
                $needsRefresh = true;
            }
        }

        if (!$needsRefresh) {
            return $accessToken;
        }

        $ref = self::refreshAccessToken($pdo, $integration);
        if (!empty($ref['ok']) && !empty($ref['access_token'])) {
            return (string) $ref['access_token'];
        }

        throw new RuntimeException((string) ($ref['error'] ?? 'Unable to obtain valid Gmail access token.'), !empty($ref['token_expired']) ? 401 : 500);
    }

    /**
     * Discover verified Google user ID (`sub`), verified email address, and baseline Gmail `historyId`.
     *
     * @return array{provider_user_id:string, email:string, history_id:string}
     */
    public static function fetchMailboxProfile(string $accessToken): array
    {
        $userRes = self::request('GET', self::USERINFO_ENDPOINT, ['Authorization: Bearer ' . $accessToken]);
        $userJson = json_decode($userRes['body'], true);
        if ($userRes['code'] < 200 || $userRes['code'] >= 300 || !is_array($userJson) || empty($userJson['email'])) {
            throw new RuntimeException('Failed to fetch Google account identity.');
        }
        if (empty($userJson['email_verified'])) {
            throw new RuntimeException('Google account email is not verified.');
        }

        $profRes = self::request('GET', self::GMAIL_API_BASE . '/users/me/profile', ['Authorization: Bearer ' . $accessToken]);
        $profJson = json_decode($profRes['body'], true);
        if ($profRes['code'] < 200 || $profRes['code'] >= 300 || !is_array($profJson) || empty($profJson['emailAddress'])) {
            throw new RuntimeException('Failed to fetch Gmail mailbox profile.');
        }

        $email = strtolower(trim((string) $profJson['emailAddress']));
        $userinfoEmail = strtolower(trim((string) $userJson['email']));
        if ($email !== $userinfoEmail) {
            throw new RuntimeException('Gmail profile address mismatch with verified Google identity.');
        }

        $sub = trim((string) ($userJson['sub'] ?? ''));
        return [
            'provider_user_id' => $sub !== '' ? $sub : $email,
            'email' => $email,
            'history_id' => trim((string) ($profJson['historyId'] ?? '')),
        ];
    }

    public static function revokeToken(string $token): void
    {
        $clean = trim($token);
        if ($clean === '' || str_starts_with($clean, 'mock_') || str_starts_with($clean, 'test_')) {
            return;
        }
        try {
            self::request('POST', self::REVOKE_ENDPOINT, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['token' => $clean]));
        } catch (\Throwable $e) {
            error_log('Gmail token revoke warning: ' . $e->getMessage());
        }
    }

    /**
     * Verify Google Cloud Pub/Sub Push OIDC Bearer JWT (RS256 signature, iss, aud, exp, optional service account email).
     *
     * @return array{valid:bool, claims:?array<string, mixed>, error:?string}
     */
    public static function verifyPubSubOidcJwt(string $authorizationHeader, ?string $expectedAudience = null, ?string $expectedServiceEmail = null): array
    {
        if (!preg_match('/^Bearer\s+([A-Za-z0-9\-_]+)\.([A-Za-z0-9\-_]+)\.([A-Za-z0-9\-_]+)$/i', trim($authorizationHeader), $m)) {
            return ['valid' => false, 'claims' => null, 'error' => 'Missing or malformed Bearer JWT'];
        }

        [$full, $b64Hdr, $b64Payload, $b64Sig] = $m;
        $hdr = json_decode(self::base64UrlDecode($b64Hdr), true);
        $claims = json_decode(self::base64UrlDecode($b64Payload), true);
        $sig = self::base64UrlDecode($b64Sig);

        if (!is_array($hdr) || !is_array($claims) || $sig === '') {
            return ['valid' => false, 'claims' => null, 'error' => 'Invalid JWT JSON or signature encoding'];
        }

        if (($hdr['alg'] ?? '') !== 'RS256' || empty($hdr['kid'])) {
            return ['valid' => false, 'claims' => null, 'error' => 'Unsupported JWT algorithm or missing kid'];
        }

        $iss = trim((string) ($claims['iss'] ?? ''));
        if (!in_array($iss, ['https://accounts.google.com', 'accounts.google.com'], true)) {
            return ['valid' => false, 'claims' => null, 'error' => 'Invalid OIDC issuer'];
        }

        $now = time();
        $exp = (int) ($claims['exp'] ?? 0);
        $iat = (int) ($claims['iat'] ?? 0);
        if ($exp <= ($now - 30) || ($iat > 0 && $iat > ($now + 300))) {
            return ['valid' => false, 'claims' => null, 'error' => 'OIDC token expired or invalid timestamps'];
        }

        $audExpected = $expectedAudience !== null ? trim($expectedAudience) : self::resolvePubSubAudience();
        $audClaim = trim((string) ($claims['aud'] ?? ''));
        if ($audExpected !== '' && !hash_equals($audExpected, $audClaim)) {
            return ['valid' => false, 'claims' => null, 'error' => 'OIDC audience mismatch'];
        }

        $svcExpected = $expectedServiceEmail !== null ? trim($expectedServiceEmail) : self::getPubSubServiceAccountEmail();
        if ($svcExpected !== '') {
            $claimEmail = strtolower(trim((string) ($claims['email'] ?? '')));
            if (empty($claims['email_verified']) || $claimEmail === '' || !hash_equals(strtolower($svcExpected), $claimEmail)) {
                return ['valid' => false, 'claims' => null, 'error' => 'OIDC service account identity mismatch'];
            }
        }

        $pem = self::resolveGooglePublicKeyPem((string) $hdr['kid']);
        if ($pem === null) {
            return ['valid' => false, 'claims' => null, 'error' => 'Matching Google JWKS signing key not found'];
        }

        $signingInput = $b64Hdr . '.' . $b64Payload;
        $ok = openssl_verify($signingInput, $sig, $pem, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            return ['valid' => false, 'claims' => null, 'error' => 'Invalid OIDC JWT RS256 signature'];
        }

        return ['valid' => true, 'claims' => $claims, 'error' => null];
    }

    /**
     * @param array<string, mixed> $credentials
     */
    private static function persistRefreshedCredentials(PDO $pdo, int $integrationId, int $orgId, array $credentials, string $expAt, string $refAt): void
    {
        $encCreds = CryptoService::encryptFields($credentials, ChannelIntegrationService::SECRET_CREDENTIAL_FIELDS);
        $json = json_encode($encCreds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pdo->prepare(
            'UPDATE channel_integrations
             SET credentials = ?,
                 token_expires_at = ?,
                 refresh_after_at = ?,
                 health_status = "healthy",
                 last_error = NULL,
                 updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND organization_id = ?'
        )->execute([$json, $expAt, $refAt, $integrationId, $orgId]);
        EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $integrationId));
    }

    private static function resolveGooglePublicKeyPem(string $kid): ?string
    {
        $keys = self::loadJwksKeys();
        foreach ($keys as $jwk) {
            if ((string) ($jwk['kid'] ?? '') !== $kid) {
                continue;
            }
            if (!empty($jwk['pem']) && is_string($jwk['pem'])) {
                return $jwk['pem'];
            }
            if (!empty($jwk['x5c'][0])) {
                $cert = "-----BEGIN CERTIFICATE-----\n" . chunk_split((string) $jwk['x5c'][0], 64, "\n") . "-----END CERTIFICATE-----\n";
                return $cert;
            }
            if (!empty($jwk['n']) && !empty($jwk['e'])) {
                return self::rsaJwkToPem((string) $jwk['n'], (string) $jwk['e']);
            }
        }
        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function loadJwksKeys(): array
    {
        if (self::$jwksOverride !== null) {
            return is_array(self::$jwksOverride['keys'] ?? null) ? self::$jwksOverride['keys'] : [];
        }

        if (self::$jwksMemCache !== null && self::$jwksMemCache['expires_at'] > time()) {
            return self::$jwksMemCache['keys'];
        }

        $cacheKey = 'monkitx:google:jwks';
        if (RedisService::isConfigured()) {
            $cached = RedisService::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                $decoded = json_decode($cached, true);
                if (is_array($decoded['keys'] ?? null)) {
                    self::$jwksMemCache = ['expires_at' => time() + 600, 'keys' => $decoded['keys']];
                    return $decoded['keys'];
                }
            }
        }

        $res = self::request('GET', self::GOOGLE_JWKS_URL);
        $decoded = json_decode($res['body'], true);
        if ($res['code'] >= 200 && $res['code'] < 300 && is_array($decoded['keys'] ?? null)) {
            self::$jwksMemCache = ['expires_at' => time() + 3600, 'keys' => $decoded['keys']];
            if (RedisService::isConfigured()) {
                RedisService::setex($cacheKey, 3600, $res['body']);
            }
            return $decoded['keys'];
        }

        return [];
    }

    private static function rsaJwkToPem(string $nB64, string $eB64): ?string
    {
        $n = self::base64UrlDecode($nB64);
        $e = self::base64UrlDecode($eB64);
        if ($n === '' || $e === '') {
            return null;
        }
        $mod = self::asn1Integer($n);
        $exp = self::asn1Integer($e);
        $rsaPubKey = self::asn1Sequence($mod . $exp);
        $algId = hex2bin('300d06092a864886f70d0101010500');
        $bitString = "\x03" . self::asn1Length(strlen($rsaPubKey) + 1) . "\x00" . $rsaPubKey;
        $spki = self::asn1Sequence($algId . $bitString);
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function asn1Integer(string $bytes): string
    {
        if (ord($bytes[0]) > 0x7f) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . self::asn1Length(strlen($bytes)) . $bytes;
    }

    private static function asn1Sequence(string $data): string
    {
        return "\x30" . self::asn1Length(strlen($data)) . $data;
    }

    private static function asn1Length(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $out = '';
        while ($len > 0) {
            $out = chr($len & 0xff) . $out;
            $len >>= 8;
        }
        return chr(0x80 | strlen($out)) . $out;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? '' : $decoded;
    }

    /**
     * @param array<int, string> $headers
     * @return array{code:int, body:string, headers:array<string, string>}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (self::$httpTransport !== null) {
            $res = (self::$httpTransport)($method, $url, $headers, $body);
            return [
                'code' => (int) ($res['code'] ?? 0),
                'body' => (string) ($res['body'] ?? ''),
                'headers' => is_array($res['headers'] ?? null) ? $res['headers'] : [],
            ];
        }

        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['code' => $code, 'body' => $resp === false ? '' : (string) $resp, 'headers' => $respHeaders];
    }
}
