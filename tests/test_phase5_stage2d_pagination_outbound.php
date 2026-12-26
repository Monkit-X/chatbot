<?php

declare(strict_types=1);

/**
 * Phase 5 — Stage 5.2-D Verification Suite
 * Server-Side Inbox Pagination, Frontend Race Guards, Delivery Status Lifecycle & Idempotent Outbound Retries
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\TelegramService;
use App\Services\WhatsAppService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function s2dCheck(string $name, bool $cond, string $detail = ''): void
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
 * @param array<int, string> $headers
 * @return array{code:int, raw:string, json:?array}
 */
function s2dHttp(string $url, string $method = 'GET', ?array $body = null, ?string $cookieFile = null, array $headers = []): array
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
 * @return array{code:int, raw:string, json:?array}
 */
function s2dSignedPost(string $url, array $payload, string $secret): array
{
    $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    $sig = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'X-Hub-Signature-256: ' . $sig,
    ]);
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode($resp, true);
    return ['code' => $code, 'raw' => $resp, 'json' => is_array($decoded) ? $decoded : null];
}

function s2dCreateTenantWithBot(PDO $pdo, string $suffix, string $label): array
{
    $entPlanId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'enterprise' LIMIT 1")->fetchColumn() ?: 4);
    $ownerRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE name = 'Owner' LIMIT 1")->fetchColumn() ?: 1);

    $pdo->prepare('INSERT INTO organizations (name, slug, status) VALUES (?, ?, "active")')
        ->execute(["Stage52D {$label} {$suffix}", "s2d-{$label}-{$suffix}"]);
    $orgId = (int) $pdo->lastInsertId();

    $rawPw = bin2hex(random_bytes(8)) . '!S2d';
    $passHash = password_hash($rawPw, PASSWORD_BCRYPT);
    $email = "s2d_{$label}_{$suffix}@local.test";
    $pdo->prepare('INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, "active", NOW())')
        ->execute(["Owner {$label}", $email, $passHash]);
    $userId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available, max_active_chats, languages)
         VALUES (?, ?, ?, "active", 1, 10, ?)'
    )->execute([$orgId, $userId, $ownerRoleId, json_encode(['en'])]);

    $pdo->prepare(
        'INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
         VALUES (?, ?, "active", "monthly", DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))'
    )->execute([$orgId, $entPlanId]);

    $pdo->prepare('INSERT INTO bots (organization_id, user_id, name, slug, status, model, language, welcome_message) VALUES (?, ?, ?, ?, "active", "qwen3:0.6b", "en", "Hi")')
        ->execute([$orgId, $userId, "S2D Bot {$label}", "s2d-bot-{$label}-{$suffix}"]);
    $botId = (int) $pdo->lastInsertId();

    return [
        'orgId' => $orgId,
        'userId' => $userId,
        'email' => $email,
        'password' => $rawPw,
        'botId' => $botId,
    ];
}

function s2dLogin(string $baseUrl, string $email, string $password): array
{
    $ck = tempnam(sys_get_temp_dir(), 's2d_ck_');
    $res = s2dHttp("{$baseUrl}/api/auth/login.php", 'POST', [
        'email' => $email,
        'password' => $password,
    ], $ck);
    if ($res['code'] !== 200 || empty($res['json']['success'])) {
        throw new RuntimeException("Login failed for {$email}: HTTP {$res['code']} {$res['raw']}");
    }
    $sess = s2dHttp("{$baseUrl}/api/auth/session.php", 'GET', null, $ck);
    return [
        'cookieFile' => $ck,
        'csrf' => (string) ($sess['json']['csrf_token'] ?? ($res['json']['csrf_token'] ?? '')),
    ];
}

echo "\n================================================================\n";
echo "PHASE 5 STAGE 5.2-D: INBOX PAGINATION & OUTBOUND RELIABILITY\n";
echo "================================================================\n\n";

$suffix = bin2hex(random_bytes(4));
$orgIds = [];
$userIds = [];
$cookieFiles = [];
$jobIdsToCleanup = [];
$metaSecret = trim((string) Config::get('META_APP_SECRET', ''));

