<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();
SaaSAuth::requirePermission('leads.view');

header('Content-Type: application/json; charset=utf-8');

try {

    $db = Database::getConnection();

    $organizationId = SaaSAuth::organizationId();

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
        'PROPOSAL',
        'CONVERTED',
        'LOST'
    ];

    if (
        $status !== '' &&
        !in_array($status, $allowedStatuses, true)
    ) {
        http_response_code(422);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid lead status',
            'allowed_statuses' => $allowedStatuses
        ]);

        exit;
    }

    /*
     * Optional assigned-user filter.
     * Empty value means all assignees.
     */
    $assignedUserId = filter_var(
        $_GET['assigned_user_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$assignedUserId || $assignedUserId < 1) {
        $assignedUserId = null;
    }

    /*
     * Optional search filter.
     */
    $search = trim(
        (string)($_GET['search'] ?? '')
    );

    /*
     * Organization -> Bot boundary.
     */
    $where = [
        'b.organization_id = :organization_id'
    ];

    $params = [
        ':organization_id' => $organizationId
    ];

    if ($botId !== null) {
        $where[] = 'l.bot_id = :bot_id';
        $params[':bot_id'] = $botId;
    }

    if ($status !== '') {
        $where[] = 'l.status = :status';
        $params[':status'] = $status;
    }

    if ($assignedUserId !== null) {
        $where[] = 'l.assigned_user_id = :assigned_user_id';
        $params[':assigned_user_id'] = $assignedUserId;
    }

    /*
     * Optional source filter.
     */
    $source = trim((string)($_GET['source'] ?? ''));
    if ($source !== '' && strtolower($source) !== 'all') {
        $sourceLower = strtolower($source);
        if ($sourceLower === 'website' || $sourceLower === 'widget') {
            $where[] = '(JSON_UNQUOTE(JSON_EXTRACT(l.metadata, "$.source")) IN ("widget", "website") OR c.source IN ("widget", "website") OR l.metadata LIKE "%widget%" OR l.metadata LIKE "%website%")';
        } else {
            $where[] = '(JSON_UNQUOTE(JSON_EXTRACT(l.metadata, "$.source")) LIKE :source_exact OR c.source LIKE :source_c OR l.metadata LIKE :source_meta)';
            $params[':source_exact'] = '%' . $sourceLower . '%';
            $params[':source_c'] = '%' . $sourceLower . '%';
            $params[':source_meta'] = '%' . $sourceLower . '%';
        }
    }

    if ($search !== '') {
        $where[] = "(
            l.name LIKE :search_name
            OR l.email LIKE :search_email
            OR l.phone LIKE :search_phone
            OR b.name LIKE :search_bot
            OR l.status LIKE :search_status
            OR l.metadata LIKE :search_metadata
        )";

        $searchValue = '%' . $search . '%';

        $params[':search_name'] = $searchValue;
        $params[':search_email'] = $searchValue;
        $params[':search_phone'] = $searchValue;
        $params[':search_bot'] = $searchValue;
        $params[':search_status'] = $searchValue;
        $params[':search_metadata'] = $searchValue;
    }

    $whereSql = implode(
        ' AND ',
        $where
    );

    /*
     * Total matching leads.
     */
    $countSql = "
        SELECT COUNT(*)
        FROM leads l
        INNER JOIN bots b
            ON b.id = l.bot_id
        LEFT JOIN contacts c
            ON c.id = l.contact_id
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
            l.contact_id,
            b.name AS bot_name,
            b.slug AS bot_slug,
            l.conversation_id,
            l.name,
            l.email,
            l.phone,
            l.lead_score,
            l.status,
            l.assigned_user_id,
            u.name AS assignee_name,
            u.email AS assignee_email,
            c.source AS contact_source,
            l.metadata,
            l.created_at
        FROM leads l
        INNER JOIN bots b
            ON b.id = l.bot_id
        LEFT JOIN contacts c
            ON c.id = l.contact_id
        LEFT JOIN users u
            ON u.id = l.assigned_user_id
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

    $leads = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    /*
     * Decode metadata JSON.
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
        ? (int)ceil(
            $total / $perPage
        )
        : 0;

    /*
     * Calculate pipeline stage counts for this customer's organization.
     * Respects optional bot_id filter if the customer selected a specific agent.
     */
    $pipelineWhere = ['b.organization_id = :pipeline_org_id'];
    $pipelineParams = [':pipeline_org_id' => $organizationId];
    if ($botId !== null) {
        $pipelineWhere[] = 'l.bot_id = :pipeline_bot_id';
        $pipelineParams[':pipeline_bot_id'] = $botId;
    }
    $pipelineWhereSql = implode(' AND ', $pipelineWhere);

    $pipelineSql = "
        SELECT
            SUM(CASE WHEN UPPER(l.status) = 'NEW' THEN 1 ELSE 0 END) AS total_new,
            SUM(CASE WHEN UPPER(l.status) = 'CONTACTED' THEN 1 ELSE 0 END) AS total_contacted,
            SUM(CASE WHEN UPPER(l.status) = 'QUALIFIED' THEN 1 ELSE 0 END) AS total_qualified,
            SUM(CASE WHEN UPPER(l.status) = 'PROPOSAL' THEN 1 ELSE 0 END) AS total_proposal,
            SUM(CASE WHEN UPPER(l.status) = 'CONVERTED' THEN 1 ELSE 0 END) AS total_converted,
            SUM(CASE WHEN UPPER(l.status) = 'LOST' THEN 1 ELSE 0 END) AS total_lost,
            COUNT(l.id) AS total_pipeline_leads
        FROM leads l
        INNER JOIN bots b
            ON b.id = l.bot_id
        WHERE {$pipelineWhereSql}
    ";

    $pipelineStmt = $db->prepare($pipelineSql);
    $pipelineStmt->execute($pipelineParams);
    $pipelineCounts = $pipelineStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $pipeline = [
        'new' => (int)($pipelineCounts['total_new'] ?? 0),
        'contacted' => (int)($pipelineCounts['total_contacted'] ?? 0),
        'qualified' => (int)($pipelineCounts['total_qualified'] ?? 0),
        'proposal' => (int)($pipelineCounts['total_proposal'] ?? 0),
        'converted' => (int)($pipelineCounts['total_converted'] ?? 0),
        'lost' => (int)($pipelineCounts['total_lost'] ?? 0),
        'total' => (int)($pipelineCounts['total_pipeline_leads'] ?? 0)
    ];

    echo json_encode([
        'success' => true,
        'leads' => $leads,
        'pipeline' => $pipeline,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages
        ],
        'allowed_statuses' => $allowedStatuses
    ]);

} catch (Throwable $e) {

    error_log(
        'SaaS lead list error: ' .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to load leads.'
    ]);
}


