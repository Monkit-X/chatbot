<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // Parse URL path for RESTful parameters (e.g. /api/agents/123 or /api/agents/123/duplicate)
    $reqUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $trimmedPath = trim($reqUri, '/');
    $pathSegments = explode('/', $trimmedPath);

    $pathId = null;
    $isDuplicateAction = false;

    // Matches /api/agents/{id} or /api/agents/{id}/duplicate
    if (isset($pathSegments[2]) && is_numeric($pathSegments[2])) {
        $pathId = (int) $pathSegments[2];
        if (isset($pathSegments[3]) && $pathSegments[3] === 'duplicate') {
            $isDuplicateAction = true;
        }
    }

    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        $input = [];
    }

    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    }

    /*
     * -------------------------------------------------------------
     * GET /api/agents/ or GET /api/agents/{id}
     * -------------------------------------------------------------
     */
    if ($method === 'GET') {
        SaaSAuth::requirePermission('agents.view');

        $requestedAgentId = $pathId ?: (int) ($_GET['id'] ?? 0);

        // Fetch single agent
        if ($requestedAgentId > 0) {
            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    organization_id,
                    user_id,
                    name,
                    description,
                    avatar_url,
                    icon,
                    icon_color,
                    type,
                    source_count,
                    slug,
                    status,
                    processing_progress,
                    indexed_count,
                    indexed_unit,
                    total_conversations,
                    resolution_rate,
                    avg_response_time,
                    system_prompt,
                    welcome_message,
                    COALESCE(model, "qwen3:1.7b") AS model,
                    COALESCE(kb_only_mode, 1) AS kb_only_mode,
                    created_at,
                    updated_at
                 FROM bots
                 WHERE id = ?
                   AND organization_id = ?
                 LIMIT 1'
            );

            $stmt->execute([$requestedAgentId, $organizationId]);
            $agent = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$agent) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'error' => 'Agent not found.'
                ]);
                exit;
            }

            echo json_encode([
                'success' => true,
                'agent' => $agent,
                'bot' => $agent
            ]);
            exit;
        }

        // Reconcile excess active agents if plan was downgraded
        SubscriptionEntitlementService::reconcileActiveAgents($pdo, $organizationId);

        // List agents with filters
        $statusFilter = strtolower(trim((string) ($_GET['status'] ?? 'all')));
        $search = trim((string) ($_GET['search'] ?? ''));
        $whereClauses = ['organization_id = ?'];
        $params = [$organizationId];

        if ($statusFilter === 'active') {
            $whereClauses[] = 'status IN ("active", "processing")';
        } elseif ($statusFilter === 'paused') {
            $whereClauses[] = 'status IN ("paused", "inactive")';
        }

        if ($search !== '') {
            $whereClauses[] = '(name LIKE ? OR description LIKE ? OR type LIKE ?)';
            $likeSearch = '%' . $search . '%';
            $params[] = $likeSearch;
            $params[] = $likeSearch;
            $params[] = $likeSearch;
        }

        $sql = 'SELECT
                    id,
                    organization_id,
                    user_id,
                    name,
                    description,
                    avatar_url,
                    icon,
                    icon_color,
                    type,
                    source_count,
                    slug,
                    status,
                    processing_progress,
                    indexed_count,
                    indexed_unit,
                    total_conversations,
                    resolution_rate,
                    avg_response_time,
                    system_prompt,
                    welcome_message,
                    COALESCE(model, "qwen3:1.7b") AS model,
                    COALESCE(kb_only_mode, 1) AS kb_only_mode,
                    created_at,
                    updated_at
                FROM bots
                WHERE ' . implode(' AND ', $whereClauses) . '
                ORDER BY updated_at DESC, id DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $agents = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Calculate accurate tab counts for the entire workspace (unaffected by search)
        $countsStmt = $pdo->prepare('
            SELECT
                COUNT(*) AS total_all,
                SUM(CASE WHEN status IN ("active", "processing") THEN 1 ELSE 0 END) AS total_active,
                SUM(CASE WHEN status IN ("paused", "inactive") THEN 1 ELSE 0 END) AS total_paused
            FROM bots
            WHERE organization_id = ?
        ');
        $countsStmt->execute([$organizationId]);
        $countsRow = $countsStmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        $counts = [
            'all' => (int) ($countsRow['total_all'] ?? 0),
            'active' => (int) ($countsRow['total_active'] ?? 0),
            'paused' => (int) ($countsRow['total_paused'] ?? 0)
        ];

        $quota = SubscriptionEntitlementService::canCreateAgent($pdo, $organizationId);

        echo json_encode([
            'success' => true,
            'agents' => $agents,
            'bots' => $agents, // backwards compatibility
            'counts' => $counts,
            'quota' => $quota
        ]);
        exit;
    }

    /*
     * -------------------------------------------------------------
     * POST /api/agents/ or POST /api/agents/{id}/duplicate
     * -------------------------------------------------------------
     */
    if ($method === 'POST') {
        // Handle Duplicate Agent Action
        if ($isDuplicateAction || (isset($input['action']) && $input['action'] === 'duplicate')) {
            SaaSAuth::requirePermission('agents.create');

            $sourceAgentId = $pathId ?: (int) ($input['id'] ?? $input['source_id'] ?? 0);
            if ($sourceAgentId <= 0) {
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'error' => 'Source agent ID is required for duplication.'
                ]);
                exit;
            }

            // Verify source agent exists and belongs to organization
            $srcStmt = $pdo->prepare('SELECT * FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
            $srcStmt->execute([$sourceAgentId, $organizationId]);
            $source = $srcStmt->fetch(\PDO::FETCH_ASSOC);

            if (!$source) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'error' => 'Source agent not found.'
                ]);
                exit;
            }

            // Enforce quota limits
            SubscriptionEntitlementService::enforceAgentLimit($pdo, $organizationId);

            $newName = $source['name'] . ' (Copy)';
            $cleanBaseSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower($source['slug']));
            $newSlug = substr($cleanBaseSlug, 0, 35) . '-copy-' . bin2hex(random_bytes(3));

            $dupStmt = $pdo->prepare('INSERT INTO bots (
                organization_id, user_id, name, description, avatar_url, icon, icon_color,
                type, source_count, slug, status, processing_progress, indexed_count, indexed_unit,
                total_conversations, resolution_rate, avg_response_time, system_prompt,
                welcome_message, model, kb_only_mode, widget_settings
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?,
                0, ?, ?, ?,
                ?, ?, ?, ?
            )');

            $dupStmt->execute([
                $organizationId,
                SaaSAuth::userId() ?: null,
                $newName,
                $source['description'],
                $source['avatar_url'],
                $source['icon'] ?: 'bot',
                $source['icon_color'] ?: 'indigo',
                $source['type'] ?: 'Website Chat',
                (int) ($source['source_count'] ?: 1),
                $newSlug,
                'active',
                100,
                (int) ($source['indexed_count'] ?? 0),
                $source['indexed_unit'] ?: 'chunks',
                (int) ($source['resolution_rate'] ?: 85),
                (int) ($source['avg_response_time'] ?: 12),
                $source['system_prompt'],
                $source['welcome_message'],
                $source['model'] ?: 'qwen3:1.7b',
                isset($source['kb_only_mode']) ? (int) $source['kb_only_mode'] : 1,
                $source['widget_settings']
            ]);

            $newId = (int) $pdo->lastInsertId();

            $fetchStmt = $pdo->prepare('SELECT * FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
            $fetchStmt->execute([$newId, $organizationId]);
            $newAgent = $fetchStmt->fetch(\PDO::FETCH_ASSOC);

            http_response_code(201);
            echo json_encode([
                'success' => true,
                'message' => 'Agent duplicated successfully.',
                'agent' => $newAgent
            ]);
            exit;
        }

        // Standard Create Agent
        SaaSAuth::requirePermission('agents.create');

        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $type = trim((string) ($input['type'] ?? 'Website Chat'));
        $icon = trim((string) ($input['icon'] ?? 'bot'));
        $iconColor = trim((string) ($input['icon_color'] ?? 'indigo'));
        $sourceCount = max(1, (int) ($input['source_count'] ?? 1));
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $model = trim((string) ($input['model'] ?? 'qwen3:1.7b'));
        $systemPrompt = trim((string) ($input['system_prompt'] ?? ''));
        $welcomeMessage = trim((string) ($input['welcome_message'] ?? ''));
        $kbOnlyMode = array_key_exists('kb_only_mode', $input)
            ? (filter_var($input['kb_only_mode'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (int) ((int) $input['kb_only_mode'] !== 0))
            : (\App\Services\SystemSettingsService::getBoolean('kb_only_mode', true) ? 1 : 0);
        $kbOnlyMode = $kbOnlyMode ? 1 : 0;
        $indexedCount = max(0, (int) ($input['indexed_count'] ?? 0));
        $indexedUnit = trim((string) ($input['indexed_unit'] ?? 'chunks'));

        if ($name === '') {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'Agent name is required.'
            ]);
            exit;
        }

        // Slug generation
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));
            $slug = trim($slug, '-');
            if ($slug === '') {
                $slug = 'agent';
            }
            $slug .= '-' . bin2hex(random_bytes(3));
        }

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'Slug may contain only lowercase letters, numbers, and hyphens.'
            ]);
            exit;
        }

        if (!in_array($status, ['active', 'paused', 'inactive', 'processing'], true)) {
            $status = 'active';
        }

        // Enforce subscription quota limit
        SubscriptionEntitlementService::enforceAgentLimit($pdo, $organizationId);

        // Check unique slug
        $slugCheck = $pdo->prepare('SELECT id FROM bots WHERE slug = ? LIMIT 1');
        $slugCheck->execute([$slug]);
        if ($slugCheck->fetchColumn()) {
            $slug .= '-' . bin2hex(random_bytes(2));
        }

        $stmt = $pdo->prepare('INSERT INTO bots (
            organization_id, user_id, name, description, avatar_url, icon, icon_color,
            type, source_count, slug, status, processing_progress, indexed_count, indexed_unit,
            total_conversations, resolution_rate, avg_response_time, system_prompt,
            welcome_message, model, kb_only_mode
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?,
            0, 85, 12, ?,
            ?, ?, ?
        )');

        $stmt->execute([
            $organizationId,
            SaaSAuth::userId() ?: null,
            $name,
            $description !== '' ? $description : null,
            trim((string) ($input['avatar_url'] ?? '')) ?: null,
            $icon,
            $iconColor,
            $type !== '' ? $type : 'Website Chat',
            $sourceCount,
            $slug,
            $status,
            $status === 'processing' ? 60 : 100,
            $indexedCount,
            $indexedUnit,
            $systemPrompt !== '' ? $systemPrompt : null,
            $welcomeMessage !== '' ? $welcomeMessage : null,
            $model,
            $kbOnlyMode
        ]);

        $agentId = (int) $pdo->lastInsertId();

        $fetchStmt = $pdo->prepare('SELECT * FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
        $fetchStmt->execute([$agentId, $organizationId]);
        $agent = $fetchStmt->fetch(\PDO::FETCH_ASSOC);

        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => 'Agent created successfully.',
            'agent' => $agent
        ]);
        exit;
    }

    /*
     * -------------------------------------------------------------
     * PATCH / PUT: Update Agent or Toggle Status (Pause / Resume)
     * -------------------------------------------------------------
     */
    if ($method === 'PATCH' || $method === 'PUT') {
        SaaSAuth::requirePermission('agents.update');

        $agentId = $pathId ?: (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        if ($agentId <= 0) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'Valid agent ID is required.'
            ]);
            exit;
        }

        // Verify agent belongs to organization
        $checkStmt = $pdo->prepare('SELECT * FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
        $checkStmt->execute([$agentId, $organizationId]);
        $existing = $checkStmt->fetch(\PDO::FETCH_ASSOC);

        if (!$existing) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'Agent not found.'
            ]);
            exit;
        }

        // Build dynamic UPDATE statement for partial (PATCH) or full (PUT) update
        $fields = [];
        $values = [];

        // Status update (Pause / Resume toggle)
        if (isset($input['status'])) {
            $newStatus = strtolower(trim((string) $input['status']));
            if (in_array($newStatus, ['active', 'paused', 'inactive', 'processing'], true)) {
                if ($newStatus === 'active' && $existing['status'] !== 'active') {
                    $activationCheck = SubscriptionEntitlementService::canActivateAgent($pdo, $organizationId, $agentId);
                    if (!$activationCheck['allowed']) {
                        http_response_code(403);
                        echo json_encode([
                            'success' => false,
                            'error' => $activationCheck['reason'] ?? 'Your subscription plan does not allow activating more agents.',
                            'code' => $activationCheck['code'] ?? 'ACTIVE_AGENT_LIMIT_REACHED',
                            'active_agents' => $activationCheck['active_count'] ?? 0,
                            'max_agents' => $activationCheck['limit'] ?? 1,
                            'upgrade_required' => true
                        ]);
                        exit;
                    }
                }
                $fields[] = 'status = ?';
                $values[] = $newStatus;
            }
        }

        // Name
        if (isset($input['name'])) {
            $name = trim((string) $input['name']);
            if ($name !== '') {
                $fields[] = 'name = ?';
                $values[] = $name;
            }
        }

        // Description
        if (array_key_exists('description', $input)) {
            $fields[] = 'description = ?';
            $values[] = trim((string) $input['description']) ?: null;
        }

        // Avatar & Icon
        if (array_key_exists('avatar_url', $input)) {
            $fields[] = 'avatar_url = ?';
            $values[] = trim((string) $input['avatar_url']) ?: null;
        }
        if (isset($input['icon'])) {
            $fields[] = 'icon = ?';
            $values[] = trim((string) $input['icon']);
        }
        if (isset($input['icon_color'])) {
            $fields[] = 'icon_color = ?';
            $values[] = trim((string) $input['icon_color']);
        }

        // Type & Source Count
        if (isset($input['type'])) {
            $fields[] = 'type = ?';
            $values[] = trim((string) $input['type']);
        }
        if (isset($input['source_count'])) {
            $fields[] = 'source_count = ?';
            $values[] = max(1, (int) $input['source_count']);
        }

        // Processing Progress
        if (isset($input['processing_progress'])) {
            $progress = max(0, min(100, (int) $input['processing_progress']));
            $fields[] = 'processing_progress = ?';
            $values[] = $progress;
            if ($progress >= 100 && $existing['status'] === 'processing') {
                $fields[] = 'status = ?';
                $values[] = 'active';
            }
        }

        // Indexed stats
        if (isset($input['indexed_count'])) {
            $fields[] = 'indexed_count = ?';
            $values[] = max(0, (int) $input['indexed_count']);
        }
        if (isset($input['indexed_unit'])) {
            $fields[] = 'indexed_unit = ?';
            $values[] = trim((string) $input['indexed_unit']);
        }

        // Prompts & Model
        if (array_key_exists('system_prompt', $input)) {
            $fields[] = 'system_prompt = ?';
            $values[] = trim((string) $input['system_prompt']) ?: null;
        }
        if (array_key_exists('welcome_message', $input)) {
            $fields[] = 'welcome_message = ?';
            $values[] = trim((string) $input['welcome_message']) ?: null;
        }
        if (isset($input['model'])) {
            $model = trim((string) $input['model']);
            if (in_array($model, ['qwen3:1.7b', 'qwen3:0.6b'], true)) {
                $fields[] = 'model = ?';
                $values[] = $model;
            }
        }
        if (array_key_exists('kb_only_mode', $input)) {
            $kbFlag = filter_var($input['kb_only_mode'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $fields[] = 'kb_only_mode = ?';
            $values[] = ($kbFlag === null ? ((int) $input['kb_only_mode'] !== 0) : $kbFlag) ? 1 : 0;
        }

        // Slug
        if (isset($input['slug'])) {
            $slug = trim((string) $input['slug']);
            if ($slug !== '' && $slug !== $existing['slug']) {
                $slugCheck = $pdo->prepare('SELECT id FROM bots WHERE slug = ? AND id != ? LIMIT 1');
                $slugCheck->execute([$slug, $agentId]);
                if ($slugCheck->fetchColumn()) {
                    http_response_code(409);
                    echo json_encode([
                        'success' => false,
                        'error' => 'Agent slug already exists.'
                    ]);
                    exit;
                }
                $fields[] = 'slug = ?';
                $values[] = $slug;
            }
        }

        if (empty($fields)) {
            echo json_encode([
                'success' => true,
                'message' => 'No changes requested.',
                'agent' => $existing
            ]);
            exit;
        }

        $values[] = $agentId;
        $values[] = $organizationId;

        $updateSql = 'UPDATE bots SET ' . implode(', ', $fields) . ', updated_at = NOW() WHERE id = ? AND organization_id = ?';
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($values);

        $fetchStmt = $pdo->prepare('SELECT * FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
        $fetchStmt->execute([$agentId, $organizationId]);
        $updatedAgent = $fetchStmt->fetch(\PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'message' => 'Agent updated successfully.',
            'agent' => $updatedAgent
        ]);
        exit;
    }

    /*
     * -------------------------------------------------------------
     * DELETE /api/agents/ or DELETE /api/agents/{id}
     * -------------------------------------------------------------
     */
    if ($method === 'DELETE') {
        SaaSAuth::requirePermission('agents.delete');

        $agentId = $pathId ?: (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        if ($agentId <= 0) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'Valid agent ID is required.'
            ]);
            exit;
        }

        // Verify agent belongs to organization
        $checkStmt = $pdo->prepare('SELECT id FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
        $checkStmt->execute([$agentId, $organizationId]);
        if (!$checkStmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'Agent not found.'
            ]);
            exit;
        }

        // Cleanup Qdrant vectors if available
        try {
            if (file_exists(__DIR__ . '/../../../app/Services/QdrantService.php')) {
                require_once __DIR__ . '/../../../app/Services/QdrantService.php';
                $qdrant = new \QdrantService();
                $qdrant->deleteByBot($agentId);
            }
        } catch (\Throwable $e) {
            error_log('Qdrant vector cleanup non-fatal warning: ' . $e->getMessage());
        }

        // Delete the agent
        $delStmt = $pdo->prepare('DELETE FROM bots WHERE id = ? AND organization_id = ?');
        $delStmt->execute([$agentId, $organizationId]);

        echo json_encode([
            'success' => true,
            'message' => 'Agent deleted successfully.'
        ]);
        exit;
    }

    http_response_code(405);
    header('Allow: GET, POST, PUT, PATCH, DELETE');
    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed.'
    ]);

} catch (\PDOException $e) {
    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'Agent slug or identifier already exists.'
        ]);
        exit;
    }

    error_log('Agents API database error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Database error: ' . $e->getMessage()
    ]);
} catch (\Throwable $e) {
    error_log('Agents API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Server error: ' . $e->getMessage()
    ]);
}
