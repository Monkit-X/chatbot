<?php

class AdminAuth
{
    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {

            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => false
            ]);

            session_start();
        }
    }

    public static function requireLogin(): void
    {
        self::startSession();

        if (
            empty($_SESSION['admin_authenticated']) ||
            empty($_SESSION['admin_id'])
        ) {
            http_response_code(401);

            header('Content-Type: application/json');

            echo json_encode([
                'success' => false,
                'error' => 'Admin authentication required'
            ]);

            exit;
        }
    }

    public static function adminId(): int
    {
        self::startSession();

        return (int) (
            $_SESSION['admin_id'] ?? 0
        );
    }
}
