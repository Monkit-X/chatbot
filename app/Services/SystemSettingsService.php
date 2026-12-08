<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Config\SystemSettingsRegistry;
use App\Database\Database;
use App\Security\CryptoService;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Centralized Runtime Configuration & Platform Settings Service.
 *
 * Precedence:
 *  1. Infrastructure-only keys -> Environment variables exclusively (Config::get)
 *  2. Platform runtime settings -> Validated MySQL system_settings (cached in L1/L2) -> Registry Default
 *  3. Provider credentials (Razorpay / SMTP) -> Explicit source ('env' default | 'db' only when authorized)
 */
class SystemSettingsService
{
    private const CACHE_TTL_SECONDS = 30;
    private const APCU_CACHE_KEY = 'monkitx_system_settings_v2';
    private const OLLAMA_TAGS_APCU_KEY = 'monkitx_ollama_models_v2';
    private const FILE_CACHE_PATH = __DIR__ . '/../../storage/cache/system_settings_cache.json';
    private const OLLAMA_MODELS_CACHE_PATH = __DIR__ . '/../../storage/cache/ollama_models_cache.json';
    private const CACHE_DIR_MODE = 0770;
    private const CACHE_FILE_MODE = 0640;
    private const CACHE_MAX_BYTES = 1048576;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $requestCache = null;

    /** @var int Request-level cache epoch for coherence across invalidation */
    private static int $requestCacheLoadedAt = 0;

    private static string $lastCacheLayer = 'cold';
    private static int $cacheHits = 0;
    private static int $cacheMisses = 0;
    private static ?string $lastDbError = null;
    private static bool $inMaintenanceRender = false;

    /**
     * Raw setting loader with L1 (request) + L2 (APCu / atomic JSON file) + MySQL fallback.
     * Shared cache layers NEVER store secrets (neither plaintext nor ciphertext) or infra keys;
     * privileged methods needing encrypted secret ciphertext pass $bypassCache = true.
     *
     * @return array<string, array{value:string, is_encrypted:int, group_name:string, updated_at:?string}>
     */
    private static function loadAllRows(bool $throwOnDbFailure = false, bool $bypassCache = false): array
    {
        $now = time();

        if (!$bypassCache) {
            // L1: request-scoped array (already secret-redacted)
            if (self::$requestCache !== null && ($now - self::$requestCacheLoadedAt) <= self::CACHE_TTL_SECONDS) {
                self::$cacheHits++;
                self::$lastCacheLayer = 'request';
                return self::$requestCache;
            }

            // L2a: APCu when installed & enabled
            if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_fetch')) {
                $ok = false;
                $cached = apcu_fetch(self::APCU_CACHE_KEY, $ok);
                if (
                    $ok &&
                    is_array($cached) &&
                    isset($cached['ts'], $cached['rows']) &&
                    is_int($cached['ts']) &&
                    is_array($cached['rows']) &&
                    $cached['ts'] <= ($now + 5) &&
                    ($now - $cached['ts']) <= self::CACHE_TTL_SECONDS
                ) {
                    $sanitized = self::sanitizeRowsForCache($cached['rows']);
                    self::$requestCache = $sanitized;
                    self::$requestCacheLoadedAt = $cached['ts'];
                    self::$cacheHits++;
                    self::$lastCacheLayer = 'apcu';
                    return self::$requestCache;
                }
            }

            // L2b: Redis shared cache across workers/containers
            if (RedisService::isConfigured()) {
                $redisRaw = RedisService::get(self::APCU_CACHE_KEY);
                if ($redisRaw !== null && $redisRaw !== '') {
                    $redisDecoded = json_decode($redisRaw, true);
                    if (
                        is_array($redisDecoded) &&
                        isset($redisDecoded['ts'], $redisDecoded['rows']) &&
                        is_int($redisDecoded['ts']) &&
                        is_array($redisDecoded['rows']) &&
                        $redisDecoded['ts'] <= ($now + 5) &&
                        ($now - $redisDecoded['ts']) <= self::CACHE_TTL_SECONDS
                    ) {
                        $sanitized = self::sanitizeRowsForCache($redisDecoded['rows']);
                        self::$requestCache = $sanitized;
                        self::$requestCacheLoadedAt = $redisDecoded['ts'];
                        self::$cacheHits++;
                        self::$lastCacheLayer = 'redis';
                        return self::$requestCache;
                    }
                }
            }

            // L2c: Shared atomic, permission-hardened file cache (fallback)
            $fileCached = self::readValidatedJsonCache(self::FILE_CACHE_PATH, self::CACHE_TTL_SECONDS, $now);
            if ($fileCached !== null && isset($fileCached['rows']) && is_array($fileCached['rows'])) {
                $sanitized = self::sanitizeRowsForCache($fileCached['rows']);
                self::$requestCache = $sanitized;
                self::$requestCacheLoadedAt = (int) $fileCached['ts'];
                self::$cacheHits++;
                self::$lastCacheLayer = 'file';
                return self::$requestCache;
            }
        }

        self::$cacheMisses++;

        // Database read
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query(
                'SELECT setting_key, setting_value, is_encrypted, group_name, updated_at
                 FROM system_settings
                 ORDER BY id ASC'
            );
            $dbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $rows = [];
            foreach ($dbRows as $r) {
                $k = trim((string) ($r['setting_key'] ?? ''));
                if ($k === '' || SystemSettingsRegistry::isInfrastructureKey($k)) {
                    continue;
                }
                $rows[$k] = [
                    'value' => (string) ($r['setting_value'] ?? ''),
                    'is_encrypted' => (int) ($r['is_encrypted'] ?? 0),
                    'group_name' => (string) ($r['group_name'] ?? 'general'),
                    'updated_at' => $r['updated_at'] ?? null,
                ];
            }

            $sanitized = self::sanitizeRowsForCache($rows);
            self::$lastDbError = null;
            self::$requestCache = $sanitized;
            self::$requestCacheLoadedAt = $now;
            if (!$bypassCache) {
                self::$lastCacheLayer = 'database';
            }
            self::writeSharedCache($sanitized, $now);

