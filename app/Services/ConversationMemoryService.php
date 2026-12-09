<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Tenant- and bot-isolated conversation history cleaner & rolling summary manager.
 *
 * MySQL (`conversations.context_summary`) is the persistent source of truth.
 * Redis caches summaries with tenant/bot/conversation scoping and degrades silently
 * to MySQL if unavailable.
 */
class ConversationMemoryService
{
    private const SUMMARY_CACHE_TTL_SECONDS = 1800;
    private const MAX_SUMMARY_CHARS = 360;
    private const MAX_RECENT_MESSAGES_BUDGET_CHARS = 520;

    /**
     * Load clean recent relevant messages and rolling summary for a conversation,
     * strictly excluding the current user turn ID if provided.
     *
     * @return array{
     *   recent_history: array<int, array{role:string, content:string}>,
     *   summary: string,
     *   raw_history_count: int,
     *   filtered_out_count: int,
     *   cache_hit: bool,
     *   cache_layer: string
     * }
     */
    public static function loadForTurn(
        PDO $pdo,
        int $organizationId,
        int $botId,
        int $conversationId,
        ?int $excludeMessageId = null,
        ?string $currentUserMessage = null
    ): array {
        // Strict tenant & bot ownership verification before reading any message or summary
        $ownStmt = $pdo->prepare(
            'SELECT 1
             FROM conversations c
             INNER JOIN bots b ON b.id = c.bot_id
             WHERE c.id = ? AND c.bot_id = ? AND b.organization_id = ?
             LIMIT 1'
        );
        $ownStmt->execute([$conversationId, $botId, $organizationId]);
        if ($ownStmt->fetchColumn() === false) {
            return [
                'recent_history' => [],
                'summary' => '',
                'raw_history_count' => 0,
                'filtered_out_count' => 0,
                'cache_hit' => false,
                'cache_layer' => 'none',
            ];
        }

        $recentLimit = max(2, min(8, SystemSettingsService::getInteger('conversation_history_turns', 4)));

        if ($excludeMessageId !== null && $excludeMessageId > 0) {
            $stmt = $pdo->prepare(
                'SELECT id, role, content
                 FROM messages
                 WHERE conversation_id = ? AND id < ?
                 ORDER BY id DESC
                 LIMIT 14'
            );
            $stmt->execute([$conversationId, $excludeMessageId]);
        } else {
            $stmt = $pdo->prepare(
                'SELECT id, role, content
                 FROM messages
                 WHERE conversation_id = ?
                 ORDER BY id DESC
                 LIMIT 14'
            );
            $stmt->execute([$conversationId]);
        }

        $rowsDesc = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $rawRows = array_reverse($rowsDesc);
        $rawCount = count($rawRows);

        if (($excludeMessageId === null || $excludeMessageId <= 0) && $currentUserMessage !== null && !empty($rawRows)) {
            $last = end($rawRows);
            if (($last['role'] ?? '') === 'user' && trim((string) ($last['content'] ?? '')) === trim($currentUserMessage)) {
                array_pop($rawRows);
            }
        }

        // Deduplicate & prune repetitive greetings/pleasantries while keeping topical continuity
        $cleaned = self::filterHistoryRows($rawRows);
        $filteredOut = max(0, count($rawRows) - count($cleaned));

        $summary = '';
        $cacheHit = false;
        $cacheLayer = 'none';

        if (count($cleaned) > $recentLimit) {
            $olderRows = array_slice($cleaned, 0, count($cleaned) - $recentLimit);
            $recentRows = array_slice($cleaned, -$recentLimit);

            // Only create/attach rolling summary once meaningful prior domain exchanges exist (>= 2 pairs)
            if (count($olderRows) >= 3) {
                $summaryMeta = self::getOrUpdateSummary(
                    $pdo,
                    $organizationId,
                    $botId,
                    $conversationId,
                    $olderRows
                );
                $summary = $summaryMeta['summary'];
                $cacheHit = $summaryMeta['cache_hit'];
                $cacheLayer = $summaryMeta['cache_layer'];
            }
        } else {
            $recentRows = $cleaned;
            if ($rawCount >= 14) {
                $existing = self::readSummary($pdo, $organizationId, $botId, $conversationId);
                $summary = $existing['summary'];
                $cacheHit = $existing['cache_hit'];
                $cacheLayer = $existing['cache_layer'];
            }
        }

        // Fit recent messages cleanly within MAX_RECENT_MESSAGES_BUDGET_CHARS (condensing long older assistant replies)
        $formattedRecent = [];
        $usedChars = 0;
        for ($i = count($recentRows) - 1; $i >= 0; $i--) {
            $r = $recentRows[$i];
            $role = ($r['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($r['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            if ($role === 'assistant' && mb_strlen($content, 'UTF-8') > 180) {
                $content = self::condenseAssistantReply($content, 180);
            }
            $len = mb_strlen($content, 'UTF-8');
            if (!empty($formattedRecent) && ($usedChars + $len) > self::MAX_RECENT_MESSAGES_BUDGET_CHARS) {
                break;
            }
            $usedChars += $len;
            array_unshift($formattedRecent, ['role' => $role, 'content' => $content]);
        }

        return [
            'recent_history' => $formattedRecent,
            'summary' => $summary,
            'raw_history_count' => $rawCount,
            'filtered_out_count' => $filteredOut,
            'cache_hit' => $cacheHit,
            'cache_layer' => $cacheLayer,
        ];
    }

    private static function condenseAssistantReply(string $text, int $maxChars): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $text));
        if (mb_strlen($clean, 'UTF-8') <= $maxChars) {
            return $clean;
        }
        $slice = mb_substr($clean, 0, $maxChars, 'UTF-8');
        $lastDot = mb_strrpos($slice, '. ', 0, 'UTF-8');
        if ($lastDot !== false && $lastDot >= 70) {
            return rtrim(mb_substr($slice, 0, $lastDot + 1, 'UTF-8'));
        }
        return rtrim($slice) . '...';
    }

    /**
     * Remove consecutive duplicate turns and low-signal pure phatic pairs when domain turns exist.
     * Also excludes abstention-only bot turns from polluting future context unless it was the very last turn.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function filterHistoryRows(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }

        $deduped = [];
        $lastSig = '';
        $hasDomainTurn = false;

        foreach ($rows as $r) {
            $content = trim((string) ($r['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $role = ($r['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $sig = $role . ':' . mb_strtolower((string) preg_replace('/\s+/', ' ', $content), 'UTF-8');
            if ($sig === $lastSig) {
                continue;
            }
            $lastSig = $sig;
            if (!self::isBoilerplateSmalltalk($role, $content)) {
                $hasDomainTurn = true;
            }
            $deduped[] = $r;
        }

        if (!$hasDomainTurn) {
            return array_slice($deduped, -2);
        }

        $relevant = [];
        $total = count($deduped);
        foreach ($deduped as $idx => $r) {
            $role = ($r['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($r['content'] ?? ''));
            if (self::isBoilerplateSmalltalk($role, $content)) {
                continue;
            }
            // Drop older negative abstention messages (leaving small 0.6B model unbiased toward answering KB questions)
            if ($role === 'assistant' && $idx < ($total - 1) && self::isAbstentionText($content)) {
                continue;
            }
            $relevant[] = $r;
        }

        return $relevant;
    }

    private static function isAbstentionText(string $content): bool
    {
        $lower = mb_strtolower($content, 'UTF-8');
        return str_contains($lower, "couldn't find this information in the provided knowledge base")
            || str_contains($lower, "don't have specific information")
            || str_contains($lower, "not able to provide");
    }

    private static function isBoilerplateSmalltalk(string $role, string $content): bool
    {
        if ($role === 'user') {
            return PromptBuilder::matchPureSmalltalk($content, []) !== null;
        }

        $lower = mb_strtolower($content, 'UTF-8');
        return str_starts_with($lower, 'welcome to ')
            || str_starts_with($lower, 'hello! how can i assist')
            || str_starts_with($lower, 'great! let me know if you have')
            || str_starts_with($lower, 'glad i could assist')
            || str_starts_with($lower, "i'm here to help with anything related")
            || str_starts_with($lower, "i'm doing great, thanks for asking");
    }

    private static function summaryRedisKey(int $organizationId, int $botId, int $conversationId): string
    {
        return "monkitx:summary:org{$organizationId}:bot{$botId}:conv{$conversationId}";
    }

    /**
     * @return array{summary:string, until_id:int, cache_hit:bool, cache_layer:string}
     */
    private static function readSummary(PDO $pdo, int $organizationId, int $botId, int $conversationId): array
    {
        $redisKey = self::summaryRedisKey($organizationId, $botId, $conversationId);
        if (RedisService::isConfigured()) {
            $raw = RedisService::get($redisKey);
            if ($raw !== null && $raw !== '') {
                $dec = json_decode($raw, true);
                if (is_array($dec) && isset($dec['summary'])) {
                    return [
                        'summary' => (string) $dec['summary'],
                        'until_id' => (int) ($dec['until_id'] ?? 0),
                        'cache_hit' => true,
                        'cache_layer' => 'redis_summary',
                    ];
                }
            }
        }

        try {
            $stmt = $pdo->prepare(
                'SELECT c.context_summary, c.summarized_until_message_id
                 FROM conversations c
                 INNER JOIN bots b ON b.id = c.bot_id
                 WHERE c.id = ? AND c.bot_id = ? AND b.organization_id = ?
                 LIMIT 1'
            );
            $stmt->execute([$conversationId, $botId, $organizationId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['context_summary'])) {
                $summary = trim((string) $row['context_summary']);
                $untilId = (int) ($row['summarized_until_message_id'] ?? 0);
                if (RedisService::isConfigured() && $summary !== '') {
                    RedisService::setex($redisKey, self::SUMMARY_CACHE_TTL_SECONDS, json_encode([
                        'summary' => $summary,
                        'until_id' => $untilId,
                    ]) ?: '');
                }
                return [
                    'summary' => $summary,
                    'until_id' => $untilId,
                    'cache_hit' => false,
                    'cache_layer' => 'mysql',
                ];
            }
        } catch (Throwable $e) {
            // Gracefully handle pre-047 schema
        }

        return ['summary' => '', 'until_id' => 0, 'cache_hit' => false, 'cache_layer' => 'miss'];
    }

    /**
     * @param array<int, array<string, mixed>> $olderRows
     * @return array{summary:string, cache_hit:bool, cache_layer:string}
     */
    private static function getOrUpdateSummary(
        PDO $pdo,
        int $organizationId,
        int $botId,
        int $conversationId,
        array $olderRows
    ): array {
        $existing = self::readSummary($pdo, $organizationId, $botId, $conversationId);
        $latestOlderId = 0;
        foreach ($olderRows as $r) {
            $latestOlderId = max($latestOlderId, (int) ($r['id'] ?? 0));
        }

        if ($existing['summary'] !== '' && $existing['until_id'] >= $latestOlderId) {
            return [
                'summary' => $existing['summary'],
                'cache_hit' => $existing['cache_hit'],
                'cache_layer' => $existing['cache_layer'],
            ];
        }

        $digest = self::buildDeterministicSummary($existing['summary'], $olderRows, $existing['until_id']);
        if ($digest === '') {
            return ['summary' => $existing['summary'], 'cache_hit' => $existing['cache_hit'], 'cache_layer' => $existing['cache_layer']];
        }

        try {
            $upd = $pdo->prepare(
                'UPDATE conversations c
                 INNER JOIN bots b ON b.id = c.bot_id
                 SET c.context_summary = ?, c.summarized_until_message_id = ?, c.summary_updated_at = NOW()
                 WHERE c.id = ? AND c.bot_id = ? AND b.organization_id = ?'
            );
            $upd->execute([$digest, $latestOlderId, $conversationId, $botId, $organizationId]);

            if (RedisService::isConfigured()) {
                RedisService::setex(
                    self::summaryRedisKey($organizationId, $botId, $conversationId),
                    self::SUMMARY_CACHE_TTL_SECONDS,
                    json_encode(['summary' => $digest, 'until_id' => $latestOlderId]) ?: ''
                );
            }
        } catch (Throwable $e) {
            error_log('ConversationMemoryService summary persist error: ' . $e->getMessage());
        }

        return ['summary' => $digest, 'cache_hit' => false, 'cache_layer' => 'generated'];
    }

    /**
     * Build a compact factual summary of positive topics/entities/preferences only
     * (never injects negative "Not in KB" lines that bias small models to over-abstain).
     *
     * @param array<int, array<string, mixed>> $olderRows
     */
    private static function buildDeterministicSummary(string $priorSummary, array $olderRows, int $afterId): string
    {
        $topics = [];
        $entities = [];

        if ($priorSummary !== '') {
            foreach (explode("\n", $priorSummary) as $line) {
                $line = trim($line);
                if (str_starts_with($line, 'Prior user topics:')) {
                    $topics[] = trim(substr($line, strlen('Prior user topics:')));
                } elseif (str_starts_with($line, 'Key context:')) {
                    $entities[] = trim(substr($line, strlen('Key context:')));
                }
            }
        }

        foreach ($olderRows as $r) {
            $id = (int) ($r['id'] ?? 0);
            if ($afterId > 0 && $id <= $afterId) {
                continue;
            }
            $role = ($r['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $text = trim((string) preg_replace('/\s+/', ' ', (string) ($r['content'] ?? '')));
            if ($text === '') {
                continue;
            }

            if ($role === 'user') {
                $topics[] = mb_substr($text, 0, 80, 'UTF-8');
            } else {
                if (self::isAbstentionText($text)) {
                    continue;
                }
                $cleanFact = trim((string) preg_replace('/\[Source:[^\]]+\]\s*/i', '', $text));
                $firstSent = preg_split('/(?<=[.!?])\s+/', $cleanFact, 2)[0] ?? $cleanFact;
                $entities[] = mb_substr($firstSent, 0, 100, 'UTF-8');
            }
        }

        $topics = array_slice(array_values(array_unique(array_filter($topics))), -2);
        $entities = array_slice(array_values(array_unique(array_filter($entities))), -2);

        $lines = [];
        if (!empty($topics)) {
            $lines[] = 'Prior user topics: ' . implode('; ', $topics);
        }
        if (!empty($entities)) {
            $lines[] = 'Key context: ' . implode(' | ', $entities);
        }

        $out = implode("\n", $lines);
        if (mb_strlen($out, 'UTF-8') > self::MAX_SUMMARY_CHARS) {
            $out = mb_substr($out, 0, self::MAX_SUMMARY_CHARS - 3, 'UTF-8') . '...';
        }
        return $out;
    }
}
