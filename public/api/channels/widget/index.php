<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

// Allow channels.view or integrations.view or agents.view
if (!SaaSAuth::hasPermission('channels.view') && !SaaSAuth::hasPermission('integrations.view') && !SaaSAuth::hasPermission('agents.view')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    // 1. Fetch all bots for this organization
    $stmt = $db->prepare('
        SELECT
            id,
            name,
            slug,
            status,
            system_prompt,
            welcome_message,
            widget_settings,
            created_at,
            updated_at
        FROM bots
        WHERE organization_id = :organization_id
        ORDER BY id ASC
    ');

    $stmt->execute([':organization_id' => $organizationId]);
    $availableBots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($availableBots)) {
        echo json_encode([
            'success' => true,
            'has_bots' => false,
            'message' => 'No AI agents created yet. Please create an agent first.',
            'available_bots' => [],
            'selected_bot' => null,
            'widget_settings' => null,
            'api_key' => null,
            'embed_code' => '',
            'stats' => [
                'total_conversations' => 0,
                'total_leads' => 0,
                'last_activity_at' => null
            ]
        ]);
        exit;
    }

    // 2. Select target bot (requested by ?bot_id=X or default to first bot)
    $requestedBotId = isset($_GET['bot_id']) ? (int)$_GET['bot_id'] : 0;
    $selectedBot = null;

    if ($requestedBotId > 0) {
        foreach ($availableBots as $b) {
            if ((int)$b['id'] === $requestedBotId) {
                $selectedBot = $b;
                break;
            }
        }
    }

    if (!$selectedBot) {
        $selectedBot = $availableBots[0];
    }

    $botId = (int)$selectedBot['id'];

    // 3. Fetch active API key for selected bot (or generate one if missing)
    $stmt = $db->prepare('
        SELECT id, bot_id, public_key, status, created_at
        FROM api_keys
        WHERE bot_id = :bot_id
          AND status = "active"
        ORDER BY id DESC
        LIMIT 1
    ');

    $stmt->execute([':bot_id' => $botId]);
    $apiKeyRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$apiKeyRow) {
        // Generate initial public key for this bot
        $newKey = 'pk_live_' . bin2hex(random_bytes(24));
        $stmtInsert = $db->prepare('
            INSERT INTO api_keys (bot_id, public_key, status)
            VALUES (:bot_id, :public_key, "active")
        ');
        $stmtInsert->execute([
            ':bot_id' => $botId,
            ':public_key' => $newKey
        ]);

        $apiKeyRow = [
            'id' => (int)$db->lastInsertId(),
            'bot_id' => $botId,
            'public_key' => $newKey,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s')
        ];
    }

    // 4. Parse widget settings with defaults
    $rawSettings = [];
    if (!empty($selectedBot['widget_settings']) && is_string($selectedBot['widget_settings'])) {
        $decoded = json_decode($selectedBot['widget_settings'], true);
        if (is_array($decoded)) {
            $rawSettings = $decoded;
        }
    }

    $isBotActive = ($selectedBot['status'] ?? 'active') === 'active';
    $rawGreeting = $rawSettings['greeting_message'] ?? ($selectedBot['welcome_message'] ?: 'Hello! How can I assist you today?');
    $greeting = trim((string)$rawGreeting);
    $greeting = preg_replace('/Hello!\s*[,.]+\s*How can I assist you today\?/i', 'Hello! How can I assist you today?', $greeting);
    $greeting = preg_replace('/([!?.])\s*[,.]+\s*([A-Za-z])/u', '$1 $2', $greeting);
    if ($greeting === '') {
        $greeting = 'Hello! How can I assist you today?';
    }

    $rawWidth = isset($rawSettings['widget_width']) ? (int)$rawSettings['widget_width'] : 360;
    if ($rawWidth < 280) {
        $rawWidth = 280;
    } elseif ($rawWidth > 600) {
        $rawWidth = 600;
    }

    $rawHeight = isset($rawSettings['widget_height']) ? (int)$rawSettings['widget_height'] : 520;
    if ($rawHeight < 400) {
        $rawHeight = 400;
    } elseif ($rawHeight > 800) {
        $rawHeight = 800;
    }

    $widgetSettings = [
        'enabled' => isset($rawSettings['enabled']) ? (bool)$rawSettings['enabled'] && $isBotActive : $isBotActive,
        'primary_color' => $rawSettings['primary_color'] ?? '#111827',
        'position' => $rawSettings['position'] ?? 'right',
        'launcher_text' => $rawSettings['launcher_text'] ?? '',
        'greeting_message' => $greeting,
        'agent_name' => $rawSettings['agent_name'] ?? ($selectedBot['name'] ?: 'AI Assistant'),
        'avatar_url' => $rawSettings['avatar_url'] ?? '',
        'widget_width' => $rawWidth,
        'widget_height' => $rawHeight
    ];

    // 5. Bot stats (conversations, leads, last activity)
    $stmtStats = $db->prepare('
        SELECT
            (SELECT COUNT(*) FROM conversations WHERE bot_id = :bot_id_1) as total_conversations,
            (SELECT COUNT(*) FROM leads WHERE bot_id = :bot_id_2) as total_leads,
            (SELECT MAX(created_at) FROM conversations WHERE bot_id = :bot_id_3) as last_conversation_at
    ');
    $stmtStats->execute([
        ':bot_id_1' => $botId,
        ':bot_id_2' => $botId,
        ':bot_id_3' => $botId
    ]);
    $stats = $stmtStats->fetch(PDO::FETCH_ASSOC) ?: [
        'total_conversations' => 0,
        'total_leads' => 0,
        'last_conversation_at' => null
    ];

    $stmtDomains = $db->prepare('
        SELECT id, domain, verified, created_at
        FROM bot_domains
        WHERE bot_id = :bot_id
        ORDER BY id ASC
    ');
    $stmtDomains->execute([':bot_id' => $botId]);
    $allowedDomains = $stmtDomains->fetchAll(PDO::FETCH_ASSOC);

    // 6. Build embed snippet
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
    $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $baseUrl = "{$scheme}://{$host}";
    $embedCode = "<!-- Monk IT X AI Chatbot Widget -->\n<script src=\"{$baseUrl}/widget.js\" data-key=\"{$apiKeyRow['public_key']}\"></script>";

    echo json_encode([
        'success' => true,
        'has_bots' => true,
        'organization_id' => $organizationId,
        'available_bots' => array_map(function ($b) {
            return [
                'id' => (int)$b['id'],
                'name' => $b['name'],
                'slug' => $b['slug'],
                'status' => $b['status']
            ];
        }, $availableBots),
        'selected_bot' => [
            'id' => (int)$selectedBot['id'],
            'name' => $selectedBot['name'],
            'slug' => $selectedBot['slug'],
            'status' => $selectedBot['status']
        ],
        'api_key' => [
            'id' => (int)$apiKeyRow['id'],
            'public_key' => $apiKeyRow['public_key'],
            'status' => $apiKeyRow['status'],
            'created_at' => $apiKeyRow['created_at']
        ],
        'widget_settings' => $widgetSettings,
        'allowed_domains' => $allowedDomains,
        'embed_code' => $embedCode,
        'script_url' => "{$baseUrl}/widget.js",
        'stats' => [
            'total_conversations' => (int)$stats['total_conversations'],
            'total_leads' => (int)$stats['total_leads'],
            'last_activity_at' => $stats['last_conversation_at']
        ]
    ]);

} catch (Throwable $e) {
    error_log('Widget details error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load widget details.'
    ]);
}
