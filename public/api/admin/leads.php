<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../../app/Database/Database.php';

use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();

    $adminId = AdminAuth::adminId();

    if ($adminId < 1) {
        http_response_code(401);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid admin session'
        ]);

        exit;
    }

    /*
     * Pagination
     */
    $page = filter_var(
        $_GET['page'] ?? 1,
        FILTER_VALIDATE_INT
    );

    $perPage = filter_var(
        $_GET['per_page'] ?? 20,
        FILTER_VALIDATE_INT
    );

    if (!$page || $page < 1) {
        $page = 1;
    }

    if (!$perPage || $perPage < 1) {
        $perPage = 20;
    }

    /*
     * Prevent excessively large requests.
     */
    $perPage = min($perPage, 100);

    $offset = ($page - 1) * $perPage;

    /*
     * Optional bot filter.
     */
    $botId = filter_var(
        $_GET['bot_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$botId || $botId < 1) {
        $botId = null;
    }

    /*
     * Optional status filter.
     */
    $status = strtoupper(
        trim((string)($_GET['status'] ?? ''))
    );

    $allowedStatuses = [
        'NEW',
        'CONTACTED',
        'QUALIFIED',
        'CONVERTED',
        'LOST'
    ];

    if ($status !== '' && !in_array($status, $allowedStatuses, true)) {
        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid lead status',
            'allowed_statuses' => $allowedStatuses
        ]);

        exit;
    }

    /*
     * Build the tenant-safe WHERE clause.
     *
     * The admin can only see leads belonging to
     * bots assigned through admin_bots.
     */
    $where = [
        'ab.admin_id = :admin_id'
    ];

    $params = [
        ':admin_id' => $adminId
    ];

    if ($botId !== null) {
        $where[] = 'l.bot_id = :bot_id';
        $params[':bot_id'] = $botId;
    }

    if ($status !== '') {
        $where[] = 'l.status = :status';
        $params[':status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    /*
     * Total matching leads.
     */
    $countSql = "
        SELECT COUNT(*)
        FROM leads l
        INNER JOIN admin_bots ab
            ON ab.bot_id = l.bot_id
        WHERE {$whereSql}
    ";

    $stmt = $db->prepare($countSql);
    $stmt->execute($params);

    $total = (int)$stmt->fetchColumn();

    /*
     * Lead records.
     */
    $sql = "
        SELECT
            l.id,
            l.bot_id,
            b.name AS bot_name,
            b.slug AS bot_slug,
            l.conversation_id,
            l.name,
            l.email,
            l.phone,
            l.status,
            l.metadata,
            l.created_at
        FROM leads l
        INNER JOIN admin_bots ab
            ON ab.bot_id = l.bot_id
        INNER JOIN bots b
            ON b.id = l.bot_id
        WHERE {$whereSql}
        ORDER BY l.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $db->prepare($sql);

    foreach ($params as $key => $value) {
        $stmt->bindValue(
            $key,
            $value,
            is_int($value)
                ? PDO::PARAM_INT
                : PDO::PARAM_STR
        );
    }

    $stmt->bindValue(
        ':limit',
        $perPage,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Decode metadata JSON for the frontend.
     */
    foreach ($leads as &$lead) {
        if (
            isset($lead['metadata']) &&
            is_string($lead['metadata']) &&
            $lead['metadata'] !== ''
        ) {
            $decoded = json_decode(
                $lead['metadata'],
                true
            );

            $lead['metadata'] =
                is_array($decoded)
                    ? $decoded
                    : null;
        }
    }

    unset($lead);

    $totalPages = $total > 0
        ? (int)ceil($total / $perPage)
        : 0;

    echo json_encode([
        'success' => true,
        'leads' => $leads,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages
        ]
    ]);

} catch (Throwable $e) {

    error_log(
        'Admin lead list error: ' .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to load leads.'
    ]);
}
