-- ============================================================================
-- Migration 044: Knowledge-Base-Only Mode & RAG Hybrid Search Optimization
-- 1. Adds per-agent kb_only_mode toggle (default ON = strict KB grounding).
-- 2. Adds content_hash & chunk_count to documents to skip redundant re-embedding.
-- 3. Adds document_chunks with FULLTEXT index for hybrid semantic + lexical RAG.
-- ============================================================================

ALTER TABLE bots
    ADD COLUMN kb_only_mode TINYINT(1) NOT NULL DEFAULT 1 AFTER language;

ALTER TABLE documents
    ADD COLUMN content_hash CHAR(64) NULL DEFAULT NULL AFTER file_hash,
    ADD COLUMN chunk_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER content_hash;

CREATE TABLE IF NOT EXISTS document_chunks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
    bot_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    chunk_index INT UNSIGNED NOT NULL,
    document_title VARCHAR(255) NOT NULL DEFAULT 'Knowledge Document',
    chunk_text TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_doc_chunk (document_id, chunk_index),
    KEY idx_chunks_org_bot (organization_id, bot_id),
    FULLTEXT KEY ft_chunk_text (chunk_text, document_title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
