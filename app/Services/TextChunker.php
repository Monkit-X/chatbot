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
     * Split very large text while trying to
     * preserve sentence boundaries.
     */
    private function splitLargeText(
        string $text
    ): array {
        $sentences = preg_split(
            '/(?<=[.!?।])\s+/u',
            trim($text)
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
     * Get overlap from the end of the previous chunk.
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

        return mb_substr(
            $text,
            $length - $this->overlap
        );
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
