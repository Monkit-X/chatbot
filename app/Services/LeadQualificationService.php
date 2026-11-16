<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use PDO;
use Throwable;

class LeadQualificationService
{
    /**
     * Common disposable / personal email domains to penalize B2B scoring
     */
    private const PERSONAL_DOMAINS = [
        'gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'aol.com', 'icloud.com', 'mail.ru'
    ];

    /**
     * High intent commercial keywords
     */
    private const HIGH_INTENT_KEYWORDS = [
        'pricing', 'quote', 'quotation', 'cost', 'buy', 'purchase', 'enterprise', 'demo', 'schedule', 'talk to sales', 'contract', 'trial'
    ];

    /**
     * Evaluate and calculate lead score for an organization's lead
     *
     * @param PDO $pdo
     * @param int $organizationId
     * @param array $leadData Lead fields (email, phone, name, company, metadata, etc.)
     * @return array ['score' => int, 'status' => string, 'breakdown' => array, 'is_qualified' => bool]
     */
    public static function calculateScore(PDO $pdo, int $organizationId, array $leadData): array
    {
        $score = 20; // Base score for any captured lead
        $breakdown = [
            ['criterion' => 'Base Capture', 'delta' => 20, 'reason' => 'Lead captured via channel']
        ];

        // 1. Phone number presence (+20)
        $phone = trim((string)($leadData['phone'] ?? ''));
        if ($phone !== '') {
            $score += 20;
            $breakdown[] = ['criterion' => 'Valid Phone Number', 'delta' => 20, 'reason' => 'Contact provided direct phone line'];
        }

        // 2. Work / Corporate Email Check (+25 for business domain, +10 for personal)
        $email = trim((string)($leadData['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $parts = explode('@', $email);
            $domain = strtolower($parts[1] ?? '');
            if (!in_array($domain, self::PERSONAL_DOMAINS, true)) {
                $score += 25;
                $breakdown[] = ['criterion' => 'Corporate Business Email', 'delta' => 25, 'reason' => "Domain @{$domain} indicates verified company"];
            } else {
                $score += 10;
                $breakdown[] = ['criterion' => 'Personal Email Provided', 'delta' => 10, 'reason' => 'Valid email address'];
            }
        }

        // 3. Company Name or Custom Fields (+15)
        $company = trim((string)($leadData['company'] ?? ''));
        if ($company !== '') {
            $score += 15;
            $breakdown[] = ['criterion' => 'Company Details', 'delta' => 15, 'reason' => "Organization specified: {$company}"];
        }

        // 4. Commercial / Buying Intent in Message or Transcript (+20)
        $messageText = (string)($leadData['message'] ?? $leadData['transcript'] ?? '');
        if ($messageText !== '') {
            $matchedIntent = [];
            foreach (self::HIGH_INTENT_KEYWORDS as $kw) {
                if (stripos($messageText, $kw) !== false) {
                    $matchedIntent[] = $kw;
                }
            }
            if (!empty($matchedIntent)) {
                $score += 20;
                $breakdown[] = [
                    'criterion' => 'Commercial Buying Intent',
                    'delta' => 20,
                    'reason' => 'Keywords detected: ' . implode(', ', array_slice($matchedIntent, 0, 3))
                ];
            }
        }

        // 5. Custom Organization Rules from lead_scoring_rules
        try {
            $stmt = $pdo->prepare('
                SELECT name, condition_field, operator, condition_value, score_delta
                FROM lead_scoring_rules
                WHERE organization_id = ? AND is_active = 1
                ORDER BY id ASC
            ');
            $stmt->execute([$organizationId]);
            $customRules = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($customRules as $cr) {
                $field = $cr['condition_field'];
                $val = self::resolveLeadField($field, $leadData);
                if (self::matchesCriteria($val, $cr['operator'], $cr['condition_value'])) {
                    $delta = (int)$cr['score_delta'];
                    $score += $delta;
                    $breakdown[] = [
                        'criterion' => $cr['name'],
                        'delta' => $delta,
                        'reason' => "Field '{$field}' matched rule condition"
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('Custom lead scoring rules error: ' . $e->getMessage());
        }

        // Bound between 0 and 100
        $finalScore = max(0, min(100, $score));
        $isQualified = ($finalScore >= 60);
        $status = $isQualified ? 'QUALIFIED' : 'NEW';

        return [
            'score' => $finalScore,
            'status' => $status,
            'is_qualified' => $isQualified,
            'breakdown' => $breakdown
        ];
    }

    private static function resolveLeadField(string $field, array $leadData)
    {
        if (isset($leadData[$field])) {
            return $leadData[$field];
        }

        $meta = !empty($leadData['metadata'])
            ? (is_string($leadData['metadata']) ? json_decode($leadData['metadata'], true) : $leadData['metadata'])
            : [];

        if (isset($meta[$field])) {
            return $meta[$field];
        }

        return null;
    }

    private static function matchesCriteria($actual, string $operator, $expected): bool
    {
        switch ($operator) {
            case 'equals':
                return strcasecmp((string)$actual, (string)$expected) === 0;
            case 'not_equals':
                return strcasecmp((string)$actual, (string)$expected) !== 0;
            case 'contains':
                return stripos((string)$actual, (string)$expected) !== false;
            case 'greater_than':
                return (float)$actual > (float)$expected;
            case 'less_than':
                return (float)$actual < (float)$expected;
            case 'is_not_empty':
                return !empty($actual);
            default:
                return false;
        }
    }

    /**
     * Qualify lead and trigger lead.qualified automation event
     */
    public static function qualifyAndAssign(int $leadId, int $organizationId): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            SELECT l.*
            FROM leads l
            INNER JOIN bots b ON b.id = l.bot_id
            WHERE l.id = ? AND b.organization_id = ?
            LIMIT 1
        ');
        $stmt->execute([$leadId, $organizationId]);
        $lead = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$lead) {
            return ['status' => 'skipped', 'reason' => 'Lead not found'];
        }

        $calc = self::calculateScore($db, $organizationId, $lead);

        $upd = $db->prepare('
            UPDATE leads
            SET status = "QUALIFIED",
                lead_score = ?
            WHERE id = ?
        ');
        $upd->execute([max(60, (int)$calc['score']), $leadId]);

        // Trigger lead.qualified event
        AutomationEngine::handleEvent('lead.qualified', [
            'lead_id' => $leadId,
            'score' => max(60, (int)$calc['score']),
            'status' => 'QUALIFIED',
            'name' => $lead['name'] ?? '',
            'email' => $lead['email'] ?? '',
            'phone' => $lead['phone'] ?? ''
        ], $organizationId);

        return [
            'status' => 'success',
            'lead_id' => $leadId,
            'score' => max(60, (int)$calc['score']),
            'new_status' => 'QUALIFIED'
        ];
    }
}