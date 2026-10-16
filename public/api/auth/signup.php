<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::startSession();

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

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

    if (strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Password must be at least 6 characters']);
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
    $stmtUser = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, status, last_login_at, created_at, updated_at)
         VALUES (?, ?, ?, "active", NOW(), NOW(), NOW())'
    );
    $stmtUser->execute([$name, $email, $passwordHash]);
    $userId = (int) $pdo->lastInsertId();

    // 4. Assign Owner Role (role_id = 1)
    $stmtMember = $pdo->prepare(
        'INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at)
         VALUES (?, ?, 1, NOW(), NOW())'
    );
    $stmtMember->execute([$orgId, $userId]);

    // 5. Initialize Organization Settings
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

    // 6. Assign Free Plan Subscription
    $stmtPlan = $pdo->query("SELECT id FROM plans WHERE slug = 'free' OR name = 'Free' LIMIT 1");
    $planRow = $stmtPlan->fetch();
    $freePlanId = $planRow ? (int) $planRow['id'] : 1;

    $stmtSub = $pdo->prepare(
        'INSERT INTO organization_subscriptions (organization_id, plan_id, status, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at)
         VALUES (?, ?, "active", NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), 0, NOW(), NOW())'
    );
    $stmtSub->execute([$orgId, $freePlanId]);

    // 7. Provision Default AI Bot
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

    // 10. Audit Log Entry
    $stmtAudit = $pdo->prepare(
        'INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)
         VALUES (?, ?, "user_signup", "user", ?, ?, ?, ?, NOW())'
    );
    $metadata = json_encode([
        'organization_name' => $orgName,
        'email' => $email,
        'bot_id' => $botId,
        'plan' => 'free'
    ]);
    $stmtAudit->execute([
        $orgId,
        $userId,
        $userId,
        $metadata,
        $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        $_SERVER['HTTP_USER_AGENT'] ?? 'Web Browser'
    ]);

    // Commit all changes
    $pdo->commit();

    // 11. Establish User Session in SaaSAuth
    SaaSAuth::login($userId, $orgId, 1);

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => 'Account provisioned successfully!',
        'redirect' => '/dashboard/',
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
