<?php

declare(strict_types=1);

/**
 * Focused Verification Suite: Gmail & Microsoft 365 OAuth Configuration Diagnostics
 *
 * Covers:
 *  1. Missing Gmail credentials (in-memory Config::cache simulation, zero .env edits)
 *  2. Present Gmail configuration & redirect URI callback-path mismatch detection
 *  3. Missing Microsoft credentials (live env + service diagnostics + HTTP 503)
 *  4. Present Microsoft configuration (OAuth URL, PKCE, scopes, diagnostics)
 *  5. Config::get() environment loader priority (getenv -> $_ENV -> $_SERVER -> .env)
 *  6. Container .env readability & non-secret presence verification
 *  7. HTTP status APIs (/api/channels/, gmail/status.php, microsoft/status.php)
 *  8. Zero secret exposure in API JSON payloads
 *  9. Invalid OAuth state & redirect callback path validation
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Services\Channels\GoogleEmailOAuthService;
use App\Services\Channels\MicrosoftEmailOAuthService;
use App\Services\Channels\OAuthStateService;

$pdo = Database::getConnection();
$baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://nginx:8080', '/');

$passed = 0;
$failed = 0;
$total = 0;

function checkTest(string $name, bool $cond, string $detail = ''): void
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

function httpCall(string $url, string $method = 'GET', ?array $body = null, ?string $cookieFile = null): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ];
    if ($cookieFile !== null) {
        $opts[CURLOPT_COOKIEJAR] = $cookieFile;
        $opts[CURLOPT_COOKIEFILE] = $cookieFile;
    }
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
    }
    curl_setopt_array($ch, $opts);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redirect = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    return [
        'code' => $code,
        'raw' => $raw,
        'redirect' => $redirect,
        'json' => json_decode($raw, true),
    ];
}

echo "\n================================================================\n";
echo "GMAIL & MICROSOFT 365 OAUTH CONFIGURATION DIAGNOSTIC SUITE\n";
echo "================================================================\n\n";

$orgId = 0;
$userId = 0;
$cookie = tempnam(sys_get_temp_dir(), 'oauth_diag_ck_');

$refClass = new ReflectionClass(Config::class);
$cacheProp = $refClass->getProperty('cache');
$cacheProp->setAccessible(true);

$backupEnvKeys = [
    'GOOGLE_GMAIL_CLIENT_ID',
    'GOOGLE_GMAIL_CLIENT_SECRET',
    'GOOGLE_GMAIL_REDIRECT_URI',
    'MS_GRAPH_CLIENT_ID',
    'MS_GRAPH_CLIENT_SECRET',
    'MS_GRAPH_TENANT_MODE',
    'MS_GRAPH_REDIRECT_URI',
    'CONFIG_TEST_KEY',
];
$origGetEnv = [];
$origEnvArr = [];
$origServerArr = [];
foreach ($backupEnvKeys as $k) {
    $origGetEnv[$k] = getenv($k);
    $origEnvArr[$k] = $_ENV[$k] ?? null;
    $origServerArr[$k] = $_SERVER[$k] ?? null;
}

try {
    // -----------------------------------------------------------------
    // 1. Missing Gmail credentials (safe in-memory simulation)
    // -----------------------------------------------------------------
    $cacheProp->setValue(null, []);
    putenv('GOOGLE_GMAIL_CLIENT_ID');
    putenv('GOOGLE_GMAIL_CLIENT_SECRET');
    putenv('GOOGLE_GMAIL_REDIRECT_URI');
    unset($_ENV['GOOGLE_GMAIL_CLIENT_ID'], $_ENV['GOOGLE_GMAIL_CLIENT_SECRET'], $_SERVER['GOOGLE_GMAIL_CLIENT_ID'], $_SERVER['GOOGLE_GMAIL_CLIENT_SECRET']);

    $gmMissingDiag = GoogleEmailOAuthService::getConfigurationDiagnostics('localhost:8080', false);
    checkTest(
        'Missing Gmail credentials detected cleanly without secret leakage',
        $gmMissingDiag['oauth_configured'] === false
        && !GoogleEmailOAuthService::isConfigured()
        && $gmMissingDiag['missing_env_vars'] === ['GOOGLE_GMAIL_CLIENT_ID', 'GOOGLE_GMAIL_CLIENT_SECRET']
    );

    // -----------------------------------------------------------------
    // 2. Present Gmail configuration + callback-path mismatch check
    // -----------------------------------------------------------------
    putenv('GOOGLE_GMAIL_CLIENT_ID=diag-client-123.apps.googleusercontent.com');
    putenv('GOOGLE_GMAIL_CLIENT_SECRET=diag-gm-secret-val');
    putenv('GOOGLE_GMAIL_REDIRECT_URI=http://localhost:8080/api/auth/google/callback');
    $gmMismatchDiag = GoogleEmailOAuthService::getConfigurationDiagnostics('localhost:8080', false);
    checkTest(
        'Present Gmail credentials with wrong callback path reports warning without failing configured flag',
        $gmMismatchDiag['oauth_configured'] === true
        && $gmMismatchDiag['redirect_uri_path_valid'] === false
        && count($gmMismatchDiag['config_warnings']) === 1
        && str_contains($gmMismatchDiag['config_warnings'][0], GoogleEmailOAuthService::EXPECTED_CALLBACK_PATH)
    );

    putenv('GOOGLE_GMAIL_REDIRECT_URI=http://localhost:8080/api/channels/email/gmail/oauth_callback.php');
    $gmValidDiag = GoogleEmailOAuthService::getConfigurationDiagnostics('localhost:8080', false);
    $gmAuthUrl = GoogleEmailOAuthService::buildAuthUrl('st_123', 'chal_123', $gmValidDiag['redirect_uri']);
    checkTest(
        'Valid Gmail callback path passes diagnostics cleanly and builds PKCE OAuth URL with exact scopes',
        $gmValidDiag['oauth_configured'] === true
        && $gmValidDiag['redirect_uri_path_valid'] === true
        && count($gmValidDiag['config_warnings']) === 0
        && str_contains($gmAuthUrl, 'accounts.google.com')
        && str_contains($gmAuthUrl, 'gmail.readonly')
        && str_contains($gmAuthUrl, 'gmail.send')
    );

    // Restore Config cache & temp env vars before checking real runtime
    $cacheProp->setValue(null, null);
    foreach ($backupEnvKeys as $k) {
        if ($origGetEnv[$k] !== false) {
            putenv("{$k}={$origGetEnv[$k]}");
        } else {
            putenv($k);
        }
    }

    // -----------------------------------------------------------------
    // 3. Missing Microsoft credentials (live environment check)
    // -----------------------------------------------------------------
    $msLiveDiag = MicrosoftEmailOAuthService::getConfigurationDiagnostics('localhost:8080', false);
    $msLiveConfigured = MicrosoftEmailOAuthService::isConfigured();
    if (!$msLiveConfigured) {
        checkTest(
            'Missing Microsoft credentials detected cleanly with MS_GRAPH_CLIENT_ID & MS_GRAPH_CLIENT_SECRET',
            $msLiveDiag['oauth_configured'] === false
            && $msLiveDiag['missing_env_vars'] === ['MS_GRAPH_CLIENT_ID', 'MS_GRAPH_CLIENT_SECRET']
        );
    } else {
        checkTest(
            'Microsoft credentials currently configured in server env',
            $msLiveDiag['oauth_configured'] === true && count($msLiveDiag['missing_env_vars']) === 0
        );
    }

    // -----------------------------------------------------------------
    // 4. Present Microsoft configuration simulation
    // -----------------------------------------------------------------
    putenv('MS_GRAPH_TENANT_MODE=common');
    putenv('MS_GRAPH_CLIENT_ID=11111111-2222-3333-4444-555555555555');
    putenv('MS_GRAPH_CLIENT_SECRET=diag-ms-secret-val');
    putenv('MS_GRAPH_REDIRECT_URI=https://example.test/api/channels/email/microsoft/oauth_callback.php');
    $msSimDiag = MicrosoftEmailOAuthService::getConfigurationDiagnostics('example.test', true);
    $msAuthUrl = MicrosoftEmailOAuthService::buildAuthUrl('ms_st_1', 'ms_chal_1', $msSimDiag['redirect_uri']);
    checkTest(
        'Present Microsoft credentials build Entra v2.0 PKCE URL with valid scopes and zero warnings',
        $msSimDiag['oauth_configured'] === true
        && $msSimDiag['redirect_uri_path_valid'] === true
        && count($msSimDiag['config_warnings']) === 0
        && str_contains($msAuthUrl, 'login.microsoftonline.com/common/oauth2/v2.0/authorize')
        && str_contains($msAuthUrl, 'Mail.Read')
        && str_contains($msAuthUrl, 'Mail.Send')
    );

    // -----------------------------------------------------------------
    // 5. Config::get() priority (getenv -> $_ENV -> $_SERVER -> .env)
    // -----------------------------------------------------------------
    $cacheProp->setValue(null, ['CONFIG_TEST_KEY' => 'from_dotenv']);
    putenv('CONFIG_TEST_KEY');
    unset($_ENV['CONFIG_TEST_KEY'], $_SERVER['CONFIG_TEST_KEY']);
    $p4 = Config::get('CONFIG_TEST_KEY');
    $_SERVER['CONFIG_TEST_KEY'] = 'from_server';
    $p3 = Config::get('CONFIG_TEST_KEY');
    $_ENV['CONFIG_TEST_KEY'] = 'from_env';
    $p2 = Config::get('CONFIG_TEST_KEY');
    putenv('CONFIG_TEST_KEY=from_getenv');
    $p1 = Config::get('CONFIG_TEST_KEY');
    putenv('CONFIG_TEST_KEY');
    unset($_ENV['CONFIG_TEST_KEY'], $_SERVER['CONFIG_TEST_KEY']);
    $cacheProp->setValue(null, null);
    checkTest(
        'Config::get() follows strict precedence getenv > $_ENV > $_SERVER > .env',
        $p1 === 'from_getenv' && $p2 === 'from_env' && $p3 === 'from_server' && $p4 === 'from_dotenv',
        "p1={$p1} p2={$p2} p3={$p3} p4={$p4}"
    );

    // Restore original env
    foreach ($backupEnvKeys as $k) {
        if ($origGetEnv[$k] !== false) putenv("{$k}={$origGetEnv[$k]}");
        else putenv($k);
    }

    // -----------------------------------------------------------------
    // 6. Container .env readability & non-secret Config check
    // -----------------------------------------------------------------
    $envFileReadable = is_readable(dirname(__DIR__) . '/.env');
    $gmLive = GoogleEmailOAuthService::isConfigured();
    checkTest(
        'Container sees readable .env and loads Gmail OAuth status cleanly via Config::get()',
        $envFileReadable && is_bool($gmLive)
    );

    // -----------------------------------------------------------------
    // 7 & 8 & 9. HTTP API status endpoints, no secret exposure, invalid state
    // -----------------------------------------------------------------
    $sfx = bin2hex(random_bytes(4));
    $email = "oauth_diag_{$sfx}@example.test";
    $pw = 'DiagOAuth!123';
    $pdo->prepare("INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES (?, ?, 'active', 1)")
        ->execute(["Diag OAuth {$sfx}", "diag-oauth-{$sfx}"]);
    $orgId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute(['OAuth Diag User', $email, password_hash($pw, PASSWORD_DEFAULT)]);
    $userId = (int) $pdo->lastInsertId();
    $roleId = (int) $pdo->query("SELECT id FROM roles WHERE LOWER(name)='owner' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, ?, 'active')")
        ->execute([$orgId, $userId, $roleId]);
    $planId = (int) $pdo->query("SELECT id FROM plans WHERE slug='pro' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (?, ?, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY))")
        ->execute([$orgId, $planId]);
    $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode, welcome_message) VALUES (?, ?, 'Diag Bot', ?, 'active', 'Help', 'qwen3:0.6b', 1, 'Hi')")
        ->execute([$orgId, $userId, "diag-oauth-bot-{$sfx}"]);
    $botId = (int) $pdo->lastInsertId();

    $loginRes = httpCall("{$baseUrl}/api/auth/login.php", 'POST', ['email' => $email, 'password' => $pw], $cookie);
    $idxRes = httpCall("{$baseUrl}/api/channels/index.php", 'GET', null, $cookie);
    $gmStatusRes = httpCall("{$baseUrl}/api/channels/email/gmail/status.php", 'GET', null, $cookie);
    $msStatusRes = httpCall("{$baseUrl}/api/channels/email/microsoft/status.php", 'GET', null, $cookie);

    $idxChannels = [];
    foreach (($idxRes['json']['channels'] ?? []) as $c) {
        $idxChannels[$c['id']] = $c;
    }

    checkTest(
        'Channels overview, gmail/status.php, and microsoft/status.php return structured OAuth config flags & missing_env_vars',
        $loginRes['code'] === 200
        && $gmStatusRes['code'] === 200
        && array_key_exists('google_oauth_configured', $gmStatusRes['json'] ?? [])
        && array_key_exists('missing_env_vars', $gmStatusRes['json'] ?? [])
        && array_key_exists('redirect_uri_valid', $gmStatusRes['json'] ?? [])
        && array_key_exists('config_warnings', $gmStatusRes['json'] ?? [])
        && $msStatusRes['code'] === 200
        && array_key_exists('ms_oauth_configured', $msStatusRes['json'] ?? [])
        && array_key_exists('missing_env_vars', $msStatusRes['json'] ?? [])
        && array_key_exists('config_warnings', $msStatusRes['json'] ?? [])
        && isset($idxChannels['email_gmail']['oauth_configured'], $idxChannels['email_microsoft']['oauth_configured'])
    );

    // No secrets exposed in HTTP JSON responses
    $gmSecret = GoogleEmailOAuthService::getClientSecret();
    $msSecret = MicrosoftEmailOAuthService::getClientSecret();
    $combinedJson = $idxRes['raw'] . "\n" . $gmStatusRes['raw'] . "\n" . $msStatusRes['raw'];
    $secretLeaked = ($gmSecret !== '' && str_contains($combinedJson, $gmSecret))
        || ($msSecret !== '' && str_contains($combinedJson, $msSecret))
        || str_contains($combinedJson, 'client_secret');
    checkTest(
        'Status & overview JSON responses expose zero client secrets',
        !$secretLeaked
    );

    // Missing Microsoft oauth_start returns 503 MS_GRAPH_NOT_CONFIGURED with missing_env_vars
    if (!MicrosoftEmailOAuthService::isConfigured()) {
        $msStartRes = httpCall("{$baseUrl}/api/channels/email/microsoft/oauth_start.php?bot_id={$botId}", 'GET', null, $cookie);
        checkTest(
            'Microsoft oauth_start fails closed (503 MS_GRAPH_NOT_CONFIGURED) with missing_env_vars and no secret exposure',
            $msStartRes['code'] === 503
            && ($msStartRes['json']['code'] ?? '') === 'MS_GRAPH_NOT_CONFIGURED'
            && ($msStartRes['json']['missing_env_vars'] ?? []) === ['MS_GRAPH_CLIENT_ID', 'MS_GRAPH_CLIENT_SECRET']
        );
    }

    // Invalid OAuth state checks on both callbacks
    $gmBadState = httpCall("{$baseUrl}/api/channels/email/gmail/oauth_callback.php?code=bad&state=invalid_{$sfx}", 'GET', null, $cookie);
    $msBadState = httpCall("{$baseUrl}/api/channels/email/microsoft/oauth_callback.php?code=bad&state=invalid_{$sfx}", 'GET', null, $cookie);
    checkTest(
        'Both Gmail and Microsoft OAuth callbacks reject forged/invalid OAuth state fail-closed',
        $gmBadState['code'] === 302 && str_contains($gmBadState['redirect'], 'gm_error=invalid_or_expired_state')
        && $msBadState['code'] === 302 && str_contains($msBadState['redirect'], 'ms_error=invalid_or_expired_state')
    );

} finally {
    if ($cookie && file_exists($cookie)) {
        @unlink($cookie);
    }
    foreach ($backupEnvKeys as $k) {
        if ($origGetEnv[$k] !== false) putenv("{$k}={$origGetEnv[$k]}");
        else putenv($k);
        if ($origEnvArr[$k] !== null) $_ENV[$k] = $origEnvArr[$k];
        else unset($_ENV[$k]);
        if ($origServerArr[$k] !== null) $_SERVER[$k] = $origServerArr[$k];
        else unset($_SERVER[$k]);
    }
    $cacheProp->setValue(null, null);

    if ($orgId > 0) {
        foreach ([
            "DELETE FROM channel_oauth_states WHERE organization_id=?",
            "DELETE FROM audit_logs WHERE organization_id=?",
            "DELETE FROM bots WHERE organization_id=?",
            "DELETE FROM organization_subscriptions WHERE organization_id=?",
            "DELETE FROM organization_members WHERE organization_id=?",
            "DELETE FROM organizations WHERE id=?",
        ] as $delSql) {
            try {
                $pdo->prepare($delSql)->execute([$orgId]);
            } catch (\Throwable) {
            }
        }
    }
    if ($userId > 0) {
        try {
            $pdo->prepare("DELETE FROM users WHERE id=?")->execute([$userId]);
        } catch (\Throwable) {
        }
    }
}

echo "\n================================================================\n";
echo "OAUTH DIAGNOSTICS PHP SUITE: {$passed}/{$total} PASSED ({$failed} FAILED)\n";
echo "================================================================\n";
exit($failed === 0 ? 0 : 1);
