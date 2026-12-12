<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use DateTime;
use Exception;
use PDO;
use RuntimeException;

class SubscriptionEntitlementService
{
    /**
     * Get active subscription for an organization including plan limits and feature flags
     */
    public static function getSubscription(PDO $pdo, int $organizationId): array
    {
        return BillingService::getOrganizationSubscription($pdo, $organizationId);
    }

    /**
     * Resolve plan feature flags for an organization
     * Features can be defined in plan.features JSON or inferred from plan slug
     */
    public static function getFeatureFlags(array $plan): array
    {
        $status = strtolower((string) ($plan['status'] ?? ''));
        if ($status === 'no_plan' || (isset($plan['plan_id']) && (int)$plan['plan_id'] === 0)) {
            return [
                'widget' => false,
                'knowledge_base' => false,
                'lead_crm' => false,
                'automations' => false,
                'webhooks' => false,
                'api_access' => false,
                'custom_branding' => false,
                'priority_support' => false,
                'export_contacts' => false,
                'advanced_analytics' => false,
                'sentiment_analysis' => false,
                'sla_monitoring' => false,
                'widget_customization' => false,
                'lead_capture' => false,
                'human_handover' => false,
                'support_tickets' => false,
                'chat_translation' => false,
                'external_channels' => false,
                'instagram_direct' => false
            ];
        }

        $slug = strtolower((string) ($plan['slug'] ?? $plan['plan_slug'] ?? 'free'));
        $featuresRaw = $plan['features'] ?? [];

        // Base feature set derived from plan slug
        $defaults = [
            'free' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => false,
                'automations' => false,
                'webhooks' => false,
                'api_access' => false,
                'custom_branding' => false,
                'priority_support' => false,
                'export_contacts' => false,
                'advanced_analytics' => false,
                'sentiment_analysis' => false,
                'sla_monitoring' => false
            ],
            'starter' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => false,
                'webhooks' => false,
                'api_access' => false,
                'custom_branding' => true,
                'priority_support' => false,
                'export_contacts' => false,
                'advanced_analytics' => false,
                'sentiment_analysis' => false,
                'sla_monitoring' => false
            ],
            'growth' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => true,
                'webhooks' => true,
                'api_access' => true,
                'custom_branding' => true,
                'priority_support' => true,
                'export_contacts' => true,
                'advanced_analytics' => true,
                'sentiment_analysis' => true,
                'sla_monitoring' => true
            ],
            'pro' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => true,
                'webhooks' => true,
                'api_access' => true,
                'custom_branding' => true,
                'priority_support' => true,
                'export_contacts' => true,
                'advanced_analytics' => true,
                'sentiment_analysis' => true,
                'sla_monitoring' => true
            ],
            'enterprise' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => true,
                'webhooks' => true,
                'api_access' => true,
                'custom_branding' => true,
                'priority_support' => true,
                'export_contacts' => true,
                'advanced_analytics' => true,
                'sentiment_analysis' => true,
                'sla_monitoring' => true
            ]
        ];

        $flags = $defaults[$slug] ?? $defaults['free'];

        // If plan has structured flags in JSON
        if (is_array($featuresRaw)) {
            // Check associative flags
            foreach ($flags as $k => $v) {
                if (isset($featuresRaw[$k]) && is_bool($featuresRaw[$k])) {
                    $flags[$k] = $featuresRaw[$k];
                }
            }

            // Also inspect feature strings in case super admin saved string bullets
            $featuresText = strtolower(json_encode($featuresRaw));
            if (str_contains($featuresText, 'automation')) {
                $flags['automations'] = true;
            }
            if (str_contains($featuresText, 'webhook')) {
                $flags['webhooks'] = true;
            }
            if (str_contains($featuresText, 'api') || str_contains($featuresText, 'rest api')) {
                $flags['api_access'] = true;
            }
            if (str_contains($featuresText, 'crm') || str_contains($featuresText, 'lead capture')) {
                $flags['lead_crm'] = true;
            }
            if (str_contains($featuresText, 'branding')) {
                $flags['custom_branding'] = true;
            }
        }

        // Direct mapping from Migration 026 schema permission columns
        if (isset($plan['allow_widget_customization'])) {
            $flags['widget_customization'] = (bool) $plan['allow_widget_customization'];
        }
        if (isset($plan['allow_lead_capture'])) {
            $flags['lead_capture'] = (bool) $plan['allow_lead_capture'];
        }
        if (isset($plan['allow_human_handover'])) {
            $flags['human_handover'] = (bool) $plan['allow_human_handover'];
        }
        if (isset($plan['allow_support_tickets'])) {
            $flags['support_tickets'] = (bool) $plan['allow_support_tickets'];
        }
        if (isset($plan['allow_chat_translation'])) {
            $flags['chat_translation'] = (bool) $plan['allow_chat_translation'];
        }
        if (isset($plan['allow_advanced_analytics'])) {
            $flags['advanced_analytics'] = (bool) $plan['allow_advanced_analytics'];
        }

        // External channel access (Free: Website only | Starter: 1 external | Pro: all | Enterprise: custom)
        $maxExt = isset($plan['max_external_channels'])
            ? (int) $plan['max_external_channels']
            : match ($slug) {
                'starter' => 1,
                'growth', 'pro', 'enterprise' => -1,
                default => 0,
            };
        $flags['external_channels'] = ($maxExt !== 0);
        $flags['instagram_direct'] = ($maxExt !== 0);
        $flags['facebook_messenger'] = ($maxExt !== 0);
        $flags['email_ai'] = ($maxExt !== 0);

        return $flags;
    }

    /**
     * Check if a subscription is currently valid for creating resources and processing traffic.
     * Block creation/billable operations if status is 'expired', 'suspended', 'canceled', 'past_due', or 'incomplete'.
     */
    public static function isSubscriptionOperational(array $subscription): bool
    {
        $status = strtolower((string) ($subscription['status'] ?? 'active'));

        if ($status === 'no_plan' || empty($subscription['plan_id'])) {
            return false;
        }

        $orgStatus = strtolower((string) ($subscription['organization_status'] ?? 'active'));
        if (in_array($orgStatus, ['suspended', 'deleted'], true)) {
            return false;
        }

        // Free 72-hour trial: valid only if trial period has not expired
        if ($status === 'trialing') {
            if (!empty($subscription['trial_ends_at']) && strtotime($subscription['trial_ends_at']) <= time()) {
                return false;
            }
            return true;
        }

        // Active paid plan: valid if within period
        if ($status === 'active') {
            if (!empty($subscription['current_period_end']) && strtotime($subscription['current_period_end']) < time() && (int)($subscription['price_paise'] ?? 0) > 0) {
                return false;
            }
            return true;
        }

        // Canceled paid subscription scheduled for period-end stays operational until current_period_end
        if ($status === 'canceled') {
            if (
                !empty($subscription['cancel_at_period_end'])
                && (int) ($subscription['price_paise'] ?? 0) > 0
                && !empty($subscription['current_period_end'])
                && strtotime((string) $subscription['current_period_end']) > time()
            ) {
                return true;
            }
            return false;
        }

        // 'expired', 'suspended', 'past_due', 'incomplete' (and expired canceled plans) are non-operational
        return false;
    }

    /**
     * Reconcile active agents against current plan limits.
     * When an organization is downgraded (e.g. Starter -> Free), excess active agents
     * beyond max_agents are automatically paused to strictly enforce the plan limit.
     */
    public static function reconcileActiveAgents(PDO $pdo, int $organizationId): array
    {
        $sub = self::getSubscription($pdo, $organizationId);
        $limit = (int) ($sub['max_agents'] ?? 1);

        if ($limit === -1) {
            return ['reconciled' => false, 'paused_count' => 0];
        }

        // Fetch all active/processing bots for this org, ordered newest updated first
        $stmt = $pdo->prepare('
            SELECT id, name, status, updated_at
            FROM bots
            WHERE organization_id = ?
              AND status IN ("active", "processing")
            ORDER BY updated_at DESC, id DESC
        ');
        $stmt->execute([$organizationId]);
        $activeBots = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $activeCount = count($activeBots);

        if ($activeCount > $limit) {
            $excessIds = [];
            for ($i = $limit; $i < $activeCount; $i++) {
                $excessIds[] = (int) $activeBots[$i]['id'];
            }

            if (!empty($excessIds)) {
                $placeholders = implode(',', array_fill(0, count($excessIds), '?'));
                $pauseStmt = $pdo->prepare("UPDATE bots SET status = 'paused' WHERE id IN ($placeholders)");
                $pauseStmt->execute($excessIds);

                return [
                    'reconciled' => true,
                    'paused_count' => count($excessIds),
                    'paused_ids' => $excessIds,
                    'active_limit' => $limit
                ];
            }
        }

        return ['reconciled' => false, 'paused_count' => 0, 'paused_ids' => []];
    }

    /**
     * Check if organization has capacity to activate or resume a specific agent
     */
    public static function canActivateAgent(PDO $pdo, int $organizationId, int $agentId): array
    {
        $sub = self::getSubscription($pdo, $organizationId);
        $planName = $sub['plan_name'] ?? 'Free';
        $limit = (int) ($sub['max_agents'] ?? 1);
        $isUnlimited = ($limit === -1);

        if (!self::isSubscriptionOperational($sub)) {
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please update your subscription to activate agents.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit' => $limit,
                'active_count' => 0,
                'upgrade_required' => true,
                'plan_name' => $planName
            ];
        }

        if ($isUnlimited) {
            return [
                'allowed' => true,
                'limit' => -1,
                'is_unlimited' => true,
                'plan_name' => $planName
            ];
        }

        // Count other active/processing agents for this organization
        $stmt = $pdo->prepare('
            SELECT COUNT(*)
            FROM bots
            WHERE organization_id = ?
              AND status IN ("active", "processing")
              AND id != ?
        ');
        $stmt->execute([$organizationId, $agentId]);
        $otherActive = (int) $stmt->fetchColumn();

        if ($otherActive >= $limit) {
            return [
                'allowed' => false,
                'reason' => "Your {$planName} plan allows up to {$limit} active AI agent" . ($limit === 1 ? '' : 's') . ". Please pause your currently active agent before activating this one, or upgrade your plan to run multiple agents simultaneously.",
                'code' => 'ACTIVE_AGENT_LIMIT_REACHED',
                'limit' => $limit,
                'active_count' => $otherActive,
                'upgrade_required' => true,
                'plan_name' => $planName
            ];
        }

        return [
            'allowed' => true,
            'limit' => $limit,
            'active_count' => $otherActive,
            'plan_name' => $planName
        ];
    }

    /**
     * Check if organization can create an additional agent
     */
    public static function canCreateAgent(PDO $pdo, int $organizationId): array
    {
        // Reconcile active agents first so active count strictly respects plan limit
        self::reconcileActiveAgents($pdo, $organizationId);

        $sub = self::getSubscription($pdo, $organizationId);
        $planName = $sub['plan_name'] ?? 'Free';
        $planSlug = $sub['plan_slug'] ?? 'free';

        if (!self::isSubscriptionOperational($sub)) {
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please reactivate or upgrade your subscription to create agents.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit' => (int) ($sub['max_agents'] ?? 0),
                'used' => 0,
                'active_agents' => 0,
                'total_agents' => 0,
                'upgrade_required' => true,
                'plan_name' => $planName,
                'plan_slug' => $planSlug,
                'percent_used' => 100,
                'is_unlimited' => false,
                'remaining' => 0
            ];
        }

        $limit = (int) $sub['max_agents'];
        $isUnlimited = ($limit === -1);

        // Count total agents and active agents for this organization
        $stmt = $pdo->prepare('
            SELECT
                COUNT(*) AS total_agents,
                SUM(CASE WHEN status IN ("active", "processing") THEN 1 ELSE 0 END) AS active_agents,
                SUM(CASE WHEN status IN ("paused", "inactive") THEN 1 ELSE 0 END) AS paused_agents
            FROM bots
            WHERE organization_id = ?
        ');
        $stmt->execute([$organizationId]);
        $counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $totalAgents = (int) ($counts['total_agents'] ?? 0);
        $activeAgents = (int) ($counts['active_agents'] ?? 0);
        $pausedAgents = (int) ($counts['paused_agents'] ?? 0);

        $percentUsed = $isUnlimited ? 0 : (int) min(100, round(($activeAgents / max(1, $limit)) * 100));

        if (!$isUnlimited && $totalAgents >= $limit) {
            $reason = ($totalAgents > $limit)
                ? "Your {$planName} plan allows up to {$limit} agent" . ($limit === 1 ? '' : 's') . " ({$activeAgents} active, {$pausedAgents} paused). Upgrade your subscription to create more agents."
                : "You have reached your plan limit of {$limit} agent" . ($limit === 1 ? '' : 's') . ". Upgrade your subscription to create more agents.";

            return [
                'allowed' => false,
                'reason' => $reason,
                'code' => 'AGENT_LIMIT_REACHED',
                'limit' => $limit,
                'used' => $activeAgents,
                'active_agents' => $activeAgents,
                'total_agents' => $totalAgents,
                'paused_agents' => $pausedAgents,
                'can_activate_more' => ($activeAgents < $limit),
                'upgrade_required' => true,
                'plan_name' => $planName,
                'plan_slug' => $planSlug,
                'percent_used' => $percentUsed
            ];
        }

        return [
            'allowed' => true,
            'limit' => $limit,
            'used' => $activeAgents,
            'active_agents' => $activeAgents,
            'total_agents' => $totalAgents,
            'paused_agents' => $pausedAgents,
            'is_unlimited' => $isUnlimited,
            'can_activate_more' => ($isUnlimited || $activeAgents < $limit),
            'remaining' => $isUnlimited ? -1 : max(0, $limit - $totalAgents),
            'plan_name' => $planName,
            'plan_slug' => $planSlug,
            'percent_used' => $percentUsed
        ];
    }

    /**
     * Enforce agent creation limit or terminate with HTTP 403 JSON
     */
    public static function enforceAgentLimit(PDO $pdo, int $organizationId): void
    {
        $check = self::canCreateAgent($pdo, $organizationId);
        if (!$check['allowed']) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $check['reason'],
                'code' => $check['code'],
                'limit' => $check['limit'],
                'used' => $check['used'],
                'plan_name' => $check['plan_name'] ?? 'Free',
                'plan_slug' => $check['plan_slug'] ?? 'free',
                'upgrade_required' => true,
                'upgrade_url' => '/dashboard/billing/'
            ]);
            exit;
        }
    }

    /**
     * Check if organization can send a message within monthly quota
     */
    public static function canSendMessage(PDO $pdo, int $organizationId): array
    {
        $sub = self::getSubscription($pdo, $organizationId);

        if (!self::isSubscriptionOperational($sub)) {
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please update your subscription to continue using AI messaging.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit' => (int) ($sub['monthly_messages_quota'] ?? 0),
                'used' => 0,
                'upgrade_required' => true,
                'is_unlimited' => false,
                'remaining' => 0
            ];
        }

        $limit = (int) $sub['monthly_messages_quota'];
        $isUnlimited = ($limit === -1);

        // Calculate billing period dates
        $periodStart = $sub['current_period_start'] ?? date('Y-m-01 00:00:00');
        $periodEnd = $sub['current_period_end'] ?? date('Y-m-t 23:59:59');

        $stmt = $pdo->prepare('
            SELECT COUNT(m.id)
            FROM messages m
            JOIN conversations c ON c.id = m.conversation_id
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND m.created_at >= :start_time
              AND m.created_at <= :end_time
        ');
        $stmt->execute([
            ':org_id' => $organizationId,
            ':start_time' => $periodStart,
            ':end_time' => $periodEnd
        ]);
        $used = (int) $stmt->fetchColumn();

        if (!$isUnlimited && $used >= $limit) {
            return [
                'allowed' => false,
                'reason' => "You have reached your monthly message limit of " . number_format($limit) . " messages. Upgrade your plan or wait until your next billing period.",
                'code' => 'MESSAGE_LIMIT_REACHED',
                'limit' => $limit,
                'used' => $used,
                'upgrade_required' => true
            ];
        }

        return [
            'allowed' => true,
            'limit' => $limit,
            'used' => $used,
            'is_unlimited' => $isUnlimited,
            'remaining' => $isUnlimited ? -1 : max(0, $limit - $used)
        ];
    }

    /**
     * Enforce monthly message limit or terminate with HTTP 403 / SSE error
     */
    public static function enforceMessageLimit(PDO $pdo, int $organizationId, bool $isSse = false): void
    {
        $check = self::canSendMessage($pdo, $organizationId);
        if (!$check['allowed']) {
            if ($isSse) {
                http_response_code(403);
                header('Content-Type: text/event-stream');
                header('Cache-Control: no-cache');
                echo "data: " . json_encode([
                    'type' => 'error',
                    'error' => $check['reason'],
                    'code' => $check['code'],
                    'limit' => $check['limit'],
                    'used' => $check['used'],
                    'upgrade_required' => true
                ]) . "\n\n";
                exit;
            }

            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $check['reason'],
                'code' => $check['code'],
                'limit' => $check['limit'],
                'used' => $check['used'],
                'upgrade_required' => true
            ]);
            exit;
        }
    }

    /**
     * Check if organization can invite an additional team member
     */
    public static function canInviteTeamMember(PDO $pdo, int $organizationId): array
    {
        $sub = self::getSubscription($pdo, $organizationId);

        if (!self::isSubscriptionOperational($sub)) {
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please update your subscription to invite team members.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit' => (int) ($sub['max_team_members'] ?? 1),
                'used' => 0,
                'upgrade_required' => true,
                'is_unlimited' => false,
                'remaining' => 0
            ];
        }

        $limit = (int) $sub['max_team_members'];
        $isUnlimited = ($limit === -1);

        // Count active members
        $stmtMembers = $pdo->prepare('SELECT COUNT(*) FROM organization_members WHERE organization_id = ?');
        $stmtMembers->execute([$organizationId]);
        $activeMembers = (int) $stmtMembers->fetchColumn();

        // Count non-expired pending invitations
        $stmtInvites = $pdo->prepare('
            SELECT COUNT(*) 
            FROM organization_invitations 
            WHERE organization_id = ? AND status = "pending" AND expires_at > NOW()
        ');
        $stmtInvites->execute([$organizationId]);
        $pendingInvites = (int) $stmtInvites->fetchColumn();

        $totalSeats = $activeMembers + $pendingInvites;

        if (!$isUnlimited && $totalSeats >= $limit) {
            return [
                'allowed' => false,
                'reason' => "You have reached your plan limit of {$limit} team member" . ($limit === 1 ? '' : 's') . ". Upgrade your subscription to invite more team members.",
                'code' => 'TEAM_LIMIT_REACHED',
                'limit' => $limit,
                'used' => $totalSeats,
                'active_members' => $activeMembers,
                'pending_invitations' => $pendingInvites,
                'upgrade_required' => true
            ];
        }

        return [
            'allowed' => true,
            'limit' => $limit,
            'used' => $totalSeats,
            'active_members' => $activeMembers,
            'pending_invitations' => $pendingInvites,
            'is_unlimited' => $isUnlimited,
            'remaining' => $isUnlimited ? -1 : max(0, $limit - $totalSeats)
        ];
    }

    /**
     * Enforce team member limit
     */
    public static function enforceTeamLimit(PDO $pdo, int $organizationId): void
    {
        $check = self::canInviteTeamMember($pdo, $organizationId);
        if (!$check['allowed']) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $check['reason'],
                'code' => $check['code'],
                'limit' => $check['limit'],
                'used' => $check['used'],
                'upgrade_required' => true,
                'upgrade_url' => '/dashboard/billing/'
            ]);
            exit;
        }
    }

    /**
     * Format byte count into human-friendly representation (B, KB, MB, GB)
     */
    public static function formatStorageSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 KB';
        }
        if ($bytes < 1024) {
            return "{$bytes} B";
        }
        if ($bytes < 1024 * 1024) {
            $kb = round($bytes / 1024, 1);
            return ($kb == (int)$kb ? (int)$kb : $kb) . ' KB';
        }
        if ($bytes < 1024 * 1024 * 1024) {
            $mb = round($bytes / (1024 * 1024), 2);
            return ($mb == (int)$mb ? (int)$mb : $mb) . ' MB';
        }
        $gb = round($bytes / (1024 * 1024 * 1024), 2);
        return ($gb == (int)$gb ? (int)$gb : $gb) . ' GB';
    }

    /**
     * Check if organization has capacity to upload a file of given size
     */
    public static function canUploadStorage(PDO $pdo, int $organizationId, int $fileSizeBytes = 0): array
    {
        $sub = self::getSubscription($pdo, $organizationId);
        $planName = $sub['plan_name'] ?? 'Free';
        $planSlug = $sub['plan_slug'] ?? 'free';

        if (!self::isSubscriptionOperational($sub)) {
            $limitMb = (int) ($sub['kb_storage_limit_mb'] ?? 1);
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please update your subscription to upload knowledge base files.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit_mb' => $limitMb,
                'limit_bytes' => $limitMb * 1024 * 1024,
                'limit_formatted' => self::formatStorageSize($limitMb * 1024 * 1024),
                'used_bytes' => 0,
                'used_mb' => 0,
                'used_formatted' => '0 KB',
                'remaining_bytes' => 0,
                'remaining_formatted' => '0 KB',
                'percent_used' => 100,
                'max_file_size_bytes' => $limitMb * 1024 * 1024,
                'max_file_size_formatted' => self::formatStorageSize($limitMb * 1024 * 1024),
                'plan_name' => $planName,
                'plan_slug' => $planSlug,
                'upgrade_required' => true
            ];
        }

        $limitMb = (int) ($sub['kb_storage_limit_mb'] ?? 1);
        $isUnlimited = ($limitMb === -1);
        $maxStorageBytes = $isUnlimited ? PHP_INT_MAX : ($limitMb * 1024 * 1024);

        // Maximum single file upload limit derived from organization's current plan
        $maxSingleFileBytes = $isUnlimited ? (50 * 1024 * 1024) : $maxStorageBytes;
        $maxSingleFileFormatted = self::formatStorageSize($maxSingleFileBytes);

        // Calculate actual storage used across all documents owned by this organization
        $stmtDocs = $pdo->prepare('
            SELECT d.file_path
            FROM documents d
            JOIN bots b ON b.id = d.bot_id
            WHERE b.organization_id = :org_id
        ');
        $stmtDocs->execute([':org_id' => $organizationId]);
        $docPaths = $stmtDocs->fetchAll(PDO::FETCH_COLUMN);

        $totalBytes = 0;
        foreach ($docPaths as $p) {
            if (!empty($p)) {
                $fullPath = null;
                if (file_exists($p) && is_file($p)) {
                    $fullPath = $p;
                } else {
                    $c1 = dirname(__DIR__, 2) . '/' . ltrim((string) $p, '/\\');
                    if (file_exists($c1) && is_file($c1)) {
                        $fullPath = $c1;
                    } else {
                        $c2 = '/var/www/html/' . ltrim((string) $p, '/\\');
                        if (file_exists($c2) && is_file($c2)) {
                            $fullPath = $c2;
                        }
                    }
                }
                if ($fullPath && is_file($fullPath)) {
                    $totalBytes += (int) filesize($fullPath);
                }
            }
        }

        $usedMb = round($totalBytes / (1024 * 1024), 2);
        $usedFormatted = self::formatStorageSize($totalBytes);
        $limitFormatted = $isUnlimited ? 'Unlimited' : self::formatStorageSize($maxStorageBytes);
        $remainingBytes = $isUnlimited ? PHP_INT_MAX : max(0, $maxStorageBytes - $totalBytes);
        $remainingFormatted = $isUnlimited ? 'Unlimited' : self::formatStorageSize($remainingBytes);
        $percentUsed = $isUnlimited ? 0.0 : (float) number_format(min(100.0, ($totalBytes / max(1, $maxStorageBytes)) * 100), 1);

        // Check 1: Single file size exceeds plan's single file limit
        if ($fileSizeBytes > 0 && !$isUnlimited && $fileSizeBytes > $maxSingleFileBytes) {
            $formattedFile = self::formatStorageSize($fileSizeBytes);
            return [
                'allowed' => false,
                'reason' => "File size ({$formattedFile}) exceeds your {$planName} plan limit of {$maxSingleFileFormatted}.",
                'code' => 'FILE_SIZE_LIMIT_EXCEEDED',
                'limit_mb' => $limitMb,
                'limit_bytes' => $maxStorageBytes,
                'limit_formatted' => $limitFormatted,
                'used_bytes' => $totalBytes,
                'used_mb' => $usedMb,
                'used_formatted' => $usedFormatted,
                'percent_used' => $percentUsed,
                'remaining_bytes' => $remainingBytes,
                'remaining_formatted' => $remainingFormatted,
                'max_file_size_bytes' => $maxSingleFileBytes,
                'max_file_size_formatted' => $maxSingleFileFormatted,
                'plan_name' => $planName,
                'plan_slug' => $planSlug,
                'upgrade_required' => true
            ];
        }

        // Check 2: Uploading this file would exceed overall storage quota
        $projectedBytes = $totalBytes + max(0, $fileSizeBytes);
        $projectedMb = round($projectedBytes / (1024 * 1024), 2);

        if (!$isUnlimited && $projectedBytes > $maxStorageBytes) {
            $reason = ($fileSizeBytes > 0)
                ? "Uploading this file would exceed your knowledge base storage limit of {$limitFormatted} ({$usedFormatted} currently used, {$remainingFormatted} remaining). Upgrade your plan to add more files."
                : "Your knowledge base storage limit of {$limitFormatted} has been reached ({$usedFormatted} used). Upgrade your plan to add more files.";

            return [
                'allowed' => false,
                'reason' => $reason,
                'code' => 'STORAGE_LIMIT_REACHED',
                'limit_mb' => $limitMb,
                'limit_bytes' => $maxStorageBytes,
                'limit_formatted' => $limitFormatted,
                'used_bytes' => $totalBytes,
                'used_mb' => $usedMb,
                'used_formatted' => $usedFormatted,
                'projected_bytes' => $projectedBytes,
                'projected_mb' => $projectedMb,
                'remaining_bytes' => $remainingBytes,
                'remaining_formatted' => $remainingFormatted,
                'percent_used' => $percentUsed,
                'max_file_size_bytes' => $maxSingleFileBytes,
                'max_file_size_formatted' => $maxSingleFileFormatted,
                'plan_name' => $planName,
                'plan_slug' => $planSlug,
                'upgrade_required' => true
            ];
        }

        return [
            'allowed' => true,
            'limit_mb' => $limitMb,
            'limit_bytes' => $maxStorageBytes,
            'limit_formatted' => $limitFormatted,
            'used_bytes' => $totalBytes,
            'used_mb' => $usedMb,
            'used_formatted' => $usedFormatted,
            'projected_bytes' => $projectedBytes,
            'projected_mb' => $projectedMb,
            'remaining_bytes' => $remainingBytes,
            'remaining_formatted' => $remainingFormatted,
            'percent_used' => $percentUsed,
            'max_file_size_bytes' => $maxSingleFileBytes,
            'max_file_size_formatted' => $maxSingleFileFormatted,
            'is_unlimited' => $isUnlimited,
            'plan_name' => $planName,
            'plan_slug' => $planSlug,
            'upgrade_required' => false
        ];
    }

    /**
     * Enforce storage upload limit
     */
    public static function enforceStorageLimit(PDO $pdo, int $organizationId, int $fileSizeBytes = 0): void
    {
        $check = self::canUploadStorage($pdo, $organizationId, $fileSizeBytes);
        if (!$check['allowed']) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $check['reason'],
                'code' => $check['code'],
                'limit_mb' => $check['limit_mb'],
                'limit_formatted' => $check['limit_formatted'] ?? ($check['limit_mb'] . ' MB'),
                'used_bytes' => $check['used_bytes'] ?? 0,
                'used_formatted' => $check['used_formatted'] ?? '0 KB',
                'remaining_formatted' => $check['remaining_formatted'] ?? '0 KB',
                'max_file_size_formatted' => $check['max_file_size_formatted'] ?? ($check['limit_mb'] . ' MB'),
                'plan_name' => $check['plan_name'] ?? 'Free',
                'upgrade_required' => true,
                'upgrade_url' => '/dashboard/billing/'
            ]);
            exit;
        }
    }

    /**
     * Check feature entitlement access
     */
    public static function canAccessFeature(PDO $pdo, int $organizationId, string $featureKey): array
    {
        $sub = self::getSubscription($pdo, $organizationId);
        $flags = self::getFeatureFlags($sub);

        $hasAccess = (bool) ($flags[$featureKey] ?? false);

        if (!$hasAccess) {
            $featureNames = [
                'automations' => 'Automation Engine',
                'webhooks' => 'Real-Time Webhooks',
                'api_access' => 'REST API Access',
                'lead_crm' => 'Lead Qualification & CRM',
                'custom_branding' => 'Custom Branding & Appearance',
                'export_contacts' => 'Contact & Lead Data Export',
                'advanced_analytics' => 'Advanced Analytics & Metrics',
                'sentiment_analysis' => 'AI Sentiment Analysis',
                'sla_monitoring' => 'SLA Policies & Breach Tracking'
            ];
            $friendlyName = $featureNames[$featureKey] ?? ucfirst(str_replace('_', ' ', $featureKey));
            $reason = ($featureKey === 'automations')
                ? "Automation Engine is not available on your {$sub['plan_name']} plan. Upgrade your plan to unlock this feature."
                : "The '{$friendlyName}' feature is not included in your {$sub['plan_name']} plan. Upgrade your plan to unlock this feature.";

            return [
                'allowed' => false,
                'reason' => $reason,
                'code' => 'FEATURE_RESTRICTED',
                'feature' => $featureKey,
                'plan_name' => $sub['plan_name'],
                'upgrade_required' => true
            ];
        }

        return [
            'allowed' => true,
            'feature' => $featureKey,
            'plan_name' => $sub['plan_name']
        ];
    }

    /**
     * Enforce feature entitlement access
     */
    public static function enforceFeatureAccess(PDO $pdo, int $organizationId, string $featureKey): void
    {
        $check = self::canAccessFeature($pdo, $organizationId, $featureKey);
        if (!$check['allowed']) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $check['reason'],
                'code' => $check['code'],
                'feature' => $check['feature'],
                'upgrade_required' => true,
                'upgrade_url' => '/dashboard/billing/'
            ]);
            exit;
        }
    }

    /**
     * Get complete entitlement and quota status for customer dashboard
     */
    public static function getEntitlements(PDO $pdo, int $organizationId): array
    {
        $sub = self::getSubscription($pdo, $organizationId);
        $flags = self::getFeatureFlags($sub);
        $isOperational = self::isSubscriptionOperational($sub);
        $hasActivePlan = !empty($sub['plan_id']) && $sub['status'] !== 'no_plan' && $isOperational;

        $agentCheck = self::canCreateAgent($pdo, $organizationId);
        $msgCheck = self::canSendMessage($pdo, $organizationId);
        $teamCheck = self::canInviteTeamMember($pdo, $organizationId);
        $storageCheck = self::canUploadStorage($pdo, $organizationId, 0);

        return [
            'has_active_plan' => $hasActivePlan,
            'plan' => $hasActivePlan ? [
                'id' => (int) $sub['plan_id'],
                'name' => $sub['plan_name'],
                'slug' => $sub['plan_slug'],
                'description' => $sub['plan_description'],
                'price_inr' => (float) ($sub['price_inr'] ?? 0.0),
                'billing_interval' => $sub['billing_interval'] ?? 'monthly',
                'max_agents' => (int) ($sub['max_agents'] ?? 1),
                'monthly_messages_quota' => (int) ($sub['monthly_messages_quota'] ?? 500),
                'max_team_members' => (int) ($sub['max_team_members'] ?? 2),
                'kb_storage_limit_mb' => (int) ($sub['kb_storage_limit_mb'] ?? 10)
            ] : null,
            'subscription' => [
                'id' => $sub['subscription_id'],
                'plan_id' => !empty($sub['plan_id']) ? (int) $sub['plan_id'] : null,
                'plan_name' => $sub['plan_name'] ?? null,
                'plan_slug' => $sub['plan_slug'] ?? null,
                'status' => $sub['status'],
                'billing_cycle' => $sub['billing_cycle'] ?? 'monthly',
                'is_operational' => $isOperational,
                'current_period_start' => $sub['current_period_start'],
                'current_period_end' => $sub['current_period_end'],
                'cancel_at_period_end' => (bool) ($sub['cancel_at_period_end'] ?? false)
            ],
            'trial' => [
                'is_trial' => (bool) ($sub['is_trial'] ?? ($sub['status'] === 'trialing')),
                'status' => $sub['status'],
                'trial_used' => (bool) ($sub['trial_used'] ?? false),
                'trial_eligible' => (bool) ($sub['trial_eligible'] ?? false),
                'trial_activated_at' => $sub['trial_activated_at'] ?? null,
                'trial_ends_at' => $sub['trial_ends_at'] ?? null,
                'hours_remaining' => (float) ($sub['trial_hours_remaining'] ?? 0.0)
            ],
            'flags' => $flags,
            'quotas' => [
                'agents' => [
                    'limit' => $agentCheck['limit'],
                    'used' => $agentCheck['used'],
                    'is_unlimited' => $agentCheck['is_unlimited'] ?? false,
                    'can_create' => $agentCheck['allowed'],
                    'remaining' => $agentCheck['remaining'] ?? 0
                ],
                'messages' => [
                    'limit' => $msgCheck['limit'],
                    'used' => $msgCheck['used'],
                    'is_unlimited' => $msgCheck['is_unlimited'] ?? false,
                    'can_send' => $msgCheck['allowed'],
                    'remaining' => $msgCheck['remaining'] ?? 0
                ],
                'team' => [
                    'limit' => $teamCheck['limit'],
                    'used' => $teamCheck['used'],
                    'is_unlimited' => $teamCheck['is_unlimited'] ?? false,
                    'can_invite' => $teamCheck['allowed'],
                    'remaining' => $teamCheck['remaining'] ?? 0
                ],
                'storage' => [
                    'limit_mb' => $storageCheck['limit_mb'],
                    'limit_bytes' => $storageCheck['limit_bytes'] ?? ($storageCheck['limit_mb'] * 1024 * 1024),
                    'limit_formatted' => $storageCheck['limit_formatted'] ?? ($storageCheck['limit_mb'] . ' MB'),
                    'used_bytes' => $storageCheck['used_bytes'] ?? 0,
                    'used_mb' => $storageCheck['used_mb'],
                    'used_formatted' => $storageCheck['used_formatted'] ?? '0 KB',
                    'percent_used' => $storageCheck['percent_used'] ?? 0,
                    'is_unlimited' => $storageCheck['is_unlimited'] ?? false,
                    'can_upload' => $storageCheck['allowed'],
                    'remaining_bytes' => $storageCheck['remaining_bytes'] ?? 0,
                    'remaining_mb' => $storageCheck['remaining_mb'] ?? 0,
                    'remaining_formatted' => $storageCheck['remaining_formatted'] ?? '0 KB',
                    'max_file_size_bytes' => $storageCheck['max_file_size_bytes'] ?? ($storageCheck['limit_mb'] * 1024 * 1024),
                    'max_file_size_formatted' => $storageCheck['max_file_size_formatted'] ?? ($storageCheck['limit_mb'] . ' MB')
                ]
            ],
            'features' => $flags,
            'external_channels' => self::getExternalChannelEntitlement($pdo, $organizationId)
        ];
    }

    /**
     * Evaluate whether an organization is entitled to connect or use an external channel.
     * Rules: Free = Website only (0) | Starter = 1 external channel | Pro = All (-1) | Enterprise = Custom.
     *
     * @return array<string, mixed>
     */
    public static function getExternalChannelEntitlement(
        PDO $pdo,
        int $organizationId,
        string $channelType = '',
        ?int $updatingIntegrationId = null
    ): array {
        $sub = self::getSubscription($pdo, $organizationId);
        $planId = (int) ($sub['plan_id'] ?? 0);
        $planSlug = strtolower((string) ($sub['plan_slug'] ?? 'free'));
        $planName = (string) ($sub['plan_name'] ?? 'Free');
        $cleanChannel = strtolower(trim($channelType));

        if (!self::isSubscriptionOperational($sub) || $planId <= 0) {
            return [
                'allowed' => false,
                'code' => 'SUBSCRIPTION_INACTIVE',
                'reason' => 'Your subscription is inactive. Please select or renew a plan to connect external channels.',
                'plan_slug' => $planSlug,
                'plan_name' => $planName,
                'max_external_channels' => 0,
                'active_external_channels' => [],
                'active_count' => 0,
                'allowed_channels' => [],
                'upgrade_required' => true,
            ];
        }

        $maxExternal = match ($planSlug) {
            'starter' => 1,
            'growth', 'pro', 'enterprise' => -1,
            default => 0,
        };
        $allowedChannels = null;

        try {
            $pStmt = $pdo->prepare('SELECT max_external_channels, allowed_channels FROM plans WHERE id = ? LIMIT 1');
            $pStmt->execute([$planId]);
            $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
            if ($pRow) {
                $maxExternal = (int) $pRow['max_external_channels'];
                if (!empty($pRow['allowed_channels'])) {
                    $decoded = json_decode((string) $pRow['allowed_channels'], true);
                    if (is_array($decoded)) {
                        $allowedChannels = array_values(array_map(static fn($v) => strtolower(trim((string) $v)), $decoded));
                    }
                }
            }
        } catch (\Throwable $e) {
            // Safe fallback to slug defaults if columns unavailable
        }

        // Enterprise custom channel allowlist in plans.allowed_channels or features JSON
        $isEmailProvider = in_array($cleanChannel, ['email_gmail', 'email_microsoft'], true);
        $channelAllowed = ($allowedChannels === null || $cleanChannel === '')
            || in_array($cleanChannel, $allowedChannels, true)
            || ($isEmailProvider && in_array('email', $allowedChannels, true));
        if (!$channelAllowed) {
            return [
                'allowed' => false,
                'code' => 'CHANNEL_NOT_INCLUDED_IN_PLAN',
                'reason' => "Channel '{$cleanChannel}' is not enabled on your custom {$planName} plan.",
                'plan_slug' => $planSlug,
                'plan_name' => $planName,
                'max_external_channels' => $maxExternal,
                'active_external_channels' => [],
                'active_count' => 0,
                'allowed_channels' => $allowedChannels,
                'upgrade_required' => true,
            ];
        }

        $ciStmt = $pdo->prepare(
            'SELECT id, channel_type
             FROM channel_integrations
             WHERE organization_id = ?
               AND status = "active"
               AND channel_type != "website"'
        );
        $ciStmt->execute([$organizationId]);
        $activeRows = $ciStmt->fetchAll(PDO::FETCH_ASSOC);

        $activeChannelTypes = [];
        $otherActiveTypes = [];
        foreach ($activeRows as $row) {
            $t = strtolower(trim((string) $row['channel_type']));
            $id = (int) $row['id'];
            if (!in_array($t, $activeChannelTypes, true)) {
                $activeChannelTypes[] = $t;
            }
            $isSameUpdating = ($updatingIntegrationId !== null && $updatingIntegrationId > 0 && $id === $updatingIntegrationId)
                || ($cleanChannel !== '' && $t === $cleanChannel);
            if (!$isSameUpdating && !in_array($t, $otherActiveTypes, true)) {
                $otherActiveTypes[] = $t;
            }
        }

        if ($maxExternal === 0) {
            return [
                'allowed' => false,
                'code' => 'CHANNEL_ENTITLEMENT_DENIED',
                'reason' => "External channels are unavailable on the {$planName} plan (Website Chat only). Upgrade to Starter or Pro to connect channels like Instagram Direct.",
                'plan_slug' => $planSlug,
                'plan_name' => $planName,
                'max_external_channels' => 0,
                'active_external_channels' => $activeChannelTypes,
                'active_count' => count($activeChannelTypes),
                'allowed_channels' => $allowedChannels,
                'upgrade_required' => true,
            ];
        }

        if ($maxExternal > 0 && count($otherActiveTypes) >= $maxExternal) {
            $activeList = implode(', ', array_map('ucfirst', $otherActiveTypes));
            return [
                'allowed' => false,
                'code' => 'EXTERNAL_CHANNEL_LIMIT_REACHED',
                'reason' => "Your {$planName} plan includes {$maxExternal} active external channel (currently connected: {$activeList}). Disconnect it or upgrade to Pro for all channels.",
                'plan_slug' => $planSlug,
                'plan_name' => $planName,
                'max_external_channels' => $maxExternal,
                'active_external_channels' => $activeChannelTypes,
                'active_count' => count($activeChannelTypes),
                'allowed_channels' => $allowedChannels,
                'upgrade_required' => true,
            ];
        }

        return [
            'allowed' => true,
            'code' => 'OK',
            'reason' => null,
            'plan_slug' => $planSlug,
            'plan_name' => $planName,
            'max_external_channels' => $maxExternal,
            'active_external_channels' => $activeChannelTypes,
            'active_count' => count($activeChannelTypes),
            'allowed_channels' => $allowedChannels,
            'upgrade_required' => false,
        ];
    }

    /**
     * Terminate with HTTP 403 JSON when an organization is not entitled to connect/use an external channel.
     */
    public static function enforceExternalChannelLimit(
        PDO $pdo,
        int $organizationId,
        string $channelType,
        ?int $updatingIntegrationId = null
    ): void {
        $check = self::getExternalChannelEntitlement($pdo, $organizationId, $channelType, $updatingIntegrationId);
        if (empty($check['allowed'])) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'error' => $check['reason'],
                'code' => $check['code'],
                'plan_slug' => $check['plan_slug'],
                'plan_name' => $check['plan_name'],
                'max_external_channels' => $check['max_external_channels'],
                'active_external_channels' => $check['active_external_channels'],
                'upgrade_required' => true,
                'upgrade_url' => '/dashboard/billing/',
            ]);
            exit;
        }
    }
}

