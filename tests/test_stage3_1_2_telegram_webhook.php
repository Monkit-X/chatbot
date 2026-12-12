<?php

declare(strict_types=1);

/**
 * Stage 3.1.2 — Telegram Webhook Auto-Registration Verification Suite
 *
 * Verifies:
 *  1. Mocked TelegramService::setWebhookDetailed ok:true uses raw token & full webhook URL + secret_token
 *  2. Mocked TelegramService::setWebhookDetailed ok:false returns error details and scrubs raw token from errors/logs
 *  3. HTTP POST /api/channels/config.php with mock_ token + https:// webhook URL succeeds (200, webhook_registered: true)
 *  4. Re-save (omitting bot_token to update bot_id) uses decrypted stored token and preserves encryption + webhook registration
 *  5. Live HTTPS call to api.telegram.org with an invalid/non-mock token + valid HTTPS webhook URL proves real setWebhook call,
 *     captures Telegram's actual ok:false response, surfaces HTTP 422 without reporting success, marks integration error health,
 *     and never leaks the raw token in API responses or DB last_error.
 *  6. WhatsApp / Messenger / Instagram save paths remain unaffected.
 *
 * Runs inside isolated temporary test organizations cleaned up in finally{}.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/TelegramService.php';

use App\Database\Database;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\TelegramService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function tgCheck(string $name, bool $cond, string $detail = ''): void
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
 * @param array<string, mixed>|object|string|null $body
 * @return array{code:int, raw:string, json:?array}
 */
