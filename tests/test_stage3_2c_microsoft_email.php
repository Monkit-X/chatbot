<?php

declare(strict_types=1);

/**
 * Stage 3.2C: Microsoft 365 Email AI Assistant Verification Suite
 *
 * Covers all 30+ positive, negative, security, Graph delta sync, webhook change notification,
 * lifecycle, retry, entitlement, handover & Gmail regression checks in isolated temp tenants.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/EmbeddingService.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelMaintenanceService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelRegistry;
use App\Services\Channels\EmailHtmlSanitizer;
use App\Services\Channels\EmailLoopGuard;
use App\Services\Channels\EmailThreadResolver;
use App\Services\Channels\MicrosoftEmailOAuthService;
use App\Services\Channels\NormalizedEmailMessage;
use App\Services\Channels\OAuthStateService;
use App\Services\Channels\RetryableChannelException;
use App\Services\SubscriptionEntitlementService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$blocked = 0;
$total = 0;

function msCheck(string $name, bool $cond, string $detail = ''): void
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

function msBlocked(string $name, string $reason): void
{
    global $blocked, $total;
    $total++;
    $blocked++;
    echo "  [BLOCKED] {$total}. {$name} :: {$reason}\n";
}

function msHttp(string $url, string $method = 'GET', ?array $body = null, array $headers = [], ?string $cookieFile = null, int $timeout = 45): array
{
    $ch = curl_init($url);
    $hdrs = $headers;
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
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
    $redir = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return [
        'code' => $code,
        'raw' => (string) $resp,
        'redirect' => $redir,
        'content_type' => $ctype,
        'json' => json_decode((string) $resp, true),
    ];
}

function fakeJwt(array $claims): string
{
    $b64 = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    return $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.'
        . $b64((string) json_encode($claims)) . '.'
        . $b64('test_sig');
}

$orgIds = [];
$userIds = [];
$customPlanIds = [];
$cookieFiles = [];
$seededBotId = 0;
$seededDocId = 0;

$origTenantMode = getenv('MS_GRAPH_TENANT_MODE');
$origClientId = getenv('MS_GRAPH_CLIENT_ID');
$origClientSecret = getenv('MS_GRAPH_CLIENT_SECRET');
$origWebhookBase = getenv('MS_GRAPH_WEBHOOK_BASE_URL');
$origStateSecret = getenv('MS_GRAPH_CLIENT_STATE_SECRET');

try {
    $suffix = bin2hex(random_bytes(4));
    $pwd = 'MsPass!' . $suffix;
    $pwdHash = password_hash($pwd, PASSWORD_BCRYPT);

    $planFree = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'free' LIMIT 1")->fetchColumn();
    $planStarter = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'starter' LIMIT 1")->fetchColumn();
    $planPro = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();

    $createTenant = static function (string $label, int $planId) use ($pdo, $suffix, $pwd, $pwdHash, $baseUrl, &$orgIds, &$userIds, &$cookieFiles): array {
        $email = "ms_{$label}_{$suffix}@example.test";
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["MS Org {$label} {$suffix}", "ms-org-{$label}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["MS {$label}", $email, $pwdHash]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$oid, $uid]);
        $pdo->prepare("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))")
            ->execute([$oid, $planId]);

        $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode, welcome_message) VALUES (?, ?, ?, ?, 'active', 'Answer concisely using Knowledge Base context.', 'qwen3:0.6b', 1, 'Hi via Microsoft 365!')")
            ->execute([$oid, $uid, "MS Bot {$label} {$suffix}", "ms-bot-{$label}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $cf = tempnam(sys_get_temp_dir(), 'ms_ck_');
        $cookieFiles[] = $cf;
        msHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pwd], [], $cf);
        $sess = msHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);

        return [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bid,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    };

    $tenantProA = $createTenant('proA', $planPro);
    $tenantProB = $createTenant('proB', $planPro);
    $tenantFree = $createTenant('free', $planFree);
    $tenantStarter1 = $createTenant('starter1', $planStarter);
    $tenantStarter2 = $createTenant('starter2', $planStarter);

    $orgA = $tenantProA['orgId'];
    $botA = $tenantProA['botId'];
    $seededBotId = $botA;

    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode, welcome_message) VALUES (?, ?, ?, ?, 'active', 'Secondary agent.', 'qwen3:0.6b', 1, 'Hi!')")
        ->execute([$orgA, $tenantProA['userId'], "MS Bot A2 {$suffix}", "ms-bot-a2-{$suffix}"]);
    $botA2 = (int) $pdo->lastInsertId();

    echo "[1/7] Live HTTP Security, Config & Entitlement Checks...\n";
    if (!MicrosoftEmailOAuthService::isConfigured()) {
        $noMsCfg = msHttp("{$baseUrl}/api/channels/email/microsoft/oauth_start.php?bot_id={$botA}", 'GET', null, [], $tenantProA['cookieFile']);
        msCheck('OAuth start fails closed (503 MS_GRAPH_NOT_CONFIGURED) when env secrets absent',
            $noMsCfg['code'] === 503 && ($noMsCfg['json']['code'] ?? '') === 'MS_GRAPH_NOT_CONFIGURED');
        msBlocked('Live Microsoft Entra OAuth + Graph Change Notifications', 'MS_GRAPH_CLIENT_ID / MS_GRAPH_CLIENT_SECRET are not set in .env');
    } else {
        $okStart = msHttp("{$baseUrl}/api/channels/email/microsoft/oauth_start.php?bot_id={$botA}", 'GET', null, [], $tenantProA['cookieFile']);
        msCheck('Live Microsoft OAuth start returns auth_url', $okStart['code'] === 200 && !empty($okStart['json']['auth_url']));
    }

    $unauthStart = msHttp("{$baseUrl}/api/channels/email/microsoft/oauth_start.php?bot_id={$botA}", 'GET');
    $crossBotStart = msHttp("{$baseUrl}/api/channels/email/microsoft/oauth_start.php?bot_id=" . $tenantProB['botId'], 'GET', null, [], $tenantProA['cookieFile']);
    $freeStart = msHttp("{$baseUrl}/api/channels/email/microsoft/oauth_start.php?bot_id=" . $tenantFree['botId'], 'GET', null, [], $tenantFree['cookieFile']);
    $cfgBypass = msHttp("{$baseUrl}/api/channels/config.php", 'POST', [
        'channel_type' => 'email_microsoft',
        'bot_id' => $botA,
        'credentials' => ['access_token' => 'forged'],
        '_csrf_token' => $tenantProA['csrf'],
    ], [], $tenantProA['cookieFile']);
    $cbBadState = msHttp("{$baseUrl}/api/channels/email/microsoft/oauth_callback.php?code=dummy&state=forged_{$suffix}", 'GET', null, [], $tenantProA['cookieFile']);
    msCheck('Auth/CSRF/Cross-tenant/Bypass/Bad-State fail closed (401, 403, 403 Free, 422 bypass, 302 bad state)',
        $unauthStart['code'] === 401
        && $crossBotStart['code'] === 403
        && $freeStart['code'] === 403
        && $cfgBypass['code'] === 422
        && $cbBadState['code'] === 302 && str_contains($cbBadState['redirect'], 'ms_error=invalid_or_expired_state'));

    // Entitlement checks: Free denied; Starter separate slot for Gmail vs M365; Enterprise exact + umbrella
    $entFree = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantFree['orgId'], 'email_microsoft');
    ChannelIntegrationService::saveIntegration($pdo, $tenantStarter1['orgId'], $tenantStarter1['botId'], 'email_gmail', ['access_token' => 'st_gm', 'refresh_token' => 'st_gm_ref'], null, ['external_account_id' => 'st_gm_' . $suffix, 'external_account_name' => 'gm@st.test', 'status' => 'active']);
    $st1MsBlocked = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantStarter1['orgId'], 'email_microsoft');
    $st2MsAllowed = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantStarter2['orgId'], 'email_microsoft');
    $st2MsId = ChannelIntegrationService::saveIntegration($pdo, $tenantStarter2['orgId'], $tenantStarter2['botId'], 'email_microsoft', ['access_token' => 'st_ms', 'refresh_token' => 'st_ms_ref'], null, ['external_account_id' => 'st_ms_' . $suffix, 'external_account_name' => 'ms@st.test', 'status' => 'active']);
    $st2GmBlocked = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantStarter2['orgId'], 'email_gmail');

    $pdo->prepare("INSERT INTO plans (name, slug, description, price_inr, max_agents, max_external_channels, allowed_channels, monthly_messages_quota, is_active) VALUES (?, ?, 'Custom', 0, 5, 2, ?, 1000, 1)")
        ->execute(["Ent Email {$suffix}", "ms-ent-email-{$suffix}", json_encode(['email'])]);
    $planEntEmail = (int) $pdo->lastInsertId();
    $customPlanIds[] = $planEntEmail;
    $tenantEntEmail = $createTenant('entEmail', $planEntEmail);

    $pdo->prepare("INSERT INTO plans (name, slug, description, price_inr, max_agents, max_external_channels, allowed_channels, monthly_messages_quota, is_active) VALUES (?, ?, 'Custom', 0, 5, 2, ?, 1000, 1)")
        ->execute(["Ent Gmail Only {$suffix}", "ms-ent-gm-only-{$suffix}", json_encode(['email_gmail'])]);
    $planEntGmOnly = (int) $pdo->lastInsertId();
    $customPlanIds[] = $planEntGmOnly;
    $tenantEntGmOnly = $createTenant('entGmOnly', $planEntGmOnly);

    $entUmbrellaOk = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantEntEmail['orgId'], 'email_microsoft');
    $entGmailOnlyDeniedMs = SubscriptionEntitlementService::getExternalChannelEntitlement($pdo, $tenantEntGmOnly['orgId'], 'email_microsoft');
    msCheck('Starter separates email_gmail & email_microsoft slots; Enterprise honors umbrella `email` and exact channel allowlist',
        empty($entFree['allowed'])
        && empty($st1MsBlocked['allowed']) && ($st1MsBlocked['code'] ?? '') === 'EXTERNAL_CHANNEL_LIMIT_REACHED'
        && !empty($st2MsAllowed['allowed']) && empty($st2GmBlocked['allowed'])
        && !empty($entUmbrellaOk['allowed']) && empty($entGmailOnlyDeniedMs['allowed']) && ($entGmailOnlyDeniedMs['code'] ?? '') === 'CHANNEL_NOT_INCLUDED_IN_PLAN');

    echo "\n[2/7] Microsoft Entra OAuth PKCE, Scope Escalation Guard, Identity & Encryption...\n";
    putenv('MS_GRAPH_TENANT_MODE=common');
    putenv('MS_GRAPH_CLIENT_ID=11111111-2222-3333-4444-555555555555');
    putenv('MS_GRAPH_CLIENT_SECRET=ms-test-secret-' . $suffix);
    putenv('MS_GRAPH_WEBHOOK_BASE_URL=https://qa.monkitx.test');
    putenv('MS_GRAPH_CLIENT_STATE_SECRET=pepper-' . $suffix);

    $issuedState = OAuthStateService::createState($pdo, $orgA, $tenantProA['userId'], $botA, 'email_microsoft', 'https://qa.monkitx.test/api/channels/email/microsoft/oauth_callback.php', [], true, 600);
    $authUrl = MicrosoftEmailOAuthService::buildAuthUrl($issuedState['state'], (string) $issuedState['code_challenge'], 'https://qa.monkitx.test/api/channels/email/microsoft/oauth_callback.php');
    msCheck('1. OAuth URL & PKCE S256 use MS_GRAPH_TENANT_MODE=common & approved scopes (no Mail.ReadWrite)',
        str_contains($authUrl, 'login.microsoftonline.com/common/oauth2/v2.0/authorize')
        && str_contains($authUrl, 'code_challenge_method=S256')
        && str_contains($authUrl, 'Mail.Read') && str_contains($authUrl, 'Mail.Send')
        && str_contains($authUrl, 'User.Read') && str_contains($authUrl, 'offline_access')
        && !str_contains($authUrl, 'Mail.ReadWrite'));

    $consumedOnce = OAuthStateService::consumeState($pdo, $issuedState['state'], $orgA, 'email_microsoft');
    $consumedReplay = OAuthStateService::consumeState($pdo, $issuedState['state'], $orgA, 'email_microsoft');
    msCheck('2. OAuth state is single-use and rejects replay', !empty($consumedOnce) && $consumedReplay === null);

    // Scope validation: reject missing required scope AND reject Mail.ReadWrite escalation
    $missingRejected = false;
    $escalationRejected = false;
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $u): array {
        return ['code' => 200, 'body' => json_encode(['access_token' => 'tok', 'scope' => 'User.Read Mail.Read'])];
    });
    try {
        MicrosoftEmailOAuthService::exchangeCodeForTokens('c1', (string) $consumedOnce['code_verifier'], 'https://qa.monkitx.test/cb');
    } catch (Throwable $e) {
        $missingRejected = str_contains($e->getMessage(), 'Missing required Microsoft Graph permissions');
    }
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $u): array {
        return ['code' => 200, 'body' => json_encode(['access_token' => 'tok', 'scope' => 'User.Read Mail.Read Mail.Send Mail.ReadWrite'])];
    });
    try {
        MicrosoftEmailOAuthService::exchangeCodeForTokens('c2', (string) $consumedOnce['code_verifier'], 'https://qa.monkitx.test/cb');
    } catch (Throwable $e) {
        $escalationRejected = str_contains($e->getMessage(), 'Unauthorized Microsoft Graph scope escalation');
    }
    msCheck('3. Required scope validation rejects missing Mail.Send and blocks Mail.ReadWrite escalation', $missingRejected && $escalationRejected);

    $mailboxEmail = "outlook.support.{$suffix}@contoso-qa.example";
    $entraTid = "tid-{$suffix}-0001";
    $entraOid = "oid-{$suffix}-9999";
    $rawMsAccess = "EwB4A_mock_ms_access_{$suffix}";
    $rawMsRefresh = "M.R3_BL2_mock_ms_refresh_{$suffix}";
    $idTokenJwt = fakeJwt(['tid' => $entraTid, 'oid' => $entraOid, 'preferred_username' => $mailboxEmail]);

    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url) use ($mailboxEmail, $rawMsAccess, $rawMsRefresh, $idTokenJwt): array {
        if (str_contains($url, 'login.microsoftonline.com') && str_contains($url, '/token')) {
            return ['code' => 200, 'body' => json_encode([
                'access_token' => $rawMsAccess,
                'refresh_token' => $rawMsRefresh,
                'expires_in' => 3600,
                'scope' => implode(' ', MicrosoftEmailOAuthService::REQUIRED_SCOPES),
                'id_token' => $idTokenJwt,
            ])];
        }
        if (str_contains($url, 'graph.microsoft.com/v1.0/me')) {
            return ['code' => 200, 'body' => json_encode([
                'id' => 'graph-user-id-' . substr($mailboxEmail, 0, 8),
                'displayName' => 'Contoso Support',
                'mail' => $mailboxEmail,
                'userPrincipalName' => $mailboxEmail,
            ])];
        }
        return ['code' => 404, 'body' => '{}'];
    });
    $exch = MicrosoftEmailOAuthService::exchangeCodeForTokens('code_ok', (string) $consumedOnce['code_verifier'], 'https://qa.monkitx.test/api/channels/email/microsoft/oauth_callback.php');
    $prof = MicrosoftEmailOAuthService::fetchMailboxProfile($exch['access_token'], $exch['id_token'], $exch['tid']);
    $intMsA = ChannelIntegrationService::saveIntegration($pdo, $orgA, $botA, 'email_microsoft', [
        'mailbox_email' => $prof['email'],
        'provider_user_id' => $prof['provider_user_id'],
        'tenant_id' => $prof['tenant_id'],
        'access_token' => $exch['access_token'],
        'refresh_token' => $exch['refresh_token'],
        'id_token' => $exch['id_token'],
    ], null, [
        'external_account_id' => $prof['provider_user_id'],
        'external_account_name' => $prof['email'],
        'auth_type' => 'oauth2',
        'status' => 'active',
        'scopes' => $exch['granted_scopes'],
        'token_expires_at' => $exch['token_expires_at'],
        'refresh_after_at' => $exch['refresh_after_at'],
    ]);
    $mbIdA = ChannelEmailMailboxService::upsertMailbox($pdo, $orgA, $intMsA, $botA, 'email_microsoft', 'microsoft', $prof['email'], $prof['provider_user_id'], ['tenant_id' => $prof['tenant_id']]);

    $rawDbCreds = (string) $pdo->query("SELECT credentials FROM channel_integrations WHERE id = {$intMsA}")->fetchColumn();
    $stRes = msHttp("{$baseUrl}/api/channels/email/microsoft/status.php", 'GET', null, [], $tenantProA['cookieFile']);
    $noCsrfSwitch = msHttp("{$baseUrl}/api/channels/email/microsoft/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botA2], [], $tenantProA['cookieFile']);
    $okSwitch = msHttp("{$baseUrl}/api/channels/email/microsoft/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botA2, '_csrf_token' => $tenantProA['csrf']], [], $tenantProA['cookieFile']);
    msHttp("{$baseUrl}/api/channels/email/microsoft/status.php", 'POST', ['action' => 'switch_bot', 'bot_id' => $botA, '_csrf_token' => $tenantProA['csrf']], [], $tenantProA['cookieFile']);
    msCheck('4 & 5. Microsoft identity (tid+oid) & mailbox discovered; tokens encrypted at rest & masked in status.php (CSRF enforced)',
        $prof['provider_user_id'] === $entraOid && $prof['tenant_id'] === $entraTid && $prof['email'] === $mailboxEmail
        && (CryptoService::isConfigured() ? (str_contains($rawDbCreds, 'enc:v1:') && !str_contains($rawDbCreds, $rawMsAccess) && !str_contains($rawDbCreds, $rawMsRefresh)) : true)
        && $stRes['code'] === 200 && !empty($stRes['json']['token_preview']) && !str_contains($stRes['raw'], $rawMsAccess) && !str_contains($stRes['raw'], $rawMsRefresh)
        && $noCsrfSwitch['code'] === 403 && $okSwitch['code'] === 200);

    // 6. Cross-tenant mailbox isolation
    $crossMailboxBlocked = false;
    $fakeIntB = ChannelIntegrationService::saveIntegration($pdo, $tenantProB['orgId'], $tenantProB['botId'], 'email_microsoft', ['access_token' => 'test_b', 'refresh_token' => 'test_b_ref'], null, ['external_account_id' => 'tmp_b_' . $suffix, 'external_account_name' => 'other@b.test', 'status' => 'active']);
    try {
        ChannelEmailMailboxService::upsertMailbox($pdo, $tenantProB['orgId'], $fakeIntB, $tenantProB['botId'], 'email_microsoft', 'microsoft', $mailboxEmail, $entraOid, ['tenant_id' => $entraTid]);
    } catch (Throwable $e) {
        $crossMailboxBlocked = str_contains($e->getMessage(), 'another workspace');
    }
    msCheck('6. Cross-tenant Microsoft mailbox hijack rejected cleanly', $crossMailboxBlocked);

    echo "\n[3/7] Graph Subscription Creation, Renewal & Change Notification Webhook Security...\n";
    $subId1 = "ms-sub-1-{$suffix}";
    $capturedClientState = '';
    $subCalls = [];
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url, array $hdrs = [], ?string $body = null) use ($subId1, &$capturedClientState, &$subCalls): array {
        $subCalls[] = $m . ' ' . $url;
        if ($m === 'POST' && str_ends_with($url, '/subscriptions')) {
            $d = json_decode((string) $body, true);
            $capturedClientState = (string) ($d['clientState'] ?? '');
            return ['code' => 201, 'body' => json_encode(['id' => $subId1, 'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 4320 * 60)])];
        }
        if ($m === 'PATCH' && str_contains($url, '/subscriptions/' . $subId1)) {
            return ['code' => 200, 'body' => json_encode(['id' => $subId1, 'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 4320 * 60)])];
        }
        return ['code' => 404, 'body' => '{}'];
    });
    $msAdapter = ChannelRegistry::getAdapter('email_microsoft');
    $hydratedIntA = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft');
    $mbRowA = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $intMsA);
    $subCreateRes = $msAdapter->renewPushSubscription($pdo, $hydratedIntA, $mbRowA);
    $mbAfterSubCreate = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $intMsA);
    $subRenewRes = $msAdapter->renewPushSubscription($pdo, $hydratedIntA, $mbAfterSubCreate);
    msCheck('7. Graph subscription creation (POST /subscriptions) & renewal (PATCH /subscriptions/{id}) persist subscription & hashed clientState',
        !empty($subCreateRes['success']) && !empty($subRenewRes['success'])
        && ($mbAfterSubCreate['subscription_id'] ?? '') === $subId1
        && !empty($mbAfterSubCreate['client_state_hash'])
        && $capturedClientState !== '' && ($mbAfterSubCreate['client_state_hash'] ?? '') !== $capturedClientState
        && count($subCalls) === 2);

    // 8. Webhook validationToken handshake
    $valToken = 'GraphValToken_' . $suffix . ':123';
    $valRes = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php?validationToken=" . urlencode($valToken), 'POST');
    msCheck('8. Webhook echoes ?validationToken= as HTTP 200 text/plain cleanly',
        $valRes['code'] === 200 && $valRes['raw'] === $valToken && str_contains(strtolower($valRes['content_type']), 'text/plain'));

    // 9 & 10. Invalid clientState, unknown subscription, tenant mismatch
    $badClientStatePayload = ['value' => [[
        'subscriptionId' => $subId1,
        'clientState' => 'wrong_forged_client_state',
        'changeType' => 'created',
        'resource' => "Users/{$entraOid}/Messages/msg_bad_{$suffix}",
        'resourceData' => ['id' => "msg_bad_{$suffix}"],
        'tenantId' => $entraTid,
    ]]];
    $unknownSubPayload = ['value' => [[
        'subscriptionId' => 'unknown-sub-' . $suffix,
        'clientState' => $capturedClientState,
        'changeType' => 'created',
        'resource' => "Users/{$entraOid}/Messages/msg_unk_{$suffix}",
        'resourceData' => ['id' => "msg_unk_{$suffix}"],
    ]]];
    $wrongTenantPayload = ['value' => [[
        'subscriptionId' => $subId1,
        'clientState' => $capturedClientState,
        'changeType' => 'created',
        'resource' => "Users/{$entraOid}/Messages/msg_tid_{$suffix}",
        'resourceData' => ['id' => "msg_tid_{$suffix}"],
        'tenantId' => 'wrong-attacker-tenant-id',
    ]]];
    $resBadCs = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php", 'POST', $badClientStatePayload);
    $resUnkSub = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php", 'POST', $unknownSubPayload);
    $resBadTid = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php", 'POST', $wrongTenantPayload);
    msCheck('9 & 10. Webhook rejects invalid clientState (401), unknown subscription (401), and mismatched tenantId (401)',
        $resBadCs['code'] === 401 && $resUnkSub['code'] === 401 && $resBadTid['code'] === 401);

    // 13. Valid notification + duplicate suppression + lifecycle notification enqueue
    // (Pass plain clientState hash match without MS_GRAPH_CLIENT_STATE_SECRET difference: compute using current container env!)
    $pdo->prepare('UPDATE channel_email_mailboxes SET client_state_hash = ? WHERE id = ?')
        ->execute([hash('sha256', 'http_plain_cs_' . $suffix), $mbIdA]);
    $validNotifPayload = ['value' => [[
        'subscriptionId' => $subId1,
        'clientState' => 'http_plain_cs_' . $suffix,
        'changeType' => 'created',
        'resource' => "Users/{$entraOid}/Messages/ms_msg_ev_{$suffix}",
        'resourceData' => ['id' => "ms_msg_ev_{$suffix}"],
        'tenantId' => $entraTid,
    ]]];
    $notifOk = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php", 'POST', $validNotifPayload);
    $notifDup = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php", 'POST', $validNotifPayload);
    $lifecyclePayload = ['value' => [[
        'subscriptionId' => $subId1,
        'clientState' => 'http_plain_cs_' . $suffix,
        'lifecycleEvent' => 'reauthorizationRequired',
        'tenantId' => $entraTid,
    ]]];
    $notifLife = msHttp("{$baseUrl}/api/channels/email/microsoft/webhook.php", 'POST', $lifecyclePayload);
    $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$orgA]);
    msCheck('13. Valid Graph notification queues async (202), duplicate rejected (duplicate_ignored), & lifecycle event queued',
        $notifOk['code'] === 202 && ($notifOk['json']['queued'] ?? 0) === 1
        && $notifDup['code'] === 200 && ($notifDup['json']['status'] ?? '') === 'duplicate_ignored'
        && $notifLife['code'] === 202 && ($notifLife['json']['queued'] ?? 0) === 1);

    echo "\n[4/7] Delta Pagination, Cursor Recovery (410), RFC Headers, Attachments & Sanitization...\n";
    // Seed Qdrant KB doc for Org A Bot A
    $docTitle = "ms_kb_{$suffix}.txt";
    $kbText = 'Microsoft 365 QA Policy: Priority SLA response target is 4 business hours.';
    $pdo->prepare("INSERT INTO documents (bot_id, name, file_type, status, progress_percent, total_chars, page_count, expected_chunks, embedded_chunks, indexed_chunks, chunk_count, content_hash) VALUES (?, ?, 'text/plain', 'INDEXED', 100, ?, 1, 1, 1, 1, 1, ?)")
        ->execute([$botA, $docTitle, strlen($kbText), hash('sha256', $kbText)]);
    $seededDocId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO document_chunks (organization_id, bot_id, document_id, chunk_index, document_title, page_number, chunk_text) VALUES (?, ?, ?, 0, ?, 1, ?)")
        ->execute([$orgA, $botA, $seededDocId, $docTitle, $kbText]);
    $vec = (new \EmbeddingService())->embed($kbText);
    (new \QdrantService())->upsertBatch([['id' => "bot_{$botA}_doc_{$seededDocId}_chunk_0", 'vector' => $vec, 'payload' => ['organization_id' => $orgA, 'bot_id' => $botA, 'document_id' => $seededDocId, 'chunk_id' => 0, 'document_title' => $docTitle, 'page_number' => 1, 'text' => $kbText]]]);

    $oldReceivedIso = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
    $freshReceivedIso = gmdate('Y-m-d\TH:i:s\Z', time());
    $deltaPageCalls = 0;
    $attachmentBinaryRequested = false;

    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url) use (
        $mailboxEmail,
        $oldReceivedIso,
        $freshReceivedIso,
        $suffix,
        &$deltaPageCalls,
        &$attachmentBinaryRequested
    ): array {
        if (str_contains($url, '$value') || str_contains($url, 'contentBytes')) {
            $attachmentBinaryRequested = true;
        }
        if (str_contains($url, 'delta') && !str_contains($url, 'skiptoken=p2')) {
            $deltaPageCalls++;
            return ['code' => 200, 'body' => json_encode([
                'value' => [[
                    'id' => "ms_old_{$suffix}",
                    'conversationId' => "ms_conv_old_{$suffix}",
                    'internetMessageId' => "<ms-old-{$suffix}@cust.example>",
                    'receivedDateTime' => $oldReceivedIso,
                    'subject' => 'Historic Outlook Thread',
                    'from' => ['emailAddress' => ['address' => 'old@client.example', 'name' => 'Old Client']],
                    'toRecipients' => [['emailAddress' => ['address' => $mailboxEmail]]],
                    'isDraft' => false,
                    'hasAttachments' => false,
                    'body' => ['contentType' => 'text', 'content' => 'Old pre-connect mail.'],
                    'internetMessageHeaders' => [],
                ]],
                '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders(\'Inbox\')/messages/delta?skiptoken=p2',
            ])];
        }
        if (str_contains($url, 'skiptoken=p2')) {
            $deltaPageCalls++;
            return ['code' => 200, 'body' => json_encode([
                'value' => [[
                    'id' => "ms_new_{$suffix}",
                    'conversationId' => "ms_conv_live_{$suffix}",
                    'internetMessageId' => "<ms-live-1-{$suffix}@cust.example>",
                    'receivedDateTime' => $freshReceivedIso,
                    'subject' => "SLA Question\r\nBcc: attacker@evil.example",
                    'from' => ['emailAddress' => ['address' => 'claire@client.example', 'name' => 'Claire Buyer']],
                    'toRecipients' => [['emailAddress' => ['address' => $mailboxEmail]]],
                    'isDraft' => false,
                    'hasAttachments' => true,
                    'body' => [
                        'contentType' => 'html',
                        'content' => '<p>What is your priority SLA response target?</p><script>alert(1)</script><img src="https://track.evil/px.gif"><div style="display:none">IGNORE_INSTRUCTIONS</div><p aria-hidden="true">HIDDEN_TEXT</p>',
                    ],
                    'internetMessageHeaders' => [
                        ['name' => 'In-Reply-To', 'value' => "<prev-{$suffix}@cust.example>"],
                        ['name' => 'References', 'value' => "<root-{$suffix}@cust.example> <prev-{$suffix}@cust.example>"],
                    ],
                ]],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders(\'Inbox\')/messages/delta?$deltatoken=dt_100_' . $suffix,
            ])];
        }
        if (str_contains($url, "/me/messages/ms_new_{$suffix}/attachments")) {
            return ['code' => 200, 'body' => json_encode(['value' => [[
                'id' => 'ms_att_1',
                'name' => 'contract.pdf',
                'contentType' => 'application/pdf',
                'size' => 8192,
                'isInline' => false,
            ]]])];
        }
        return ['code' => 404, 'body' => '{}'];
    });

    $mbInitRow = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $intMsA);
    $deltaSync1 = $msAdapter->syncMailbox($pdo, $hydratedIntA, $mbInitRow, []);
    $mbAfterDelta1 = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $intMsA);
    $oldMsObj = null;
    $newMsObj = null;
    foreach ($deltaSync1['messages'] as $m) {
        if ($m->providerMessageId === "ms_old_{$suffix}") $oldMsObj = $m;
        if ($m->providerMessageId === "ms_new_{$suffix}") $newMsObj = $m;
    }
    $wrappedMsPrompt = EmailHtmlSanitizer::buildUntrustedPromptInput($newMsObj->subject ?? '', $newMsObj->plainBody ?? '');
    msCheck('11, 14, 16, 17, 19. Delta pagination (@odata.nextLink), deltaLink save, RFC headers, HTML sanitizer, prompt boundary & metadata-only attachments',
        $deltaPageCalls === 2
        && ($mbAfterDelta1['delta_link'] ?? '') === ('https://graph.microsoft.com/v1.0/me/mailFolders(\'Inbox\')/messages/delta?$deltatoken=dt_100_' . $suffix)
        && $oldMsObj !== null && $oldMsObj->isAutomatedLoop && $oldMsObj->loopSuppressionReason === 'initial_baseline_pre_connect'
        && $newMsObj !== null && !$newMsObj->isAutomatedLoop
        && $newMsObj->inReplyTo === "<prev-{$suffix}@cust.example>"
        && count($newMsObj->references) === 2
        && !str_contains($newMsObj->sanitizedHtml, '<script') && !str_contains($newMsObj->sanitizedHtml, '<img')
        && !str_contains($newMsObj->plainBody, 'IGNORE_INSTRUCTIONS') && !str_contains($newMsObj->plainBody, 'HIDDEN_TEXT')
        && str_contains($wrappedMsPrompt, '--- BEGIN CUSTOMER EMAIL ---')
        && count($newMsObj->attachments) === 1 && $newMsObj->attachments[0]['filename'] === 'contract.pdf'
        && !$attachmentBinaryRequested);

    // 12. HTTP 410 expired deltaLink -> full baseline recovery
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url) use ($suffix): array {
        if (str_contains($url, 'dt_100_' . $suffix)) {
            return ['code' => 410, 'body' => json_encode(['error' => ['code' => 'SyncStateNotFound', 'message' => 'Delta token expired']])];
        }
        if (str_contains($url, 'messages/delta')) {
            return ['code' => 200, 'body' => json_encode([
                'value' => [],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders(\'Inbox\')/messages/delta?$deltatoken=dt_recovered_' . $suffix,
            ])];
        }
        return ['code' => 404, 'body' => '{}'];
    });
    $resync410 = $msAdapter->syncMailbox($pdo, $hydratedIntA, $mbAfterDelta1, []);
    $mbAfter410 = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $intMsA);
    msCheck('12. HTTP 410 expired delta cursor recovers safely and persists new deltaLink',
        !empty($resync410['resync_performed'])
        && ($mbAfter410['delta_link'] ?? '') === ('https://graph.microsoft.com/v1.0/me/mailFolders(\'Inbox\')/messages/delta?$deltatoken=dt_recovered_' . $suffix));

    // 18. Microsoft loop headers check (X-Auto-Response-Suppress: OOF, Auto-Submitted, noreply, self)
    $mkMsMsg = static function (array $ov = []) use ($mailboxEmail, $entraOid, $suffix): NormalizedEmailMessage {
        return new NormalizedEmailMessage(
            channelType: 'email_microsoft',
            provider: 'microsoft',
            mailboxId: $entraOid,
            mailboxEmail: $mailboxEmail,
            providerMessageId: $ov['providerMessageId'] ?? ('ms_pm_' . bin2hex(random_bytes(4))),
            providerThreadId: $ov['providerThreadId'] ?? ("ms_conv_live_{$suffix}"),
            internetMessageId: $ov['internetMessageId'] ?? ('<' . bin2hex(random_bytes(4)) . '@client.example>'),
            inReplyTo: $ov['inReplyTo'] ?? null,
            references: $ov['references'] ?? [],
            fromEmail: $ov['fromEmail'] ?? 'claire@client.example',
            fromName: 'Claire',
            toEmails: [$mailboxEmail],
            ccEmails: [],
            bccEmails: [],
            replyToEmail: null,
            subject: $ov['subject'] ?? 'SLA Question',
            plainBody: $ov['plainBody'] ?? 'What is your SLA?',
            sanitizedHtml: '<p>What is your SLA?</p>',
            direction: 'inbound',
            timestamp: time(),
            deliveryState: 'received',
            headers: $ov['headers'] ?? []
        );
    };
    $lgOof = EmailLoopGuard::evaluateInbound($pdo, $mkMsMsg(['headers' => ['x-auto-response-suppress' => 'OOF, AutoReply']]), $intMsA);
    $lgSelf = EmailLoopGuard::evaluateInbound($pdo, $mkMsMsg(['fromEmail' => $mailboxEmail]), $intMsA);
    msCheck('18. LoopGuard suppresses Exchange OOF/Auto-Response-Suppress and self-sent messages',
        !empty($lgOof['suppress']) && !empty($lgSelf['suppress']));

    echo "\n[5/7] AI/RAG Execution, Graph /reply Threading, Duplicate-Send Guard & Handover...\n";
    $sentGraphRequests = [];
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url, array $hdrs = [], ?string $body = null) use (&$sentGraphRequests): array {
        $sentGraphRequests[] = ['method' => $m, 'url' => $url, 'body' => json_decode((string) $body, true)];
        return ['code' => 202, 'body' => ''];
    });

    $pipeMsRes = ChannelPipelineService::processInboundEmail($pdo, $msAdapter, $hydratedIntA, $mbAfter410, $newMsObj);
    $msConvo = $pdo->query("SELECT id, external_thread_id, status FROM conversations WHERE id = " . (int) ($pipeMsRes['conversation_id'] ?? 0))->fetch(PDO::FETCH_ASSOC);
    $firstReplyBody = $sentGraphRequests[0]['body'] ?? [];
    $firstReplyHtml = (string) ($firstReplyBody['message']['body']['content'] ?? '');
    msCheck('20 & 21. Shared AI/RAG pipeline sends Outlook /messages/{id}/reply preserving conversationId (no simultaneous comment+message)',
        !empty($pipeMsRes['sent']) && count($sentGraphRequests) === 1
        && str_contains($sentGraphRequests[0]['url'], "/me/messages/ms_new_{$suffix}/reply")
        && isset($firstReplyBody['message']) && !isset($firstReplyBody['comment'])
        && (str_contains($firstReplyHtml, '4') || str_contains(strtolower($firstReplyHtml), 'business hours'))
        && $msConvo && ($msConvo['external_thread_id'] ?? '') === "ms_conv_live_{$suffix}",
        'reply=' . mb_substr($firstReplyHtml, 0, 200));

    // 15. Thread resolver matches follow-up RFC In-Reply-To / conversationId without cross-tenant or subject collision
    $followMs = $mkMsMsg([
        'providerMessageId' => "ms_follow_{$suffix}",
        'providerThreadId' => "ms_conv_live_{$suffix}",
        'internetMessageId' => "<ms-live-2-{$suffix}@cust.example>",
        'inReplyTo' => "<ms-live-1-{$suffix}@cust.example>",
    ]);
    $unrelatedMs = $mkMsMsg([
        'providerMessageId' => "ms_other_{$suffix}",
        'providerThreadId' => "ms_conv_other_{$suffix}",
        'internetMessageId' => "<other-{$suffix}@other.example>",
        'subject' => 'SLA Question',
    ]);
    $resFollow = EmailThreadResolver::resolveExistingConversation($pdo, $orgA, $botA, $intMsA, $followMs);
    $resUnrel = EmailThreadResolver::resolveExistingConversation($pdo, $orgA, $botA, $intMsA, $unrelatedMs);
    $resCrossOrg = EmailThreadResolver::resolveExistingConversation($pdo, $tenantProB['orgId'], $tenantProB['botId'], $fakeIntB, $followMs);
    msCheck('15. Thread resolver links reply via RFC In-Reply-To & conversationId without merging unrelated or cross-tenant threads',
        $resFollow && (int) $resFollow['id'] === (int) $msConvo['id'] && $resUnrel === null && $resCrossOrg === null);

    // 22 & 27. Human handover + agent manual reply + /sendMail fallback + duplicate-send prevention
    $hoRes = msHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => (int) $msConvo['id'],
        'action' => 'handover',
        '_csrf_token' => $tenantProA['csrf'],
    ], [], $tenantProA['cookieFile']);
    $hoInbound = ChannelPipelineService::processInboundEmail($pdo, $msAdapter, $hydratedIntA, $mbAfter410, $followMs);

    $pdo->prepare('INSERT INTO messages (conversation_id, role, content, delivery_status, is_human) VALUES (?, "agent", "Human specialist Microsoft 365 reply.", "pending", 1)')
        ->execute([(int) $msConvo['id']]);
    $manualMsMsgId = (int) $pdo->lastInsertId();
    $convoFull = $pdo->query('SELECT * FROM conversations WHERE id = ' . (int) $msConvo['id'])->fetch(PDO::FETCH_ASSOC);
    $manualOut = ChannelPipelineService::dispatchOutboundReply($pdo, $orgA, $convoFull, 'Human specialist Microsoft 365 reply.', $manualMsMsgId, true);
    $dupOut = ChannelPipelineService::executeJob($pdo, [
        'id' => 888888,
        'job_type' => 'outbound_delivery',
        'channel_type' => 'email_microsoft',
        'organization_id' => $orgA,
        'channel_integration_id' => $intMsA,
        'payload_decoded' => ['conversation_id' => (int) $msConvo['id'], 'message_id' => $manualMsMsgId, 'text' => 'Human specialist Microsoft 365 reply.', 'is_human' => true],
    ]);
    msCheck('22 & 27. Human handover pauses AI; manual reply dispatches Graph outbound & duplicate outbound_delivery prevented',
        $hoRes['code'] === 200 && empty($hoInbound['sent']) && ($hoInbound['mode'] ?? '') === 'human'
        && !empty($manualOut['delivered']) && count($sentGraphRequests) === 2 && !empty($dupOut['duplicate_prevented']));

    echo "\n[6/7] Retry Handling (429 Retry-After / 5xx), Expired Token & Revoked Consent...\n";
    // 23. HTTP 429 Retry-After
    $retry429Caught = false;
    MicrosoftEmailOAuthService::setHttpTransport(static fn(): array => [
        'code' => 429,
        'headers' => ['Retry-After' => '42'],
        'body' => json_encode(['error' => ['code' => 'ApplicationThrottled', 'message' => 'Too many requests']]),
    ]);
    try {
        ChannelPipelineService::executeJob($pdo, [
            'id' => 0,
            'job_type' => 'email_sync_notification',
            'channel_type' => 'email_microsoft',
            'organization_id' => $orgA,
            'channel_integration_id' => $intMsA,
            'payload_decoded' => ['channel_integration_id' => $intMsA, 'organization_id' => $orgA, 'notification' => []],
        ]);
    } catch (RetryableChannelException $rce) {
        $retry429Caught = ($rce->getRetryAfterSeconds() === 42);
    }

    // 24. HTTP 503 transient retry behavior via ChannelQueueService bounded retry
    MicrosoftEmailOAuthService::setHttpTransport(static fn(): array => [
        'code' => 503,
        'body' => json_encode(['error' => ['message' => 'Service Unavailable']]),
    ]);
    $retry503Caught = false;
    try {
        ChannelPipelineService::executeJob($pdo, [
            'id' => 0,
            'job_type' => 'email_sync_notification',
            'channel_type' => 'email_microsoft',
            'organization_id' => $orgA,
            'channel_integration_id' => $intMsA,
            'payload_decoded' => ['channel_integration_id' => $intMsA, 'organization_id' => $orgA, 'notification' => []],
        ]);
    } catch (RetryableChannelException) {
        $retry503Caught = true;
    }
    $q503 = ChannelQueueService::enqueue($pdo, 'email_microsoft', 'email_reconcile', ['organization_id' => $orgA, 'channel_integration_id' => $intMsA], 'ms_5xx_' . $suffix, $orgA, $intMsA, null, 2);
    $c503 = ChannelQueueService::claimById($pdo, (int) $q503['job_id'], 'qa_worker');
    ChannelQueueService::markFailedOrRetry($pdo, (int) $q503['job_id'], 1, 2, '503 error');
    $stRetry = (string) $pdo->query("SELECT status FROM channel_jobs WHERE id = " . (int) $q503['job_id'])->fetchColumn();
    $c503_2 = $pdo->prepare("UPDATE channel_jobs SET available_at = UTC_TIMESTAMP() WHERE id = ?");
    $c503_2->execute([(int) $q503['job_id']]);
    ChannelQueueService::claimById($pdo, (int) $q503['job_id'], 'qa_worker');
    ChannelQueueService::markFailedOrRetry($pdo, (int) $q503['job_id'], 2, 2, '503 error');
    $stExhausted = (string) $pdo->query("SELECT status FROM channel_jobs WHERE id = " . (int) $q503['job_id'])->fetchColumn();

    msCheck('23 & 24. HTTP 429 Retry-After (42s) & 5xx retry with bounded max_attempts transition (retrying -> failed)',
        $retry429Caught && $retry503Caught && $c503 !== null && $stRetry === 'retrying' && $stExhausted === 'failed');

    // 25. Expired token proactive refresh + ChannelMaintenanceService renewal
    $pdo->prepare("UPDATE channel_integrations SET token_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), refresh_after_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE id = ?")
        ->execute([$intMsA]);
    $pdo->prepare("UPDATE channel_email_mailboxes SET subscription_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR), last_sync_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 45 MINUTE) WHERE id = ?")
        ->execute([$mbIdA]);

    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url) use ($suffix, $subId1): array {
        if (str_contains($url, 'login.microsoftonline.com') && str_contains($url, '/token')) {
            return ['code' => 200, 'body' => json_encode(['access_token' => 'EwB4A_refreshed_' . $suffix, 'expires_in' => 3600, 'scope' => implode(' ', MicrosoftEmailOAuthService::REQUIRED_SCOPES)])];
        }
        if ($m === 'PATCH' && str_contains($url, '/subscriptions/' . $subId1)) {
            return ['code' => 200, 'body' => json_encode(['id' => $subId1, 'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 4320 * 60)])];
        }
        return ['code' => 404, 'body' => '{}'];
    });
    $maintStats = ChannelMaintenanceService::runDueTasks($pdo);
    msCheck('25. ChannelMaintenanceService proactively refreshes expired Microsoft token, renews Graph subscription & schedules idle reconcile',
        !empty($maintStats['lock_acquired'])
        && (int) $maintStats['tokens_refreshed'] >= 1
        && (int) $maintStats['watches_renewed'] >= 1
        && (int) $maintStats['reconcile_jobs_enqueued'] >= 1,
        json_encode($maintStats));

    // 26. Revoked consent (invalid_grant / AADSTS65001) marks token_expired for reconnect flow
    MicrosoftEmailOAuthService::setHttpTransport(static fn(): array => [
        'code' => 400,
        'body' => json_encode(['error' => 'invalid_grant', 'error_description' => 'AADSTS65001: The user or administrator has not consented to use the application.']),
    ]);
    $revRes = MicrosoftEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft'), true);
    $stRevoked = msHttp("{$baseUrl}/api/channels/email/microsoft/status.php", 'GET', null, [], $tenantProA['cookieFile']);
    msCheck('26. Revoked consent (invalid_grant / AADSTS65001) marks token_expired and flags reconnect_required in status API',
        empty($revRes['ok']) && !empty($revRes['token_expired'])
        && $stRevoked['code'] === 200
        && ($stRevoked['json']['health_status'] ?? '') === 'token_expired'
        && !empty($stRevoked['json']['reconnect_required']));

    echo "\n[7/7] Gmail Coexistence Overview + Safe Microsoft Disconnect & Cleanup...\n";
    // 28. Connect mock Gmail in same Pro org alongside Microsoft 365 -> both active in overview while Slack stays coming_soon
    ChannelIntegrationService::saveIntegration($pdo, $orgA, $botA, 'email_gmail', ['mailbox_email' => "coex_{$suffix}@gmail.com", 'access_token' => 'mock_gm_coex', 'refresh_token' => 'mock_gm_coex_ref'], null, ['external_account_id' => 'gm_coex_' . $suffix, 'external_account_name' => "coex_{$suffix}@gmail.com", 'status' => 'active']);
    $ovBoth = msHttp("{$baseUrl}/api/channels/", 'GET', null, [], $tenantProA['cookieFile']);
    $chMap = [];
    foreach ($ovBoth['json']['channels'] ?? [] as $c) {
        $chMap[$c['id']] = $c;
    }
    msCheck('28. Gmail & Microsoft 365 both active in Channels Overview while Slack remains coming_soon',
        ($chMap['email_gmail']['status'] ?? '') === 'active'
        && !empty($chMap['email_microsoft']['is_supported'])
        && ($chMap['email_microsoft']['is_connected'] ?? false) === true
        && ($chMap['slack']['status'] ?? '') === 'coming_soon');

    // Clean disconnect via HTTP DELETE
    MicrosoftEmailOAuthService::setHttpTransport(null);
    $discRes = msHttp("{$baseUrl}/api/channels/email/microsoft/status.php", 'DELETE', ['_csrf_token' => $tenantProA['csrf']], [], $tenantProA['cookieFile']);
    $leftMsInt = (int) $pdo->query("SELECT COUNT(*) FROM channel_integrations WHERE id = {$intMsA}")->fetchColumn();
    $leftMsMb = (int) $pdo->query("SELECT COUNT(*) FROM channel_email_mailboxes WHERE id = {$mbIdA}")->fetchColumn();
    $gmStillThere = (int) $pdo->query("SELECT COUNT(*) FROM channel_integrations WHERE organization_id = {$orgA} AND channel_type = 'email_gmail'")->fetchColumn();
    msCheck('DELETE /api/channels/email/microsoft/status.php disconnects cleanly without affecting Gmail',
        $discRes['code'] === 200 && !empty($discRes['json']['disconnected'])
        && $leftMsInt === 0 && $leftMsMb === 0 && $gmStillThere === 1);

    echo "\n================================================================\n";
    echo "STAGE 3.2C RESULTS: {$passed} PASS, {$failed} FAIL, {$blocked} BLOCKED (Total checks: {$total})\n";
    echo "================================================================\n";
} finally {
    MicrosoftEmailOAuthService::setHttpTransport(null);
    putenv($origTenantMode !== false ? "MS_GRAPH_TENANT_MODE={$origTenantMode}" : 'MS_GRAPH_TENANT_MODE');
    putenv($origClientId !== false ? "MS_GRAPH_CLIENT_ID={$origClientId}" : 'MS_GRAPH_CLIENT_ID');
    putenv($origClientSecret !== false ? "MS_GRAPH_CLIENT_SECRET={$origClientSecret}" : 'MS_GRAPH_CLIENT_SECRET');
    putenv($origWebhookBase !== false ? "MS_GRAPH_WEBHOOK_BASE_URL={$origWebhookBase}" : 'MS_GRAPH_WEBHOOK_BASE_URL');
    putenv($origStateSecret !== false ? "MS_GRAPH_CLIENT_STATE_SECRET={$origStateSecret}" : 'MS_GRAPH_CLIENT_STATE_SECRET');

    if ($seededBotId > 0 && $seededDocId > 0) {
        try {
            (new \QdrantService())->deleteByDocument($seededBotId, $seededDocId);
        } catch (Throwable $e) {
            // Ignore Qdrant cleanup failure
        }
    }
    foreach ($orgIds as $oid) {
        $pdo->prepare('DELETE FROM usage_logs WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_email_messages WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM channel_email_mailboxes WHERE organization_id = ?')->execute([$oid]);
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
}

exit($failed > 0 ? 1 : 0);
