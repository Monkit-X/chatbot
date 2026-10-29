<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Config\Config;

header('Content-Type: application/json; charset=utf-8');

try {
    $apiKey = Config::get('FIREBASE_API_KEY');
    $authDomain = Config::get('FIREBASE_AUTH_DOMAIN');
    $projectId = Config::get('FIREBASE_PROJECT_ID');
    $storageBucket = Config::get('FIREBASE_STORAGE_BUCKET');
    $messagingSenderId = Config::get('FIREBASE_MESSAGING_SENDER_ID');
    $appId = Config::get('FIREBASE_APP_ID');

    $isConfigured = !empty($apiKey) && !empty($projectId);

    echo json_encode([
        'success' => true,
        'configured' => $isConfigured,
        'config' => [
            'apiKey' => (string) ($apiKey ?? ''),
            'authDomain' => (string) ($authDomain ?? ($projectId ? "{$projectId}.firebaseapp.com" : '')),
            'projectId' => (string) ($projectId ?? ''),
            'storageBucket' => (string) ($storageBucket ?? ($projectId ? "{$projectId}.appspot.com" : '')),
            'messagingSenderId' => (string) ($messagingSenderId ?? ''),
            'appId' => (string) ($appId ?? '')
        ]
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to retrieve authentication configuration'
    ]);
}

