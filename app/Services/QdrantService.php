<?php

class QdrantService
{
    private string $baseUrl;
    private string $collection = 'chatbot_knowledge';
    private int $dimension = 768;

    public function __construct(?string $host = null, ?int $port = null)
    {
        $h = $host ?? \App\Config\Config::get('QDRANT_HOST', 'qdrant');
        $p = $port ?? \App\Config\Config::getInt('QDRANT_PORT', 6333);
        $this->baseUrl = "http://{$h}:{$p}";

        $dim = \App\Services\SystemSettingsService::getInteger('vector_dimension', 768);
        if ($dim !== 768) {
            throw new \RuntimeException('Vector dimension mismatch: chatbot_knowledge collection is fixed at 768 dimensions.');
        }
        $this->dimension = $dim;
    }

    public function upsert(
        string $pointId,
        array $vector,
        array $payload
    ): void {
        if (count($vector) !== $this->dimension) {
            throw new InvalidArgumentException(
                "Invalid vector dimensions. Expected {$this->dimension}."
            );
        }

        $body = [
            'points' => [
                [
                    'id' => $this->normalizePointId($pointId),
                    'vector' => $vector,
                    'payload' => $payload
                ]
            ]
        ];

        $this->request(
            'PUT',
            '/collections/' . $this->collection . '/points',
            $body
        );
    }

    /**
     * Batch upsert multiple points in a single Qdrant request.
     *
     * @param array<int, array{id:string, vector:array<int, float>, payload:array<string, mixed>}> $points
     */
    public function upsertBatch(array $points): void
    {
        if (empty($points)) {
            return;
        }

        $normalized = [];
        foreach ($points as $pt) {
            if (!isset($pt['vector']) || count($pt['vector']) !== $this->dimension) {
                throw new InvalidArgumentException("Invalid vector dimensions. Expected {$this->dimension}.");
            }
            $normalized[] = [
                'id' => $this->normalizePointId((string) $pt['id']),
                'vector' => $pt['vector'],
                'payload' => $pt['payload'] ?? [],
            ];
        }

        foreach (array_chunk($normalized, 64) as $batch) {
            $this->request(
                'PUT',
                '/collections/' . $this->collection . '/points?wait=true',
                ['points' => $batch]
            );
        }
    }

    /**
     * @param array{locations?: array<int, string>, projects?: array<int, string>} $filters
     */
    public function search(
        array $vector,
        int $botId,
        int $limit = 5,
        ?int $organizationId = null,
        array $filters = []
    ): array {
        if (count($vector) !== $this->dimension) {
            throw new InvalidArgumentException(
                "Invalid vector dimensions. Expected {$this->dimension}."
            );
        }

        $must = [
            [
                'key' => 'bot_id',
                'match' => [
                    'value' => $botId
                ]
            ]
        ];

        // Enforce tenant isolation at vector query time when organizationId is supplied.
        // Legacy points indexed before organization_id backfill (is_empty) fall back to
        // strict MySQL bots.organization_id ownership checks in RAGService.
        if ($organizationId !== null && $organizationId > 0) {
            $must[] = [
                'should' => [
                    [
                        'key' => 'organization_id',
                        'match' => [
                            'value' => $organizationId
                        ]
                    ],
                    [
                        'is_empty' => [
                            'key' => 'organization_id'
                        ]
                    ]
                ]
            ];
        }

        // Structural entity/location filtering when explicit location constraints are supplied.
        if (!empty($filters['locations']) && is_array($filters['locations'])) {
            $locVals = array_values(array_unique(array_filter(array_map('strval', $filters['locations']))));
            if (!empty($locVals)) {
                $must[] = [
                    'key' => 'locations',
                    'match' => [
                        'any' => $locVals
                    ]
                ];
            }
        }

        if (!empty($filters['projects']) && is_array($filters['projects'])) {
            $projVals = array_values(array_unique(array_filter(array_map('strval', $filters['projects']))));
            if (!empty($projVals)) {
                $must[] = [
                    'key' => 'projects',
                    'match' => [
                        'any' => $projVals
                    ]
                ];
            }
        }

        $body = [
            'query' => $vector,
            'limit' => $limit,
            'with_payload' => true,
            'filter' => [
                'must' => $must
            ]
        ];

        return $this->request(
            'POST',
            '/collections/' . $this->collection . '/points/query',
            $body
        );
    }

    public function deleteByDocument(
        int $botId,
        int $documentId
    ): void {
        $body = [
            'filter' => [
                'must' => [
                    [
                        'key' => 'bot_id',
                        'match' => [
                            'value' => $botId
                        ]
                    ],
                    [
                        'key' => 'document_id',
                        'match' => [
                            'value' => $documentId
                        ]
                    ]
                ]
            ]
        ];

        $this->request(
            'POST',
            '/collections/' . $this->collection . '/points/delete?wait=true',
            $body
        );
    }

    /**
     * Count exact number of points stored in Qdrant for a specific document.
     */
    public function countByDocument(int $botId, int $documentId): int
    {
        $body = [
            'exact' => true,
            'filter' => [
                'must' => [
                    [
                        'key' => 'bot_id',
                        'match' => ['value' => $botId]
                    ],
                    [
                        'key' => 'document_id',
                        'match' => ['value' => $documentId]
                    ]
                ]
            ]
        ];

        $res = $this->request(
            'POST',
            '/collections/' . $this->collection . '/points/count',
            $body
        );

        return (int) ($res['result']['count'] ?? 0);
    }

    public function deleteByBot(
        int $botId
    ): void {
        $body = [
            'filter' => [
                'must' => [
                    [
                        'key' => 'bot_id',
                        'match' => [
                            'value' => $botId
                        ]
                    ]
                ]
            ]
        ];

        $this->request(
            'POST',
            '/collections/' . $this->collection . '/points/delete?wait=true',
            $body
        );
    }

    private function normalizePointId(
        string $pointId
    ): int|string {
        if (ctype_digit($pointId)) {
            return (int) $pointId;
        }

        $hash = md5($pointId);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 12, 4),
            substr($hash, 16, 4),
            substr($hash, 20, 12)
        );
    }

    private function request(
        string $method,
        string $path,
        array $body
    ): array {
        $json = json_encode($body);

        if ($json === false) {
            throw new Exception(
                'Failed to encode Qdrant request.'
            );
        }

        $response = false;
        $error = '';
        $statusCode = 0;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $ch = curl_init(
                $this->baseUrl . $path
            );

            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json'
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 120
            ]);

            $response = curl_exec($ch);

            if ($response !== false) {
                $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                break;
            }

            $error = curl_error($ch);
            curl_close($ch);
            usleep(250000); // 250ms transient retry
        }

        if ($response === false) {
            throw new Exception(
                'Qdrant request failed: ' . $error
            );
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new Exception(
                'Qdrant returned HTTP ' .
                $statusCode .
                ': ' .
                $response
            );
        }

        $data = json_decode(
            $response,
            true
        );

        if (!is_array($data)) {
            throw new Exception(
                'Invalid Qdrant response.'
            );
        }

        return $data;
    }
}
