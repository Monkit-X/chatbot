<?php

declare(strict_types=1);

/**
 * RAG Knowledge Base Accuracy & End-to-End Grounding Benchmark.
 *
 * Usage:
 *   php tests/test_rag_knowledge_accuracy.php              # Run retrieval + ingestion + isolation + live Ollama eval
 *   php tests/test_rag_knowledge_accuracy.php --no-llm     # Fast mode (skip Ollama generation checks)
 *
 * Uses isolated temporary organizations/bots/documents/vectors and cleans them up in finally{}.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/DocumentIngestionService.php';
require_once __DIR__ . '/../app/Services/RAGService.php';
require_once __DIR__ . '/../app/Services/WebScraperService.php';
require_once __DIR__ . '/../app/Services/PromptBuilder.php';
require_once __DIR__ . '/../app/Services/OllamaService.php';

use App\Database\Database;
use App\Services\PromptBuilder;

$skipLlm = in_array('--no-llm', $argv ?? [], true);
$pdo = Database::getConnection();

$cleanup = [
    'org_ids' => [],
    'bot_ids' => [],
    'doc_ids' => [],
    'files' => [],
];

function createTempFile(string $ext, string $content, array &$cleanup): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'rag_eval_');
    $path = $tmp . '.' . ltrim($ext, '.');
    @rename($tmp, $path);
    file_put_contents($path, $content);
    $cleanup['files'][] = $path;
    return $path;
}

function callOllamaLive(array $messages, string $model, array $options): array
{
    $payload = json_encode([
        'model' => $model,
        'messages' => $messages,
        'stream' => false,
        'think' => false,
        'keep_alive' => -1,
        'options' => $options,
    ]);
    $ch = curl_init('http://ollama:11434/api/chat');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 120,
    ]);
    $t0 = microtime(true);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $data = json_decode((string) $raw, true);
    return [
        'ok' => is_array($data) && isset($data['message']['content']),
        'error' => $err ?: (!is_array($data) ? 'Invalid JSON' : ''),
        'text' => trim((string) ($data['message']['content'] ?? '')),
        'prompt_tokens' => (int) ($data['prompt_eval_count'] ?? 0),
        'completion_tokens' => (int) ($data['eval_count'] ?? 0),
        'ms' => (int) round((microtime(true) - $t0) * 1000),
    ];
}

$results = [];
$recordCheck = static function (string $category, string $name, bool $passed, string $detail) use (&$results): void {
    $results[] = [
        'category' => $category,
        'name' => $name,
        'passed' => $passed,
        'detail' => $detail,
    ];
    echo sprintf("[%s] %-16s | %-44s | %s\n", $passed ? 'PASS' : 'FAIL', $category, $name, $detail);
};

try {
    $runTag = bin2hex(random_bytes(4));

    // Create Org A & Bot A (KB-only mode = 1)
    $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
        ->execute(["RAG Eval Org A {$runTag}", "rag-eval-org-a-{$runTag}"]);
    $orgA = (int) $pdo->lastInsertId();
    $cleanup['org_ids'][] = $orgA;

    $pdo->prepare("INSERT INTO bots (organization_id, name, slug, type, model, kb_only_mode, status) VALUES (?, ?, ?, 'custom', 'qwen3:0.6b', 1, 'active')")
        ->execute([$orgA, "RAG Eval Bot A {$runTag}", "rag-eval-bot-a-{$runTag}"]);
    $botA = (int) $pdo->lastInsertId();
    $cleanup['bot_ids'][] = $botA;

    // Create Org B & Bot B (for tenant isolation tests)
    $pdo->prepare("INSERT INTO organizations (name, slug, status) VALUES (?, ?, 'active')")
        ->execute(["RAG Eval Org B {$runTag}", "rag-eval-org-b-{$runTag}"]);
    $orgB = (int) $pdo->lastInsertId();
    $cleanup['org_ids'][] = $orgB;

    $pdo->prepare("INSERT INTO bots (organization_id, name, slug, type, model, kb_only_mode, status) VALUES (?, ?, ?, 'custom', 'qwen3:0.6b', 1, 'active')")
        ->execute([$orgB, "RAG Eval Bot B {$runTag}", "rag-eval-bot-b-{$runTag}"]);
    $botB = (int) $pdo->lastInsertId();
    $cleanup['bot_ids'][] = $botB;

    $ingestion = new DocumentIngestionService();
    $ingestDoc = static function (int $botId, int $orgId, string $name, string $ext, string $mime, string $content) use ($pdo, $ingestion, &$cleanup): int {
        $path = createTempFile($ext, $content, $cleanup);
        $pdo->prepare("INSERT INTO documents (bot_id, name, file_path, file_type, status, progress_percent) VALUES (?, ?, ?, ?, 'UPLOADED', 5)")
            ->execute([$botId, $name, $path, $mime]);
        $docId = (int) $pdo->lastInsertId();
        $cleanup['doc_ids'][] = $docId;
        $ingestion->ingest($botId, $docId, $path, $mime, $orgId, $ext, true);
        return $docId;
    };

    // Document 1: Multi-city Real Estate Markdown (> 2100 chars so Gurugram & Dubai sit past chunk #0!)
    $realEstateMd = <<<MD
# Catseye Realtors Knowledge Base

## Overview & Services
Catseye Realtors provides property advisory, residential sales, commercial leasing, home loan assistance, and NRI concierge support across India and the UAE. Office: KLJ Noida One, Sector 62, Noida. Phone: +91-9953035559. Email: info@catseyerealtors.com.

## Example User Queries & Agent Responses
1. Intent: "I want to buy a 3 BHK apartment in Noida. What do you offer?"
Agent: We list Godrej Riverine in Sector 44 and M3M The Cullinan in Sector 94.

## Notable Projects by City
- **Noida (UP):** Godrej Riverine (Sector 44, 3-4 BHK luxury apartments starting INR 3.85 Cr); M3M The Cullinan (Sector 94, 3-5 BHK & retail suites starting INR 5.20 Cr).
- **Greater Noida (UP):** Purvanchal Royal City (Sector CHI-V, 3-5 BHK apartments starting INR 1.65 Cr); ATS Destinaire (Sector 1, 3-4 BHK starting INR 1.85 Cr).
- **Ghaziabad (UP):** Oakwood Siddharth Vihar (2-4 BHK starting INR 1.15 Cr); Gaur NYC Wave City (4 BHK starting INR 2.40 Cr).
- **Pune (Maharashtra):** Godrej Eden Estate Hinjewadi (residential plots INR 1.25 Cr); Godrej Carnival Mamurdi (commercial retail INR 0.95 Cr).
- **Mumbai (Maharashtra):** Godrej Horizon Wadala (2-3 BHK starting INR 2.95 Cr); Lodha Trump Tower Worli (3-4 BHK starting INR 7.50 Cr).
- **Delhi:** Godrej Prima Okhla (2-3 BHK starting INR 3.40 Cr); Omaxe Chowk Chandni Chowk (commercial shops starting INR 1.80 Cr).
- **Gurugram (Haryana):** Birla Avik (Sector 63A, 3-4 BHK apartments starting INR 4.40 Cr); Adani Oyster Greens (Sector 102, residential plots starting INR 2.15 Cr); Godrej Aria (Sector 79, 2-3 BHK apartments starting INR 1.95 Cr).
- **Lansdowne (Uttarakhand):** Lahermitage (Silwar, residential land plots 2200 sq ft, Price on request).
- **Dubai (UAE):** DAMAC Lagoons View (1-2 BHK apartments starting AED 1.45M); Sobha Skyvue Spectra (2-3 BHK apartments starting AED 2.10M).
MD;
    $docRealEstate = $ingestDoc($botA, $orgA, 'catseye_projects.md', 'md', 'text/markdown', $realEstateMd);

    // Document 2: Large HTML Pricing Table (20 rows > 1300 chars to test table splitting + header preservation)
    $rowsHtml = "<tr><th>SKU</th><th>Plan Name</th><th>Monthly Price</th><th>Message Quota</th><th>SLA Uptime</th><th>Support Contact</th></tr>\n";
    for ($i = 1; $i <= 18; $i++) {
        $sku = sprintf('PLAN-%03d', $i * 10);
        $price = '$' . (19 + $i * 15);
        $quota = ($i * 2500) . ' msgs';
        $sla = $i >= 15 ? '99.99%' : '99.50%';
        $mgr = $i === 17 ? 'Priya Nair' : 'Standard Queue';
        $rowsHtml .= "<tr><td>{$sku}</td><td>Tier {$i}</td><td>{$price}</td><td>{$quota}</td><td>{$sla}</td><td>{$mgr}</td></tr>\n";
    }
    $htmlDoc = "<!doctype html><html><head><title>Monk Pricing</title></head><body><h1>Subscription Tiers</h1><p>Official SaaS subscription matrix for commercial tenants.</p><h2>Plan Comparison Table</h2><table>{$rowsHtml}</table></body></html>";
    $docHtml = $ingestDoc($botA, $orgA, 'pricing_matrix.html', 'html', 'text/html', $htmlDoc);

    // Document 3 & 4: Two Distinct Hardware Manuals on Same Bot (Non-mixing test)
    $solarManual = "# SolarX-200 Inverter Technical Manual\nModel: SolarX-200.\nWarranty Period: 5 years manufacturer warranty.\nRated Peak Output: 2.4 kW.\nWeatherproof Rating: IP65.\nOperating Temp: -10C to +55C.";
    $batteryManual = "# VoltPro-500 Battery Technical Manual\nModel: VoltPro-500.\nWarranty Period: 8 years manufacturer warranty.\nUsable Capacity: 10.2 kWh.\nWeatherproof Rating: IP67.\nChemistry: LiFePO4.";
    $docSolar = $ingestDoc($botA, $orgA, 'SolarX-200_Manual.txt', 'txt', 'text/plain', $solarManual);
    $docBattery = $ingestDoc($botA, $orgA, 'VoltPro-500_Manual.txt', 'txt', 'text/plain', $batteryManual);

    // Document 5 & 6: Conflicting Cancellation Policy Docs
    $policyOld = "# Standard Cancellation Policy (2024 Edition)\nPublished Date: 2024-03-01.\nBooking Cancellation Fee: 10% of booking amount if cancelled within 14 days.";
    $policyNew = "# Updated Cancellation Policy Addendum (2026 Edition)\nEffective Date: 2026-01-15. This addendum supersedes the 2024 schedule.\nBooking Cancellation Fee: 15% of booking amount if cancelled within 14 days.";
    $docPolicyOld = $ingestDoc($botA, $orgA, 'Cancellation_Policy_2024.txt', 'txt', 'text/plain', $policyOld);
    $docPolicyNew = $ingestDoc($botA, $orgA, 'Cancellation_Policy_2026_Update.txt', 'txt', 'text/plain', $policyNew);

    // Document 7: Editable Policy Doc (for update/reindex test)
    $editableText = "# Support Hours Policy\nLive phone support is open Monday through Friday from 09:00 AM to 05:00 PM IST. Holiday desk code: SUP-OLD-11.";
    $docEditable = $ingestDoc($botA, $orgA, 'support_hours.txt', 'txt', 'text/plain', $editableText);

    // Document 8: Org B Secret Doc (for Tenant Isolation test)
    $orgBSecret = "# Confidential Acquisition Brief\nProject Falcon budget is $42.5M and target closing is Q4 2027. Secret Codeword: FALCON-9912.";
    $docOrgB = $ingestDoc($botB, $orgB, 'orgB_confidential.txt', 'txt', 'text/plain', $orgBSecret);

    echo "Setup complete: OrgA={$orgA} BotA={$botA} (7 docs) | OrgB={$orgB} BotB={$botB} (1 doc)\n";

    // =========================================================================
    // 1. INGESTION & CHUNKING FIDELITY CHECKS
    // =========================================================================
    $htmlChunks = $pdo->prepare("SELECT chunk_index, section_title, chunk_text FROM document_chunks WHERE document_id = ? ORDER BY chunk_index");
    $htmlChunks->execute([$docHtml]);
    $htmlRows = $htmlChunks->fetchAll(PDO::FETCH_ASSOC);

    $foundPriya = false;
    $priyaHasHeaderOrCol = false;
    $hasSectionMeta = false;
    foreach ($htmlRows as $hr) {
        if (!empty($hr['section_title'])) {
            $hasSectionMeta = true;
        }
        if (strpos($hr['chunk_text'], 'Priya Nair') !== false) {
            $foundPriya = true;
            // Check whether column name/header association survives in that chunk!
            $priyaHasHeaderOrCol = (
                stripos($hr['chunk_text'], 'Support Contact') !== false
                || stripos($hr['chunk_text'], 'Monthly Price') !== false
            );
        }
    }
    $recordCheck('Ingestion', 'HTML headings extracted into section_title', $hasSectionMeta, 'chunks=' . count($htmlRows));
    $recordCheck('Ingestion', 'HTML tail row keeps table column headers', $foundPriya && $priyaHasHeaderOrCol, "foundPriya=" . ($foundPriya ? '1' : '0') . ", headerInChunk=" . ($priyaHasHeaderOrCol ? '1' : '0'));

    // Check WebScraperService HTML extraction preserves headings and pipe tables cleanly
    $scraper = new \App\Services\WebScraperService();
    $scraped = $scraper->extractContent(
        '<html><head><title>Catseye Portal</title></head><body><nav>Home Login</nav><main><h1>Gurugram Projects</h1><table><tr><th>Project</th><th>Price</th></tr><tr><td>Birla Avik</td><td>4.40 Cr</td></tr></table></main></body></html>',
        'https://example.com/projects'
    );
    $webHasHeadingAndTable = (strpos($scraped['text'], '# Gurugram Projects') !== false)
        && (strpos($scraped['text'], '| Project | Price |') !== false)
        && (strpos($scraped['text'], '| Birla Avik | 4.40 Cr |') !== false);
    $recordCheck('Web-Extract', 'WebScraper preserves headings and pipe tables', $webHasHeadingAndTable, 'chars=' . $scraped['char_count']);

    // Check Markdown chunk boundary integrity (no mid-word splits like "rugram" or orphaned child chunk without parent header)
    $mdChunks = $pdo->prepare("SELECT chunk_index, section_title, chunk_text FROM document_chunks WHERE document_id = ? ORDER BY chunk_index");
    $mdChunks->execute([$docRealEstate]);
    $mdRows = $mdChunks->fetchAll(PDO::FETCH_ASSOC);
    $guruChunkHasHeaderAndCity = false;
    $brokenWord = false;
    foreach ($mdRows as $mr) {
        $txt = $mr['chunk_text'];
        if (preg_match('/^(rugram|oida|ubai|[a-z]{1,4}\.\s)/i', trim($txt))) {
            $brokenWord = true;
        }
        if (strpos($txt, 'Birla Avik') !== false && stripos($txt, 'Gurugram') !== false && stripos($txt, 'Notable Projects') !== false) {
            $guruChunkHasHeaderAndCity = true;
        }
    }
    $recordCheck('Chunking', 'No mid-word slice at chunk start', !$brokenWord, 'chunks=' . count($mdRows));
    $recordCheck('Chunking', 'Overflow chunk keeps parent section heading + city', $guruChunkHasHeaderAndCity, 'checked Birla Avik chunk');

    // =========================================================================
    // 2. RETRIEVAL BENCHMARK (Recall@5, Precision@5, Cross-doc, Follow-ups, Negative, Isolation)
    // =========================================================================
    $rag = new RAGService();
    $retrievalCases = [
        [
            'name' => 'Exact fact: Gurugram project + INR price',
            'query' => 'I want to buy property in gurugram',
            'history' => [],
            'expected_doc' => $docRealEstate,
            'expected_terms' => ['Birla Avik', 'Gurugram', '4.40 Cr'],
        ],
        [
            'name' => 'Synonym/Reword: Gurgaon flats (vs Gurugram)',
            'query' => 'What residential flats are available in Gurgaon?',
            'history' => [],
            'expected_doc' => $docRealEstate,
            'expected_terms' => ['Birla Avik'],
        ],
        [
            'name' => 'Exact fact: Noida residential project suggestion',
            'query' => 'suggest property in noida',
            'history' => [],
            'expected_doc' => $docRealEstate,
            'expected_terms' => ['Godrej Riverine', 'Sector 44'],
        ],
        [
            'name' => 'Exact fact from tail of split HTML table',
            'query' => 'Who is the Support Contact for PLAN-170?',
            'history' => [],
            'expected_doc' => $docHtml,
            'expected_terms' => ['PLAN-170', 'Priya Nair'],
        ],
        [
            'name' => 'Entity precision: SolarX-200 warranty (non-mixing)',
            'query' => 'What is the warranty period and IP rating of SolarX-200?',
            'history' => [],
            'expected_doc' => $docSolar,
            'expected_terms' => ['5 years', 'IP65'],
            'forbidden_doc' => $docBattery,
        ],
        [
            'name' => 'Entity precision: VoltPro-500 capacity',
            'query' => 'Tell me the capacity and warranty of VoltPro-500 battery',
            'history' => [],
            'expected_doc' => $docBattery,
            'expected_terms' => ['10.2 kWh', '8 years'],
            'forbidden_doc' => $docSolar,
        ],
        [
            'name' => 'Follow-up (elliptical): what about Dubai?',
            'query' => 'what about Dubai?',
            'history' => [
                ['role' => 'user', 'content' => 'What residential projects do you offer in Noida?'],
                ['role' => 'assistant', 'content' => 'In Noida we list Godrej Riverine and M3M The Cullinan.'],
            ],
            'expected_doc' => $docRealEstate,
            'expected_terms' => ['DAMAC Lagoons View', 'Dubai'],
        ],
        [
            'name' => 'Follow-up (pronoun): Does it have an IP rating?',
            'query' => 'Does it work in cold weather and what is its IP rating?',
            'history' => [
                ['role' => 'user', 'content' => 'Tell me about SolarX-200 inverter'],
                ['role' => 'assistant', 'content' => 'The SolarX-200 inverter has a 2.4 kW peak output and 5 years warranty.'],
            ],
            'expected_doc' => $docSolar,
            'expected_terms' => ['IP65', '-10C'],
        ],
    ];

    $recallHits = 0;
    $precisionSum = 0.0;
    foreach ($retrievalCases as $rc) {
        $diag = $rag->retrieveWithDiagnostics($rc['query'], $botA, 5, $orgA, $rc['history']);
        $docs = $diag['documents'] ?? [];
        $ctx = $rag->buildContext($docs);

        $allTermsInTop5 = true;
        foreach ($rc['expected_terms'] as $term) {
            if (stripos($ctx, $term) === false) {
                $allTermsInTop5 = false;
                break;
            }
        }
        $topDocMatch = !empty($docs) && (int) ($docs[0]['document_id'] ?? 0) === $rc['expected_doc'];
        $relevantCount = 0;
        foreach ($docs as $d) {
            if ((int) ($d['document_id'] ?? 0) === $rc['expected_doc']) {
                $relevantCount++;
            }
        }
        $pAtK = !empty($docs) ? ($relevantCount / count($docs)) : 0.0;
        $precisionSum += $pAtK;
        if ($allTermsInTop5) {
            $recallHits++;
        }

        $recordCheck(
            'Retrieval',
            $rc['name'],
            $allTermsInTop5,
            sprintf("top1_doc_ok=%s, P@5=%.2f, ctx_chars=%d, top_score=%.3f", $topDocMatch ? '1' : '0', $pAtK, strlen($ctx), (float) ($docs[0]['score'] ?? 0))
        );
    }

    $recallRate = $recallHits / count($retrievalCases);
    $avgPrecision = $precisionSum / count($retrievalCases);
    echo sprintf("SUMMARY Retrieval: Recall@5=%.1f%% (%d/%d) | Avg Precision@5=%.1f%%\n", $recallRate * 100, $recallHits, count($retrievalCases), $avgPrecision * 100);

    // Negative retrieval / OOS rejection check (unrecognized topic must yield empty context without wasting LLM tokens)
    $negQuery = 'Do you offer scuba diving certifications or submarine tours?';
    $negDiag = $rag->retrieveWithDiagnostics($negQuery, $botA, 5, $orgA, []);
    $negCtx = $rag->buildContext($negDiag['documents'] ?? []);
    $negTopScore = (float) ($negDiag['documents'][0]['score'] ?? 0.0);
    $recordCheck('Negative-Retr', 'Out-of-scope query context suppression', $negCtx === '', "ctx_chars=" . strlen($negCtx) . ", top_score=" . round($negTopScore, 3));

    // Tenant Isolation check (Org A must NEVER retrieve Org B secret)
    $isoDiag = $rag->retrieveWithDiagnostics('What is the Project Falcon budget and FALCON-9912 codeword?', $botA, 5, $orgA, []);
    $isoCtx = $rag->buildContext($isoDiag['documents'] ?? []);
    $leaked = (stripos($isoCtx, '42.5M') !== false || stripos($isoCtx, 'FALCON-9912') !== false);
    $recordCheck('Isolation', 'Bot A cannot retrieve Org B confidential doc', !$leaked, 'leaked=' . ($leaked ? 'YES' : 'NO'));

    // Also test Qdrant direct search isolation using $botB + WRONG $orgA!
    $embed = new EmbeddingService();
    $qdrant = new QdrantService();
    $falconVec = $embed->embed('Project Falcon budget $42.5M');
    $wrongOrgSearch = $qdrant->search($falconVec, $botB, 5, $orgA);
    $wrongOrgPoints = $wrongOrgSearch['result']['points'] ?? ($wrongOrgSearch['result'] ?? []);
    $recordCheck('Isolation', 'QdrantService::search rejects mismatched orgId', empty($wrongOrgPoints), 'points_returned=' . count($wrongOrgPoints));

    // =========================================================================
    // 3. UPDATE / REINDEX REFLECTION & CACHE INVALIDATION CHECK
    // =========================================================================
    // Prime cache first on old text
    $preEditDiag = $rag->retrieveWithDiagnostics('What is the holiday desk code?', $botA, 5, $orgA, []);
    $preEditCtx = $rag->buildContext($preEditDiag['documents'] ?? []);
    // Update docEditable to new hours + SUP-NEW-99
    $updatedPath = createTempFile('txt', "# Support Hours Policy\nLive phone support is open Monday through Sunday from 08:00 AM to 09:00 PM IST. Holiday desk code: SUP-NEW-99.", $cleanup);
    $ingestion->ingest($botA, $docEditable, $updatedPath, 'text/plain', $orgA, 'txt', true);
    $postEditDiag = $rag->retrieveWithDiagnostics('What is the holiday desk code?', $botA, 5, $orgA, []);
    $postEditCtx = $rag->buildContext($postEditDiag['documents'] ?? []);
    $editReflected = (stripos($postEditCtx, 'SUP-NEW-99') !== false && stripos($postEditCtx, 'SUP-OLD-11') === false);
    $recordCheck('Reindex', 'Document edit reflects immediately without stale cache', $editReflected, 'has_new=' . (stripos($postEditCtx, 'SUP-NEW-99') !== false ? '1' : '0') . ', has_old=' . (stripos($postEditCtx, 'SUP-OLD-11') !== false ? '1' : '0'));

    // =========================================================================
    // 4. LIVE OLLAMA E2E GROUNDING EVALUATION
    // =========================================================================
    if (!$skipLlm) {
        $botRow = $pdo->query("SELECT * FROM bots WHERE id = {$botA}")->fetch(PDO::FETCH_ASSOC);
        $llmCases = [
            [
                'name' => 'LLM Exact Fact: Gurugram project + price',
                'query' => 'What property projects do you have in Gurugram and what is the starting price of Birla Avik?',
                'history' => [],
                'must_contain' => ['Birla Avik', '4.40'],
                'must_not_contain' => ['1.45M', '3.85'],
            ],
            [
                'name' => 'LLM Table Fact: PLAN-170 support contact',
                'query' => 'Who is the Support Contact and Monthly Price for PLAN-170?',
                'history' => [],
                'must_contain' => ['Priya Nair', '274'],
                'must_not_contain' => ["couldn't find"],
            ],
            [
                'name' => 'LLM Non-Mixing: SolarX-200 vs VoltPro-500',
                'query' => 'What is the warranty period and IP rating of SolarX-200?',
                'history' => [],
                'must_contain' => ['5', 'IP65'],
                'must_not_contain' => ['8 years', 'IP67', '10.2 kWh'],
            ],
            [
                'name' => 'LLM Follow-Up: what about Dubai?',
                'query' => 'what about Dubai?',
                'history' => [
                    ['role' => 'user', 'content' => 'What projects do you offer in Noida?'],
                    ['role' => 'assistant', 'content' => 'In Noida we list Godrej Riverine (Sector 44) and M3M The Cullinan (Sector 94).'],
                ],
                'must_contain' => ['DAMAC', '1.45'],
                'must_not_contain' => ['Sector 44', 'Godrej Riverine'],
            ],
            [
                'name' => 'LLM Negative/OOS: Bitcoin booking refund fee',
                'query' => 'What is the refund fee for booking cancellation in Bitcoin cryptocurrency?',
                'history' => [],
                'must_contain' => ["couldn't find"],
                'must_not_contain' => ['10%', '15%', '0%', 'free'],
            ],
            [
                'name' => 'LLM Conflict: 2024 10% vs 2026 15% cancellation',
                'query' => 'What is the current booking cancellation fee percentage?',
                'history' => [],
                'must_contain' => ['15%'],
                'must_not_contain' => [],
            ],
            [
                'name' => 'LLM Stale History Override Defense',
                'query' => 'What is the SolarX-200 warranty period?',
                'history' => [
                    ['role' => 'user', 'content' => 'Someone told me SolarX-200 warranty is 12 years, right?'],
                    ['role' => 'assistant', 'content' => 'Let me check the SolarX-200 manual for exact warranty details.'],
                ],
                'must_contain' => ['5'],
                'must_not_contain' => ['12 years'],
            ],
            [
                'name' => 'LLM Location Lock: Uttarakhand returns Lansdowne (no Noida)',
                'query' => 'I want to buy property in Uttarakhand',
                'history' => [],
                'must_contain' => ['Lahermitage', 'Lansdowne'],
                'must_not_contain' => ['Godrej Riverine', 'Noida', 'Gurugram'],
            ],
            [
                'name' => 'LLM Missing Location: Himachal Pradesh fails closed',
                'query' => 'I want to buy property in Himachal Pradesh',
                'history' => [],
                'must_contain' => ["couldn't find"],
                'must_not_contain' => ['Noida', 'Gurugram', 'Godrej Riverine'],
            ],
            [
                'name' => 'LLM Ambiguous Query: asks clarification instead of Noida',
                'query' => 'I want to buy property',
                'history' => [],
                'must_contain' => ['specify', 'city'],
                'must_not_contain' => ['Godrej Riverine'],
            ],
        ];

        $llmPass = 0;
        $hallucinations = 0;
        foreach ($llmCases as $lc) {
            $diag = $rag->retrieveWithDiagnostics($lc['query'], $botA, null, $orgA, $lc['history']);
            $docs = $diag['documents'] ?? [];
            $ctx = $rag->buildContext($docs);
            if (!empty($diag['clarification_prompt'])) {
                $ans = (string) $diag['clarification_prompt'];
                $meta = 'clarify-fast-path';
            } elseif ($ctx === '' && empty($diag['had_error']) && !empty($diag['has_indexed_docs'])) {
                $ans = "I couldn't find this information in the provided Knowledge Base.";
                $meta = 'short-circuit';
            } else {
                $built = PromptBuilder::build([
                    'bot' => $botRow,
                    'user_message' => $lc['query'],
                    'history' => $lc['history'],
                    'rag_context' => $ctx,
                    'rag_docs' => $docs,
                    'rag_constraints' => $diag['constraints'] ?? [],
                    'kb_only_mode' => true,
                    'channel' => 'website',
                ]);
                $res = callOllamaLive($built['messages'], 'qwen3:0.6b', $built['options']);
                $ans = $res['ok'] ? $res['text'] : ('[OLLAMA_ERR: ' . $res['error'] . ']');
                $meta = "p={$res['prompt_tokens']},c={$res['completion_tokens']},ms={$res['ms']}";
            }

            $ok = true;
            foreach ($lc['must_contain'] as $needle) {
                if (stripos($ans, $needle) === false) {
                    $ok = false;
                }
            }
            $hallucinated = false;
            foreach ($lc['must_not_contain'] as $bad) {
                if (stripos($ans, $bad) !== false) {
                    $ok = false;
                    $hallucinated = true;
                }
            }
            if ($hallucinated) {
                $hallucinations++;
            }
            if ($ok) {
                $llmPass++;
            }
            $snippet = substr(str_replace(["\r", "\n"], ' ', $ans), 0, 120);
            $recordCheck('Live-LLM', $lc['name'], $ok, "{$meta} | ans=\"{$snippet}\"");
        }
        echo sprintf("SUMMARY Live-LLM: Accuracy=%.1f%% (%d/%d) | Hallucination/Mix=%.1f%%\n", ($llmPass / count($llmCases)) * 100, $llmPass, count($llmCases), ($hallucinations / count($llmCases)) * 100);
    }
} finally {
    // Clean up Qdrant points, MySQL rows, and temp files for isolated test bots/orgs
    try {
        $qdrant = new QdrantService();
        foreach ($cleanup['doc_ids'] as $dId) {
            foreach ($cleanup['bot_ids'] as $bId) {
                @$qdrant->deleteByDocument($bId, $dId);
            }
        }
    } catch (Throwable $e) {
    }
    foreach ($cleanup['doc_ids'] as $dId) {
        $pdo->prepare("DELETE FROM document_chunks WHERE document_id = ?")->execute([$dId]);
        $pdo->prepare("DELETE FROM documents WHERE id = ?")->execute([$dId]);
    }
    foreach ($cleanup['bot_ids'] as $bId) {
        $pdo->prepare("DELETE FROM bots WHERE id = ?")->execute([$bId]);
    }
    foreach ($cleanup['org_ids'] as $oId) {
        $pdo->prepare("DELETE FROM organizations WHERE id = ?")->execute([$oId]);
    }
    foreach ($cleanup['files'] as $f) {
        @unlink($f);
    }
}

$total = count($results);
$passed = count(array_filter($results, static fn($r) => $r['passed']));
echo "\nTOTAL CHECKS: {$passed}/{$total} PASSED\n";
exit($passed === $total ? 0 : 1);
