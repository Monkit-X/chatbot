<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\SystemSettingsService;

WidgetSecurity::handlePreflight('GET, POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('GET, POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        $input = $_REQUEST;
    }

    $apiKey = trim((string) ($input['key'] ?? $input['api_key'] ?? ''));
    $sessionId = trim((string) ($input['session_id'] ?? ''));
    $currentUrl = trim((string) ($input['current_url'] ?? ''));
    $referrer = trim((string) ($input['referrer'] ?? ''));

    if ($apiKey === '' || $sessionId === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'API key and session_id are required'
        ]);
        exit;
    }

    // Rate limit per IP from centralized settings (default 120/min)
    $clientIp = RateLimiter::getClientIp();
    RateLimiter::enforce('presence:' . $clientIp, RateLimiter::limitFor('rate_limit_presence_rpm', 120), 60, true);

    $pdo = Database::getConnection();

    // Resolve API key to bot and organization
    $stmt = $pdo->prepare(
        'SELECT b.id as bot_id, b.organization_id, b.status as bot_status
         FROM api_keys k
         INNER JOIN bots b ON b.id = k.bot_id
         WHERE k.public_key = ? AND k.status = "active"
         LIMIT 1'
    );
    $stmt->execute([$apiKey]);
    $bot = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$bot) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid or inactive API key'
        ]);
        exit;
    }

    $botId = (int) $bot['bot_id'];
    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'GET, POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
    $orgId = (int) $bot['organization_id'];
    $userAgent = substr(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 512);
    $currentUrl = substr($currentUrl, 0, 2048);
    $referrer = substr($referrer, 0, 2048);

    // Upsert visitor session
    $upsertStmt = $pdo->prepare(
        'INSERT INTO visitor_sessions 
            (organization_id, bot_id, session_id, current_url, referrer, ip_address, user_agent, first_seen_at, last_seen_at)
         VALUES 
            (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE
            current_url = VALUES(current_url),
            referrer = COALESCE(NULLIF(VALUES(referrer), ""), referrer),
            ip_address = VALUES(ip_address),
            user_agent = VALUES(user_agent),
            last_seen_at = CURRENT_TIMESTAMP'
    );
    $upsertStmt->execute([
        $orgId,
        $botId,
        $sessionId,
        $currentUrl !== '' ? $currentUrl : null,
        $referrer !== '' ? $referrer : null,
        $clientIp,
        $userAgent !== '' ? $userAgent : null
    ]);

    // 7-day retention policy: probabilistically clean up records older than 7 days (1 in 50 requests)
    if (random_int(1, 50) === 1) {
        $pdo->query('DELETE FROM visitor_sessions WHERE last_seen_at < NOW() - INTERVAL 7 DAY');
    }

    echo json_encode([
        'success' => true,
        'active' => true,
        'session_id' => $sessionId,
        'bot_id' => $botId
    ]);

} catch (Throwable $e) {
    error_log('Widget presence error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to update visitor presence.'
    ]);
}

