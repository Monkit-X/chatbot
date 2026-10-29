<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('leads.view');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    $perPage = filter_var($_GET['per_page'] ?? 20, FILTER_VALIDATE_INT);

    if (!$page || $page < 1) {
        $page = 1;
    }
    if (!$perPage || $perPage < 1) {
        $perPage = 20;
    }
    $perPage = min($perPage, 100);
    $offset = ($page - 1) * $perPage;

    $search = trim((string)($_GET['search'] ?? ''));
    $source = trim((string)($_GET['source'] ?? ''));

    $where = ['c.organization_id = :organization_id'];
    $params = [':organization_id' => $organizationId];

    if ($source !== '' && strtolower($source) !== 'all') {
        $sourceLower = strtolower($source);
        if ($sourceLower === 'website' || $sourceLower === 'widget') {
            $where[] = 'c.source IN ("widget", "website")';
        } else {
            $where[] = 'c.source LIKE :source_param';
            $params[':source_param'] = '%' . $sourceLower . '%';
        }
    }

    if ($search !== '') {
        $where[] = '(
            c.name LIKE :search_name
            OR c.email LIKE :search_email
            OR c.phone LIKE :search_phone
            OR c.source LIKE :search_source
        )';
        $searchValue = '%' . $search . '%';
        $params[':search_name'] = $searchValue;
        $params[':search_email'] = $searchValue;
        $params[':search_phone'] = $searchValue;
        $params[':search_source'] = $searchValue;
    }

    $whereSql = implode(' AND ', $where);

    // Count total contacts
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM contacts c WHERE {$whereSql}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    // Select contacts with lead count and latest status
    $sql = "
        SELECT
            c.id,
            c.organization_id,
            c.name,
            c.email,
            c.phone,
            c.source,
            c.first_seen_at,
            c.last_seen_at,
            c.created_at,
            c.updated_at,
            c.metadata,
            COUNT(DISTINCT l.id) AS lead_count,
            COUNT(DISTINCT l.conversation_id) AS conversation_count,
            MAX(l.status) AS latest_lead_status,
            MAX(l.lead_score) AS highest_lead_score
        FROM contacts c
        LEFT JOIN leads l ON l.contact_id = c.id
        WHERE {$whereSql}
        GROUP BY
            c.id,
            c.organization_id,
            c.name,
            c.email,
            c.phone,
            c.source,
            c.first_seen_at,
            c.last_seen_at,
            c.created_at,
            c.updated_at,
            c.metadata
        ORDER BY c.last_seen_at DESC, c.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);

    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

    $stmt->execute();
    $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($contacts as &$contact) {
        $contact['id'] = (int)$contact['id'];
        $contact['organization_id'] = (int)$contact['organization_id'];
        $contact['lead_count'] = (int)$contact['lead_count'];
        $contact['conversation_count'] = (int)$contact['conversation_count'];
        $contact['highest_lead_score'] = $contact['highest_lead_score'] !== null ? (int)$contact['highest_lead_score'] : null;

        if (isset($contact['metadata']) && is_string($contact['metadata']) && $contact['metadata'] !== '') {
            $decoded = json_decode($contact['metadata'], true);
            $contact['metadata'] = is_array($decoded) ? $decoded : null;
        }
    }
    unset($contact);

    $totalPages = $total > 0 ? (int)ceil($total / $perPage) : 0;

    echo json_encode([
        'success' => true,
        'contacts' => $contacts,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages
        ]
    ]);

} catch (Throwable $e) {
    error_log('Contacts list error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load contacts.'
    ]);
}
