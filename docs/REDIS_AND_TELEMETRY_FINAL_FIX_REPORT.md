# Redis Configuration, Telemetry Fix & Latency Audit Report

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Scope:** Local Dev Docker Environment (`docker-compose.yml` only; `docker-compose.prod.yml` untouched and production not deployed)

---

## 1. Root Cause Findings

### 1.1 `Failed to load telemetry data.` Banner Always Visible
- **Root Cause:** In `public/admin/usage/index.html`, `.usage-error-banner { display:flex; ... }` overrode the browser default `[hidden] { display: none; }` rule on `<div id="usageErrorBanner" class="usage-error-banner" hidden>`. As a result, `"Failed to load telemetry data."` remained visible in the UI even when `/api/admin/usage/index.php` returned HTTP `200` with valid data (`success: true`).
- **Secondary Auth Redirect Race:** `public/admin/usage/js/usage.js` did not stop execution if `AdminShell.adminUser` was falsy after `AdminShell.init('usage')`, allowing an unauthenticated request race during redirect.
- **Telemetry API Query Shape:** `public/api/admin/usage/index.php` previously executed 5 correlated subqueries per tenant across `435` organizations. Replaced with pre-aggregated `LEFT JOIN` subqueries on `messages`, `usage_logs`, `documents`, and `bots`.

### 1.2 Redis Audit
- Prior to this fix, `docker-compose.yml` had no `redis` service, `.env`/`.env.example` had no `REDIS_*` environment variables, and PHP used APCu + local JSON files (`storage/cache/`), MySQL `rate_limits`, and `exec('php scripts/process_document.php ... &')` with raw `fsockopen()` probing in `AIUsageTracker`.

### 1.3 `41,625 ms` Chat Latency on `qwen3:0.6b` (`bot_id = 859`, `organization_id = 1224`)
- Existing `usage_logs` records `36` (`49,499 ms`, `1,238` tokens) and `38` (`33,750 ms`, `1,317` tokens) averaged `41,624.5 ms` (`41,625 ms`).
- Breakdown showed:
  1. **Ollama CPU Inference (~38.3s / 85%+ of request time):** The container runs CPU-only Ollama (`40.6 tok/s` prefill, `7.1 tok/s` decode; `1,157–1,269` prompt tokens + `48–81` completion tokens).
  2. **Sequential RAG Sub-query Embeddings (`6,746 ms` cold):** `RAGService::executeRetrieval()` previously ran sequential `EmbeddingService::embed()` calls per expanded query on weak primary hits.

---

## 2. Implemented Changes

### 2.1 Redis Service & Infrastructure
- **`app/Services/RedisService.php`:** Added pure-PHP RESP2 socket client supporting `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_DB`, `REDIS_TLS`, `REDIS_TIMEOUT`, `REDIS_RETRY_ATTEMPTS`, automatic retry & reconnect, rate limiting (`incr`, `ttl`, `del`), queues (`lPush`, `rPop`, `lLen`), caching (`get`, `setex`, `set`), and 4-state `getHealth()` (`healthy`, `degraded`, `unavailable`, `not_configured`). Does not execute `FLUSHDB` or `FLUSHALL`.
- **`docker-compose.yml`:** Added internal-only `redis:7-alpine` (`--appendonly yes --save 60 1`, persistent `redis_data` volume, internal `6379/tcp` with no host port mapping) and `depends_on: redis` for `php`.
- **`.env` & `.env.example`:** Added `REDIS_HOST=redis`, `REDIS_PORT=6379`, `REDIS_USERNAME=`, `REDIS_PASSWORD=`, `REDIS_DB=0`, `REDIS_TLS=false`, `REDIS_TIMEOUT=1.5`, `REDIS_RETRY_ATTEMPTS=2`.
- **`app/Config/SystemSettingsRegistry.php`:** Registered all 8 `REDIS_*` keys in `INFRASTRUCTURE_KEYS` (`env_only`).
- **`app/Services/AIUsageTracker.php`:** Replaced raw `fsockopen()` Redis check in `getInfrastructureHealth()` with `RedisService::getHealth()`.

### 2.2 Application Feature Integration & Fallbacks
- **`app/Security/RateLimiter.php`:** Uses Redis `monkitx:rl:<sha1>` counters (`incr`, `GET`, `TTL`, `DEL`) with automatic MySQL `rate_limits` fallback when Redis is unavailable.
- **`app/Services/SystemSettingsService.php`:** Added Redis L2 cache (`monkitx_system_settings_v2`) alongside APCu and atomic JSON file cache, with `RedisService::del()` inside `invalidateCache()`.
- **`app/Services/RAGService.php` & `app/Services/EmbeddingService.php`:**
  - Added Redis L2 retrieval cache (`monkitx:rag:*`) and query embedding cache (`monkitx:emb:*`) with local file cache fallback.
  - Pre-batched secondary `buildExpandedQueries()` vectors in a single `EmbeddingService::embedBatch()` HTTP call via `$precomputedVector` without altering retrieval limits, similarity thresholds, or prompt context.
