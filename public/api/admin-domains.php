<?php

require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Database/Database.php';

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {

    $pdo = Database::getConnection();

    $method = $_SERVER['REQUEST_METHOD'];

    /*
     * GET
     * /api/admin-domains.php?bot_id=3
     */
    if ($method === 'GET') {

        $botId = (int) ($_GET['bot_id'] ?? 0);

        if ($botId <= 0) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid bot ID.'
            ]);
            exit;
        }

        $stmt = $pdo->prepare(
            'SELECT id, bot_id, domain, verified, created_at
             FROM bot_domains
             WHERE bot_id = ?
             ORDER BY id ASC'
        );

        $stmt->execute([$botId]);

        echo json_encode([
            'success' => true,
            'domains' => $stmt->fetchAll()
        ]);

        exit;
    }

    /*
     * POST (Super Admin only)
     * {
     *   "bot_id": 3,
     *   "domain": "example.com"
     * }
     */
    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();

        $input = json_decode(
            file_get_contents('php://input'),
            true
        );

        if (!is_array($input)) {
            $input = [];
        }

        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $botId = (int) ($input['bot_id'] ?? 0);
        $domain = trim(
            strtolower($input['domain'] ?? '')
        );

        if ($botId <= 0 || $domain === '') {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Bot ID and domain are required.'
            ]);
            exit;
        }

        /*
         * Normalize domain.
         */
        $domain = preg_replace(
            '#^https?://#i',
            '',
            $domain
        );

        $domain = preg_replace(
            '#/.*$#',
            '',
            $domain
        );

        $domain = trim($domain);

        if (
            $domain === '' ||
            !preg_match(
                '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i',
                $domain
            )
        ) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid domain.'
            ]);
            exit;
        }

        /*
         * Verify bot exists and is active.
         */
        $stmt = $pdo->prepare(
            'SELECT id
             FROM bots
             WHERE id = ?
             AND status = "active"
             LIMIT 1'
        );

        $stmt->execute([$botId]);

        if (!$stmt->fetch()) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'Bot not found or inactive.'
            ]);
            exit;
        }

        /*
         * Prevent duplicate domain.
         */
        $stmt = $pdo->prepare(
            'SELECT id
             FROM bot_domains
             WHERE bot_id = ?
             AND domain = ?
             LIMIT 1'
        );

        $stmt->execute([
            $botId,
            $domain
        ]);

        if ($stmt->fetch()) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Domain already exists for this bot.'
            ]);
            exit;
        }

        /*
         * Development:
         * New domains are immediately verified.
         *
         * Later we can replace this with
         * real ownership verification.
         */
        $stmt = $pdo->prepare(
            'INSERT INTO bot_domains
             (bot_id, domain, verified)
             VALUES (?, ?, 1)'
        );

        $stmt->execute([
            $botId,
            $domain
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Domain added successfully.',
            'domain_id' => (int) $pdo->lastInsertId()
        ]);

        exit;
    }

    /*
     * DELETE (Super Admin only)
     * {
     *   "id": 123
     * }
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

        $domainId = (int) ($input['id'] ?? 0);

        if ($domainId <= 0) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid domain ID.'
            ]);
            exit;
        }

        $stmt = $pdo->prepare(
            'DELETE FROM bot_domains
             WHERE id = ?'
        );

        $stmt->execute([
            $domainId
        ]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'Domain not found.'
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'message' => 'Domain deleted successfully.'
        ]);

        exit;
    }

    http_response_code(405);

    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed.'
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to manage domains.'
    ]);
}