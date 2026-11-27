<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Security\CryptoService;

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "CLI access only.\n";
    exit(1);
}

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$checkOnly = in_array('--check', $args, true);

echo "====================================================\n";
echo "MONK IT X — IDEMPOTENT SECRET ENCRYPTION MIGRATION\n";
echo "====================================================\n";

if (!CryptoService::isConfigured()) {
    echo "[PAUSED] APP_ENCRYPTION_KEY is missing or invalid.\n";
    echo "         No database secrets were modified.\n";
    echo "         Set APP_ENCRYPTION_KEY (e.g. 'base64:' . base64_encode(random_bytes(32))) and re-run.\n";
    exit(2);
}

echo "Mode: " . ($checkOnly ? 'CHECK' : ($dryRun ? 'DRY RUN (no DB writes)' : 'LIVE ENCRYPT')) . "\n";

$secretSettingKeys = [
    'razorpay_key_secret',
    'razorpay_webhook_secret',
    'smtp_password',
    'slack_webhook_url',
];

$channelSecretFields = [
    'access_token',
    'bot_token',
    'verify_token',
    'secret_token',
    'app_secret',
];

$stats = [
    'system_settings' => ['scanned' => 0, 'encrypted' => 0, 'already_encrypted' => 0, 'skipped_empty' => 0],
    'channel_integrations' => ['scanned' => 0, 'encrypted' => 0, 'already_encrypted' => 0, 'skipped_empty' => 0],
    'webhooks' => ['scanned' => 0, 'encrypted' => 0, 'already_encrypted' => 0, 'skipped_empty' => 0],
];

try {
    $pdo = Database::getConnection();

    if (!$dryRun && !$checkOnly) {
        $pdo->beginTransaction();
    }

    // 1. system_settings sensitive keys
    $placeholders = implode(',', array_fill(0, count($secretSettingKeys), '?'));
    $stmtSettings = $pdo->prepare(
        "SELECT id, setting_key, setting_value, is_encrypted
         FROM system_settings
         WHERE setting_key IN ($placeholders)"
    );
    $stmtSettings->execute($secretSettingKeys);
    $settingRows = $stmtSettings->fetchAll(PDO::FETCH_ASSOC);

    $updSetting = $pdo->prepare('UPDATE system_settings SET setting_value = ?, is_encrypted = 1 WHERE id = ?');

    foreach ($settingRows as $row) {
        $stats['system_settings']['scanned']++;
        $val = (string) ($row['setting_value'] ?? '');

        if ($val === '') {
            $stats['system_settings']['skipped_empty']++;
            continue;
        }

        if (CryptoService::isEncrypted($val)) {
            $stats['system_settings']['already_encrypted']++;
            if (!$dryRun && !$checkOnly && (int) ($row['is_encrypted'] ?? 0) !== 1) {
                $pdo->prepare('UPDATE system_settings SET is_encrypted = 1 WHERE id = ?')->execute([(int) $row['id']]);
            }
            continue;
        }

        $stats['system_settings']['encrypted']++;
        if (!$dryRun && !$checkOnly) {
            $updSetting->execute([CryptoService::encrypt($val), (int) $row['id']]);
        }
    }

    // 2. channel_integrations (credentials JSON secret fields + webhook_secret column)
    $stmtChannels = $pdo->query('SELECT id, credentials, webhook_secret FROM channel_integrations');
    $channelRows = $stmtChannels->fetchAll(PDO::FETCH_ASSOC);
    $updChannel = $pdo->prepare('UPDATE channel_integrations SET credentials = ?, webhook_secret = ? WHERE id = ?');

    foreach ($channelRows as $row) {
        $stats['channel_integrations']['scanned']++;
        $credsRaw = (string) ($row['credentials'] ?? '');
        $webhookSecretRaw = $row['webhook_secret'] !== null ? (string) $row['webhook_secret'] : null;

        $rowNeedsEncrypt = false;
        $hasAnySecret = false;
        $alreadyEncryptedOnly = true;

        $credsDecoded = json_decode($credsRaw, true);
        if (is_array($credsDecoded)) {
            foreach ($channelSecretFields as $field) {
                if (!empty($credsDecoded[$field]) && is_string($credsDecoded[$field])) {
                    $hasAnySecret = true;
                    if (!CryptoService::isEncrypted($credsDecoded[$field])) {
                        $credsDecoded[$field] = CryptoService::encrypt($credsDecoded[$field]);
                        $rowNeedsEncrypt = true;
                        $alreadyEncryptedOnly = false;
                    }
                }
            }
        }

        if ($webhookSecretRaw !== null && $webhookSecretRaw !== '') {
            $hasAnySecret = true;
            if (!CryptoService::isEncrypted($webhookSecretRaw)) {
                $webhookSecretRaw = CryptoService::encrypt($webhookSecretRaw);
                $rowNeedsEncrypt = true;
                $alreadyEncryptedOnly = false;
            }
        }

        if (!$hasAnySecret) {
            $stats['channel_integrations']['skipped_empty']++;
            continue;
        }

        if ($rowNeedsEncrypt) {
            $stats['channel_integrations']['encrypted']++;
            if (!$dryRun && !$checkOnly) {
                $newCredsJson = is_array($credsDecoded)
                    ? json_encode($credsDecoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    : $credsRaw;
                $updChannel->execute([$newCredsJson, $webhookSecretRaw, (int) $row['id']]);
            }
        } elseif ($alreadyEncryptedOnly) {
            $stats['channel_integrations']['already_encrypted']++;
        }
    }

    // 3. webhooks.secret
    $stmtWebhooks = $pdo->query('SELECT id, secret FROM webhooks');
    $webhookRows = $stmtWebhooks->fetchAll(PDO::FETCH_ASSOC);
    $updWebhook = $pdo->prepare('UPDATE webhooks SET secret = ? WHERE id = ?');

    foreach ($webhookRows as $row) {
        $stats['webhooks']['scanned']++;
        $sec = (string) ($row['secret'] ?? '');

        if ($sec === '') {
            $stats['webhooks']['skipped_empty']++;
            continue;
        }

        if (CryptoService::isEncrypted($sec)) {
            $stats['webhooks']['already_encrypted']++;
            continue;
        }

        $stats['webhooks']['encrypted']++;
        if (!$dryRun && !$checkOnly) {
            $updWebhook->execute([CryptoService::encrypt($sec), (int) $row['id']]);
        }
    }

    if (!$dryRun && !$checkOnly && $pdo->inTransaction()) {
        $pdo->commit();
    }

    foreach ($stats as $table => $s) {
        printf(
            "%-22s | scanned=%d | to_encrypt/encrypted=%d | already_encrypted=%d | empty=%d\n",
            $table,
            $s['scanned'],
            $s['encrypted'],
            $s['already_encrypted'],
            $s['skipped_empty']
        );
    }

    echo "\n[OK] Secret encryption migration run completed.\n";
    exit(0);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "[ERROR] Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
