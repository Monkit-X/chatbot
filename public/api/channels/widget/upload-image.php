<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\R2StorageService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

const WIDGET_IMAGE_MAX_BYTES = 2097152; // 2 MB

function convertImageToWebp(string $tmpPath, string $detectedMime): string
{
    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
        throw new RuntimeException('Server-side WebP conversion (PHP GD with WebP support) is not available.');
    }

    $info = @getimagesize($tmpPath);
    if (!is_array($info) || empty($info[0]) || empty($info[1])) {
        throw new InvalidArgumentException('Invalid or corrupted image file.');
    }

    $srcW = (int) $info[0];
    $srcH = (int) $info[1];
    $imgType = (int) ($info[2] ?? 0);

    if ($srcW <= 0 || $srcH <= 0 || $srcW > 4096 || $srcH > 4096) {
        throw new InvalidArgumentException('Image dimensions must be between 1x1 and 4096x4096 pixels.');
    }

    $srcImg = match ($imgType) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($tmpPath),
        IMAGETYPE_PNG  => @imagecreatefrompng($tmpPath),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmpPath) : false,
        default        => false,
    };

    if (!$srcImg) {
        throw new InvalidArgumentException('Unsupported or unreadable image content (allowed: JPG, JPEG, PNG, WebP).');
    }

    $maxDim = 512;
    $dstW = $srcW;
    $dstH = $srcH;
    if ($srcW > $maxDim || $srcH > $maxDim) {
        $scale = min($maxDim / $srcW, $maxDim / $srcH);
        $dstW = max(1, (int) round($srcW * $scale));
        $dstH = max(1, (int) round($srcH * $scale));
    }

    $dstImg = imagecreatetruecolor($dstW, $dstH);
    if (!$dstImg) {
        imagedestroy($srcImg);
        throw new RuntimeException('Failed to allocate image canvas.');
    }

    imagealphablending($dstImg, false);
    imagesavealpha($dstImg, true);
    $transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
    imagefilledrectangle($dstImg, 0, 0, $dstW, $dstH, $transparent);

    if (!imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH)) {
        imagedestroy($srcImg);
        imagedestroy($dstImg);
        throw new RuntimeException('Failed to resample image.');
    }

    imagedestroy($srcImg);

    ob_start();
    $ok = imagewebp($dstImg, null, 85);
    $webpBytes = ob_get_clean();
    imagedestroy($dstImg);

    if (!$ok || !is_string($webpBytes) || strlen($webpBytes) < 12) {
        throw new RuntimeException('Failed to encode image as WebP.');
    }

    if (substr($webpBytes, 0, 4) !== 'RIFF' || substr($webpBytes, 8, 4) !== 'WEBP') {
        throw new RuntimeException('Generated output failed WebP signature verification.');
    }

    return $webpBytes;
}

