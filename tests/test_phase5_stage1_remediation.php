<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.1 Security, Data Integrity & Broken-Contract Verification Suite
 *
 * Covers findings G1 through G11 from docs/PHASE_5_READ_ONLY_ARCHITECTURE_AUDIT.md:
 *  - G1: Cross-tenant assignee IDOR protection in status/handover & AutomationEngine
 *  - G2: Human handover mode prevents AI replies in chat.php, chat-stream.php & ChannelPipelineService
 *  - G3: TranslationService loads OllamaService & refuses to cache/serve fallback failures
 *  - G4: AutomationEngine::create_conversation_note uses valid schema (user_id, content) & tenant check
 *  - G5: Soft-deleted conversations (deleted_at IS NULL) excluded across APIs, SLA & Analytics
 *  - G6: Customer support ticket API hides internal_notes from customers
 *  - G7: /api/automation/slas/check.php enforces POST & CSRF
 *  - G8: /api/conversations/notes/index.php accepts JSON body CSRF tokens
 *  - G9: GET-only enforcement on /api/conversations/translations.php and /api/v1/conversations.php
 *  - G10: Raw exception messages ($e->getMessage()) sanitized on remediated API endpoints
 *  - G11: English language variants ('en', 'English', 'en-US') normalized consistently
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\AnalyticsService;
use App\Services\AutomationEngine;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\InboundChannelMessage;
use App\Services\OnboardingService;
use App\Services\PromptBuilder;
use App\Services\SLAService;
use App\Services\TenantApiService;
use App\Services\TranslationService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function p5Check(string $name, bool $cond, string $detail = ''): void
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
function p5Http(string $url, string $method = 'GET', $body = null, array $headers = [], ?string $cookieFile = null): array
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
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode($resp, true);
    return ['code' => $code, 'raw' => $resp, 'json' => is_array($decoded) ? $decoded : null];
}

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];
$createdSlaIds = [];

