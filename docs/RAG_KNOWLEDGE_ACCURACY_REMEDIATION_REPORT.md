# Critical Fix — RAG Knowledge Base Accuracy: Audit & Remediation Report

**Repository:** `D:\projects\ai-chatbot`  
**Stack:** PHP 8.3, MySQL 8.0, Qdrant (`chatbot_knowledge`, `768` dims), Ollama (`qwen3:0.6b`, `nomic-embed-text`), Redis  
**Audit & Remediation Date:** 2026-12-12

---

## 1. End-to-End Root Cause Trace (Failing Production Query)

### Observed Production Failures
Inspection of live `conversations` / `messages` for Bot `859` (`catseye Team`, `organization_id=1224`, `model=qwen3:0.6b`, `kb_only_mode=1`, Doc `310` `deep-research-report.md` — `19,226` chars, `35` chunks) revealed real user queries failing across Website (`conv_id=585`) and Telegram (`conv_id=586`):
- `"suggest property in noida"` → answered with generic company summary instead of listing Noida properties (`Godrej Riverine`, `M3M The Cullinan`).
- `"I want to buy property in gurugram"` → returned false abstention `"I couldn't find this information in the provided Knowledge Base."` despite Doc `310` containing Gurugram projects (`Birla Avik`, `Adani Oyster Greens`, `Godrej Aria/Aristocrat`).
- `"What is the refund fee for booking cancellation in Bitcoin?"` → retrieved `5` irrelevant chunks (`top_score=0.6673`, `2,559` context chars passed to Ollama).

### Verified Pipeline Root Causes

| Stage | File & Root Cause | Production Impact |
|---|---|---|
| **Web Scraper** | `app/Services/WebScraperService.php` stripped `<h1..h6>` and `<tr>`/`<td>` with regex `strip_tags()`, discarding `# Heading` markers and table column separators. | Crawled sites lost all `section_title` metadata and collapsed table columns. |
| **Chunking** | `app/Services/TextChunker.php` split oversized Markdown tables via sentence regex/char length (`splitByLength()`), stripped headers (`\| Col \|`) on chunks `2..N`, sliced `getOverlap()` mid-word (`"rugram"` from `"Gurugram"`), and failed to inherit parent `# Section` context into overflow chunks. | `"Gurugram"` chunk tail (`Birla Avik`) started with `g. Birla Avik` without `# Property Types & Projects` or `"Gurugram"`, reducing recall and polluting embeddings. |
| **Qdrant Tenant Filter** | `app/Services/QdrantService.php` (`search()`) accepted `$organizationId` but ignored it in `filter.must`, and `DocumentIngestionService::ingest()` omitted `organization_id` in Qdrant payload if missing/zero (`55/424` legacy points lacked `organization_id`). | Vector search relied solely on post-filtering in PHP rather than vector-DB-level tenant filtering. |
| **FULLTEXT Normalization & OOS Inflation** | `app/Services/RAGService.php` (`collectCandidates()`) normalized `ft_score / $maxFt` unbounded (`$maxFt = 0.08` → `normFt = 1.0`), turning weak single-word stopword/generic hits into `0.66–0.86` scores (`Bitcoin` query hit `0.859`). | Negative/OOS queries bypassed empty-context short-circuit, wasting `18s+` Ollama inference and risking hallucinations. |
| **LIKE Fallback & Multi-Query** | `RAGService::retrieveWithDiagnostics()` skipped Pass 2/3 whenever `$strongCount >= 2` even if distinctive entities (`Gurugram`, `PLAN-170`) were absent; `buildExpandedQueries`/`collectLikeFallbackCandidates` searched `$question` (not resolved follow-up `$retrievalQuery`), scanned `chunk_text` only with unordered `LIMIT 8`. | Generic intro/example chunks outscored exact entity chunks. |
| **Neighbor Expansion & Context Budgeting** | `RAGService::expandWithNeighbors()` aborted immediately when `count($documents) >= $limit`; `buildContext()` (`2700` char cap) truncated chunk `#11` top-down via `trimCleanBoundary()`, cutting off `"Gurugram"` at char `770..987`, while dumping off-topic docs (`SolarX-200` + `VoltPro-500` mixed, `Avg P@5 = 42.5%`). | LLM never received `"Birla Avik (Gurugram)"` or dropped `"Godrej Riverine (Noida)"` at chunk index `[3]`. |
| **Cache Invalidation** | `RAGService` cache signature keyed on 1s `documents.updated_at`; `DocumentIngestionService::ingest()` and `public/api/knowledge/delete.php` did not bump a bot cache epoch. | Immediate re-edits within the same second (`has_new=0, has_old=1`) served stale chunks. |
| **Follow-Ups & Prompt Grounding** | `RAGService::contextualizeFollowUpQuery()` rejected `>= 4`-word follow-ups without explicit pronouns and ignored assistant turn entities; `PromptBuilder::build()` lacked conflict precedence rules (`2024 10%` vs `2026 15%` returned `10%`). | Conflicting updates picked older policies; verbose rules over-triggered abstention on small `qwen3:0.6b`. |

