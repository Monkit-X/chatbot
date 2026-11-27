<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\ContactService;
use App\Services\SystemSettingsService;
use App\Services\TenantApiService;
use App\Services\WebhookService;

header('Content-Type: application/json; charset=utf-8');
SystemSettingsService::enforceMaintenance(false);

$apiRpm = RateLimiter::limitFor('rate_limit_api_rpm', 120);
RateLimiter::enforce('api_v1:ip:' . RateLimiter::getClientIp(), $apiRpm, 60, false);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $auth = TenantApiService::authenticate($authHeader, ['contacts.read']);
    if (!$auth) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unauthorized or missing "contacts.read" scope.']);
        exit;
    }
    RateLimiter::enforce('api_v1:token:' . $auth['token_id'], $apiRpm, 60, false);

    try {
        $db = Database::getConnection();
        $orgId = $auth['organization_id'];

        $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 25;
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $search = trim((string)($_GET['search'] ?? ''));

        $where = ['organization_id = :org_id'];
        $params = [':org_id' => $orgId];

        if ($search !== '') {
            $where[] = '(name LIKE :search OR email LIKE :search OR phone LIKE :search)';
            $params[':search'] = "%{$search}%";
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $db->prepare("SELECT COUNT(*) FROM contacts WHERE {$whereSql}");
        $countStmt->execute($params);
        $totalCount = (int)$countStmt->fetchColumn();

        $stmt = $db->prepare("
            SELECT
                id,
                name,
                email,
                phone,
                source,
                first_seen_at,
                last_seen_at,
                created_at,
                updated_at
            FROM contacts
            WHERE {$whereSql}
            ORDER BY id DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'data' => $contacts,
            'pagination' => [
                'total' => $totalCount,
                'limit' => $limit,
                'offset' => $offset
            ]
        ]);
    } catch (Throwable $e) {
        error_log('V1 contacts GET error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Internal server error.']);
    }
    exit;
}

if ($method === 'POST') {
    $auth = TenantApiService::authenticate($authHeader, ['contacts.write']);
    if (!$auth) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unauthorized or missing "contacts.write" scope.']);
        exit;
    }
    RateLimiter::enforce('api_v1:token:' . $auth['token_id'], 60, 60, false);

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid JSON input.']);
            exit;
        }

        $name = trim((string)($input['name'] ?? ''));
        $email = trim((string)($input['email'] ?? ''));
        $phone = trim((string)($input['phone'] ?? ''));
        $source = trim((string)($input['source'] ?? 'api'));
        $metadata = $input['metadata'] ?? [];

        if ($name === '' && $email === '' && $phone === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'At least one contact attribute (name, email, or phone) is required.']);
            exit;
        }

        $db = Database::getConnection();
        $orgId = $auth['organization_id'];

        $contactId = ContactService::findOrCreateContact(
            $db,
            $orgId,
            $name ?: null,
            $email ?: null,
            $phone ?: null,
            $source ?: 'api',
            is_array($metadata) ? $metadata : []
        );

        // Fetch created/updated contact
        $stmt = $db->prepare('SELECT * FROM contacts WHERE id = :id AND organization_id = :org_id');
        $stmt->execute([':id' => $contactId, ':org_id' => $orgId]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);

        // Dispatch contact.updated or contact.created event
        WebhookService::dispatch('contact.created', [
            'contact_id' => $contactId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'source' => $source,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $orgId);

        echo json_encode([
            'success' => true,
            'message' => 'Contact saved successfully.',
            'data' => $contact
        ]);
    } catch (Throwable $e) {
        error_log('V1 contacts POST error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to save contact.']);
    }
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed. Use GET or POST.']);
