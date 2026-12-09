\# Qwen3 Token Consumption Optimization Report

**Project:** Monk IT X AI Chatbot SaaS (`D:\projects\ai-chatbot`)  
**Stack:** PHP 8.3, Ollama (`qwen3:0.6b`), `nomic-embed-text`, Qdrant, Redis, MySQL 8.0  
**Scope:** Local Dev Implementation & Controlled A/B Validation (`docker-compose.prod.yml` untouched; not deployed to production)

---

## 1. Stage 0 Baseline Audit & Root Causes

Measured against live `qwen3:0.6b` (`prompt_eval_count`, `num_predict: 1`) on `bot_id = 859`, `organization_id = 1224`, `conversation_id = 413`, plus historical `usage_logs` rows `36, 38, 46, 48` (mean: `1,152.8` prompt tokens, `65.3` completion tokens, `1,218.0` total tokens, `39,516.8 ms` latency):

| Component (`1,167`-Token Canonical Request) | Measured Tokens | Share | Root Cause Identified |
|---|---:|---:|---|
| **RAG Context (Formatted)** | **873** | **74.8%** | `rag_top_k = 6`, `rag_max_context_chars = 3200`; `71` tokens spent repeating `[Source: ... \| Section: ...]` headers and `---` separators; `53` duplicate tokens (`152` chars) from overlap between chunks `#30` & `#31`. |
| **System Rules + ChatML Framing** | **168** | **14.4%** | `16` ChatML template framing + `28` default identity + `124` tokens of numbered `STRICT KNOWLEDGE BASE RULES` boilerplate. |
| **Conversation History (`LIMIT 6` − 1)** | **112** | **9.6%** | Unfiltered turns containing repeated `"Hi"` / `"Welcome..."` / `"hello"` / `"how are you"` boilerplate; no rolling summary (`180` tokens at `LIMIT 10` on Conv `379`). |
| **Current User Message** | **14** | **1.2%** | Preserved untouched (`NEVER` truncated). |
| **Smalltalk Bypass Gap** | **1,018** | — | Non-listed conversational messages like `"how are you"` (`usage_logs` ID `46`) triggered full RAG embedding + `qwen3:0.6b` inference (`28,727 ms`). |
| **Legacy UTF-8 Truncation Bug** | — | — | Pre-optimization `RAGService::buildContext()` used byte-level `substr()`, slicing multi-byte UTF-8 characters (`3–4`, `—`) and causing `json_encode` to fail (`Malformed UTF-8 characters`) on Case 5 baseline. |

---

## 2. Implemented Changes & Files Modified

