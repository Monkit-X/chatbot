<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\FirebaseAuthService;

function b64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function signTestJwt(array $header, array $payload, $privateKey): string
{
    $h = b64url(json_encode($header));
    $p = b64url(json_encode($payload));
    $sig = '';
    if (!openssl_sign("{$h}.{$p}", $sig, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Failed to sign test JWT');
    }
    return "{$h}.{$p}." . b64url($sig);
}

$passed = 0;
$total = 0;

function check(bool $cond, string $label): void
{
    global $passed, $total;
    $total++;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        echo "  [FAIL] {$label}\n";
        exit(1);
    }
}

echo "========================================================================\n";
echo "FIREBASE ID TOKEN CRYPTOGRAPHIC VERIFICATION & JWKS TESTS\n";
echo "========================================================================\n";

// 1. Generate ephemeral RSA-2048 X.509 certificate for unit verification of RS256 logic
$keyRes = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);
check($keyRes !== false, 'Generated ephemeral RSA-2048 keypair');

$csr = openssl_csr_new(['commonName' => 'firebase-test'], $keyRes);
$x509 = openssl_csr_sign($csr, null, $keyRes, 1);
$certPem = '';
openssl_x509_export($x509, $certPem);
check(str_contains($certPem, 'BEGIN CERTIFICATE'), 'Exported ephemeral X.509 certificate');

$kid = 'test-firebase-kid-001';
$certs = [$kid => $certPem];
$now = time();
$projectId = 'unit-test-firebase-project';

$baseClaims = [
    'iss' => "https://securetoken.google.com/{$projectId}",
    'aud' => $projectId,
    'auth_time' => $now - 30,
    'user_id' => 'firebase_uid_12345',
    'sub' => 'firebase_uid_12345',
    'iat' => $now - 10,
    'exp' => $now + 3600,
    'email' => 'verified.user@gmail.com',
    'email_verified' => true,
    'name' => 'Verified User',
    'picture' => 'https://lh3.googleusercontent.com/a/test',
    'firebase' => [
        'identities' => [
            'google.com' => ['109876543210987654321'],
            'email' => ['verified.user@gmail.com'],
        ],
        'sign_in_provider' => 'google.com',
    ],
];

// Test 1: Valid RS256 Firebase token passes
$validToken = signTestJwt(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid], $baseClaims, $keyRes);
$verified = FirebaseAuthService::verifyIdToken($validToken, $projectId, $certs, $now);
check($verified['email'] === 'verified.user@gmail.com', 'Valid RS256 Firebase ID token verified cleanly');
check($verified['firebase_uid'] === 'firebase_uid_12345', 'Extracted Firebase UID (sub)');
check($verified['google_sub'] === '109876543210987654321', 'Extracted Google provider identity sub');

// Helper for negative assertions
$expectFail = static function (callable $fn, string $label) {
    try {
        $fn();
        check(false, $label . ' (unexpectedly succeeded)');
    } catch (Throwable $e) {
        check(true, $label . " ({$e->getMessage()})");
    }
};

// Test 2: Tampered payload fails signature check
$parts = explode('.', $validToken);
$tamperedPayload = $baseClaims;
$tamperedPayload['email'] = 'attacker@gmail.com';
$tamperedToken = $parts[0] . '.' . b64url(json_encode($tamperedPayload)) . '.' . $parts[2];
$expectFail(fn() => FirebaseAuthService::verifyIdToken($tamperedToken, $projectId, $certs, $now), 'Tampered payload rejected');

// Test 3: alg=none rejected
$algNone = b64url(json_encode(['alg' => 'none', 'kid' => $kid])) . '.' . $parts[1] . '.' . $parts[2];
$expectFail(fn() => FirebaseAuthService::verifyIdToken($algNone, $projectId, $certs, $now), 'Algorithm alg=none rejected');

// Test 4: Wrong project audience rejected
$wrongAud = $baseClaims;
$wrongAud['aud'] = 'other-firebase-project';
$expectFail(fn() => FirebaseAuthService::verifyIdToken(signTestJwt(['alg' => 'RS256', 'kid' => $kid], $wrongAud, $keyRes), $projectId, $certs, $now), 'Wrong audience rejected');

// Test 5: Wrong issuer rejected
$wrongIss = $baseClaims;
$wrongIss['iss'] = 'https://accounts.google.com';
$expectFail(fn() => FirebaseAuthService::verifyIdToken(signTestJwt(['alg' => 'RS256', 'kid' => $kid], $wrongIss, $keyRes), $projectId, $certs, $now), 'Non-Firebase issuer rejected');

// Test 6: Expired token rejected
$expired = $baseClaims;
$expired['exp'] = $now - 300;
$expectFail(fn() => FirebaseAuthService::verifyIdToken(signTestJwt(['alg' => 'RS256', 'kid' => $kid], $expired, $keyRes), $projectId, $certs, $now), 'Expired Firebase token rejected');

// Test 7: Unverified email rejected
$unverified = $baseClaims;
$unverified['email_verified'] = false;
$expectFail(fn() => FirebaseAuthService::verifyIdToken(signTestJwt(['alg' => 'RS256', 'kid' => $kid], $unverified, $keyRes), $projectId, $certs, $now), 'Unverified email rejected');

// Test 8: Non-Google provider rejected
$nonGoogle = $baseClaims;
$nonGoogle['firebase']['sign_in_provider'] = 'password';
$expectFail(fn() => FirebaseAuthService::verifyIdToken(signTestJwt(['alg' => 'RS256', 'kid' => $kid], $nonGoogle, $keyRes), $projectId, $certs, $now), 'Non-Google Firebase provider rejected');

// Test 9: Unknown kid rejected
$expectFail(fn() => FirebaseAuthService::verifyIdToken(signTestJwt(['alg' => 'RS256', 'kid' => 'unknown-kid'], $baseClaims, $keyRes), $projectId, $certs, $now), 'Unknown kid rejected');

// Test 10: Live Google SecureToken X.509 certificates reachable & valid PEMs
$liveRaw = @file_get_contents(FirebaseAuthService::CERTS_URL);
$liveCerts = is_string($liveRaw) ? json_decode($liveRaw, true) : null;
check(is_array($liveCerts) && count($liveCerts) > 0, 'Live Google SecureToken X.509 certs endpoint returned keys (' . (is_array($liveCerts) ? count($liveCerts) : 0) . ')');
$firstPem = reset($liveCerts);
$pubKey = is_string($firstPem) ? openssl_pkey_get_public($firstPem) : false;
check($pubKey !== false, 'Live Google Firebase public certificate parses into valid OpenSSL key');

echo "\nRESULTS: {$passed}/{$total} PASSED\n";
