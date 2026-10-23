<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $pdo = Database::getConnection();

    /*
     * GET /api/agents/
     * List agents belonging to current organization.
     *
     * GET /api/agents/?id=1
     * Get a single agent with full configuration.
     */
    if ($method === 'GET') {

        SaaSAuth::requirePermission('agents.view');

        $organizationId = SaaSAuth::organizationId();
        $requestedAgentId = (int) ($_GET['id'] ?? 0);

        if ($requestedAgentId > 0) {

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    name,
                    slug,
                    status,
                    system_prompt,
                    welcome_message,
                    COALESCE(model, "qwen3:1.7b") AS model,
                    created_at,
                    updated_at
                 FROM bots
                 WHERE id = ?
                   AND organization_id = ?
                 LIMIT 1'
            );

            $stmt->execute([
                $requestedAgentId,
                $organizationId
            ]);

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
                'agent' => $agent
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT
                id,
                name,
                slug,
                status,
                COALESCE(model, "qwen3:1.7b") AS model,
                created_at,
                updated_at
             FROM bots
             WHERE organization_id = ?
             ORDER BY id ASC'
        );

        $stmt->execute([
            $organizationId
        ]);

        $bots = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $quota = \App\Services\SubscriptionEntitlementService::canCreateAgent($pdo, $organizationId);

        echo json_encode([
            'success' => true,
            'bots' => $bots,
            'quota' => $quota
        ]);

        exit;
    }

    /*
     * POST /api/agents/
     * Create a new agent.
     */
    if ($method === 'POST') {

        SaaSAuth::requirePermission('agents.create');

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (!is_array($input)) {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid JSON request.'
            ]);

            exit;
        }

        $name = trim((string) ($input['name'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $systemPrompt = trim((string) ($input['system_prompt'] ?? ''));
        $welcomeMessage = trim((string) ($input['welcome_message'] ?? ''));
        $status = trim((string) ($input['status'] ?? 'active'));
        $model = trim((string) ($input['model'] ?? 'qwen3:1.7b'));
        if (!in_array($model, ['qwen3:1.7b', 'qwen3:0.6b'], true)) {
            $model = 'qwen3:1.7b';
        }

        if ($name === '') {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Agent name is required.'
            ]);

            exit;
        }

        if ($slug === '') {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Agent slug is required.'
            ]);

            exit;
        }

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Slug may contain only lowercase letters, numbers, and hyphens.'
            ]);

            exit;
        }

        if (!in_array($status, ['active', 'inactive'], true)) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid agent status.'
            ]);

            exit;
        }

        $organizationId = SaaSAuth::organizationId();
        \App\Services\SubscriptionEntitlementService::enforceAgentLimit($pdo, $organizationId);

        $slugCheck = $pdo->prepare(
            'SELECT id
             FROM bots
             WHERE slug = ?
             LIMIT 1'
        );

        $slugCheck->execute([$slug]);

        if ($slugCheck->fetchColumn()) {
            http_response_code(409);

            echo json_encode([
                'success' => false,
                'error' => 'Agent slug already exists.'
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO bots (
                organization_id,
                name,
                slug,
                status,
                system_prompt,
                welcome_message,
                model
             )
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $organizationId,
            $name,
            $slug,
            $status,
            $systemPrompt !== '' ? $systemPrompt : null,
            $welcomeMessage !== '' ? $welcomeMessage : null,
            $model
        ]);

        $agentId = (int) $pdo->lastInsertId();

        $agentStmt = $pdo->prepare(
            'SELECT
                id,
                name,
                slug,
                status,
                system_prompt,
                welcome_message,
                COALESCE(model, "qwen3:1.7b") AS model,
                created_at,
                updated_at
             FROM bots
             WHERE id = ?
               AND organization_id = ?
             LIMIT 1'
        );

        $agentStmt->execute([
            $agentId,
            $organizationId
        ]);

        $agent = $agentStmt->fetch(\PDO::FETCH_ASSOC);

        http_response_code(201);

        echo json_encode([
            'success' => true,
            'message' => 'Agent created successfully.',
            'agent' => $agent
        ]);

        exit;
    }

    /*
     * PUT /api/agents/
     * Update an existing agent.
     */
    if ($method === 'PUT') {

        SaaSAuth::requirePermission('agents.update');

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (!is_array($input)) {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid JSON request.'
            ]);

            exit;
        }

        $agentId = (int) ($input['id'] ?? 0);

        if ($agentId <= 0) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Valid agent ID is required.'
            ]);

            exit;
        }

        $organizationId = SaaSAuth::organizationId();

        /*
         * Verify that this agent belongs to the current organization.
         */
        $agentCheck = $pdo->prepare(
            'SELECT id
             FROM bots
             WHERE id = ?
               AND organization_id = ?
             LIMIT 1'
        );

        $agentCheck->execute([
            $agentId,
            $organizationId
        ]);

        if (!$agentCheck->fetchColumn()) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'error' => 'Agent not found.'
            ]);

            exit;
        }

        $name = trim((string) ($input['name'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $systemPrompt = trim((string) ($input['system_prompt'] ?? ''));
        $welcomeMessage = trim((string) ($input['welcome_message'] ?? ''));
        $status = trim((string) ($input['status'] ?? 'active'));
        $model = trim((string) ($input['model'] ?? ''));
        if ($model !== '' && !in_array($model, ['qwen3:1.7b', 'qwen3:0.6b'], true)) {
            $model = 'qwen3:1.7b';
        }

        if ($name === '') {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Agent name is required.'
            ]);

            exit;
        }

        if ($slug === '') {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Agent slug is required.'
            ]);

            exit;
        }

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Slug may contain only lowercase letters, numbers, and hyphens.'
            ]);

            exit;
        }

        if (!in_array($status, ['active', 'inactive'], true)) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid agent status.'
            ]);

            exit;
        }

        /*
         * Slug must remain globally unique,
         * but the current agent is allowed to keep its own slug.
         */
        $slugCheck = $pdo->prepare(
            'SELECT id
             FROM bots
             WHERE slug = ?
               AND id != ?
             LIMIT 1'
        );

        $slugCheck->execute([
            $slug,
            $agentId
        ]);

        if ($slugCheck->fetchColumn()) {
            http_response_code(409);

            echo json_encode([
                'success' => false,
                'error' => 'Agent slug already exists.'
            ]);

            exit;
        }

        $stmt = $pdo->prepare(
            'UPDATE bots
             SET
                name = ?,
                slug = ?,
                status = ?,
                system_prompt = ?,
                welcome_message = ?,
                model = COALESCE(NULLIF(?, ""), model)
             WHERE id = ?
               AND organization_id = ?'
        );

        $stmt->execute([
            $name,
            $slug,
            $status,
            $systemPrompt !== '' ? $systemPrompt : null,
            $welcomeMessage !== '' ? $welcomeMessage : null,
            $model,
            $agentId,
            $organizationId
        ]);

        $agentStmt = $pdo->prepare(
            'SELECT
                id,
                name,
                slug,
                status,
                system_prompt,
                welcome_message,
                COALESCE(model, "qwen3:1.7b") AS model,
                created_at,
                updated_at
             FROM bots
             WHERE id = ?
               AND organization_id = ?
             LIMIT 1'
        );

        $agentStmt->execute([
            $agentId,
            $organizationId
        ]);

        $agent = $agentStmt->fetch(\PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'message' => 'Agent updated successfully.',
            'agent' => $agent
        ]);

        exit;
    }

    /*
     * DELETE /api/agents/
     * Delete an existing agent.
     */
    if ($method === 'DELETE') {

        SaaSAuth::requirePermission('agents.delete');

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (!is_array($input)) {
            http_response_code(400);

            echo json_encode([
                'success' => false,
                'error' => 'Invalid JSON request.'
            ]);

            exit;
        }

        $agentId = (int) ($input['id'] ?? 0);

        if ($agentId <= 0) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Valid agent ID is required.'
            ]);

            exit;
        }

        $organizationId = SaaSAuth::organizationId();

        /*
         * Verify that the agent belongs to the current organization.
         */
        $agentCheck = $pdo->prepare(
            'SELECT id
             FROM bots
             WHERE id = ?
               AND organization_id = ?
             LIMIT 1'
        );

        $agentCheck->execute([
            $agentId,
            $organizationId
        ]);

        if (!$agentCheck->fetchColumn()) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'error' => 'Agent not found.'
            ]);

            exit;
        }

        /*
         * Remove all Qdrant vectors belonging to this agent.
         */
        require_once __DIR__ . '/../../../app/Services/QdrantService.php';

        $qdrant = new QdrantService();
        $qdrant->deleteByBot($agentId);

        /*
         * Delete the bot.
         *
         * Child records such as documents, conversations,
         * leads, API keys and domains use ON DELETE CASCADE
         * where configured by the database schema.
         */
        $stmt = $pdo->prepare(
            'DELETE FROM bots
             WHERE id = ?
               AND organization_id = ?'
        );

        $stmt->execute([
            $agentId,
            $organizationId
        ]);

        if ($stmt->rowCount() !== 1) {
            http_response_code(500);

            echo json_encode([
                'success' => false,
                'error' => 'Agent could not be deleted.'
            ]);

            exit;
        }

        echo json_encode([
            'success' => true,
            'message' => 'Agent deleted successfully.'
        ]);

        exit;
    }
    http_response_code(405);

    header('Allow: GET, POST, PUT, DELETE');

    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed.'
    ]);

} catch (\PDOException $e) {

    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
        http_response_code(409);

        echo json_encode([
            'success' => false,
            'error' => 'Agent slug already exists.'
        ]);

        exit;
    }

    error_log('Agents API database error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to process agent request.'
    ]);

} catch (\Throwable $e) {

    error_log('Agents API error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Internal server error.'
    ]);
}
