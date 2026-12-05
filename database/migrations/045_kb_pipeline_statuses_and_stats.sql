-- ============================================================================
-- Migration 045: Knowledge Base Pipeline Statuses, Chunk Metadata & Stats
-- 1. Adds granular pipeline progress & verification counters to documents.
-- 2. Adds page_number and section_title to document_chunks for structure-aware RAG.
-- ============================================================================

ALTER TABLE documents
    ADD COLUMN progress_percent TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER status,
    ADD COLUMN total_chars INT UNSIGNED NOT NULL DEFAULT 0 AFTER chunk_count,
    ADD COLUMN page_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER total_chars,
    ADD COLUMN expected_chunks INT UNSIGNED NOT NULL DEFAULT 0 AFTER page_count,
    ADD COLUMN embedded_chunks INT UNSIGNED NOT NULL DEFAULT 0 AFTER expected_chunks,
    ADD COLUMN indexed_chunks INT UNSIGNED NOT NULL DEFAULT 0 AFTER embedded_chunks,
    ADD COLUMN extraction_method VARCHAR(50) NULL DEFAULT NULL AFTER indexed_chunks,
    ADD COLUMN metadata_json JSON NULL DEFAULT NULL AFTER extraction_method;

UPDATE documents
SET progress_percent = 100,
    expected_chunks = chunk_count,
    embedded_chunks = chunk_count,
    indexed_chunks = chunk_count
WHERE status IN ('INDEXED', 'ready') AND progress_percent = 0;

ALTER TABLE document_chunks
    ADD COLUMN page_number INT UNSIGNED NULL DEFAULT NULL AFTER document_title,
    ADD COLUMN section_title VARCHAR(255) NULL DEFAULT NULL AFTER page_number;
