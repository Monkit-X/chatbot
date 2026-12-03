<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Config\Config;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

try {
    $apiKey = trim((string) (Config::get('FIREBASE_API_KEY') ?? ''));
    $authDomain = trim((string) (Config::get('FIREBASE_AUTH_DOMAIN') ?? ''));
    $projectId = trim((string) (Config::get('FIREBASE_PROJECT_ID') ?? ''));
    $storageBucket = trim((string) (Config::get('FIREBASE_STORAGE_BUCKET') ?? ''));
    $messagingSenderId = trim((string) (Config::get('FIREBASE_MESSAGING_SENDER_ID') ?? ''));
    $appId = trim((string) (Config::get('FIREBASE_APP_ID') ?? ''));
    $measurementId = trim((string) (Config::get('FIREBASE_MEASUREMENT_ID') ?? ''));

    $resolvedAuthDomain = $authDomain !== '' ? $authDomain : ($projectId !== '' ? "{$projectId}.firebaseapp.com" : '');
    $resolvedStorageBucket = $storageBucket !== '' ? $storageBucket : ($projectId !== '' ? "{$projectId}.appspot.com" : '');
    $isConfigured = $apiKey !== '' && $projectId !== '' && $resolvedAuthDomain !== '';

    $clientConfig = [
        'apiKey' => $apiKey,
        'authDomain' => $resolvedAuthDomain,
        'projectId' => $projectId,
        'storageBucket' => $resolvedStorageBucket,
        'messagingSenderId' => $messagingSenderId,
        'appId' => $appId,
    ];
    if ($measurementId !== '') {
        $clientConfig['measurementId'] = $measurementId;
    }

    echo json_encode([
        'success' => true,
        'configured' => $isConfigured,
        'config' => $clientConfig,
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to retrieve authentication configuration'
    ]);
}

