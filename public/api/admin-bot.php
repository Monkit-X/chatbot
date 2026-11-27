<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $db = Database::getConnection();

    $method = $_SERVER['REQUEST_METHOD'];

    /*
     * GET — List bots
     */
    if ($method === 'GET') {

        $stmt = $db->query("
            SELECT
                id,
                name,
                slug,
                status,
                system_prompt,
                welcome_message,
                created_at,
                updated_at
            FROM bots
            ORDER BY id ASC
        ");

        echo json_encode([
            'success' => true,
            'bots' => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);

        exit;
    }

    /*
     * POST — Create or update bot (Super Admin only)
     */
    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();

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

        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $id = isset($input['id']) ? (int) $input['id'] : 0;
        $name = trim((string) ($input['name'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $status = ($input['status'] ?? 'active') === 'inactive'
            ? 'inactive'
            : 'active';

        $systemPrompt = trim(
            (string) ($input['system_prompt'] ?? '')
        );

        $welcomeMessage = trim(
            (string) ($input['welcome_message'] ?? '')
        );

        if ($name === '' || $slug === '') {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Bot name and slug are required.'
            ]);

            exit;
        }

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Slug may contain only lowercase letters, numbers and hyphens.'
            ]);

            exit;
        }

        /*
         * Check duplicate slug.
         */
        $stmt = $db->prepare("
            SELECT id
            FROM bots
            WHERE slug = ?
            AND id != ?
            LIMIT 1
        ");

        $stmt->execute([$slug, $id]);

        if ($stmt->fetch()) {
            http_response_code(409);

            echo json_encode([
                'success' => false,
                'error' => 'This slug is already in use.'
            ]);

            exit;
        }

        /*
         * Update existing bot.
         */
        if ($id > 0) {

            $stmt = $db->prepare("
                UPDATE bots
                SET
                    name = ?,
                    slug = ?,
                    status = ?,
                    system_prompt = ?,
                    welcome_message = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $name,
                $slug,
                $status,
                $systemPrompt !== '' ? $systemPrompt : null,
                $welcomeMessage !== '' ? $welcomeMessage : null,
                $id
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'Bot updated successfully.',
                'id' => $id
            ]);

            exit;
        }

        /*
         * Create new bot.
         */
        $stmt = $db->prepare("
            INSERT INTO bots (
                name,
                slug,
                status,
                system_prompt,
                welcome_message
            )
            VALUES (?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $name,
            $slug,
            $status,
            $systemPrompt !== '' ? $systemPrompt : null,
            $welcomeMessage !== '' ? $welcomeMessage : null
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Bot created successfully.',
            'id' => (int) $db->lastInsertId()
        ]);

        exit;
    }

    /*
     * DELETE — Delete bot
     */
    if ($method === 'DELETE') {
        AdminAuth::requireSuperAdmin();

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );
        if (!is_array($input)) {
            $input = [];
        }

        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $id = isset($input['id']) ? (int) $input['id'] : 0;

        if ($id <= 0) {
            http_response_code(422);

            echo json_encode([
                'success' => false,
                'error' => 'Valid bot ID is required.'
            ]);

            exit;
        }

        $stmt = $db->prepare("
            SELECT id
            FROM bots
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->execute([$id]);

        if (!$stmt->fetch()) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'error' => 'Bot not found.'
            ]);

            exit;
        }

        $stmt = $db->prepare("
            DELETE FROM bots
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        $db->prepare('INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (NULL, NULL, "admin_legacy_bot_delete", "bot", ?, ?, ?, NOW())')
            ->execute([$id, json_encode(['admin_id' => AdminAuth::adminId()]), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);

        echo json_encode([
            'success' => true,
            'message' => 'Bot deleted successfully.'
        ]);

        exit;
    }

    http_response_code(405);

    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed.'
    ]);

} catch (PDOException $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Database operation failed.'
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Server error.'
    ]);
}