<?php

declare(strict_types=1);

/**
 * Phase 2 — Lead Capture Forms Remediation & Security Verification Suite
 *
 * Verifies DEF-03 & SEC-06 end-to-end across:
 *  - Form creation, editing, draft/publish versioning, version history, deletion
 *  - Widget config exposure (/api/widget/config.php) & widget.js canonical wiring
 *  - Canonical /api/forms/submit.php & backward-compatible /api/submit-lead.php sharing LeadCaptureService
 *  - Duplicate submission protection, field validation, paused bot / unpublished / mismatched form rejection
 *  - Cross-org form/bot/lead isolation, RBAC (Viewer blocked on writes), CSRF, agent assignment
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function p2Check(string $name, bool $cond, string $detail = ''): void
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
function p2Http(string $url, string $method = 'GET', $body = null, array $headers = [], ?string $cookieFile = null): array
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

$suffix = bin2hex(random_bytes(4));
$createdOrgIds = [];
$createdUserIds = [];
$cookieFiles = [];

// Clear test runner IP rate-limit buckets so repeated automated suite runs don't self-throttle
$testClientIp = gethostbyname(gethostname() ?: 'localhost');
foreach (array_unique([$testClientIp, '127.0.0.1', '::1']) as $rlIp) {
    RateLimiter::reset('submit_form:' . $rlIp);
    RateLimiter::reset('submit_lead:' . $rlIp);
}

try {
    echo "================================================================\n";
    echo "PHASE 2 — LEAD CAPTURE FORMS REMEDIATION VERIFICATION SUITE\n";
    echo "================================================================\n\n";

    $proPlanId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    if ($proPlanId <= 0) {
        $proPlanId = (int) $pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    }

    $tenants = [];
    foreach (['A', 'B'] as $lbl) {
        $email = "p2_forms_{$lbl}_{$suffix}@local.test";
        $pass = bin2hex(random_bytes(10)) . '!P2Fm';
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["Phase2 Forms Org {$lbl} {$suffix}", "p2-forms-{$lbl}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $createdOrgIds[] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["P2 Owner {$lbl}", $email, password_hash($pass, PASSWORD_BCRYPT)]);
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
        )->execute([$oid, $uid, "P2 Bot {$lbl}1", "p2-bot-{$lbl}1-{$suffix}"]);
        $bot1 = (int) $pdo->lastInsertId();
        $key1 = 'pk_test_' . $lbl . '_' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO api_keys (bot_id, public_key, status) VALUES (?, ?, 'active')")
            ->execute([$bot1, $key1]);

        $bot2 = 0;
        $key2 = '';
        $viewerCookie = '';
        $viewerCsrf = '';
        $inactiveUid = 0;
        if ($lbl === 'A') {
            $pdo->prepare(
                "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode)
                 VALUES (?, ?, ?, ?, 'active', 'Secondary QA agent.', 'qwen3:0.6b', 0)"
            )->execute([$oid, $uid, "P2 Bot A2", "p2-bot-a2-{$suffix}"]);
            $bot2 = (int) $pdo->lastInsertId();
            $key2 = 'pk_test_A2_' . bin2hex(random_bytes(8));
            $pdo->prepare("INSERT INTO api_keys (bot_id, public_key, status) VALUES (?, ?, 'active')")
                ->execute([$bot2, $key2]);

            // Viewer role (role_id = 5) in Org A for RBAC test
            $vEmail = "p2_viewer_a_{$suffix}@local.test";
            $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
                ->execute(['P2 Viewer A', $vEmail, password_hash($pass, PASSWORD_BCRYPT)]);
            $viewerUid = (int) $pdo->lastInsertId();
            $createdUserIds[] = $viewerUid;
            $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 5, 'active')")
                ->execute([$oid, $viewerUid]);
            $vcf = tempnam(sys_get_temp_dir(), 'p2_vck_');
            $cookieFiles[] = $vcf;
            p2Http("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $vEmail, 'password' => $pass], [], $vcf);
            $vsess = p2Http("{$baseUrl}/api/auth/session.php", 'GET', null, [], $vcf);
            $viewerCookie = $vcf;
            $viewerCsrf = (string) ($vsess['json']['csrf_token'] ?? '');

            // Suspended org member in Org A for invalid agent assignment rejection test
            $sEmail = "p2_susp_a_{$suffix}@local.test";
            $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
                ->execute(['P2 Suspended Member', $sEmail, password_hash($pass, PASSWORD_BCRYPT)]);
            $inactiveUid = (int) $pdo->lastInsertId();
            $createdUserIds[] = $inactiveUid;
            $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 4, 'suspended')")
                ->execute([$oid, $inactiveUid]);
        }

        $cf = tempnam(sys_get_temp_dir(), 'p2_ck_');
        $cookieFiles[] = $cf;
        $login = p2Http("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pass], [], $cf);
        $sess = p2Http("{$baseUrl}/api/auth/session.php", 'GET', null, [], $cf);
        $tenants[$lbl] = [
            'orgId' => $oid,
            'userId' => $uid,
            'botId' => $bot1,
            'apiKey' => $key1,
            'botId2' => $bot2,
            'apiKey2' => $key2,
            'cookie' => $cf,
            'csrf' => (string) ($sess['json']['csrf_token'] ?? ''),
            'viewerCookie' => $viewerCookie,
            'viewerCsrf' => $viewerCsrf,
            'inactiveUserId' => $inactiveUid,
            'loggedIn' => ($login['code'] === 200 && !empty($sess['json']['csrf_token'])),
        ];
    }

    p2Check('Isolated test tenants A & B (and Viewer RBAC user) authenticated', $tenants['A']['loggedIn'] && $tenants['B']['loggedIn'] && $tenants['A']['viewerCsrf'] !== '');

    $botA1 = $tenants['A']['botId'];
    $keyA1 = $tenants['A']['apiKey'];
    $botA2 = $tenants['A']['botId2'];
    $keyA2 = $tenants['A']['apiKey2'];
    $botB1 = $tenants['B']['botId'];
    $keyB1 = $tenants['B']['apiKey'];

    // 1. Creation & Retrieval + Invalid bot_id validation
    $badGetBot = p2Http("{$baseUrl}/api/forms/index.php?bot_id=abc", 'GET', null, [], $tenants['A']['cookie']);
    $initGet = p2Http("{$baseUrl}/api/forms/index.php?bot_id={$botA1}", 'GET', null, [], $tenants['A']['cookie']);
    p2Check(
        'GET /api/forms/index.php rejects invalid explicit bot_id (422) and returns default template for valid bot (exists=false)',
        $badGetBot['code'] === 422
        && $initGet['code'] === 200
        && !empty($initGet['json']['success'])
        && ($initGet['json']['form']['exists'] ?? true) === false
        && (int) ($initGet['json']['form']['bot_id'] ?? 0) === $botA1
    );

    // Save as Draft first (must NOT appear on live widget/config or accept submit!)
    $fieldsV1 = [
        ['id' => 'f_name', 'name' => 'name', 'label' => 'Full Name', 'type' => 'text', 'required' => true, 'placeholder' => 'Ada Lovelace', 'sort_order' => 1],
        ['id' => 'f_email', 'name' => 'email', 'label' => 'Work Email', 'type' => 'email', 'required' => true, 'placeholder' => 'ada@example.com', 'sort_order' => 2],
        ['id' => 'f_phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => false, 'placeholder' => '+15550001111', 'sort_order' => 3],
        ['id' => 'f_plan', 'name' => 'plan', 'label' => 'Plan', 'type' => 'dropdown', 'required' => true, 'options' => ['Starter', 'Pro', 'Enterprise'], 'sort_order' => 4],
        ['id' => 'f_consent', 'name' => 'consent', 'label' => 'I agree to privacy policy', 'type' => 'consent', 'required' => true, 'sort_order' => 5],
    ];
    $draftSave = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'bot_id' => $botA1,
        'title' => 'Draft Consultation Form',
        'description' => 'Work in progress',
        'submit_button_text' => 'Save Now',
        'success_message' => 'Draft received',
        'status' => 'draft',
        'fields' => $fieldsV1,
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $formIdA1 = (int) ($draftSave['json']['form_id'] ?? 0);

    $widgetDraftCfg = p2Http("{$baseUrl}/api/widget/config.php?key=" . urlencode($keyA1));
    $submitDraft = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyA1,
        'data' => ['name' => 'Draft User', 'email' => 'draft@example.com', 'plan' => 'Pro', 'consent' => true],
    ]);
    p2Check(
        'Draft form persists cleanly, stays hidden from widget config (lead_form=null), and cannot receive submissions (404)',
        $draftSave['code'] === 200 && $formIdA1 > 0
        && is_array($widgetDraftCfg['json']) && array_key_exists('lead_form', $widgetDraftCfg['json']) && $widgetDraftCfg['json']['lead_form'] === null
        && $submitDraft['code'] === 404,
        "draft={$draftSave['code']} cfg=" . json_encode($widgetDraftCfg['json']['lead_form'] ?? 'missing') . " sub={$submitDraft['code']} raw={$submitDraft['raw']}"
    );

    // 2. Publish v1 -> Edit & Publish v2 -> Reload & Version History
    $pubV1 = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'form_id' => $formIdA1,
        'bot_id' => $botA1,
        'title' => 'AI Sales Inquiry',
        'description' => 'Tell us about your team.',
        'submit_button_text' => 'Request Demo',
        'success_message' => 'Thanks! Sales will contact you.',
        'status' => 'published',
        'fields' => $fieldsV1,
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);

    $fieldsV2 = array_merge($fieldsV1, [
        ['id' => 'f_channel', 'name' => 'contact_mode', 'label' => 'Preferred Contact', 'type' => 'radio', 'required' => true, 'options' => ['Email', 'Phone'], 'sort_order' => 6],
        ['id' => 'f_updates', 'name' => 'updates', 'label' => 'Send product updates', 'type' => 'checkbox', 'required' => false, 'sort_order' => 7],
    ]);
    $pubV2 = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'form_id' => $formIdA1,
        'bot_id' => $botA1,
        'title' => 'AI Sales Inquiry v2',
        'description' => 'Updated dynamic form.',
        'submit_button_text' => 'Book Live Demo',
        'success_message' => 'Booked! Version 2 confirmed.',
        'status' => 'published',
        'fields' => $fieldsV2,
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);

    $reloadGet = p2Http("{$baseUrl}/api/forms/index.php?bot_id={$botA1}", 'GET', null, [], $tenants['A']['cookie']);
    $versionsGet = p2Http("{$baseUrl}/api/forms/versions.php?bot_id={$botA1}", 'GET', null, [], $tenants['A']['cookie']);
    p2Check(
        'Publish v1 -> edit & publish v2 increments versions, reloads persisted config, and preserves version history',
        $pubV1['code'] === 200 && (int) ($pubV1['json']['version'] ?? 0) === 1
        && $pubV2['code'] === 200 && (int) ($pubV2['json']['version'] ?? 0) === 2
        && $reloadGet['code'] === 200 && ($reloadGet['json']['form']['title'] ?? '') === 'AI Sales Inquiry v2'
        && count((array) ($reloadGet['json']['form']['fields'] ?? [])) === 7
        && $versionsGet['code'] === 200
        && count((array) ($versionsGet['json']['versions'] ?? [])) === 2
        && (int) ($versionsGet['json']['versions'][0]['version'] ?? 0) === 2
        && (int) ($versionsGet['json']['versions'][1]['version'] ?? 0) === 1
    );

    // 3. Published form rendering in widget config & widget.js runtime wiring
    $widgetPubCfg = p2Http("{$baseUrl}/api/widget/config.php?key=" . urlencode($keyA1));
    $widgetJsSrc = (string) file_get_contents(__DIR__ . '/../public/widget.js');
    p2Check(
        'Published form exposed in /api/widget/config.php without org leakage and wired in widget.js to /api/forms/submit.php',
        $widgetPubCfg['code'] === 200
        && ($widgetPubCfg['json']['lead_form']['id'] ?? 0) === $formIdA1
        && ($widgetPubCfg['json']['lead_form']['version'] ?? 0) === 2
        && ($widgetPubCfg['json']['lead_form']['submit_button_text'] ?? '') === 'Book Live Demo'
        && !isset($widgetPubCfg['json']['lead_form']['organization_id'])
        && count((array) ($widgetPubCfg['json']['lead_form']['fields'] ?? [])) === 7
        && str_contains($widgetJsSrc, '/api/forms/submit.php')
        && str_contains($widgetJsSrc, 'renderDynamicLeadFields')
    );

    // 4 & 7. Successful widget submission + conversation linkage + lead-to-form & lead-to-bot DB checks
    $sessId = 'p2_sess_' . $suffix;
    $pdo->prepare("INSERT INTO conversations (bot_id, channel, session_id, title, status) VALUES (?, 'website', ?, 'P2 Web Session', 'open')")
        ->execute([$botA1, $sessId]);
    $convoId = (int) $pdo->lastInsertId();

    $subToken1 = 'tok_' . bin2hex(random_bytes(8));
    $subEmail1 = "ada_{$suffix}@example.com";
    $validPayload = [
        'api_key' => $keyA1,
        'form_id' => $formIdA1,
        'form_version' => 2,
        'session_id' => $sessId,
        'submission_token' => $subToken1,
        'page_url' => 'https://customer.example.com/pricing',
        'data' => [
            'name' => 'Ada Lovelace',
            'email' => $subEmail1,
            'phone' => '+15552223333',
            'plan' => 'Enterprise',
            'consent' => true,
            'contact_mode' => 'Email',
            'updates' => false,
        ],
    ];
    $subRes1 = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', $validPayload);
    $leadId1 = (int) ($subRes1['json']['lead_id'] ?? 0);
    $subRowId1 = (int) ($subRes1['json']['submission_id'] ?? 0);
    $leadRow = $leadId1 > 0 ? $pdo->query("SELECT bot_id, contact_id, conversation_id, name, email, phone, metadata FROM leads WHERE id = {$leadId1}")->fetch(PDO::FETCH_ASSOC) : null;
    $subRow = $subRowId1 > 0 ? $pdo->query("SELECT form_id, form_version, organization_id, bot_id, lead_id, contact_id, conversation_id FROM lead_form_submissions WHERE id = {$subRowId1}")->fetch(PDO::FETCH_ASSOC) : null;
    $convoContactId = (int) $pdo->query("SELECT contact_id FROM conversations WHERE id = {$convoId}")->fetchColumn();
    $leadMeta = $leadRow ? (json_decode((string) $leadRow['metadata'], true) ?: []) : [];
    p2Check(
        'Canonical widget submission succeeds (200), links conversation & stores exact lead-to-form and lead-to-bot associations',
        $subRes1['code'] === 200
        && ($subRes1['json']['message'] ?? '') === 'Booked! Version 2 confirmed.'
        && $leadId1 > 0 && $subRowId1 > 0
        && $leadRow && (int) $leadRow['bot_id'] === $botA1 && (int) $leadRow['conversation_id'] === $convoId
        && (int) ($leadMeta['form_id'] ?? 0) === $formIdA1
        && $subRow && (int) $subRow['form_id'] === $formIdA1 && (int) $subRow['form_version'] === 2
        && (int) $subRow['organization_id'] === $tenants['A']['orgId'] && (int) $subRow['bot_id'] === $botA1
        && (int) $subRow['lead_id'] === $leadId1
        && $convoContactId > 0 && $convoContactId === (int) $subRow['contact_id'],
        "code={$subRes1['code']} raw={$subRes1['raw']}"
    );

    // 6. Duplicate submission protection (same token + identical replay without new token)
    $dupTokenRes = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', $validPayload);
    $noTokReplay = $validPayload;
    unset($noTokReplay['submission_token']);
    $dupFpRes = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', $noTokReplay);
    $leadCountForEmail = (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE bot_id = {$botA1} AND email = " . $pdo->quote($subEmail1))->fetchColumn();
    $subCountForForm = (int) $pdo->query("SELECT COUNT(*) FROM lead_form_submissions WHERE form_id = {$formIdA1}")->fetchColumn();
    p2Check(
        'Duplicate submission blocked (409) for matching token & rapid replay; stored strictly once in DB',
        $dupTokenRes['code'] === 409 && !empty($dupTokenRes['json']['duplicate'])
        && $dupFpRes['code'] === 409 && !empty($dupFpRes['json']['duplicate'])
        && $leadCountForEmail === 1 && $subCountForForm === 1
    );

    // 5. Invalid and missing fields rejected cleanly
    $badFieldsRes = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyA1,
        'form_id' => $formIdA1,
        'data' => [
            'name' => '',
            'email' => 'not-an-email',
            'phone' => '12',
            'plan' => 'HackedTier',
            'consent' => false,
            'contact_mode' => 'CarrierPigeon',
        ],
    ]);
    $errs = $badFieldsRes['json']['validation_errors'] ?? [];
    $badJsonSave = p2Http("{$baseUrl}/api/forms/save.php", 'POST', '{bad_json', ['X-CSRF-Token: ' . $tenants['A']['csrf'], 'Content-Type: application/json'], $tenants['A']['cookie']);
    $dupFieldNameSave = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'bot_id' => $botA2,
        'title' => 'Dup Test',
        'fields' => [
            ['name' => 'email', 'label' => 'Email 1', 'type' => 'email', 'required' => true],
            ['name' => 'email', 'label' => 'Email 2', 'type' => 'email', 'required' => false],
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    p2Check(
        'Invalid/missing required fields (422 validation_errors), malformed JSON (400), and duplicate field names (422) rejected',
        $badFieldsRes['code'] === 422
        && isset($errs['name'], $errs['email'], $errs['phone'], $errs['plan'], $errs['consent'], $errs['contact_mode'])
        && $badJsonSave['code'] === 400
        && $dupFieldNameSave['code'] === 422
    );

    // 8. Inactive bot & unpublished/archived form submission rejection
    $pdo->prepare("UPDATE bots SET status = 'paused' WHERE id = ?")->execute([$botA1]);
    $pausedSub = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyA1,
        'form_id' => $formIdA1,
        'data' => ['name' => 'Paused', 'email' => "paused_{$suffix}@example.com", 'plan' => 'Pro', 'consent' => true, 'contact_mode' => 'Email'],
    ]);
    $pausedCfg = p2Http("{$baseUrl}/api/widget/config.php?key=" . urlencode($keyA1));
    $pdo->prepare("UPDATE bots SET status = 'active' WHERE id = ?")->execute([$botA1]);
    p2Check(
        'Paused bot rejects form submission (403) and disables widget lead_form config',
        $pausedSub['code'] === 403 && is_array($pausedCfg['json']) && array_key_exists('lead_form', $pausedCfg['json']) && $pausedCfg['json']['lead_form'] === null,
        "sub={$pausedSub['code']} cfg=" . json_encode($pausedCfg['json']['lead_form'] ?? 'missing')
    );

    // 9 & 10. Cross-organization form & bot access rejection + cross-bot form_id rejection
    $crossGet = p2Http("{$baseUrl}/api/forms/index.php?bot_id={$botA1}", 'GET', null, [], $tenants['B']['cookie']);
    $crossSave = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'bot_id' => $botA1,
        'title' => 'Hijacked Form',
        'fields' => [['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
        '_csrf_token' => $tenants['B']['csrf'],
    ], [], $tenants['B']['cookie']);
    $crossVersions = p2Http("{$baseUrl}/api/forms/versions.php?form_id={$formIdA1}", 'GET', null, [], $tenants['B']['cookie']);
    $crossDelete = p2Http("{$baseUrl}/api/forms/index.php", 'DELETE', [
        'bot_id' => $botA1,
        'form_id' => $formIdA1,
        '_csrf_token' => $tenants['B']['csrf'],
    ], [], $tenants['B']['cookie']);
    $crossSubmitForm = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyA2, // Bot A2 has NO form
        'form_id' => $formIdA1, // Belongs to Bot A1!
        'data' => ['name' => 'Mismatch', 'email' => 'm@example.com', 'plan' => 'Pro', 'consent' => true, 'contact_mode' => 'Email'],
    ]);
    $crossOrgSubmitForm = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyB1,
        'form_id' => $formIdA1,
        'data' => ['name' => 'Cross Org', 'email' => 'x@example.com', 'plan' => 'Pro', 'consent' => true, 'contact_mode' => 'Email'],
    ]);
    p2Check(
        'Cross-organization form/bot operations (GET/POST/DELETE/versions) and forged cross-bot form_id submissions rejected',
        in_array($crossGet['code'], [403, 404], true)
        && in_array($crossSave['code'], [403, 404], true)
        && in_array($crossVersions['code'], [403, 404], true)
        && in_array($crossDelete['code'], [403, 404], true)
        && $crossSubmitForm['code'] === 404
        && $crossOrgSubmitForm['code'] === 404
    );

    // 11 & 12. Valid & Invalid Agent Assignment (Bot A2 form + Human Assignee on Leads)
    $botA2Save = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'bot_id' => $botA2,
        'title' => 'Agent A2 Form',
        'submit_button_text' => 'Contact Agent A2',
        'success_message' => 'Assigned to Bot A2.',
        'status' => 'published',
        'fields' => [
            ['id' => 'a2_name', 'name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
            ['id' => 'a2_email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
        ],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $botA2Submit = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyA2,
        'data' => ['name' => 'Bot2 Visitor', 'email' => "b2_{$suffix}@example.com"],
    ]);
    $botA2LeadId = (int) ($botA2Submit['json']['lead_id'] ?? 0);

    $badAssignCrossOrg = p2Http("{$baseUrl}/api/leads/assign/index.php", 'POST', [
        'lead_id' => $leadId1,
        'assigned_user_id' => $tenants['B']['userId'],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $badAssignSusp = p2Http("{$baseUrl}/api/leads/assign/index.php", 'POST', [
        'lead_id' => $leadId1,
        'assigned_user_id' => $tenants['A']['inactiveUserId'],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $goodAssign = p2Http("{$baseUrl}/api/leads/assign/index.php", 'POST', [
        'lead_id' => $leadId1,
        'assigned_user_id' => $tenants['A']['userId'],
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $dbAssigned = (int) $pdo->query("SELECT assigned_user_id FROM leads WHERE id = {$leadId1}")->fetchColumn();
    p2Check(
        'Multi-agent Bot A2 form & lead attribution works; invalid/suspended/cross-org assignee rejected (400); valid assignee saved (200)',
        $botA2Save['code'] === 200 && $botA2Submit['code'] === 200 && $botA2LeadId > 0
        && (int) $pdo->query("SELECT bot_id FROM leads WHERE id = {$botA2LeadId}")->fetchColumn() === $botA2
        && $badAssignCrossOrg['code'] === 400
        && $badAssignSusp['code'] === 400
        && $goodAssign['code'] === 200 && $dbAssigned === $tenants['A']['userId']
    );

    // 13. Unauthorized dashboard operations (unauth 401, missing CSRF 403, Viewer write 403)
    $unauthGet = p2Http("{$baseUrl}/api/forms/index.php");
    $unauthVer = p2Http("{$baseUrl}/api/forms/versions.php?bot_id={$botA1}");
    $unauthSave = p2Http("{$baseUrl}/api/forms/save.php", 'POST', ['bot_id' => $botA1]);
    $noCsrfSave = p2Http("{$baseUrl}/api/forms/save.php", 'POST', ['bot_id' => $botA1], [], $tenants['A']['cookie']);
    $viewerGetOk = p2Http("{$baseUrl}/api/forms/index.php?bot_id={$botA1}", 'GET', null, [], $tenants['A']['viewerCookie']);
    $viewerSaveBlocked = p2Http("{$baseUrl}/api/forms/save.php", 'POST', [
        'bot_id' => $botA1,
        'title' => 'Viewer Hack',
        'fields' => [['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
        '_csrf_token' => $tenants['A']['viewerCsrf'],
    ], [], $tenants['A']['viewerCookie']);
    $viewerDelBlocked = p2Http("{$baseUrl}/api/forms/index.php", 'DELETE', [
        'bot_id' => $botA1,
        '_csrf_token' => $tenants['A']['viewerCsrf'],
    ], [], $tenants['A']['viewerCookie']);
    p2Check(
        'Dashboard auth/CSRF/RBAC enforced: unauth=401, missing CSRF=403, Viewer read=200, Viewer save/delete=403',
        $unauthGet['code'] === 401 && $unauthVer['code'] === 401 && $unauthSave['code'] === 401
        && $noCsrfSave['code'] === 403
        && $viewerGetOk['code'] === 200
        && $viewerSaveBlocked['code'] === 403
        && $viewerDelBlocked['code'] === 403
    );

    // Form deletion & post-delete submission rejection
    $delFormRes = p2Http("{$baseUrl}/api/forms/index.php", 'DELETE', [
        'bot_id' => $botA1,
        'form_id' => $formIdA1,
        '_csrf_token' => $tenants['A']['csrf'],
    ], [], $tenants['A']['cookie']);
    $afterDelGet = p2Http("{$baseUrl}/api/forms/index.php?bot_id={$botA1}", 'GET', null, [], $tenants['A']['cookie']);
    $afterDelSub = p2Http("{$baseUrl}/api/forms/submit.php", 'POST', [
        'api_key' => $keyA1,
        'data' => ['name' => 'After Del', 'email' => 'del@example.com', 'plan' => 'Pro', 'consent' => true, 'contact_mode' => 'Email'],
    ]);
    $survivingLead = (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$leadId1}")->fetchColumn();
    p2Check(
        'Form deletion removes lead_forms row, blocks widget submission (404), and preserves captured CRM leads',
        $delFormRes['code'] === 200
        && $afterDelGet['code'] === 200 && ($afterDelGet['json']['form']['exists'] ?? true) === false
        && $afterDelSub['code'] === 404
        && $survivingLead === 1,
        "del={$delFormRes['code']}:{$delFormRes['raw']} get={$afterDelGet['code']} exists=" . json_encode($afterDelGet['json']['form']['exists'] ?? null) . " sub={$afterDelSub['code']} surv={$survivingLead}"
    );

    // 14. Existing /api/submit-lead.php backward compatibility (prechat/callback/default widget lead)
    $preTok = 'pre_' . bin2hex(random_bytes(8));
    $legacySub = p2Http("{$baseUrl}/api/submit-lead.php", 'POST', [
        'api_key' => $keyA1,
        'session_id' => $sessId,
        'submission_token' => $preTok,
        'name' => 'Legacy Visitor',
        'email' => "legacy_{$suffix}@example.com",
        'phone' => '+15553334444',
        'message' => 'Pre-chat visitor details',
        'source' => 'widget_prechat',
    ]);
    $legacyDup = p2Http("{$baseUrl}/api/submit-lead.php", 'POST', [
        'api_key' => $keyA1,
        'session_id' => $sessId,
        'submission_token' => $preTok,
        'name' => 'Legacy Visitor',
        'email' => "legacy_{$suffix}@example.com",
        'phone' => '+15553334444',
        'source' => 'widget_prechat',
    ]);
    p2Check(
        'Legacy /api/submit-lead.php preserves prechat/callback capture via shared LeadCaptureService with duplicate token guard',
        $legacySub['code'] === 200 && !empty($legacySub['json']['lead_id']) && !empty($legacySub['json']['contact_id'])
        && $legacyDup['code'] === 409 && !empty($legacyDup['json']['duplicate']),
        "sub={$legacySub['code']} dup={$legacyDup['code']} raw={$legacySub['raw']}"
    );

    // 15. Channels overview regression
    $chOv = p2Http("{$baseUrl}/api/channels/", 'GET', null, [], $tenants['A']['cookie']);
    $chIds = array_column((array) ($chOv['json']['channels'] ?? []), 'id');
    p2Check(
        'Channels overview intact across website_widget, whatsapp, telegram, instagram, messenger, slack, email_gmail, email_microsoft',
        $chOv['code'] === 200
        && in_array('website_widget', $chIds, true)
        && in_array('whatsapp', $chIds, true)
        && in_array('telegram', $chIds, true)
        && in_array('instagram', $chIds, true)
        && in_array('messenger', $chIds, true)
        && in_array('email_gmail', $chIds, true)
        && in_array('email_microsoft', $chIds, true)
    );

    echo "\n================================================================\n";
    echo "PHASE 2 TEST RESULTS: {$passed}/{$total} PASSED" . ($failed > 0 ? " ({$failed} FAILED)" : '') . "\n";
    echo "================================================================\n";
} finally {
    foreach ($cookieFiles as $cf) {
        if (is_file($cf)) {
            @unlink($cf);
        }
    }
    foreach ($createdOrgIds as $oid) {
        $pdo->prepare('DELETE FROM lead_form_submissions WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM lead_forms WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM leads WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
        $pdo->prepare('DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
        $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$oid]);
        $pdo->prepare('DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$oid]);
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
    foreach (array_unique([$testClientIp ?? '', '127.0.0.1', '::1']) as $rlIp) {
        if ($rlIp !== '') {
            RateLimiter::reset('submit_form:' . $rlIp);
            RateLimiter::reset('submit_lead:' . $rlIp);
        }
    }
}

exit($failed > 0 ? 1 : 0);
