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

    $escapeCsvCell = static function ($value): string {
        $str = (string) $value;
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'" . $str;
        }
        return $str;
    };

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
            $escapeCsvCell($row['id']),
            $escapeCsvCell($row['name'] ?? ''),
            $escapeCsvCell($row['email'] ?? ''),
            $escapeCsvCell($row['phone'] ?? ''),
            $escapeCsvCell($row['company'] ?? ''),
            $escapeCsvCell($row['source'] ?? ''),
            $escapeCsvCell($tagsStr),
            $escapeCsvCell($row['first_seen_at'] ?? ''),
            $escapeCsvCell($row['last_seen_at'] ?? ''),
            $escapeCsvCell($row['created_at'] ?? '')
        ]);
    }

    fclose($output);
    exit;

} catch (Throwable $e) {
    error_log('Contacts export error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Failed to export contacts.']);
}

