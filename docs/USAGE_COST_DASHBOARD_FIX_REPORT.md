# Super Admin Usage & Cost Dashboard Fix Report

**Project:** Monk IT X AI Chatbot SaaS  
**Stack:** PHP 8.3, MySQL 8.0, Ollama, Qdrant, Nginx  
**Date:** 2026-12-07  

---

## 1. Root Causes Identified

1. **Zero Usage Tracking Writers (`usage_logs` had `0` rows):** Although `usage_logs` existed in MySQL and was queried by `public/api/admin/usage/index.php` and `app/Services/AnalyticsService.php`, no code anywhere in the repository ever executed an `INSERT INTO usage_logs`.
2. **Ollama Token & Duration Metadata Discarded (`OllamaService.php` & `EmbeddingService.php`):**
   - `OllamaService::chat()` returned only `$data['message']['content']`, discarding `prompt_eval_count`, `eval_count`, and `total_duration`.
   - `OllamaService::streamChat()` ignored the final NDJSON `"done": true` chunk containing `prompt_eval_count`, `eval_count`, `total_duration`, and `model`.
   - `EmbeddingService::embed()` and `embedBatch()` discarded Ollama `/api/embed` `prompt_eval_count` and `total_duration` metadata.
3. **Incomplete Schema, Missing Filters/History/Infra Health & Hardcoded Fallback Quotas:**
   - `usage_logs` lacked `request_id` (deduplication), `organization_id`, `user_id`, `provider`, `model_type` (`chat`/`embedding`), `request_source`, `total_tokens`, `tokens_estimated`, `status`, `error_category`, `cost_usd`, and `cost_type`.
   - `public/api/admin/usage/index.php` had no date/tenant/model/status filtering, no daily trends, no paginated request history, no infrastructure health probing, and defaulted missing plans to a hardcoded `500` quota.
   - `public/admin/usage/js/usage.js` showed silent zeros or stale values on API error and lacked XSS escaping, filters, pagination, and retry controls.

---

## 2. Database Migration & Files Modified

