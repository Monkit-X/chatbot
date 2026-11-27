<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Config\Config;
use App\Database\Database;
use App\Services\FirebaseAuthService;
use App\Services\MailService;
use App\Security\RateLimiter;

SaaSAuth::startSession();

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $idToken = trim((string) ($input['id_token'] ?? ''));

    if ($idToken === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Google ID token is required']);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    $rateLimitKey = "google_auth:{$ip}";
    if (RateLimiter::tooManyAttempts($rateLimitKey, 15)) {
        $retryAfter = max(1, RateLimiter::availableIn($rateLimitKey));
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'error' => "Too many login attempts. Please wait {$retryAfter} seconds.",
            'retry_after' => $retryAfter
        ]);
        exit;
    }

    // Verify token
    $googleUser = verifyGoogleIdToken($idToken);
    if (!$googleUser) {
        RateLimiter::hit($rateLimitKey, 300);
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid or expired Google authentication token'
        ]);
        exit;
    }

    RateLimiter::reset($rateLimitKey);

    $email = trim(strtolower((string) $googleUser['email']));
    $name = trim((string) ($googleUser['name'] ?? 'Google User'));
    $firebaseUid = trim((string) ($googleUser['firebase_uid'] ?? $googleUser['sub'] ?? ''));
    $googleProviderSub = trim((string) ($googleUser['google_sub'] ?? ''));
    $googleId = $firebaseUid !== '' ? $firebaseUid : $googleProviderSub;
    $avatarUrl = trim((string) ($googleUser['picture'] ?? ''));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Google account must have a valid email address']);
        exit;
    }

    $pdo = Database::getConnection();

    $selectUserSql = 'SELECT 
            u.id AS user_id,
            u.name,
            u.email,
            u.status AS user_status,
            u.google_id,
            u.email_verified_at,
            om.organization_id,
            om.role_id,
            o.name AS organization_name,
            o.slug AS organization_slug,
            o.status AS organization_status,
            r.name AS role_name
         FROM users u
         LEFT JOIN organization_members om ON om.user_id = u.id
         LEFT JOIN organizations o ON o.id = om.organization_id
         LEFT JOIN roles r ON r.id = om.role_id';

    // 1. Prefer deterministic lookup by verified Google email (prevents duplicate accounts)
    $stmtByEmail = $pdo->prepare($selectUserSql . ' WHERE u.email = ? LIMIT 1');
    $stmtByEmail->execute([$email]);
    $existingUser = $stmtByEmail->fetch();

    // 2. Fallback lookup by linked google_id if email changed on provider
    if (!$existingUser && ($firebaseUid !== '' || $googleProviderSub !== '')) {
        $idCandidates = array_values(array_unique(array_filter([$firebaseUid, $googleProviderSub])));
        $placeholders = implode(',', array_fill(0, count($idCandidates), '?'));
        $stmtByGoogleId = $pdo->prepare($selectUserSql . " WHERE u.google_id IN ({$placeholders}) LIMIT 1");
        $stmtByGoogleId->execute($idCandidates);
        $existingUser = $stmtByGoogleId->fetch();
    }

    if ($existingUser) {
        // Existing user flow
        if ($existingUser['user_status'] !== 'active') {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Your account is suspended or inactive. Please contact your workspace administrator.'
            ]);
            exit;
        }

        if (!empty($existingUser['organization_status']) && $existingUser['organization_status'] !== 'active') {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Your workspace account is currently suspended or inactive.'
            ]);
            exit;
        }

        if (empty($existingUser['organization_id'])) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'No active workspace membership found for this account.'
            ]);
            exit;
        }

        // Prevent hijacking an existing account already bound to a different Google UID
        $existingGoogleId = trim((string) ($existingUser['google_id'] ?? ''));
        $allowedUids = array_values(array_unique(array_filter([$firebaseUid, $googleProviderSub])));
        if ($existingGoogleId !== '' && !in_array($existingGoogleId, $allowedUids, true)) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'code' => 'ACCOUNT_CONFLICT',
                'error' => 'This email is already linked to a different Google account. Please sign in with your linked account or password.'
            ]);
            exit;
        }

        // Link Google ID and update avatar/verification timestamp if missing (never overwrites password_hash)
        $stmtUpdate = $pdo->prepare(
            'UPDATE users 
             SET google_id = COALESCE(NULLIF(google_id, ""), ?),
                 avatar_url = COALESCE(NULLIF(avatar_url, ""), ?),
                 email_verified_at = COALESCE(email_verified_at, NOW()),
                 last_login_at = NOW(),
                 updated_at = NOW()
             WHERE id = ?'
        );
        $stmtUpdate->execute([$googleId, $avatarUrl, (int) $existingUser['user_id']]);

        // Never grant Super Admin role through customer Google Login
        $roleId = (int) ($existingUser['role_id'] ?? 3); // default to Member if unassigned
        $orgId = (int) $existingUser['organization_id'];

        SaaSAuth::login((int) $existingUser['user_id'], $orgId, $roleId);
        SaaSAuth::recordLoginHistory((int) $existingUser['user_id'], $orgId, $email, 'success', 'google');

        echo json_encode([
            'success' => true,
            'message' => 'Signed in successfully with Google',
            'redirect' => '/',
            'user' => [
                'id' => (int) $existingUser['user_id'],
                'name' => $existingUser['name'],
                'email' => $existingUser['email']
            ],
            'organization' => [
                'id' => $orgId,
                'name' => $existingUser['organization_name'] ?? 'Workspace',
                'slug' => $existingUser['organization_slug'] ?? 'workspace'
            ]
        ]);
        exit;
    }

    // New user self-service provisioning via Google
    $pdo->beginTransaction();

    $orgName = $name . "'s Team";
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

    // 1. Insert Organization
    $stmtOrg = $pdo->prepare(
        'INSERT INTO organizations (name, slug, status, created_at, updated_at) 
         VALUES (?, ?, "active", NOW(), NOW())'
    );
    $stmtOrg->execute([$orgName, $orgSlug]);
    $orgId = (int) $pdo->lastInsertId();

    // 2. Insert User (pre-verified by Google)
    $randomPassword = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT);
    $stmtUser = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, status, email_verified_at, google_id, avatar_url, last_login_at, created_at, updated_at)
         VALUES (?, ?, ?, "active", NOW(), ?, ?, NOW(), NOW(), NOW())'
    );
    $stmtUser->execute([$name, $email, $randomPassword, $googleId, $avatarUrl]);
    $userId = (int) $pdo->lastInsertId();

    // 3. Assign Owner Role (role_id = 1)
    $stmtMember = $pdo->prepare(
        'INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at)
         VALUES (?, ?, 1, NOW(), NOW())'
    );
    $stmtMember->execute([$orgId, $userId]);

    // 4. Initialize Organization Settings
    $stmtSettings = $pdo->prepare(
        'INSERT INTO organization_settings (organization_id, support_email, timezone, date_format, notification_preferences, created_at, updated_at)
         VALUES (?, ?, "UTC", "YYYY-MM-DD", ?, NOW(), NOW())'
    );
    $defaultNotifs = json_encode([
        'email_daily_digest' => true,
        'email_hot_leads' => true,
        'email_system_alerts' => true
    ]);
    $stmtSettings->execute([$orgId, $email, $defaultNotifs]);

    // 5. Subscriptions and trials are not auto-assigned on registration.
    // Customers activate trials or paid plans explicitly.

    // 6. Provision Default AI Bot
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
        'INSERT INTO bots (organization_id, name, slug, status, system_prompt, welcome_message, widget_settings, created_at, updated_at)
         VALUES (?, ?, ?, "active", ?, ?, ?, NOW(), NOW())'
    );
    $stmtBot->execute([$orgId, $botName, $botSlug, $systemPrompt, $welcomeMessage, $widgetSettings]);
    $botId = (int) $pdo->lastInsertId();

    // 7. Generate Public API Key for Widget
    $apiKey = 'pk_live_' . bin2hex(random_bytes(24));
    $stmtKey = $pdo->prepare(
        'INSERT INTO api_keys (bot_id, public_key, status, created_at)
         VALUES (?, ?, "active", NOW())'
    );
    $stmtKey->execute([$botId, $apiKey]);

    // 8. Auto-authorize localhost and 127.0.0.1 in bot_domains
    $stmtDomain = $pdo->prepare(
        'INSERT INTO bot_domains (bot_id, domain, verified, created_at)
         VALUES (?, "localhost", 1, NOW()), (?, "127.0.0.1", 1, NOW())'
    );
    $stmtDomain->execute([$botId, $botId]);

    // 9. Audit Log
    $stmtAudit = $pdo->prepare(
        'INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)
         VALUES (?, ?, "user_signup_google", "user", ?, ?, ?, ?, NOW())'
    );
    $metadata = json_encode([
        'organization_name' => $orgName,
        'email' => $email,
        'google_id' => $googleId,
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

    $pdo->commit();

    // 10. Send Welcome Email
    try {
        MailService::sendWelcome($email, $name, $orgName, $botName);
    } catch (\Throwable $e) {
        // Mail failure must never revert workspace creation
    }

    // 11. Establish SaaS Session
    SaaSAuth::login($userId, $orgId, 1);

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => 'Workspace provisioned successfully via Google!',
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
        ]
    ]);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[google-login] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to process Google sign-in right now. Please try again.'
    ]);
}

