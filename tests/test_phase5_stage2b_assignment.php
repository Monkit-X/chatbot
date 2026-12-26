<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.2-B Verification Suite
 * Atomic Round-Robin Assignment, Manual/Human Assignment Protection & Bot Assignment Policy (Option B)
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

function s2bCheck(string $name, bool $cond, string $detail = ''): void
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
function s2bHttp(string $url, string $method = 'GET', ?array $body = null, ?string $cookieFile = null): array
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
 * Launch parallel PHP CLI workers to test genuine MySQL InnoDB transaction & row-lock concurrency.
 *
 * @param array<int, string> $phpScripts
 * @return array<int, array{exit:int, stdout:string, stderr:string}>
 */
function s2bRunParallelPhp(array $phpScripts): array
{
    $procs = [];
    $pipesList = [];
    $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
    foreach ($phpScripts as $idx => $code) {
        $fullCode = "require " . var_export($autoload, true) . "; " . $code;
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
    echo "PHASE 5 — STAGE 5.2-B ROUND-ROBIN & BOT POLICY SUITE\n";
    echo "================================================================\n\n";

    $entPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn() ?: 4);
    $ownerRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE name = 'Owner' LIMIT 1")->fetchColumn() ?: 1);
    $agentRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE name = 'Agent' LIMIT 1")->fetchColumn() ?: 4);

    // Setup Org A & Org B
    $orgs = [];
    foreach (['A', 'B'] as $lbl) {
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage5.2B Org {$lbl} {$suffix}", "p5s2b-org-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $email = "p5s2b_owner_{$lbl}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(8)) . '!S2b';
        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["S2B Owner {$lbl}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, languages) VALUES (?, ?, ?, 'active', 1, ?)")
            ->execute([$oid, $uid, $ownerRoleId, json_encode(['en', 'es'])]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))"
        )->execute([$oid, $entPlanId]);

        $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'en', 'Hi')")
            ->execute([$oid, $uid, "S2B Bot {$lbl}1 {$suffix}", "p5s2b-bot-{$lbl}1-{$suffix}"]);
        $bot1 = (int) $pdo->lastInsertId();

        $cf = tempnam(sys_get_temp_dir(), 's2b_ck_');
        $cookieFiles[] = $cf;
        s2bHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], $cf);
        $sess = s2bHttp("{$baseUrl}/api/auth/session.php", 'GET', null, $cf);

        $orgs[$lbl] = [
            'orgId' => $oid,
            'ownerId' => $uid,
            'bot1' => $bot1,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    }

    $orgA = $orgs['A']['orgId'];
    $user1 = $orgs['A']['ownerId'];
    $botA1 = $orgs['A']['bot1'];
    $ckA = $orgs['A']['cookieFile'];
    $csrfA = $orgs['A']['csrf'];

    $orgB = $orgs['B']['orgId'];
    $userB = $orgs['B']['ownerId'];
    $botB1 = $orgs['B']['bot1'];

    // Second bot in Org A
    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'en', 'Hi')")
        ->execute([$orgA, $user1, "S2B Bot A2 {$suffix}", "p5s2b-bot-a2-{$suffix}"]);
    $botA2 = (int) $pdo->lastInsertId();

    // Additional Org A members: user2 (active, en/es), user3 (active, fr), suspended member, deleted user
    $createMember = function (string $tag, string $userStatus, string $memberStatus, ?string $deletedAtSql, int $avail, array $langs) use ($pdo, $orgA, $agentRoleId, $suffix, &$userIds): int {
        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at, deleted_at) VALUES (?, ?, ?, ?, NOW(), " . ($deletedAtSql ?? 'NULL') . ")")
            ->execute(["S2B {$tag}", "p5s2b_{$tag}_{$suffix}@local.test", password_hash('S2bTest!123', PASSWORD_BCRYPT), $userStatus]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;
        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, languages) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$orgA, $uid, $agentRoleId, $memberStatus, $avail, json_encode($langs)]);
        return $uid;
    };

    $user2 = $createMember('u2', 'active', 'active', null, 1, ['en', 'es']);
    $user3 = $createMember('u3', 'active', 'active', null, 1, ['fr']);
    $userSuspended = $createMember('susp', 'active', 'suspended', null, 1, ['en', 'es', 'fr']);
    $userDeleted = $createMember('del', 'active', 'active', 'UTC_TIMESTAMP()', 1, ['en', 'es', 'fr']);

    $execAction = new ReflectionMethod(AutomationEngine::class, 'executeAction');
    $execAction->setAccessible(true);

    // =========================================================================
    // [1/3] ATOMIC ROUND-ROBIN & ELIGIBILITY
    // =========================================================================
    echo "[1/3] Atomic Round-Robin, Eligibility & Concurrency...\n";

    // 1. Empty / invalid eligible list handled safely
    $emptyRes = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [0, -5]], $orgA, "s2b_empty_{$suffix}", []);
    $unavailRes = AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => 0], $orgA, "s2b_empty_{$suffix}", []);
    s2bCheck('Empty or invalid eligible-member lists return null safely', $emptyRes === null && $unavailRes === null);

    // 2. Sequential round-robin picks deterministic sorted cycle & advances automation_state
    $seqKey = "s2b_seq_{$suffix}";
    $pool = [$user3, $user1, $user2]; // intentionally unsorted input
    $seqConfig = ['mode' => 'round_robin', 'user_ids' => $pool];
    $r1 = AutomationEngine::resolveAssignee($seqConfig, $orgA, $seqKey, []);
    $r2 = AutomationEngine::resolveAssignee($seqConfig, $orgA, $seqKey, []);
    $r3 = AutomationEngine::resolveAssignee($seqConfig, $orgA, $seqKey, []);
    $r4 = AutomationEngine::resolveAssignee($seqConfig, $orgA, $seqKey, []);
    $expected = [$user1, $user2, $user3];
    sort($expected);
    s2bCheck(
        'Sequential round-robin cycles deterministically in sorted ID order and wraps cleanly',
        [$r1, $r2, $r3, $r4] === [$expected[0], $expected[1], $expected[2], $expected[0]],
        'got=' . json_encode([$r1, $r2, $r3, $r4]) . ' expected=' . json_encode([$expected[0], $expected[1], $expected[2], $expected[0]])
    );

    // 3. Inactive & deleted members strictly excluded across all modes
    $rrWithBad = [];
    for ($i = 0; $i < 4; $i++) {
        $rrWithBad[] = AutomationEngine::resolveAssignee(
            ['mode' => 'round_robin', 'user_ids' => [$user1, $userSuspended, $userDeleted, $userB]],
            $orgA,
            "s2b_filter_{$suffix}",
            []
        );
    }
    $langSkipBad = AutomationEngine::resolveAssignee(
        ['mode' => 'language_match', 'fallback_user_id' => $userDeleted],
        $orgA,
        "s2b_lang_bad_{$suffix}",
        ['language' => 'de']
    );
    $specSusp = AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $userSuspended], $orgA, "s2b_sp_{$suffix}", []);
    $specDel = AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $userDeleted], $orgA, "s2b_sp_{$suffix}", []);
    s2bCheck(
        'Inactive, suspended, deleted, and cross-org members excluded across specific_user, language_match, fallback, and round_robin',
        array_values(array_unique($rrWithBad)) === [$user1]
            && !in_array($langSkipBad, [$userSuspended, $userDeleted, $userB], true)
            && $specSusp === null && $specDel === null,
        'rr=' . json_encode($rrWithBad) . ' lang=' . var_export($langSkipBad, true)
    );

    // 4. Org isolation for automation_state (Org A and Org B share stateKey without interfering)
    $sharedKey = "s2b_iso_{$suffix}";
    $isoA = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$user1, $user2]], $orgA, $sharedKey, []);
    $isoB = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$userB]], $orgB, $sharedKey, []);
    $isoA2 = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$user1, $user2]], $orgA, $sharedKey, []);
    $pairA = [$isoA, $isoA2];
    sort($pairA);
    $expA = [$user1, $user2];
    sort($expA);
    s2bCheck(
        'Organization isolation keeps identical automation_state key_name independent across tenants',
        $isoB === $userB && $pairA === $expA,
        "isoA={$isoA} isoB={$isoB} isoA2={$isoA2}"
    );

    // 5. Concurrent parallel round-robin workers racing on uninitialized stateKey (6 simultaneous PHP CLI workers -> exact 2x each of 3 members)
    $concKey = "s2b_conc_{$suffix}";
    $concScripts = [];
    for ($i = 0; $i < 6; $i++) {
        $concScripts[] = sprintf(
            '$res = \App\Services\AutomationEngine::resolveAssignee(["mode" => "round_robin", "user_ids" => [%d, %d, %d]], %d, %s, ["bot_id" => %d]); echo (string)$res;',
            $user1, $user2, $user3, $orgA, var_export($concKey, true), $botA1
        );
    }
    $concOut = s2bRunParallelPhp($concScripts);
    $assignedIds = array_map(static fn($r) => (int) $r['stdout'], $concOut);
    $countsByUser = array_count_values($assignedIds);
    $allOkExit = count(array_filter($concOut, static fn($r) => $r['exit'] !== 0)) === 0;
    s2bCheck(
        'Concurrent 6-worker round-robin on uninitialized key completes with zero lock errors and exact 2/2/2 balanced distribution',
        $allOkExit && ($countsByUser[$user1] ?? 0) === 2 && ($countsByUser[$user2] ?? 0) === 2 && ($countsByUser[$user3] ?? 0) === 2,
        'exits/counts=' . json_encode($concOut)
    );

    // 5b. Concurrent 6-worker assign_conversation transactions on 6 unassigned conversations sharing an uninitialized org state
    $concConvIds = [];
    for ($i = 0; $i < 6; $i++) {
        $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, ?, 'open', 1)")
            ->execute([$botA1, "s2b-cc-{$i}-{$suffix}", "Concurrent Chat {$i}"]);
        $concConvIds[] = (int) $pdo->lastInsertId();
    }
    $concActionScripts = [];
    foreach ($concConvIds as $cid) {
        $concActionScripts[] = sprintf(
            '$m = new ReflectionMethod(\App\Services\AutomationEngine::class, "executeAction"); $m->setAccessible(true); $r = $m->invoke(null, ["type" => "assign_conversation", "config" => ["mode" => "round_robin", "user_ids" => [%d, %d, %d]]], ["conversation_id" => %d], %d); echo (string)($r["assigned_user_id"] ?? 0);',
            $user1, $user2, $user3, $cid, $orgA
        );
    }
    $concActionOut = s2bRunParallelPhp($concActionScripts);
    $actionAssigned = array_map(static fn($r) => (int) $r['stdout'], $concActionOut);
    $actionCounts = array_count_values($actionAssigned);
    $allActionExitOk = count(array_filter($concActionOut, static fn($r) => $r['exit'] !== 0)) === 0;
    s2bCheck(
        'Concurrent 6-worker transactional assign_conversation completes with zero lock errors and balanced 2/2/2 DB assignments',
        $allActionExitOk && ($actionCounts[$user1] ?? 0) === 2 && ($actionCounts[$user2] ?? 0) === 2 && ($actionCounts[$user3] ?? 0) === 2,
        'exits/counts=' . json_encode($concActionOut)
    );

    // 6. Failure & rollback: failing conversation UPDATE (or rolled-back transaction) must NOT advance automation_state cursor
    $rbKey = "conv_assignment_{$orgA}";
    $pdo->prepare("INSERT INTO automation_state (organization_id, key_name, state_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)")
        ->execute([$orgA, $rbKey, json_encode(['last_assigned_user_id' => $expected[0]])]);
    $beforeRbState = (string) $pdo->query("SELECT state_value FROM automation_state WHERE organization_id = {$orgA} AND key_name = '{$rbKey}'")->fetchColumn();

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read, deleted_at) VALUES (?, 'website', ?, 'Deleted Target', 'open', 1, UTC_TIMESTAMP())")
        ->execute([$botA1, 's2b-delconv-' . $suffix]);
    $deletedConvId = (int) $pdo->lastInsertId();

    // Soft-deleted target is skipped before touching automation_state; now verify outer-transaction rollback also rolls back rotateRoundRobin
    $skipDel = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'round_robin']], ['conversation_id' => $deletedConvId], $orgA);
    $afterDelState = (string) $pdo->query("SELECT state_value FROM automation_state WHERE organization_id = {$orgA} AND key_name = '{$rbKey}'")->fetchColumn();

    $pdo->beginTransaction();
    $pickedInsideTx = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => $pool], $orgA, $rbKey, ['bot_id' => $botA1]);
    $pdo->rollBack();
    $afterRbState = (string) $pdo->query("SELECT state_value FROM automation_state WHERE organization_id = {$orgA} AND key_name = '{$rbKey}'")->fetchColumn();
    s2bCheck(
        'Soft-deleted target does not advance state and transaction rollback restores prior automation_state cursor',
        ($skipDel['status'] ?? '') === 'skipped'
            && $pickedInsideTx === $expected[1]
            && $afterDelState === $beforeRbState
            && $afterRbState === $beforeRbState,
        "picked={$pickedInsideTx} before={$beforeRbState} afterRb={$afterRbState}"
    );

    // =========================================================================
    // [2/3] MANUAL & HUMAN ASSIGNMENT PROTECTION
    // =========================================================================
    echo "[2/3] Manual & Human Assignment Protection...\n";

    // Create conversations in Org A
    $mkConv = function (string $name, string $status = 'open', ?int $assignee = null) use ($pdo, $botA1, $suffix): int {
        $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, assigned_user_id, is_read) VALUES (?, 'website', ?, ?, ?, ?, 1)")
            ->execute([$botA1, "s2b-{$name}-{$suffix}", $name, $status, $assignee]);
        return (int) $pdo->lastInsertId();
    };

    $convAuto = $mkConv('auto_unassigned', 'open', null);
    $convManual = $mkConv('manual_assigned', 'open', null);
    $convHuman = $mkConv('human_active', 'human', $user2);
    $convHumanNull = $mkConv('human_unassigned', 'human', null);
    $convResolved = $mkConv('resolved_chat', 'resolved', null);
    $convLang = $mkConv('lang_unassigned', 'open', null);

    // 7. Unassigned open conversations receive initial assign_conversation and route_by_language cleanly
    $autoRes1 = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $user1]], ['conversation_id' => $convAuto], $orgA);
    $langRes1 = $execAction->invoke(null, ['type' => 'route_by_language', 'config' => ['fallback_user_id' => $user1]], ['conversation_id' => $convLang, 'language' => 'fr'], $orgA);
    $dbConvAuto = $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convAuto}")->fetchColumn();
    $dbConvLang = $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convLang}")->fetchColumn();
    s2bCheck(
        'Initial assign_conversation and route_by_language succeed for eligible unassigned open conversations',
        ($autoRes1['status'] ?? '') === 'success' && (int) $dbConvAuto === $user1
            && ($langRes1['status'] ?? '') === 'success' && (int) $dbConvLang === $user3,
        "auto={$dbConvAuto} lang={$dbConvLang}"
    );

    // 8. Repeated automation events do NOT overwrite already-assigned conversation AND do NOT advance rotation cursor
    $cursorBeforeRepeat = (string) $pdo->query("SELECT state_value FROM automation_state WHERE organization_id = {$orgA} AND key_name = 'conv_assignment_{$orgA}'")->fetchColumn();
    $repeatAuto = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'round_robin', 'user_ids' => $pool]], ['conversation_id' => $convAuto], $orgA);
    $repeatLang = $execAction->invoke(null, ['type' => 'route_by_language', 'config' => ['fallback_user_id' => $user2]], ['conversation_id' => $convAuto, 'language' => 'fr'], $orgA);
    $cursorAfterRepeat = (string) $pdo->query("SELECT state_value FROM automation_state WHERE organization_id = {$orgA} AND key_name = 'conv_assignment_{$orgA}'")->fetchColumn();
    $dbConvAutoAfter = (int) $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convAuto}")->fetchColumn();
    s2bCheck(
        'Repeated automation events preserve existing assignee without advancing round-robin cursor',
        ($repeatAuto['status'] ?? '') === 'skipped'
            && ($repeatLang['status'] ?? '') === 'skipped'
            && $dbConvAutoAfter === $user1
            && $cursorBeforeRepeat === $cursorAfterRepeat
    );

    // 9. Manual assignment via HTTP endpoint preserved against automation
    $manHttp = s2bHttp("{$baseUrl}/api/conversations/assign/", 'POST', [
        'conversation_id' => $convManual, 'user_id' => $user2, '_csrf_token' => $csrfA,
    ], $ckA);
    $autoOverMan = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $user3]], ['conversation_id' => $convManual], $orgA);
    $langOverMan = $execAction->invoke(null, ['type' => 'route_by_language', 'config' => ['fallback_user_id' => $user3]], ['conversation_id' => $convManual, 'language' => 'fr'], $orgA);
    $dbManualAfter = (int) $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convManual}")->fetchColumn();
    s2bCheck(
        'Manual assignment is preserved when assign_conversation or route_by_language fires',
        $manHttp['code'] === 200 && ($autoOverMan['status'] ?? '') === 'skipped' && ($langOverMan['status'] ?? '') === 'skipped' && $dbManualAfter === $user2
    );

    // 10. Human handover & resolved conversations preserved (even human with NULL assignee)
    $autoOverHum = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $user1]], ['conversation_id' => $convHuman], $orgA);
    $autoOverHumNull = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $user1]], ['conversation_id' => $convHumanNull], $orgA);
    $autoOverRes = $execAction->invoke(null, ['type' => 'route_by_language', 'config' => ['fallback_user_id' => $user1]], ['conversation_id' => $convResolved, 'language' => 'en'], $orgA);
    $humVal = (int) $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convHuman}")->fetchColumn();
    $humNullVal = $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convHumanNull}")->fetchColumn();
    $resVal = $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convResolved}")->fetchColumn();
    s2bCheck(
        'Active human handover (assigned or unassigned) and resolved conversations are protected from automation',
        ($autoOverHum['status'] ?? '') === 'skipped' && $humVal === $user2
            && ($autoOverHumNull['status'] ?? '') === 'skipped' && $humNullVal === null
            && ($autoOverRes['status'] ?? '') === 'skipped' && $resVal === null
    );

    // 11. Concurrent manual vs automation race on same conversation
    $convRace = $mkConv('manual_vs_auto_race', 'open', null);
    $raceRes = s2bRunParallelPhp([
        // Worker 0: Manual DB-style transactional update mimicking assign/index.php
        sprintf(
            '$pdo = \App\Database\Database::getConnection(); $pdo->beginTransaction(); $s = $pdo->prepare("SELECT id FROM conversations WHERE id = %d FOR UPDATE"); $s->execute(); $pdo->prepare("UPDATE conversations SET assigned_user_id = %d WHERE id = %d AND deleted_at IS NULL")->execute(); $pdo->commit(); echo "manual_ok";',
            $convRace, $user3, $convRace
        ),
        // Worker 1: AutomationEngine assign_conversation picking user1
        sprintf(
            '$m = new ReflectionMethod(\App\Services\AutomationEngine::class, "executeAction"); $m->setAccessible(true); $r = $m->invoke(null, ["type" => "assign_conversation", "config" => ["mode" => "specific_user", "user_id" => %d]], ["conversation_id" => %d], %d); echo $r["status"] ?? "err";',
            $user1, $convRace, $orgA
        ),
    ]);
    $raceAssignee = (int) $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convRace}")->fetchColumn();
    // If manual finished first -> automation MUST have returned 'skipped' and assignee MUST remain user3; if automation finished first -> manual legitimately overwrote to user3
    $worker1Status = $raceRes[1]['stdout'];
    s2bCheck(
        'Concurrent manual vs automation race resolves atomically without losing manual assignment',
        $raceRes[0]['exit'] === 0 && $raceRes[1]['exit'] === 0
            && in_array($worker1Status, ['success', 'skipped'], true)
            && $raceAssignee === $user3,
        "w0={$raceRes[0]['stdout']} w1={$worker1Status} finalAssignee={$raceAssignee}"
    );

    // =========================================================================
    // [3/3] BOT ASSIGNMENT POLICY (DECISION 2 OPTION B — 7 REQUIRED CASES)
    // =========================================================================
    echo "[3/3] Bot Assignment Policy (Option B)...\n";

    // Req 1: Zero bot-assignment rows retains org-wide bot access
    s2bCheck(
        'Bot Policy #1: Member with zero bot-assignment rows retains access to all org bots',
        TeamService::canMemberAccessBot($pdo, $orgA, $user1, $botA1) === true
            && TeamService::canMemberAccessBot($pdo, $orgA, $user1, $botA2) === true
            && AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $user1], $orgA, "s2b_bp_{$suffix}", ['bot_id' => $botA1]) === $user1
            && AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $user1], $orgA, "s2b_bp_{$suffix}", ['bot_id' => $botA2]) === $user1
    );

    // Assign user2 ONLY to botA1 via TeamService::assignBotsToMember
    TeamService::assignBotsToMember($pdo, $orgA, $user1, $ownerRoleId, $user2, [$botA1], false);

    // Req 2: Member with one bot-assignment row can access assigned bot
    $convBot1 = $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status) VALUES (?, 'website', ?, 'BotA1 Chat', 'open')");
    $convBot1->execute([$botA1, 's2b-b1-' . $suffix]);
    $convBot1Id = (int) $pdo->lastInsertId();
    $assignBot1 = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $user2]], ['conversation_id' => $convBot1Id], $orgA);
    s2bCheck(
        'Bot Policy #2: Member with assignment row for Bot A1 can access and be assigned Bot A1 conversations',
        TeamService::canMemberAccessBot($pdo, $orgA, $user2, $botA1) === true
            && ($assignBot1['status'] ?? '') === 'success'
            && (int) ($assignBot1['assigned_user_id'] ?? 0) === $user2
    );

    // Req 3: Member with assignment rows CANNOT access unassigned botA2 (helper + specific_user + language_match + fallback + round_robin)
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status) VALUES (?, 'website', ?, 'BotA2 Chat', 'open')")
        ->execute([$botA2, 's2b-b2-' . $suffix]);
    $convBot2Id = (int) $pdo->lastInsertId();
    $assignBot2Specific = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'specific_user', 'user_id' => $user2]], ['conversation_id' => $convBot2Id], $orgA);
    $assignBot2Lang = $execAction->invoke(null, ['type' => 'route_by_language', 'config' => ['fallback_user_id' => $user2]], ['conversation_id' => $convBot2Id, 'language' => 'de'], $orgA);
    $rrBot2 = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$user2]], $orgA, "s2b_b2_{$suffix}", ['bot_id' => $botA2]);
    // With [user1, user2] on Bot A2, user2 is filtered out and user1 (0 rows = org-wide) is selected!
    $rrBot2WithFallback = AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$user1, $user2]], $orgA, "s2b_b2_fb_{$suffix}", ['bot_id' => $botA2]);
    s2bCheck(
        'Bot Policy #3: Member restricted to Bot A1 cannot be assigned Bot A2 across any automation mode while 0-row member retains access',
        TeamService::canMemberAccessBot($pdo, $orgA, $user2, $botA2) === false
            && ($assignBot2Specific['status'] ?? '') === 'skipped'
            && (($assignBot2Lang['assigned_user_id'] ?? null) !== $user2)
            && $rrBot2 === null
            && $rrBot2WithFallback === $user1,
        'spec=' . json_encode($assignBot2Specific) . ' lang=' . json_encode($assignBot2Lang) . ' rr2=' . var_export($rrBot2, true)
    );

    // Req 4: Cross-organization bot assignment is rejected
    $crossBotRejected = false;
    try {
        TeamService::assignBotsToMember($pdo, $orgA, $user1, $ownerRoleId, $user2, [$botB1], false);
    } catch (Throwable) {
        $crossBotRejected = true;
    }
    s2bCheck(
        'Bot Policy #4: Cross-organization bot assignment and cross-org bot resolution are rejected',
        $crossBotRejected
            && TeamService::canMemberAccessBot($pdo, $orgA, $user1, $botB1) === false
            && TeamService::canMemberAccessBot($pdo, $orgA, $userB, $botA1) === false
            && AutomationEngine::resolveAssignee(['mode' => 'specific_user', 'user_id' => $user1], $orgA, "s2b_xb_{$suffix}", ['bot_id' => $botB1]) === null
    );

    // Req 5 & 6: Inactive/deleted members cannot receive assignments even with explicit bot-assignment rows (no membership bypass)
    $pdo->prepare("INSERT INTO organization_member_bot_assignments (organization_id, bot_id, user_id, can_manage) VALUES (?, ?, ?, 0)")
        ->execute([$orgA, $botA1, $userSuspended]);
    $pdo->prepare("INSERT INTO organization_member_bot_assignments (organization_id, bot_id, user_id, can_manage) VALUES (?, ?, ?, 0)")
        ->execute([$orgA, $botA1, $userDeleted]);
    $pdo->prepare("INSERT INTO organization_member_bot_assignments (organization_id, bot_id, user_id, can_manage) VALUES (?, ?, ?, 0)")
        ->execute([$orgA, $botA1, $userB]); // Even forged cross-org user row must fail org membership validation!

    s2bCheck(
        'Bot Policy #5 & #6: Suspended, deleted, and non-member users are rejected even if bot_assignment row exists',
        TeamService::canMemberAccessBot($pdo, $orgA, $userSuspended, $botA1) === false
            && TeamService::canMemberAccessBot($pdo, $orgA, $userDeleted, $botA1) === false
            && TeamService::canMemberAccessBot($pdo, $orgA, $userB, $botA1) === false
            && AutomationEngine::resolveAssignee(['mode' => 'round_robin', 'user_ids' => [$userSuspended, $userDeleted, $userB]], $orgA, "s2b_inact_{$suffix}", ['bot_id' => $botA1]) === null
    );

    // Req 7: Legitimate org-wide behavior remains compatible across mixed restricted/unrestricted org members
    $convBot2Fresh = $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status) VALUES (?, 'website', ?, 'BotA2 Compatible', 'open')");
    $convBot2Fresh->execute([$botA2, 's2b-b2ok-' . $suffix]);
    $convBot2FreshId = (int) $pdo->lastInsertId();
    $compatAssign = $execAction->invoke(null, ['type' => 'assign_conversation', 'config' => ['mode' => 'round_robin', 'user_ids' => [$user1, $user2, $user3]]], ['conversation_id' => $convBot2FreshId], $orgA);
    $compatAssignee = (int) ($compatAssign['assigned_user_id'] ?? 0);
    s2bCheck(
        'Bot Policy #7: Org-wide (0-row) members remain assignable in mixed workspace while restricted member (user2) is excluded on Bot A2',
        ($compatAssign['status'] ?? '') === 'success' && in_array($compatAssignee, [$user1, $user3], true) && $compatAssignee !== $user2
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
echo "STAGE 5.2-B VERIFICATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