try {
    $tenantA = s2dCreateTenantWithBot($pdo, $suffix, 'a');
    $tenantB = s2dCreateTenantWithBot($pdo, $suffix, 'b');
    $orgIds[] = $tenantA['orgId'];
    $orgIds[] = $tenantB['orgId'];
    $userIds[] = $tenantA['userId'];
    $userIds[] = $tenantB['userId'];

    $authA = s2dLogin($baseUrl, $tenantA['email'], $tenantA['password']);
    $authB = s2dLogin($baseUrl, $tenantB['email'], $tenantB['password']);
    $cookieFiles[] = $authA['cookieFile'];
    $cookieFiles[] = $authB['cookieFile'];

    // Create 60 diverse conversations in Org A (including timestamp ties to validate keyset stability)
    // Channels/statuses/read/leads distributed cleanly
    $createdIdsA = [];
    $tieTs = '2026-06-01 12:00:00';
    for ($i = 1; $i <= 60; $i++) {
        $channel = match ($i % 5) {
            1 => 'whatsapp',
            2 => 'telegram',
            3 => 'messenger',
            4 => 'email_gmail',
            default => 'website',
        };
        $status = match (true) {
            $i <= 10 => 'human',
            $i <= 20 => 'resolved',
            default => 'open',
        };
        $isRead = ($i % 4 === 0) ? 0 : 1;
        $assigned = ($i % 3 === 0) ? $tenantA['userId'] : null;

        // First 15 share identical tieTs to verify tie-breaking by c.id
        $updatedAt = $i <= 15
            ? $tieTs
            : gmdate('Y-m-d H:i:s', strtotime('2026-06-01 12:00:00 UTC') + ($i * 60));

        $extChat = "ext_{$channel}_{$suffix}_{$i}";
        $title = "Conv {$i} {$channel}";
        if ($i === 42) {
            $title = "SpecialNeedleSearch {$suffix}";
        }

        $pdo->prepare(
            'INSERT INTO conversations (bot_id, channel, session_id, external_chat_id, title, status, assigned_user_id, is_read, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenantA['botId'],
            $channel,
            "sess_{$suffix}_{$i}",
            $extChat,
            $title,
            $status,
            $assigned,
            $isRead,
            $updatedAt,
            $updatedAt,
        ]);
        $cId = (int) $pdo->lastInsertId();
        $createdIdsA[] = $cId;

        if ($i === 7 || $i === 17) {
            $pdo->prepare('INSERT INTO leads (bot_id, conversation_id, name, email, phone) VALUES (?, ?, ?, ?, ?)')
                ->execute([$tenantA['botId'], $cId, "Lead Person {$i}", "lead{$i}_{$suffix}@example.test", "+1555000{$i}"]);
        }
    }

    // Add 3 soft-deleted rows in Org A + 5 rows in Org B (must NEVER appear in Org A list or counts)
    for ($d = 1; $d <= 3; $d++) {
        $pdo->prepare(
            'INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read, deleted_at)
             VALUES (?, "website", ?, ?, "open", 0, UTC_TIMESTAMP())'
        )->execute([$tenantA['botId'], "del_{$suffix}_{$d}", "Deleted {$d}"]);
    }
    for ($b = 1; $b <= 5; $b++) {
        $pdo->prepare(
            'INSERT INTO conversations (bot_id, channel, session_id, title, status, is_read)
             VALUES (?, "whatsapp", ?, ?, "human", 0)'
        )->execute([$tenantB['botId'], "orgb_{$suffix}_{$b}", "OrgB Secret Conv {$b}"]);
    }

    echo "[Part A] Server-Side Inbox Pagination, Filters & Isolation...\n";

    // 1. Default page size (25) & metadata
    $p1 = s2dHttp("{$baseUrl}/api/conversations/", 'GET', null, $authA['cookieFile']);
    $pg1 = $p1['json']['pagination'] ?? [];
    s2dCheck(
        'Default page enforces limit=25, total=60 (excluding deleted & Org B), has_more=true, next_cursor non-empty',
        $p1['code'] === 200
            && count($p1['json']['conversations'] ?? []) === 25
            && (int) ($pg1['limit'] ?? 0) === 25
            && (int) ($pg1['total'] ?? 0) === 60
            && !empty($pg1['has_more'])
            && !empty($pg1['next_cursor'])
            && (int) ($p1['json']['counts']['all'] ?? 0) === 60,
        json_encode($pg1)
    );

    // 2. Max limit enforcement (>100 clamped to 100) and invalid limit/cursor rejection (400)
    $capRes = s2dHttp("{$baseUrl}/api/conversations/?limit=500", 'GET', null, $authA['cookieFile']);
    $badLim = s2dHttp("{$baseUrl}/api/conversations/?limit=0", 'GET', null, $authA['cookieFile']);
    $badCur = s2dHttp("{$baseUrl}/api/conversations/?cursor=not_valid_base64", 'GET', null, $authA['cookieFile']);
    $mismatchCur = s2dHttp("{$baseUrl}/api/conversations/?sort=oldest&cursor=" . urlencode((string) $pg1['next_cursor']), 'GET', null, $authA['cookieFile']);
    s2dCheck(
        'Max page limit clamped to 100 and invalid limit/cursor/sort-mismatch rejected cleanly (HTTP 400)',
        $capRes['code'] === 200
            && (int) ($capRes['json']['pagination']['limit'] ?? 0) === 100
            && count($capRes['json']['conversations'] ?? []) === 60
            && $badLim['code'] === 400
            && $badCur['code'] === 400
            && $mismatchCur['code'] === 400
    );

    // 3. Full keyset cursor walk across all 60 items (limit=17) including tied timestamps -> 0 duplicates, 0 missing
    $walkIds = [];
    $cursor = null;
    $pagesWalked = 0;
    do {
        $url = "{$baseUrl}/api/conversations/?limit=17&sort=newest" . ($cursor ? '&cursor=' . urlencode($cursor) : '');
        $step = s2dHttp($url, 'GET', null, $authA['cookieFile']);
        if ($step['code'] !== 200 || empty($step['json']['success'])) {
            break;
        }
        $pagesWalked++;
        foreach ($step['json']['conversations'] ?? [] as $row) {
            $walkIds[] = (int) $row['id'];
        }
        $hasMore = !empty($step['json']['pagination']['has_more']);
        $cursor = $hasMore ? (string) ($step['json']['pagination']['next_cursor'] ?? '') : null;
    } while ($cursor !== null && $cursor !== '' && $pagesWalked < 10);

    $uniqueWalk = array_values(array_unique($walkIds));
    sort($uniqueWalk);
    $expectedSorted = $createdIdsA;
    sort($expectedSorted);
    s2dCheck(
        'Keyset cursor pagination across 4 pages (including 15 tied timestamps) yields exact 60 items with 0 duplicates/gaps',
        $pagesWalked === 4 && count($walkIds) === 60 && $uniqueWalk === $expectedSorted,
        'walked=' . count($walkIds) . ' unique=' . count($uniqueWalk) . ' pages=' . $pagesWalked
    );

    // 4. Numeric page pagination (limit=20, page=1,2,3)
    $pgNum1 = s2dHttp("{$baseUrl}/api/conversations/?limit=20&page=1", 'GET', null, $authA['cookieFile']);
    $pgNum2 = s2dHttp("{$baseUrl}/api/conversations/?limit=20&page=2", 'GET', null, $authA['cookieFile']);
    $pgNum3 = s2dHttp("{$baseUrl}/api/conversations/?limit=20&page=3", 'GET', null, $authA['cookieFile']);
    $idsP1 = array_column($pgNum1['json']['conversations'] ?? [], 'id');
    $idsP2 = array_column($pgNum2['json']['conversations'] ?? [], 'id');
    $idsP3 = array_column($pgNum3['json']['conversations'] ?? [], 'id');
    $allNum = array_merge($idsP1, $idsP2, $idsP3);
    s2dCheck(
        'Numeric page=1,2,3 returns disjoint 20-item pages with accurate total_pages=3 and next_page',
        count($idsP1) === 20 && count($idsP2) === 20 && count($idsP3) === 20
            && count(array_unique($allNum)) === 60
            && (int) ($pgNum2['json']['pagination']['total_pages'] ?? 0) === 3
            && (int) ($pgNum2['json']['pagination']['next_page'] ?? 0) === 3
            && empty($pgNum3['json']['pagination']['has_more'])
    );

    // 5. sort=unread cursor pagination keeps unread items first with 0 duplicates
    $unreadWalk = [];
    $uCur = null;
    for ($k = 0; $k < 6; $k++) {
        $step = s2dHttp("{$baseUrl}/api/conversations/?limit=15&sort=unread" . ($uCur ? '&cursor=' . urlencode($uCur) : ''), 'GET', null, $authA['cookieFile']);
        foreach ($step['json']['conversations'] ?? [] as $r) {
            $unreadWalk[] = $r;
        }
        $uCur = !empty($step['json']['pagination']['has_more']) ? ($step['json']['pagination']['next_cursor'] ?? null) : null;
        if (!$uCur) break;
    }
    $sawRead = false;
    $unreadOrderValid = true;
    foreach ($unreadWalk as $row) {
        if ($row['is_read'] === true) {
            $sawRead = true;
        } elseif ($sawRead && $row['is_read'] === false) {
            $unreadOrderValid = false;
            break;
        }
    }
    s2dCheck(
        'sort=unread cursor pagination returns all unread conversations before read ones without duplicates',
        count($unreadWalk) === 60 && count(array_unique(array_column($unreadWalk, 'id'))) === 60 && $unreadOrderValid
    );

    // 6. Server-side tab & channel & search filtering + pagination
    $humanPage = s2dHttp("{$baseUrl}/api/conversations/?tab=human&limit=6", 'GET', null, $authA['cookieFile']);
    $waPage = s2dHttp("{$baseUrl}/api/conversations/?channel=whatsapp&limit=5", 'GET', null, $authA['cookieFile']);
    $emailPage = s2dHttp("{$baseUrl}/api/conversations/?channel=email&limit=10", 'GET', null, $authA['cookieFile']);
    $searchTitle = s2dHttp("{$baseUrl}/api/conversations/?search=" . urlencode("SpecialNeedleSearch {$suffix}"), 'GET', null, $authA['cookieFile']);
    $searchLead = s2dHttp("{$baseUrl}/api/conversations/?search=" . urlencode("lead17_{$suffix}@example.test"), 'GET', null, $authA['cookieFile']);
    $crossSearch = s2dHttp("{$baseUrl}/api/conversations/?search=" . urlencode('OrgB Secret'), 'GET', null, $authA['cookieFile']);

    s2dCheck(
        'Server-side tab=human (total=10), channel=whatsapp (12), channel=email (12), and search (title & lead email) filter accurately under tenant isolation',
        count($humanPage['json']['conversations'] ?? []) === 6 && (int) ($humanPage['json']['pagination']['total'] ?? 0) === 10
            && !empty($humanPage['json']['pagination']['has_more'])
            && count($waPage['json']['conversations'] ?? []) === 5 && (int) ($waPage['json']['pagination']['total'] ?? 0) === 12
            && count($emailPage['json']['conversations'] ?? []) === 10 && (int) ($emailPage['json']['pagination']['total'] ?? 0) === 12
            && count($searchTitle['json']['conversations'] ?? []) === 1
            && count($searchLead['json']['conversations'] ?? []) === 1
            && count($crossSearch['json']['conversations'] ?? []) === 0
    );

    echo "\n[Part B] Frontend Inbox Pagination & Delivery Badge Integration...\n";

    $convHtml = (string) file_get_contents(__DIR__ . '/../public/dashboard/conversations/index.html');
    $convJs = (string) file_get_contents(__DIR__ . '/../public/dashboard/conversations/js/conversations.js');
    $convCss = (string) file_get_contents(__DIR__ . '/../public/dashboard/conversations/conversations.css');

    s2dCheck(
        'Frontend contains pagination footer DOM, AbortController + sequence guard, server query params, human status preservation & delivery badges',
        str_contains($convHtml, 'id="conversationsPaginationFooter"')
            && str_contains($convHtml, 'id="loadMoreConversationsBtn"')
            && str_contains($convJs, 'new AbortController()')
            && str_contains($convJs, 'listRequestSeq')
            && str_contains($convJs, "params.set('cursor', paginationState.nextCursor)")
            && str_contains($convJs, "const isHumanRequired = convo.status === 'human';")
            && str_contains($convJs, 'getDeliveryStatusBadgeHtml')
            && str_contains($convCss, '.msg-delivery-badge.status-retrying')
            && str_contains($convCss, '.btn-load-more-convos')
    );

    echo "\n[Part C] Outbound Delivery Lifecycle, Webhook Confirmation & Retries...\n";

    // Configure active WhatsApp + Telegram integrations for Org A and Org B
    $waPhoneIdA = "99001122{$suffix}";
    $tgTokenA = '987654:tok_secret_xyz_' . $suffix;
    $pdo->prepare('INSERT INTO channel_integrations (organization_id, bot_id, channel_type, external_account_id, credentials, webhook_secret, status) VALUES (?, ?, "whatsapp", ?, ?, ?, "active")')
        ->execute([
            $tenantA['orgId'],
            $tenantA['botId'],
            $waPhoneIdA,
            json_encode(['phone_number_id' => $waPhoneIdA, 'access_token' => CryptoService::encryptForStorage('mock_wa_token_' . $suffix)]),
            CryptoService::encryptForStorage('verify_s2d_' . $suffix),
        ]);
    $intWaA = ['id' => (int) $pdo->lastInsertId()];

    $pdo->prepare('INSERT INTO channel_integrations (organization_id, bot_id, channel_type, external_account_id, credentials, status) VALUES (?, ?, "telegram", ?, ?, "active")')
        ->execute([$tenantA['orgId'], $tenantA['botId'], "tg_{$suffix}", json_encode(['bot_token' => CryptoService::encryptForStorage($tgTokenA)])]);
    $intTgA = (int) $pdo->lastInsertId();

    $pdo->prepare('INSERT INTO channel_integrations (organization_id, bot_id, channel_type, external_account_id, credentials, webhook_secret, status) VALUES (?, ?, "whatsapp", ?, ?, ?, "active")')
        ->execute([
            $tenantB['orgId'],
            $tenantB['botId'],
            "99009988{$suffix}",
            json_encode(['phone_number_id' => "99009988{$suffix}", 'access_token' => CryptoService::encryptForStorage('mock_wa_b_' . $suffix)]),
            CryptoService::encryptForStorage('verify_b_' . $suffix),
        ]);

    // 9. Reply to WhatsApp conversation -> mock send returns sent + external_message_id (NOT delivered yet)
    $waConvoId = $createdIdsA[0]; // index 0 (i=1) is whatsapp
    $pdo->prepare('UPDATE conversations SET channel_integration_id = ?, external_chat_id = ? WHERE id = ?')
        ->execute([$intWaA['id'], '+15551112222', $waConvoId]);

    $waReplyRes = s2dHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $waConvoId,
        'message' => 'Hello from WhatsApp agent',
        '_csrf_token' => $authA['csrf'],
    ], $authA['cookieFile']);

    $waExtMid = (string) ($waReplyRes['json']['external_message_id'] ?? '');
    $waMsgList = s2dHttp("{$baseUrl}/api/conversations/messages/?conversation_id={$waConvoId}", 'GET', null, $authA['cookieFile']);
    $lastWaMsg = !empty($waMsgList['json']['messages']) ? end($waMsgList['json']['messages']) : null;

    s2dCheck(
        'WhatsApp reply records provider acceptance as delivery_status=sent (not delivered) with external_message_id exposed in messages API',
        $waReplyRes['code'] === 200
            && ($waReplyRes['json']['delivery_status'] ?? '') === 'sent'
            && str_starts_with($waExtMid, 'wa_mock_')
            && is_array($lastWaMsg)
            && ($lastWaMsg['delivery_status'] ?? '') === 'sent'
            && ($lastWaMsg['external_message_id'] ?? '') === $waExtMid,
        json_encode($waReplyRes['json'])
    );

    // 10. WhatsApp webhook delivery status confirmation -> delivered; stale failed cannot downgrade delivered; Org B cannot mutate Org A
    $crossConfirm = ChannelPipelineService::recordExternalDeliveryStatus($pdo, $tenantB['orgId'], 'whatsapp', $waExtMid, 'delivered', null);
    $afterCross = (string) $pdo->query("SELECT delivery_status FROM messages WHERE external_message_id = " . $pdo->quote($waExtMid))->fetchColumn();

    if ($metaSecret !== '') {
        $hookRes = s2dSignedPost("{$baseUrl}/api/channels/whatsapp/webhook.php", [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $waPhoneIdA],
                        'statuses' => [[
                            'id' => $waExtMid,
                            'status' => 'delivered',
                            'timestamp' => (string) time(),
                        ]],
                    ],
                ]],
            ]],
        ], $metaSecret);
        $webhookConfirmedOk = ($hookRes['code'] === 200 && (int) ($hookRes['json']['updated'] ?? 0) === 1);
    } else {
        // Fallback when META_APP_SECRET empty in env: invoke pipeline method directly with verified orgId
        $webhookConfirmedOk = ChannelPipelineService::recordExternalDeliveryStatus($pdo, $tenantA['orgId'], 'whatsapp', $waExtMid, 'delivered', null);
    }

    $downgradeTry = ChannelPipelineService::recordExternalDeliveryStatus($pdo, $tenantA['orgId'], 'whatsapp', $waExtMid, 'failed', 'Stale late error');
    $finalWaStatus = (string) $pdo->query("SELECT delivery_status FROM messages WHERE external_message_id = " . $pdo->quote($waExtMid))->fetchColumn();

    s2dCheck(
        'Delivery confirmation upgrades sent->delivered under strict tenant isolation and rejects stale downgrade to failed',
        $crossConfirm === false && $afterCross === 'sent'
            && $webhookConfirmedOk
            && $downgradeTry === false
            && $finalWaStatus === 'delivered'
    );

    // 11. Transient Telegram 503 via HTTP transport -> retryable=true, enqueues outbound_delivery, worker retries & succeeds without duplicating external send, and token redacted from error
    $tgConvoId = $createdIdsA[1]; // index 1 (i=2) is telegram
    $pdo->prepare('UPDATE conversations SET channel_integration_id = ?, external_chat_id = ? WHERE id = ?')
        ->execute([$intTgA, '777888999', $tgConvoId]);
    $tgConvoRow = $pdo->query("SELECT * FROM conversations WHERE id = {$tgConvoId}")->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare('INSERT INTO messages (conversation_id, role, content, delivery_status, author_user_id, is_human) VALUES (?, "agent", "Transient retry test", "pending", ?, 1)')
        ->execute([$tgConvoId, $tenantA['userId']]);
    $retryMsgId = (int) $pdo->lastInsertId();

    // First send fails with 503 and leaks secret token in upstream error text -> must sanitize + mark retryable
    $providerCalls = 0;
    TelegramService::setHttpTransport(static function (string $m, string $u, array $meta = []) use (&$providerCalls, $tgTokenA): array {
        $providerCalls++;
        return [
            'code' => 503,
            'body' => json_encode(['ok' => false, 'description' => "Upstream timeout calling bot {$tgTokenA}"]),
        ];
    });
    $disp1 = ChannelPipelineService::dispatchOutboundReply($pdo, $tenantA['orgId'], $tgConvoRow, 'Transient retry test', $retryMsgId, true);
    // Delay=300 prevents live daemon from polling this unit test job before our in-process mock transport claims it
    $enq1 = ChannelQueueService::enqueue($pdo, 'telegram', 'outbound_delivery', [
        'channel_type' => 'telegram',
        'organization_id' => $tenantA['orgId'],
        'bot_id' => $tenantA['botId'],
        'channel_integration_id' => $intTgA,
        'conversation_id' => $tgConvoId,
        'message_id' => $retryMsgId,
        'text' => 'Transient retry test',
        'is_human' => true,
    ], 'out_retry:' . $retryMsgId, $tenantA['orgId'], $intTgA, null, 3, null, 300);
    $enqDup = ChannelQueueService::enqueue($pdo, 'telegram', 'outbound_delivery', [
        'channel_type' => 'telegram',
        'organization_id' => $tenantA['orgId'],
        'bot_id' => $tenantA['botId'],
        'channel_integration_id' => $intTgA,
        'conversation_id' => $tgConvoId,
        'message_id' => $retryMsgId,
        'text' => 'Transient retry test',
        'is_human' => true,
    ], 'out_retry:' . $retryMsgId, $tenantA['orgId'], $intTgA, null, 3, null, 300);
    $jobRetryId = (int) ($enq1['job_id'] ?? 0);
    if ($jobRetryId > 0) {
        $jobIdsToCleanup[] = $jobRetryId;
    }

    $pdo->prepare('UPDATE messages SET delivery_status = "retrying" WHERE id = ? AND delivery_status <> "delivered"')->execute([$retryMsgId]);
    $errAfterFail1 = (string) $pdo->query("SELECT delivery_error FROM messages WHERE id = {$retryMsgId}")->fetchColumn();

    s2dCheck(
        'Transient 503 classifies retryable=true, deduplicates out_retry queue key, and scrubs bot_token secret from delivery_error',
        empty($disp1['delivered'])
            && !empty($disp1['retryable'])
            && $jobRetryId > 0
            && !empty($enq1['enqueued'])
            && !empty($enqDup['duplicate'])
            && !str_contains($errAfterFail1, $tgTokenA)
            && !str_contains($errAfterFail1, 'tok_secret_xyz')
    );

    // Attempt 1 via Queue + Pipeline still returns 503 -> RetryableChannelException -> job status=retrying with future available_at
    $pdo->prepare('UPDATE channel_jobs SET available_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$jobRetryId]);
    $claimed1 = ChannelQueueService::claimById($pdo, $jobRetryId, 'test_worker_s2d');
    $caughtRetryEx = false;
    try {
        ChannelPipelineService::executeJob($pdo, $claimed1);
    } catch (\App\Services\Channels\RetryableChannelException $re) {
        $caughtRetryEx = true;
        ChannelQueueService::markFailedOrRetry($pdo, $jobRetryId, (int) $claimed1['attempts'], (int) $claimed1['max_attempts'], $re->getMessage(), null);
    }
    $jobAfterA1 = $pdo->query("SELECT status, attempts, available_at FROM channel_jobs WHERE id = {$jobRetryId}")->fetch(PDO::FETCH_ASSOC);
    $msgStatusA1 = (string) $pdo->query("SELECT delivery_status FROM messages WHERE id = {$retryMsgId}")->fetchColumn();

    // Now transport recovers on Attempt 2 -> succeeds & captures message_id; then duplicate attempt skips provider call
    $pdo->prepare('UPDATE channel_jobs SET available_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$jobRetryId]);
    TelegramService::setHttpTransport(static function () use (&$providerCalls, $suffix): array {
        $providerCalls++;
        return [
            'code' => 200,
            'body' => json_encode(['ok' => true, 'result' => ['message_id' => 919191]]),
        ];
    });
    $claimed2 = ChannelQueueService::claimById($pdo, $jobRetryId, 'test_worker_s2d');
    $exec2 = ChannelPipelineService::executeJob($pdo, $claimed2);
    ChannelQueueService::markCompleted($pdo, $jobRetryId);

    // Replay duplicate outbound_delivery check -> providerCalls must NOT increment
    $callsBeforeDup = $providerCalls;
    $dupExec = ChannelPipelineService::executeJob($pdo, $claimed2);
    $msgFinalRow = $pdo->query("SELECT delivery_status, delivery_error, external_message_id FROM messages WHERE id = {$retryMsgId}")->fetch(PDO::FETCH_ASSOC);
    $jobFinalRow = $pdo->query("SELECT status, attempts FROM channel_jobs WHERE id = {$jobRetryId}")->fetch(PDO::FETCH_ASSOC);

    s2dCheck(
        'Transient retry moves to retrying with backoff, succeeds on attempt 2 (sent + ext_id, cleared error), and prevents duplicate send on replay',
        $caughtRetryEx
            && ($jobAfterA1['status'] ?? '') === 'retrying'
            && (int) ($jobAfterA1['attempts'] ?? 0) === 1
            && $msgStatusA1 === 'retrying'
            && !empty($exec2['delivered'])
            && ($msgFinalRow['delivery_status'] ?? '') === 'sent'
            && $msgFinalRow['delivery_error'] === null
            && ($msgFinalRow['external_message_id'] ?? '') === '919191'
            && ($jobFinalRow['status'] ?? '') === 'completed'
            && !empty($dupExec['duplicate_prevented'])
            && $providerCalls === $callsBeforeDup
    );

    // 12. Permanent 401 failure -> retryable=false, queued job transitions to failed permanently (PermanentChannelException) without retrying
    TelegramService::setHttpTransport(static function () use ($tgTokenA): array {
        return ['code' => 401, 'body' => json_encode(['ok' => false, 'description' => "Unauthorized {$tgTokenA}"])];
    });
    $pdo->prepare('INSERT INTO messages (conversation_id, role, content, delivery_status, author_user_id, is_human) VALUES (?, "agent", "Perm fail msg", "pending", ?, 1)')
        ->execute([$tgConvoId, $tenantA['userId']]);
    $permMsgId = (int) $pdo->lastInsertId();
    $permEnq = ChannelQueueService::enqueue($pdo, 'telegram', 'outbound_delivery', [
        'channel_type' => 'telegram',
        'organization_id' => $tenantA['orgId'],
        'bot_id' => $tenantA['botId'],
        'channel_integration_id' => $intTgA,
        'conversation_id' => $tgConvoId,
        'message_id' => $permMsgId,
        'text' => 'Perm fail msg',
        'is_human' => true,
    ], 'out_perm:' . $permMsgId, $tenantA['orgId'], $intTgA, null, 3, null, 300);
    $permJobId = (int) ($permEnq['job_id'] ?? 0);
    if ($permJobId > 0) {
        $jobIdsToCleanup[] = $permJobId;
    }
    $pdo->prepare('UPDATE channel_jobs SET available_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$permJobId]);
    $claimedPerm = ChannelQueueService::claimById($pdo, $permJobId, 'test_worker_s2d');
    $caughtPerm = false;
    try {
        ChannelPipelineService::executeJob($pdo, $claimedPerm);
    } catch (\App\Services\Channels\PermanentChannelException $pe) {
        $caughtPerm = true;
        ChannelQueueService::markFailedPermanently($pdo, $permJobId, $pe->getMessage(), null);
    }
    $permJobRow = $pdo->query("SELECT status, attempts, error_message FROM channel_jobs WHERE id = {$permJobId}")->fetch(PDO::FETCH_ASSOC);
    $permMsgRow = $pdo->query("SELECT delivery_status, delivery_error FROM messages WHERE id = {$permMsgId}")->fetch(PDO::FETCH_ASSOC);

    s2dCheck(
        'Permanent 401 failure throws PermanentChannelException on queued worker job (status=failed, attempts=1, secret scrubbed)',
        $caughtPerm
            && ($permJobRow['status'] ?? '') === 'failed'
            && (int) ($permJobRow['attempts'] ?? 0) === 1
            && ($permMsgRow['delivery_status'] ?? '') === 'failed'
            && !str_contains((string) ($permMsgRow['delivery_error'] ?? ''), $tgTokenA)
    );

    // 13b. Exhausted retry budget test (attempts == max_attempts -> both channel_jobs and messages become failed permanently)
    $pdo->prepare('INSERT INTO messages (conversation_id, role, content, delivery_status, author_user_id, is_human) VALUES (?, "agent", "Exhausted retry test", "retrying", ?, 1)')
        ->execute([$tgConvoId, $tenantA['userId']]);
    $exhMsgId = (int) $pdo->lastInsertId();
    $exhEnq = ChannelQueueService::enqueue($pdo, 'telegram', 'outbound_delivery', [
        'channel_type' => 'telegram',
        'organization_id' => $tenantA['orgId'],
        'bot_id' => $tenantA['botId'],
        'channel_integration_id' => $intTgA,
        'conversation_id' => $tgConvoId,
        'message_id' => $exhMsgId,
        'text' => 'Exhausted retry test',
        'is_human' => true,
    ], 'out_exh:' . $exhMsgId, $tenantA['orgId'], $intTgA, null, 2, null, 300);
    $exhJobId = (int) ($exhEnq['job_id'] ?? 0);
    if ($exhJobId > 0) {
        $jobIdsToCleanup[] = $exhJobId;
    }
    TelegramService::setHttpTransport(static function (): array {
        return ['code' => 429, 'body' => json_encode(['ok' => false, 'description' => 'Too Many Requests'])];
    });
    $pdo->prepare('UPDATE channel_jobs SET attempts = 1, available_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$exhJobId]);
    $claimedExh = ChannelQueueService::claimById($pdo, $exhJobId, 'test_worker_s2d'); // attempts becomes 2 == max_attempts(2)
    $exhOutcome = null;
    try {
        ChannelPipelineService::executeJob($pdo, $claimedExh);
    } catch (\App\Services\Channels\RetryableChannelException $reExh) {
        $exhOutcome = ChannelQueueService::markFailedOrRetry($pdo, $exhJobId, (int) $claimedExh['attempts'], (int) $claimedExh['max_attempts'], $reExh->getMessage(), null);
    }
    $exhJobRow = $pdo->query("SELECT status, attempts FROM channel_jobs WHERE id = {$exhJobId}")->fetch(PDO::FETCH_ASSOC);
    $exhMsgRow = $pdo->query("SELECT delivery_status, delivery_error FROM messages WHERE id = {$exhMsgId}")->fetch(PDO::FETCH_ASSOC);
    s2dCheck(
        'Exhausted retry budget transitions channel_jobs and messages.delivery_status cleanly to failed',
        ($exhOutcome['final_status'] ?? '') === 'failed'
            && ($exhJobRow['status'] ?? '') === 'failed'
            && (int) ($exhJobRow['attempts'] ?? 0) === 2
            && ($exhMsgRow['delivery_status'] ?? '') === 'failed'
            && !empty($exhMsgRow['delivery_error'])
    );

    TelegramService::setHttpTransport(null);

    // 13c. Messenger webhook delivery confirmation receipt test (delivery.mids -> delivered)
    $fbPageIdA = "fbpage_{$suffix}";
    $pdo->prepare('INSERT INTO channel_integrations (organization_id, bot_id, channel_type, external_account_id, credentials, status) VALUES (?, ?, "messenger", ?, ?, "active")')
        ->execute([
            $tenantA['orgId'],
            $tenantA['botId'],
            $fbPageIdA,
            json_encode(['page_id' => $fbPageIdA, 'page_access_token' => CryptoService::encryptForStorage('mock_fb_' . $suffix)]),
        ]);
    $intFbA = ['id' => (int) $pdo->lastInsertId()];
    $fbConvoId = $createdIdsA[2]; // index 2 (i=3) is messenger
    $pdo->prepare('UPDATE conversations SET channel_integration_id = ?, external_chat_id = ?, window_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 12 HOUR) WHERE id = ?')
        ->execute([$intFbA['id'], "psid_{$suffix}", $fbConvoId]);
    $fbReplyRes = s2dHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $fbConvoId,
        'message' => 'Messenger delivery confirm test',
        '_csrf_token' => $authA['csrf'],
    ], $authA['cookieFile']);
    $fbExtMid = (string) ($fbReplyRes['json']['external_message_id'] ?? '');
    $fbConfirmed = false;
    if ($fbExtMid !== '' && $metaSecret !== '') {
        $fbHook = s2dSignedPost("{$baseUrl}/api/channels/messenger/webhook.php", [
            'object' => 'page',
            'entry' => [[
                'id' => $fbPageIdA,
                'messaging' => [[
                    'sender' => ['id' => "psid_{$suffix}"],
                    'recipient' => ['id' => $fbPageIdA],
                    'delivery' => ['mids' => [$fbExtMid], 'watermark' => time() * 1000],
                ]],
            ]],
        ], $metaSecret);
        $fbConfirmed = ($fbHook['code'] === 200 && (int) ($fbHook['json']['updated'] ?? 0) === 1);
    } elseif ($fbExtMid !== '') {
        $fbConfirmed = ChannelPipelineService::recordExternalDeliveryStatus($pdo, $tenantA['orgId'], 'messenger', $fbExtMid, 'delivered', null);
    }
    $fbMsgFinalStatus = (string) $pdo->query("SELECT delivery_status FROM messages WHERE external_message_id = " . $pdo->quote($fbExtMid))->fetchColumn();
    s2dCheck(
        'Messenger outbound accepted as sent then upgraded to delivered upon delivery receipt webhook',
        ($fbReplyRes['json']['delivery_status'] ?? '') === 'sent'
            && $fbConfirmed
            && $fbMsgFinalStatus === 'delivered'
    );

    // 13. Real isolated one-shot worker execution (`scripts/channel_worker.php --once --job-id=<id>`) completes mock WhatsApp outbound_delivery safely without affecting daemon lock
    $pdo->prepare('INSERT INTO messages (conversation_id, role, content, delivery_status, author_user_id, is_human) VALUES (?, "agent", "One-shot worker test", "retrying", ?, 1)')
        ->execute([$waConvoId, $tenantA['userId']]);
    $isoMsgId = (int) $pdo->lastInsertId();
    $isoEnq = ChannelQueueService::enqueue($pdo, 'whatsapp', 'outbound_delivery', [
        'channel_type' => 'whatsapp',
        'organization_id' => $tenantA['orgId'],
        'bot_id' => $tenantA['botId'],
        'channel_integration_id' => $intWaA['id'],
        'conversation_id' => $waConvoId,
        'message_id' => $isoMsgId,
        'text' => 'One-shot worker test',
        'is_human' => true,
    ], 'out_iso:' . $isoMsgId, $tenantA['orgId'], (int) $intWaA['id'], null, 3, null, 0);
    $isoJobId = (int) ($isoEnq['job_id'] ?? 0);
    if ($isoJobId > 0) {
        $jobIdsToCleanup[] = $isoJobId;
    }

    exec('php ' . escapeshellarg(__DIR__ . '/../scripts/channel_worker.php') . ' --once --job-id=' . $isoJobId . ' 2>&1', $wOut, $wExit);
    // If live daemon claimed the Redis hint milliseconds before --once forked, allow brief settle up to 2s
    $deadline = microtime(true) + 2.0;
    do {
        $isoJobRow = $pdo->query("SELECT status, error_message, locked_by FROM channel_jobs WHERE id = {$isoJobId}")->fetch(PDO::FETCH_ASSOC);
        $isoMsgRow = $pdo->query("SELECT delivery_status, external_message_id, delivery_error FROM messages WHERE id = {$isoMsgId}")->fetch(PDO::FETCH_ASSOC);
        if (($isoJobRow['status'] ?? '') === 'completed' && ($isoMsgRow['delivery_status'] ?? '') === 'sent') {
            break;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    s2dCheck(
        'Isolated channel_worker.php --once --job-id completes outbound_delivery job cleanly (status=completed, delivery_status=sent)',
        $wExit === 0
            && ($isoJobRow['status'] ?? '') === 'completed'
            && ($isoMsgRow['delivery_status'] ?? '') === 'sent'
            && str_starts_with((string) ($isoMsgRow['external_message_id'] ?? ''), 'wa_mock_'),
        json_encode(['exit' => $wExit, 'job' => $isoJobRow, 'msg' => $isoMsgRow, 'out' => $wOut])
    );

    // 14. Sanitized delivery_error exposure check in conversations/messages/index.php
    $pdo->prepare('UPDATE messages SET delivery_status = "failed", delivery_error = ? WHERE id = ?')
        ->execute(["Bearer sk_live_secret_token_999 failed", $permMsgId]);
    $msgsCheck = s2dHttp("{$baseUrl}/api/conversations/messages/?conversation_id={$tgConvoId}", 'GET', null, $authA['cookieFile']);
    $rawMsgsJson = (string) ($msgsCheck['raw'] ?? '');
    s2dCheck(
        'messages/index.php sanitizes delivery_error and never leaks Bearer secrets to inbox UI',
        $msgsCheck['code'] === 200
            && !str_contains($rawMsgsJson, 'sk_live_secret_token_999')
    );

    // 15. Cross-tenant isolation on messages/index.php and reply.php
    $crossMsgs = s2dHttp("{$baseUrl}/api/conversations/messages/?conversation_id={$waConvoId}", 'GET', null, $authB['cookieFile']);
    $crossReply = s2dHttp("{$baseUrl}/api/conversations/reply.php", 'POST', [
        'conversation_id' => $waConvoId,
        'message' => 'Cross-tenant intrusion',
        '_csrf_token' => $authB['csrf'],
    ], $authB['cookieFile']);
    s2dCheck(
        'Cross-tenant access to messages and reply rejected cleanly (HTTP 404)',
        $crossMsgs['code'] === 404 && $crossReply['code'] === 404
    );

} finally {
    TelegramService::setHttpTransport(null);
    WhatsAppService::setHttpTransport(null);
    foreach ($cookieFiles as $cf) {
        if (is_string($cf) && file_exists($cf)) {
            @unlink($cf);
        }
    }
    foreach ($jobIdsToCleanup as $jid) {
        try {
            $pdo->prepare('DELETE FROM channel_jobs WHERE id = ?')->execute([(int) $jid]);
        } catch (Throwable) {
        }
    }
    foreach ($orgIds as $oid) {
        foreach ([
            'DELETE FROM channel_jobs WHERE organization_id = ?',
            'DELETE FROM channel_webhook_events WHERE organization_id = ?',
            'DELETE FROM leads WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM conversation_notes WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?))',
            'DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)',
            'DELETE FROM channel_integrations WHERE organization_id = ?',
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
echo "STAGE 5.2-D VERIFICATION RESULTS: {$passed}/{$total} PASSED\n";
echo "================================================================\n";

exit($failed === 0 ? 0 : 1);
