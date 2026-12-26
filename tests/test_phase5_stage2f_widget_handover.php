<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.2-F Verification Suite
 * Widget Handover Opt-In Config, Secure Visitor Handover Endpoint, Capacity/Bot-Option-B Routing,
 * Live Sync State, Visitor Privacy, Cross-Tenant/Cross-Session Isolation & Rate Limiting
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\NotificationService;
use App\Services\WidgetSettingsService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function s2fCheck(string $name, bool $cond, string $detail = ''): void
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
 * @param array<string, mixed>|string|null $body
 * @param array<int, string> $extraHeaders
 * @return array{code:int, headers:string, raw:string, json:?array}
 */
function s2fHttp(
    string $url,
    string $method = 'GET',
    array|string|null $body = null,
    ?string $cookieFile = null,
    array $extraHeaders = []
): array {
    $ch = curl_init($url);
    $hdrs = $extraHeaders;
    $respHeaders = '';
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $headerLine) use (&$respHeaders): int {
        $respHeaders .= $headerLine;
        return strlen($headerLine);
    });
    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($body !== null) {
        if (is_array($body)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            $hdrs[] = 'Content-Type: application/json';
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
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
    return [
        'code' => $code,
        'headers' => $respHeaders,
        'raw' => $resp,
        'json' => is_array($decoded) ? $decoded : null,
    ];
}

function s2fLogin(string $baseUrl, string $email, string $password): array
{
    $ck = tempnam(sys_get_temp_dir(), 's2f_ck_');
    $res = s2fHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $password], $ck);
    if ($res['code'] !== 200 || empty($res['json']['success'])) {
        throw new RuntimeException("Login failed for {$email}: HTTP {$res['code']} {$res['raw']}");
    }
    $sess = s2fHttp("{$baseUrl}/api/auth/session.php", 'GET', null, $ck);
    return [
        'cookieFile' => $ck,
        'csrf' => (string) ($sess['json']['csrf_token'] ?? ($res['json']['csrf_token'] ?? '')),
        'session' => $sess['json'] ?? [],
    ];
}

function s2fCreateMember(
    PDO $pdo,
    string $baseUrl,
    int $orgId,
    int $roleId,
    string $tag,
    string $suffix,
    array $opts = []
): array {
    $email = "s2f_{$tag}_{$suffix}@local.test";
    $pw = bin2hex(random_bytes(8)) . '!S2f';
    $userStatus = $opts['user_status'] ?? 'active';
    $memberStatus = $opts['member_status'] ?? 'active';
    $isAvail = (int) ($opts['is_available'] ?? 1);
    $maxChats = (int) ($opts['max_active_chats'] ?? 10);

    $pdo->prepare('INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, ?, NOW())')
        ->execute(["S2F {$tag}", $email, password_hash($pw, PASSWORD_BCRYPT), $userStatus]);
    $uid = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, max_active_chats, languages)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$orgId, $uid, $roleId, $memberStatus, $isAvail, $maxChats, json_encode(['en'])]);

    $auth = !empty($opts['skip_login']) ? ['cookieFile' => null, 'csrf' => '', 'session' => []] : s2fLogin($baseUrl, $email, $pw);
    return [
        'userId' => $uid,
        'email' => $email,
        'password' => $pw,
        'cookieFile' => $auth['cookieFile'],
        'csrf' => $auth['csrf'],
        'session' => $auth['session'],
    ];
}

echo "\n================================================================\n";
echo "PHASE 5 STAGE 5.2-F: WIDGET HANDOVER & LIVE SYNC\n";
echo "================================================================\n\n";

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];
$rateKeysToReset = [
    'widget_handover_ip:127.0.0.1',
    'widget_handover_ip:' . gethostbyname((string) gethostname()),
];
foreach ($rateKeysToReset as $rk) {
    RateLimiter::reset($rk);
}

