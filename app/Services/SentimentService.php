<?php

declare(strict_types=1);

namespace App\Services;

use OllamaService;
use Throwable;

class SentimentService
{
    /**
     * Urgent and Negative heuristic indicators for fast fallback
     */
    private const URGENT_PATTERNS = [
        'urgent', 'asap', 'emergency', 'immediately', 'critical', 'danger', 'fraud', 'unauthorized',
        'security breach', 'outage', 'cannot access', 'lawyer', 'sue you', 'police', 'threat', 'refund now'
    ];

    private const NEGATIVE_PATTERNS = [
        'terrible', 'horrible', 'worst', 'awful', 'angry', 'disappointed', 'hate', 'bad', 'useless',
        'poor', 'scam', 'waste of money', 'frustrated', 'complaint', 'broken', 'error', 'fails', 'cancel subscription'
    ];

    private const POSITIVE_PATTERNS = [
        'great', 'amazing', 'excellent', 'wonderful', 'love', 'perfect', 'awesome', 'good', 'thank you',
        'thanks', 'helpful', 'best', 'pleasure', 'appreciate', 'happy', 'fantastic', 'superb'
    ];

    /**
     * Analyze message text and determine sentiment: positive, neutral, negative, urgent
     *
     * @param string $text
     * @param bool $useLLM
     * @return array ['sentiment' => string, 'score' => float, 'is_urgent' => bool, 'confidence' => float, 'source' => string]
     */
    public static function analyze(string $text, bool $useLLM = true): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return [
                'sentiment' => 'neutral',
                'score' => 0.50,
                'is_urgent' => false,
                'confidence' => 1.0,
                'source' => 'empty'
            ];
        }

        // Fast keyword check for immediate urgency or sentiment
        $fastResult = self::heuristicAnalyze($clean);

        // If highly confident fast heuristic (e.g. clearly urgent or strongly positive/negative), or if LLM disabled
        if (!$useLLM || $fastResult['confidence'] >= 0.90) {
            return $fastResult;
        }

        // Attempt LLM inference via Ollama
        try {
            $prompt = <<<PROMPT
Analyze the sentiment of the following customer message. Classify it strictly into one of: POSITIVE, NEUTRAL, NEGATIVE, URGENT.
Return JSON only with keys: "sentiment" (one of POSITIVE, NEUTRAL, NEGATIVE, URGENT) and "confidence" (float between 0.0 and 1.0).

Message: "{$clean}"
PROMPT;

            $ollama = new OllamaService('qwen3:0.6b');
            $response = $ollama->chat([
                ['role' => 'system', 'content' => 'You are a customer sentiment classifier. Reply ONLY with JSON.'],
                ['role' => 'user', 'content' => $prompt]
            ]);

            // Extract JSON from response
            if (preg_match('/\{[\s\S]*?\}/', $response, $matches)) {
                $decoded = json_decode($matches[0], true);
                if (is_array($decoded) && !empty($decoded['sentiment'])) {
                    $llmSentiment = strtolower(trim((string)$decoded['sentiment']));
                    $allowed = ['positive', 'neutral', 'negative', 'urgent'];
                    if (in_array($llmSentiment, $allowed, true)) {
                        $confidence = isset($decoded['confidence']) ? max(0.0, min(1.0, (float)$decoded['confidence'])) : 0.85;
                        return [
                            'sentiment' => $llmSentiment,
                            'score' => self::sentimentToScore($llmSentiment),
                            'is_urgent' => $llmSentiment === 'urgent',
                            'confidence' => round($confidence, 2),
                            'source' => 'ollama'
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Sentiment LLM analysis failed, falling back to heuristics: ' . $e->getMessage());
        }

        return $fastResult;
    }

    /**
     * Rule-based heuristic sentiment evaluation
     */
    public static function heuristicAnalyze(string $text): array
    {
        $lower = mb_strtolower($text);

        // Check urgency
        foreach (self::URGENT_PATTERNS as $pattern) {
            if (stripos($lower, $pattern) !== false) {
                return [
                    'sentiment' => 'urgent',
                    'score' => 0.10,
                    'is_urgent' => true,
                    'confidence' => 0.95,
                    'source' => 'heuristic'
                ];
            }
        }

        // Count positive vs negative words
        $posCount = 0;
        foreach (self::POSITIVE_PATTERNS as $pattern) {
            if (stripos($lower, $pattern) !== false) {
                $posCount++;
            }
        }

        $negCount = 0;
        foreach (self::NEGATIVE_PATTERNS as $pattern) {
            if (stripos($lower, $pattern) !== false) {
                $negCount++;
            }
        }

        if ($negCount > $posCount) {
            return [
                'sentiment' => 'negative',
                'score' => max(0.1, round(0.4 - ($negCount * 0.1), 2)),
                'is_urgent' => false,
                'confidence' => min(0.9, 0.6 + ($negCount * 0.1)),
                'source' => 'heuristic'
            ];
        }

        if ($posCount > $negCount) {
            return [
                'sentiment' => 'positive',
                'score' => min(0.95, round(0.6 + ($posCount * 0.1), 2)),
                'is_urgent' => false,
                'confidence' => min(0.9, 0.6 + ($posCount * 0.1)),
                'source' => 'heuristic'
            ];
        }

        return [
            'sentiment' => 'neutral',
            'score' => 0.50,
            'is_urgent' => false,
            'confidence' => 0.70,
            'source' => 'heuristic'
        ];
    }

    private static function sentimentToScore(string $sentiment): float
    {
        return match ($sentiment) {
            'positive' => 0.85,
            'neutral' => 0.50,
            'negative' => 0.20,
            'urgent' => 0.10,
            default => 0.50,
        };
    }
}