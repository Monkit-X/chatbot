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
        $slug = strtolower((string) ($plan['slug'] ?? 'free'));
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
                'priority_support' => false
            ],
            'starter' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => false,
                'webhooks' => false,
                'api_access' => false,
                'custom_branding' => true,
                'priority_support' => false
            ],
            'growth' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => true,
                'webhooks' => true,
                'api_access' => true,
                'custom_branding' => true,
                'priority_support' => true
            ],
            'pro' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => true,
                'webhooks' => true,
                'api_access' => true,
                'custom_branding' => true,
                'priority_support' => true
            ],
            'enterprise' => [
                'widget' => true,
                'knowledge_base' => true,
                'lead_crm' => true,
                'automations' => true,
                'webhooks' => true,
                'api_access' => true,
                'custom_branding' => true,
                'priority_support' => true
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

        return $flags;
    }

    /**
     * Check if a subscription is currently valid for creating resources and processing traffic.
     * Block creation/billable operations if status is 'canceled', 'past_due', or 'incomplete'.
     */
    public static function isSubscriptionOperational(array $subscription): bool
    {
        $status = strtolower((string) ($subscription['status'] ?? 'active'));

        // 'active' and 'trialing' are operational
        if (in_array($status, ['active', 'trialing'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Check if organization can create an additional agent
     */
    public static function canCreateAgent(PDO $pdo, int $organizationId): array
    {
        $sub = self::getSubscription($pdo, $organizationId);

        if (!self::isSubscriptionOperational($sub)) {
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please reactivate or upgrade your subscription to create agents.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit' => (int) $sub['max_agents'],
                'used' => 0,
                'upgrade_required' => true
            ];
        }

        $limit = (int) $sub['max_agents'];
        $isUnlimited = ($limit === -1);

        // Count current agents for this organization
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM bots WHERE organization_id = ?');
        $stmt->execute([$organizationId]);
        $used = (int) $stmt->fetchColumn();

        if (!$isUnlimited && $used >= $limit) {
            return [
                'allowed' => false,
                'reason' => "You have reached your plan limit of {$limit} agent" . ($limit === 1 ? '' : 's') . ". Upgrade your subscription to create more agents.",
                'code' => 'AGENT_LIMIT_REACHED',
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
                'limit' => (int) $sub['monthly_messages_quota'],
                'used' => 0,
                'upgrade_required' => true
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
                'limit' => (int) $sub['max_team_members'],
                'used' => 0,
                'upgrade_required' => true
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
     * Check if organization has capacity to upload a file of given size
     */
    public static function canUploadStorage(PDO $pdo, int $organizationId, int $fileSizeBytes = 0): array
    {
        $sub = self::getSubscription($pdo, $organizationId);

        if (!self::isSubscriptionOperational($sub)) {
            return [
                'allowed' => false,
                'reason' => "Your subscription is currently {$sub['status']}. Please update your subscription to upload knowledge base files.",
                'code' => 'SUBSCRIPTION_INACTIVE',
                'limit_mb' => (int) $sub['kb_storage_limit_mb'],
                'used_mb' => 0,
                'upgrade_required' => true
            ];
        }

        $limitMb = (int) $sub['kb_storage_limit_mb'];
        $isUnlimited = ($limitMb === -1);

        // Calculate actual storage used across all documents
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
            if (!empty($p) && file_exists($p)) {
                $totalBytes += (int) filesize($p);
            }
        }

        $projectedBytes = $totalBytes + max(0, $fileSizeBytes);
        $usedMb = round($totalBytes / (1024 * 1024), 2);
        $projectedMb = round($projectedBytes / (1024 * 1024), 2);

        $maxBytes = $limitMb * 1024 * 1024;

        if (!$isUnlimited && $projectedBytes > $maxBytes) {
            return [
                'allowed' => false,
                'reason' => "Your knowledge storage limit of {$limitMb} MB has been reached. Upgrade your plan to add more files.",
                'code' => 'STORAGE_LIMIT_REACHED',
                'limit_mb' => $limitMb,
                'used_mb' => $usedMb,
                'projected_mb' => $projectedMb,
                'upgrade_required' => true
            ];
        }

        return [
            'allowed' => true,
            'limit_mb' => $limitMb,
            'used_mb' => $usedMb,
            'is_unlimited' => $isUnlimited,
            'remaining_mb' => $isUnlimited ? -1 : max(0, round(($maxBytes - $totalBytes) / (1024 * 1024), 2))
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
                'used_mb' => $check['used_mb'],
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
                'automations' => 'Automation Engine & Triggers',
                'webhooks' => 'Real-Time Webhooks',
                'api_access' => 'REST API Access',
                'lead_crm' => 'Lead Qualification & CRM',
                'custom_branding' => 'Custom Branding & Appearance'
            ];
            $friendlyName = $featureNames[$featureKey] ?? ucfirst(str_replace('_', ' ', $featureKey));

            return [
                'allowed' => false,
                'reason' => "The '{$friendlyName}' feature is not included in your {$sub['plan_name']} plan. Upgrade your plan to unlock this feature.",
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

        $agentCheck = self::canCreateAgent($pdo, $organizationId);
        $msgCheck = self::canSendMessage($pdo, $organizationId);
        $teamCheck = self::canInviteTeamMember($pdo, $organizationId);
        $storageCheck = self::canUploadStorage($pdo, $organizationId, 0);

        return [
            'plan' => [
                'id' => $sub['plan_id'],
                'name' => $sub['plan_name'],
                'slug' => $sub['plan_slug'],
                'description' => $sub['plan_description'],
                'price_inr' => $sub['price_inr'],
                'billing_interval' => $sub['billing_interval']
            ],
            'subscription' => [
                'id' => $sub['subscription_id'],
                'status' => $sub['status'],
                'is_operational' => self::isSubscriptionOperational($sub),
                'current_period_start' => $sub['current_period_start'],
                'current_period_end' => $sub['current_period_end'],
                'cancel_at_period_end' => $sub['cancel_at_period_end']
            ],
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
                    'used_mb' => $storageCheck['used_mb'],
                    'is_unlimited' => $storageCheck['is_unlimited'] ?? false,
                    'can_upload' => $storageCheck['allowed'],
                    'remaining_mb' => $storageCheck['remaining_mb'] ?? 0
                ]
            ],
            'features' => $flags
        ];
    }
}

