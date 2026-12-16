<?php

declare(strict_types=1);

/**
 * Phase 3 — Security Hardening Verification Suite
 *
 * Covers SEC-01, SEC-03, SEC-04, SEC-05, SEC-07:
 *  - SEC-01: SSRF via preview-site redirects, scheme/port/DNS-rebinding/private-IPv4+IPv6/timeout/size guards
 *  - SEC-03: Instagram webhook HMAC-SHA256 fail-closed pre-parse verification, App Secret precedence & conflicts
 *  - SEC-04: Forms API safe validation, RBAC/tenant authz, generic 500 error responses (zero internal leakage)
 *  - SEC-05: Telegram X-Telegram-Bot-Api-Secret-Token pre-parse auth, no query-token/bot-token auth, no secret leaks
 *  - SEC-07: UTC consistency across DB session, OAuthStateService, ChannelQueueService, LeadCaptureService, JS display
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/TelegramService.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\PreviewUrlGuard;
use App\Security\RateLimiter;
use App\Services\Channels\Adapters\InstagramAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\MetaOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\LeadCaptureService;
use App\Services\TelegramService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function p3Check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $total;
    $total++;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$total}. {$name}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$total}. {$name}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

/**
 * @param array<int, string> $headers
 * @param array<string, mixed>|string|null $body
 * @return array{code:int, raw:string, json:?array}
 */
function p3Http(string $url, string $method = 'GET', $body = null, array $headers = [], ?string $cookieFile = null): array
{
    $ch = curl_init($url);
    $hdrs = $headers;
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($body !== null) {
        $raw = is_string($body) ? $body : json_encode($body);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
        if (!is_string($body)) {
            $hdrs[] = 'Content-Type: application/json';
        }
    }
    if (!empty($hdrs)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrs);
    }
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode($resp, true);
    return ['code' => $code, 'raw' => $resp, 'json' => is_array($decoded) ? $decoded : null];
}

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];
$savedMetaEnv = getenv('META_APP_SECRET');
$savedIgEnv = getenv('INSTAGRAM_APP_SECRET');

