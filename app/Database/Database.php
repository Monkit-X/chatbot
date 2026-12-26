<?php

namespace App\Database;

use App\Config\Config;
use PDO;
use PDOException;
use Throwable;

class Database
{
    private static ?PDO $connection = null;

    /** @var array<int, int> */
    private const CONNECTION_LOSS_MYSQL_CODES = [2002, 2003, 2006, 2013, 2014, 2055];

    public static function getConnection(): PDO
    {
        if (self::$connection !== null) {
            try {
                self::$connection->query('SELECT 1');
            } catch (Throwable $e) {
                self::$connection = null;
            }
        }

        if (self::$connection === null) {
            self::$connection = self::openPdoConnection(true);
        }

        return self::$connection;
    }

    /**
     * Discard the cached PDO instance cleanly (used after connection loss in workers).
     */
    public static function resetConnection(): void
    {
        self::$connection = null;
    }

    /**
     * Open a dedicated non-persistent PDO connection (required for session-bound MySQL advisory locks).
     */
    public static function createFreshConnection(): PDO
    {
        return self::openPdoConnection(false);
    }

    /**
     * Re-establish the shared PDO connection using bounded exponential backoff on transient failures.
     */
    public static function connectWithRetry(int $maxAttempts = 4): PDO
    {
        $attempts = max(1, min(8, $maxAttempts));
        $lastErr = null;

        for ($i = 1; $i <= $attempts; $i++) {
            self::resetConnection();
            try {
                return self::getConnection();
            } catch (Throwable $e) {
                $lastErr = $e;
                if ($i < $attempts && self::isConnectionLoss($e)) {
                    $delaySec = min(16, 1 << ($i - 1));
                    sleep($delaySec);
                    continue;
                }
                throw $e;
            }
        }

        throw $lastErr ?? new PDOException('Database reconnection failed.');
    }

    /**
     * Detect genuine MySQL transport/connection loss errors vs normal SQL/constraint errors.
     */
    public static function isConnectionLoss(Throwable $e): bool
    {
        if (!($e instanceof PDOException)) {
            $prev = $e->getPrevious();
            if ($prev instanceof Throwable) {
                return self::isConnectionLoss($prev);
            }
            return false;
        }

        $sqlState = strtoupper((string) $e->getCode());
        $infoSqlState = isset($e->errorInfo[0]) ? strtoupper((string) $e->errorInfo[0]) : '';
        if (in_array($sqlState, ['08S01', '08001', '08004', '08007'], true)
            || in_array($infoSqlState, ['08S01', '08001', '08004', '08007'], true)
            || preg_match('/SQLSTATE\[(08S01|08001|08004|08007)\]/i', $e->getMessage()) === 1) {
            return true;
        }

        $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
        if (in_array($driverCode, self::CONNECTION_LOSS_MYSQL_CODES, true)) {
            return true;
        }

        $msg = strtolower($e->getMessage());
        foreach ([
            'server has gone away',
            'lost connection to mysql server',
            'communication link failure',
            'error while sending',
            'connection refused',
            'no such file or directory',
            'broken pipe',
            'connection timed out',
            'connection reset by peer',
            'packets out of order',
        ] as $needle) {
            if (str_contains($msg, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function openPdoConnection(bool $persistent): PDO
    {
        $host = Config::get('DB_HOST', 'mysql');
        $port = Config::getInt('DB_PORT', 3306);
        $database = Config::get('DB_DATABASE', 'chatbot');
        $username = Config::get('DB_USERNAME', 'chatbot_user');
        $password = Config::get('DB_PASSWORD', 'chatbot_password');

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

        $pdo = new PDO(
            $dsn,
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => $persistent,
            ]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
}
