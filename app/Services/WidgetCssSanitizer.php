<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Strict parser, validator, and allowlist sanitizer for Widget Custom CSS.
 * Ensures customer-authored CSS applies only to that bot's embedded launcher
 * button and safe internal launcher child elements, blocking XSS, data
 * exfiltration (url/@import), host-page selectors, and click-blocking rules.
 */
class WidgetCssSanitizer
{
    public const MAX_LENGTH = 8192;

    /**
     * CSS properties permitted on the embedded launcher button & its icon/badge children.
     */
    private const ALLOWED_PROPERTIES = [
        'position',
        'top',
        'right',
        'bottom',
        'left',
        'inset',
        'margin',
        'margin-top',
        'margin-right',
        'margin-bottom',
        'margin-left',
        'padding',
        'padding-top',
        'padding-right',
        'padding-bottom',
        'padding-left',
        'width',
        'min-width',
        'max-width',
        'height',
        'min-height',
        'max-height',
        'aspect-ratio',
        'box-sizing',
        'gap',
        'row-gap',
        'column-gap',
        'border',
        'border-width',
        'border-style',
        'border-color',
        'border-top',
        'border-right',
        'border-bottom',
        'border-left',
        'border-radius',
        'border-top-left-radius',
        'border-top-right-radius',
        'border-bottom-left-radius',
        'border-bottom-right-radius',
        'outline',
        'outline-offset',
        'background',
        'background-color',
        'background-image',
        'color',
        'box-shadow',
        'opacity',
        'transform',
        'transform-origin',
        'transition',
        'filter',
        'backdrop-filter',
        '-webkit-backdrop-filter',
        'cursor',
        'font-size',
        'font-weight',
        'letter-spacing',
        'line-height',
        'z-index',
        'object-fit',
    ];

