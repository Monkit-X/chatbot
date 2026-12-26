<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use Exception;
use PDO;
use Throwable;

class TranslationService
{
    private static array $commonPhrases = [
        'es' => [
            'hola' => 'Hello',
            'buenos dias' => 'Good morning',
            'buenas tardes' => 'Good afternoon',
            'gracias' => 'Thank you',
            'muchas gracias' => 'Thank you very much',
            'por favor' => 'Please',
            'como estas' => 'How are you',
            'cuanto cuesta' => 'How much does it cost',
            'necesito ayuda' => 'I need help',
            'adíos' => 'Goodbye',
            'adios' => 'Goodbye'
        ],
        'fr' => [
            'bonjour' => 'Hello',
            'bon après-midi' => 'Good afternoon',
            'merci' => 'Thank you',
            'merci beaucoup' => 'Thank you very much',
            's\'il vous plaît' => 'Please',
            'sil vous plait' => 'Please',
            'comment allez-vous' => 'How are you',
            'combien coûte' => 'How much does it cost',
            'j\'ai besoin d\'aide' => 'I need help',
            'au revoir' => 'Goodbye'
        ],
        'de' => [
            'hallo' => 'Hello',
            'guten tag' => 'Good day',
            'guten morgen' => 'Good morning',
            'danke' => 'Thank you',
            'vielen dank' => 'Thank you very much',
            'bitte' => 'Please',
            'wie geht es ihnen' => 'How are you',
            'was kostet' => 'How much does it cost',
            'ich brauche hilfe' => 'I need help',
            'auf wiedersehen' => 'Goodbye'
        ],
        'hi' => [
            'नमस्ते' => 'Hello',
            'धन्यवाद' => 'Thank you',
            'कृपया' => 'Please',
            'आप कैसे हैं' => 'How are you',
            'मुझे मदद चाहिए' => 'I need help',
            'अलविदा' => 'Goodbye'
        ]
    ];

    /**
     * Detect language of given text
     */
    public static function detectLanguage(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return 'en';
        }

