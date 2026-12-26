<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use DateTime;
use DateTimeZone;
use PDO;
use Throwable;

class SLAService
{
    /**
     * Get or initialize SLA policy for an organization
     */
    public static function getPolicy(PDO $pdo, int $organizationId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM organization_slas WHERE organization_id = ? LIMIT 1');
        $stmt->execute([$organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            // Default 15 min first response, 240 min (4h) resolution
            return [
                'id' => 0,
                'organization_id' => $organizationId,
                'name' => 'Standard Support SLA',
                'first_response_target_minutes' => 15,
                'resolution_target_minutes' => 240,
                'use_business_hours' => 1,
                'alert_threshold_percent' => 80,
                'escalation_action' => null,
                'is_active' => 1
            ];
        }

        $row['id'] = (int)$row['id'];
        $row['first_response_target_minutes'] = (int)$row['first_response_target_minutes'];
        $row['resolution_target_minutes'] = (int)$row['resolution_target_minutes'];
        $row['use_business_hours'] = (bool)$row['use_business_hours'];
        $row['alert_threshold_percent'] = (int)$row['alert_threshold_percent'];
        $row['is_active'] = (bool)$row['is_active'];
        if (!empty($row['escalation_action']) && is_string($row['escalation_action'])) {
            $row['escalation_action'] = json_decode($row['escalation_action'], true);
        }

        return $row;
    }

    /**
     * Save SLA policy for organization
     */
    public static function savePolicy(PDO $pdo, int $organizationId, array $data): array
    {
        $name = trim((string)($data['name'] ?? 'Standard Support SLA'));
        $firstResponseTarget = max(1, (int)($data['first_response_target_minutes'] ?? 15));
        $resolutionTarget = max(1, (int)($data['resolution_target_minutes'] ?? 240));
        $useBusinessHours = !empty($data['use_business_hours']) ? 1 : 0;
        $alertThreshold = max(50, min(100, (int)($data['alert_threshold_percent'] ?? 80)));
        $isActive = isset($data['is_active']) ? ((bool)$data['is_active'] ? 1 : 0) : 1;
        $escalation = !empty($data['escalation_action']) ? json_encode($data['escalation_action']) : null;

        $stmt = $pdo->prepare('
            INSERT INTO organization_slas (
                organization_id, name, first_response_target_minutes, resolution_target_minutes,
                use_business_hours, alert_threshold_percent, escalation_action, is_active
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                first_response_target_minutes = VALUES(first_response_target_minutes),
                resolution_target_minutes = VALUES(resolution_target_minutes),
                use_business_hours = VALUES(use_business_hours),
                alert_threshold_percent = VALUES(alert_threshold_percent),
                escalation_action = VALUES(escalation_action),
                is_active = VALUES(is_active),
                updated_at = CURRENT_TIMESTAMP
        ');
        $stmt->execute([
            $organizationId, $name, $firstResponseTarget, $resolutionTarget,
            $useBusinessHours, $alertThreshold, $escalation, $isActive
        ]);

        return self::getPolicy($pdo, $organizationId);
    }

    /**
     * Calculate elapsed operational minutes between two timestamps, optionally respecting business hours
     */
    public static function calculateElapsedMinutes(
        int $organizationId,
        string $startUtc,
        ?string $endUtc = null,
        bool $useBusinessHours = true
    ): int {
        $startTime = strtotime($startUtc);
        $endTime = $endUtc ? strtotime($endUtc) : time();

        if ($endTime <= $startTime) {
            return 0;
        }

        // If not using business hours, simple wall-clock minutes
        if (!$useBusinessHours) {
            return (int)round(($endTime - $startTime) / 60);
        }

        // Fetch organization timezone & business hours schedule
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT timezone, schedule, is_enabled FROM business_hours WHERE organization_id = ? LIMIT 1');
        $stmt->execute([$organizationId]);
        $bh = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$bh || empty($bh['is_enabled'])) {
            return (int)round(($endTime - $startTime) / 60);
        }

        $tzName = $bh['timezone'] ?: 'UTC';
        $tz = new DateTimeZone($tzName);
        $schedule = json_decode((string)$bh['schedule'], true) ?: [];

        // Step through time in 15-minute slices to accurately sum open business minutes
        $current = (new DateTime('@' . $startTime))->setTimezone($tz);
        $end = (new DateTime('@' . $endTime))->setTimezone($tz);

        $businessMinutes = 0;
        $stepSeconds = 60; // 1-minute steps for accuracy

        $cursorTime = $current->getTimestamp();
        $endTimestamp = $end->getTimestamp();

        // If duration is large (> 7 days), approximate to prevent long loops
        if (($endTimestamp - $cursorTime) > (7 * 86400)) {
            return (int)round((($endTimestamp - $cursorTime) / 60) * 0.35); // Approx 8h/day
        }

        while ($cursorTime < $endTimestamp) {
            $cursorDt = (new DateTime('@' . $cursorTime))->setTimezone($tz);
            $dayOfWeek = strtolower($cursorDt->format('l')); // e.g. "monday"
            $hourMin = $cursorDt->format('H:i');

            $dayConfig = $schedule[$dayOfWeek] ?? null;
            if ($dayConfig && !empty($dayConfig['is_open'])) {
                $openTime = $dayConfig['open_time'] ?? '09:00';
                $closeTime = $dayConfig['close_time'] ?? '17:00';
                if ($hourMin >= $openTime && $hourMin < $closeTime) {
                    $businessMinutes++;
                }
            }

            $cursorTime += $stepSeconds;
        }

        return $businessMinutes;
    }

    /**
     * Inspect open conversations for an organization and record any SLA breaches
     *
     * @return array ['breaches_found' => int, 'breaches' => array]
     */
    public static function checkSlaBreaches(PDO $pdo, int $organizationId): array
    {
        $policy = self::getPolicy($pdo, $organizationId);
        if (!$policy['is_active']) {
            return ['breaches_found' => 0, 'breaches' => []];
        }

        $firstResponseTarget = (int)$policy['first_response_target_minutes'];
        $resolutionTarget = (int)$policy['resolution_target_minutes'];
        $useBh = !empty($policy['use_business_hours']);

        // Find open / human conversations needing first response or resolution check
        $stmt = $pdo->prepare('
            SELECT c.id, c.status, c.created_at, c.first_response_at, c.sla_status
            FROM conversations c
            INNER JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = ?
              AND c.deleted_at IS NULL
              AND c.status IN ("open", "human")
            ORDER BY c.id DESC
            LIMIT 100
        ');
        $stmt->execute([$organizationId]);
        $convos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $breaches = [];

        foreach ($convos as $c) {
            $convoId = (int)$c['id'];
            $createdAt = $c['created_at'];
            $firstResponseAt = $c['first_response_at'];

            // 1. Check First Response SLA (if agent has not replied yet)
            if ($firstResponseAt === null) {
                $elapsed = self::calculateElapsedMinutes($organizationId, $createdAt, null, $useBh);
                if ($elapsed > $firstResponseTarget) {
                    $breach = self::recordBreach($pdo, $organizationId, $policy['id'], $convoId, 'first_response', $firstResponseTarget, $elapsed);
                    if ($breach) {
                        $breaches[] = $breach;
                    }
                }
            }

            // 2. Check Resolution SLA
            $resolutionElapsed = self::calculateElapsedMinutes($organizationId, $createdAt, null, $useBh);
            if ($resolutionElapsed > $resolutionTarget) {
                $breach = self::recordBreach($pdo, $organizationId, $policy['id'], $convoId, 'resolution', $resolutionTarget, $resolutionElapsed);
                if ($breach) {
                    $breaches[] = $breach;
                }
            }
        }

        return [
            'breaches_found' => count($breaches),
            'breaches_detected' => count($breaches),
            'breaches' => $breaches
        ];
    }

    /**
     * Record an individual SLA breach and trigger automation event
     */
    private static function recordBreach(
        PDO $pdo,
        int $organizationId,
        int $slaId,
        int $convoId,
        string $type,
        int $target,
        int $elapsed
    ): ?array {
        // Check if breach already recorded for this conversation and type
        $check = $pdo->prepare('
            SELECT id FROM sla_breaches
            WHERE organization_id = ? AND conversation_id = ? AND breach_type = ?
            LIMIT 1
        ');
        $check->execute([$organizationId, $convoId, $type]);
        if ($check->fetchColumn()) {
            return null; // Already recorded
        }

        // Insert breach
        $ins = $pdo->prepare('
            INSERT INTO sla_breaches (organization_id, sla_id, conversation_id, breach_type, target_minutes, elapsed_minutes, breached_at)
            VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
        ');
        $ins->execute([$organizationId, $slaId, $convoId, $type, $target, $elapsed]);
        $breachId = (int)$pdo->lastInsertId();

        // Update conversation SLA status to 'breached'
        $upd = $pdo->prepare('
            UPDATE conversations
            SET sla_status = "breached", sla_breached_at = CURRENT_TIMESTAMP
            WHERE id = ? AND deleted_at IS NULL
        ');
        $upd->execute([$convoId]);

        $payload = [
            'breach_id' => $breachId,
            'conversation_id' => $convoId,
            'breach_type' => $type,
            'target_minutes' => $target,
            'elapsed_minutes' => $elapsed,
            'breached_at' => gmdate('Y-m-d\TH:i:s\Z')
        ];

        // Trigger automation event
        AutomationEngine::handleEvent('sla.breached', $payload, $organizationId);

        return $payload;
    }
}