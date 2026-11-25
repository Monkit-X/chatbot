<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\BillingService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Only POST is supported.']);
        exit;
    }

    // 1. Require Authenticated Customer with billing permission
    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('billing.manage');

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    if ($organizationId <= 0 || $userId <= 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Authentication required.']);
        exit;
    }

    // 2. Validate CSRF Token
    $rawInput = file_get_contents('php://input');
    $bodyData = !empty($rawInput) ? json_decode($rawInput, true) : [];
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($bodyData['csrf_token'] ?? '');
    if (empty($csrfToken) || !hash_equals(SaaSAuth::csrfToken(), (string)$csrfToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid or missing CSRF token.']);
        exit;
    }

    $pdo = Database::getConnection();

    // 3. Begin Transaction with Row-Level Locking for Concurrency Protection
    $pdo->beginTransaction();

    try {
        // Lock organization row to prevent race conditions & concurrent duplicate activations
        $stmtOrg = $pdo->prepare('
            SELECT id, name, trial_used, trial_activated_at
            FROM organizations
            WHERE id = :org_id
            FOR UPDATE
        ');
        $stmtOrg->execute([':org_id' => $organizationId]);
        $org = $stmtOrg->fetch(PDO::FETCH_ASSOC);

        if (!$org) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Organization not found.']);
            exit;
        }

        // Enforce: Exactly one trial per customer/organization (persistent check)
        if ((int) ($org['trial_used'] ?? 0) === 1 || !empty($org['trial_activated_at'])) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Your organization has already used its one-time 72-hour free trial. Please purchase a paid plan to continue.',
                'code' => 'TRIAL_ALREADY_USED',
                'trial_used' => true
            ]);
            exit;
        }

        // Check current subscription status
        $stmtSub = $pdo->prepare('
            SELECT os.id, os.plan_id, os.status, os.trial_activated_at, os.trial_ends_at, p.slug AS plan_slug, p.price_paise
            FROM organization_subscriptions os
            JOIN plans p ON p.id = os.plan_id
            WHERE os.organization_id = :org_id
            LIMIT 1
            FOR UPDATE
        ');
        $stmtSub->execute([':org_id' => $organizationId]);
        $sub = $stmtSub->fetch(PDO::FETCH_ASSOC);

        // Enforce trial history even if subscription row retained prior trial timestamps without org flag
        if (
            $sub && (
                !empty($sub['trial_activated_at']) ||
                !empty($sub['trial_ends_at']) ||
                ($sub['plan_slug'] === 'free' && in_array(strtolower((string) $sub['status']), ['expired', 'canceled', 'suspended'], true))
            )
        ) {
            if ($sub['status'] === 'trialing' && !empty($sub['trial_ends_at']) && strtotime($sub['trial_ends_at']) > time()) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'error' => 'Your 72-hour free trial is already active.',
                    'code' => 'TRIAL_ALREADY_ACTIVE',
                    'trial_ends_at' => $sub['trial_ends_at']
                ]);
                exit;
            }

            $pdo->prepare('UPDATE organizations SET trial_used = 1, updated_at = NOW() WHERE id = :org_id AND trial_used = 0')
                ->execute([':org_id' => $organizationId]);
            $pdo->commit();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Your organization has already used its one-time 72-hour free trial. Please purchase a paid plan to continue.',
                'code' => 'TRIAL_ALREADY_USED',
                'trial_used' => true
            ]);
            exit;
        }

        // Disallow trial activation if already on an active paid plan
        if ($sub && $sub['status'] === 'active' && (int)$sub['price_paise'] > 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Your organization already has an active paid subscription.',
                'code' => 'ACTIVE_PAID_SUBSCRIPTION'
            ]);
            exit;
        }

        // Disallow if already trialing and trial is still active
        if ($sub && $sub['status'] === 'trialing' && !empty($sub['trial_ends_at']) && strtotime($sub['trial_ends_at']) > time()) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Your 72-hour free trial is already active.',
                'code' => 'TRIAL_ALREADY_ACTIVE',
                'trial_ends_at' => $sub['trial_ends_at']
            ]);
            exit;
        }

        // Validate Free plan exists and is trial eligible
        $stmtPlan = $pdo->prepare('
            SELECT id, name, slug, trial_days, trial_eligible, max_agents
            FROM plans
            WHERE slug = "free" AND is_active = 1
            LIMIT 1
            FOR UPDATE
        ');
        $stmtPlan->execute();
        $freePlan = $stmtPlan->fetch(PDO::FETCH_ASSOC);

        if (!$freePlan || (int)($freePlan['trial_eligible'] ?? 0) !== 1) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Free trial is currently disabled by administrator.',
                'code' => 'TRIAL_DISABLED'
            ]);
            exit;
        }

        // Calculate exact 72-hour timestamps
        $now = date('Y-m-d H:i:s');
        $trialDays = max(1, (int)($freePlan['trial_days'] ?? 3));
        $durationHours = $trialDays * 24; // Exactly 72 hours
        $trialEndsAt = date('Y-m-d H:i:s', strtotime("+{$durationHours} hours"));

        // 4. Update organization: mark trial_used = 1
        $stmtUpdateOrg = $pdo->prepare('
            UPDATE organizations
            SET trial_used = 1,
                trial_activated_at = :activated_at,
                updated_at = NOW()
            WHERE id = :org_id
        ');
        $stmtUpdateOrg->execute([
            ':activated_at' => $now,
            ':org_id' => $organizationId
        ]);

        // 5. Upsert subscription record with status = 'trialing'
        $stmtUpsertSub = $pdo->prepare('
            INSERT INTO organization_subscriptions (
                organization_id, plan_id, billing_cycle, status,
                current_period_start, current_period_end,
                trial_activated_at, trial_ends_at,
                suspended_at, suspension_reason,
                cancel_at_period_end, created_at, updated_at
            ) VALUES (
                :org_id, :plan_id, "monthly", "trialing",
                :p_start, :p_end,
                :t_start, :t_end,
                NULL, NULL,
                0, NOW(), NOW()
            ) ON DUPLICATE KEY UPDATE
                plan_id = VALUES(plan_id),
                billing_cycle = "monthly",
                status = "trialing",
                current_period_start = VALUES(current_period_start),
                current_period_end = VALUES(current_period_end),
                trial_activated_at = VALUES(trial_activated_at),
                trial_ends_at = VALUES(trial_ends_at),
                suspended_at = NULL,
                suspension_reason = NULL,
                cancel_at_period_end = 0,
                updated_at = NOW()
        ');
        $stmtUpsertSub->execute([
            ':org_id' => $organizationId,
            ':plan_id' => $freePlan['id'],
            ':p_start' => $now,
            ':p_end' => $trialEndsAt,
            ':t_start' => $now,
            ':t_end' => $trialEndsAt
        ]);

        // 6. Restore / Activate default agent if paused
        $stmtUnpause = $pdo->prepare('
            UPDATE bots
            SET status = "active", updated_at = NOW()
            WHERE organization_id = :org_id AND status = "paused"
            ORDER BY id ASC
            LIMIT 1
        ');
        $stmtUnpause->execute([':org_id' => $organizationId]);

        // 7. Audit Log
        BillingService::logAudit(
            $pdo,
            $organizationId,
            $userId,
            'billing.trial_activated',
            'organization_subscriptions',
            (int) $freePlan['id'],
            [
                'plan_name' => $freePlan['name'],
                'duration_hours' => $durationHours,
                'trial_activated_at' => $now,
                'trial_ends_at' => $trialEndsAt
            ]
        );

        $pdo->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Your 3-Day Free Trial (72 hours) has been activated successfully.',
            'redirect' => '/onboarding/',
            'trial' => [
                'status' => 'trialing',
                'plan_id' => (int) $freePlan['id'],
                'plan_name' => $freePlan['name'],
                'duration_hours' => $durationHours,
                'activated_at' => $now,
                'ends_at' => $trialEndsAt,
                'hours_remaining' => $durationHours,
                'is_active' => true
            ]
        ]);

    } catch (Throwable $txErr) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $txErr;
    }

} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