function isAssetInUseByBot(PDO $pdo, int $botId, string $filename): bool
{
    $stmt = $pdo->prepare('SELECT widget_settings FROM bots WHERE id = ? LIMIT 1');
    $stmt->execute([$botId]);
    $raw = $stmt->fetchColumn();
    if (!is_string($raw) || $raw === '') {
        return false;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return false;
    }
    foreach (['avatar_url', 'launcher_icon_url'] as $field) {
        if (!empty($decoded[$field]) && str_contains((string) $decoded[$field], $filename)) {
            return true;
        }
    }
    return false;
}

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();

    if (!SaaSAuth::hasPermission('channels.manage') && !SaaSAuth::hasPermission('integrations.manage') && !SaaSAuth::hasPermission('agents.update')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied.']);
        exit;
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'POST';
    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $orgId, 'widget_customization');

    if ($method === 'DELETE') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $botId = (int) ($input['bot_id'] ?? 0);
        $type = trim((string) ($input['type'] ?? ''));
        $file = basename(trim((string) ($input['file'] ?? '')));

        if ($botId <= 0 || !in_array($type, ['avatar', 'launcher'], true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id and type (avatar|launcher) are required.']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);

        // Only delete unsaved/orphaned draft files; in-use files are cleaned up on Save & Publish
        if ($file !== '' && preg_match('/^(avatar|launcher)_[a-f0-9]{24}\.webp$/', $file) && !isAssetInUseByBot($pdo, $botId, $file)) {
            if (R2StorageService::isConfigured()) {
                try {
                    R2StorageService::deleteObject("widget-assets/org-{$orgId}/bot-{$botId}/{$file}");
                } catch (Throwable $e) {
                    error_log('Widget R2 cleanup warning: ' . $e->getMessage());
                }
            } else {
                $localPath = dirname(__DIR__, 4) . "/storage/uploads/widget/{$orgId}/{$botId}/{$file}";
                if (is_file($localPath)) {
                    @unlink($localPath);
                }
            }
        }

        echo json_encode(['success' => true, 'message' => 'Draft image reference cleared.']);
        exit;
    }

    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireCsrfToken($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
    RateLimiter::enforce('widget_image_upload:' . $orgId, 40, 300, false);

    $botId = (int) ($_POST['bot_id'] ?? 0);
    $type = trim((string) ($_POST['type'] ?? ''));

    if ($botId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id is required.']);
        exit;
    }
    if (!in_array($type, ['avatar', 'launcher'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Invalid upload type. Allowed: avatar, launcher.']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    // Verify bot belongs to organization
    $bStmt = $pdo->prepare('SELECT id FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
    $bStmt->execute([$botId, $orgId]);
    if (!$bStmt->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Agent not found in your organization.']);
        exit;
    }

    if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
        $contentLen = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLen > WIDGET_IMAGE_MAX_BYTES) {
            http_response_code(413);
            echo json_encode(['success' => false, 'error' => 'Image exceeds maximum allowed size of 2 MB.']);
            exit;
        }
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Image file is required (field name: image).']);
        exit;
    }

    $file = $_FILES['image'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errCode = (int) ($file['error'] ?? -1);
        $msg = match ($errCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Image exceeds maximum allowed size of 2 MB.',
            UPLOAD_ERR_NO_FILE => 'No image file was uploaded.',
            default => 'Image upload failed (code ' . $errCode . ').',
        };
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $msg]);
        exit;
    }

    $fileSize = (int) ($file['size'] ?? 0);
    if ($fileSize <= 0 || $fileSize > WIDGET_IMAGE_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(['success' => false, 'error' => 'Image size must be between 1 byte and 2 MB.']);
        exit;
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid uploaded file reference.']);
        exit;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo ? (string) finfo_file($finfo, $tmpPath) : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($detectedMime, $allowedMimes, true)) {
        http_response_code(415);
        echo json_encode(['success' => false, 'error' => 'Unsupported image type. Allowed: JPG, JPEG, PNG, WebP.']);
        exit;
    }

    // Genuine server-side WebP conversion
    $webpBytes = convertImageToWebp($tmpPath, $detectedMime);
    $webpHash = substr(hash('sha256', $webpBytes), 0, 10);
    $uniqueFilename = $type . '_' . bin2hex(random_bytes(12)) . '.webp';
    $objectKey = "widget-assets/org-{$orgId}/bot-{$botId}/{$uniqueFilename}";

    $storageBackend = 'local';
    if (R2StorageService::isConfigured()) {
        R2StorageService::putObject($objectKey, $webpBytes, 'image/webp', [
            'organization_id' => (string) $orgId,
            'bot_id' => (string) $botId,
            'asset_type' => $type,
        ]);
        $storageBackend = 'r2';
    } else {
        $dir = dirname(__DIR__, 4) . "/storage/uploads/widget/{$orgId}/{$botId}";
        if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
            throw new RuntimeException('Unable to create widget asset directory.');
        }
        $destPath = $dir . '/' . $uniqueFilename;
        if (file_put_contents($destPath, $webpBytes) === false) {
            throw new RuntimeException('Unable to write converted WebP asset.');
        }
        @chmod($destPath, 0640);
    }

    $assetUrl = "/api/widget/asset.php?bot_id={$botId}&type={$type}&file={$uniqueFilename}&v={$webpHash}";

    echo json_encode([
        'success' => true,
        'message' => 'Image converted to WebP and uploaded successfully.',
        'asset' => [
            'type' => $type,
            'filename' => $uniqueFilename,
            'mime_type' => 'image/webp',
            'size_bytes' => strlen($webpBytes),
            'storage' => $storageBackend,
            'url' => $assetUrl,
            'version' => $webpHash,
        ],
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Widget image upload error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage() ?: 'Image upload failed.']);
}
