<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.view');
    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Enforce contact export entitlement (Pro & Enterprise)
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'export_contacts');

    $stmt = $pdo->prepare(
        'SELECT id, name, email, phone, company, source, tags, first_seen_at, last_seen_at, created_at
         FROM contacts
         WHERE organization_id = ?
         ORDER BY id DESC'
    );
    $stmt->execute([$organizationId]);
    $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="contacts_export_' . date('Ymd_His') . '.csv"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['ID', 'Name', 'Email', 'Phone', 'Company', 'Source', 'Tags', 'First Seen', 'Last Seen', 'Created At']);

    foreach ($contacts as $row) {
        $tagsStr = '';
        if (!empty($row['tags'])) {
            $decoded = json_decode((string)$row['tags'], true);
            $tagsStr = is_array($decoded) ? implode(', ', $decoded) : (string)$row['tags'];
        }

        fputcsv($output, [
            $row['id'],
            $row['name'] ?? '',
            $row['email'] ?? '',
            $row['phone'] ?? '',
            $row['company'] ?? '',
            $row['source'] ?? '',
            $tagsStr,
            $row['first_seen_at'] ?? '',
            $row['last_seen_at'] ?? '',
            $row['created_at'] ?? ''
        ]);
    }

    fclose($output);
    exit;

} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

