<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Config\Config;
use App\Services\MailService;
use DateTime;
use Exception;
use PDO;
use Throwable;

class TeamService
{
    /**
     * Resolve explicit role hierarchy rank (higher integer = higher privilege).
     */
    public static function getRoleRank(PDO $pdo, int $roleId): int
    {
        try {
            $stmt = $pdo->prepare('SELECT hierarchy_rank, name FROM roles WHERE id = ? LIMIT 1');
            $stmt->execute([$roleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && isset($row['hierarchy_rank'])) {
                return (int) $row['hierarchy_rank'];
            }
        } catch (Throwable $e) {
            // Fallback when hierarchy_rank column is unavailable
        }
        return match ($roleId) {
            1 => 100,
            2 => 80,
            3 => 60,
            6 => 50,
            4 => 40,
            7 => 30,
            5 => 10,
            default => 10,
        };
    }

    /**
     * Assert that actor role is allowed to invite/modify target role without privilege escalation.
     */
    private static function assertRoleHierarchyAllowed(PDO $pdo, int $actorRoleId, int $targetRoleId, string $context = 'assign'): void
    {
        $actorRank = self::getRoleRank($pdo, $actorRoleId);
        $targetRank = self::getRoleRank($pdo, $targetRoleId);

        // Only Owner (rank >= 100) may grant Owner (100) or Admin (80) roles
        if ($actorRank < 100 && $targetRank >= 80) {
            throw new Exception("Only an Owner can {$context} Owner or Admin roles.");
        }

        // Non-Owners cannot assign any role equal to or higher than their own rank
        if ($actorRank < 100 && $targetRank >= $actorRank) {
            throw new Exception("You cannot {$context} a role equal to or higher than your own.");
        }
    }

    /**
     * Get Team Overview metrics for an organization.
     */
    public static function getOverview(PDO $pdo, int $organizationId): array
    {
        // 1. Total & Active Members
        $stmt = $pdo->prepare('
            SELECT
                COUNT(om.id) AS total_members,
                COUNT(CASE WHEN u.status = "active" THEN 1 END) AS active_members,
                COUNT(CASE WHEN u.status = "inactive" THEN 1 END) AS inactive_members
            FROM organization_members om
            JOIN users u ON u.id = om.user_id
            WHERE om.organization_id = :org_id
        ');
        $stmt->execute([':org_id' => $organizationId]);
        $counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // 2. Pending Invitations
        $stmtInv = $pdo->prepare('
            SELECT COUNT(id) AS pending_invites
            FROM organization_invitations
            WHERE organization_id = :org_id
              AND status = "pending"
              AND expires_at > NOW()
        ');
        $stmtInv->execute([':org_id' => $organizationId]);
        $pendingInvites = (int) $stmtInv->fetchColumn();

        // 3. Members grouped by Role
        $stmtRoles = $pdo->prepare('
            SELECT
                r.id AS role_id,
                r.name AS role_name,
                COUNT(om.id) AS count
            FROM roles r
            LEFT JOIN organization_members om ON om.role_id = r.id AND om.organization_id = :org_id
            GROUP BY r.id, r.name
            ORDER BY r.id ASC
        ');
        $stmtRoles->execute([':org_id' => $organizationId]);
        $roleBreakdown = $stmtRoles->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total_members' => (int) ($counts['total_members'] ?? 0),
            'active_members' => (int) ($counts['active_members'] ?? 0),
            'inactive_members' => (int) ($counts['inactive_members'] ?? 0),
            'pending_invites' => $pendingInvites,
            'role_breakdown' => $roleBreakdown,'team_quota' => SubscriptionEntitlementService::canInviteTeamMember($pdo, $organizationId)
        ];
    }

    /**
     * Get list of team members with optional filters.
     */
    public static function getMembers(PDO $pdo, int $organizationId, array $filters = []): array
    {
        $where = ['om.organization_id = :org_id'];
        $params = [':org_id' => $organizationId];

        if (!empty($filters['search'])) {
            $where[] = '(u.name LIKE :search_name OR u.email LIKE :search_email)';
            $params[':search_name'] = '%' . trim((string) $filters['search']) . '%';
            $params[':search_email'] = '%' . trim((string) $filters['search']) . '%';
        }

        if (!empty($filters['role_id']) && (int) $filters['role_id'] > 0) {
            $where[] = 'om.role_id = :role_id';
            $params[':role_id'] = (int) $filters['role_id'];
        }

        if (!empty($filters['status']) && in_array($filters['status'], ['active', 'inactive', 'suspended'], true)) {
            $where[] = 'u.status = :status';
            $params[':status'] = $filters['status'];
        }

        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT
                om.id AS member_id,
                om.organization_id,
                om.created_at AS joined_at,
                om.is_available,
                om.max_active_chats,
                om.member_status,
                (
                    SELECT COUNT(*)
                    FROM conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    WHERE b.organization_id = om.organization_id
                      AND c.assigned_user_id = u.id
                      AND c.status = 'human'
                      AND c.deleted_at IS NULL
                ) AS active_human_chats,
                u.id AS user_id,
                u.name AS user_name,
                u.email,
                u.status AS user_status,
                u.last_login_at,
                r.id AS role_id,
                r.name AS role_name,
                r.description AS role_description
            FROM organization_members om
            JOIN users u ON u.id = om.user_id
            JOIN roles r ON r.id = om.role_id
            WHERE {$whereSql}
            ORDER BY r.id ASC, u.name ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $members = [];
        foreach ($rows as $row) {
            $maxActiveChats = $row['max_active_chats'] !== null ? max(0, (int) $row['max_active_chats']) : 10;
            $members[] = [
                'member_id' => (int) $row['member_id'],
                'user_id' => (int) $row['user_id'],
                'name' => $row['user_name'],
                'email' => $row['email'],
                'status' => $row['user_status'],
                'member_status' => (string) ($row['member_status'] ?? 'active'),
                'is_available' => (bool) ((int) ($row['is_available'] ?? 1)),
                'max_active_chats' => $maxActiveChats,
                'active_human_chats' => (int) ($row['active_human_chats'] ?? 0),
                'role_id' => (int) $row['role_id'],
                'role_name' => $row['role_name'],
                'role_description' => $row['role_description'],
                'last_login_at' => $row['last_login_at'],
                'joined_at' => $row['joined_at']
            ];
        }

        return $members;
    }

    /**
     * Get all roles with their assigned permissions.
     */
    public static function getRolesAndPermissions(PDO $pdo): array
    {
        // 1. All roles ordered by hierarchy rank descending (Owner -> Admin -> Manager -> Developer -> Agent -> Analyst -> Viewer)
        try {
            $stmtRoles = $pdo->query('SELECT id, name, description, hierarchy_rank FROM roles ORDER BY hierarchy_rank DESC, id ASC');
            $roles = $stmtRoles->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $stmtRoles = $pdo->query('SELECT id, name, description FROM roles ORDER BY id ASC');
            $roles = $stmtRoles->fetchAll(PDO::FETCH_ASSOC);
        }

        // 2. All permissions
        $stmtPerms = $pdo->query('SELECT id, permission_key, description FROM permissions ORDER BY id ASC');
        $allPermissions = $stmtPerms->fetchAll(PDO::FETCH_ASSOC);

        // 3. Role-Permission mappings
        $stmtMap = $pdo->query('
            SELECT rp.role_id, p.permission_key, p.description
            FROM role_permissions rp
            JOIN permissions p ON p.id = rp.permission_id
            ORDER BY rp.role_id, p.permission_key
        ');
        $mappings = $stmtMap->fetchAll(PDO::FETCH_ASSOC);

        $rolePermMap = [];
        foreach ($mappings as $m) {
            $rolePermMap[(int) $m['role_id']][] = [
                'key' => $m['permission_key'],
                'description' => $m['description']
            ];
        }

        $formattedRoles = [];
        foreach ($roles as $r) {
            $rId = (int) $r['id'];
            $perms = $rolePermMap[$rId] ?? [];
            $formattedRoles[] = [
                'id' => $rId,
                'name' => $r['name'],
                'description' => $r['description'],
                'hierarchy_rank' => isset($r['hierarchy_rank']) ? (int) $r['hierarchy_rank'] : self::getRoleRank($pdo, $rId),
                'permissions_count' => count($perms),
                'permissions' => $perms
            ];
        }

        return [
            'roles' => $formattedRoles,
            'all_permissions' => $allPermissions
        ];
    }

    /**
     * Create a secure team invitation without generating or modifying user passwords.
     */
    public static function createInvitation(
        PDO $pdo,
        int $organizationId,
        int $currentUserId,
        int $currentUserRoleId,
        string $email,
        int $roleId
    ): array {
        $teamQuotaCheck = SubscriptionEntitlementService::canInviteTeamMember($pdo, $organizationId);
        if (!$teamQuotaCheck['allowed']) {
            throw new Exception($teamQuotaCheck['reason']);
        }

        $email = trim(strtolower($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('A valid email address is required.');
        }

        // Validate role exists
        $stmtRole = $pdo->prepare('SELECT id, name FROM roles WHERE id = ?');
        $stmtRole->execute([$roleId]);
        $targetRole = $stmtRole->fetch(PDO::FETCH_ASSOC);
        if (!$targetRole) {
            throw new Exception('Selected role does not exist.');
        }

        // Privilege escalation check via explicit hierarchy rank
        self::assertRoleHierarchyAllowed($pdo, $currentUserRoleId, $roleId, 'invite');

        // Check if user already belongs to this organization
        $stmtExisting = $pdo->prepare('
            SELECT u.id, u.name, r.name AS role_name
            FROM users u
            JOIN organization_members om ON om.user_id = u.id
            JOIN roles r ON r.id = om.role_id
            WHERE om.organization_id = :org_id AND LOWER(u.email) = :email
            LIMIT 1
        ');
        $stmtExisting->execute([':org_id' => $organizationId, ':email' => $email]);
        $alreadyMember = $stmtExisting->fetch(PDO::FETCH_ASSOC);
        if ($alreadyMember) {
            throw new Exception("User {$email} is already a member of this organization with role {$alreadyMember['role_name']}.");
        }

        // Check if there is an existing pending invitation
        $stmtPending = $pdo->prepare('
            SELECT id FROM organization_invitations
            WHERE organization_id = :org_id AND LOWER(email) = :email AND status = "pending" AND expires_at > NOW()
            LIMIT 1
        ');
        $stmtPending->execute([':org_id' => $organizationId, ':email' => $email]);
        $pendingId = $stmtPending->fetchColumn();
        if ($pendingId) {
            throw new Exception('A pending invitation has already been sent to this email address.');
        }

        // Generate cryptographically secure raw token and hash it for DB storage
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = (new DateTime('+7 days'))->format('Y-m-d H:i:s');

        $stmtInsert = $pdo->prepare('
            INSERT INTO organization_invitations (
                organization_id,
                email,
                role_id,
                token_hash,
                invited_by_user_id,
                status,
                expires_at
            ) VALUES (
                :org_id,
                :email,
                :role_id,
                :token_hash,
                :invited_by,
                "pending",
                :expires_at
            )
        ');
        $stmtInsert->execute([
            ':org_id' => $organizationId,
            ':email' => $email,
            ':role_id' => $roleId,
            ':token_hash' => $tokenHash,
            ':invited_by' => $currentUserId,
            ':expires_at' => $expiresAt
        ]);
        $invitationId = (int) $pdo->lastInsertId();

        // Mail delivery via centralized MailService
        $appUrl = Config::get('APP_URL') ?: 'http://localhost:8080';
        $inviteUrl = rtrim($appUrl, '/') . '/accept-invite/?token=' . $rawToken;

        $stmtDetails = $pdo->prepare('
            SELECT u.name AS inviter_name, o.name AS org_name 
            FROM users u, organizations o 
            WHERE u.id = ? AND o.id = ? 
            LIMIT 1
        ');
        $stmtDetails->execute([$currentUserId, $organizationId]);
        $details = $stmtDetails->fetch();
        $inviterName = $details['inviter_name'] ?? 'A team member';
        $orgName = $details['org_name'] ?? 'Workspace';

        try {
            $mailRes = MailService::sendTeamInvitation(
                $email,
                $inviterName,
                $orgName,
                $targetRole['name'],
                $inviteUrl
            );
            $emailSent = !empty($mailRes['success']);
            $emailNotice = $emailSent
                ? 'Invitation email dispatched successfully.'
                : 'Invitation link generated. Manual sharing available.';
        } catch (Throwable $e) {
            $emailSent = false;
            $emailNotice = 'Could not dispatch email. Manual invite link is available.';
        }

        // Audit Log
        self::logAudit($pdo, $organizationId, $currentUserId, 'team.member_invited', 'organization_invitations', $invitationId, [
            'email' => $email,
            'role_id' => $roleId,
            'role_name' => $targetRole['name']
        ]);

        return [
            'invitation_id' => $invitationId,
            'email' => $email,
            'role_id' => $roleId,
            'role_name' => $targetRole['name'],
            'expires_at' => $expiresAt,
            'email_sent' => $emailSent,
            'email_notice' => $emailNotice,
            'manual_invite_token' => $rawToken // Returned in creation response only for UI copy link helper
        ];
    }

    /**
     * Get all invitations for an organization.
     */
    public static function getInvitations(PDO $pdo, int $organizationId): array
    {
        // Mark past-due pending invitations as expired
        $pdo->prepare('
            UPDATE organization_invitations
            SET status = "expired"
            WHERE organization_id = :org_id
              AND status = "pending"
              AND expires_at <= NOW()
        ')->execute([':org_id' => $organizationId]);

        $stmt = $pdo->prepare('
            SELECT
                oi.id AS invitation_id,
                oi.email,
                oi.status,
                oi.expires_at,
                oi.created_at,
                oi.accepted_at,
                r.id AS role_id,
                r.name AS role_name,
                u.name AS invited_by_name,
                u.email AS invited_by_email
            FROM organization_invitations oi
            JOIN roles r ON r.id = oi.role_id
            JOIN users u ON u.id = oi.invited_by_user_id
            WHERE oi.organization_id = :org_id
            ORDER BY oi.id DESC
        ');
        $stmt->execute([':org_id' => $organizationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $invitations = [];
        foreach ($rows as $row) {
            $invitations[] = [
                'invitation_id' => (int) $row['invitation_id'],
                'email' => $row['email'],
                'status' => $row['status'],
                'role_id' => (int) $row['role_id'],
                'role_name' => $row['role_name'],
                'expires_at' => $row['expires_at'],
                'created_at' => $row['created_at'],
                'accepted_at' => $row['accepted_at'],
                'invited_by_name' => $row['invited_by_name'],
                'invited_by_email' => $row['invited_by_email']
            ];
        }

        return $invitations;
    }

    /**
     * Revoke a pending invitation.
     */
    public static function revokeInvitation(
        PDO $pdo,
        int $organizationId,
        int $invitationId,
        int $currentUserId
    ): bool {
        $stmt = $pdo->prepare('
            SELECT id, email, status
            FROM organization_invitations
            WHERE id = :id AND organization_id = :org_id
        ');
        $stmt->execute([':id' => $invitationId, ':org_id' => $organizationId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            throw new Exception('Invitation not found or access denied.');
        }

        if ($inv['status'] !== 'pending') {
            throw new Exception('Only pending invitations can be revoked.');
        }

        $stmtUpdate = $pdo->prepare('
            UPDATE organization_invitations
            SET status = "revoked", updated_at = NOW()
            WHERE id = :id AND organization_id = :org_id
        ');
        $stmtUpdate->execute([':id' => $invitationId, ':org_id' => $organizationId]);

        self::logAudit($pdo, $organizationId, $currentUserId, 'team.invitation_revoked', 'organization_invitations', $invitationId, [
            'email' => $inv['email']
        ]);

        return true;
    }

    /**
     * Resend an invitation with a fresh expiration and token.
     */
    public static function resendInvitation(
        PDO $pdo,
        int $organizationId,
        int $invitationId,
        int $currentUserId,
        int $currentUserRoleId
    ): array {
        $stmt = $pdo->prepare('
            SELECT id, email, role_id, status
            FROM organization_invitations
            WHERE id = :id AND organization_id = :org_id
        ');
        $stmt->execute([':id' => $invitationId, ':org_id' => $organizationId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            throw new Exception('Invitation not found or access denied.');
        }

        self::assertRoleHierarchyAllowed($pdo, $currentUserRoleId, (int) $inv['role_id'], 'resend invitations for');

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = (new DateTime('+7 days'))->format('Y-m-d H:i:s');

        $stmtUpdate = $pdo->prepare('
            UPDATE organization_invitations
            SET token_hash = :token_hash,
                status = "pending",
                expires_at = :expires_at,
                updated_at = NOW()
            WHERE id = :id AND organization_id = :org_id
        ');
        $stmtUpdate->execute([
            ':token_hash' => $tokenHash,
            ':expires_at' => $expiresAt,
            ':id' => $invitationId,
            ':org_id' => $organizationId
        ]);

        self::logAudit($pdo, $organizationId, $currentUserId, 'team.invitation_resent', 'organization_invitations', $invitationId, [
            'email' => $inv['email']
        ]);

        return [
            'invitation_id' => $invitationId,
            'email' => $inv['email'],
            'expires_at' => $expiresAt,
            'manual_invite_token' => $rawToken
        ];
    }

    /**
     * Check consequences/impact before member deactivation or removal.
     */
    public static function getMemberImpact(PDO $pdo, int $organizationId, int $targetUserId): array
    {
        // 1. Check if member belongs to organization
        $stmt = $pdo->prepare('
            SELECT om.id, om.role_id, r.name AS role_name, u.name, u.email, u.status
            FROM organization_members om
            JOIN users u ON u.id = om.user_id
            JOIN roles r ON r.id = om.role_id
            WHERE om.organization_id = :org_id AND om.user_id = :user_id
        ');
        $stmt->execute([':org_id' => $organizationId, ':user_id' => $targetUserId]);
        $member = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$member) {
            throw new Exception('Member not found in this organization.');
        }

        // 2. Count active Owners in organization
        $stmtOwners = $pdo->prepare('
            SELECT COUNT(om.id)
            FROM organization_members om
            JOIN users u ON u.id = om.user_id
            WHERE om.organization_id = :org_id AND om.role_id = 1 AND u.status = "active"
        ');
        $stmtOwners->execute([':org_id' => $organizationId]);
        $ownerCount = (int) $stmtOwners->fetchColumn();
        $isLastOwner = ((int)$member['role_id'] === 1 && $ownerCount <= 1);

        // 3. Count assigned open conversations
        $stmtConv = $pdo->prepare('
            SELECT COUNT(c.id)
            FROM conversations c
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id AND c.assigned_user_id = :user_id AND c.status = "open"
        ');
        $stmtConv->execute([':org_id' => $organizationId, ':user_id' => $targetUserId]);
        $openConversations = (int) $stmtConv->fetchColumn();

        // 4. Count assigned leads
        $stmtLeads = $pdo->prepare('
            SELECT COUNT(l.id)
            FROM leads l
            JOIN bots b ON b.id = l.bot_id
            WHERE b.organization_id = :org_id AND l.assigned_user_id = :user_id
        ');
        $stmtLeads->execute([':org_id' => $organizationId, ':user_id' => $targetUserId]);
        $assignedLeads = (int) $stmtLeads->fetchColumn();

        return [
            'user_id' => $targetUserId,
            'name' => $member['name'],
            'email' => $member['email'],
            'role_id' => (int) $member['role_id'],
            'role_name' => $member['role_name'],
            'status' => $member['status'],
            'is_last_owner' => $isLastOwner,
            'active_owners_count' => $ownerCount,
            'assigned_open_conversations' => $openConversations,
            'assigned_leads' => $assignedLeads
        ];
    }

    /**
     * Update a team member's role.
     */
    public static function updateMemberRole(
        PDO $pdo,
        int $organizationId,
        int $currentUserId,
        int $currentUserRoleId,
        int $targetUserId,
        int $newRoleId
    ): array {
        // Validate target member exists in org
        $impact = self::getMemberImpact($pdo, $organizationId, $targetUserId);

        // Validate new role exists
        $stmtRole = $pdo->prepare('SELECT id, name FROM roles WHERE id = ?');
        $stmtRole->execute([$newRoleId]);
        $newRole = $stmtRole->fetch(PDO::FETCH_ASSOC);
        if (!$newRole) {
            throw new Exception('Target role does not exist.');
        }

        // Prevent self-escalation
        if ($currentUserId === $targetUserId && self::getRoleRank($pdo, $newRoleId) > self::getRoleRank($pdo, $currentUserRoleId)) {
            throw new Exception('You cannot escalate your own role.');
        }

        // Prevent last Owner demotion
        if ($impact['is_last_owner'] && $newRoleId !== 1) {
            throw new Exception('Cannot demote the last remaining Owner of the organization. Promote another member to Owner first.');
        }

        // Privilege escalation checks via explicit hierarchy rank:
        $actorRank = self::getRoleRank($pdo, $currentUserRoleId);
        $targetCurrentRank = self::getRoleRank($pdo, (int) $impact['role_id']);
        if ($actorRank < 100 && $targetCurrentRank >= $actorRank) {
            throw new Exception('You cannot modify a member with an equal or higher role than your own.');
        }
        self::assertRoleHierarchyAllowed($pdo, $currentUserRoleId, $newRoleId, 'assign');

        // Update role
        $stmtUpdate = $pdo->prepare('
            UPDATE organization_members
            SET role_id = :role_id, updated_at = NOW()
            WHERE organization_id = :org_id AND user_id = :user_id
        ');
        $stmtUpdate->execute([
            ':role_id' => $newRoleId,
            ':org_id' => $organizationId,
            ':user_id' => $targetUserId
        ]);

        self::logAudit($pdo, $organizationId, $currentUserId, 'team.member_role_updated', 'organization_members', $targetUserId, [
            'target_user_id' => $targetUserId,
            'old_role_id' => $impact['role_id'],
            'old_role_name' => $impact['role_name'],
            'new_role_id' => $newRoleId,
            'new_role_name' => $newRole['name']
        ]);

        return [
            'user_id' => $targetUserId,
            'role_id' => $newRoleId,
            'role_name' => $newRole['name']
        ];
    }

    /**
     * Update a team member's account status (active/inactive/suspended).
     */
    public static function updateMemberStatus(
        PDO $pdo,
        int $organizationId,
        int $currentUserId,
        int $currentUserRoleId,
        int $targetUserId,
        string $newStatus
    ): array {
        if (!in_array($newStatus, ['active', 'inactive', 'suspended'], true)) {
            throw new Exception('Invalid status. Status must be active, inactive, or suspended.');
        }

        if ($currentUserId === $targetUserId && $newStatus !== 'active') {
            throw new Exception('You cannot deactivate or suspend your own account.');
        }

        $impact = self::getMemberImpact($pdo, $organizationId, $targetUserId);

        if ($impact['is_last_owner'] && $newStatus !== 'active') {
            throw new Exception('Cannot deactivate or suspend the last remaining Owner of the organization.');
        }

        $actorRank = self::getRoleRank($pdo, $currentUserRoleId);
        $targetRank = self::getRoleRank($pdo, (int) $impact['role_id']);
        if ($actorRank < 100 && $targetRank >= $actorRank) {
            throw new Exception('You cannot modify a member with an equal or higher role than your own.');
        }

        $pdo->beginTransaction();
        try {
            $stmtUpdate = $pdo->prepare('
                UPDATE users
                SET status = :status,
                    session_version = CASE WHEN :status_check <> "active" THEN session_version + 1 ELSE session_version END,
                    updated_at = NOW()
                WHERE id = :user_id
            ');
            $stmtUpdate->execute([
                ':status' => $newStatus,
                ':status_check' => $newStatus,
                ':user_id' => $targetUserId
            ]);

            try {
                $pdo->prepare('
                    UPDATE organization_members
                    SET member_status = :mstatus, updated_at = NOW()
                    WHERE organization_id = :org_id AND user_id = :user_id
                ')->execute([
                    ':mstatus' => $newStatus,
                    ':org_id' => $organizationId,
                    ':user_id' => $targetUserId,
                ]);
            } catch (Throwable $e) {
                // Safe ignore on partial unit schemas
            }

            if ($newStatus !== 'active') {
                try {
                    $pdo->prepare('
                        UPDATE user_sessions
                        SET is_revoked = 1, revoked_at = COALESCE(revoked_at, NOW())
                        WHERE user_id = :user_id AND is_revoked = 0
                    ')->execute([':user_id' => $targetUserId]);
                } catch (Throwable $e) {
                    // Safe ignore
                }
            }

            self::logAudit($pdo, $organizationId, $currentUserId, 'team.member_status_updated', 'users', $targetUserId, [
                'target_user_id' => $targetUserId,
                'old_status' => $impact['status'],
                'new_status' => $newStatus
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'user_id' => $targetUserId,
            'status' => $newStatus
        ];
    }

    /**
     * Remove a member from the organization, strictly preserving historical business records.
     */
    public static function removeMember(
        PDO $pdo,
        int $organizationId,
        int $currentUserId,
        int $currentUserRoleId,
        int $targetUserId
    ): bool {
        if ($currentUserId === $targetUserId) {
            throw new Exception('You cannot remove yourself from the organization.');
        }

        $impact = self::getMemberImpact($pdo, $organizationId, $targetUserId);

        if ($impact['is_last_owner']) {
            throw new Exception('Cannot remove the last remaining Owner of the organization.');
        }

        $actorRank = self::getRoleRank($pdo, $currentUserRoleId);
        $targetRank = self::getRoleRank($pdo, (int) $impact['role_id']);
        if ($actorRank < 100 && $targetRank >= $actorRank) {
            throw new Exception('You cannot remove a member with an equal or higher role than your own.');
        }

        // Safely remove organization membership only (preserves user, leads, messages, conversations, and audit trails)
        $stmtDel = $pdo->prepare('
            DELETE FROM organization_members
            WHERE organization_id = :org_id AND user_id = :user_id
        ');
        $stmtDel->execute([
            ':org_id' => $organizationId,
            ':user_id' => $targetUserId
        ]);

        try {
            $pdo->prepare('DELETE FROM organization_member_bot_assignments WHERE organization_id = ? AND user_id = ?')
                ->execute([$organizationId, $targetUserId]);
            $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = COALESCE(revoked_at, NOW()) WHERE user_id = ? AND organization_id = ?')
                ->execute([$targetUserId, $organizationId]);
        } catch (Throwable $e) {
            // Safe ignore on partial unit schemas
        }

        // Invalidate any active sessions of the removed member immediately
        $stmtRevoke = $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = :user_id');
        $stmtRevoke->execute([':user_id' => $targetUserId]);

        self::logAudit($pdo, $organizationId, $currentUserId, 'team.member_removed', 'organization_members', $targetUserId, [
            'target_user_id' => $targetUserId,
            'name' => $impact['name'],
            'email' => $impact['email'],
            'role_name' => $impact['role_name']
        ]);

        return true;
    }

    /**
     * Verify an invitation token for the invitation acceptance page.
     */
    public static function verifyInvitationToken(PDO $pdo, string $rawToken): ?array
    {
        $rawToken = trim($rawToken);
        if (strlen($rawToken) < 16) {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);

        $stmt = $pdo->prepare('
            SELECT
                oi.id AS invitation_id,
                oi.organization_id,
                oi.email,
                oi.role_id,
                oi.status,
                oi.expires_at,
                o.name AS organization_name,
                o.slug AS organization_slug,
                r.name AS role_name,
                r.description AS role_description
            FROM organization_invitations oi
            JOIN organizations o ON o.id = oi.organization_id
            JOIN roles r ON r.id = oi.role_id
            WHERE oi.token_hash = :hash
            LIMIT 1
        ');
        $stmt->execute([':hash' => $tokenHash]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$inv) {
            return null;
        }

        $isExpired = strtotime($inv['expires_at']) <= time();
        if ($inv['status'] === 'pending' && $isExpired) {
            $pdo->prepare('UPDATE organization_invitations SET status = "expired" WHERE id = ?')
                ->execute([$inv['invitation_id']]);
            $inv['status'] = 'expired';
        }

        return [
            'invitation_id' => (int) $inv['invitation_id'],
            'organization_id' => (int) $inv['organization_id'],
            'organization_name' => $inv['organization_name'],
            'organization_slug' => $inv['organization_slug'],
            'email' => $inv['email'],
            'role_id' => (int) $inv['role_id'],
            'role_name' => $inv['role_name'],
            'role_description' => $inv['role_description'],
            'expires_at' => $inv['expires_at'],
            'status' => $inv['status'],
            'is_valid' => ($inv['status'] === 'pending' && !$isExpired)
        ];
    }

    /**
     * Complete invitation acceptance with a user-chosen password.
     */
    public static function acceptInvitation(
        PDO $pdo,
        string $rawToken,
        string $name,
        string $password
    ): array {
        $inv = self::verifyInvitationToken($pdo, $rawToken);
        if (!$inv || !$inv['is_valid']) {
            throw new Exception('This invitation is invalid, expired, or has already been used.');
        }

        $name = trim($name);
        if (strlen($name) < 2) {
            throw new Exception('Please enter a valid full name (at least 2 characters).');
        }

        if (strlen($password) < 8) {
            throw new Exception('Password must be at least 8 characters long.');
        }

        $tokenHash = hash('sha256', trim($rawToken));
        $email = $inv['email'];
        $orgId = $inv['organization_id'];
        $roleId = $inv['role_id'];

        $pdo->beginTransaction();
        try {
            // Check if user already exists
            $stmtUser = $pdo->prepare('SELECT id, status, password_hash FROM users WHERE LOWER(email) = :email LIMIT 1');
            $stmtUser->execute([':email' => strtolower($email)]);
            $existingUser = $stmtUser->fetch(PDO::FETCH_ASSOC);

            $userId = 0;
            if ($existingUser) {
                $userId = (int) $existingUser['id'];
                // Update user status if needed
                if ($existingUser['status'] !== 'active') {
                    $pdo->prepare('UPDATE users SET status = "active", updated_at = NOW() WHERE id = ?')->execute([$userId]);
                }
            } else {
                // Create new user with hashed password
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $stmtInsertUser = $pdo->prepare('
                    INSERT INTO users (name, email, password_hash, status, created_at, updated_at)
                    VALUES (:name, :email, :password_hash, "active", NOW(), NOW())
                ');
                $stmtInsertUser->execute([
                    ':name' => $name,
                    ':email' => strtolower($email),
                    ':password_hash' => $passwordHash
                ]);
                $userId = (int) $pdo->lastInsertId();
            }

            // Check if already in organization_members
            $stmtMember = $pdo->prepare('SELECT id FROM organization_members WHERE organization_id = ? AND user_id = ?');
            $stmtMember->execute([$orgId, $userId]);
            $existingMemberId = $stmtMember->fetchColumn();

            if ($existingMemberId) {
                // Update role
                $pdo->prepare('UPDATE organization_members SET role_id = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$roleId, $existingMemberId]);
            } else {
                // Insert membership
                $pdo->prepare('INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())')
                    ->execute([$orgId, $userId, $roleId]);
            }

            // Mark invitation accepted
            $pdo->prepare('UPDATE organization_invitations SET status = "accepted", accepted_at = NOW(), updated_at = NOW() WHERE token_hash = ?')
                ->execute([$tokenHash]);

            self::logAudit($pdo, $orgId, $userId, 'team.invitation_accepted', 'organization_invitations', $inv['invitation_id'], [
                'email' => $email,
                'role_id' => $roleId,
                'role_name' => $inv['role_name']
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'user_id' => $userId,
                'organization_id' => $orgId,
                'email' => $email
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * List AI bots/agents assigned to a specific organization member.
     */
    public static function getMemberBots(PDO $pdo, int $organizationId, int $targetUserId): array
    {
        $impact = self::getMemberImpact($pdo, $organizationId, $targetUserId);

        $stmt = $pdo->prepare('
            SELECT b.id AS bot_id, b.name, b.status, b.type,
                   COALESCE(omba.can_manage, 0) AS can_manage,
                   (omba.id IS NOT NULL) AS assigned,
                   omba.created_at AS assigned_at
            FROM bots b
            LEFT JOIN organization_member_bot_assignments omba
                ON omba.bot_id = b.id
               AND omba.user_id = :user_id
               AND omba.organization_id = :org_id_join
            WHERE b.organization_id = :org_id
            ORDER BY b.id ASC
        ');
        $stmt->execute([
            ':user_id' => $targetUserId,
            ':org_id_join' => $organizationId,
            ':org_id' => $organizationId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $bots = array_map(static function (array $r): array {
            return [
                'bot_id' => (int) $r['bot_id'],
                'name' => (string) $r['name'],
                'status' => (string) $r['status'],
                'type' => (string) ($r['type'] ?? 'Website Chat'),
                'assigned' => (bool) $r['assigned'],
                'can_manage' => (bool) $r['can_manage'],
                'assigned_at' => $r['assigned_at'] ?: null,
            ];
        }, $rows);

        return [
            'member' => [
                'user_id' => $impact['user_id'],
                'name' => $impact['name'],
                'email' => $impact['email'],
                'role_name' => $impact['role_name'],
            ],
            'bots' => $bots,
        ];
    }

    /**
     * Replace assigned bots/agents for an organization member (enforcing strict tenant & hierarchy isolation).
     */
    public static function assignBotsToMember(
        PDO $pdo,
        int $organizationId,
        int $currentUserId,
        int $currentUserRoleId,
        int $targetUserId,
        array $botIds,
        bool $canManage = false
    ): array {
        $impact = self::getMemberImpact($pdo, $organizationId, $targetUserId);
        $actorRank = self::getRoleRank($pdo, $currentUserRoleId);
        $targetRank = self::getRoleRank($pdo, (int) $impact['role_id']);
        if ($actorRank < 100 && $targetRank >= $actorRank && $currentUserId !== $targetUserId) {
            throw new Exception('You cannot modify bot assignments for a member with an equal or higher role.');
        }

        $cleanIds = [];
        foreach ($botIds as $rawId) {
            $bid = (int) $rawId;
            if ($bid > 0) {
                $cleanIds[$bid] = $bid;
            }
        }
        $cleanIds = array_values($cleanIds);

        // Verify ALL specified bots belong strictly to the current organization
        if (!empty($cleanIds)) {
            $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $stmtCheck = $pdo->prepare("SELECT id FROM bots WHERE organization_id = ? AND id IN ({$placeholders})");
            $stmtCheck->execute(array_merge([$organizationId], $cleanIds));
            $validIds = array_map('intval', $stmtCheck->fetchAll(PDO::FETCH_COLUMN));
            if (count($validIds) !== count($cleanIds)) {
                throw new Exception('One or more selected bots do not belong to your organization.');
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM organization_member_bot_assignments WHERE organization_id = ? AND user_id = ?')
                ->execute([$organizationId, $targetUserId]);

            if (!empty($cleanIds)) {
                $stmtIns = $pdo->prepare('
                    INSERT INTO organization_member_bot_assignments (organization_id, bot_id, user_id, can_manage, assigned_by_user_id)
                    VALUES (?, ?, ?, ?, ?)
                ');
                foreach ($cleanIds as $bid) {
                    $stmtIns->execute([$organizationId, $bid, $targetUserId, $canManage ? 1 : 0, $currentUserId]);
                }
            }

            self::logAudit($pdo, $organizationId, $currentUserId, 'team.member_bots_assigned', 'organization_members', $targetUserId, [
                'target_user_id' => $targetUserId,
                'bot_ids' => $cleanIds,
                'can_manage' => $canManage,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getMemberBots($pdo, $organizationId, $targetUserId);
    }

    /**
     * Enforce Decision 2 Option B bot access policy for an organization member.
     *
     * Rules:
     * - Member and bot must both belong to the organization, with active member/user status and non-deleted records.
     * - If the member has 0 rows in organization_member_bot_assignments, organization-wide bot access is preserved.
     * - If the member has >= 1 row in organization_member_bot_assignments, only assigned bot_id rows are permitted.
     */
    public static function canMemberAccessBot(PDO $pdo, int $organizationId, int $userId, int $botId): bool
    {
        if ($organizationId <= 0 || $userId <= 0 || $botId <= 0) {
            return false;
        }

        $validStmt = $pdo->prepare('
            SELECT 1
            FROM organization_members om
            INNER JOIN users u ON u.id = om.user_id
            INNER JOIN bots b ON b.organization_id = om.organization_id
            WHERE om.organization_id = ?
              AND om.user_id = ?
              AND om.member_status = "active"
              AND u.status = "active"
              AND u.deleted_at IS NULL
              AND b.id = ?
              AND b.deleted_at IS NULL
            LIMIT 1
        ');
        $validStmt->execute([$organizationId, $userId, $botId]);
        if (!$validStmt->fetchColumn()) {
            return false;
        }

        $stmt = $pdo->prepare('
            SELECT
                COUNT(*) AS total_assignments,
                COALESCE(SUM(CASE WHEN bot_id = ? THEN 1 ELSE 0 END), 0) AS matching_assignments
            FROM organization_member_bot_assignments
            WHERE organization_id = ?
              AND user_id = ?
        ');
        $stmt->execute([$botId, $organizationId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $total = (int) ($row['total_assignments'] ?? 0);
        if ($total === 0) {
            return true;
        }

        return ((int) ($row['matching_assignments'] ?? 0)) > 0;
    }

    /**
     * Count active human-handled conversations for capacity enforcement.
     * Strictly uses status = 'human' AND deleted_at IS NULL.
     */
    public static function countActiveHumanChats(PDO $pdo, int $organizationId, int $userId, ?int $excludeConversationId = null): int
    {
        if ($organizationId <= 0 || $userId <= 0) {
            return 0;
        }

        $sql = '
            SELECT COUNT(*)
            FROM conversations c
            INNER JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = ?
              AND c.assigned_user_id = ?
              AND c.status = "human"
              AND c.deleted_at IS NULL
        ';
        $params = [$organizationId, $userId];
        if ($excludeConversationId !== null && $excludeConversationId > 0) {
            $sql .= ' AND c.id != ?';
            $params[] = $excludeConversationId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Check whether a role ID holds a specific permission key in role_permissions.
     */
    public static function userHasRolePermission(PDO $pdo, int $roleId, string $permissionKey): bool
    {
        if ($roleId <= 0 || $permissionKey === '') {
            return false;
        }
        $stmt = $pdo->prepare('
            SELECT 1
            FROM role_permissions rp
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE rp.role_id = ?
              AND p.permission_key = ?
            LIMIT 1
        ');
        $stmt->execute([$roleId, $permissionKey]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Read (and optionally lock via FOR UPDATE) an active organization member's availability and capacity state.
     *
     * @return array{
     *   user_id:int,
     *   is_available:bool,
     *   max_active_chats:int,
     *   active_human_chats:int,
     *   at_capacity:bool,
     *   role_id:int,
     *   role_name:string,
     *   hierarchy_rank:int
     * }|null
     */
    public static function getMemberCapacityState(
        PDO $pdo,
        int $organizationId,
        int $userId,
        bool $lockMember = false,
        ?int $excludeConversationId = null
    ): ?array {
        if ($organizationId <= 0 || $userId <= 0) {
            return null;
        }

        $sql = '
            SELECT
                om.user_id,
                om.is_available,
                om.max_active_chats,
                om.role_id,
                r.name AS role_name,
                r.hierarchy_rank
            FROM organization_members om
            INNER JOIN users u ON u.id = om.user_id
            INNER JOIN roles r ON r.id = om.role_id
            WHERE om.organization_id = ?
              AND om.user_id = ?
              AND om.member_status = "active"
              AND u.status = "active"
              AND u.deleted_at IS NULL
            LIMIT 1
        ';
        if ($lockMember) {
            $sql .= ' FOR UPDATE';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$organizationId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $maxChats = $row['max_active_chats'] !== null ? max(0, (int) $row['max_active_chats']) : 10;
        $activeChats = self::countActiveHumanChats($pdo, $organizationId, $userId, $excludeConversationId);

        return [
            'user_id' => (int) $row['user_id'],
            'is_available' => (bool) ((int) ($row['is_available'] ?? 1)),
            'max_active_chats' => $maxChats,
            'active_human_chats' => $activeChats,
            'at_capacity' => $activeChats >= $maxChats,
            'role_id' => (int) $row['role_id'],
            'role_name' => (string) ($row['role_name'] ?? 'Agent'),
            'hierarchy_rank' => (int) ($row['hierarchy_rank'] ?? 0),
        ];
    }

    /**
     * Validate active membership + check capacity for manual assignment or handover inside an active transaction.
     *
     * Supervisors (Owner/Admin/Manager, hierarchy_rank >= 60) are permitted to override capacity and receive an
     * explicit warning structure + audit log entry; non-supervisors are rejected with code 409.
     *
     * @return array<string, mixed>|null Warning payload when supervisor override was used, or null when under capacity.
     */
    public static function validateManualAssigneeCapacity(
        PDO $pdo,
        int $organizationId,
        int $actorUserId,
        int $actorRoleId,
        int $targetUserId,
        int $conversationId,
        string $source = 'assign',
        ?int $excludeConversationId = null
    ): ?array {
        $capState = self::getMemberCapacityState($pdo, $organizationId, $targetUserId, true, $excludeConversationId);
        if ($capState === null) {
            throw new \RuntimeException('User is not an active member of this organization', 403);
        }

        if (!$capState['at_capacity']) {
            return null;
        }

        $actorRank = self::getRoleRank($pdo, $actorRoleId);
        if ($actorRank < 60) {
            throw new \RuntimeException(
                "Assignee has reached maximum active chat capacity ({$capState['active_human_chats']}/{$capState['max_active_chats']}). Supervisor override is required.",
                409
            );
        }

        self::logAudit($pdo, $organizationId, $actorUserId, 'conversation.capacity_override', 'conversation', $conversationId, [
            'assigned_user_id' => $targetUserId,
            'active_human_chats' => $capState['active_human_chats'],
            'max_active_chats' => $capState['max_active_chats'],
            'source' => $source,
        ]);

        return [
            'override_used' => true,
            'agent_user_id' => $targetUserId,
            'active_human_chats' => $capState['active_human_chats'],
            'max_active_chats' => $capState['max_active_chats'],
            'message' => "Capacity override: assignee currently has {$capState['active_human_chats']}/{$capState['max_active_chats']} active human chats.",
        ];
    }

    /**
     * Update availability, languages, and (with team.manage) max_active_chats for an active org member.
     * Enforces tenant ownership, self-vs-other boundaries, and row-level locking.
     *
     * @param array<string, mixed> $updates
     * @return array<string, mixed>
     */
    public static function updateMemberAvailability(
        PDO $pdo,
        int $organizationId,
        int $actorUserId,
        int $targetUserId,
        array $updates,
        bool $canManageTeam = false
    ): array {
        if ($organizationId <= 0 || $actorUserId <= 0 || $targetUserId <= 0) {
            throw new \InvalidArgumentException('Valid organization_id and user_id are required.', 400);
        }

        if ($targetUserId !== $actorUserId && !$canManageTeam) {
            throw new \RuntimeException('Permission denied: you can only update your own availability.', 403);
        }

        if (array_key_exists('max_active_chats', $updates) && !$canManageTeam) {
            throw new \RuntimeException('Permission denied: managing chat capacity requires team management access.', 403);
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }

        try {
            $stmt = $pdo->prepare('
                SELECT
                    om.id,
                    om.is_available,
                    om.max_active_chats,
                    om.languages,
                    om.member_status,
                    u.status AS user_status,
                    u.deleted_at
                FROM organization_members om
                INNER JOIN users u ON u.id = om.user_id
                WHERE om.organization_id = ?
                  AND om.user_id = ?
                LIMIT 1
                FOR UPDATE
            ');
            $stmt->execute([$organizationId, $targetUserId]);
            $member = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$member) {
                throw new \RuntimeException('Team member not found in this organization.', 404);
            }

            if (
                ($member['member_status'] ?? 'active') !== 'active'
                || ($member['user_status'] ?? '') !== 'active'
                || $member['deleted_at'] !== null
            ) {
                throw new \RuntimeException('Cannot update availability for an inactive or deleted member.', 403);
            }

            $setParts = [];
            $params = [];

            $newIsAvailable = (bool) ((int) ($member['is_available'] ?? 1));
            if (array_key_exists('is_available', $updates)) {
                $newIsAvailable = (bool) $updates['is_available'];
                $setParts[] = 'is_available = ?';
                $params[] = $newIsAvailable ? 1 : 0;
            }

            $newMaxActiveChats = $member['max_active_chats'] !== null ? max(0, (int) $member['max_active_chats']) : 10;
            if (array_key_exists('max_active_chats', $updates)) {
                $rawCap = $updates['max_active_chats'];
                if ($rawCap === null || $rawCap === '' || filter_var($rawCap, FILTER_VALIDATE_INT) === false) {
                    throw new \InvalidArgumentException('max_active_chats must be a valid integer between 1 and 500.', 400);
                }
                $capVal = (int) $rawCap;
                if ($capVal < 1 || $capVal > 500) {
                    throw new \InvalidArgumentException('max_active_chats must be between 1 and 500.', 400);
                }
                $newMaxActiveChats = $capVal;
                $setParts[] = 'max_active_chats = ?';
                $params[] = $newMaxActiveChats;
            }

            $newLanguages = json_decode((string) ($member['languages'] ?? '[]'), true);
            if (!is_array($newLanguages)) {
                $newLanguages = [];
            }
            if (array_key_exists('languages', $updates) && $updates['languages'] !== null) {
                $rawLangs = $updates['languages'];
                $langList = is_array($rawLangs)
                    ? $rawLangs
                    : array_filter(array_map('trim', explode(',', (string) $rawLangs)));
                $cleanLangs = [];
                foreach ($langList as $lang) {
                    $code = strtolower(trim((string) $lang));
                    if ($code !== '' && preg_match('/^[a-z0-9_-]{2,10}$/', $code)) {
                        $cleanLangs[$code] = $code;
                    }
                }
                $newLanguages = array_values($cleanLangs);
                $setParts[] = 'languages = ?';
                $params[] = json_encode($newLanguages, JSON_UNESCAPED_SLASHES);
            }

            if (empty($setParts)) {
                throw new \InvalidArgumentException('No valid availability fields provided.', 400);
            }

            $params[] = $targetUserId;
            $params[] = $organizationId;
            $updStmt = $pdo->prepare(
                'UPDATE organization_members SET ' . implode(', ', $setParts) . ' WHERE user_id = ? AND organization_id = ?'
            );
            $updStmt->execute($params);

            $activeChats = self::countActiveHumanChats($pdo, $organizationId, $targetUserId);

            self::logAudit($pdo, $organizationId, $actorUserId, 'team.availability_updated', 'organization_members', $targetUserId, [
                'target_user_id' => $targetUserId,
                'is_available' => $newIsAvailable,
                'max_active_chats' => $newMaxActiveChats,
                'active_human_chats' => $activeChats,
                'updated_by' => $actorUserId,
            ]);

            if ($ownTx) {
                $pdo->commit();
            }

            return [
                'user_id' => $targetUserId,
                'is_available' => $newIsAvailable,
                'max_active_chats' => $newMaxActiveChats,
                'active_human_chats' => $activeChats,
                'languages' => $newLanguages,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Helper to log audit events into audit_logs table.
     */
    public static function logAudit(
        PDO $pdo,
        int $organizationId,
        ?int $userId,
        string $action,
        ?string $resourceType = null,
        ?int $resourceId = null,
        ?array $metadata = null
    ): void {
        SettingsService::logAudit($pdo, $organizationId, $userId, $action, $resourceType, $resourceId, $metadata);
    }
}
