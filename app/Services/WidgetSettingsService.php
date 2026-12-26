<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Normalizes, validates, and sanitizes AI Chat Widget customization settings
 * stored in bots.widget_settings and delivered via /api/widget/config.php.
 */
class WidgetSettingsService
{
    public const ALLOWED_THEMES = ['light', 'dark', 'auto'];
    public const ALLOWED_FONTS = ['inter', 'poppins', 'system'];
    public const ALLOWED_TEXT_SIZES = ['sm', 'md', 'lg'];
    public const ALLOWED_POSITIONS = ['bottom-right', 'bottom-left', 'top-right', 'top-left'];
    public const ALLOWED_PRECHAT_MODES = ['required', 'skippable'];
    public const ALLOWED_PRECHAT_FIELDS = ['name', 'phone', 'email'];

    public static function sanitizeHexColor(string $value, string $fallback): string
    {
        $v = trim($value);
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
            return strtoupper($v);
        }
        if (preg_match('/^#[0-9a-fA-F]{3}$/', $v)) {
            return strtoupper('#' . $v[1] . $v[1] . $v[2] . $v[2] . $v[3] . $v[3]);
        }
        return $fallback;
    }

    public static function sanitizeUrl(string $value, int $maxLen = 500): string
    {
        $v = trim($value);
        if ($v === '') {
            return '';
        }
        if (mb_strlen($v) > $maxLen) {
            $v = mb_substr($v, 0, $maxLen);
        }
        if (str_starts_with($v, '/') && !str_starts_with($v, '//')) {
            return $v;
        }
        $scheme = strtolower((string) parse_url($v, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $v : '';
    }

    public static function sanitizeGreeting(string $raw, string $fallback = 'Hello! How can I assist you today?'): string
    {
        $greeting = trim($raw);
        $greeting = preg_replace('/Hello!\s*[,.]+\s*How can I assist you today\?/i', 'Hello! How can I assist you today?', $greeting) ?? $greeting;
        $greeting = preg_replace('/([!?.])\s*[,.]+\s*([A-Za-z])/u', '$1 $2', $greeting) ?? $greeting;
        if ($greeting === '') {
            $greeting = $fallback;
        }
        return mb_substr($greeting, 0, 1000);
    }

    public static function normalizePosition(string $pos): string
    {
        $p = strtolower(trim($pos));
        if ($p === 'right') return 'bottom-right';
        if ($p === 'left') return 'bottom-left';
        return in_array($p, self::ALLOWED_POSITIONS, true) ? $p : 'bottom-right';
    }

    public static function normalize(array $raw, string $botName = 'AI Assistant', string $welcomeMessage = ''): array
    {
        $themeMode = strtolower(trim((string) ($raw['theme_mode'] ?? 'light')));
        if (!in_array($themeMode, self::ALLOWED_THEMES, true)) {
            $themeMode = 'light';
        }

        $fontFamily = strtolower(trim((string) ($raw['font_family'] ?? 'system')));
        if (!in_array($fontFamily, self::ALLOWED_FONTS, true)) {
            $fontFamily = 'system';
        }

        $textSize = strtolower(trim((string) ($raw['text_size'] ?? 'md')));
        if (!in_array($textSize, self::ALLOWED_TEXT_SIZES, true)) {
            $textSize = 'md';
        }

        $cornerRadius = isset($raw['corner_radius']) ? (int) $raw['corner_radius'] : 16;
        $cornerRadius = max(0, min(32, $cornerRadius));

        $width = isset($raw['widget_width']) ? (int) $raw['widget_width'] : 360;
        $width = max(280, min(600, $width));

        $height = isset($raw['widget_height']) ? (int) $raw['widget_height'] : 520;
        $height = max(400, min(800, $height));

        $position = self::normalizePosition((string) ($raw['position'] ?? 'bottom-right'));
        $offsetX = max(-200, min(300, (int) ($raw['offset_x'] ?? 24)));
        $offsetY = max(-200, min(300, (int) ($raw['offset_y'] ?? 24)));
        $offsetXUnit = ($raw['offset_x_unit'] ?? 'px') === '%' ? '%' : 'px';
        $offsetYUnit = ($raw['offset_y_unit'] ?? 'px') === '%' ? '%' : 'px';
        $zIndex = max(100, min(2147483647, (int) ($raw['z_index'] ?? 999999)));

        $proactiveDelay = max(0, min(60, (int) ($raw['proactive_greeting_delay'] ?? 5)));
        $proactiveText = mb_substr(trim((string) ($raw['proactive_greeting_text'] ?? 'Hi there! Need any help?')), 0, 240);
        if ($proactiveText === '') {
            $proactiveText = 'Hi there! Need any help?';
        }

        $quickReplies = [];
        if (isset($raw['quick_replies']) && is_array($raw['quick_replies'])) {
            foreach ($raw['quick_replies'] as $qr) {
                $q = mb_substr(trim((string) $qr), 0, 80);
                if ($q !== '') {
                    $quickReplies[] = $q;
                }
                if (count($quickReplies) >= 4) {
                    break;
                }
            }
        }

        $prechatMode = strtolower(trim((string) ($raw['prechat_mode'] ?? 'skippable')));
        if (!in_array($prechatMode, self::ALLOWED_PRECHAT_MODES, true)) {
            $prechatMode = 'skippable';
        }

        $prechatFields = [];
        if (isset($raw['prechat_fields']) && is_array($raw['prechat_fields'])) {
            foreach ($raw['prechat_fields'] as $f) {
                $fn = strtolower(trim((string) $f));
                if (in_array($fn, self::ALLOWED_PRECHAT_FIELDS, true) && !in_array($fn, $prechatFields, true)) {
                    $prechatFields[] = $fn;
                }
            }
        }
        if (empty($prechatFields)) {
            $prechatFields = ['name', 'email'];
        }

        $whatsappRaw = trim((string) ($raw['whatsapp_number'] ?? ''));
        $whatsappClean = mb_substr(preg_replace('/[^0-9+]/', '', $whatsappRaw) ?? '', 0, 24);

        $defaultState = strtolower(trim((string) ($raw['default_state'] ?? 'closed')));
        if (!in_array($defaultState, ['closed', 'open'], true)) {
            $defaultState = 'closed';
        }

        $primaryColor = self::sanitizeHexColor((string) ($raw['primary_color'] ?? '#111827'), '#111827');
        $userBubbleColor = self::sanitizeHexColor((string) ($raw['user_bubble_color'] ?? $primaryColor), $primaryColor);
        $aiBubbleColor = self::sanitizeHexColor((string) ($raw['ai_bubble_color'] ?? '#F3F4F6'), '#F3F4F6');

        $agentName = mb_substr(trim((string) ($raw['agent_name'] ?? '')), 0, 100);
        if ($agentName === '') {
            $agentName = $botName !== '' ? $botName : 'AI Assistant';
        }

        $onlineStatusText = mb_substr(trim((string) ($raw['online_status_text'] ?? 'Online')), 0, 60);
        if ($onlineStatusText === '') {
            $onlineStatusText = 'Online';
        }

        $customCssResult = WidgetCssSanitizer::sanitize((string) ($raw['custom_css'] ?? ''));

        return [
            'enabled' => isset($raw['enabled']) ? (bool) $raw['enabled'] : true,
            'agent_name' => $agentName,
            'online_status_text' => $onlineStatusText,
            'show_online_status' => array_key_exists('show_online_status', $raw) ? (bool) $raw['show_online_status'] : true,
            'avatar_url' => self::sanitizeUrl((string) ($raw['avatar_url'] ?? '')),
            'launcher_icon_url' => self::sanitizeUrl((string) ($raw['launcher_icon_url'] ?? '')),
            'theme_mode' => $themeMode,
            'primary_color' => $primaryColor,
            'user_bubble_color' => $userBubbleColor,
            'ai_bubble_color' => $aiBubbleColor,
            'font_family' => $fontFamily,
            'text_size' => $textSize,
            'corner_radius' => $cornerRadius,
            'widget_width' => $width,
            'widget_height' => $height,
            'launcher_text' => mb_substr(trim((string) ($raw['launcher_text'] ?? '')), 0, 50),
            'position' => $position,
            'offset_x' => $offsetX,
            'offset_x_unit' => $offsetXUnit,
            'offset_y' => $offsetY,
            'offset_y_unit' => $offsetYUnit,
            'z_index' => $zIndex,
            'draggable_launcher' => (bool) ($raw['draggable_launcher'] ?? false),
            'show_on_desktop' => array_key_exists('show_on_desktop', $raw) ? (bool) $raw['show_on_desktop'] : true,
            'show_on_mobile' => array_key_exists('show_on_mobile', $raw) ? (bool) $raw['show_on_mobile'] : true,
            'mobile_fullscreen' => array_key_exists('mobile_fullscreen', $raw) ? (bool) $raw['mobile_fullscreen'] : true,
            'default_state' => $defaultState,
            'proactive_greeting_enabled' => (bool) ($raw['proactive_greeting_enabled'] ?? false),
            'proactive_greeting_text' => $proactiveText,
            'proactive_greeting_delay' => $proactiveDelay,
            'greeting_message' => self::sanitizeGreeting((string) ($raw['greeting_message'] ?? $welcomeMessage)),
            'quick_replies' => $quickReplies,
            'sound_enabled' => array_key_exists('sound_enabled', $raw) ? (bool) $raw['sound_enabled'] : true,
            'unread_badge_enabled' => array_key_exists('unread_badge_enabled', $raw) ? (bool) $raw['unread_badge_enabled'] : true,
            'persist_history' => array_key_exists('persist_history', $raw) ? (bool) $raw['persist_history'] : true,
            'allow_restart_chat' => array_key_exists('allow_restart_chat', $raw) ? (bool) $raw['allow_restart_chat'] : true,
            'prechat_enabled' => (bool) ($raw['prechat_enabled'] ?? false),
            'prechat_mode' => $prechatMode,
            'prechat_fields' => $prechatFields,
            'whatsapp_enabled' => (bool) ($raw['whatsapp_enabled'] ?? false),
            'whatsapp_number' => $whatsappClean,
            'callback_enabled' => (bool) ($raw['callback_enabled'] ?? false),
            'handover_enabled' => (bool) ($raw['handover_enabled'] ?? false),
            'handover_button_label' => (static function ($val): string {
                $clean = trim(strip_tags((string) $val));
                $clean = preg_replace('/[\x00-\x1F\x7F]+/u', '', $clean) ?? $clean;
                $clean = mb_substr(trim($clean), 0, 40);
                return $clean !== '' ? $clean : 'Request Human Agent';
            })($raw['handover_button_label'] ?? 'Request Human Agent'),
            'feedback_enabled' => array_key_exists('feedback_enabled', $raw) ? (bool) $raw['feedback_enabled'] : true,
            'preview_website_url' => self::sanitizeUrl((string) ($raw['preview_website_url'] ?? '')),
            'custom_css_enabled' => (bool) ($raw['custom_css_enabled'] ?? false),
            'custom_css' => $customCssResult['css'],
        ];
    }
}
