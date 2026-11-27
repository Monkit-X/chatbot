<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\ContactService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();
SaaSAuth::requirePermission('leads.create');

$pdo = Database::getConnection();
$organizationId = SaaSAuth::organizationId();

// Handle Template Download: GET ?template=1
if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="leads_import_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Name', 'Phone', 'Email', 'Source', 'Lead Score', 'Status', 'Notes']);
    fputcsv($out, ['Rahul Sharma', '+91 98765 43210', 'rahul@gmail.com', 'WhatsApp', '82', 'QUALIFIED', 'Inquired about pricing']);
    fputcsv($out, ['Priya Mehta', '+91 87654 32109', 'priya@gmail.com', 'Website', '65', 'CONTACTED', 'Requested product demo']);
    fputcsv($out, ['Amit Verma', '+91 76543 21098', 'amit@gmail.com', 'Instagram', '78', 'QUALIFIED', 'Direct message inquiry']);
    fclose($out);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

SaaSAuth::requireCsrfToken($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));

try {
    $rows = [];

    // 1. Check if multipart file upload
    if (isset($_FILES['csv_file']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $fileSize = (int)($_FILES['csv_file']['size'] ?? 0);
        $maxBytes = 5 * 1024 * 1024; // 5 MB limit
        if ($fileSize > $maxBytes) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'File size exceeds maximum permitted limit of 5 MB.']);
            exit;
        }

        $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
        if (!$handle) {
            throw new \RuntimeException('Failed to open uploaded file.');
        }

        $header = null;
        while (($data = fgetcsv($handle, 2048, ',')) !== false) {
            // Trim and clean UTF-8 BOM
            if ($header === null) {
                if (isset($data[0])) {
                    $data[0] = preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $data[0]);
                }
                $header = array_map(fn($h) => strtolower(trim((string)$h)), $data);
                continue;
            }

            if (empty(array_filter($data, fn($v) => trim((string)$v) !== ''))) {
                continue;
            }

            $row = [];
            foreach ($header as $i => $colName) {
                $row[$colName] = isset($data[$i]) ? trim((string)$data[$i]) : '';
            }
            $rows[] = $row;
        }
        fclose($handle);
    } else {
        // Check raw input or JSON body
        $raw = file_get_contents('php://input');
        $jsonData = json_decode($raw, true);
        if (is_array($jsonData) && isset($jsonData['rows']) && is_array($jsonData['rows'])) {
            $rows = $jsonData['rows'];
        } elseif (is_array($jsonData)) {
            $rows = $jsonData;
        } else {
            throw new \RuntimeException('No CSV file or rows provided for import.');
        }
    }

    if (empty($rows)) {
        echo json_encode([
            'success' => false,
            'error' => 'No valid records found in the import file.'
        ]);
        exit;
    }

    $maxRows = 1000;
    if (count($rows) > $maxRows) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => "Import batch exceeds maximum limit of {$maxRows} records (found " . count($rows) . " rows)."
        ]);
        exit;
    }

    // Resolve default active bot for the customer organization
    $botStmt = $pdo->prepare('
        SELECT id FROM bots 
        WHERE organization_id = :org_id 
        ORDER BY CASE WHEN status = "active" THEN 1 ELSE 2 END, id ASC 
        LIMIT 1
    ');
    $botStmt->execute([':org_id' => $organizationId]);
    $defaultBotId = (int)$botStmt->fetchColumn();

    if (!$defaultBotId) {
        throw new \RuntimeException('No AI agent found for your organization to link imported leads.');
    }

    $importedCount = 0;
    $errors = [];

    $insertStmt = $pdo->prepare('
        INSERT INTO leads (
            bot_id,
            contact_id,
            name,
            email,
            phone,
            lead_score,
            status,
            metadata,
            created_at
        ) VALUES (
            :bot_id,
            :contact_id,
            :name,
            :email,
            :phone,
            :lead_score,
            :status,
            :metadata,
            NOW()
        )
    ');

    $pdo->beginTransaction();

    $allowedStatuses = ['NEW', 'CONTACTED', 'QUALIFIED', 'PROPOSAL', 'CONVERTED', 'LOST'];

    foreach ($rows as $index => $row) {
        $name = trim((string)($row['name'] ?? $row['full_name'] ?? ''));
        $email = trim((string)($row['email'] ?? $row['email_address'] ?? ''));
        $phone = trim((string)($row['phone'] ?? $row['phone_number'] ?? ''));
        $source = trim((string)($row['source'] ?? $row['channel'] ?? 'Website'));
        $notes = trim((string)($row['notes'] ?? $row['message'] ?? 'Imported via CSV'));
        $statusRaw = strtoupper(trim((string)($row['status'] ?? 'NEW')));
        $status = in_array($statusRaw, $allowedStatuses, true) ? $statusRaw : 'NEW';

        $scoreRaw = $row['lead_score'] ?? $row['score'] ?? null;
        $score = null;
        if ($scoreRaw !== null && $scoreRaw !== '') {
            $parsedScore = (int)$scoreRaw;
            if ($parsedScore >= 0 && $parsedScore <= 100) {
                $score = $parsedScore;
            }
        }

        if ($name === '' && $email === '' && $phone === '') {
            continue;
        }

        // Link with or create Contact
        $contactId = ContactService::findOrCreateContact(
            $pdo,
            $organizationId,
            $name ?: null,
            $email ?: null,
            $phone ?: null,
            $source ?: 'Website',
            ['imported' => true, 'notes' => $notes]
        );

        $metadata = json_encode([
            'source' => $source ?: 'Website',
            'message' => $notes,
            'imported' => true,
            'import_date' => date('Y-m-d H:i:s')
        ], JSON_THROW_ON_ERROR);

        $insertStmt->execute([
            ':bot_id' => $defaultBotId,
            ':contact_id' => $contactId,
            ':name' => $name ?: null,
            ':email' => $email ?: null,
            ':phone' => $phone ?: null,
            ':lead_score' => $score,
            ':status' => $status,
            ':metadata' => $metadata
        ]);

        $importedCount++;
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'count' => $importedCount,
        'message' => "Successfully imported {$importedCount} leads."
    ]);

} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

