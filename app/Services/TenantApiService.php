<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use PDO;
use Throwable;

class TenantApiService
{
    /**
     * Supported API scopes for tenant REST API tokens
     */
    public const SUPPORTED_SCOPES = [
        'conversations.read' => 'View conversations and message history',
        'leads.read' => 'View captured leads and lead scores',
        'contacts.read' => 'View CRM contacts and customer profiles',
        'contacts.write' => 'Create and update CRM contact profiles',
        'agents.read' => 'View AI agents and knowledge configurations'
    ];

    /**
     * Generate a new tenant API token. The raw secret is returned ONLY ONCE upon creation.
     */
    public static function createToken(
        int $organizationId,
        string $name,
        array $scopes,
        ?string $expiresAt = null,
        ?int $userId = null
    ): array {
        $rawSecret = 'sk_live_' . bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawSecret);
        $prefix = substr($rawSecret, 0, 14) . '...' . substr($rawSecret, -4);

        // Sanitize scopes
        $validScopes = array_values(array_intersect($scopes, array_keys(self::SUPPORTED_SCOPES)));
        if (empty($validScopes)) {
            $validScopes = ['conversations.read', 'leads.read', 'contacts.read'];
        }

        $db = Database::getConnection();
        $stmt = $db->prepare('
            INSERT INTO tenant_api_tokens (
                organization_id,
                name,
                token_prefix,
                token_hash,
                scopes,
                status,
                expires_at,
                created_by
            ) VALUES (
                :org_id,
                :name,
                :prefix,
                :token_hash,
                :scopes,
                "active",
                :expires_at,
                :created_by
            )
        ');

        $stmt->execute([
            ':org_id' => $organizationId,
            ':name' => $name,
            ':prefix' => $prefix,
            ':token_hash' => $tokenHash,
            ':scopes' => json_encode($validScopes),
            ':expires_at' => $expiresAt ?: null,
            ':created_by' => $userId
        ]);

        $tokenId = (int)$db->lastInsertId();

        return [
            'id' => $tokenId,
            'name' => $name,
            'raw_token' => $rawSecret, // ONLY returned on creation!
            'token_prefix' => $prefix,
            'scopes' => $validScopes,
            'status' => 'active',
            'expires_at' => $expiresAt,
            'created_at' => gmdate('Y-m-d H:i:s')
        ];
    }

    /**
     * Authenticate an incoming REST API request using a Bearer token or API key
     */
    public static function authenticate(string $rawToken, array $requiredScopes = []): ?array
    {
        $rawToken = trim($rawToken);
        if (str_starts_with($rawToken, 'Bearer ')) {
            $rawToken = trim(substr($rawToken, 7));
        }

        if ($rawToken === '') {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);

        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                SELECT
                    t.id AS token_id,
                    t.organization_id,
                    t.name,
                    t.scopes,
                    t.status,
                    t.expires_at,
                    o.name AS organization_name,
                    o.status AS organization_status
                FROM tenant_api_tokens t
                INNER JOIN organizations o ON o.id = t.organization_id
                WHERE t.token_hash = :hash
                  AND t.status = "active"
                LIMIT 1
            ');

            $stmt->execute([':hash' => $tokenHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                return null;
            }

            // Check organization status
            if (($row['organization_status'] ?? 'active') !== 'active') {
                return null;
            }

            // Check subscription operational status
            $sub = SubscriptionEntitlementService::getSubscription($db, (int)$row['organization_id']);
            if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
                return null;
            }

            // Check expiration
            if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
                return null;
            }

            $scopes = json_decode((string)$row['scopes'], true);
            if (!is_array($scopes)) {
                $scopes = [];
            }

            // Check required scopes
            foreach ($requiredScopes as $reqScope) {
                if (!in_array($reqScope, $scopes, true) && !in_array('*', $scopes, true)) {
                    return null; // Missing required permission scope
                }
            }

            // Update last_used_at timestamp
            $stmtUpdate = $db->prepare('
                UPDATE tenant_api_tokens
                SET last_used_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ');
            $stmtUpdate->execute([':id' => $row['token_id']]);

            return [
                'token_id' => (int)$row['token_id'],
                'organization_id' => (int)$row['organization_id'],
                'organization_name' => $row['organization_name'],
                'name' => $row['name'],
                'scopes' => $scopes
            ];
        } catch (Throwable $e) {
            error_log('Tenant API Auth error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Revoke a tenant API token
     */
    public static function revokeToken(int $tokenId, int $organizationId): bool
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            UPDATE tenant_api_tokens
            SET status = "revoked"
            WHERE id = :id AND organization_id = :org_id
        ');
        $stmt->execute([':id' => $tokenId, ':org_id' => $organizationId]);

        return $stmt->rowCount() > 0;
    }
}
