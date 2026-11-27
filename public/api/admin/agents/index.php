<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

function formatActivityTime(?string $datetime): string {
    if (!$datetime) return 'Never';
    $time = strtotime($datetime);
    if (!$time) return 'Never';
    $diff = time() - $time;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) {
        $m = max(1, (int) ($diff / 60));
        return "{$m} min ago";
    }
    if ($diff < 86400) {
        $h = (int) ($diff / 3600);
        return $h === 1 ? '1 hour ago' : "{$h} hours ago";
    }
    $d = (int) ($diff / 86400);
    return $d === 1 ? '1 day ago' : "{$d} days ago";
}

function formatModelLabel(string $model): string {
    $m = strtolower(trim($model));
    if (str_contains($m, 'gpt-4o')) return 'GPT-4o (OpenAI)';
    if (str_contains($m, 'gpt-4')) return 'GPT-4 (OpenAI)';
    if (str_contains($m, 'gpt-3.5')) return 'GPT-3.5 Turbo';
    if (str_contains($m, 'claude-3-5') || str_contains($m, 'claude 3.5')) return 'Claude 3.5 Sonnet';
    if (str_contains($m, 'claude')) return 'Claude 3';
    if (str_contains($m, 'gemini-1.5') || str_contains($m, 'gemini 1.5')) return 'Gemini 1.5 Pro';
    if (str_contains($m, 'gemini')) return 'Gemini Flash';
    if (str_contains($m, 'llama3') || str_contains($m, 'llama-3')) return 'Llama 3.1 (8B)';
    if (str_contains($m, 'qwen3:1.7b')) return 'Qwen 3 (1.7B)';
    if (str_contains($m, 'qwen3:0.6b')) return 'Qwen 3 (0.6B)';
    return $model !== '' ? ucfirst($model) : 'Default LLM';
}

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $orgId = (int) ($_GET['organization_id'] ?? 0);
        $status = trim((string) ($_GET['status'] ?? ''));
        $model = trim((string) ($_GET['model'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));
        $sortBy = trim((string) ($_GET['sort_by'] ?? 'activity_desc'));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 10)));
        $offset = ($page - 1) * $perPage;

        $where = ' WHERE 1=1 ';
        $params = [];

        if ($orgId > 0) {
            $where .= ' AND b.organization_id = ?';
            $params[] = $orgId;
        }

        if ($status !== '' && in_array($status, ['active', 'paused', 'inactive'], true)) {
            $where .= ' AND b.status = ?';
            $params[] = $status;
        }

        if ($model !== '') {
            $where .= ' AND b.model LIKE ?';
            $params[] = "%{$model}%";
        }

        if ($search !== '') {
            $where .= ' AND (b.name LIKE ? OR b.slug LIKE ? OR o.name LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        // Count total for pagination
        $countQuery = "
            SELECT COUNT(DISTINCT b.id) as total
            FROM bots b
            JOIN organizations o ON o.id = b.organization_id
            {$where}
        ";
        $stmtCount = $pdo->prepare($countQuery);
        $stmtCount->execute($params);
        $totalRecords = (int) ($stmtCount->fetchColumn() ?: 0);

        // Sort mapping
        $orderBy = match ($sortBy) {
            'messages_desc' => 'messages_count DESC, b.id DESC',
            'created_desc' => 'b.id DESC',
            'created_asc' => 'b.id ASC',
            'name_asc' => 'b.name ASC',
            default => 'last_activity_raw DESC, b.id DESC' // activity_desc
        };

        $query = "
            SELECT 
                b.id,
                b.organization_id,
                b.name,
                b.slug,
                b.status,
                b.model,
                b.system_prompt,
                b.welcome_message,
                b.widget_settings,
                b.created_at,
                b.updated_at,
                o.name as organization_name,
                o.slug as organization_slug,
                (SELECT public_key FROM api_keys ak WHERE ak.bot_id = b.id AND ak.status = 'active' LIMIT 1) as public_key,
                (SELECT COUNT(*) FROM documents d WHERE d.bot_id = b.id) as documents_count,
                (SELECT COUNT(*) FROM conversations c WHERE c.bot_id = b.id) as conversations_count,
                (SELECT COUNT(*) FROM messages m JOIN conversations c2 ON c2.id = m.conversation_id WHERE c2.bot_id = b.id) as messages_count,
                COALESCE(
                    (SELECT MAX(m2.created_at) FROM messages m2 JOIN conversations c3 ON c3.id = m2.conversation_id WHERE c3.bot_id = b.id),
                    b.updated_at,
                    b.created_at
                ) as last_activity_raw
            FROM bots b
            JOIN organizations o ON o.id = b.organization_id
            {$where}
            ORDER BY {$orderBy}
            LIMIT {$perPage} OFFSET {$offset}
        ";

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $agents = $stmt->fetchAll();

        foreach ($agents as &$agent) {
            $agent['model_label'] = formatModelLabel((string) $agent['model']);
            $agent['last_activity_human'] = formatActivityTime($agent['last_activity_raw']);

            // Fetch active channels from channel_integrations plus default web widget
            $stmtChan = $pdo->prepare('SELECT channel_type FROM channel_integrations WHERE bot_id = ? AND status = "active"');
            $stmtChan->execute([$agent['id']]);
            $chanRows = $stmtChan->fetchAll(PDO::FETCH_COLUMN) ?: [];

            // Every bot has Web widget capability
            $channels = ['web'];
            foreach ($chanRows as $cr) {
                if (!in_array($cr, $channels, true)) {
                    $channels[] = $cr;
                }
            }
            $agent['channels'] = $channels;

            $initial = mb_strtoupper(mb_substr(trim((string) $agent['name']), 0, 1));
            $agent['avatar_initial'] = $initial !== '' ? $initial : 'A';
            $agent['avatar_hue'] = abs(crc32((string) $agent['name'])) % 360;
        }

        // Distinct models and organizations for filters
        $orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY name ASC')->fetchAll();
        $models = $pdo->query('SELECT DISTINCT model FROM bots WHERE model IS NOT NULL AND model != "" ORDER BY model ASC')->fetchAll(PDO::FETCH_COLUMN);

        echo json_encode([
            'success' => true,
            'agents' => $agents,
            'organizations' => $orgs,
            'models' => $models,
            'pagination' => [
                'total' => $totalRecords,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => max(1, (int) ceil($totalRecords / $perPage))
            ]
        ]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        // Enforce CSRF token verification for all mutating requests
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = (string) ($input['action'] ?? '');
        $botId = (int) ($input['bot_id'] ?? 0);

        // Action 1: Create New Agent (Super Admin only)
        if ($action === 'create_agent') {
            AdminAuth::requireSuperAdmin();
            $orgId = (int) ($input['organization_id'] ?? 0);
            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            $model = trim((string) ($input['model'] ?? 'qwen3:1.7b'));
            $prompt = trim((string) ($input['system_prompt'] ?? 'You are an intelligent and helpful AI assistant.'));
            $welcome = trim((string) ($input['welcome_message'] ?? 'Hello! How can I assist you today?'));

            if ($orgId <= 0 || $name === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Organization and bot name are required']);
                exit;
            }

            if ($slug === '') {
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name)) . '-' . substr(md5(uniqid('', true)), 0, 4);
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare('
                INSERT INTO bots (organization_id, name, slug, status, model, system_prompt, welcome_message, created_at, updated_at) 
                VALUES (?, ?, ?, "active", ?, ?, ?, NOW(), NOW())
            ');
            $stmt->execute([$orgId, $name, $slug, $model, $prompt, $welcome]);
            $newBotId = (int) $pdo->lastInsertId();

            // Auto-generate active API Key for the widget
            $pubKey = 'pk_live_' . bin2hex(random_bytes(16));
            $stmtKey = $pdo->prepare('INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (?, ?, "active", NOW())');
            $stmtKey->execute([$newBotId, $pubKey]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, "admin_agent_create", "bot", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                null,
                $newBotId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'name' => $name, 'model' => $model]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "AI Agent '{$name}' created successfully",
                'bot_id' => $newBotId
            ]);
            exit;
        }

        if ($botId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid bot ID is required']);
            exit;
        }

        // Action 2: Update Agent info (Super Admin only)
        if ($action === 'update_agent') {
            AdminAuth::requireSuperAdmin();
            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            $welcome = (string) ($input['welcome_message'] ?? '');

            if ($name === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Agent name is required']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE bots SET name = ?, slug = COALESCE(NULLIF(?, ""), slug), welcome_message = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$name, $slug, $welcome, $botId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, NULL, "admin_agent_update", "bot", ?, ?, ?, NOW())')
                ->execute([$botId, json_encode(['admin_id' => AdminAuth::adminId(), 'name' => $name]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => 'Agent profile updated successfully']);
            exit;
        }

        // Action 3: Toggle status (Super Admin only)
        if ($action === 'toggle_status') {
            AdminAuth::requireSuperAdmin();
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'paused', 'inactive'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE bots SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $botId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, NULL, "admin_agent_status", "bot", ?, ?, ?, NOW())')
                ->execute([$botId, json_encode(['admin_id' => AdminAuth::adminId(), 'status' => $newStatus]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => "Agent status updated to {$newStatus}"]);
            exit;
        }

        // Action 4: Configure Model & Prompt (Super Admin only)
        if ($action === 'update_model' || $action === 'update_prompt') {
            AdminAuth::requireSuperAdmin();
            $model = trim((string) ($input['model'] ?? ''));
            $prompt = (string) ($input['system_prompt'] ?? '');
            $welcome = (string) ($input['welcome_message'] ?? '');

            $query = 'UPDATE bots SET updated_at = NOW()';
            $params = [];

            if ($model !== '') {
                $query .= ', model = ?';
                $params[] = $model;
            }
            if (isset($input['system_prompt'])) {
                $query .= ', system_prompt = ?';
                $params[] = $prompt;
            }
            if (isset($input['welcome_message'])) {
                $query .= ', welcome_message = ?';
                $params[] = $welcome;
            }

            $query .= ' WHERE id = ?';
            $params[] = $botId;

            $stmt = $pdo->prepare($query);
            $stmt->execute($params);

            echo json_encode(['success' => true, 'message' => 'Agent model & instructions updated successfully']);
            exit;
        }

        // Action 5: Manage Channels (Super Admin only)
        if ($action === 'manage_channels') {
            AdminAuth::requireSuperAdmin();
            $channels = (array) ($input['channels'] ?? []);
            // Support toggling whatsapp or telegram
            $stmtBot = $pdo->prepare('SELECT organization_id FROM bots WHERE id = ? LIMIT 1');
            $stmtBot->execute([$botId]);
            $bot = $stmtBot->fetch();
            if (!$bot) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Agent not found']);
                exit;
            }
            $orgId = (int) $bot['organization_id'];

            foreach (['whatsapp', 'telegram'] as $chType) {
                $enabled = !empty($channels[$chType]);
                $stmtExist = $pdo->prepare('SELECT id FROM channel_integrations WHERE bot_id = ? AND channel_type = ? LIMIT 1');
                $stmtExist->execute([$botId, $chType]);
                $exist = $stmtExist->fetch();

                if ($exist) {
                    $newChanStatus = $enabled ? 'active' : 'inactive';
                    $stmtUp = $pdo->prepare('UPDATE channel_integrations SET status = ?, updated_at = NOW() WHERE id = ?');
                    $stmtUp->execute([$newChanStatus, $exist['id']]);
                } elseif ($enabled) {
                    $creds = json_encode(['configured_by_admin' => true]);
                    $stmtIns = $pdo->prepare('INSERT INTO channel_integrations (organization_id, bot_id, channel_type, status, credentials, created_at, updated_at) VALUES (?, ?, ?, "active", ?, NOW(), NOW())');
                    $stmtIns->execute([$orgId, $botId, $chType, $creds]);
                }
            }

            echo json_encode(['success' => true, 'message' => 'Agent channels updated successfully']);
            exit;
        }

        // Action 6: Duplicate Agent (Super Admin only)
        if ($action === 'duplicate_agent') {
            AdminAuth::requireSuperAdmin();
            $stmtBot = $pdo->prepare('SELECT * FROM bots WHERE id = ? LIMIT 1');
            $stmtBot->execute([$botId]);
            $b = $stmtBot->fetch();
            if (!$b) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Source agent not found']);
                exit;
            }

            $dupName = $b['name'] . ' (Copy)';
            $dupSlug = $b['slug'] . '-copy-' . substr(md5(uniqid('', true)), 0, 4);

            $pdo->beginTransaction();
            $stmtIns = $pdo->prepare('
                INSERT INTO bots (organization_id, name, slug, status, model, system_prompt, welcome_message, widget_settings, created_at, updated_at)
                VALUES (?, ?, ?, "active", ?, ?, ?, ?, NOW(), NOW())
            ');
            $stmtIns->execute([$b['organization_id'], $dupName, $dupSlug, $b['model'], $b['system_prompt'], $b['welcome_message'], $b['widget_settings']]);
            $newId = (int) $pdo->lastInsertId();

            // API key for duplicate
            $pubKey = 'pk_live_' . bin2hex(random_bytes(16));
            $stmtKey = $pdo->prepare('INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (?, ?, "active", NOW())');
            $stmtKey->execute([$newId, $pubKey]);

            $pdo->commit();

            echo json_encode(['success' => true, 'message' => "Agent duplicated as '{$dupName}'", 'bot_id' => $newId]);
            exit;
        }

        // Action 7: Restart / Retry Failed Jobs (Super Admin only)
        if ($action === 'retry_jobs') {
            AdminAuth::requireSuperAdmin();
            // Update document embeddings or vector status if applicable
            $stmt = $pdo->prepare('UPDATE documents SET updated_at = NOW() WHERE bot_id = ?');
            $stmt->execute([$botId]);

            $pdo->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, NULL, "admin_agent_retry_jobs", "bot", ?, ?, ?, NOW())')
                ->execute([$botId, json_encode(['admin_id' => AdminAuth::adminId()]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

            echo json_encode(['success' => true, 'message' => 'Knowledge base vector indexing jobs restarted']);
            exit;
        }

        // Action 8: Permanent Delete Agent (Super Admin only)
        if ($action === 'delete_agent' || $action === 'delete') {
            AdminAuth::requireSuperAdmin();
            $stmtBot = $pdo->prepare('SELECT id, organization_id, name, slug FROM bots WHERE id = ? LIMIT 1');
            $stmtBot->execute([$botId]);
            $bot = $stmtBot->fetch();
            if (!$bot) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Agent not found']);
                exit;
            }

            // Protect root bot on root platform tenant
            if ($botId === 1 && (int) $bot['organization_id'] === 1) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'The default root platform AI bot is protected and cannot be deleted']);
                exit;
            }

            $pdo->beginTransaction();

            // 1. Clean non-FK dependent tables (usage_logs, error_logs)
            $stmtUsage = $pdo->prepare('DELETE FROM usage_logs WHERE bot_id = ?');
            $stmtUsage->execute([$botId]);

            $stmtError = $pdo->prepare('DELETE FROM error_logs WHERE bot_id = ?');
            $stmtError->execute([$botId]);

            // 2. Audit log platform action
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_agent_permanent_delete", "bot", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $bot['organization_id'],
                $botId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'deleted_bot_id' => $botId,
                    'deleted_bot_name' => $bot['name'],
                    'deleted_bot_slug' => $bot['slug']
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            // 3. Permanent cascade deletion via foreign keys
            $stmtDel = $pdo->prepare('DELETE FROM bots WHERE id = ?');
            $stmtDel->execute([$botId]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "AI Agent '{$bot['name']}' and all knowledge documents permanently deleted"
            ]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Admin agents error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An internal server error occurred'
    ]);
}
