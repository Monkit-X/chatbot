<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Database/Database.php';
require_once __DIR__ . '/../../app/Services/QdrantService.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireSuperAdmin();

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($input)) {
        $input = [];
    }

    AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $documentId = (int) ($input['document_id'] ?? 0);

    if ($documentId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid document_id is required'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT d.id, d.bot_id, d.name, d.file_path
         FROM documents d
         WHERE d.id = ?
         LIMIT 1'
    );

    $stmt->execute([
        $documentId
    ]);

    $document = $stmt->fetch();

    if (!$document) {
        http_response_code(404);

        echo json_encode([
            'success' => false,
            'error' => 'Document not found'
        ]);

        exit;
    }

    $botId = (int) $document['bot_id'];

    /*
     * Delete vectors from Qdrant first.
     */
    $qdrant = new QdrantService();

    $qdrant->deleteByDocument(
        $botId,
        $documentId
    );

    /*
     * Delete physical file.
     */
    $filePath = '/var/www/html/' .
        ltrim(
            $document['file_path'],
            '/'
        );

    if (
        file_exists($filePath) &&
        is_file($filePath)
    ) {
        unlink($filePath);
    }

    /*
     * Delete database record & indexed chunks.
     */
    $pdo->prepare('DELETE FROM document_chunks WHERE document_id = ?')->execute([$documentId]);

    $stmt = $pdo->prepare(
        'DELETE FROM documents
         WHERE id = ?'
    );

    $stmt->execute([
        $documentId
    ]);

    echo json_encode([
        'success' => true,
        'message' =>
            'Document deleted successfully.',
        'document_id' => $documentId,
        'bot_id' => $botId,
        'name' => $document['name']
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
