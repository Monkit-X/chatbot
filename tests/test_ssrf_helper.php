<?php
require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\WebhookService;

$tests = [
    'ipv6_loopback' => 'http://[::1]:8080/wh',
    'ipv4_mapped_ipv6' => 'http://[::ffff:127.0.0.1]:8080/wh',
    'internal_container' => 'http://mysql:3306/endpoint',
    'cloud_metadata' => 'http://169.254.169.254/latest/meta-data',
    'cgnat_range' => 'http://100.64.0.1/wh',
    'public_domain' => 'https://api.github.com'
];

$results = [];
foreach ($tests as $key => $url) {
    $err = null;
    $ip = null;
    $safe = WebhookService::isSafeUrl($url, $err, $ip);
    $results[$key] = ['safe' => $safe, 'err' => $err, 'ip' => $ip];
}

$scraper = new App\Services\WebScraperService();
try {
    $scIp = null;
    $scraper->validateUrl('https://example.com', $scIp);
    $results['scraper_example_com'] = ['safe' => true, 'ip' => $scIp];
} catch (Throwable $e) {
    $results['scraper_example_com'] = ['safe' => false, 'err' => $e->getMessage()];
}

echo json_encode($results);
