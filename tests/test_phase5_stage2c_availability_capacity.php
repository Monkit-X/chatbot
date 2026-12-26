<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.2-C Verification Suite
 * Availability Controls, Active Chat Capacity, Supervisor Override & Unassigned Human Queue Fallback
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\TeamService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function s2cCheck(string $name, bool $cond, string $detail = ''): void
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
function s2cHttp(string $url, string $method = 'GET', ?array $body = null, ?string $cookieFile = null): array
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

/**
 * Launch parallel PHP CLI workers to test concurrent capacity enforcement.
 *
 * @param array<int, string> $phpScripts
 * @return array<int, array{exit:int, stdout:string, stderr:string}>
 */
function s2cRunParallelPhp(array $phpScripts): array
{
    $procs = [];
    $pipesList = [];
    $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
    foreach ($phpScripts as $idx => $code) {
        $fullCode = 'require ' . var_export($autoload, true) . '; ' . $code;
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php', '-r', $fullCode], $spec, $pipes, dirname(__DIR__));
        if (is_resource($proc)) {
            fclose($pipes[0]);
            $procs[$idx] = $proc;
            $pipesList[$idx] = $pipes;
        }
    }

    $results = [];
    foreach ($procs as $idx => $proc) {
        $stdout = (string) stream_get_contents($pipesList[$idx][1]);
        $stderr = (string) stream_get_contents($pipesList[$idx][2]);
        fclose($pipesList[$idx][1]);
        fclose($pipesList[$idx][2]);
        $exit = proc_close($proc);
        $results[$idx] = ['exit' => $exit, 'stdout' => trim($stdout), 'stderr' => trim($stderr)];
    }
    return $results;
}

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];

