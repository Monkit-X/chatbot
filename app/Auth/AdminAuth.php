<?php

namespace App\Auth;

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

    public static function login(int $id, string $name, string $email): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_id'] = $id;
        $_SESSION['admin_name'] = $name;
        $_SESSION['admin_email'] = $email;
    }

    public static function logout(): void
    {
        self::startSession();
        unset(
            $_SESSION['admin_authenticated'],
            $_SESSION['admin_id'],
            $_SESSION['admin_name'],
            $_SESSION['admin_email']
        );
    }

    public static function check(): bool
    {
        self::startSession();
        return !empty($_SESSION['admin_authenticated']) && !empty($_SESSION['admin_id']);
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
        return (int) ($_SESSION['admin_id'] ?? 0);
    }

    public static function adminName(): string
    {
        self::startSession();
        return (string) ($_SESSION['admin_name'] ?? 'Super Admin');
    }

    public static function adminEmail(): string
    {
        self::startSession();
        return (string) ($_SESSION['admin_email'] ?? '');
    }
}

if (!class_exists('AdminAuth', false)) {
    class_alias(\App\Auth\AdminAuth::class, 'AdminAuth');
}
