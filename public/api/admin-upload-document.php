<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Services/DocumentIngestionService.php';

AdminAuth::requireLogin();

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

    /*
     * ==========================================
     * BASIC INPUT VALIDATION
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
            'error' =>
                'Maximum file size is 10 MB'
        ]);

        exit;
    }

    /*
     * ==========================================
     * FILE EXTENSION
     * ==========================================
     */

    $originalName =
        basename(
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

    /*
     * ==========================================
     * DATABASE
     * ==========================================
     */

    $pdo = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=chatbot',
        'chatbot_user',
        'chatbot_password',
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE =>
                PDO::FETCH_ASSOC
        ]
    );

    /*
     * ==========================================
     * VERIFY BOT
     * ==========================================
     */

    $stmt = $pdo->prepare(
        'SELECT id
         FROM bots
         WHERE id = ?
         AND status = "active"
         LIMIT 1'
    );

    $stmt->execute([
        $botId
    ]);

    $bot = $stmt->fetch();

    if (!$bot) {

        http_response_code(404);

        echo json_encode([
            'success' => false,
            'error' =>
                'Bot not found or inactive'
        ]);

        exit;
    }

    /*
     * ==========================================
     * FILE HASH
     * ==========================================
     */

    $fileHash =
        hash_file(
            'sha256',
            $file['tmp_name']
        );

    if (!$fileHash) {

        throw new Exception(
            'Unable to calculate file hash.'
        );
    }

    /*
     * Prevent duplicate documents for the
     * same bot.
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

    $existingDocument =
        $stmt->fetch();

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

    if (
        !is_dir($storageDirectory) &&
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
     * MOVE FILE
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
     * CREATE DOCUMENT RECORD
     * ==========================================
     */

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
         * Mark failed.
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