---

## 2. Implemented Fixes (Sequential Pipeline Order)

1. **Extraction & Web Scraping:**
   - `app/Services/DocumentExtractor.php`: Added reusable `extractTextFromHtmlString(string $raw, bool $stripChromeTags = false)` preserving `h1–h6`, `<dt>/<dd>` FAQs, lists, and Markdown pipe tables (`formatTableRows`).
   - `app/Services/WebScraperService.php`: Replaced destructive regex `strip_tags()` in `extractContent()` with structured `DocumentExtractor::extractTextFromHtmlString()`, retaining SSRF validation and chrome-tag stripping (`<header>`, `<nav>`, `<footer>`, `<aside>`, `<form>`, `<script>`, `<style>`).
   - `public/api/knowledge/delete.php`: Invalidates `RAGService::invalidateBotCache($botId)` after deletion.
2. **Chunking & Ingestion:**
   - `app/Services/TextChunker.php`: Updated `splitLargeText()` to split Markdown tables by row boundary while repeating header + separator rows on every split table chunk; updated `getOverlap()` to snap to whitespace boundaries (no mid-word splits); updated `chunkWithMetadata()` to inject `[Section: ... | Page ...]` parent context onto overflow chunks.
   - `app/Services/DocumentIngestionService.php`: Resolves `organization_id` reliably from `bots` before indexing Qdrant + `document_chunks`, and calls `RAGService::invalidateBotCache($botId)` upon `INDEXED`.
3. **Retrieval, Tenant Filtering & Context Construction:**
   - `app/Services/QdrantService.php`: Enforces Qdrant payload `organization_id` filter (`should: [match($organizationId), is_empty(organization_id)]` inside `must` alongside `bot_id == $botId`), blocking mismatched `organization_id` at Qdrant query time while preserving the `55` legacy points without `organization_id` (verified by MySQL `bots.organization_id` join in `RAGService`).
   - `app/Services/RAGService.php`:
     - Added monotonic Redis/file per-bot cache epoch (`invalidateBotCache` + `content_hash`/`chunk_count` in cache key `v4`).
     - Added `SYNONYM_MAP` (`gurgaon <-> gurugram`, `flat/apartment/property`, `cost/price/fee`, `cancel/cancellation/refund`, etc.) and IDF specificity scoring (`computeWeightedKeywordOverlap`), plus distinctive-entity presence checks triggering Pass 2/3.
     - Fixed `collectCandidates()` normalization floor (`max(2.0, $maxFt)`) and added OOV distinctive-entity suppression (`existsTermInBotChunks`) to reject out-of-scope queries cleanly before Ollama inference.
     - Improved `collectLikeFallbackCandidates()` (searches `chunk_text`, `section_title`, `document_title`, synonym-expanded, hit-count ranked) and `expandWithNeighbors()` (fetches `chunk_id ± 1` continuation chunks without aborting when `count >= $limit`).
     - Improved `buildContext()` (`defaultMaxChars` fallback `3400`), focus-window trimming (`trimCleanBoundary` centers around query keywords when trimming long chunks), cross-document score-gap noise suppression (`topScore >= 0.72`), and suppression of redundant `[Section]\n# Section` prefix duplication.
     - Enhanced `contextualizeFollowUpQuery()` to resolve elliptical follow-ups (`"what about Dubai?"`) without importing conflicting location entities, and pronoun follow-ups using both prior user and assistant entity hints.
