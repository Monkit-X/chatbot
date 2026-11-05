<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/RAGService.php';

$rag = new RAGService();
$docs = $rag->retrieve('What is your name?', 49, 5);
echo "Retrieved " . count($docs) . " docs for 'What is your name?' on Bot 49:\n";
foreach ($docs as $d) {
    echo "Score: " . $d['score'] . " | Text: " . substr(str_replace("\n", " ", $d['text']), 0, 100) . "\n";
}

