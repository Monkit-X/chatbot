<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Config\Config;
use RuntimeException;

/**
 * Unified Facebook Login OAuth & Graph API client for Instagram Messaging.
 *
 * Version policy:
 * - Uses `DEFAULT_GRAPH_VERSION = 'v25.0'` (released Feb 18, 2026; official expiry July 29, 2028)
 *   replacing `v21.0` (expiring Jan 21, 2027). Compatible across OAuth, permissions, Page/IG
 *   discovery, Page `subscribed_apps`, `{ig-id}` health check, and `{page-id}/messages`.
 *
 * Security invariants:
 * - Reads credentials strictly from Config / environment variables (`META_APP_ID`, `META_APP_SECRET`,
 *   `META_OAUTH_REDIRECT_URI`). Never hardcodes or logs secrets.
 * - Page Access Tokens derived from a long-lived Facebook User Token are non-expiring
 *   until revoked by Meta or user permissions change (Meta does not provide a timer refresh
 *   endpoint for derived Page Access Tokens; revocation is surfaced via error 190 -> reconnect).
 */
class MetaOAuthService
{
    public const DEFAULT_GRAPH_VERSION = 'v25.0';
    public const GRAPH_VERSION = self::DEFAULT_GRAPH_VERSION;
    public const GRAPH_VERSION_EXPIRES_AT = '2028-07-29';

    /**
     * Official scopes required for Unified Facebook Login + Instagram Messaging.
     *
     * @var array<int, string>
     */
    public const REQUIRED_INSTAGRAM_SCOPES = [
        'instagram_basic',
        'instagram_manage_messages',
        'pages_manage_metadata',
        'pages_show_list',
    ];

    public const REQUESTED_INSTAGRAM_SCOPES = [
        'instagram_basic',
        'instagram_manage_messages',
        'pages_manage_metadata',
        'pages_read_engagement',
        'pages_show_list',
    ];

    /**
     * Official scopes required for Facebook Messenger (Page Messaging via Facebook Login).
     * Strictly separated from Instagram scopes so IG apps do not request pages_messaging unnecessarily.
     *
     * @var array<int, string>
     */
    public const REQUIRED_MESSENGER_SCOPES = [
        'pages_messaging',
        'pages_manage_metadata',
        'pages_show_list',
    ];

    public const REQUESTED_MESSENGER_SCOPES = [
        'pages_messaging',
        'pages_manage_metadata',
        'pages_read_engagement',
        'pages_show_list',
    ];

    public static function getGraphVersion(): string
    {
        $configured = trim((string) Config::get('META_GRAPH_VERSION', ''));
        if ($configured !== '' && preg_match('/^v\d+\.0$/', $configured)) {
            return $configured;
        }
        return self::DEFAULT_GRAPH_VERSION;
    }