4. **Prompt Grounding, Observability & Config Integrity:**
   - `app/Services/PromptBuilder.php`: Kept concise `qwen3:0.6b`-validated `STRICT KB RULES` enforcing authoritative KB precedence, newer-update conflict resolution, and abstention only when context lacks relevant facts.
   - `app/Services/RAGService.php`, `public/api/chat.php`, `public/api/chat-stream.php`, `app/Services/Channels/ChannelPipelineService.php`: Added `RAGService::logGroundingDecision()` (gated behind `rag_debug_logging`), logging `org_id`, `bot_id`, `channel`, `decision`, `chunk_ids`, `scores`, and `context_chars` with zero secrets or PII.
   - **Model/Infra Guardrail:** Kept existing configured models (`qwen3:0.6b`, `nomic-embed-text`), `llm_context_window` (`2048`), `.env`, `admin/`, `/admcp`, and all `424` pre-existing Qdrant customer vectors unmodified.

---

## 3. Baseline vs. Post-Fix Benchmark Results (`tests/test_rag_knowledge_accuracy.php`)

Executed inside `ai-chatbot-php-1` against live MySQL, Qdrant (`chatbot_knowledge`), Ollama `nomic-embed-text`, and Ollama `qwen3:0.6b` using isolated temporary organizations/bots/documents cleaned up in `finally {}`.

| Metric / Category | Baseline (Before Fixes) | Post-Fix (Final Run `task-35218`) | Change |
|---|---|---|---|
| **Overall Checks Passed** | `17 / 23 PASSED` | **`24 / 24 PASSED`** | **+7 checks fixed (100%)** |
| **Ingestion & WebScraper** | `1 / 2 PASSED` (table headers lost) | **`3 / 3 PASSED`** | Fixed (`headerInChunk=1`, WebScraper `#` + table) |
| **Chunking Fidelity** | `1 / 2 PASSED` (section context lost) | **`2 / 2 PASSED`** | Fixed (boundary-clean + parent section) |
| **Retrieval Recall@5** | `100.0% (8/8)` | **`100.0% (8/8)`** | Preserved |
| **Retrieval Avg Precision@5** | `42.5%` | **`95.0%`** | **+52.5 pts** (`SolarX`/`VoltPro`: `0.20 → 1.00`) |
| **Negative / OOS Suppression** | `FAIL` (`ctx_chars=2059`, score `0.859`) | **`PASS` (`ctx_chars=0`, score `0.249`)** | Eliminated false retrieval |
| **Tenant Isolation (Qdrant + RAG)** | `Qdrant search`: `FAIL` (`1` point leaked on mismatch) | **`PASS` (`points_returned=0`, `leaked=NO`)** | Qdrant + MySQL double-enforced |
| **Same-Second Edit / Reindex Cache** | `FAIL` (`has_new=0, has_old=1`) | **`PASS` (`has_new=1, has_old=0`)** | Epoch + hash invalidation |
| **Live-LLM Grounding Accuracy (`qwen3:0.6b`)** | `85.7% (6/7)` (failed conflict resolution) | **`100.0% (7/7)`** | Conflict (`15%`) + Stale History (`5 years`) pass |
| **Live-LLM Hallucination / Cross-Doc Mixing** | `0.0%` (within test assertions; context had `1878` noise chars) | **`0.0%`** (`SolarX` context pruned `1878 → 221` chars) | Zero mixing; `-76%` prompt tokens on entity query |

### Read-Only Live Bot `859` (`catseye Team`, Untouched Vectors) Verification
Executed read-only against existing Bot `859` (`Doc 310` unmodified):
- `"suggest property in noida"` → Before: Noida property chunks dropped (`NoidaProj=no`) | **After:** `chunks=5`, `ctx=3291`, `top=0.770`, **`NoidaProj=YES`**
- `"I want to buy property in gurugram"` → Before: Gurugram truncated (`GurugramProj=no`, LLM abstained) | **After:** `chunks=5`, `ctx=3275`, `top=0.742`, **`GurugramProj=YES`**
- `"Godrej property"` → **After:** `chunks=5`, `ctx=3176`, `top=0.815`, **`NoidaProj=YES GurugramProj=YES DubaiProj=YES`**
- `"what about Dubai?"` (after Noida turn) → **After:** rewritten `"residential projects offer what about Dubai?"`, `chunks=5`, `ctx=3096`, `top=0.920`, **`DubaiProj=YES`**
- `"What is the refund fee for booking cancellation in Bitcoin?"` → Before: `2,559` chars, `top=0.6673` | **After:** **`ctx=0`, `top=0.269`**

