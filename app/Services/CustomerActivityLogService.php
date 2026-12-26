<?php

declare(strict_types=1);

namespace App\Services;

use App\Logging\Logger;
use PDO;

class CustomerActivityLogService
{
    private const EXTRA_SENSITIVE_PATTERNS = [
        'otp',
        'code',
        'token',
        'secret',
        'password',
        'passwd',
        'signature',
        'api_key',
        'authorization',
        'cookie',
        'session_id',
        'file_path',
        'avatar_path',
        'logo_path',
    ];

    private const CATEGORY_PREFIXES = [
        'auth'          => ['auth.', 'user_signup'],
        'profile'       => ['profile.'],
        'workspace'     => ['organization_settings.'],
        'team'          => ['team.'],
        'security'      => ['security.'],
        'notifications' => ['notifications.'],
        'privacy'       => ['privacy.'],
        'billing'       => ['billing.'],
        'api'           => ['integrations.'],
        'channels'      => ['channels.'],
        'agents'        => ['agents.', 'bot.'],
        'automation'    => ['automation.'],
        'conversations' => ['conversation.'],
    ];

    /**
     * List immutable, tenant-scoped customer activity logs.
     * Strictly excludes Super Admin / internal system admin events and redacts secrets.
     */
    public static function listLogs(
        PDO $pdo,
        int $organizationId,
        array $filters = [],
        int $page = 1,
        int $limit = 25
    ): array {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $offset = ($page - 1) * $limit;

        $where = [
            'a.organization_id = :org_id',
            'a.action NOT LIKE "admin%"',
            'a.action NOT LIKE "system_%"',
        ];
        $params = [':org_id' => $organizationId];

        $category = strtolower(trim((string) ($filters['category'] ?? 'all')));
        if ($category !== '' && $category !== 'all' && isset(self::CATEGORY_PREFIXES[$category])) {
            $orParts = [];
            foreach (self::CATEGORY_PREFIXES[$category] as $idx => $prefix) {
                $ph = ':cat_prefix_' . $idx;
                $orParts[] = "a.action LIKE {$ph}";
                $params[$ph] = $prefix . '%';
            }
            $where[] = '(' . implode(' OR ', $orParts) . ')';
        }

        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '') {
            $where[] = 'a.action = :action_exact';
            $params[':action_exact'] = $action;
        }

        $actorUserId = isset($filters['user_id']) ? (int) $filters['user_id'] : 0;
        if ($actorUserId > 0) {
            $where[] = 'a.user_id = :actor_user_id';
            $params[':actor_user_id'] = $actorUserId;
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $dateFrom)) {
            $where[] = 'a.created_at >= :date_from';
            $params[':date_from'] = substr($dateFrom, 0, 10) . ' 00:00:00';
        }

        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $dateTo)) {
            $where[] = 'a.created_at <= :date_to';
            $params[':date_to'] = substr($dateTo, 0, 10) . ' 23:59:59';
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(a.action LIKE :search_a OR a.resource_type LIKE :search_r OR u.name LIKE :search_un OR u.email LIKE :search_ue)';
            $like = '%' . $search . '%';
            $params[':search_a'] = $like;
            $params[':search_r'] = $like;
            $params[':search_un'] = $like;
            $params[':search_ue'] = $like;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id
            WHERE {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $rowsStmt = $pdo->prepare("
            SELECT
                a.id,
                a.organization_id,
                a.user_id,
                a.action,
                a.resource_type,
                a.resource_id,
                a.metadata,
                a.ip_address,
                a.created_at,
                u.name AS actor_name,
                u.email AS actor_email
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id
            WHERE {$whereSql}
            ORDER BY a.id DESC
            LIMIT {$limit} OFFSET {$offset}
        ");
        $rowsStmt->execute($params);
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        $logs = [];
        foreach ($rows as $row) {
            $meta = [];
            if (!empty($row['metadata']) && is_string($row['metadata'])) {
                $decoded = json_decode($row['metadata'], true);
                if (is_array($decoded)) {
                    $meta = self::sanitizeMetadata($decoded);
                }
            }
            $logs[] = [
                'id' => (int) $row['id'],
                'organization_id' => (int) $row['organization_id'],
                'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'actor_name' => $row['actor_name'] ?: 'System',
                'actor_email' => $row['actor_email'] ?: null,
                'category' => self::classifyCategory((string) $row['action']),
                'action' => (string) $row['action'],
                'resource_type' => $row['resource_type'] ?: null,
                'resource_id' => $row['resource_id'] !== null ? (int) $row['resource_id'] : null,
                'metadata' => $meta,
                'ip_address' => (string) ($row['ip_address'] ?? ''),
                'created_at' => (string) $row['created_at'],
            ];
        }

        // Available distinct customer actions for this org (never admin%)
        $actionsStmt = $pdo->prepare('
            SELECT DISTINCT action
            FROM audit_logs
            WHERE organization_id = :org_id
              AND action NOT LIKE "admin%"
              AND action NOT LIKE "system_%"
            ORDER BY action ASC
            LIMIT 100
        ');
        $actionsStmt->execute([':org_id' => $organizationId]);
        $distinctActions = $actionsStmt->fetchAll(PDO::FETCH_COLUMN);

        return [
            'logs' => $logs,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) ceil($total / $limit),
            ],
            'available_categories' => array_keys(self::CATEGORY_PREFIXES),
            'distinct_actions' => $distinctActions,
        ];
    }

    public static function sanitizeMetadata(mixed $data): mixed
    {
        $redacted = Logger::redact($data);
        if (!is_array($redacted)) {
            return $redacted;
        }
        $clean = [];
        foreach ($redacted as $key => $value) {
            $lk = strtolower((string) $key);
            $matched = false;
            foreach (self::EXTRA_SENSITIVE_PATTERNS as $pattern) {
                if (str_contains($lk, $pattern)) {
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                $clean[$key] = '***REDACTED***';
            } elseif (is_array($value)) {
                $clean[$key] = self::sanitizeMetadata($value);
            } else {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    private static function classifyCategory(string $action): string
    {
        foreach (self::CATEGORY_PREFIXES as $category => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $category;
                }
            }
        }
        return 'general';
    }
}
