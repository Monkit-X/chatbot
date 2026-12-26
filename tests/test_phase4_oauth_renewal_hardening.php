<?php

declare(strict_types=1);

/**
 * Phase 4 Stage 4: OAuth Refresh & Webhook Renewal Hardening (G5 + G6) Verification Suite
 *
 * Uses mocked HTTP transport + isolated temporary org/bots/integrations/mailboxes
 * cleaned up in finally{}. Never calls external Google/Microsoft endpoints or modifies .env.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelMaintenanceService;
use App\Services\Channels\ChannelSchedulerService;
use App\Services\Channels\EmailOAuthRenewalPolicy;
use App\Services\Channels\GoogleEmailOAuthService;
use App\Services\Channels\MicrosoftEmailOAuthService;

putenv('APP_ENV=testing_mock');

$pdo = Database::getConnection();
$passed = 0;
$failed = 0;
$total = 0;

function s4Check(string $name, bool $cond, string $detail = ''): void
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

function isLockFree(PDO $pdo, string $lockName): bool
{
    $st = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
    $st->execute([$lockName]);
    return ((int) $st->fetchColumn()) === 1;
}

function restoreEnvVar(string $key, ?string $origVal): void
{
    if ($origVal === null) {
        putenv($key);
    } else {
        putenv($key . '=' . $origVal);
    }
}

$origEnv = [
    'OAUTH_REFRESH_BUFFER_SECONDS' => getenv('OAUTH_REFRESH_BUFFER_SECONDS') !== false ? (string) getenv('OAUTH_REFRESH_BUFFER_SECONDS') : null,
    'GOOGLE_GMAIL_CLIENT_ID' => getenv('GOOGLE_GMAIL_CLIENT_ID') !== false ? (string) getenv('GOOGLE_GMAIL_CLIENT_ID') : null,
    'GOOGLE_GMAIL_CLIENT_SECRET' => getenv('GOOGLE_GMAIL_CLIENT_SECRET') !== false ? (string) getenv('GOOGLE_GMAIL_CLIENT_SECRET') : null,
    'GOOGLE_PUBSUB_TOPIC' => getenv('GOOGLE_PUBSUB_TOPIC') !== false ? (string) getenv('GOOGLE_PUBSUB_TOPIC') : null,
    'MS_GRAPH_CLIENT_ID' => getenv('MS_GRAPH_CLIENT_ID') !== false ? (string) getenv('MS_GRAPH_CLIENT_ID') : null,
    'MS_GRAPH_CLIENT_SECRET' => getenv('MS_GRAPH_CLIENT_SECRET') !== false ? (string) getenv('MS_GRAPH_CLIENT_SECRET') : null,
];

$createdOrgIds = [];
$createdUserIds = [];
$createdRuntimeKeys = [];

try {
    echo "================================================================\n";
    echo "PHASE 4 STAGE 4: OAUTH REFRESH & RENEWAL HARDENING (G5 + G6)\n";
    echo "================================================================\n\n";

    $suffix = bin2hex(random_bytes(4));
    putenv('GOOGLE_GMAIL_CLIENT_ID=test-gm-client-' . $suffix);
    putenv('GOOGLE_GMAIL_CLIENT_SECRET=TestGmClientSecret_' . $suffix);
    putenv('GOOGLE_PUBSUB_TOPIC=projects/test-proj/topics/gm-topic-' . $suffix);
    putenv('MS_GRAPH_CLIENT_ID=test-ms-client-' . $suffix);
    putenv('MS_GRAPH_CLIENT_SECRET=TestMsClientSecret_' . $suffix);

    GoogleEmailOAuthService::setLockWaitSeconds(0);
    MicrosoftEmailOAuthService::setLockWaitSeconds(0);

    // Setup two isolated organizations, users, and bots
    $planId = (int) ($pdo->query("SELECT id FROM plans WHERE slug = 'pro' LIMIT 1")->fetchColumn() ?: 1);
    foreach (['A', 'B'] as $tag) {
        $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
            ->execute(["S4 {$tag} Org {$suffix}", "s4-{$tag}-{$suffix}"]);
        $oid = (int) $pdo->lastInsertId();
        $createdOrgIds[$tag] = $oid;

        $pdo->prepare("INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
            ->execute(["S4 {$tag} User", "s4_{$tag}_{$suffix}@example.test", password_hash('S4Pass123!', PASSWORD_BCRYPT)]);
        $uid = (int) $pdo->lastInsertId();
        $createdUserIds[$tag] = $uid;

        $pdo->prepare("INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (?, ?, 1, 'active')")
            ->execute([$oid, $uid]);
        $pdo->prepare("INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (?, ?, 'active', 'monthly', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 29 DAY))")
            ->execute([$oid, $planId]);
        $pdo->prepare("INSERT INTO bots (organization_id, user_id, name, slug, status, system_prompt, model, kb_only_mode) VALUES (?, ?, ?, ?, 'active', 'Test.', 'qwen3:0.6b', 0)")
            ->execute([$oid, $uid, "S4 {$tag} Bot", "s4-bot-{$tag}-{$suffix}"]);
    }

    $orgA = $createdOrgIds['A'];
    $orgB = $createdOrgIds['B'];
    $botA = (int) $pdo->query("SELECT id FROM bots WHERE organization_id = {$orgA} LIMIT 1")->fetchColumn();
    $botB = (int) $pdo->query("SELECT id FROM bots WHERE organization_id = {$orgB} LIMIT 1")->fetchColumn();

    // Create Gmail integrations (A1, A2) and Microsoft integrations (M1, M2)
    $gmIntA1 = ChannelIntegrationService::saveIntegration($pdo, $orgA, $botA, 'email_gmail', [
        'mailbox_email' => "gm_a1_{$suffix}@example.test",
        'access_token' => 'ya29.expired_a1_' . $suffix,
        'refresh_token' => 'gm_ref_tok_a1_' . $suffix,
    ], null, [
        'external_account_id' => 'gm_uid_a1_' . $suffix,
        'external_account_name' => "gm_a1_{$suffix}@example.test",
        'token_expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
        'refresh_after_at' => gmdate('Y-m-d H:i:s', time() - 120),
        'status' => 'active',
    ]);
    $gmMbA1 = ChannelEmailMailboxService::upsertMailbox($pdo, $orgA, $gmIntA1, $botA, 'email_gmail', 'gmail', "gm_a1_{$suffix}@example.test", 'gm_uid_a1_' . $suffix);

    $gmIntA2 = ChannelIntegrationService::saveIntegration($pdo, $orgB, $botB, 'email_gmail', [
        'mailbox_email' => "gm_b2_{$suffix}@example.test",
        'access_token' => 'ya29.expired_b2_' . $suffix,
        'refresh_token' => 'gm_ref_tok_b2_' . $suffix,
    ], null, [
        'external_account_id' => 'gm_uid_b2_' . $suffix,
        'external_account_name' => "gm_b2_{$suffix}@example.test",
        'token_expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
        'refresh_after_at' => gmdate('Y-m-d H:i:s', time() - 120),
        'status' => 'active',
    ]);
    $gmMbA2 = ChannelEmailMailboxService::upsertMailbox($pdo, $orgB, $gmIntA2, $botB, 'email_gmail', 'gmail', "gm_b2_{$suffix}@example.test", 'gm_uid_b2_' . $suffix);

    $msIntA1 = ChannelIntegrationService::saveIntegration($pdo, $orgA, $botA, 'email_microsoft', [
        'mailbox_email' => "ms_a1_{$suffix}@example.test",
        'access_token' => 'Ew_expired_ms1_' . $suffix,
        'refresh_token' => 'ms_ref_tok_a1_' . $suffix,
    ], null, [
        'external_account_id' => 'ms_oid_a1_' . $suffix,
        'external_account_name' => "ms_a1_{$suffix}@example.test",
        'token_expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
        'refresh_after_at' => gmdate('Y-m-d H:i:s', time() - 120),
        'status' => 'active',
    ]);
    $msMbA1 = ChannelEmailMailboxService::upsertMailbox($pdo, $orgA, $msIntA1, $botA, 'email_microsoft', 'microsoft', "ms_a1_{$suffix}@example.test", 'ms_oid_a1_' . $suffix, ['tenant_id' => 'common']);

    $msIntA2 = ChannelIntegrationService::saveIntegration($pdo, $orgB, $botB, 'email_microsoft', [
        'mailbox_email' => "ms_b2_{$suffix}@example.test",
        'access_token' => 'Ew_expired_ms2_' . $suffix,
        'refresh_token' => 'ms_ref_tok_b2_' . $suffix,
    ], null, [
        'external_account_id' => 'ms_oid_b2_' . $suffix,
        'external_account_name' => "ms_b2_{$suffix}@example.test",
        'token_expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
        'refresh_after_at' => gmdate('Y-m-d H:i:s', time() - 120),
        'status' => 'active',
    ]);
    $msMbA2 = ChannelEmailMailboxService::upsertMailbox($pdo, $orgB, $msIntA2, $botB, 'email_microsoft', 'microsoft', "ms_b2_{$suffix}@example.test", 'ms_oid_b2_' . $suffix, ['tenant_id' => 'common']);

    $createdRuntimeKeys = [
        EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA1),
        EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA2),
        EmailOAuthRenewalPolicy::oauthStateSettingKey('microsoft', $msIntA1),
        EmailOAuthRenewalPolicy::oauthStateSettingKey('microsoft', $msIntA2),
        EmailOAuthRenewalPolicy::renewalStateSettingKey('gmail', $gmMbA1),
        EmailOAuthRenewalPolicy::renewalStateSettingKey('gmail', $gmMbA2),
        EmailOAuthRenewalPolicy::renewalStateSettingKey('microsoft', $msMbA1),
        EmailOAuthRenewalPolicy::renewalStateSettingKey('microsoft', $msMbA2),
    ];

    // =========================================================================
    // GROUP A: OAUTH REFRESH LOCKING & TIMEOUT RELOAD SAFETY (G5.1)
    // =========================================================================
    echo "Group A. OAuth Refresh Locking & Timeout Safety\n";

    $gmRow = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1);
    $msRow = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1);
    $gmLockName = EmailOAuthRenewalPolicy::oauthLockName('gmail', $gmIntA1);
    $msLockName = EmailOAuthRenewalPolicy::oauthLockName('microsoft', $msIntA1);

    // 1. Acquire lock on holder session, attempt refresh on Worker 2 -> timeout prevents HTTP call & keeps expired failure safe
    $gmHttpCalls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$gmHttpCalls): array {
        $gmHttpCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'ya29.fresh_should_not_run', 'expires_in' => 3600])];
    });
    $holderPdo = Database::createFreshConnection();
    $h1 = EmailOAuthRenewalPolicy::acquireAdvisoryLock($holderPdo, $gmLockName, 0);
    $timeoutResExpired = GoogleEmailOAuthService::refreshAccessToken($pdo, $gmRow);
    // Simulate Worker 1 finishing its refresh in DB BEFORE releasing lock (or right before Worker 2 reloads)
    $pdo->prepare('UPDATE channel_integrations SET credentials = ?, token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3600 SECOND), health_status = "healthy" WHERE id = ?')
        ->execute([
            json_encode(\App\Security\CryptoService::encryptFields(['mailbox_email' => "gm_a1_{$suffix}@example.test", 'access_token' => 'ya29.sibling_valid_' . $suffix, 'refresh_token' => 'gm_ref_tok_a1_' . $suffix], ChannelIntegrationService::SECRET_CREDENTIAL_FIELDS)),
            $gmIntA1,
        ]);
    $timeoutResReused = GoogleEmailOAuthService::refreshAccessToken($pdo, $gmRow);
    // Timeout process MUST NOT have released holderPdo's lock!
    $holderStillOwns = ((int) $holderPdo->query("SELECT IS_USED_LOCK(" . $holderPdo->quote($gmLockName) . ") = CONNECTION_ID()")->fetchColumn()) === 1;
    EmailOAuthRenewalPolicy::releaseAdvisoryLock($holderPdo, $gmLockName);
    $holderPdo = null;

    s4Check(
        'A1. Google OAuth lock timeout prevents provider call, skips expired token, reuses sibling valid token, and preserves owner lock',
        $h1['acquired']
        && $gmHttpCalls === 0
        && empty($timeoutResExpired['ok']) && !empty($timeoutResExpired['lock_timeout'])
        && !empty($timeoutResReused['ok']) && !empty($timeoutResReused['reused_after_lock_timeout']) && $timeoutResReused['access_token'] === 'ya29.sibling_valid_' . $suffix
        && $holderStillOwns && isLockFree($pdo, $gmLockName)
    );

    // 2. Microsoft lock timeout reload + reuse valid sibling token + lock error connection loss
    $msHttpCalls = 0;
    MicrosoftEmailOAuthService::setHttpTransport(static function () use (&$msHttpCalls): array {
        $msHttpCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'Ew.fresh_should_not_run', 'expires_in' => 3600])];
    });
    $holderPdo2 = Database::createFreshConnection();
    EmailOAuthRenewalPolicy::acquireAdvisoryLock($holderPdo2, $msLockName, 0);
    $msTimeoutExpired = MicrosoftEmailOAuthService::refreshAccessToken($pdo, $msRow);
    $pdo->prepare('UPDATE channel_integrations SET credentials = ?, token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3600 SECOND), health_status = "healthy" WHERE id = ?')
        ->execute([
            json_encode(\App\Security\CryptoService::encryptFields(['mailbox_email' => "ms_a1_{$suffix}@example.test", 'access_token' => 'Ew.sibling_valid_' . $suffix, 'refresh_token' => 'ms_ref_tok_a1_' . $suffix], ChannelIntegrationService::SECRET_CREDENTIAL_FIELDS)),
            $msIntA1,
        ]);
    $msTimeoutReused = MicrosoftEmailOAuthService::refreshAccessToken($pdo, $msRow);
    EmailOAuthRenewalPolicy::releaseAdvisoryLock($holderPdo2, $msLockName);
    $holderPdo2 = null;

    s4Check(
        'A2. Microsoft OAuth lock timeout prevents Graph/Entra call, blocks expired token, and reuses valid sibling token',
        $msHttpCalls === 0
        && empty($msTimeoutExpired['ok']) && !empty($msTimeoutExpired['lock_timeout'])
        && !empty($msTimeoutReused['ok']) && !empty($msTimeoutReused['reused_after_lock_timeout']) && $msTimeoutReused['access_token'] === 'Ew.sibling_valid_' . $suffix
        && isLockFree($pdo, $msLockName)
    );

    // 3. Lock query failure (broken PDO) stops refresh without provider call
    $brokenPdo = Database::createFreshConnection();
    $brokenConnId = (int) $brokenPdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $pdo->exec('KILL ' . $brokenConnId);
    $lockErrRes = GoogleEmailOAuthService::refreshAccessToken($brokenPdo, $gmRow);
    $brokenPdo = null;
    s4Check(
        'A3. Lock query/connection failure returns lock_error=true with zero external provider calls',
        empty($lockErrRes['ok']) && !empty($lockErrRes['lock_error']) && $gmHttpCalls === 0
    );

    // 4. Lock released cleanly after exception AND after successful refresh (Google & Microsoft)
    $pdo->prepare('UPDATE channel_integrations SET token_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND) WHERE id IN (?, ?)')
        ->execute([$gmIntA1, $msIntA1]);
    GoogleEmailOAuthService::setHttpTransport(static function (): array {
        throw new RuntimeException('Simulated network transport exception');
    });
    try {
        GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    } catch (Throwable) {
    }
    $gmFreeAfterEx = isLockFree($pdo, $gmLockName);

    $succGmCalls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$succGmCalls, $suffix): array {
        $succGmCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'ya29.ok_' . $suffix, 'expires_in' => 3600])];
    });
    $gmOkRes = GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));

    $succMsCalls = 0;
    MicrosoftEmailOAuthService::setHttpTransport(static function () use (&$succMsCalls, $suffix): array {
        $succMsCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'Ew.ok_' . $suffix, 'expires_in' => 3600])];
    });
    $msOkRes = MicrosoftEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1));

    s4Check(
        'A4. Locks acquired cleanly and released after both exceptions and successful refreshes',
        $gmFreeAfterEx && !empty($gmOkRes['ok']) && $succGmCalls === 1 && isLockFree($pdo, $gmLockName)
        && !empty($msOkRes['ok']) && $succMsCalls === 1 && isLockFree($pdo, $msLockName)
    );

    // =========================================================================
    // GROUP B: CENTRAL OAUTH_REFRESH_BUFFER_SECONDS (G5.2)
    // =========================================================================
    echo "\nGroup B. Centralized OAUTH_REFRESH_BUFFER_SECONDS Policy\n";

    putenv('OAUTH_REFRESH_BUFFER_SECONDS');
    $defaultBuf = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);
    $vOkMin = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds('60');
    $vOkMax = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds(1800);
    $vBadLow = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds('59');
    $vBadHigh = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds('1801');
    $vBadStr = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds('abc');
    $vBadNeg = EmailOAuthRenewalPolicy::validateRefreshBufferSeconds('-10');

    putenv('OAUTH_REFRESH_BUFFER_SECONDS=invalid_garbage');
    $fallbackBuf = EmailOAuthRenewalPolicy::getRefreshBufferSeconds($pdo);

    s4Check(
        'B1. Default buffer=300s, boundary [60..1800] enforced, invalid values rejected safely with 300s fallback',
        $defaultBuf === 300 && $vOkMin['valid'] && $vOkMax['valid'] && !$vBadLow['valid'] && !$vBadHigh['valid'] && !$vBadStr['valid'] && !$vBadNeg['valid'] && $fallbackBuf === 300
    );

    // Both Google and Microsoft honor shared OAUTH_REFRESH_BUFFER_SECONDS=420
    putenv('OAUTH_REFRESH_BUFFER_SECONDS=420');
    $gmBufCalls = 0;
    $msBufCalls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$gmBufCalls): array {
        $gmBufCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'ya29.buf_ref', 'expires_in' => 3600])];
    });
    MicrosoftEmailOAuthService::setHttpTransport(static function () use (&$msBufCalls): array {
        $msBufCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'Ew.buf_ref', 'expires_in' => 3600])];
    });

    // At +500s (>420s): NEITHER refreshes
    $pdo->prepare('UPDATE channel_integrations SET token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 500 SECOND) WHERE id IN (?, ?)')
        ->execute([$gmIntA1, $msIntA1]);
    GoogleEmailOAuthService::ensureValidAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    MicrosoftEmailOAuthService::ensureValidAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1));
    $noRefAt500 = ($gmBufCalls === 0 && $msBufCalls === 0);

    // At +380s (<=420s): BOTH refresh symmetrically
    $pdo->prepare('UPDATE channel_integrations SET token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 380 SECOND) WHERE id IN (?, ?)')
        ->execute([$gmIntA1, $msIntA1]);
    GoogleEmailOAuthService::ensureValidAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    MicrosoftEmailOAuthService::ensureValidAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1));
    putenv('OAUTH_REFRESH_BUFFER_SECONDS');

    s4Check(
        'B2. Both Google and Microsoft use shared OAUTH_REFRESH_BUFFER_SECONDS symmetrically',
        $noRefAt500 && $gmBufCalls === 1 && $msBufCalls === 1
    );

    // =========================================================================
    // GROUP C: OAUTH TRANSIENT COOLDOWN & FAILURE CLASSIFICATION (G5.3)
    // =========================================================================
    echo "\nGroup C. OAuth Cooldown, Backoff & Permanent Classification\n";

    $pdo->prepare('UPDATE channel_integrations SET token_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND) WHERE id IN (?, ?, ?, ?)')
        ->execute([$gmIntA1, $gmIntA2, $msIntA1, $msIntA2]);
    EmailOAuthRenewalPolicy::clearStatesForIntegration($pdo, 'gmail', $gmIntA1, $gmMbA1);

    // Transient 503 with secret leakage -> scrubbed, cooldown active, suppressed second call
    $cdHttpCalls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$cdHttpCalls, $suffix): array {
        $cdHttpCalls++;
        return ['code' => 503, 'body' => json_encode(['error' => 'temporarily_unavailable', 'error_description' => 'Backend down Bearer ya29.leak_' . $suffix . ' client_secret=TestGmClientSecret_' . $suffix])];
    });
    $fail1 = GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    $suppressed = GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    $cdState1 = EmailOAuthRenewalPolicy::readRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA1));
    $intErr1 = (string) $pdo->query("SELECT last_error FROM channel_integrations WHERE id = {$gmIntA1}")->fetchColumn();

    s4Check(
        'C1. Transient OAuth failure activates cooldown, suppresses repeat call (1 HTTP call), and scrubs secrets',
        empty($fail1['ok']) && empty($fail1['permanent_failed']) && $cdHttpCalls === 1
        && !empty($suppressed['cooldown_active'])
        && (int) ($cdState1['failure_count'] ?? 0) === 1
        && !str_contains((string) ($cdState1['last_error'] ?? ''), 'ya29.leak_')
        && !str_contains($intErr1, 'TestGmClientSecret_' . $suffix)
    );

    // Mailbox B must NOT be blocked by Mailbox A's cooldown!
    $gmBCalls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$gmBCalls): array {
        $gmBCalls++;
        return ['code' => 200, 'body' => json_encode(['access_token' => 'ya29.b_independent', 'expires_in' => 3600])];
    });
    $gmBRes = GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgB, 'email_gmail', null, $gmIntA2));

    // Expire A1 cooldown timestamp manually & verify backoff increases then resets on success
    $cdState1['next_retry_at'] = EmailOAuthRenewalPolicy::formatUtcIso(time() - 5);
    EmailOAuthRenewalPolicy::writeRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA1), $cdState1);
    GoogleEmailOAuthService::setHttpTransport(static fn(): array => ['code' => 500, 'body' => json_encode(['error' => 'server_error'])]);
    GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    $cdState2 = EmailOAuthRenewalPolicy::readRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA1));

    // Clear timestamp & succeed -> resets cooldown completely
    $cdState2['next_retry_at'] = EmailOAuthRenewalPolicy::formatUtcIso(time() - 5);
    EmailOAuthRenewalPolicy::writeRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA1), $cdState2);
    GoogleEmailOAuthService::setHttpTransport(static fn(): array => ['code' => 200, 'body' => json_encode(['access_token' => 'ya29.recovered', 'expires_in' => 3600])]);
    $recRes = GoogleEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1));
    $cdAfterRec = EmailOAuthRenewalPolicy::readRuntimeState($pdo, EmailOAuthRenewalPolicy::oauthStateSettingKey('gmail', $gmIntA1));

    s4Check(
        'C2. Mailbox B unaffected by Mailbox A cooldown; failure count & backoff grow (30->60s) then clear on recovery',
        !empty($gmBRes['ok']) && $gmBCalls === 1
        && (int) ($cdState2['failure_count'] ?? 0) === 2 && (int) ($cdState2['backoff_seconds'] ?? 0) === 60
        && !empty($recRes['ok']) && $cdAfterRec === null
    );

    // Permanent AADSTS65001 failure on Microsoft halts future retries cleanly
    $msPermCalls = 0;
    MicrosoftEmailOAuthService::setHttpTransport(static function () use (&$msPermCalls): array {
        $msPermCalls++;
        return ['code' => 400, 'body' => json_encode(['error' => 'invalid_grant', 'error_description' => 'AADSTS65001: Consent revoked'])];
    });
    $msPerm1 = MicrosoftEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1));
    $msPerm2 = MicrosoftEmailOAuthService::refreshAccessToken($pdo, ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1));
    s4Check(
        'C3. Permanent AADSTS/invalid_grant failure marks permanent_failed/token_expired and stops further provider calls',
        empty($msPerm1['ok']) && !empty($msPerm1['permanent_failed']) && !empty($msPerm1['token_expired'])
        && !empty($msPerm2['cooldown_active']) && !empty($msPerm2['permanent_failed']) && $msPermCalls === 1
    );
    // Reset A1 health/access for Group D & E tests
    $pdo->prepare('UPDATE channel_integrations SET token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3600 SECOND), health_status = "healthy" WHERE id IN (?, ?, ?, ?)')
        ->execute([$gmIntA1, $gmIntA2, $msIntA1, $msIntA2]);
    EmailOAuthRenewalPolicy::clearStatesForIntegration($pdo, 'microsoft', $msIntA1, $msMbA1);

    // =========================================================================
    // GROUP D: GMAIL PER-MAILBOX RENEWAL LOCK, COOLDOWN & EXPIRY (G6)
    // =========================================================================
    echo "\nGroup D. Gmail Watch Renewal Hardening (G6)\n";

    $gmailAdapter = new GmailAdapter();
    $gmHydA1 = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_gmail', null, $gmIntA1);
    $gmMbRowA1 = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $gmIntA1);
    $gmHydB2 = ChannelIntegrationService::findForOrganization($pdo, $orgB, 'email_gmail', null, $gmIntA2);
    $gmMbRowB2 = ChannelEmailMailboxService::findByIntegration($pdo, $orgB, $gmIntA2);

    $gmMbLockA1 = EmailOAuthRenewalPolicy::renewalLockName('gmail', $orgA, $gmMbA1);
    $gmWatchCalls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$gmWatchCalls): array {
        $gmWatchCalls++;
        return ['code' => 200, 'body' => json_encode(['historyId' => '9001', 'expiration' => (string) ((time() + 7 * 86400) * 1000)])];
    });

    // Cross-tenant mismatch rejected cleanly
    $gmCross = $gmailAdapter->renewPushSubscription($pdo, $gmHydA1, $gmMbRowB2);

    // Lock held on A1 blocks A1 duplicate (state=renewal_in_progress), while B2 renews independently!
    $gmLockHolder = Database::createFreshConnection();
    EmailOAuthRenewalPolicy::acquireAdvisoryLock($gmLockHolder, $gmMbLockA1, 0);
    $gmBusy = $gmailAdapter->renewPushSubscription($pdo, $gmHydA1, $gmMbRowA1);
    $gmStateInProgress = GmailAdapter::classifyWatchState($pdo, $gmMbRowA1);
    $gmIndepB2 = $gmailAdapter->renewPushSubscription($pdo, $gmHydB2, $gmMbRowB2);
    EmailOAuthRenewalPolicy::releaseAdvisoryLock($gmLockHolder, $gmMbLockA1);
    $gmLockHolder = null;

    s4Check(
        'D1. Gmail mailbox lock prevents duplicate watch renewal without blocking Mailbox B2; cross-tenant rejected; lock name contains no email',
        empty($gmCross['success'])
        && empty($gmBusy['success']) && !empty($gmBusy['lock_busy']) && $gmStateInProgress === 'renewal_in_progress'
        && !empty($gmIndepB2['success']) && $gmWatchCalls === 1
        && !str_contains($gmMbLockA1, '@')
        && isLockFree($pdo, $gmMbLockA1)
    );

    // Missing/malformed watch expiration MUST NOT invent 7d expiry or mark healthy!
    GoogleEmailOAuthService::setHttpTransport(static fn(): array => ['code' => 200, 'body' => json_encode(['historyId' => '9002'])]);
    $gmMalformed = $gmailAdapter->renewPushSubscription($pdo, $gmHydA1, $gmMbRowA1);
    $gmMbAfterMalformed = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $gmIntA1);
    EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, EmailOAuthRenewalPolicy::renewalStateSettingKey('gmail', $gmMbA1));

    // Cooldown triggers on 429 & suppresses repeat, then valid expiration marks active & clears cooldown
    $gm429Calls = 0;
    GoogleEmailOAuthService::setHttpTransport(static function () use (&$gm429Calls): array {
        $gm429Calls++;
        return ['code' => 429, 'headers' => ['Retry-After' => '75'], 'body' => json_encode(['error' => ['message' => 'Rate Limit Exceeded']])];
    });
    $gmFail429 = $gmailAdapter->renewPushSubscription($pdo, $gmHydA1, $gmMbRowA1);
    $gmCdSupp = $gmailAdapter->renewPushSubscription($pdo, $gmHydA1, $gmMbRowA1);
    $gmExpiredRow = array_merge($gmMbRowA1, ['watch_expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    $gmCdRowState = GmailAdapter::classifyWatchState($pdo, $gmExpiredRow);

    EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, EmailOAuthRenewalPolicy::renewalStateSettingKey('gmail', $gmMbA1));
    GoogleEmailOAuthService::setHttpTransport(static fn(): array => ['code' => 200, 'body' => json_encode(['historyId' => '9003', 'expiration' => (string) ((time() + 500000) * 1000)])]);
    $gmOkWatch = $gmailAdapter->renewPushSubscription($pdo, $gmHydA1, $gmMbRowA1);
    $gmAfterOk = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $gmIntA1);

    s4Check(
        'D2. Missing watch expiration rejected safely; 429 cooldown honors Retry-After & suppresses repeats; valid renewal persists real expiry',
        empty($gmMalformed['success']) && $gmMbAfterMalformed['watch_expires_at'] === null
        && empty($gmFail429['success']) && (int) ($gmFail429['retry_after'] ?? 0) === 75 && $gm429Calls === 1
        && !empty($gmCdSupp['cooldown_active']) && $gmCdRowState === 'renewal_failed'
        && !empty($gmOkWatch['success']) && GmailAdapter::classifyWatchState($pdo, $gmAfterOk) === 'active'
    );

    // Expiry states verified directly
    $gmMissing = EmailOAuthRenewalPolicy::classifyExpiryState(null, GmailAdapter::WATCH_RENEW_THRESHOLD_SECONDS);
    $gmExpiring = EmailOAuthRenewalPolicy::classifyExpiryState(gmdate('Y-m-d H:i:s', time() + 3600), GmailAdapter::WATCH_RENEW_THRESHOLD_SECONDS);
    $gmExpired = EmailOAuthRenewalPolicy::classifyExpiryState(gmdate('Y-m-d H:i:s', time() - 60), GmailAdapter::WATCH_RENEW_THRESHOLD_SECONDS);
    $gmActive = EmailOAuthRenewalPolicy::classifyExpiryState(gmdate('Y-m-d H:i:s', time() + 300000), GmailAdapter::WATCH_RENEW_THRESHOLD_SECONDS);
    s4Check(
        'D3. Gmail expiry states classify missing/expiring/expired/active accurately without marking expired as active',
        $gmMissing === 'missing' && $gmExpiring === 'expiring' && $gmExpired === 'expired' && $gmActive === 'active'
    );

    // =========================================================================
    // GROUP E: MICROSOFT GRAPH RENEWAL LOCK, COOLDOWN, 404/TRANSIENT SAFETY (G6)
    // =========================================================================
    echo "\nGroup E. Microsoft Graph Subscription Renewal Hardening (G6)\n";

    $msAdapter = new MicrosoftEmailAdapter();
    $msHydA1 = ChannelIntegrationService::findForOrganization($pdo, $orgA, 'email_microsoft', null, $msIntA1);
    $msHydB2 = ChannelIntegrationService::findForOrganization($pdo, $orgB, 'email_microsoft', null, $msIntA2);
    ChannelEmailMailboxService::updateSubscriptionState($pdo, $msMbA1, 'sub_existing_' . $suffix, gmdate('Y-m-d H:i:s', time() + 1800), hash('sha256', 'cs'), null);
    $msMbRowA1 = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $msIntA1);
    $msMbRowB2 = ChannelEmailMailboxService::findByIntegration($pdo, $orgB, $msIntA2);

    $msMbLockA1 = EmailOAuthRenewalPolicy::renewalLockName('microsoft', $orgA, $msMbA1);
    $msMethodsSeen = [];
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url) use (&$msMethodsSeen): array {
        $msMethodsSeen[] = $m;
        return ['code' => 201, 'body' => json_encode(['id' => 'sub_b2_new', 'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 200000)])];
    });

    $msCross = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbRowB2);
    $msLockHolder = Database::createFreshConnection();
    EmailOAuthRenewalPolicy::acquireAdvisoryLock($msLockHolder, $msMbLockA1, 0);
    $msBusy = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbRowA1);
    $msInProg = MicrosoftEmailAdapter::classifySubscriptionState($pdo, $msMbRowA1);
    $msIndepB2 = $msAdapter->renewPushSubscription($pdo, $msHydB2, $msMbRowB2);
    EmailOAuthRenewalPolicy::releaseAdvisoryLock($msLockHolder, $msMbLockA1);
    $msLockHolder = null;

    s4Check(
        'E1. Microsoft mailbox lock blocks duplicate renewal without blocking Mailbox B2; cross-tenant rejected',
        empty($msCross['success']) && !empty($msBusy['lock_busy']) && $msInProg === 'renewal_in_progress'
        && !empty($msIndepB2['success']) && $msMethodsSeen === ['POST'] && !str_contains($msMbLockA1, '@')
        && isLockFree($pdo, $msMbLockA1)
    );

    // Transient PATCH 429 MUST NOT fall through to POST /subscriptions (zero duplicate subscription!)
    $patch429Methods = [];
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m) use (&$patch429Methods): array {
        $patch429Methods[] = $m;
        return ['code' => 429, 'headers' => ['Retry-After' => '120'], 'body' => json_encode(['error' => ['code' => 'TooManyRequests', 'message' => 'Throttled']])];
    });
    $msPatch429 = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbRowA1);
    $msCdSuppress = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbRowA1);
    $msMbAfter429 = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $msIntA1);

    s4Check(
        'E2. Transient PATCH 429 honors Retry-After, triggers cooldown without duplicate POST /subscriptions, and preserves subscription_id',
        empty($msPatch429['success']) && (int) ($msPatch429['retry_after'] ?? 0) === 120
        && $patch429Methods === ['PATCH']
        && !empty($msCdSuppress['cooldown_active'])
        && ($msMbAfter429['subscription_id'] ?? '') === 'sub_existing_' . $suffix
    );

    // Clear cooldown, verify 404 on PATCH recreates cleanly with ONE POST replacement
    EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, EmailOAuthRenewalPolicy::renewalStateSettingKey('microsoft', $msMbA1));
    $recreateSeq = [];
    MicrosoftEmailOAuthService::setHttpTransport(static function (string $m, string $url) use (&$recreateSeq, $suffix): array {
        $recreateSeq[] = $m . ' ' . $url;
        if ($m === 'PATCH') {
            return ['code' => 404, 'body' => json_encode(['error' => ['code' => 'ResourceNotFound', 'message' => 'Subscription gone']])];
        }
        return ['code' => 201, 'body' => json_encode(['id' => 'sub_recreated_' . $suffix, 'expirationDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 200000)])];
    });
    $msRecreated = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbAfter429);
    $msMbAfterRecreate = ChannelEmailMailboxService::findByIntegration($pdo, $orgA, $msIntA1);

    s4Check(
        'E3. PATCH 404 (deleted Graph subscription) recreates exactly one replacement via POST and resets state to active',
        !empty($msRecreated['success'])
        && count($recreateSeq) === 2
        && ($msMbAfterRecreate['subscription_id'] ?? '') === 'sub_recreated_' . $suffix
        && MicrosoftEmailAdapter::classifySubscriptionState($pdo, $msMbAfterRecreate) === 'active'
    );

    // Permanent 403 / MailboxNotEnabledForRESTAPI stops repeats cleanly; malformed expirationDateTime fails safely
    MicrosoftEmailOAuthService::setHttpTransport(static fn(): array => ['code' => 200, 'body' => json_encode(['id' => 'sub_recreated_' . $suffix, 'expirationDateTime' => 'invalid-date'])]);
    $msMalformed = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbAfterRecreate);
    EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, EmailOAuthRenewalPolicy::renewalStateSettingKey('microsoft', $msMbA1));

    $msPermSubCalls = 0;
    MicrosoftEmailOAuthService::setHttpTransport(static function () use (&$msPermSubCalls): array {
        $msPermSubCalls++;
        return ['code' => 403, 'body' => json_encode(['error' => ['code' => 'MailboxNotEnabledForRESTAPI', 'message' => 'Mailbox disabled']])];
    });
    $msPermSub1 = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbAfterRecreate);
    $msPermSub2 = $msAdapter->renewPushSubscription($pdo, $msHydA1, $msMbAfterRecreate);

    $expSubState = MicrosoftEmailAdapter::classifySubscriptionState($pdo, [
        'subscription_id' => 's1',
        'subscription_expires_at' => gmdate('Y-m-d H:i:s', time() - 300),
    ]);
    $missSubState = MicrosoftEmailAdapter::classifySubscriptionState($pdo, ['subscription_id' => '']);

    s4Check(
        'E4. Malformed Graph expiry rejected cleanly; permanent 403 stops retries; expired/missing subscription states classified accurately',
        empty($msMalformed['success'])
        && !empty($msPermSub1['permanent']) && !empty($msPermSub2['cooldown_active']) && $msPermSubCalls === 1
        && $expSubState === 'expired' && $missSubState === 'missing'
        && isLockFree($pdo, $msMbLockA1)
    );

    // =========================================================================
    // GROUP F: STAGE 2 & STAGE 3 COMPATIBILITY
    // =========================================================================
    echo "\nGroup F. Stage 2 & Stage 3 Compatibility\n";

    GoogleEmailOAuthService::setHttpTransport(null);
    MicrosoftEmailOAuthService::setHttpTransport(null);
    $schedStates = ChannelSchedulerService::readAllTaskStates($pdo);
    s4Check(
        'F1. Stage 3 scheduler tasks remain intact across OAuth/renewal hardening',
        count($schedStates) === 4 && array_key_exists('gmail_maintenance', $schedStates) && array_key_exists('microsoft_maintenance', $schedStates)
    );
} catch (Throwable $e) {
    $failed++;
    $total++;
    echo '  [FAIL] ' . $total . '. Uncaught test exception: ' . \App\Services\Channels\ChannelErrorSanitizer::sanitize($e->getMessage()) . "\n";
} finally {
    GoogleEmailOAuthService::setHttpTransport(null);
    MicrosoftEmailOAuthService::setHttpTransport(null);
    GoogleEmailOAuthService::setLockWaitSeconds(null);
    MicrosoftEmailOAuthService::setLockWaitSeconds(null);
    foreach ($origEnv as $k => $v) {
        restoreEnvVar($k, $v);
    }
    foreach ($createdRuntimeKeys as $rk) {
        EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, $rk);
    }
    foreach ($createdOrgIds as $oid) {
        try {
            $pdo->prepare('DELETE FROM channel_email_messages WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM channel_email_mailboxes WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM channel_jobs WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM channel_webhook_events WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM organization_subscriptions WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$oid]);
            $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$oid]);
        } catch (Throwable) {
        }
    }
    foreach ($createdUserIds as $uid) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        } catch (Throwable) {
        }
    }
}

echo "\nSummary: {$passed}/{$total} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
