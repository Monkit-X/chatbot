<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Centralized Prompt Builder, Priority Token Budgeter, Safe Smalltalk Matcher,
 * and Adaptive Output Controller for all AI channels (widget stream, widget chat,
 * WhatsApp, and Telegram).
 *
 * Component token counts returned by this class are explicitly marked as
 * BPE-calibrated estimates; exact prompt/completion token counts are recorded
 * post-inference from Ollama metadata when available.
 */
class PromptBuilder
{
    /**
     * Exact normalized greetings that respond with the bot's configured welcome message.
     *
     * @var array<int, string>
     */
    private const GREETINGS = [
        'hi', 'hello', 'hey', 'hii', 'hiii', 'helo', 'hola',
        'namaste', 'good morning', 'good afternoon', 'good evening',
    ];

    /**
     * Exact normalized pure pleasantries / phatics with zero KB/domain intent.
     * Never matches company/product/pricing/about questions.
     *
     * @var array<string, string>
     */
    private const PLEASANTRIES = [
        'thanks' => "You're welcome! Let me know if you need any more help.",
        'thank you' => "You're very welcome! Feel free to ask if you have any other questions.",
        'thank you so much' => "You're very welcome! Happy to help.",
        'thx' => "You're welcome!",
        'thanks a lot' => "You're welcome! Let me know if you need anything else.",
        'bye' => 'Goodbye! Have a great day!',
        'goodbye' => 'Goodbye! Have a wonderful day ahead!',
        'see you' => 'Take care! Feel free to reach out anytime.',
        'cya' => 'Take care! Have a great day!',
        'ok' => 'Great! Let me know if you have any other questions.',
        'okay' => 'Glad I could assist! Feel free to ask anything else.',
        'got it' => "Understood! Let me know if you'd like to explore anything else.",
        'cool' => 'Awesome! Let me know how else I can help.',
        'great' => "Happy to help! Let me know if there's anything else you need.",
        'how are you' => "I'm doing great, thanks for asking! How can I help you today?",
        'how are u' => "I'm doing well, thank you! How can I assist you today?",
        'how r u' => "I'm doing well, thank you! How can I assist you today?",
        'hows it going' => "Going great, thanks! What can I help you find today?",
        'good night' => 'Good night! Reach out anytime you need assistance.',
    ];

    /**
     * Match pure greetings or pleasantries ONLY when there is zero question mark
     * and zero KB/domain intent, ensuring real KB questions never bypass RAG.
     *
     * @param array<string, mixed> $bot
     * @return array{type:string, reply:string}|null
     */
    public static function matchPureSmalltalk(string $message, array $bot = []): ?array
    {
        $trimmed = trim($message);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 32 || str_contains($trimmed, '?')) {
            return null;
        }

        $normalized = strtolower((string) preg_replace('/[^a-z0-9\s]/i', '', $trimmed));
        $normalized = trim((string) preg_replace('/\s+/', ' ', $normalized));
        if ($normalized === '') {
            return null;
        }

        if (in_array($normalized, self::GREETINGS, true)) {
            $welcome = trim((string) ($bot['welcome_message'] ?? ''));
            $welcome = (string) preg_replace('/Hello!\s*[,.]+\s*How can I assist you today\?/i', 'Hello! How can I assist you today?', $welcome);
            $welcome = (string) preg_replace('/([!?.])\s*[,.]+\s*([A-Za-z])/u', '$1 $2', $welcome);
            if ($welcome === '') {
                $welcome = 'Hello! How can I assist you today?';
            }
            return ['type' => 'greeting', 'reply' => $welcome];
        }

        if (isset(self::PLEASANTRIES[$normalized])) {
            return ['type' => 'pleasantry', 'reply' => self::PLEASANTRIES[$normalized]];
        }