    /**
     * Build a centralized, versioned Meta Graph/Facebook URL.
     *
     * @param array<string, scalar> $query
     */
    public static function graphUrl(string $path, array $query = [], string $host = 'graph.facebook.com'): string
    {
        $cleanHost = trim($host, '/');
        $cleanPath = ltrim($path, '/');
        $url = 'https://' . $cleanHost . '/' . self::getGraphVersion() . '/' . $cleanPath;
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }
        return $url;
    }

    /**
     * Optional injectable HTTP callable strictly for automated testing.
     * Signature: function(string $method, string $url, array $headers, ?string $body): array{code:int, body:string}
     *
     * @var callable|null
     */
    private static $httpTransport = null;

    public static function setHttpTransport(?callable $transport): void
    {
        self::$httpTransport = $transport;
    }

    public static function isConfigured(): bool
    {
        return self::getAppId() !== '' && self::getAppSecret() !== '';
    }

    public static function getAppId(): string
    {
        return trim((string) Config::get('META_APP_ID', ''));
    }

    public static function getAppSecret(): string
    {
        return trim((string) Config::get('META_APP_SECRET', ''));
    }

    public static function getWebhookVerifyToken(): string
    {
        return trim((string) Config::get('META_WEBHOOK_VERIFY_TOKEN', ''));
    }

    public static function resolveRedirectUri(?string $requestHost = null, bool $isHttps = true): string
    {
        $configured = trim((string) Config::get('META_OAUTH_REDIRECT_URI', ''));
        if ($configured !== '') {
            return $configured;
        }
        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string) ($requestHost ?: ($_SERVER['HTTP_HOST'] ?? 'localhost:8080')));
        return "{$scheme}://{$host}/api/channels/oauth/callback.php";
    }

    /**
     * Build the Meta Unified Facebook Login OAuth authorization URL for Instagram Direct.
     */
    public static function buildInstagramAuthUrl(string $rawState, string $redirectUri): string
    {
        return self::buildFacebookDialogUrl($rawState, $redirectUri, self::REQUESTED_INSTAGRAM_SCOPES);
    }

    /**
     * Build the Meta Facebook Login OAuth authorization URL for Facebook Messenger.
     */
    public static function buildMessengerAuthUrl(string $rawState, string $redirectUri): string
    {
        return self::buildFacebookDialogUrl($rawState, $redirectUri, self::REQUESTED_MESSENGER_SCOPES);
    }

    /**
     * @param array<int, string> $scopes
     */
    private static function buildFacebookDialogUrl(string $rawState, string $redirectUri, array $scopes): string
    {
        $appId = self::getAppId();
        if ($appId === '') {
            throw new RuntimeException('META_APP_ID is not configured.');
        }

        return self::graphUrl('dialog/oauth', [
            'client_id' => $appId,
            'redirect_uri' => $redirectUri,
            'state' => $rawState,
            'response_type' => 'code',
            'scope' => implode(',', $scopes),
            'auth_type' => 'rerequest',
        ], 'www.facebook.com');
    }

    /**
     * Exchange OAuth authorization `code` -> short-lived user token -> long-lived user token (~60 days).
     *
     * @return array{user_access_token: string, expires_in: ?int}
     */
    public static function exchangeCodeForLongLivedUserToken(string $code, string $redirectUri): array
    {
        $appId = self::getAppId();
        $appSecret = self::getAppSecret();
        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException('META_APP_ID and META_APP_SECRET must be configured.');
        }

        // Step 1: Code -> short-lived user access token
        $tokenUrl = self::graphUrl('oauth/access_token', [
            'client_id' => $appId,
            'redirect_uri' => $redirectUri,
            'client_secret' => $appSecret,
            'code' => $code,
        ]);

        $res1 = self::request('GET', $tokenUrl);
        $data1 = self::decodeGraphJson($res1, 'OAuth code exchange');
        $shortToken = trim((string) ($data1['access_token'] ?? ''));
        if ($shortToken === '') {
            throw new RuntimeException('Meta OAuth did not return an access token.');
        }

        // Step 2: Short-lived -> long-lived user access token via fb_exchange_token
        $exchangeUrl = self::graphUrl('oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'fb_exchange_token' => $shortToken,
        ]);

        $res2 = self::request('GET', $exchangeUrl);
        $data2 = self::decodeGraphJson($res2, 'Long-lived user token exchange');
        $longToken = trim((string) ($data2['access_token'] ?? ''));

        return [
            'user_access_token' => $longToken !== '' ? $longToken : $shortToken,
            'expires_in' => isset($data2['expires_in']) ? (int) $data2['expires_in'] : null,
        ];
    }

    /**
     * Verify which permissions were actually granted vs declined by the Meta user.
     *
     * @param array<int, string> $requiredScopes
     * @return array{ok: bool, granted: array<int, string>, missing: array<int, string>}
     */
    public static function verifyGrantedScopes(string $userAccessToken, array $requiredScopes = self::REQUIRED_INSTAGRAM_SCOPES): array
    {
        $url = self::graphUrl('me/permissions', [
            'access_token' => $userAccessToken,
        ]);
        $res = self::request('GET', $url);
        $data = self::decodeGraphJson($res, 'Inspect granted permissions');

        $granted = [];
        foreach ((array) ($data['data'] ?? []) as $permRow) {
            if (is_array($permRow) && ($permRow['status'] ?? '') === 'granted' && !empty($permRow['permission'])) {
                $granted[] = strtolower(trim((string) $permRow['permission']));
            }
        }

        $missing = array_values(array_diff($requiredScopes, $granted));

        return [
            'ok' => empty($missing),
            'granted' => $granted,
            'missing' => $missing,
        ];
    }

    /**
     * Fetch Facebook Pages managed by the user along with linked Instagram Business accounts.
     * Returns only Pages that have a linked `instagram_business_account`.
     *
     * @return array{accounts: array<int, array<string, mixed>>, total_pages: int}
     */
    public static function fetchLinkedInstagramAccounts(string $userAccessToken): array
    {
        $nextUrl = self::graphUrl('me/accounts', [
            'fields' => 'id,name,access_token,instagram_business_account{id,username,name,profile_picture_url}',
            'limit' => 100,
            'access_token' => $userAccessToken,
        ]);

        $pages = [];
        $pageCursor = 0;
        while ($nextUrl !== '' && $pageCursor < 5) {
            $pageCursor++;
            $res = self::request('GET', $nextUrl);
            $data = self::decodeGraphJson($res, 'Fetch managed Facebook Pages');
            $batch = (array) ($data['data'] ?? []);
            foreach ($batch as $item) {
                if (is_array($item)) {
                    $pages[] = $item;
                }
            }
            $candidateNext = trim((string) ($data['paging']['next'] ?? ''));
            $nextUrl = ($candidateNext !== '' && str_starts_with($candidateNext, 'https://graph.facebook.com/'))
                ? $candidateNext
                : '';
        }

        $accounts = [];
        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }
            $ig = $page['instagram_business_account'] ?? null;
            if (!is_array($ig) || empty($ig['id'])) {
                continue;
            }
            $pageToken = trim((string) ($page['access_token'] ?? ''));
            if ($pageToken === '') {
                continue;
            }
            $accounts[] = [
                'page_id' => (string) $page['id'],
                'page_name' => (string) ($page['name'] ?? 'Facebook Page'),
                'page_access_token' => $pageToken,
                'ig_id' => (string) $ig['id'],
                'ig_username' => (string) ($ig['username'] ?? ''),
                'ig_name' => (string) ($ig['name'] ?? ($ig['username'] ?? 'Instagram Account')),
                'profile_picture_url' => (string) ($ig['profile_picture_url'] ?? ''),
            ];
        }

        return [
            'accounts' => $accounts,
            'total_pages' => count($pages),
        ];
    }

    /**
     * Fetch Facebook Pages managed by the user for Facebook Messenger (does not require linked IG account).
     *
     * @return array{pages: array<int, array<string, mixed>>, total_pages: int}
     */
    public static function fetchManagedFacebookPages(string $userAccessToken): array
    {
        $nextUrl = self::graphUrl('me/accounts', [
            'fields' => 'id,name,access_token,picture{url}',
            'limit' => 100,
            'access_token' => $userAccessToken,
        ]);

        $rawPages = [];
        $pageCursor = 0;
        while ($nextUrl !== '' && $pageCursor < 5) {
            $pageCursor++;
            $res = self::request('GET', $nextUrl);
            $data = self::decodeGraphJson($res, 'Fetch managed Facebook Pages');
            $batch = (array) ($data['data'] ?? []);
            foreach ($batch as $item) {
                if (is_array($item)) {
                    $rawPages[] = $item;
                }
            }
            $candidateNext = trim((string) ($data['paging']['next'] ?? ''));
            $nextUrl = ($candidateNext !== '' && str_starts_with($candidateNext, 'https://graph.facebook.com/'))
                ? $candidateNext
                : '';
        }

        $pages = [];
        foreach ($rawPages as $page) {
            $pageId = trim((string) ($page['id'] ?? ''));
            $pageToken = trim((string) ($page['access_token'] ?? ''));
            if ($pageId === '' || $pageToken === '') {
                continue;
            }
            $pages[] = [
                'page_id' => $pageId,
                'page_name' => (string) ($page['name'] ?? 'Facebook Page'),
                'page_access_token' => $pageToken,
                'picture_url' => (string) ($page['picture']['data']['url'] ?? ''),
            ];
        }

        return [
            'pages' => $pages,
            'total_pages' => count($rawPages),
        ];
    }

    /**
     * Subscribe the Meta app to Page-level `subscribed_apps` fields required when Instagram DMs
     * are bridged through Unified Facebook Login (`messages,messaging_postbacks`).
     *
     * Important Meta distinction: This configures the Facebook Page edge (`/{page-id}/subscribed_apps`),
     * NOT the App Dashboard-level `instagram` webhook object or verify token, which must be configured
     * separately in the Meta App Dashboard.
     *
     * @return array{subscribed: bool, fields: array<int, string>, error_code: ?int, error: ?string}
     */
    public static function subscribePageAppDetailed(string $pageId, string $pageAccessToken): array
    {
        $fields = ['messages', 'messaging_postbacks'];
        if ($pageId === '' || $pageAccessToken === '') {
            return [
                'subscribed' => false,
                'fields' => [],
                'error_code' => null,
                'error' => 'Missing Facebook Page ID or Page Access Token for webhook subscription.',
            ];
        }

        $url = self::graphUrl(rawurlencode($pageId) . '/subscribed_apps');
        $body = http_build_query([
            'subscribed_fields' => implode(',', $fields),
            'access_token' => $pageAccessToken,
        ]);

        try {
            $res = self::request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $body);
            $data = json_decode($res['body'], true);
            if ($res['code'] >= 200 && $res['code'] < 300 && is_array($data) && !empty($data['success'])) {
                return [
                    'subscribed' => true,
                    'fields' => $fields,
                    'error_code' => null,
                    'error' => null,
                ];
            }
            $err = is_array($data['error'] ?? null) ? $data['error'] : [];
            return [
                'subscribed' => false,
                'fields' => [],
                'error_code' => isset($err['code']) ? (int) $err['code'] : $res['code'],
                'error' => (string) ($err['message'] ?? 'Meta rejected Page webhook subscription.'),
            ];
        } catch (\Throwable $e) {
            return [
                'subscribed' => false,
                'fields' => [],
                'error_code' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    public static function subscribePageApp(string $pageId, string $pageAccessToken): bool
    {
        $res = self::subscribePageAppDetailed($pageId, $pageAccessToken);
        return !empty($res['subscribed']);
    }

    /**
     * Query `GET /{page-id}/subscribed_apps` to verify whether this Meta App is actively subscribed.
     *
     * @return array{subscribed: bool, subscribed_fields: array<int, string>, error_code: ?int, error: ?string}
     */
    public static function verifyPageAppSubscription(string $pageId, string $pageAccessToken): array
    {
        if ($pageId === '' || $pageAccessToken === '') {
            return ['subscribed' => false, 'subscribed_fields' => [], 'error_code' => null, 'error' => 'Missing Page ID or token'];
        }
        $url = self::graphUrl(rawurlencode($pageId) . '/subscribed_apps', [
            'access_token' => $pageAccessToken,
        ]);
        try {
            $res = self::request('GET', $url);
            $data = json_decode($res['body'], true);
            if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($data) || !empty($data['error'])) {
                $err = is_array($data['error'] ?? null) ? $data['error'] : [];
                return [
                    'subscribed' => false,
                    'subscribed_fields' => [],
                    'error_code' => isset($err['code']) ? (int) $err['code'] : $res['code'],
                    'error' => (string) ($err['message'] ?? 'Could not inspect Page webhook subscription.'),
                ];
            }
            $appId = self::getAppId();
            $matchedFields = [];
            $isSubscribed = false;
            foreach ((array) ($data['data'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ($appId === '' || (string) ($row['id'] ?? '') === $appId) {
                    $isSubscribed = true;
                    $matchedFields = array_values(array_map('strval', (array) ($row['subscribed_fields'] ?? [])));
                    break;
                }
            }
            return [
                'subscribed' => $isSubscribed,
                'subscribed_fields' => $matchedFields,
                'error_code' => null,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return ['subscribed' => false, 'subscribed_fields' => [], 'error_code' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Explicit Page webhook unsubscribe (returns exact outcome; never assumes success when false).
     *
     * @return array{unsubscribed: bool, error_code: ?int, error: ?string}
     */
    public static function unsubscribePageAppDetailed(string $pageId, string $pageAccessToken): array
    {
        if ($pageId === '' || $pageAccessToken === '') {
            return ['unsubscribed' => false, 'error_code' => null, 'error' => 'Missing Page ID or token'];
        }
        $url = self::graphUrl(rawurlencode($pageId) . '/subscribed_apps', [
            'access_token' => $pageAccessToken,
        ]);
        try {
            $res = self::request('DELETE', $url);
            $data = json_decode($res['body'], true);
            $ok = ($res['code'] >= 200 && $res['code'] < 300) && is_array($data) && !empty($data['success']);
            $err = is_array($data['error'] ?? null) ? $data['error'] : [];
            return [
                'unsubscribed' => $ok,
                'error_code' => $ok ? null : (isset($err['code']) ? (int) $err['code'] : $res['code']),
                'error' => $ok ? null : (string) ($err['message'] ?? 'Meta did not confirm subscribed_apps deletion.'),
            ];
        } catch (\Throwable $e) {
            return ['unsubscribed' => false, 'error_code' => null, 'error' => $e->getMessage()];
        }
    }

    public static function unsubscribePageApp(string $pageId, string $pageAccessToken): bool
    {
        return self::unsubscribePageAppDetailed($pageId, $pageAccessToken)['unsubscribed'];
    }

    public static function recordAppWebhookChallengeVerified(string $channel = 'instagram'): void
    {
        $ts = gmdate('Y-m-d\TH:i:s\Z');
        $key = 'ch:app_webhook_verified:' . strtolower(trim($channel));
        $file = rtrim(sys_get_temp_dir(), '/\\') . '/monkit_' . preg_replace('/[^a-z0-9_]/i', '_', $key) . '.txt';
        @file_put_contents($file, $ts);
    }

    public static function getAppWebhookChallengeVerifiedAt(string $channel = 'instagram'): ?string
    {
        $key = 'ch:app_webhook_verified:' . strtolower(trim($channel));
        $file = rtrim(sys_get_temp_dir(), '/\\') . '/monkit_' . preg_replace('/[^a-z0-9_]/i', '_', $key) . '.txt';
        if (!is_file($file)) {
            return null;
        }
        $val = trim((string) @file_get_contents($file));
        return $val !== '' ? $val : null;
    }

    /**
     * Lightweight live token health check via Graph API (`{ig_id}?fields=id,username`).
     *
     * @return array{valid: bool, error_code: ?int, error: ?string}
     */
    public static function checkInstagramTokenHealth(string $igId, string $pageAccessToken): array
    {
        if ($igId === '' || $pageAccessToken === '') {
            return ['valid' => false, 'error_code' => null, 'error' => 'Missing Instagram account ID or access token'];
        }
        $url = self::graphUrl(rawurlencode($igId), [
            'fields' => 'id,username',
            'access_token' => $pageAccessToken,
        ]);
        $res = self::request('GET', $url);
        $data = json_decode($res['body'], true);
        if ($res['code'] >= 200 && $res['code'] < 300 && is_array($data) && !empty($data['id'])) {
            return ['valid' => true, 'error_code' => null, 'error' => null];
        }
        $err = is_array($data['error'] ?? null) ? $data['error'] : [];
        return [
            'valid' => false,
            'error_code' => isset($err['code']) ? (int) $err['code'] : $res['code'],
            'error' => (string) ($err['message'] ?? 'Meta Graph API health check failed'),
        ];
    }

    /**
     * Lightweight live Page token health check via Graph API (`{page_id}?fields=id,name`).
     *
     * @return array{valid: bool, error_code: ?int, error: ?string}
     */
    public static function checkPageTokenHealth(string $pageId, string $pageAccessToken): array
    {
        if ($pageId === '' || $pageAccessToken === '') {
            return ['valid' => false, 'error_code' => null, 'error' => 'Missing Facebook Page ID or access token'];
        }
        $url = self::graphUrl(rawurlencode($pageId), [
            'fields' => 'id,name',
            'access_token' => $pageAccessToken,
        ]);
        $res = self::request('GET', $url);
        $data = json_decode($res['body'], true);
        if ($res['code'] >= 200 && $res['code'] < 300 && is_array($data) && !empty($data['id'])) {
            return ['valid' => true, 'error_code' => null, 'error' => null];
        }
        $err = is_array($data['error'] ?? null) ? $data['error'] : [];
        return [
            'valid' => false,
            'error_code' => isset($err['code']) ? (int) $err['code'] : $res['code'],
            'error' => (string) ($err['message'] ?? 'Meta Page health check failed'),
        ];
    }

    /**
     * Execute HTTP request through Graph API (or mock transport in tests).
     *
     * @param array<int, string> $headers
     * @return array{code: int, body: string}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (self::$httpTransport !== null) {
            return (self::$httpTransport)($method, $url, $headers, $body);
        }

        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
        ];
        if (!empty($headers)) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            throw new RuntimeException('Meta Graph API request failed: ' . ($curlErr ?: 'Connection error'));
        }

        return ['code' => $code, 'body' => (string) $resp];
    }

    /**
     * @param array{code: int, body: string} $res
     * @return array<string, mixed>
     */
    private static function decodeGraphJson(array $res, string $context): array
    {
        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            throw new RuntimeException("{$context} returned invalid JSON (HTTP {$res['code']}).");
        }
        if ($res['code'] < 200 || $res['code'] >= 300 || !empty($data['error'])) {
            $errMsg = (string) ($data['error']['message'] ?? ($data['error_description'] ?? "HTTP {$res['code']}"));
            $errCode = isset($data['error']['code']) ? (int) $data['error']['code'] : $res['code'];
            throw new RuntimeException("{$context} error ({$errCode}): {$errMsg}");
        }
        return $data;
    }
}
