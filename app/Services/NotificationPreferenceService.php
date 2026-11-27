<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use Throwable;

class NotificationPreferenceService
{
    public const DEFAULT_CATEGORIES = [
        'lead_alerts'           => ['in_app' => true, 'email' => true],
        'conversation_assigned' => ['in_app' => true, 'email' => true],
        'conversation_alerts'   => ['in_app' => true, 'email' => false],
        'knowledge_status'      => ['in_app' => true, 'email' => false],
        'bot_status'            => ['in_app' => true, 'email' => true],
        'quota_alerts'          => ['in_app' => true, 'email' => true],
        'billing_alerts'        => ['in_app' => true, 'email' => true],
        'team_activity'         => ['in_app' => true, 'email' => true],
        'security_alerts'       => ['in_app' => true, 'email' => true],
        'weekly_digest'         => ['in_app' => false, 'email' => true],
    ];

    public const CATEGORY_LABELS = [
        'lead_alerts'           => 'New Lead Captured',
        'conversation_assigned' => 'Conversation Assigned / Handover',
        'conversation_alerts'   => 'New Conversation & Visitor Messages',
        'knowledge_status'      => 'Knowledge Base Indexing & Crawl Status',
        'bot_status'            => 'AI Agent Status & Configuration Alerts',
        'quota_alerts'          => 'Usage & Quota Threshold Alerts',
        'billing_alerts'        => 'Billing Invoices, Renewals & Payment Alerts',
        'team_activity'         => 'Team Invitations & Role Updates',
        'security_alerts'       => 'Account Security & Session Alerts',
        'weekly_digest'         => 'Weekly Workspace Performance Digest',
    ];

    public const ALLOWED_SOUND_TONES = ['chime', 'bell', 'ping', 'pop', 'mute'];