### Migration
- [database/migrations/046_usage_logs_tracking.sql](file:///D:/projects/ai-chatbot/database/migrations/046_usage_logs_tracking.sql): Applied cleanly to MySQL (`usage_logs` extended with attribution, `model_type`, `status`, `error_category`, `tokens_estimated`, `cost_usd`, `cost_type`, unique index `uniq_usage_request_id`, and reporting indexes `idx_usage_created_status`, `idx_usage_org_created`, `idx_usage_model_type`; preserves all existing columns and `AnalyticsService.php` compatibility).

### Backend Services & Inference Pipelines
- [app/Services/AIUsageTracker.php](file:///D:/projects/ai-chatbot/app/Services/AIUsageTracker.php): Centralized non-throwing telemetry recorder with:
  - Ambient request-context tracking (`setContext()`), automatic `organization_id` lookup via `bot_id`, and `ON DUPLICATE KEY UPDATE id = id` idempotency on `request_id`.
  - Exact Ollama token capture with fallback `estimateTokens()` flagged via `tokens_estimated = 1`.
  - Safe `classifyError()` mapping (`timeout`, `connection_error`, `stream_aborted`, `upstream_4xx`, `upstream_5xx`, `invalid_response`) without storing prompts, document snippets, or secrets.
  - Honest local Ollama cost handling (`cost_type = 'not_configured'`, `cost_usd = NULL` unless `OLLAMA_INFRA_COST_PER_1M_TOKENS` is explicitly configured).
  - Live `getInfrastructureHealth()` probing MySQL, Ollama (`/api/tags`), Qdrant (`/collections`), and Redis (only when `REDIS_HOST` is configured).
- [app/Services/OllamaService.php](file:///D:/projects/ai-chatbot/app/Services/OllamaService.php): Updated `chat()` and `streamChat()` to capture exact Ollama `prompt_eval_count`, `eval_count`, `total_duration`, and failures/aborts, recording exactly once per inference.
- [app/Services/EmbeddingService.php](file:///D:/projects/ai-chatbot/app/Services/EmbeddingService.php): Updated `embed()` and `embedBatch()` to log actual `/api/embed` calls (`model_type = 'embedding'`, skipping local disk cache hits).
- [app/Services/DocumentIngestionService.php](file:///D:/projects/ai-chatbot/app/Services/DocumentIngestionService.php), [app/Services/RAGService.php](file:///D:/projects/ai-chatbot/app/Services/RAGService.php), [app/Services/TelegramService.php](file:///D:/projects/ai-chatbot/app/Services/TelegramService.php), [app/Services/WhatsAppService.php](file:///D:/projects/ai-chatbot/app/Services/WhatsAppService.php): Propagated tenant/bot/source context (`doc_ingest`, `rag_embed`, `telegram`, `whatsapp`).
- [public/api/chat.php](file:///D:/projects/ai-chatbot/public/api/chat.php) & [public/api/chat-stream.php](file:///D:/projects/ai-chatbot/public/api/chat-stream.php): Propagated non-blocking visitor/tenant context (`widget_chat` / `widget_stream`) and stored assistant `messages.token_count`.

### Admin Usage API & Dashboard UI
- [public/api/admin/usage/index.php](file:///D:/projects/ai-chatbot/public/api/admin/usage/index.php): Protected by `AdminAuth::requireLogin()`, prepared statements, filter support (`days`, `start_date`, `end_date`, `organization_id`, `model`, `model_type`, `status`, `search`, `page`, `per_page`), global KPIs + success rate, model/type breakdown, daily trends, tenant plan quotas (`warning` at 80%, `exceeded` at 100%, `unlimited` when `<= 0`, `no_plan` when unsubscribed), paginated metadata-only request history, and live infrastructure health.
- [public/admin/usage/index.html](file:///D:/projects/ai-chatbot/public/admin/usage/index.html) & [public/admin/usage/js/usage.js](file:///D:/projects/ai-chatbot/public/admin/usage/js/usage.js): Connected filters, error/retry banner (never displays zeros on API failure), KPI cards, infrastructure health grid, model breakdown, daily trends, tenant quota alerts, and paginated request history with HTML escaping (`escapeHtml`).

---

## 3. End-to-End Verification Results

### A. PHP Syntax Checks (`php -l`)
All 10 modified/new PHP files passed with `No syntax errors detected`.

### B. Live E2E Telemetry & Admin API Suite (`e2e_usage_tracking_verify.php`)
Executed against live Nginx, PHP-FPM, MySQL 8.0, Qdrant, and Ollama (`qwen3:0.6b` + `nomic-embed-text`) using an isolated test tenant (`orgId = 1605`, later cleaned up):
1. **Authorization:** Unauthenticated `GET /api/admin/usage/index.php` returned `HTTP 401`.
2. **Document Ingestion Embedding (`doc_ingest`):** Recorded 1 `nomic-embed-text` (`embedding`) row (`prompt_tokens: 39`, `tokens_estimated: 0`, `233 ms`).
3. **Standard Chat (`POST /api/chat.php`):** Returned KB-grounded reply and recorded 1 `widget_chat` row (`qwen3:0.6b`, `prompt_tokens: 212`, `completion_tokens: 17`, `total_tokens: 229`, `tokens_estimated: 0`, `2661 ms`).
4. **SSE Streaming Chat (`POST /api/chat-stream.php`):** Streamed tokens and recorded **exactly 1** `widget_stream` row (`qwen3:0.6b`, `prompt_tokens: 225`, `completion_tokens: 16`, `total_tokens: 241`, `tokens_estimated: 0`, `2085 ms`).
5. **Failure Recording:** Simulated connection error logged `status: "failed"`, `error_category: "connection_error"`, `tokens_estimated: 1`.
6. **Duplicate Prevention:** Inserting the same `request_id` twice resulted in `1` row (`dup_check = 1`).
7. **Admin Usage API Aggregation & Isolation (`HTTP 200`):**
   - `global_stats` matched exact DB sums: `total_requests: 5`, `chat_requests: 4`, `embedding_requests: 1`, `successful_requests: 4`, `failed_requests: 1`, `success_rate: 80`, `total_prompt_tokens: 488`, `total_completion_tokens: 38`, `total_tokens: 526`, `estimated_rows: 1`, `cost_display: "Not Configured"`.
   - `models` matched `qwen3:0.6b` (`chat`, 4 requests, 487 tokens) and `nomic-embed-text` (`embedding`, 1 request, 39 tokens).
   - `infrastructure` reported live health: `mysql: healthy (1ms)`, `ollama: healthy (13ms, 3 model(s) loaded)`, `qdrant: healthy (8ms, 1 collection(s))`, `redis: not_configured`.
   - Filtering by a second isolated org (`org2`) returned `0` requests (`org2_isolated_total_requests: 0`).
8. **HTTP Asset Checks:** `/admin/usage/` and `/admin/usage/js/usage.js` returned `HTTP 200`.

### C. Remaining Items
- Automated Chrome DevTools UI screenshot verification was not run in this step because host Chrome remote debugging (`DevToolsActivePort`) was unavailable; all API payloads and rendered asset endpoints were verified directly via HTTP.
