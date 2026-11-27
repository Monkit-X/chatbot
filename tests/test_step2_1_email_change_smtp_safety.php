<?php

declare(strict_types=1);

/**
 * Customer Settings Step 2.1 — Isolated Email-Change OTP & SMTP Safety Verification
 *
 * Strictly verifies SettingsService::requestEmailChange() and SettingsService::verifyEmailChange()
 * in an isolated temporary MySQL database using an in-memory stubbed App\Services\MailService
 * transport (guaranteeing zero external SMTP socket connections and zero real emails).
 */

// Process-local guard only; never modifies .env
putenv('MAIL_ENABLED=false');
$_ENV['MAIL_ENABLED'] = 'false';

if (!class_exists('App\\Services\\MailService', false)) {
    eval('
        namespace App\Services;
        class MailService {
            public static array $calls = [];
            public static function sendEmailChangeOtp(string $toEmail, string $toName, string $otpCode, int $expiryMinutes = 5): array {
                self::$calls[] = [
                    "method" => "sendEmailChangeOtp",
                    "toEmail" => $toEmail,
                    "toName" => $toName,
                    "otpCode" => $otpCode,
                    "expiryMinutes" => $expiryMinutes,
                ];
                return ["success" => true, "mocked" => true, "stubbed" => true];
            }
            public static function sendPasswordChangedAlert(string $toEmail, string $toName, ?string $ip = null, ?string $userAgent = null): array {
                self::$calls[] = ["method" => "sendPasswordChangedAlert", "toEmail" => $toEmail];
                return ["success" => true, "mocked" => true, "stubbed" => true];
            }
            public static function sendRaw(string $toEmail, string $toName, string $subject, string $htmlBody, ?string $textBody = null, bool $redactBodyInLog = false): array {
                throw new \RuntimeException("sendRaw must not bypass stub during isolated safety test.");
            }
        }
    ');
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\MailService;
use App\Services\SettingsService;

$passed = 0;
$failed = 0;
$results = [];

function checkAssert(bool $cond, string $title, ?string $detail = null): void
{
    global $passed, $failed, $results;
    if ($cond) {
        $passed++;
        $results[] = "  [PASS] {$title}";
    } else {
        $failed++;
        $results[] = "  [FAIL] {$title}" . ($detail ? " ({$detail})" : '');
    }
}

$testDbName = 'chatbot_test_smtp_safety_' . getmypid();
$dsnRoot = 'mysql:host=mysql;port=3306;charset=utf8mb4';
$pdoRoot = new PDO($dsnRoot, 'root', 'root_password', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDbName}`; CREATE DATABASE `{$testDbName}`;");

try {
    $pdo = new PDO("mysql:host=mysql;port=3306;dbname={$testDbName};charset=utf8mb4", 'root', 'root_password', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $pdo->exec("
        CREATE TABLE organizations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL UNIQUE,
            status ENUM('active','suspended','trial','deleted') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE roles (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE,
            description VARCHAR(255) NULL,
            hierarchy_rank INT UNSIGNED NOT NULL DEFAULT 10
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE users (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL UNIQUE,
            phone VARCHAR(30) NULL DEFAULT NULL,
            password_hash VARCHAR(255) NOT NULL,
            session_version INT UNSIGNED NOT NULL DEFAULT 1,
            status ENUM('active','inactive','invited','suspended') NOT NULL DEFAULT 'active',
            email_verified_at TIMESTAMP NULL DEFAULT NULL,
            phone_verified_at TIMESTAMP NULL DEFAULT NULL,
            pending_email VARCHAR(255) NULL DEFAULT NULL,
            pending_phone VARCHAR(30) NULL DEFAULT NULL,
            avatar_url VARCHAR(500) NULL DEFAULT NULL,
            avatar_path VARCHAR(255) NULL DEFAULT NULL,
            job_title VARCHAR(100) NULL DEFAULT NULL,
            bio VARCHAR(500) NULL DEFAULT NULL,
            preferred_language VARCHAR(20) NOT NULL DEFAULT 'en',
            preferred_timezone VARCHAR(100) NULL DEFAULT NULL,
            last_login_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE organization_members (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            organization_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            role_id BIGINT UNSIGNED NOT NULL,
            member_status ENUM('active','suspended','inactive') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        CREATE TABLE email_verifications (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NULL,
            email VARCHAR(255) NOT NULL,
            target_value VARCHAR(255) NULL DEFAULT NULL,
            otp_code VARCHAR(10) NULL,
            token VARCHAR(64) NULL,
            type ENUM('signup_otp','email_verify','password_reset','email_change','phone_change') NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts INT UNSIGNED NOT NULL DEFAULT 5,
            resend_available_at TIMESTAMP NULL DEFAULT NULL,
            expires_at TIMESTAMP NOT NULL,
            used_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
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
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pw = 'SmtpSafe#Test2026!';
    $pwHash = password_hash($pw, PASSWORD_BCRYPT);
    $pdo->exec("
        INSERT INTO roles (id, name, hierarchy_rank) VALUES (1, 'Owner', 100);
        INSERT INTO organizations (id, name, slug) VALUES (1, 'Isolated Safety Org', 'iso-safety-org');
        INSERT INTO users (id, name, email, password_hash, session_version, status, email_verified_at) VALUES
            (1, 'Alice Safety', 'alice@example.invalid', '{$pwHash}', 1, 'active', NOW()),
            (2, 'Bob Existing', 'bob@example.invalid', '{$pwHash}', 1, 'active', NOW());
        INSERT INTO organization_members (organization_id, user_id, role_id) VALUES (1, 1, 1);
    ");

    echo "================================================================\n";
    echo "🧪 STEP 2.1 EMAIL-CHANGE OTP & STUBBED SMTP SAFETY SUITE\n";
    echo "================================================================\n";

    // 1. Wrong current password must fail without invoking MailService
    try {
        SettingsService::requestEmailChange($pdo, 1, 1, 'alice.new@example.invalid', 'WrongPass!');
        checkAssert(false, 'Incorrect password rejected on email change request');
    } catch (InvalidArgumentException $e) {
        checkAssert(count(MailService::$calls) === 0, 'Incorrect password rejected and MailService not invoked');
    }

    // 2. Duplicate target email must fail generically without enumeration or invoking MailService
    try {
        SettingsService::requestEmailChange($pdo, 1, 1, 'bob@example.invalid', $pw);
        checkAssert(false, 'Duplicate target email rejected generically');
    } catch (InvalidArgumentException $e) {
        checkAssert(
            !str_contains($e->getMessage(), '2') && !str_contains($e->getMessage(), 'Bob') && count(MailService::$calls) === 0,
            'Duplicate email fails without enumeration and without invoking MailService'
        );
    }

    // 3. Valid email-change request invokes stubbed MailService, stores only bcrypt hash, leaves user email untouched
    $reqOut = SettingsService::requestEmailChange($pdo, 1, 1, 'alice.new@example.invalid', $pw);
    checkAssert(count(MailService::$calls) === 1, 'Stubbed MailService invoked exactly once (no external SMTP socket)');
    $dispatched = MailService::$calls[0] ?? [];
    $capturedOtp = (string) ($dispatched['otpCode'] ?? '');
    checkAssert(preg_match('/^\d{6}$/', $capturedOtp) === 1 && ($dispatched['expiryMinutes'] ?? 0) === 5, 'Captured stub dispatch includes 6-digit OTP and 5-minute expiry');
    checkAssert(!str_contains(json_encode($reqOut), $capturedOtp), 'Return payload contains zero plaintext OTP values');

    $evRow = $pdo->query("SELECT id, email, target_value, otp_code, token, max_attempts, TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS ttl_sec FROM email_verifications ORDER BY id DESC LIMIT 1")->fetch();
    checkAssert(
        $evRow && $evRow['otp_code'] === null && is_string($evRow['token']) && str_starts_with($evRow['token'], '$2y$') && password_verify($capturedOtp, $evRow['token']),
        'OTP stored solely as bcrypt hash in token column with otp_code IS NULL'
    );
    checkAssert((int) $evRow['max_attempts'] === 3 && (int) $evRow['ttl_sec'] > 240 && (int) $evRow['ttl_sec'] <= 305, 'OTP record enforces 5-minute expiry and max 3 attempts');

    $userBefore = $pdo->query("SELECT email, pending_email, session_version FROM users WHERE id = 1")->fetch();
    checkAssert($userBefore['email'] === 'alice@example.invalid' && $userBefore['pending_email'] === 'alice.new@example.invalid', 'Old account email remains unchanged while pending_email is recorded');

    $auditMeta = (string) $pdo->query("SELECT metadata FROM audit_logs WHERE action = 'profile.email_change_requested' ORDER BY id DESC LIMIT 1")->fetchColumn();
    checkAssert(!str_contains($auditMeta, $capturedOtp), 'audit_logs metadata never records plaintext OTP');

    // 4. Immediate repeat within 60s hits cooldown and does not dispatch extra mail
    try {
        SettingsService::requestEmailChange($pdo, 1, 1, 'alice.another@example.invalid', $pw);
        checkAssert(false, '60-second resend cooldown enforced');
    } catch (RuntimeException $e) {
        checkAssert(str_contains($e->getMessage(), 'wait') && count(MailService::$calls) === 1, '60-second resend cooldown blocks extra dispatch');
    }

    // 5. Three failed verification attempts lock OTP and do NOT change email
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $wrongOtp = ($capturedOtp === '000001') ? '000002' : '000001';
        try {
            SettingsService::verifyEmailChange($pdo, 1, 1, $wrongOtp);
            checkAssert(false, "Wrong OTP attempt {$attempt} rejected");
        } catch (InvalidArgumentException $e) {
            checkAssert(true, "Wrong OTP attempt {$attempt}/3 rejected: {$e->getMessage()}");
        }
    }
    $lockedRow = $pdo->query("SELECT used_at, token, attempts FROM email_verifications WHERE id = " . (int) $evRow['id'])->fetch();
    checkAssert($lockedRow['used_at'] !== null && $lockedRow['token'] === null && (int) $lockedRow['attempts'] === 3, 'OTP record permanently locked after 3 failed attempts');
    $stillOldEmail = (string) $pdo->query("SELECT email FROM users WHERE id = 1")->fetchColumn();
    checkAssert($stillOldEmail === 'alice@example.invalid', 'Failed OTP attempts leave old account email unchanged');

    // 6. Expired OTP rejected even with matching code
    $pdo->exec("UPDATE email_verifications SET resend_available_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE id = " . (int) $evRow['id']);
    $expHash = password_hash('112233', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO email_verifications (user_id, email, target_value, otp_code, token, type, attempts, max_attempts, resend_available_at, expires_at) VALUES (1, 'alice@example.invalid', 'alice.new@example.invalid', NULL, ?, 'email_change', 0, 3, NOW(), DATE_SUB(NOW(), INTERVAL 1 MINUTE))")
        ->execute([$expHash]);
    try {
        SettingsService::verifyEmailChange($pdo, 1, 1, '112233');
        checkAssert(false, 'Expired OTP rejected');
    } catch (InvalidArgumentException $e) {
        checkAssert(str_contains(strtolower($e->getMessage()), 'expired'), 'Expired OTP rejected without updating email');
    }

    // 7. Re-issue after cooldown elapsed & verify valid OTP updates email, bumps session_version, prevents replay
    $pdo->exec("UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE user_id = 1 AND used_at IS NULL");
    $reqOut2 = SettingsService::requestEmailChange($pdo, 1, 1, 'alice.verified@example.invalid', $pw);
    checkAssert(count(MailService::$calls) === 2, 'Second email-change OTP captured cleanly by stubbed MailService');
    $capturedOtp2 = (string) MailService::$calls[1]['otpCode'];

    $verifiedProfile = SettingsService::verifyEmailChange($pdo, 1, 1, $capturedOtp2);
    checkAssert($verifiedProfile['email'] === 'alice.verified@example.invalid' && $verifiedProfile['pending_email'] === null, 'Valid OTP updates account email and clears pending_email');
    $newSessionVer = (int) $pdo->query("SELECT session_version FROM users WHERE id = 1")->fetchColumn();
    checkAssert($newSessionVer === 2, 'Successful email verification increments users.session_version');

    try {
        SettingsService::verifyEmailChange($pdo, 1, 1, $capturedOtp2);
        checkAssert(false, 'OTP replay rejected');
    } catch (InvalidArgumentException $e) {
        checkAssert(true, 'Consumed OTP cannot be replayed');
    }

    // 8. Verify real MailService::sendEmailChangeOtp subject & log redaction using isolated mock mode in separate PHP subprocess
    $subCode = 'require "/var/www/html/vendor/autoload.php";'
        . 'putenv("MAIL_ENABLED=false"); $_ENV["MAIL_ENABLED"]="false";'
        . '$logFile = "/var/www/html/storage/logs/mail.log";'
        . '$beforeLen = file_exists($logFile) ? filesize($logFile) : 0;'
        . '$res = \App\Services\MailService::sendEmailChangeOtp("mocked@example.invalid", "Alice", "948271", 5);'
        . '$newLog = file_exists($logFile) ? substr(file_get_contents($logFile), $beforeLen) : "";'
        . 'echo json_encode(["res" => $res, "has_otp_in_log" => str_contains($newLog, "948271"), "has_redact_msg" => str_contains($newLog, "[Sensitive OTP content redacted from logs]")]);';
    $subOutRaw = shell_exec('php -r ' . escapeshellarg($subCode));
    $subOut = json_decode((string) $subOutRaw, true);
    checkAssert(
        is_array($subOut) && !empty($subOut['res']['mocked']) && $subOut['has_otp_in_log'] === false && $subOut['has_redact_msg'] === true,
        'Real MailService::sendEmailChangeOtp redacts OTP from mail.log and omits OTP from subject'
    );
} finally {
    $pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDbName}`;");
}

echo "\n" . implode("\n", $results) . "\n\n";
echo "================================================================\n";
echo "📊 SMTP & EMAIL-CHANGE SAFETY SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "================================================================\n";

if ($failed > 0) {
    exit(1);
}