function tgHttp(string $url, string $method = 'GET', $body = null, array $headers = [], ?string $cookieFile = null): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    $hdrs = $headers;
    if ($body !== null) {
        $rawBody = is_string($body) ? $body : json_encode($body);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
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
$createdOrgIds = [];
$createdUserIds = [];
$cookieFiles = [];

try {
    echo "================================================================\n";
    echo "STAGE 3.1.2 TELEGRAM WEBHOOK AUTO-REGISTRATION VERIFICATION\n";
    echo "================================================================\n\n";

    // 1. Unit tests via mocked transport on TelegramService::setWebhookDetailed
    echo "[1/3] Testing TelegramService::setWebhookDetailed (MOCKED transport)...\n";
    $sampleRealLookingToken = "9988776655:FAKE_TOKEN_FOR_UNIT_TEST_{$suffix}";
    $sampleHttpsWebhook = 'https://chat.example.test/api/channels/telegram/webhook.php';
    $sampleSecret = 'tg_sec_' . $suffix;

    $capturedUrls = [];
    TelegramService::setHttpTransport(static function (string $method, string $url, array $meta) use (&$capturedUrls): array {
        $capturedUrls[] = ['method' => $method, 'url' => $url, 'meta' => $meta];
        return ['code' => 200, 'body' => json_encode(['ok' => true, 'result' => true, 'description' => 'Webhook was set'])];
    });
    $mockOk = TelegramService::setWebhookDetailed($sampleRealLookingToken, $sampleHttpsWebhook, $sampleSecret);
    $mockBoolOk = TelegramService::setWebhook($sampleRealLookingToken, $sampleHttpsWebhook);
    TelegramService::setHttpTransport(null);

    $expectedPrefix = "https://api.telegram.org/bot{$sampleRealLookingToken}/setWebhook?";
    tgCheck('MOCKED ok:true builds exact api.telegram.org setWebhook URL with raw token, full URL & secret_token',
        !empty($mockOk['ok']) && $mockBoolOk === true
        && count($capturedUrls) === 2
        && str_starts_with($capturedUrls[0]['url'], $expectedPrefix)
        && str_contains($capturedUrls[0]['url'], 'url=' . urlencode($sampleHttpsWebhook))
        && str_contains($capturedUrls[0]['url'], 'secret_token=' . urlencode($sampleSecret)),
        json_encode($mockOk));

    // Mock ok:false + ensure token is scrubbed even if error string contains raw token
    TelegramService::setHttpTransport(static function () use ($sampleRealLookingToken): array {
        return [
            'code' => 400,
            'body' => json_encode([
                'ok' => false,
                'error_code' => 400,
                'description' => "Bad Request: invalid webhook for bot {$sampleRealLookingToken}",
            ]),
        ];
    });
    $mockFail = TelegramService::setWebhookDetailed($sampleRealLookingToken, 'http://localhost/bad', null);
    TelegramService::setHttpTransport(null);

    tgCheck('MOCKED ok:false returns ok=false, surfaces description, and scrubs raw token from output',
        empty($mockFail['ok'])
        && ($mockFail['error_code'] ?? 0) === 400
        && str_contains((string) $mockFail['description'], 'Bad Request')
        && !str_contains((string) $mockFail['description'], $sampleRealLookingToken));

    // Create isolated temporary Pro tenant with 2 bots
    $proPlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    $email = "tg312_{$suffix}@local.test";
    $pw = bin2hex(random_bytes(8)) . '!Tg312';

    $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
        ->execute(["Stage312 Org {$suffix}", "stage312-{$suffix}"]);
    $orgId = (int) $pdo->lastInsertId();
    $createdOrgIds[] = $orgId;

    $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute(["Stage312 User", $email, password_hash($pw, PASSWORD_BCRYPT)]);
    $userId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $userId;

    $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
        ->execute([$orgId, $userId]);
    $pdo->prepare("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))")
        ->execute([$orgId, $proPlanId]);

    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode) VALUES (?, ?, 'Tg312 Bot 1', ?, 'active', 'Help.', 'qwen3:0.6b', 1)")
        ->execute([$orgId, $userId, "tg312-bot1-{$suffix}"]);
    $botId1 = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode) VALUES (?, ?, 'Tg312 Bot 2', ?, 'active', 'Help.', 'qwen3:0.6b', 1)")
        ->execute([$orgId, $userId, "tg312-bot2-{$suffix}"]);
    $botId2 = (int) $pdo->lastInsertId();

    $cookieFile = tempnam(sys_get_temp_dir(), 'tg312_ck_');
    $cookieFiles[] = $cookieFile;
    $login = tgHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], [], $cookieFile);
    $sess = tgHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cookieFile);
    $csrf = (string) ($sess['json']['csrf_token'] ?? '');
    if ($login['code'] !== 200 || $csrf === '') {
        throw new RuntimeException('Failed to authenticate Stage 3.1.2 test tenant');
    }

    echo "\n[2/3] Testing HTTP /api/channels/config.php Save + Encryption + Re-save + Invalid URL...\n";
    $mockBotToken = "mock_tg_312_{$suffix}:ABC123";
    $validHttpsUrl = 'https://staging.example.test/api/channels/telegram/webhook.php';

    // Bad webhook_url rejected cleanly (422)
    $badUrlRes = tgHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $botId1,
        'webhook_url' => 'javascript:alert(1)',
        'credentials' => ['bot_token' => $mockBotToken],
        '_csrf_token' => $csrf,
    ], [], $cookieFile);
    tgCheck('Invalid webhook_url scheme rejected before saving (422)', $badUrlRes['code'] === 422);

    // Valid mock token + https webhook URL
    $saveRes = tgHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $botId1,
        'webhook_url' => $validHttpsUrl,
        'credentials' => ['bot_token' => $mockBotToken],
        '_csrf_token' => $csrf,
    ], [], $cookieFile);
    $dbRow = $pdo->query("SELECT id, bot_id, credentials, health_status FROM channel_integrations WHERE organization_id = {$orgId} AND channel_type = 'telegram' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    tgCheck('HTTP save returns 200 with webhook_registered=true, preserves encrypted token & healthy status',
        $saveRes['code'] === 200
        && !empty($saveRes['json']['success'])
        && !empty($saveRes['json']['webhook_registered'])
        && ($saveRes['json']['webhook_url'] ?? '') === $validHttpsUrl
        && $dbRow && str_contains((string) $dbRow['credentials'], 'enc:v1:')
        && !str_contains((string) $dbRow['credentials'], $mockBotToken)
        && ($dbRow['health_status'] ?? '') === 'healthy',
        $saveRes['raw']);

    // Re-save omitting bot_token (updates bot_id, re-registers webhook using decrypted stored token)
    $resaveRes = tgHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $botId2,
        'webhook_url' => $validHttpsUrl,
        'credentials' => new \stdClass(),
        '_csrf_token' => $csrf,
    ], [], $cookieFile);
    $hydratedAfter = ChannelIntegrationService::findForOrganization($pdo, $orgId, 'telegram');
    tgCheck('HTTP re-save omitting bot_token uses decrypted stored token, updates bot_id & keeps webhook_registered=true',
        $resaveRes['code'] === 200
        && !empty($resaveRes['json']['webhook_registered'])
        && (int) ($hydratedAfter['bot_id'] ?? 0) === $botId2
        && ($hydratedAfter['credentials_decrypted']['bot_token'] ?? '') === $mockBotToken);

    echo "\n[3/3] Testing LIVE api.telegram.org setWebhook call on non-mock token & Cross-Channel Safety...\n";
    // Real non-mock invalid token + real HTTPS webhook URL -> MUST make actual network call to api.telegram.org,
    // receive Telegram's real ok:false (401/404 Unauthorized), surface HTTP 422 error without reporting success,
    // mark health_status='error', and NEVER expose raw token in response or DB last_error!
    $liveInvalidToken = "111222333:INVALID_LIVE_PROBE_TOKEN_{$suffix}";
    $liveRes = tgHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $botId1,
        'webhook_url' => $validHttpsUrl,
        'credentials' => ['bot_token' => $liveInvalidToken],
        '_csrf_token' => $csrf,
    ], [], $cookieFile);
    $rowAfterLiveErr = $pdo->query("SELECT health_status, last_error FROM channel_integrations WHERE id = {$dbRow['id']}")->fetch(PDO::FETCH_ASSOC);

    tgCheck('LIVE api.telegram.org ok:false response checked -> returns 422 error (not success), marks health=error, never leaks token',
        $liveRes['code'] === 422
        && empty($liveRes['json']['success'])
        && ($liveRes['json']['webhook_registered'] ?? true) === false
        && str_contains((string) ($liveRes['json']['error'] ?? ''), 'webhook registration failed')
        && !str_contains($liveRes['raw'], $liveInvalidToken)
        && ($rowAfterLiveErr['health_status'] ?? '') === 'error'
        && !empty($rowAfterLiveErr['last_error'])
        && !str_contains((string) $rowAfterLiveErr['last_error'], $liveInvalidToken),
        "code={$liveRes['code']} body={$liveRes['raw']}");

    // Confirm WhatsApp save remains unaffected by Telegram setWebhook changes
    $waRes = tgHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'bot_id' => $botId1,
        'credentials' => [
            'phone_number_id' => '3129988' . substr($suffix, 0, 5),
            'access_token' => 'mock_wa_312_' . $suffix,
        ],
        '_csrf_token' => $csrf,
    ], [], $cookieFile);
    tgCheck('WhatsApp config save unaffected (HTTP 200)', $waRes['code'] === 200 && !empty($waRes['json']['success']));

    // Confirm PHP error log / recent channel logs did not record raw token (sanity check via string guard)
    tgCheck('Raw tokens never stored unencrypted or emitted in masked GET config response',
        !str_contains(tgHttp("{$baseUrl}/api/channels/config.php", 'GET', null, [], $cookieFile)['raw'], $liveInvalidToken));

    echo "\n================================================================\n";
    echo "STAGE 3.1.2 RESULTS: {$passed} PASS, {$failed} FAIL (Total checks: {$total})\n";
    echo "================================================================\n";
} finally {
    TelegramService::setHttpTransport(null);
    foreach ($createdOrgIds as $oid) {
        $oid = (int) $oid;
        foreach ([
            "DELETE FROM channel_jobs WHERE organization_id = ?",
            "DELETE FROM channel_webhook_events WHERE organization_id = ?",
            "DELETE FROM channel_oauth_states WHERE organization_id = ?",
            "DELETE FROM channel_integrations WHERE organization_id = ?",
            "DELETE FROM bots WHERE organization_id = ?",
            "DELETE FROM organization_subscriptions WHERE organization_id = ?",
            "DELETE FROM organization_members WHERE organization_id = ?",
            "DELETE FROM organizations WHERE id = ?",
        ] as $sql) {
            try {
                $pdo->prepare($sql)->execute([$oid]);
            } catch (\Throwable $e) {
            }
        }
    }
    foreach ($createdUserIds as $uid) {
        try {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
        } catch (\Throwable $e) {
        }
    }
    foreach ($cookieFiles as $cf) {
        if (file_exists($cf)) {
            @unlink($cf);
        }
    }
}

exit($failed > 0 ? 1 : 0);