        // Script-based heuristic detection
        if (preg_match('/[\x{0900}-\x{097F}]/u', $clean)) {
            return 'hi'; // Devanagari / Hindi
        }
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $clean)) {
            return 'ar'; // Arabic
        }
        if (preg_match('/[\x{0400}-\x{04FF}]/u', $clean)) {
            return 'ru'; // Cyrillic
        }
        if (preg_match('/[\x{3040}-\x{30FF}]/u', $clean)) {
            return 'ja'; // Japanese
        }
        if (preg_match('/[\x{4E00}-\x{9FFF}]/u', $clean)) {
            return 'zh'; // Chinese
        }

        // Spanish accents or punctuation
        if (preg_match('/[¿¡áéíóúñ]/ui', $clean)) {
            return 'es';
        }

        // French accents
        if (preg_match('/[àâçèêëîïôûùüÿœæ]/ui', $clean)) {
            return 'fr';
        }

        // German umlauts
        if (preg_match('/[äöüß]/ui', $clean)) {
            return 'de';
        }

        // Common phrase detection
        $lower = strtolower($clean);
        foreach (self::$commonPhrases as $lang => $phrases) {
            foreach (array_keys($phrases) as $phrase) {
                if (str_contains($lower, $phrase)) {
                    return $lang;
                }
            }
        }

        // Use Ollama for deeper detection if needed
        try {
            if (!class_exists(\OllamaService::class, false)) {
                require_once __DIR__ . '/OllamaService.php';
            }
            $ollama = new \OllamaService('qwen3:0.6b');
            $messages = [
                ['role' => 'system', 'content' => 'Identify the 2-letter ISO 639-1 language code (e.g. en, es, fr, de, hi, zh, ar, ja, ru). Return ONLY the 2-letter code in lowercase, nothing else.'],
                ['role' => 'user', 'content' => "Text: \"{$clean}\""]
            ];
            $res = trim($ollama->chat($messages));
            $resCode = strtolower(preg_replace('/[^a-z]/', '', $res));
            if (strlen($resCode) === 2) {
                return $resCode;
            }
        } catch (Throwable $e) {
            error_log('TranslationService language detection error: ' . $e->getMessage());
        }

        return 'en';
    }

    /**
     * Translate text to target language
     */
    public static function translate(string $text, string $targetLanguage = 'en', ?string $sourceLanguage = null): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return [
                'success' => true,
                'source_language' => 'en',
                'target_language' => $targetLanguage,
                'translated_text' => '',
                'provider' => 'noop'
            ];
        }

        if ($sourceLanguage === null) {
            $sourceLanguage = self::detectLanguage($clean);
        }

        if ($sourceLanguage === $targetLanguage) {
            return [
                'success' => true,
                'source_language' => $sourceLanguage,
                'target_language' => $targetLanguage,
                'translated_text' => $clean,
                'provider' => 'same_language'
            ];
        }

        // Fast path for common dictionary phrases
        if (isset(self::$commonPhrases[$sourceLanguage])) {
            $lower = strtolower($clean);
            foreach (self::$commonPhrases[$sourceLanguage] as $phrase => $enTranslation) {
                if ($lower === $phrase || str_contains($lower, $phrase)) {
                    if ($targetLanguage === 'en') {
                        return [
                            'success' => true,
                            'source_language' => $sourceLanguage,
                            'target_language' => 'en',
                            'translated_text' => $enTranslation,
                            'provider' => 'dictionary'
                        ];
                    }
                }
            }
        }

        // Ollama neural translation
        try {
            if (!class_exists(\OllamaService::class, false)) {
                require_once __DIR__ . '/OllamaService.php';
            }
            $ollama = new \OllamaService('qwen3:0.6b');
            $prompt = "Translate the following text from {$sourceLanguage} to {$targetLanguage}. Preserve tone and formatting. Return ONLY the translated text, no explanations, no notes:";
            $messages = [
                ['role' => 'system', 'content' => $prompt],
                ['role' => 'user', 'content' => $clean]
            ];
            $translated = trim($ollama->chat($messages));
            if ($translated !== '') {
                return [
                    'success' => true,
                    'source_language' => $sourceLanguage,
                    'target_language' => $targetLanguage,
                    'translated_text' => $translated,
                    'provider' => 'ollama'
                ];
            }
        } catch (Throwable $e) {
            // Log translation failure and return non-cacheable fallback response
            error_log('TranslationService error: ' . $e->getMessage());
        }

        // Non-cacheable fallback response: do not report as successful neural translation
        return [
            'success' => false,
            'error' => 'Translation service temporarily unavailable',
            'source_language' => $sourceLanguage,
            'target_language' => $targetLanguage,
            'translated_text' => $clean,
            'provider' => 'fallback'
        ];
    }

    /**
     * Translates a message in the database, preserving the original and caching in message_translations
     */
    public static function translateMessage(PDO $pdo, int $messageId, string $targetLanguage = 'en'): array
    {
        // 1. Fetch original message
        $mStmt = $pdo->prepare('SELECT id, conversation_id, content FROM messages WHERE id = ? LIMIT 1');
        $mStmt->execute([$messageId]);
        $message = $mStmt->fetch(PDO::FETCH_ASSOC);

        if (!$message) {
            throw new Exception('Message not found');
        }

        $conversationId = (int) $message['conversation_id'];
        $content = (string) $message['content'];

        // 2. Check cache in message_translations (exclude unverified fallback records)
        $cStmt = $pdo->prepare(
            'SELECT source_language, target_language, translated_content, provider 
             FROM message_translations 
             WHERE message_id = ? AND target_language = ? AND provider != "fallback"
             LIMIT 1'
        );
        $cStmt->execute([$messageId, $targetLanguage]);
        $cached = $cStmt->fetch(PDO::FETCH_ASSOC);

        if ($cached) {
            return [
                'success' => true,
                'message_id' => $messageId,
                'conversation_id' => $conversationId,
                'original_content' => $content,
                'translated_text' => $cached['translated_content'],
                'source_language' => $cached['source_language'],
                'target_language' => $cached['target_language'],
                'provider' => $cached['provider'],
                'cached' => true
            ];
        }

        // 3. Perform translation
        $result = self::translate($content, $targetLanguage);

        if (empty($result['success']) || ($result['provider'] ?? '') === 'fallback') {
            return [
                'success' => false,
                'error' => $result['error'] ?? 'Translation failed',
                'message_id' => $messageId,
                'conversation_id' => $conversationId,
                'original_content' => $content,
                'translated_text' => $result['translated_text'] ?? $content,
                'source_language' => $result['source_language'] ?? 'en',
                'target_language' => $targetLanguage,
                'provider' => $result['provider'] ?? 'fallback',
                'cached' => false
            ];
        }

        // 4. Save valid translations to message_translations cache
        $insStmt = $pdo->prepare(
            'INSERT INTO message_translations 
                (message_id, conversation_id, source_language, target_language, translated_content, provider)
             VALUES 
                (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE 
                translated_content = VALUES(translated_content),
                provider = VALUES(provider)'
        );
        $insStmt->execute([
            $messageId,
            $conversationId,
            $result['source_language'],
            $targetLanguage,
            $result['translated_text'],
            $result['provider']
        ]);

        return [
            'success' => true,
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'original_content' => $content,
            'translated_text' => $result['translated_text'],
            'source_language' => $result['source_language'],
            'target_language' => $targetLanguage,
            'provider' => $result['provider'],
            'cached' => false
        ];
    }
}

