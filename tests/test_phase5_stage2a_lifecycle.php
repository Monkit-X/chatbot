<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.2-A Verification Suite
 * Conversation State Model, Atomic Lifecycle Transitions, Return-to-AI & Timestamp Integrity
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function s2aCheck(string $name, bool $cond, string $detail = ''): void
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
function s2aHttp(string $url, string $method = 'GET', ?array $body = null, array $headers = [], ?string $cookieFile = null): array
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
 * Execute multiple HTTP POST calls concurrently via curl_multi.
 *
 * @param array<int, array{url:string, body:array, cookieFile:string}> $requests
 * @return array<int, array{code:int, raw:string, json:?array}>
 */
function s2aHttpMulti(array $requests): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($requests as $idx => $req) {
        $ch = curl_init($req['url']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $req['cookieFile']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($req['body']));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_multi_add_handle($mh, $ch);
        $handles[$idx] = $ch;
    }

    $running = null;
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 0.05);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $idx => $ch) {
        $raw = (string) curl_multi_getcontent($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $decoded = json_decode($raw, true);
        $results[$idx] = ['code' => $code, 'raw' => $raw, 'json' => is_array($decoded) ? $decoded : null];
    }
    curl_multi_close($mh);
    return $results;
}

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];

try {
    echo "================================================================\n";
    echo "PHASE 5 — STAGE 5.2-A LIFECYCLE & ATOMIC TRANSITION SUITE\n";
    echo "================================================================\n\n";

    $entPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn() ?: 4);
    $ownerRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE name = 'Owner' LIMIT 1")->fetchColumn() ?: 1);
    $viewerRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE name = 'Viewer' LIMIT 1")->fetchColumn() ?: 5);

    $tenants = [];
    foreach (['A', 'B'] as $lbl) {
        $email = "p5s2a_{$lbl}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(8)) . '!S2a';

        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Stage5.2A Org {$lbl} {$suffix}", "p5s2a-org-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["S2A Owner {$lbl}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (?, ?, ?, 'active', 1)")
            ->execute([$oid, $uid, $ownerRoleId]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))"
        )->execute([$oid, $entPlanId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message)
             VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'en', 'Hello')"
        )->execute([$oid, $uid, "S2A Bot {$lbl} {$suffix}", "p5s2a-bot-{$lbl}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $cf = tempnam(sys_get_temp_dir(), 's2a_ck_');
        $cookieFiles[] = $cf;
        s2aHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], [], $cf);
        $sess = s2aHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);

        $tenants[$lbl] = [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bid,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    }

    // Also add second Agent + Viewer inside Org A for assignment & RBAC verification
    $agentEmail = "p5s2a_agentA2_{$suffix}@local.test";
    $agentPw = bin2hex(random_bytes(8)) . '!S2a';
    $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute(['S2A Agent A2', $agentEmail, password_hash($agentPw, PASSWORD_BCRYPT)]);
    $agentA2Id = (int) $pdo->lastInsertId();
    $userIds[] = $agentA2Id;
    $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (?, ?, ?, 'active', 1)")
        ->execute([$tenants['A']['orgId'], $agentA2Id, $ownerRoleId]);
    $cfAgent2 = tempnam(sys_get_temp_dir(), 's2a_ck_ag_');
    $cookieFiles[] = $cfAgent2;
    s2aHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $agentEmail, 'password' => $agentPw], [], $cfAgent2);
    $sessAgent2 = s2aHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cfAgent2);
    $csrfAgent2 = (string) ($sessAgent2['json']['csrf_token'] ?? '');

    $viewerEmail = "p5s2a_viewer_{$suffix}@local.test";
    $viewerPw = bin2hex(random_bytes(8)) . '!S2a';
    $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute(['S2A Viewer', $viewerEmail, password_hash($viewerPw, PASSWORD_BCRYPT)]);
    $viewerId = (int) $pdo->lastInsertId();
    $userIds[] = $viewerId;
    $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (?, ?, ?, 'active', 1)")
        ->execute([$tenants['A']['orgId'], $viewerId, $viewerRoleId]);
    $cfViewer = tempnam(sys_get_temp_dir(), 's2a_ck_vw_');
    $cookieFiles[] = $cfViewer;
    s2aHttp("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $viewerEmail, 'password' => $viewerPw], [], $cfViewer);
    $sessViewer = s2aHttp("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cfViewer);
    $csrfViewer = (string) ($sessViewer['json']['csrf_token'] ?? '');

    $orgA = $tenants['A']['orgId'];
    $userA = $tenants['A']['userId'];
    $botA = $tenants['A']['botId'];
    $ckA = $tenants['A']['cookieFile'];
    $csrfA = $tenants['A']['csrf'];

    $userB = $tenants['B']['userId'];
    $botB = $tenants['B']['botId'];

    // Seed conversations in Org A and Org B
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo 1', 'open', 0)")
        ->execute([$botA, 's2a-1-' . $suffix]);
    $conv1 = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo 2 Human', 'open', 1)")
        ->execute([$botA, 's2a-2-' . $suffix]);
    $conv2 = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo 3 Concurrency', 'open', 1)")
        ->execute([$botA, 's2a-3-' . $suffix]);
    $conv3 = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Convo B Other Org', 'open', 1)")
        ->execute([$botB, 's2a-b-' . $suffix]);
    $convB = (int) $pdo->lastInsertId();

    // =========================================================================
    // 1. LIFECYCLE TRANSITIONS & INVALID TRANSITION REJECTION (G1)
    // =========================================================================
    echo "[1/5] Lifecycle Transitions, Security & Validation...\n";

    // Invalid: reopen when open -> 409
    $invReopenOpen = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'reopen', '_csrf_token' => $csrfA,
    ], [], $ckA);
    // Invalid: return_to_ai when open -> 409
    $invRetOpen = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'return_to_ai', '_csrf_token' => $csrfA,
    ], [], $ckA);
    s2aCheck(
        'Invalid transitions (reopen/return_to_ai on open) rejected safely with 409 and no side-effect notes',
        $invReopenOpen['code'] === 409 && $invRetOpen['code'] === 409
            && (int) $pdo->query("SELECT COUNT(*) FROM conversation_notes WHERE conversation_id = {$conv1}")->fetchColumn() === 0,
        "reopen={$invReopenOpen['code']} ret={$invRetOpen['code']}"
    );

    // Valid: open -> handover -> human (assign to agentA2Id)
    $ho1 = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'handover', 'assigned_user_id' => $agentA2Id, '_csrf_token' => $csrfA,
    ], [], $ckA);
    // Invalid: reopen when human -> 409
    $invReopenHuman = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'reopen', '_csrf_token' => $csrfA,
    ], [], $ckA);
    // Valid: human -> resolve -> resolved
    $res1 = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'resolve', '_csrf_token' => $csrfA,
    ], [], $ckA);
    // Invalid: resolve twice -> 409, return_to_ai when resolved -> 409
    $invResTwice = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'resolve', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $invRetRes = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'return_to_ai', '_csrf_token' => $csrfA,
    ], [], $ckA);
    // Valid: resolved -> reopen -> open
    $reopen1 = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'reopen', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $row1 = $pdo->query("SELECT status, resolved_at, resolved_by FROM conversations WHERE id = {$conv1}")->fetch(PDO::FETCH_ASSOC);
    s2aCheck(
        'Valid transitions succeed (handover -> resolve -> reopen) and invalid transitions fail with 409',
        $ho1['code'] === 200 && ($ho1['json']['conversation']['status'] ?? '') === 'human'
            && $invReopenHuman['code'] === 409
            && $res1['code'] === 200 && ($res1['json']['conversation']['status'] ?? '') === 'resolved'
            && $invResTwice['code'] === 409
            && $invRetRes['code'] === 409
            && $reopen1['code'] === 200 && ($row1['status'] ?? '') === 'open'
            && $row1['resolved_at'] === null && $row1['resolved_by'] === null,
        "ho={$ho1['code']} res={$res1['code']} reopen={$reopen1['code']}"
    );

    // Cross-tenant & Viewer RBAC rejection across status, assign, reply, delete
    $xtStatus = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $convB, 'action' => 'resolve', '_csrf_token' => $csrfA], [], $ckA);
    $xtAssign = s2aHttp("{$baseUrl}/api/conversations/assign/", 'POST', ['conversation_id' => $convB, 'user_id' => $userA, '_csrf_token' => $csrfA], [], $ckA);
    $xtReply = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', ['conversation_id' => $convB, 'message' => 'Cross tenant', '_csrf_token' => $csrfA], [], $ckA);
    $xtDelete = s2aHttp("{$baseUrl}/api/conversations/delete.php", 'POST', ['conversation_id' => $convB, '_csrf_token' => $csrfA], [], $ckA);
    $vwStatus = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $conv1, 'action' => 'resolve', '_csrf_token' => $csrfViewer], [], $cfViewer);
    $vwReply = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', ['conversation_id' => $conv1, 'message' => 'Viewer reply', '_csrf_token' => $csrfViewer], [], $cfViewer);
    $vwAssign = s2aHttp("{$baseUrl}/api/conversations/assign/", 'POST', ['conversation_id' => $conv1, 'user_id' => $userA, '_csrf_token' => $csrfViewer], [], $cfViewer);
    $vwDelete = s2aHttp("{$baseUrl}/api/conversations/delete.php", 'POST', ['conversation_id' => $conv1, '_csrf_token' => $csrfViewer], [], $cfViewer);
    $noCsrf = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', ['conversation_id' => $conv1, 'message' => 'No CSRF'], [], $ckA);
    s2aCheck(
        'Cross-tenant (404), Viewer RBAC (403), and missing CSRF (403) rejected across all lifecycle endpoints',
        $xtStatus['code'] === 404 && $xtAssign['code'] === 404 && $xtReply['code'] === 404 && $xtDelete['code'] === 404
            && $vwStatus['code'] === 403 && $vwReply['code'] === 403 && $vwAssign['code'] === 403 && $vwDelete['code'] === 403
            && $noCsrf['code'] === 403,
        "xt={$xtStatus['code']}/{$xtAssign['code']}/{$xtReply['code']}/{$xtDelete['code']} vw={$vwStatus['code']}/{$vwReply['code']}/{$vwAssign['code']}/{$vwDelete['code']} csrf={$noCsrf['code']}"
    );

    // =========================================================================
    // 2. REPLY TO OPEN & RESOLVED CONVERSATIONS (G1)
    // =========================================================================
    echo "[2/5] Reply Behavior & Resolved Reopening...\n";

    // Reply to open conv1 -> becomes human, sets first_response_at & human_handover_at
    $repOpen = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $conv1, 'message' => 'Hello from support on open thread', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $rowOpenRep = $pdo->query("SELECT status, first_response_at, human_handover_at, resolved_at, resolved_by FROM conversations WHERE id = {$conv1}")->fetch(PDO::FETCH_ASSOC);
    s2aCheck(
        'Reply to open conversation transitions to human and stamps first_response_at + human_handover_at',
        $repOpen['code'] === 200
            && ($rowOpenRep['status'] ?? '') === 'human'
            && $rowOpenRep['first_response_at'] !== null
            && $rowOpenRep['human_handover_at'] !== null
            && $rowOpenRep['resolved_at'] === null,
        "code={$repOpen['code']} row=" . json_encode($rowOpenRep)
    );

    // Resolve conv1, verify resolved_at/resolved_by populated, then reply -> reopens to human and clears resolved_*
    $resBeforeRep = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'resolve', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $rowResolved = $pdo->query("SELECT status, resolved_at, resolved_by FROM conversations WHERE id = {$conv1}")->fetch(PDO::FETCH_ASSOC);

    $repResolved = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $conv1, 'message' => 'Following up to reopen resolved ticket', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $rowAfterRep = $pdo->query("SELECT status, resolved_at, resolved_by, is_read FROM conversations WHERE id = {$conv1}")->fetch(PDO::FETCH_ASSOC);
    s2aCheck(
        'Reply to resolved conversation atomically reopens to human and clears resolved_at & resolved_by',
        $resBeforeRep['code'] === 200 && ($rowResolved['resolved_at'] ?? null) !== null && (int) ($rowResolved['resolved_by'] ?? 0) === $userA
            && $repResolved['code'] === 200 && ($repResolved['json']['conversation_status'] ?? '') === 'human'
            && ($rowAfterRep['status'] ?? '') === 'human'
            && $rowAfterRep['resolved_at'] === null && $rowAfterRep['resolved_by'] === null
            && (int) ($rowAfterRep['is_read'] ?? 0) === 1,
        json_encode($rowAfterRep)
    );

    // Failed reply (empty message 400 on resolved thread) leaves status & resolved_* untouched
    s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'resolve', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $msgCntBeforeFail = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$conv1}")->fetchColumn();
    $badReply = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $conv1, 'message' => '   ', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $msgCntAfterFail = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$conv1}")->fetchColumn();
    $rowStillResolved = $pdo->query("SELECT status, resolved_at, resolved_by FROM conversations WHERE id = {$conv1}")->fetch(PDO::FETCH_ASSOC);
    s2aCheck(
        'Failed reply leaves conversation resolved and inserts zero messages',
        $badReply['code'] === 400 && $msgCntBeforeFail === $msgCntAfterFail && ($rowStillResolved['status'] ?? '') === 'resolved' && $rowStillResolved['resolved_at'] !== null
    );

    // =========================================================================
    // 3. RETURN-TO-AI & HUMAN TAB CLASSIFICATION (G2 — OPTION B)
    // =========================================================================
    echo "[3/5] Return-to-AI (Option B) & Human Tab Classification...\n";

    // Conv1 is currently resolved with assigned_user_id = agentA2Id; reopen it to open (retaining assigned_user_id)
    s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv1, 'action' => 'reopen', '_csrf_token' => $csrfA,
    ], [], $ckA);

    // Conv2 goes open -> handover (human, assigned to userA) -> check Human tab includes conv2, then return_to_ai
    s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2, 'action' => 'handover', 'assigned_user_id' => $userA, '_csrf_token' => $csrfA,
    ], [], $ckA);

    $listDuringHuman = s2aHttp("{$baseUrl}/api/conversations/?tab=human", 'GET', null, [], $ckA);
    $humanIdsBefore = array_map(static fn($c) => (int) $c['id'], $listDuringHuman['json']['conversations'] ?? []);
    s2aCheck(
        'Active status=human conversation appears in tab=human and counts.human while open assigned conv1 does NOT',
        $listDuringHuman['code'] === 200
            && (int) ($listDuringHuman['json']['counts']['human'] ?? -1) === 1
            && in_array($conv2, $humanIdsBefore, true)
            && !in_array($conv1, $humanIdsBefore, true),
        'count_human=' . ($listDuringHuman['json']['counts']['human'] ?? 'N/A') . ' ids=' . json_encode($humanIdsBefore)
    );

    // Now return conv2 to AI -> must keep assigned_user_id = userA, status = open, and disappear from tab=human & counts.human
    $ret2 = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2, 'action' => 'return_to_ai', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $row2 = $pdo->query("SELECT status, assigned_user_id FROM conversations WHERE id = {$conv2}")->fetch(PDO::FETCH_ASSOC);
    $listAfterRet = s2aHttp("{$baseUrl}/api/conversations/?tab=human", 'GET', null, [], $ckA);
    $humanIdsAfter = array_map(static fn($c) => (int) $c['id'], $listAfterRet['json']['conversations'] ?? []);
    s2aCheck(
        'return_to_ai preserves assigned_user_id, sets status=open, and removes conversation from tab=human & counts.human',
        $ret2['code'] === 200
            && ($row2['status'] ?? '') === 'open'
            && (int) ($row2['assigned_user_id'] ?? 0) === $userA
            && (int) ($listAfterRet['json']['counts']['human'] ?? -1) === 0
            && empty($humanIdsAfter),
        'status=' . ($row2['status'] ?? '') . ' assignee=' . ($row2['assigned_user_id'] ?? '') . ' count_human=' . ($listAfterRet['json']['counts']['human'] ?? 'N/A')
    );

    // Verify conversations.js uses strict status === 'human'
    $convJsSrc = (string) file_get_contents(__DIR__ . '/../public/dashboard/conversations/js/conversations.js');
    s2aCheck(
        'Frontend conversations.js filters human tab strictly by convo.status === "human"',
        str_contains($convJsSrc, "const isHumanRequired = convo.status === 'human';")
            && !str_contains($convJsSrc, "convo.status === 'open' && convo.assigned_user_id")
    );

    // =========================================================================
    // 4. MARK READ / UNREAD TIMESTAMP INTEGRITY
    // =========================================================================
    echo "[4/5] Read/Unread Timestamp Preservation...\n";

    $frozenTs = gmdate('Y-m-d H:i:s', time() - 7200);
    $pdo->prepare("UPDATE conversations SET is_read = 0, updated_at = ? WHERE id = ?")->execute([$frozenTs, $conv2]);
    $origUpdatedAt = (string) $pdo->query("SELECT updated_at FROM conversations WHERE id = {$conv2}")->fetchColumn();

    sleep(1); // Ensure CURRENT_TIMESTAMP would advance if ON UPDATE fired
    $mkRead = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2, 'action' => 'mark_read', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $afterReadRow = $pdo->query("SELECT is_read, updated_at FROM conversations WHERE id = {$conv2}")->fetch(PDO::FETCH_ASSOC);

    sleep(1);
    $mkUnread = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2, 'action' => 'mark_unread', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $afterUnreadRow = $pdo->query("SELECT is_read, updated_at FROM conversations WHERE id = {$conv2}")->fetch(PDO::FETCH_ASSOC);

    s2aCheck(
        'mark_read and mark_unread toggle is_read while preserving exact updated_at timestamp',
        $mkRead['code'] === 200 && (int) ($afterReadRow['is_read'] ?? -1) === 1 && ($afterReadRow['updated_at'] ?? '') === $origUpdatedAt
            && $mkUnread['code'] === 200 && (int) ($afterUnreadRow['is_read'] ?? -1) === 0 && ($afterUnreadRow['updated_at'] ?? '') === $origUpdatedAt,
        "orig={$origUpdatedAt} read={$afterReadRow['updated_at']} unread={$afterUnreadRow['updated_at']}"
    );

    // Normal activity (handover) MUST update updated_at beyond $origUpdatedAt
    $hoTime = s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', [
        'conversation_id' => $conv2, 'action' => 'handover', '_csrf_token' => $csrfA,
    ], [], $ckA);
    $afterHoUpdated = (string) $pdo->query("SELECT updated_at FROM conversations WHERE id = {$conv2}")->fetchColumn();
    s2aCheck(
        'Normal lifecycle transition (handover) advances updated_at normally',
        $hoTime['code'] === 200 && strcmp($afterHoUpdated, $origUpdatedAt) > 0,
        "orig={$origUpdatedAt} after={$afterHoUpdated}"
    );

    // =========================================================================
    // 5. CONCURRENT LIFECYCLE TRANSITION RACES (G1)
    // =========================================================================
    echo "[5/5] Concurrent Lifecycle Race Protection (curl_multi)...\n";

    // Race A: Simultaneous resolve x2 on conv3 -> exactly one 200 and one 409
    $raceResolve = s2aHttpMulti([
        ['url' => "{$baseUrl}/api/conversations/status/", 'body' => ['conversation_id' => $conv3, 'action' => 'resolve', '_csrf_token' => $csrfA], 'cookieFile' => $ckA],
        ['url' => "{$baseUrl}/api/conversations/status/", 'body' => ['conversation_id' => $conv3, 'action' => 'resolve', '_csrf_token' => $csrfAgent2], 'cookieFile' => $cfAgent2],
    ]);
    $resolveCodes = [$raceResolve[0]['code'], $raceResolve[1]['code']];
    sort($resolveCodes);
    s2aCheck(
        'Concurrent double resolve yields exactly one 200 and one 409',
        $resolveCodes === [200, 409],
        'codes=' . json_encode($resolveCodes)
    );

    // Race B: Reopen conv3, handover, then simultaneous return_to_ai x2 -> only 1 succeeds (200) and inserts 1 note; other gets 409
    s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $conv3, 'action' => 'reopen', '_csrf_token' => $csrfA], [], $ckA);
    s2aHttp("{$baseUrl}/api/conversations/status/", 'POST', ['conversation_id' => $conv3, 'action' => 'handover', '_csrf_token' => $csrfA], [], $ckA);
    $notesBeforeRetRace = (int) $pdo->query("SELECT COUNT(*) FROM conversation_notes WHERE conversation_id = {$conv3} AND content = 'Conversation returned to AI Mode.'")->fetchColumn();

    $raceRet = s2aHttpMulti([
        ['url' => "{$baseUrl}/api/conversations/status/", 'body' => ['conversation_id' => $conv3, 'action' => 'return_to_ai', '_csrf_token' => $csrfA], 'cookieFile' => $ckA],
        ['url' => "{$baseUrl}/api/conversations/status/", 'body' => ['conversation_id' => $conv3, 'action' => 'return_to_ai', '_csrf_token' => $csrfAgent2], 'cookieFile' => $cfAgent2],
    ]);
    $retCodes = [$raceRet[0]['code'], $raceRet[1]['code']];
    sort($retCodes);
    $notesAfterRetRace = (int) $pdo->query("SELECT COUNT(*) FROM conversation_notes WHERE conversation_id = {$conv3} AND content = 'Conversation returned to AI Mode.'")->fetchColumn();
    s2aCheck(
        'Concurrent double return_to_ai yields exactly one 200 (1 note) and one 409',
        $retCodes === [200, 409] && ($notesAfterRetRace - $notesBeforeRetRace) === 1,
        'codes=' . json_encode($retCodes) . ' notesAdded=' . ($notesAfterRetRace - $notesBeforeRetRace)
    );

    // Race C: Concurrent double soft-delete + delete-vs-reply on conv3 -> exactly one delete succeeds (200), other gets 404/409, and deleted convo never left undeleted
    $raceDel = s2aHttpMulti([
        ['url' => "{$baseUrl}/api/conversations/delete.php", 'body' => ['conversation_id' => $conv3, '_csrf_token' => $csrfA], 'cookieFile' => $ckA],
        ['url' => "{$baseUrl}/api/conversations/delete.php", 'body' => ['conversation_id' => $conv3, '_csrf_token' => $csrfAgent2], 'cookieFile' => $cfAgent2],
        ['url' => "{$baseUrl}/api/conversations/reply.php", 'body' => ['conversation_id' => $conv3, 'message' => 'Late reply during delete', '_csrf_token' => $csrfA], 'cookieFile' => $ckA],
    ]);
    $delSuccessCount = count(array_filter([$raceDel[0]['code'], $raceDel[1]['code']], static fn($c) => $c === 200));
    $delRow = $pdo->query("SELECT deleted_at, deleted_by FROM conversations WHERE id = {$conv3}")->fetch(PDO::FETCH_ASSOC);
    // Late reply either serialized cleanly BEFORE delete (200, msg saved before deleted_at stamped) or AFTER delete (404, 0 msgs) — in both cases conversation MUST end soft-deleted cleanly and post-delete reply returns 404
    $postDelReply = s2aHttp("{$baseUrl}/api/conversations/reply.php", 'POST', ['conversation_id' => $conv3, 'message' => 'After delete', '_csrf_token' => $csrfA], [], $ckA);
    s2aCheck(
        'Concurrent delete + reply race preserves clean soft-delete state and rejects post-delete mutations (404)',
        $delSuccessCount === 1
            && ($delRow['deleted_at'] ?? null) !== null
            && in_array($raceDel[2]['code'], [200, 404], true)
            && $postDelReply['code'] === 404,
        'delCodes=' . json_encode([$raceDel[0]['code'], $raceDel[1]['code'], $raceDel[2]['code']]) . ' postDel=' . $postDelReply['code']
    );

} finally {
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($orgIds as $oid) {
        foreach ([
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
echo "STAGE 5.2-A VERIFICATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
