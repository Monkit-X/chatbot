<?php

declare(strict_types=1);

/**
 * Phase 1 — WhatsApp Credential Preservation & Meta Webhook HMAC Verification Test Suite
 *
 * Covers:
 *  - DEF-01: Create validation, edit non-secret/bot reassignment preserving encrypted access_token & verify_token,
 *            empty verify_token never triggering random rotation on edit, selective token/verify_token replacement,
 *            cross-org integration_id/bot_id rejection, ciphertext/masking checks, Telegram save regression.
 *  - DEF-02 / SEC-02: Strict App Secret precedence (META_APP_SECRET -> WHATSAPP_APP_SECRET -> credentials.app_secret),
 *            ambiguous config rejection, verify_token/webhook_secret NEVER accepted for POST HMAC,
 *            no non-prod bypass, strict pre-parse HMAC order (empty body, missing header, malformed header,
 *            mismatch, malformed JSON w/ bad sig & good sig, unsupported object w/ bad sig, missing secret),
 *            full valid inbound webhook -> queue -> worker -> dedup verification.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/TelegramService.php';
require_once __DIR__ . '/../app/Services/WhatsAppService.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\Adapters\WhatsAppAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\MetaOAuthService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function p1Check(string $name, bool $cond, string $detail = ''): void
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
function p1Http(string $url, string $method = 'GET', $body = null, array $headers = [], ?string $cookieFile = null): array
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
    $out = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode($out, true);
    return ['code' => $code, 'raw' => $out, 'json' => is_array($json) ? $json : null];
}

function p1WithEnv(array $overrides, callable $fn): mixed
{
    $ref = new ReflectionClass(Config::class);
    $cacheProp = $ref->getProperty('cache');
    $cacheProp->setAccessible(true);
    $origCache = $cacheProp->getValue();

    $origEnv = [];
    $keys = array_unique(array_merge(array_keys($overrides), ['META_APP_SECRET', 'WHATSAPP_APP_SECRET', 'WHATSAPP_REQUIRE_SIGNATURE', 'APP_ENV']));
    foreach ($keys as $k) {
        $origEnv[$k] = [
            'getenv' => getenv($k),
            '_ENV' => $_ENV[$k] ?? null,
            '_SERVER' => $_SERVER[$k] ?? null,
        ];
    }

    try {
        $newCache = is_array($origCache) ? $origCache : [];
        foreach ($overrides as $k => $v) {
            if ($v === null) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
                $newCache[$k] = '';
            } else {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
                $newCache[$k] = $v;
            }
        }
        $cacheProp->setValue(null, $newCache);
        return $fn();
    } finally {
        foreach ($origEnv as $k => $st) {
            if ($st['getenv'] === false) {
                putenv($k);
            } else {
                putenv("{$k}=" . $st['getenv']);
            }
            if ($st['_ENV'] === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $st['_ENV'];
            }
            if ($st['_SERVER'] === null) {
                unset($_SERVER[$k]);
            } else {
                $_SERVER[$k] = $st['_SERVER'];
            }
        }
        $cacheProp->setValue(null, $origCache);
    }
}

$suffix = bin2hex(random_bytes(4));
$createdOrgIds = [];
$createdUserIds = [];
$cookieFiles = [];

try {
    echo "================================================================\n";
    echo "PHASE 1 — WHATSAPP CREDENTIAL PRESERVATION & HMAC SECURITY SUITE\n";
    echo "================================================================\n\n";

    $proPlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    if ($proPlanId <= 0) {
        $proPlanId = (int) $pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    }

    $tenants = [];
    foreach (['A', 'B'] as $lbl) {
        $email = "p1_wa_{$lbl}_{$suffix}@local.test";
        $pass = bin2hex(random_bytes(10)) . '!P1Wa';
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Phase1 WA Org {$lbl} {$suffix}", "p1-wa-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $createdOrgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Phase1 User {$lbl}", $email, password_hash($pass, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $createdUserIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$oid, $uid]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))"
        )->execute([$oid, $proPlanId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode)
             VALUES (?, ?, ?, ?, 'active', 'Concise QA agent.', 'qwen3:0.6b', 0)"
        )->execute([$oid, $uid, "P1 Bot {$lbl}1", "p1-bot-{$lbl}1-{$suffix}"]);
        $bot1 = (int) $pdo->lastInsertId();

        $bot2 = 0;
        if ($lbl === 'A') {
            $pdo->prepare(
                "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode)
                 VALUES (?, ?, ?, ?, 'active', 'Secondary QA agent.', 'qwen3:0.6b', 0)"
            )->execute([$oid, $uid, "P1 Bot A2", "p1-bot-a2-{$suffix}"]);
            $bot2 = (int) $pdo->lastInsertId();
        }

        $cf = tempnam(sys_get_temp_dir(), 'p1_ck_');
        $cookieFiles[] = $cf;
        $login = p1Http("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pass], [], $cf);
        $sess = p1Http("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);
        $tenants[$lbl] = [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bot1,
            'botId2' => $bot2,
            'cookie' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
            'loggedIn' => ($login['code'] === 200 && !empty($sess['json']['csrf_token'])),
        ];
    }

    p1Check('Isolated test tenants A & B authenticated', $tenants['A']['loggedIn'] && $tenants['B']['loggedIn']);

    echo "\n[Section 1] DEF-01 — WhatsApp Config Create & Credential Preservation on Edit...\n";

    $phoneA = '910011' . substr($suffix, 0, 6);
    $tokA1 = 'mock_wa_primary_tok_' . $suffix;
    $vtA1 = 'monkitx_vt_' . $suffix;

    // 1.1 Reject missing credentials on create
    $missingCreate = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'bot_id' => $tenants['A']['botId'],
        'credentials' => ['phone_number_id' => $phoneA],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    p1Check('Create without access_token rejected cleanly (422)', $missingCreate['code'] === 422 && empty($missingCreate['json']['success']));

    $missingPhoneCreate = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'bot_id' => $tenants['A']['botId'],
        'credentials' => ['access_token' => $tokA1],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    p1Check('Create without phone_number_id rejected cleanly (422)', $missingPhoneCreate['code'] === 422 && empty($missingPhoneCreate['json']['success']));

    // 1.2 Create valid WhatsApp integration
    $createRes = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'bot_id' => $tenants['A']['botId'],
        'credentials' => [
            'phone_number_id' => $phoneA,
            'access_token' => $tokA1,
            'verify_token' => $vtA1,
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $intIdA = (int) ($createRes['json']['integration_id'] ?? 0);
    p1Check('Create valid WhatsApp integration succeeds (200)', $createRes['code'] === 200 && !empty($createRes['json']['success']) && $intIdA > 0);

    // 1.3 Storage encryption & credential separation check
    $rawDb1 = $pdo->query("SELECT credentials, webhook_secret, health_status FROM channel_integrations WHERE id = {$intIdA}")->fetch(PDO::FETCH_ASSOC);
    p1Check(
        'Credentials encrypted at rest (enc:v1:), no plaintext token/verify_token, webhook_secret separated (NULL)',
        $rawDb1
        && (!CryptoService::isConfigured() || (str_contains((string) $rawDb1['credentials'], 'enc:v1:') && !str_contains((string) $rawDb1['credentials'], $tokA1) && !str_contains((string) $rawDb1['credentials'], $vtA1)))
        && $rawDb1['webhook_secret'] === null
    );

    // 1.4 Masked GET responses (never expose plaintext access_token or verify_token)
    $getCfg1 = p1Http("{$baseUrl}/api/channels/config.php", 'GET', null, [], $tenants['A']['cookie']);
    $getStat1 = p1Http("{$baseUrl}/api/channels/whatsapp/status.php", 'GET', null, [], $tenants['A']['cookie']);
    $waCfg1 = $getCfg1['json']['configurations']['whatsapp'] ?? [];
    p1Check(
        'GET config & status return masked indicators only, zero plaintext secrets',
        $getCfg1['code'] === 200
        && $getStat1['code'] === 200
        && !empty($waCfg1['credentials']['has_access_token'])
        && !empty($waCfg1['credentials']['access_token_masked'])
        && !empty($waCfg1['credentials']['has_verify_token'])
        && !empty($waCfg1['credentials']['verify_token_masked'])
        && !empty($getStat1['json']['has_verify_token'])
        && !empty($getStat1['json']['verify_token_masked'])
        && !str_contains($getCfg1['raw'], $tokA1)
        && !str_contains($getCfg1['raw'], $vtA1)
        && !str_contains($getStat1['raw'], $tokA1)
        && !str_contains($getStat1['raw'], $vtA1)
    );

    // Seed non-default health_status to verify metadata/health preservation on non-token edit
    ChannelIntegrationService::markHealth($pdo, $intIdA, 'degraded', 'Synthetic degraded health check');

    // 1.5 Edit omitting access_token & verify_token (UI unchanged edit pattern)
    $editOmitRes = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'integration_id' => $intIdA,
        'bot_id' => $tenants['A']['botId2'],
        'credentials' => [
            'phone_number_id' => $phoneA,
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $hydAfterOmit = ChannelIntegrationService::findForOrganization($pdo, $tenants['A']['orgId'], 'whatsapp', null, $intIdA);
    p1Check(
        'Edit without secrets succeeds, reassigns bot_id, preserves access_token, verify_token & health state',
        $editOmitRes['code'] === 200
        && !empty($editOmitRes['json']['success'])
        && (int) ($hydAfterOmit['bot_id'] ?? 0) === $tenants['A']['botId2']
        && ($hydAfterOmit['credentials_decrypted']['access_token'] ?? '') === $tokA1
        && ($hydAfterOmit['credentials_decrypted']['verify_token'] ?? '') === $vtA1
        && ($hydAfterOmit['health_status'] ?? '') === 'degraded'
        && ($hydAfterOmit['last_error'] ?? '') === 'Synthetic degraded health check'
    );

    // 1.6 Edit sending empty verify_token: "" never rotates verify_token or fails
    $editEmptyVtRes = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'integration_id' => $intIdA,
        'bot_id' => $tenants['A']['botId'],
        'credentials' => [
            'phone_number_id' => $phoneA,
            'verify_token' => '',
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $hydAfterEmptyVt = ChannelIntegrationService::findForOrganization($pdo, $tenants['A']['orgId'], 'whatsapp', null, $intIdA);
    p1Check(
        'Edit with blank verify_token preserves existing verify_token (no random rotation)',
        $editEmptyVtRes['code'] === 200
        && ($hydAfterEmptyVt['credentials_decrypted']['access_token'] ?? '') === $tokA1
        && ($hydAfterEmptyVt['credentials_decrypted']['verify_token'] ?? '') === $vtA1
    );

    // 1.7 Intentional replacement of verify_token only (access_token stays untouched)
    $vtA2 = 'monkitx_vt_rotated_' . $suffix;
    $repVtRes = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'integration_id' => $intIdA,
        'bot_id' => $tenants['A']['botId'],
        'credentials' => [
            'phone_number_id' => $phoneA,
            'verify_token' => $vtA2,
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $hydAfterVtRep = ChannelIntegrationService::findForOrganization($pdo, $tenants['A']['orgId'], 'whatsapp', null, $intIdA);
    $hubOld = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($vtA1) . "&hub.challenge=chk_1");
    $hubNew = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php?hub.mode=subscribe&hub.verify_token=" . urlencode($vtA2) . "&hub.challenge=chk_2");
    p1Check(
        'Intentional verify_token replacement preserves access_token and updates GET hub challenge',
        $repVtRes['code'] === 200
        && ($hydAfterVtRep['credentials_decrypted']['access_token'] ?? '') === $tokA1
        && ($hydAfterVtRep['credentials_decrypted']['verify_token'] ?? '') === $vtA2
        && $hubOld['code'] === 403
        && $hubNew['code'] === 200 && $hubNew['raw'] === 'chk_2'
    );

    // 1.8 Intentional replacement of access_token only (verify_token stays untouched)
    $tokA2 = 'mock_wa_rotated_tok_' . $suffix;
    $repTokRes = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'integration_id' => $intIdA,
        'bot_id' => $tenants['A']['botId'],
        'credentials' => [
            'phone_number_id' => $phoneA,
            'access_token' => $tokA2,
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $hydAfterTokRep = ChannelIntegrationService::findForOrganization($pdo, $tenants['A']['orgId'], 'whatsapp', null, $intIdA);
    p1Check(
        'Intentional access_token replacement updates token, clears stale health, preserves verify_token',
        $repTokRes['code'] === 200
        && ($hydAfterTokRep['credentials_decrypted']['access_token'] ?? '') === $tokA2
        && ($hydAfterTokRep['credentials_decrypted']['verify_token'] ?? '') === $vtA2
        && ($hydAfterTokRep['health_status'] ?? '') === 'healthy'
    );

    // 1.9 Cross-org integration_id and bot_id manipulation rejected
    $crossOrgInt = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'integration_id' => $intIdA,
        'bot_id' => $tenants['B']['botId'],
        'credentials' => ['phone_number_id' => '99999999'],
        '_csrf_token' => $tenants['B']['csrf'],
    ], [], $tenants['B']['cookie']);
    $crossOrgBot = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'whatsapp',
        'integration_id' => $intIdA,
        'bot_id' => $tenants['B']['botId'],
        'credentials' => ['phone_number_id' => $phoneA],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $hydIntegrity = ChannelIntegrationService::findForOrganization($pdo, $tenants['A']['orgId'], 'whatsapp', null, $intIdA);
    p1Check(
        'Cross-org integration_id update rejected (403) and cross-org bot_id rejected (403) with Org A row intact',
        $crossOrgInt['code'] === 403
        && $crossOrgBot['code'] === 403
        && (int) ($hydIntegrity['bot_id'] ?? 0) === $tenants['A']['botId']
        && ($hydIntegrity['credentials_decrypted']['access_token'] ?? '') === $tokA2
    );

    // 1.10 Telegram regression check (create + edit without token)
    $tgTokA = 'mock_tg_tok_' . $suffix;
    $tgCreate = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $tenants['A']['botId'],
        'credentials' => ['bot_token' => $tgTokA],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $tgEdit = p1Http("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'telegram',
        'bot_id' => $tenants['A']['botId2'],
        'credentials' => [],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $tgHyd = ChannelIntegrationService::findForOrganization($pdo, $tenants['A']['orgId'], 'telegram');
    p1Check(
        'Telegram save & bot_id edit credential preservation remain intact',
        $tgCreate['code'] === 200 && $tgEdit['code'] === 200 && ($tgHyd['credentials_decrypted']['bot_token'] ?? '') === $tgTokA
    );

    echo "\n[Section 2] DEF-02 / SEC-02 — Authoritative App Secret Resolution & Strict HMAC...\n";

    $waSample = json_encode([
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => $phoneA],
                    'contacts' => [['profile' => ['name' => 'Phase1 Visitor']]],
                    'messages' => [[
                        'id' => 'wamid.p1_' . $suffix,
                        'from' => '1555111' . substr($suffix, 0, 4),
                        'timestamp' => (string) time(),
                        'type' => 'text',
                        'text' => ['body' => 'hello phase 1'],
                    ]],
                ],
            ]],
        ]],
    ]);
    $waAdapter = new WhatsAppAdapter();

    // 2.1 Unit tests on resolveAppSecret & verifyWebhookSignature
    $unitRes = p1WithEnv([
        'META_APP_SECRET' => 'meta_sec_1',
        'WHATSAPP_APP_SECRET' => '',
    ], static function () use ($waAdapter, $waSample, $vtA2): array {
        $fakeInt = [
            'credentials_decrypted' => ['verify_token' => $vtA2, 'app_secret' => 'cred_sec_3'],
            'webhook_secret_decrypted' => $vtA2,
        ];
        $sigMeta = 'sha256=' . hash_hmac('sha256', $waSample, 'meta_sec_1');
        $sigCred = 'sha256=' . hash_hmac('sha256', $waSample, 'cred_sec_3');
        $sigVt = 'sha256=' . hash_hmac('sha256', $waSample, $vtA2);
        return [
            'meta_accepts' => $waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigMeta], $waSample, $fakeInt),
            'cred_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigCred], $waSample, $fakeInt),
            'vt_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigVt], $waSample, $fakeInt),
            'empty_body_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', '', 'meta_sec_1')], '', $fakeInt),
        ];
    });
    p1Check(
        'META_APP_SECRET takes strict precedence over credentials.app_secret & verify_token; empty body rejected',
        $unitRes['meta_accepts'] && $unitRes['cred_rejected'] && $unitRes['vt_rejected'] && $unitRes['empty_body_rejected']
    );

    $unitPrecedence = p1WithEnv([
        'META_APP_SECRET' => '',
        'WHATSAPP_APP_SECRET' => 'wa_sec_2',
    ], static function () use ($waAdapter, $waSample, $vtA2): array {
        $fakeInt = [
            'credentials_decrypted' => ['verify_token' => $vtA2, 'app_secret' => 'cred_sec_3'],
            'webhook_secret_decrypted' => $vtA2,
        ];
        $sigWa = 'sha256=' . hash_hmac('sha256', $waSample, 'wa_sec_2');
        $sigCred = 'sha256=' . hash_hmac('sha256', $waSample, 'cred_sec_3');
        $sigVt = 'sha256=' . hash_hmac('sha256', $waSample, $vtA2);
        return [
            'wa_accepts' => $waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigWa], $waSample, $fakeInt),
            'cred_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigCred], $waSample, $fakeInt),
            'vt_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigVt], $waSample, $fakeInt),
        ];
    });
    p1Check(
        'WHATSAPP_APP_SECRET takes strict precedence over credentials.app_secret & verify_token when META_APP_SECRET is empty',
        $unitPrecedence['wa_accepts'] && $unitPrecedence['cred_rejected'] && $unitPrecedence['vt_rejected']
    );

    $unitAmbiguousAndFailClosed = p1WithEnv([
        'META_APP_SECRET' => 'meta_sec_a',
        'WHATSAPP_APP_SECRET' => 'wa_sec_b',
        'APP_ENV' => 'local',
        'WHATSAPP_REQUIRE_SIGNATURE' => 'false',
    ], static function () use ($waAdapter, $waSample): bool {
        $sigMeta = 'sha256=' . hash_hmac('sha256', $waSample, 'meta_sec_a');
        $sigWa = 'sha256=' . hash_hmac('sha256', $waSample, 'wa_sec_b');
        return !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigMeta], $waSample, [])
            && !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => $sigWa], $waSample, []);
    });
    p1Check('Conflicting META_APP_SECRET + WHATSAPP_APP_SECRET rejected as ambiguous config', $unitAmbiguousAndFailClosed);

    $unitNoBypass = p1WithEnv([
        'META_APP_SECRET' => '',
        'WHATSAPP_APP_SECRET' => '',
        'APP_ENV' => 'local',
        'WHATSAPP_REQUIRE_SIGNATURE' => 'false',
    ], static function () use ($waAdapter, $waSample, $vtA2): array {
        $vtOnly = ['credentials_decrypted' => ['verify_token' => $vtA2], 'webhook_secret_decrypted' => $vtA2];
        $credOnly = ['credentials_decrypted' => ['app_secret' => 'cred_sec_3'], 'webhook_secret_decrypted' => $vtA2];
        return [
            'unsigned_rejected' => !$waAdapter->verifyWebhookSignature([], $waSample, $vtOnly),
            'vt_only_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', $waSample, $vtA2)], $waSample, $vtOnly),
            'missing_secret_rejected' => !$waAdapter->verifyWebhookSignature(['x-hub-signature-256' => 'sha256=' . str_repeat('a', 64)], $waSample, []),
            'cred_fallback_works' => $waAdapter->verifyWebhookSignature(['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', $waSample, 'cred_sec_3')], $waSample, $credOnly),
        ];
    });
    p1Check(
        'No non-prod unsigned bypass; missing App Secret & verify_token fail closed; credentials.app_secret works only as final fallback',
        $unitNoBypass['unsigned_rejected'] && $unitNoBypass['vt_only_rejected'] && $unitNoBypass['missing_secret_rejected'] && $unitNoBypass['cred_fallback_works']
    );

    // 2.2 HTTP POST /api/channels/whatsapp/webhook.php verification checks
    $liveMetaSecret = MetaOAuthService::getAppSecret();
    $serverAppSecret = $liveMetaSecret !== '' ? $liveMetaSecret : trim((string) Config::get('WHATSAPP_APP_SECRET', ''));
    p1Check('Server has non-empty Meta/WhatsApp App Secret configured for HTTP webhook suite', $serverAppSecret !== '');

    $httpEmpty = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php", 'POST', '', ['X-Hub-Signature-256: sha256=' . str_repeat('0', 64), 'Content-Type: application/json']);
    p1Check('HTTP POST empty raw body fails closed (400)', $httpEmpty['code'] === 400);

    $httpNoSig = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php", 'POST', $waSample, ['Content-Type: application/json']);
    p1Check('HTTP POST missing signature fails closed (401)', $httpNoSig['code'] === 401);

    $httpSha1 = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php", 'POST', $waSample, ['X-Hub-Signature-256: sha1=' . str_repeat('a', 40), 'Content-Type: application/json']);
    $httpShortHex = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php", 'POST', $waSample, ['X-Hub-Signature-256: sha256=deadbeef', 'Content-Type: application/json']);
    $httpBadHex = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php", 'POST', $waSample, ['X-Hub-Signature-256: sha256=' . str_repeat('z', 64), 'Content-Type: application/json']);
    p1Check(
        'HTTP POST malformed signature formats rejected fail-closed (401/403)',
        $httpSha1['code'] === 401 && $httpShortHex['code'] === 403 && $httpBadHex['code'] === 403
    );

    $httpVerifyTokSig = p1Http(
        "{$baseUrl}/api/channels/whatsapp/webhook.php",
        'POST',
        $waSample,
        ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $waSample, $vtA2), 'Content-Type: application/json']
    );
    p1Check('HTTP POST signed with verify_token MUST fail closed (403)', $httpVerifyTokSig['code'] === 403);

    $badJson = '{"object":"whatsapp_business_account",broken';
    $httpBadJsonBadSig = p1Http("{$baseUrl}/api/channels/whatsapp/webhook.php", 'POST', $badJson, ['X-Hub-Signature-256: sha256=' . str_repeat('0', 64), 'Content-Type: application/json']);
    $httpBadJsonGoodSig = p1Http(
        "{$baseUrl}/api/channels/whatsapp/webhook.php",
        'POST',
        $badJson,
        ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $badJson, $serverAppSecret), 'Content-Type: application/json']
    );
    p1Check(
        'Malformed JSON: invalid signature rejected BEFORE parse (403); valid signature fails closed after HMAC (400)',
        $httpBadJsonBadSig['code'] === 403 && $httpBadJsonGoodSig['code'] === 400
    );

    $unsupportedObj = json_encode(['object' => 'instagram', 'entry' => [['id' => '12345']]]);
    $httpUnsupportedBadSig = p1Http(
        "{$baseUrl}/api/channels/whatsapp/webhook.php",
        'POST',
        $unsupportedObj,
        ['X-Hub-Signature-256: sha256=' . str_repeat('1', 64), 'Content-Type: application/json']
    );
    p1Check('Unsupported object with invalid signature rejected (403) BEFORE object inspection', $httpUnsupportedBadSig['code'] === 403);

    // 2.3 Valid event flows through dedup -> queue -> worker -> AI reply
    $validWaSig = 'sha256=' . hash_hmac('sha256', $waSample, $serverAppSecret);
    $httpValid = p1Http(
        "{$baseUrl}/api/channels/whatsapp/webhook.php",
        'POST',
        $waSample,
        ["X-Hub-Signature-256: {$validWaSig}", 'Content-Type: application/json']
    );
    $httpDup = p1Http(
        "{$baseUrl}/api/channels/whatsapp/webhook.php",
        'POST',
        $waSample,
        ["X-Hub-Signature-256: {$validWaSig}", 'Content-Type: application/json']
    );
    exec('php ' . escapeshellarg(__DIR__ . '/../scripts/channel_worker.php') . ' --once 2>&1', $wOut, $wCode);
    $convoRow = null;
    $msgCount = 0;
    for ($wait = 0; $wait < 60; $wait++) {
        $convoRow = $pdo->query("SELECT id, status FROM conversations WHERE bot_id = {$tenants['A']['botId']} AND channel = 'whatsapp' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $msgCount = $convoRow ? (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$convoRow['id']} AND role = 'assistant' AND delivery_status = 'sent'")->fetchColumn() : 0;
        if ($convoRow && $msgCount === 1) {
            break;
        }
        usleep(500000);
    }
    $jobStat = $pdo->query("SELECT status, attempts, error_message FROM channel_jobs WHERE organization_id = {$tenants['A']['orgId']} AND channel_type = 'whatsapp' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    p1Check(
        'Valid META_APP_SECRET signature queues event, ignores duplicate, and worker dispatches reply',
        $httpValid['code'] === 200 && !empty($httpValid['json']['queued'])
        && $httpDup['code'] === 200 && ($httpDup['json']['status'] ?? '') === 'duplicate_ignored'
        && $wCode === 0 && $convoRow && $msgCount === 1,
        "valid={$httpValid['code']} dup={$httpDup['code']}:" . ($httpDup['json']['status'] ?? '') . " wCode={$wCode} job=" . json_encode($jobStat)
    );

    echo "\n================================================================\n";
    echo "PHASE 1 TEST RESULTS: {$passed}/{$total} PASSED" . ($failed > 0 ? " ({$failed} FAILED)" : '') . "\n";
    echo "================================================================\n";
} finally {
    foreach ($cookieFiles as $cf) {
        if (is_file($cf)) {
            @unlink($cf);
        }
    }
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
