<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\R2StorageService;

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        exit;
    }

    $botId = (int) ($_GET['bot_id'] ?? 0);
    $type = trim((string) ($_GET['type'] ?? ''));
    $file = basename(trim((string) ($_GET['file'] ?? '')));

    if ($botId <= 0 || !in_array($type, ['avatar', 'launcher'], true)) {
        http_response_code(400);
        exit;
    }

    if (!preg_match('/^(avatar|launcher)_[a-f0-9]{24}\.webp$/', $file)) {
        http_response_code(400);
        exit;
    }

    $pdo = Database::getConnection();
    $stmt = $pdo->prepare('SELECT organization_id, status, widget_settings FROM bots WHERE id = ? LIMIT 1');
    $stmt->execute([$botId]);
    $bot = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$bot) {
        http_response_code(404);
        exit;
    }

    $orgId = (int) $bot['organization_id'];
    $settings = json_decode((string) ($bot['widget_settings'] ?? ''), true);
    if (!is_array($settings)) {
        $settings = [];
    }

    $isPublished = false;
    foreach (['avatar_url', 'launcher_icon_url'] as $k) {
        if (!empty($settings[$k]) && str_contains((string) $settings[$k], $file)) {
            $isPublished = true;
            break;
        }
    }

    // If not yet published in widget_settings (draft preview), require authenticated tenant session for that org
    if (!$isPublished) {
        SaaSAuth::requireLogin();
        if (SaaSAuth::organizationId() !== $orgId) {
            http_response_code(403);
            exit;
        }
    }

    $etag = '"' . sha1("{$orgId}:{$botId}:{$file}") . '"';
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        header('ETag: ' . $etag);
        exit;
    }

    $body = '';
    if (R2StorageService::isConfigured()) {
        $objectKey = "widget-assets/org-{$orgId}/bot-{$botId}/{$file}";
        $obj = R2StorageService::getObject($objectKey);
        $body = (string) ($obj['body'] ?? '');
    } else {
        $localPath = dirname(__DIR__, 3) . "/storage/uploads/widget/{$orgId}/{$botId}/{$file}";
        if (!is_file($localPath) || !is_readable($localPath)) {
            http_response_code(404);
            exit;
        }
        $body = (string) file_get_contents($localPath);
    }

    header('Content-Type: image/webp');
    header('Content-Length: ' . (string) strlen($body));
    header('ETag: ' . $etag);
    header('Cache-Control: ' . ($isPublished ? 'public, max-age=31536000, immutable' : 'private, no-store, max-age=0'));
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Allow-Origin: *');
    echo $body;
    exit;
} catch (Throwable $e) {
    http_response_code(404);
    exit;
}
