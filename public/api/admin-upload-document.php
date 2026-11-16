<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Database/Database.php';
require_once __DIR__ . '/../../app/Services/DocumentIngestionService.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireSuperAdmin();

try {

    /*
     * ==========================================
     * REQUEST METHOD
     * ==========================================
     */

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    AdminAuth::requireCsrfToken($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));

    /*
     * ==========================================
     * BOT ID
     * ==========================================
     */

    $botId = (int) (
        $_POST['bot_id'] ?? 0
    );

    if ($botId <= 0) {

        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid bot_id is required'
        ]);

        exit;
    }

    /*
     * ==========================================
     * FILE VALIDATION
     * ==========================================
     */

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

    /*
     * ==========================================
     * UPLOAD ERROR
     * ==========================================
     */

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

    /*
     * ==========================================
     * FILE SIZE
     * ==========================================
     */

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

    /*
     * ==========================================
     * FILE EXTENSION
     * ==========================================
     */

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

    // Validate real MIME type via finfo
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? finfo_file($finfo, $file['tmp_name']) : null;
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowedMimes = [
        'pdf' => ['application/pdf', 'application/x-pdf'],
        'txt' => ['text/plain', 'text/x-c', 'text/x-asm', 'application/octet-stream'],
        'md'  => ['text/plain', 'text/markdown', 'text/x-markdown', 'application/octet-stream']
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

    /*
     * ==========================================
     * DATABASE CONNECTION
     * ==========================================
     */

    $pdo = Database::getConnection();

    /*
     * ==========================================
     * VERIFY BOT + ADMIN ACCESS
     * ==========================================
     *
     * Admin can upload documents only to
     * bots assigned to that admin.
     */

    $stmt = $pdo->prepare(
        'SELECT b.id
         FROM bots b
         INNER JOIN admin_bots ab
             ON ab.bot_id = b.id
         WHERE b.id = ?
           AND b.status = "active"
           AND ab.admin_id = ?
         LIMIT 1'
    );

    $stmt->execute([
        $botId,
        AdminAuth::adminId()
    ]);

    $bot = $stmt->fetch();

    if (!$bot) {

        http_response_code(403);

        echo json_encode([
            'success' => false,
            'error' =>
                'You do not have access to this bot.'
        ]);

        exit;
    }

    /*
     * ==========================================
     * FILE HASH
     * ==========================================
     */

    $fileHash = hash_file(
        'sha256',
        $file['tmp_name']
    );

    if (!$fileHash) {

        throw new Exception(
            'Unable to calculate file hash.'
        );
    }

    /*
     * ==========================================
     * DUPLICATE DOCUMENT CHECK
     * ==========================================
     */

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

    /*
     * ==========================================
     * STORAGE DIRECTORY
     * ==========================================
     */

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

    /*
     * ==========================================
     * SAFE FILE NAME
     * ==========================================
     */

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

    /*
     * ==========================================
     * MOVE UPLOADED FILE
     * ==========================================
     */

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

    /*
     * ==========================================
     * RELATIVE FILE PATH
     * ==========================================
     */

    $relativePath =
        'storage/documents/' .
        $botId .
        '/' .
        $safeName;

    /*
     * ==========================================
     * CREATE DOCUMENT RECORD
     * ==========================================
     */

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

    /*
     * ==========================================
     * INGEST DOCUMENT
     * ==========================================
     */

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

        /*
         * Mark document as indexed.
         */

        $stmt = $pdo->prepare(
            'UPDATE documents
             SET status = "INDEXED"
             WHERE id = ?'
        );

        $stmt->execute([
            $documentId
        ]);

    } catch (Throwable $ingestionError) {

        /*
         * Mark document as failed.
         */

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

    /*
     * ==========================================
     * SUCCESS
     * ==========================================
     */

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
        'error' => $e->getMessage()
    ]);
}