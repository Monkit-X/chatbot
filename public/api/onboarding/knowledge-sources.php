<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('agents.create');

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    \App\Services\OnboardingService::enforceOnboardingAccess($pdo, $organizationId);

    $botId = isset($_GET['bot_id']) ? (int) $_GET['bot_id'] : 0;
    if ($botId <= 0) {
        $onboardingStmt = $pdo->prepare('SELECT agent_id FROM organization_onboarding WHERE organization_id = :org_id LIMIT 1');
        $onboardingStmt->execute([':org_id' => $organizationId]);
        $onboardingRow = $onboardingStmt->fetch(PDO::FETCH_ASSOC);
        if ($onboardingRow && !empty($onboardingRow['agent_id'])) {
            $botId = (int) $onboardingRow['agent_id'];
        } else {
            $defaultBotStmt = $pdo->prepare('SELECT id FROM bots WHERE organization_id = :org_id ORDER BY id ASC LIMIT 1');
            $defaultBotStmt->execute([':org_id' => $organizationId]);
            $defaultBot = $defaultBotStmt->fetch(PDO::FETCH_ASSOC);
            if ($defaultBot) {
                $botId = (int) $defaultBot['id'];
            }
        }
    }

    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
        exit;
    }

    // Verify bot belongs to organization
    $botStmt = $pdo->prepare('SELECT id FROM bots WHERE id = :id AND organization_id = :org_id LIMIT 1');
    $botStmt->execute([':id' => $botId, ':org_id' => $organizationId]);
    if (!$botStmt->fetch()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Bot not found or unauthorized']);
        exit;
    }

    $stmt = $pdo->prepare('
        SELECT id, name, file_type, status, error_message, created_at
        FROM documents
        WHERE bot_id = :bot_id
        ORDER BY id DESC
    ');
    $stmt->execute([':bot_id' => $botId]);
    $sources = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'sources' => $sources,
        'count' => count($sources)
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
