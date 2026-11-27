<?php

declare(strict_types=1);

// Prevent live SMTP connections during isolated unit testing without altering .env
putenv('MAIL_ENABLED=false');
$_ENV['MAIL_ENABLED'] = 'false';

// Stub App\Services\MailService eagerly before Composer autoloading so real MailService / SMTP sockets are never loaded or invoked
if (!class_exists('App\\Services\\MailService', false)) {
    eval('
        namespace App\Services;
        class MailService {
            public static array $capturedDispatches = [];
            public static function sendPasswordChangedAlert(string $toEmail, string $toName, ?string $ip = null, ?string $userAgent = null): array {
                self::$capturedDispatches[] = ["method" => "sendPasswordChangedAlert", "to" => $toEmail];
                return ["success" => true, "mocked" => true, "stubbed" => true];
            }
            public static function sendEmailChangeOtp(string $toEmail, string $toName, string $otpCode, int $expiryMinutes = 5): array {
                self::$capturedDispatches[] = ["method" => "sendEmailChangeOtp", "to" => $toEmail, "expiry" => $expiryMinutes];
                return ["success" => true, "mocked" => true, "stubbed" => true];
            }
            public static function sendRaw(string $toEmail, string $toName, string $subject, string $htmlBody, ?string $textBody = null, bool $redactBodyInLog = false): array {
                self::$capturedDispatches[] = ["method" => "sendRaw", "to" => $toEmail, "subject" => $subject];
                return ["success" => true, "mocked" => true, "stubbed" => true];
            }
        }
    ');
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\SettingsService;

$testDbName = 'chatbot_test_settings';
$host = 'mysql';
$port = 3306;
$username = 'root';
$password = 'root_password';

$dsnRoot = "mysql:host={$host};port={$port};charset=utf8mb4";
$pdoRoot = new PDO($dsnRoot, $username, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// 1. Create isolated test database
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDbName}`; CREATE DATABASE `{$testDbName}`;");

$dsnTest = "mysql:host={$host};port={$port};dbname={$testDbName};charset=utf8mb4";
$pdo = new PDO($dsnTest, $username, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// 2. Provision schema inside test database
$pdo->exec("
CREATE TABLE organizations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    slug VARCHAR(255) NOT NULL UNIQUE,
    status ENUM('active','suspended') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    session_version INT UNSIGNED NOT NULL DEFAULT 1,
    status ENUM('active','inactive','invited') NOT NULL DEFAULT 'active',
    last_login_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE roles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE,
    description VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE organization_members (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    resource_type VARCHAR(100) NULL,
    resource_id BIGINT UNSIGNED NULL,
    metadata JSON NULL,
    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE plans (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE organization_subscriptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    status ENUM('active', 'past_due', 'canceled') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE webhooks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// 3. Seed test data
$initialHash = password_hash('Secret123!', PASSWORD_DEFAULT);

$pdo->exec("
INSERT INTO roles (id, name) VALUES (1, 'Owner'), (2, 'Admin'), (5, 'Viewer');

INSERT INTO organizations (id, name, slug) VALUES 
(1, 'Monk IT X', 'monkitx'),
(2, 'Acme Corp', 'acme-corp');

INSERT INTO users (id, name, email, password_hash, last_login_at) VALUES 
(1, 'Tarun Owner', 'tarun@monkitx.com', '{$initialHash}', '2026-10-10 09:00:00'),
(2, 'Acme Admin', 'admin@acme.com', '{$initialHash}', '2026-10-10 08:30:00');

INSERT INTO organization_members (organization_id, user_id, role_id) VALUES 
(1, 1, 1),
(2, 2, 1);

INSERT INTO plans (id, name, slug) VALUES 
(1, 'Pro Plan', 'pro'),
(2, 'Free Plan', 'free');

INSERT INTO organization_subscriptions (organization_id, plan_id, status) VALUES 
(1, 1, 'active');

INSERT INTO webhooks (organization_id, status) VALUES 
(1, 'active'),
(1, 'active'),
(1, 'inactive'),
(2, 'active');
");

$passed = 0;
$failed = 0;
$results = [];

function assertTest(bool $condition, string $title, ?string $details = null): void {
    global $passed, $failed, $results;
    if ($condition) {
        $passed++;
        $results[] = "  ✔ PASS: {$title}";
    } else {
        $failed++;
        $results[] = "  ✖ FAIL: {$title}" . ($details ? " ({$details})" : '');
    }
}

echo "================================================================\n";
echo "🧪 RUNNING SETTINGS SERVICE UNIT TESTS (ISOLATED DATABASE)\n";
echo "================================================================\n\n";

// --- 1. PROFILE TESTS ---
echo "--- 1. Profile Retrieval & Updates ---\n";
try {
    $p1 = SettingsService::getProfile($pdo, 1, 1);
    assertTest($p1['user_id'] === 1 && $p1['email'] === 'tarun@monkitx.com', 'Get profile returns correct user details');
    assertTest($p1['role_name'] === 'Owner', 'Get profile includes role name');
    assertTest(!isset($p1['password_hash']), 'Get profile never exposes password_hash');
} catch (Throwable $e) {
    assertTest(false, 'Get profile threw exception', $e->getMessage());
}

// Update profile valid
try {
    $updated = SettingsService::updateProfile($pdo, 1, 1, ['name' => 'Tarun Updated']);
    assertTest($updated['name'] === 'Tarun Updated', 'Update profile saves and returns new full name');
    
    // Check audit log
    $auditStmt = $pdo->query("SELECT * FROM audit_logs WHERE action = 'profile.updated' AND user_id = 1");
    $audit = $auditStmt->fetch();
    assertTest($audit !== false && strpos($audit['metadata'], 'Tarun Updated') !== false, 'Profile update records audit log event');
} catch (Throwable $e) {
    assertTest(false, 'Update profile valid threw exception', $e->getMessage());
}

// Update profile invalid name (short)
try {
    SettingsService::updateProfile($pdo, 1, 1, ['name' => 'A']);
    assertTest(false, 'Short name rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Short name (< 2 chars) rejected with InvalidArgumentException');
}

// Update profile invalid name (long > 100)
try {
    SettingsService::updateProfile($pdo, 1, 1, ['name' => str_repeat('X', 101)]);
    assertTest(false, 'Long name (> 100 chars) rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Long name (> 100 chars) rejected with InvalidArgumentException');
}

// --- 2. PASSWORD SECURITY TESTS ---
echo "\n--- 2. Account Security & Password Changes ---\n";

// Wrong current password
try {
    SettingsService::changePassword($pdo, 1, 1, 'WrongPassword!', 'NewSecret123!', 'NewSecret123!');
    assertTest(false, 'Wrong current password rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Wrong current password rejected with InvalidArgumentException');
}

// Mismatched confirmation
try {
    SettingsService::changePassword($pdo, 1, 1, 'Secret123!', 'NewSecret123!', 'DifferentPass123!');
    assertTest(false, 'Mismatched confirmation rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Mismatched password confirmation rejected with InvalidArgumentException');
}

// Short password (< 8 chars)
try {
    SettingsService::changePassword($pdo, 1, 1, 'Secret123!', 'Short1!', 'Short1!');
    assertTest(false, 'Short password (< 8 chars) rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Short password (< 8 chars) rejected with InvalidArgumentException');
}

// Same as current password
try {
    SettingsService::changePassword($pdo, 1, 1, 'Secret123!', 'Secret123!', 'Secret123!');
    assertTest(false, 'Same as current password rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'New password identical to current password rejected');
}

// Valid password change
try {
    $res = SettingsService::changePassword($pdo, 1, 1, 'Secret123!', 'BrandNewPass123!', 'BrandNewPass123!');
    assertTest($res['success'] === true, 'Valid password change succeeds');

    // Verify hash changed and matches new password
    $stmtUser = $pdo->query("SELECT password_hash FROM users WHERE id = 1");
    $newHash = $stmtUser->fetchColumn();
    assertTest(password_verify('BrandNewPass123!', $newHash), 'New password hash correctly verified with password_verify()');
    assertTest(!password_verify('Secret123!', $newHash), 'Old password hash is no longer accepted');

    // Verify audit log
    $auditStmt = $pdo->query("SELECT * FROM audit_logs WHERE action = 'security.password_changed' AND user_id = 1");
    $audit = $auditStmt->fetch();
    assertTest($audit !== false, 'Password change records security audit log event');
} catch (Throwable $e) {
    assertTest(false, 'Valid password change threw exception', $e->getMessage());
}

// --- 3. ORGANIZATION SETTINGS FALLBACK (NO TABLE YET) ---
echo "\n--- 3. Graceful Fallback Before Migration 016 ---\n";
try {
    $fallback = SettingsService::getOrganizationSettings($pdo, 1);
    assertTest($fallback['name'] === 'Monk IT X', 'Returns core organization name before migration table exists');
    assertTest($fallback['timezone'] === 'UTC', 'Falls back to default timezone UTC');
    assertTest($fallback['notification_preferences']['lead_alerts'] === true, 'Falls back to default notification preferences');
} catch (Throwable $e) {
    assertTest(false, 'Fallback threw exception', $e->getMessage());
}

// Try updating before table exists -> throws clear RuntimeException
try {
    SettingsService::updateOrganizationSettings($pdo, 1, 1, ['name' => 'Monk IT X New']);
    assertTest(false, 'Update before migration rejected', 'Expected RuntimeException');
} catch (RuntimeException $e) {
    assertTest(strpos($e->getMessage(), 'migration 016') !== false, 'Update before migration throws informative RuntimeException');
}

// --- 4. APPLY MIGRATION 016 TO TEST DATABASE ONLY ---
echo "\n--- 4. Applying Migration 016 to Isolated Test Database ---\n";
$pdo->exec("
CREATE TABLE IF NOT EXISTS `organization_settings` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `organization_id` BIGINT UNSIGNED NOT NULL,
    `support_email` VARCHAR(255) NULL,
    `website` VARCHAR(255) NULL,
    `timezone` VARCHAR(100) NOT NULL DEFAULT 'UTC',
    `date_format` VARCHAR(50) NOT NULL DEFAULT 'YYYY-MM-DD',
    `notification_preferences` JSON NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_org_settings_organization` (`organization_id`),
    CONSTRAINT `fk_org_settings_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `organization_settings` (
    `organization_id`, `support_email`, `website`, `timezone`, `date_format`, `notification_preferences`
)
SELECT o.id, NULL, NULL, 'UTC', 'YYYY-MM-DD', JSON_OBJECT('lead_alerts', true, 'conversation_alerts', true, 'quota_alerts', true)
FROM `organizations` o
LEFT JOIN `organization_settings` os ON os.organization_id = o.id
WHERE os.id IS NULL;
");
assertTest(true, 'Migration 016 applied to isolated test database');

// --- 5. ORGANIZATION SETTINGS VALIDATION & UPDATES ---
echo "\n--- 5. Organization Settings Validation & Updates ---\n";

// Invalid email
try {
    SettingsService::updateOrganizationSettings($pdo, 1, 1, [
        'name' => 'Monk IT X',
        'support_email' => 'invalid-email-format'
    ]);
    assertTest(false, 'Invalid support email rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Invalid support email rejected with InvalidArgumentException');
}

// Invalid website
try {
    SettingsService::updateOrganizationSettings($pdo, 1, 1, [
        'name' => 'Monk IT X',
        'website' => 'not-a-valid-url'
    ]);
    assertTest(false, 'Invalid website URL rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Invalid website URL rejected with InvalidArgumentException');
}

// Invalid timezone
try {
    SettingsService::updateOrganizationSettings($pdo, 1, 1, [
        'name' => 'Monk IT X',
        'timezone' => 'Invalid/Timezone_Name'
    ]);
    assertTest(false, 'Invalid timezone rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Invalid timezone rejected with InvalidArgumentException');
}

// Unsupported date format
try {
    SettingsService::updateOrganizationSettings($pdo, 1, 1, [
        'name' => 'Monk IT X',
        'date_format' => 'DD-MM-YYYY-CUSTOM'
    ]);
    assertTest(false, 'Unsupported date format rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Unsupported date format rejected with InvalidArgumentException');
}

// Valid organization update
try {
    $resOrg = SettingsService::updateOrganizationSettings($pdo, 1, 1, [
        'name' => 'Monk IT X Enterprise',
        'support_email' => 'help@monkitx.com',
        'website' => 'https://monkitx.com',
        'timezone' => 'Asia/Kolkata',
        'date_format' => 'DD/MM/YYYY'
    ]);
    assertTest($resOrg['name'] === 'Monk IT X Enterprise', 'Organization name updated in organizations table');
    assertTest($resOrg['support_email'] === 'help@monkitx.com', 'Support email updated in organization_settings');
    assertTest($resOrg['website'] === 'https://monkitx.com', 'Website updated in organization_settings');
    assertTest($resOrg['timezone'] === 'Asia/Kolkata', 'Timezone updated in organization_settings');
    assertTest($resOrg['date_format'] === 'DD/MM/YYYY', 'Date format updated in organization_settings');
    assertTest($resOrg['notification_preferences']['lead_alerts'] === true, 'Existing notification preferences preserved');

    // Tenant isolation check: Org 2 unaffected
    $org2 = SettingsService::getOrganizationSettings($pdo, 2);
    assertTest($org2['name'] === 'Acme Corp' && $org2['timezone'] === 'UTC', 'Tenant 2 organization settings remain unaffected (Tenant Isolation)');
} catch (Throwable $e) {
    assertTest(false, 'Valid organization update threw exception', $e->getMessage());
}

// --- 6. NOTIFICATION PREFERENCES ---
echo "\n--- 6. Notification Preferences Updates ---\n";

// Invalid non-boolean preference
try {
    SettingsService::updateNotificationPreferences($pdo, 1, 1, [
        'lead_alerts' => 'string_not_bool'
    ]);
    assertTest(false, 'Non-boolean preference rejected', 'Expected InvalidArgumentException');
} catch (InvalidArgumentException $e) {
    assertTest(true, 'Non-boolean preference rejected with InvalidArgumentException');
}

// Valid notification update
try {
    $updatedPrefs = SettingsService::updateNotificationPreferences($pdo, 1, 1, [
        'lead_alerts' => false,
        'quota_alerts' => true
    ]);
    assertTest($updatedPrefs['lead_alerts'] === false, 'Notification preference lead_alerts updated to false');
    assertTest($updatedPrefs['conversation_alerts'] === true, 'Unspecified preference conversation_alerts preserved');
    assertTest($updatedPrefs['quota_alerts'] === true, 'Preference quota_alerts preserved');
} catch (Throwable $e) {
    assertTest(false, 'Valid notification update threw exception', $e->getMessage());
}

// --- 7. SHORTCUTS SUMMARY ---
echo "\n--- 7. Shortcuts Summary ---\n";
try {
    $sum1 = SettingsService::getShortcutsSummary($pdo, 1);
    assertTest($sum1['subscription']['plan_slug'] === 'pro' && $sum1['subscription']['status'] === 'active', 'Summary returns Pro active plan for Org 1');
    assertTest($sum1['team']['total_members'] === 1, 'Summary returns team member count for Org 1');
    assertTest($sum1['integrations']['active_webhooks'] === 2, 'Summary returns active webhook count for Org 1 (2 active out of 3)');

    // Org 2 summary isolation
    $sum2 = SettingsService::getShortcutsSummary($pdo, 2);
    assertTest($sum2['subscription']['plan_slug'] === 'free', 'Summary falls back to Free plan for Org 2 without subscription');
    assertTest($sum2['team']['total_members'] === 1, 'Summary returns Org 2 team count (1)');
    assertTest($sum2['integrations']['active_webhooks'] === 1, 'Summary returns Org 2 webhook count (1)');
} catch (Throwable $e) {
    assertTest(false, 'Shortcuts summary threw exception', $e->getMessage());
}

// --- 8. CLEANUP TEST DATABASE ---
echo "\n--- 8. Cleaning Up Isolated Test Database ---\n";
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDbName}`;");
assertTest(true, 'Isolated test database dropped cleanly');

echo "\n" . implode("\n", $results) . "\n\n";
echo "================================================================\n";
echo "📊 SETTINGS SERVICE TEST SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "================================================================\n";

if ($failed > 0) {
    exit(1);
}