### New Files
1. **[app/Services/PromptBuilder.php](file:///D:/projects/ai-chatbot/app/Services/PromptBuilder.php):**
   - Centralized prompt assembly used across all 4 channels (`chat-stream.php`, `chat.php`, `WhatsAppService`, `TelegramService`).
   - Compact KB grounding rules preserving safety rules, agent identity, visitor/language directives, `[Source: ...]` citations, and exact abstention sentence (`"I couldn't find this information in the provided Knowledge Base."`).
   - Priority-based token budgeting within `llm_context_window` (`2048` unchanged): protects safety rules, agent identity, and current user message (`never` truncated), prioritizes deduplicated RAG context, and elastically drops oldest history first if needed.
   - Safe pure-smalltalk matcher (`matchPureSmalltalk`) rejecting `?`, >32 chars, or domain questions so genuine KB queries never bypass RAG.
   - Adaptive `num_predict` cap inside `llm_max_tokens` (`180` for short factual lookups, `240` for standard queries, `350` for complex/multi-part/comparison requests) while keeping `num_ctx`, `temperature`, and streaming intact.
2. **[app/Services/ConversationMemoryService.php](file:///D:/projects/ai-chatbot/app/Services/ConversationMemoryService.php):**
   - Strict tenant/bot ownership check (`conversations INNER JOIN bots`) before loading any messages or summary.
   - Excludes current user turn, deduplicates consecutive boilerplate turns/greetings/older abstentions, condenses long prior assistant replies in active window, retains configurable `conversation_history_turns` (`4` default), and builds compact deterministic summaries stored authoritatively in MySQL (`conversations.context_summary`) with tenant/bot/conversation-scoped Redis cache (`monkitx:summary:org{org}:bot{bot}:conv{conv}`) and MySQL fallback.
3. **[database/migrations/047_qwen_token_optimization_and_summaries.sql](file:///D:/projects/ai-chatbot/database/migrations/047_qwen_token_optimization_and_summaries.sql):**
   - Idempotent migration adding `conversations.context_summary`, `summarized_until_message_id`, `summary_updated_at`, and nullable analytics columns on `usage_logs` (`system_tokens`, `history_tokens`, `summary_tokens`, `rag_tokens`, `user_tokens`, `cache_hit`, `cache_layer`, `estimated_tokens_saved`, `component_tokens_estimated`). Existing `usage_logs` rows remain unmodified.

### Modified Files
- **[app/Services/RAGService.php](file:///D:/projects/ai-chatbot/app/Services/RAGService.php):** Tenant/bot-scoped Redis cache keys (`monkitx:rag:org{org}:bot{bot}:...`), duplicate suppression, longest-match prefix/suffix chunk overlap removal (`25..350` chars), document-grouped `[Source: ...]` formatting (avoiding repeated titles/separators), UTF-8-safe `mb_strcut()` clean-boundary trimming, and retrieval cache telemetry metadata (`getLastMeta()`). Existing Qdrant vectors and KB documents were not modified or re-ingested.
- **[app/Config/SystemSettingsRegistry.php](file:///D:/projects/ai-chatbot/app/Config/SystemSettingsRegistry.php):** Removed duplicate definitions (`kb_only_mode`, `rag_hybrid_enabled`, `rag_cache_ttl_seconds`), set optimized defaults (`rag_top_k = 5`, `rag_max_context_chars = 2700`, `rag_cache_ttl_seconds = 120`, `conversation_history_turns = 4`).
- **[public/api/chat-stream.php](file:///D:/projects/ai-chatbot/public/api/chat-stream.php)** & **[public/api/chat.php](file:///D:/projects/ai-chatbot/public/api/chat.php):** Replaced inline history/prompt code with `PromptBuilder`, `ConversationMemoryService`, `RAGService`, adaptive output options, and component telemetry context while preserving SSE event protocol and JSON schema (`message` field in `chat.php`).
- **[app/Services/WhatsAppService.php](file:///D:/projects/ai-chatbot/app/Services/WhatsAppService.php)** & **[app/Services/TelegramService.php](file:///D:/projects/ai-chatbot/app/Services/TelegramService.php):** Unified with `ConversationMemoryService`, `RAGService` (`kb_only_mode` parity), and `PromptBuilder`.
- **[app/Services/AIUsageTracker.php](file:///D:/projects/ai-chatbot/app/Services/AIUsageTracker.php):** Records exact Ollama `prompt_eval_count`/`eval_count` (`tokens_estimated = 0`) alongside clearly flagged BPE-estimated component splits (`component_tokens_estimated = 1`), cache hits, and overlap/noise tokens saved, with schema-fallback compatibility.
- **[public/api/admin/usage/index.php](file:///D:/projects/ai-chatbot/public/api/admin/usage/index.php)**, **[public/admin/usage/index.html](file:///D:/projects/ai-chatbot/public/admin/usage/index.html)**, **[public/admin/usage/js/usage.js](file:///D:/projects/ai-chatbot/public/admin/usage/js/usage.js):** Added `component_analytics` summary (tracked requests, estimated component breakdown, Redis cache hit rate, overlap/noise saved) without fabricating values for legacy records.

---

## 3. Controlled A/B Validation Results (`bot_id = 859`, `qwen3:0.6b`)

All tests used identical queries, `bot_id = 859`, `org = 1224`, KB document (`doc_id = 310`), `num_ctx = 2048`, `temperature = 0.1`. Latency runs used local CPU-only Ollama (`stream: true`).

| Test Case | Baseline Prompt / Total Tok | Optimized Prompt / Total Tok | Prompt Reduction | Baseline -> Opt Total ms (Warm Cache) | Quality, Citations & Accuracy Check |
|---|---:|---:|---:|---:|---|
| **1. Smalltalk** (`"how are you"`) | 1,000 / 1,028 | **0 / 0** | **-100.0%** | 13,320 -> **33 ms** | Safe fast-path greeting; zero false KB bypass (`rag_chars = 0`). |
| **2. Factual Lookup** (`"give me contact number"`) | 951 / 1,000 | **702 / 718** | **-26.2%** | 12,331 -> 16,087 ms (**2 ms** RAG hit) | Exact number `+91-9953035559`; adaptive `num_predict = 180`. |
| **3. Property Recs** (`"suggest noida property"`) | 1,167 / 1,263 | **921 / 1,048** | **-21.1%** | 38,007 -> 45,848 ms (**4 ms** RAG hit) | Lists `Godrej Riverine (Sector 44, 3–4 BHK)`, `Samridhi Daksh Avenue (Sector 150, 3–5 BHK)`, `+91-9953035559`; stripped `154` overlap chars. |
| **4. Long Multi-Turn Follow-up** (`"details about Godrej Riverine"`) | 1,173 / 1,292 | **841 / 981** | **-28.3%** | 28,488 -> 46,856 ms (**2 ms** RAG hit) | Cites `[Source: deep-research-report.md]` with Sector 44, 3–4 BHK, availability; filtered `7` boilerplate history msgs. |
| **5. KB-Only Abstention** (`"godrej riverine rera number"`) | 957\* / 1,017\* | **747 / 760** | **-21.9%** | 41,365 -> **19,471 ms** (**3 ms** RAG hit) | Strict exact abstention (`"I couldn't find this information..."`); stripped `152` overlap chars. \*Baseline required `mb_strcut` fix due to legacy UTF-8 `substr()` crash. |
| **6. Complex Comparison** (`"Compare properties & services in Noida and Gurgaon"`) | 1,147 / 1,339 | **932 / 1,005** | **-18.7%** | 43,515 -> **31,167 ms** (**2 ms** RAG hit) | Accurately covers Noida & Gurgaon services/projects grounded in KB; `154` overlap chars removed. |

- **Mean Prompt Reduction across KB cases (Cases 2–6):** `1,079.0 -> 828.6` prompt tokens (**-23.2%**, `-250.4` tokens/request); including smalltalk (Cases 1–6): `1,065.8 -> 690.5` prompt tokens (**-35.2%**).
- **Redis Warm Retrieval Cache:** Hit on 100% of repeat retrieval checks (`5/5` KB cases, `cache_layer = redis_rag`, `2–4 ms` vs uncached retrieval).

---

## 4. Integration, Isolation & Blocker Status

### Verified Before Host Docker Engine Error
- **PHP Syntax (`php -l`):** Passed with `0` errors across all 10 created/modified PHP files (including the final `PromptBuilder.php` edit).
- **Database Migration `047`:** Applied cleanly (`001..047` `APPLIED`), preserving existing `usage_logs` records (`[35..39, 45..57, 61]`).
- **HTTP `/api/chat.php` & Component Analytics Persistence (`task-33109`):**
  - Smalltalk `"how are you"` returned HTTP `200`, `success: true`, zero LLM usage logged.
  - Factual `"give me contact number"` returned HTTP `200`, `+91-9953035559`, `5` sources, `usage_logs` persisted exact `prompt_tokens = 748`, `completion_tokens = 15`, `tokens_estimated = 0`, plus `system_tokens = 132`, `rag_tokens = 710`, `history_tokens = 30`, `user_tokens = 11`, `component_tokens_estimated = 1`.
- **SSE `/api/chat-stream.php`:** Streamed `status`, `start`, `token`, `done` cleanly with sources & timings, persisting single non-duplicate `usage_logs` row with `estimated_tokens_saved = 44`. *(Note: On `task-33109` under concurrent Ollama load, a second wording trial of `"What Noida projects are available?"` abstained once, prompting restoration of the `"Only if the context has zero relevant facts..."` wording in `PromptBuilder.php`, which passed `php -l` at `17:49:55`.)*
- **Multi-Tenant Isolation & Redis/MySQL Fallback (`task-33109`):** Verified `summary_generated = true`, `warm_redis_cache_hit = true` (`redis_summary`), `cross_tenant_blocked = true`, and `mysql_fallback_ok = true` when Redis was pointed to an unreachable port (`127.0.0.1:6399`).

### Not Verified / Blocked at Session End
1. **Docker Desktop Linux Engine `500 Internal Server Error`:** During final re-verification (`task-33122`), `//./pipe/dockerDesktopLinuxEngine` began returning HTTP `500` on Docker API requests and `http://localhost:8080/api/health.php` returned `HTTP:000`. Therefore:
   - Re-running `stage8_integration_checks.php` after fixing PHP 8 curl handle cleanup (`unset($chLogin)`) to verify HTTP `200` on `/api/admin/usage/index.php` (`component_analytics`) and the restored `PromptBuilder` wording on `/api/chat-stream.php` could not finish.
   - Any temporary test org/session created during cancelled `task-33122` before the engine stall could not be inspected/cleaned from MySQL after the engine error.
2. **External Webhooks & Live Chrome UI:** `WhatsAppService` and `TelegramService` were syntax-checked and aligned with `PromptBuilder`/`ConversationMemoryService`, but live Meta/Telegram webhooks were not invoked externally. Live Chrome DevTools rendering on `/admin/usage/` also awaits browser debugging availability.

---

## 5. Required Manual Actions Before Production Deployment

1. **Restart Docker Desktop** on the local Windows host and verify all containers (`docker compose ps`) and `http://localhost:8080/api/health.php` are healthy.
2. **Inspect/clean any leftover test row** from interrupted `task-33122` (`organizations` LIKE `Iso %`, `admins` LIKE `int_admin_%`, `conversations.session_id` LIKE `int_%`) and verify pre-existing `usage_logs` remain intact.
3. **Run final verification on local Docker:**
   - Test `POST /api/chat-stream.php` and `POST /api/chat.php` end-to-end with the restored `PromptBuilder.php` wording on `"What Noida projects are available?"`.
   - Open `http://localhost:8080/admin/usage/` in browser to verify the new `Prompt Component Attribution & Cache Telemetry` card renders with zero console/banner errors.
   - Optionally tune `conversation_history_turns`, `rag_top_k`, and `rag_max_context_chars` from Admin System Settings if you adjust KB chunk sizes in future uploads.
4. **Do NOT run KB re-ingestion or deploy to production** until local post-restart verification is signed off.
