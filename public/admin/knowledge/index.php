<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\AdminAuth;

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Preserve normal Super Admin authentication: unauthenticated or non-admin sessions redirect cleanly to login
if (!AdminAuth::check()) {
    header('Location: /admin/login/', true, 302);
    exit;
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Module Unavailable — Monk IT X Super Admin</title>
    <link rel="stylesheet" href="/admin/components/admin-common.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body class="admin-body">

    <aside class="admin-sidebar" id="adminSidebar"></aside>

    <div class="admin-main-wrap">
        <header class="admin-topbar" id="adminTopbar"></header>

        <main class="admin-content">
            <div class="admin-card" style="max-width: 580px; margin: 48px auto; text-align: center;">
                <div class="admin-card-body" style="padding: 40px 28px;">
                    <div style="width: 52px; height: 52px; margin: 0 auto 16px; border-radius: 12px; background: #fef2f2; color: #dc2626; display: flex; align-items: center; justify-content: center;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="12" y1="8" x2="12" y2="12"></line>
                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                        </svg>
                    </div>
                    <h1 style="margin: 0 0 8px; font-size: 1.35rem; font-weight: 700; color: var(--admin-text-primary, #0f172a);">
                        Module Unavailable (404)
                    </h1>
                    <p style="margin: 0 0 24px; font-size: 0.925rem; line-height: 1.55; color: var(--admin-text-muted, #64748b);">
                        This Super Admin module has been removed from the platform UI. Customers manage their Knowledge Base sources directly from the Customer Portal.
                    </p>
                    <a href="/admin/" class="btn-admin btn-admin-primary">Return to Super Admin Dashboard</a>
                </div>
            </div>
        </main>
    </div>

    <script src="/admin/components/admin-shell.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', async () => {
            if (window.AdminShell && typeof AdminShell.init === 'function') {
                await AdminShell.init('unavailable');
            }
        });
    </script>
</body>
</html>
