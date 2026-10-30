<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeZone;
use Exception;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;
use App\Services\MailService;
use App\Security\RateLimiter;

class SettingsService
{
    /**
     * Retrieve the authenticated user's profile information.
     */
    public static function getProfile(PDO $pdo, int $userId, int $organizationId): array
    {
        $stmt = $pdo->prepare('
            SELECT
                u.id AS user_id,
                u.name,
                u.email,
                u.created_at,
                u.last_login_at,
                r.name AS role_name
            FROM users u
            INNER JOIN organization_members om
                ON om.user_id = u.id AND om.organization_id = :org_id
            INNER JOIN roles r
                ON r.id = om.role_id
            WHERE u.id = :user_id
            LIMIT 1
        ');
        $stmt->execute([
            ':org_id' => $organizationId,
            ':user_id' => $userId,
        ]);
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$profile) {
            throw new Exception('User profile not found in this organization.');
        }

        return [
            'user_id' => (int) $profile['user_id'],
            'name' => (string) $profile['name'],
            'email' => (string) $profile['email'],
            'role_name' => (string) $profile['role_name'],
            'created_at' => (string) ($profile['created_at'] ?? ''),
            'last_login_at' => $profile['last_login_at'] ? (string) $profile['last_login_at'] : null,
        ];
    }

    /**
     * Update the authenticated user's own name.
     */
    public static function updateProfile(PDO $pdo, int $userId, int $organizationId, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Full name must be between 2 and 100 characters.');
        }

        $stmt = $pdo->prepare('UPDATE users SET name = :name WHERE id = :user_id');
        $stmt->execute([
            ':name' => $name,
            ':user_id' => $userId,
        ]);

        self::logAudit($pdo, $organizationId, $userId, 'profile.updated', 'user', $userId, [
            'name' => $name,
        ]);

