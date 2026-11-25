<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use RuntimeException;

/**
 * Verifies Firebase Authentication ID Tokens (RS256 JWTs) against Google's
 * official Firebase Secure Token X.509 certificates without requiring private
 * service-account keys or fabricated credentials.
 */
class FirebaseAuthService
{
    public const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';
    public const ISSUER_PREFIX = 'https://securetoken.google.com/';
    private const CLOCK_SKEW_SECONDS = 60;
    private const DEFAULT_CACHE_TTL = 3600;

    /**
     * Inspect unverified JWT payload metadata (used only to route between Firebase and Google OAuth tokens).
     */
    public static function peekUnverifiedClaims(string $jwt): ?array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3 || $parts[1] === '') {
            return null;
        }
        $payloadJson = self::base64UrlDecode($parts[1]);
        if ($payloadJson === null) {
            return null;
        }
        $claims = json_decode($payloadJson, true);
        return is_array($claims) ? $claims : null;
    }

    /**
     * Cryptographically verify a Firebase ID token (RS256) and enforce all Firebase JWT claims.
     *
     * @param string $idToken Raw Firebase JWT obtained from user.getIdToken()
     * @param string|null $expectedProjectId Override FIREBASE_PROJECT_ID (for testing)
     * @param array<string, string>|null $certMapOverride Optional kid => X.509 PEM certificate map (for unit tests)
     * @param int|null $nowOverride Optional epoch timestamp override (for deterministic tests)
     * @return array{firebase_uid:string,google_sub:string,sub:string,email:string,name:string,picture:string,email_verified:bool,provider:string}
     */
    public static function verifyIdToken(
        string $idToken,
        ?string $expectedProjectId = null,
        ?array $certMapOverride = null,
        ?int $nowOverride = null
    ): array {
        $idToken = trim($idToken);
        $projectId = trim((string) ($expectedProjectId ?? Config::get('FIREBASE_PROJECT_ID') ?? ''));

        if ($projectId === '') {
            throw new RuntimeException('Firebase project configuration is missing.', 500);
        }

        $parts = explode('.', $idToken);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new RuntimeException('Malformed authentication token.', 401);
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $headerJson = self::base64UrlDecode($headerB64);
        $payloadJson = self::base64UrlDecode($payloadB64);
        $signatureBytes = self::base64UrlDecode($signatureB64);

        if ($headerJson === null || $payloadJson === null || $signatureBytes === null) {
            throw new RuntimeException('Invalid token encoding.', 401);
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);

        if (!is_array($header) || !is_array($claims)) {
            throw new RuntimeException('Invalid authentication token payload.', 401);
        }

        // Strict algorithm allowlist: Firebase ID tokens are always RS256
        if (($header['alg'] ?? '') !== 'RS256') {
            throw new RuntimeException('Unsupported token signing algorithm.', 401);
        }

        $kid = trim((string) ($header['kid'] ?? ''));
        if ($kid === '') {
            throw new RuntimeException('Token signing key identifier is missing.', 401);
        }

        // Validate temporal & Firebase claims before signature lookup or right alongside
        $now = $nowOverride ?? time();

        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) && !is_float($exp) && !(is_string($exp) && is_numeric($exp))) {
            throw new RuntimeException('Token expiration claim is missing.', 401);
        }
        if ((int) $exp <= ($now - self::CLOCK_SKEW_SECONDS)) {
            throw new RuntimeException('Authentication token has expired.', 401);
        }

        $iat = $claims['iat'] ?? null;
        if (!is_int($iat) && !is_float($iat) && !(is_string($iat) && is_numeric($iat))) {
            throw new RuntimeException('Token issued-at claim is missing.', 401);
        }
        if ((int) $iat > ($now + self::CLOCK_SKEW_SECONDS)) {
            throw new RuntimeException('Authentication token issued-at timestamp is invalid.', 401);
        }

        if (isset($claims['auth_time'])) {
            if (!is_numeric($claims['auth_time']) || (int) $claims['auth_time'] > ($now + self::CLOCK_SKEW_SECONDS)) {
                throw new RuntimeException('Authentication time claim is invalid.', 401);
            }
        }

        $aud = (string) ($claims['aud'] ?? '');
        if ($aud === '' || !hash_equals($projectId, $aud)) {
            throw new RuntimeException('Authentication token audience mismatch.', 401);
        }

        $expectedIssuer = self::ISSUER_PREFIX . $projectId;
        $iss = (string) ($claims['iss'] ?? '');
        if ($iss === '' || !hash_equals($expectedIssuer, $iss)) {
            throw new RuntimeException('Authentication token issuer mismatch.', 401);
        }

        $sub = trim((string) ($claims['sub'] ?? ''));
        if ($sub === '' || strlen($sub) > 128) {
            throw new RuntimeException('Authentication token subject is missing.', 401);
        }

        // Verify cryptographic RS256 signature against Google's Firebase X.509 certificates
        $certPem = self::resolveCertificateForKid($kid, $certMapOverride);
        $publicKey = @openssl_pkey_get_public($certPem);
        if ($publicKey === false) {
            throw new RuntimeException('Unable to parse Firebase signing certificate.', 500);
        }

        $verified = openssl_verify(
            "{$headerB64}.{$payloadB64}",
            $signatureBytes,
            $publicKey,
            OPENSSL_ALGO_SHA256
        );

        if ($verified !== 1) {
            throw new RuntimeException('Invalid Firebase authentication token signature.', 401);
        }

        // Require verified Google sign-in identity
        $email = trim(strtolower((string) ($claims['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Google account must expose a valid email address.', 400);
        }

        $emailVerifiedRaw = $claims['email_verified'] ?? false;
        $isVerified = ($emailVerifiedRaw === true || $emailVerifiedRaw === 'true' || $emailVerifiedRaw === 1 || $emailVerifiedRaw === '1');
        if (!$isVerified) {
            throw new RuntimeException('Google account email is not verified.', 401);
        }

        $signInProvider = (string) ($claims['firebase']['sign_in_provider'] ?? '');
        if ($signInProvider !== 'google.com') {
            throw new RuntimeException('Authentication token was not issued via Google sign-in.', 401);
        }

        $googleProviderSub = '';
        $identities = $claims['firebase']['identities']['google.com'] ?? null;
        if (is_array($identities) && !empty($identities[0])) {
            $googleProviderSub = trim((string) $identities[0]);
        }

        $name = trim((string) ($claims['name'] ?? ''));
        if ($name === '') {
            $name = explode('@', $email)[0] ?: 'Google User';
        }

        return [
            'firebase_uid' => $sub,
            'google_sub' => $googleProviderSub !== '' ? $googleProviderSub : $sub,
            'sub' => $sub,
            'email' => $email,
            'name' => $name,
            'picture' => trim((string) ($claims['picture'] ?? '')),
            'email_verified' => true,
            'provider' => 'google.com'
        ];
    }

    /**
     * Resolve X.509 PEM certificate by `kid` using cached Google public keys,
     * refreshing from Google if `kid` is unknown (handles key rotation automatically).
     *
     * @param array<string, string>|null $certMapOverride
     */
    private static function resolveCertificateForKid(string $kid, ?array $certMapOverride): string
    {
        if ($certMapOverride !== null) {
            if (!empty($certMapOverride[$kid]) && is_string($certMapOverride[$kid])) {
                return $certMapOverride[$kid];
            }
            throw new RuntimeException('Unknown Firebase token signing key identifier.', 401);
        }

        $certs = self::getGoogleCertificates(false);
        if (!empty($certs[$kid]) && is_string($certs[$kid])) {
            return $certs[$kid];
        }

        // Key rotation fallback: bypass cache once and re-fetch
        $certs = self::getGoogleCertificates(true);
        if (!empty($certs[$kid]) && is_string($certs[$kid])) {
            return $certs[$kid];
        }

        throw new RuntimeException('Invalid Firebase token signing key identifier.', 401);
    }

    /**
     * Fetch & cache Google SecureToken X.509 certificates.
     *
     * @return array<string, string>
     */
    private static function getGoogleCertificates(bool $forceRefresh = false): array
    {
        $cacheDir = dirname(__DIR__, 2) . '/storage/cache';
        $cachePath = $cacheDir . '/firebase_x509_certs.json';

        if (!$forceRefresh && file_exists($cachePath) && is_readable($cachePath)) {
            $cachedRaw = @file_get_contents($cachePath);
            $cached = is_string($cachedRaw) ? json_decode($cachedRaw, true) : null;
            if (is_array($cached) && !empty($cached['certs']) && is_array($cached['certs']) && (int) ($cached['expires_at'] ?? 0) > time()) {
                return $cached['certs'];
            }
        }

        $maxAge = self::DEFAULT_CACHE_TTL;
        $rawBody = null;

        if (function_exists('curl_init')) {
            $ch = curl_init(self::CERTS_URL);
            if ($ch !== false) {
                $responseHeaders = [];
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                        $len = strlen($headerLine);
                        if (stripos($headerLine, 'cache-control:') === 0) {
                            $responseHeaders['cache-control'] = trim(substr($headerLine, 14));
                        }
                        return $len;
                    }
                ]);
                $result = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if (is_string($result) && $status >= 200 && $status < 300) {
                    $rawBody = $result;
                    if (!empty($responseHeaders['cache-control']) && preg_match('/max-age=(\d+)/i', $responseHeaders['cache-control'], $m)) {
                        $maxAge = max(60, min(86400, (int) $m[1]));
                    }
                }
            }
        }

        if ($rawBody === null) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 8,
                    'ignore_errors' => true
                ]
            ]);
            $fallbackRaw = @file_get_contents(self::CERTS_URL, false, $ctx);
            if (is_string($fallbackRaw) && $fallbackRaw !== '') {
                $rawBody = $fallbackRaw;
            }
        }

        $certs = is_string($rawBody) ? json_decode($rawBody, true) : null;
        if (!is_array($certs) || empty($certs)) {
            throw new RuntimeException('Unable to retrieve Firebase verification certificates.', 503);
        }

        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            @file_put_contents($cachePath, json_encode([
                'expires_at' => time() + $maxAge,
                'certs' => $certs
            ]), LOCK_EX);
        }

        return $certs;
    }

    private static function base64UrlDecode(string $input): ?string
    {
        $remainder = strlen($input) % 4;
        if ($remainder > 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($input, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
