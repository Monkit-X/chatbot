<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Config\Config;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\MailService;
use App\Services\SystemSettingsService;

SaaSAuth::startSession();

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    if (!SystemSettingsService::getBoolean('allow_self_serve_signup', true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Self-serve registration is currently disabled.']);
        exit;
    }

    RateLimiter::enforce('signup:' . RateLimiter::getClientIp(), RateLimiter::limitFor('rate_limit_signup_per_5m', 10), 300, false);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $name = trim((string) ($input['name'] ?? ''));
    $email = trim(strtolower((string) ($input['email'] ?? '')));
    $password = (string) ($input['password'] ?? '');
    $orgName = trim((string) ($input['organization_name'] ?? ''));

    if ($name === '' || strlen($name) < 2) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Full name must be at least 2 characters']);
        exit;
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid work email is required']);
        exit;
    }

    if (strlen($password) < 8) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Password must be at least 8 characters']);
        exit;
    }

    if ($orgName === '') {
        $orgName = $name . "'s Team";
    }

    $pdo = Database::getConnection();

    // Check if user already exists
    $stmtCheck = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $stmtCheck->execute([$email]);
    if ($stmtCheck->fetch()) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'An account with this email already exists. Please log in.'
        ]);
        exit;
    }

    $verificationRequired = SystemSettingsService::getBoolean('require_email_verify', Config::getBool('MAIL_VERIFICATION_REQUIRED', true));

    // Begin atomic onboarding transaction
    $pdo->beginTransaction();

    // 1. Generate unique organization slug
    $baseSlug = strtolower(trim($orgName));
    $baseSlug = preg_replace('/[^a-z0-9]+/', '-', $baseSlug);
    $baseSlug = trim($baseSlug, '-');
    if ($baseSlug === '') {
        $baseSlug = 'org';
    }
    $orgSlug = $baseSlug;
    $counter = 1;
    while (true) {
        $slugCheck = $pdo->prepare('SELECT id FROM organizations WHERE slug = ? LIMIT 1');
        $slugCheck->execute([$orgSlug]);
        if (!$slugCheck->fetch()) {
            break;
        }
        $orgSlug = $baseSlug . '-' . (++$counter);
    }

    // 2. Insert Organization
    $stmtOrg = $pdo->prepare(
        'INSERT INTO organizations (name, slug, status, created_at, updated_at) 
         VALUES (?, ?, "active", NOW(), NOW())'
    );
    $stmtOrg->execute([$orgName, $orgSlug]);
    $orgId = (int) $pdo->lastInsertId();

    // 3. Insert User
    $passwordHash = password_hash($password, PASSWORD_BCRYPT);
    $verifiedAt = $verificationRequired ? null : date('Y-m-d H:i:s');

    $stmtUser = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, status, email_verified_at, last_login_at, created_at, updated_at)
         VALUES (?, ?, ?, "active", ?, NOW(), NOW(), NOW())'
    );
    $stmtUser->execute([$name, $email, $passwordHash, $verifiedAt]);
    $userId = (int) $pdo->lastInsertId();

    // 4. Assign Owner Role (role_id = 1)
    $stmtMember = $pdo->prepare(
        'INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at)
         VALUES (?, ?, 1, NOW(), NOW())'
    );
    $stmtMember->execute([$orgId, $userId]);

    $defaultTz = SystemSettingsService::getString('default_timezone', 'UTC');
    $defaultDateFmt = SystemSettingsService::getString('default_date_format', 'YYYY-MM-DD');
    if (!in_array($defaultDateFmt, ['YYYY-MM-DD', 'DD/MM/YYYY', 'MM/DD/YYYY'], true)) {
        $defaultDateFmt = 'YYYY-MM-DD';
    }

    // 5. Initialize Organization Settings
    $stmtSettings = $pdo->prepare(
        'INSERT INTO organization_settings (organization_id, support_email, timezone, date_format, notification_preferences, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, NOW(), NOW())'
    );
    $defaultNotifs = json_encode([
        'email_daily_digest' => true,
        'email_hot_leads' => true,
        'email_system_alerts' => true
    ]);
    $stmtSettings->execute([$orgId, $email, $defaultTz, $defaultDateFmt, $defaultNotifs]);

    // 6. Subscriptions and trials are not auto-assigned on registration.
    // Customers activate trials or paid plans explicitly.

    $defaultLanguage = SystemSettingsService::getString('default_language', 'en');
    $defaultLlm = SystemSettingsService::resolveLlmModel(null);

    // 7. Provision Default AI Bot (respecting auto_provision_bot policy)
    $botId = 0;
    $botName = null;
    $apiKey = null;
    if (SystemSettingsService::getBoolean('auto_provision_bot', true)) {
        $botName = $orgName . ' AI Assistant';
        $botSlug = 'assistant-' . bin2hex(random_bytes(4));
        $systemPrompt = "You are a professional, helpful AI customer support representative for {$orgName}. Answer customer questions accurately using the knowledge base. Be concise, polite, and assist visitors with product queries and scheduling.";
        $welcomeMessage = "Hello! 👋 Welcome to {$orgName}. How can I assist you today?";
        $widgetSettings = json_encode([
            'primary_color' => '#2563eb',
            'position' => 'bottom-right',
            'bot_avatar' => '🤖',
            'require_email' => false
        ]);

        $stmtBot = $pdo->prepare(
            'INSERT INTO bots (organization_id, name, slug, status, system_prompt, model, language, welcome_message, widget_settings, created_at, updated_at)
             VALUES (?, ?, ?, "active", ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $stmtBot->execute([$orgId, $botName, $botSlug, $systemPrompt, $defaultLlm, $defaultLanguage, $welcomeMessage, $widgetSettings]);
        $botId = (int) $pdo->lastInsertId();

        // 8. Generate Public API Key for Widget
        $apiKey = 'pk_live_' . bin2hex(random_bytes(24));
        $stmtKey = $pdo->prepare(
            'INSERT INTO api_keys (bot_id, public_key, status, created_at)
             VALUES (?, ?, "active", NOW())'
        );
        $stmtKey->execute([$botId, $apiKey]);

        // 9. Auto-authorize localhost and 127.0.0.1 in bot_domains
        $stmtDomain = $pdo->prepare(
            'INSERT INTO bot_domains (bot_id, domain, verified, created_at)
             VALUES (?, "localhost", 1, NOW()), (?, "127.0.0.1", 1, NOW())'
        );
        $stmtDomain->execute([$botId, $botId]);
    }

    // 10. Audit Log Entry
    $stmtAudit = $pdo->prepare(
        'INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)
         VALUES (?, ?, "user_signup", "user", ?, ?, ?, ?, NOW())'
    );
    $metadata = json_encode([
        'organization_name' => $orgName,
        'email' => $email,
        'bot_id' => $botId,
        'plan' => 'none'
    ]);
    $stmtAudit->execute([
        $orgId,
        $userId,
        $userId,
        $metadata,
        $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        $_SERVER['HTTP_USER_AGENT'] ?? 'Web Browser'
    ]);

    $otpCode = null;

    if ($verificationRequired) {
        // Generate 6-digit verification OTP
        $otpCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = date('Y-m-d H:i:s', time() + (15 * 60));
        $resendAvailableAt = date('Y-m-d H:i:s', time() + 60);

        $stmtVerif = $pdo->prepare(
            'INSERT INTO email_verifications (user_id, email, otp_code, type, attempts, max_attempts, resend_available_at, expires_at, created_at)
             VALUES (?, ?, ?, "signup_otp", 0, 5, ?, ?, NOW())'
        );
        $stmtVerif->execute([$userId, $email, $otpCode, $resendAvailableAt, $expiresAt]);
    }

    // Commit all database changes
    $pdo->commit();

    // Dispatch emails (safe after commit so failures never roll back account creation)
    if ($verificationRequired && $otpCode !== null) {
        $mailResult = ['success' => false];
        try {
            $mailResult = MailService::sendSignupOtp($email, $name, $otpCode, 15);
        } catch (\Throwable $e) {
            error_log('signup verification email dispatch failed: ' . $e->getMessage());
        }

        $resp = [
            'success' => true,
            'verification_required' => true,
            'email_sent' => !empty($mailResult['success']),
            'email' => $email,
            'message' => !empty($mailResult['success'])
                ? 'Workspace provisioned! Please enter the 6-digit verification code sent to your email to activate your account.'
                : 'Workspace provisioned, but the verification email could not be sent. Please request a new code later.',
            'cooldown_seconds' => 60,
            'user' => [
                'id' => $userId,
                'name' => $name,
                'email' => $email
            ],
            'organization' => [
                'id' => $orgId,
                'name' => $orgName,
                'slug' => $orgSlug
            ],
            'bot' => [
                'id' => $botId,
                'name' => $botName,
                'public_key' => $apiKey
            ]
        ];

        if (Config::isLocal() && !Config::getBool('MAIL_ENABLED', false)) {
            $resp['mock_otp'] = $otpCode;
        }

        http_response_code(201);
        echo json_encode($resp);
        exit;
    }

    // If verification not required, establish session and send welcome
    SaaSAuth::login($userId, $orgId, 1);

    try {
        MailService::sendWelcome($email, $name, $orgName, $botName ?? ($orgName . ' AI Assistant'));
    } catch (\Throwable $e) {
        // Keep going
    }

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'verification_required' => false,
        'message' => 'Account provisioned successfully!',
        'redirect' => '/',
        'user' => [
            'id' => $userId,
            'name' => $name,
            'email' => $email
        ],
        'organization' => [
            'id' => $orgId,
            'name' => $orgName,
            'slug' => $orgSlug
        ],
        'bot' => [
            'id' => $botId,
            'name' => $botName,
            'public_key' => $apiKey
        ]
    ]);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to complete registration: ' . $e->getMessage()
    ]);
}
