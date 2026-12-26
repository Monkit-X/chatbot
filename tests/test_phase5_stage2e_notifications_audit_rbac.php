<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.2-E Verification Suite
 * Notifications (Assignment + Unassigned Handover + Read/Unread), Audit Enhancements & Viewer RBAC
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\CustomerActivityLogService;
use App\Services\NotificationService;
use App\Services\SettingsService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function s2eCheck(string $name, bool $cond, string $detail = ''): void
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
 * @param array<string, mixed>|null $body
 * @return array{code:int, raw:string, json:?array}
 */
function s2eHttp(string $url, string $method = 'GET', ?array $body = null, ?string $cookieFile = null): array
{
    $ch = curl_init($url);
    $hdrs = [];
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        $hdrs[] = 'Content-Type: application/json';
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

function s2eLogin(string $baseUrl, string $email, string $password): array
{
    $ck = tempnam(sys_get_temp_dir(), 's2e_ck_');
    $res = s2eHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $password], $ck);
    if ($res['code'] !== 200 || empty($res['json']['success'])) {
        throw new RuntimeException("Login failed for {$email}: HTTP {$res['code']} {$res['raw']}");
    }
    $sess = s2eHttp("{$baseUrl}/api/auth/session.php", 'GET', null, $ck);
    return [
        'cookieFile' => $ck,
        'csrf' => (string) ($sess['json']['csrf_token'] ?? ($res['json']['csrf_token'] ?? '')),
        'session' => $sess['json'] ?? [],
    ];
}

function s2eCreateMember(
    PDO $pdo,
    string $baseUrl,
    int $orgId,
    int $roleId,
    string $tag,
    string $suffix,
    array $opts = []
): array {
    $email = "s2e_{$tag}_{$suffix}@local.test";
    $pw = bin2hex(random_bytes(8)) . '!S2e';
    $userStatus = $opts['user_status'] ?? 'active';
    $memberStatus = $opts['member_status'] ?? 'active';
    $isAvail = (int) ($opts['is_available'] ?? 1);
    $maxChats = (int) ($opts['max_active_chats'] ?? 10);

    $pdo->prepare('INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, ?, NOW())')
        ->execute(["S2E {$tag}", $email, password_hash($pw, PASSWORD_BCRYPT), $userStatus]);
    $uid = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, max_active_chats, languages)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$orgId, $uid, $roleId, $memberStatus, $isAvail, $maxChats, json_encode(['en'])]);

    $auth = !empty($opts['skip_login']) ? ['cookieFile' => null, 'csrf' => '', 'session' => []] : s2eLogin($baseUrl, $email, $pw);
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
echo "PHASE 5 STAGE 5.2-E: NOTIFICATIONS, AUDIT & VIEWER RBAC\n";
echo "================================================================\n\n";

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];

