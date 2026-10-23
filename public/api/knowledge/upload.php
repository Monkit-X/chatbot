<?php

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../../app/Services/DocumentIngestionService.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('knowledge.create');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $botId = (int) ($_POST['bot_id'] ?? 0);

    if ($botId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid bot_id is required'
        ]);

        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    if (
        !isset($_FILES['document']) ||
        !is_array($_FILES['document'])
    ) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Document file is required'
        ]);

        exit;
    }

    $file = $_FILES['document'];

    if (
        !isset($file['error']) ||
        $file['error'] !== UPLOAD_ERR_OK
    ) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'File upload failed'
        ]);

        exit;
    }
// Limit file size to 10 MB
    $maxFileSize = 10 * 1024 * 1024;

    if (
        !isset($file['size']) ||
        $file['size'] <= 0
    ) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Uploaded file is empty'
        ]);

        exit;
    }

    if ($file['size'] > $maxFileSize) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Maximum file size is 10 MB'
        ]);

        exit;
    }

    
    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    \App\Services\SubscriptionEntitlementService::enforceStorageLimit($pdo, $orgId, (int) $file['size']);

$originalName = basename(
        $file['name'] ?? ''
    );

    $extension = strtolower(
        pathinfo(
            $originalName,
            PATHINFO_EXTENSION
        )
    );

    $allowedExtensions = [
        'pdf',
        'txt',
        'md'
    ];

    if (
        !in_array(
            $extension,
            $allowedExtensions,
            true
        )
    ) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' =>
                'Only PDF, TXT and MD files are supported'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $fileHash = hash_file(
        'sha256',
        $file['tmp_name']
    );

    if (!$fileHash) {
        throw new Exception(
            'Unable to calculate file hash.'
        );
    }

    $stmt = $pdo->prepare(
        'SELECT id
         FROM documents
         WHERE bot_id = ?
           AND file_hash = ?
         LIMIT 1'
    );

    $stmt->execute([
        $botId,
        $fileHash
    ]);

    $existingDocument = $stmt->fetch();

    if ($existingDocument) {
        http_response_code(409);

        echo json_encode([
            'success' => false,
            'error' =>
                'This document has already been uploaded.',
            'document_id' =>
                (int) $existingDocument['id']
        ]);

        exit;
    }

    $storageDirectory =
        '/var/www/html/storage/documents/' .
        $botId;

    if (!is_dir($storageDirectory)) {
        if (
            !mkdir(
                $storageDirectory,
                0755,
                true
            )
        ) {
            throw new Exception(
                'Unable to create storage directory.'
            );
        }
    }

    $safeName =
        bin2hex(
            random_bytes(16)
        ) .
        '.' .
        $extension;

    $destination =
        $storageDirectory .
        '/' .
        $safeName;

    if (
        !move_uploaded_file(
            $file['tmp_name'],
            $destination
        )
    ) {
        throw new Exception(
            'Unable to save uploaded document.'
        );
    }

    $relativePath =
        'storage/documents/' .
        $botId .
        '/' .
        $safeName;

    $stmt = $pdo->prepare(
        'INSERT INTO documents
        (
            bot_id,
            name,
            file_path,
            file_type,
            status,
            file_hash
        )
        VALUES (?, ?, ?, ?, "PROCESSING", ?)'
    );

    $stmt->execute([
        $botId,
        $originalName,
        $relativePath,
        $file['type'] ?? '',
        $fileHash
    ]);

    $documentId =
        (int) $pdo->lastInsertId();

    $ingestion =
        new DocumentIngestionService();

    try {

        $chunkCount =
            $ingestion->ingest(
                $botId,
                $documentId,
                $destination,
                $file['type'] ?? ''
            );

        $stmt = $pdo->prepare(
            'UPDATE documents
             SET status = "INDEXED"
             WHERE id = ?'
        );

        $stmt->execute([
            $documentId
        ]);

    } catch (Throwable $ingestionError) {

        $stmt = $pdo->prepare(
            'UPDATE documents
             SET status = "FAILED"
             WHERE id = ?'
        );

        $stmt->execute([
            $documentId
        ]);

        throw $ingestionError;
    }

    echo json_encode([
        'success' => true,
        'message' =>
            'Document uploaded and indexed successfully.',
        'document_id' => $documentId,
        'bot_id' => $botId,
        'name' => $originalName,
        'status' => 'INDEXED',
        'chunks' => $chunkCount
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ]);
}
