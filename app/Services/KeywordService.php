<?php

declare(strict_types=1);

namespace App\Services;

class KeywordService
{
    /**
     * Check if text matches keyword rules
     *
     * @param string $text The text to search
     * @param array $config Configuration:
     *   - 'keywords': string|array
     *   - 'match_rule': 'any'|'all'|'exact'|'contains' (default: 'any')
     *   - 'case_sensitive': bool (default: false)
     *   - 'excluded_keywords': string|array (optional)
     * @return array ['matched' => bool, 'matched_keywords' => array, 'excluded_hit' => ?string]
     */
    public static function evaluate(string $text, array $config): array
    {
        $rawKeywords = $config['keywords'] ?? [];
        if (is_string($rawKeywords)) {
            $keywords = array_filter(array_map('trim', explode(',', $rawKeywords)));
        } elseif (is_array($rawKeywords)) {
            $keywords = array_filter(array_map('trim', $rawKeywords));
        } else {
            $keywords = [];
        }

        if (empty($keywords)) {
            return [
                'matched' => false,
                'matched_keywords' => [],
                'excluded_hit' => null
            ];
        }

        $matchRule = strtolower((string)($config['match_rule'] ?? 'any'));
        $caseSensitive = (bool)($config['case_sensitive'] ?? false);

        // Check excluded keywords first
        $rawExcluded = $config['excluded_keywords'] ?? [];
        if (is_string($rawExcluded)) {
            $excluded = array_filter(array_map('trim', explode(',', $rawExcluded)));
        } elseif (is_array($rawExcluded)) {
            $excluded = array_filter(array_map('trim', $rawExcluded));
        } else {
            $excluded = [];
        }

        foreach ($excluded as $exc) {
            if ($exc === '') {
                continue;
            }
            if ($caseSensitive) {
                if (str_contains($text, $exc)) {
                    return [
                        'matched' => false,
                        'matched_keywords' => [],
                        'excluded_hit' => $exc
                    ];
                }
            } else {
                if (stripos($text, $exc) !== false) {
                    return [
                        'matched' => false,
                        'matched_keywords' => [],
                        'excluded_hit' => $exc
                    ];
                }
            }
        }

        $matchedList = [];
        $compareText = $caseSensitive ? $text : mb_strtolower($text);

        if ($matchRule === 'exact') {
            $trimmedCompare = trim($compareText);
            foreach ($keywords as $kw) {
                $kwCompare = $caseSensitive ? $kw : mb_strtolower($kw);
                if ($trimmedCompare === $kwCompare) {
                    $matchedList[] = $kw;
                }
            }
            return [
                'matched' => !empty($matchedList),
                'matched_keywords' => $matchedList,
                'excluded_hit' => null
            ];
        }

        foreach ($keywords as $kw) {
            $kwCompare = $caseSensitive ? $kw : mb_strtolower($kw);
            if ($kwCompare === '') {
                continue;
            }

            // Word-boundary or substring match
            if ($caseSensitive) {
                if (str_contains($text, $kw)) {
                    $matchedList[] = $kw;
                }
            } else {
                if (stripos($text, $kw) !== false) {
                    $matchedList[] = $kw;
                }
            }
        }

        if ($matchRule === 'all') {
            $matched = count($matchedList) === count($keywords);
        } else {
            // 'any' or default
            $matched = !empty($matchedList);
        }

        return [
            'matched' => $matched,
            'matched_keywords' => $matchedList,
            'excluded_hit' => null
        ];
    }

    /**
     * Convenience helper to return boolean match
     */
    public static function matches(
        string $text,
        $keywords,
        string $matchRule = 'any',
        bool $caseSensitive = false,
        $excludedKeywords = []
    ): bool {
        $res = self::evaluate($text, [
            'keywords' => $keywords,
            'match_rule' => $matchRule,
            'case_sensitive' => $caseSensitive,
            'excluded_keywords' => $excludedKeywords
        ]);
        return (bool)$res['matched'];
    }
}