try {
    echo "================================================================\n";
    echo "PHASE 3 — SECURITY HARDENING VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $loopback = '127.0.0.1';
    $dockerBridge = '172.17.0.1';
    RateLimiter::reset('ig_webhook:' . $loopback);
    RateLimiter::reset('ig_webhook:' . $dockerBridge);
    RateLimiter::reset('tg_webhook:' . $loopback);
    RateLimiter::reset('tg_webhook:' . $dockerBridge);

    // Setup isolated Tenant A and Tenant B
    $proPlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    if ($proPlanId <= 0) {
        $proPlanId = (int) $pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    }

    $tenants = [];
    foreach (['A', 'B'] as $lbl) {
        $email = "p3sec_{$lbl}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(8)) . '!P3sec';

        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Phase3 Sec Org {$lbl} {$suffix}", "p3-sec-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Phase3 User {$lbl}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$oid, $uid]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))"
        )->execute([$oid, $proPlanId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, model, welcome_message)
             VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'Hello')"
        )->execute([$oid, $uid, "Phase3 Bot {$lbl} {$suffix}", "p3-bot-{$lbl}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $pubKey = 'mk_p3_' . $lbl . '_' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO api_keys (bot_id, public_key, status) VALUES (?, ?, 'active')")
            ->execute([$bid, $pubKey]);

        $cf = tempnam(sys_get_temp_dir(), 'p3_ck_');
        $cookieFiles[] = $cf;
        p3Http("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], [], $cf);
        $sess = p3Http("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);

        $tenants[$lbl] = [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bid,
            'apiKey' => $pubKey,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    }

    // -------------------------------------------------------------------------
    // SECTION 1: SEC-01 (SSRF via Preview-Site Redirects & Guards)
    // -------------------------------------------------------------------------
    echo "[SEC-01] Testing Website Preview SSRF Protection...\n";

    $publicDns = static fn(string $host): array => match ($host) {
        'public.example.test', 'cdn.example.test' => ['93.184.216.34'],
        'rebinding.example.test' => ['93.184.216.34', '127.0.0.1'],
        'internal.example.test', 'redis', 'localhost' => ['127.0.0.1'],
        'metadata.internal' => ['169.254.169.254'],
        default => [],
    };

    // 1. Valid public URL OK
    $okPreview = PreviewUrlGuard::inspectUrl(
        'https://public.example.test/',
        static fn(): array => ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'error' => null, 'timed_out' => false, 'oversized' => false],
        $publicDns
    );
    p3Check('SEC-01: Valid public URL succeeds and reports embeddable=true',
        $okPreview['http_status'] === 200 && !empty($okPreview['payload']['embeddable']) && ($okPreview['payload']['url'] ?? '') === 'https://public.example.test/');

    // 2. Private IPv4, loopback, metadata, CGNAT, and private IPv6 blocked
    $blockedTargets = [
        'http://127.0.0.1/',
        'http://localhost/',
        'http://10.0.0.1/',
        'http://172.16.0.5/',
        'http://192.168.1.10/',
        'http://169.254.169.254/latest/meta-data/',
        'http://100.64.0.1/',
        'http://[::1]/',
        'http://[fc00::1]/',
        'http://[fe80::1]/',
        'http://[::ffff:127.0.0.1]/',
        'http://rebinding.example.test/',
    ];
    $allBlocked = true;
    $blockedFailDetail = '';
    foreach ($blockedTargets as $bUrl) {
        $calledFetcher = false;
        $res = PreviewUrlGuard::inspectUrl(
            $bUrl,
            static function () use (&$calledFetcher): array {
                $calledFetcher = true;
                return ['status' => 200, 'headers' => [], 'error' => null, 'timed_out' => false, 'oversized' => false];
            },
            $publicDns
        );
        if ($calledFetcher || !empty($res['payload']['embeddable'])) {
            $allBlocked = false;
            $blockedFailDetail = "Failed to block {$bUrl}";
            break;
        }
    }
    p3Check('SEC-01: Localhost, private IPv4/IPv6, metadata, CGNAT, and mixed-DNS targets rejected before connecting', $allBlocked, $blockedFailDetail);

    // 3. Bad schemes, embedded credentials, and non-HTTP/HTTPS ports rejected
    $badUrlCases = [
        'file:///etc/passwd',
        'ftp://public.example.test/file',
        'gopher://127.0.0.1:6379/_INFO',
        'javascript:alert(1)',
        'https://user:pass@public.example.test/',
        'https://public.example.test:6379/',
    ];
    $badSchemesOk = true;
    $badSchemeDetail = '';
    foreach ($badUrlCases as $badU) {
        $calledFetcher = false;
        $res = PreviewUrlGuard::inspectUrl(
            $badU,
            static function () use (&$calledFetcher): array {
                $calledFetcher = true;
                return ['status' => 200, 'headers' => [], 'error' => null, 'timed_out' => false, 'oversized' => false];
            },
            $publicDns
        );
        if ($calledFetcher || $res['http_status'] !== 400 || ($res['payload']['success'] ?? true) !== false) {
            $badSchemesOk = false;
            $badSchemeDetail = "Unexpected response for {$badU}: " . json_encode($res);
            break;
        }
    }
    p3Check('SEC-01: Non-HTTP(S) schemes, userinfo, and disallowed ports rejected with 400 before connecting', $badSchemesOk, $badSchemeDetail);

    // 4. Redirect to private/internal IP or file:// blocked on every hop
    $hopCountPriv = 0;
    $redirToPrivate = PreviewUrlGuard::inspectUrl(
        'https://public.example.test/start',
        static function (array $target) use (&$hopCountPriv): array {
            $hopCountPriv++;
            return ['status' => 302, 'headers' => ['location' => 'http://127.0.0.1/admin'], 'error' => null, 'timed_out' => false, 'oversized' => false];
        },
        $publicDns
    );
    $redirChainBlocked = PreviewUrlGuard::inspectUrl(
        'https://public.example.test/hop1',
        static function (array $target): array {
            if (str_contains($target['url'], '/hop1')) {
                return ['status' => 302, 'headers' => ['location' => 'https://cdn.example.test/hop2'], 'error' => null, 'timed_out' => false, 'oversized' => false];
            }
            return ['status' => 301, 'headers' => ['location' => 'http://169.254.169.254/latest/meta-data/'], 'error' => null, 'timed_out' => false, 'oversized' => false];
        },
        $publicDns
    );
    $redirLimitExceeded = PreviewUrlGuard::inspectUrl(
        'https://public.example.test/r0',
        static fn(): array => ['status' => 302, 'headers' => ['location' => 'https://cdn.example.test/next'], 'error' => null, 'timed_out' => false, 'oversized' => false],
        $publicDns
    );
    p3Check('SEC-01: Redirect-to-private (hop 1 & hop 2) and >3 redirect hops blocked cleanly',
        $hopCountPriv === 1
        && empty($redirToPrivate['payload']['embeddable'])
        && empty($redirChainBlocked['payload']['embeddable'])
        && str_contains((string) ($redirLimitExceeded['payload']['reason'] ?? ''), 'Too many redirects'));

    // 5. Timeout & oversized response handling
    $timedOutRes = PreviewUrlGuard::inspectUrl(
        'https://public.example.test/slow',
        static fn(): array => ['status' => 0, 'headers' => [], 'error' => 'timeout', 'timed_out' => true, 'oversized' => false],
        $publicDns
    );
    $oversizedRes = PreviewUrlGuard::inspectUrl(
        'https://public.example.test/huge',
        static fn(): array => ['status' => 200, 'headers' => [], 'error' => null, 'timed_out' => false, 'oversized' => true],
        $publicDns
    );
    // Live HTTP check against preview-site.php (unauth 401 + auth private IP blocked)
    $unauthPrev = p3Http("{$baseUrl}/api/channels/widget/preview-site.php?url=https%3A%2F%2Fexample.com");
    $authLocalPrev = p3Http("{$baseUrl}/api/channels/widget/preview-site.php?url=http%3A%2F%2F127.0.0.1%2F", 'GET', null, [], $tenants['A']['cookieFile']);
    $authBadScheme = p3Http("{$baseUrl}/api/channels/widget/preview-site.php?url=file%3A%2F%2F%2Fetc%2Fpasswd", 'GET', null, [], $tenants['A']['cookieFile']);
    p3Check('SEC-01: Timeout/oversized handled generically + live preview-site.php enforces auth (401), private-IP block, and scheme rejection (400)',
        empty($timedOutRes['payload']['embeddable'])
        && str_contains((string) ($timedOutRes['payload']['reason'] ?? ''), 'timed out')
        && empty($oversizedRes['payload']['embeddable'])
        && str_contains((string) ($oversizedRes['payload']['reason'] ?? ''), 'size limit')
        && $unauthPrev['code'] === 401
        && ($authLocalPrev['json']['embeddable'] ?? true) === false
        && $authBadScheme['code'] === 400);

    // -------------------------------------------------------------------------
    // SECTION 2: SEC-03 (Instagram Webhook HMAC Hardening)
    // -------------------------------------------------------------------------
    echo "\n[SEC-03] Testing Instagram Webhook HMAC Verification...\n";

    $adapter = new InstagramAdapter();
    $sampleBody = '{"object":"instagram","entry":[]}';
    $fakeIntegration = [
        'credentials_decrypted' => [
            'app_secret' => 'cred_only_secret_123',
            'verify_token' => 'verify_token_not_hmac_secret',
        ],
        'webhook_secret_decrypted' => 'legacy_webhook_secret_not_hmac',
    ];

    putenv('META_APP_SECRET=unit_meta_secret_abc');
    putenv('INSTAGRAM_APP_SECRET=');
    $validSig = 'sha256=' . hash_hmac('sha256', $sampleBody, 'unit_meta_secret_abc');
    $credSig = 'sha256=' . hash_hmac('sha256', $sampleBody, 'cred_only_secret_123');
    $verifyTokSig = 'sha256=' . hash_hmac('sha256', $sampleBody, 'verify_token_not_hmac_secret');

    $unitValid = $adapter->verifyWebhookSignature(['x-hub-signature-256' => $validSig], $sampleBody, $fakeIntegration);
    $unitRejectsCredOverride = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $credSig], $sampleBody, $fakeIntegration);
    $unitRejectsVerifyTok = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $verifyTokSig], $sampleBody, $fakeIntegration);
    $unitRejectsEmpty = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $validSig], '', $fakeIntegration);
    $unitRejectsMalformed = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => 'sha256='], $sampleBody, $fakeIntegration);

    // Conflicting META_APP_SECRET vs INSTAGRAM_APP_SECRET must fail closed!
    putenv('INSTAGRAM_APP_SECRET=different_ig_secret_xyz');
    $conflictResolved = InstagramAdapter::resolveAppSecret($fakeIntegration);
    $conflictRejected = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $validSig], $sampleBody, $fakeIntegration);

    // Missing all secrets must fail closed!
    putenv('META_APP_SECRET=');
    putenv('INSTAGRAM_APP_SECRET=');
    $missingRejected = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $validSig], $sampleBody, []);

    // Restore server META_APP_SECRET env
    if ($savedMetaEnv !== false) {
        putenv('META_APP_SECRET=' . $savedMetaEnv);
    }
    if ($savedIgEnv !== false) {
        putenv('INSTAGRAM_APP_SECRET=' . $savedIgEnv);
    }

    p3Check('SEC-03: InstagramAdapter verifies raw-body HMAC fail-closed and rejects verify_token, conflicting secrets, and missing secrets',
        $unitValid && $unitRejectsCredOverride && $unitRejectsVerifyTok && $unitRejectsEmpty && $unitRejectsMalformed
        && !empty($conflictResolved['ambiguous']) && $conflictRejected && $missingRejected);

    // Live HTTP webhook ordering & challenge tests
    $envMeta = trim((string) Config::get('META_APP_SECRET', ''));
    $malformedRaw = '{broken_json_payload';
    $nonIgRaw = json_encode(['object' => 'page', 'entry' => []]);

    $igNoHdr = p3Http("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $malformedRaw, ['Content-Type: application/json']);
    $igBadHdr = p3Http("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $malformedRaw, ['Content-Type: application/json', 'X-Hub-Signature-256: md5=1234']);
    $igBadSigMalformed = p3Http("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $malformedRaw, ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=deadbeef']);
    $igBadSigNonIg = p3Http("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $nonIgRaw, ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=deadbeef']);
    $igMalformedGoodSigOk = true;
    $igNonIgGoodSigOk = true;
    if ($envMeta !== '') {
        $goodMalformedSig = 'sha256=' . hash_hmac('sha256', $malformedRaw, $envMeta);
        $goodNonIgSig = 'sha256=' . hash_hmac('sha256', (string) $nonIgRaw, $envMeta);
        $resM = p3Http("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $malformedRaw, ['Content-Type: application/json', "X-Hub-Signature-256: {$goodMalformedSig}"]);
        $resN = p3Http("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', (string) $nonIgRaw, ['Content-Type: application/json', "X-Hub-Signature-256: {$goodNonIgSig}"]);
        $igMalformedGoodSigOk = ($resM['code'] === 400);
        $igNonIgGoodSigOk = ($resN['code'] === 200 && ($resN['json']['status'] ?? '') === 'ignored');
    }

    $envVerify = trim((string) Config::get('META_WEBHOOK_VERIFY_TOKEN', ''));
    $getBadChallenge = p3Http("{$baseUrl}/api/channels/instagram/webhook.php?hub.mode=subscribe&hub.verify_token=wrong_verify_tok&hub.challenge=chk_123");
    $getOkChallenge = $envVerify !== ''
        ? p3Http("{$baseUrl}/api/channels/instagram/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($envVerify) . "&hub.challenge=chk_123")
        : ['code' => 200, 'raw' => 'chk_123'];

    p3Check('SEC-03: Live instagram/webhook.php verifies HMAC BEFORE JSON parsing, fails closed on bad/missing signatures, and keeps GET challenge working',
        $igNoHdr['code'] === 401
        && $igBadHdr['code'] === 401
        && $igBadSigMalformed['code'] === 403
        && $igBadSigNonIg['code'] === 403
        && $igMalformedGoodSigOk
        && $igNonIgGoodSigOk
        && $getBadChallenge['code'] === 403
        && $getOkChallenge['code'] === 200 && $getOkChallenge['raw'] === 'chk_123');

    // -------------------------------------------------------------------------
    // SECTION 3: SEC-04 (Forms API Exception Leakage)
    // -------------------------------------------------------------------------
    echo "\n[SEC-04] Testing Forms API Error & Exception Safety...\n";

    $formEndpoints = [
        __DIR__ . '/../public/api/forms/index.php',
        __DIR__ . '/../public/api/forms/save.php',
        __DIR__ . '/../public/api/forms/versions.php',
        __DIR__ . '/../public/api/forms/submit.php',
    ];
    $noRawLeakInCode = true;
    foreach ($formEndpoints as $ep) {
        $src = (string) file_get_contents($ep);
        if (preg_match('/echo\s+json_encode\([^;]*\$e->getMessage\(/i', $src)
            || preg_match('/echo\s+json_encode\([^;]*getTrace/i', $src)
            || !str_contains($src, "ini_set('display_errors', '0')")) {
            $noRawLeakInCode = false;
        }
    }

    $badSubmitJson = p3Http("{$baseUrl}/api/forms/submit.php", 'POST', '{invalid_json', ['Content-Type: application/json']);
    $badSubmitVal = p3Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $tenants['A']['apiKey'],
        'form_id' => 99999999,
        'data' => ['email' => 'not-an-email'],
    ]);
    $crossOrgFormRead = p3Http("{$baseUrl}/api/forms/index.php?bot_id=" . $tenants['B']['botId'], 'GET', null, [], $tenants['A']['cookieFile']);
    $crossOrgVersions = p3Http("{$baseUrl}/api/forms/versions.php?bot_id=" . $tenants['B']['botId'], 'GET', null, [], $tenants['A']['cookieFile']);
    $combinedErrBodies = $badSubmitJson['raw'] . $badSubmitVal['raw'] . $crossOrgFormRead['raw'] . $crossOrgVersions['raw'];
    $hasInternalTrace = preg_match('/SQLSTATE|PDOException|Stack trace|\/var\/www|D:\\\\projects/i', $combinedErrBodies) === 1;

    p3Check('SEC-04: Forms endpoints suppress display_errors, never echo raw exceptions/traces, and return clean JSON errors with proper HTTP status',
        $noRawLeakInCode
        && $badSubmitJson['code'] === 400
        && in_array($badSubmitVal['code'], [404, 422], true)
        && $crossOrgFormRead['code'] === 403
        && $crossOrgVersions['code'] === 403
        && !$hasInternalTrace);

    // -------------------------------------------------------------------------
    // SECTION 4: SEC-05 (Telegram Webhook Security)
    // -------------------------------------------------------------------------
    echo "\n[SEC-05] Testing Telegram Webhook Secret-Token Security...\n";

    $tgBotTokenA = 'mock_p3_tg_tok_a_' . $suffix;
    $tgSecretA = 'p3_tg_sec_a_' . $suffix;
    $tgBadUrlSave = p3Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $tenants['A']['botId'],
        'webhook_url' => 'https://example.test/api/channels/telegram/webhook.php?token=' . $tgBotTokenA,
        'credentials' => ['bot_token' => $tgBotTokenA, 'secret_token' => $tgSecretA],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookieFile']);

    $tgSaveA = p3Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $tenants['A']['botId'],
        'webhook_url' => 'https://example.test/api/channels/telegram/webhook.php',
        'credentials' => ['bot_token' => $tgBotTokenA, 'secret_token' => $tgSecretA],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookieFile']);

    $tgSampleUpdate = [
        'update_id' => 910001,
        'message' => [
            'message_id' => 11,
            'chat' => ['id' => '55110022', 'type' => 'private'],
            'from' => ['id' => '55110022', 'first_name' => 'TG', 'last_name' => 'Tester'],
            'text' => 'hello',
        ],
    ];

    // Missing header (even with ?token=bot_token or ?token=secret_token or malformed JSON) must return 401 BEFORE parsing
    $tgMissingHdr = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', $tgSampleUpdate);
    $tgMissingHdrMalformed = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', '{bad-json', ['Content-Type: application/json']);
    $tgQueryBotTok = p3Http("{$baseUrl}/api/channels/telegram/webhook.php?token=" . urlencode($tgBotTokenA), 'POST', $tgSampleUpdate);
    $tgQuerySecTok = p3Http("{$baseUrl}/api/channels/telegram/webhook.php?token=" . urlencode($tgSecretA), 'POST', $tgSampleUpdate);

    // Passing bot_token inside X-Telegram-Bot-Api-Secret-Token must fail with 403!
    $tgBotTokAsHeader = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', $tgSampleUpdate, ["X-Telegram-Bot-Api-Secret-Token: {$tgBotTokenA}"]);
    // Wrong secret on malformed JSON must return 403 BEFORE json_decode (not 400)
    $tgWrongHdrMalformed = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', '{bad-json', ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: wrong_tg_secret']);

    // Valid secret on malformed JSON -> 400; valid secret on non-message -> 200; valid secret on update -> 200 queued for Org A only
    $tgValidHdrMalformed = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', '{bad-json', ['Content-Type: application/json', "X-Telegram-Bot-Api-Secret-Token: {$tgSecretA}"]);
    $tgValidEmptyUpd = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', ['update_id' => 910002], ["X-Telegram-Bot-Api-Secret-Token: {$tgSecretA}"]);
    $tgValidMsg = p3Http("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', $tgSampleUpdate, ["X-Telegram-Bot-Api-Secret-Token: {$tgSecretA}"]);

    $jobOrgStmt = $pdo->prepare('SELECT organization_id, channel_integration_id, payload FROM channel_jobs WHERE dedup_key = ? LIMIT 1');
    $jobOrgStmt->execute(['tg:' . $tenants['A']['orgId'] . ':tg_upd_910001']);
    $tgJobRow = $jobOrgStmt->fetch(PDO::FETCH_ASSOC);
    $tgJobPayload = $tgJobRow ? (json_decode((string) ($tgJobRow['payload'] ?? '{}'), true) ?: []) : [];

    $tgStatusA = p3Http("{$baseUrl}/api/channels/telegram/status.php", 'GET', null, [], $tenants['A']['cookieFile']);
    $tgConfigReadB = p3Http("{$baseUrl}/api/channels/config.php", 'GET', null, [], $tenants['B']['cookieFile']);
    $noSecretLeak = !str_contains($tgStatusA['raw'], $tgBotTokenA)
        && !str_contains($tgStatusA['raw'], $tgSecretA)
        && !str_contains((string) ($tgStatusA['json']['webhook_url'] ?? ''), '?token=')
        && !str_contains((string) ($tgSaveA['json']['webhook_url'] ?? ''), '?token=')
        && !str_contains($tgConfigReadB['raw'], $tgBotTokenA)
        && !str_contains($tgConfigReadB['raw'], $tgSecretA);

    p3Check('SEC-05: config.php rejects ?token= in Telegram webhook URL & webhook authenticates X-Telegram-Bot-Api-Secret-Token pre-parse',
        $tgBadUrlSave['code'] === 422
        && $tgSaveA['code'] === 200
        && $tgMissingHdr['code'] === 401
        && $tgMissingHdrMalformed['code'] === 401
        && $tgQueryBotTok['code'] === 401
        && $tgQuerySecTok['code'] === 401
        && $tgBotTokAsHeader['code'] === 403
        && $tgWrongHdrMalformed['code'] === 403
        && $tgValidHdrMalformed['code'] === 400
        && $tgValidEmptyUpd['code'] === 200 && !empty($tgValidEmptyUpd['json']['ok'])
        && $tgValidMsg['code'] === 200 && !empty($tgValidMsg['json']['queued']),
        'codes=' . json_encode([$tgBadUrlSave['code'], $tgSaveA['code'], $tgMissingHdr['code'], $tgQueryBotTok['code'], $tgBotTokAsHeader['code'], $tgWrongHdrMalformed['code'], $tgValidHdrMalformed['code'], $tgValidMsg['code']]));

    p3Check('SEC-05: Telegram webhook preserves strict org/bot isolation and exposes zero secrets in URLs/responses',
        $tgJobRow
        && (int) $tgJobRow['organization_id'] === $tenants['A']['orgId']
        && (int) ($tgJobPayload['bot_id'] ?? 0) === $tenants['A']['botId']
        && $noSecretLeak);

    // -------------------------------------------------------------------------
    // SECTION 5: SEC-07 (UTC Timezone Consistency)
    // -------------------------------------------------------------------------
    echo "\n[SEC-07] Testing UTC Consistency Across DB, OAuthState, Queue, LeadDedup & UI...\n";

    $tzRow = $pdo->query("SELECT @@session.time_zone AS stz, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS diff")->fetch(PDO::FETCH_ASSOC);
    $dbIsUtc = ($tzRow['stz'] ?? '') === '+00:00' && ($tzRow['diff'] ?? '') === '00:00:00';

    // Simulate a non-UTC server/session timezone (+05:30) on a separate PDO connection
    $host = Config::get('DB_HOST', 'mysql');
    $port = Config::getInt('DB_PORT', 3306);
    $database = Config::get('DB_DATABASE', 'chatbot');
    $username = Config::get('DB_USERNAME', 'chatbot_user');
    $password = Config::get('DB_PASSWORD', 'chatbot_password');
    $shiftedPdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $shiftedPdo->exec("SET time_zone = '+05:30'");

    // Create + consume OAuth state on +05:30 shifted session: valid 120s state MUST NOT be purged as expired,
    // and consumed_at MUST match UTC_TIMESTAMP (within 10s of gmdate), not local +05:30!
    $stCreated = OAuthStateService::createState($shiftedPdo, $tenants['A']['orgId'], $tenants['A']['userId'], $tenants['A']['botId'], 'instagram', null, [], false, 120);
    $stConsumed = OAuthStateService::consumeState($shiftedPdo, $stCreated['state'], $tenants['A']['orgId'], 'instagram');
    $utcNowTs = time();
    $consumedTs = $stConsumed ? strtotime((string) $stConsumed['consumed_at'] . ' UTC') : 0;
    $oauthUtcOk = $stConsumed !== null && abs($consumedTs - $utcNowTs) <= 15;

    // ChannelQueueService: stale lock UTC check + markCompleted UTC check on +05:30 shifted session
    $enqUtc = ChannelQueueService::enqueue($shiftedPdo, 'telegram', 'inbound_message', ['test' => 1], 'p3_utc_job_' . $suffix, $tenants['A']['orgId'], null, null);
    $jid = (int) $enqUtc['job_id'];
    // Set locked_at to 10 minutes ago UTC -> must count as stuck even on +05:30 session!
    $shiftedPdo->prepare("UPDATE channel_jobs SET status = 'running', locked_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE id = ?")->execute([$jid]);
    $statsShifted = ChannelQueueService::getHealthStats($shiftedPdo);
    ChannelQueueService::markCompleted($shiftedPdo, $jid);
    $compAt = (string) $shiftedPdo->query("SELECT completed_at FROM channel_jobs WHERE id = {$jid}")->fetchColumn();
    $compDiff = abs(strtotime($compAt . ' UTC') - time());
    $queueUtcOk = ((int) ($statsShifted['stuck'] ?? 0) >= 1) && $compDiff <= 15;

    // LeadCaptureService dedup UTC check on +05:30 shifted session
    $pdo->prepare("INSERT INTO lead_forms (organization_id, bot_id, title, fields, version, status) VALUES (?, ?, 'UTC Test Form', '[]', 1, 'published')")
        ->execute([$tenants['A']['orgId'], $tenants['A']['botId']]);
    $utcFormId = (int) $pdo->lastInsertId();
    $fpTest = hash('sha256', 'utc_fp_' . $suffix);
    $leadTest = LeadCaptureService::captureLead($shiftedPdo, [
        'organization_id' => $tenants['A']['orgId'],
        'bot_id' => $tenants['A']['botId'],
        'name' => 'UTC Tester',
        'form_id' => $utcFormId,
        'form_version' => 1,
        'submission_data' => ['name' => 'UTC Tester'],
        'submission_token' => 'tok_utc_' . $suffix,
        'payload_fingerprint' => $fpTest,
        'client_ip' => '198.51.100.10',
        'user_agent' => 'Phase3Test',
    ]);
    $replayBlockedOnShifted = !LeadCaptureService::claimSubmissionDedupLock($shiftedPdo, $tenants['A']['botId'], $utcFormId, '', $fpTest);

    p3Check('SEC-07: Database session uses +00:00 and OAuthState/ChannelQueue/LeadCapture UTC comparisons remain accurate even on +05:30 session',
        $dbIsUtc && $oauthUtcOk && $queueUtcOk && !empty($leadTest['submission_id']) && $replayBlockedOnShifted,
        json_encode(['dbIsUtc' => $dbIsUtc, 'oauthUtcOk' => $oauthUtcOk, 'queueUtcOk' => $queueUtcOk, 'replayBlocked' => $replayBlockedOnShifted]));

    // Check JS formatDateTime UTC -> browser local display normalization
    $channelsJsSrc = (string) file_get_contents(__DIR__ . '/../public/dashboard/channels/js/channels.js');
    $leadsJsSrc = (string) file_get_contents(__DIR__ . '/../public/dashboard/leads/js/leads.js');
    $jsDisplaysUtc = str_contains($channelsJsSrc, "if (!/(Z|[+-]\\d{2}:?\\d{2})$/i.test(iso))")
        && str_contains($leadsJsSrc, "if (!/(Z|[+-]\\d{2}:?\\d{2})$/i.test(iso))");
    p3Check('SEC-07: Frontend presentation-layer formatDateTime() normalizes UTC SQL strings with Z before browser timezone conversion', $jsDisplaysUtc);

} catch (Throwable $e) {
    $failed++;
    echo '  [FATAL] Unhandled exception in Phase 3 suite: ' . $e->getMessage() . "\n";
} finally {
    if ($savedMetaEnv !== false) {
        putenv('META_APP_SECRET=' . $savedMetaEnv);
    }
    if ($savedIgEnv !== false) {
        putenv('INSTAGRAM_APP_SECRET=' . $savedIgEnv);
    }
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($orgIds as $oid) {
        $oid = (int) $oid;
        foreach ([
            'DELETE FROM lead_form_submissions WHERE organization_id = ?',
            'DELETE FROM lead_form_versions WHERE form_id IN (SELECT id FROM lead_forms WHERE organization_id = ?)',
            'DELETE FROM lead_forms WHERE organization_id = ?',
            'DELETE FROM leads WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM contacts WHERE organization_id = ?',
            'DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM channel_jobs WHERE organization_id = ?',
            'DELETE FROM channel_webhook_events WHERE organization_id = ?',
            'DELETE FROM channel_oauth_states WHERE organization_id = ?',
            'DELETE FROM channel_integrations WHERE organization_id = ?',
            'DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM bots WHERE organization_id = ?',
            'DELETE FROM organization_subscriptions WHERE organization_id = ?',
            'DELETE FROM organization_members WHERE organization_id = ?',
            'DELETE FROM organizations WHERE id = ?',
        ] as $sql) {
            try {
                $pdo->prepare($sql)->execute([$oid]);
            } catch (Throwable $ignore) {
            }
        }
    }
    foreach ($userIds as $uid) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $uid]);
        } catch (Throwable $ignore) {
        }
    }
    $loopback = '127.0.0.1';
    $dockerBridge = '172.17.0.1';
    RateLimiter::reset('ig_webhook:' . $loopback);
    RateLimiter::reset('ig_webhook:' . $dockerBridge);
    RateLimiter::reset('tg_webhook:' . $loopback);
    RateLimiter::reset('tg_webhook:' . $dockerBridge);
}

echo "\n================================================================\n";
echo "PHASE 3 SECURITY RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
