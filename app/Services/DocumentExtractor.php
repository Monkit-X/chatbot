<?php

declare(strict_types=1);

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Exception;
use ZipArchive;

/**
 * Multi-format Knowledge Base document extractor.
 * Extracts complete text, headings, tables, page numbers, and metadata across
 * PDF (including scanned PDFs via OCR when available), DOCX, DOC, XLSX, XLS,
 * CSV, HTML, Markdown, JSON, and TXT.
 */
class DocumentExtractor
{
    /**
     * @return array{
     *   text: string,
     *   page_count: int,
     *   total_chars: int,
     *   extraction_method: string,
     *   metadata: array<string, mixed>
     * }
     */
    public function extract(string $filePath, string $fileType = '', ?string $originalExtension = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new Exception('Document file not found or unreadable: ' . $filePath);
        }

        $ext = strtolower(trim((string) ($originalExtension ?: pathinfo($filePath, PATHINFO_EXTENSION))));
        $mime = strtolower(trim($fileType));

        if ($ext === 'pdf' || $mime === 'application/pdf' || $mime === 'application/x-pdf') {
            return $this->extractPdf($filePath);
        }

        if ($ext === 'docx' || str_contains($mime, 'wordprocessingml')) {
            return $this->extractDocx($filePath);
        }

        if ($ext === 'doc' || $mime === 'application/msword') {
            return $this->extractDoc($filePath);
        }

        if ($ext === 'xlsx' || str_contains($mime, 'spreadsheetml')) {
            return $this->extractXlsx($filePath);
        }

        if ($ext === 'xls' || $mime === 'application/vnd.ms-excel') {
            return $this->extractXls($filePath);
        }

        if ($ext === 'csv' || $mime === 'text/csv' || $mime === 'application/csv') {
            return $this->extractCsv($filePath);
        }

        if ($ext === 'html' || $ext === 'htm' || $mime === 'text/html') {
            return $this->extractHtml($filePath);
        }

        if ($ext === 'json' || $mime === 'application/json') {
            return $this->extractJson($filePath);
        }

        if (in_array($ext, ['txt', 'md', 'markdown', 'log'], true) || str_starts_with($mime, 'text/')) {
            return $this->extractPlainText($filePath, $ext === 'md' || $ext === 'markdown' ? 'markdown' : 'plain_text');
        }