try {
    echo "================================================================\n";
    echo "PHASE 5 — STAGE 5.2-C AVAILABILITY, CAPACITY & TEAM CONTROLS\n";
    echo "================================================================\n\n";

    $entPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn() ?: 4);
    $roleIds = [];
    foreach (['Owner', 'Admin', 'Manager', 'Agent', 'Viewer'] as $rn) {
        $roleIds[$rn] = (int) $pdo->query("SELECT id FROM roles WHERE name = '{$rn}' LIMIT 1")->fetchColumn();
    }

    $createOrgWithOwner = function (string $lbl) use ($pdo, $entPlanId, $roleIds, $baseUrl, $suffix, &$orgIds, &$userIds, &$cookieFiles): array {
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage5.2C Org {$lbl} {$suffix}", "p5s2c-org-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $email = "p5s2c_owner_{$lbl}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(8)) . '!S2c';
        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["S2C Owner {$lbl}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, max_active_chats, languages) VALUES (?, ?, ?, 'active', 1, 10, ?)")
            ->execute([$oid, $uid, $roleIds['Owner'], json_encode(['en'])]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))"
        )->execute([$oid, $entPlanId]);

        $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'en', 'Hi')")
            ->execute([$oid, $uid, "S2C Bot {$lbl} {$suffix}", "p5s2c-bot-{$lbl}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $cf = tempnam(sys_get_temp_dir(), 's2c_ck_');
        $cookieFiles[] = $cf;
        s2cHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], $cf);
        $sess = s2cHttp("{$baseUrl}/api/auth/session.php", 'GET', null, $cf);

        return [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bid,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    };

    $orgAInfo = $createOrgWithOwner('A');
    $orgBInfo = $createOrgWithOwner('B');
    $orgA = $orgAInfo['orgId'];
    $ownerA = $orgAInfo['userId'];
    $botA = $orgAInfo['botId'];
    $ckOwnerA = $orgAInfo['cookieFile'];
    $csrfOwnerA = $orgAInfo['csrf'];

    $orgB = $orgBInfo['orgId'];
    $ownerB = $orgBInfo['userId'];
    $botB = $orgBInfo['botId'];

    $createLoggedMember = function (int $orgId, string $tag, int $roleId, array $langs = ['en'], int $avail = 1, int $maxCap = 10) use ($pdo, $baseUrl, $suffix, &$userIds, &$cookieFiles): array {
        $email = "p5s2c_{$tag}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(8)) . '!S2c';
        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["S2C {$tag}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, max_active_chats, languages) VALUES (?, ?, ?, 'active', ?, ?, ?)")
            ->execute([$orgId, $uid, $roleId, $avail, $maxCap, json_encode($langs)]);

        $cf = tempnam(sys_get_temp_dir(), 's2c_ck_');
        $cookieFiles[] = $cf;
        s2cHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], $cf);
        $sess = s2cHttp("{$baseUrl}/api/auth/session.php", 'GET', null, $cf);

        return ['userId' => $uid, 'cookieFile' => $cf, 'csrf' => (string) ($sess['json']['csrf_token'] ?? '')];
    };

    $adminA = $createLoggedMember($orgA, 'adminA', $roleIds['Admin'], ['en']);
    $mgrA = $createLoggedMember($orgA, 'mgrA', $roleIds['Manager'], ['en']);
    $agent1A = $createLoggedMember($orgA, 'agent1A', $roleIds['Agent'], ['es', 'en'], 1, 2);
    $agent2A = $createLoggedMember($orgA, 'agent2A', $roleIds['Agent'], ['en'], 1, 2);
    $viewerA = $createLoggedMember($orgA, 'viewerA', $roleIds['Viewer'], ['en']);

    $execAction = new ReflectionMethod(AutomationEngine::class, 'executeAction');
    $execAction->setAccessible(true);

    // =========================================================================
    // [1/4] AVAILABILITY CONTROLS & RBAC BOUNDARIES
    // =========================================================================
    echo "[1/4] Availability Controls & RBAC Boundaries...\n";

    // 1. Agent self-availability toggle (GET sees self only; POST toggles own; cannot change max_active_chats)
    $agGet = s2cHttp("{$baseUrl}/api/team/availability.php", 'GET', null, $agent1A['cookieFile']);
    $agToggleOff = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'is_available' => false, '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);
    $agToggleOn = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'is_available' => true, '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);
    $agCapBlocked = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'max_active_chats' => 5, '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);
    s2cCheck(
        'Agent can read/toggle own availability (200) without accessing team directory or capacity settings (403)',
        $agGet['code'] === 200
            && count($agGet['json']['members'] ?? []) === 1
            && (int) ($agGet['json']['members'][0]['id'] ?? 0) === $agent1A['userId']
            && $agToggleOff['code'] === 200 && ($agToggleOff['json']['is_available'] ?? true) === false
            && $agToggleOn['code'] === 200 && ($agToggleOn['json']['is_available'] ?? false) === true
            && $agCapBlocked['code'] === 403,
        "get={$agGet['code']} off={$agToggleOff['code']} on={$agToggleOn['code']} cap={$agCapBlocked['code']}"
    );

    // 2. Manager self-availability toggle allowed; other member availability & capacity rejected (403)
    $mgrSelf = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'is_available' => false, '_csrf_token' => $mgrA['csrf'],
    ], $mgrA['cookieFile']);
    $mgrOther = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $agent1A['userId'], 'is_available' => false, '_csrf_token' => $mgrA['csrf'],
    ], $mgrA['cookieFile']);
    $mgrCap = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $mgrA['userId'], 'max_active_chats' => 25, '_csrf_token' => $mgrA['csrf'],
    ], $mgrA['cookieFile']);
    s2cCheck(
        'Manager can toggle own availability (200) but cannot manage others or max_active_chats (403)',
        $mgrSelf['code'] === 200 && ($mgrSelf['json']['is_available'] ?? true) === false
            && $mgrOther['code'] === 403 && $mgrCap['code'] === 403,
        "self={$mgrSelf['code']} other={$mgrOther['code']} cap={$mgrCap['code']}"
    );

    // 3. Owner/Admin can manage other team members' availability & max_active_chats
    $admSetOther = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $agent2A['userId'], 'is_available' => false, 'max_active_chats' => 3, '_csrf_token' => $adminA['csrf'],
    ], $adminA['cookieFile']);
    $ownRestoreOther = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $agent2A['userId'], 'is_available' => true, 'max_active_chats' => 2, '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);
    $auditCnt = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND action = 'team.availability_updated'")->fetchColumn();
    s2cCheck(
        'Admin and Owner can update other members availability and max_active_chats with audit trail',
        $admSetOther['code'] === 200 && ($admSetOther['json']['is_available'] ?? true) === false && (int) ($admSetOther['json']['max_active_chats'] ?? 0) === 3
            && $ownRestoreOther['code'] === 200 && ($ownRestoreOther['json']['is_available'] ?? false) === true && (int) ($ownRestoreOther['json']['max_active_chats'] ?? 0) === 2
            && $auditCnt >= 2
    );

    // 4. Unauthorized cross-member (Agent -> Admin), Viewer, and missing CSRF rejected (403)
    $agOther = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $agent2A['userId'], 'is_available' => false, '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);
    $vwGet = s2cHttp("{$baseUrl}/api/team/availability.php", 'GET', null, $viewerA['cookieFile']);
    $vwPost = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'is_available' => false, '_csrf_token' => $viewerA['csrf'],
    ], $viewerA['cookieFile']);
    $noCsrf = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', ['is_available' => false], $ckOwnerA);
    s2cCheck(
        'Unauthorized cross-member change, Viewer read/write, and missing CSRF rejected with 403',
        $agOther['code'] === 403 && $vwGet['code'] === 403 && $vwPost['code'] === 403 && $noCsrf['code'] === 403
    );

    // 5. Cross-tenant access prevention
    $xtAvail = s2cHttp("{$baseUrl}/api/team/availability.php", 'POST', [
        'user_id' => $ownerB, 'is_available' => false, 'max_active_chats' => 1, '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);
    $orgBRow = $pdo->query("SELECT is_available, max_active_chats FROM organization_members WHERE organization_id = {$orgB} AND user_id = {$ownerB}")->fetch(PDO::FETCH_ASSOC);
    s2cCheck(
        'Cross-tenant availability/capacity update rejected (404) with Tenant B data unchanged',
        $xtAvail['code'] === 404 && (int) ($orgBRow['is_available'] ?? 0) === 1 && (int) ($orgBRow['max_active_chats'] ?? 0) === 10
    );

    // Set OwnerA, AdminA, MgrA unavailable so only agent1A & agent2A (pool) participate in automation capacity checks
    $pdo->prepare("UPDATE organization_members SET is_available = 0 WHERE organization_id = ? AND user_id IN (?, ?, ?)")
        ->execute([$orgA, $ownerA, $adminA['userId'], $mgrA['userId']]);

    // =========================================================================
    // [2/4] CAPACITY COUNTING, SKIP LOGIC & CONCURRENT ENFORCEMENT
    // =========================================================================
    echo "[2/4] Capacity Counting, Skipping & Concurrent Enforcement...\n";

    $mkConv = function (string $name, string $status = 'open', ?int $assignee = null, ?string $deletedAtSql = null) use ($pdo, $botA, $suffix): int {
        $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, assigned_user_id, is_read, deleted_at) VALUES (?, 'website', ?, ?, ?, ?, 1, " . ($deletedAtSql ?? 'NULL') . ")")
            ->execute([$botA, "s2c-{$name}-{$suffix}", $name, $status, $assignee]);
        return (int) $pdo->lastInsertId();
    };

    // 6. Capacity counting strictly uses status = 'human' AND deleted_at IS NULL
    // Give agent1A (max_active_chats=2): 3 open, 2 resolved, 2 deleted human, and only 1 active non-deleted human!
    $mkConv('a1_open_1', 'open', $agent1A['userId']);
    $mkConv('a1_open_2', 'open', $agent1A['userId']);
    $mkConv('a1_res_1', 'resolved', $agent1A['userId']);
    $mkConv('a1_del_hum_1', 'human', $agent1A['userId'], 'UTC_TIMESTAMP()');
    $humA1_slot1 = $mkConv('a1_hum_live_1', 'human', $agent1A['userId']);
    $countedActive = TeamService::countActiveHumanChats($pdo, $orgA, $agent1A['userId']);
    $resolvedCapTest = AutomationEngine::resolveAssignee(
        ['mode' => 'specific_user', 'user_id' => $agent1A['userId']],
        $orgA,
        "s2c_capcnt_{$suffix}",
        ['bot_id' => $botA]
    );
    s2cCheck(
        'Capacity counting ignores open, resolved, and soft-deleted human chats (counts only active status=human)',
        $countedActive === 1 && $resolvedCapTest === $agent1A['userId'],
        "active={$countedActive} resolved={$resolvedCapTest}"
    );

    // 7. Automated assignment skips unavailable agents (make agent1A unavailable -> specific_user=null, round_robin picks agent2A)
    $pdo->prepare("UPDATE organization_members SET is_available = 0 WHERE organization_id = ? AND user_id = ?")
        ->execute([$orgA, $agent1A['userId']]);
    $skipUnavailSpec = AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $agent1A['userId']], $orgA, "s2c_ua1_{$suffix}", ['bot_id' => $botA]);
    $skipUnavailLang = AutomationEngine::resolveAssignee(['mode' => 'language_match', 'fallback_user_id' => $agent1A['userId']], $orgA, "s2c_ua2_{$suffix}", ['bot_id' => $botA, 'language' => 'es']);
    $skipUnavailRr = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$agent1A['userId'], $agent2A['userId']]], $orgA, "s2c_ua3_{$suffix}", ['bot_id' => $botA]);
    s2cCheck(
        'Automated assignment skips unavailable agents across specific_user, language_match fallback, and round_robin',
        $skipUnavailSpec === null && $skipUnavailLang === $agent2A['userId'] && $skipUnavailRr === $agent2A['userId']
    );

    // Re-enable agent1A, fill agent1A's 2nd slot -> now agent1A is 2/2 (FULL), agent2A is 0/2
    $pdo->prepare("UPDATE organization_members SET is_available = 1 WHERE organization_id = ? AND user_id = ?")
        ->execute([$orgA, $agent1A['userId']]);
    $humA1_slot2 = $mkConv('a1_hum_live_2', 'human', $agent1A['userId']);

    // 8. Automated assignment skips full agent1A and selects under-capacity agent2A
    $skipFullSpec = AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $agent1A['userId']], $orgA, "s2c_fl1_{$suffix}", ['bot_id' => $botA]);
    $skipFullLang = AutomationEngine::resolveAssignee(['mode' => 'language_match', 'fallback_user_id' => $agent1A['userId']], $orgA, "s2c_fl2_{$suffix}", ['bot_id' => $botA, 'language' => 'es']);
    $skipFullRr = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$agent1A['userId'], $agent2A['userId']]], $orgA, "s2c_fl3_{$suffix}", ['bot_id' => $botA]);
    s2cCheck(
        'Automated assignment skips full agents (2/2) and routes to available under-capacity agent2A',
        $skipFullSpec === null && $skipFullLang === $agent2A['userId'] && $skipFullRr === $agent2A['userId']
    );

    // 9. Concurrent capacity enforcement: agent2A currently has 0/2 (agent1A is full 2/2; all others unavailable).
    // Launch 4 simultaneous workers doing change_conversation_status='human' + auto_assign on 4 open chats:
    // Strictly 2 MUST go to agent2A and 2 MUST fall back to unassigned human queue (status='human', assigned_user_id=NULL)!
    $concConvs = [];
    for ($i = 0; $i < 4; $i++) {
        $concConvs[] = $mkConv("conc_cap_{$i}", 'open', null);
    }
    $concScripts = [];
    foreach ($concConvs as $cid) {
        $concScripts[] = sprintf(
            '$m = new ReflectionMethod(\App\Services\AutomationEngine::class, "executeAction"); $m->setAccessible(true); $r = $m->invoke(null, ["type" => "change_conversation_status", "config" => ["status" => "human", "auto_assign" => true, "mode" => "round_robin"]], ["conversation_id" => %d], %d); echo json_encode($r);',
            $cid, $orgA
        );
    }
    $concResults = s2cRunParallelPhp($concScripts);
    $allExitOk = count(array_filter($concResults, static fn($r) => $r['exit'] !== 0)) === 0;
    $a2ActiveAfter = TeamService::countActiveHumanChats($pdo, $orgA, $agent2A['userId']);
    $inIds = implode(',', $concConvs);
    $unassignedConcCnt = (int) $pdo->query("SELECT COUNT(*) FROM conversations WHERE id IN ({$inIds}) AND status = 'human' AND assigned_user_id IS NULL")->fetchColumn();
    $assignedToA2Cnt = (int) $pdo->query("SELECT COUNT(*) FROM conversations WHERE id IN ({$inIds}) AND status = 'human' AND assigned_user_id = {$agent2A['userId']}")->fetchColumn();
    s2cCheck(
        'Concurrent 4-worker capacity race strictly assigns 2 to agent2A (max=2) and places 2 in unassigned human queue',
        $allExitOk && $a2ActiveAfter === 2 && $assignedToA2Cnt === 2 && $unassignedConcCnt === 2,
        "a2Active={$a2ActiveAfter} assignedA2={$assignedToA2Cnt} fallback={$unassignedConcCnt} out=" . json_encode($concResults)
    );

    // =========================================================================
    // [3/4] MANUAL SUPERVISOR OVERRIDE & UNASSIGNED HUMAN QUEUE FALLBACK
    // =========================================================================
    echo "[3/4] Manual Supervisor Override & Unassigned Queue Fallback...\n";

    // Now BOTH agent1A (2/2) and agent2A (2/2) are FULL, and Owner/Admin/Manager are unavailable.
    // 10. Non-supervisor Agent rejected with 409 CAPACITY_EXCEEDED; Supervisor (Manager & Owner) succeeds with clear warning + audit_logs
    $convOverrideTest = $mkConv('override_target', 'open', null);
    $agentAssignFull = s2cHttp("{$baseUrl}/api/conversations/assign/", 'POST', [
        'conversation_id' => $convOverrideTest, 'user_id' => $agent1A['userId'], '_csrf_token' => $agent1A['csrf'],
    ], $agent1A['cookieFile']);
    $mgrOverrideAssign = s2cHttp("{$baseUrl}/api/conversations/assign/", 'POST', [
        'conversation_id' => $convOverrideTest, 'user_id' => $agent1A['userId'], '_csrf_token' => $mgrA['csrf'],
    ], $mgrA['cookieFile']);
    $ownerOverrideHandover = s2cHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $convOverrideTest, 'action' => 'handover', 'assigned_user_id' => $agent1A['userId'], '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);
    $overrideAuditCnt = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE organization_id = {$orgA} AND action = 'conversation.capacity_override' AND resource_id = {$convOverrideTest}")->fetchColumn();
    s2cCheck(
        'Agent cannot bypass capacity (409) while Supervisor override succeeds (200) with explicit capacity_warning + audit_logs',
        $agentAssignFull['code'] === 409 && ($agentAssignFull['json']['code'] ?? '') === 'CAPACITY_EXCEEDED'
            && $mgrOverrideAssign['code'] === 200 && !empty($mgrOverrideAssign['json']['capacity_warning']['override_used'])
            && !empty($mgrOverrideAssign['json']['warning'])
            && $ownerOverrideHandover['code'] === 200 && !empty($ownerOverrideHandover['json']['capacity_warning']['override_used'])
            && $overrideAuditCnt >= 2,
        "agent={$agentAssignFull['code']} mgr={$mgrOverrideAssign['code']} own={$ownerOverrideHandover['code']} audits={$overrideAuditCnt}"
    );

    // 11. Unassigned Human Queue Fallback via HTTP status/index.php handover (auto_assign: true) when all agents are full
    $convFallbackHttp = $mkConv('http_fallback_chat', 'open', null);
    $fbHttpRes = s2cHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $convFallbackHttp, 'action' => 'handover', 'auto_assign' => true, '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);
    $fbRow = $pdo->query("SELECT status, assigned_user_id FROM conversations WHERE id = {$convFallbackHttp}")->fetch(PDO::FETCH_ASSOC);
    $listHuman = s2cHttp("{$baseUrl}/api/conversations/?tab=human", 'GET', null, $ckOwnerA);
    $listUnassigned = s2cHttp("{$baseUrl}/api/conversations/?tab=unassigned", 'GET', null, $ckOwnerA);
    $humanIds = array_map(static fn($c) => (int) $c['id'], $listHuman['json']['conversations'] ?? []);
    $unassignedIds = array_map(static fn($c) => (int) $c['id'], $listUnassigned['json']['conversations'] ?? []);
    s2cCheck(
        'Unassigned human queue fallback keeps status=human, assigned_user_id=NULL, and remains visible in Human & Unassigned queues',
        $fbHttpRes['code'] === 200
            && !empty($fbHttpRes['json']['unassigned_fallback'])
            && ($fbRow['status'] ?? '') === 'human'
            && $fbRow['assigned_user_id'] === null
            && in_array($convFallbackHttp, $humanIds, true)
            && in_array($convFallbackHttp, $unassignedIds, true)
    );

    // 12. Later assignment after an agent gains capacity (resolve one active human chat of agent2A -> 1/2) succeeds cleanly
    $a2LiveCid = (int) $pdo->query("SELECT id FROM conversations WHERE id IN ({$inIds}) AND status = 'human' AND assigned_user_id = {$agent2A['userId']} LIMIT 1")->fetchColumn();
    if ($a2LiveCid > 0) {
        s2cHttp("{$baseUrl}/api/conversations/status/", 'POST', [
            'conversation_id' => $a2LiveCid, 'action' => 'resolve', '_csrf_token' => $csrfOwnerA,
        ], $ckOwnerA);
    }
    $laterHandoverAuto = s2cHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $convFallbackHttp, 'action' => 'handover', 'auto_assign' => true, '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);
    $fbRowLater = $pdo->query("SELECT status, assigned_user_id FROM conversations WHERE id = {$convFallbackHttp}")->fetch(PDO::FETCH_ASSOC);
    // And verify Stage 5.2-B assign_conversation STILL protects remaining unassigned human chat from background auto-overwrite
    $stillUnassignedHumanCid = (int) $pdo->query("SELECT id FROM conversations WHERE id IN ({$inIds}) AND status = 'human' AND assigned_user_id IS NULL LIMIT 1")->fetchColumn();
    $stage52bGuardPreserved = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $agent2A['userId']]], ['conversation_id' => $stillUnassignedHumanCid], $orgA);
    s2cCheck(
        'Later assignment succeeds once capacity frees up while preserving Stage 5.2-B assign_conversation human-mode protection',
        $laterHandoverAuto['code'] === 200
            && empty($laterHandoverAuto['json']['unassigned_fallback'])
            && ($fbRowLater['status'] ?? '') === 'human'
            && (int) ($fbRowLater['assigned_user_id'] ?? 0) === $agent2A['userId']
            && ($stage52bGuardPreserved['status'] ?? '') === 'skipped'
    );

    // =========================================================================
    // [4/4] STAGE 5.2-B COMPATIBILITY WITH BOT POLICY + AVAILABILITY + CAPACITY
    // =========================================================================
    echo "[4/4] Stage 5.2-A & 5.2-B Compatibility...\n";

    // Resolve agent2A's remaining chat so agent2A has capacity (1/2 -> < 2), create Bot A2, restrict agent2A ONLY to Bot A1
    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'en', 'Hi')")
        ->execute([$orgA, $ownerA, "S2C Bot A2 {$suffix}", "p5s2c-bot-a2-{$suffix}"]);
    $botA2 = (int) $pdo->lastInsertId();
    TeamService::assignBotsToMember($pdo, $orgA, $ownerA, $roleIds['Owner'], $agent2A['userId'], [$botA], false);

    // Free agent1A to 1/2 as well (bot 0-rows = org-wide access to Bot A2)
    s2cHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $humA1_slot2, 'action' => 'resolve', '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);
    // Note override_target was also set to human+agent1A, resolve it so agent1A drops below 2
    s2cHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $convOverrideTest, 'action' => 'resolve', '_csrf_token' => $csrfOwnerA,
    ], $ckOwnerA);

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status) VALUES (?, 'website', ?, 'BotA2 Compat', 'open')")
        ->execute([$botA2, 's2c-b2-' . $suffix]);
    $convBotA2 = (int) $pdo->lastInsertId();
    $compatAssign = $execAction->invoke(null, [
        'type' => 'assign_conversation',
        'config' => ['mode' => 'round_robin', 'user_ids' => [$agent1A['userId'], $agent2A['userId']]]
    ], ['conversation_id' => $convBotA2], $orgA);

    s2cCheck(
        'Bot Assignment Option B + Capacity + Availability integrate cleanly (agent2A blocked on Bot A2, agent1A selected)',
        ($compatAssign['status'] ?? '') === 'success' && (int) ($compatAssign['assigned_user_id'] ?? 0) === $agent1A['userId'],
        json_encode($compatAssign)
    );

    // Verify /api/conversations/assignees/ returns live availability & capacity fields
    $assigneesRes = s2cHttp("{$baseUrl}/api/conversations/assignees/", 'GET', null, $ckOwnerA);
    $a2Row = null;
    foreach ($assigneesRes['json']['members'] ?? [] as $m) {
        if ((int) ($m['id'] ?? 0) === $agent2A['userId']) {
            $a2Row = $m;
            break;
        }
    }
    s2cCheck(
        'Assignees endpoint exposes live is_available, max_active_chats, and active_human_chats fields',
        $assigneesRes['code'] === 200 && is_array($a2Row)
            && array_key_exists('is_available', $a2Row)
            && (int) ($a2Row['max_active_chats'] ?? -1) === 2
            && array_key_exists('active_human_chats', $a2Row)
    );

} finally {
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($orgIds as $oid) {
        foreach ([
            'DELETE FROM automation_state WHERE organization_id = ?',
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
echo "STAGE 5.2-C VERIFICATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
