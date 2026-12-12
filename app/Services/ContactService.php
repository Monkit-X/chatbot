<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

class ContactService
{
    public static function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $trimmed = trim(strtolower($email));

        return $trimmed !== '' ? $trimmed : null;
    }

    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $clean = preg_replace('/[^0-9+]/', '', trim($phone));

        return !empty($clean) ? $clean : null;
    }

    /**
     * Find existing contact or create a new one within the specified organization.
     */
    public static function findOrCreateContact(
        PDO $pdo,
        int $organizationId,
        ?string $name,
        ?string $email,
        ?string $phone,
        ?string $source = null,
        ?array $metadata = null
    ): ?int {
        $normEmail = self::normalizeEmail($email);
        $normPhone = self::normalizePhone($phone);

        $contact = null;

        if ($normEmail !== null) {
            $stmt = $pdo->prepare(
                'SELECT id, name, email, phone, metadata
                 FROM contacts
                 WHERE organization_id = ?
                   AND normalized_email = ?
                 LIMIT 1'
            );
            $stmt->execute([$organizationId, $normEmail]);
            $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$contact && $normPhone !== null) {
            $stmt = $pdo->prepare(
                'SELECT id, name, email, phone, metadata
                 FROM contacts
                 WHERE organization_id = ?
                   AND normalized_phone = ?
                 LIMIT 1'
            );
            $stmt->execute([$organizationId, $normPhone]);
            $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$contact && !empty($metadata['telegram_chat_id'])) {
            $stmt = $pdo->prepare(
                'SELECT id, name, email, phone, metadata
                 FROM contacts
                 WHERE organization_id = ?
                   AND metadata->>"$.telegram_chat_id" = ?
                 LIMIT 1'
            );
            $stmt->execute([$organizationId, (string)$metadata['telegram_chat_id']]);
            $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        $channelMetaKeys = ['igsid', 'psid', 'slack_user_id'];
        $matchedMetaKey = false;
        foreach ($channelMetaKeys as $metaKey) {
            if (!empty($metadata[$metaKey])) {
                $matchedMetaKey = true;
                if (!$contact) {
                    $stmt = $pdo->prepare(
                        'SELECT id, name, email, phone, metadata
                         FROM contacts
                         WHERE organization_id = ?
                           AND JSON_UNQUOTE(JSON_EXTRACT(metadata, ?)) = ?
                         LIMIT 1'
                    );
                    $stmt->execute([$organizationId, '$.' . $metaKey, (string) $metadata[$metaKey]]);
                    $contact = $stmt->fetch(PDO::FETCH_ASSOC);
                }
            }
        }

        if ($normEmail === null && $normPhone === null && empty($metadata['telegram_chat_id']) && !$matchedMetaKey && empty($name)) {
            return null;
        }

        if ($contact) {
            $contactId = (int) $contact['id'];
            $updateFields = ['last_seen_at = CURRENT_TIMESTAMP'];
            $params = [];

            if (empty($contact['name']) && !empty($name)) {
                $updateFields[] = 'name = ?';
                $params[] = $name;
            }

            if (empty($contact['email']) && !empty($email)) {
                $updateFields[] = 'email = ?';
                $params[] = $email;
                $updateFields[] = 'normalized_email = ?';
                $params[] = $normEmail;
            }

            if (empty($contact['phone']) && !empty($phone)) {
                $updateFields[] = 'phone = ?';
                $params[] = $phone;
                $updateFields[] = 'normalized_phone = ?';
                $params[] = $normPhone;
            }

            $params[] = $contactId;
            $params[] = $organizationId;

            $sql = 'UPDATE contacts SET ' . implode(', ', $updateFields) . ' WHERE id = ? AND organization_id = ?';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            return $contactId;
        }

        // Create new contact
        $stmt = $pdo->prepare(
            'INSERT INTO contacts
                (
                    organization_id,
                    name,
                    email,
                    phone,
                    normalized_email,
                    normalized_phone,
                    source,
                    metadata
                )
             VALUES
                (
                    :organization_id,
                    :name,
                    :email,
                    :phone,
                    :normalized_email,
                    :normalized_phone,
                    :source,
                    :metadata
                )'
        );

        $stmt->execute([
            ':organization_id' => $organizationId,
            ':name' => !empty($name) ? $name : null,
            ':email' => !empty($email) ? $email : null,
            ':phone' => !empty($phone) ? $phone : null,
            ':normalized_email' => $normEmail,
            ':normalized_phone' => $normPhone,
            ':source' => !empty($source) ? $source : 'lead',
            ':metadata' => !empty($metadata)
                ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null
        ]);

        $contactId = (int) $pdo->lastInsertId();

        // Dispatch events for contact.created
        WebhookService::dispatch('contact.created', [
            'contact_id' => $contactId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'source' => $source ?? 'lead',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $organizationId);

        AutomationEngine::handleEvent('contact.created', [
            'contact_id' => $contactId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'source' => $source ?? 'lead',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ], $organizationId);

        return $contactId;
    }
}
