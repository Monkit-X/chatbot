<?php
require_once __DIR__ . '/../app/Config/Config.php';
require_once __DIR__ . '/../app/Services/EmbeddingService.php';

$e = new EmbeddingService();
$t0 = microtime(true);
$v1 = $e->embed('What services do you provide?');
$time1 = microtime(true) - $t0;

$t1 = microtime(true);
$v2 = $e->embed('What services do you provide?');
$time2 = microtime(true) - $t1;

echo 'First call: ' . round($time1 * 1000, 2) . "ms\n";
echo 'Second call (cached): ' . round($time2 * 1000, 2) . "ms\n";
echo 'Match: ' . ($v1 === $v2 ? 'YES' : 'NO') . "\n";

