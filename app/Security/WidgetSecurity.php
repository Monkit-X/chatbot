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
    /**
     * Handles CORS OPTIONS preflight requests without emitting a wildcard Access-Control-Allow-Origin.
     */
    public static function handlePreflight(
        string $allowedMethods = 'GET, POST, OPTIONS',
        string $allowedHeaders = 'Content-Type'
    ): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'OPTIONS') {
            return;
        }

        header('Vary: Origin');
        header('Access-Control-Allow-Methods: ' . $allowedMethods);
        header('Access-Control-Allow-Headers: ' . $allowedHeaders);

        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin !== '') {
            $parsedHost = parse_url($origin, PHP_URL_HOST);
            $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
            if ($parsedHost && in_array($scheme, ['http', 'https'], true)) {
                header('Access-Control-Allow-Origin: ' . $origin);
            }
        }

        http_response_code(200);
        exit;
    }

    /**
     * Checks whether the HTTP Origin is authorized for the given bot.
     * Allows empty Origin (same-origin non-CORS or CLI calls), same server host,
     * local dev hosts in non-production, or verified rows in bot_domains.
     */
    public static function isOriginAllowed(PDO $pdo, int $botId, string $origin): bool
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
        $serverHost = strtolower(explode(':', trim((string) ($_SERVER['HTTP_HOST'] ?? '')))[0]);

        if ($serverHost !== '' && $originClean === $serverHost) {
            return true;
        }

        if (!Config::isProduction() && in_array($originClean, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        $stmt = $pdo->prepare(
            'SELECT id
             FROM bot_domains
             WHERE bot_id = ?
               AND LOWER(domain) = ?
               AND verified = 1
             LIMIT 1'
        );
        $stmt->execute([$botId, $originClean]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Validates Origin against bot_domains and emits an explicit CORS header (never '*').
     * Fails closed with HTTP 403 when an unauthorized Origin is provided.
     */
    public static function enforceCorsAndOrigin(
        PDO $pdo,
        int $botId,
        string $allowedMethods = 'GET, POST, OPTIONS',
        string $allowedHeaders = 'Content-Type',
        bool $sseMode = false
    ): void {
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: ' . $allowedMethods);
        header('Access-Control-Allow-Headers: ' . $allowedHeaders);

        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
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

        header('Access-Control-Allow-Origin: ' . $origin);
    }
}
