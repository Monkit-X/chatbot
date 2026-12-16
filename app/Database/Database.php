<?php

namespace App\Database;

use App\Config\Config;
use PDO;

class Database
{
    private static ?PDO $connection = null;

    public static function getConnection(): PDO
    {
        if (self::$connection !== null) {
            try {
                self::$connection->query('SELECT 1');
            } catch (\Throwable $e) {
                self::$connection = null;
            }
        }

        if (self::$connection === null) {
            $host = Config::get('DB_HOST', 'mysql');
            $port = Config::getInt('DB_PORT', 3306);
            $database = Config::get('DB_DATABASE', 'chatbot');
            $username = Config::get('DB_USERNAME', 'chatbot_user');
            $password = Config::get('DB_PASSWORD', 'chatbot_password');

            $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

            self::$connection = new PDO(
                $dsn,
                $username,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => true
                ]
            );
            self::$connection->exec("SET time_zone = '+00:00'");
        }

        return self::$connection;
    }
}
