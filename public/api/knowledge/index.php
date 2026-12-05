<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('knowledge.view');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $botId = (int) ($_GET['bot_id'] ?? 0);
    if ($botId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT
            id,
            bot_id,
            name,
            file_path,
            file_type,
            status,
            progress_percent,
            chunk_count,
            expected_chunks,
            embedded_chunks,
            indexed_chunks,
            total_chars,
            page_count,
            extraction_method,
            error_message,
            created_at,
            updated_at
         FROM documents
         WHERE bot_id = ?
         ORDER BY id DESC'
    );
    $stmt->execute([$botId]);
    $documents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stats = [
        'total_documents' => count($documents),
        'indexed_documents' => 0,
        'pending_documents' => 0,
        'failed_documents' => 0,
        'partially_failed_documents' => 0,
        'total_chunks' => 0,
        'total_chars' => 0,
    ];

    foreach ($documents as &$doc) {
        $p = $doc['file_path'] ?? '';
        $fullPath = null;
        if (!empty($p)) {
            if (file_exists($p) && is_file($p)) {
                $fullPath = $p;
            } else {
                $c1 = dirname(__DIR__, 3) . '/' . ltrim((string) $p, '/\\');
                if (file_exists($c1) && is_file($c1)) {
                    $fullPath = $c1;
                } else {
                    $c2 = '/var/www/html/' . ltrim((string) $p, '/\\');
                    if (file_exists($c2) && is_file($c2)) {
                        $fullPath = $c2;
                    }
                }
            }
        }
        $bytes = ($fullPath && is_file($fullPath)) ? (int) filesize($fullPath) : 0;
        $doc['file_size_bytes'] = $bytes;
        $doc['file_size_formatted'] = \App\Services\SubscriptionEntitlementService::formatStorageSize($bytes);
        $doc['progress_percent'] = (int) ($doc['progress_percent'] ?? 0);
        $doc['chunk_count'] = (int) ($doc['chunk_count'] ?? 0);
        $doc['expected_chunks'] = (int) ($doc['expected_chunks'] ?? 0);
        $doc['embedded_chunks'] = (int) ($doc['embedded_chunks'] ?? 0);
        $doc['indexed_chunks'] = (int) ($doc['indexed_chunks'] ?? 0);
        $doc['total_chars'] = (int) ($doc['total_chars'] ?? 0);
        $doc['page_count'] = (int) ($doc['page_count'] ?? 0);

        $st = strtoupper((string) ($doc['status'] ?? ''));
        $stats['total_chunks'] += (int) ($doc['indexed_chunks'] ?: $doc['chunk_count']);
        $stats['total_chars'] += $doc['total_chars'];
        if (in_array($st, ['INDEXED', 'READY'], true)) {
            $stats['indexed_documents']++;
        } elseif ($st === 'PARTIALLY_FAILED') {
            $stats['partially_failed_documents']++;
        } elseif ($st === 'FAILED') {
            $stats['failed_documents']++;
        } else {
            $stats['pending_documents']++;
        }
    }
    unset($doc);

    echo json_encode([
        'success' => true,
        'bot_id' => $botId,
        'documents' => $documents,
        'stats' => $stats,
        'storage_quota' => \App\Services\SubscriptionEntitlementService::canUploadStorage($pdo, SaaSAuth::organizationId(), 0)
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to fetch knowledge documents.'
    ]);
}