        return self::getProfile($pdo, $userId, $organizationId);
    }

    /**
     * Change the authenticated user's password securely.
     */
    public static function changePassword(
        PDO $pdo,
        int $userId,
        int $organizationId,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword
    ): array {
        if ($currentPassword === '') {
            throw new InvalidArgumentException('Current password is required.');
        }

        if ($newPassword === '') {
            throw new InvalidArgumentException('New password is required.');
        }

        if ($newPassword !== $confirmPassword) {
            throw new InvalidArgumentException('New password and confirmation do not match.');
        }

        if (strlen($newPassword) < 8) {
            throw new InvalidArgumentException('New password must be at least 8 characters long.');
        }

        // Fetch current stored password hash
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :user_id LIMIT 1');
        $stmt->execute([':user_id' => $userId]);
        $storedHash = $stmt->fetchColumn();

        if (!$storedHash || !is_string($storedHash)) {
            throw new Exception('User record not found.');
        }

        if (!password_verify($currentPassword, $storedHash)) {
            throw new InvalidArgumentException('Current password is incorrect.');
        }

        if (password_verify($newPassword, $storedHash)) {
            throw new InvalidArgumentException('New password must be different from current password.');
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

        $update = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :user_id');
        $update->execute([
            ':hash' => $newHash,
            ':user_id' => $userId,
        ]);

        self::logAudit($pdo, $organizationId, $userId, 'security.password_changed', 'user', $userId, [
            'status' => 'success',
        ]);

        try {
            $userQuery = $pdo->prepare('SELECT name, email FROM users WHERE id = :id LIMIT 1');
            $userQuery->execute([':id' => $userId]);
            $userData = $userQuery->fetch(PDO::FETCH_ASSOC);
            if ($userData && !empty($userData['email'])) {
                MailService::sendPasswordChangedAlert(
                    $userData['email'],
                    $userData['name'] ?? 'User',
                    $_SERVER['REMOTE_ADDR'] ?? 'Unknown',
                    $_SERVER['HTTP_USER_AGENT'] ?? 'Web Browser'
                );
            }
        } catch (Throwable $mailEx) {
            // Keep going
        }

        return [
            'success' => true,
            'message' => 'Password updated successfully.',
        ];
    }

    /**
     * Retrieve organization settings and workspace preferences.
     * Safely falls back if organization_settings table is not yet migrated or row is missing.
     */
    public static function getOrganizationSettings(PDO $pdo, int $organizationId): array
    {
        // 1. Fetch core organization record
        $stmtOrg = $pdo->prepare('
            SELECT id, name, slug, status, created_at
            FROM organizations
            WHERE id = :org_id
            LIMIT 1
        ');
        $stmtOrg->execute([':org_id' => $organizationId]);
        $org = $stmtOrg->fetch(PDO::FETCH_ASSOC);

        if (!$org) {
            throw new Exception('Organization not found.');
        }

        // 2. Default settings fallback
        $defaultSettings = [
            'support_email' => null,
            'website' => null,
            'timezone' => 'UTC',
            'date_format' => 'YYYY-MM-DD',
            'notification_preferences' => [
                'lead_alerts' => true,
                'conversation_alerts' => true,
                'quota_alerts' => true,
                'sound_enabled' => true,
                'sound_tone' => 'chime',
            ],
        ];

        // 3. Attempt to fetch extended organization_settings safely
        try {
            $stmtSettings = $pdo->prepare('
                SELECT
                    support_email,
                    website,
                    timezone,
                    date_format,
                    notification_preferences
                FROM organization_settings
                WHERE organization_id = :org_id
                LIMIT 1
            ');
            $stmtSettings->execute([':org_id' => $organizationId]);
            $row = $stmtSettings->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                $decodedPrefs = null;
                if (!empty($row['notification_preferences'])) {
                    if (is_array($row['notification_preferences'])) {
                        $decodedPrefs = $row['notification_preferences'];
                    } elseif (is_string($row['notification_preferences'])) {
                        $decodedPrefs = json_decode($row['notification_preferences'], true);
                    }
                }

                $defaultSettings['support_email'] = $row['support_email'] !== null ? (string) $row['support_email'] : null;
                $defaultSettings['website'] = $row['website'] !== null ? (string) $row['website'] : null;
                $defaultSettings['timezone'] = !empty($row['timezone']) ? (string) $row['timezone'] : 'UTC';
                $defaultSettings['date_format'] = !empty($row['date_format']) ? (string) $row['date_format'] : 'YYYY-MM-DD';

                if (is_array($decodedPrefs)) {
                    $defaultSettings['notification_preferences'] = array_merge(
                        $defaultSettings['notification_preferences'],
                        $decodedPrefs
                    );
                }
            }
        } catch (Throwable $e) {
            // If table doesn't exist yet, return safe defaults without throwing
        }

        return [
            'organization_id' => (int) $org['id'],
            'name' => (string) $org['name'],
            'slug' => (string) $org['slug'],
            'status' => (string) $org['status'],
            'created_at' => (string) ($org['created_at'] ?? ''),
            'support_email' => $defaultSettings['support_email'],
            'website' => $defaultSettings['website'],
            'timezone' => $defaultSettings['timezone'],
            'date_format' => $defaultSettings['date_format'],
            'notification_preferences' => $defaultSettings['notification_preferences'],
        ];
    }

    /**
     * Update organization identity and workspace preferences.
     * Atomically updates organizations and organization_settings in a transaction.
     */
    public static function updateOrganizationSettings(
        PDO $pdo,
        int $organizationId,
        int $userId,
        array $data
    ): array {
        // 1. Validation: Organization Name
        $name = trim((string) ($data['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Organization name must be between 2 and 255 characters.');
        }

        // 2. Validation: Support Email (optional)
        $supportEmail = null;
        if (isset($data['support_email']) && trim((string) $data['support_email']) !== '') {
            $supportEmail = trim((string) $data['support_email']);
            if (!filter_var($supportEmail, FILTER_VALIDATE_EMAIL) || strlen($supportEmail) > 255) {
                throw new InvalidArgumentException('Invalid support email address format.');
            }
        }

        // 3. Validation: Website (optional)
        $website = null;
        if (isset($data['website']) && trim((string) $data['website']) !== '') {
            $website = trim((string) $data['website']);
            if (!filter_var($website, FILTER_VALIDATE_URL) || strlen($website) > 255) {
                throw new InvalidArgumentException('Invalid website URL format (must include http:// or https://).');
            }
        }

        // 4. Validation: Timezone
        $timezone = trim((string) ($data['timezone'] ?? 'UTC'));
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Invalid timezone identifier.');
        }

        // 5. Validation: Date Format
        $dateFormat = trim((string) ($data['date_format'] ?? 'YYYY-MM-DD'));
        $allowedDateFormats = ['YYYY-MM-DD', 'DD/MM/YYYY', 'MM/DD/YYYY'];
        if (!in_array($dateFormat, $allowedDateFormats, true)) {
            throw new InvalidArgumentException(
                'Unsupported date format. Allowed formats: ' . implode(', ', $allowedDateFormats)
            );
        }

        // 6. Check if organization_settings table is reachable
        try {
            $pdo->query('SELECT 1 FROM organization_settings LIMIT 0');
        } catch (Throwable $e) {
            throw new RuntimeException('Organization settings table has not been migrated yet. Please apply migration 016 first.');
        }

        // 7. Atomic transaction
        $pdo->beginTransaction();
        try {
            // Update organizations table name
            $stmtOrg = $pdo->prepare('UPDATE organizations SET name = :name WHERE id = :org_id');
            $stmtOrg->execute([
                ':name' => $name,
                ':org_id' => $organizationId,
            ]);

            // Upsert organization_settings row (preserving notification_preferences)
            $stmtSettings = $pdo->prepare('
                INSERT INTO organization_settings (
                    organization_id,
                    support_email,
                    website,
                    timezone,
                    date_format
                ) VALUES (
                    :org_id,
                    :support_email,
                    :website,
                    :timezone,
                    :date_format
                )
                ON DUPLICATE KEY UPDATE
                    support_email = VALUES(support_email),
                    website = VALUES(website),
                    timezone = VALUES(timezone),
                    date_format = VALUES(date_format),
                    updated_at = CURRENT_TIMESTAMP
            ');
            $stmtSettings->execute([
                ':org_id' => $organizationId,
                ':support_email' => $supportEmail,
                ':website' => $website,
                ':timezone' => $timezone,
                ':date_format' => $dateFormat,
            ]);

            self::logAudit(
                $pdo,
                $organizationId,
                $userId,
                'organization_settings.updated',
                'organization',
                $organizationId,
                [
                    'name' => $name,
                    'support_email' => $supportEmail,
                    'website' => $website,
                    'timezone' => $timezone,
                    'date_format' => $dateFormat,
                ]
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getOrganizationSettings($pdo, $organizationId);
    }

    /**
     * Update notification preferences for the organization.
     * Preserves unrelated organization settings.
     */
    public static function updateNotificationPreferences(
        PDO $pdo,
        int $organizationId,
        int $userId,
        array $preferences
    ): array {
        // Validate supported boolean preferences
        $validated = [];

        if (array_key_exists('lead_alerts', $preferences)) {
            if (!is_bool($preferences['lead_alerts'])) {
                throw new InvalidArgumentException('Preference lead_alerts must be a boolean.');
            }
            $validated['lead_alerts'] = $preferences['lead_alerts'];
        }

        if (array_key_exists('conversation_alerts', $preferences)) {
            if (!is_bool($preferences['conversation_alerts'])) {
                throw new InvalidArgumentException('Preference conversation_alerts must be a boolean.');
            }
            $validated['conversation_alerts'] = $preferences['conversation_alerts'];
        }

        if (array_key_exists('quota_alerts', $preferences)) {
            if (!is_bool($preferences['quota_alerts'])) {
                throw new InvalidArgumentException('Preference quota_alerts must be a boolean.');
            }
            $validated['quota_alerts'] = $preferences['quota_alerts'];
        }

        if (array_key_exists('sound_enabled', $preferences)) {
            if (!is_bool($preferences['sound_enabled'])) {
                throw new InvalidArgumentException('Preference sound_enabled must be a boolean.');
            }
            $validated['sound_enabled'] = $preferences['sound_enabled'];
        }

        if (array_key_exists('sound_tone', $preferences)) {
            $allowedTones = ['chime', 'bell', 'ping', 'pop', 'mute'];
            $tone = (string)$preferences['sound_tone'];
            if (!in_array($tone, $allowedTones, true)) {
                throw new InvalidArgumentException('Invalid sound_tone preference.');
            }
            $validated['sound_tone'] = $tone;
        }

        if (empty($validated)) {
            throw new InvalidArgumentException('At least one valid notification preference must be provided.');
        }

        // Check table exists
        try {
            $pdo->query('SELECT 1 FROM organization_settings LIMIT 0');
        } catch (Throwable $e) {
            throw new RuntimeException('Organization settings table has not been migrated yet. Please apply migration 016 first.');
        }

        // Fetch current preferences to merge
        $stmtCurr = $pdo->prepare('
            SELECT notification_preferences
            FROM organization_settings
            WHERE organization_id = :org_id
            LIMIT 1
        ');
        $stmtCurr->execute([':org_id' => $organizationId]);
        $existingRaw = $stmtCurr->fetchColumn();

        $mergedPrefs = [
            'lead_alerts' => true,
            'conversation_alerts' => true,
            'quota_alerts' => true,
            'sound_enabled' => true,
            'sound_tone' => 'chime',
        ];

        if ($existingRaw) {
            $parsed = is_string($existingRaw) ? json_decode($existingRaw, true) : (is_array($existingRaw) ? $existingRaw : null);
            if (is_array($parsed)) {
                $mergedPrefs = array_merge($mergedPrefs, $parsed);
            }
        }

        $mergedPrefs = array_merge($mergedPrefs, $validated);

        $pdo->beginTransaction();
        try {
            $stmtUpsert = $pdo->prepare('
                INSERT INTO organization_settings (
                    organization_id,
                    notification_preferences
                ) VALUES (
                    :org_id,
                    :preferences
                )
                ON DUPLICATE KEY UPDATE
                    notification_preferences = VALUES(notification_preferences),
                    updated_at = CURRENT_TIMESTAMP
            ');
            $stmtUpsert->execute([
                ':org_id' => $organizationId,
                ':preferences' => json_encode($mergedPrefs),
            ]);

            self::logAudit(
                $pdo,
                $organizationId,
                $userId,
                'notifications.updated',
                'organization',
                $organizationId,
                $validated
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $mergedPrefs;
    }

    /**
     * Retrieve tenant-scoped summary information for connected module shortcuts.
     */
    public static function getShortcutsSummary(PDO $pdo, int $organizationId): array
    {
        // 1. Subscription & Plan Summary
        $subscription = [
            'plan_name' => 'Free',
            'plan_slug' => 'free',
            'status' => 'active',
        ];
        try {
            $stmtSub = $pdo->prepare('
                SELECT
                    os.status,
                    p.name AS plan_name,
                    p.slug AS plan_slug
                FROM organization_subscriptions os
                JOIN plans p ON p.id = os.plan_id
                WHERE os.organization_id = :org_id
                LIMIT 1
            ');
            $stmtSub->execute([':org_id' => $organizationId]);
            $subRow = $stmtSub->fetch(PDO::FETCH_ASSOC);
            if ($subRow) {
                $subscription['plan_name'] = (string) $subRow['plan_name'];
                $subscription['plan_slug'] = (string) $subRow['plan_slug'];
                $subscription['status'] = (string) $subRow['status'];
            }
        } catch (Throwable $e) {
            // Fall back to default Free plan summary
        }

        // 2. Team Member Count
        $totalMembers = 0;
        try {
            $stmtTeam = $pdo->prepare('
                SELECT COUNT(id) AS total_members
                FROM organization_members
                WHERE organization_id = :org_id
            ');
            $stmtTeam->execute([':org_id' => $organizationId]);
            $totalMembers = (int) $stmtTeam->fetchColumn();
        } catch (Throwable $e) {
            $totalMembers = 0;
        }

        // 3. Active Webhooks Count
        $activeWebhooks = 0;
        try {
            $stmtWh = $pdo->prepare('
                SELECT COUNT(id) AS active_webhooks
                FROM webhooks
                WHERE organization_id = :org_id AND status = "active"
            ');
            $stmtWh->execute([':org_id' => $organizationId]);
            $activeWebhooks = (int) $stmtWh->fetchColumn();
        } catch (Throwable $e) {
            $activeWebhooks = 0;
        }

        return [
            'subscription' => $subscription,
            'team' => [
                'total_members' => $totalMembers,
            ],
            'integrations' => [
                'active_webhooks' => $activeWebhooks,
            ],
        ];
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
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'CLI/System';
            $metaJson = $metadata ? json_encode($metadata) : null;

            $stmt = $pdo->prepare('
                INSERT INTO audit_logs (
                    organization_id,
                    user_id,
                    action,
                    resource_type,
                    resource_id,
                    metadata,
                    ip_address,
                    user_agent,
                    created_at
                ) VALUES (
                    :org_id,
                    :user_id,
                    :action,
                    :res_type,
                    :res_id,
                    :metadata,
                    :ip,
                    :ua,
                    NOW()
                )
            ');
            $stmt->execute([
                ':org_id' => $organizationId,
                ':user_id' => $userId,
                ':action' => $action,
                ':res_type' => $resourceType,
                ':res_id' => $resourceId,
                ':metadata' => $metaJson,
                ':ip' => $ip,
                ':ua' => $ua,
            ]);
        } catch (Throwable $e) {
            // Silently swallow audit log errors to prevent interrupting user flow
        }
    }
}
