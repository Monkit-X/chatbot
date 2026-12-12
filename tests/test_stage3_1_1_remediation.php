<?php

declare(strict_types=1);

/**
 * Stage 3.1.1 — Messenger Security, 24h Window, OAuth/CSRF & Telegram Save Remediation Suite
 *
 * Tests Areas A, B, C and Part B (Telegram config save regression) using isolated temporary
 * organizations, users, bots, conversations, and KB documents cleaned up in finally{}.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/EmbeddingService.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';
require_once __DIR__ . '/../app/Services/TelegramService.php';

use App\Config\Config;
use App\Database\Database;
use App\Services\Channels\Adapters\MessengerAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\InboundChannelMessage;
use App\Services\Channels\MetaOAuthService;
use App\Services\Channels\OAuthStateService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function remCheck(string $name, bool $cond, string $detail = ''): void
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
 * @param array<string, mixed>|object|string|null $body
 * @return array{code:int, raw:string, json:?array, headers:string}
 */
function remHttp(string $url, string $method = 'GET', $body = null, array $headers = [], ?string $cookieFile = null): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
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
    $hdrSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $rawHeaders = substr($resp, 0, $hdrSize);
    $rawBodyOut = substr($resp, $hdrSize);
    $decoded = json_decode($rawBodyOut, true);
    return [
        'code' => $code,
        'raw' => $rawBodyOut,
        'json' => is_array($decoded) ? $decoded : null,
        'headers' => $rawHeaders,
    ];
}

function remGetHeaderValue(string $rawHeaders, string $headerName): string
{
    $lines = preg_split("/\r\n|\n|\r/", $rawHeaders) ?: [];
    $target = strtolower($headerName) . ':';
    foreach ($lines as $line) {
        if (str_starts_with(strtolower($line), $target)) {
            return trim(substr($line, strlen($target)));
        }
    }
    return '';
}

function makeFbInbound(string $pageId, string $psid, string $mid, string $text, int $ts): InboundChannelMessage
{
    return new InboundChannelMessage(
        channelType: 'messenger',
        providerEventId: $mid,
        externalAccountId: $pageId,
        senderId: $psid,
        senderName: 'Rem Test User',
        senderEmail: null,
        senderPhone: null,
        text: $text,
        threadId: $psid,
        externalMessageId: $mid,
        subject: null,
        timestamp: $ts,
        isEcho: false,
        isAutomatedLoop: false,
        eventType: 'message',
        metadata: [],
        rawPayload: []
    );
}

$suffix = bin2hex(random_bytes(4));
$createdOrgIds = [];
$createdUserIds = [];
$createdBotIds = [];
$cookieFiles = [];
$seededQdrantIds = [];

