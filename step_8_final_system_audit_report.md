# STEP 8 — FINAL SYSTEM AUDIT REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Directory:** `D:\projects\ai-chatbot`  
**Audit Date:** 2026-11-12  
**Readiness Classification:** `READY FOR CONTROLLED STAGING`

---

## 1. Change Control Baseline (Pre- & Post-Step 8)

- **Git Head:** `1c9646b` (`update files and fix in next commit`; dirty working tree spanning Steps 1–7 prior to Step 8)
- **Schema Migrations Baseline:** `34` rows in `schema_migrations` up to `034_step4_payment_hardening.sql` (0 new migrations introduced in Step 8)
- **Live Post-Test MySQL Baseline:**
  - `plans` (`4` rows): `free` (`id=1`, ₹0/₹0, `trial_days=3`, `trial_eligible=1`), `starter` (`id=2`, ₹1,999/₹19,990, `trial_days=0`, `trial_eligible=0`), `pro` (`id=3`, ₹2,499/₹24,990, `trial_days=0`, `trial_eligible=0`), `enterprise` (`id=4`, ₹7,999/₹79,990, `trial_days=0`, `trial_eligible=0`)
  - Primary test/root org (`id=1`, `Monk IT X`): `active`, plan `enterprise` (`active`, `2027-10-27 07:18:32`)
  - Post-suite table counts: `organizations=417`, `users=484`, `bots=410`, `documents=21`, `organization_subscriptions=393`, `billing_payments=262`, `billing_invoices=53`

---

## 2. Actual Architecture & Dependency Inventory (Workstream A)

| Layer | Expected / Documented | Verified Actual Runtime State |
| :--- | :--- | :--- |
| **Web / Ingress** | Nginx reverse proxy + PHP-FPM | `ai-chatbot-nginx-1` (`nginx:alpine`, `0.0.0.0:8080->8080`, `docker/nginx/default.conf`) |
| **App Runtime** | PHP 8.3 FPM + extensions | `ai-chatbot-php-1` (`PHP 8.3.33`, `PDO`, `pdo_mysql`, `curl`, `mbstring`, `openssl`, `sodium`, `zip`, `Zend OPcache`); **`pcntl` NOT installed** |
| **Database** | MySQL 8.0 (`chatbot`) | `ai-chatbot-mysql-1` (`MySQL 8.0.46`, `34` migrations applied, InnoDB) |
| **Vector Store** | Qdrant vector collection | `ai-chatbot-qdrant-1` (`qdrant/qdrant:latest`, `:6333`), collection `chatbot_knowledge` (`status=green`, `768`-dim `Cosine`, `344` points before Step 8 tests) |
| **LLM & Embeddings** | Ollama local inference | `ai-chatbot-ollama-1` (`ollama/ollama:latest`, `:11434`), models: `qwen3:0.6b`, `qwen3:1.7b`, `nomic-embed-text:latest` (`768`-dim) |
| **Worker CLI** | Background queue / SLA / backup scripts | Located in **`bin/`** (`bin/automation-worker.php`, `bin/sla-monitor.php`, `bin/backup.php`), NOT `scripts/` (which holds `verify_agent_active_reconciliation.php`). **No cron or supervisor daemon running inside containers (`crontab: not found`)**. |
| **Payment Gateway** | Razorpay REST + Webhooks | `PAYMENT_GATEWAY_ENABLED=true`, **`PAYMENT_GATEWAY_MODE=test`** (`app/Services/RazorpayClient.php`, `BillingService.php`) |
| **SMTP / OAuth** | Gmail SMTP + Firebase Auth | `MAIL_ENABLED=true`, `smtp.gmail.com:587` (TLS); Firebase web project `chatbot-167dc` (`FIREBASE_MESSAGING_SENDER_ID=442899036940`) |
| **Storage** | Local volumes | `./storage/documents`, `./storage/backups`, `./storage/cache`, `./storage/logs` (`mail.log`, `mail_error.log`) |

---

## 3. Modules Audited (Steps 1–7 & Phases 1–8)

1. **Marketing, Signup, OTP Verification & Google Login:** `/`, `/pricing/`, `/signup/`, `/login/`, `public/marketing/js/marketing.js`, `public/api/auth/{signup,login,verify-otp,send-otp,google-login,session,logout}.php`.
2. **Billing, Free Trial & Razorpay Checkout:** `BillingService.php`, `RazorpayClient.php`, `public/api/billing/{plans,trial,create-order,verify-payment,cancel,cancel-order,entitlements,history,invoice,order-status,overview,webhook}.php`.
3. **Centralized Entitlements Engine:** `SubscriptionEntitlementService.php` (`getEntitlements()`, `getFeatureFlags()`, `isSubscriptionOperational()`, `canCreateAgent()`, `canSendMessage()`, `canInviteTeamMember()`, `canUploadStorage()`, `reconcileActiveAgents()`).
4. **Onboarding, Knowledge Ingestion, RAG & Widget:** `OnboardingService.php`, `DocumentIngestionService.php`, `WebScraperService.php`, `RAGService.php`, `public/api/knowledge/*`, `public/api/widget/*`, `public/api/chat-stream.php`, `public/widget.js`.
5. **Super Admin Controls (Steps 5–7):** `AdminAuth.php`, `admin-shell.js`, `AdminBillingService.php`, `AdminSubscriptionService.php`, `/admin/`, `/admin/billing/`, `/admin/subscriptions/`, `/admin/knowledge` (removed & 404/401-blocked), `/admin/tenants/`, `/admin/users/`, `/admin/agents/`, `/admin/audit/`, `/admin/settings/`.
6. **CRM, Channels, Webhooks, Automations, Analytics & SLA:** `ContactService.php`, `LeadQualificationService.php`, `WhatsAppService.php`, `TelegramService.php`, `WebhookService.php`, `AutomationEngine.php`, `AnalyticsService.php`, `SentimentService.php`, `SLAService.php`, `TranslationService.php`, `bin/*`.

