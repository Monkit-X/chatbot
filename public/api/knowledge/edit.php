<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../../app/Services/DocumentIngestionService.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('knowledge.create');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    RateLimiter::enforce('knowledge_edit:' . SaaSAuth::organizationId(), 30, 300, false);

    $documentId = (int) ($input['document_id'] ?? 0);
    if ($documentId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid document_id is required']);
        exit;
    }

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();

    $stmt = $pdo->prepare(
        'SELECT d.id, d.bot_id, d.name, d.file_path, d.file_type, d.status
         FROM documents d
         INNER JOIN bots b ON b.id = d.bot_id
         WHERE d.id = ? AND b.organization_id = ?
         LIMIT 1'
    );
    $stmt->execute([$documentId, $orgId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Document not found or access denied']);
        exit;
    }

    $botId = (int) $doc['bot_id'];
    SaaSAuth::requireBotAccess($botId);

    $newName = isset($input['name']) ? trim((string) $input['name']) : (string) $doc['name'];
    if ($newName === '' || mb_strlen($newName, 'UTF-8') < 2) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Document title must be at least 2 characters']);
        exit;
    }
    $newName = mb_substr($newName, 0, 255, 'UTF-8');

    $hasContentUpdate = array_key_exists('content', $input) && is_string($input['content']);
    $newContent = $hasContentUpdate ? trim((string) $input['content']) : null;

    if ($hasContentUpdate) {
        if ($newContent === '' || mb_strlen($newContent, 'UTF-8') < 10) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Document content must contain at least 10 characters']);
            exit;
        }

        SubscriptionEntitlementService::enforceStorageLimit($pdo, $orgId, strlen($newContent));

        $rawPath = (string) ($doc['file_path'] ?? '');
        $ext = strtolower(pathinfo($rawPath ?: $newName, PATHINFO_EXTENSION));
        $textEditableExts = ['txt', 'md', 'markdown', 'csv', 'html', 'htm', 'json', 'log', ''];

        if (!in_array($ext, $textEditableExts, true)) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'Binary files (' . strtoupper($ext) . ') cannot be text-edited inline. Update the title or upload a replacement file.'
            ]);
            exit;
        }

        $storageDir = '/var/www/html/storage/documents/' . $botId;
        if (!is_dir($storageDir) && !mkdir($storageDir, 0755, true)) {
            throw new RuntimeException('Unable to initialize storage directory.');
        }

        $targetRelPath = $rawPath;
        $targetDiskPath = $rawPath !== '' ? ('/var/www/html/' . ltrim($rawPath, '/\\')) : '';
        if ($targetDiskPath === '' || !is_file($targetDiskPath)) {
            $safeName = 'edited_' . bin2hex(random_bytes(8)) . '.txt';
            $targetRelPath = 'storage/documents/' . $botId . '/' . $safeName;
            $targetDiskPath = '/var/www/html/' . $targetRelPath;
        }

        if (file_put_contents($targetDiskPath, $newContent) === false) {
            throw new RuntimeException('Failed to save updated document content.');
        }

        $newFileHash = hash('sha256', $newContent);
        $pdo->prepare(
            'UPDATE documents
             SET name = ?, file_path = ?, file_hash = ?, status = "UPLOADED", progress_percent = 5, error_message = NULL, updated_at = NOW()
             WHERE id = ?'
        )->execute([$newName, $targetRelPath, $newFileHash, $documentId]);

        $ingestion = new DocumentIngestionService();
        $chunkCount = $ingestion->ingest(
            $botId,
            $documentId,
            $targetDiskPath,
            (string) ($doc['file_type'] ?: 'text/plain'),
            $orgId,
            $ext ?: 'txt',
            true
        );

        echo json_encode([
            'success' => true,
            'message' => 'Document updated and re-indexed successfully.',
            'document_id' => $documentId,
            'name' => $newName,
            'status' => 'INDEXED',
            'chunks' => $chunkCount
        ]);
        exit;
    }

    // Title-only update: update documents + document_chunks + Qdrant re-index if file exists
    $pdo->prepare('UPDATE documents SET name = ?, updated_at = NOW() WHERE id = ?')->execute([$newName, $documentId]);
    $pdo->prepare('UPDATE document_chunks SET document_title = ? WHERE document_id = ?')->execute([mb_substr($newName, 0, 255), $documentId]);

    $rawPath = (string) ($doc['file_path'] ?? '');
    $diskPath = $rawPath !== '' ? ('/var/www/html/' . ltrim($rawPath, '/\\')) : '';
    $chunkCount = 0;
    if ($diskPath !== '' && is_file($diskPath)) {
        $ingestion = new DocumentIngestionService();
        $chunkCount = $ingestion->ingest(
            $botId,
            $documentId,
            $diskPath,
            (string) ($doc['file_type'] ?? ''),
            $orgId,
            pathinfo($diskPath, PATHINFO_EXTENSION),
            true
        );
    }

    echo json_encode([
        'success' => true,
        'message' => 'Document updated successfully.',
        'document_id' => $documentId,
        'name' => $newName,
        'status' => 'INDEXED',
        'chunks' => $chunkCount
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage() ?: 'Failed to update document.'
    ]);
}