try {
    $proPlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    if ($proPlanId <= 0) {
        $proPlanId = (int) $pdo->query("SELECT id FROM plans WHERE max_external_channels IS NULL OR max_external_channels >= 4 ORDER BY id DESC LIMIT 1")->fetchColumn();
    }

    $createTenant = static function (string $label, int $planId) use ($pdo, $baseUrl, $suffix, &$createdOrgIds, &$createdUserIds, &$createdBotIds, &$cookieFiles): array {
        $email = "stage311_{$label}_{$suffix}@local.test";
        $pass = bin2hex(random_bytes(8)) . '!Rem311';
        $hash = password_hash($pass, PASSWORD_BCRYPT);

        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage311 {$label} {$suffix}", "stage311-{$label}-{$suffix}"]);
        $orgId = (int) $pdo->lastInsertId();
        $createdOrgIds[] = $orgId;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Stage311 User {$label}", $email, $hash]);
        $userId = (int) $pdo->lastInsertId();
        $createdUserIds[] = $userId;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$orgId, $userId]);

        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))"
        )->execute([$orgId, $planId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode, welcome_message)
             VALUES (?, ?, ?, ?, 'active', 'Answer strictly using KB.', 'qwen3:0.6b', 1, 'Hi!')"
        )->execute([$orgId, $userId, "RemBot {$label}", "rem-bot-{$label}-{$suffix}"]);
        $botId = (int) $pdo->lastInsertId();
        $createdBotIds[] = $botId;

        $cookieFile = tempnam(sys_get_temp_dir(), 'rem311_ck_');
        $cookieFiles[] = $cookieFile;
        $login = remHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pass], [], $cookieFile);
        if ($login['code'] !== 200 || empty($login['json']['success'])) {
            throw new RuntimeException("Login failed for {$label}: HTTP {$login['code']} {$login['raw']}");
        }
        $sess = remHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cookieFile);
        $csrf = (string) ($sess['json']['csrf_token'] ?? '');

        return ['orgId' => $orgId, 'userId' => $userId, 'botId' => $botId, 'cookieFile' => $cookieFile, 'csrf' => $csrf];
    };

    $tenantA = $createTenant('orgA', $proPlanId);
    $tenantB = $createTenant('orgB', $proPlanId);
    $orgA = $tenantA['orgId'];
    $botA = $tenantA['botId'];
    $orgB = $tenantB['orgId'];
    $botB = $tenantB['botId'];

    // Secondary bot inside Org A for bot_id reassignment tests
    $pdo->prepare(
        "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode, welcome_message)
         VALUES (?, ?, ?, ?, 'active', 'Secondary agent.', 'qwen3:0.6b', 1, 'Hi 2!')"
    )->execute([$orgA, $tenantA['userId'], "RemBot orgA Secondary", "rem-bot-orga2-{$suffix}"]);
    $botA2 = (int) $pdo->lastInsertId();
    $createdBotIds[] = $botA2;

    echo "================================================================\n";
    echo "STAGE 3.1.1 REMEDIATION VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    // Seed active Messenger integration for Org A
    $fbPageId = '3119988' . substr($suffix, 0, 6);
    $legacyFbSecret = 'legacy_fb_sec_' . $suffix;
    $fbVerify = 'rem_fb_verify_' . $suffix;
    $fbToken = 'mock_rem_fb_tok_' . $suffix;
    $intFbA = ChannelIntegrationService::saveIntegration(
        $pdo,
        $orgA,
        $botA,
        'messenger',
        [
            'page_id' => $fbPageId,
            'page_name' => 'Remediated Support Page',
            'page_access_token' => $fbToken,
            'access_token' => $fbToken,
            'verify_token' => $fbVerify,
            'app_secret' => $legacyFbSecret,
        ],
        $legacyFbSecret,
        [
            'external_account_id' => $fbPageId,
            'external_account_name' => 'Remediated Support Page',
            'auth_type' => 'oauth2',
            'status' => 'active',
            'config' => ['page_id' => $fbPageId, 'oauth_connected' => true, 'page_webhook_subscribed' => true],
        ]
    );

    echo "[AREA A] Webhook HMAC Security Hardening (8 checks)...\n";
    $envAppSecret = MetaOAuthService::getAppSecret();
    $authoritativeSecret = $envAppSecret !== '' ? $envAppSecret : $legacyFbSecret;
    $samplePayload = json_encode([
        'object' => 'page',
        'entry' => [['id' => $fbPageId, 'messaging' => [[
            'sender' => ['id' => 'rem_psid_' . $suffix],
            'recipient' => ['id' => $fbPageId],
            'timestamp' => time() * 1000,
            'message' => ['mid' => 'rem_hmac_ack_' . $suffix, 'attachments' => [['type' => 'sticker', 'payload' => []]]],
        ]]]],
    ]);
    $validSig = 'sha256=' . hash_hmac('sha256', $samplePayload, $authoritativeSecret);

    // A1: Valid HMAC
    $resA1 = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $samplePayload, ["X-Hub-Signature-256: {$validSig}", 'Content-Type: application/json']);
    remCheck('A1. Valid X-Hub-Signature-256 over raw body accepted (200)', $resA1['code'] === 200, "code={$resA1['code']}");

    // A2: Invalid HMAC (including legacy/different secret when META_APP_SECRET is active)
    $invalidSig = 'sha256=' . hash_hmac('sha256', $samplePayload, 'wrong_secret_' . $suffix);
    $resA2 = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $samplePayload, ["X-Hub-Signature-256: {$invalidSig}", 'Content-Type: application/json']);
    $legacyBlocked = true;
    if ($envAppSecret !== '' && $envAppSecret !== $legacyFbSecret) {
        $legacySig = 'sha256=' . hash_hmac('sha256', $samplePayload, $legacyFbSecret);
        $resLegacy = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $samplePayload, ["X-Hub-Signature-256: {$legacySig}", 'Content-Type: application/json']);
        $legacyBlocked = ($resLegacy['code'] === 403);
    }
    remCheck('A2. Invalid HMAC rejected fail-closed (403) & legacy secret cannot override META_APP_SECRET',
        $resA2['code'] === 403 && $legacyBlocked);

    // A3: Missing signature
    $resA3 = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $samplePayload, ['Content-Type: application/json']);
    remCheck('A3. Missing X-Hub-Signature-256 rejected fail-closed (401)', $resA3['code'] === 401);

    // A4: Malformed signatures
    $resA4a = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $samplePayload, ['X-Hub-Signature-256: sha1=deadbeef', 'Content-Type: application/json']);
    $resA4b = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $samplePayload, ['X-Hub-Signature-256: sha256=', 'Content-Type: application/json']);
    remCheck('A4. Malformed X-Hub-Signature-256 rejected fail-closed (401/403)',
        in_array($resA4a['code'], [401, 403], true) && in_array($resA4b['code'], [401, 403], true));

    // A5: Malformed JSON with invalid signature (must be 403 BEFORE json_decode)
    $malformedJson = '{"object":"page",broken_json';
    $resA5 = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $malformedJson, ['X-Hub-Signature-256: sha256=bad000', 'Content-Type: application/json']);
    remCheck('A5. Malformed JSON with invalid signature rejected (403), never 200 ignored', $resA5['code'] === 403);

    // A6: Unsupported object with invalid signature (must be 403 BEFORE object check)
    $unsupportedObj = json_encode(['object' => 'instagram', 'entry' => [['id' => $fbPageId]]]);
    $resA6 = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $unsupportedObj, ['X-Hub-Signature-256: sha256=bad111', 'Content-Type: application/json']);
    remCheck('A6. Unsupported webhook object with invalid signature rejected (403), never 200 ignored', $resA6['code'] === 403);

    // A7: Empty/unavailable App Secret fails closed & never falls back to webhook_secret/verify_token
    $configRef = new ReflectionClass(Config::class);
    $cacheProp = $configRef->getProperty('cache');
    $cacheProp->setAccessible(true);
    $origCache = $cacheProp->getValue();
    $origEnvSecret = getenv('META_APP_SECRET');
    $origServerSecret = $_SERVER['META_APP_SECRET'] ?? null;
    $origDollarEnvSecret = $_ENV['META_APP_SECRET'] ?? null;

    putenv('META_APP_SECRET');
    unset($_ENV['META_APP_SECRET'], $_SERVER['META_APP_SECRET']);
    $cacheProp->setValue(null, ['META_APP_SECRET' => '']);

    $adapter = new MessengerAdapter();
    $fakeWebhookSecretOnly = [
        'credentials_decrypted' => [],
        'webhook_secret_decrypted' => 'some_verify_token_secret',
    ];
    $sigSignedWithVerify = 'sha256=' . hash_hmac('sha256', $samplePayload, 'some_verify_token_secret');
    $emptyAppSecRejected = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $sigSignedWithVerify], $samplePayload, $fakeWebhookSecretOnly);

    $emptyCredAppSec = ['credentials_decrypted' => ['app_secret' => ''], 'webhook_secret_decrypted' => 'secret2'];
    $emptyAppSecRejected2 = !$adapter->verifyWebhookSignature(['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', $samplePayload, 'secret2')], $samplePayload, $emptyCredAppSec);

    if ($origEnvSecret !== false) {
        putenv('META_APP_SECRET=' . $origEnvSecret);
    }
    if ($origDollarEnvSecret !== null) {
        $_ENV['META_APP_SECRET'] = $origDollarEnvSecret;
    }
    if ($origServerSecret !== null) {
        $_SERVER['META_APP_SECRET'] = $origServerSecret;
    }
    $cacheProp->setValue(null, $origCache);

    remCheck('A7. Empty/unavailable App Secret fails closed & never falls back to webhook_secret/verify_token',
        $emptyAppSecRejected && $emptyAppSecRejected2);

    // A8: Unsigned POST malformed/unsupported never bypasses + GET challenge verification still works
    $resA8a = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $malformedJson, ['Content-Type: application/json']);
    $resA8b = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $unsupportedObj, ['Content-Type: application/json']);
    $resA8GetOk = remHttp("{$baseUrl}/api/channels/messenger/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($fbVerify) . "&hub.challenge=chk_311");
    $resA8GetBad = remHttp("{$baseUrl}/api/channels/messenger/webhook.php?hub.mode=subscribe&hub.verify_token=bad_tok&hub.challenge=chk_311");
    remCheck('A8. No unsigned POST bypass on malformed/unsupported body & GET challenge still verifies cleanly',
        $resA8a['code'] === 401 && $resA8b['code'] === 401 && $resA8GetOk['code'] === 200 && $resA8GetOk['raw'] === 'chk_311' && $resA8GetBad['code'] === 403);

    echo "\n[AREA B] Messenger 24-Hour Messaging Window & Monotonic Timestamp Enforcement (9 checks)...\n";
    $kbText = 'Stage 3.1.1 Policy: Support hours are Monday to Friday 9am-6pm UTC.';
    $pdo->prepare("INSERT INTO documents (bot_id, name, file_type, status, progress_percent, total_chars, page_count, expected_chunks, embedded_chunks, indexed_chunks, chunk_count, content_hash) VALUES (?, 'rem_policy.txt', 'text/plain', 'INDEXED', 100, ?, 1, 1, 1, 1, 1, ?)")
        ->execute([$botA, strlen($kbText), hash('sha256', $kbText)]);
    $docId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO document_chunks (organization_id, bot_id, document_id, chunk_index, document_title, page_number, chunk_text) VALUES (?, ?, ?, 0, 'rem_policy.txt', 1, ?)")
        ->execute([$orgA, $botA, $docId, $kbText]);
    $qId = "bot_{$botA}_doc_{$docId}_chunk_0";
    $seededQdrantIds[] = $qId;
    (new \QdrantService())->upsertBatch([['id' => $qId, 'vector' => (new \EmbeddingService())->embed($kbText), 'payload' => ['organization_id' => $orgA, 'bot_id' => $botA, 'document_id' => $docId, 'chunk_id' => 0, 'document_title' => 'rem_policy.txt', 'page_number' => 1, 'text' => $kbText]]]);

    $psidB = 'psid_win_' . $suffix;
    $intRowA = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'messenger');

    MetaOAuthService::setHttpTransport(static fn() => ['code' => 200, 'body' => json_encode(['message_id' => 'mock_out_' . bin2hex(random_bytes(3))])]);

    // B1: Valid inbound timestamp (T - 120s)
    $tsValid = time() - 120;
    $mid1 = 'rem_win_1_' . $suffix;
    $ev1 = makeFbInbound($fbPageId, $psidB, $mid1, 'What are support hours?', $tsValid);
    $resB1 = ChannelPipelineService::processInboundMessage($pdo, $ev1, $intRowA);
    $convoB1 = $pdo->query("SELECT id, window_expires_at, updated_at FROM conversations WHERE bot_id = {$botA} AND channel = 'messenger' AND external_chat_id = " . $pdo->quote($psidB) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $expectedWin1 = gmdate('Y-m-d H:i:s', $tsValid + 86400);
    remCheck('B1. Valid inbound timestamp sets exact UTC window_expires_at = ts + 86400',
        !empty($resB1['success']) && empty($resB1['ignored']) && ($convoB1['window_expires_at'] ?? '') === $expectedWin1,
        'got=' . ($convoB1['window_expires_at'] ?? 'null') . ' exp=' . $expectedWin1);

    // B2: Duplicate event must return duplicate=true BEFORE modifying window/timestamps
    $evDup = makeFbInbound($fbPageId, $psidB, $mid1, 'What are support hours?', $tsValid + 60);
    $resB2 = ChannelPipelineService::processInboundMessage($pdo, $evDup, $intRowA);
    $winAfterDup = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE id = {$convoB1['id']}")->fetchColumn();
    remCheck('B2. Duplicate external_message_id detected BEFORE conversation update & cannot alter window',
        !empty($resB2['duplicate']) && $winAfterDup === $expectedWin1,
        json_encode($resB2) . " win={$winAfterDup}");

    // B3: Older inbound event (new mid, ts = $tsValid - 7200) arriving after newer event must NOT shorten window
    $midOlder = 'rem_win_old_' . $suffix;
    $tsOlder = $tsValid - 7200;
    $evOlder = makeFbInbound($fbPageId, $psidB, $midOlder, 'Older follow-up', $tsOlder);
    $resB3 = ChannelPipelineService::processInboundMessage($pdo, $evOlder, $intRowA);
    $winAfterOlder = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE id = {$convoB1['id']}")->fetchColumn();
    remCheck('B3. Older inbound event arriving out-of-order does NOT shorten newer window_expires_at (GREATEST)',
        !empty($resB3['success']) && empty($resB3['ignored']) && $winAfterOlder === $expectedWin1,
        "afterOlder={$winAfterOlder} expected={$expectedWin1}");

    // B4: Invalid non-numeric timestamp via parseInbound -> timestamp=0 -> rejected
    $parsedInvalid = $adapter->parseInbound([
        'object' => 'page',
        'entry' => [['id' => $fbPageId, 'messaging' => [[
            'sender' => ['id' => $psidB], 'recipient' => ['id' => $fbPageId],
            'timestamp' => 'not-a-timestamp',
            'message' => ['mid' => 'rem_bad_ts_' . $suffix, 'text' => 'Bad ts text'],
        ]]]],
    ]);
    $resB4 = !empty($parsedInvalid) ? ChannelPipelineService::processInboundMessage($pdo, $parsedInvalid[0], $intRowA) : ['ignored' => false];
    $winAfterInvalid = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE id = {$convoB1['id']}")->fetchColumn();
    remCheck('B4. Invalid non-numeric inbound timestamp does not substitute time() and is ignored safely',
        !empty($parsedInvalid) && $parsedInvalid[0]->timestamp === 0
        && !empty($resB4['ignored']) && ($resB4['reason'] ?? '') === 'invalid_timestamp'
        && $winAfterInvalid === $expectedWin1);

    // B5: Zero timestamp rejected safely
    $evZero = makeFbInbound($fbPageId, $psidB, 'rem_zero_ts_' . $suffix, 'Zero ts', 0);
    $resB5 = ChannelPipelineService::processInboundMessage($pdo, $evZero, $intRowA);
    $winAfterZero = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE id = {$convoB1['id']}")->fetchColumn();
    remCheck('B5. Zero inbound timestamp rejected/ignored cleanly (invalid_timestamp), window unchanged',
        !empty($resB5['ignored']) && ($resB5['reason'] ?? '') === 'invalid_timestamp' && $winAfterZero === $expectedWin1);

    // B6: Implausibly future timestamp (> time() + 300) rejected safely (no window inflation)
    $evFuture = makeFbInbound($fbPageId, $psidB, 'rem_future_ts_' . $suffix, 'Future ts', time() + 86400);
    $resB6 = ChannelPipelineService::processInboundMessage($pdo, $evFuture, $intRowA);
    $winAfterFuture = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE id = {$convoB1['id']}")->fetchColumn();
    remCheck('B6. Implausibly future inbound timestamp (> time()+300) ignored & cannot extend window',
        !empty($resB6['ignored']) && ($resB6['reason'] ?? '') === 'invalid_timestamp' && $winAfterFuture === $expectedWin1);

    // B7: Exact 24h boundary (`window_expires_at === UTC_TIMESTAMP()` is expired, `+5s` is allowed, no HUMAN_AGENT)
    $captureOutPayload = null;
    MetaOAuthService::setHttpTransport(static function (string $m, string $u, array $h, ?string $b) use (&$captureOutPayload): array {
        $captureOutPayload = (string) $b;
        return ['code' => 200, 'body' => json_encode(['message_id' => 'mock_boundary_' . bin2hex(random_bytes(3))])];
    });
    // Temporarily use a non-mock_ token on the integration so MessengerAdapter builds & sends the Graph payload via our spy
    $pdo->prepare("UPDATE channel_integrations SET credentials = ? WHERE id = ?")->execute([
        json_encode(\App\Security\CryptoService::encryptFields([
            'page_id' => $fbPageId,
            'page_name' => 'Remediated Support Page',
            'page_access_token' => 'live_boundary_fb_tok_' . $suffix,
            'access_token' => 'live_boundary_fb_tok_' . $suffix,
            'verify_token' => $fbVerify,
            'app_secret' => $legacyFbSecret,
        ], ['page_access_token', 'access_token', 'verify_token', 'app_secret'])),
        $intFbA,
    ]);
    $pdo->prepare("UPDATE conversations SET window_expires_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$convoB1['id']]);
    $convoExact = $pdo->query("SELECT * FROM conversations WHERE id = {$convoB1['id']}")->fetch(PDO::FETCH_ASSOC);
    $resExactBlocked = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoExact, 'At exact boundary', null, false);

    $pdo->prepare("UPDATE conversations SET window_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 SECOND) WHERE id = ?")->execute([$convoB1['id']]);
    $convoInside = $pdo->query("SELECT * FROM conversations WHERE id = {$convoB1['id']}")->fetch(PDO::FETCH_ASSOC);
    $resInsideAllowed = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoInside, 'Inside 24h boundary', null, false);
    // Restore mock_ token so subsequent webhook/pipeline calls do not make external HTTP calls
    $pdo->prepare("UPDATE channel_integrations SET credentials = ? WHERE id = ?")->execute([
        json_encode(\App\Security\CryptoService::encryptFields([
            'page_id' => $fbPageId,
            'page_name' => 'Remediated Support Page',
            'page_access_token' => $fbToken,
            'access_token' => $fbToken,
            'verify_token' => $fbVerify,
            'app_secret' => $legacyFbSecret,
        ], ['page_access_token', 'access_token', 'verify_token', 'app_secret'])),
        $intFbA,
    ]);
    remCheck('B7. Exact 24h boundary blocks at/after expiry & permits inside window without HUMAN_AGENT',
        empty($resExactBlocked['delivered']) && str_contains((string) ($resExactBlocked['error'] ?? ''), '24-hour')
        && !empty($resInsideAllowed['delivered'])
        && $captureOutPayload !== null && !str_contains($captureOutPayload, 'HUMAN_AGENT'),
        'exact=' . json_encode($resExactBlocked) . ' inside=' . json_encode($resInsideAllowed) . ' payload=' . ($captureOutPayload ?? 'null'));

    // B8: Server-side outbound block after expiry verified across (a) worker job, (b) dashboard reply, (c) automation
    $pdo->prepare("UPDATE conversations SET window_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = ?")->execute([$convoB1['id']]);
    $convoExpired = $pdo->query("SELECT * FROM conversations WHERE id = {$convoB1['id']}")->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare("INSERT INTO messages (conversation_id, role, content, delivery_status, is_human) VALUES (?, 'assistant', 'Worker expired test', 'pending', 0)")->execute([$convoB1['id']]);
    $wrkMsgId = (int) $pdo->lastInsertId();
    $wrkRes = ChannelPipelineService::executeJob($pdo, [
        'job_type' => 'outbound_delivery',
        'channel_type' => 'messenger',
        'organization_id' => $orgA,
        'bot_id' => $botA,
        'channel_integration_id' => $intFbA,
        'payload' => json_encode([
            'channel_type' => 'messenger', 'organization_id' => $orgA, 'bot_id' => $botA,
            'channel_integration_id' => $intFbA, 'conversation_id' => (int) $convoB1['id'],
            'message_id' => $wrkMsgId, 'text' => 'Worker expired test', 'is_human' => false,
        ]),
    ]);
    $wrkStatus = (string) $pdo->query("SELECT delivery_status FROM messages WHERE id = {$wrkMsgId}")->fetchColumn();

    $dashExpired = remHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => (int) $convoB1['id'], 'message' => 'Manual expired test', '_csrf_token' => $tenantA['csrf'],
    ], [], $tenantA['cookieFile']);

    $autoExpired = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoExpired, 'Automation expired test', null, false);

    remCheck('B8. Outbound after 24h expiry blocked server-side across worker, dashboard reply & automation',
        empty($wrkRes['delivered']) && $wrkStatus === 'failed'
        && $dashExpired['code'] === 200 && empty($dashExpired['json']['message']['delivered_external'])
        && empty($autoExpired['delivered']) && str_contains((string) ($autoExpired['error'] ?? ''), '24-hour'));

    // B9: Stale/duplicate webhook event over HTTP cannot extend expired window
    $staleDupPayload = json_encode([
        'object' => 'page',
        'entry' => [['id' => $fbPageId, 'messaging' => [[
            'sender' => ['id' => $psidB], 'recipient' => ['id' => $fbPageId],
            'timestamp' => (time() - 5000) * 1000,
            'message' => ['mid' => $mid1, 'text' => 'Duplicate retry payload'],
        ]]]],
    ]);
    $staleDupSig = 'sha256=' . hash_hmac('sha256', $staleDupPayload, $authoritativeSecret);
    $httpDupRes = remHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $staleDupPayload, ["X-Hub-Signature-256: {$staleDupSig}", 'Content-Type: application/json']);
    $winAfterHttpDup = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE id = {$convoB1['id']}")->fetchColumn();
    remCheck('B9. Expired window cannot be extended by duplicate or stale HTTP webhook event',
        ($httpDupRes['code'] === 200) && ($winAfterHttpDup === $convoExpired['window_expires_at']));

    MetaOAuthService::setHttpTransport(null);

    echo "\n[AREA C] OAuth, Tenant Isolation, CSRF & Stale-Event Pipeline Security (9 checks)...\n";
    // C1: callback.php invalid state
    $cbInvalidState = remHttp("{$baseUrl}/api/channels/oauth/callback.php?code=fake_code&state=bogus_invalid_" . $suffix, 'GET', null, [], $tenantA['cookieFile']);
    $cbInvalidLoc = remGetHeaderValue($cbInvalidState['headers'], 'Location');
    remCheck('C1. OAuth callback with invalid state redirects with invalid_or_expired_state',
        in_array($cbInvalidState['code'], [302, 303], true) && str_contains($cbInvalidLoc, 'invalid_or_expired_state'),
        "code={$cbInvalidState['code']} loc={$cbInvalidLoc}");

    // C2: callback.php missing organization / session context
    $cbNoAuth = remHttp("{$baseUrl}/api/channels/oauth/callback.php?code=fake_code&state=any");
    $cbNoAuthLoc = remGetHeaderValue($cbNoAuth['headers'], 'Location');
    remCheck('C2. OAuth callback without authenticated session rejected (401 or login redirect)',
        $cbNoAuth['code'] === 401 || (in_array($cbNoAuth['code'], [302, 303], true) && str_contains($cbNoAuthLoc, 'login')),
        "code={$cbNoAuth['code']} loc={$cbNoAuthLoc}");

    // C3: callback.php with wrong organization context
    $issuedA = OAuthStateService::createState($pdo, $orgA, $tenantA['userId'], $botA, 'messenger', 'https://example.test/cb');
    $cbWrongOrg = remHttp("{$baseUrl}/api/channels/oauth/callback.php?code=fake_code&state=" . urlencode($issuedA['state']), 'GET', null, [], $tenantB['cookieFile']);
    $cbWrongOrgLoc = remGetHeaderValue($cbWrongOrg['headers'], 'Location');
    $stillUnusedForA = OAuthStateService::consumeState($pdo, $issuedA['state'], $orgA, 'messenger');
    remCheck('C3. OAuth callback under wrong organization rejects Org A state without consuming it',
        in_array($cbWrongOrg['code'], [302, 303], true) && str_contains($cbWrongOrgLoc, 'invalid_or_expired_state') && !empty($stillUnusedForA),
        "code={$cbWrongOrg['code']} loc={$cbWrongOrgLoc}");

    // C4: Unauthorized Facebook Page selection
    $selNoAuth = remHttp("{$baseUrl}/api/channels/oauth/select-account.php", 'POST', ['channel' => 'messenger', 'page_id' => '123', 'bot_id' => $botA]);
    $selNoPending = remHttp("{$baseUrl}/api/channels/oauth/select-account.php", 'POST', ['channel' => 'messenger', 'page_id' => '123', 'bot_id' => $botA, '_csrf_token' => $tenantA['csrf']], [], $tenantA['cookieFile']);
    remCheck('C4. Unauthenticated & missing-session Page selection rejected (401 / 404)',
        $selNoAuth['code'] === 401 && $selNoPending['code'] === 404);

    // C5: Cross-tenant Page selection attempt
    $crossPageBlocked = false;
    try {
        ChannelIntegrationService::saveIntegration($pdo, $orgB, $botB, 'messenger', ['page_id' => $fbPageId, 'page_access_token' => 'hijack'], null, ['external_account_id' => $fbPageId]);
    } catch (\RuntimeException $e) {
        $crossPageBlocked = str_contains($e->getMessage(), 'another workspace');
    }
    $selCrossGet = remHttp("{$baseUrl}/api/channels/oauth/select-account.php?channel=messenger", 'GET', null, [], $tenantB['cookieFile']);
    remCheck('C5. Cross-tenant Page selection blocked & pending OAuth state isolated per tenant session',
        $crossPageBlocked && $selCrossGet['code'] === 404);

    // C6: status.php without CSRF token
    $stNoCsrfPost = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botA2], [], $tenantA['cookieFile']);
    $stNoCsrfDel = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'DELETE', [], [], $tenantA['cookieFile']);
    remCheck('C6. status.php POST & DELETE without CSRF token rejected (403)',
        $stNoCsrfPost['code'] === 403 && $stNoCsrfDel['code'] === 403);

    // C7: status.php with invalid CSRF token
    $stBadCsrfPost = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botA2, '_csrf_token' => 'bad_csrf_' . $suffix], [], $tenantA['cookieFile']);
    $stBadCsrfDel = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'DELETE', ['_csrf_token' => 'bad_csrf_' . $suffix], [], $tenantA['cookieFile']);
    remCheck('C7. status.php POST & DELETE with invalid CSRF token rejected (403)',
        $stBadCsrfPost['code'] === 403 && $stBadCsrfDel['code'] === 403);

    // C8: Valid authorized status.php (and cross-tenant bot_id rejected)
    $stGetOk = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'GET', null, [], $tenantA['cookieFile']);
    $stSwitchOk = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botA2, '_csrf_token' => $tenantA['csrf']], [], $tenantA['cookieFile']);
    $stSwitchCross = remHttp("{$baseUrl}/api/channels/messenger/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botB, '_csrf_token' => $tenantA['csrf']], [], $tenantA['cookieFile']);
    remCheck('C8. Authorized status.php succeeds for own bot (200) and rejects Org B bot_id (403)',
        $stGetOk['code'] === 200
        && ($stGetOk['json']['configured'] ?? false) === true
        && ($stGetOk['json']['oauth_connected'] ?? false) === true
        && $stSwitchOk['code'] === 200 && $stSwitchCross['code'] === 403);

    // C9: Stale-event pipeline check under valid bot reassignment
    $intRowReassigned = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'messenger');
    $stalePsid = 'psid_stale_' . $suffix;
    MetaOAuthService::setHttpTransport(static fn() => ['code' => 200, 'body' => json_encode(['message_id' => 'mock_stale_ok'])]);
    $resB9New = ChannelPipelineService::processInboundMessage($pdo, makeFbInbound($fbPageId, $stalePsid, 'rem_fresh_' . $suffix, 'New first', $tsValid), $intRowReassigned);
    $resB9Old = ChannelPipelineService::processInboundMessage($pdo, makeFbInbound($fbPageId, $stalePsid, 'rem_stale_' . $suffix, 'Stale check', $tsValid - 3600), $intRowReassigned);
    MetaOAuthService::setHttpTransport(null);
    $staleConvoWin = (string) $pdo->query("SELECT window_expires_at FROM conversations WHERE bot_id = {$botA2} AND channel = 'messenger' AND external_chat_id = " . $pdo->quote($stalePsid))->fetchColumn();
    remCheck('C9. Real pipeline preserves newest window on stale event arrival after bot switch',
        !empty($resB9New['success']) && empty($resB9New['ignored'])
        && !empty($resB9Old['success']) && empty($resB9Old['ignored'])
        && $staleConvoWin === $expectedWin1);

    echo "\n[PART B] Telegram Configuration Save Fix & Cross-Channel Regression (6 checks)...\n";
    $tgToken1 = "mock_tg_311_a_{$suffix}:TOKEN123456";

    // T1: Reject empty token on new save (422)
    $tgEmptyNew = remHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $botA, 'credentials' => new \stdClass(), '_csrf_token' => $tenantA['csrf'],
    ], [], $tenantA['cookieFile']);
    remCheck('T1. New Telegram save with empty credentials rejects HTTP 422 (Telegram Bot Token is required)',
        $tgEmptyNew['code'] === 422 && str_contains((string) ($tgEmptyNew['json']['error'] ?? ''), 'Telegram Bot Token is required'));

    // T2: Save valid Telegram token -> 200, encrypted at rest, masked GET
    $tgSaveNew = remHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $botA, 'credentials' => ['bot_token' => $tgToken1], '_csrf_token' => $tenantA['csrf'],
    ], [], $tenantA['cookieFile']);
    $tgDbRow = $pdo->query("SELECT id, bot_id, credentials, webhook_secret FROM channel_integrations WHERE organization_id = {$orgA} AND channel_type = 'telegram' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $tgGet = remHttp("{$baseUrl}/api/channels/config.php", 'GET', null, [], $tenantA['cookieFile']);
    $tgCfg = $tgGet['json']['configurations']['telegram'] ?? null;
    remCheck('T2. Valid Telegram token saves (200), encrypts at rest, and GET returns masked token with has_bot_token=true',
        $tgSaveNew['code'] === 200 && !empty($tgSaveNew['json']['success'])
        && $tgDbRow && !str_contains((string) $tgDbRow['credentials'], $tgToken1)
        && !empty($tgCfg['credentials']['has_bot_token']) && !empty($tgCfg['credentials']['bot_token_masked'])
        && !str_contains($tgGet['raw'], $tgToken1));

    // T3: Re-save / update bot_id on existing Telegram integration with omitted bot_token
    $origWebhookSecretEnc = (string) $tgDbRow['webhook_secret'];
    $tgReSave = remHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $botA2, 'credentials' => new \stdClass(), '_csrf_token' => $tenantA['csrf'],
    ], [], $tenantA['cookieFile']);
    $tgDbAfter = $pdo->query("SELECT id, bot_id, credentials, webhook_secret FROM channel_integrations WHERE id = {$tgDbRow['id']}")->fetch(PDO::FETCH_ASSOC);
    $tgHydratedAfter = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'telegram');
    $tgExplicitEmpty = remHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $botA2, 'credentials' => ['bot_token' => '   '], '_csrf_token' => $tenantA['csrf'],
    ], [], $tenantA['cookieFile']);
    remCheck('T3. Existing Telegram save with omitted token succeeds (200), updates bot_id & preserves encrypted token/secret; explicit empty string still 422',
        $tgReSave['code'] === 200 && (int) ($tgDbAfter['bot_id'] ?? 0) === $botA2
        && ($tgHydratedAfter['credentials_decrypted']['bot_token'] ?? '') === $tgToken1
        && (string) $tgDbAfter['webhook_secret'] === $origWebhookSecretEnc
        && $tgExplicitEmpty['code'] === 422);

    // T4: Saving Messenger / Instagram agent binding does not trigger Telegram token validation
    $msConfigReassign = remHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'messenger', 'bot_id' => $botA, 'credentials' => new \stdClass(), '_csrf_token' => $tenantA['csrf'],
    ], [], $tenantA['cookieFile']);
    remCheck('T4. Messenger save/reassignment via config.php succeeds without requiring Telegram token',
        $msConfigReassign['code'] === 200 && !empty($msConfigReassign['json']['success']));

    // T5: End-to-end Telegram webhook -> queue -> pipeline -> reply still works
    $tgSecretPlain = (string) ($tgHydratedAfter['webhook_secret_decrypted'] ?? '');
    $tgUpdateId = random_int(80000000, 99999999);
    $tgWebhookRes = remHttp("{$baseUrl}/api/channels/telegram/webhook.php", 'POST', [
        'update_id' => $tgUpdateId,
        'message' => [
            'message_id' => 9001,
            'from' => ['id' => 55443322, 'first_name' => 'TgUser'],
            'chat' => ['id' => 55443322, 'type' => 'private'],
            'date' => time(),
            'text' => 'What are support hours?',
        ],
    ], ["X-Telegram-Bot-Api-Secret-Token: {$tgSecretPlain}"]);
    $tgJobDone = false;
    for ($i = 0; $i < 60; $i++) {
        $st = (string) $pdo->query("SELECT status FROM channel_jobs WHERE organization_id = {$orgA} AND channel_type = 'telegram' ORDER BY id DESC LIMIT 1")->fetchColumn();
        if ($st === 'completed') {
            $tgJobDone = true;
            break;
        }
        if ($st === 'failed') {
            break;
        }
        usleep(300000);
    }
    $tgConvo = $pdo->query("SELECT id FROM conversations WHERE bot_id = {$botA2} AND channel = 'telegram' AND external_chat_id = '55443322' LIMIT 1")->fetchColumn();
    $tgAiReply = $tgConvo ? (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$tgConvo} AND role = 'assistant' AND delivery_status = 'sent'")->fetchColumn() : 0;
    remCheck('T5. Telegram webhook queues, processes via shared worker, and dispatches AI reply cleanly',
        $tgWebhookRes['code'] === 200 && !empty($tgWebhookRes['json']['queued']) && $tgJobDone && $tgAiReply >= 1,
        "http={$tgWebhookRes['code']} done=" . ($tgJobDone ? '1' : '0') . " ai={$tgAiReply}");

    // T6: Cross-tenant isolation on Telegram config API
    $tgCrossGet = remHttp("{$baseUrl}/api/channels/config.php", 'GET', null, [], $tenantB['cookieFile']);
    $tgCrossBotPost = remHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $botA2, 'credentials' => ['bot_token' => 'mock_hijack_' . $suffix], '_csrf_token' => $tenantB['csrf'],
    ], [], $tenantB['cookieFile']);
    $tgCrossDel = remHttp("{$baseUrl}/api/channels/config.php?channel_type=telegram&integration_id=" . (int) $tgDbRow['id'], 'DELETE', [
        'channel_type' => 'telegram', 'integration_id' => (int) $tgDbRow['id'], '_csrf_token' => $tenantB['csrf'],
    ], [], $tenantB['cookieFile']);
    $tgStillIntact = (int) $pdo->query("SELECT COUNT(*) FROM channel_integrations WHERE id = {$tgDbRow['id']} AND organization_id = {$orgA}")->fetchColumn();
    remCheck('T6. Cross-tenant GET/POST/DELETE on Telegram config isolated cleanly (Org B cannot access or delete Org A)',
        empty($tgCrossGet['json']['configurations']['telegram'])
        && $tgCrossBotPost['code'] === 403
        && $tgCrossDel['code'] === 200
        && $tgStillIntact === 1);

    echo "\n================================================================\n";
    echo "STAGE 3.1.1 RESULTS: {$passed} PASS, {$failed} FAIL (Total checks: {$total})\n";
    echo "================================================================\n";
} finally {
    MetaOAuthService::setHttpTransport(null);
    foreach ($seededQdrantIds as $qid) {
        try {
            (new \QdrantService())->deletePoint($qid);
        } catch (\Throwable $e) {
        }
    }
    foreach ($createdOrgIds as $oid) {
        $oid = (int) $oid;
        $cleanupSql = [
            "DELETE m FROM messages m INNER JOIN conversations c ON c.id = m.conversation_id INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = ?",
            "DELETE c FROM conversations c INNER JOIN bots b ON b.id = c.bot_id WHERE b.organization_id = ?",
            "DELETE FROM contacts WHERE organization_id = ?",
            "DELETE FROM ai_usage_logs WHERE organization_id = ?",
            "DELETE FROM channel_jobs WHERE organization_id = ?",
            "DELETE FROM channel_webhook_events WHERE organization_id = ?",
            "DELETE FROM channel_oauth_states WHERE organization_id = ?",
            "DELETE FROM channel_integrations WHERE organization_id = ?",
            "DELETE FROM document_chunks WHERE organization_id = ?",
            "DELETE d FROM documents d INNER JOIN bots b ON b.id = d.bot_id WHERE b.organization_id = ?",
            "DELETE FROM bots WHERE organization_id = ?",
            "DELETE FROM organization_subscriptions WHERE organization_id = ?",
            "DELETE FROM organization_members WHERE organization_id = ?",
            "DELETE FROM organizations WHERE id = ?",
        ];
        foreach ($cleanupSql as $sql) {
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
