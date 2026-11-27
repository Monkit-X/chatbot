<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\SaaSAuth;
use App\Logging\Logger;
use Exception;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

class SecurityPrivacyService
{
    private const EXPORT_STORAGE_DIR = __DIR__ . '/../../storage/exports';

    /**
     * List tracked sessions for the authenticated user within the current workspace.
     */
    public static function getUserSessions(PDO $pdo, int $userId, int $organizationId, ?string $currentSessionIdHash = null): array
    {
        $stmt = $pdo->prepare('
            SELECT id, session_id_hash, ip_address, user_agent, device_label, is_revoked, revoked_at, last_active_at, expires_at, created_at
            FROM user_sessions
            WHERE user_id = :user_id
              AND organization_id = :org_id
            ORDER BY is_revoked ASC, last_active_at DESC, id DESC
            LIMIT 50
        ');
        $stmt->execute([
            ':user_id' => $userId,
            ':org_id' => $organizationId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sessions = [];
        foreach ($rows as $row) {
            $isCurrent = false;
            if ($currentSessionIdHash && !empty($row['session_id_hash'])) {
                $isCurrent = hash_equals($currentSessionIdHash, (string) $row['session_id_hash']);
            }
            $sessions[] = [
                'id' => (int) $row['id'],
                'ip_address' => (string) ($row['ip_address'] ?? ''),
                'device_label' => (string) ($row['device_label'] ?? 'Web Browser'),
                'user_agent' => mb_substr((string) ($row['user_agent'] ?? ''), 0, 200),
                'is_current' => $isCurrent,
                'is_revoked' => (bool) $row['is_revoked'],
                'revoked_at' => $row['revoked_at'] ?: null,
                'last_active_at' => $row['last_active_at'],
                'expires_at' => $row['expires_at'] ?: null,
                'created_at' => $row['created_at'],
            ];
        }

        return $sessions;
    }

    /**
     * Revoke a single tracked session belonging strictly to the authenticated user & organization.
     */
    public static function revokeSingleSession(
        PDO $pdo,
        int $userId,
        int $organizationId,
        int $sessionRecordId,
        ?string $currentSessionIdHash = null
    ): array {
        if ($sessionRecordId <= 0) {
            throw new InvalidArgumentException('Valid session_id is required.');
        }

        $stmt = $pdo->prepare('
            SELECT id, session_id_hash, is_revoked, device_label, ip_address
            FROM user_sessions
            WHERE id = :id AND user_id = :user_id AND organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([
            ':id' => $sessionRecordId,
            ':user_id' => $userId,
            ':org_id' => $organizationId,
        ]);
        $sessionRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sessionRow) {
            throw new RuntimeException('Session not found.');
        }

        $isCurrent = $currentSessionIdHash && !empty($sessionRow['session_id_hash'])
            && hash_equals($currentSessionIdHash, (string) $sessionRow['session_id_hash']);

        $upd = $pdo->prepare('
            UPDATE user_sessions
            SET is_revoked = 1, revoked_at = COALESCE(revoked_at, NOW())
            WHERE id = :id AND user_id = :user_id AND organization_id = :org_id
        ');
        $upd->execute([
            ':id' => $sessionRecordId,
            ':user_id' => $userId,
            ':org_id' => $organizationId,
        ]);

        SettingsService::logAudit($pdo, $organizationId, $userId, 'security.session_revoked', 'user_sessions', $sessionRecordId, [
            'device_label' => $sessionRow['device_label'] ?? null,
            'is_current_session' => $isCurrent,
        ]);

        return [
            'revoked_session_id' => $sessionRecordId,
            'logged_out_current' => $isCurrent,
        ];
    }

    /**
     * Get paginated login history strictly for the authenticated user.
     */
    public static function getLoginHistory(PDO $pdo, int $userId, int $organizationId, int $page = 1, int $limit = 25): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $offset = ($page - 1) * $limit;

        $countStmt = $pdo->prepare('
            SELECT COUNT(*)
            FROM login_history
            WHERE user_id = :user_id AND (organization_id = :org_id OR organization_id IS NULL)
        ');
        $countStmt->execute([':user_id' => $userId, ':org_id' => $organizationId]);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $pdo->prepare("
            SELECT id, status, failure_reason, auth_method, ip_address, device_label, user_agent, created_at
            FROM login_history
            WHERE user_id = :user_id AND (organization_id = :org_id OR organization_id IS NULL)
            ORDER BY id DESC
            LIMIT {$limit} OFFSET {$offset}
        ");
        $stmt->execute([':user_id' => $userId, ':org_id' => $organizationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'history' => array_map(static function (array $r): array {
                return [
                    'id' => (int) $r['id'],
                    'status' => (string) $r['status'],
                    'failure_reason' => $r['failure_reason'] ?: null,
                    'auth_method' => (string) $r['auth_method'],
                    'ip_address' => (string) ($r['ip_address'] ?? ''),
                    'device_label' => (string) ($r['device_label'] ?? 'Web Browser'),
                    'user_agent' => mb_substr((string) ($r['user_agent'] ?? ''), 0, 200),
                    'created_at' => (string) $r['created_at'],
                ];
            }, $rows),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ];
    }

    /**
     * List customer-scoped security events (strictly excludes Super Admin events).
     */
    public static function getSecurityEvents(
        PDO $pdo,
        int $userId,
        int $organizationId,
        bool $canViewOrgSecurity,
        string $scope = 'personal',
        int $page = 1,
        int $limit = 25
    ): array {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $offset = ($page - 1) * $limit;

        $useOrgScope = ($scope === 'organization' && $canViewOrgSecurity);

        $where = 'a.organization_id = :org_id
            AND a.action NOT LIKE "admin%"
            AND a.action NOT LIKE "system_%"
            AND (a.action LIKE "security.%" OR a.action LIKE "profile.email%" OR a.action LIKE "profile.phone%" OR a.action LIKE "auth.%" OR a.action LIKE "privacy.%")';
        $params = [':org_id' => $organizationId];

        if (!$useOrgScope) {
            $where .= ' AND a.user_id = :user_id';
            $params[':user_id'] = $userId;
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $pdo->prepare("
            SELECT a.id, a.user_id, a.action, a.resource_type, a.resource_id, a.metadata, a.ip_address, a.created_at,
                   u.name AS user_name, u.email AS user_email
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id
            WHERE {$where}
            ORDER BY a.id DESC
            LIMIT {$limit} OFFSET {$offset}
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $events = [];
        foreach ($rows as $row) {
            $meta = [];
            if (!empty($row['metadata']) && is_string($row['metadata'])) {
                $decoded = json_decode($row['metadata'], true);
                if (is_array($decoded)) {
                    $meta = CustomerActivityLogService::sanitizeMetadata($decoded);
                }
            }
            $events[] = [
                'id' => (int) $row['id'],
                'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'user_name' => $row['user_name'] ?? null,
                'user_email' => $row['user_email'] ?? null,
                'action' => (string) $row['action'],
                'resource_type' => $row['resource_type'] ?? null,
                'resource_id' => $row['resource_id'] !== null ? (int) $row['resource_id'] : null,
                'metadata' => $meta,
                'ip_address' => (string) ($row['ip_address'] ?? ''),
                'created_at' => (string) $row['created_at'],
            ];
        }

        return [
            'scope' => $useOrgScope ? 'organization' : 'personal',
            'events' => $events,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ];
    }

    /**
     * List data export requests scoped cleanly to tenant and requester permissions.
     */
    public static function listExports(PDO $pdo, int $userId, int $organizationId, bool $canManageOrgPrivacy): array
    {
        $sql = '
            SELECT der.id, der.organization_id, der.requested_by_user_id, der.scope, der.format,
                   der.include_sections, der.status, der.file_size_bytes, der.checksum_sha256,
                   der.expires_at, der.downloaded_at, der.created_at, u.name AS requester_name, u.email AS requester_email
            FROM data_export_requests der
            LEFT JOIN users u ON u.id = der.requested_by_user_id
            WHERE der.organization_id = :org_id
        ';
        $params = [':org_id' => $organizationId];
        if (!$canManageOrgPrivacy) {
            $sql .= ' AND der.requested_by_user_id = :user_id AND der.scope = "personal"';
            $params[':user_id'] = $userId;
        }
        $sql .= ' ORDER BY der.id DESC LIMIT 30';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $isExpired = !empty($row['expires_at']) && strtotime((string) $row['expires_at']) <= time();
            $status = ($row['status'] === 'completed' && $isExpired) ? 'expired' : (string) $row['status'];
            $sections = [];
            if (!empty($row['include_sections']) && is_string($row['include_sections'])) {
                $decoded = json_decode($row['include_sections'], true);
                if (is_array($decoded)) {
                    $sections = $decoded;
                }
            }
            return [
                'id' => (int) $row['id'],
                'scope' => (string) $row['scope'],
                'format' => (string) $row['format'],
                'include_sections' => $sections,
                'status' => $status,
                'file_size_bytes' => $row['file_size_bytes'] !== null ? (int) $row['file_size_bytes'] : null,
                'checksum_sha256' => $row['checksum_sha256'] ?: null,
                'download_url' => $status === 'completed' ? '/api/settings/privacy/download-export.php?id=' . (int) $row['id'] : null,
                'expires_at' => $row['expires_at'] ?: null,
                'downloaded_at' => $row['downloaded_at'] ?: null,
                'created_at' => (string) $row['created_at'],
                'requester_name' => $row['requester_name'] ?? null,
                'requester_email' => $row['requester_email'] ?? null,
            ];
        }, $rows);
    }

    /**
     * Create and generate a sanitized customer data export bundle outside webroot.
     */
    public static function createExport(
        PDO $pdo,
        int $userId,
        int $organizationId,
        string $scope,
        array $requestedSections,
        bool $canManageOrgPrivacy
    ): array {
        $scope = strtolower(trim($scope));
        if (!in_array($scope, ['personal', 'workspace'], true)) {
            throw new InvalidArgumentException('Export scope must be personal or workspace.');
        }
        if ($scope === 'workspace' && !$canManageOrgPrivacy) {
            throw new RuntimeException('Permission denied. Workspace export requires privacy.manage permission.');
        }

        $allowedPersonal = ['profile', 'notification_preferences', 'login_history', 'sessions', 'activity'];
        $allowedWorkspace = ['organization', 'team', 'agents', 'contacts', 'leads', 'activity'];
        $allowed = $scope === 'workspace' ? $allowedWorkspace : $allowedPersonal;

        $sections = array_values(array_intersect($allowed, array_map('strval', $requestedSections)));
        if (empty($sections)) {
            $sections = $allowed;
        }

        $stmtInsert = $pdo->prepare('
            INSERT INTO data_export_requests (
                organization_id, requested_by_user_id, scope, format, include_sections, status, expires_at
            ) VALUES (
                :org_id, :user_id, :scope, "json", :sections, "processing", DATE_ADD(NOW(), INTERVAL 7 DAY)
            )
        ');
        $stmtInsert->execute([
            ':org_id' => $organizationId,
            ':user_id' => $userId,
            ':scope' => $scope,
            ':sections' => json_encode($sections),
        ]);
        $exportId = (int) $pdo->lastInsertId();

        try {
            $bundle = self::buildSanitizedExportBundle($pdo, $userId, $organizationId, $scope, $sections);
            $jsonContent = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($jsonContent === false) {
                throw new RuntimeException('Failed to serialize export data.');
            }

            $orgDir = self::EXPORT_STORAGE_DIR . '/' . $organizationId;
            if (!is_dir($orgDir) && !@mkdir($orgDir, 0750, true) && !is_dir($orgDir)) {
                throw new RuntimeException('Unable to initialize export storage directory.');
            }
            @chmod($orgDir, 0750);

            $relPath = $organizationId . '/export_' . $exportId . '_' . bin2hex(random_bytes(8)) . '.json';
            $absPath = self::EXPORT_STORAGE_DIR . '/' . $relPath;
            if (@file_put_contents($absPath, $jsonContent, LOCK_EX) === false) {
                throw new RuntimeException('Failed to write export file.');
            }
            @chmod($absPath, 0640);

            $sizeBytes = strlen($jsonContent);
            $checksum = hash('sha256', $jsonContent);

            $stmtDone = $pdo->prepare('
                UPDATE data_export_requests
                SET status = "completed", file_path = :file_path, file_size_bytes = :size_bytes, checksum_sha256 = :checksum
                WHERE id = :id
            ');
            $stmtDone->execute([
                ':file_path' => $relPath,
                ':size_bytes' => $sizeBytes,
                ':checksum' => $checksum,
                ':id' => $exportId,
            ]);

            SettingsService::logAudit($pdo, $organizationId, $userId, 'privacy.export_requested', 'data_export_requests', $exportId, [
                'scope' => $scope,
                'sections' => $sections,
                'size_bytes' => $sizeBytes,
            ]);
        } catch (Throwable $e) {
            $pdo->prepare('UPDATE data_export_requests SET status = "failed", error_message = :err WHERE id = :id')
                ->execute([':err' => mb_substr($e->getMessage(), 0, 500), ':id' => $exportId]);
            throw $e;
        }

        $exports = self::listExports($pdo, $userId, $organizationId, $canManageOrgPrivacy);
        foreach ($exports as $item) {
            if ($item['id'] === $exportId) {
                return $item;
            }
        }
        throw new RuntimeException('Export created but could not be loaded.');
    }

    /**
     * Resolve authorized export file for download.
     */
    public static function getExportForDownload(
        PDO $pdo,
        int $exportId,
        int $userId,
        int $organizationId,
        bool $canManageOrgPrivacy
    ): array {
        $stmt = $pdo->prepare('
            SELECT id, organization_id, requested_by_user_id, scope, status, file_path, expires_at
            FROM data_export_requests
            WHERE id = :id AND organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':id' => $exportId, ':org_id' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException('Export request not found.');
        }

        if ($row['scope'] === 'workspace') {
            if (!$canManageOrgPrivacy) {
                throw new RuntimeException('Permission denied to download workspace export.');
            }
        } elseif ((int) $row['requested_by_user_id'] !== $userId) {
            throw new RuntimeException('Permission denied to download another user personal export.');
        }

        if ($row['status'] !== 'completed' || empty($row['file_path'])) {
            throw new InvalidArgumentException('Export bundle is not ready for download.');
        }
        if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) <= time()) {
            $pdo->prepare('UPDATE data_export_requests SET status = "expired" WHERE id = ?')->execute([$exportId]);
            throw new InvalidArgumentException('Export link has expired.');
        }

        $baseReal = realpath(self::EXPORT_STORAGE_DIR);
        $fileReal = realpath(self::EXPORT_STORAGE_DIR . '/' . ltrim((string) $row['file_path'], '/'));
        if (!$baseReal || !$fileReal || !str_starts_with($fileReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($fileReal)) {
            throw new RuntimeException('Export file is unavailable.');
        }

        $pdo->prepare('UPDATE data_export_requests SET downloaded_at = NOW() WHERE id = ?')->execute([$exportId]);
        SettingsService::logAudit($pdo, $organizationId, $userId, 'privacy.export_downloaded', 'data_export_requests', $exportId, [
            'scope' => $row['scope'],
        ]);

        return [
            'file_path' => $fileReal,
            'download_name' => 'monkitx_' . $row['scope'] . '_export_' . $exportId . '.json',
        ];
    }

    /**
     * List non-destructive deletion requests scoped cleanly.
     */
    public static function listDeletionRequests(PDO $pdo, int $userId, int $organizationId, bool $isOwnerOrAdmin): array
    {
        $sql = '
            SELECT adr.id, adr.organization_id, adr.requested_by_user_id, adr.scope, adr.target_user_id,
                   adr.status, adr.reason, adr.cooling_off_ends_at, adr.reviewed_at, adr.review_notes, adr.created_at,
                   u.name AS requester_name, u.email AS requester_email
            FROM account_deletion_requests adr
            LEFT JOIN users u ON u.id = adr.requested_by_user_id
            WHERE adr.organization_id = :org_id
        ';
        $params = [':org_id' => $organizationId];
        if (!$isOwnerOrAdmin) {
            $sql .= ' AND adr.requested_by_user_id = :user_id AND adr.scope = "user_account"';
            $params[':user_id'] = $userId;
        }
        $sql .= ' ORDER BY adr.id DESC LIMIT 20';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Create a non-destructive customer account or workspace deletion request.
     * Never deletes organization rows or financial billing records.
     */
    public static function createDeletionRequest(
        PDO $pdo,
        int $userId,
        int $organizationId,
        int $roleId,
        string $scope,
        string $confirmationPhrase,
        string $currentPassword,
        ?string $reason
    ): array {
        $scope = strtolower(trim($scope));
        if (!in_array($scope, ['user_account', 'organization_workspace'], true)) {
            throw new InvalidArgumentException('Deletion scope must be user_account or organization_workspace.');
        }

        if (trim($confirmationPhrase) !== 'DELETE') {
            throw new InvalidArgumentException('Explicit confirmation text "DELETE" is required.');
        }

        // Verify password against user record
        $stmtUser = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmtUser->execute([$userId]);
        $pwHash = $stmtUser->fetchColumn();
        if (!$pwHash || $currentPassword === '' || !password_verify($currentPassword, (string) $pwHash)) {
            throw new InvalidArgumentException('Current password verification failed.');
        }

        $roleRank = TeamService::getRoleRank($pdo, $roleId);

        if ($scope === 'organization_workspace') {
            if ($roleRank < 100 && $roleId !== 1) {
                throw new RuntimeException('Only an organization Owner can request workspace deletion.');
            }
            if ($organizationId === 1) {
                throw new RuntimeException('The root platform organization cannot be deleted.');
            }
        } else {
            // Check Last Owner rule if requesting personal account deletion
            $impact = TeamService::getMemberImpact($pdo, $organizationId, $userId);
            if (!empty($impact['is_last_owner'])) {
                throw new InvalidArgumentException('You are the last remaining Owner. Transfer ownership or request organization_workspace deletion instead.');
            }
        }

        $stmtDup = $pdo->prepare('
            SELECT id FROM account_deletion_requests
            WHERE organization_id = :org_id
              AND scope = :scope
              AND (:scope_check = "organization_workspace" OR requested_by_user_id = :user_id)
              AND status IN ("pending", "under_review")
            LIMIT 1
        ');
        $stmtDup->execute([
            ':org_id' => $organizationId,
            ':scope' => $scope,
            ':scope_check' => $scope,
            ':user_id' => $userId,
        ]);
        if ($stmtDup->fetchColumn()) {
            throw new InvalidArgumentException('An active deletion request for this scope is already pending.');
        }

        $cleanReason = $reason !== null ? mb_substr(trim($reason), 0, 1000) : null;

        $stmtInsert = $pdo->prepare('
            INSERT INTO account_deletion_requests (
                organization_id, requested_by_user_id, scope, target_user_id, status, reason, confirmation_verified, cooling_off_ends_at
            ) VALUES (
                :org_id, :user_id, :scope, :target_user_id, "pending", :reason, 1, DATE_ADD(NOW(), INTERVAL 72 HOUR)
            )
        ');
        $stmtInsert->execute([
            ':org_id' => $organizationId,
            ':user_id' => $userId,
            ':scope' => $scope,
            ':target_user_id' => $scope === 'user_account' ? $userId : null,
            ':reason' => $cleanReason !== '' ? $cleanReason : null,
        ]);
        $reqId = (int) $pdo->lastInsertId();

        SettingsService::logAudit($pdo, $organizationId, $userId, 'privacy.deletion_requested', 'account_deletion_requests', $reqId, [
            'scope' => $scope,
            'non_destructive_queued' => true,
        ]);

        $stmtOut = $pdo->prepare('SELECT * FROM account_deletion_requests WHERE id = ? LIMIT 1');
        $stmtOut->execute([$reqId]);
        return $stmtOut->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Cancel a pending customer deletion request cleanly.
     */
    public static function cancelDeletionRequest(
        PDO $pdo,
        int $requestId,
        int $userId,
        int $organizationId,
        bool $isOwner
    ): array {
        $stmt = $pdo->prepare('
            SELECT id, organization_id, requested_by_user_id, scope, status
            FROM account_deletion_requests
            WHERE id = :id AND organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':id' => $requestId, ':org_id' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException('Deletion request not found.');
        }
        if ($row['scope'] === 'organization_workspace' && !$isOwner) {
            throw new RuntimeException('Only an organization Owner can cancel a workspace deletion request.');
        }
        if ($row['scope'] === 'user_account' && (int) $row['requested_by_user_id'] !== $userId && !$isOwner) {
            throw new RuntimeException('Permission denied.');
        }
        if (!in_array($row['status'], ['pending', 'under_review'], true)) {
            throw new InvalidArgumentException('Only pending deletion requests can be cancelled.');
        }

        $pdo->prepare('UPDATE account_deletion_requests SET status = "cancelled", updated_at = NOW() WHERE id = ?')
            ->execute([$requestId]);

        SettingsService::logAudit($pdo, $organizationId, $userId, 'privacy.deletion_cancelled', 'account_deletion_requests', $requestId, [
            'scope' => $row['scope'],
        ]);

        $stmtOut = $pdo->prepare('SELECT * FROM account_deletion_requests WHERE id = ? LIMIT 1');
        $stmtOut->execute([$requestId]);
        return $stmtOut->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private static function buildSanitizedExportBundle(
        PDO $pdo,
        int $userId,
        int $organizationId,
        string $scope,
        array $sections
    ): array {
        $bundle = [
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'scope' => $scope,
            'organization_id' => $organizationId,
            'sections' => [],
        ];

        if (in_array('profile', $sections, true)) {
            $bundle['sections']['profile'] = SettingsService::getProfile($pdo, $userId, $organizationId);
        }

        if (in_array('notification_preferences', $sections, true)) {
            $bundle['sections']['notification_preferences'] = NotificationPreferenceService::getPreferences($pdo, $userId, $organizationId);
        }

        if (in_array('sessions', $sections, true)) {
            $bundle['sections']['sessions'] = self::getUserSessions($pdo, $userId, $organizationId);
        }

        if (in_array('login_history', $sections, true)) {
            $bundle['sections']['login_history'] = self::getLoginHistory($pdo, $userId, $organizationId, 1, 100)['history'];
        }

        if ($scope === 'workspace') {
            if (in_array('organization', $sections, true)) {
                $bundle['sections']['organization'] = SettingsService::getOrganizationSettings($pdo, $organizationId);
            }
            if (in_array('team', $sections, true)) {
                $bundle['sections']['team'] = TeamService::getMembers($pdo, $organizationId);
            }
            if (in_array('agents', $sections, true)) {
                $stmtAgents = $pdo->prepare('SELECT id, name, description, type, status, model, language, created_at FROM bots WHERE organization_id = ? ORDER BY id ASC');
                $stmtAgents->execute([$organizationId]);
                $bundle['sections']['agents'] = $stmtAgents->fetchAll(PDO::FETCH_ASSOC);
            }
            if (in_array('contacts', $sections, true)) {
                $stmtContacts = $pdo->prepare('SELECT id, name, email, phone, company, source, tags, created_at FROM contacts WHERE organization_id = ? ORDER BY id DESC LIMIT 1000');
                $stmtContacts->execute([$organizationId]);
                $bundle['sections']['contacts'] = $stmtContacts->fetchAll(PDO::FETCH_ASSOC);
            }
            if (in_array('leads', $sections, true)) {
                $stmtLeads = $pdo->prepare('SELECT l.id, l.name, l.email, l.phone, l.status, l.lead_score, l.created_at FROM leads l INNER JOIN bots b ON b.id = l.bot_id WHERE b.organization_id = ? ORDER BY l.id DESC LIMIT 1000');
                $stmtLeads->execute([$organizationId]);
                $bundle['sections']['leads'] = $stmtLeads->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        if (in_array('activity', $sections, true)) {
            $filters = $scope === 'personal' ? ['user_id' => $userId] : [];
            $bundle['sections']['activity'] = CustomerActivityLogService::listLogs($pdo, $organizationId, $filters, 1, 100)['logs'];
        }

        return Logger::redact($bundle);
    }
}
