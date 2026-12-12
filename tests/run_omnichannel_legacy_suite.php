<?php

declare(strict_types=1);

/**
 * Isolated runner for legacy `tests/test_omnichannel_suite.js`:
 * Provisions a temporary local QA tenant/owner using environment variables
 * (never modifying customer records or hardcoding secrets), executes all 20
 * original assertions, and cleans up the temporary tenant on exit.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;

$pdo = Database::getConnection();
$suffix = bin2hex(random_bytes(5));
$testEmail = "qa_omnichannel_{$suffix}@local.test";
$testPassword = bin2hex(random_bytes(12)) . '!Aa1';

$orgId = 0;
$userId = 0;

try {
    $planId = (int) $pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn();
    if ($planId <= 0) {
        $planId = (int) $pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    }

    $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
        ->execute(["Legacy Omnichannel QA {$suffix}", "legacy-omni-qa-{$suffix}"]);
    $orgId = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute(['Legacy QA Owner', $testEmail, password_hash($testPassword, PASSWORD_BCRYPT)]);
    $userId = (int) $pdo->lastInsertId();

    $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
        ->execute([$orgId, $userId]);

    $pdo->prepare(
        "INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end)
         VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))"
    )->execute([$orgId, $planId]);

    $pdo->prepare(
        "INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode)
         VALUES (?, ?, ?, ?, 'active', 'Helpful QA bot.', 'qwen3:0.6b', 0)"
    )->execute([$orgId, $userId, "QA Omni Bot {$suffix}", "qa-omni-bot-{$suffix}"]);

    $baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080', '/');
    $scriptPath = __DIR__ . '/test_omnichannel_suite.js';

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $env = array_merge($_ENV, $_SERVER, [
        'TEST_BASE_URL' => $baseUrl,
        'OMNICHANNEL_TEST_EMAIL' => $testEmail,
        'OMNICHANNEL_TEST_PASSWORD' => $testPassword,
    ]);
    // Keep only scalar env entries for proc_open
    $cleanEnv = [];
    foreach ($env as $k => $v) {
        if (is_string($k) && (is_string($v) || is_int($v) || is_float($v))) {
            $cleanEnv[$k] = (string) $v;
        }
    }

    $cmd = 'node ' . escapeshellarg($scriptPath);
    $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__), $cleanEnv);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Failed to spawn node process.\n");
        exit(1);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($stdout !== '') {
        echo $stdout;
    }
    if ($stderr !== '') {
        fwrite(STDERR, $stderr);
    }
    exit($exitCode);
} finally {
    if ($orgId > 0) {
        $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM channel_webhook_events WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM channel_oauth_states WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$orgId]);
        $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$orgId]);
        $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$orgId]);
    }
    if ($userId > 0) {
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM login_history WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    }
}
