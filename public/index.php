<?php

declare(strict_types=1);

// Serve the static marketing homepage
if (file_exists(__DIR__ . '/index.html')) {
    readfile(__DIR__ . '/index.html');
    exit;
}

echo "Monk IT X AI Platform";