<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AdminAuth;
use App\Auth\SaaSAuth;
use App\Security\WidgetSecurity;
use PDO;

/**
 * Canonical Lead Capture Service shared by dynamic lead capture forms
 * (`/api/forms/submit.php`) and built-in widget lead/prechat/callback flows
 * (`/api/submit-lead.php`), eliminating duplicate lead-storage pipelines.
 */
class LeadCaptureService
{
    private const DEDUP_WINDOW_SECONDS = 45;

    /**
     * Resolve and authorize target bot + organization for public widget or authenticated session submissions.
     *
     * @return array{ok:bool, status:int, error?:string, bot_id?:int, organization_id?:int, bot_name?:string, bot_status?:string, via_api_key?:bool}
     */
    public static function resolveTargetBot(PDO $pdo, string $apiKey, ?int $botId, bool $enforceWidgetCors = true): array
    {
        $cleanKey = trim($apiKey);
        if ($cleanKey !== '') {
            $stmt = $pdo->prepare(
                'SELECT k.bot_id, b.organization_id, b.name AS bot_name, b.status AS bot_status
                 FROM api_keys k
                 INNER JOIN bots b ON b.id = k.bot_id
                 WHERE k.public_key = :public_key
                   AND k.status = "active"
                 LIMIT 1'
            );
            $stmt->execute([':public_key' => $cleanKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                return ['ok' => false, 'status' => 401, 'error' => 'Invalid API key'];
            }

            $resolvedBotId = (int) $row['bot_id'];
            $organizationId = (int) $row['organization_id'];

            if ($enforceWidgetCors) {
                WidgetSecurity::enforceCorsAndOrigin($pdo, $resolvedBotId, 'POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
            }

            if (strtolower((string) ($row['bot_status'] ?? '')) !== 'active') {
                return ['ok' => false, 'status' => 403, 'error' => 'This chatbot is currently inactive'];
            }

            $sub = SubscriptionEntitlementService::getSubscription($pdo, $organizationId);
            if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
                return ['ok' => false, 'status' => 403, 'error' => 'Subscription is inactive or expired'];
            }

            return [
                'ok' => true,
                'status' => 200,
                'bot_id' => $resolvedBotId,
                'organization_id' => $organizationId,
                'bot_name' => (string) ($row['bot_name'] ?? ''),
                'bot_status' => (string) ($row['bot_status'] ?? 'active'),
                'via_api_key' => true,
            ];
        }

        if ($botId && $botId > 0) {
            if (AdminAuth::check()) {
                $stmt = $pdo->prepare('SELECT id AS bot_id, organization_id, name AS bot_name, status AS bot_status FROM bots WHERE id = ? LIMIT 1');
                $stmt->execute([$botId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return ['ok' => false, 'status' => 404, 'error' => 'Chatbot not found'];
                }
                return [
                    'ok' => true,
                    'status' => 200,
                    'bot_id' => (int) $row['bot_id'],
                    'organization_id' => (int) $row['organization_id'],
                    'bot_name' => (string) ($row['bot_name'] ?? ''),
                    'bot_status' => (string) ($row['bot_status'] ?? 'active'),
                    'via_api_key' => false,
                ];
            }

            if (SaaSAuth::isLoggedIn()) {
                $orgId = SaaSAuth::organizationId();
                $stmt = $pdo->prepare('SELECT id AS bot_id, organization_id, name AS bot_name, status AS bot_status FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
                $stmt->execute([$botId, $orgId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return ['ok' => false, 'status' => 403, 'error' => 'Chatbot access denied'];
                }

                $sub = SubscriptionEntitlementService::getSubscription($pdo, $orgId);
                if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
                    return ['ok' => false, 'status' => 403, 'error' => 'Subscription is inactive or expired'];
                }

                return [
                    'ok' => true,
                    'status' => 200,
                    'bot_id' => (int) $row['bot_id'],
                    'organization_id' => (int) $row['organization_id'],
                    'bot_name' => (string) ($row['bot_name'] ?? ''),
                    'bot_status' => (string) ($row['bot_status'] ?? 'active'),
                    'via_api_key' => false,
                ];
            }
        }

        return ['ok' => false, 'status' => 401, 'error' => 'API key or authorized session is required'];
    }

    /**
     * Atomically guard against accidental duplicate form submissions via Redis NX lock
     * plus durable MySQL recent-window verification for idempotent single storage.
     */
    public static function claimSubmissionDedupLock(
        PDO $pdo,
        int $botId,
        int $formId,
        string $submissionToken,
        string $payloadFingerprint
    ): bool {
        $cleanToken = trim($submissionToken);
        $redisTokens = [];
        if ($cleanToken !== '') {
            $redisTokens[] = 'monkitx:form_sub_tok:' . $botId . ':' . $formId . ':' . hash('sha256', $cleanToken);
        }
        $redisTokens[] = 'monkitx:form_sub_fp:' . $botId . ':' . $formId . ':' . $payloadFingerprint;

        foreach ($redisTokens as $key) {
            if (RedisService::isConfigured()) {
                try {
                    $res = RedisService::command(['SET', $key, '1', 'EX', self::DEDUP_WINDOW_SECONDS, 'NX']);
                    if ($res !== 'OK' && $res !== true) {
                        return false;
                    }
                } catch (\Throwable $e) {
                    // Safe MySQL fallback below if Redis command fails transiently
                }
            }
        }

        if ($formId > 0) {
            if ($cleanToken !== '') {
                $tokStmt = $pdo->prepare(
                    'SELECT id FROM lead_form_submissions
                     WHERE bot_id = ? AND form_id = ?
                       AND JSON_UNQUOTE(JSON_EXTRACT(submission_data, "$._submission_token")) = ?
                     LIMIT 1'
                );
                $tokStmt->execute([$botId, $formId, $cleanToken]);
                if ($tokStmt->fetchColumn()) {
                    return false;
                }
            }

            $fpStmt = $pdo->prepare(
                'SELECT id FROM lead_form_submissions
                 WHERE bot_id = ? AND form_id = ?
                   AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)
                   AND JSON_UNQUOTE(JSON_EXTRACT(submission_data, "$._fingerprint")) = ?
                 LIMIT 1'
            );
            $fpStmt->execute([$botId, $formId, self::DEDUP_WINDOW_SECONDS, $payloadFingerprint]);
            if ($fpStmt->fetchColumn()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Persist contact, lead, optional lead_form_submissions row, conversation linkage,
     * webhooks, and automation triggers through one shared canonical flow.
     *
     * @param array<string, mixed> $params
     * @return array{lead_id:int, contact_id:?int, conversation_id:?int, submission_id:?int}
     */
    public static function captureLead(PDO $pdo, array $params): array
    {
        $organizationId = (int) $params['organization_id'];
        $botId = (int) $params['bot_id'];
        $sessionId = trim((string) ($params['session_id'] ?? ''));
        $name = isset($params['name']) && trim((string) $params['name']) !== '' ? trim((string) $params['name']) : null;
        $email = isset($params['email']) && trim((string) $params['email']) !== '' ? trim((string) $params['email']) : null;
        $phone = isset($params['phone']) && trim((string) $params['phone']) !== '' ? trim((string) $params['phone']) : null;
        $source = trim((string) ($params['source'] ?? 'widget')) ?: 'widget';
        $leadMetadata = is_array($params['lead_metadata'] ?? null) ? $params['lead_metadata'] : [];
        $contactMetadata = is_array($params['contact_metadata'] ?? null) ? $params['contact_metadata'] : $leadMetadata;

        $formId = isset($params['form_id']) ? (int) $params['form_id'] : 0;
        $formVersion = isset($params['form_version']) ? (int) $params['form_version'] : 1;
        $submissionData = is_array($params['submission_data'] ?? null) ? $params['submission_data'] : [];
        $clientIp = (string) ($params['client_ip'] ?? '');
        $userAgent = substr((string) ($params['user_agent'] ?? ''), 0, 1000);

        $conversationId = null;
        if ($sessionId !== '') {
            $cStmt = $pdo->prepare(
                'SELECT id FROM conversations WHERE bot_id = ? AND session_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1'
            );
            $cStmt->execute([$botId, $sessionId]);
            $convo = $cStmt->fetch(PDO::FETCH_ASSOC);
            if ($convo) {
                $conversationId = (int) $convo['id'];
            }
        }

        $startedTx = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $contactId = ContactService::findOrCreateContact(
                $pdo,
                $organizationId,
                $name,
                $email,
                $phone,
                $source,
                $contactMetadata
            );

            $lStmt = $pdo->prepare(
                'INSERT INTO leads (bot_id, contact_id, conversation_id, name, email, phone, status, metadata)
                 VALUES (?, ?, ?, ?, ?, ?, "NEW", ?)'
            );
            $lStmt->execute([
                $botId,
                $contactId,
                $conversationId,
                $name,
                $email,
                $phone,
                json_encode($leadMetadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ]);
            $leadId = (int) $pdo->lastInsertId();

            $submissionId = null;
            if ($formId > 0) {
                $storedSubmission = $submissionData;
                if (!empty($params['submission_token'])) {
                    $storedSubmission['_submission_token'] = (string) $params['submission_token'];
                }
                if (!empty($params['payload_fingerprint'])) {
                    $storedSubmission['_fingerprint'] = (string) $params['payload_fingerprint'];
                }

                $subStmt = $pdo->prepare(
                    'INSERT INTO lead_form_submissions
                        (form_id, form_version, organization_id, bot_id, contact_id, lead_id, conversation_id, submission_data, ip_address, user_agent, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
                );
                $subStmt->execute([
                    $formId,
                    $formVersion,
                    $organizationId,
                    $botId,
                    $contactId,
                    $leadId,
                    $conversationId,
                    json_encode($storedSubmission, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                    $clientIp,
                    substr($userAgent, 0, 500),
                ]);
                $submissionId = (int) $pdo->lastInsertId();
            }

            if ($conversationId !== null && $contactId !== null) {
                $pdo->prepare('UPDATE conversations SET contact_id = COALESCE(contact_id, ?) WHERE id = ?')
                    ->execute([$contactId, $conversationId]);
            }

            if ($startedTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $eventPayload = [
            'lead_id' => $leadId,
            'contact_id' => $contactId,
            'conversation_id' => $conversationId,
            'bot_id' => $botId,
            'name' => $name ?? '',
            'email' => $email ?? '',
            'phone' => $phone ?? '',
            'source' => $source,
            'score' => 0,
            'status' => 'NEW',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        if ($formId > 0) {
            $eventPayload['form_id'] = $formId;
            $eventPayload['form_version'] = $formVersion;
            $eventPayload['data'] = $submissionData;
        }

        WebhookService::dispatch('lead.created', $eventPayload, $organizationId);
        AutomationEngine::handleEvent('lead.created', $eventPayload, $organizationId);

        return [
            'lead_id' => $leadId,
            'contact_id' => $contactId,
            'conversation_id' => $conversationId,
            'submission_id' => $submissionId,
        ];
    }
}