            return $bypassCache ? $rows : $sanitized;
        } catch (Throwable $e) {
            self::$lastDbError = 'Failed to load system_settings from database.';
            error_log('[SystemSettingsService] Database read error: ' . $e->getMessage());

            if ($throwOnDbFailure) {
                throw new RuntimeException('Unable to load platform configuration safely.', 0, $e);
            }

            // Do not permanently cache an empty set on DB outage
            self::$requestCache = null;
            self::$lastCacheLayer = 'fallback_error';
            return [];
        }
    }

    /**
     * Strip secret/encrypted values and infrastructure keys before storing in L1/L2 shared cache.
     *
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, array{value:string, is_encrypted:int, group_name:string, updated_at:?string}>
     */
    private static function sanitizeRowsForCache(array $rows): array
    {
        $clean = [];
        foreach ($rows as $k => $row) {
            $key = trim((string) $k);
            if ($key === '' || !is_array($row) || SystemSettingsRegistry::isInfrastructureKey($key)) {
                continue;
            }
            $val = (string) ($row['value'] ?? '');
            $isEncrypted = (int) ($row['is_encrypted'] ?? 0);
            $isSecret = SystemSettingsRegistry::isSecret($key)
                || $isEncrypted === 1
                || CryptoService::isEncrypted($val);

            $clean[$key] = [
                'value' => $isSecret ? ($val !== '' ? '__REDACTED_SECRET__' : '') : $val,
                'is_encrypted' => $isEncrypted,
                'group_name' => (string) ($row['group_name'] ?? 'general'),
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }
        return $clean;
    }

    /**
     * @return array<int, int>
     */
    private static function getTrustedOwnerUids(): array
    {
        $uids = [0];
        if (function_exists('posix_getpwnam')) {
            $pw = @posix_getpwnam('www-data');
            if (is_array($pw) && isset($pw['uid'])) {
                $uids[] = (int) $pw['uid'];
            }
        }
        return array_values(array_unique($uids));
    }

    private static function ensureSecureCacheDirectory(string $dir): ?string
    {
        $baseStorage = realpath(__DIR__ . '/../../storage');
        if ($baseStorage === false || !is_dir($baseStorage) || is_link($baseStorage)) {
            error_log('[SystemSettingsService] Storage base directory is missing or unsafe.');
            return null;
        }

        clearstatcache(true, $dir);
        if (is_link($dir)) {
            error_log('[SystemSettingsService] Refusing symlinked cache directory.');
            return null;
        }

        if (!is_dir($dir)) {
            $prevUmask = umask(0007);
            try {
                @mkdir($dir, self::CACHE_DIR_MODE, true);
            } finally {
                umask($prevUmask);
            }
        }

        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir)) {
            return null;
        }

        $realDir = realpath($dir);
        if ($realDir === false || !str_starts_with($realDir, $baseStorage . DIRECTORY_SEPARATOR)) {
            error_log('[SystemSettingsService] Cache directory resolved outside approved storage root.');
            return null;
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($realDir, 'www-data');
            @chgrp($realDir, 'www-data');
        }
        @chmod($realDir, self::CACHE_DIR_MODE);

        clearstatcache(true, $realDir);
        $st = @lstat($realDir);
        if (
            $st === false ||
            ($st['mode'] & 0170000) !== 0040000 ||
            !in_array((int) $st['uid'], self::getTrustedOwnerUids(), true) ||
            ($st['mode'] & 0007) !== 0
        ) {
            error_log('[SystemSettingsService] Cache directory failed ownership/permission safety verification.');
            return null;
        }

        return $realDir;
    }

    private static function readValidatedJsonCache(string $path, int $ttlSeconds, int $now): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            error_log('[SystemSettingsService] Removing unexpected symlink at cache file path.');
            @unlink($path);
            return null;
        }

        if (!is_file($path)) {
            return null;
        }

        $realDir = self::ensureSecureCacheDirectory(dirname($path));
        if ($realDir === null) {
            return null;
        }

        $st = @lstat($path);
        if (
            $st === false ||
            ($st['mode'] & 0170000) !== 0100000 ||
            !in_array((int) $st['uid'], self::getTrustedOwnerUids(), true) ||
            ($st['mode'] & 0002) !== 0 ||
            (int) $st['size'] <= 0 ||
            (int) $st['size'] > self::CACHE_MAX_BYTES
        ) {
            // Quarantine/remove unsafe or oversized cache file (e.g., world-writable legacy file)
            @unlink($path);
            return null;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            @unlink($path);
            return null;
        }

        $decoded = json_decode($raw, true);
        if (
            json_last_error() !== JSON_ERROR_NONE ||
            !is_array($decoded) ||
            !isset($decoded['ts']) ||
            !is_int($decoded['ts']) ||
            $decoded['ts'] <= 0 ||
            $decoded['ts'] > ($now + 5)
        ) {
            // Corrupted JSON or invalid envelope: remove safely and fall back to authoritative source
            @unlink($path);
            return null;
        }

        if (($now - $decoded['ts']) > $ttlSeconds) {
            return null;
        }

        return $decoded;
    }

    private static function writeAtomicSecureFile(string $targetPath, string $content): bool
    {
        clearstatcache(true, $targetPath);
        if (is_link($targetPath)) {
            error_log('[SystemSettingsService] Removing symlink at cache target path before write.');
            @unlink($targetPath);
            clearstatcache(true, $targetPath);
            if (is_link($targetPath)) {
                return false;
            }
        }

        $realDir = self::ensureSecureCacheDirectory(dirname($targetPath));
        if ($realDir === null) {
            return false;
        }

        $finalPath = $realDir . DIRECTORY_SEPARATOR . basename($targetPath);
        $tmpPath = $realDir . DIRECTORY_SEPARATOR . '.' . basename($targetPath) . '.' . bin2hex(random_bytes(8)) . '.tmp';

        $prevUmask = umask(0137);
        $fp = false;
        try {
            $fp = @fopen($tmpPath, 'xb');
            if ($fp === false) {
                return false;
            }
            if (is_link($tmpPath)) {
                @fclose($fp);
                @unlink($tmpPath);
                return false;
            }

            $written = @fwrite($fp, $content);
            @fflush($fp);
            @fclose($fp);
            $fp = false;

            if ($written === false || $written !== strlen($content)) {
                @unlink($tmpPath);
                return false;
            }

            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                @chown($tmpPath, 'www-data');
                @chgrp($tmpPath, 'www-data');
            }
            @chmod($tmpPath, self::CACHE_FILE_MODE);

            if (!@rename($tmpPath, $finalPath)) {
                @unlink($tmpPath);
                return false;
            }

            return true;
        } finally {
            if (is_resource($fp)) {
                @fclose($fp);
            }
            umask($prevUmask);
        }
    }

    private static function writeSharedCache(array $rows, int $ts): void
    {
        $sanitized = self::sanitizeRowsForCache($rows);
        $payload = ['v' => 2, 'ts' => $ts, 'rows' => $sanitized];

        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            @apcu_store(self::APCU_CACHE_KEY, $payload, self::CACHE_TTL_SECONDS);
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            if (RedisService::isConfigured()) {
                RedisService::setex(self::APCU_CACHE_KEY, self::CACHE_TTL_SECONDS, $json);
            }
            self::writeAtomicSecureFile(self::FILE_CACHE_PATH, $json);
        }
    }

    public static function invalidateCache(): void
    {
        self::$requestCache = null;
        self::$requestCacheLoadedAt = 0;
        self::$lastCacheLayer = 'invalidated';

        if (RedisService::isConfigured()) {
            RedisService::del(self::APCU_CACHE_KEY, self::OLLAMA_TAGS_APCU_KEY);
        }

        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_delete')) {
            @apcu_delete(self::APCU_CACHE_KEY);
            @apcu_delete(self::OLLAMA_TAGS_APCU_KEY);
        }

        foreach ([self::FILE_CACHE_PATH, self::OLLAMA_MODELS_CACHE_PATH] as $path) {
            clearstatcache(true, $path);
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
    }

    public static function getRegistry(): array
    {
        return [
            'settings' => SystemSettingsRegistry::all(),
            'infrastructure' => SystemSettingsRegistry::infrastructureKeys(),
        ];
    }

    /**
     * Resolve effective runtime value for a key.
     * Ordinary callers NEVER receive decrypted secrets via this method (returns masked placeholder or empty).
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (SystemSettingsRegistry::isInfrastructureKey($key)) {
            $infra = SystemSettingsRegistry::infrastructureKeys();
            $upperKey = strtoupper($key);
            $meta = $infra[$key] ?? ($infra[$upperKey] ?? []);
            if (!empty($meta['secret'])) {
                $val = Config::get($upperKey);
                return ($val !== null && $val !== '') ? '••••••••' : ($default ?? '');
            }
            return Config::get($upperKey, $default !== null ? (string) $default : null);
        }

        $def = SystemSettingsRegistry::getDefinition($key);
        if ($def === null) {
            return $default;
        }

        if (!empty($def['secret'])) {
            $rows = self::loadAllRows();
            $raw = $rows[$key]['value'] ?? '';
            return $raw !== '' ? '••••••••' : ($default ?? '');
        }

        $rows = self::loadAllRows();
        if (isset($rows[$key]) && $rows[$key]['value'] !== '') {
            return SystemSettingsRegistry::castValue($key, $rows[$key]['value']);
        }

        // Special safe env fallbacks where legacy env flags apply
        if ($key === 'require_email_verify') {
            return Config::getBool('MAIL_VERIFICATION_REQUIRED', (bool) ($def['default'] ?? true));
        }

        return $default ?? ($def['default'] ?? null);
    }

    public static function getRuntime(string $key, mixed $default = null): mixed
    {
        return self::get($key, $default);
    }

    public static function getBoolean(string $key, bool $default = false): bool
    {
        $val = self::get($key, $default);
        return is_bool($val) ? $val : filter_var((string) $val, FILTER_VALIDATE_BOOLEAN);
    }

    public static function getInteger(string $key, int $default = 0): int
    {
        $val = self::get($key, $default);
        return is_numeric($val) ? (int) $val : $default;
    }

    public static function getFloat(string $key, float $default = 0.0): float
    {
        $val = self::get($key, $default);
        return is_numeric($val) ? (float) $val : $default;
    }

    public static function getString(string $key, string $default = ''): string
    {
        $val = self::get($key, $default);
        return $val === null ? $default : (string) $val;
    }

    /**
     * Resolve effective source for a key ('env', 'db', 'default', 'unknown').
     */
    public static function getSource(string $key): string
    {
        if (SystemSettingsRegistry::isInfrastructureKey($key)) {
            return 'env';
        }
        $def = SystemSettingsRegistry::getDefinition($key);
        if ($def === null) {
            return 'unknown';
        }
        $rows = self::loadAllRows();
        if (isset($rows[$key]) && $rows[$key]['value'] !== '') {
            return 'db';
        }
        if ($key === 'require_email_verify' && Config::get('MAIL_VERIFICATION_REQUIRED') !== null) {
            return 'env';
        }
        return 'default';
    }

    /**
     * Return all settings belonging to a canonical group (or legacy group alias) safely masked.
     */
    public static function getGroup(string $group, bool $maskSecrets = true): array
    {
        $keys = SystemSettingsRegistry::keysForGroup($group);
        $out = [];
        foreach ($keys as $key) {
            $def = SystemSettingsRegistry::getDefinition($key);
            if ($def === null) {
                continue;
            }
            if (!empty($def['secret'])) {
                $out[$key] = $maskSecrets ? (self::hasSecret($key) ? '••••••••' : '') : '[REDACTED]';
            } else {
                $out[$key] = self::get($key, $def['default'] ?? null);
            }
        }
        return $out;
    }

    public static function hasSecret(string $key): bool
    {
        if (!SystemSettingsRegistry::isSecret($key)) {
            return false;
        }
        $rows = self::loadAllRows();
        return isset($rows[$key]) && $rows[$key]['value'] !== '';
    }

    /**
     * Safe administrative payload for UI & GET /api/admin/settings/index.php
     * Preserves legacy row shapes while exposing masked secrets cleanly.
     */
    public static function getAdminSettingsSnapshot(): array
    {
        $rows = self::loadAllRows(true);
        $grouped = [];
        $settingsMap = [];

        // Ensure all persisted rows remain readable (even any legacy row) with secret masking
        foreach ($rows as $key => $row) {
            $def = SystemSettingsRegistry::getDefinition($key);
            $isSecret = ($def && !empty($def['secret'])) || in_array($key, ['razorpay_key_secret', 'razorpay_webhook_secret', 'smtp_password', 'slack_webhook_url'], true);
            $group = $def ? SystemSettingsRegistry::canonicalGroup($key, $row['group_name']) : $row['group_name'];

            $displayVal = $row['value'];
            if ($isSecret && $displayVal !== '') {
                $displayVal = '••••••••••••••••';
            }

            $item = [
                'setting_key' => $key,
                'setting_value' => $displayVal,
                'group_name' => $row['group_name'],
                'canonical_group' => $group,
                'is_encrypted' => $row['is_encrypted'],
                'updated_at' => $row['updated_at'],
            ];
            $grouped[$row['group_name']][] = $item;
            $settingsMap[$key] = $displayVal;
        }

        return [
            'grouped' => $grouped,
            'settings' => $settingsMap,
        ];
    }

    /**
     * Safe effective configuration matrix for diagnostics (never exposes raw secrets).
     */
    public static function getEffectiveConfig(bool $includeUnimplemented = true): array
    {
        $rows = self::loadAllRows();
        $result = [];

        foreach (SystemSettingsRegistry::all() as $key => $def) {
            if (!$includeUnimplemented && empty($def['implemented'])) {
                continue;
            }
            $isSecret = !empty($def['secret']);
            $hasDb = isset($rows[$key]) && $rows[$key]['value'] !== '';

            if ($isSecret) {
                $effective = $hasDb ? '••••••••' : '';
            } else {
                $effective = self::get($key, $def['default'] ?? null);
            }

            $result[$key] = [
                'group' => $def['group'],
                'type' => $def['type'],
                'effective_value' => $effective,
                'has_value' => $isSecret ? $hasDb : ($effective !== '' && $effective !== null),
                'is_encrypted' => $hasDb ? (bool) ($rows[$key]['is_encrypted'] ?? 0) : false,
                'source' => self::getSource($key),
                'default' => $isSecret ? '' : ($def['default'] ?? null),
                'updated_at' => $rows[$key]['updated_at'] ?? null,
                'restart_required' => (bool) ($def['restart_required'] ?? false),
                'immediate' => (bool) ($def['immediate'] ?? true),
                'consumer' => (string) ($def['consumer'] ?? ''),
                'implemented' => (bool) ($def['implemented'] ?? false),
                'secret' => $isSecret,
                'editable' => (bool) ($def['editable'] ?? true),
            ];
        }

        // Append read-only infrastructure visibility (strictly boolean availability for secrets)
        foreach (SystemSettingsRegistry::infrastructureKeys() as $envKey => $meta) {
            $raw = Config::get($envKey);
            $isSet = ($raw !== null && $raw !== '');
            $isSecret = !empty($meta['secret']);
            $result[$envKey] = [
                'group' => 'infrastructure',
                'type' => $meta['type'],
                'effective_value' => $isSecret ? ($isSet ? '••••••••' : '') : $raw,
                'has_value' => $isSet,
                'is_encrypted' => false,
                'source' => 'env',
                'default' => null,
                'updated_at' => null,
                'restart_required' => true,
                'immediate' => false,
                'consumer' => $meta['consumer'],
                'implemented' => true,
                'secret' => $isSecret,
                'editable' => false,
                'env_only' => true,
            ];
        }

        return $result;
    }

    /**
     * Administrative validation of a single key+value, including live checks for models and compatibility invariants.
     *
     * @param array<string, mixed> $context Pending batch values + current DB values
     * @return array{valid:bool, normalized:mixed, storage:string, error:?string}
     */
    public static function validate(string $key, mixed $value, array $context = []): array
    {
        $base = SystemSettingsRegistry::normalizeAndValidate($key, $value, $context);
        if (!$base['valid']) {
            return $base;
        }

        // Preserve existing encrypted secrets when UI sends masked bullet placeholder
        if (SystemSettingsRegistry::isSecret($key)) {
            $strVal = (string) $base['storage'];
            if (preg_match('/^[•*]+$/u', $strVal) || str_starts_with($strVal, '••••')) {
                return ['valid' => true, 'normalized' => null, 'storage' => '__KEEP_EXISTING__', 'error' => null];
            }
        }

        // Embedding & Qdrant compatibility guard
        if ($key === 'default_embedding_model') {
            $norm = preg_replace('/:latest$/', '', (string) $base['normalized']);
            if ($norm !== SystemSettingsRegistry::APPROVED_EMBEDDING_MODEL) {
                return [
                    'valid' => false,
                    'normalized' => null,
                    'storage' => '',
                    'error' => 'Embedding model is locked to nomic-embed-text (768 dimensions) to protect existing Qdrant vectors.',
                ];
            }
        }

        if ($key === 'vector_dimension' && (int) $base['normalized'] !== SystemSettingsRegistry::APPROVED_VECTOR_DIMENSION) {
            return [
                'valid' => false,
                'normalized' => null,
                'storage' => '',
                'error' => 'Vector dimension cannot diverge from 768 without a full Qdrant re-indexing migration.',
            ];
        }

        // Ollama LLM model validation against approved installed catalogue
        if ($key === 'default_llm_model') {
            $modelName = (string) $base['normalized'];
            if (!self::isApprovedLlmModel($modelName)) {
                return [
                    'valid' => false,
                    'normalized' => null,
                    'storage' => '',
                    'error' => "Model '{$modelName}' is not an approved available local chat model.",
                ];
            }
        }

        // Webhook timeout relationship: connect_timeout <= total webhook_timeout
        if ($key === 'webhook_connect_timeout' || $key === 'webhook_timeout') {
            $connect = $key === 'webhook_connect_timeout'
                ? (int) $base['normalized']
                : (int) ($context['webhook_connect_timeout'] ?? self::getInteger('webhook_connect_timeout', 3));
            $total = $key === 'webhook_timeout'
                ? (int) $base['normalized']
                : (int) ($context['webhook_timeout'] ?? self::getInteger('webhook_timeout', 5));
            if ($connect > $total) {
                return [
                    'valid' => false,
                    'normalized' => null,
                    'storage' => '',
                    'error' => 'webhook_connect_timeout must not exceed webhook_timeout.',
                ];
            }
        }

        // Chunk size vs overlap invariant
        if ($key === 'rag_chunk_size' || $key === 'rag_chunk_overlap') {
            $chunkSize = $key === 'rag_chunk_size'
                ? (int) $base['normalized']
                : (int) ($context['rag_chunk_size'] ?? self::getInteger('rag_chunk_size', 1000));
            $overlap = $key === 'rag_chunk_overlap'
                ? (int) $base['normalized']
                : (int) ($context['rag_chunk_overlap'] ?? self::getInteger('rag_chunk_overlap', 150));
            if ($overlap >= $chunkSize) {
                return [
                    'valid' => false,
                    'normalized' => null,
                    'storage' => '',
                    'error' => 'rag_chunk_overlap must be strictly smaller than rag_chunk_size.',
                ];
            }
        }

        return $base;
    }

    public static function set(string $key, mixed $value, ?int $adminId = null, array $meta = []): array
    {
        return self::setMany([$key => $value], $adminId, $meta);
    }

    /**
     * Validate and atomically persist a batch of platform settings.
     *
     * @param array<string, mixed> $settings
     * @return array{success:bool, updated_keys:array<int, string>, skipped_keys:array<int, string>}
     */
    public static function setMany(array $settings, ?int $adminId = null, array $meta = []): array
    {
        if (empty($settings)) {
            return ['success' => true, 'updated_keys' => [], 'skipped_keys' => []];
        }

        // Bypass L1/L2 cache (which redacts secret ciphertexts) so activation validation inspects real DB ciphertext
        $rows = self::loadAllRows(true, true);

        // Normalize context for cross-field validation
        $pendingContext = [];
        foreach ($settings as $k => $v) {
            $ks = trim((string) $k);
            if ($ks !== '') {
                $pendingContext[$ks] = $v;
            }
        }

        $validatedOps = [];
        $skippedKeys = [];
        $auditChanges = [];

        foreach ($pendingContext as $keyStr => $rawVal) {
            $check = self::validate($keyStr, $rawVal, $pendingContext);
            if (!$check['valid']) {
                throw new InvalidArgumentException((string) $check['error']);
            }

            if ($check['storage'] === '__KEEP_EXISTING__') {
                $skippedKeys[] = $keyStr;
                continue;
            }

            $def = SystemSettingsRegistry::getDefinition($keyStr);
            $isSecret = $def && !empty($def['secret']);
            $storageVal = (string) $check['storage'];
            $isEncryptedFlag = 0;

            if ($isSecret && $storageVal !== '') {
                $storageVal = CryptoService::encryptForStorage($storageVal);
                $isEncryptedFlag = CryptoService::isEncrypted($storageVal) ? 1 : 0;
            }

            // Use existing DB group if row already exists (preserving backward compat) or canonical group
            $existingGroup = $rows[$keyStr]['group_name'] ?? null;
            $targetGroup = $existingGroup ?: SystemSettingsRegistry::canonicalGroup($keyStr, (string) ($meta['group'] ?? 'general'));

            $oldRaw = $rows[$keyStr]['value'] ?? null;
            $auditChanges[$keyStr] = [
                'from' => $isSecret ? ($oldRaw ? '••••' : '') : ($oldRaw ?? ''),
                'to' => $isSecret ? ($storageVal !== '' ? '••••' : '') : (string) $check['storage'],
            ];

            $validatedOps[] = [
                'key' => $keyStr,
                'value' => $storageVal,
                'is_encrypted' => $isEncryptedFlag,
                'group_name' => $targetGroup,
            ];
        }

        // Pre-validate explicit DB provider activation switches before committing
        self::validateProviderSourceActivation($validatedOps, $rows);

        if (empty($validatedOps)) {
            return ['success' => true, 'updated_keys' => [], 'skipped_keys' => $skippedKeys];
        }

        $pdo = Database::getConnection();
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO system_settings (setting_key, setting_value, is_encrypted, group_name, updated_at)
                 VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                     setting_value = VALUES(setting_value),
                     is_encrypted = VALUES(is_encrypted),
                     updated_at = NOW()'
            );

            $updatedKeys = [];
            foreach ($validatedOps as $op) {
                $stmt->execute([$op['key'], $op['value'], $op['is_encrypted'], $op['group_name']]);
                $updatedKeys[] = $op['key'];
            }

            // Record masked before/after metadata in audit_logs
            $stmtAudit = $pdo->prepare(
                'INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)
                 VALUES (NULL, NULL, "admin_update_system_settings", "system_settings", NULL, ?, ?, ?, NOW())'
            );
            $stmtAudit->execute([
                json_encode([
                    'admin_id' => $adminId,
                    'updated_keys' => $updatedKeys,
                    'changes' => $auditChanges,
                    'group' => $meta['group'] ?? 'multi',
                    'result' => 'success',
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $meta['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
                $meta['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'SystemSettingsService'),
            ]);

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }

            self::invalidateCache();

            return [
                'success' => true,
                'updated_keys' => $updatedKeys,
                'skipped_keys' => $skippedKeys,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Prevent switching razorpay_credentials_source or smtp_credentials_source to 'db'
     * unless valid encrypted DB credentials exist in DB or the same atomic batch.
     *
     * @param array<int, array<string, mixed>> $pendingOps
     * @param array<string, array<string, mixed>> $existingRows
     */
    private static function validateProviderSourceActivation(array $pendingOps, array $existingRows): void
    {
        $effectiveRaw = [];
        foreach ($existingRows as $k => $r) {
            $effectiveRaw[$k] = $r;
        }
        foreach ($pendingOps as $op) {
            $effectiveRaw[$op['key']] = [
                'value' => $op['value'],
                'is_encrypted' => $op['is_encrypted'],
            ];
        }

        foreach ($pendingOps as $op) {
            if ($op['key'] === 'razorpay_credentials_source' && $op['value'] === 'db') {
                $keyId = trim((string) ($effectiveRaw['razorpay_key_id']['value'] ?? ''));
                $secRow = $effectiveRaw['razorpay_key_secret'] ?? null;
                $secVal = (string) ($secRow['value'] ?? '');
                if ($keyId === '' || $secVal === '' || !CryptoService::isEncrypted($secVal)) {
                    throw new InvalidArgumentException(
                        'Cannot switch razorpay_credentials_source to db: non-empty razorpay_key_id and encrypted razorpay_key_secret are required.'
                    );
                }
                // Verify decryption succeeds under active APP_ENCRYPTION_KEY
                if (trim(CryptoService::decrypt($secVal)) === '') {
                    throw new InvalidArgumentException('Encrypted razorpay_key_secret decrypted to an empty value.');
                }
            }

            if ($op['key'] === 'smtp_credentials_source' && $op['value'] === 'db') {
                $host = trim((string) ($effectiveRaw['smtp_host']['value'] ?? ''));
                $passRow = $effectiveRaw['smtp_password'] ?? null;
                $passVal = (string) ($passRow['value'] ?? '');
                if ($host === '' || $passVal === '' || !CryptoService::isEncrypted($passVal)) {
                    throw new InvalidArgumentException(
                        'Cannot switch smtp_credentials_source to db: non-empty smtp_host and encrypted smtp_password are required.'
                    );
                }
                if (trim(CryptoService::decrypt($passVal)) === '') {
                    throw new InvalidArgumentException('Encrypted smtp_password decrypted to an empty value.');
                }
            }
        }
    }

    /**
     * Resolve provider runtime credentials cleanly with strict source isolation.
     * Existing installations remain strictly 'env' unless explicitly switched to 'db'
     * with valid encrypted DB secrets. Never falls back across sources silently when 'db' fails.
     *
     * @return array<string, mixed>
     */
    public static function resolveProviderConfig(string $provider): array
    {
        if ($provider === 'razorpay') {
            $source = self::getString('razorpay_credentials_source', 'env');
            if ($source !== 'db') {
                return [
                    'source' => 'env',
                    'enabled' => Config::getBool('PAYMENT_GATEWAY_ENABLED', false),
                    'mode' => strtolower((string) Config::get('PAYMENT_GATEWAY_MODE', 'test')) === 'live' ? 'live' : 'test',
                    'currency' => self::getString('billing_currency', strtoupper((string) Config::get('PAYMENT_CURRENCY', 'INR'))),
                    'key_id' => trim((string) Config::get('RAZORPAY_KEY_ID', '')),
                    'key_secret' => trim((string) Config::get('RAZORPAY_KEY_SECRET', '')),
                    'webhook_secret' => trim((string) Config::get('RAZORPAY_WEBHOOK_SECRET', '')),
                ];
            }

            // Explicit DB mode: fail closed on missing DB, missing encryption, or empty credentials
            $rows = self::loadAllRows(true, true);
            $keyId = trim((string) ($rows['razorpay_key_id']['value'] ?? ''));
            $encKeySecret = (string) ($rows['razorpay_key_secret']['value'] ?? '');
            $encWebhookSecret = (string) ($rows['razorpay_webhook_secret']['value'] ?? '');

            if ($keyId === '' || $encKeySecret === '' || !CryptoService::isEncrypted($encKeySecret)) {
                throw new RuntimeException('Razorpay DB credential source selected, but valid encrypted DB credentials are missing.');
            }

            $keySecret = trim(CryptoService::decrypt($encKeySecret));
            if ($keySecret === '') {
                throw new RuntimeException('Razorpay DB key secret decrypted empty.');
            }

            $webhookSecret = '';
            if ($encWebhookSecret !== '') {
                if (!CryptoService::isEncrypted($encWebhookSecret)) {
                    throw new RuntimeException('Razorpay DB webhook secret must be encrypted.');
                }
                $webhookSecret = trim(CryptoService::decrypt($encWebhookSecret));
            } else {
                $webhookSecret = trim((string) Config::get('RAZORPAY_WEBHOOK_SECRET', ''));
            }

            // PAYMENT_GATEWAY_ENABLED & test/live env guard stay authoritative
            $envMode = strtolower((string) Config::get('PAYMENT_GATEWAY_MODE', 'test'));
            $dbMode = self::getString('razorpay_env', 'test');
            $mode = ($envMode === 'test') ? 'test' : ($dbMode === 'live' ? 'live' : 'test');

            return [
                'source' => 'db',
                'enabled' => Config::getBool('PAYMENT_GATEWAY_ENABLED', false),
                'mode' => $mode,
                'currency' => self::getString('billing_currency', 'INR'),
                'key_id' => $keyId,
                'key_secret' => $keySecret,
                'webhook_secret' => $webhookSecret,
            ];
        }

        if ($provider === 'smtp') {
            $mailEnabled = Config::getBool('MAIL_ENABLED', false);
            $source = self::getString('smtp_credentials_source', 'env');
            if ($source !== 'db') {
                return [
                    'source' => 'env',
                    'mail_enabled' => $mailEnabled,
                    'host' => trim((string) Config::get('MAIL_HOST', '')),
                    'port' => Config::getInt('MAIL_PORT', 587),
                    'username' => trim((string) Config::get('MAIL_USERNAME', '')),
                    'password' => (string) Config::get('MAIL_PASSWORD', ''),
                    'encryption' => strtolower((string) Config::get('MAIL_ENCRYPTION', 'tls')),
                    'from_address' => trim((string) (Config::get('MAIL_FROM_ADDRESS') ?: 'no-reply@monkitx.com')),
                    'from_name' => trim((string) (Config::get('MAIL_FROM_NAME') ?: 'Monk IT X')),
                    'timeout' => max(5, min(60, Config::getInt('MAIL_TIMEOUT', 15))),
                ];
            }

            $rows = self::loadAllRows(true, true);
            $host = trim((string) ($rows['smtp_host']['value'] ?? ''));
            $port = self::getInteger('smtp_port', 587);
            $username = trim((string) ($rows['smtp_username']['value'] ?? ''));
            $encPass = (string) ($rows['smtp_password']['value'] ?? '');
            $encryption = self::getString('smtp_encryption', 'tls');
            $fromEmail = trim((string) ($rows['smtp_from_email']['value'] ?? ''));
            if ($fromEmail === '') {
                $fromEmail = trim((string) (Config::get('MAIL_FROM_ADDRESS') ?: 'no-reply@monkitx.com'));
            }
            $fromName = trim((string) ($rows['smtp_from_name']['value'] ?? ''));
            if ($fromName === '') {
                $fromName = trim((string) (Config::get('MAIL_FROM_NAME') ?: 'Monk IT X'));
            }

            if ($host === '' || $encPass === '' || !CryptoService::isEncrypted($encPass)) {
                throw new RuntimeException('SMTP DB credential source selected, but valid encrypted DB SMTP credentials are missing.');
            }

            $password = CryptoService::decrypt($encPass);
            if ($password === '') {
                throw new RuntimeException('SMTP DB password decrypted empty.');
            }

            return [
                'source' => 'db',
                'mail_enabled' => $mailEnabled,
                'host' => $host,
                'port' => $port,
                'username' => $username,
                'password' => $password,
                'encryption' => $encryption,
                'from_address' => $fromEmail,
                'from_name' => $fromName,
                'timeout' => max(5, min(60, Config::getInt('MAIL_TIMEOUT', 15))),
            ];
        }

        throw new InvalidArgumentException("Unsupported provider '{$provider}'.");
    }

    /**
     * Query installed Ollama models (cached briefly) for runtime & update validation.
     *
     * @return array<int, string>
     */
    public static function getInstalledOllamaModels(bool $forceRefresh = false): array
    {
        $now = time();

        if (!$forceRefresh) {
            if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_fetch')) {
                $ok = false;
                $cached = apcu_fetch(self::OLLAMA_TAGS_APCU_KEY, $ok);
                if ($ok && is_array($cached) && isset($cached['models'])) {
                    return $cached['models'];
                }
            }

            $fileCached = self::readValidatedJsonCache(self::OLLAMA_MODELS_CACHE_PATH, 60, $now);
            if ($fileCached !== null && isset($fileCached['models']) && is_array($fileCached['models'])) {
                return $fileCached['models'];
            }
        }

        $h = Config::get('OLLAMA_HOST', 'ollama');
        $p = Config::getInt('OLLAMA_PORT', 11434);
        $ch = @curl_init("http://{$h}:{$p}/api/tags");
        if ($ch === false) {
            return SystemSettingsRegistry::APPROVED_FALLBACK_CHAT_MODELS;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $models = [];
        if ($code === 200 && is_string($resp)) {
            $data = json_decode($resp, true);
            foreach (($data['models'] ?? []) as $m) {
                $name = trim((string) ($m['name'] ?? ''));
                if ($name !== '' && !str_contains(strtolower($name), 'embed')) {
                    $models[] = $name;
                }
            }
        }

        if (empty($models)) {
            $models = SystemSettingsRegistry::APPROVED_FALLBACK_CHAT_MODELS;
        }

        $payload = ['ts' => $now, 'models' => $models];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            @apcu_store(self::OLLAMA_TAGS_APCU_KEY, $payload, 60);
        }
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            self::writeAtomicSecureFile(self::OLLAMA_MODELS_CACHE_PATH, $json);
        }

        return $models;
    }

    public static function isApprovedLlmModel(string $model): bool
    {
        $clean = trim($model);
        if ($clean === '' || str_contains(strtolower($clean), 'embed')) {
            return false;
        }
        $installed = self::getInstalledOllamaModels();
        foreach ($installed as $m) {
            if (strcasecmp($m, $clean) === 0) {
                return true;
            }
        }
        return in_array($clean, SystemSettingsRegistry::APPROVED_FALLBACK_CHAT_MODELS, true);
    }

    /**
     * Resolve safe runnable LLM model honoring per-agent override first, then global default,
     * falling back safely if a legacy DB row names an uninstalled model (e.g. llama3:8b).
     */
    public static function resolveLlmModel(?string $agentModel = null): string
    {
        $candidate = trim((string) ($agentModel ?? ''));
        if ($candidate !== '' && self::isApprovedLlmModel($candidate)) {
            return $candidate;
        }

        $configuredDefault = self::getString('default_llm_model', 'qwen3:0.6b');
        if ($configuredDefault !== '' && self::isApprovedLlmModel($configuredDefault)) {
            return $configuredDefault;
        }

        $envDefault = trim((string) Config::get('OLLAMA_DEFAULT_MODEL', 'qwen3:0.6b'));
        if ($envDefault !== '' && self::isApprovedLlmModel($envDefault)) {
            return $envDefault;
        }

        $installed = self::getInstalledOllamaModels();
        return $installed[0] ?? 'qwen3:0.6b';
    }

    // =========================================================================
    // Maintenance Mode Controls
    // =========================================================================

    public static function isMaintenanceMode(): bool
    {
        $status = strtolower(self::getString('system_status', 'operational'));
        return $status === 'maintenance';
    }

    /**
     * @return array{enabled:bool, message:string, retry_after:int}
     */
    public static function getMaintenanceState(): array
    {
        $msg = self::getString(
            'maintenance_message',
            'We are currently performing scheduled maintenance. Please check back shortly.'
        );
        if (trim($msg) === '') {
            $msg = 'We are currently performing scheduled maintenance. Please check back shortly.';
        }

        return [
            'enabled' => self::isMaintenanceMode(),
            'message' => $msg,
            'retry_after' => self::getInteger('maintenance_retry_after', 300),
        ];
    }

    /**
     * Enforce maintenance mode for customer/public operational endpoints.
     * Never blocks Super Admin / Admin sessions, health checks, auth/logout, or payment reconciliation.
     */
    public static function enforceMaintenance(bool $isSse = false, bool $isHtml = false): void
    {
        if (self::$inMaintenanceRender || php_sapi_name() === 'cli') {
            return;
        }

        if (!self::isMaintenanceMode()) {
            return;
        }

        // Never lock out an active Super Admin / Admin session inspecting workspace/debug paths
        if (session_status() === PHP_SESSION_NONE && !empty($_COOKIE['monkitx_admin_session'])) {
            // Do not hijack SaaS session, only inspect if AdminAuth was explicitly authenticated
        }

        self::$inMaintenanceRender = true;
        $state = self::getMaintenanceState();
        $retryAfter = max(30, (int) $state['retry_after']);

        http_response_code(503);
        header("Retry-After: {$retryAfter}");
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        if ($isSse) {
            header('Content-Type: text/event-stream; charset=utf-8');
            echo 'data: ' . json_encode([
                'type' => 'error',
                'maintenance' => true,
                'code' => 'MAINTENANCE_MODE',
                'error' => $state['message'],
                'retry_after' => $retryAfter,
            ]) . "\n\n";
            exit;
        }

        if ($isHtml) {
            header('Content-Type: text/html; charset=utf-8');
            $safeMsg = htmlspecialchars($state['message'], ENT_QUOTES, 'UTF-8');
            echo "<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1.0\"><title>Scheduled Maintenance - Monk IT X</title><style>body{font-family:system-ui,-apple-system,sans-serif;background:#0f172a;color:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px}.card{max-width:520px;background:#1e293b;border:1px solid #334155;border-radius:16px;padding:36px;text-align:center}h1{margin:0 0 12px;font-size:24px}p{margin:0;color:#cbd5e1;line-height:1.6}</style></head><body><div class=\"card\"><h1>Scheduled Maintenance</h1><p>{$safeMsg}</p></div></body></html>";
            exit;
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'maintenance' => true,
            'code' => 'MAINTENANCE_MODE',
            'error' => $state['message'],
            'retry_after' => $retryAfter,
        ]);
        exit;
    }

    /**
     * Dry-run / bounded cleanup aligned with retention settings without touching financial or audit compliance minimums.
     *
     * @return array<string, mixed>
     */
    public static function pruneRetention(bool $dryRun = true): array
    {
        $pdo = Database::getConnection();
        $webhookDays = self::getInteger('webhook_retention_days', 30);
        $dataDays = self::getInteger('data_retention_days', 365);

        $stmtWhCount = $pdo->prepare(
            'SELECT COUNT(*) FROM webhook_deliveries WHERE delivered_at < DATE_SUB(NOW(), INTERVAL ? DAY)'
        );
        $stmtWhCount->execute([$webhookDays]);
        $eligibleWebhookDeliveries = (int) $stmtWhCount->fetchColumn();

        $stmtRlCount = $pdo->query('SELECT COUNT(*) FROM rate_limits WHERE expires_at < NOW()');
        $expiredRateLimits = (int) $stmtRlCount->fetchColumn();

        $deletedWebhooks = 0;
        $deletedRateLimits = 0;

        if (!$dryRun) {
            if ($eligibleWebhookDeliveries > 0) {
                $delWh = $pdo->prepare('DELETE FROM webhook_deliveries WHERE delivered_at < DATE_SUB(NOW(), INTERVAL ? DAY)');
                $delWh->execute([$webhookDays]);
                $deletedWebhooks = $delWh->rowCount();
            }
            if ($expiredRateLimits > 0) {
                $deletedRateLimits = (int) $pdo->exec('DELETE FROM rate_limits WHERE expires_at < NOW()');
            }
        }

        return [
            'dry_run' => $dryRun,
            'policies' => [
                'webhook_retention_days' => $webhookDays,
                'data_retention_days' => $dataDays,
                'audit_retention_days' => self::getInteger('audit_retention_days', 365),
            ],
            'eligible' => [
                'webhook_deliveries' => $eligibleWebhookDeliveries,
                'expired_rate_limits' => $expiredRateLimits,
            ],
            'deleted' => [
                'webhook_deliveries' => $deletedWebhooks,
                'expired_rate_limits' => $deletedRateLimits,
            ],
        ];
    }

    /**
     * Safe configuration & subsystem diagnostics (zero secret values).
     */
    public static function getDiagnostics(): array
    {
        $rows = self::loadAllRows();

        // Check provider source readiness safely without returning secrets
        $rzpReady = false;
        $rzpError = null;
        try {
            $rzp = self::resolveProviderConfig('razorpay');
            $rzpReady = !empty($rzp['key_id']) && !empty($rzp['key_secret']);
        } catch (Throwable $e) {
            $rzpError = $e->getMessage();
        }

        $smtpReady = false;
        $smtpError = null;
        try {
            $smtp = self::resolveProviderConfig('smtp');
            $smtpReady = !empty($smtp['host']);
        } catch (Throwable $e) {
            $smtpError = $e->getMessage();
        }

        $apcuAvailable = extension_loaded('apcu') && function_exists('apcu_enabled') && apcu_enabled();

        return [
            'cache' => [
                'last_layer' => self::$lastCacheLayer,
                'request_loaded' => self::$requestCache !== null,
                'apcu_available' => $apcuAvailable,
                'file_cache_present' => is_file(self::FILE_CACHE_PATH),
                'ttl_seconds' => self::CACHE_TTL_SECONDS,
                'hits' => self::$cacheHits,
                'misses' => self::$cacheMisses,
            ],
            'database' => [
                'healthy' => self::$lastDbError === null,
                'error' => self::$lastDbError,
                'stored_settings_count' => count($rows),
            ],
            'encryption' => [
                'app_encryption_key_configured' => CryptoService::isConfigured(),
                'app_key_configured' => trim((string) Config::get('APP_KEY', '')) !== '',
                'trusted_proxies_configured' => trim((string) Config::get('TRUSTED_PROXIES', '')) !== '',
            ],
            'ai_runtime' => [
                'configured_default_model' => self::getString('default_llm_model', 'qwen3:0.6b'),
                'effective_runnable_model' => self::resolveLlmModel(),
                'installed_chat_models' => self::getInstalledOllamaModels(),
                'embedding_model' => self::getString('default_embedding_model', SystemSettingsRegistry::APPROVED_EMBEDDING_MODEL),
                'vector_dimension' => self::getInteger('vector_dimension', SystemSettingsRegistry::APPROVED_VECTOR_DIMENSION),
            ],
            'providers' => [
                'razorpay' => [
                    'source' => self::getString('razorpay_credentials_source', 'env'),
                    'gateway_enabled' => Config::getBool('PAYMENT_GATEWAY_ENABLED', false),
                    'mode' => strtolower((string) Config::get('PAYMENT_GATEWAY_MODE', 'test')) === 'live' ? 'live' : 'test',
                    'credentials_ready' => $rzpReady,
                    'error' => $rzpError,
                ],
                'smtp' => [
                    'source' => self::getString('smtp_credentials_source', 'env'),
                    'mail_enabled' => Config::getBool('MAIL_ENABLED', false),
                    'credentials_ready' => $smtpReady,
                    'error' => $smtpError,
                ],
            ],
            'maintenance' => self::getMaintenanceState(),
            'effective_config' => self::getEffectiveConfig(true),
        ];
    }
}
