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
    private const UPLOAD_ROOT = __DIR__ . '/../../storage/uploads';

    private static array $columnCache = [];

    private static function tableHasColumn(PDO $pdo, string $table, string $column): bool
    {
        $allowedTables = ['users', 'organization_settings', 'roles', 'organization_members'];
        if (!in_array($table, $allowedTables, true) || !preg_match('/^[a-z0-9_]+$/', $column)) {
            return false;
        }
        $dbKey = spl_object_id($pdo) . ':' . $table . '.' . $column;
        if (array_key_exists($dbKey, self::$columnCache)) {
            return self::$columnCache[$dbKey];
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
                 LIMIT 1'
            );
            $stmt->execute([$table, $column]);
            $exists = (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $exists = false;
        }
        self::$columnCache[$dbKey] = $exists;
        return $exists;
    }

    /**
     * Retrieve the authenticated user's profile information.
     */
    public static function getProfile(PDO $pdo, int $userId, int $organizationId): array
    {
        $hasExtended = self::tableHasColumn($pdo, 'users', 'phone');
        $extraSelect = $hasExtended
            ? ', u.phone, u.phone_verified_at, u.pending_email, u.avatar_url, u.avatar_path, u.job_title, u.bio, u.preferred_language, u.preferred_timezone'
            : '';

        $stmt = $pdo->prepare("
            SELECT
                u.id AS user_id,
                u.name,
                u.email,
                u.created_at,
                u.last_login_at,
                r.name AS role_name
                {$extraSelect}
            FROM users u
            INNER JOIN organization_members om
                ON om.user_id = u.id AND om.organization_id = :org_id
            INNER JOIN roles r
                ON r.id = om.role_id
            WHERE u.id = :user_id
            LIMIT 1
        ");
        $stmt->execute([
            ':org_id' => $organizationId,
            ':user_id' => $userId,
        ]);
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$profile) {
            throw new Exception('User profile not found in this organization.');
        }

        $out = [
            'user_id' => (int) $profile['user_id'],
            'name' => (string) $profile['name'],
            'email' => (string) $profile['email'],
            'role_name' => (string) $profile['role_name'],
            'created_at' => (string) ($profile['created_at'] ?? ''),
            'last_login_at' => $profile['last_login_at'] ? (string) $profile['last_login_at'] : null,
        ];

        if ($hasExtended) {
            $avatarUrl = !empty($profile['avatar_path'])
                ? '/api/settings/profile/avatar.php'
                : (!empty($profile['avatar_url']) ? (string) $profile['avatar_url'] : null);
            $out['phone'] = $profile['phone'] ? (string) $profile['phone'] : null;
            $out['phone_verified'] = !empty($profile['phone_verified_at']);
            $out['pending_email'] = $profile['pending_email'] ? (string) $profile['pending_email'] : null;
            $out['avatar_url'] = $avatarUrl;
            $out['has_uploaded_avatar'] = !empty($profile['avatar_path']);
            $out['job_title'] = $profile['job_title'] ? (string) $profile['job_title'] : null;
            $out['bio'] = $profile['bio'] ? (string) $profile['bio'] : null;
            $out['preferred_language'] = (string) ($profile['preferred_language'] ?: 'en');
            $out['preferred_timezone'] = $profile['preferred_timezone'] ? (string) $profile['preferred_timezone'] : null;
            $out['sms_provider_configured'] = false;
        }

        return $out;
    }

    /**
     * Update the authenticated user's own profile fields.
     */
    public static function updateProfile(PDO $pdo, int $userId, int $organizationId, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Full name must be between 2 and 100 characters.');
        }

        $hasExtended = self::tableHasColumn($pdo, 'users', 'job_title');
        $auditFields = ['name' => $name];

        if (!$hasExtended) {
            $stmt = $pdo->prepare('UPDATE users SET name = :name WHERE id = :user_id');
            $stmt->execute([
                ':name' => $name,
                ':user_id' => $userId,
            ]);
        } else {
            $sets = ['name = :name'];
            $params = [':name' => $name, ':user_id' => $userId];

            if (array_key_exists('job_title', $data)) {
                $jobTitle = trim((string) ($data['job_title'] ?? ''));
                if (mb_strlen($jobTitle) > 100) {
                    throw new InvalidArgumentException('Job title must not exceed 100 characters.');
                }
                $sets[] = 'job_title = :job_title';
                $params[':job_title'] = $jobTitle !== '' ? $jobTitle : null;
                $auditFields['job_title'] = $params[':job_title'];
            }

            if (array_key_exists('bio', $data)) {
                $bio = trim((string) ($data['bio'] ?? ''));
                if (mb_strlen($bio) > 500) {
                    throw new InvalidArgumentException('Bio must not exceed 500 characters.');
                }
                $sets[] = 'bio = :bio';
                $params[':bio'] = $bio !== '' ? $bio : null;
                $auditFields['bio_updated'] = true;
            }

            if (array_key_exists('preferred_language', $data)) {
                $lang = trim((string) ($data['preferred_language'] ?? 'en'));
                if (!preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $lang)) {
                    throw new InvalidArgumentException('Invalid preferred language code.');
                }
                $sets[] = 'preferred_language = :pref_lang';
                $params[':pref_lang'] = $lang;
                $auditFields['preferred_language'] = $lang;
            }

            if (array_key_exists('preferred_timezone', $data)) {
                $tz = trim((string) ($data['preferred_timezone'] ?? ''));
                if ($tz !== '' && !in_array($tz, DateTimeZone::listIdentifiers(), true)) {
                    throw new InvalidArgumentException('Invalid preferred timezone identifier.');
                }
                $sets[] = 'preferred_timezone = :pref_tz';
                $params[':pref_tz'] = $tz !== '' ? $tz : null;
                $auditFields['preferred_timezone'] = $params[':pref_tz'];
            }

            $sql = 'UPDATE users SET ' . implode(', ', $sets) . ', updated_at = NOW() WHERE id = :user_id';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }

        self::logAudit($pdo, $organizationId, $userId, 'profile.updated', 'user', $userId, $auditFields);

        return self::getProfile($pdo, $userId, $organizationId);
    }

    /**
     * Request an email address change with 6-digit OTP verification (5-min expiry, max 3 attempts, bcrypt stored).
     */
    public static function requestEmailChange(
        PDO $pdo,
        int $userId,
        int $organizationId,
        string $newEmail,
        string $currentPassword
    ): array {
        $newEmail = trim(strtolower($newEmail));
        if ($newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 255) {
            throw new InvalidArgumentException('A valid new email address is required.');
        }

        if ($currentPassword === '') {
            throw new InvalidArgumentException('Current password is required to change your email address.');
        }

        $hasPendingEmail = self::tableHasColumn($pdo, 'users', 'pending_email');
        $otpCode = '';
        $recipientName = 'User';

        // Serialize concurrent issuance requests for the same user by locking their primary users row.
        // Commits before calling MailService so SMTP network latency never holds InnoDB row locks.
        $pdo->beginTransaction();
        try {
            $stmtUser = $pdo->prepare('SELECT id, name, email, password_hash FROM users WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmtUser->execute([':id' => $userId]);
            $user = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if (!$user || !password_verify($currentPassword, (string) $user['password_hash'])) {
                throw new InvalidArgumentException('Current password verification failed.');
            }

            if (strtolower((string) $user['email']) === $newEmail) {
                throw new InvalidArgumentException('New email address must be different from your current email address.');
            }

            // Non-enumerating duplicate check: never reveal whether another customer owns this email
            $stmtDup = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email AND id <> :uid LIMIT 1');
            $stmtDup->execute([':email' => $newEmail, ':uid' => $userId]);
            if ($stmtDup->fetchColumn()) {
                throw new InvalidArgumentException('Unable to use this email address. Please try a different email.');
            }

            // Cooldown check runs inside serialized FOR UPDATE lock window (even when no prior OTP row exists)
            $stmtCd = $pdo->prepare('
                SELECT id, resend_available_at
                FROM email_verifications
                WHERE user_id = :uid AND type = "email_change" AND used_at IS NULL AND expires_at > NOW()
                ORDER BY id DESC LIMIT 1
            ');
            $stmtCd->execute([':uid' => $userId]);
            $activeRow = $stmtCd->fetch(PDO::FETCH_ASSOC);
            if ($activeRow && !empty($activeRow['resend_available_at'])) {
                $wait = strtotime((string) $activeRow['resend_available_at']) - time();
                if ($wait > 0) {
                    throw new RuntimeException("Please wait {$wait} seconds before requesting another email verification code.");
                }
            }

            // Invalidate previous active email_change OTPs
            $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE user_id = ? AND type = "email_change" AND used_at IS NULL')
                ->execute([$userId]);

            $otpCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $otpHash = password_hash($otpCode, PASSWORD_BCRYPT);

            $stmtIns = $pdo->prepare('
                INSERT INTO email_verifications (
                    user_id, email, target_value, otp_code, token, type, attempts, max_attempts, resend_available_at, expires_at, created_at
                ) VALUES (
                    :uid, :old_email, :new_email, NULL, :otp_hash, "email_change", 0, 3, DATE_ADD(NOW(), INTERVAL 60 SECOND), DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW()
                )
            ');
            $stmtIns->execute([
                ':uid' => $userId,
                ':old_email' => (string) $user['email'],
                ':new_email' => $newEmail,
                ':otp_hash' => $otpHash,
            ]);

            if ($hasPendingEmail) {
                $pdo->prepare('UPDATE users SET pending_email = :pending, updated_at = NOW() WHERE id = :uid')
                    ->execute([':pending' => $newEmail, ':uid' => $userId]);
            }

            self::logAudit($pdo, $organizationId, $userId, 'profile.email_change_requested', 'users', $userId, [
                'pending_email_domain' => substr(strrchr($newEmail, '@') ?: '', 1),
            ]);

            $recipientName = (string) ($user['name'] ?? 'User');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Dispatch after commit; failures preserve cooldown/pending record and never expose OTP
        try {
            MailService::sendEmailChangeOtp($newEmail, $recipientName, $otpCode, 5);
        } catch (Throwable $e) {
            error_log('Email change OTP dispatch error: ' . get_class($e));
        }

        return [
            'pending_email' => $newEmail,
            'expires_in_minutes' => 5,
            'cooldown_seconds' => 60,
            'max_attempts' => 3,
        ];
    }

    /**
     * Verify email change 6-digit OTP and commit email update atomically.
     */
    public static function verifyEmailChange(
        PDO $pdo,
        int $userId,
        int $organizationId,
        string $otpCode
    ): array {
        $otpCode = trim($otpCode);
        if (!preg_match('/^\d{6}$/', $otpCode)) {
            throw new InvalidArgumentException('Please enter a valid 6-digit verification code.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                SELECT id, email, target_value, token, attempts, max_attempts, (expires_at <= NOW()) AS is_expired
                FROM email_verifications
                WHERE user_id = :uid
                  AND type = "email_change"
                  AND used_at IS NULL
                  AND token IS NOT NULL
                ORDER BY id DESC
                LIMIT 1
                FOR UPDATE
            ');
            $stmt->execute([':uid' => $userId]);
            $verif = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$verif) {
                $pdo->commit();
                throw new InvalidArgumentException('No active email verification request found. Please request a new code.');
            }

            $verifId = (int) $verif['id'];

            if (!empty($verif['is_expired'])) {
                $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE id = ?')->execute([$verifId]);
                $pdo->commit();
                throw new InvalidArgumentException('Verification code has expired. Please request a new code.');
            }

            $attempts = (int) $verif['attempts'];
            $maxAttempts = min(3, max(1, (int) $verif['max_attempts']));
            if ($attempts >= $maxAttempts) {
                $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE id = ?')->execute([$verifId]);
                $pdo->commit();
                throw new InvalidArgumentException('Maximum verification attempts exceeded. Please request a new code.');
            }

            if (!password_verify($otpCode, (string) $verif['token'])) {
                $newAttempts = $attempts + 1;
                $remaining = max(0, $maxAttempts - $newAttempts);
                if ($remaining === 0) {
                    $pdo->prepare('UPDATE email_verifications SET attempts = ?, used_at = NOW(), token = NULL WHERE id = ?')
                        ->execute([$newAttempts, $verifId]);
                } else {
                    $pdo->prepare('UPDATE email_verifications SET attempts = ? WHERE id = ?')
                        ->execute([$newAttempts, $verifId]);
                }
                $pdo->commit();
                throw new InvalidArgumentException(
                    $remaining > 0
                        ? "Invalid verification code. {$remaining} attempt(s) remaining."
                        : 'Maximum verification attempts exceeded. Please request a new code.'
                );
            }

            $newEmail = trim(strtolower((string) ($verif['target_value'] ?? '')));
            if ($newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $pdo->rollBack();
                throw new RuntimeException('Pending email record is invalid.');
            }

            // Re-check uniqueness under transaction
            $stmtDup = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email AND id <> :uid LIMIT 1');
            $stmtDup->execute([':email' => $newEmail, ':uid' => $userId]);
            if ($stmtDup->fetchColumn()) {
                $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE id = ?')->execute([$verifId]);
                $pdo->commit();
                throw new InvalidArgumentException('Unable to complete email update with this email address.');
            }

            $pdo->prepare('
                UPDATE users
                SET email = :new_email,
                    pending_email = NULL,
                    email_verified_at = NOW(),
                    session_version = session_version + 1,
                    updated_at = NOW()
                WHERE id = :uid
            ')->execute([':new_email' => $newEmail, ':uid' => $userId]);

            $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE id = ?')->execute([$verifId]);

            $verStmt = $pdo->prepare('SELECT session_version FROM users WHERE id = ? LIMIT 1');
            $verStmt->execute([$userId]);
            $newVersion = (int) ($verStmt->fetchColumn() ?: 1);

            self::logAudit($pdo, $organizationId, $userId, 'profile.email_changed', 'users', $userId, [
                'new_email' => $newEmail,
            ]);

            $pdo->commit();

            \App\Auth\SaaSAuth::refreshSessionVersion($newVersion);

            return self::getProfile($pdo, $userId, $organizationId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Update or clear authenticated user's phone number.
     * Honestly reports that SMS OTP delivery requires a configured SMS provider.
     */
    public static function updatePhone(PDO $pdo, int $userId, int $organizationId, ?string $phone): array
    {
        $cleanPhone = $phone !== null ? preg_replace('/[\s\-().]/', '', trim($phone)) : '';
        if ($cleanPhone !== '' && !preg_match('/^\+[1-9]\d{6,14}$/', $cleanPhone)) {
            throw new InvalidArgumentException('Phone number must be in valid E.164 format (e.g., +919876543210).');
        }

        $pdo->prepare('
            UPDATE users
            SET phone = :phone,
                phone_verified_at = NULL,
                pending_phone = NULL,
                updated_at = NOW()
            WHERE id = :uid
        ')->execute([
            ':phone' => $cleanPhone !== '' ? $cleanPhone : null,
            ':uid' => $userId,
        ]);

        self::logAudit($pdo, $organizationId, $userId, 'profile.phone_updated', 'users', $userId, [
            'cleared' => $cleanPhone === '',
            'sms_verification_available' => false,
        ]);

        return self::getProfile($pdo, $userId, $organizationId);
    }

    /**
     * Upload and bind a user avatar image safely outside webroot.
     */
    public static function uploadProfileAvatar(PDO $pdo, int $userId, int $organizationId, array $file): array
    {
        $stmtPrev = $pdo->prepare('SELECT avatar_path FROM users WHERE id = ? LIMIT 1');
        $stmtPrev->execute([$userId]);
        $prevRel = $stmtPrev->fetchColumn() ?: null;

        $saved = self::saveValidatedImageUpload($file, 'avatars', $userId, is_string($prevRel) ? $prevRel : null);

        $pdo->prepare('UPDATE users SET avatar_path = :path, updated_at = NOW() WHERE id = :uid')
            ->execute([':path' => $saved['relative_path'], ':uid' => $userId]);

        self::logAudit($pdo, $organizationId, $userId, 'profile.avatar_updated', 'users', $userId, [
            'mime' => $saved['mime'],
            'size_bytes' => $saved['size'],
        ]);

        return self::getProfile($pdo, $userId, $organizationId);
    }

    public static function removeProfileAvatar(PDO $pdo, int $userId, int $organizationId): array
    {
        $stmtPrev = $pdo->prepare('SELECT avatar_path FROM users WHERE id = ? LIMIT 1');
        $stmtPrev->execute([$userId]);
        $prevRel = $stmtPrev->fetchColumn() ?: null;

        $pdo->prepare('UPDATE users SET avatar_path = NULL, avatar_url = NULL, updated_at = NOW() WHERE id = ?')
            ->execute([$userId]);

        if (is_string($prevRel) && $prevRel !== '') {
            self::deletePrivateUpload('avatars', $prevRel);
        }

        self::logAudit($pdo, $organizationId, $userId, 'profile.avatar_removed', 'users', $userId, []);
        return self::getProfile($pdo, $userId, $organizationId);
    }

    public static function getProfileAvatarFile(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare('SELECT avatar_path FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $relPath = $stmt->fetchColumn();
        if (!is_string($relPath) || $relPath === '') {
            return null;
        }
        return self::resolvePrivateImageFile('avatars', $relPath);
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

        $update = $pdo->prepare('UPDATE users SET password_hash = :hash, session_version = session_version + 1, updated_at = NOW() WHERE id = :user_id');
        $update->execute([
            ':hash' => $newHash,
            ':user_id' => $userId,
        ]);

        $verStmt = $pdo->prepare('SELECT session_version FROM users WHERE id = :user_id LIMIT 1');
        $verStmt->execute([':user_id' => $userId]);
        $newVersion = (int) ($verStmt->fetchColumn() ?: 1);
        \App\Auth\SaaSAuth::refreshSessionVersion($newVersion);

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
     * Revoke all active web/API sessions for a user by incrementing session_version
     * and syncing user_sessions revocation flags.
     */
    public static function revokeAllSessions(
        PDO $pdo,
        int $userId,
        int $organizationId,
        bool $keepCurrent = false,
        ?string $currentSessionIdHash = null
    ): int {
        $stmt = $pdo->prepare('UPDATE users SET session_version = session_version + 1, updated_at = NOW() WHERE id = :user_id');
        $stmt->execute([':user_id' => $userId]);

        $verStmt = $pdo->prepare('SELECT session_version FROM users WHERE id = :user_id LIMIT 1');
        $verStmt->execute([':user_id' => $userId]);
        $newVersion = (int) ($verStmt->fetchColumn() ?: 1);

        try {
            if ($keepCurrent && $currentSessionIdHash) {
                $pdo->prepare('
                    UPDATE user_sessions
                    SET is_revoked = 1, revoked_at = COALESCE(revoked_at, NOW())
                    WHERE user_id = :uid AND session_id_hash <> :sid_hash AND is_revoked = 0
                ')->execute([':uid' => $userId, ':sid_hash' => $currentSessionIdHash]);
                $pdo->prepare('
                    UPDATE user_sessions
                    SET session_version = :ver, last_active_at = NOW()
                    WHERE user_id = :uid AND session_id_hash = :sid_hash
                ')->execute([':ver' => $newVersion, ':uid' => $userId, ':sid_hash' => $currentSessionIdHash]);
            } else {
                $pdo->prepare('
                    UPDATE user_sessions
                    SET is_revoked = 1, revoked_at = COALESCE(revoked_at, NOW())
                    WHERE user_id = :uid AND is_revoked = 0
                ')->execute([':uid' => $userId]);
            }
        } catch (Throwable $e) {
            // Ignore when user_sessions table is unavailable in isolated unit DBs
        }

        self::logAudit($pdo, $organizationId, $userId, 'security.sessions_revoked', 'users', $userId, [
            'session_version' => $newVersion,
            'keep_current' => $keepCurrent,
        ]);

        return $newVersion;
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

        $hasExtendedOrg = self::tableHasColumn($pdo, 'organization_settings', 'billing_email');
        $defaultCurrency = 'USD';
        try {
            $defaultCurrency = strtoupper(SystemSettingsService::getString('default_currency', 'USD'));
        } catch (Throwable $e) {
            $defaultCurrency = 'USD';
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
        if ($hasExtendedOrg) {
            $defaultSettings['billing_email'] = null;
            $defaultSettings['logo_url'] = null;
            $defaultSettings['has_logo'] = false;
            $defaultSettings['industry'] = null;
            $defaultSettings['company_size'] = null;
            $defaultSettings['locale'] = 'en-US';
            $defaultSettings['currency'] = $defaultCurrency;
            $defaultSettings['brand_primary_color'] = null;
            $defaultSettings['business_description'] = null;
        }

        // 3. Attempt to fetch extended organization_settings safely
        try {
            $extraCols = $hasExtendedOrg
                ? ', billing_email, logo_path, logo_mime, industry, company_size, locale, currency, brand_primary_color, business_description'
                : '';
            $stmtSettings = $pdo->prepare("
                SELECT
                    support_email,
                    website,
                    timezone,
                    date_format,
                    notification_preferences
                    {$extraCols}
                FROM organization_settings
                WHERE organization_id = :org_id
                LIMIT 1
            ");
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

                if ($hasExtendedOrg) {
                    $defaultSettings['billing_email'] = !empty($row['billing_email']) ? (string) $row['billing_email'] : null;
                    $defaultSettings['has_logo'] = !empty($row['logo_path']);
                    $defaultSettings['logo_url'] = !empty($row['logo_path']) ? '/api/settings/organization/logo.php' : null;
                    $defaultSettings['industry'] = !empty($row['industry']) ? (string) $row['industry'] : null;
                    $defaultSettings['company_size'] = !empty($row['company_size']) ? (string) $row['company_size'] : null;
                    $defaultSettings['locale'] = !empty($row['locale']) ? (string) $row['locale'] : 'en-US';
                    $defaultSettings['currency'] = !empty($row['currency']) ? (string) $row['currency'] : $defaultCurrency;
                    $defaultSettings['brand_primary_color'] = !empty($row['brand_primary_color']) ? (string) $row['brand_primary_color'] : null;
                    $defaultSettings['business_description'] = !empty($row['business_description']) ? (string) $row['business_description'] : null;
                }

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

        $result = [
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
        if ($hasExtendedOrg) {
            $result['billing_email'] = $defaultSettings['billing_email'];
            $result['logo_url'] = $defaultSettings['logo_url'];
            $result['has_logo'] = $defaultSettings['has_logo'];
            $result['industry'] = $defaultSettings['industry'];
            $result['company_size'] = $defaultSettings['company_size'];
            $result['locale'] = $defaultSettings['locale'];
            $result['currency'] = $defaultSettings['currency'];
            $result['brand_primary_color'] = $defaultSettings['brand_primary_color'];
            $result['business_description'] = $defaultSettings['business_description'];
        }
        return $result;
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

        $hasExtendedOrg = self::tableHasColumn($pdo, 'organization_settings', 'billing_email');
        $extraAudit = [];

        if ($hasExtendedOrg) {
            $existing = self::getOrganizationSettings($pdo, $organizationId);

            $billingEmail = array_key_exists('billing_email', $data)
                ? (trim((string) ($data['billing_email'] ?? '')) ?: null)
                : ($existing['billing_email'] ?? null);
            if ($billingEmail !== null && (!filter_var($billingEmail, FILTER_VALIDATE_EMAIL) || strlen($billingEmail) > 255)) {
                throw new InvalidArgumentException('Invalid billing email address format.');
            }

            $industry = array_key_exists('industry', $data)
                ? (trim((string) ($data['industry'] ?? '')) ?: null)
                : ($existing['industry'] ?? null);
            if ($industry !== null && mb_strlen($industry) > 100) {
                throw new InvalidArgumentException('Industry must not exceed 100 characters.');
            }

            $companySize = array_key_exists('company_size', $data)
                ? (trim((string) ($data['company_size'] ?? '')) ?: null)
                : ($existing['company_size'] ?? null);
            $allowedSizes = ['1-10', '11-50', '51-200', '201-500', '500+'];
            if ($companySize !== null && !in_array($companySize, $allowedSizes, true)) {
                throw new InvalidArgumentException('Invalid company_size. Allowed: ' . implode(', ', $allowedSizes));
            }

            $locale = array_key_exists('locale', $data)
                ? trim((string) ($data['locale'] ?? 'en-US'))
                : ($existing['locale'] ?? 'en-US');
            if (!preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
                throw new InvalidArgumentException('Invalid locale format (e.g., en-US, en-IN).');
            }

            $currency = array_key_exists('currency', $data)
                ? strtoupper(trim((string) ($data['currency'] ?? 'USD')))
                : ($existing['currency'] ?? 'USD');
            $allowedCurrencies = ['USD', 'INR', 'EUR', 'GBP', 'AUD', 'CAD', 'SGD', 'AED', 'JPY'];
            if (!in_array($currency, $allowedCurrencies, true)) {
                throw new InvalidArgumentException('Unsupported currency code.');
            }

            $brandColor = array_key_exists('brand_primary_color', $data)
                ? (trim((string) ($data['brand_primary_color'] ?? '')) ?: null)
                : ($existing['brand_primary_color'] ?? null);
            if ($brandColor !== null && !preg_match('/^#[0-9a-fA-F]{6}$/', $brandColor)) {
                throw new InvalidArgumentException('brand_primary_color must be a 6-digit hex color (e.g., #4F46E5).');
            }

            $businessDesc = array_key_exists('business_description', $data)
                ? (trim((string) ($data['business_description'] ?? '')) ?: null)
                : ($existing['business_description'] ?? null);
            if ($businessDesc !== null && mb_strlen($businessDesc) > 500) {
                throw new InvalidArgumentException('Business description must not exceed 500 characters.');
            }

            $extraAudit = [
                'billing_email' => $billingEmail,
                'industry' => $industry,
                'company_size' => $companySize,
                'locale' => $locale,
                'currency' => $currency,
            ];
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

            if ($hasExtendedOrg) {
                $stmtSettings = $pdo->prepare('
                    INSERT INTO organization_settings (
                        organization_id, support_email, billing_email, website, timezone, date_format,
                        industry, company_size, locale, currency, brand_primary_color, business_description
                    ) VALUES (
                        :org_id, :support_email, :billing_email, :website, :timezone, :date_format,
                        :industry, :company_size, :locale, :currency, :brand_color, :biz_desc
                    )
                    ON DUPLICATE KEY UPDATE
                        support_email = VALUES(support_email),
                        billing_email = VALUES(billing_email),
                        website = VALUES(website),
                        timezone = VALUES(timezone),
                        date_format = VALUES(date_format),
                        industry = VALUES(industry),
                        company_size = VALUES(company_size),
                        locale = VALUES(locale),
                        currency = VALUES(currency),
                        brand_primary_color = VALUES(brand_primary_color),
                        business_description = VALUES(business_description),
                        updated_at = CURRENT_TIMESTAMP
                ');
                $stmtSettings->execute([
                    ':org_id' => $organizationId,
                    ':support_email' => $supportEmail,
                    ':billing_email' => $billingEmail,
                    ':website' => $website,
                    ':timezone' => $timezone,
                    ':date_format' => $dateFormat,
                    ':industry' => $industry,
                    ':company_size' => $companySize,
                    ':locale' => $locale,
                    ':currency' => $currency,
                    ':brand_color' => $brandColor,
                    ':biz_desc' => $businessDesc,
                ]);
            } else {
                // Backward-compatible minimal Migration 016 upsert
                $stmtSettings = $pdo->prepare('
                    INSERT INTO organization_settings (
                        organization_id, support_email, website, timezone, date_format
                    ) VALUES (
                        :org_id, :support_email, :website, :timezone, :date_format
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
            }

            self::logAudit(
                $pdo,
                $organizationId,
                $userId,
                'organization_settings.updated',
                'organization',
                $organizationId,
                array_merge([
                    'name' => $name,
                    'support_email' => $supportEmail,
                    'website' => $website,
                    'timezone' => $timezone,
                    'date_format' => $dateFormat,
                ], $extraAudit)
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
     * Upload and bind an organization logo safely outside webroot.
     */
    public static function uploadOrganizationLogo(PDO $pdo, int $organizationId, int $userId, array $file): array
    {
        $stmtPrev = $pdo->prepare('SELECT logo_path FROM organization_settings WHERE organization_id = ? LIMIT 1');
        $stmtPrev->execute([$organizationId]);
        $prevRel = $stmtPrev->fetchColumn() ?: null;

        $saved = self::saveValidatedImageUpload($file, 'orgs', $organizationId, is_string($prevRel) ? $prevRel : null);

        $pdo->prepare('
            INSERT INTO organization_settings (organization_id, logo_path, logo_mime)
            VALUES (:org_id, :path, :mime)
            ON DUPLICATE KEY UPDATE
                logo_path = VALUES(logo_path),
                logo_mime = VALUES(logo_mime),
                updated_at = CURRENT_TIMESTAMP
        ')->execute([
            ':org_id' => $organizationId,
            ':path' => $saved['relative_path'],
            ':mime' => $saved['mime'],
        ]);

        self::logAudit($pdo, $organizationId, $userId, 'organization_settings.logo_updated', 'organization', $organizationId, [
            'mime' => $saved['mime'],
            'size_bytes' => $saved['size'],
        ]);

        return self::getOrganizationSettings($pdo, $organizationId);
    }

    public static function removeOrganizationLogo(PDO $pdo, int $organizationId, int $userId): array
    {
        $stmtPrev = $pdo->prepare('SELECT logo_path FROM organization_settings WHERE organization_id = ? LIMIT 1');
        $stmtPrev->execute([$organizationId]);
        $prevRel = $stmtPrev->fetchColumn() ?: null;

        $pdo->prepare('UPDATE organization_settings SET logo_path = NULL, logo_mime = NULL, updated_at = NOW() WHERE organization_id = ?')
            ->execute([$organizationId]);

        if (is_string($prevRel) && $prevRel !== '') {
            self::deletePrivateUpload('orgs', $prevRel);
        }

        self::logAudit($pdo, $organizationId, $userId, 'organization_settings.logo_removed', 'organization', $organizationId, []);
        return self::getOrganizationSettings($pdo, $organizationId);
    }

    public static function getOrganizationLogoFile(PDO $pdo, int $organizationId): ?array
    {
        $stmt = $pdo->prepare('SELECT logo_path FROM organization_settings WHERE organization_id = ? LIMIT 1');
        $stmt->execute([$organizationId]);
        $relPath = $stmt->fetchColumn();
        if (!is_string($relPath) || $relPath === '') {
            return null;
        }
        return self::resolvePrivateImageFile('orgs', $relPath);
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
            if ($metadata !== null) {
                $cleanMeta = class_exists(CustomerActivityLogService::class)
                    ? CustomerActivityLogService::sanitizeMetadata($metadata)
                    : \App\Logging\Logger::redact($metadata);
                $metaJson = json_encode($cleanMeta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } else {
                $metaJson = null;
            }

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

    /**
     * Shared safe image uploader for logos and avatars (PNG/JPEG/WEBP only, stored outside webroot).
     */
    private static function saveValidatedImageUpload(array $file, string $category, int $ownerId, ?string $previousRelPath): array
    {
        if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Image upload failed or no file was provided.');
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new InvalidArgumentException('Invalid uploaded temporary file.');
        }

        $size = (int) ($file['size'] ?? 0);
        $maxMb = 2;
        try {
            $configuredMb = SystemSettingsService::getInteger('max_upload_size_mb', 2);
            if ($configuredMb > 0) {
                $maxMb = min(5, $configuredMb);
            }
        } catch (Throwable $e) {
            $maxMb = 2;
        }
        $maxBytes = $maxMb * 1024 * 1024;
        if ($size <= 0 || $size > $maxBytes) {
            throw new InvalidArgumentException("Image file size must be between 1 byte and {$maxMb} MB.");
        }

        $origName = basename((string) ($file['name'] ?? ''));
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExtMap = [
            'png' => ['mime' => 'image/png', 'imagetype' => IMAGETYPE_PNG, 'ext' => 'png'],
            'jpg' => ['mime' => 'image/jpeg', 'imagetype' => IMAGETYPE_JPEG, 'ext' => 'jpg'],
            'jpeg' => ['mime' => 'image/jpeg', 'imagetype' => IMAGETYPE_JPEG, 'ext' => 'jpg'],
            'webp' => ['mime' => 'image/webp', 'imagetype' => IMAGETYPE_WEBP, 'ext' => 'webp'],
        ];
        if (!isset($allowedExtMap[$ext])) {
            throw new InvalidArgumentException('Only PNG, JPG/JPEG, and WEBP images are supported (SVG/scripts are blocked).');
        }
        $expected = $allowedExtMap[$ext];

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? finfo_file($finfo, $tmpPath) : null;
        if ($finfo) {
            finfo_close($finfo);
        }
        if ($detectedMime !== $expected['mime']) {
            throw new InvalidArgumentException('Uploaded file content does not match allowed image MIME type.');
        }

        $imgInfo = @getimagesize($tmpPath);
        if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1]) || (int) $imgInfo[2] !== $expected['imagetype']) {
            throw new InvalidArgumentException('Corrupted or non-image file rejected.');
        }
        if ($imgInfo[0] > 4096 || $imgInfo[1] > 4096) {
            throw new InvalidArgumentException('Image dimensions must not exceed 4096x4096 pixels.');
        }

        $targetDir = self::UPLOAD_ROOT . '/' . $category . '/' . $ownerId;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Unable to initialize private media storage directory.');
        }
        @chmod(self::UPLOAD_ROOT . '/' . $category, 0750);
        @chmod($targetDir, 0750);

        $randomName = bin2hex(random_bytes(16)) . '.' . $expected['ext'];
        $relPath = $ownerId . '/' . $randomName;
        $destPath = $targetDir . '/' . $randomName;

        $moved = is_uploaded_file($tmpPath)
            ? @move_uploaded_file($tmpPath, $destPath)
            : (PHP_SAPI === 'cli' && @copy($tmpPath, $destPath));

        if (!$moved) {
            throw new RuntimeException('Failed to store uploaded image securely.');
        }
        @chmod($destPath, 0640);

        if ($previousRelPath && $previousRelPath !== $relPath) {
            self::deletePrivateUpload($category, $previousRelPath);
        }

        return [
            'relative_path' => $relPath,
            'mime' => $expected['mime'],
            'size' => $size,
        ];
    }

    private static function resolvePrivateImageFile(string $category, string $relPath): ?array
    {
        $baseReal = realpath(self::UPLOAD_ROOT . '/' . $category);
        if (!$baseReal) {
            return null;
        }
        $cleanRel = ltrim(str_replace('\\', '/', $relPath), '/');
        if (str_contains($cleanRel, '..')) {
            return null;
        }
        $targetReal = realpath($baseReal . DIRECTORY_SEPARATOR . $cleanRel);
        if (!$targetReal || !str_starts_with($targetReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($targetReal)) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string) finfo_file($finfo, $targetReal) : 'application/octet-stream';
        if ($finfo) {
            finfo_close($finfo);
        }
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }
        return ['file_path' => $targetReal, 'mime' => $mime];
    }

    private static function deletePrivateUpload(string $category, string $relPath): void
    {
        $resolved = self::resolvePrivateImageFile($category, $relPath);
        if ($resolved && is_file($resolved['file_path'])) {
            @unlink($resolved['file_path']);
        }
    }
}