    /**
     * Sanitize untrusted CSS input and return canonical scoped CSS + warnings.
     *
     * @return array{css: string, valid: bool, errors: string[], warnings: string[]}
     */
    public static function sanitize(string $rawCss): array
    {
        $errors = [];
        $warnings = [];

        $css = str_replace("\0", '', $rawCss);
        $css = ltrim($css, "\xEF\xBB\xBF");
        $css = trim($css);

        if ($css === '') {
            return [
                'css' => '',
                'valid' => true,
                'errors' => [],
                'warnings' => [],
            ];
        }

        if (mb_strlen($css, 'UTF-8') > self::MAX_LENGTH) {
            $errors[] = 'Custom CSS cannot exceed ' . self::MAX_LENGTH . ' characters.';
            $css = mb_substr($css, 0, self::MAX_LENGTH, 'UTF-8');
        }

        if (preg_match('/[<>]/', $css)) {
            $errors[] = 'HTML tags and angle brackets (< or >) are not permitted in Custom CSS.';
            $css = preg_replace('/<\/?\s*style[^>]*>/i', '', $css) ?? $css;
            $css = str_replace(['<', '>'], '', $css);
        }

        // Remove CSS comments cleanly
        $css = preg_replace('/\/\*[\s\S]*?\*\//', '', $css) ?? $css;

        if (preg_match('/\\\\/', $css)) {
            $errors[] = 'CSS backslash escape sequences are not permitted.';
        }

        if (preg_match('/(?:url|image-set|expression|javascript:|vbscript:|data:|behavior\s*:|-moz-binding)/i', $css)) {
            $errors[] = 'External URLs, scripts, and legacy browser expressions are not permitted in Custom CSS.';
        }

        if (preg_match('/@(?:import|charset|namespace|font-face|keyframes|supports|layer|page)\b/i', $css)) {
            $warnings[] = 'Unsupported @-rules (such as @import or @font-face) were stripped; only @media blocks are allowed.';
        }

        $trimmed = trim($css);
        if ($trimmed === '') {
            return [
                'css' => '',
                'valid' => empty($errors),
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        // Support declaration-only shorthand (e.g. "bottom: 32px; right: 32px;")
        if (!str_contains($trimmed, '{') && !str_contains($trimmed, '}')) {
            $decls = self::sanitizeDeclarations($trimmed, $warnings, $errors);
            if ($decls === '') {
                return [
                    'css' => '',
                    'valid' => empty($errors),
                    'errors' => $errors,
                    'warnings' => $warnings,
                ];
            }
            return [
                'css' => ".ai-chatbot-button {\n  " . str_replace('; ', ";\n  ", $decls) . "\n}",
                'valid' => empty($errors),
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        // Verify balanced braces before parsing rule blocks
        if (!self::hasBalancedBraces($trimmed)) {
            $errors[] = 'Custom CSS contains unbalanced curly braces ({ }).';
            return [
                'css' => '',
                'valid' => false,
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        $blocks = self::parseBlocks($trimmed, $warnings, $errors);
        $compiledCss = trim(implode("\n\n", $blocks));

        if ($compiledCss === '' && empty($errors) && $trimmed !== '') {
            $warnings[] = 'No supported launcher CSS rules were kept after validation.';
        }

        return [
            'css' => $compiledCss,
            'valid' => empty($errors),
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    private static function hasBalancedBraces(string $css): bool
    {
        $depth = 0;
        $len = strlen($css);
        for ($i = 0; $i < $len; $i++) {
            $ch = $css[$i];
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            }
        }
        return $depth === 0;
    }

    /**
     * Top-level block parser supporting launcher rules and @media queries.
     *
     * @return string[]
     */
    private static function parseBlocks(string $css, array &$warnings, array &$errors): array
    {
        $output = [];
        $len = strlen($css);
        $pos = 0;

        while ($pos < $len) {
            while ($pos < $len && ctype_space($css[$pos])) {
                $pos++;
            }
            if ($pos >= $len) {
                break;
            }

            // Skip stray semicolons outside blocks
            if ($css[$pos] === ';') {
                $pos++;
                continue;
            }

            $openBrace = strpos($css, '{', $pos);
            if ($openBrace === false) {
                break;
            }

            $prelude = trim(substr($css, $pos, $openBrace - $pos));
            $closeBrace = self::findMatchingBrace($css, $openBrace);
            if ($closeBrace === false) {
                break;
            }

            $inner = substr($css, $openBrace + 1, $closeBrace - $openBrace - 1);
            $pos = $closeBrace + 1;

            if ($prelude === '') {
                continue;
            }

            if (str_starts_with($prelude, '@')) {
                if (preg_match('/^@media\s+([^{};<>\\\\]+)$/i', $prelude, $m)) {
                    $condition = trim($m[1]);
                    if (self::isSafeMediaCondition($condition)) {
                        $nestedBlocks = self::parseBlocks($inner, $warnings, $errors);
                        if (!empty($nestedBlocks)) {
                            $indented = implode("\n\n", array_map(
                                static fn (string $b): string => '  ' . str_replace("\n", "\n  ", $b),
                                $nestedBlocks
                            ));
                            $output[] = "@media {$condition} {\n{$indented}\n}";
                        }
                    } else {
                        $warnings[] = "Skipped unsafe @media condition: {$condition}.";
                    }
                } else {
                    $warnings[] = 'Skipped unsupported CSS at-rule block.';
                }
                continue;
            }

            $scopedSelector = self::sanitizeSelectorList($prelude, $warnings);
            if ($scopedSelector === '') {
                continue;
            }

            $cleanDecls = self::sanitizeDeclarations($inner, $warnings, $errors);
            if ($cleanDecls === '') {
                continue;
            }

            $output[] = "{$scopedSelector} {\n  " . str_replace('; ', ";\n  ", $cleanDecls) . "\n}";
        }

        return $output;
    }

    private static function findMatchingBrace(string $css, int $openIndex): int|false
    {
        $len = strlen($css);
        $depth = 0;
        for ($i = $openIndex; $i < $len; $i++) {
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return false;
    }

    private static function isSafeMediaCondition(string $condition): bool
    {
        if ($condition === '' || strlen($condition) > 160) {
            return false;
        }
        if (preg_match('/(?:url|;|[{}<>\\\\])/i', $condition)) {
            return false;
        }
        return (bool) preg_match('/^[a-zA-Z0-9\s(),.:_-]+$/', $condition);
    }

    /**
     * Map allowed launcher selectors onto canonical `.ai-chatbot-button` targets.
     */
    private static function sanitizeSelectorList(string $rawList, array &$warnings): string
    {
        $parts = array_filter(array_map('trim', explode(',', $rawList)), static fn (string $s): bool => $s !== '');
        $kept = [];

        foreach ($parts as $sel) {
            $normalized = self::normalizeSingleSelector($sel);
            if ($normalized !== '') {
                if (!in_array($normalized, $kept, true)) {
                    $kept[] = $normalized;
                }
            } else {
                $warnings[] = "Ignored disallowed selector \"{$sel}\". Custom CSS may only target the launcher button.";
            }
        }

        return implode(', ', $kept);
    }

    private static function normalizeSingleSelector(string $sel): string
    {
        // Reject sibling/attribute selectors and universal selectors
        if (preg_match('/[*+~\\[\\]=<>\\\\;]/', $sel)) {
            return '';
        }

        $collapsed = preg_replace('/\s+/', ' ', trim($sel)) ?? '';
        if ($collapsed === '') {
            return '';
        }

        // Split on direct child (>) or descendant space into launcher base + optional safe child
        $pattern = '/^(?:\.ai-chatbot-button|#ai-chatbot-launcher|\.ai-chatbot-launcher|:host|button)(:(?:hover|focus|focus-visible|active))?(?:\s*(?:>\s*)?(?:(\.ai-chatbot-launcher-icon-img|\.ai-chatbot-unread-badge|img|svg|span)(:(?:hover|focus|focus-visible|active))?))?$/i';

        if (!preg_match($pattern, $collapsed, $m)) {
            return '';
        }

        $rootPseudo = isset($m[1]) ? strtolower($m[1]) : '';
        $childTarget = $m[2] ?? '';
        $childPseudo = isset($m[3]) ? strtolower($m[3]) : '';

        $out = '.ai-chatbot-button' . $rootPseudo;
        if ($childTarget !== '') {
            $childNorm = str_starts_with($childTarget, '.') ? $childTarget : strtolower($childTarget);
            $out .= ' ' . $childNorm . $childPseudo;
        }

        return $out;
    }

    private static function sanitizeDeclarations(string $rawDecls, array &$warnings, array &$errors): string
    {
        $pairs = self::splitDeclarations($rawDecls);
        $clean = [];

        foreach ($pairs as $pair) {
            $colonIdx = strpos($pair, ':');
            if ($colonIdx === false) {
                continue;
            }

            $prop = strtolower(trim(substr($pair, 0, $colonIdx)));
            $val = trim(substr($pair, $colonIdx + 1));

            if ($prop === '' || $val === '') {
                continue;
            }

            if (!in_array($prop, self::ALLOWED_PROPERTIES, true)) {
                $warnings[] = "Skipped unsupported CSS property \"{$prop}\".";
                continue;
            }

            $sanitizedVal = self::sanitizeValue($prop, $val, $warnings, $errors);
            if ($sanitizedVal !== '') {
                $clean[$prop] = "{$prop}: {$sanitizedVal}";
            }
        }

        return empty($clean) ? '' : implode('; ', array_values($clean)) . ';';
    }

    /**
     * Split declarations on `;` while keeping parentheses intact (e.g. rgba/linear-gradient).
     *
     * @return string[]
     */
    private static function splitDeclarations(string $raw): array
    {
        $result = [];
        $buf = '';
        $parenDepth = 0;
        $len = strlen($raw);

        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($ch === '(') {
                $parenDepth++;
            } elseif ($ch === ')' && $parenDepth > 0) {
                $parenDepth--;
            }

            if ($ch === ';' && $parenDepth === 0) {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $result[] = $trimmed;
                }
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }

        $tail = trim($buf);
        if ($tail !== '') {
            $result[] = $tail;
        }

        return $result;
    }

    private static function sanitizeValue(string $prop, string $rawVal, array &$warnings, array &$errors): string
    {
        $val = preg_replace('/\s*!important\s*$/i', '', trim($rawVal)) ?? trim($rawVal);
        if ($val === '' || strlen($val) > 512) {
            return '';
        }

        if (preg_match('/[{}<>\\\\;]|(?:url|image-set|expression|javascript:|vbscript:|data:|behavior|-moz-binding)/i', $val)) {
            $errors[] = "Blocked unsafe CSS value for \"{$prop}\".";
            return '';
        }

        if (!self::hasBalancedParens($val)) {
            $warnings[] = "Skipped malformed value for \"{$prop}\" (unbalanced parentheses).";
            return '';
        }

        // Strict property-specific guards
        if ($prop === 'position') {
            if (strtolower($val) !== 'fixed') {
                $warnings[] = 'Launcher "position" only allows "fixed".';
                return '';
            }
            return 'fixed';
        }

        if ($prop === 'z-index') {
            if (!preg_match('/^\d+$/', $val)) {
                $warnings[] = 'Launcher "z-index" must be a positive integer.';
                return '';
            }
            $z = max(100, min(2147483647, (int) $val));
            return (string) $z;
        }

        if ($prop === 'opacity') {
            if (!is_numeric($val)) {
                $warnings[] = 'Launcher "opacity" must be numeric.';
                return '';
            }
            $op = max(0.1, min(1.0, (float) $val));
            return rtrim(rtrim(sprintf('%.2F', $op), '0'), '.');
        }

        if ($prop === 'background-image') {
            if (!preg_match('/^(?:none|(?:linear|radial|conic)-gradient\(.+\))$/i', $val)) {
                $warnings[] = 'Only CSS gradients or "none" are allowed for "background-image".';
                return '';
            }
        }

        if (!preg_match('/^[a-zA-Z0-9\s#%(),.+\-\/*"\']+$/', $val)) {
            $warnings[] = "Skipped unsupported characters in \"{$prop}\" value.";
            return '';
        }

        return $val;
    }

    private static function hasBalancedParens(string $val): bool
    {
        $depth = 0;
        $len = strlen($val);
        for ($i = 0; $i < $len; $i++) {
            if ($val[$i] === '(') {
                $depth++;
            } elseif ($val[$i] === ')') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            }
        }
        return $depth === 0;
    }
}
