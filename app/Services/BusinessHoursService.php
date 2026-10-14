<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PDO;
use Throwable;

class BusinessHoursService
{
    /**
     * Default weekly schedule template
     */
    public const DEFAULT_SCHEDULE = [
        'monday' => ['enabled' => true, 'start' => '09:00', 'end' => '18:00'],
        'tuesday' => ['enabled' => true, 'start' => '09:00', 'end' => '18:00'],
        'wednesday' => ['enabled' => true, 'start' => '09:00', 'end' => '18:00'],
        'thursday' => ['enabled' => true, 'start' => '09:00', 'end' => '18:00'],
        'friday' => ['enabled' => true, 'start' => '09:00', 'end' => '18:00'],
        'saturday' => ['enabled' => false, 'start' => '10:00', 'end' => '16:00'],
        'sunday' => ['enabled' => false, 'start' => '10:00', 'end' => '16:00'],
    ];

    /**
     * Get organization's business hours configuration
     */
    public static function getConfig(int $organizationId): array
    {
        if ($organizationId <= 0) {
            return self::getDefaultConfig();
        }

        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                SELECT timezone, is_enabled, schedule, after_hours_message, holidays
                FROM business_hours
                WHERE organization_id = :org_id
                LIMIT 1
            ');
            $stmt->execute([':org_id' => $organizationId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                return self::getDefaultConfig();
            }

            $schedule = json_decode((string)$row['schedule'], true);
            if (!is_array($schedule)) {
                $schedule = self::DEFAULT_SCHEDULE;
            } else {
                $schedule = array_merge(self::DEFAULT_SCHEDULE, $schedule);
            }

            $holidays = json_decode((string)$row['holidays'], true);
            if (!is_array($holidays)) {
                $holidays = [];
            }

            $timezone = !empty($row['timezone']) ? $row['timezone'] : 'UTC';
            if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
                $timezone = 'UTC';
            }

            $isEnabled = (bool)$row['is_enabled'];
            $isOpen = self::isWithinBusinessHours($organizationId);

            $tz = new DateTimeZone($timezone);
            $now = new DateTimeImmutable('now', $tz);

            return [
                'timezone' => $timezone,
                'is_enabled' => $isEnabled,
                'schedule' => $schedule,
                'after_hours_message' => $row['after_hours_message'] ?? "We are currently closed. Our team will get back to you during our normal business hours.",
                'holidays' => $holidays,
                'is_currently_open' => $isOpen,
                'current_time' => $now->format('Y-m-d H:i:s T'),
                'current_day' => strtolower($now->format('l'))
            ];
        } catch (Throwable $e) {
            error_log('Error loading business hours: ' . $e->getMessage());
            return self::getDefaultConfig();
        }
    }

    /**
     * Default configuration fallback
     */
    public static function getDefaultConfig(): array
    {
        $timezone = 'UTC';
        $tz = new DateTimeZone($timezone);
        $now = new DateTimeImmutable('now', $tz);

        return [
            'timezone' => $timezone,
            'is_enabled' => false,
            'schedule' => self::DEFAULT_SCHEDULE,
            'after_hours_message' => "We are currently closed. Our team will get back to you during our normal business hours.",
            'holidays' => [],
            'is_currently_open' => true,
            'current_time' => $now->format('Y-m-d H:i:s T'),
            'current_day' => strtolower($now->format('l'))
        ];
    }

    /**
     * Save/update organization's business hours
     */
    public static function saveConfig(int $organizationId, array $data): array
    {
        if ($organizationId <= 0) {
            return ['success' => false, 'error' => 'Invalid organization ID'];
        }

        $timezone = trim((string)($data['timezone'] ?? 'UTC'));
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            return ['success' => false, 'error' => 'Invalid timezone selected'];
        }

        $isEnabled = !empty($data['is_enabled']) ? 1 : 0;
        $afterHoursMsg = trim((string)($data['after_hours_message'] ?? ''));

        // Validate schedule
        $rawSchedule = $data['schedule'] ?? [];
        if (!is_array($rawSchedule)) {
            $rawSchedule = [];
        }

        $cleanSchedule = [];
        $validDays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        foreach ($validDays as $day) {
            $dayData = $rawSchedule[$day] ?? self::DEFAULT_SCHEDULE[$day];
            $dayEnabled = !empty($dayData['enabled']);
            $start = trim((string)($dayData['start'] ?? '09:00'));
            $end = trim((string)($dayData['end'] ?? '18:00'));

            if (!preg_match('/^(?:2[0-3]|[01][0-9]):[0-5][0-9]$/', $start)) {
                $start = '09:00';
            }
            if (!preg_match('/^(?:2[0-3]|[01][0-9]):[0-5][0-9]$/', $end)) {
                $end = '18:00';
            }

            $cleanSchedule[$day] = [
                'enabled' => $dayEnabled,
                'start' => $start,
                'end' => $end
            ];
        }

        // Validate holidays
        $rawHolidays = $data['holidays'] ?? [];
        if (!is_array($rawHolidays)) {
            $rawHolidays = [];
        }
        $cleanHolidays = [];
        foreach ($rawHolidays as $h) {
            $hStr = trim((string)$h);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $hStr)) {
                $cleanHolidays[] = $hStr;
            }
        }
        $cleanHolidays = array_values(array_unique($cleanHolidays));

        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                INSERT INTO business_hours (
                    organization_id, timezone, is_enabled, schedule, after_hours_message, holidays
                ) VALUES (
                    :org_id, :timezone, :is_enabled, :schedule, :after_hours_message, :holidays
                )
                ON DUPLICATE KEY UPDATE
                    timezone = VALUES(timezone),
                    is_enabled = VALUES(is_enabled),
                    schedule = VALUES(schedule),
                    after_hours_message = VALUES(after_hours_message),
                    holidays = VALUES(holidays),
                    updated_at = CURRENT_TIMESTAMP
            ');

            $stmt->execute([
                ':org_id' => $organizationId,
                ':timezone' => $timezone,
                ':is_enabled' => $isEnabled,
                ':schedule' => json_encode($cleanSchedule, JSON_UNESCAPED_SLASHES),
                ':after_hours_message' => $afterHoursMsg !== '' ? $afterHoursMsg : null,
                ':holidays' => json_encode($cleanHolidays)
            ]);

            return [
                'success' => true,
                'config' => self::getConfig($organizationId)
            ];
        } catch (Throwable $e) {
            error_log('Error saving business hours: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Database error saving business hours: ' . $e->getMessage()];
        }
    }

    /**
     * Check if the organization is currently within business hours
     */
    public static function isWithinBusinessHours(int $organizationId, ?DateTimeInterface $dateTime = null): bool
    {
        if ($organizationId <= 0) {
            return true;
        }

        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                SELECT timezone, is_enabled, schedule, holidays
                FROM business_hours
                WHERE organization_id = :org_id
                LIMIT 1
            ');
            $stmt->execute([':org_id' => $organizationId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || empty($row['is_enabled'])) {
                // If business hours are not enabled, the organization is always considered open
                return true;
            }

            $timezone = !empty($row['timezone']) ? $row['timezone'] : 'UTC';
            if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
                $timezone = 'UTC';
            }

            $tz = new DateTimeZone($timezone);

            if ($dateTime === null) {
                $dt = new DateTimeImmutable('now', $tz);
            } else {
                $dt = (new DateTimeImmutable('@' . $dateTime->getTimestamp()))->setTimezone($tz);
            }

            // Check holidays (YYYY-MM-DD in org timezone)
            $holidays = json_decode((string)$row['holidays'], true);
            if (is_array($holidays)) {
                $currentDate = $dt->format('Y-m-d');
                if (in_array($currentDate, $holidays, true)) {
                    return false; // Closed on holidays
                }
            }

            // Check day schedule
            $schedule = json_decode((string)$row['schedule'], true);
            if (!is_array($schedule)) {
                $schedule = self::DEFAULT_SCHEDULE;
            }

            $currentDay = strtolower($dt->format('l')); // monday, tuesday, etc.
            $dayRule = $schedule[$currentDay] ?? null;

            if (!$dayRule || empty($dayRule['enabled'])) {
                return false; // Day is closed
            }

            $currentTime = $dt->format('H:i');
            $start = $dayRule['start'] ?? '09:00';
            $end = $dayRule['end'] ?? '18:00';

            // Normal hours (e.g. 09:00 to 18:00)
            if ($start <= $end) {
                return ($currentTime >= $start && $currentTime <= $end);
            }

            // Overnight shift (e.g. 20:00 to 04:00)
            return ($currentTime >= $start || $currentTime <= $end);
        } catch (Throwable $e) {
            error_log('Error checking business hours: ' . $e->getMessage());
            return true;
        }
    }
}