---

## 4. Regression & Verification Matrix

| Suite / Command | Result | Status | Scope / Notes |
|---|---|---|---|
| `php -l` (12 modified/new PHP files) | `0` syntax errors | **PASS** | All edited services, endpoints, and tests |
| `tests/test_rag_knowledge_accuracy.php` | `24 / 24 PASSED` | **PASS** | Live Qdrant + `nomic-embed-text` + `qwen3:0.6b` (`task-35218`) |
| `tests/test_stage1_multichannel_foundation.php` | `45 / 45 PASSED` | **PASS** | OAuth state, Crypto, Queue, Worker, WhatsApp & Telegram webhooks |
| `tests/test_stage1_runtime_acceptance.php` | `24 / 24 PASSED` | **PASS** | Live Website `chat.php` + `chat-stream.php` + WhatsApp + Telegram |
| `tests/test_stage2_instagram_direct.php` | `29 PASS, 0 FAIL, 1 BLOCKED` | **PASS** *(1 blocked)* | Instagram pipeline & security (`BLOCKED`: live Meta creds absent in `.env`) |
| `tests/test_stage3_1_facebook_messenger.php` | `30 PASS, 0 FAIL, 1 BLOCKED` | **PASS** *(1 blocked)* | Messenger pipeline & 24h window (`BLOCKED`: live Meta creds absent in `.env`) |
| `tests/test_stage3_1_1_remediation.php` | `32 PASS, 0 FAIL` | **PASS** | Webhook HMAC fail-closed, 24h window, Telegram save & regression |
| `tests/test_stage3_1_2_telegram_webhook.php` | `8 PASS, 0 FAIL` | **PASS** | Telegram `setWebhook` registration (mocked external API) |
| `tests/test_stage3_2b_gmail.php` | `30 PASS, 0 FAIL, 1 BLOCKED` | **PASS** *(1 blocked)* | Gmail OAuth/PubSub/RAG (`BLOCKED`: live Google creds absent in `.env`) |
| `tests/test_stage3_2c_microsoft_email.php` | `23 PASS, 0 FAIL, 1 BLOCKED` | **PASS** *(1 blocked)* | M365 Graph OAuth/Delta/RAG (`BLOCKED`: live MS creds absent in `.env`) |

*Note on Runtime Hygiene:* Verified Qdrant collection `chatbot_knowledge` is `status=green` with `425` points (all `rag-eval-%` temporary DB records = `0`, zero orphaned `rag-eval` Qdrant points).

---

## 5. Remaining Limitations & Optional Maintenance Notes

1. **Legacy Existing Documents (`Chunking`/`Payload`):** No existing customer Qdrant vectors (`chatbot_knowledge`) were deleted or re-indexed during this fix per safety guardrails. Existing documents uploaded before this fix keep their stored chunk text and legacy missing `organization_id` (`55` points) until edited or retried; runtime retrieval (`QdrantService` + `RAGService` improvements) already fixes ranking, truncation, and abstention for those documents. If operators later choose to backfill improved chunk headers/payload `organization_id` onto existing large documents (such as Bot `859` Doc `310`), they can run targeted single-document retry via the Knowledge Base UI Retry button (`POST /api/knowledge/retry.php`) or `DocumentIngestionService::ingest(..., forceReindex: true)` after taking a MySQL/Qdrant snapshot.
2. **External Provider Live Credentials:** Meta, Google, and Microsoft OAuth live tests remain `BLOCKED` by missing external provider credentials in `.env` (already noted in prior stage reports); `.env` was not modified.
3. **Small-Model Latency on CPU:** Using `qwen3:0.6b` on CPU, short pruned prompts (`~200–300` tokens) run in `~2–6s`, whereas larger multi-chunk real estate tables (`~870–915` tokens) take `~18–30s`. Switching Ollama models remains gated by explicit approval.