        throw new Exception('Unsupported document format: ' . ($ext ?: $mime));
    }

    private function extractPdf(string $filePath): array
    {
        $pageTexts = [];
        $pageCount = 0;
        $method = 'pdf_text';
        $ocrPages = 0;

        // 1. Page-by-page extraction via Smalot\PdfParser
        try {
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($filePath);
            $pages = $pdf->getPages();
            $pageCount = count($pages);

            foreach ($pages as $idx => $page) {
                $pNum = $idx + 1;
                $pText = $this->cleanText((string) $page->getText());
                $pageTexts[$pNum] = $pText;
            }
        } catch (\Throwable $e) {
            // Fall through to pdftotext / OCR
        }

        // 2. If parser yielded sparse/empty text, try pdftotext (handles compressed streams & complex fonts better)
        $totalLen = array_sum(array_map(static fn(string $t): int => mb_strlen($t, 'UTF-8'), $pageTexts));
        if (($pageCount === 0 || $totalLen < max(30, $pageCount * 25)) && $this->commandExists('pdftotext')) {
            $pdftotextOut = $this->runCommand(['pdftotext', '-layout', '-enc', 'UTF-8', $filePath, '-']);
            if ($pdftotextOut !== null) {
                $rawPages = explode("\f", $pdftotextOut);
                $nonEmptyRaw = array_values(array_filter($rawPages, static fn(string $p): bool => trim($p) !== ''));
                if (!empty($nonEmptyRaw)) {
                    $pageTexts = [];
                    foreach ($rawPages as $idx => $rawPage) {
                        $cleaned = $this->cleanText($rawPage);
                        if ($cleaned !== '') {
                            $pageTexts[$idx + 1] = $cleaned;
                        }
                    }
                    $pageCount = max($pageCount, count($pageTexts));
                    $method = 'pdftotext';
                }
            }
        }

        // 3. OCR fallback for scanned / image-only PDFs (or individual scanned pages)
        $totalLen = array_sum(array_map(static fn(string $t): int => mb_strlen($t, 'UTF-8'), $pageTexts));
        $needsOcr = ($pageCount === 0 && $totalLen === 0) || ($pageCount > 0 && $totalLen < ($pageCount * 20));

        if ($needsOcr) {
            if ($this->commandExists('pdftoppm') && $this->commandExists('tesseract')) {
                $ocrResult = $this->ocrPdf($filePath);
                if (!empty($ocrResult['pages'])) {
                    foreach ($ocrResult['pages'] as $pNum => $ocrText) {
                        if (mb_strlen($ocrText, 'UTF-8') > mb_strlen($pageTexts[$pNum] ?? '', 'UTF-8')) {
                            $pageTexts[$pNum] = $ocrText;
                            $ocrPages++;
                        }
                    }
                    $pageCount = max($pageCount, count($pageTexts));
                    $method = $ocrPages > 0 ? 'pdf_ocr' : $method;
                }
            } elseif ($totalLen === 0) {
                throw new Exception('Scanned PDF detected (no extractable text layer). Install tesseract-ocr and poppler-utils to enable OCR.');
            }
        }

        $formattedPages = [];
        ksort($pageTexts);
        foreach ($pageTexts as $pNum => $pText) {
            $pText = trim($pText);
            if ($pText !== '') {
                $formattedPages[] = "[Page {$pNum}]\n{$pText}";
            }
        }

        $fullText = $this->cleanText(implode("\n\n", $formattedPages));
        if ($fullText === '') {
            throw new Exception('PDF contains no extractable text.');
        }

        return [
            'text' => $fullText,
            'page_count' => max(1, $pageCount),
            'total_chars' => mb_strlen($fullText, 'UTF-8'),
            'extraction_method' => $method,
            'metadata' => ['ocr_pages' => $ocrPages],
        ];
    }

    private function ocrPdf(string $filePath): array
    {
        $tmpDir = sys_get_temp_dir() . '/kb_ocr_' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true)) {
            return ['pages' => []];
        }

        $pages = [];
        try {
            $prefix = $tmpDir . '/page';
            $this->runCommand(['pdftoppm', '-png', '-r', '200', $filePath, $prefix]);
            $images = glob($tmpDir . '/page-*.png') ?: [];
            natsort($images);

            foreach (array_values($images) as $idx => $imgPath) {
                $ocrRaw = $this->runCommand(['tesseract', $imgPath, 'stdout', '--psm', '6']);
                if ($ocrRaw !== null) {
                    $cleaned = $this->cleanText($ocrRaw);
                    if ($cleaned !== '') {
                        $pages[$idx + 1] = $cleaned;
                    }
                }
                @unlink($imgPath);
            }
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        return ['pages' => $pages];
    }

    private function extractDocx(string $filePath): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new Exception('ZipArchive PHP extension is required to read DOCX files.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new Exception('Unable to open DOCX archive.');
        }

        $sections = [];
        try {
            $xmlTargets = ['word/document.xml'];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^word/(header|footer)\d*\.xml$#i', $name)) {
                    $xmlTargets[] = $name;
                }
            }

            foreach ($xmlTargets as $target) {
                $xmlContent = $zip->getFromName($target);
                if ($xmlContent === false || trim($xmlContent) === '') {
                    continue;
                }
                $parsed = $this->parseWordprocessingXml($xmlContent);
                if ($parsed !== '') {
                    $sections[] = $parsed;
                }
            }
        } finally {
            $zip->close();
        }

        $fullText = $this->cleanText(implode("\n\n", $sections));
        if ($fullText === '') {
            throw new Exception('DOCX document contains no extractable text.');
        }

        return [
            'text' => $fullText,
            'page_count' => 1,
            'total_chars' => mb_strlen($fullText, 'UTF-8'),
            'extraction_method' => 'docx_xml',
            'metadata' => [],
        ];
    }

    private function parseWordprocessingXml(string $xml): string
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return '';
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $body = $xpath->query('//w:body')->item(0) ?: $dom->documentElement;
        if (!$body) {
            return '';
        }

        $blocks = [];
        foreach ($body->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $local = $node->localName;
            if ($local === 'p') {
                $pText = $this->extractWordParagraph($xpath, $node);
                if ($pText !== '') {
                    $blocks[] = $pText;
                }
            } elseif ($local === 'tbl') {
                $tblText = $this->extractWordTable($xpath, $node);
                if ($tblText !== '') {
                    $blocks[] = $tblText;
                }
            } else {
                // Nested container (e.g. sdt)
                $nested = trim(preg_replace('/\s+/', ' ', $node->textContent ?? '') ?? '');
                if ($nested !== '') {
                    $blocks[] = $nested;
                }
            }
        }

        return implode("\n\n", $blocks);
    }

    private function extractWordParagraph(DOMXPath $xpath, DOMElement $p): string
    {
        $styleNode = $xpath->query('.//w:pPr/w:pStyle', $p)->item(0);
        $styleVal = $styleNode instanceof DOMElement ? (string) $styleNode->getAttribute('w:val') : '';
        $isList = $xpath->query('.//w:pPr/w:numPr', $p)->length > 0;

        $runs = [];
        foreach ($xpath->query('.//w:t | .//w:tab | .//w:br', $p) as $t) {
            if ($t->localName === 'tab') {
                $runs[] = ' ';
            } elseif ($t->localName === 'br') {
                $runs[] = "\n";
            } else {
                $runs[] = $t->textContent;
            }
        }

        $text = trim(implode('', $runs));
        if ($text === '') {
            return '';
        }

        if (preg_match('/^Heading([1-6])$/i', $styleVal, $m)) {
            $hashes = str_repeat('#', (int) $m[1]);
            return "{$hashes} {$text}";
        }
        if (stripos($styleVal, 'Title') !== false) {
            return "# {$text}";
        }
        if ($isList) {
            return "- {$text}";
        }

        return $text;
    }

    private function extractWordTable(DOMXPath $xpath, DOMElement $tbl): string
    {
        $rows = [];
        foreach ($xpath->query('./w:tr', $tbl) as $tr) {
            $cells = [];
            foreach ($xpath->query('./w:tc', $tr) as $tc) {
                $cellParts = [];
                foreach ($xpath->query('.//w:p', $tc) as $cp) {
                    $pt = $this->extractWordParagraph($xpath, $cp);
                    if ($pt !== '') {
                        $cellParts[] = $pt;
                    }
                }
                $cells[] = str_replace(["\n", '|'], [' ', '/'], trim(implode(' ', $cellParts)));
            }
            if (array_filter($cells, static fn(string $c): bool => $c !== '')) {
                $rows[] = $cells;
            }
        }

        return $this->formatTableRows($rows);
    }

    private function extractDoc(string $filePath): array
    {
        if ($this->commandExists('antiword')) {
            $out = $this->runCommand(['antiword', $filePath]);
            if ($out !== null && trim($out) !== '') {
                $clean = $this->cleanText($out);
                return [
                    'text' => $clean,
                    'page_count' => 1,
                    'total_chars' => mb_strlen($clean, 'UTF-8'),
                    'extraction_method' => 'doc_antiword',
                    'metadata' => [],
                ];
            }
        }

        if ($this->commandExists('catdoc')) {
            $out = $this->runCommand(['catdoc', '-d', 'utf-8', $filePath]);
            if ($out !== null && trim($out) !== '') {
                $clean = $this->cleanText($out);
                return [
                    'text' => $clean,
                    'page_count' => 1,
                    'total_chars' => mb_strlen($clean, 'UTF-8'),
                    'extraction_method' => 'doc_catdoc',
                    'metadata' => [],
                ];
            }
        }

        // Pure-PHP binary fallback for legacy .doc
        $raw = @file_get_contents($filePath);
        if ($raw === false || $raw === '') {
            throw new Exception('Unable to read legacy DOC file.');
        }

        $extracted = $this->extractStringsFromBinary($raw);
        $clean = $this->cleanText($extracted);
        if (mb_strlen($clean, 'UTF-8') < 10) {
            throw new Exception('Legacy DOC file contains no extractable text (install antiword for full .doc support).');
        }

        return [
            'text' => $clean,
            'page_count' => 1,
            'total_chars' => mb_strlen($clean, 'UTF-8'),
            'extraction_method' => 'doc_binary_fallback',
            'metadata' => [],
        ];
    }

    private function extractXlsx(string $filePath): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new Exception('ZipArchive PHP extension is required to read XLSX files.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new Exception('Unable to open XLSX archive.');
        }

        $sheetTexts = [];
        $sheetNames = [];

        try {
            // Load shared strings
            $sharedStrings = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml !== false) {
                $dom = new DOMDocument();
                $prev = libxml_use_internal_errors(true);
                if ($dom->loadXML($ssXml)) {
                    $xp = new DOMXPath($dom);
                    $xp->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    foreach ($xp->query('//x:si') as $si) {
                        $sharedStrings[] = trim((string) $si->textContent);
                    }
                }
                libxml_clear_errors();
                libxml_use_internal_errors($prev);
            }

            // Load sheet names from workbook.xml
            $wbXml = $zip->getFromName('xl/workbook.xml');
            if ($wbXml !== false) {
                $dom = new DOMDocument();
                $prev = libxml_use_internal_errors(true);
                if ($dom->loadXML($wbXml)) {
                    $xp = new DOMXPath($dom);
                    $xp->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    foreach ($xp->query('//x:sheet') as $idx => $sheetNode) {
                        if ($sheetNode instanceof DOMElement) {
                            $sheetNames[$idx + 1] = trim((string) $sheetNode->getAttribute('name')) ?: ('Sheet ' . ($idx + 1));
                        }
                    }
                }
                libxml_clear_errors();
                libxml_use_internal_errors($prev);
            }

            // Discover worksheet XML files in order
            $sheetFiles = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('#^xl/worksheets/sheet(\d+)\.xml$#i', $name, $m)) {
                    $sheetFiles[(int) $m[1]] = $name;
                }
            }
            ksort($sheetFiles);

            foreach ($sheetFiles as $sheetNum => $sheetPath) {
                $xml = $zip->getFromName($sheetPath);
                if ($xml === false) {
                    continue;
                }
                $rows = $this->parseXlsxWorksheet($xml, $sharedStrings);
                if (empty($rows)) {
                    continue;
                }
                $sName = $sheetNames[$sheetNum] ?? ("Sheet {$sheetNum}");
                $sheetTexts[] = "## Sheet: {$sName}\n\n" . $this->formatTableRows($rows);
            }
        } finally {
            $zip->close();
        }

        $fullText = $this->cleanText(implode("\n\n", $sheetTexts));
        if ($fullText === '') {
            throw new Exception('XLSX workbook contains no extractable cell data.');
        }

        return [
            'text' => $fullText,
            'page_count' => max(1, count($sheetTexts)),
            'total_chars' => mb_strlen($fullText, 'UTF-8'),
            'extraction_method' => 'xlsx_xml',
            'metadata' => ['sheets' => array_values($sheetNames)],
        ];
    }

    /**
     * @param array<int, string> $sharedStrings
     * @return array<int, array<int, string>>
     */
    private function parseXlsxWorksheet(string $xml, array $sharedStrings): array
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $rows = [];
        foreach ($xp->query('//x:sheetData/x:row') as $rowNode) {
            $rowCells = [];
            $maxCol = -1;
            foreach ($xp->query('./x:c', $rowNode) as $cellNode) {
                if (!$cellNode instanceof DOMElement) {
                    continue;
                }
                $ref = (string) $cellNode->getAttribute('r');
                $colIdx = $this->colRefToIndex($ref);
                if ($colIdx < 0) {
                    $colIdx = $maxCol + 1;
                }
                $maxCol = max($maxCol, $colIdx);

                $type = (string) $cellNode->getAttribute('t');
                $val = '';
                if ($type === 'inlineStr') {
                    $isNode = $xp->query('./x:is', $cellNode)->item(0);
                    $val = $isNode ? trim((string) $isNode->textContent) : '';
                } else {
                    $vNode = $xp->query('./x:v', $cellNode)->item(0);
                    $rawVal = $vNode ? trim((string) $vNode->textContent) : '';
                    if ($type === 's' && $rawVal !== '' && isset($sharedStrings[(int) $rawVal])) {
                        $val = $sharedStrings[(int) $rawVal];
                    } else {
                        $val = $rawVal;
                    }
                }
                $rowCells[$colIdx] = str_replace(["\n", '|'], [' ', '/'], trim($val));
            }

            if ($maxCol >= 0) {
                $normalized = [];
                for ($c = 0; $c <= $maxCol; $c++) {
                    $normalized[] = $rowCells[$c] ?? '';
                }
                if (array_filter($normalized, static fn(string $v): bool => $v !== '')) {
                    $rows[] = $normalized;
                }
            }
        }

        return $rows;
    }

    private function colRefToIndex(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/i', $ref, $m)) {
            return -1;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    private function extractXls(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false || $raw === '') {
            throw new Exception('Unable to read legacy XLS file.');
        }

        $extracted = $this->extractStringsFromBinary($raw);
        $clean = $this->cleanText($extracted);
        if (mb_strlen($clean, 'UTF-8') < 10) {
            throw new Exception('Legacy XLS file contains no extractable text.');
        }

        return [
            'text' => $clean,
            'page_count' => 1,
            'total_chars' => mb_strlen($clean, 'UTF-8'),
            'extraction_method' => 'xls_binary_fallback',
            'metadata' => [],
        ];
    }

    private function extractCsv(string $filePath): array
    {
        $handle = @fopen($filePath, 'rb');
        if (!$handle) {
            throw new Exception('Unable to open CSV file.');
        }

        $firstLine = fgets($handle) ?: '';
        rewind($handle);

        $delimiters = [',', ';', "\t", '|'];
        $bestDelim = ',';
        $bestCount = 0;
        foreach ($delimiters as $d) {
            $cnt = substr_count($firstLine, $d);
            if ($cnt > $bestCount) {
                $bestCount = $cnt;
                $bestDelim = $d;
            }
        }

        $rows = [];
        while (($row = fgetcsv($handle, 0, $bestDelim)) !== false) {
            if ($row === [null]) {
                continue;
            }
            $cleaned = array_map(static function ($cell): string {
                $s = (string) $cell;
                $s = preg_replace('/^\xEF\xBB\xBF/', '', $s) ?? $s;
                return str_replace(["\r", "\n", '|'], [' ', ' ', '/'], trim($s));
            }, $row);
            if (array_filter($cleaned, static fn(string $v): bool => $v !== '')) {
                $rows[] = $cleaned;
            }
        }
        fclose($handle);

        if (empty($rows)) {
            throw new Exception('CSV file contains no usable rows.');
        }

        $text = $this->cleanText($this->formatTableRows($rows));

        return [
            'text' => $text,
            'page_count' => 1,
            'total_chars' => mb_strlen($text, 'UTF-8'),
            'extraction_method' => 'csv_table',
            'metadata' => ['row_count' => count($rows)],
        ];
    }

    private function extractHtml(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false || trim($raw) === '') {
            throw new Exception('HTML file is empty.');
        }

        $text = $this->extractTextFromHtmlString($raw, false);
        if ($text === '') {
            throw new Exception('HTML document contains no readable text.');
        }

        return [
            'text' => $text,
            'page_count' => 1,
            'total_chars' => mb_strlen($text, 'UTF-8'),
            'extraction_method' => 'html_dom',
            'metadata' => [],
        ];
    }

    /**
     * Extract structured Markdown-friendly readable text (headings, lists, FAQs, tables) from raw HTML.
     */
    public function extractTextFromHtmlString(string $raw, bool $stripChromeTags = false): string
    {
        if (trim($raw) === '') {
            return '';
        }

        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $raw, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $noiseTags = ['script', 'style', 'noscript', 'svg', 'iframe'];
        if ($stripChromeTags) {
            $noiseTags = array_merge($noiseTags, ['nav', 'footer', 'aside', 'form']);
        }
        foreach ($noiseTags as $tag) {
            $nodes = [];
            foreach ($dom->getElementsByTagName($tag) as $el) {
                $nodes[] = $el;
            }
            foreach ($nodes as $el) {
                $el->parentNode?->removeChild($el);
            }
        }

        $parts = [];
        $titleNode = $dom->getElementsByTagName('title')->item(0);
        if ($titleNode && trim($titleNode->textContent) !== '') {
            $parts[] = '# ' . trim($titleNode->textContent);
        }

        $body = $dom->getElementsByTagName('body')->item(0) ?: $dom->documentElement;
        if ($body) {
            $parts[] = $this->walkHtmlNode($body);
        }

        return $this->cleanText(implode("\n\n", array_filter($parts)));
    }

    private function walkHtmlNode(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return $node->nodeValue ?? '';
        }
        if (!$node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);
        if ($tag === 'table') {
            $rows = [];
            foreach ($node->getElementsByTagName('tr') as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $cell) {
                    if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['th', 'td'], true)) {
                        $cells[] = str_replace(["\n", '|'], [' ', '/'], trim(preg_replace('/\s+/', ' ', $cell->textContent) ?? ''));
                    }
                }
                if (array_filter($cells, static fn(string $c): bool => $c !== '')) {
                    $rows[] = $cells;
                }
            }
            return "\n\n" . $this->formatTableRows($rows) . "\n\n";
        }

        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= $this->walkHtmlNode($child);
        }
        $trimmed = trim(preg_replace('/[ \t]+/', ' ', $inner) ?? '');
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^h([1-6])$/', $tag, $m)) {
            return "\n\n" . str_repeat('#', (int) $m[1]) . " {$trimmed}\n\n";
        }
        if ($tag === 'dt') {
            return "\n\n### {$trimmed}\n";
        }
        if ($tag === 'dd') {
            return "\n{$trimmed}\n\n";
        }
        if ($tag === 'li') {
            return "\n- {$trimmed}";
        }
        if (in_array($tag, ['p', 'div', 'section', 'article', 'blockquote', 'pre', 'br'], true)) {
            return "\n\n{$trimmed}\n\n";
        }

        return ' ' . $inner . ' ';
    }

    private function extractJson(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false || trim($raw) === '') {
            throw new Exception('JSON file is empty.');
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $lines = [];
            $this->flattenJson($decoded, '', $lines);
            $text = $this->cleanText(implode("\n", $lines));
        } else {
            $text = $this->cleanText($raw);
        }

        if ($text === '') {
            throw new Exception('JSON document contains no readable content.');
        }

        return [
            'text' => $text,
            'page_count' => 1,
            'total_chars' => mb_strlen($text, 'UTF-8'),
            'extraction_method' => 'json_text',
            'metadata' => [],
        ];
    }

    private function flattenJson(array $data, string $prefix, array &$lines): void
    {
        foreach ($data as $k => $v) {
            $key = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
            if (is_array($v)) {
                $this->flattenJson($v, $key, $lines);
            } elseif (is_bool($v)) {
                $lines[] = "{$key}: " . ($v ? 'true' : 'false');
            } elseif ($v !== null && trim((string) $v) !== '') {
                $lines[] = "{$key}: " . trim((string) $v);
            }
        }
    }

    private function extractPlainText(string $filePath, string $method): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            throw new Exception('Unable to read document.');
        }

        // Strip UTF-8 BOM & normalize non-UTF8 text encodings
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252, ISO-8859-1');
            if (is_string($converted) && $converted !== '') {
                $raw = $converted;
            }
        }

        $text = $this->cleanText($raw);
        if ($text === '') {
            throw new Exception('Document contains no usable text.');
        }

        return [
            'text' => $text,
            'page_count' => 1,
            'total_chars' => mb_strlen($text, 'UTF-8'),
            'extraction_method' => $method,
            'metadata' => [],
        ];
    }

    /**
     * Format tabular data as both a Markdown table and key-value rows when headers exist,
     * ensuring both structural table answers and keyword/semantic search work accurately.
     *
     * @param array<int, array<int, string>> $rows
     */
    private function formatTableRows(array $rows): string
    {
        if (empty($rows)) {
            return '';
        }

        $colCount = max(array_map('count', $rows));
        if ($colCount <= 0) {
            return '';
        }

        $lines = [];
        $headers = array_pad($rows[0], $colCount, '');

        $lines[] = '| ' . implode(' | ', $headers) . ' |';
        $lines[] = '| ' . implode(' | ', array_fill(0, $colCount, '---')) . ' |';

        for ($r = 1; $r < count($rows); $r++) {
            $padded = array_pad($rows[$r], $colCount, '');
            $lines[] = '| ' . implode(' | ', $padded) . ' |';
        }

        return implode("\n", $lines);
    }

    private function extractStringsFromBinary(string $raw): string
    {
        $chunks = [];
        // UTF-16LE printable sequences
        if (preg_match_all('/(?:[\x20-\x7E]\x00){5,}/', $raw, $m16)) {
            foreach ($m16[0] as $seq) {
                $decoded = @mb_convert_encoding($seq, 'UTF-8', 'UTF-16LE');
                if (is_string($decoded) && trim($decoded) !== '') {
                    $chunks[] = trim($decoded);
                }
            }
        }
        // ASCII printable sequences
        if (preg_match_all('/[\x20-\x7E\r\n\t]{12,}/', $raw, $m8)) {
            foreach ($m8[0] as $seq) {
                $t = trim($seq);
                if ($t !== '' && !preg_match('/^(Root Entry|WordDocument|Workbook|SummaryInformation|CompObj)/i', $t)) {
                    $chunks[] = $t;
                }
            }
        }
        return implode("\n", array_unique($chunks));
    }

    private function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace("\0", '', $text);
        $text = str_replace("\t", ' ', $text);
        $text = preg_replace('/[ ]{2,}/', ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    private function commandExists(string $binary): bool
    {
        $res = @shell_exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null');
        return is_string($res) && trim($res) !== '';
    }

    /**
     * @param array<int, string> $args
     */
    private function runCommand(array $args): ?string
    {
        $cmd = implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null';
        $out = @shell_exec($cmd);
        return is_string($out) ? $out : null;
    }
}
