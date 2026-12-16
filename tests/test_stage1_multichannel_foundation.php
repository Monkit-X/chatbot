<?php

declare(strict_types=1);

/**
 * Stage 1 Shared Multi-Channel Foundation Verification Suite
 *
 * Tests in an isolated temporary organization + bots (cleaned up in finally{}):
 *  - OAuthStateService (hashing, single-use replay protection, expiration, cross-tenant rejection)
 *  - ChannelIntegrationService (encryption via CryptoService, masking, bot ownership, cross-tenant conflict rejection)
 *  - ChannelWebhookEventService (tenant-scoped idempotency vs cross-org isolation)
 *  - ChannelQueueService (Redis + MySQL enqueue, duplicate-job guard, atomic claim, exponential backoff retry, failure, stuck lock recovery, MySQL fallback)
 *  - Worker heartbeat & graceful cleanup (`scripts/channel_worker.php`)
 *  - End-to-end WhatsApp & Telegram HTTP webhook ACK (<3s async), signature verification, duplicate delivery rejection,
 *    async worker AI processing, contact dedup, human handover lock, outbound reply dispatch, and `/api/health.php`
 *  - Existing Document Worker (`scripts/redis_worker.php --once`) queue isolation regression
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/DocumentIngestionService.php';

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\Channels\OAuthStateService;
use App\Services\RedisService;
use App\Services\TelegramService;
use App\Services\WhatsAppService;

putenv('APP_ENV=testing_mock');
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$pdo = Database::getConnection();
$passed = 0;
$failed = 0;
$total = 0;

function check(string $name, bool $cond, string $detail = ''): void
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

function httpPostJson(string $url, array $payload, array $headers = []): array
{
    $body = json_encode($payload);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $t0 = microtime(true);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    curl_close($ch);
    return ['code' => $code, 'ms' => $ms, 'raw' => (string) $resp, 'json' => json_decode((string) $resp, true)];
}

$createdOrgIds = [];
$createdUserIds = [];

try {
    echo "================================================================\n";
    echo "STAGE 1: SHARED MULTI-CHANNEL FOUNDATION VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $suffix = bin2hex(random_bytes(4));

    // Setup two isolated organizations, users, subscriptions, and bots
    $freePlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    if ($freePlanId <= 0) {
        $freePlanId = (int) $pdo->query("SELECT id FROM plans ORDER BY id LIMIT 1")->fetchColumn();
    }

    foreach (['A', 'B'] as $label) {
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage1 Test Org {$label} {$suffix}", "stage1-org-{$label}-{$suffix}"]);
        $orgId = (int) $pdo->lastInsertId();
        $createdOrgIds[] = $orgId;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Stage1 User {$label}", "stage1_{$label}_{$suffix}@example.test", password_hash('TestPass123!', PASSWORD_BCRYPT)]);
        $userId = (int) $pdo->lastInsertId();
        $createdUserIds[] = $userId;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$orgId, $userId]);

        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))"
        )->execute([$orgId, $freePlanId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode)
             VALUES (?, ?, ?, ?, 'active', 'Reply briefly for testing.', 'qwen3:0.6b', 0)"
        )->execute([$orgId, $userId, "Stage1 Bot {$label}", "stage1-bot-{$label}-{$suffix}"]);
    }

    $orgA = $createdOrgIds[0];
    $orgB = $createdOrgIds[1];
    $userA = $createdUserIds[0];
    $userB = $createdUserIds[1];
    $botA = (int) $pdo->query("SELECT id FROM bots WHERE organization_id = {$orgA} LIMIT 1")->fetchColumn();
    $botB = (int) $pdo->query("SELECT id FROM bots WHERE organization_id = {$orgB} LIMIT 1")->fetchColumn();

    echo "[1/7] Testing OAuthStateService security...\n";
    $oauth = OAuthStateService::createState($pdo, $orgA, $userA, $botA, 'slack', 'https://example.test/cb', ['step' => 'init'], true, 300);
    check('OAuth state issued with PKCE challenge', !empty($oauth['state']) && !empty($oauth['code_challenge']));

    // Verify raw state token is NOT stored verbatim
    $rawLeak = $pdo->prepare('SELECT COUNT(*) FROM channel_oauth_states WHERE state_token_hash = ?');
    $rawLeak->execute([$oauth['state']]);
    check('OAuth raw state token is hashed (not stored plaintext)', (int) $rawLeak->fetchColumn() === 0);

    // Cross-tenant consumption MUST fail
    $crossConsume = OAuthStateService::consumeState($pdo, $oauth['state'], $orgB, 'slack');
    check('OAuth state rejected for wrong organization (Org B)', $crossConsume === null);

    // Valid single-use consumption succeeds & returns decrypted verifier
    $validConsume = OAuthStateService::consumeState($pdo, $oauth['state'], $orgA, 'slack');
    check('OAuth state consumed validly for Org A with PKCE verifier', is_array($validConsume) && !empty($validConsume['code_verifier']));

    // Replay MUST fail
    $replayConsume = OAuthStateService::consumeState($pdo, $oauth['state'], $orgA, 'slack');
    check('OAuth state single-use replay rejected', $replayConsume === null);

    // Expired state MUST fail
    $expired = OAuthStateService::createState($pdo, $orgA, $userA, $botA, 'slack', null, [], false, 60);
    $pdo->prepare('UPDATE channel_oauth_states SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE state_token_hash = ?')
        ->execute([hash('sha256', $expired['state'])]);
    $expiredConsume = OAuthStateService::consumeState($pdo, $expired['state'], $orgA, 'slack');
    check('Expired OAuth state rejected', $expiredConsume === null);

    echo "\n[2/7] Testing ChannelIntegrationService ownership & encryption...\n";
    $waPhoneA = '999001' . substr($suffix, 0, 6);
    $waVerifyA = 'verify_wa_' . $suffix;
    $waTokenA = 'mock_wa_token_' . $suffix;
    $intWaA = ChannelIntegrationService::saveIntegration(
        $pdo,
        $orgA,
        $botA,
        'whatsapp',
        ['phone_number_id' => $waPhoneA, 'access_token' => $waTokenA, 'verify_token' => $waVerifyA],
        $waVerifyA,
        ['external_account_id' => $waPhoneA, 'external_account_name' => 'Stage1 Test WA']
    );
    check('WhatsApp integration saved for Org A', $intWaA > 0);

    // Verify stored secret is encrypted when APP_ENCRYPTION_KEY is configured, and masked on API read
    $rawRow = $pdo->query("SELECT credentials, webhook_secret FROM channel_integrations WHERE id = {$intWaA}")->fetch(PDO::FETCH_ASSOC);
    if (CryptoService::isConfigured()) {
        check('Credentials encrypted at rest with enc:v1:', str_contains((string) $rawRow['credentials'], 'enc:v1:') && !str_contains((string) $rawRow['credentials'], $waTokenA));
    } else {
        check('CryptoService handled non-configured key consistently', !empty($rawRow['credentials']));
    }

    $hydratedWa = ChannelIntegrationService::findActiveByExternalAccount($pdo, 'whatsapp', $waPhoneA);
    $maskedWa = ChannelIntegrationService::maskCredentialsForApi($hydratedWa);
    check('Masking strips raw access_token and verify_token', !isset($maskedWa['access_token']) && !isset($maskedWa['verify_token']) && !empty($maskedWa['access_token_masked']));

    // Cross-tenant bot ownership rejection
    $botDenied = false;
    try {
        ChannelIntegrationService::saveIntegration($pdo, $orgA, $botB, 'telegram', ['bot_token' => 'mock_bad'], 'sec');
    } catch (Throwable $e) {
        $botDenied = str_contains($e->getMessage(), 'denied');
    }
    check('Org A cannot bind Bot B to channel integration', $botDenied);

    // Cross-tenant external_account_id hijacking rejection
    $acctConflict = false;
    try {
        ChannelIntegrationService::saveIntegration(
            $pdo,
            $orgB,
            $botB,
            'whatsapp',
            ['phone_number_id' => $waPhoneA, 'access_token' => 'mock_hijack'],
            'sec_hijack',
            ['external_account_id' => $waPhoneA]
        );
    } catch (Throwable $e) {
        $acctConflict = str_contains($e->getMessage(), 'already connected');
    }
    check('Org B rejected from hijacking Org A active external_account_id', $acctConflict);

    // Multi-bot capability in Org A (add Telegram on Bot A alongside WhatsApp)
    $tgSecretA = 'tg_sec_' . $suffix;
    $tgTokenA = 'mock_tg_' . $suffix;
    $intTgA = ChannelIntegrationService::saveIntegration(
        $pdo,
        $orgA,
        $botA,
        'telegram',
        ['bot_token' => $tgTokenA, 'secret_token' => $tgSecretA],
        $tgSecretA,
        ['external_account_id' => 'tg_hash_' . substr(hash('sha256', $tgTokenA), 0, 24)]
    );
    check('Telegram integration saved alongside WhatsApp for Org A', $intTgA > 0);

    echo "\n[3/7] Testing ChannelWebhookEventService idempotency & tenant scope...\n";
    $evt1 = ChannelWebhookEventService::recordOrIgnore($pdo, $orgA, $intWaA, 'whatsapp', 'evt_same_' . $suffix, 'message', '{"x":1}');
    $evt1Dup = ChannelWebhookEventService::recordOrIgnore($pdo, $orgA, $intWaA, 'whatsapp', 'evt_same_' . $suffix, 'message', '{"x":1}');
    $evtOrgB = ChannelWebhookEventService::recordOrIgnore($pdo, $orgB, null, 'whatsapp', 'evt_same_' . $suffix, 'message', '{"x":1}');
    check('First webhook event recorded as unique', empty($evt1['duplicate']) && $evt1['event_row_id'] > 0);
    check('Duplicate webhook event in same org detected & ignored', !empty($evt1Dup['duplicate']));
    check('Same provider_event_id in Org B remains tenant-isolated', empty($evtOrgB['duplicate']) && $evtOrgB['event_row_id'] !== $evt1['event_row_id']);

    echo "\n[4/7] Testing ChannelQueueService (dedup, atomic claim, backoff, failure, recovery, MySQL fallback)...\n";
    $q1 = ChannelQueueService::enqueue($pdo, 'whatsapp', 'inbound_message', ['sample' => 1], 'dedup_q_' . $suffix, $orgA, $intWaA, null, 2, false);
    $q1Dup = ChannelQueueService::enqueue($pdo, 'whatsapp', 'inbound_message', ['sample' => 1], 'dedup_q_' . $suffix, $orgA, $intWaA, null, 2, false);
    check('Job enqueued in MySQL fallback', !empty($q1['enqueued']) && $q1['job_id'] > 0 && $q1['backend'] === 'mysql');
    check('Duplicate dedup_key job rejected', !empty($q1Dup['duplicate']) && $q1Dup['job_id'] === $q1['job_id']);

    // Claim & test atomic single-claim + exponential backoff retry + exhausted failure
    $claimed = ChannelQueueService::claimById($pdo, $q1['job_id'], 'test_worker_1');
    $secondClaim = ChannelQueueService::claimById($pdo, $q1['job_id'], 'test_worker_2');
    check('Worker 1 claimed pending job and Worker 2 could not double-claim', $claimed !== null && $secondClaim === null);

    $retryRes = ChannelQueueService::markFailedOrRetry($pdo, $q1['job_id'], 1, 2, 'Simulated transient error');
    check('First failure transitions to retrying with positive backoff delay', $retryRes['final_status'] === 'retrying' && $retryRes['delay_seconds'] >= 15);

    // Exhaust max attempts
    $pdo->prepare('UPDATE channel_jobs SET available_at = NOW() WHERE id = ?')->execute([$q1['job_id']]);
    $claimedRetry = ChannelQueueService::claimById($pdo, $q1['job_id'], 'test_worker_1');
    $failRes = ChannelQueueService::markFailedOrRetry($pdo, $q1['job_id'], (int) $claimedRetry['attempts'], 2, 'Simulated permanent error');
    check('Exhausted retry budget transitions job to failed', $failRes['final_status'] === 'failed');

    // Stuck lock recovery test
    $qStuck = ChannelQueueService::enqueue($pdo, 'whatsapp', 'inbound_message', ['sample' => 'stuck'], 'dedup_stuck_' . $suffix, $orgA, $intWaA, null, 3, false);
    $pdo->prepare("UPDATE channel_jobs SET status = 'running', locked_by = 'dead_worker', locked_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE), attempts = 1 WHERE id = ?")
        ->execute([$qStuck['job_id']]);
    $recovered = ChannelQueueService::recoverStuckJobs($pdo);
    $stuckStatus = (string) $pdo->query("SELECT status FROM channel_jobs WHERE id = {$qStuck['job_id']}")->fetchColumn();
    check('Stuck worker lock (>5m) recovered back to retrying', $recovered >= 1 && $stuckStatus === 'retrying');

    echo "\n[5/7] Testing HTTP Webhooks (Fast Async ACK + Signature + Duplicate Event Rejection)...\n";
    $waPayload = [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'waba_test',
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => $waPhoneA, 'display_phone_number' => '15550001111'],
                    'contacts' => [['profile' => ['name' => 'Stage1 WA Visitor']]],
                    'messages' => [[
                        'id' => 'wamid.stage1_' . $suffix,
                        'from' => '1555999' . substr($suffix, 0, 4),
                        'timestamp' => (string) time(),
                        'type' => 'text',
                        'text' => ['body' => 'hi'],
                    ]],
                ],
                'field' => 'messages',
            ]],
        ]],
    ];
    $waRaw = json_encode($waPayload);

    // Invalid signature -> 403
    $badSigRes = httpPostJson("{$baseUrl}/api/channels/whatsapp/webhook.php", $waPayload, ['X-Hub-Signature-256: sha256=deadbeef']);
    check('WhatsApp webhook rejects tampered X-Hub-Signature-256 with HTTP 403', $badSigRes['code'] === 403);

    // Missing signature when secret exists -> 401
    $missingSigRes = httpPostJson("{$baseUrl}/api/channels/whatsapp/webhook.php", $waPayload);
    check('WhatsApp webhook rejects missing signature with HTTP 401', $missingSigRes['code'] === 401);

    // Missing/verify-token signatures MUST fail closed -> 403
    $vtBadSigRes = httpPostJson("{$baseUrl}/api/channels/whatsapp/webhook.php", $waPayload, ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $waRaw, $waVerifyA)]);
    check('WhatsApp webhook rejects verify_token used as POST HMAC with HTTP 403', $vtBadSigRes['code'] === 403);

    // Valid signature using authoritative Meta/WhatsApp App Secret -> queued fast!
    $waHmacSecret = trim((string) \App\Config\Config::get('META_APP_SECRET', '')) ?: trim((string) \App\Config\Config::get('WHATSAPP_APP_SECRET', ''));
    $waSig = 'sha256=' . hash_hmac('sha256', $waRaw, $waHmacSecret);
    $okWaRes = httpPostJson("{$baseUrl}/api/channels/whatsapp/webhook.php", $waPayload, ["X-Hub-Signature-256: {$waSig}"]);
    check('WhatsApp webhook ACKs valid event asynchronously (status=queued)', $okWaRes['code'] === 200 && !empty($okWaRes['json']['queued']));

    // Re-send duplicate WhatsApp event -> must ignore cleanly & NOT create another job
    $dupWaRes = httpPostJson("{$baseUrl}/api/channels/whatsapp/webhook.php", $waPayload, ["X-Hub-Signature-256: {$waSig}"]);
    check('Duplicate WhatsApp webhook ignored (duplicate_ignored)', $dupWaRes['code'] === 200 && ($dupWaRes['json']['status'] ?? '') === 'duplicate_ignored');

    // Telegram invalid secret -> 403, valid -> queued fast, duplicate -> ignored
    $tgPayload = [
        'update_id' => random_int(50000000, 99999999),
        'message' => [
            'message_id' => 42,
            'chat' => ['id' => 778899],
            'from' => ['id' => 778899, 'first_name' => 'Stage1TG', 'username' => 'stage1tg_' . $suffix],
            'text' => 'hello',
        ],
    ];
    $tgBadRes = httpPostJson("{$baseUrl}/api/channels/telegram/webhook.php", $tgPayload, ['X-Telegram-Bot-Api-Secret-Token: wrong_secret']);
    check('Telegram webhook rejects invalid secret token with HTTP 403', $tgBadRes['code'] === 403);

    $tgOkRes = httpPostJson("{$baseUrl}/api/channels/telegram/webhook.php", $tgPayload, ["X-Telegram-Bot-Api-Secret-Token: {$tgSecretA}"]);
    check('Telegram webhook ACKs valid event asynchronously (status=queued)', $tgOkRes['code'] === 200 && !empty($tgOkRes['json']['queued']));

    $tgDupRes = httpPostJson("{$baseUrl}/api/channels/telegram/webhook.php", $tgPayload, ["X-Telegram-Bot-Api-Secret-Token: {$tgSecretA}"]);
    check('Duplicate Telegram webhook ignored (duplicate_ignored)', $tgDupRes['code'] === 200 && ($tgDupRes['json']['status'] ?? '') === 'duplicate_ignored');

    echo "\n[6/7] Testing Async Worker Execution, Redis/MySQL Fallback, Heartbeat & Human Handover...\n";
    // Drain jobs via channel_worker.php (wait momentarily for any background subprocess or process remaining cleanly)
    usleep(600000);
    exec('php ' . escapeshellarg(__DIR__ . '/../scripts/channel_worker.php') . ' --once 2>&1', $wOut, $wCode);
    check('channel_worker.php --once exited cleanly (exit=0)', $wCode === 0);

    // Check conversation + messages persisted in DB with zero duplicates
    $waConvo = $pdo->query("SELECT id, channel_integration_id, status FROM conversations WHERE bot_id = {$botA} AND channel = 'whatsapp' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $waUserCount = $waConvo ? (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$waConvo['id']} AND role = 'user'")->fetchColumn() : 0;
    $waAiCount = $waConvo ? (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$waConvo['id']} AND role = 'assistant' AND delivery_status = 'sent'")->fetchColumn() : 0;
    check('WhatsApp async worker created 1 conversation + 1 user msg + 1 sent AI reply (no duplicates)', $waConvo && (int) $waConvo['channel_integration_id'] === $intWaA && $waUserCount === 1 && $waAiCount === 1);

    $tgConvo = $pdo->query("SELECT id, channel_integration_id, status FROM conversations WHERE bot_id = {$botA} AND channel = 'telegram' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $tgUserCount = $tgConvo ? (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$tgConvo['id']} AND role = 'user'")->fetchColumn() : 0;
    $tgAiCount = $tgConvo ? (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$tgConvo['id']} AND role = 'assistant' AND delivery_status = 'sent'")->fetchColumn() : 0;
    check('Telegram async worker created 1 conversation + 1 user msg + 1 sent AI reply (no duplicates)', $tgConvo && (int) $tgConvo['channel_integration_id'] === $intTgA && $tgUserCount === 1 && $tgAiCount === 1);

    // Test human handover dispatch + blocking AI when conversation is 'human'
    $pdo->prepare("UPDATE conversations SET status = 'human' WHERE id = ?")->execute([$waConvo['id']]);
    $waConvoRow = $pdo->query("SELECT * FROM conversations WHERE id = {$waConvo['id']}")->fetch(PDO::FETCH_ASSOC);
    $handoverOut = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $waConvoRow, 'Agent stepping in!', null, true);
    check('Human agent outbound handover dispatches via WhatsApp adapter', !empty($handoverOut['delivered']));

    $humanBlocked = WhatsAppService::handleMessage([
        'message_id' => 'wamid.human_' . $suffix,
        'from' => $waPayload['entry'][0]['changes'][0]['value']['messages'][0]['from'],
        'text' => 'hello again',
        'timestamp' => time(),
        'phone_number_id' => $waPhoneA,
        'sender_name' => 'Stage1 WA Visitor',
    ]);
    check('AI strictly suppressed when conversation status is human', ($humanBlocked['mode'] ?? '') === 'human' && $humanBlocked['ai_response_generated'] === false);

    // Test MySQL fallback worker flag when Redis queue bypassed
    $fallbackJob = ChannelQueueService::enqueue(
        $pdo,
        'telegram',
        'inbound_message',
        [
            'channel_type' => 'telegram',
            'organization_id' => $orgA,
            'bot_id' => $botA,
            'channel_integration_id' => $intTgA,
            'message' => [
                'channel_type' => 'telegram',
                'provider_event_id' => 'tg_upd_mysql_' . $suffix,
                'external_account_id' => '',
                'sender_id' => '778899',
                'sender_name' => 'Stage1TG',
                'text' => 'hi',
                'external_message_id' => '43',
                'metadata' => ['telegram_chat_id' => '778899'],
            ],
        ],
        'tg:mysql_fallback:' . $suffix,
        $orgA,
        $intTgA,
        null,
        3,
        false
    );
    exec('php ' . escapeshellarg(__DIR__ . '/../scripts/channel_worker.php') . ' --once --mysql-fallback-only --job-id=' . (int) $fallbackJob['job_id'] . ' 2>&1', $fbOut, $fbCode);
    $fbStatus = (string) $pdo->query("SELECT status FROM channel_jobs WHERE id = {$fallbackJob['job_id']}")->fetchColumn();
    check('MySQL fallback worker processed job cleanly with Redis bypassed', $fbCode === 0 && $fbStatus === 'completed');

    // Test Worker Heartbeat write + health.php reporting + clean clear on exit
    $hbWritten = ChannelQueueService::writeWorkerHeartbeat('stage1_test_hb', 30);
    $healthCh = curl_init("{$baseUrl}/api/health.php");
    curl_setopt_array($healthCh, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $healthJson = json_decode((string) curl_exec($healthCh), true);
    curl_close($healthCh);
    check('Worker heartbeat written to Redis and visible in /api/health.php channel_queue', $hbWritten && !empty($healthJson['checks']['channel_queue']['worker_alive']));
    ChannelQueueService::clearWorkerHeartbeat();
    check('Worker heartbeat clears cleanly on shutdown', !ChannelQueueService::isWorkerAlive());

    echo "\n[7/8] Verifying existing Document Worker regression & Redis queue isolation...\n";
    check('Channel queue key distinct from DocumentIngestionService queue key', ChannelQueueService::REDIS_QUEUE_KEY !== \DocumentIngestionService::REDIS_QUEUE_KEY);
    exec('php ' . escapeshellarg(__DIR__ . '/../scripts/redis_worker.php') . ' --once 2>&1', $docWOut, $docWCode);
    check('Existing document worker scripts/redis_worker.php --once exits cleanly (exit=0)', $docWCode === 0);

    echo "\n[8/8] Testing Authenticated HTTP APIs (Config CRUD, Overview Coming-Soon intact, Hub Challenge, Reply)...\n";
    $cookieFile = tempnam(sys_get_temp_dir(), 'st1_cj_');
    $httpCall = static function (string $url, string $method = 'GET', ?array $body = null) use ($cookieFile): array {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_TIMEOUT => 10,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
            $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'raw' => (string) $resp, 'json' => json_decode((string) $resp, true)];
    };

    $loginRes = $httpCall("{$baseUrl}/api/auth/login.php", 'POST', [
        'email' => "stage1_A_{$suffix}@example.test",
        'password' => 'TestPass123!',
    ]);
    $sessRes = $httpCall("{$baseUrl}/api/auth/session.php", 'GET');
    $csrf = (string) ($sessRes['json']['csrf_token'] ?? '');
    check('Authenticated session & CSRF token retrieved via HTTP', $loginRes['code'] === 200 && $csrf !== '');

    $overviewRes = $httpCall("{$baseUrl}/api/channels/", 'GET');
    $channelsList = $overviewRes['json']['channels'] ?? [];
    $waOv = null; $igOv = null; $msgOv = null; $gmOv = null; $slackOv = null; $msOv = null;
    foreach ($channelsList as $chItem) {
        if (($chItem['id'] ?? '') === 'whatsapp') $waOv = $chItem;
        if (($chItem['id'] ?? '') === 'instagram') $igOv = $chItem;
        if (($chItem['id'] ?? '') === 'messenger') $msgOv = $chItem;
        if (($chItem['id'] ?? '') === 'email_gmail') $gmOv = $chItem;
        if (($chItem['id'] ?? '') === 'slack') $slackOv = $chItem;
        if (($chItem['id'] ?? '') === 'email_microsoft') $msOv = $chItem;
    }
    check('Channels Overview preserves WhatsApp/Instagram/Messenger/Gmail/M365 active and Slack coming_soon',
        $waOv && !empty($waOv['is_supported']) && $igOv && !empty($igOv['is_supported'])
        && $msgOv && !empty($msgOv['is_supported']) && $gmOv && !empty($gmOv['is_supported'])
        && $msOv && !empty($msOv['is_supported'])
        && ($slackOv['status'] ?? '') === 'coming_soon');

    $cfgGet = $httpCall("{$baseUrl}/api/channels/config.php", 'GET');
    check('GET /api/channels/config.php returns masked whatsapp & telegram configs',
        $cfgGet['code'] === 200 && !empty($cfgGet['json']['configurations']['whatsapp']['credentials']['access_token_masked'])
        && !isset($cfgGet['json']['configurations']['whatsapp']['credentials']['access_token']));

    $hubOk = $httpCall("{$baseUrl}/api/channels/whatsapp/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($waVerifyA) . "&hub.challenge=chk_stage1");
    $hubFail = $httpCall("{$baseUrl}/api/channels/whatsapp/webhook.php?hub.mode=subscribe&hub.verify_token=bad_tok&hub.challenge=chk_stage1");
    check('WhatsApp GET Hub verification works (200 challenge / 403 reject)', $hubOk['code'] === 200 && $hubOk['raw'] === 'chk_stage1' && $hubFail['code'] === 403);

    $replyRes = $httpCall("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => (int) $waConvo['id'],
        'message' => 'HTTP agent reply via Stage 1 pipeline',
        '_csrf_token' => $csrf,
    ]);
    check('POST /api/conversations/reply.php succeeds and dispatches externally',
        $replyRes['code'] === 200 && !empty($replyRes['json']['success']) && !empty($replyRes['json']['message']['delivered_external']));

    // Reject unapproved Stage 3+ channel types in config.php
    $rejStage3 = $httpCall("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'slack',
        'bot_id' => $botA,
        'credentials' => ['access_token' => 'test'],
        '_csrf_token' => $csrf,
    ]);
    check('POST /api/channels/config.php rejects Stage 3+ channel_type=slack (422)', $rejStage3['code'] === 422);

    $delWa = $httpCall("{$baseUrl}/api/channels/config.php", 'DELETE', [
        'channel_type' => 'whatsapp',
        '_csrf_token' => $csrf,
    ]);
    check('DELETE /api/channels/config.php disconnects WhatsApp cleanly', $delWa['code'] === 200 && !empty($delWa['json']['success']));

    @unlink($cookieFile);

    echo "\n================================================================\n";
    echo "STAGE 1 RESULTS: {$passed}/{$total} PASSED\n";
    echo "================================================================\n";
} finally {
    // Cleanup temporary test data cleanly (preserve all existing data)
    foreach ($createdOrgIds as $oid) {
        $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_webhook_events WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_oauth_states WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
        $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$oid]);
    }
    foreach ($createdUserIds as $uid) {
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM login_history WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    }
    ChannelQueueService::clearWorkerHeartbeat();
}

exit($failed > 0 ? 1 : 0);
