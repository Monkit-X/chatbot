<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('knowledge.view');

    $documentId = (int) ($_GET['document_id'] ?? $_GET['id'] ?? 0);
    if ($documentId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => 'Valid document_id is required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();

    $stmt = $pdo->prepare(
        'SELECT
            d.id,
            d.bot_id,
            d.name,
            d.file_path,
            d.file_type,
            d.status,
            d.created_at,
            d.updated_at,
            b.name AS bot_name
         FROM documents d
         JOIN bots b ON b.id = d.bot_id
         WHERE d.id = ?
           AND b.organization_id = ?
         LIMIT 1'
    );
    $stmt->execute([$documentId, $orgId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => 'Document not found or access denied'
        ]);
        exit;
    }

    // Resolve physical file path
    $rawPath = (string) ($doc['file_path'] ?? '');
    $fullPath = null;

    if (!empty($rawPath)) {
        if (file_exists($rawPath) && is_file($rawPath)) {
            $fullPath = $rawPath;
        } else {
            $c1 = dirname(__DIR__, 3) . '/' . ltrim($rawPath, '/\\');
            if (file_exists($c1) && is_file($c1)) {
                $fullPath = $c1;
            } else {
                $c2 = '/var/www/html/' . ltrim($rawPath, '/\\');
                if (file_exists($c2) && is_file($c2)) {
                    $fullPath = $c2;
                }
            }
        }
    }

    $fileSizeBytes = ($fullPath && is_file($fullPath)) ? (int) filesize($fullPath) : 0;
    $fileSizeFormatted = SubscriptionEntitlementService::formatStorageSize($fileSizeBytes);

    // If download requested
    if (isset($_GET['download']) && $_GET['download'] === '1') {
        if (!$fullPath || !is_file($fullPath)) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => 'Physical document file not found on disk'
            ]);
            exit;
        }

        $filename = basename($doc['name'] ?: 'document');
        $mime = $doc['file_type'] ?: 'application/octet-stream';

        header('Content-Description: File Transfer');
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . addslashes($filename) . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . (string) $fileSizeBytes);
        readfile($fullPath);
        exit;
    }

    // Read content preview
    $content = '';
    $isTruncated = false;
    $ext = strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION));

    if ($fullPath && is_file($fullPath)) {
        if (in_array($ext, ['txt', 'md'], true) || str_contains(strtolower($doc['file_type'] ?? ''), 'text')) {
            $rawContent = file_get_contents($fullPath);
            if ($rawContent !== false) {
                if (strlen($rawContent) > 60000) {
                    $content = mb_substr($rawContent, 0, 60000, 'UTF-8');
                    $isTruncated = true;
                } else {
                    $content = $rawContent;
                }
            }
        } elseif ($ext === 'pdf' || str_contains(strtolower($doc['file_type'] ?? ''), 'pdf')) {
            try {
                if (class_exists('\\Smalot\\PdfParser\\Parser')) {
                    $parser = new \Smalot\PdfParser\Parser();
                    $pdf = $parser->parseFile($fullPath);
                    $extracted = $pdf->getText();
                    if (is_string($extracted) && trim($extracted) !== '') {
                        if (strlen($extracted) > 60000) {
                            $content = mb_substr($extracted, 0, 60000, 'UTF-8');
                            $isTruncated = true;
                        } else {
                            $content = $extracted;
                        }
                    } else {
                        $content = "[PDF document: Binary format. Vector embeddings have been indexed for RAG. Use download button to view original file.]";
                    }
                } else {
                    $content = "[PDF document indexed. Use download button to view original file.]";
                }
            } catch (Throwable $pe) {
                $content = "[PDF document indexed for RAG questions. Preview extraction note: " . $pe->getMessage() . "]";
            }
        } else {
            $rawContent = file_get_contents($fullPath);
            if ($rawContent !== false) {
                $content = mb_substr($rawContent, 0, 60000, 'UTF-8');
            }
        }
    } else {
        $content = "[Document file not present on local disk. Embeddings may be persisted in vector database.]";
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => true,
        'document' => [
            'id' => (int) $doc['id'],
            'bot_id' => (int) $doc['bot_id'],
            'bot_name' => $doc['bot_name'] ?? 'AI Agent',
            'name' => $doc['name'],
            'file_type' => $doc['file_type'] ?: 'Unknown',
            'extension' => $ext,
            'status' => $doc['status'],
            'file_size_bytes' => $fileSizeBytes,
            'file_size_formatted' => $fileSizeFormatted,
            'created_at' => $doc['created_at'],
            'updated_at' => $doc['updated_at'],
            'content' => $content,
            'content_length' => strlen($content),
            'is_truncated' => $isTruncated,
            'download_url' => "/api/knowledge/view.php?document_id={$doc['id']}&download=1"
        ]
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage() ?: 'Failed to retrieve document details.'
    ]);
}

