<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/TextChunker.php';
require_once __DIR__ . '/EmbeddingService.php';
require_once __DIR__ . '/QdrantService.php';

class DocumentIngestionService
{
    private TextChunker $chunker;
    private EmbeddingService $embeddingService;
    private QdrantService $qdrantService;

    public function __construct()
    {
        $chunkSize = \App\Services\SystemSettingsService::getInteger('rag_chunk_size', 1000);
        $overlap = \App\Services\SystemSettingsService::getInteger('rag_chunk_overlap', 150);
        if ($overlap >= $chunkSize) {
            $overlap = max(0, intdiv($chunkSize, 4));
        }
        $this->chunker = new TextChunker($chunkSize, $overlap);
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
    }

    /**
     * Index a document into Qdrant.
     */
    public function ingest(
        int $botId,
        int $documentId,
        string $filePath,
        string $fileType = '',
        ?int $organizationId = null
    ): int {
        if ($botId <= 0) {
            throw new InvalidArgumentException(
                'Invalid bot ID.'
            );
        }

        if ($documentId <= 0) {
            throw new InvalidArgumentException(
                'Invalid document ID.'
            );
        }

        /*
         * Remove previously indexed chunks for this
         * document before re-indexing.
         */
        $this->qdrantService->deleteByDocument(
            $botId,
            $documentId
        );

        /*
         * Extract document text.
         */
        $text = $this->extractText(
            $filePath,
            $fileType
        );

        /*
         * Split document into chunks.
         */
        $chunks = $this->chunker->chunk($text);

        if (count($chunks) === 0) {
            throw new Exception(
                'No usable text chunks found.'
            );
        }

        $indexedCount = 0;

        foreach ($chunks as $index => $chunk) {

            /*
             * Generate embedding.
             */
            $vector =
                $this->embeddingService->embed($chunk);

            /*
             * Deterministic point ID.
             *
             * Same bot + document + chunk always
             * generates the same UUID.
             */
            $pointId = $this->generatePointId(
                $botId,
                $documentId,
                $index
            );

            $payload = [
                'bot_id' => $botId,
                'document_id' => $documentId,
                'chunk_id' => $index,
                'text' => $chunk
            ];
            if ($organizationId !== null && $organizationId > 0) {
                $payload['organization_id'] = $organizationId;
            }

            /*
             * Store vector + metadata in Qdrant.
             */
            $this->qdrantService->upsert(
                $pointId,
                $vector,
                $payload
            );

            $indexedCount++;
        }

        return $indexedCount;
    }

    /**
     * Extract text based on document type.
     */
    private function extractText(
        string $filePath,
        string $fileType
    ): string {
        if (!file_exists($filePath)) {
            throw new Exception(
                'Document file not found: ' .
                $filePath
            );
        }

        $extension = strtolower(
            pathinfo(
                $filePath,
                PATHINFO_EXTENSION
            )
        );

        if (
            $extension === 'pdf' ||
            strtolower($fileType) === 'application/pdf'
        ) {
            return $this->extractPdfText(
                $filePath
            );
        }

        if (
            $extension === 'txt' ||
            $extension === 'md'
        ) {
            return $this->extractTextFile(
                $filePath
            );
        }

        throw new Exception(
            'Unsupported document type: ' .
            ($fileType ?: $extension)
        );
    }

    /**
     * Extract text from PDF.
     */
    private function extractPdfText(
        string $filePath
    ): string {
        $parser =
            new \Smalot\PdfParser\Parser();

        $pdf =
            $parser->parseFile($filePath);

        $text =
            $pdf->getText();

        if (!is_string($text)) {
            throw new Exception(
                'Unable to extract text from PDF.'
            );
        }

        $text =
            $this->cleanText($text);

        if ($text === '') {
            throw new Exception(
                'PDF contains no extractable text.'
            );
        }

        return $text;
    }

    /**
     * Extract text from TXT/MD.
     */
    private function extractTextFile(
        string $filePath
    ): string {
        $text =
            file_get_contents($filePath);

        if ($text === false) {
            throw new Exception(
                'Unable to read document.'
            );
        }

        $text =
            $this->cleanText($text);

        if ($text === '') {
            throw new Exception(
                'Document contains no usable text.'
            );
        }

        return $text;
    }

    /**
     * Clean extracted text.
     */
    private function cleanText(
        string $text
    ): string {
        $text = str_replace(
            ["\r\n", "\r"],
            "\n",
            $text
        );

        $text = str_replace(
            "\0",
            '',
            $text
        );

        $text = str_replace(
            "\t",
            ' ',
            $text
        );

        $text = preg_replace(
            '/[ ]{2,}/',
            ' ',
            $text
        );

        $text = preg_replace(
            "/\n{3,}/",
            "\n\n",
            $text
        );

        return trim($text);
    }

    /**
     * Generate deterministic UUID for Qdrant.
     */
    private function generatePointId(
        int $botId,
        int $documentId,
        int $chunkId
    ): string {
        $hash = md5(
            $botId .
            ':' .
            $documentId .
            ':' .
            $chunkId
        );

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 12, 4),
            substr($hash, 16, 4),
            substr($hash, 20, 12)
        );
    }
}