/**
 * Verifies Firebase Auth ID tokens (RS256 via Google SecureToken X.509 certs),
 * raw Google OAuth2 ID tokens (if explicitly sent with issuer accounts.google.com),
 * or mock test tokens in non-production environments.
 */
function verifyGoogleIdToken(string $token): ?array
{
    // 1. Support mock token strictly for automated local/staging testing
    if (str_starts_with($token, 'mock_google_token_') && !Config::isProduction()) {
        $email = substr($token, strlen('mock_google_token_'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $name = ucwords(explode('@', $email)[0]);
            return [
                'firebase_uid' => 'mock_sub_' . md5($email),
                'google_sub' => 'mock_sub_' . md5($email),
                'email' => $email,
                'name' => $name,
                'sub' => 'mock_sub_' . md5($email),
                'picture' => 'https://ui-avatars.com/api/?name=' . urlencode($name),
                'email_verified' => true
            ];
        }
        return null;
    }

    // 2. Inspect JWT issuer to distinguish Firebase Auth ID tokens from raw Google OAuth2 tokens
    $unverifiedClaims = FirebaseAuthService::peekUnverifiedClaims($token);
    if (!is_array($unverifiedClaims)) {
        return null;
    }

    $iss = (string) ($unverifiedClaims['iss'] ?? '');

    // 2a. Standard Google OAuth2 ID token (iss = accounts.google.com) -> validate via tokeninfo
    if ($iss === 'https://accounts.google.com' || $iss === 'accounts.google.com') {
        $googleClientId = trim((string) (Config::get('GOOGLE_CLIENT_ID') ?? ''));
        $firebaseSenderId = trim((string) (Config::get('FIREBASE_MESSAGING_SENDER_ID') ?? ''));
        if ($googleClientId === '' && $firebaseSenderId === '') {
            return null;
        }

        $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($token);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 8,
                'ignore_errors' => true
            ]
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if (!$raw) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['email']) || !empty($data['error']) || !empty($data['error_description'])) {
            return null;
        }
        $emailVerifiedRaw = $data['email_verified'] ?? false;
        $isVerified = ($emailVerifiedRaw === true || $emailVerifiedRaw === 'true' || $emailVerifiedRaw === 1 || $emailVerifiedRaw === '1');
        if (!$isVerified) {
            return null;
        }
        $aud = (string) ($data['aud'] ?? '');
        $audMatched = ($googleClientId !== '' && hash_equals($googleClientId, $aud))
            || ($firebaseSenderId !== '' && str_starts_with($aud, $firebaseSenderId . '-'));
        if (!$audMatched) {
            return null;
        }

        return [
            'firebase_uid' => (string) ($data['sub'] ?? ''),
            'google_sub' => (string) ($data['sub'] ?? ''),
            'email' => (string) $data['email'],
            'name' => (string) ($data['name'] ?? explode('@', $data['email'])[0]),
            'sub' => (string) ($data['sub'] ?? ''),
            'picture' => (string) ($data['picture'] ?? ''),
            'email_verified' => true
        ];
    }

    // 2b. Primary Firebase Auth ID Token (RS256 JWT issued by https://securetoken.google.com/<projectId>)
    try {
        return FirebaseAuthService::verifyIdToken($token);
    } catch (\Throwable $e) {
        error_log('[google-login] Firebase token verification failed: ' . $e->getMessage());
        return null;
    }
}

