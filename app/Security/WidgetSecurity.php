<?php

declare(strict_types=1);

namespace App\Security;

use App\Config\Config;
use PDO;

/**
 * Origin allowlist & CORS enforcement helper for public widget / chat endpoints.
 */
class WidgetSecurity
{
    public const DEFAULT_ALLOWED_HEADERS = 'Content-Type, Authorization, X-API-Key, X-Preview-Token, X-Requested-With';

    /**
     * Checks if an origin matches the current server host, forwarded tunnel host,
     * APP_URL, local dev hosts (in non-production), or CORS_ALLOWED_ORIGINS.
     */
    public static function isGlobalOriginAllowed(string $origin): bool
    {
        $origin = trim($origin);
        if ($origin === '') {
            return true;
        }

        $originHost = parse_url($origin, PHP_URL_HOST);
        $originScheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        if (!$originHost || !in_array($originScheme, ['http', 'https'], true)) {
            return false;
        }

        $originClean = strtolower((string) $originHost);

        // 1. Direct HTTP_HOST and reverse-proxy X-Forwarded-Host (ngrok / Cloudflare Tunnel)
        $candidateHosts = [];
        foreach (['HTTP_HOST', 'HTTP_X_FORWARDED_HOST'] as $serverKey) {
            $raw = trim((string) ($_SERVER[$serverKey] ?? ''));
            if ($raw !== '') {
                foreach (explode(',', $raw) as $part) {
                    $h = strtolower(explode(':', trim($part))[0]);
                    if ($h !== '') {
                        $candidateHosts[] = $h;
                    }
                }
            }
        }

        $appUrl = trim((string) (Config::get('APP_URL') ?? ''));
        if ($appUrl !== '') {
            $appHost = parse_url($appUrl, PHP_URL_HOST);
            if ($appHost) {
                $candidateHosts[] = strtolower((string) $appHost);
            }
        }

        if (in_array($originClean, $candidateHosts, true)) {
            return true;
        }

        // 2. Local development hosts in non-production
        if (!Config::isProduction() && in_array($originClean, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        // 3. Explicit CORS_ALLOWED_ORIGINS allowlist from .env (never allow bare '*')
        $rawAllowed = trim((string) (Config::get('CORS_ALLOWED_ORIGINS') ?? ''));
        if ($rawAllowed !== '') {
            foreach (explode(',', $rawAllowed) as $entry) {
                $entry = trim($entry);
                if ($entry === '' || $entry === '*') {
                    continue;
                }
                if (self::matchesOriginPattern($origin, $originClean, $entry)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Emits CORS headers for an allowed origin (never emits '*').
     */
    public static function emitCorsHeaders(
        string $origin,
        string $allowedMethods = 'GET, POST, OPTIONS',
        string $allowedHeaders = self::DEFAULT_ALLOWED_HEADERS
    ): void {
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: ' . $allowedMethods);
        header('Access-Control-Allow-Headers: ' . $allowedHeaders);
        header('Access-Control-Max-Age: 86400');

        if ($origin !== '') {
            $parsedHost = parse_url($origin, PHP_URL_HOST);
            $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
            if ($parsedHost && in_array($scheme, ['http', 'https'], true)) {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Access-Control-Allow-Credentials: true');
            }
        }
    }

    /**
     * Handles CORS OPTIONS preflight requests without emitting a wildcard Access-Control-Allow-Origin.
     */
    public static function handlePreflight(
        string $allowedMethods = 'GET, POST, OPTIONS',
        string $allowedHeaders = self::DEFAULT_ALLOWED_HEADERS
    ): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'OPTIONS') {
            return;
        }

        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            header('Vary: Origin');
            header('Access-Control-Allow-Methods: ' . $allowedMethods);
            header('Access-Control-Allow-Headers: ' . $allowedHeaders);
            http_response_code(204);
            exit;
        }

        $parsedHost = parse_url($origin, PHP_URL_HOST);
        $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        if (!$parsedHost || !in_array($scheme, ['http', 'https'], true)) {
            http_response_code(403);
            exit;
        }

        // Allow preflight if globally allowed OR if a valid bot_domains entry exists for that host
        $allowed = self::isGlobalOriginAllowed($origin);
        if (!$allowed) {
            try {
                $pdo = \App\Database\Database::getConnection();
                $allowed = self::isHostInAnyBotDomain($pdo, strtolower((string) $parsedHost));
            } catch (\Throwable $_) {
                $allowed = false;
            }
        }

        if (!$allowed) {
            http_response_code(403);
            exit;
        }

        self::emitCorsHeaders($origin, $allowedMethods, $allowedHeaders);
        http_response_code(204);
        exit;
    }

    /**
     * Checks whether the HTTP Origin is authorized for the given bot.
     */
    public static function isOriginAllowed(PDO $pdo, int $botId, string $origin): bool
    {
        $origin = trim($origin);
        if ($origin === '') {
            return true;
        }

        if (self::isGlobalOriginAllowed($origin)) {
            return true;
        }

        $originHost = parse_url($origin, PHP_URL_HOST);
        $originScheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        if (!$originHost || !in_array($originScheme, ['http', 'https'], true)) {
            return false;
        }

        $originClean = strtolower((string) $originHost);

        $stmt = $pdo->prepare(
            'SELECT domain
             FROM bot_domains
             WHERE bot_id = ?
               AND verified = 1'
        );
        $stmt->execute([$botId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $domainPattern) {
            if (self::matchesHostPattern($originClean, strtolower(trim((string) $domainPattern)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validates Origin against bot_domains and global allowlist, emitting explicit CORS headers (never '*').
     * Fails closed with HTTP 403 when an unauthorized Origin is provided.
     */
    public static function enforceCorsAndOrigin(
        PDO $pdo,
        int $botId,
        string $allowedMethods = 'GET, POST, OPTIONS',
        string $allowedHeaders = self::DEFAULT_ALLOWED_HEADERS,
        bool $sseMode = false
    ): void {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            header('Vary: Origin');
            header('Access-Control-Allow-Methods: ' . $allowedMethods);
            header('Access-Control-Allow-Headers: ' . $allowedHeaders);
            return;
        }

        if (!self::isOriginAllowed($pdo, $botId, $origin)) {
            error_log(sprintf('[Security][Widget] Denied unauthorized Origin %s for bot #%d', $origin, $botId));
            http_response_code(403);
            if ($sseMode) {
                echo 'data: ' . json_encode([
                    'type' => 'error',
                    'error' => 'This domain is not authorized for this chatbot.'
                ]) . "\n\n";
            } else {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => false,
                    'error' => 'This domain is not authorized for this chatbot.'
                ]);
            }
            exit;
        }

        self::emitCorsHeaders($origin, $allowedMethods, $allowedHeaders);
    }

    /**
     * Emits CORS headers on early error paths if the Origin is globally allowed or verified for any bot.
     */
    public static function emitPermittedOriginOnError(
        string $allowedMethods = 'GET, POST, OPTIONS',
        string $allowedHeaders = self::DEFAULT_ALLOWED_HEADERS
    ): void {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            return;
        }
        $parsedHost = parse_url($origin, PHP_URL_HOST);
        if (!$parsedHost) {
            return;
        }
        $allowed = self::isGlobalOriginAllowed($origin);
        if (!$allowed) {
            try {
                $pdo = \App\Database\Database::getConnection();
                $allowed = self::isHostInAnyBotDomain($pdo, strtolower((string) $parsedHost));
            } catch (\Throwable $_) {
                $allowed = false;
            }
        }
        if ($allowed) {
            self::emitCorsHeaders($origin, $allowedMethods, $allowedHeaders);
        }
    }

    private static function isHostInAnyBotDomain(PDO $pdo, string $originHost): bool
    {
        $stmt = $pdo->query('SELECT DISTINCT domain FROM bot_domains WHERE verified = 1');
        if (!$stmt) {
            return false;
        }
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $domainPattern) {
            if (self::matchesHostPattern($originHost, strtolower(trim((string) $domainPattern)))) {
                return true;
            }
        }
        return false;
    }

    private static function matchesOriginPattern(string $origin, string $originHost, string $pattern): bool
    {
        $patternLower = strtolower(trim($pattern));
        if (str_contains($patternLower, '://')) {
            $patScheme = strtolower((string) parse_url($patternLower, PHP_URL_SCHEME));
            $patHost = strtolower((string) parse_url($patternLower, PHP_URL_HOST));
            $patPort = parse_url($patternLower, PHP_URL_PORT);
            $orgScheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
            $orgPort = parse_url($origin, PHP_URL_PORT);
            if ($patScheme !== $orgScheme) {
                return false;
            }
            if ($patPort !== null && $patPort !== $orgPort) {
                return false;
            }
            return self::matchesHostPattern($originHost, $patHost);
        }
        return self::matchesHostPattern($originHost, $patternLower);
    }

    private static function matchesHostPattern(string $host, string $pattern): bool
    {
        if ($pattern === '' || $pattern === '*') {
            return false;
        }
        if ($host === $pattern) {
            return true;
        }
        if (str_starts_with($pattern, '*.')) {
            $suffix = substr($pattern, 1); // e.g. '.trycloudflare.com'
            return str_ends_with($host, $suffix) && strlen($host) > strlen($suffix);
        }
        return false;
    }
}