        return null;
    }

    /**
     * Calibrated BPE-style heuristic estimator for component-level attribution.
     * Always flagged as an estimate (distinct from Ollama exact prompt_eval_count).
     */
    public static function estimateTokens(string $text): int
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return 0;
        }
        return max(1, (int) ceil(mb_strlen($trimmed, 'UTF-8') / 3.5));
    }

    /**
     * Determine whether a configured bot/business language represents default English.
     */
    public static function isEnglishLanguage(string $language): bool
    {
        $normalized = strtolower(str_replace('_', '-', trim($language)));
        return $normalized === ''
            || $normalized === 'english'
            || $normalized === 'en'
            || str_starts_with($normalized, 'en-');
    }

    /**
     * Build optimized prompt messages with priority token budgeting & adaptive output limits.
     *
     * @param array<string, mixed> $params
     * @return array{
     *   messages: array<int, array{role:string, content:string}>,
     *   options: array<string, mixed>,
     *   components: array<string, int>,
     *   budget_trimmed_history_count: int
     * }
     */
    public static function build(array $params): array
    {
        $bot = is_array($params['bot'] ?? null) ? $params['bot'] : [];
        $userMessage = trim((string) ($params['user_message'] ?? ''));
        $ragContext = trim((string) ($params['rag_context'] ?? ''));
        $ragDocs = is_array($params['rag_docs'] ?? null) ? $params['rag_docs'] : [];
        $ragConstraints = is_array($params['rag_constraints'] ?? null) ? $params['rag_constraints'] : [];
        $history = is_array($params['history'] ?? null) ? $params['history'] : [];
        $summary = trim((string) ($params['summary'] ?? ''));
        $visitor = is_array($params['visitor'] ?? null) ? $params['visitor'] : [];
        $kbOnlyMode = isset($params['kb_only_mode'])
            ? (bool) $params['kb_only_mode']
            : (isset($bot['kb_only_mode']) ? ((int) $bot['kb_only_mode'] === 1) : SystemSettingsService::getBoolean('kb_only_mode', true));

        $options = self::resolveOutputOptions($userMessage, $kbOnlyMode, $ragDocs);

        // 1. Protected System Identity, Language, Visitor & KB Safety Rules
        $baseIdentity = trim((string) ($bot['system_prompt'] ?? ''));
        if ($baseIdentity === '') {
            $baseIdentity = 'You are a helpful, accurate customer support assistant.';
        }

        $sysParts = [$baseIdentity];

        $botLanguage = trim((string) ($bot['language'] ?? 'English'));
        if (!self::isEnglishLanguage($botLanguage)) {
            $sysParts[] = "Language: Respond primarily in {$botLanguage} unless user asks otherwise.";
        }

        if (!empty($visitor)) {
            $vParts = [];
            $vName = mb_substr(trim((string) ($visitor['name'] ?? '')), 0, 100);
            $vEmail = mb_substr(trim((string) ($visitor['email'] ?? '')), 0, 150);
            $vPhone = mb_substr(trim((string) ($visitor['phone'] ?? '')), 0, 40);
            if ($vName !== '') {
                $vParts[] = "Name: {$vName}";
            }
            if ($vEmail !== '') {
                $vParts[] = "Email: {$vEmail}";
            }
            if ($vPhone !== '') {
                $vParts[] = "Phone: {$vPhone}";
            }
            if (!empty($vParts)) {
                $sysParts[] = 'Visitor: ' . implode(', ', $vParts) . '.';
            }
        }

        $hasVerifiedLocation = !empty($ragConstraints['has_hard_location']) && !empty($ragConstraints['locations']) && $ragContext !== '';
        if ($ragContext !== '') {
            if ($hasVerifiedLocation) {
                $rulesHeader = "STRICT KB RULES: Answer ONLY using facts, numbers, prices, and listings in the KNOWLEDGE BASE CONTEXT below. Do NOT guess or use outside knowledge. Even if only one matching project or land plot is listed for the requested location, present that option directly including its exact project/product name and all listed details instead of refusing.";
            } elseif ($kbOnlyMode) {
                $rulesHeader = "STRICT KB RULES: Answer ONLY using facts, numbers, prices, dates, and policies in the KNOWLEDGE BASE CONTEXT below. Do NOT guess or use outside knowledge. Cite [Source: title] when helpful. Prefer newer updates if dates conflict. Only if the context has zero relevant facts, reply: \"I couldn't find this information in the provided Knowledge Base.\"";
            } else {
                $rulesHeader = 'KNOWLEDGE BASE CONTEXT (PRIMARY SOURCE): Prioritize these exact facts, numbers, dates, and policies over general knowledge; prefer newer updates if dates conflict; state clearly if unavailable.';
            }
        } else {
            $rulesHeader = $kbOnlyMode
                ? 'No KB match found. Reply strictly: "I couldn\'t find this information in the provided Knowledge Base."'
                : 'No KB match found; do NOT invent company policies, prices, or facts.';
        }

        $coreSystemText = implode("\n\n", $sysParts) . "\n\n" . $rulesHeader;

        // 2. Context Window Budgeting (Ollama num_ctx unchanged; allocate safely inside prompt window)
        $contextWindow = SystemSettingsService::getInteger('llm_context_window', 2048);
        $reservedOutput = (int) ($options['num_predict'] ?? 220);
        $maxPromptTokens = max(640, $contextWindow - $reservedOutput - 64);

        // ChatML base overhead (~16 tokens) + per-message role tags (~4 tokens each)
        $coreSystemTokens = self::estimateTokens($coreSystemText);
        $userTokens = self::estimateTokens($userMessage);
        $verifiedLocBanner = $hasVerifiedLocation
            ? ' (verified for requested location: ' . implode(' / ', array_slice($ragConstraints['expanded_locations'] ?? $ragConstraints['locations'], 0, 2)) . ')'
            : '';
        $ragHeaderPrefix = $ragContext !== '' ? "\n\nKNOWLEDGE BASE CONTEXT{$verifiedLocBanner}:\n" : '';
        $ragTokens = $ragContext !== '' ? self::estimateTokens($ragHeaderPrefix . $ragContext) : 0;
        $summaryBlock = $summary !== '' ? "\n\nEarlier summary: {$summary}" : '';
        $summaryTokens = $summary !== '' ? self::estimateTokens($summaryBlock) : 0;

        $fixedTokens = 16 + 4 + $coreSystemTokens + $userTokens + $ragTokens;

        // Guard against extreme custom system prompt + RAG exceeding context window:
        // Trim RAG at paragraph boundary ONLY if fixedTokens itself exceeds budget.
        $effectiveRagContext = $ragContext;
        if ($fixedTokens > $maxPromptTokens && $effectiveRagContext !== '') {
            $allowedRagTokens = max(120, $maxPromptTokens - (16 + 4 + $coreSystemTokens + $userTokens));
            $allowedChars = max(300, (int) floor($allowedRagTokens * 3.4));
            if (strlen($effectiveRagContext) > $allowedChars) {
                $cut = mb_substr($effectiveRagContext, 0, $allowedChars, 'UTF-8');
                $lastPara = strrpos($cut, "\n\n");
                $effectiveRagContext = $lastPara !== false && $lastPara > 120 ? substr($cut, 0, $lastPara) : $cut;
                $ragTokens = self::estimateTokens($ragHeaderPrefix . $effectiveRagContext);
                $fixedTokens = 16 + 4 + $coreSystemTokens + $userTokens + $ragTokens;
            }
        }

        // Remaining budget goes to rolling summary + recent history (oldest history dropped first)
        $remainingBudget = max(0, $maxPromptTokens - $fixedTokens);

        $includedSummaryBlock = '';
        $includedSummaryTokens = 0;
        if ($summaryBlock !== '' && $summaryTokens <= $remainingBudget) {
            $includedSummaryBlock = $summaryBlock;
            $includedSummaryTokens = $summaryTokens;
            $remainingBudget -= $summaryTokens;
        }

        $selectedHistory = [];
        $historyTokens = 0;
        $trimmedHistoryCount = 0;

        // Walk newest -> oldest so most recent relevant turns always win
        $revHistory = array_reverse($history);
        foreach ($revHistory as $msg) {
            $role = ($msg['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($msg['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $cost = self::estimateTokens($content) + 4;
            if ($historyTokens + $cost > $remainingBudget) {
                $trimmedHistoryCount++;
                continue;
            }
            $historyTokens += $cost;
            array_unshift($selectedHistory, ['role' => $role, 'content' => $content]);
        }

        // Build final system message combining base identity + rules + optional summary + RAG
        $finalSystem = $coreSystemText . $includedSummaryBlock;
        if ($effectiveRagContext !== '') {
            $finalSystem .= $ragHeaderPrefix . $effectiveRagContext;
        }

        $messages = [
            ['role' => 'system', 'content' => $finalSystem],
        ];
        foreach ($selectedHistory as $h) {
            $messages[] = $h;
        }
        // Current user message is NEVER truncated and always appears last
        $messages[] = ['role' => 'user', 'content' => $userMessage];

        $totalEstimated = 16 + 4 + $coreSystemTokens + $includedSummaryTokens + $ragTokens + $historyTokens + $userTokens;

        return [
            'messages' => $messages,
            'options' => $options,
            'components' => [
                'system_tokens' => $coreSystemTokens + 16,
                'summary_tokens' => $includedSummaryTokens,
                'rag_tokens' => $ragTokens,
                'history_tokens' => $historyTokens,
                'user_tokens' => $userTokens + 4,
                'total_estimated_tokens' => $totalEstimated,
            ],
            'budget_trimmed_history_count' => $trimmedHistoryCount,
        ];
    }

    /**
     * Resolve adaptive output limits inside existing system configuration bounds.
     * Preserves exact temperature and context window settings.
     *
     * @param array<int, array<string, mixed>> $ragDocs
     * @return array<string, mixed>
     */
    public static function resolveOutputOptions(string $userMessage, bool $kbOnlyMode, array $ragDocs = []): array
    {
        $configuredMax = SystemSettingsService::getInteger('llm_max_tokens', 350);
        $words = preg_split('/\s+/u', trim($userMessage)) ?: [];
        $wordCount = count(array_filter($words, static fn($w) => $w !== ''));

        $isComplex = $wordCount >= 14
            || (bool) preg_match('/\b(compare|difference|explain|detail|details|list|all|steps|multiple|summarize|overview|and also|benefits|services|projects)\b/i', $userMessage);

        $isShortFactual = !$isComplex && (
            $wordCount <= 8
            || (bool) preg_match('/\b(phone|number|email|address|contact|price|cost|rera|timing|hours|where|when|is there)\b/i', $userMessage)
        );

        $numPredict = $configuredMax;
        if ($isShortFactual) {
            $numPredict = min($configuredMax, 180);
        } elseif (!$isComplex) {
            $numPredict = min($configuredMax, 240);
        }

        return [
            'temperature' => $kbOnlyMode ? 0.1 : SystemSettingsService::getFloat('llm_temperature', 0.4),
            'num_predict' => max(120, $numPredict),
        ];
    }
}
