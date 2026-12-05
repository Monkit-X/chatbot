<?php

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../../app/Services/DocumentIngestionService.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SystemSettingsService;
header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('knowledge.create');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    SaaSAuth::requireCsrfToken($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
    RateLimiter::enforce('knowledge_upload:' . SaaSAuth::organizationId(), RateLimiter::limitFor('rate_limit_upload_per_5m', 20), 300, false);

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

    $maxUploadMb = SystemSettingsService::getInteger('max_upload_size_mb', 10);
    $maxUploadBytes = $maxUploadMb * 1024 * 1024;
    if ((int) $file['size'] > $maxUploadBytes) {
        http_response_code(413);
        echo json_encode([
            'success' => false,
            'error' => "File size exceeds configured platform limit of {$maxUploadMb} MB"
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
        'docx',
        'doc',
        'txt',
        'md',
        'csv',
        'xlsx',
        'xls',
        'html',
        'htm',
        'json'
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
                'Supported formats: PDF, DOCX, DOC, TXT, MD, CSV, XLSX, XLS, HTML, JSON'
        ]);

        exit;
    }

    // Validate real MIME type via finfo
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? finfo_file($finfo, $file['tmp_name']) : null;
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowedMimes = [
        'pdf'  => ['application/pdf', 'application/x-pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'doc'  => ['application/msword', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'xls'  => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'],
        'csv'  => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'],
        'html' => ['text/html', 'text/plain', 'application/xhtml+xml'],
        'htm'  => ['text/html', 'text/plain', 'application/xhtml+xml'],
        'json' => ['application/json', 'text/plain', 'application/octet-stream'],
        'txt'  => ['text/plain', 'text/x-c', 'text/x-asm', 'application/octet-stream'],
        'md'   => ['text/plain', 'text/markdown', 'text/x-markdown', 'application/octet-stream']
    ];

    if ($mimeType && (!isset($allowedMimes[$extension]) || !in_array($mimeType, $allowedMimes[$extension], true))) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => "File content does not match extension .{$extension} (detected MIME: {$mimeType})"
        ]);
        exit;
    }

    // Strict validation fallback when MIME is application/octet-stream or undetermined
    if ($mimeType === 'application/octet-stream' || !$mimeType) {
        if ($extension === 'txt' || $extension === 'md') {
            $contentSample = file_get_contents($file['tmp_name'], false, null, 0, 8192);
            if ($contentSample !== false && (str_contains($contentSample, "\0") || !mb_check_encoding($contentSample, 'UTF-8'))) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => 'Text files must contain valid UTF-8 text and cannot contain binary null bytes'
                ]);
                exit;
            }
        }
    }

    // PDF magic bytes check
    if ($extension === 'pdf') {
        $handle = fopen($file['tmp_name'], 'rb');
        $magicHeader = $handle ? fread($handle, 4) : '';
        if ($handle) {
            fclose($handle);
        }
        if ($magicHeader !== '%PDF') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid or corrupted PDF file header']);
            exit;
        }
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
        'SELECT id, status, file_path
         FROM documents
         WHERE bot_id = ?
           AND file_hash = ?
         LIMIT 1'
    );

    $stmt->execute([
        $botId,
        $fileHash
    ]);

    $existingDocument = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existingDocument && strtoupper((string) ($existingDocument['status'] ?? '')) !== 'FAILED') {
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

    if ($existingDocument && in_array(strtoupper((string) ($existingDocument['status'] ?? '')), ['FAILED', 'PARTIALLY_FAILED'], true)) {
        $oldPath = '/var/www/html/' . ltrim((string) ($existingDocument['file_path'] ?? ''), '/');
        if (!empty($existingDocument['file_path']) && is_file($oldPath) && $oldPath !== $destination) {
            @unlink($oldPath);
        }
        $documentId = (int) $existingDocument['id'];
        $updStmt = $pdo->prepare(
            'UPDATE documents
             SET name = ?, file_path = ?, file_type = ?, status = "UPLOADED", progress_percent = 5, error_message = NULL, updated_at = NOW()
             WHERE id = ?'
        );
        $updStmt->execute([
            $originalName,
            $relativePath,
            $file['type'] ?: $mimeType ?: '',
            $documentId
        ]);
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO documents
            (
                bot_id,
                name,
                file_path,
                file_type,
                status,
                progress_percent,
                file_hash
            )
            VALUES (?, ?, ?, ?, "UPLOADED", 5, ?)'
        );

        $stmt->execute([
            $botId,
            $originalName,
            $relativePath,
            $file['type'] ?: $mimeType ?: '',
            $fileHash
        ]);

        $documentId =
            (int) $pdo->lastInsertId();
    }

    $forceAsync = (isset($_POST['async']) && $_POST['async'] === '1') || (isset($_GET['async']) && $_GET['async'] === '1');
    $shouldAsync = $forceAsync || ((int) $file['size'] > 150 * 1024);

    if ($shouldAsync && DocumentIngestionService::dispatchAsync($documentId, $extension)) {
        http_response_code(202);
        echo json_encode([
            'success' => true,
            'async' => true,
            'message' => 'Document uploaded. Processing in background...',
            'document_id' => $documentId,
            'bot_id' => $botId,
            'name' => $originalName,
            'status' => 'UPLOADED',
            'progress_percent' => 5
        ]);
        exit;
    }

    $ingestion =
        new DocumentIngestionService();

    try {

        $chunkCount =
            $ingestion->ingest(
                $botId,
                $documentId,
                $destination,
                $file['type'] ?: $mimeType ?: '',
                $orgId,
                $extension
            );

    } catch (Throwable $ingestionError) {

        $errMsg = mb_substr($ingestionError->getMessage(), 0, 1000);
        $curStatus = strtoupper((string) $pdo->query("SELECT status FROM documents WHERE id = " . (int) $documentId)->fetchColumn());
        $finalFailStatus = ($curStatus === 'PARTIALLY_FAILED') ? 'PARTIALLY_FAILED' : 'FAILED';
        if ($finalFailStatus !== 'PARTIALLY_FAILED') {
            $stmt = $pdo->prepare(
                'UPDATE documents
                 SET status = "FAILED", error_message = ?, updated_at = NOW()
                 WHERE id = ?'
            );
            $stmt->execute([$errMsg, $documentId]);
        }

        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => $ingestionError->getMessage(),
            'document_id' => $documentId,
            'status' => $finalFailStatus
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' =>
            'Document uploaded and indexed successfully.',
        'document_id' => $documentId,
        'bot_id' => $botId,
        'name' => $originalName,
        'status' => 'INDEXED',
        'progress_percent' => 100,
        'chunks' => $chunkCount
    ]);

} catch (Throwable $e) {
    error_log('knowledge upload error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Document upload failed. Please try again.'
    ]);
}
