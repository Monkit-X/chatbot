<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';
require_once __DIR__ . '/../../../../app/Services/QdrantService.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    // -------------------------------------------------------------
    // GET: List Accounts in Deletion Queue & Historical Log
    // -------------------------------------------------------------
    if ($method === 'GET') {
        // Find suspended organizations and those with pending deletion requests
        $stmtQueue = $pdo->query('
            SELECT 
                o.id,
                o.name,
                o.slug,
                o.status as organization_status,
                o.created_at as account_created_at,
                sub.status as subscription_status,
                sub.suspended_at,
                sub.suspension_reason,
                p.name as plan_name,
                (SELECT COUNT(*) FROM bots b WHERE b.organization_id = o.id) as bots_count,
                (SELECT COUNT(*) FROM organization_members om WHERE om.organization_id = o.id) as users_count,
                (SELECT COUNT(*) FROM documents d JOIN bots b ON b.id = d.bot_id WHERE b.organization_id = o.id) as documents_count,
                (SELECT COUNT(*) FROM billing_payments pay WHERE pay.organization_id = o.id) as payments_count,
                (SELECT COALESCE(SUM(pay.amount_paise), 0) / 100 FROM billing_payments pay WHERE pay.organization_id = o.id AND pay.status = "captured") as total_paid_inr,
                (SELECT COUNT(*) FROM billing_invoices inv WHERE inv.organization_id = o.id) as invoices_count,
                req.id as request_id,
                req.status as request_status,
                req.created_at as requested_at,
                req.approval_reason
            FROM organizations o
            LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
            LEFT JOIN plans p ON p.id = sub.plan_id
            LEFT JOIN organization_deletion_requests req ON req.organization_id = o.id AND req.status = "pending"
            WHERE o.status = "suspended" AND o.id != 1
            ORDER BY sub.suspended_at ASC, o.id ASC
        ');
        $rawQueue = $stmtQueue->fetchAll();

        $queue = [];
        $nowTs = time();

        foreach ($rawQueue as $item) {
            $suspendedAtStr = $item['suspended_at'] ?: $item['account_created_at'];
            $suspendedTs = $suspendedAtStr ? strtotime($suspendedAtStr) : $nowTs;
            $secondsSuspended = max(0, $nowTs - $suspendedTs);
            $daysSuspended = round($secondsSuspended / 86400, 2);

            // Mandatory business rule: Suspended accounts may become deletion-eligible after 3 days (72 hours)
            $isEligible = ($secondsSuspended >= 3 * 86400);
            $eligibleTs = $suspendedTs + (3 * 86400);
            $eligibleAtStr = date('Y-m-d H:i:s', $eligibleTs);

            if ($isEligible) {
                $timeRemainingStr = 'Eligible now for Super Admin approval';
            } else {
                $remSec = (3 * 86400) - $secondsSuspended;
                $remH = ceil($remSec / 3600);
                $timeRemainingStr = "Eligible in ~{$remH} hours";
            }

            $queue[] = [
                'organization_id' => (int) $item['id'],
                'name' => $item['name'],
                'slug' => $item['slug'],
                'organization_status' => $item['organization_status'],
                'subscription_status' => $item['subscription_status'] ?? 'unknown',
                'plan_name' => $item['plan_name'] ?? 'N/A',
                'suspended_at' => $suspendedAtStr,
                'suspension_reason' => $item['suspension_reason'] ?: 'Suspended by system/admin',
                'days_suspended' => $daysSuspended,
                'is_eligible' => $isEligible,
                'eligible_at' => $eligibleAtStr,
                'time_remaining' => $timeRemainingStr,
                'request_id' => $item['request_id'] ? (int) $item['request_id'] : null,
                'request_status' => $item['request_status'] ?: ($isEligible ? 'eligible' : 'ineligible_cooling_period'),
                'resources' => [
                    'bots_count' => (int) $item['bots_count'],
                    'users_count' => (int) $item['users_count'],
                    'documents_count' => (int) $item['documents_count']
                ],
                'financial_records' => [
                    'payments_count' => (int) $item['payments_count'],
                    'total_paid_inr' => (float) $item['total_paid_inr'],
                    'invoices_count' => (int) $item['invoices_count'],
                    'legal_preservation_guarantee' => 'Preserved permanently for accounting & audit compliance'
                ]
            ];
        }

        // Historical deletion requests (approved, rejected, or completed)
        $stmtHistory = $pdo->query('
            SELECT 
                r.id,
                r.organization_id,
                r.organization_name,
                r.organization_slug,
                r.status,
                r.eligibility_reason,
                r.suspended_at,
                r.eligible_at,
                r.approved_at,
                r.approval_reason,
                r.action_taken,
                r.created_at,
                a.name as approved_by_admin_name
            FROM organization_deletion_requests r
            LEFT JOIN admins a ON a.id = r.approved_by_admin_id
            WHERE r.status != "pending"
            ORDER BY r.id DESC
            LIMIT 50
        ');
        $history = $stmtHistory->fetchAll();

        echo json_encode([
            'success' => true,
            'is_super_admin' => AdminAuth::isSuperAdmin(),
            'current_admin' => [
                'id' => AdminAuth::adminId(),
                'name' => AdminAuth::adminName(),
                'role' => AdminAuth::adminRole()
            ],
            'queue' => $queue,
            'queue_count' => count($queue),
            'history' => $history
        ]);
        exit;
    }

    // -------------------------------------------------------------
    // POST: Approve or Reject Deletion (Super Admin Only)
    // -------------------------------------------------------------
    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = (string) ($input['action'] ?? '');
        $orgId = (int) ($input['organization_id'] ?? 0);

        if ($orgId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid organization ID is required']);
            exit;
        }

        if ($orgId === 1) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'The root platform organization is protected and cannot be deleted']);
            exit;
        }

        // Fetch organization and subscription details
        $stmtOrg = $pdo->prepare('
            SELECT o.id, o.name, o.slug, o.status, sub.suspended_at, sub.suspension_reason
            FROM organizations o
            LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
            WHERE o.id = ?
            LIMIT 1
        ');
        $stmtOrg->execute([$orgId]);
        $org = $stmtOrg->fetch();

        if (!$org) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Organization not found']);
            exit;
        }

        // Action 1: Approve Account Deletion
        if ($action === 'approve_deletion') {
            $confirm = (bool) ($input['confirm'] ?? false);
            $reason = trim((string) ($input['reason'] ?? ''));

            if (!$confirm) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Explicit confirmation is required to approve account deletion']);
                exit;
            }

            if ($reason === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'A valid administrative reason is required to approve account deletion']);
                exit;
            }

            if ($org['status'] !== 'suspended') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Only suspended accounts are eligible for deletion approval']);
                exit;
            }

            // Verify 3-day cooling-off threshold
            $suspendedAtStr = $org['suspended_at'];
            $suspendedTs = $suspendedAtStr ? strtotime($suspendedAtStr) : 0;
            $secondsSuspended = max(0, time() - $suspendedTs);

            if ($secondsSuspended < (3 * 86400)) {
                $days = round($secondsSuspended / 86400, 2);
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => "Account is not eligible for deletion yet. It has only been suspended for {$days} days. Exactly 3 days (72 hours) of suspension are required before Super Admin approval."
                ]);
                exit;
            }

            $pdo->beginTransaction();

            try {
                // 1. Fetch bots for Qdrant vector cleanup
                $stmtBots = $pdo->prepare('SELECT id FROM bots WHERE organization_id = ?');
                $stmtBots->execute([$orgId]);
                $botIds = $stmtBots->fetchAll(PDO::FETCH_COLUMN);

                $qdrantService = new \QdrantService();
                foreach ($botIds as $bId) {
                    try {
                        $qdrantService->deleteByBot((int) $bId);
                    } catch (\Throwable $_) {
                        // Vector engine best-effort cleanup
                    }
                }

                // 2. Delete knowledge document physical files
                $stmtDocs = $pdo->prepare('
                    SELECT d.file_path 
                    FROM documents d 
                    JOIN bots b ON b.id = d.bot_id 
                    WHERE b.organization_id = ?
                ');
                $stmtDocs->execute([$orgId]);
                $files = $stmtDocs->fetchAll(PDO::FETCH_COLUMN);
                foreach ($files as $filePath) {
                    if ($filePath && file_exists($filePath)) {
                        @unlink($filePath);
                    }
                }

                // 3. Purge workspace records (usage_logs, error_logs, bots, members, tokens, webhooks, automation)
                // Note: billing_payments and billing_invoices are explicitly preserved for financial compliance!
                $pdo->prepare('DELETE FROM usage_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM error_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM webhooks WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM automation_rules WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM tenant_api_tokens WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM organization_invitations WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')
                    ->execute([$orgId]);
                $pdo->prepare('DELETE FROM organization_onboarding WHERE organization_id = ?')
                    ->execute([$orgId]);

                // 4. Mark organization deleted with legal financial records preserved
                $stmtUpdateOrg = $pdo->prepare('
                    UPDATE organizations 
                    SET status = "deleted", deleted_at = NOW(), deletion_approved_by = ?, updated_at = NOW() 
                    WHERE id = ?
                ');
                $stmtUpdateOrg->execute([AdminAuth::adminId(), $orgId]);

                // 5. Update organization_subscriptions
                $pdo->prepare('UPDATE organization_subscriptions SET status = "canceled", updated_at = NOW() WHERE organization_id = ?')
                    ->execute([$orgId]);

                // 6. Record in organization_deletion_requests
                $stmtDelReq = $pdo->prepare('
                    INSERT INTO organization_deletion_requests (
                        organization_id, organization_name, organization_slug, status,
                        eligibility_reason, suspended_at, eligible_at, approved_by_admin_id,
                        approved_at, approval_reason, action_taken, created_at, updated_at
                    ) VALUES (
                        ?, ?, ?, "approved",
                        "Account suspended for >3 days", ?, NOW(), ?,
                        NOW(), ?, "purged_with_financials_preserved", NOW(), NOW()
                    )
                ');
                $stmtDelReq->execute([
                    $orgId,
                    $org['name'],
                    $org['slug'],
                    $org['suspended_at'],
                    AdminAuth::adminId(),
                    $reason
                ]);

                // 7. Audit log with administrator ID, timestamp, reason, action
                $stmtAudit = $pdo->prepare('
                    INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                    VALUES (NULL, NULL, "admin_approve_account_deletion", "organization", ?, ?, ?, NOW())
                ');
                $stmtAudit->execute([
                    $orgId,
                    json_encode([
                        'super_admin_id' => AdminAuth::adminId(),
                        'super_admin_name' => AdminAuth::adminName(),
                        'organization_id' => $orgId,
                        'organization_name' => $org['name'],
                        'reason' => $reason,
                        'financial_records_preserved' => true,
                        'action' => 'purged_with_financials_preserved'
                    ]),
                    $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
                ]);

                $pdo->commit();

                echo json_encode([
                    'success' => true,
                    'message' => "Account '{$org['name']}' deletion approved and purged. Financial invoices and payment records permanently preserved.",
                    'organization_id' => $orgId
                ]);
                exit;
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }

        // Action 2: Reject Deletion / Keep Suspended
        if ($action === 'reject_deletion') {
            $reason = trim((string) ($input['reason'] ?? 'Rejected by Super Admin'));

            $stmtDelReq = $pdo->prepare('
                INSERT INTO organization_deletion_requests (
                    organization_id, organization_name, organization_slug, status,
                    eligibility_reason, suspended_at, eligible_at, approved_by_admin_id,
                    approved_at, approval_reason, action_taken, created_at, updated_at
                ) VALUES (
                    ?, ?, ?, "rejected",
                    "Account suspended", ?, NOW(), ?,
                    NOW(), ?, "rejected", NOW(), NOW()
                )
            ');
            $stmtDelReq->execute([
                $orgId,
                $org['name'],
                $org['slug'],
                $org['suspended_at'],
                AdminAuth::adminId(),
                $reason
            ]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_reject_account_deletion", "organization", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                json_encode([
                    'super_admin_id' => AdminAuth::adminId(),
                    'organization_id' => $orgId,
                    'organization_name' => $org['name'],
                    'reason' => $reason
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Deletion request for '{$org['name']}' rejected. Organization remains suspended.",
                'organization_id' => $orgId
            ]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action. Allowed actions: approve_deletion, reject_deletion']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