    /**
     * Retrieve non-destructive user + organization scoped notification preferences
     * merged cleanly over system defaults alongside honest channel capabilities.
     */
    public static function getPreferences(PDO $pdo, int $userId, int $organizationId): array
    {
        $categories = self::DEFAULT_CATEGORIES;
        $soundEnabled = true;
        $soundTone = 'chime';
        $hasCustomRecord = false;

        try {
            $stmt = $pdo->prepare('
                SELECT preferences, channel_preferences
                FROM user_notification_preferences
                WHERE user_id = :user_id AND organization_id = :org_id
                LIMIT 1
            ');
            $stmt->execute([
                ':user_id' => $userId,
                ':org_id' => $organizationId,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                $hasCustomRecord = true;
                $prefs = is_string($row['preferences']) ? json_decode($row['preferences'], true) : (is_array($row['preferences']) ? $row['preferences'] : []);
                $channels = is_string($row['channel_preferences']) ? json_decode($row['channel_preferences'], true) : (is_array($row['channel_preferences']) ? $row['channel_preferences'] : []);

                if (is_array($prefs)) {
                    foreach (self::DEFAULT_CATEGORIES as $key => $_default) {
                        if (array_key_exists($key, $prefs) && is_bool($prefs[$key])) {
                            $categories[$key]['in_app'] = $prefs[$key];
                        }
                    }
                    if (array_key_exists('sound_enabled', $prefs) && is_bool($prefs['sound_enabled'])) {
                        $soundEnabled = $prefs['sound_enabled'];
                    }
                    if (isset($prefs['sound_tone']) && in_array((string) $prefs['sound_tone'], self::ALLOWED_SOUND_TONES, true)) {
                        $soundTone = (string) $prefs['sound_tone'];
                    }
                }

                if (is_array($channels)) {
                    foreach (self::DEFAULT_CATEGORIES as $key => $_default) {
                        if (isset($channels[$key]) && is_array($channels[$key])) {
                            if (array_key_exists('in_app', $channels[$key]) && is_bool($channels[$key]['in_app'])) {
                                $categories[$key]['in_app'] = $channels[$key]['in_app'];
                            }
                            if (array_key_exists('email', $channels[$key]) && is_bool($channels[$key]['email'])) {
                                $categories[$key]['email'] = $channels[$key]['email'];
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Safe read fallback to defaults
        }

        $flatCategories = [];
        foreach ($categories as $key => $ch) {
            $flatCategories[$key] = [
                'key' => $key,
                'label' => self::CATEGORY_LABELS[$key] ?? $key,
                'in_app' => (bool) $ch['in_app'],
                'email' => (bool) $ch['email'],
            ];
        }

        $smtpCfg = SystemSettingsService::resolveProviderConfig('smtp');
        $emailLiveEnabled = !empty($smtpCfg['mail_enabled']) && !empty($smtpCfg['host']);

        return [
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'has_custom_preferences' => $hasCustomRecord,
            'categories' => $flatCategories,
            'sound' => [
                'sound_enabled' => $soundEnabled,
                'sound_tone' => $soundTone,
                'allowed_tones' => self::ALLOWED_SOUND_TONES,
            ],
            'dispatch_capabilities' => [
                'in_app' => [
                    'supported' => true,
                    'configured' => true,
                    'status' => 'active',
                ],
                'email' => [
                    'supported' => true,
                    'configured' => $emailLiveEnabled,
                    'status' => $emailLiveEnabled ? 'live_smtp' : 'disabled_mock_only',
                    'note' => $emailLiveEnabled
                        ? 'Email dispatch is active.'
                        : 'SMTP email delivery is currently disabled (MAIL_ENABLED=false); preferences are saved for when email delivery is enabled.',
                ],
                'sms' => [
                    'supported' => false,
                    'configured' => false,
                    'status' => 'unconfigured',
                    'note' => 'SMS notification delivery is not configured on this platform.',
                ],
            ],
        ];
    }

    /**
     * Save user + organization scoped notification preferences.
     */
    public static function updatePreferences(PDO $pdo, int $userId, int $organizationId, array $input): array
    {
        $current = self::getPreferences($pdo, $userId, $organizationId);
        $mergedChannels = [];
        $mergedFlat = [];

        foreach (self::DEFAULT_CATEGORIES as $key => $_default) {
            $mergedChannels[$key] = [
                'in_app' => (bool) $current['categories'][$key]['in_app'],
                'email' => (bool) $current['categories'][$key]['email'],
            ];
            $mergedFlat[$key] = (bool) $current['categories'][$key]['in_app'];
        }
        $mergedFlat['sound_enabled'] = (bool) $current['sound']['sound_enabled'];
        $mergedFlat['sound_tone'] = (string) $current['sound']['sound_tone'];

        $changedFields = [];

        // Accept nested categories map: { categories: { lead_alerts: { in_app: bool, email: bool } | bool } }
        $catInput = isset($input['categories']) && is_array($input['categories']) ? $input['categories'] : [];

        // Also accept flat boolean keys at root for ergonomics
        foreach (self::DEFAULT_CATEGORIES as $key => $_default) {
            $val = null;
            if (array_key_exists($key, $catInput)) {
                $val = $catInput[$key];
            } elseif (array_key_exists($key, $input)) {
                $val = $input[$key];
            }

            if ($val === null) {
                continue;
            }

            if (is_bool($val)) {
                $mergedChannels[$key]['in_app'] = $val;
                $mergedFlat[$key] = $val;
                $changedFields[$key] = ['in_app' => $val];
            } elseif (is_array($val)) {
                if (array_key_exists('in_app', $val)) {
                    if (!is_bool($val['in_app'])) {
                        throw new InvalidArgumentException("Preference {$key}.in_app must be a boolean.");
                    }
                    $mergedChannels[$key]['in_app'] = $val['in_app'];
                    $mergedFlat[$key] = $val['in_app'];
                    $changedFields[$key]['in_app'] = $val['in_app'];
                }
                if (array_key_exists('email', $val)) {
                    if (!is_bool($val['email'])) {
                        throw new InvalidArgumentException("Preference {$key}.email must be a boolean.");
                    }
                    $mergedChannels[$key]['email'] = $val['email'];
                    $changedFields[$key]['email'] = $val['email'];
                }
            } else {
                throw new InvalidArgumentException("Preference {$key} must be a boolean or channel object.");
            }
        }

        // Check sound settings (either at root or under 'sound')
        $soundInput = isset($input['sound']) && is_array($input['sound']) ? $input['sound'] : $input;
        if (array_key_exists('sound_enabled', $soundInput)) {
            if (!is_bool($soundInput['sound_enabled'])) {
                throw new InvalidArgumentException('sound_enabled must be a boolean.');
            }
            $mergedFlat['sound_enabled'] = $soundInput['sound_enabled'];
            $changedFields['sound_enabled'] = $soundInput['sound_enabled'];
        }
        if (array_key_exists('sound_tone', $soundInput)) {
            $tone = (string) $soundInput['sound_tone'];
            if (!in_array($tone, self::ALLOWED_SOUND_TONES, true)) {
                throw new InvalidArgumentException('Invalid sound_tone preference.');
            }
            $mergedFlat['sound_tone'] = $tone;
            $changedFields['sound_tone'] = $tone;
        }

        if (empty($changedFields)) {
            throw new InvalidArgumentException('At least one valid notification preference must be provided.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                INSERT INTO user_notification_preferences (user_id, organization_id, preferences, channel_preferences)
                VALUES (:user_id, :org_id, :prefs, :channels)
                ON DUPLICATE KEY UPDATE
                    preferences = VALUES(preferences),
                    channel_preferences = VALUES(channel_preferences),
                    updated_at = CURRENT_TIMESTAMP
            ');
            $stmt->execute([
                ':user_id' => $userId,
                ':org_id' => $organizationId,
                ':prefs' => json_encode($mergedFlat, JSON_UNESCAPED_SLASHES),
                ':channels' => json_encode($mergedChannels, JSON_UNESCAPED_SLASHES),
            ]);

            SettingsService::logAudit(
                $pdo,
                $organizationId,
                $userId,
                'notifications.user_preferences_updated',
                'user_notification_preferences',
                $userId,
                ['updated_keys' => array_keys($changedFields)]
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getPreferences($pdo, $userId, $organizationId);
    }

    /**
     * Helper for dispatchers to check whether a user wants a notification on a given channel.
     */
    public static function shouldDeliver(PDO $pdo, int $userId, int $organizationId, string $category, string $channel = 'in_app'): bool
    {
        if (!isset(self::DEFAULT_CATEGORIES[$category]) || !in_array($channel, ['in_app', 'email'], true)) {
            return false;
        }
        $prefs = self::getPreferences($pdo, $userId, $organizationId);
        return (bool) ($prefs['categories'][$category][$channel] ?? self::DEFAULT_CATEGORIES[$category][$channel]);
    }
}
