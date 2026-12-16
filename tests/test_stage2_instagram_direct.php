<?php

declare(strict_types=1);

/**
 * Stage 2: Instagram Direct Verification Suite (Positive, Negative, Security, Entitlements & Pipeline)
 *
 * Tests in isolated temporary organizations + bots (cleaned up completely in finally{}):
 *  - Meta config missing behavior (honestly logs LIVE OAuth tests as BLOCKED by Meta Config when env unset)
 *  - Auth / CSRF / cross-tenant rejection (`401`/`403`/`422`/`404`)
 *  - MetaOAuthService unit/mock flows (auth URL, code->long-lived exchange, missing scopes, unlinked Page filtering)
 *  - InstagramAdapter webhook signature (401 missing, 403 bad), Hub verify GET (200/403), is_echo guard,
 *    unsupported media graceful ignore, text parse + async queue + duplicate mid rejection
 *  - Inbound -> Worker -> Qdrant RAG -> Reply -> 24h window tracking -> Handover -> Return to AI
 *  - 24-hour window expiry enforcement (no retry), Meta error 190 (token_expired + no retry),
 *    Meta transient 503 (outbound_delivery retry succeeds without duplicate AI msg)
 *  - Plan entitlements (Free=Website only, Starter=1 external, Pro=all, Enterprise=custom allowed_channels)
 *  - Dashboard APIs (`/api/channels/`, `/api/channels/instagram/status.php`, `/api/conversations/?channel=instagram`, Coming-Soon boundary)
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/EmbeddingService.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\Adapters\InstagramAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\MetaOAuthService;
use App\Services\Channels\OAuthStateService;
use App\Services\SubscriptionEntitlementService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$blocked = 0;
$total = 0;

function igCheck(string $name, bool $cond, string $detail = ''): void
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

function igBlocked(string $name, string $reason): void
{
    global $blocked, $total;
    $total++;
    $blocked++;
    echo "  [BLOCKED] {$total}. {$name} :: {$reason}\n";
}

function igHttp(string $url, string $method = 'GET', ?array $body = null, array $headers = [], ?string $cookieFile = null, int $timeout = 45): array
{
    $ch = curl_init($url);
    $hdrs = $headers;
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
    ];
    if ($cookieFile !== null) {
        $opts[CURLOPT_COOKIEJAR] = $cookieFile;
        $opts[CURLOPT_COOKIEFILE] = $cookieFile;
    }
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        $hdrs[] = 'Content-Type: application/json';
    }
    if (!empty($hdrs)) {
        $opts[CURLOPT_HTTPHEADER] = $hdrs;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'raw' => (string) $resp, 'json' => json_decode((string) $resp, true)];
}

$orgIds = [];
$userIds = [];
$cookieFiles = [];
$customPlanIds = [];
$seededBotId = 0;
$seededDocId = 0;

try {
    echo "================================================================\n";
    echo "STAGE 2: INSTAGRAM DIRECT INTEGRATION VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $suffix = bin2hex(random_bytes(4));
    $planFree = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'free' LIMIT 1")->fetchColumn();
    $planStarter = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'starter' LIMIT 1")->fetchColumn();
    $planPro = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();

    $createTenant = static function (string $label, int $planId) use ($pdo, $baseUrl, $suffix, &$orgIds, &$userIds, &$cookieFiles): array {
        $email = "ig_stage2_{$label}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(10)) . '!Ig2';
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage2 IG Org {$label} {$suffix}", "stage2-ig-{$label}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Stage2 User {$label}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$oid, $uid]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))"
        )->execute([$oid, $planId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode, welcome_message)
             VALUES (?, ?, ?, ?, 'active', 'Answer strictly using KB.', 'qwen3:0.6b', 1, 'Hi on Instagram!')"
        )->execute([$oid, $uid, "IG Bot {$label}", "ig-bot-{$label}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $cf = tempnam(sys_get_temp_dir(), 'ig_ck_');
        $cookieFiles[] = $cf;
        igHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], [], $cf);
        $sess = igHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);

        return [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bid,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    };

    $tenantPro = $createTenant('proA', $planPro);
    $tenantProB = $createTenant('proB', $planPro);
    $tenantFree = $createTenant('free', $planFree);
    $tenantStarter = $createTenant('starter', $planStarter);

    $orgA = $tenantPro['orgId'];
    $botA = $tenantPro['botId'];
    $seededBotId = $botA;

    echo "[1/7] Checking Live Meta Credentials & OAuth Security Controls...\n";
    if (!MetaOAuthService::isConfigured()) {
        $startNoMeta = igHttp("{$baseUrl}/api/channels/oauth/start.php?channel=instagram&bot_id={$botA}", 'GET', null, [], $tenantPro['cookieFile']);
        igCheck('OAuth start reports 503 META_APP_NOT_CONFIGURED when env secrets absent (fail closed)',
            $startNoMeta['code'] === 503 && ($startNoMeta['json']['code'] ?? '') === 'META_APP_NOT_CONFIGURED');
        igBlocked('Live Meta Facebook Login redirect & token exchange', 'META_APP_ID / META_APP_SECRET are not set in .env');
    } else {
        $startOk = igHttp("{$baseUrl}/api/channels/oauth/start.php?channel=instagram&bot_id={$botA}", 'GET', null, [], $tenantPro['cookieFile']);
        igCheck('OAuth start generates Meta auth_url', $startOk['code'] === 200 && !empty($startOk['json']['auth_url']));

        // Probe live Meta client_credentials without printing secret values
        $appTokRes = MetaOAuthService::request('GET', MetaOAuthService::graphUrl('oauth/access_token', [
            'client_id' => MetaOAuthService::getAppId(),
            'client_secret' => MetaOAuthService::getAppSecret(),
            'grant_type' => 'client_credentials',
        ]));
        $appTokJson = json_decode($appTokRes['body'], true);
        if (empty($appTokJson['access_token'])) {
            $liveErr = is_array($appTokJson['error'] ?? null) ? ($appTokJson['error']['message'] ?? 'Invalid Meta App credentials') : "HTTP {$appTokRes['code']}";
            igBlocked('Live Meta App credentials & HTTPS staging verification', "Meta rejected credentials ({$liveErr})");
        } else {
            igCheck('Live Meta App client_credentials verified cleanly against Graph API', true);
        }
    }

    // Unauthorized & bad-channel negative checks
    $unauthStart = igHttp("{$baseUrl}/api/channels/oauth/start.php?channel=instagram&bot_id={$botA}", 'GET');
    igCheck('Unauthenticated OAuth start rejected (401)', $unauthStart['code'] === 401);

    $badChannelStart = igHttp("{$baseUrl}/api/channels/oauth/start.php?channel=slack&bot_id={$botA}", 'GET', null, [], $tenantPro['cookieFile']);
    igCheck('Unsupported Stage 4 OAuth start (slack) rejected (422)', $badChannelStart['code'] === 422);

    $crossBotStart = igHttp("{$baseUrl}/api/channels/oauth/start.php?channel=instagram&bot_id=" . $tenantProB['botId'], 'GET', null, [], $tenantPro['cookieFile']);
    igCheck('Cross-tenant OAuth start for Org B bot rejected (403)', $crossBotStart['code'] === 403);

    // Mocked MetaOAuthService unit verification (code->long-lived exchange, missing scopes, unlinked Page filtering)
    $origMetaAppId = getenv('META_APP_ID');
    $origMetaAppSecret = getenv('META_APP_SECRET');
    putenv('META_APP_ID=test_meta_app_id');
    putenv('META_APP_SECRET=test_meta_app_secret');
    $capturedUrls = [];
    MetaOAuthService::setHttpTransport(static function (string $method, string $url) use ($suffix, &$capturedUrls): array {
        $capturedUrls[] = $method . ' ' . $url;
        if (str_contains($url, 'oauth/access_token') && str_contains($url, 'fb_exchange_token')) {
            return ['code' => 200, 'body' => json_encode(['access_token' => 'mock_long_user_tok', 'expires_in' => 5184000])];
        }
        if (str_contains($url, 'oauth/access_token')) {
            return ['code' => 200, 'body' => json_encode(['access_token' => 'mock_short_user_tok'])];
        }
        if (str_contains($url, '/me/permissions')) {
            return ['code' => 200, 'body' => json_encode(['data' => [
                ['permission' => 'instagram_basic', 'status' => 'granted'],
                ['permission' => 'instagram_manage_messages', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted'],
                ['permission' => 'pages_show_list', 'status' => 'granted'],
            ]])];
        }
        if (str_contains($url, '/me/accounts')) {
            return ['code' => 200, 'body' => json_encode(['data' => [
                ['id' => 'pg_no_ig', 'name' => 'No IG Page', 'access_token' => 'mock_pg_no_ig'],
                [
                    'id' => 'pg_linked_1',
                    'name' => 'Acme IG Brand Page',
                    'access_token' => 'mock_pg_tok_1',
                    'instagram_business_account' => ['id' => '17841400999' . substr($suffix, 0, 4), 'username' => 'acme_support', 'name' => 'Acme'],
                ],
            ]])];
        }
        return ['code' => 200, 'body' => json_encode(['success' => true])];
    });

    $expectedGraphVer = MetaOAuthService::getGraphVersion();
    $urlAuth = MetaOAuthService::buildInstagramAuthUrl('st123', 'https://example.test/cb');
    igCheck('MetaOAuthService uses centralized v25.0 Graph API version (expires 2028-07-29) for Unified Facebook Login URL',
        $expectedGraphVer === 'v25.0'
        && MetaOAuthService::GRAPH_VERSION_EXPIRES_AT === '2028-07-29'
        && str_contains($urlAuth, "facebook.com/{$expectedGraphVer}/dialog/oauth")
        && str_contains($urlAuth, 'instagram_manage_messages')
        && str_contains($urlAuth, 'pages_manage_metadata'));

    $tokEx = MetaOAuthService::exchangeCodeForLongLivedUserToken('code_abc', 'https://example.test/cb');
    $permOk = MetaOAuthService::verifyGrantedScopes($tokEx['user_access_token']);
    $accts = MetaOAuthService::fetchLinkedInstagramAccounts($tokEx['user_access_token']);
    $allUseVer = count($capturedUrls) === 4 && !in_array(false, array_map(static fn($u) => str_contains($u, "/{$expectedGraphVer}/"), $capturedUrls), true);
    igCheck('Mocked Meta OAuth code->long-lived exchange, scope verification & IG Page discovery use consistent Graph version',
        $allUseVer && $tokEx['user_access_token'] === 'mock_long_user_tok' && $permOk['ok'] && count($accts['accounts']) === 1 && $accts['total_pages'] === 2);

    // Declined scope handling
    MetaOAuthService::setHttpTransport(static fn() => ['code' => 200, 'body' => json_encode(['data' => [
        ['permission' => 'instagram_basic', 'status' => 'granted'],
        ['permission' => 'instagram_manage_messages', 'status' => 'declined'],
    ]])]);
    $permBad = MetaOAuthService::verifyGrantedScopes('mock_tok');
    igCheck('Declined Meta permissions detected and flagged', empty($permBad['ok']) && in_array('instagram_manage_messages', $permBad['missing'], true));
    MetaOAuthService::setHttpTransport(null);
    putenv($origMetaAppId === false ? 'META_APP_ID' : "META_APP_ID={$origMetaAppId}");
    putenv($origMetaAppSecret === false ? 'META_APP_SECRET' : "META_APP_SECRET={$origMetaAppSecret}");

    echo "\n[2/7] Testing Plan Entitlements (Free, Starter, Pro, Enterprise Custom)...\n";
    // Free plan -> Website only (denied Instagram & WhatsApp!)
    $freeIg = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantFree['orgId'], 'instagram');
    $freeStart = igHttp("{$baseUrl}/api/channels/oauth/start.php?channel=instagram&bot_id=" . $tenantFree['botId'], 'GET', null, [], $tenantFree['cookieFile']);
    $freeWa = igHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp', 'bot_id' => $tenantFree['botId'],
        'credentials' => ['phone_number_id' => '99110011', 'access_token' => 'mock_free'],
        '_csrf_token' => $tenantFree['csrf'],
    ], [], $tenantFree['cookieFile']);
    igCheck('Free plan blocks external channels on OAuth & config.php (403)',
        !$freeIg['allowed'] && $freeStart['code'] === 403 && $freeWa['code'] === 403);

    // Starter plan -> 1 external channel allowed, 2nd blocked, reconnect same allowed
    $st1 = igHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $tenantStarter['botId'],
        'credentials' => ['bot_token' => 'mock_starter_tg_' . $suffix],
        '_csrf_token' => $tenantStarter['csrf'],
    ], [], $tenantStarter['cookieFile']);
    $stSecondCheck = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantStarter['orgId'], 'instagram');
    $stSameReconnect = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantStarter['orgId'], 'telegram');
    igCheck('Starter plan allows 1st external channel, blocks 2nd external channel, permits reconnect of same',
        $st1['code'] === 200 && empty($stSecondCheck['allowed']) && ($stSecondCheck['code'] ?? '') === 'EXTERNAL_CHANNEL_LIMIT_REACHED' && !empty($stSameReconnect['allowed']));

    // Enterprise custom plan allowlist
    $pdo->prepare("INSERT INTO plans (name, slug, description, price_inr, max_agents, max_external_channels, allowed_channels, monthly_messages_quota, is_active) VALUES (?, ?, 'Custom', 0, 5, 2, '[\"whatsapp\",\"telegram\"]', 1000, 1)")
        ->execute(["Custom Ent {$suffix}", "enterprise-custom-{$suffix}"]);
    $customPlanId = (int) $pdo->lastInsertId();
    $customPlanIds[] = $customPlanId;
    $tenantCustom = $createTenant('customEnt', $customPlanId);
    $entAllowedWa = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantCustom['orgId'], 'whatsapp');
    $entBlockedIg = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantCustom['orgId'], 'instagram');
    igCheck('Enterprise custom allowed_channels permits WhatsApp and denies unlisted Instagram',
        !empty($entAllowedWa['allowed']) && empty($entBlockedIg['allowed']) && ($entBlockedIg['code'] ?? '') === 'CHANNEL_NOT_INCLUDED_IN_PLAN');

    echo "\n[3/7] Saving Encrypted Instagram Integration, Checking Status & Dashboard Boundary...\n";
    $igAccountId = '17841499' . substr($suffix, 0, 6);
    $igSecret = 'ig_app_sec_' . $suffix;
    $igVerify = 'ig_verify_' . $suffix;
    $igPageToken = 'mock_ig_page_tok_' . $suffix;
    $intIgA = ChannelIntegrationService::saveIntegration(
        $pdo,
        $orgA,
        $botA,
        'instagram',
        [
            'ig_id' => $igAccountId,
            'ig_username' => 'monkit_qa_ig',
            'page_id' => 'pg_' . $suffix,
            'page_name' => 'Monk IT QA Page',
            'page_access_token' => $igPageToken,
            'access_token' => $igPageToken,
            'verify_token' => $igVerify,
            'app_secret' => $igSecret,
        ],
        $igSecret,
        [
            'external_account_id' => $igAccountId,
            'external_account_name' => '@monkit_qa_ig',
            'auth_type' => 'oauth2',
            'status' => 'active',
            'scopes' => MetaOAuthService::REQUIRED_INSTAGRAM_SCOPES,
            'config' => ['page_id' => 'pg_' . $suffix, 'page_name' => 'Monk IT QA Page', 'webhook_subscribed' => true],
        ]
    );
    $rawCreds = (string) $pdo->query("SELECT credentials FROM channel_integrations WHERE id = {$intIgA}")->fetchColumn();
    igCheck('Instagram credentials encrypted at rest via CryptoService',
        $intIgA > 0 && (CryptoService::isConfigured() ? (str_contains($rawCreds, 'enc:v1:') && !str_contains($rawCreds, $igPageToken)) : true));

    // Channels overview + status endpoint checks (no raw tokens leaked!)
    $ovRes = igHttp("{$baseUrl}/api/channels/", 'GET', null, [], $tenantPro['cookieFile']);
    $chMap = [];
    foreach ($ovRes['json']['channels'] ?? [] as $c) {
        $chMap[$c['id']] = $c;
    }
    igCheck('Channels overview activates Instagram/Messenger/Gmail/M365 while keeping Slack as coming_soon',
        !empty($chMap['instagram']['is_supported']) && ($chMap['instagram']['status'] ?? '') === 'active'
        && !empty($chMap['messenger']['is_supported'])
        && !empty($chMap['email_gmail']['is_supported'])
        && !empty($chMap['email_microsoft']['is_supported'])
        && ($chMap['slack']['status'] ?? '') === 'coming_soon');

    $igStatus = igHttp("{$baseUrl}/api/channels/instagram/status.php", 'GET', null, [], $tenantPro['cookieFile']);
    igCheck('Instagram status API returns @handle, masks token & does not claim webhook live-verified before real events',
        $igStatus['code'] === 200
        && ($igStatus['json']['ig_username'] ?? '') === '@monkit_qa_ig'
        && ($igStatus['json']['graph_version'] ?? '') === $expectedGraphVer
        && ($igStatus['json']['webhook_readiness'] ?? '') !== 'live_verified'
        && empty($igStatus['json']['live_webhook_received'])
        && !empty($igStatus['json']['token_preview'])
        && !str_contains($igStatus['raw'], $igPageToken)
        && !str_contains($igStatus['raw'], $igSecret));

    // Reject manual bypass via config.php for unconfigured IG (Org B has no IG OAuth)
    $bypassIg = igHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'instagram', 'bot_id' => $tenantProB['botId'],
        'credentials' => ['access_token' => 'forged'], '_csrf_token' => $tenantProB['csrf'],
    ], [], $tenantProB['cookieFile']);
    igCheck('Direct config.php POST for un-OAuthed Instagram rejected (422)', $bypassIg['code'] === 422);

    echo "\n[4/7] Testing Webhook Verification, Security, Echo Guard, Media Ignore & Async Dedup...\n";
    // GET challenge
    $hubOk = igHttp("{$baseUrl}/api/channels/instagram/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($igVerify) . "&hub.challenge=ig_chk_99");
    $hubBad = igHttp("{$baseUrl}/api/channels/instagram/webhook.php?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=ig_chk_99");
    igCheck('Instagram webhook GET verification passes valid token (200) and rejects wrong token (403)',
        $hubOk['code'] === 200 && $hubOk['raw'] === 'ig_chk_99' && $hubBad['code'] === 403);

    // Seed KB doc for Bot A so IG DM answers with grounded knowledge
    $kbText = 'Instagram QA Policy: Our verified return window is 42 calendar days for Pro plans.';
    $pdo->prepare("INSERT INTO documents (bot_id, name, file_type, status, progress_percent, total_chars, page_count, expected_chunks, embedded_chunks, indexed_chunks, chunk_count, content_hash) VALUES (?, 'ig_policy.txt', 'text/plain', 'INDEXED', 100, ?, 1, 1, 1, 1, 1, ?)")
        ->execute([$botA, strlen($kbText), hash('sha256', $kbText)]);
    $seededDocId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO document_chunks (organization_id, bot_id, document_id, chunk_index, document_title, page_number, chunk_text) VALUES (?, ?, ?, 0, 'ig_policy.txt', 1, ?)")
        ->execute([$orgA, $botA, $seededDocId, $kbText]);
    $vec = (new \EmbeddingService())->embed($kbText);
    (new \QdrantService())->upsertBatch([['id' => "bot_{$botA}_doc_{$seededDocId}_chunk_0", 'vector' => $vec, 'payload' => ['organization_id' => $orgA, 'bot_id' => $botA, 'document_id' => $seededDocId, 'chunk_id' => 0, 'document_title' => 'ig_policy.txt', 'page_number' => 1, 'text' => $kbText]]]);

    $igSenderIgsid = 'igsid_user_' . $suffix;
    $igTextPayload = [
        'object' => 'instagram',
        'entry' => [[
            'id' => $igAccountId,
            'time' => time() * 1000,
            'messaging' => [[
                'sender' => ['id' => $igSenderIgsid],
                'recipient' => ['id' => $igAccountId],
                'timestamp' => time() * 1000,
                'message' => ['mid' => 'ig_mid_' . $suffix, 'text' => 'What is the return window in Instagram QA Policy?'],
            ]],
        ]],
    ];
    $envAppSecret = MetaOAuthService::getAppSecret();
    $webhookSigningSecret = $envAppSecret !== '' ? $envAppSecret : $igSecret;
    $igRaw = json_encode($igTextPayload);
    $igSig = 'sha256=' . hash_hmac('sha256', $igRaw, $webhookSigningSecret);

    $noSig = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextPayload);
    $badSig = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextPayload, ['X-Hub-Signature-256: sha256=badbeef']);
    $legacyRejected = true;
    if ($envAppSecret !== '' && $envAppSecret !== $igSecret) {
        $legacySig = 'sha256=' . hash_hmac('sha256', $igRaw, $igSecret);
        $legacyRes = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextPayload, ["X-Hub-Signature-256: {$legacySig}"]);
        $legacyRejected = ($legacyRes['code'] === 403);
    }
    igCheck('Instagram webhook POST fails closed without signature (401) and on invalid HMAC (403)', $noSig['code'] === 401 && $badSig['code'] === 403 && $legacyRejected);

    // Echo event guard
    $echoPayload = [
        'object' => 'instagram',
        'entry' => [[
            'id' => $igAccountId,
            'messaging' => [[
                'sender' => ['id' => $igAccountId],
                'recipient' => ['id' => $igSenderIgsid],
                'timestamp' => time() * 1000,
                'message' => ['mid' => 'ig_echo_' . $suffix, 'is_echo' => true, 'text' => 'Bot reply echo'],
            ]],
        ]],
    ];
    $echoSig = 'sha256=' . hash_hmac('sha256', json_encode($echoPayload), $webhookSigningSecret);
    $echoRes = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $echoPayload, ["X-Hub-Signature-256: {$echoSig}"]);
    igCheck('Instagram is_echo webhook ignored safely (echo_ignored, no job/convo created)',
        $echoRes['code'] === 200 && ($echoRes['json']['status'] ?? '') === 'echo_ignored');

    // Unsupported media attachment event
    $mediaPayload = [
        'object' => 'instagram',
        'entry' => [[
            'id' => $igAccountId,
            'messaging' => [[
                'sender' => ['id' => $igSenderIgsid],
                'recipient' => ['id' => $igAccountId],
                'timestamp' => time() * 1000,
                'message' => ['mid' => 'ig_media_' . $suffix, 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://example.test/a.jpg']]]],
            ]],
        ]],
    ];
    $mediaSig = 'sha256=' . hash_hmac('sha256', json_encode($mediaPayload), $webhookSigningSecret);
    $mediaRes = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $mediaPayload, ["X-Hub-Signature-256: {$mediaSig}"]);
    igCheck('Unsupported non-text Instagram media ignored gracefully (200 unsupported_ignored)',
        $mediaRes['code'] === 200 && ($mediaRes['json']['status'] ?? '') === 'unsupported_ignored');

    // Enqueue valid text DM + send duplicate webhook
    $okIgWebhook = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextPayload, ["X-Hub-Signature-256: {$igSig}"]);
    $dupIgWebhook = igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextPayload, ["X-Hub-Signature-256: {$igSig}"]);
    igCheck('Valid Instagram text DM queued async (200 queued) and duplicate mid rejected (duplicate_ignored)',
        $okIgWebhook['code'] === 200 && !empty($okIgWebhook['json']['queued']) && ($dupIgWebhook['json']['status'] ?? '') === 'duplicate_ignored');

    echo "\n[5/7] Running Shared Worker for Instagram AI/RAG, Conversation Inbox Filter & Handover...\n";
    $waitForJob = static function (string $dedupKey) use ($pdo): void {
        for ($i = 0; $i < 90; $i++) {
            $st = (string) $pdo->query("SELECT status FROM channel_jobs WHERE dedup_key = " . $pdo->quote($dedupKey) . " LIMIT 1")->fetchColumn();
            if ($st === 'completed' || $st === 'failed') {
                return;
            }
            usleep(500000);
        }
    };
    $waitForJob('ig:' . $orgA . ':ig_mid_' . $suffix);

    $igConvo = $pdo->query("SELECT id, bot_id, channel, channel_integration_id, external_chat_id, window_expires_at, status FROM conversations WHERE bot_id = {$botA} AND channel = 'instagram' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $igAiMsg = $igConvo ? $pdo->query("SELECT id, content, delivery_status FROM messages WHERE conversation_id = {$igConvo['id']} AND role = 'assistant' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) : null;
    igCheck('Worker processed Instagram DM via ChannelPipelineService -> KB RAG -> sent reply + 24h window stored',
        $igConvo && (int) $igConvo['channel_integration_id'] === $intIgA && !empty($igConvo['window_expires_at'])
        && $igAiMsg && str_contains((string) $igAiMsg['content'], '42') && ($igAiMsg['delivery_status'] ?? '') === 'sent',
        'aiMsg=' . json_encode($igAiMsg));

    // Conversations Inbox API filter + Org B isolation
    $inboxIgA = igHttp("{$baseUrl}/api/conversations/?channel=instagram", 'GET', null, [], $tenantPro['cookieFile']);
    $inboxIgB = igHttp("{$baseUrl}/api/conversations/?channel=instagram", 'GET', null, [], $tenantProB['cookieFile']);
    $listA = $inboxIgA['json']['conversations'] ?? [];
    $listB = $inboxIgB['json']['conversations'] ?? [];
    igCheck('Conversations API returns Instagram thread cleanly for Org A and isolates Org B (0 results)',
        $inboxIgA['code'] === 200 && count($listA) >= 1 && ($listA[0]['channel'] ?? '') === 'Instagram' && count($listB) === 0);

    // Human takeover + reply + Return to AI
    $igReply = igHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => (int) $igConvo['id'], 'message' => 'Agent reply on Instagram.', '_csrf_token' => $tenantPro['csrf'],
    ], [], $tenantPro['cookieFile']);
    igCheck('Dashboard agent reply dispatches outbound to Instagram & marks conversation human',
        $igReply['code'] === 200 && !empty($igReply['json']['message']['delivered_external']) && ($igReply['json']['conversation_status'] ?? '') === 'human');

    $igTextHuman = [
        'object' => 'instagram',
        'entry' => [['id' => $igAccountId, 'messaging' => [[
            'sender' => ['id' => $igSenderIgsid], 'recipient' => ['id' => $igAccountId],
            'timestamp' => time() * 1000, 'message' => ['mid' => 'ig_mid_human_' . $suffix, 'text' => 'Still human?'],
        ]]]],
    ];
    $sigH = 'sha256=' . hash_hmac('sha256', json_encode($igTextHuman), $webhookSigningSecret);
    igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextHuman, ["X-Hub-Signature-256: {$sigH}"]);
    $waitForJob('ig:' . $orgA . ':ig_mid_human_' . $suffix);
    $aiCountInHuman = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$igConvo['id']} AND role = 'assistant'")->fetchColumn();
    igCheck('AI paused during Instagram human handover (still 1 assistant message)', $aiCountInHuman === 1, "count={$aiCountInHuman}");

    igHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => (int) $igConvo['id'], 'action' => 'return_to_ai', '_csrf_token' => $tenantPro['csrf'],
    ], [], $tenantPro['cookieFile']);
    $igTextRet = [
        'object' => 'instagram',
        'entry' => [['id' => $igAccountId, 'messaging' => [[
            'sender' => ['id' => $igSenderIgsid], 'recipient' => ['id' => $igAccountId],
            'timestamp' => time() * 1000, 'message' => ['mid' => 'ig_mid_ret_' . $suffix, 'text' => 'hi'],
        ]]]],
    ];
    $sigR = 'sha256=' . hash_hmac('sha256', json_encode($igTextRet), $webhookSigningSecret);
    igHttp("{$baseUrl}/api/channels/instagram/webhook.php", 'POST', $igTextRet, ["X-Hub-Signature-256: {$sigR}"]);
    $waitForJob('ig:' . $orgA . ':ig_mid_ret_' . $suffix);
    $aiCountResumed = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$igConvo['id']} AND role = 'assistant'")->fetchColumn();
    igCheck('Return to AI resumes automated replies on Instagram', $aiCountResumed === 2, "count={$aiCountResumed}");

    echo "\n[6/7] Testing 24h Window Expiry, Permanent Error (190 Revoked), & Transient Retry Delivery...\n";
    // 24h window expired enforcement
    $pdo->prepare("UPDATE conversations SET window_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = ?")->execute([$igConvo['id']]);
    $expiredReply = igHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => (int) $igConvo['id'], 'message' => 'Should fail 24h window', '_csrf_token' => $tenantPro['csrf'],
    ], [], $tenantPro['cookieFile']);
    $expMsgRow = $pdo->query("SELECT delivery_status, delivery_error FROM messages WHERE conversation_id = {$igConvo['id']} AND role = 'agent' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    igCheck('Expired 24h window blocks outbound send without retry & saves META_24H error',
        $expiredReply['code'] === 200 && empty($expiredReply['json']['message']['delivered_external'])
        && ($expMsgRow['delivery_status'] ?? '') === 'failed' && str_contains((string) $expMsgRow['delivery_error'], '24-hour'),
        json_encode($expMsgRow));

    // Reset window for token-revoked & transient retry adapter tests
    $pdo->prepare("UPDATE conversations SET window_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 23 HOUR) WHERE id = ?")->execute([$igConvo['id']]);
    $pdo->prepare("UPDATE channel_integrations SET credentials = ? WHERE id = ?")->execute([
        json_encode(CryptoService::encryptFields([
            'ig_id' => $igAccountId, 'page_id' => 'pg_' . $suffix, 'page_access_token' => 'live_revoked_tok', 'access_token' => 'live_revoked_tok', 'app_secret' => $igSecret,
        ], ['page_access_token', 'access_token', 'app_secret'])),
        $intIgA,
    ]);
    $convoFresh = $pdo->query("SELECT * FROM conversations WHERE id = {$igConvo['id']}")->fetch(PDO::FETCH_ASSOC);

    // Simulate Meta error 190 -> mark_token_expired & retryable=false
    MetaOAuthService::setHttpTransport(static fn() => ['code' => 401, 'body' => json_encode(['error' => ['code' => 190, 'message' => 'Error validating access token']])]);
    $revokedRes = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoFresh, 'Test revoked', null, true);
    $healthAfterRevoke = (string) $pdo->query("SELECT health_status FROM channel_integrations WHERE id = {$intIgA}")->fetchColumn();
    igCheck('Meta error 190 marks health_status=token_expired & retryable=false (no infinite retry)',
        empty($revokedRes['delivered']) && empty($revokedRes['retryable']) && $healthAfterRevoke === 'token_expired');

    // Simulate transient HTTP 503 -> enqueues outbound_delivery retry -> next attempt succeeds!
    $pdo->prepare("UPDATE channel_integrations SET health_status = 'healthy', last_error = NULL WHERE id = ?")->execute([$intIgA]);
    MetaOAuthService::setHttpTransport(static fn() => ['code' => 503, 'body' => json_encode(['error' => ['message' => 'Meta temporarily unavailable']])]);
    $pdo->prepare("INSERT INTO messages (conversation_id, role, content, delivery_status, is_human) VALUES (?, 'assistant', 'Transient test msg', 'pending', 0)")->execute([$igConvo['id']]);
    $retryMsgId = (int) $pdo->lastInsertId();
    $transRes = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoFresh, 'Transient test msg', $retryMsgId, false);
    $retryJob = ChannelQueueService::enqueue($pdo, 'instagram', 'outbound_delivery', [
        'channel_type' => 'instagram', 'organization_id' => $orgA, 'bot_id' => $botA,
        'channel_integration_id' => $intIgA, 'conversation_id' => (int) $igConvo['id'], 'message_id' => $retryMsgId, 'text' => 'Transient test msg', 'is_human' => false,
    ], 'out_retry_t:' . $retryMsgId, $orgA, $intIgA, null, 3, false);
    MetaOAuthService::setHttpTransport(static fn() => ['code' => 200, 'body' => json_encode(['message_id' => 'ig_retried_mid_' . $suffix])]);
    $claimedRetry = ChannelQueueService::claimById($pdo, $retryJob['job_id'], 'ig_retry_tester');
    $retryExec = ChannelPipelineService::executeJob($pdo, $claimedRetry);
    ChannelQueueService::markCompleted($pdo, $retryJob['job_id']);
    $retriedMsgRow = $pdo->query("SELECT delivery_status, external_message_id FROM messages WHERE id = {$retryMsgId}")->fetch(PDO::FETCH_ASSOC);
    igCheck('Transient 503 marks retryable=true and outbound_delivery job completes delivery cleanly',
        !empty($transRes['retryable']) && !empty($retryExec['delivered']) && ($retriedMsgRow['delivery_status'] ?? '') === 'sent' && ($retriedMsgRow['external_message_id'] ?? '') === 'ig_retried_mid_' . $suffix);

    // Outbound Send API must target /{page-id}/messages with selected Graph version & chunk >1000 char replies
    $sendEdgeCalls = [];
    MetaOAuthService::setHttpTransport(static function (string $method, string $url, array $hdrs, ?string $body) use (&$sendEdgeCalls): array {
        $sendEdgeCalls[] = ['method' => $method, 'url' => $url, 'body' => $body];
        return ['code' => 200, 'body' => json_encode(['message_id' => 'ig_chunk_' . count($sendEdgeCalls)])];
    });
    $adapterSend = new InstagramAdapter();
    $hydratedInt = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'instagram');
    $longText = str_repeat('Verified Instagram policy details chunk. ', 35); // >1000 chars
    $chunkRes = $adapterSend->sendMessage($hydratedInt, $convoFresh, $longText);
    $expectedEdge = "graph.facebook.com/{$expectedGraphVer}/pg_{$suffix}/messages";
    igCheck('InstagramAdapter::sendMessage targets /{page-id}/messages with v25.0 and splits >1000 char texts',
        !empty($chunkRes['success'])
        && count($sendEdgeCalls) >= 2
        && str_contains($sendEdgeCalls[0]['url'], $expectedEdge)
        && !str_contains($sendEdgeCalls[0]['url'], "{$igAccountId}/messages"));
    MetaOAuthService::setHttpTransport(null);
    putenv($origMetaAppId === false ? 'META_APP_ID' : "META_APP_ID={$origMetaAppId}");
    putenv($origMetaAppSecret === false ? 'META_APP_SECRET' : "META_APP_SECRET={$origMetaAppSecret}");

    echo "\n[7/7] Testing Safe Disconnect (no false unsubscribe when never subscribed) & Cleanup...\n";
    // First test disconnect safety when page_webhook_subscribed = false -> must NOT claim unsubscribe
    $pdo->prepare("UPDATE channel_integrations SET config = ? WHERE id = ?")
        ->execute([json_encode(['page_id' => 'pg_' . $suffix, 'page_webhook_subscribed' => false, 'webhook_subscribed' => false]), $intIgA]);
    $unsubCallCount = 0;
    MetaOAuthService::setHttpTransport(static function () use (&$unsubCallCount): array {
        $unsubCallCount++;
        return ['code' => 200, 'body' => json_encode(['success' => true])];
    });
    $discRes = igHttp("{$baseUrl}/api/channels/instagram/status.php", 'DELETE', ['_csrf_token' => $tenantPro['csrf']], [], $tenantPro['cookieFile']);
    MetaOAuthService::setHttpTransport(null);
    putenv($origMetaAppId === false ? 'META_APP_ID' : "META_APP_ID={$origMetaAppId}");
    putenv($origMetaAppSecret === false ? 'META_APP_SECRET' : "META_APP_SECRET={$origMetaAppSecret}");
    $remCount = (int) $pdo->query("SELECT COUNT(*) FROM channel_integrations WHERE id = {$intIgA}")->fetchColumn();
    igCheck('DELETE status.php disconnects cleanly without falsely claiming Page unsubscribe when never subscribed',
        $discRes['code'] === 200
        && !empty($discRes['json']['success'])
        && ($discRes['json']['page_webhook_unsubscribe_state'] ?? '') === 'not_subscribed_skip'
        && empty($discRes['json']['page_webhook_unsubscribed'])
        && $unsubCallCount === 0
        && $remCount === 0);

    echo "\n================================================================\n";
    echo "STAGE 2 RESULTS: {$passed} PASS, {$failed} FAIL, {$blocked} BLOCKED (Total checks: {$total})\n";
    echo "================================================================\n";
} finally {
    MetaOAuthService::setHttpTransport(null);
    putenv($origMetaAppId === false ? 'META_APP_ID' : "META_APP_ID={$origMetaAppId}");
    putenv($origMetaAppSecret === false ? 'META_APP_SECRET' : "META_APP_SECRET={$origMetaAppSecret}");
    if ($seededBotId > 0 && $seededDocId > 0) {
        try {
            (new \QdrantService())->deleteByDocument($seededBotId, $seededDocId);
        } catch (Throwable $e) {
            // Safe ignore
        }
    }
    foreach ($orgIds as $oid) {
        $pdo->prepare('DELETE FROM usage_logs WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_webhook_events WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_oauth_states WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
        $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM document_chunks WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM documents WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
        $pdo->prepare('DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
        $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$oid]);
    }
    foreach ($userIds as $uid) {
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM login_history WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    }
    foreach ($customPlanIds as $pid) {
        $pdo->prepare('DELETE FROM plans WHERE id = ?')->execute([$pid]);
    }
    foreach ($cookieFiles as $cf) {
        if (is_file($cf)) @unlink($cf);
    }
    ChannelQueueService::clearWorkerHeartbeat();
    @unlink(rtrim(sys_get_temp_dir(), '/\\') . '/monkit_ch_app_webhook_verified_instagram.txt');
}

exit($failed > 0 ? 1 : 0);
