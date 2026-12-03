<?php

declare(strict_types=1);

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Manages Cloudflare R2-backed runtime assets, global & organization themes,
 * CSS/HTML sanitization, caching, and runtime rendering bundles.
 */
class RuntimeThemeService
{
    public const ALLOWED_ASSET_TYPES = [
        'logo',
        'favicon',
        'background',
        'custom_font',
        'theme_image',
        'org_logo',
        'user_avatar',
    ];

    private const ALLOWED_MIME_EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'image/svg+xml' => 'svg',
        'font/woff2' => 'woff2',
        'application/font-woff2' => 'woff2',
    ];

    private const ALLOWED_HTML_TAGS = [
        'div', 'span', 'p', 'a', 'strong', 'em', 'b', 'i', 'u', 'small',
        'br', 'ul', 'ol', 'li', 'img', 'header', 'footer', 'nav', 'section',
    ];

    private const ALLOWED_HTML_ATTRS = [
        'class', 'id', 'href', 'src', 'alt', 'title', 'target', 'rel',
        'aria-label', 'role', 'width', 'height',
    ];

    public static function uploadAsset(
        PDO $pdo,
        ?int $organizationId,
        string $assetType,
        array $file,
        ?int $adminId = null,
        ?int $userId = null,
        string $visibility = 'public',
        ?int $replaceAssetId = null
    ): array {
        if (!in_array($assetType, self::ALLOWED_ASSET_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported asset_type: ' . $assetType);
        }

        if (!in_array($visibility, ['public', 'organization'], true)) {
            $visibility = $organizationId === null ? 'public' : 'organization';
        }

        if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Valid file upload is required.');
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
            throw new InvalidArgumentException('Uploaded temporary file is missing.');
        }

        $maxBytes = R2StorageService::getMaxUploadBytes();
        $size = (int) filesize($tmpPath);
        if ($size <= 0) {
            throw new InvalidArgumentException('Uploaded file is empty.');
        }
        if ($size > $maxBytes) {
            $mb = round($maxBytes / 1048576, 1);
            throw new InvalidArgumentException("File size exceeds the {$mb} MB limit.");
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo) {
            finfo_close($finfo);
        }

        // Handle SVG detection when finfo reports text/plain or text/xml
        $origName = basename((string) ($file['name'] ?? 'asset'));
        $extLower = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (($detectedMime === 'text/plain' || $detectedMime === 'text/xml' || $detectedMime === 'application/xml') && $extLower === 'svg') {
            $detectedMime = 'image/svg+xml';
        }
        if ($detectedMime === 'application/octet-stream' && $extLower === 'woff2') {
            $detectedMime = 'font/woff2';
        }

        if (!isset(self::ALLOWED_MIME_EXTENSIONS[$detectedMime])) {
            throw new InvalidArgumentException('Unsupported file type (' . ($detectedMime ?: 'unknown') . '). Allowed: PNG, JPG, WebP, ICO, SVG, WOFF2.');
        }

        $ext = self::ALLOWED_MIME_EXTENSIONS[$detectedMime];
        $binaryBody = file_get_contents($tmpPath);
        if ($binaryBody === false || $binaryBody === '') {
            throw new RuntimeException('Failed to read uploaded file bytes.');
        }

        if ($detectedMime === 'image/svg+xml') {
            $binaryBody = self::sanitizeSvg($binaryBody);
            $size = strlen($binaryBody);
        }

        $sha256 = hash('sha256', $binaryBody);
        $uuid = bin2hex(random_bytes(16));
        $prefix = $organizationId === null ? 'global' : ('orgs/' . $organizationId);
        $objectKey = $prefix . '/' . $assetType . '/' . $uuid . '.' . $ext;

        // Upload to Cloudflare R2
        R2StorageService::putObject($objectKey, $binaryBody, $detectedMime);

        // Insert metadata into MySQL
        $stmt = $pdo->prepare('
            INSERT INTO runtime_assets (
                organization_id, uploaded_by_user_id, uploaded_by_admin_id,
                asset_type, original_filename, object_key, mime_type,
                size_bytes, sha256_hash, storage_provider, visibility, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "cloudflare_r2", ?, "active")
        ');
        $stmt->execute([
            $organizationId,
            $userId,
            $adminId,
            $assetType,
            substr($origName, 0, 255),
            $objectKey,
            $detectedMime,
            $size,
            $sha256,
            $visibility,
        ]);
        $assetId = (int) $pdo->lastInsertId();

        // If replacing an existing asset, delete the old R2 object and mark old row deleted
        if ($replaceAssetId !== null && $replaceAssetId > 0) {
            try {
                self::deleteAsset($pdo, $replaceAssetId, $organizationId, $adminId !== null);
            } catch (\Throwable $_) {
                // Best-effort old asset cleanup
            }
        }

        self::writeAuditLog($pdo, $organizationId, $userId, $adminId, 'runtime.asset_uploaded', 'runtime_asset', $assetId, [
            'asset_type' => $assetType,
            'object_key' => $objectKey,
            'mime_type' => $detectedMime,
            'size_bytes' => $size,
        ]);

        return self::getAssetById($pdo, $assetId);
    }

    public static function listAssets(PDO $pdo, ?int $organizationId = null, ?string $assetType = null): array
    {
        $sql = 'SELECT * FROM runtime_assets WHERE status = "active"';
        $params = [];
        if ($organizationId === null) {
            $sql .= ' AND organization_id IS NULL';
        } else {
            $sql .= ' AND organization_id = ?';
            $params[] = $organizationId;
        }
        if ($assetType !== null && $assetType !== '') {
            $sql .= ' AND asset_type = ?';
            $params[] = $assetType;
        }
        $sql .= ' ORDER BY id DESC LIMIT 100';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([self::class, 'formatAssetRow'], $rows);
    }

    public static function getAssetById(PDO $pdo, int $assetId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM runtime_assets WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$assetId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? self::formatAssetRow($row) : null;
    }

    public static function deleteAsset(PDO $pdo, int $assetId, ?int $organizationId, bool $isSuperAdmin = false): bool
    {
        $stmt = $pdo->prepare('SELECT * FROM runtime_assets WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$assetId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('Asset not found.');
        }

        $rowOrgId = $row['organization_id'] !== null ? (int) $row['organization_id'] : null;
        if (!$isSuperAdmin && $rowOrgId !== $organizationId) {
            throw new RuntimeException('Access denied for this organization asset.', 403);
        }

        R2StorageService::deleteObject((string) $row['object_key']);

        $pdo->prepare('UPDATE runtime_assets SET status = "deleted", updated_at = NOW() WHERE id = ?')
            ->execute([$assetId]);

        // Clear any theme references to this deleted asset
        $pdo->prepare('UPDATE runtime_themes SET logo_asset_id = NULL WHERE logo_asset_id = ?')->execute([$assetId]);
        $pdo->prepare('UPDATE runtime_themes SET favicon_asset_id = NULL WHERE favicon_asset_id = ?')->execute([$assetId]);
        $pdo->prepare('UPDATE runtime_themes SET background_asset_id = NULL WHERE background_asset_id = ?')->execute([$assetId]);

        SystemSettingsService::invalidateCache();

        return true;
    }

    public static function getTheme(PDO $pdo, ?int $organizationId = null): array
    {
        $stmtGlobal = $pdo->query('SELECT * FROM runtime_themes WHERE organization_id IS NULL LIMIT 1');
        $global = $stmtGlobal ? $stmtGlobal->fetch(PDO::FETCH_ASSOC) : null;

        $base = $global ?: [
            'id' => 0,
            'organization_id' => null,
            'theme_name' => 'Monk IT X Global Theme',
            'primary_color' => '#5B3DF5',
            'secondary_color' => '#A78BFA',
            'accent_color' => '#EC4899',
            'background_color' => '#F8FAFC',
            'surface_color' => '#FFFFFF',
            'text_color' => '#0F172A',
            'font_family' => 'Inter, system-ui, -apple-system, sans-serif',
            'font_url' => null,
            'logo_asset_id' => null,
            'favicon_asset_id' => null,
            'background_asset_id' => null,
            'custom_css' => '',
            'sanitized_html_header' => '',
            'sanitized_html_footer' => '',
            'sanitized_html_banner' => '',
            'is_published' => 1,
            'version' => 1,
            'published_at' => null,
        ];

        $orgRow = null;
        if ($organizationId !== null && $organizationId > 0) {
            $stmtOrg = $pdo->prepare('SELECT * FROM runtime_themes WHERE organization_id = ? LIMIT 1');
            $stmtOrg->execute([$organizationId]);
            $orgRow = $stmtOrg->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $effective = $orgRow ?: $base;
        if ($orgRow && $global) {
            // Inherit unset assets from global theme
            foreach (['logo_asset_id', 'favicon_asset_id', 'background_asset_id'] as $assetCol) {
                if (empty($effective[$assetCol]) && !empty($global[$assetCol])) {
                    $effective[$assetCol] = $global[$assetCol];
                }
            }
            $effective['version'] = (int) ($global['version'] ?? 1) + (int) ($orgRow['version'] ?? 0);
        }

        return self::hydrateThemeUrls($pdo, $effective);
    }

    public static function saveTheme(
        PDO $pdo,
        ?int $organizationId,
        array $payload,
        ?int $adminId = null,
        ?int $userId = null
    ): array {
        $existingStmt = $organizationId === null
            ? $pdo->query('SELECT * FROM runtime_themes WHERE organization_id IS NULL LIMIT 1')
            : $pdo->prepare('SELECT * FROM runtime_themes WHERE organization_id = ? LIMIT 1');
        if ($organizationId !== null) {
            $existingStmt->execute([$organizationId]);
        }
        $existing = $existingStmt ? ($existingStmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];

        $themeName = trim((string) ($payload['theme_name'] ?? $existing['theme_name'] ?? ($organizationId ? 'Organization Theme' : 'Monk IT X Global Theme')));
        if ($themeName === '') {
            $themeName = 'Custom Theme';
        }

        $primary = self::validateHexColor((string) ($payload['primary_color'] ?? $existing['primary_color'] ?? '#5B3DF5'), 'primary_color');
        $secondary = self::validateHexColor((string) ($payload['secondary_color'] ?? $existing['secondary_color'] ?? '#A78BFA'), 'secondary_color');
        $accent = self::validateHexColor((string) ($payload['accent_color'] ?? $existing['accent_color'] ?? '#EC4899'), 'accent_color');
        $bg = self::validateHexColor((string) ($payload['background_color'] ?? $existing['background_color'] ?? '#F8FAFC'), 'background_color');
        $surface = self::validateHexColor((string) ($payload['surface_color'] ?? $existing['surface_color'] ?? '#FFFFFF'), 'surface_color');
        $text = self::validateHexColor((string) ($payload['text_color'] ?? $existing['text_color'] ?? '#0F172A'), 'text_color');

        $fontFamily = trim((string) ($payload['font_family'] ?? $existing['font_family'] ?? 'Inter, system-ui, -apple-system, sans-serif'));
        $fontFamily = preg_replace('/[;{}<>]/', '', $fontFamily) ?: 'Inter, system-ui, -apple-system, sans-serif';
        $fontUrl = self::sanitizeUrl((string) ($payload['font_url'] ?? $existing['font_url'] ?? ''));

        $logoId = self::validateAssetOwnership($pdo, $payload['logo_asset_id'] ?? ($existing['logo_asset_id'] ?? null), $organizationId);
        $faviconId = self::validateAssetOwnership($pdo, $payload['favicon_asset_id'] ?? ($existing['favicon_asset_id'] ?? null), $organizationId);
        $bgId = self::validateAssetOwnership($pdo, $payload['background_asset_id'] ?? ($existing['background_asset_id'] ?? null), $organizationId);

        $customCss = self::sanitizeCss((string) ($payload['custom_css'] ?? $existing['custom_css'] ?? ''));
        $htmlHeader = self::sanitizeHtml((string) ($payload['sanitized_html_header'] ?? $existing['sanitized_html_header'] ?? ''));
        $htmlFooter = self::sanitizeHtml((string) ($payload['sanitized_html_footer'] ?? $existing['sanitized_html_footer'] ?? ''));
        $htmlBanner = self::sanitizeHtml((string) ($payload['sanitized_html_banner'] ?? $existing['sanitized_html_banner'] ?? ''));
        $isPublished = isset($payload['is_published']) ? ((bool) $payload['is_published'] ? 1 : 0) : 1;

        if (!empty($existing['id'])) {
            $nextVersion = ((int) ($existing['version'] ?? 1)) + 1;
            $stmt = $pdo->prepare('
                UPDATE runtime_themes
                SET theme_name = ?, primary_color = ?, secondary_color = ?, accent_color = ?,
                    background_color = ?, surface_color = ?, text_color = ?, font_family = ?, font_url = ?,
                    logo_asset_id = ?, favicon_asset_id = ?, background_asset_id = ?,
                    custom_css = ?, sanitized_html_header = ?, sanitized_html_footer = ?, sanitized_html_banner = ?,
                    is_published = ?, version = ?, updated_by_admin_id = ?, updated_by_user_id = ?,
                    published_at = CASE WHEN ? = 1 THEN NOW() ELSE published_at END
                WHERE id = ?
            ');
            $stmt->execute([
                $themeName, $primary, $secondary, $accent, $bg, $surface, $text, $fontFamily, $fontUrl ?: null,
                $logoId, $faviconId, $bgId, $customCss, $htmlHeader, $htmlFooter, $htmlBanner,
                $isPublished, $nextVersion, $adminId, $userId, $isPublished, (int) $existing['id'],
            ]);
        } else {
            $stmt = $pdo->prepare('
                INSERT INTO runtime_themes (
                    organization_id, theme_name, primary_color, secondary_color, accent_color,
                    background_color, surface_color, text_color, font_family, font_url,
                    logo_asset_id, favicon_asset_id, background_asset_id,
                    custom_css, sanitized_html_header, sanitized_html_footer, sanitized_html_banner,
                    is_published, version, updated_by_admin_id, updated_by_user_id, published_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, NOW())
            ');
            $stmt->execute([
                $organizationId, $themeName, $primary, $secondary, $accent, $bg, $surface, $text, $fontFamily, $fontUrl ?: null,
                $logoId, $faviconId, $bgId, $customCss, $htmlHeader, $htmlFooter, $htmlBanner,
                $isPublished, $adminId, $userId,
            ]);
        }

        $saved = self::getTheme($pdo, $organizationId);

        // Keep global system_settings branding keys in sync for backward compatibility
        if ($organizationId === null && $adminId !== null) {
            $appUrl = rtrim((string) (\App\Config\Config::get('APP_URL') ?: 'http://localhost:8080'), '/');
            $syncLogo = !empty($saved['logo_url'])
                ? (str_starts_with((string) $saved['logo_url'], 'http') ? $saved['logo_url'] : $appUrl . $saved['logo_url'])
                : '';
            $syncFav = !empty($saved['favicon_url'])
                ? (str_starts_with((string) $saved['favicon_url'], 'http') ? $saved['favicon_url'] : $appUrl . $saved['favicon_url'])
                : '';
            SystemSettingsService::setMany([
                'brand_primary_color' => $primary,
                'brand_secondary_color' => $secondary,
                'brand_accent_color' => $accent,
                'company_logo' => $syncLogo,
                'platform_favicon' => $syncFav,
            ], $adminId, ['group' => 'branding']);
        }

        SystemSettingsService::invalidateCache();
        self::writeAuditLog($pdo, $organizationId, $userId, $adminId, 'runtime.theme_published', 'runtime_theme', (int) ($saved['id'] ?? 0), [
            'theme_name' => $themeName,
            'version' => $saved['version'] ?? 1,
            'is_published' => $isPublished,
        ]);

        return $saved;
    }

    public static function getRuntimeBundle(PDO $pdo, ?int $organizationId = null): array
    {
        $theme = self::getTheme($pdo, $organizationId);
        $version = (int) ($theme['version'] ?? 1);
        $bundle = [
            'version' => $version,
            'organization_id' => $organizationId,
            'theme_name' => $theme['theme_name'],
            'is_published' => (bool) ($theme['is_published'] ?? true),
            'published_at' => $theme['published_at'] ?? null,
            'css_variables' => [
                '--brand-primary' => $theme['primary_color'],
                '--brand-secondary' => $theme['secondary_color'],
                '--brand-accent' => $theme['accent_color'],
                '--brand-bg' => $theme['background_color'],
                '--brand-surface' => $theme['surface_color'],
                '--brand-text' => $theme['text_color'],
                '--brand-font' => $theme['font_family'],
            ],
            'font_url' => $theme['font_url'] ?? null,
            'custom_css' => (string) ($theme['custom_css'] ?? ''),
            'html' => [
                'header' => (string) ($theme['sanitized_html_header'] ?? ''),
                'footer' => (string) ($theme['sanitized_html_footer'] ?? ''),
                'banner' => (string) ($theme['sanitized_html_banner'] ?? ''),
            ],
            'assets' => [
                'logo_url' => $theme['logo_url'] ?? null,
                'favicon_url' => $theme['favicon_url'] ?? null,
                'background_url' => $theme['background_url'] ?? null,
            ],
        ];
        $bundle['etag'] = '"' . sha1(json_encode($bundle)) . '"';
        return $bundle;
    }

    public static function sanitizeCss(string $css): string
    {
        $css = str_ireplace(['</style', '<script', '</script', '<?php', '<?='], '', $css);
        $css = preg_replace('/expression\s*\(/i', '/* blocked */(', $css) ?? $css;
        $css = preg_replace('/(javascript|vbscript)\s*:/i', 'blocked:', $css) ?? $css;
        $css = preg_replace('/behavior\s*:/i', '/* blocked */:', $css) ?? $css;
        $css = preg_replace('/-moz-binding\s*:/i', '/* blocked */:', $css) ?? $css;
        return trim($css);
    }

    public static function sanitizeHtml(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><body>' . mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8') . '</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }

        self::sanitizeDomNode($body);

        $out = '';
        foreach ($body->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return trim($out);
    }

    private static function sanitizeDomNode(DOMNode $node): void
    {
        $toRemove = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (!in_array($tag, self::ALLOWED_HTML_TAGS, true)) {
                    $toRemove[] = $child;
                    continue;
                }
                $attrsToRemove = [];
                foreach ($child->attributes as $attr) {
                    $name = strtolower($attr->nodeName);
                    if (!in_array($name, self::ALLOWED_HTML_ATTRS, true) || str_starts_with($name, 'on')) {
                        $attrsToRemove[] = $attr->nodeName;
                        continue;
                    }
                    if ($name === 'href' || $name === 'src') {
                        $safeUrl = self::sanitizeUrl($attr->nodeValue);
                        if ($safeUrl === '') {
                            $attrsToRemove[] = $attr->nodeName;
                        } else {
                            $attr->nodeValue = $safeUrl;
                        }
                    }
                }
                foreach ($attrsToRemove as $attrName) {
                    $child->removeAttribute($attrName);
                }
                self::sanitizeDomNode($child);
            }
        }
        foreach ($toRemove as $rem) {
            $node->removeChild($rem);
        }
    }

    public static function sanitizeSvg(string $svg): string
    {
        $svg = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $svg) ?? $svg;
        $svg = preg_replace('/<foreignObject\b[^>]*>.*?<\/foreignObject>/is', '', $svg) ?? $svg;
        $svg = preg_replace('/<(iframe|object|embed)\b[^>]*>.*?<\/\1>/is', '', $svg) ?? $svg;
        $svg = preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $svg) ?? $svg;
        $svg = preg_replace('/(javascript|vbscript|data\s*:\s*text\/html)\s*:/i', 'blocked:', $svg) ?? $svg;
        return $svg;
    }

    private static function sanitizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? '' : $url;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            return $url;
        }
        return '';
    }

    private static function validateHexColor(string $color, string $field): string
    {
        $color = trim($color);
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            throw new InvalidArgumentException("Invalid hex color for {$field}: {$color}");
        }
        return strtoupper($color);
    }

    private static function validateAssetOwnership(PDO $pdo, $assetId, ?int $organizationId): ?int
    {
        if ($assetId === null || $assetId === '' || (int) $assetId <= 0) {
            return null;
        }
        $id = (int) $assetId;
        $stmt = $pdo->prepare('SELECT id, organization_id FROM runtime_assets WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException("Referenced asset #{$id} does not exist.");
        }
        $rowOrg = $row['organization_id'] !== null ? (int) $row['organization_id'] : null;
        if ($rowOrg !== null && $rowOrg !== $organizationId) {
            throw new RuntimeException('Cross-tenant asset reference denied.', 403);
        }
        return $id;
    }

    private static function formatAssetRow(array $row): array
    {
        $id = (int) $row['id'];
        $proxyUrl = '/api/runtime/asset.php?id=' . $id . '&v=' . strtotime((string) ($row['updated_at'] ?? 'now'));
        $publicUrl = R2StorageService::getPublicUrl((string) $row['object_key']);
        return [
            'id' => $id,
            'organization_id' => $row['organization_id'] !== null ? (int) $row['organization_id'] : null,
            'asset_type' => $row['asset_type'],
            'original_filename' => $row['original_filename'],
            'object_key' => $row['object_key'],
            'mime_type' => $row['mime_type'],
            'size_bytes' => (int) $row['size_bytes'],
            'sha256_hash' => $row['sha256_hash'],
            'storage_provider' => $row['storage_provider'],
            'visibility' => $row['visibility'],
            'url' => $proxyUrl,
            'public_url' => $publicUrl,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    private static function hydrateThemeUrls(PDO $pdo, array $theme): array
    {
        $v = (int) ($theme['version'] ?? 1);
        $resolve = static function (?int $assetId) use ($pdo, $v): ?string {
            if (!$assetId) {
                return null;
            }
            $asset = self::getAssetById($pdo, $assetId);
            if (!$asset) {
                return null;
            }
            return '/api/runtime/asset.php?id=' . $assetId . '&v=' . $v;
        };

        $theme['id'] = (int) ($theme['id'] ?? 0);
        $theme['organization_id'] = isset($theme['organization_id']) && $theme['organization_id'] !== null ? (int) $theme['organization_id'] : null;
        $theme['logo_asset_id'] = !empty($theme['logo_asset_id']) ? (int) $theme['logo_asset_id'] : null;
        $theme['favicon_asset_id'] = !empty($theme['favicon_asset_id']) ? (int) $theme['favicon_asset_id'] : null;
        $theme['background_asset_id'] = !empty($theme['background_asset_id']) ? (int) $theme['background_asset_id'] : null;
        $theme['logo_url'] = $resolve($theme['logo_asset_id']);
        $theme['favicon_url'] = $resolve($theme['favicon_asset_id']);
        $theme['background_url'] = $resolve($theme['background_asset_id']);
        $theme['is_published'] = (bool) ($theme['is_published'] ?? true);
        $theme['version'] = $v;

        return $theme;
    }

    private static function writeAuditLog(
        PDO $pdo,
        ?int $organizationId,
        ?int $userId,
        ?int $adminId,
        string $action,
        string $resourceType,
        int $resourceId,
        array $metadata
    ): void {
        try {
            if ($adminId !== null) {
                $metadata['admin_id'] = $adminId;
            }
            $stmt = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ');
            $stmt->execute([
                $organizationId,
                $userId,
                $action,
                $resourceType,
                $resourceId,
                json_encode($metadata),
                $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (\Throwable $_) {
            // Non-blocking audit log
        }
    }
}