try {
    echo "================================================================\n";
    echo "PHASE 5 — STAGE 5.1 REMEDIATION VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $enterprisePlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn();
    if ($enterprisePlanId <= 0) {
        $enterprisePlanId = (int) $pdo->query("SELECT id FROM plans ORDER BY id DESC LIMIT 1")->fetchColumn();
    }

    // Provision isolated Tenant A and Tenant B
    $tenants = [];
    foreach (['A', 'B'] as $lbl) {
        $email = "p5s1_{$lbl}_{$suffix}@local.test";
        $pw = bin2hex(random_bytes(8)) . '!P5s1';

        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Phase5.1 Org {$lbl} {$suffix}", "p5s1-org-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $orgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["Phase5.1 User {$lbl}", $email, password_hash($pw, PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $userIds[] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (?, ?, 1, 'active', 1)")
            ->execute([$oid, $uid]);
        $pdo->prepare(
            "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
             VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))"
        )->execute([$oid, $enterprisePlanId]);

        $pdo->prepare(
            "INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message)
             VALUES (?, ?, ?, ?, 'active', 'qwen3:0.6b', 'en', 'Hello')"
        )->execute([$oid, $uid, "Phase5.1 Bot {$lbl} {$suffix}", "p5s1-bot-{$lbl}-{$suffix}"]);
        $bid = (int) $pdo->lastInsertId();

        $pubKey = 'mk_p5_' . $lbl . '_' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO api_keys (bot_id, public_key, status) VALUES (?, ?, 'active')")
            ->execute([$bid, $pubKey]);

        $cf = tempnam(sys_get_temp_dir(), 'p5_ck_');
        $cookieFiles[] = $cf;
        p5Http("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], [], $cf);
        $sess = p5Http("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);

        $tenants[$lbl] = [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bid,
            'apiKey' => $pubKey,
            'cookieFile' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
        ];
    }

    $orgA = $tenants['A']['orgId'];
    $userA = $tenants['A']['userId'];
    $botA = $tenants['A']['botId'];
    $ckA = $tenants['A']['cookieFile'];
    $csrfA = $tenants['A']['csrf'];

    $orgB = $tenants['B']['orgId'];
    $userB = $tenants['B']['userId'];
    $botB = $tenants['B']['botId'];

    // Create conversation in Tenant A & Tenant B
    $sessA = 'p5s1-sess-a-' . $suffix;
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Active Convo A', 'open', 0)")
        ->execute([$botA, $sessA]);
    $convA = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (?, 'user', 'Mi pedido retrasado necesita una revision urgente del departamento tecnico')")
        ->execute([$convA]);
    $msgA = (int) $pdo->lastInsertId();

    $sessB = 'p5s1-sess-b-' . $suffix;
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read) VALUES (?, 'website', ?, 'Active Convo B', 'open', 0)")
        ->execute([$botB, $sessB]);
    $convB = (int) $pdo->lastInsertId();

    // -------------------------------------------------------------------------
    // G1: Cross-Tenant Assignee IDOR
    // -------------------------------------------------------------------------
    echo "[G1] Cross-Tenant Assignee IDOR Protection...\n";

    $idorHandover = p5Http(
        "{$baseUrl}/api/conversations/status/index.php",
        'POST',
        [
            'conversation_id' => $convA,
            'action' => 'handover',
            'assigned_user_id' => $userB,
            '_csrf_token' => $csrfA,
        ],
        [],
        $ckA
    );
    $dbConvA = $pdo->query("SELECT status, assigned_user_id FROM conversations WHERE id = {$convA}")->fetch(PDO::FETCH_ASSOC);
    p5Check(
        'Handover rejects cross-tenant assigned_user_id with 403 and preserves DB state',
        $idorHandover['code'] === 403
            && ($dbConvA['status'] ?? '') === 'open'
            && ($dbConvA['assigned_user_id'] ?? null) === null
            && !str_contains($idorHandover['raw'], "Phase5.1 User B"),
        "code={$idorHandover['code']} raw={$idorHandover['raw']}"
    );

    $validHandover = p5Http(
        "{$baseUrl}/api/conversations/status/index.php",
        'POST',
        [
            'conversation_id' => $convA,
            'action' => 'handover',
            'assigned_user_id' => $userA,
            '_csrf_token' => $csrfA,
        ],
        [],
        $ckA
    );
    $dbConvA2 = $pdo->query("SELECT status, assigned_user_id FROM conversations WHERE id = {$convA}")->fetch(PDO::FETCH_ASSOC);
    p5Check(
        'Handover succeeds for valid same-tenant active member',
        $validHandover['code'] === 200
            && !empty($validHandover['json']['success'])
            && ($dbConvA2['status'] ?? '') === 'human'
            && (int) ($dbConvA2['assigned_user_id'] ?? 0) === $userA,
        "code={$validHandover['code']} status=" . ($dbConvA2['status'] ?? '')
    );

    // AutomationEngine::resolveAssignee cross-tenant fallback_user_id must NEVER be returned
    $resolvedFallback = AutomationEngine::resolveAssignee(
        ['mode' => 'language_match', 'fallback_user_id' => $userB],
        $orgA,
        "p5_test_{$suffix}",
        ['language' => 'zz']
    );
    p5Check(
        'AutomationEngine::resolveAssignee rejects cross-tenant fallback_user_id',
        $resolvedFallback !== $userB && ($resolvedFallback === $userA || $resolvedFallback === null),
        'resolved=' . var_export($resolvedFallback, true)
    );

    // AutomationEngine route_by_language cannot update another org's conversation
    $execMethod = new ReflectionMethod(AutomationEngine::class, 'executeAction');
    $execMethod->setAccessible(true);
    $routeCross = $execMethod->invoke(
        null,
        ['type' => 'route_by_language', 'config' => ['fallback_user_id' => $userA]],
        ['conversation_id' => $convB, 'language' => 'en'],
        $orgA
    );
    $dbConvBAssigned = $pdo->query("SELECT assigned_user_id FROM conversations WHERE id = {$convB}")->fetchColumn();
    p5Check(
        'AutomationEngine route_by_language blocks cross-tenant conversation assignment',
        ($routeCross['status'] ?? '') === 'skipped' && $dbConvBAssigned === null,
        json_encode($routeCross)
    );

    // -------------------------------------------------------------------------
    // G2: Human Handover Protection
    // -------------------------------------------------------------------------
    echo "[G2] Human Handover Protection (chat.php & ChannelPipelineService)...\n";

    // ConvA is currently in 'human' status after handover test above. Send smalltalk ("hello") and normal question via chat.php
    $chatHumanSmalltalk = p5Http(
        "{$baseUrl}/api/chat.php",
        'POST',
        ['api_key' => $tenants['A']['apiKey'], 'bot_id' => $botA, 'session_id' => $sessA, 'message' => 'hello']
    );
    $chatHumanQuery = p5Http(
        "{$baseUrl}/api/chat.php",
        'POST',
        ['api_key' => $tenants['A']['apiKey'], 'bot_id' => $botA, 'session_id' => $sessA, 'message' => 'What are your pricing plans?']
    );
    $assistantCountA = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$convA} AND role = 'assistant'")->fetchColumn();
    $userCountA = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$convA} AND role = 'user'")->fetchColumn();
    p5Check(
        'chat.php persists visitor messages during human handover and generates zero AI replies',
        $chatHumanSmalltalk['code'] === 200
            && ($chatHumanSmalltalk['json']['mode'] ?? '') === 'human'
            && $chatHumanQuery['code'] === 200
            && ($chatHumanQuery['json']['mode'] ?? '') === 'human'
            && $assistantCountA === 0
            && $userCountA === 3,
        "assist={$assistantCountA} user={$userCountA} code1={$chatHumanSmalltalk['code']} raw1={$chatHumanSmalltalk['raw']}"
    );

    // Verify ChannelPipelineService inbound processing in human mode also blocks AI generation
    $tgSenderId = 'tg-chat-' . $suffix;
    $pdo->prepare(
        "INSERT INTO conversations (bot_id, channel, session_id, external_chat_id, title, status, is_read)
         VALUES (?, 'telegram', ?, ?, 'TG Human Test', 'human', 1)"
    )->execute([$botA, 'tg_' . $tgSenderId, $tgSenderId]);
    $tgConvId = (int) $pdo->lastInsertId();
    $tgMsg = new InboundChannelMessage(
        channelType: 'telegram',
        providerEventId: 'tg-evt-' . $suffix,
        externalAccountId: 'tg-bot-' . $suffix,
        senderId: $tgSenderId,
        senderName: 'TG Tester',
        senderEmail: null,
        senderPhone: null,
        text: 'hello support',
        threadId: $tgSenderId,
        externalMessageId: 'tg-msg-' . $suffix,
        timestamp: time()
    );
    $tgResult = ChannelPipelineService::processInboundMessage(
        $pdo,
        $tgMsg,
        ['id' => 0, 'organization_id' => $orgA, 'bot_id' => $botA, 'kb_only_mode' => 1, 'language' => 'en', 'bot_name' => 'Test']
    );
    $tgAssistCount = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$tgConvId} AND role = 'assistant'")->fetchColumn();
    p5Check(
        'ChannelPipelineService pauses AI during human handover without creating assistant reply',
        !empty($tgResult['success']) && ($tgResult['mode'] ?? '') === 'human' && empty($tgResult['ai_response_generated']) && $tgAssistCount === 0,
        json_encode($tgResult)
    );

    // Verify post-LLM concurrency re-check exists in all three AI endpoints/services
    $chatSrc = (string) file_get_contents(__DIR__ . '/../public/api/chat.php');
    $streamSrc = (string) file_get_contents(__DIR__ . '/../public/api/chat-stream.php');
    $pipeSrc = (string) file_get_contents(__DIR__ . '/../app/Services/Channels/ChannelPipelineService.php');
    p5Check(
        'Post-LLM live conversation status/deleted_at re-check present in chat.php, chat-stream.php, ChannelPipelineService.php',
        str_contains($chatSrc, 'SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1')
            && str_contains($streamSrc, 'SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1')
            && substr_count($pipeSrc, 'SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1') >= 2
    );

    // -------------------------------------------------------------------------
    // G3: TranslationService OllamaService Loading & Fallback Cache Prevention
    // -------------------------------------------------------------------------
    echo "[G3] TranslationService Ollama Loading & Fallback Non-Caching...\n";

    // Run in isolated PHP CLI subprocess WITHOUT requiring OllamaService manually, pointing Ollama to unreachable closed port
    $probeCode = <<<'PHP'