---

## 4. Defects & Risks Remediated During Step 8 Final Review & Step 7 Closeout

1. **Canceled Paid Subscription Period-End Access & Expiry (`SubscriptionEntitlementService.php`, `BillingService.php`, `AdminSubscriptionService.php`):**
   - **Defect:** Admin cancellation set `status='canceled', cancel_at_period_end=1`, but `isSubscriptionOperational()` returned `false` immediately and `getOrganizationSubscription()` never transitioned `canceled` records to `expired` at `current_period_end`.
   - **Fix:** Preserved paid operational access (`price_paise > 0 && cancel_at_period_end == 1 && current_period_end > time()`), blocked deleted/suspended organizations (`organization_status`), and auto-expired canceled subscriptions (`status='expired'` + paused bots) at/after `current_period_end`. Verified `28/28` in `test_step7_final_lifecycle_review.js`.
2. **Responsive Conversations Back-Button ID Mismatch (`public/dashboard/conversations/js/conversations.js:375`):**
   - **Defect:** Reproduced failure (`50 PASSED, 1 FAILED` in `test_responsive_design_suite.js`): `btnConversationsBack` identifier was missing from dynamically rendered mobile Back button.
   - **Fix:** Added `id="btnConversationsBack"` preserving `onclick="handleMobileBack()"`. Re-test passed `51/51`.
3. **Google Login Audience, Email Verification & Org-1 Fallback (`public/api/auth/google-login.php`):**
   - **Defect:** `verifyGoogleIdToken()` did not reject `email_verified=false` or validate `aud`; missing org membership defaulted `$orgId` to `1` (`?? 1`).
   - **Fix:** Enforced verified email, matched `aud` against configured `GOOGLE_CLIENT_ID`/`FIREBASE_PROJECT_ID`/`FIREBASE_MESSAGING_SENDER_ID`, and returned HTTP `403` when no workspace membership exists.
4. **OTP Brute-Force Rate Limit, Type Allowlist, Suspended Re-Activation & Error Disclosure (`public/api/auth/verify-otp.php`):**
   - **Fix:** Enforced `RateLimiter::enforce(...)` (`10 / 300s`), allowlisted `type` (`signup_otp`, `email_verify`), rejected `suspended`/`deleted` user or org status (`HTTP 403`), and sanitized HTTP 500 JSON message.
5. **Public Backup Source Exposure Bypassing Nginx Regex (`docker/nginx/default.conf:97`):**
   - **Defect:** `.backup-db-namespace`, `.backup-lead-phase`, `.backup-corruption` in `public/` served raw source text because Nginx regex required trailing `$`.
   - **Fix:** Updated regex to `\.(env|git|sql|log|sh|bak|backup|swp|yml|yaml|ini)(-|$)` and reloaded Nginx. Verified HTTP `403` live.
6. **Sub-Admin Privilege Escalation on Platform Secrets (`public/api/admin/settings/index.php:64`):**
   - **Fix:** Added `AdminAuth::requireSuperAdmin()` on `POST` so `sub_admin` cannot alter Razorpay/SMTP/security settings (verified HTTP `403`).
7. **Server Path/Line Leak on Upload Exception (`public/api/knowledge/upload.php:356`):**
   - **Fix:** Removed `'file'` and `'line'` keys from HTTP `500` JSON response and logged internally via `error_log()`.
8. **Deterministic Storage Unit Fixture (`tests/test_storage_unit.php`):**
   - **Fix:** Switched from suspended org `7` (`2026-10-30`) to an ephemeral transaction-rolled-back active Free org, restoring `59/59` pass on `test_knowledge_base_plan_limits.js`.

---

## 5. Remaining Risks & Non-Remediated Architectural Observations

- Remaining medium/low security hardening items, unverified external integrations (public widget host, live Razorpay charges, live WhatsApp/Telegram APIs), and infrastructure items (worker daemon supervision, `pcntl`, `App\Logging\Logger` wiring, Nginx header inheritance overrides, off-server encrypted backups + isolated restore verification, `APP_ENV=production` / `APP_DEBUG=false` / HTTPS) are itemized in full in `step_8_security_and_production_readiness.md` and `step_8_final_completion_report.md`.
