<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/RAGService.php';

$rag = new RAGService();
$queries = [
    'What is your name?',
    'Who are you?',
    'What is server.js?',
    'Tell me about App.jsx',
    'What services do you provide?',
    'Where is Navbar located?'
];

foreach ($queries as $q) {
    echo "=== Query: $q ===\n";
    $docs = $rag->retrieve($q, 49, 3);
    foreach ($docs as $d) {
        echo "  Score: " . round($d['score'], 4) . " | Text: " . substr(str_replace("\n", " ", $d['text']), 0, 70) . "\n";
    }
}

