<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.view');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    $stmt = $pdo->prepare(
        'SELECT
            id,
            name,
            slug,
            status
         FROM bots
         WHERE organization_id = ?
         ORDER BY name ASC, id ASC'
    );

    $stmt->execute([$organizationId]);

    $bots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($bots as &$bot) {
        $bot['id'] = (int) $bot['id'];
    }
    unset($bot);

    echo json_encode([
        'success' => true,
        'bots' => $bots
    ]);

} catch (Throwable $e) {
    error_log('Leads bots list error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load agents.'
    ]);
}
