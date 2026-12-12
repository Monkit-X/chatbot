<?php

class TextChunker
{
    private int $chunkSize;
    private int $overlap;

    public function __construct(
        int $chunkSize = 1000,
        int $overlap = 150
    ) {
        if ($overlap >= $chunkSize) {
            throw new InvalidArgumentException(
                'Overlap must be smaller than chunk size.'
            );
        }

        $this->chunkSize = $chunkSize;
        $this->overlap = $overlap;
    }

    /**
     * Split text into overlapping chunks with page and section metadata.
     *
     * @return array<int, array{text:string, page_number:?int, section:?string, chunk_index:int}>
     */
    public function chunkWithMetadata(string $text): array
    {
        $rawChunks = $this->chunk($text);
        $currentPage = null;
        $currentSection = null;
        $result = [];

        foreach ($rawChunks as $idx => $chunkText) {
            if (preg_match_all('/\[Page\s+(\d+)\]/i', $chunkText, $pm)) {
                $lastPage = end($pm[1]);
                if ($lastPage !== false) {
                    $currentPage = (int) $lastPage;
                }
            }
            $prevSection = $currentSection;
            $chunkStartsWithHeading = (bool) preg_match('/^\s*(?:#{1,6}\s+|\[Page\s+\d+\])/m', ltrim($chunkText));
            $firstLineHeading = (bool) preg_match('/^\s*#{1,6}\s+/', ltrim($chunkText));

            if (preg_match_all('/^(?:#{1,6}\s+|##\s*Sheet:\s*)(.+)$/m', $chunkText, $sm)) {
                $lastSec = end($sm[1]);
                if ($lastSec !== false && trim($lastSec) !== '') {
                    $currentSection = mb_substr(trim($lastSec), 0, 255);
                }
            }

            // Preserve section/page parent context on overflow chunks so semantic + lexical search never loses parent scope
            $enrichedText = $chunkText;
            if ($idx > 0 && !$firstLineHeading && $prevSection !== null && $prevSection !== '') {
                if (stripos($chunkText, $prevSection) === false) {
                    $ctxPrefix = '[Section: ' . $prevSection . ($currentPage !== null ? ' | Page ' . $currentPage : '') . ']';
                    $enrichedText = $ctxPrefix . "\n" . $chunkText;
                }
            }

            $result[] = [
                'text' => $enrichedText,
                'page_number' => $currentPage,
                'section' => $currentSection ?? $prevSection,
                'chunk_index' => $idx,
            ];
        }

        return $result;
    }

    /**
     * Split text into overlapping chunks.
     */
    public function chunk(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        /*
         * First try to preserve paragraphs.
         */
        $paragraphs = preg_split(
            "/\n\s*\n/",
            $text
        );

        $paragraphs = array_values(
            array_filter(
                array_map('trim', $paragraphs),
                fn($paragraph) => $paragraph !== ''
            )
        );

        $chunks = [];
        $currentChunk = '';

        foreach ($paragraphs as $paragraph) {

            /*
             * If a paragraph itself is larger than
             * the target size, split it separately.
             */
            if (
                mb_strlen($paragraph) >
                $this->chunkSize
            ) {
                if ($currentChunk !== '') {
                    $chunks[] = trim($currentChunk);
                    $currentChunk = '';
                }

                $largeChunks = $this->splitLargeText(
                    $paragraph
                );

                foreach ($largeChunks as $largeChunk) {
                    $chunks[] = $largeChunk;
                }

                continue;
            }

            $candidate = $currentChunk === ''
                ? $paragraph
                : $currentChunk . "\n\n" . $paragraph;

            if (
                mb_strlen($candidate) <=
                $this->chunkSize
            ) {
                $currentChunk = $candidate;
                continue;
            }

            if ($currentChunk !== '') {
                $chunks[] = trim($currentChunk);
            }

            /*
             * Keep a small overlap from the previous chunk.
             */
            $overlapText = $this->getOverlap(
                $currentChunk
            );

            $currentChunk = trim(
                $overlapText .
                "\n\n" .
                $paragraph
            );

            /*
             * Safety check if overlap + paragraph
             * is still too large.
             */
            if (
                mb_strlen($currentChunk) >
                $this->chunkSize
            ) {
                $largeChunks = $this->splitLargeText(
                    $currentChunk
                );

                $lastChunk = array_pop(
                    $largeChunks
                );

                foreach ($largeChunks as $largeChunk) {
                    $chunks[] = $largeChunk;
                }

                $currentChunk = $lastChunk ?? '';
            }
        }

        if ($currentChunk !== '') {
            $chunks[] = trim($currentChunk);
        }

        return array_values(
            array_filter(
                $chunks,
                fn($chunk) => $chunk !== ''
            )
        );
    }

