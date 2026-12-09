<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Database\Database;
use PDO;
use Throwable;

/**
 * Centralized telemetry recorder for all AI operations (chat, streaming chat, embeddings)
 * and live infrastructure health inspector (MySQL, Ollama, Qdrant, configured Redis).
 */
class AIUsageTracker
{
    /** @var array<string, mixed> */
    private static array $context = [];

    /** @var array<string, int|null> */
    private static array $lastUsage = [];

    public static function generateRequestId(): string
    {
        return 'req_' . bin2hex(random_bytes(12));
    }

    /**
     * @param array<string, mixed> $ctx
     */
    public static function setContext(array $ctx): void
    {
        self::$context = array_merge(self::$context, $ctx);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getContext(): array
    {
        return self::$context;
    }

    public static function clearContext(): void
    {
        self::$context = [];
    }

    /**
     * Return token & latency metadata from the most recent AI operation in this request.
     *
     * @return array<string, int|null>
     */
    public static function getLastUsage(): array
    {
        return self::$lastUsage;
    }

    public static function estimateTokens(string $text): int
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return 0;
        }
        return max(1, (int) ceil(mb_strlen($trimmed, 'UTF-8') / 4));
    }

    public static function classifyError(string $message, int $httpCode = 0): string
    {
        $lower = strtolower($message);
        if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout') || $httpCode === 504) {
            return 'timeout';
        }
        if (str_contains($lower, 'abort') || str_contains($lower, 'connection reset')) {
            return 'stream_aborted';
        }
        if (str_contains($lower, 'could not resolve') || str_contains($lower, 'failed to connect') || str_contains($lower, 'connection refused')) {
            return 'connection_error';
        }
        if ($httpCode >= 500) {
            return 'upstream_5xx';
        }
        if ($httpCode >= 400) {
            return 'upstream_4xx';
        }
        if (str_contains($lower, 'invalid') || str_contains($lower, 'json')) {
            return 'invalid_response';
        }
        return 'inference_error';
    }

    /**
     * Record a single AI operation cleanly and idempotently (deduplicated by request_id).
     * Never throws so AI responses & SSE streams cannot be disrupted by telemetry errors.
     *
     * @param array<string, mixed> $data
     */
    public static function record(array $data): bool
    {
        try {
            $ctx = self::$context;
            $requestId = trim((string) ($data['request_id'] ?? $ctx['request_id'] ?? ''));
            if ($requestId === '') {
                $requestId = self::generateRequestId();
            }

            $botId = isset($data['bot_id']) ? (int) $data['bot_id'] : (isset($ctx['bot_id']) ? (int) $ctx['bot_id'] : null);
            if ($botId !== null && $botId <= 0) {
                $botId = null;
            }

            $orgId = isset($data['organization_id']) ? (int) $data['organization_id'] : (isset($ctx['organization_id']) ? (int) $ctx['organization_id'] : null);
            if ($orgId !== null && $orgId <= 0) {
                $orgId = null;
            }

            $userId = isset($data['user_id']) ? (int) $data['user_id'] : (isset($ctx['user_id']) ? (int) $ctx['user_id'] : null);
            if ($userId !== null && $userId <= 0) {
                $userId = null;
            }

            $conversationId = isset($data['conversation_id']) ? (int) $data['conversation_id'] : (isset($ctx['conversation_id']) ? (int) $ctx['conversation_id'] : null);
            if ($conversationId !== null && $conversationId <= 0) {
                $conversationId = null;
            }

            $pdo = Database::getConnection();

            // Attribute organization automatically via bot_id when not explicitly provided
            if ($orgId === null && $botId !== null) {
                $orgStmt = $pdo->prepare('SELECT organization_id FROM bots WHERE id = ? LIMIT 1');
                $orgStmt->execute([$botId]);
                $resolvedOrg = $orgStmt->fetchColumn();
                if ($resolvedOrg !== false && (int) $resolvedOrg > 0) {
                    $orgId = (int) $resolvedOrg;
                }
            }

            $provider = strtolower(trim((string) ($data['provider'] ?? 'ollama')));
            if ($provider === '') {
                $provider = 'ollama';
            }

            $model = mb_substr(trim((string) ($data['model'] ?? 'unknown')), 0, 255);
            if ($model === '') {
                $model = 'unknown';
            }

            $modelType = strtolower(trim((string) ($data['model_type'] ?? 'chat')));
            if (!in_array($modelType, ['chat', 'embedding'], true)) {
                $modelType = 'chat';
            }

            $requestSource = mb_substr(trim((string) ($data['request_source'] ?? $ctx['request_source'] ?? 'api')), 0, 64);
            if ($requestSource === '') {
                $requestSource = 'api';
            }

            $promptTokens = max(0, (int) ($data['prompt_tokens'] ?? 0));
            $completionTokens = max(0, (int) ($data['completion_tokens'] ?? 0));
            $totalTokens = $promptTokens + $completionTokens;
            $tokensEstimated = !empty($data['tokens_estimated']) ? 1 : 0;
            $responseTimeMs = max(0, (int) ($data['response_time_ms'] ?? 0));

            $status = strtolower(trim((string) ($data['status'] ?? 'success')));
            if (!in_array($status, ['success', 'failed'], true)) {
                $status = 'success';
            }

            $errorCategory = null;
            if ($status === 'failed') {
                $rawCat = trim((string) ($data['error_category'] ?? 'inference_error'));
                $errorCategory = mb_substr(preg_replace('/[^a-zA-Z0-9_.-]/', '_', $rawCat) ?: 'inference_error', 0, 64);
            }

            // Local Ollama models use 'not_configured' unless an explicit infra cost rate is set in env
            $costUsd = null;
            $costType = 'not_configured';
            $infraRateRaw = Config::get('OLLAMA_INFRA_COST_PER_1M_TOKENS', '');
            if ($infraRateRaw !== '' && is_numeric($infraRateRaw) && (float) $infraRateRaw > 0 && $totalTokens > 0) {
                $costUsd = round(($totalTokens / 1000000.0) * (float) $infraRateRaw, 6);
                $costType = 'estimated_infra';
            }

            $systemTokens = isset($data['system_tokens']) ? max(0, (int) $data['system_tokens']) : (isset($ctx['system_tokens']) ? max(0, (int) $ctx['system_tokens']) : null);
            $historyTokens = isset($data['history_tokens']) ? max(0, (int) $data['history_tokens']) : (isset($ctx['history_tokens']) ? max(0, (int) $ctx['history_tokens']) : null);
            $summaryTokens = isset($data['summary_tokens']) ? max(0, (int) $data['summary_tokens']) : (isset($ctx['summary_tokens']) ? max(0, (int) $ctx['summary_tokens']) : null);
            $ragTokens = isset($data['rag_tokens']) ? max(0, (int) $data['rag_tokens']) : (isset($ctx['rag_tokens']) ? max(0, (int) $ctx['rag_tokens']) : null);
            $userTokens = isset($data['user_tokens']) ? max(0, (int) $data['user_tokens']) : (isset($ctx['user_tokens']) ? max(0, (int) $ctx['user_tokens']) : null);
            $cacheHit = !empty($data['cache_hit']) || !empty($ctx['cache_hit']) ? 1 : 0;
            $rawLayer = trim((string) ($data['cache_layer'] ?? $ctx['cache_layer'] ?? ''));
            $cacheLayer = $rawLayer !== '' ? mb_substr($rawLayer, 0, 32) : null;
            $estSaved = max(0, (int) ($data['estimated_tokens_saved'] ?? $ctx['estimated_tokens_saved'] ?? 0));
            $compEstimated = isset($data['component_tokens_estimated'])
                ? (!empty($data['component_tokens_estimated']) ? 1 : 0)
                : (isset($ctx['component_tokens_estimated']) ? (!empty($ctx['component_tokens_estimated']) ? 1 : 0) : 1);

            self::$lastUsage = [
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $totalTokens,
                'response_time_ms' => $responseTimeMs,
                'tokens_estimated' => $tokensEstimated,
            ];

            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO usage_logs (
                        request_id, organization_id, user_id, bot_id, conversation_id,
                        provider, model, model_type, request_source,
                        prompt_tokens, completion_tokens, total_tokens, tokens_estimated,
                        system_tokens, history_tokens, summary_tokens, rag_tokens, user_tokens,
                        cache_hit, cache_layer, estimated_tokens_saved, component_tokens_estimated,
                        response_time_ms, status, error_category, cost_usd, cost_type
                     ) VALUES (
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?
                     )
                     ON DUPLICATE KEY UPDATE id = id'
                );

                $stmt->execute([
                    $requestId,
                    $orgId,
                    $userId,
                    $botId,
                    $conversationId,
                    $provider,
                    $model,
                    $modelType,
                    $requestSource,
                    $promptTokens,
                    $completionTokens,
                    $totalTokens,
                    $tokensEstimated,
                    $systemTokens,
                    $historyTokens,
                    $summaryTokens,
                    $ragTokens,
                    $userTokens,
                    $cacheHit,
                    $cacheLayer,
                    $estSaved,
                    $compEstimated,
                    $responseTimeMs,
                    $status,
                    $errorCategory,
                    $costUsd,
                    $costType,
                ]);
            } catch (Throwable $colErr) {
                // Safe schema fallback if migration 047 columns aren't installed yet
                $stmt = $pdo->prepare(
                    'INSERT INTO usage_logs (
                        request_id, organization_id, user_id, bot_id, conversation_id,
                        provider, model, model_type, request_source,
                        prompt_tokens, completion_tokens, total_tokens, tokens_estimated,
                        response_time_ms, status, error_category, cost_usd, cost_type
                     ) VALUES (
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?
                     )
                     ON DUPLICATE KEY UPDATE id = id'
                );

                $stmt->execute([
                    $requestId,
                    $orgId,
                    $userId,
                    $botId,
                    $conversationId,
                    $provider,
                    $model,
                    $modelType,
                    $requestSource,
                    $promptTokens,
                    $completionTokens,
                    $totalTokens,
                    $tokensEstimated,
                    $responseTimeMs,
                    $status,
                    $errorCategory,
                    $costUsd,
                    $costType,
                ]);
            }

            return true;
        } catch (Throwable $e) {
            error_log('AIUsageTracker record error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Probe actual live health of MySQL, Ollama, Qdrant, and configured Redis.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getInfrastructureHealth(PDO $pdo): array
    {
        // 1. MySQL
        $mysqlHealth = ['status' => 'down', 'latency_ms' => null, 'detail' => 'Unreachable'];
        try {
            $t0 = microtime(true);
            $pdo->query('SELECT 1')->fetchColumn();
            $mysqlHealth = [
                'status' => 'healthy',
                'latency_ms' => (int) round((microtime(true) - $t0) * 1000),
                'detail' => 'Connected',
            ];
        } catch (Throwable $e) {
            $mysqlHealth['detail'] = 'Query failed';
        }

        // 2. Ollama
        $ollamaHost = Config::get('OLLAMA_HOST', 'ollama');
        $ollamaPort = Config::getInt('OLLAMA_PORT', 11434);
        $ollamaHealth = self::probeHttpService("http://{$ollamaHost}:{$ollamaPort}/api/tags", function (array $json): string {
            $count = isset($json['models']) && is_array($json['models']) ? count($json['models']) : 0;
            return "{$count} model(s) loaded";
        });

        // 3. Qdrant
        $qdrantHost = Config::get('QDRANT_HOST', 'qdrant');
        $qdrantPort = Config::getInt('QDRANT_PORT', 6333);
        $qdrantHealth = self::probeHttpService("http://{$qdrantHost}:{$qdrantPort}/collections", function (array $json): string {
            $cols = isset($json['result']['collections']) && is_array($json['result']['collections'])
                ? count($json['result']['collections'])
                : 0;
            return "{$cols} collection(s)";
        });

        // 4. Redis (Healthy / Degraded / Unavailable / Not Configured)
        $redisHealth = RedisService::getHealth();

        return [
            'mysql' => $mysqlHealth,
            'ollama' => $ollamaHealth,
            'qdrant' => $qdrantHealth,
            'redis' => $redisHealth,
        ];
    }

    /**
     * @return array{status:string, latency_ms:?int, detail:string}
     */
    private static function probeHttpService(string $url, callable $detailExtractor): array
    {
        $t0 = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $ms = (int) round((microtime(true) - $t0) * 1000);

        if ($raw === false || $code < 200 || $code >= 300) {
            return [
                'status' => 'down',
                'latency_ms' => $ms,
                'detail' => $code > 0 ? "HTTP {$code}" : 'Unreachable',
            ];
        }

        $json = json_decode((string) $raw, true);
        $detail = is_array($json) ? $detailExtractor($json) : 'Healthy';
        return [
            'status' => 'healthy',
            'latency_ms' => $ms,
            'detail' => $detail,
        ];
    }
}