try {
    $entPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn() ?: 4);
    $roles = [];
    foreach (['Owner', 'Admin', 'Manager', 'Developer', 'Agent', 'Analyst', 'Viewer'] as $rName) {
        $roles[$rName] = (int) $pdo->query("SELECT id FROM roles WHERE name = '{$rName}' LIMIT 1")->fetchColumn();
    }

    // Create Org A & Org B
    $createOrg = function (string $lbl) use ($pdo, $entPlanId, $suffix, &$orgIds): int {
        $pdo->prepare('INSERT INTO organizations (name, slug, status) VALUES (?, ?, "active")')
            ->execute(["Stage52E Org {$lbl} {$suffix}", "s2e-org-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;
        $pdo->prepare(
            'INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, "active", "monthly", DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))'
        )->execute([$oid, $entPlanId]);
        return $oid;
    };

    $orgA = $createOrg('A');
    $orgB = $createOrg('B');

    $ownerA = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Owner'], 'ownerA', $suffix);
    $userIds[] = $ownerA['userId'];
    $cookieFiles[] = $ownerA['cookieFile'];

    $managerA = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Manager'], 'mgrA', $suffix, ['is_available' => 1, 'max_active_chats' => 1]);
    $userIds[] = $managerA['userId'];
    $cookieFiles[] = $managerA['cookieFile'];

    $agent1A = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'agent1A', $suffix, ['is_available' => 1, 'max_active_chats' => 1]);
    $userIds[] = $agent1A['userId'];
    $cookieFiles[] = $agent1A['cookieFile'];

    $agent2A = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'agent2A', $suffix, ['is_available' => 0, 'max_active_chats' => 5]);
    $userIds[] = $agent2A['userId'];
    $cookieFiles[] = $agent2A['cookieFile'];

    // Agent 3 restricted solely to Bot A1 (Bot Assignment Option B)
    $agent3Bot1Only = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'agent3Bot1', $suffix, ['is_available' => 1, 'max_active_chats' => 5, 'skip_login' => true]);
    $userIds[] = $agent3Bot1Only['userId'];

    // Suspended member (must never receive handover/assignment notifications)
    $suspendedA = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Agent'], 'suspA', $suffix, ['member_status' => 'suspended', 'is_available' => 1, 'skip_login' => true]);
    $userIds[] = $suspendedA['userId'];

    $viewerA = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Viewer'], 'viewerA', $suffix);
    $userIds[] = $viewerA['userId'];
    $cookieFiles[] = $viewerA['cookieFile'];

    $analystA = s2eCreateMember($pdo, $baseUrl, $orgA, $roles['Analyst'], 'analystA', $suffix);
    $userIds[] = $analystA['userId'];
    $cookieFiles[] = $analystA['cookieFile'];

    $ownerB = s2eCreateMember($pdo, $baseUrl, $orgB, $roles['Owner'], 'ownerB', $suffix);
    $userIds[] = $ownerB['userId'];
    $cookieFiles[] = $ownerB['cookieFile'];

    // Create Bot A1, Bot A2 (Org A) and Bot B (Org B)
    $pdo->prepare('INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, "active", "qwen3:0.6b", "en", "Hi")')
        ->execute([$orgA, $ownerA['userId'], "Bot A1 {$suffix}", "s2e-a1-{$suffix}"]);
    $botA1 = (int) $pdo->lastInsertId();

    $pdo->prepare('INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, "active", "qwen3:0.6b", "en", "Hi")')
        ->execute([$orgA, $ownerA['userId'], "Bot A2 {$suffix}", "s2e-a2-{$suffix}"]);
    $botA2 = (int) $pdo->lastInsertId();

    $pdo->prepare('INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, "active", "qwen3:0.6b", "en", "Hi")')
        ->execute([$orgB, $ownerB['userId'], "Bot B {$suffix}", "s2e-b-{$suffix}"]);
    $botB = (int) $pdo->lastInsertId();

    // Restrict agent3Bot1Only to Bot A1 only
    $pdo->prepare('INSERT INTO organization_member_bot_assignments (organization_id, user_id, bot_id) VALUES (?, ?, ?)')
        ->execute([$orgA, $agent3Bot1Only['userId'], $botA1]);

    // Seed conversations
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo 1', 'open', 0)")
        ->execute([$botA1, "s2e_c1_{$suffix}"]);
    $conv1 = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (?, 'user', 'Need help please')")
        ->execute([$conv1]);

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo 2 BotA2', 'open', 1)")
        ->execute([$botA2, "s2e_c2_{$suffix}"]);
    $conv2 = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo B', 'open', 0)")
        ->execute([$botB, "s2e_cb_{$suffix}"]);
    $convB = (int) $pdo->lastInsertId();

    echo "[Part 1] Notification Architecture: Personal Assignment & Handover...\n";

    // Test 1: Personal assignment notification to Agent 1 only (private from Agent 2 & Viewer)
    $assignRes = s2eHttp("{$baseUrl}/api/conversations/assign/", 'POST', [
        'conversation_id' => $conv1,
        'user_id' => $agent1A['userId'],
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);

    $a1Notifs = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $agent1A['cookieFile']);
    $a2Notifs = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $agent2A['cookieFile']);
    $vNotifs = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $viewerA['cookieFile']);

    $a1AssignItems = array_values(array_filter(
        $a1Notifs['json']['notifications'] ?? [],
        static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_assigned' && (int) ($n['conversation_id'] ?? 0) === $conv1
    ));
    $a2AssignLeak = array_filter($a2Notifs['json']['notifications'] ?? [], static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_assigned');
    $vAssignLeak = array_filter($vNotifs['json']['notifications'] ?? [], static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_assigned');

    s2eCheck(
        'Personal assignment notification delivered privately to Agent 1 with conversation link and hidden from Agent 2 & Viewer',
        $assignRes['code'] === 200
            && count($a1AssignItems) === 1
            && str_contains((string) ($a1AssignItems[0]['link'] ?? ''), "conversation_id={$conv1}")
            && !empty($a1AssignItems[0]['unread'])
            && count($a2AssignLeak) === 0
            && count($vAssignLeak) === 0
    );

    // Test 2: Repeated same-agent assignment produces ZERO duplicate notifications or audit rows
    $assignRepeat = s2eHttp("{$baseUrl}/api/conversations/assign/", 'POST', [
        'conversation_id' => $conv1,
        'user_id' => $agent1A['userId'],
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);
    $a1AfterRepeat = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $agent1A['cookieFile']);
    $a1AssignRepeatCount = count(array_filter(
        $a1AfterRepeat['json']['notifications'] ?? [],
        static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_assigned' && (int) ($n['conversation_id'] ?? 0) === $conv1
    ));
    $assignAuditCnt = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$conv1} AND action = 'conversation.assigned'")->fetchColumn();
    s2eCheck(
        'Repeated same-agent assignment creates zero duplicate notifications and zero duplicate audit logs',
        $assignRepeat['code'] === 200 && $a1AssignRepeatCount === 1 && $assignAuditCnt === 1
    );

    // Test 3–7: Unassigned human handover notification + recipient filtering + suspended exclusion + Bot Option B + cross-tenant isolation
    // Exhaust Manager A (cap=1), Owner A unavailable (set off), Agent1 (cap=1), Agent2 unavailable, Agent3Bot1Only (restricted to Bot A1, NOT Bot A2!)
    $pdo->prepare('UPDATE organization_members SET is_available = 0 WHERE organization_id = ? AND user_id = ?')->execute([$orgA, $ownerA['userId']]);
    // Give Manager A and Agent1 one active human chat on Bot A1 to hit cap=1, while keeping Manager A available=1 so Manager A still sees unassigned alerts if available!
    // Wait: make Manager A at capacity (1/1, is_available=1), Agent1 at capacity (1/1, is_available=1), Agent2 unavailable (0), Agent3 restricted to BotA1 (so excluded from BotA2), Suspended excluded!
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, status, assigned_user_id) VALUES (?, 'website', ?, 'human', ?)")
        ->execute([$botA1, "s2e_fill_mgr_{$suffix}", $managerA['userId']]);
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, status, assigned_user_id) VALUES (?, 'website', ?, 'human', ?)")
        ->execute([$botA1, "s2e_fill_a1_{$suffix}", $agent1A['userId']]);

    // Handover conv2 (on Bot A2!) with auto_assign=1 -> everyone assignable on Bot A2 is unavailable/at capacity -> Unassigned Human Queue!
    $hoRes = s2eHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2,
        'action' => 'handover',
        'auto_assign' => true,
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);

    // Repeat handover on already-unassigned human conv2 -> must NOT duplicate unassigned-handover notification
    $hoRepeat = s2eHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2,
        'action' => 'handover',
        'auto_assign' => true,
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);

    $unassignRow = $pdo->query("SELECT metadata FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$conv2} AND action = 'conversation.unassigned_human_queue' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $unassignCnt = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$conv2} AND action = 'conversation.unassigned_human_queue'")->fetchColumn();
    $recips = $unassignRow ? (json_decode((string) $unassignRow['metadata'], true)['recipient_user_ids'] ?? []) : [];

    $mgrNotifs = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $managerA['cookieFile']);
    $a2NotifsAfterHo = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $agent2A['cookieFile']);
    $vNotifsAfterHo = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $viewerA['cookieFile']);
    $bNotifsAfterHo = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $ownerB['cookieFile']);

    $mgrHasUnassigned = count(array_filter(
        $mgrNotifs['json']['notifications'] ?? [],
        static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_unassigned_handover' && (int) ($n['conversation_id'] ?? 0) === $conv2
    )) === 1;
    $a2HasUnassigned = count(array_filter($a2NotifsAfterHo['json']['notifications'] ?? [], static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_unassigned_handover')) > 0;
    $vHasUnassigned = count(array_filter($vNotifsAfterHo['json']['notifications'] ?? [], static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_unassigned_handover')) > 0;
    $bHasUnassigned = count(array_filter($bNotifsAfterHo['json']['notifications'] ?? [], static fn(array $n): bool => ($n['category'] ?? '') === 'conversation_unassigned_handover')) > 0;

    s2eCheck(
        'Unassigned human handover notifies eligible available Manager/Agent without duplicating and preserves status=human & assigned_user_id=NULL',
        $hoRes['code'] === 200 && !empty($hoRes['json']['unassigned_fallback'])
            && ($hoRes['json']['conversation']['status'] ?? '') === 'human'
            && $hoRes['json']['conversation']['assigned_user_id'] === null
            && $unassignCnt === 1
            && $mgrHasUnassigned
    );

    s2eCheck(
        'Recipient filtering excludes unavailable agent, suspended member, Bot-Option-B-restricted agent, Viewer, and Org B',
        in_array($managerA['userId'], $recips, true)
            && in_array($agent1A['userId'], $recips, true)
            && !in_array($agent2A['userId'], $recips, true)
            && !in_array($agent3Bot1Only['userId'], $recips, true)
            && !in_array($suspendedA['userId'], $recips, true)
            && !in_array($viewerA['userId'], $recips, true)
            && !$a2HasUnassigned && !$vHasUnassigned && !$bHasUnassigned,
        'recips=' . json_encode($recips)
    );

    // Verify Bot Option B live check even if agent3Bot1Only IS later restricted or checked directly
    $a3Feed = NotificationService::listForUser($pdo, $orgA, $agent3Bot1Only['userId'], 20, 0, false);
    $a3LeaksBotA2 = false;
    foreach ($a3Feed['notifications'] as $item) {
        if (($item['category'] ?? '') === 'conversation_unassigned_handover' && (int) ($item['conversation_id'] ?? 0) === $conv2) {
            $a3LeaksBotA2 = true;
        }
    }
    s2eCheck('Bot Assignment Option B strictly blocks restricted agent from receiving Bot A2 handover alerts', !$a3LeaksBotA2);

    // Test 8–12: Notification mark_read, mark_unread, mark_all_read, unread_count accuracy, IDOR & auth/CSRF checks
    $assignNotifId = (string) $a1AssignItems[0]['id'];
    $convUpdatedBefore = (string) $pdo->query("SELECT updated_at FROM conversations WHERE id = {$conv1}")->fetchColumn();
    $freshBeforeReadA1 = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $agent1A['cookieFile']);
    $initialUnreadA1 = (int) ($freshBeforeReadA1['json']['unread_count'] ?? 0);

    $markReadRes = s2eHttp("{$baseUrl}/api/notifications/", 'POST', [
        'action' => 'mark_read',
        'id' => $assignNotifId,
        '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);

    $convUpdatedAfter = (string) $pdo->query("SELECT updated_at FROM conversations WHERE id = {$conv1}")->fetchColumn();
    $afterSingleReadA1 = s2eHttp("{$baseUrl}/api/notifications/?limit=20", 'GET', null, $agent1A['cookieFile']);
    $singleItemAfterRead = null;
    foreach ($afterSingleReadA1['json']['notifications'] ?? [] as $it) {
        if ($it['id'] === $assignNotifId) {
            $singleItemAfterRead = $it;
            break;
        }
    }

    $markUnreadRes = s2eHttp("{$baseUrl}/api/notifications/", 'POST', [
        'action' => 'mark_unread',
        'id' => $assignNotifId,
        '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);

    $markAllRes = s2eHttp("{$baseUrl}/api/notifications/", 'POST', [
        'action' => 'mark_all_read',
        '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);

    $afterAllRead = s2eHttp("{$baseUrl}/api/notifications/?unread_only=1&limit=20", 'GET', null, $agent1A['cookieFile']);

    // Mark unread AFTER mark_all_read -> unread_count becomes 1 again!
    $markUnreadPostAll = s2eHttp("{$baseUrl}/api/notifications/", 'POST', [
        'action' => 'mark_unread',
        'id' => $assignNotifId,
        '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);

    $unauthNotif = s2eHttp("{$baseUrl}/api/notifications/", 'GET', null, null);
    $noCsrfNotif = s2eHttp("{$baseUrl}/api/notifications/", 'POST', ['action' => 'mark_all_read'], $agent1A['cookieFile']);
    $idorNotifA2 = s2eHttp("{$baseUrl}/api/notifications/", 'POST', [
        'action' => 'mark_read',
        'id' => $assignNotifId,
        '_csrf_token' => $agent2A['csrf'],
    ], $agent2A['cookieFile']);
    $idorNotifOrgB = s2eHttp("{$baseUrl}/api/notifications/", 'POST', [
        'action' => 'mark_read',
        'id' => $assignNotifId,
        '_csrf_token' => $ownerB['csrf'],
    ], $ownerB['cookieFile']);

    s2eCheck(
        'mark_read updates unread_count without mutating conversation updated_at',
        $markReadRes['code'] === 200
            && (int) ($markReadRes['json']['unread_count'] ?? -1) === max(0, $initialUnreadA1 - 1)
            && $singleItemAfterRead !== null && $singleItemAfterRead['unread'] === false
            && $convUpdatedAfter === $convUpdatedBefore,
        json_encode([
            'initUnread' => $initialUnreadA1,
            'markRead' => $markReadRes['json'],
            'single' => $singleItemAfterRead,
            'updBefore' => $convUpdatedBefore,
            'updAfter' => $convUpdatedAfter,
        ])
    );
    s2eCheck(
        'mark_unread, mark_all_read, and post-mark_all mark_unread work accurately',
        $markUnreadRes['code'] === 200 && (int) ($markUnreadRes['json']['unread_count'] ?? -1) === $initialUnreadA1
            && $markAllRes['code'] === 200 && (int) ($markAllRes['json']['unread_count'] ?? -1) === 0
            && count($afterAllRead['json']['notifications'] ?? []) === 0
            && $markUnreadPostAll['code'] === 200 && (int) ($markUnreadPostAll['json']['unread_count'] ?? -1) === 1,
        json_encode([
            'initUnread' => $initialUnreadA1,
            'markUnread' => $markUnreadRes['json'],
            'markAll' => $markAllRes['json'],
            'afterAll' => $afterAllRead['json'],
            'markUnreadPostAll' => $markUnreadPostAll['json'],
        ])
    );
    s2eCheck(
        'Notifications enforce auth (401), CSRF (403), and reject private/cross-tenant notification IDOR (404)',
        $unauthNotif['code'] === 401
            && $noCsrfNotif['code'] === 403
            && $idorNotifA2['code'] === 404
            && $idorNotifOrgB['code'] === 404
    );

    echo "\n[Part 2] Audit Enhancements, Return-to-AI Audit-Only, Sanitization & Visibility...\n";

    // Test 14–17: Supervisor override audit, availability/capacity audit, return-to-AI audit-only (zero notification)
    $pdo->prepare('UPDATE organization_members SET is_available = 1 WHERE organization_id = ? AND user_id = ?')->execute([$orgA, $ownerA['userId']]);
    // Override assignment of conv2 to agent1A (who is at 1/1 capacity!) by Owner A
    $overrideRes = s2eHttp("{$baseUrl}/api/conversations/assign/", 'POST', [
        'conversation_id' => $conv2,
        'user_id' => $agent1A['userId'],
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);

    // Availability + capacity change audit
    $availRes = s2eHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $agent2A['userId'],
        'is_available' => true,
        'max_active_chats' => 6,
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);

    // Return conv2 to AI -> must create conversation.return_to_ai audit AND zero return_to_ai notifications
    $retAiRes = s2eHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2,
        'action' => 'return_to_ai',
        '_csrf_token' => $ownerA['csrf'],
    ], $ownerA['cookieFile']);

    $overrideAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_id = {$conv2} AND action = 'conversation.capacity_override'")->fetchColumn();
    $availAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_id = {$agent2A['userId']} AND action = 'team.availability_updated'")->fetchColumn();
    $handoverAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_id = {$conv2} AND action = 'conversation.handover'")->fetchColumn();
    $retAiAudit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND resource_id = {$conv2} AND action = 'conversation.return_to_ai'")->fetchColumn();

    $ownerNotifsAfterRet = s2eHttp("{$baseUrl}/api/notifications/?limit=30", 'GET', null, $ownerA['cookieFile']);
    $retAiNotifs = array_filter(
        $ownerNotifsAfterRet['json']['notifications'] ?? [],
        static fn(array $n): bool => str_contains(strtolower((string) ($n['title'] ?? '') . ' ' . ($n['description'] ?? '')), 'return_to_ai')
            || str_contains(strtolower((string) ($n['description'] ?? '')), 'returned to ai')
    );

    s2eCheck(
        'Supervisor override, availability/capacity, handover, and return-to-AI audit events recorded without return-to-AI notifications',
        $overrideRes['code'] === 200 && !empty($overrideRes['json']['capacity_warning'])
            && $availRes['code'] === 200
            && $retAiRes['code'] === 200
            && $overrideAudit === 1
            && $availAudit === 1
            && $handoverAudit === 1
            && $retAiAudit === 1
            && count($retAiNotifs) === 0
    );

    // Test 18b: AutomationEngine assign_conversation + resolve/reopen/delete audit lifecycle
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo Auto Audit', 'open', 0)")
        ->execute([$botA1, "s2e_c3_{$suffix}"]);
    $conv3 = (int) $pdo->lastInsertId();
    $execAction = new ReflectionMethod(AutomationEngine::class, 'executeAction');
    $execAction->setAccessible(true);
    $autoAssignRes = $execAction->invoke(null, [
        'type' => 'assign_conversation',
        'config' => ['mode' => 'specific_user', 'user_id' => $agent2A['userId']],
    ], ['conversation_id' => $conv3], $orgA);
    $resConvo3 = s2eHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $conv3, 'action' => 'resolve', '_csrf_token' => $ownerA['csrf']], $ownerA['cookieFile']);
    $reopenConvo3 = s2eHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $conv3, 'action' => 'reopen', '_csrf_token' => $ownerA['csrf']], $ownerA['cookieFile']);
    $delConvo3 = s2eHttp("{$baseUrl}/api/conversations/delete.php", 'POST', ['conversation_id' => $conv3, '_csrf_token' => $ownerA['csrf']], $ownerA['cookieFile']);
    $autoActions = $pdo->query("SELECT action FROM audit_logs WHERE organization_id = {$orgA} AND resource_type = 'conversation' AND resource_id = {$conv3} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    s2eCheck(
        'Automation assign, resolve, reopen, and soft-delete write expected conversation audit sequence',
        ($autoAssignRes['status'] ?? '') === 'success'
            && $resConvo3['code'] === 200 && $reopenConvo3['code'] === 200 && $delConvo3['code'] === 200
            && $autoActions === ['conversation.assigned', 'conversation.resolved', 'conversation.reopened', 'conversation.deleted'],
        json_encode($autoActions)
    );

    // Test 18–21: Audit category filter, secret sanitization, cross-tenant isolation, role-based access
    SettingsService::logAudit($pdo, $orgA, $ownerA['userId'], 'conversation.test_sanitize', 'conversation', $conv1, [
        'access_token' => 'secret_token_should_redact',
        'safe_note' => 'ok',
    ]);
    $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, created_at) VALUES (?, ?, "admin_hidden_internal", "system", 1, NOW())')
        ->execute([$orgA, $ownerA['userId']]);

    $actOwner = s2eHttp("{$baseUrl}/api/settings/activity/index.php?category=conversations&limit=50", 'GET', null, $ownerA['cookieFile']);
    $actManager = s2eHttp("{$baseUrl}/api/settings/activity/index.php?category=conversations&limit=50", 'GET', null, $managerA['cookieFile']);
    $actAnalyst = s2eHttp("{$baseUrl}/api/settings/activity/index.php?limit=50", 'GET', null, $analystA['cookieFile']);
    $actAgent = s2eHttp("{$baseUrl}/api/settings/activity/index.php", 'GET', null, $agent1A['cookieFile']);
    $actViewer = s2eHttp("{$baseUrl}/api/settings/activity/index.php", 'GET', null, $viewerA['cookieFile']);
    $actOrgB = s2eHttp("{$baseUrl}/api/settings/activity/index.php?category=conversations&limit=50", 'GET', null, $ownerB['cookieFile']);

    $ownerRawAct = (string) ($actOwner['raw'] ?? '');
    $orgBHasOrgAAudit = array_filter($actOrgB['json']['logs'] ?? [], static fn(array $l): bool => (int) ($l['organization_id'] ?? 0) === $orgA);

    s2eCheck(
        'CustomerActivityLogService exposes conversations category, redacts sensitive keys, hides admin% events, and enforces org + permission isolation',
        $actOwner['code'] === 200 && count($actOwner['json']['logs'] ?? []) >= 4
            && !str_contains($ownerRawAct, 'secret_token_should_redact')
            && !str_contains($ownerRawAct, 'admin_hidden_internal')
            && $actManager['code'] === 200
            && $actAnalyst['code'] === 200
            && $actAgent['code'] === 403
            && $actViewer['code'] === 403
            && $actOrgB['code'] === 200 && count($orgBHasOrgAAudit) === 0
    );

    echo "\n[Part 3] Viewer RBAC Strict Read/Write Matrix & Frontend Contract...\n";

    // Test 22: Viewer authorized reads (AND messages GET does NOT mutate is_read=0 -> 1!)
    $vConvList = s2eHttp("{$baseUrl}/api/conversations/", 'GET', null, $viewerA['cookieFile']);
    $vMsgs = s2eHttp("{$baseUrl}/api/conversations/messages/?conversation_id={$conv1}", 'GET', null, $viewerA['cookieFile']);
    $conv1IsReadAfterViewer = (int) $pdo->query("SELECT is_read FROM conversations WHERE id = {$conv1}")->fetchColumn();
    $vTrans = s2eHttp("{$baseUrl}/api/conversations/translations.php?conversation_id={$conv1}", 'GET', null, $viewerA['cookieFile']);
    $vAgents = s2eHttp("{$baseUrl}/api/agents/", 'GET', null, $viewerA['cookieFile']);
    $vLeads = s2eHttp("{$baseUrl}/api/leads/", 'GET', null, $viewerA['cookieFile']);
    $vKnowledge = s2eHttp("{$baseUrl}/api/knowledge/?bot_id={$botA1}", 'GET', null, $viewerA['cookieFile']);
    $vAutomation = s2eHttp("{$baseUrl}/api/automation/overview.php", 'GET', null, $viewerA['cookieFile']);
    $vAnalytics = s2eHttp("{$baseUrl}/api/analytics/overview.php", 'GET', null, $viewerA['cookieFile']);
    $vChannels = s2eHttp("{$baseUrl}/api/channels/config.php", 'GET', null, $viewerA['cookieFile']);

    s2eCheck(
        'Viewer authorized read endpoints succeed (200) without mutating conversations.is_read',
        $vConvList['code'] === 200
            && $vMsgs['code'] === 200 && $conv1IsReadAfterViewer === 0
            && $vTrans['code'] === 200
            && $vAgents['code'] === 200
            && $vLeads['code'] === 200
            && $vKnowledge['code'] === 200
            && $vAutomation['code'] === 200
            && $vAnalytics['code'] === 200
            && $vChannels['code'] === 200,
        json_encode([
            'conv' => $vConvList['code'],
            'msgs' => $vMsgs['code'],
            'is_read' => $conv1IsReadAfterViewer,
            'trans' => $vTrans['code'],
            'agents' => $vAgents['code'],
            'leads' => $vLeads['code'],
            'knowledge' => $vKnowledge['code'],
            'automation' => $vAutomation['code'],
            'analytics' => $vAnalytics['code'],
            'channels' => $vChannels['code'],
        ])
    );

    // Test 23: Viewer unauthorized read endpoints rejected with 403
    $vTeamMembers = s2eHttp("{$baseUrl}/api/team/members.php", 'GET', null, $viewerA['cookieFile']);
    $vTeamRoles = s2eHttp("{$baseUrl}/api/team/roles.php", 'GET', null, $viewerA['cookieFile']);
    $vTeamAvailGet = s2eHttp("{$baseUrl}/api/team/availability.php", 'GET', null, $viewerA['cookieFile']);
    $vAssignees = s2eHttp("{$baseUrl}/api/conversations/assignees/", 'GET', null, $viewerA['cookieFile']);
    $vNotesGet = s2eHttp("{$baseUrl}/api/conversations/notes/?conversation_id={$conv1}", 'GET', null, $viewerA['cookieFile']);
    $vOrgSettings = s2eHttp("{$baseUrl}/api/settings/organization.php", 'GET', null, $viewerA['cookieFile']);
    $vBilling = s2eHttp("{$baseUrl}/api/billing/overview.php", 'GET', null, $viewerA['cookieFile']);
    $vSecOrg = s2eHttp("{$baseUrl}/api/settings/security/events.php?scope=organization", 'GET', null, $viewerA['cookieFile']);

    s2eCheck(
        'Viewer unauthorized read endpoints (team, assignees, notes, activity, org settings, billing, org security) rejected (403)',
        $vTeamMembers['code'] === 403
            && $vTeamRoles['code'] === 403
            && $vTeamAvailGet['code'] === 403
            && $vAssignees['code'] === 403
            && $vNotesGet['code'] === 403
            && $vOrgSettings['code'] === 403
            && $vBilling['code'] === 403
            && $vSecOrg['code'] === 403
    );

    // Test 24–29: Viewer write operations ALL rejected server-side with 403
    $vReply = s2eHttp("{$baseUrl}/api/conversations/reply.php", 'POST', ['conversation_id' => $conv1, 'message' => 'Viewer intrusion', '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vAssign = s2eHttp("{$baseUrl}/api/conversations/assign/", 'POST', ['conversation_id' => $conv1, 'user_id' => $agent1A['userId'], '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vStatus = s2eHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $conv1, 'action' => 'resolve', '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vDelete = s2eHttp("{$baseUrl}/api/conversations/delete.php", 'POST', ['conversation_id' => $conv1, '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vNotesPost = s2eHttp("{$baseUrl}/api/conversations/notes/", 'POST', ['conversation_id' => $conv1, 'content' => 'Note', '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vTeamAvailPost = s2eHttp("{$baseUrl}/api/team/availability.php", 'POST', ['user_id' => $viewerA['userId'], 'is_available' => false, '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vTeamCapPost = s2eHttp("{$baseUrl}/api/team/availability.php", 'POST', ['user_id' => $agent1A['userId'], 'max_active_chats' => 99, '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vTeamInvite = s2eHttp("{$baseUrl}/api/team/invite.php", 'POST', ['email' => 'x@y.com', 'role_id' => $roles['Agent'], '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vAssignBots = s2eHttp("{$baseUrl}/api/team/members/assign-bots.php", 'POST', ['user_id' => $agent1A['userId'], 'bot_ids' => [$botA1], '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);
    $vOrgSave = s2eHttp("{$baseUrl}/api/settings/organization/update.php", 'POST', ['name' => 'Hacked', '_csrf_token' => $viewerA['csrf']], $viewerA['cookieFile']);

    s2eCheck(
        'Viewer write endpoints (reply, assign, status, delete, notes, availability, capacity, invite, assign-bots, org update) strictly rejected (403)',
        $vReply['code'] === 403
            && $vAssign['code'] === 403
            && $vStatus['code'] === 403
            && $vDelete['code'] === 403
            && $vNotesPost['code'] === 403
            && $vTeamAvailPost['code'] === 403
            && $vTeamCapPost['code'] === 403
            && $vTeamInvite['code'] === 403
            && $vAssignBots['code'] === 403
            && $vOrgSave['code'] === 403
    );

    // Test 30: Cross-tenant conversation IDOR by Viewer + Frontend UI contracts
    $vCrossConvo = s2eHttp("{$baseUrl}/api/conversations/messages/?conversation_id={$convB}", 'GET', null, $viewerA['cookieFile']);
    $sidebarJs = (string) file_get_contents(__DIR__ . '/../public/dashboard/components/sidebar.js');
    $convJs = (string) file_get_contents(__DIR__ . '/../public/dashboard/conversations/js/conversations.js');
    s2eCheck(
        'Viewer cross-tenant conversation read rejected (404) & frontend notification race guards + Viewer UI hiding present',
        $vCrossConvo['code'] === 404
            && str_contains($sidebarJs, 'notifAbortController')
            && str_contains($sidebarJs, 'notifFetchSeq')
            && str_contains($sidebarJs, 'mark_unread')
            && str_contains($convJs, 'canManageConversationsFlag')
    );

} finally {
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($orgIds as $oid) {
        foreach ([
            'DELETE FROM user_notification_reads WHERE organization_id = ?',
            'DELETE FROM organization_member_bot_assignments WHERE organization_id = ?',
            'DELETE FROM conversation_notes WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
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
echo "STAGE 5.2-E VERIFICATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