try {
    $starterPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'starter' LIMIT 1")->fetchColumn() ?: 2);
    $entPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn() ?: 4);
    $roles = [];
    foreach (['Owner', 'Admin', 'Manager', 'Developer', 'Agent', 'Analyst', 'Viewer'] as $rName) {
        $roles[$rName] = (int) $pdo->query("SELECT id FROM roles WHERE name = '{$rName}' LIMIT 1")->fetchColumn();
    }

    $createOrg = function (string $lbl, int $planId) use ($pdo, $suffix, &$orgIds): int {
        $pdo->prepare('INSERT INTO organizations (name, slug, status) VALUES (?, ?, "active")')
            ->execute(["Stage52F Org {$lbl} {$suffix}", "s2f-org-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;
        $pdo->prepare(
            'INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, "active", "monthly", DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))'
        )->execute([$oid, $planId]);
        return $oid;
    };

    $orgA = $createOrg('A', $entPlanId);
    $orgB = $createOrg('B', $entPlanId);
    $orgStarter = $createOrg('Starter', $starterPlanId);

    // Org A members (Owner initially unavailable so round-robin pool on Bot A1 targets active Agents 1 & 2)
    $ownerA = s2fCreateMember($pdo, $baseUrl, $orgA, $roles['Owner'], 'ownerA', $suffix, ['is_available' => 0]);
    $userIds[] = $ownerA['userId'];
    $cookieFiles[] = $ownerA['cookieFile'];

    $managerA = s2fCreateMember($pdo, $baseUrl, $orgA, $roles['Manager'], 'mgrA', $suffix, ['is_available' => 0, 'max_active_chats' => 2]);
    $userIds[] = $managerA['userId'];
    $cookieFiles[] = $managerA['cookieFile'];

    $agent1A = s2fCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'agent1A', $suffix, ['is_available' => 1, 'max_active_chats' => 2]);
    $userIds[] = $agent1A['userId'];
    $cookieFiles[] = $agent1A['cookieFile'];

    $agent2A = s2fCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'agent2A', $suffix, ['is_available' => 1, 'max_active_chats' => 1]);
    $userIds[] = $agent2A['userId'];
    $cookieFiles[] = $agent2A['cookieFile'];

    $agent3Unavail = s2fCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'agent3U', $suffix, ['is_available' => 0, 'max_active_chats' => 5, 'skip_login' => true]);
    $userIds[] = $agent3Unavail['userId'];

    $viewerA = s2fCreateMember($pdo, $baseUrl, $orgA, $roles['Viewer'], 'viewerA', $suffix);
    $userIds[] = $viewerA['userId'];
    $cookieFiles[] = $viewerA['cookieFile'];

    // Org B & Starter owners
    $ownerB = s2fCreateMember($pdo, $baseUrl, $orgB, $roles['Owner'], 'ownerB', $suffix);
    $userIds[] = $ownerB['userId'];
    $cookieFiles[] = $ownerB['cookieFile'];

    $ownerStarter = s2fCreateMember($pdo, $baseUrl, $orgStarter, $roles['Owner'], 'ownerStarter', $suffix);
    $userIds[] = $ownerStarter['userId'];
    $cookieFiles[] = $ownerStarter['cookieFile'];

    // Create Bots + API keys + Domains
    $createBot = function (int $orgId, int $ownerUserId, string $name, string $status = 'active') use ($pdo, $suffix): array {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name)) . "-{$suffix}-" . bin2hex(random_bytes(2));
        $pdo->prepare('INSERT INTO bots (organization_id, user_id, name, slug, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$orgId, $ownerUserId, $name, $slug, $status]);
        $botId = (int) $pdo->lastInsertId();
        $pubKey = 'pk_s2f_' . bin2hex(random_bytes(10));
        $pdo->prepare('INSERT INTO api_keys (bot_id, public_key, status) VALUES (?, ?, "active")')
            ->execute([$botId, $pubKey]);
        return ['botId' => $botId, 'apiKey' => $pubKey];
    };

    $botA1 = $createBot($orgA, $ownerA['userId'], 'Stage52F Bot A1');
    $botA2 = $createBot($orgA, $ownerA['userId'], 'Stage52F Bot A2');
    $botA3 = $createBot($orgA, $ownerA['userId'], 'Stage52F Bot A3');
    $botAPaused = $createBot($orgA, $ownerA['userId'], 'Stage52F Bot Paused', 'paused');
    $botB1 = $createBot($orgB, $ownerB['userId'], 'Stage52F Bot B1');
    $botStarter = $createBot($orgStarter, $ownerStarter['userId'], 'Stage52F Bot Starter');

    // Authorized origin domain on Bot A1
    $allowedOrigin = 'https://s2f-allowed.example.com';
    $evilOrigin = 'https://s2f-evil.example.com';
    $pdo->prepare('INSERT INTO bot_domains (bot_id, domain, verified) VALUES (?, ?, 1)')
        ->execute([$botA1['botId'], 's2f-allowed.example.com']);

    // Test 1: WidgetSettingsService defaults handover_enabled to false and sanitizes label
    $defaults = WidgetSettingsService::normalize([]);
    $sanitized = WidgetSettingsService::normalize([
        'handover_enabled' => true,
        'handover_button_label' => "  <script>alert(1)</script>Talk\x00 to a Very Long Human Support Team Representative  ",
    ]);
    s2fCheck(
        'WidgetSettingsService defaults handover_enabled=false and safely sanitizes/truncates handover_button_label',
        $defaults['handover_enabled'] === false
            && $defaults['handover_button_label'] === 'Request Human Agent'
            && $sanitized['handover_enabled'] === true
            && !str_contains($sanitized['handover_button_label'], '<script>')
            && mb_strlen($sanitized['handover_button_label']) <= 40
    );

    // Test 2: Unauthenticated / CSRF / Viewer / Cross-tenant denied on /api/channels/widget/update/
    $unauthUpd = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', ['bot_id' => $botA1['botId'], 'handover_enabled' => true]);
    $viewerUpd = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', [
        'bot_id' => $botA1['botId'],
        'handover_enabled' => true,
        '_csrf_token' => $viewerA['csrf'],
    ], $viewerA['cookieFile']);
    $crossOrgUpd = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', [
        'bot_id' => $botA1['botId'],
        'handover_enabled' => true,
        '_csrf_token' => $ownerB['csrf'],
    ], $ownerB['cookieFile']);
    s2fCheck(
        'Unauthenticated (401), Viewer RBAC (403), and cross-tenant (403/404) widget config writes rejected',
        $unauthUpd['code'] === 401
            && $viewerUpd['code'] === 403
            && in_array($crossOrgUpd['code'], [403, 404], true)
    );

    // Test 3: Plan without human_handover entitlement cannot enable handover_enabled, yet normal saves still succeed
    $starterEnable = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', [
        'bot_id' => $botStarter['botId'],
        'handover_enabled' => true,
        '_csrf_token' => $ownerStarter['csrf'],
    ], $ownerStarter['cookieFile']);
    $starterNormal = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', [
        'bot_id' => $botStarter['botId'],
        'handover_enabled' => false,
        'theme_mode' => 'dark',
        '_csrf_token' => $ownerStarter['csrf'],
    ], $ownerStarter['cookieFile']);
    s2fCheck(
        'Starter plan rejected when enabling handover_enabled (403 FEATURE_RESTRICTED) while non-handover widget save succeeds (200)',
        $starterEnable['code'] === 403
            && ($starterEnable['json']['code'] ?? '') === 'FEATURE_RESTRICTED'
            && $starterNormal['code'] === 200
            && !empty($starterNormal['json']['success'])
    );

    // Test 4: Owner A enables handover on Bot A1 cleanly; Bot A2 remains default disabled
    $enableA1 = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', [
        'bot_id' => $botA1['botId'],
        'handover_enabled' => true,
        'handover_button_label' => 'Talk to Human',
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);
    $enableA3 = s2fHttp("{$baseUrl}/api/channels/widget/update/", 'POST', [
        'bot_id' => $botA3['botId'],
        'handover_enabled' => true,
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);
    s2fCheck(
        'Entitled Owner can opt in specific bots via /api/channels/widget/update/ with custom label',
        $enableA1['code'] === 200
            && !empty($enableA1['json']['widget_settings']['handover_enabled'])
            && ($enableA1['json']['widget_settings']['handover_button_label'] ?? '') === 'Talk to Human'
            && $enableA3['code'] === 200
    );

    // Test 5: /api/widget/config.php returns per-bot handover_enabled accurately & leaks no private data
    $cfgA1 = s2fHttp("{$baseUrl}/api/widget/config.php?key={$botA1['apiKey']}", 'GET', null, null, ["Origin: {$allowedOrigin}"]);
    $cfgA2 = s2fHttp("{$baseUrl}/api/widget/config.php?key={$botA2['apiKey']}");
    s2fCheck(
        '/api/widget/config.php reflects per-bot opt-in (A1=true, A2=false) without leaking private fields',
        $cfgA1['code'] === 200
            && !empty($cfgA1['json']['handover_enabled'])
            && ($cfgA1['json']['handover_button_label'] ?? '') === 'Talk to Human'
            && $cfgA2['code'] === 200
            && ($cfgA2['json']['handover_enabled'] ?? true) === false
            && !isset($cfgA1['json']['organization_id'])
            && !isset($cfgA1['json']['assigned_user_id'])
            && !str_contains($cfgA1['raw'], $agent1A['email'])
    );

    // Test 6: Invalid method, malformed JSON, missing/invalid key, missing session rejected on handover.php
    $mGet = s2fHttp("{$baseUrl}/api/widget/handover.php", 'GET');
    $badJson = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', '{bad');
    $badKey = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', ['api_key' => 'pk_invalid_key', 'session_id' => 'sess_valid_1']);
    $noSess = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', ['api_key' => $botA1['apiKey'], 'session_id' => '']);
    s2fCheck(
        'handover.php rejects wrong HTTP method (405), malformed JSON (400), invalid api_key (401), and empty session (400)',
        $mGet['code'] === 405 && $badJson['code'] === 400 && $badKey['code'] === 401 && $noSess['code'] === 400
    );

    // Test 7: Unauthorized Origin rejected (403) with NO wildcard CORS header
    $badCors = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => 'sess_cors_' . $suffix,
    ], null, ["Origin: {$evilOrigin}"]);
    s2fCheck(
        'handover.php rejects unauthorized Origin (403) without wildcard Access-Control-Allow-Origin',
        $badCors['code'] === 403 && !str_contains($badCors['headers'], 'Access-Control-Allow-Origin: *')
    );

    // Test 8: Bot with handover_enabled=false & paused bot rejected cleanly
    $disabledHo = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA2['apiKey'],
        'session_id' => 'sess_disabled_' . $suffix,
    ]);
    $pausedHo = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botAPaused['apiKey'],
        'session_id' => 'sess_paused_' . $suffix,
    ]);
    s2fCheck(
        'handover.php enforces per-bot opt-in (403 HANDOVER_DISABLED on A2) and active bot status (403 on paused)',
        $disabledHo['code'] === 403
            && ($disabledHo['json']['code'] ?? '') === 'HANDOVER_DISABLED'
            && $pausedHo['code'] === 403
    );

    // Test 9: Starter plan / downgraded org blocked server-side even if JSON flag manually toggled
    $pdo->prepare('UPDATE bots SET widget_settings = ? WHERE id = ?')
        ->execute([json_encode(['handover_enabled' => true]), $botStarter['botId']]);
    $starterHo = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botStarter['apiKey'],
        'session_id' => 'sess_starter_' . $suffix,
    ]);
    s2fCheck(
        'handover.php rejects downgraded/unentitled org even if JSON flag toggled (403 FEATURE_RESTRICTED)',
        $starterHo['code'] === 403 && ($starterHo['json']['code'] ?? '') === 'FEATURE_RESTRICTED'
    );

    // Test 10: Seed open conversation + messages on Bot A1, test visitor handover triggers atomic assignment + preserves messages
    $sessA1 = "s2f_sess_a1_{$suffix}";
    $pdo->prepare('INSERT INTO conversations (bot_id, session_id, title, status, is_read) VALUES (?, ?, ?, "open", 1)')
        ->execute([$botA1['botId'], $sessA1, 'Pricing question']);
    $convA1Id = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, "user", "What does Pro include?"), (?, "assistant", "Pro includes human handover.")')
        ->execute([$convA1Id, $convA1Id]);

    $hoA1 = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => $sessA1,
        'conversation_id' => $convA1Id,
        // Untrusted overrides must be completely ignored
        'organization_id' => $orgB,
        'assigned_user_id' => $ownerB['userId'],
        'status' => 'resolved',
    ], null, ["Origin: {$allowedOrigin}"]);

    $convoAfterA1 = $pdo->query("SELECT status, assigned_user_id, is_read, human_handover_at FROM conversations WHERE id = {$convA1Id}")->fetch(PDO::FETCH_ASSOC);
    $assignedA1Id = (int) ($convoAfterA1['assigned_user_id'] ?? 0);
    s2fCheck(
        'Valid handover atomically updates conversation to human, assigns eligible Org A agent via round-robin, ignores forged payload fields, omits assigned_user_id from visitor JSON',
        $hoA1['code'] === 200
            && !empty($hoA1['json']['success'])
            && ($hoA1['json']['already_active'] ?? true) === false
            && (int) ($hoA1['json']['conversation_id'] ?? 0) === $convA1Id
            && ($hoA1['json']['status'] ?? '') === 'human'
            && ($hoA1['json']['handover_state'] ?? '') === 'agent_connected'
            && ($hoA1['json']['agent_connected'] ?? false) === true
            && !array_key_exists('assigned_user_id', $hoA1['json'] ?? [])
            && ($convoAfterA1['status'] ?? '') === 'human'
            && (int) ($convoAfterA1['is_read'] ?? 1) === 0
            && !empty($convoAfterA1['human_handover_at'])
            && in_array($assignedA1Id, [$agent1A['userId'], $agent2A['userId']], true),
        "code={$hoA1['code']} assigned={$assignedA1Id} a1={$agent1A['userId']} a2={$agent2A['userId']} raw={$hoA1['raw']}"
    );

    // Test 11: Stage 5.2-E notification & audit emitted on visitor handover
    $hoAuditCnt = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$convA1Id} AND action = 'conversation.handover'")->fetchColumn();
    $agentNotif = NotificationService::listForUser($pdo, $orgA, $assignedA1Id, 10, 0, true);
    $hasAssignedNotif = false;
    foreach ($agentNotif['notifications'] ?? [] as $item) {
        if (($item['category'] ?? '') === 'conversation_assigned' && (int) ($item['conversation_id'] ?? 0) === $convA1Id) {
            $hasAssignedNotif = true;
            break;
        }
    }
    s2fCheck(
        'Stage 5.2-E conversation.handover audit & personal conversation.assigned notification created for assigned agent',
        $hoAuditCnt === 1 && $hasAssignedNotif,
        "audit={$hoAuditCnt} assigned={$assignedA1Id} hasNotif=" . ($hasAssignedNotif ? '1' : '0') . ' notif=' . json_encode($agentNotif['notifications'] ?? [])
    );

    // Test 12: Duplicate handover clicks are idempotent (preserve assignee, no second audit/notification)
    $hoA1Dup = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => $sessA1,
    ]);
    $hoAuditCntAfterDup = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$convA1Id} AND action = 'conversation.handover'")->fetchColumn();
    $assignedAfterDup = (int) $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convA1Id}")->fetchColumn();
    s2fCheck(
        'Duplicate handover request on already-human conversation is idempotent without duplicating audits or overwriting assignee',
        $hoA1Dup['code'] === 200
            && ($hoA1Dup['json']['already_active'] ?? false) === true
            && $hoAuditCntAfterDup === 1
            && $assignedAfterDup === $assignedA1Id
    );

    // Test 13: Forged mismatched conversation_id blocked (403 / 404)
    $forgedMismatch = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => $sessA1,
        'conversation_id' => $convA1Id + 9999,
    ]);
    $forgedNewSess = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => "s2f_fresh_{$suffix}",
        'conversation_id' => $convA1Id,
    ]);
    s2fCheck(
        'Forged mismatched conversation_id rejected (403/404)',
        $forgedMismatch['code'] === 403 && $forgedNewSess['code'] === 404
    );

    // Test 14: Stage 5.2-A/B/C Bot Option B + capacity + availability + unassigned human queue fallback
    // Restrict Agent 1 strictly to Bot A1 so Agent 1 cannot receive Bot A3; make Agent 2 hit capacity (max_active_chats = 1)
    $pdo->prepare('INSERT INTO organization_member_bot_assignments (organization_id, user_id, bot_id) VALUES (?, ?, ?)')
        ->execute([$orgA, $agent1A['userId'], $botA1['botId']]);
    // Give Agent 2 one active human chat on Bot B/A1 if not already holding $convA1Id
    if ($assignedA1Id !== $agent2A['userId']) {
        $pdo->prepare('INSERT INTO conversations (bot_id, session_id, title, status, assigned_user_id) VALUES (?, ?, "Cap Filler", "human", ?)')
            ->execute([$botA1['botId'], "s2f_cap_{$suffix}", $agent2A['userId']]);
    }
    // Wait: if assignedA1Id WAS agent2A, agent2A is already at max_active_chats=1! If it was agent1A, Cap Filler just filled agent2A!
    // Meanwhile agent1A is restricted to Bot A1 only! So on Bot A3, ZERO agents are eligible (Owner has role Owner -> wait: Owner holds conversations.manage and is_available=1 by default! Let's toggle Owner A & Manager unavailable temporarily so fallback triggers cleanly!).
    $pdo->prepare('UPDATE organization_members SET is_available = 0 WHERE organization_id = ? AND user_id = ?')
        ->execute([$orgA, $ownerA['userId']]);

    $sessA3 = "s2f_sess_a3_{$suffix}";
    $hoA3 = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA3['apiKey'],
        'session_id' => $sessA3,
    ]);
    $convoA3 = $pdo->query("SELECT id, status, assigned_user_id FROM conversations WHERE bot_id = {$botA3['botId']} AND session_id = '{$sessA3}' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $convA3Id = (int) ($convoA3['id'] ?? 0);
    s2fCheck(
        'When eligible agents unavailable/at-capacity/bot-restricted, handover places new session in Unassigned Human Queue honestly (agent_connected=false, waiting_for_agent)',
        $hoA3['code'] === 200
            && $convA3Id > 0
            && ($hoA3['json']['status'] ?? '') === 'human'
            && ($hoA3['json']['handover_state'] ?? '') === 'waiting_for_agent'
            && ($hoA3['json']['agent_connected'] ?? true) === false
            && ($convoA3['status'] ?? '') === 'human'
            && $convoA3['assigned_user_id'] === null
    );

    // Re-enable Owner A & Agent 1 for remaining live sync / reply tests
    $pdo->prepare('UPDATE organization_members SET is_available = 1 WHERE organization_id = ? AND user_id = ?')
        ->execute([$orgA, $ownerA['userId']]);
    $unassignedAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$convA3Id} AND action = 'conversation.unassigned_human_queue'")->fetchColumn();
    s2fCheck(
        'Unassigned widget handover emits Stage 5.2-E conversation.unassigned_human_queue audit/notification event',
        $unassignedAudit === 1
    );

    // Test 15: chat.php pauses AI while conversation is in human mode
    $chatWhileHuman = s2fHttp("{$baseUrl}/api/chat.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => $sessA1,
        'message' => 'Hello, is someone there?',
    ]);
    s2fCheck(
        '/api/chat.php saves visitor message without generating AI reply while status=human',
        $chatWhileHuman['code'] === 200
            && ($chatWhileHuman['json']['mode'] ?? '') === 'human'
            && array_key_exists('message', $chatWhileHuman['json'] ?? [])
            && $chatWhileHuman['json']['message'] === null,
        "code={$chatWhileHuman['code']} raw={$chatWhileHuman['raw']}"
    );

    // Test 16: Live sync /api/widget/messages.php reports honest waiting vs connected states & leaks NO staff/internal metadata
    $syncA3Waiting = s2fHttp("{$baseUrl}/api/widget/messages.php?key={$botA3['apiKey']}&session_id={$sessA3}&after_id=0");
    // Add internal private note & staff reply to Conv A1
    $pdo->prepare('INSERT INTO conversation_notes (conversation_id, user_id, content) VALUES (?, ?, ?)')
        ->execute([$convA1Id, $ownerA['userId'], 'SECRET_INTERNAL_STAFF_NOTE_' . $suffix]);
    $agentReply = s2fHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $convA1Id,
        'message' => 'Hi there! I am Agent Alex helping you now.',
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);
    $syncA1Connected = s2fHttp("{$baseUrl}/api/widget/messages.php?key={$botA1['apiKey']}&session_id={$sessA1}&after_id=0");
    $replyMsgId = 0;
    foreach ($syncA1Connected['json']['messages'] ?? [] as $m) {
        if (($m['role'] ?? '') === 'agent') {
            $replyMsgId = (int) $m['id'];
        }
    }
    $syncA1Incremental = s2fHttp("{$baseUrl}/api/widget/messages.php?key={$botA1['apiKey']}&session_id={$sessA1}&after_id={$replyMsgId}");
    s2fCheck(
        '/api/widget/messages.php reports waiting_for_agent vs agent_connected honestly, syncs agent replies cleanly, supports incremental after_id, and leaks ZERO notes/emails/assigned_user_id',
        $syncA3Waiting['code'] === 200
            && ($syncA3Waiting['json']['handover_state'] ?? '') === 'waiting_for_agent'
            && ($syncA3Waiting['json']['agent_connected'] ?? true) === false
            && $agentReply['code'] === 200
            && $syncA1Connected['code'] === 200
            && ($syncA1Connected['json']['handover_state'] ?? '') === 'agent_connected'
            && ($syncA1Connected['json']['agent_connected'] ?? false) === true
            && $replyMsgId > 0
            && $syncA1Incremental['code'] === 200
            && count($syncA1Incremental['json']['messages'] ?? [1]) === 0
            && !str_contains($syncA1Connected['raw'], 'SECRET_INTERNAL_STAFF_NOTE')
            && !str_contains($syncA1Connected['raw'], 'assigned_user_id')
            && !str_contains($syncA1Connected['raw'], '@local.test')
    );

    // Test 17: Staff returns conversation to AI (Option B preserves assigned_user_id while widget sees AI mode again) -> then resolves
    $retAi = s2fHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $convA1Id,
        'action' => 'return_to_ai',
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);
    $syncAfterReturn = s2fHttp("{$baseUrl}/api/widget/messages.php?key={$botA1['apiKey']}&session_id={$sessA1}&after_id={$replyMsgId}");
    $dbAssignedAfterRet = $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convA1Id}")->fetchColumn();

    $resolveRes = s2fHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $convA1Id,
        'action' => 'resolve',
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);
    $syncAfterResolve = s2fHttp("{$baseUrl}/api/widget/messages.php?key={$botA1['apiKey']}&session_id={$sessA1}&after_id={$replyMsgId}");
    s2fCheck(
        'Return-to-AI preserves assigned_user_id (Option B) while widget sees handover_state=ai/agent_connected=false; Resolve transitions to handover_state=resolved',
        $retAi['code'] === 200
            && $dbAssignedAfterRet !== false && $dbAssignedAfterRet !== null
            && ($syncAfterReturn['json']['status'] ?? '') === 'open'
            && ($syncAfterReturn['json']['handover_state'] ?? '') === 'ai'
            && ($syncAfterReturn['json']['agent_connected'] ?? true) === false
            && $resolveRes['code'] === 200
            && ($syncAfterResolve['json']['status'] ?? '') === 'resolved'
            && ($syncAfterResolve['json']['handover_state'] ?? '') === 'resolved'
    );

    // Test 18: Resolved session can cleanly request human again via widget handover (clears resolved_at/by)
    $hoReopen = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => $sessA1,
    ]);
    $reopenRow = $pdo->query("SELECT status, resolved_at, resolved_by FROM conversations WHERE id = {$convA1Id}")->fetch(PDO::FETCH_ASSOC);
    s2fCheck(
        'Resolved conversation requesting human handover reopens cleanly to human and clears resolved_at/resolved_by',
        $hoReopen['code'] === 200
            && ($hoReopen['json']['status'] ?? '') === 'human'
            && ($reopenRow['status'] ?? '') === 'human'
            && $reopenRow['resolved_at'] === null
            && $reopenRow['resolved_by'] === null
    );

    // Test 19: Cross-bot / Cross-tenant session isolation on messages.php
    $pdo->prepare('INSERT INTO conversations (bot_id, session_id, title, status) VALUES (?, ?, "Org B Secret", "open")')
        ->execute([$botB1['botId'], "s2f_orgb_{$suffix}"]);
    $convBId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO messages (conversation_id, role, content, is_human) VALUES (?, "agent", "ORG_B_SECRET_REPLY", 1)')
        ->execute([$convBId]);
    $crossBotPoll = s2fHttp("{$baseUrl}/api/widget/messages.php?key={$botA1['apiKey']}&session_id=s2f_orgb_{$suffix}&after_id=0");
    s2fCheck(
        'Cross-bot / cross-tenant polling returns null conversation and never leaks messages from another bot/org',
        $crossBotPoll['code'] === 200
            && array_key_exists('conversation_id', $crossBotPoll['json'] ?? [])
            && $crossBotPoll['json']['conversation_id'] === null
            && empty($crossBotPoll['json']['messages'])
            && !str_contains($crossBotPoll['raw'], 'ORG_B_SECRET_REPLY'),
        "code={$crossBotPoll['code']} raw={$crossBotPoll['raw']}"
    );

    // Test 20: Rate limit enforcement (429) on per-session handover abuse
    $rateSess = "s2f_rl_{$suffix}";
    $rlKey = 'widget_handover_sess:' . sha1($botA1['apiKey'] . '|' . $rateSess);
    $rateKeysToReset[] = $rlKey;
    for ($i = 0; $i < 15; $i++) {
        RateLimiter::hit($rlKey, 60);
    }
    $rlResp = s2fHttp("{$baseUrl}/api/widget/handover.php", 'POST', [
        'api_key' => $botA1['apiKey'],
        'session_id' => $rateSess,
    ]);
    s2fCheck(
        'Excessive handover attempts per session trigger HTTP 429 rate limit cleanly',
        $rlResp['code'] === 429
    );

    // Test 21: Frontend widget.js & customizer UI integration checks
    $widgetJs = (string) file_get_contents(__DIR__ . '/../public/widget.js');
    $customizerJs = (string) file_get_contents(__DIR__ . '/../public/dashboard/channels/js/widget-customizer.js');
    $channelsHtml = (string) file_get_contents(__DIR__ . '/../public/dashboard/channels/index.html');
    s2fCheck(
        'Frontend widget.js and dashboard customizer wire Request Human Agent CTA, race/dedup guards, honest banners, and safe textContent',
        str_contains($channelsHtml, 'id="widgetHandoverEnabled"')
            && str_contains($channelsHtml, 'id="widgetHandoverButtonLabel"')
            && str_contains($customizerJs, 'handover_enabled')
            && str_contains($widgetJs, 'HANDOVER_API_URL')
            && str_contains($widgetJs, 'requestHumanHandover')
            && str_contains($widgetJs, 'renderedMessageIds')
            && str_contains($widgetJs, 'pollRequestSeq')
            && str_contains($widgetJs, 'Waiting for an available support agent...')
            && str_contains($widgetJs, 'A support agent is connected to this conversation.')
            && str_contains($widgetJs, 'handoverStatusBanner.textContent')
            && str_contains($widgetJs, 'sessionId = newSess;')
    );

    // Clean up exact IP rate-limit bucket used by 127.0.0.1 / nginx test calls if present in rate_limits
    $ipBucketRows = $pdo->query("SELECT `key` FROM rate_limits WHERE `key` LIKE 'widget_handover_ip:%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ipBucketRows as $k) {
        $rateKeysToReset[] = (string) $k;
    }
} finally {
    foreach ($rateKeysToReset as $rk) {
        RateLimiter::reset($rk);
    }
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($orgIds as $oid) {
        foreach ([
            'DELETE FROM user_notification_reads WHERE organization_id = ?',
            'DELETE FROM organization_member_bot_assignments WHERE organization_id = ?',
            'DELETE FROM visitor_sessions WHERE organization_id = ?',
            'DELETE FROM conversation_notes WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM bot_domains WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM bots WHERE organization_id = ?',
            'DELETE FROM audit_logs WHERE organization_id = ?',
            'DELETE FROM organization_subscriptions WHERE organization_id = ?',
            'DELETE FROM organization_members WHERE organization_id = ?',
            'DELETE FROM organizations WHERE id = ?',
        ] as $sql) {
            try {
                $pdo->prepare($sql)->execute([$oid]);
            } catch (Throwable) {
            }
        }
    }
    foreach ($userIds as $uid) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $uid]);
        } catch (Throwable) {
        }
    }
}

echo "\n================================================================\n";
echo "STAGE 5.2-F VERIFICATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