- **`app/Services/DocumentIngestionService.php` & `scripts/redis_worker.php`:** Added Redis document queue (`monkitx:queue:documents`) gated by worker heartbeat (`monkitx:worker:documents:alive`), preserving non-blocking CLI subprocess (`process_document.php`) fallback whenever no dedicated worker is polling Redis.

### 2.3 Telemetry API & Usage Dashboard Fixes
- **`public/admin/usage/index.html`:** Added `.usage-error-banner[hidden] { display:none !important; }`.
- **`public/admin/usage/js/usage.js`:** Added `if (!AdminShell.adminUser) return;` guard after `AdminShell.init('usage')` and 4-state `renderInfrastructure()` badge rendering (`Healthy`, `Degraded`, `Unavailable`, `Not Configured`).
- **`public/api/admin/usage/index.php`:** Pre-aggregated tenant metrics via `LEFT JOIN` derived tables instead of per-row correlated subqueries.

---

## 3. Verification Results

All PHP syntax checks (`php -l`) passed with 0 errors across all 10 created/modified PHP files.

### 3.1 Redis & Container Health
- `ai-chatbot-redis-1` (`redis:7-alpine`, internal `6379/tcp` only): `PING` -> `PONG`
- `RedisService::getHealth()` & `AIUsageTracker::getInfrastructureHealth()['redis']`: `{"status":"healthy","latency_ms":2..5,"detail":"PONG • AOF"}`
- AOF & RDB Persistence (`INFO persistence`): `aof_enabled:1`, `aof_last_write_status:ok`, `rdb_last_bgsave_status:ok`
- Simulated unreachable host (`127.0.0.1:6399`): `status: "unavailable"`, `detail: "Connection unreachable"`; `RateLimiter` and `SystemSettingsService` fell back cleanly to MySQL without error.
- `RateLimiter` via Redis: `hit` (`1`, `2`), `attempts` (`2`), `availableIn` (`30s`), `reset` (`0`).
- `SystemSettingsService` Redis L2 (`monkitx_system_settings_v2`): populated (`6,439` bytes / `55` DB settings) and cleared cleanly on `invalidateCache()`.
- `DocumentIngestionService::dispatchAsync()` & `scripts/redis_worker.php --once`: enqueue + dequeue verified cleanly.

### 3.2 HTTP Telemetry API & Usage Tracking E2E
Authenticated via `POST /api/admin/auth/login.php` and queried via Nginx (`http://nginx:8080/api/admin/usage/index.php?days=30&per_page=20`):
- **Response:** HTTP `200`, `success: true`, `332 ms`, `220,848 bytes`
- **Baseline Global KPIs:** `5` total requests (`2` chat, `3` embedding), `2,449` prompt + `129` completion = `2,578` total tokens, `100%` success rate, `cost_display: "Not Configured"`, `models_count: 2`, `tenants_count: 435`
- **Live Infrastructure Reported:** MySQL (`healthy`, `1 ms`), Ollama (`healthy`, `31 ms`, `3 model(s) loaded`), Qdrant (`healthy`, `37 ms`, `1 collection(s)`), Redis (`healthy`, `5 ms`, `PONG • AOF`)
- **Operation Tracking & Tenant Isolation (using disposable orgs/bots cleaned in `finally`):**
  - `OllamaService::chat()` (`qwen3:0.6b`, `chat`): `22` prompt + `2` completion = `24` tokens, `597 ms`, `cost_type: "not_configured"`
  - `OllamaService::streamChat()` (`qwen3:0.6b`, `chat`, SSE): `22` prompt + `2` completion = `24` tokens, `1,287 ms`, single record (no duplicate rows)
  - `EmbeddingService::embedBatch()` (`nomic-embed-text`, `embedding`): `22` prompt tokens, `2,235 ms`
  - Filtered queries (`?organization_id=<org1>`, `&model_type=embedding`) enforced strict tenant and model-type isolation.
- **Database Integrity:** Existing `usage_logs` IDs `[35, 36, 37, 38, 39]` verified intact after all tests and cleanup.

### 3.3 RAG Latency Impact (`bot_id = 859`)
- Cold retrieval (with batched secondary `embedBatch()`): reduced from `6,746 ms` to **`2,523 ms`** (62.6% reduction) with `6` chunks retrieved (`had_error: false`).
- Warm Redis cached retrieval (`monkitx:rag:*`): **`11 ms`** (613× faster than original `6,746 ms`).
- Remaining ~`34s–49s` total end-to-end latency on long multi-turn `qwen3:0.6b` answers is bounded by CPU-only Ollama token generation (`~40 tok/s` prefill, `~7 tok/s` decode).

### 3.4 Served Asset Check & Browser QA Note
- Verified live Nginx HTTP (`http://localhost:8080/admin/usage/` and `/admin/usage/js/usage.js`) serves `.usage-error-banner[hidden] { display:none !important; }`, the `AdminShell.adminUser` guard, and 4-state infrastructure status rendering.
- **Not Verified in Interactive Browser:** Chrome DevTools MCP could not attach during this session because Chrome remote debugging (`DevToolsActivePort`) was not active.