require '/var/www/html/vendor/autoload.php';
$pdo = \App\Database\Database::getConnection();
$msgId = (int) $argv[1];
$res = \App\Services\TranslationService::translateMessage($pdo, $msgId, 'fr');
echo json_encode([
    'ollama_loaded' => class_exists('OllamaService', false),
    'result' => $res,
]);
PHP;
    $tmpProbe = tempnam(sys_get_temp_dir(), 'p5_tr_');
    file_put_contents($tmpProbe, "<?php\n" . $probeCode);
    $cmdOut = shell_exec('OLLAMA_HOST=127.0.0.1 OLLAMA_PORT=19999 php ' . escapeshellarg($tmpProbe) . ' ' . $msgA . ' 2>&1');
    @unlink($tmpProbe);
    $probeJson = json_decode(trim((string) $cmdOut), true);
    $dbTransCount = (int) $pdo->query("SELECT COUNT(*) FROM message_translations WHERE message_id = {$msgA}")->fetchColumn();
    p5Check(
        'TranslationService loads OllamaService cleanly without fatal error and never caches fallback rows',
        is_array($probeJson)
            && !empty($probeJson['ollama_loaded'])
            && ($probeJson['result']['success'] ?? true) === false
            && ($probeJson['result']['provider'] ?? '') === 'fallback'
            && $dbTransCount === 0,
        'out=' . trim((string) $cmdOut) . " dbCount={$dbTransCount}"
    );

    // Seed a legacy 'fallback' row and verify translateMessage ignores it (does NOT serve cached fallback as valid)
    $pdo->prepare("DELETE FROM message_translations WHERE message_id = ?")->execute([$msgA]);
    $pdo->prepare(
        "INSERT INTO message_translations (message_id, conversation_id, source_language, target_language, translated_content, provider)
         VALUES (?, ?, 'es', 'fr', 'Mi pedido retrasado necesita una revision urgente del departamento tecnico', 'fallback')"
    )->execute([$msgA, $convA]);
    $tmpProbe2 = tempnam(sys_get_temp_dir(), 'p5_tr2_');
    file_put_contents($tmpProbe2, "<?php\n" . $probeCode);
    $cmdOut2 = shell_exec('OLLAMA_HOST=127.0.0.1 OLLAMA_PORT=19999 php ' . escapeshellarg($tmpProbe2) . ' ' . $msgA . ' 2>&1');
    @unlink($tmpProbe2);
    $probeJson2 = json_decode(trim((string) $cmdOut2), true);
    p5Check(
        'TranslationService refuses to return legacy cached provider="fallback" row as successful translation',
        is_array($probeJson2)
            && ($probeJson2['result']['success'] ?? true) === false
            && ($probeJson2['result']['cached'] ?? true) === false,
        'out=' . trim((string) $cmdOut2)
    );
    $pdo->prepare("DELETE FROM message_translations WHERE message_id = ?")->execute([$msgA]);

    // -------------------------------------------------------------------------
    // G4: AutomationEngine::create_conversation_note Schema & Org Attribution
    // -------------------------------------------------------------------------
    echo "[G4] AutomationEngine::create_conversation_note...\n";

    $noteRes = $execMethod->invoke(
        null,
        ['type' => 'create_conversation_note', 'config' => ['note' => 'SLA escalation triggered']],
        ['conversation_id' => $convA],
        $orgA
    );
    $noteRow = $pdo->query("SELECT conversation_id, user_id, content FROM conversation_notes WHERE conversation_id = {$convA} AND content = '[Automation]: SLA escalation triggered' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    p5Check(
        'create_conversation_note inserts valid (conversation_id, user_id, content) row for same-org conversation',
        ($noteRes['status'] ?? '') === 'success' && is_array($noteRow) && (int) ($noteRow['user_id'] ?? 0) === $userA,
        json_encode($noteRes)
    );

    $crossNoteRes = $execMethod->invoke(
        null,
        ['type' => 'create_conversation_note', 'config' => ['note' => 'Cross tenant attempt']],
        ['conversation_id' => $convB],
        $orgA
    );
    $crossNoteCount = (int) $pdo->query("SELECT COUNT(*) FROM conversation_notes WHERE conversation_id = {$convB}")->fetchColumn();
    p5Check(
        'create_conversation_note skips cross-tenant conversation without inserting note',
        ($crossNoteRes['status'] ?? '') === 'skipped' && $crossNoteCount === 0,
        json_encode($crossNoteRes)
    );

    // -------------------------------------------------------------------------
    // G6: Customer Support Ticket Internal Notes Exposure
    // -------------------------------------------------------------------------
    echo "[G6] Customer Support Ticket Internal Notes Isolation...\n";

    $secretAdminNote = 'INTERNAL_ADMIN_SECRET_' . $suffix;
    $ticketNo = 'TKT-P5-' . strtoupper($suffix);
    $pdo->prepare(
        "INSERT INTO support_tickets (organization_id, user_id, ticket_number, subject, category, priority, status, internal_notes)
         VALUES (?, ?, ?, 'Billing Question', 'billing', 'medium', 'open', ?)"
    )->execute([$orgA, $userA, $ticketNo, $secretAdminNote]);
    $ticketIdA = (int) $pdo->lastInsertId();

    $supList = p5Http("{$baseUrl}/api/support/index.php", 'GET', null, [], $ckA);
    $supSingle = p5Http("{$baseUrl}/api/support/index.php?ticket_id={$ticketIdA}", 'GET', null, [], $ckA);
    p5Check(
        'Customer support list & detail APIs exclude internal_notes column and secret text',
        $supList['code'] === 200
            && $supSingle['code'] === 200
            && !str_contains($supList['raw'], 'internal_notes')
            && !str_contains($supList['raw'], $secretAdminNote)
            && !str_contains($supSingle['raw'], 'internal_notes')
            && !str_contains($supSingle['raw'], $secretAdminNote),
        "list={$supList['code']} single={$supSingle['code']}"
    );

    // -------------------------------------------------------------------------
    // G7: /api/automation/slas/check.php POST & CSRF
    // -------------------------------------------------------------------------
    echo "[G7] SLA Check Endpoint Method & CSRF Enforcement...\n";

    $slaGet = p5Http("{$baseUrl}/api/automation/slas/check.php", 'GET', null, [], $ckA);
    $slaNoCsrf = p5Http("{$baseUrl}/api/automation/slas/check.php", 'POST', [], [], $ckA);
    $slaValid = p5Http("{$baseUrl}/api/automation/slas/check.php", 'POST', ['_csrf_token' => $csrfA], [], $ckA);
    p5Check(
        'slas/check.php blocks GET (405) and missing CSRF POST (403) while allowing valid CSRF POST (200)',
        $slaGet['code'] === 405 && $slaNoCsrf['code'] === 403 && $slaValid['code'] === 200 && !empty($slaValid['json']['success']),
        "get={$slaGet['code']} noCsrf={$slaNoCsrf['code']} valid={$slaValid['code']} raw={$slaValid['raw']}"
    );

    // -------------------------------------------------------------------------
    // G8: /api/conversations/notes/index.php JSON CSRF Token Support
    // -------------------------------------------------------------------------
    echo "[G8] Conversation Notes JSON CSRF Token Support...\n";

    $notesNoCsrf = p5Http(
        "{$baseUrl}/api/conversations/notes/index.php",
        'POST',
        ['conversation_id' => $convA, 'content' => 'Missing CSRF note'],
        [],
        $ckA
    );
    $notesUnderscore = p5Http(
        "{$baseUrl}/api/conversations/notes/index.php",
        'POST',
        ['conversation_id' => $convA, 'content' => 'JSON _csrf_token note', '_csrf_token' => $csrfA],
        [],
        $ckA
    );
    $notesPlain = p5Http(
        "{$baseUrl}/api/conversations/notes/index.php",
        'POST',
        ['conversation_id' => $convA, 'content' => 'JSON csrf_token note', 'csrf_token' => $csrfA],
        [],
        $ckA
    );
    p5Check(
        'notes/index.php rejects missing CSRF (403) and accepts JSON _csrf_token & csrf_token (200)',
        $notesNoCsrf['code'] === 403
            && $notesUnderscore['code'] === 200 && !empty($notesUnderscore['json']['success'])
            && $notesPlain['code'] === 200 && !empty($notesPlain['json']['success']),
        "no={$notesNoCsrf['code']} _csrf={$notesUnderscore['code']} csrf={$notesPlain['code']}"
    );

    // -------------------------------------------------------------------------
    // G9: HTTP GET-Only Enforcement on translations.php & v1/conversations.php
    // -------------------------------------------------------------------------
    echo "[G9] HTTP Method Enforcement (translations.php & v1/conversations.php)...\n";

    $trPost = p5Http("{$baseUrl}/api/conversations/translations.php?conversation_id={$convA}", 'POST', [], [], $ckA);
    $trGet = p5Http("{$baseUrl}/api/conversations/translations.php?conversation_id={$convA}", 'GET', null, [], $ckA);

    $v1TokenInfo = TenantApiService::createToken($orgA, 'Phase5 Test Token ' . $suffix, ['conversations.read'], null, $userA);
    $v1Secret = $v1TokenInfo['raw_token'];
    $v1Post = p5Http("{$baseUrl}/api/v1/conversations.php", 'POST', [], ['Authorization: Bearer ' . $v1Secret]);
    $v1Get = p5Http("{$baseUrl}/api/v1/conversations.php", 'GET', null, ['Authorization: Bearer ' . $v1Secret]);
    p5Check(
        'translations.php and v1/conversations.php enforce GET (405 on POST, 200 on GET)',
        $trPost['code'] === 405 && $trGet['code'] === 200 && $v1Post['code'] === 405 && $v1Get['code'] === 200,
        "trPost={$trPost['code']} trGet={$trGet['code']} v1Post={$v1Post['code']} v1Get={$v1Get['code']}"
    );

    // -------------------------------------------------------------------------
    // G5: Soft-Deleted Conversation Filtering
    // -------------------------------------------------------------------------
    echo "[G5] Soft-Deleted Conversation Filtering...\n";

    // Configure active short SLA (1 minute) + aged open conversation created 2 hours ago, then soft-delete it
    $pdo->prepare(
        "INSERT INTO organization_slas (organization_id, name, first_response_target_minutes, resolution_target_minutes, use_business_hours, is_active)
         VALUES (?, 'Phase5 Test SLA', 1, 1, 0, 1)"
    )->execute([$orgA]);
    $createdSlaIds[] = (int) $pdo->lastInsertId();

    $softSess = 'p5s1-deleted-' . $suffix;
    $pdo->prepare(
        "INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read, created_at, deleted_at, deleted_by)
         VALUES (?, 'website', ?, 'Deleted Old Convo', 'open', 0, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), UTC_TIMESTAMP(), ?)"
    )->execute([$botA, $softSess, $userA]);
    $delConvId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (?, 'user', 'This is terrible and broken!')")
        ->execute([$delConvId]);
    $delMsgId = (int) $pdo->lastInsertId();

    // 5a: SLA ignores soft-deleted conversation
    SLAService::checkSlaBreaches($pdo, $orgA);
    $delBreachCount = (int) $pdo->query("SELECT COUNT(*) FROM sla_breaches WHERE conversation_id = {$delConvId}")->fetchColumn();

    // 5b: sentiment.php cannot read messages or update sentiment on deleted conversation
    $sentDel = p5Http(
        "{$baseUrl}/api/conversations/sentiment.php",
        'POST',
        ['conversation_id' => $delConvId, '_csrf_token' => $csrfA],
        [],
        $ckA
    );
    $delSentiment = $pdo->query("SELECT sentiment FROM conversations WHERE id = {$delConvId}")->fetchColumn();

    // 5c: translate.php & translations.php return 404 on deleted conversation
    $trDel = p5Http(
        "{$baseUrl}/api/conversations/translate.php",
        'POST',
        ['message_id' => $delMsgId, 'target_language' => 'en', '_csrf_token' => $csrfA],
        [],
        $ckA
    );
    $trsDel = p5Http("{$baseUrl}/api/conversations/translations.php?conversation_id={$delConvId}", 'GET', null, [], $ckA);

    // 5d: widget/messages.php hides deleted conversation
    $wDel = p5Http("{$baseUrl}/api/widget/messages.php?api_key=" . urlencode($tenants['A']['apiKey']) . '&session_id=' . urlencode($softSess));

    // 5e: v1/conversations.php excludes deleted conversation
    $v1ListAfterDel = p5Http("{$baseUrl}/api/v1/conversations.php", 'GET', null, ['Authorization: Bearer ' . $v1Secret]);
    $v1Ids = array_map(static fn($r) => (int) ($r['id'] ?? 0), $v1ListAfterDel['json']['data'] ?? []);

    // 5f: notifications/index.php excludes deleted conversation
    $notifResp = p5Http("{$baseUrl}/api/notifications/index.php", 'GET', null, [], $ckA);
    $notifIds = array_map(static fn($n) => (string) ($n['id'] ?? ''), $notifResp['json']['notifications'] ?? []);

    // 5g: AnalyticsService excludes deleted conversation (we created convA, tgConvId, and soft-deleted delConvId -> expect 2 non-deleted)
    $ov = AnalyticsService::getOverview($pdo, $orgA, [
        'range' => 'today',
        'range_label' => 'Test',
        'timezone' => 'UTC',
        'utc_start' => gmdate('Y-m-d H:i:s', time() - 86400),
        'utc_end' => gmdate('Y-m-d H:i:s', time() + 300),
        'utc_prev_start' => gmdate('Y-m-d H:i:s', time() - 172800),
        'utc_prev_end' => gmdate('Y-m-d H:i:s', time() - 86400),
        'local_start' => gmdate('Y-m-d H:i:s', time() - 86400),
        'local_end' => gmdate('Y-m-d H:i:s', time() + 300),
    ]);
    $analyticsTotal = (int) ($ov['kpis']['conversations']['value'] ?? -1);

    p5Check('G5a: SLAService excludes soft-deleted conversations', $delBreachCount === 0, "breaches={$delBreachCount}");
    p5Check(
        'G5b: sentiment.php excludes soft-deleted conversations',
        $sentDel['code'] === 422 && ($delSentiment === null || $delSentiment === false || $delSentiment === ''),
        "code={$sentDel['code']} sent=" . var_export($delSentiment, true)
    );
    p5Check('G5c: translate.php & translations.php return 404 for soft-deleted conversations', $trDel['code'] === 404 && $trsDel['code'] === 404, "tr={$trDel['code']} trs={$trsDel['code']}");
    p5Check('G5d: widget/messages.php hides soft-deleted conversations', $wDel['code'] === 200 && array_key_exists('conversation_id', $wDel['json'] ?? []) && $wDel['json']['conversation_id'] === null, "raw={$wDel['raw']}");
    p5Check('G5e: v1/conversations.php excludes soft-deleted conversations', $v1ListAfterDel['code'] === 200 && !in_array($delConvId, $v1Ids, true), "code={$v1ListAfterDel['code']} ids=" . json_encode($v1Ids));
    p5Check('G5f: notifications/index.php excludes soft-deleted conversations', $notifResp['code'] === 200 && !in_array("convo-{$delConvId}", $notifIds, true), "code={$notifResp['code']}");
    p5Check('G5g: AnalyticsService::getOverview excludes soft-deleted conversations', $analyticsTotal === 2, "analytics={$analyticsTotal}");

    // -------------------------------------------------------------------------
    // G10: Raw Exception Message Leakage Check
    // -------------------------------------------------------------------------
    echo "[G10] Exception Message Sanitization Check...\n";

    $g10Files = [
        'public/api/conversations/assign/index.php',
        'public/api/conversations/assignees/index.php',
        'public/api/conversations/delete.php',
        'public/api/conversations/index.php',
        'public/api/conversations/messages/index.php',
        'public/api/conversations/notes/index.php',
        'public/api/conversations/status/index.php',
        'public/api/conversations/translate.php',
        'public/api/conversations/translations.php',
        'public/api/automation/slas/breaches.php',
        'public/api/automation/slas/check.php',
        'public/api/automation/slas/index.php',
        'public/api/automation/slas/save.php',
        'public/api/widget/messages.php',
        'public/api/widget/presence.php',
        'public/api/widget/stream.php',
        'public/api/notifications/index.php',
    ];
    $leakingFiles = [];
    foreach ($g10Files as $relPath) {
        $src = (string) file_get_contents(__DIR__ . '/../' . $relPath);
        if (preg_match("/['\"]error['\"]\s*=>\s*.*\\\$e->getMessage\(\)/", $src)) {
            $leakingFiles[] = $relPath;
        }
    }
    p5Check(
        'Zero raw $e->getMessage() responses remain in all 17 remediated JSON/SSE endpoints',
        empty($leakingFiles),
        'leaking=' . implode(', ', $leakingFiles)
    );

    // -------------------------------------------------------------------------
    // G11: English Language Normalization
    // -------------------------------------------------------------------------
    echo "[G11] English Language Normalization...\n";

    $normCheck = PromptBuilder::isEnglishLanguage('en')
        && PromptBuilder::isEnglishLanguage('EN')
        && PromptBuilder::isEnglishLanguage('en-US')
        && PromptBuilder::isEnglishLanguage('en_gb')
        && PromptBuilder::isEnglishLanguage('English')
        && PromptBuilder::isEnglishLanguage('')
        && !PromptBuilder::isEnglishLanguage('Spanish')
        && !PromptBuilder::isEnglishLanguage('hi')
        && !PromptBuilder::isEnglishLanguage('es-ES');
    p5Check('PromptBuilder::isEnglishLanguage handles English/locale variants without false positives on non-English', $normCheck);

    $builtEn = PromptBuilder::build([
        'bot' => ['language' => 'en', 'system_prompt' => 'Test assistant.', 'kb_only_mode' => 1],
        'user_message' => 'What is the refund policy?',
        'rag_context' => '[Source: Policy] Refunds within 14 days.',
    ]);
    $builtEs = PromptBuilder::build([
        'bot' => ['language' => 'Spanish', 'system_prompt' => 'Test assistant.', 'kb_only_mode' => 1],
        'user_message' => 'What is the refund policy?',
        'rag_context' => '[Source: Policy] Refunds within 14 days.',
    ]);
    $onbEn = OnboardingService::generatePrompt('Acme', 'ecommerce', 'Support', null, 'en');
    $onbFr = OnboardingService::generatePrompt('Acme', 'ecommerce', 'Support', null, 'French');
    p5Check(
        'PromptBuilder and OnboardingService omit redundant English rule for "en" while keeping non-English rule',
        !str_contains($builtEn['messages'][0]['content'], 'Respond primarily in en')
            && str_contains($builtEs['messages'][0]['content'], 'Respond primarily in Spanish')
            && !str_contains($onbEn['system_prompt'], 'Respond primarily in en')
            && str_contains($onbFr['system_prompt'], 'Respond primarily in French')
    );

} finally {
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($orgIds as $oid) {
        foreach ([
            'DELETE FROM sla_breaches WHERE organization_id = ?',
            'DELETE FROM organization_slas WHERE organization_id = ?',
            'DELETE FROM support_ticket_replies WHERE ticket_id IN (SELECT id FROM support_tickets WHERE organization_id = ?)',
            'DELETE FROM support_tickets WHERE organization_id = ?',
            'DELETE FROM message_translations WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM conversation_notes WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM contacts WHERE organization_id = ?',
            'DELETE FROM channel_integrations WHERE organization_id = ?',
            'DELETE FROM tenant_api_tokens WHERE organization_id = ?',
            'DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM audit_logs WHERE organization_id = ?',
            'DELETE FROM bots WHERE organization_id = ?',
            'DELETE FROM organization_subscriptions WHERE organization_id = ?',
            'DELETE FROM organization_members WHERE organization_id = ?',
            'DELETE FROM organizations WHERE id = ?',
        ] as $sql) {
            try {
                $pdo->prepare($sql)->execute([$oid]);
            } catch (Throwable $ignore) {
            }
        }
    }
    foreach ($userIds as $uid) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $uid]);
        } catch (Throwable $ignore) {
        }
    }
}

echo "\n================================================================\n";
echo "PHASE 5.1 REMEDIATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
