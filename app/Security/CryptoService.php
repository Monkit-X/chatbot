<?php

declare(strict_types=1);

namespace App\Security;

use App\Config\Config;
use RuntimeException;

/**
 * Authenticated symmetric encryption service for application secrets at rest.
 *
 * Ciphertext envelope format:
 *   enc:v1:<base64(12-byte IV || 16-byte GCM tag || raw ciphertext)>
 *
 * Security invariants:
 * - Uses dedicated APP_ENCRYPTION_KEY only (never falls back to APP_KEY or hardcoded strings).
 * - Uses AES-256-GCM AEAD via OpenSSL so any bit-flip, truncation, or wrong key fails authentication.
 * - Fails closed on any decryption/authentication error on an enc:v1: payload.
 */
class CryptoService
{
    public const PREFIX = 'enc:v1:';
    private const CIPHER = 'aes-256-gcm';
    private const KEY_BYTES = 32;
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    /**
     * Returns true when a strictly valid 32-byte APP_ENCRYPTION_KEY is configured.
     */
    public static function isConfigured(): bool
    {
        try {
            self::resolveKey();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Checks whether a stored string already carries the versioned ciphertext envelope.
     */
    public static function isEncrypted(?string $value): bool
    {
        return $value !== null && str_starts_with($value, self::PREFIX);
    }

    /**
     * Encrypts a plaintext secret using AES-256-GCM.
     * Throws RuntimeException if APP_ENCRYPTION_KEY is missing or invalid.
     */
    public static function encrypt(string $plaintext): string
    {
        if (!function_exists('openssl_encrypt')) {
            throw new RuntimeException('OpenSSL extension is required for secret encryption.');
        }

        $key = self::resolveKey();
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_BYTES
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Failed to encrypt secret payload.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypts a strict enc:v1:... ciphertext payload and verifies its GCM authentication tag.
     * Fails closed on missing key, wrong key, malformed encoding, or tampering.
     */
    public static function decrypt(string $payload): string
    {
        if (!function_exists('openssl_decrypt')) {
            throw new RuntimeException('OpenSSL extension is required for secret decryption.');
        }

        if (!self::isEncrypted($payload)) {
            throw new RuntimeException('Encrypted secret payload does not start with expected version prefix.');
        }

        $encoded = substr($payload, strlen(self::PREFIX));
        if ($encoded === '') {
            throw new RuntimeException('Encrypted secret payload is empty.');
        }

        $raw = base64_decode($encoded, true);
        if (!is_string($raw) || strlen($raw) < (self::IV_BYTES + self::TAG_BYTES)) {
            throw new RuntimeException('Malformed encrypted secret payload.');
        }

        $key = self::resolveKey();
        $iv = substr($raw, 0, self::IV_BYTES);
        $tag = substr($raw, self::IV_BYTES, self::TAG_BYTES);
        $ciphertext = substr($raw, self::IV_BYTES + self::TAG_BYTES);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            ''
        );

        if ($plaintext === false) {
            throw new RuntimeException('Secret decryption failed authentication verification.');
        }

        return $plaintext;
    }

    /**
     * Decrypts values prefixed with enc:v1: (failing closed on error), while allowing
     * pre-migration plaintext strings untouched when they do not start with enc:v1:.
     */
    public static function decryptValue(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (self::isEncrypted($value)) {
            return self::decrypt($value);
        }

        return $value;
    }

    /**
     * Encrypts a secret when APP_ENCRYPTION_KEY is configured.
     * In production, fails closed if APP_ENCRYPTION_KEY is absent.
     * In local/testing environments, logs a warning and returns plaintext so existing non-secret workflows remain testable.
     */
    public static function encryptForStorage(string $plaintext): string
    {
        if ($plaintext === '' || self::isEncrypted($plaintext)) {
            return $plaintext;
        }

        if (self::isConfigured()) {
            return self::encrypt($plaintext);
        }

        if (Config::isProduction()) {
            throw new RuntimeException('APP_ENCRYPTION_KEY must be configured in production to store secrets.');
        }

        error_log('[Security][CryptoService] APP_ENCRYPTION_KEY is missing; secret write proceeded unencrypted in non-production mode.');
        return $plaintext;
    }

    /**
     * Encrypts specific secret keys inside an associative array (e.g. channel credentials JSON).
     */
    public static function encryptFields(array $data, array $secretFields): array
    {
        foreach ($secretFields as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || $data[$field] === '') {
                continue;
            }
            $data[$field] = self::encryptForStorage($data[$field]);
        }
        return $data;
    }

    /**
     * Decrypts specific secret keys inside an associative array (failing closed on corrupted ciphertext).
     */
    public static function decryptFields(array $data, array $secretFields): array
    {
        foreach ($secretFields as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || $data[$field] === '') {
                continue;
            }
            $data[$field] = self::decryptValue($data[$field]);
        }
        return $data;
    }

    /**
     * Produces a safe masked display string for UI/API responses without exposing secret material.
     */
    public static function maskSecret(?string $value, int $prefixLen = 4, int $suffixLen = 4): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (self::isEncrypted($value)) {
            try {
                $value = self::decrypt($value);
            } catch (\Throwable) {
                return '••••••••';
            }
        }

        $len = strlen($value);
        if ($len <= ($prefixLen + $suffixLen + 2)) {
            return str_repeat('•', max(8, $len));
        }

        return substr($value, 0, $prefixLen) . '••••••••' . substr($value, -$suffixLen);
    }

    /**
     * Resolves and strictly validates the 32-byte key from APP_ENCRYPTION_KEY.
     */
    private static function resolveKey(): string
    {
        $rawConfig = Config::get('APP_ENCRYPTION_KEY');
        if ($rawConfig === null) {
            throw new RuntimeException('APP_ENCRYPTION_KEY environment variable is not configured.');
        }

        $trimmed = trim($rawConfig);
        if ($trimmed === '') {
            throw new RuntimeException('APP_ENCRYPTION_KEY cannot be empty.');
        }

        if (str_starts_with($trimmed, 'base64:')) {
            $b64 = substr($trimmed, 7);
            $decoded = base64_decode($b64, true);
            if (!is_string($decoded) || strlen($decoded) !== self::KEY_BYTES) {
                throw new RuntimeException('APP_ENCRYPTION_KEY base64: payload must decode to exactly 32 bytes.');
            }
            return $decoded;
        }

        if (strlen($trimmed) === 64 && ctype_xdigit($trimmed)) {
            $decoded = hex2bin($trimmed);
            if (!is_string($decoded) || strlen($decoded) !== self::KEY_BYTES) {
                throw new RuntimeException('APP_ENCRYPTION_KEY hex payload must decode to exactly 32 bytes.');
            }
            return $decoded;
        }

        $decoded = base64_decode($trimmed, true);
        if (is_string($decoded) && strlen($decoded) === self::KEY_BYTES) {
            return $decoded;
        }

        throw new RuntimeException(
            'Invalid APP_ENCRYPTION_KEY format. Provide a 32-byte key formatted as base64:<44-chars> or 64 hex chars.'
        );
    }
}
