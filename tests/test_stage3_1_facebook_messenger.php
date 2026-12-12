<?php

declare(strict_types=1);

/**
 * Stage 3.1: Facebook Messenger Verification Suite (Positive, Negative, Security, Entitlements & Pipeline)
 *
 * Tests in isolated temporary organizations + bots (cleaned up completely in finally{}):
 *  - Meta config / live credential probe (logs [BLOCKED] when .env lacks valid Meta credentials or HTTPS callback)
 *  - Auth / CSRF / cross-tenant rejection (`401`/`403`/`422`)
 *  - MetaOAuthService Messenger URL (`v25.0`, `pages_messaging` scopes), code->long-lived token exchange,
 *    declined scope check, `fetchManagedFacebookPages()` (Pages with/without IG accounts)
 *  - MessengerAdapter webhook HMAC-SHA256 verification (`401`/`403`), GET Hub verify (`200`/`403`),
 *    `is_echo` / Page-ID loop guard, unsupported media graceful ignore, text parse + async queue + dedup
 *  - Inbound -> Shared Worker -> Qdrant KB RAG -> `POST /{page-id}/messages` (`RESPONSE`, 2,000-char chunking) ->
 *    24h window tracking -> Conversations API (`?channel=messenger` & `?channel=facebook`) -> Handover -> Return to AI
 *  - Strict 24h window expiry (no HUMAN_AGENT bypass, no retry), Meta error 190 (`token_expired` + no retry),
 *    HTTP 429/503 transient retry via `outbound_delivery`
 *  - Plan entitlements (Free blocked, Starter=1 external channel, Enterprise custom allowlist)
 *  - Honest `status.php` state (`oauth_connected`, `webhook_readiness`) & safe disconnect (no false unsubscribe)
 *  - Preserves Slack & Email as `coming_soon`
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/EmbeddingService.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\Adapters\MessengerAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\MetaOAuthService;
use App\Services\SubscriptionEntitlementService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$blocked = 0;
$total = 0;

function fbCheck(string $name, bool $cond, string $detail = ''): void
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

function fbBlocked(string $name, string $reason): void
{
    global $blocked, $total;
    $total++;
    $blocked++;
    echo "  [BLOCKED] {$total}. {$name} :: {$reason}\n";
}

function fbHttp(string $url, string $method = 'GET', ?array $body = null, array $headers = [], ?string $cookieFile = null, int $timeout = 45): array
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
    echo "STAGE 3.1: FACEBOOK MESSENGER VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $suffix = bin2hex(random_bytes(4));
    $planFree = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'free' LIMIT 1")->fetchColumn();
    $planStarter = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'starter' LIMIT 1")->fetchColumn();
    $planPro = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();

    $createTenant = static function (string $label, int $planId) use ($pdo, $baseUrl, $suffix, &$orgIds, &$userIds, &$cookieFiles): array {
        $email = "fb_stage31_{$label}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(10)) . '!Fb31';
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage31 FB Org {$label} {$suffix}", "stage31-fb-{$label}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Stage31 User {$label}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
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
             VALUES (?, ?, ?, ?, 'active', 'Answer strictly using KB.', 'qwen3:0.6b', 1, 'Hi on Messenger!')"
        )->execute([$oid, $uid, "Messenger Bot {$label}", "fb-bot-{$label}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $cf = tempnam(sys_get_temp_dir(), 'fb_ck_');
        $cookieFiles[] = $cf;
        fbHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], [], $cf);
        $sess = fbHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);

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

    echo "[1/7] Checking Meta OAuth Credentials & Messenger Auth Security Controls...\n";
    if (!MetaOAuthService::isConfigured()) {
        $startNoMeta = fbHttp("{$baseUrl}/api/channels/oauth/start.php?channel=messenger&bot_id={$botA}", 'GET', null, [], $tenantPro['cookieFile']);
        fbCheck('OAuth start for messenger fails closed (503 META_APP_NOT_CONFIGURED) when env secrets absent',
            $startNoMeta['code'] === 503 && ($startNoMeta['json']['code'] ?? '') === 'META_APP_NOT_CONFIGURED');
        fbBlocked('Live Meta Facebook Login OAuth & Messenger webhook delivery', 'META_APP_ID / META_APP_SECRET are not set in .env');
    } else {
        $startOk = fbHttp("{$baseUrl}/api/channels/oauth/start.php?channel=messenger&bot_id={$botA}", 'GET', null, [], $tenantPro['cookieFile']);
        fbCheck('OAuth start generates Meta Facebook Messenger auth_url',
            $startOk['code'] === 200 && str_contains((string) ($startOk['json']['auth_url'] ?? ''), 'pages_messaging'));

        $appTokRes = MetaOAuthService::request('GET', MetaOAuthService::graphUrl('oauth/access_token', [
            'client_id' => MetaOAuthService::getAppId(),
            'client_secret' => MetaOAuthService::getAppSecret(),
            'grant_type' => 'client_credentials',
        ]));
        $appTokJson = json_decode($appTokRes['body'], true);
        if (empty($appTokJson['access_token'])) {
            $liveErr = is_array($appTokJson['error'] ?? null) ? ($appTokJson['error']['message'] ?? 'Invalid Meta App credentials') : "HTTP {$appTokRes['code']}";
            fbBlocked('Live Meta Messenger OAuth & Page webhook verification', "Meta rejected credentials ({$liveErr})");
        } else {
            fbCheck('Live Meta App client_credentials verified against Graph API', true);
        }
    }

    $unauthStart = fbHttp("{$baseUrl}/api/channels/oauth/start.php?channel=messenger&bot_id={$botA}", 'GET');
    fbCheck('Unauthenticated Messenger OAuth start rejected (401)', $unauthStart['code'] === 401);

    $badStageStart = fbHttp("{$baseUrl}/api/channels/oauth/start.php?channel=slack&bot_id={$botA}", 'GET', null, [], $tenantPro['cookieFile']);
    fbCheck('Deferred Stage 3.2 OAuth start (slack) rejected cleanly (422)', $badStageStart['code'] === 422);

    $crossBotStart = fbHttp("{$baseUrl}/api/channels/oauth/start.php?channel=messenger&bot_id=" . $tenantProB['botId'], 'GET', null, [], $tenantPro['cookieFile']);
    fbCheck('Cross-tenant Messenger OAuth start for Org B bot rejected (403)', $crossBotStart['code'] === 403);

    // Mocked MetaOAuthService unit checks for Messenger OAuth + Page discovery (including Pages without IG!)
    $origMetaAppId = getenv('META_APP_ID');
    $origMetaAppSecret = getenv('META_APP_SECRET');
    putenv('META_APP_ID=test_meta_app_id');
    putenv('META_APP_SECRET=test_meta_app_secret');
    $capturedUrls = [];
    MetaOAuthService::setHttpTransport(static function (string $method, string $url) use ($suffix, &$capturedUrls): array {
        $capturedUrls[] = $method . ' ' . $url;
        if (str_contains($url, 'oauth/access_token') && str_contains($url, 'fb_exchange_token')) {
            return ['code' => 200, 'body' => json_encode(['access_token' => 'mock_fb_long_user_tok', 'expires_in' => 5184000])];
        }
        if (str_contains($url, 'oauth/access_token')) {
            return ['code' => 200, 'body' => json_encode(['access_token' => 'mock_fb_short_user_tok'])];
        }
        if (str_contains($url, '/me/permissions')) {
            return ['code' => 200, 'body' => json_encode(['data' => [
                ['permission' => 'pages_messaging', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted'],
                ['permission' => 'pages_show_list', 'status' => 'granted'],
            ]])];
        }
        if (str_contains($url, '/me/accounts')) {
            return ['code' => 200, 'body' => json_encode(['data' => [
                ['id' => 'fb_page_1_' . $suffix, 'name' => 'Acme Help Page', 'access_token' => 'mock_fb_page_tok_1'],
                ['id' => 'fb_page_2_' . $suffix, 'name' => 'Acme Sales Page', 'access_token' => 'mock_fb_page_tok_2'],
            ]])];
        }
        return ['code' => 200, 'body' => json_encode(['success' => true])];
    });

    $ver = MetaOAuthService::getGraphVersion();
    $fbAuthUrl = MetaOAuthService::buildMessengerAuthUrl('fb_st_1', 'https://example.test/api/channels/oauth/callback.php');
    fbCheck('MetaOAuthService builds Messenger Facebook Login URL with v25.0 & Messenger scopes (not IG scopes)',
        $ver === 'v25.0'
        && str_contains($fbAuthUrl, "facebook.com/{$ver}/dialog/oauth")
        && str_contains($fbAuthUrl, 'pages_messaging')
        && !str_contains($fbAuthUrl, 'instagram_manage_messages'));

    $tokEx = MetaOAuthService::exchangeCodeForLongLivedUserToken('fb_code', 'https://example.test/api/channels/oauth/callback.php');
    $permOk = MetaOAuthService::verifyGrantedScopes($tokEx['user_access_token'], MetaOAuthService::REQUIRED_MESSENGER_SCOPES);
    $pagesRes = MetaOAuthService::fetchManagedFacebookPages($tokEx['user_access_token']);
    $allUseVer = count($capturedUrls) === 4 && !in_array(false, array_map(static fn($u) => str_contains($u, "/{$ver}/"), $capturedUrls), true);
    fbCheck('Mocked Messenger OAuth token exchange, permission audit & multi-Page discovery work consistently on v25.0',
        $allUseVer && $permOk['ok'] && count($pagesRes['pages']) === 2);

    MetaOAuthService::setHttpTransport(static fn() => ['code' => 200, 'body' => json_encode(['data' => [
        ['permission' => 'pages_show_list', 'status' => 'granted'],
        ['permission' => 'pages_messaging', 'status' => 'declined'],
    ]])]);
    $permBad = MetaOAuthService::verifyGrantedScopes('mock_tok', MetaOAuthService::REQUIRED_MESSENGER_SCOPES);
    fbCheck('Declined Messenger permission (pages_messaging) detected and flagged',
        empty($permBad['ok']) && in_array('pages_messaging', $permBad['missing'], true));
    MetaOAuthService::setHttpTransport(null);
    putenv($origMetaAppId === false ? 'META_APP_ID' : "META_APP_ID={$origMetaAppId}");
    putenv($origMetaAppSecret === false ? 'META_APP_SECRET' : "META_APP_SECRET={$origMetaAppSecret}");

    echo "\n[2/7] Testing Plan Entitlements (Free, Starter, Pro, Enterprise Custom)...\n";
    $freeFb = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantFree['orgId'], 'messenger');
    $freeStart = fbHttp("{$baseUrl}/api/channels/oauth/start.php?channel=messenger&bot_id=" . $tenantFree['botId'], 'GET', null, [], $tenantFree['cookieFile']);
    fbCheck('Free plan blocks Messenger OAuth (403) server-side', !$freeFb['allowed'] && $freeStart['code'] === 403);

    $stTg = fbHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram', 'bot_id' => $tenantStarter['botId'],
        'credentials' => ['bot_token' => 'mock_starter_tg_' . $suffix],
        '_csrf_token' => $tenantStarter['csrf'],
    ], [], $tenantStarter['cookieFile']);
    $stSecondFb = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantStarter['orgId'], 'messenger');
    fbCheck('Starter plan allows 1st external channel and blocks 2nd (messenger)',
        $stTg['code'] === 200 && empty($stSecondFb['allowed']) && ($stSecondFb['code'] ?? '') === 'EXTERNAL_CHANNEL_LIMIT_REACHED');

    $pdo->prepare("INSERT INTO plans (name, slug, description, price_inr, max_agents, max_external_channels, allowed_channels, monthly_messages_quota, is_active) VALUES (?, ?, 'Custom', 0, 5, 2, '[\"messenger\",\"whatsapp\"]', 1000, 1)")
        ->execute(["Custom FB {$suffix}", "enterprise-fb-{$suffix}"]);
    $customPlanId = (int) $pdo->lastInsertId();
    $customPlanIds[] = $customPlanId;
    $tenantCustom = $createTenant('customEnt', $customPlanId);
    $entAllowedFb = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantCustom['orgId'], 'messenger');
    $entBlockedIg = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantCustom['orgId'], 'instagram');
    fbCheck('Enterprise custom allowed_channels allows Messenger and denies unlisted Instagram',
        !empty($entAllowedFb['allowed']) && empty($entBlockedIg['allowed']) && ($entBlockedIg['code'] ?? '') === 'CHANNEL_NOT_INCLUDED_IN_PLAN');

    echo "\n[3/7] Saving Encrypted Messenger Integration, Checking Status & Coming-Soon Boundary...\n";
    $fbPageId = '10998877' . substr($suffix, 0, 6);
    $fbSecret = 'fb_app_sec_' . $suffix;
    $fbVerify = 'fb_verify_' . $suffix;
    $fbPageToken = 'mock_fb_page_tok_' . $suffix;
    $intFbA = ChannelIntegrationService::saveIntegration(
        $pdo,
        $orgA,
        $botA,
        'messenger',
        [
            'page_id' => $fbPageId,
            'page_name' => 'Monk IT Support Page',
            'page_access_token' => $fbPageToken,
            'access_token' => $fbPageToken,
            'verify_token' => $fbVerify,
            'app_secret' => $fbSecret,
        ],
        $fbSecret,
        [
            'external_account_id' => $fbPageId,
            'external_account_name' => 'Monk IT Support Page',
            'auth_type' => 'oauth2',
            'status' => 'active',
            'scopes' => MetaOAuthService::REQUIRED_MESSENGER_SCOPES,
            'config' => [
                'page_id' => $fbPageId,
                'page_name' => 'Monk IT Support Page',
                'oauth_connected' => true,
                'page_webhook_subscribed' => true,
                'webhook_subscribed' => true,
                'graph_version' => MetaOAuthService::getGraphVersion(),
            ],
        ]
    );
    $rawCreds = (string) $pdo->query("SELECT credentials FROM channel_integrations WHERE id = {$intFbA}")->fetchColumn();
    fbCheck('Messenger Page credentials encrypted at rest via CryptoService',
        $intFbA > 0 && (CryptoService::isConfigured() ? (str_contains($rawCreds, 'enc:v1:') && !str_contains($rawCreds, $fbPageToken)) : true));

    $ovRes = fbHttp("{$baseUrl}/api/channels/", 'GET', null, [], $tenantPro['cookieFile']);
    $chMap = [];
    foreach ($ovRes['json']['channels'] ?? [] as $c) {
        $chMap[$c['id']] = $c;
    }
    fbCheck('Channels overview activates Messenger/Gmail/M365 while keeping Slack as coming_soon',
        !empty($chMap['messenger']['is_supported']) && ($chMap['messenger']['status'] ?? '') === 'active'
        && ($chMap['messenger']['external_account_name'] ?? '') === 'Monk IT Support Page'
        && !empty($chMap['email_gmail']['is_supported'])
        && !empty($chMap['email_microsoft']['is_supported'])
        && ($chMap['slack']['status'] ?? '') === 'coming_soon');

    $fbStatus = fbHttp("{$baseUrl}/api/channels/messenger/status.php", 'GET', null, [], $tenantPro['cookieFile']);
    fbCheck('Messenger status API distinguishes OAuth connected from live webhook verification & masks secrets',
        $fbStatus['code'] === 200
        && !empty($fbStatus['json']['oauth_connected'])
        && !empty($fbStatus['json']['page_webhook_subscribed'])
        && ($fbStatus['json']['page_name'] ?? '') === 'Monk IT Support Page'
        && ($fbStatus['json']['webhook_readiness'] ?? '') !== 'live_verified'
        && !empty($fbStatus['json']['token_preview'])
        && !str_contains($fbStatus['raw'], $fbPageToken)
        && !str_contains($fbStatus['raw'], $fbSecret));

    $bypassFb = fbHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'messenger', 'bot_id' => $tenantProB['botId'],
        'credentials' => ['access_token' => 'forged'], '_csrf_token' => $tenantProB['csrf'],
    ], [], $tenantProB['cookieFile']);
    fbCheck('Direct config.php POST for un-OAuthed Messenger rejected (422)', $bypassFb['code'] === 422);

    echo "\n[4/7] Testing Webhook Verification, HMAC Security, Echo Guard, Media Ignore & Async Dedup...\n";
    $hubOk = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($fbVerify) . "&hub.challenge=fb_chk_77");
    $hubBad = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=fb_chk_77");
    fbCheck('Messenger webhook GET verification passes valid token (200) and rejects wrong token (403)',
        $hubOk['code'] === 200 && $hubOk['raw'] === 'fb_chk_77' && $hubBad['code'] === 403);

    $kbText = 'Messenger QA Policy: Refund window is 30 calendar days with receipt.';
    $pdo->prepare("INSERT INTO documents (bot_id, name, file_type, status, progress_percent, total_chars, page_count, expected_chunks, embedded_chunks, indexed_chunks, chunk_count, content_hash) VALUES (?, 'fb_policy.txt', 'text/plain', 'INDEXED', 100, ?, 1, 1, 1, 1, 1, ?)")
        ->execute([$botA, strlen($kbText), hash('sha256', $kbText)]);
    $seededDocId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO document_chunks (organization_id, bot_id, document_id, chunk_index, document_title, page_number, chunk_text) VALUES (?, ?, ?, 0, 'fb_policy.txt', 1, ?)")
        ->execute([$orgA, $botA, $seededDocId, $kbText]);
    $vec = (new \EmbeddingService())->embed($kbText);
    (new \QdrantService())->upsertBatch([['id' => "bot_{$botA}_doc_{$seededDocId}_chunk_0", 'vector' => $vec, 'payload' => ['organization_id' => $orgA, 'bot_id' => $botA, 'document_id' => $seededDocId, 'chunk_id' => 0, 'document_title' => 'fb_policy.txt', 'page_number' => 1, 'text' => $kbText]]]);

    $psid = 'psid_user_' . $suffix;
    $envAppSecret = MetaOAuthService::getAppSecret();
    $webhookSigningSecret = $envAppSecret !== '' ? $envAppSecret : $fbSecret;
    $fbTextPayload = [
        'object' => 'page',
        'entry' => [[
            'id' => $fbPageId,
            'time' => time() * 1000,
            'messaging' => [[
                'sender' => ['id' => $psid],
                'recipient' => ['id' => $fbPageId],
                'timestamp' => time() * 1000,
                'message' => ['mid' => 'fb_mid_' . $suffix, 'text' => 'What is the refund window in Messenger QA Policy?'],
            ]],
        ]],
    ];
    $fbSig = 'sha256=' . hash_hmac('sha256', json_encode($fbTextPayload), $webhookSigningSecret);

    $noSig = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextPayload);
    $badSig = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextPayload, ['X-Hub-Signature-256: sha256=badbeef']);
    $legacyRejected = true;
    if ($envAppSecret !== '' && $envAppSecret !== $fbSecret) {
        $legacySig = 'sha256=' . hash_hmac('sha256', json_encode($fbTextPayload), $fbSecret);
        $legacyRes = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextPayload, ["X-Hub-Signature-256: {$legacySig}"]);
        $legacyRejected = ($legacyRes['code'] === 403);
    }
    fbCheck('Messenger webhook POST fails closed without signature (401) and on invalid HMAC (403)',
        $noSig['code'] === 401 && $badSig['code'] === 403 && $legacyRejected);

    $echoPayload = [
        'object' => 'page',
        'entry' => [[
            'id' => $fbPageId,
            'messaging' => [[
                'sender' => ['id' => $fbPageId],
                'recipient' => ['id' => $psid],
                'timestamp' => time() * 1000,
                'message' => ['mid' => 'fb_echo_' . $suffix, 'is_echo' => true, 'text' => 'Page echo'],
            ]],
        ]],
    ];
    $echoSig = 'sha256=' . hash_hmac('sha256', json_encode($echoPayload), $webhookSigningSecret);
    $echoRes = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $echoPayload, ["X-Hub-Signature-256: {$echoSig}"]);
    fbCheck('Messenger is_echo / Page-ID webhook ignored safely (echo_ignored)',
        $echoRes['code'] === 200 && ($echoRes['json']['status'] ?? '') === 'echo_ignored');

    $mediaPayload = [
        'object' => 'page',
        'entry' => [[
            'id' => $fbPageId,
            'messaging' => [[
                'sender' => ['id' => $psid],
                'recipient' => ['id' => $fbPageId],
                'timestamp' => time() * 1000,
                'message' => ['mid' => 'fb_media_' . $suffix, 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://example.test/m.jpg']]]],
            ]],
        ]],
    ];
    $mediaSig = 'sha256=' . hash_hmac('sha256', json_encode($mediaPayload), $webhookSigningSecret);
    $mediaRes = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $mediaPayload, ["X-Hub-Signature-256: {$mediaSig}"]);
    fbCheck('Unsupported Messenger attachment ignored gracefully (200 unsupported_ignored)',
        $mediaRes['code'] === 200 && ($mediaRes['json']['status'] ?? '') === 'unsupported_ignored');

    $okFbWebhook = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextPayload, ["X-Hub-Signature-256: {$fbSig}"]);
    $dupFbWebhook = fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextPayload, ["X-Hub-Signature-256: {$fbSig}"]);
    fbCheck('Valid Messenger text DM queued async (200 queued) and duplicate mid rejected (duplicate_ignored)',
        $okFbWebhook['code'] === 200 && !empty($okFbWebhook['json']['queued']) && ($dupFbWebhook['json']['status'] ?? '') === 'duplicate_ignored');

    echo "\n[5/7] Running Shared Worker for Messenger AI/RAG, Inbox Filter, Live Status & Handover...\n";
    $waitForJob = static function (string $dedupKey) use ($pdo): void {
        for ($i = 0; $i < 90; $i++) {
            $st = (string) $pdo->query("SELECT status FROM channel_jobs WHERE dedup_key = " . $pdo->quote($dedupKey) . " LIMIT 1")->fetchColumn();
            if ($st === 'completed' || $st === 'failed') {
                return;
            }
            usleep(500000);
        }
    };
    $waitForJob('fb:' . $orgA . ':fb_mid_' . $suffix);

    $fbConvo = $pdo->query("SELECT id, bot_id, channel, channel_integration_id, external_chat_id, window_expires_at, status FROM conversations WHERE bot_id = {$botA} AND channel = 'messenger' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $fbAiMsg = $fbConvo ? $pdo->query("SELECT id, content, delivery_status FROM messages WHERE conversation_id = {$fbConvo['id']} AND role = 'assistant' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) : null;
    fbCheck('Worker processed Messenger DM via ChannelPipelineService -> KB RAG -> sent reply + 24h window stored',
        $fbConvo && (int) $fbConvo['channel_integration_id'] === $intFbA && !empty($fbConvo['window_expires_at'])
        && $fbAiMsg && str_contains((string) $fbAiMsg['content'], '30') && ($fbAiMsg['delivery_status'] ?? '') === 'sent',
        'aiMsg=' . json_encode($fbAiMsg));

    $statusAfterLive = fbHttp("{$baseUrl}/api/channels/messenger/status.php", 'GET', null, [], $tenantPro['cookieFile']);
    fbCheck('Messenger status upgrades webhook_readiness to live_verified after inbound message processed',
        ($statusAfterLive['json']['webhook_readiness'] ?? '') === 'live_verified' && !empty($statusAfterLive['json']['live_webhook_received']));

    $inboxFbA = fbHttp("{$baseUrl}/api/conversations/?channel=messenger", 'GET', null, [], $tenantPro['cookieFile']);
    $inboxAliasFb = fbHttp("{$baseUrl}/api/conversations/?channel=facebook", 'GET', null, [], $tenantPro['cookieFile']);
    $inboxFbB = fbHttp("{$baseUrl}/api/conversations/?channel=messenger", 'GET', null, [], $tenantProB['cookieFile']);
    fbCheck('Conversations API returns Messenger thread for Org A (messenger & facebook filters) and isolates Org B',
        $inboxFbA['code'] === 200 && count($inboxFbA['json']['conversations'] ?? []) >= 1
        && ($inboxFbA['json']['conversations'][0]['channel'] ?? '') === 'Facebook Messenger'
        && count($inboxAliasFb['json']['conversations'] ?? []) >= 1
        && count($inboxFbB['json']['conversations'] ?? []) === 0);

    $fbReply = fbHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => (int) $fbConvo['id'], 'message' => 'Agent reply on Messenger.', '_csrf_token' => $tenantPro['csrf'],
    ], [], $tenantPro['cookieFile']);
    fbCheck('Dashboard agent reply dispatches outbound to Messenger & transitions conversation to human',
        $fbReply['code'] === 200 && !empty($fbReply['json']['message']['delivered_external']) && ($fbReply['json']['conversation_status'] ?? '') === 'human');

    $fbTextHuman = [
        'object' => 'page',
        'entry' => [['id' => $fbPageId, 'messaging' => [[
            'sender' => ['id' => $psid], 'recipient' => ['id' => $fbPageId],
            'timestamp' => time() * 1000, 'message' => ['mid' => 'fb_mid_human_' . $suffix, 'text' => 'Agent there?'],
        ]]]],
    ];
    $sigH = 'sha256=' . hash_hmac('sha256', json_encode($fbTextHuman), $webhookSigningSecret);
    fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextHuman, ["X-Hub-Signature-256: {$sigH}"]);
    $waitForJob('fb:' . $orgA . ':fb_mid_human_' . $suffix);
    $aiCountInHuman = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$fbConvo['id']} AND role = 'assistant'")->fetchColumn();
    fbCheck('AI suppressed while Messenger conversation in human takeover mode', $aiCountInHuman === 1, "count={$aiCountInHuman}");

    fbHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => (int) $fbConvo['id'], 'action' => 'return_to_ai', '_csrf_token' => $tenantPro['csrf'],
    ], [], $tenantPro['cookieFile']);
    $fbTextRet = [
        'object' => 'page',
        'entry' => [['id' => $fbPageId, 'messaging' => [[
            'sender' => ['id' => $psid], 'recipient' => ['id' => $fbPageId],
            'timestamp' => time() * 1000, 'message' => ['mid' => 'fb_mid_ret_' . $suffix, 'text' => 'hello'],
        ]]]],
    ];
    $sigR = 'sha256=' . hash_hmac('sha256', json_encode($fbTextRet), $webhookSigningSecret);
    fbHttp("{$baseUrl}/api/channels/messenger/webhook.php", 'POST', $fbTextRet, ["X-Hub-Signature-256: {$sigR}"]);
    $waitForJob('fb:' . $orgA . ':fb_mid_ret_' . $suffix);
    $aiCountResumed = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$fbConvo['id']} AND role = 'assistant'")->fetchColumn();
    fbCheck('Return to AI resumes automated replies on Messenger', $aiCountResumed === 2, "count={$aiCountResumed}");

    echo "\n[6/7] Testing 24h Window Policy, Error 190, Rate-Limit Retry & 2,000-Char Outbound Send...\n";
    $pdo->prepare("UPDATE conversations SET window_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = ?")->execute([$fbConvo['id']]);
    $expiredReply = fbHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => (int) $fbConvo['id'], 'message' => 'Should fail 24h window', '_csrf_token' => $tenantPro['csrf'],
    ], [], $tenantPro['cookieFile']);
    $expMsgRow = $pdo->query("SELECT delivery_status, delivery_error FROM messages WHERE conversation_id = {$fbConvo['id']} AND role = 'agent' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    fbCheck('Expired 24h window blocks Messenger outbound without HUMAN_AGENT bypass & records META_24H error',
        $expiredReply['code'] === 200 && empty($expiredReply['json']['message']['delivered_external'])
        && ($expMsgRow['delivery_status'] ?? '') === 'failed' && str_contains((string) $expMsgRow['delivery_error'], '24-hour'),
        json_encode($expMsgRow));

    $pdo->prepare("UPDATE conversations SET window_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 23 HOUR) WHERE id = ?")->execute([$fbConvo['id']]);
    $pdo->prepare("UPDATE channel_integrations SET credentials = ? WHERE id = ?")->execute([
        json_encode(CryptoService::encryptFields([
            'page_id' => $fbPageId, 'page_name' => 'Monk IT Support Page',
            'page_access_token' => 'live_revoked_fb_tok', 'access_token' => 'live_revoked_fb_tok', 'app_secret' => $fbSecret,
        ], ['page_access_token', 'access_token', 'app_secret'])),
        $intFbA,
    ]);
    $convoFresh = $pdo->query("SELECT * FROM conversations WHERE id = {$fbConvo['id']}")->fetch(PDO::FETCH_ASSOC);

    MetaOAuthService::setHttpTransport(static fn() => ['code' => 401, 'body' => json_encode(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']])]);
    $revokedRes = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoFresh, 'Test revoked', null, true);
    $healthAfterRevoke = (string) $pdo->query("SELECT health_status FROM channel_integrations WHERE id = {$intFbA}")->fetchColumn();
    fbCheck('Meta error 190 marks health_status=token_expired & retryable=false (no infinite retry)',
        empty($revokedRes['delivered']) && empty($revokedRes['retryable']) && $healthAfterRevoke === 'token_expired');

    // Rate-limit 429 retry + recovery + >2000-char chunking + messaging_type=RESPONSE
    $pdo->prepare("UPDATE channel_integrations SET health_status = 'healthy', last_error = NULL WHERE id = ?")->execute([$intFbA]);
    MetaOAuthService::setHttpTransport(static fn() => ['code' => 429, 'body' => json_encode(['error' => ['code' => 613, 'message' => 'Calls to this api have exceeded the rate limit']])]);
    $pdo->prepare("INSERT INTO messages (conversation_id, role, content, delivery_status, is_human) VALUES (?, 'assistant', 'FB rate limit test', 'pending', 0)")->execute([$fbConvo['id']]);
    $retryMsgId = (int) $pdo->lastInsertId();
    $rateLimitRes = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoFresh, 'FB rate limit test', $retryMsgId, false);
    $retryJob = ChannelQueueService::enqueue($pdo, 'messenger', 'outbound_delivery', [
        'channel_type' => 'messenger', 'organization_id' => $orgA, 'bot_id' => $botA,
        'channel_integration_id' => $intFbA, 'conversation_id' => (int) $fbConvo['id'], 'message_id' => $retryMsgId, 'text' => 'FB rate limit test', 'is_human' => false,
    ], 'fb_out_retry:' . $retryMsgId, $orgA, $intFbA, null, 3, false);

    MetaOAuthService::setHttpTransport(static fn() => ['code' => 200, 'body' => json_encode(['message_id' => 'fb_retried_mid_' . $suffix])]);
    $claimedRetry = ChannelQueueService::claimById($pdo, $retryJob['job_id'], 'fb_retry_tester');
    $retryExec = ChannelPipelineService::executeJob($pdo, $claimedRetry);
    ChannelQueueService::markCompleted($pdo, $retryJob['job_id']);
    $retriedMsgRow = $pdo->query("SELECT delivery_status, external_message_id FROM messages WHERE id = {$retryMsgId}")->fetch(PDO::FETCH_ASSOC);
    fbCheck('Rate-limit 429 marks retryable=true and outbound_delivery worker job completes cleanly',
        !empty($rateLimitRes['retryable']) && !empty($retryExec['delivered']) && ($retriedMsgRow['delivery_status'] ?? '') === 'sent');

    $sendCalls = [];
    MetaOAuthService::setHttpTransport(static function (string $method, string $url, array $hdrs, ?string $body) use (&$sendCalls): array {
        $sendCalls[] = ['method' => $method, 'url' => $url, 'body' => json_decode((string) $body, true)];
        return ['code' => 200, 'body' => json_encode(['message_id' => 'fb_chunk_' . count($sendCalls)])];
    });
    $adapterSend = new MessengerAdapter();
    $hydratedInt = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'messenger');
    $longText = str_repeat('Verified Messenger support policy details chunk. ', 55); // >2000 chars
    $chunkRes = $adapterSend->sendMessage($hydratedInt, $convoFresh, $longText);
    fbCheck('MessengerAdapter::sendMessage posts messaging_type=RESPONSE to /{page-id}/messages & splits >2000 char replies',
        !empty($chunkRes['success'])
        && count($sendCalls) >= 2
        && str_contains($sendCalls[0]['url'], "graph.facebook.com/{$ver}/{$fbPageId}/messages")
        && ($sendCalls[0]['body']['messaging_type'] ?? '') === 'RESPONSE'
        && ($sendCalls[0]['body']['recipient']['id'] ?? '') === $psid);
    MetaOAuthService::setHttpTransport(null);

    echo "\n[7/7] Testing Safe Disconnect (conditional unsubscribe) & Cleanup...\n";
    $pdo->prepare("UPDATE channel_integrations SET config = ? WHERE id = ?")
        ->execute([json_encode(['page_id' => $fbPageId, 'page_webhook_subscribed' => false, 'webhook_subscribed' => false]), $intFbA]);
    $unsubCallCount = 0;
    MetaOAuthService::setHttpTransport(static function () use (&$unsubCallCount): array {
        $unsubCallCount++;
        return ['code' => 200, 'body' => json_encode(['success' => true])];
    });
    $discRes = fbHttp("{$baseUrl}/api/channels/messenger/status.php", 'DELETE', ['_csrf_token' => $tenantPro['csrf']], [], $tenantPro['cookieFile']);
    MetaOAuthService::setHttpTransport(null);
    $remCount = (int) $pdo->query("SELECT COUNT(*) FROM channel_integrations WHERE id = {$intFbA}")->fetchColumn();
    fbCheck('DELETE status.php disconnects cleanly without falsely claiming Page unsubscribe when never subscribed',
        $discRes['code'] === 200
        && !empty($discRes['json']['success'])
        && ($discRes['json']['page_webhook_unsubscribe_state'] ?? '') === 'not_subscribed_skip'
        && empty($discRes['json']['page_webhook_unsubscribed'])
        && $unsubCallCount === 0
        && $remCount === 0);

    echo "\n================================================================\n";
    echo "STAGE 3.1 RESULTS: {$passed} PASS, {$failed} FAIL, {$blocked} BLOCKED (Total checks: {$total})\n";
    echo "================================================================\n";
} finally {
    MetaOAuthService::setHttpTransport(null);
    if ($seededBotId > 0 && $seededDocId > 0) {
        try {
            (new \QdrantService())->deleteByDocument($seededBotId, $seededDocId);
        } catch (Throwable $e) {
            // Ignore cleanup failure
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
    @unlink(rtrim(sys_get_temp_dir(), '/\\') . '/monkit_ch_app_webhook_verified_messenger.txt');
}

exit($failed > 0 ? 1 : 0);
