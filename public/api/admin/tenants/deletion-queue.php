<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';
require_once __DIR__ . '/../../../../app/Services/QdrantService.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminLifecycleService;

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

        // Also fetch customer-initiated deletion requests from account_deletion_requests
        $stmtCustomerReqs = $pdo->query('
            SELECT
                adr.id,
                adr.organization_id,
                adr.requested_by_user_id,
                adr.scope,
                adr.target_user_id,
                adr.status,
                adr.reason,
                adr.cooling_off_ends_at,
                adr.reviewed_by_admin_id,
                adr.reviewed_at,
                adr.review_notes,
                adr.created_at,
                o.name AS organization_name,
                o.status AS organization_status,
                req_u.name AS requester_name,
                req_u.email AS requester_email,
                tgt_u.name AS target_user_name,
                tgt_u.email AS target_user_email,
                rev_a.name AS reviewed_by_admin_name
            FROM account_deletion_requests adr
            LEFT JOIN organizations o ON o.id = adr.organization_id
            LEFT JOIN users req_u ON req_u.id = adr.requested_by_user_id
            LEFT JOIN users tgt_u ON tgt_u.id = adr.target_user_id
            LEFT JOIN admins rev_a ON rev_a.id = adr.reviewed_by_admin_id
            ORDER BY CASE WHEN adr.status IN ("pending", "under_review") THEN 0 ELSE 1 END ASC, adr.id DESC
            LIMIT 100
        ');
        $customerRequests = $stmtCustomerReqs->fetchAll(PDO::FETCH_ASSOC);
        $customerPendingCount = 0;
        foreach ($customerRequests as $cr) {
            if (in_array($cr['status'] ?? '', ['pending', 'under_review'], true)) {
                $customerPendingCount++;
            }
        }

        // Also fetch scheduled permanent deletion queue (48-72h retention)
        $stmtScheduled = $pdo->query('
            SELECT sdq.*, a.name AS queued_by_admin_name
            FROM scheduled_deletion_queue sdq
            LEFT JOIN admins a ON a.id = sdq.queued_by_admin_id
            ORDER BY CASE WHEN sdq.status = "queued" THEN 0 ELSE 1 END ASC, sdq.purge_after ASC
            LIMIT 100
        ');
        $scheduledQueue = $stmtScheduled->fetchAll(PDO::FETCH_ASSOC);
        $scheduledPendingCount = 0;
        foreach ($scheduledQueue as &$sq) {
            $sq['entity_meta'] = $sq['entity_meta_json'] ? (json_decode((string) $sq['entity_meta_json'], true) ?: []) : [];
            if (($sq['status'] ?? '') === 'queued') {
                $scheduledPendingCount++;
                $secsLeft = max(0, strtotime((string) $sq['purge_after']) - time());
                $sq['hours_remaining'] = round($secsLeft / 3600, 1);
            } else {
                $sq['hours_remaining'] = 0;
            }
        }
        unset($sq);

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
            'customer_requests' => $customerRequests,
            'customer_requests_count' => $customerPendingCount,
            'scheduled_queue' => $scheduledQueue,
            'scheduled_queue_count' => $scheduledPendingCount,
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

        if ($action === 'purge_scheduled_now' || $action === 'cancel_scheduled_deletion') {
            $queueId = (int) ($input['queue_id'] ?? 0);
            if ($queueId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid queue_id is required.']);
                exit;
            }
            if ($action === 'cancel_scheduled_deletion') {
                $res = AdminLifecycleService::cancelQueuedDeletion($pdo, $queueId, AdminAuth::adminId());
                echo json_encode($res);
                exit;
            }
            $results = AdminLifecycleService::purgeDueDeletions($pdo, 1, $queueId);
            if (empty($results) || ($results[0]['status'] ?? '') !== 'purged') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $results[0]['error'] ?? 'Queued item not found or purge failed.']);
                exit;
            }
            echo json_encode([
                'success' => true,
                'message' => 'Scheduled deletion permanently purged.',
                'result' => $results[0],
            ]);
            exit;
        }

        if ($action === 'approve_customer_request' || $action === 'reject_customer_request') {
            $requestId = (int)($input['request_id'] ?? 0);
            if ($requestId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid request_id is required.']);
                exit;
            }

            $stmtReq = $pdo->prepare('
                SELECT adr.*, o.name AS organization_name, u.name AS requester_name, u.email AS requester_email
                FROM account_deletion_requests adr
                LEFT JOIN organizations o ON o.id = adr.organization_id
                LEFT JOIN users u ON u.id = adr.requested_by_user_id
                WHERE adr.id = ?
                LIMIT 1
            ');
            $stmtReq->execute([$requestId]);
            $delReq = $stmtReq->fetch(PDO::FETCH_ASSOC);

            if (!$delReq) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Customer deletion request not found.']);
                exit;
            }

            if (!in_array((string)($delReq['status'] ?? ''), ['pending', 'under_review'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'This deletion request has already been processed or cancelled.']);
                exit;
            }

            $adminId = AdminAuth::adminId();
            $adminName = AdminAuth::adminName();
            $reviewNotes = trim((string)($input['reason'] ?? $input['review_notes'] ?? ''));

            if ($action === 'reject_customer_request') {
                if ($reviewNotes === '') {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Rejection reason is required.']);
                    exit;
                }

                $stmtUpdate = $pdo->prepare('
                    UPDATE account_deletion_requests
                    SET status = "rejected",
                        reviewed_by_admin_id = ?,
                        reviewed_at = NOW(),
                        review_notes = ?
                    WHERE id = ?
                ');
                $stmtUpdate->execute([$adminId, $reviewNotes, $requestId]);

                $stmtAudit = $pdo->prepare('
                    INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                    VALUES (?, NULL, "admin_customer_deletion_rejected", "account_deletion_request", ?, ?, ?, NOW())
                ');
                $stmtAudit->execute([
                    (int)$delReq['organization_id'],
                    $requestId,
                    json_encode([
                        'scope' => $delReq['scope'],
                        'requester_email' => $delReq['requester_email'],
                        'reason' => $reviewNotes,
                        'admin_id' => $adminId,
                        'admin_name' => $adminName
                    ]),
                    $_SERVER['REMOTE_ADDR'] ?? null
                ]);

                echo json_encode([
                    'success' => true,
                    'message' => 'Customer deletion request rejected.',
                    'request_id' => $requestId,
                    'status' => 'rejected'
                ]);
                exit;
            }

            // approve_customer_request
            $targetOrgId = (int)$delReq['organization_id'];
            $scope = (string)($delReq['scope'] ?? 'user_account');
            $targetUserId = (int)($delReq['target_user_id'] ?: $delReq['requested_by_user_id']);

            if ($targetOrgId === 1 && $scope === 'organization_workspace') {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Root platform organization workspace cannot be approved for deletion.']);
                exit;
            }

            if ($reviewNotes === '') {
                $reviewNotes = 'Approved by Super Admin';
            }

            $pdo->beginTransaction();
            try {
                if ($scope === 'organization_workspace') {
                    // 1. Fetch bots for Qdrant vector cleanup
                    $stmtBots = $pdo->prepare('SELECT id FROM bots WHERE organization_id = ?');
                    $stmtBots->execute([$targetOrgId]);
                    $botIds = $stmtBots->fetchAll(PDO::FETCH_COLUMN);

                    if (class_exists('\QdrantService')) {
                        $qdrantService = new \QdrantService();
                        foreach ($botIds as $bId) {
                            try {
                                $qdrantService->deleteByBot((int)$bId);
                            } catch (\Throwable $_) {
                                // Best-effort vector cleanup
                            }
                        }
                    }

                    // 2. Delete knowledge document physical files
                    $stmtDocs = $pdo->prepare('
                        SELECT d.file_path
                        FROM documents d
                        JOIN bots b ON b.id = d.bot_id
                        WHERE b.organization_id = ?
                    ');
                    $stmtDocs->execute([$targetOrgId]);
                    foreach ($stmtDocs->fetchAll(PDO::FETCH_COLUMN) as $filePath) {
                        if ($filePath && file_exists($filePath)) {
                            @unlink($filePath);
                        }
                    }

                    // 3. Delete export files for this organization
                    $exportDir = dirname(__DIR__, 4) . '/storage/exports/' . $targetOrgId;
                    if (is_dir($exportDir)) {
                        foreach (glob($exportDir . '/*') ?: [] as $expFile) {
                            if (is_file($expFile)) {
                                @unlink($expFile);
                            }
                        }
                        @rmdir($exportDir);
                    }

                    // 4. Collect member user IDs before removing memberships
                    $stmtMembers = $pdo->prepare('SELECT user_id FROM organization_members WHERE organization_id = ?');
                    $stmtMembers->execute([$targetOrgId]);
                    $memberUserIds = array_map('intval', $stmtMembers->fetchAll(PDO::FETCH_COLUMN));

                    // 5. Purge non-financial workspace records (preserving billing_payments, billing_invoices, audit_logs)
                    $pdo->prepare('DELETE FROM usage_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM error_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM webhooks WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM automation_rules WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM tenant_api_tokens WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM organization_invitations WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM organization_member_bot_assignments WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM user_notification_preferences WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM user_notification_reads WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM data_export_requests WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM organization_settings WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM user_sessions WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$targetOrgId]);
                    $pdo->prepare('DELETE FROM organization_onboarding WHERE organization_id = ?')->execute([$targetOrgId]);

                    // 6. Mark organization deleted & cancel subscription
                    $pdo->prepare('
                        UPDATE organizations
                        SET status = "deleted", deleted_at = NOW(), deletion_approved_by = ?, updated_at = NOW()
                        WHERE id = ?
                    ')->execute([$adminId, $targetOrgId]);
                    $pdo->prepare('UPDATE organization_subscriptions SET status = "canceled", updated_at = NOW() WHERE organization_id = ?')
                        ->execute([$targetOrgId]);

                    // 7. Permanently delete orphaned user accounts belonging solely to this organization
                    foreach ($memberUserIds as $mUid) {
                        if ($mUid <= 0) continue;
                        $stmtOther = $pdo->prepare('SELECT COUNT(*) FROM organization_members WHERE user_id = ?');
                        $stmtOther->execute([$mUid]);
                        if ((int)$stmtOther->fetchColumn() === 0) {
                            $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$mUid]);
                            $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$mUid]);
                            $pdo->prepare('DELETE FROM login_history WHERE user_id = ?')->execute([$mUid]);
                            $pdo->exec('SAVEPOINT sp_del_user');
                            try {
                                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$mUid]);
                                $pdo->exec('RELEASE SAVEPOINT sp_del_user');
                            } catch (\Throwable $_) {
                                $pdo->exec('ROLLBACK TO SAVEPOINT sp_del_user');
                                $pdo->prepare('UPDATE users SET status = "suspended", session_version = session_version + 1, updated_at = NOW() WHERE id = ?')->execute([$mUid]);
                            }
                        } else {
                            $pdo->prepare('UPDATE users SET session_version = session_version + 1, updated_at = NOW() WHERE id = ?')->execute([$mUid]);
                        }
                    }
                } else {
                    // user_account scope: remove member from organization, revoke sessions, and delete user if orphaned
                    $pdo->prepare('DELETE FROM organization_member_bot_assignments WHERE organization_id = ? AND user_id = ?')->execute([$targetOrgId, $targetUserId]);
                    $pdo->prepare('DELETE FROM user_notification_preferences WHERE organization_id = ? AND user_id = ?')->execute([$targetOrgId, $targetUserId]);
                    $pdo->prepare('DELETE FROM user_notification_reads WHERE organization_id = ? AND user_id = ?')->execute([$targetOrgId, $targetUserId]);
                    $pdo->prepare('DELETE FROM user_sessions WHERE organization_id = ? AND user_id = ?')->execute([$targetOrgId, $targetUserId]);
                    $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ? AND user_id = ?')->execute([$targetOrgId, $targetUserId]);

                    $stmtOther = $pdo->prepare('SELECT COUNT(*) FROM organization_members WHERE user_id = ?');
                    $stmtOther->execute([$targetUserId]);
                    if ((int)$stmtOther->fetchColumn() === 0) {
                        $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$targetUserId]);
                        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$targetUserId]);
                        $pdo->prepare('DELETE FROM login_history WHERE user_id = ?')->execute([$targetUserId]);
                        $pdo->exec('SAVEPOINT sp_del_user');
                        try {
                            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetUserId]);
                            $pdo->exec('RELEASE SAVEPOINT sp_del_user');
                        } catch (\Throwable $_) {
                            $pdo->exec('ROLLBACK TO SAVEPOINT sp_del_user');
                            $pdo->prepare('UPDATE users SET status = "suspended", session_version = session_version + 1, updated_at = NOW() WHERE id = ?')->execute([$targetUserId]);
                        }
                    } else {
                        $pdo->prepare('UPDATE users SET session_version = session_version + 1, updated_at = NOW() WHERE id = ?')->execute([$targetUserId]);
                    }
                }

                // Update deletion request record status
                $pdo->prepare('
                    UPDATE account_deletion_requests
                    SET status = "approved",
                        reviewed_by_admin_id = ?,
                        reviewed_at = NOW(),
                        review_notes = ?
                    WHERE id = ?
                ')->execute([$adminId, $reviewNotes, $requestId]);

                $pdo->prepare('
                    INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                    VALUES (?, NULL, "admin_customer_deletion_approved", "account_deletion_request", ?, ?, ?, NOW())
                ')->execute([
                    $targetOrgId,
                    $requestId,
                    json_encode([
                        'scope' => $scope,
                        'target_user_id' => $targetUserId,
                        'requester_email' => $delReq['requester_email'],
                        'review_notes' => $reviewNotes,
                        'admin_id' => $adminId,
                        'admin_name' => $adminName,
                        'financial_records_preserved' => true
                    ]),
                    $_SERVER['REMOTE_ADDR'] ?? null
                ]);

                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }

            echo json_encode([
                'success' => true,
                'message' => $scope === 'organization_workspace'
                    ? 'Customer deletion request approved and workspace permanently purged (financial records preserved).'
                    : 'Customer account deletion request approved and account permanently deleted.',
                'request_id' => $requestId,
                'status' => 'approved',
                'scope' => $scope
            ]);
            exit;
        }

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
        echo json_encode(['success' => false, 'error' => 'Unsupported action. Allowed actions: approve_deletion, reject_deletion, approve_customer_request, reject_customer_request']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