    /**
     * Split very large text while preserving Markdown table headers and line/sentence boundaries.
     */
    private function splitLargeText(
        string $text
    ): array {
        $trimmed = trim($text);
        $lines = preg_split("/\r\n|\n|\r/", $trimmed) ?: [$trimmed];

        // Markdown pipe table handling: split by complete rows and repeat table header in every chunk
        if (
            count($lines) >= 3 &&
            str_starts_with(trim($lines[0]), '|') &&
            preg_match('/^\|\s*[-:|\s]+\|$/', trim($lines[1]))
        ) {
            $tableHeader = trim($lines[0]) . "\n" . trim($lines[1]);
            $chunks = [];
            $current = $tableHeader;
            for ($i = 2; $i < count($lines); $i++) {
                $rowLine = trim($lines[$i]);
                if ($rowLine === '') {
                    continue;
                }
                $candidate = $current . "\n" . $rowLine;
                if (mb_strlen($candidate) <= $this->chunkSize) {
                    $current = $candidate;
                } else {
                    if ($current !== $tableHeader) {
                        $chunks[] = $current;
                    }
                    $current = $tableHeader . "\n" . $rowLine;
                }
            }
            if ($current !== '' && $current !== $tableHeader) {
                $chunks[] = $current;
            }
            if (!empty($chunks)) {
                return $chunks;
            }
        }

        // Line/list-aware splitting before sentence fallback (preserves bullet/list items cleanly)
        if (count($lines) >= 3) {
            $lineChunks = [];
            $current = '';
            $allLinesFit = true;
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if (mb_strlen($line) > $this->chunkSize) {
                    $allLinesFit = false;
                    break;
                }
                $candidate = $current === '' ? $line : ($current . "\n" . $line);
                if (mb_strlen($candidate) <= $this->chunkSize) {
                    $current = $candidate;
                } else {
                    $lineChunks[] = $current;
                    $overlap = $this->getOverlap($current);
                    $next = $overlap !== '' ? ($overlap . "\n" . $line) : $line;
                    $current = mb_strlen($next) <= $this->chunkSize ? $next : $line;
                }
            }
            if ($allLinesFit) {
                if ($current !== '') {
                    $lineChunks[] = $current;
                }
                if (!empty($lineChunks)) {
                    return $lineChunks;
                }
            }
        }

        $sentences = preg_split(
            '/(?<=[.!?।])\s+/u',
            $trimmed
        );

        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {

            $sentence = trim($sentence);

            if ($sentence === '') {
                continue;
            }

            $candidate = $current === ''
                ? $sentence
                : $current . ' ' . $sentence;

            if (
                mb_strlen($candidate) <=
                $this->chunkSize
            ) {
                $current = $candidate;
                continue;
            }

            if ($current !== '') {
                $chunks[] = trim($current);
            }

            $overlapText = $this->getOverlap(
                $current
            );

            $current = trim(
                $overlapText .
                ' ' .
                $sentence
            );

            /*
             * Extremely long sentence fallback.
             */
            if (
                mb_strlen($current) >
                $this->chunkSize
            ) {
                $rawParts = $this->splitByLength(
                    $current
                );

                $lastPart = array_pop($rawParts);

                foreach ($rawParts as $part) {
                    $chunks[] = $part;
                }

                $current = $lastPart ?? '';
            }
        }

        if ($current !== '') {
            $chunks[] = trim($current);
        }

        return $chunks;
    }

    /**
     * Get word-boundary-safe overlap from the end of the previous chunk.
     */
    private function getOverlap(
        string $text
    ): string {
        if ($text === '') {
            return '';
        }

        $length = mb_strlen($text);

        if ($length <= $this->overlap) {
            return $text;
        }

        $raw = mb_substr(
            $text,
            $length - $this->overlap
        );

        // Snap forward past a partial leading word so chunks never start mid-word (e.g. "rugram")
        if (preg_match('/^\S+\s+(.+)$/s', $raw, $m)) {
            return trim($m[1]);
        }

        return trim($raw);
    }

    /**
     * Final fallback for extremely long text.
     */
    private function splitByLength(
        string $text
    ): array {
        $chunks = [];
        $length = mb_strlen($text);
        $start = 0;

        while ($start < $length) {
            $chunk = mb_substr(
                $text,
                $start,
                $this->chunkSize
            );

            $chunk = trim($chunk);

            if ($chunk !== '') {
                $chunks[] = $chunk;
            }

            $start += $this->chunkSize -
                $this->overlap;
        }

        return $chunks;
    }
}
