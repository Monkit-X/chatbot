# Monk IT X AI Chatbot SaaS — Production Deployment Checklist

**Document Version:** 1.0.0  
**Phase:** Phase 8 Production Readiness & Hardening  
**Target Platform:** Monk IT X AI Chatbot SaaS  
**Classification:** Critical Operational Standard

---

## 1. Pre-Deployment Configuration Audit

- [ ] **Environment File (`.env`):**
  - [ ] `APP_ENV=production` is set (never `local` or `development`).
  - [ ] `APP_DEBUG=false` is enforced.
  - [ ] `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` set to secure, high-entropy credentials.
  - [ ] `RAZORPAY_KEY_ID` and `RAZORPAY_KEY_SECRET` set to live Razorpay API keys.
  - [ ] `RAZORPAY_WEBHOOK_SECRET` populated and matches Razorpay Dashboard webhook endpoint secret.
  - [ ] File permissions on `.env` restricted (`chmod 600 .env` or readable only by `www-data`).
- [ ] **Docker & Network Isolation:**
  - [ ] MySQL port `3306` is bound internally or protected by firewall; never exposed to public internet.
  - [ ] Ollama port `11434` and Qdrant port `6333` are internal container network endpoints only.
  - [ ] Nginx container is the sole public HTTP/HTTPS entry point.

---

## 2. Web Server & Security Hardening (Nginx & PHP)

- [ ] **HTTP Security Headers Enforced:**
  - [ ] `X-Content-Type-Options: nosniff`
  - [ ] `X-Frame-Options: SAMEORIGIN` (or `ALLOW-FROM` for widget embedder origins)
  - [ ] `X-XSS-Protection: 1; mode=block`
  - [ ] `Referrer-Policy: strict-origin-when-cross-origin`
  - [ ] `server_tokens off;` (no Nginx version disclosure)
- [ ] **Sensitive File Access Blocked:**
  - [ ] Direct access to `.env`, `.git`, `.sql`, `.log`, `.sh`, `.yml`, `.yaml`, `.ini`, `composer.*`, `Dockerfile` returns `403 Forbidden`.
- [ ] **SSE Streaming Optimization:**
  - [ ] `/api/chat-stream.php` configured with `fastcgi_buffering off;` and `proxy_buffering off;` to ensure instant AI token streaming without proxy delays.
- [ ] **PHP Runtime Hardening:**
  - [ ] `display_errors = Off`
  - [ ] `log_errors = On`
  - [ ] `expose_php = Off`
  - [ ] `upload_max_filesize = 25M`
  - [ ] `post_max_size = 30M`
  - [ ] `memory_limit = 256M`
  - [ ] `session.cookie_httponly = 1`
  - [ ] `session.cookie_samesite = Lax`

---

## 3. Database & Migration Baseline Verification

- [ ] **Migration Status:**
  - [ ] All 33 migrations up to `032_production_performance_and_reliability_indexes.sql` successfully applied and registered in `schema_migrations`.
- [ ] **Index Verification:**
  - [ ] `automation_queue`: `uq_queue_org_event` unique constraint and `idx_queue_poll` index verified.
  - [ ] `conversations`: `idx_conv_status_first_resp` and `idx_conv_bot_status_created` verified.
  - [ ] `documents`: `idx_docs_bot_status` verified.
  - [ ] `sla_breaches`: `idx_breaches_org_breached` verified.
  - [ ] `leads`: `idx_leads_bot_score` verified.
- [ ] **Baseline Backup:**
  - [ ] Full pre-deployment database dump created and verified with `bin/backup.php`.

---

## 4. Background Workers & Automation Infrastructure

- [ ] **Automation Queue Worker (`bin/automation-worker.php`):**
  - [ ] Supervisor / Systemd unit configured to manage background worker in daemon mode:
    ```bash
    php /var/www/html/bin/automation-worker.php --daemon --batch-size=50 --sleep=2 --max-jobs=500
    ```
  - [ ] Worker handles `SIGTERM` and `SIGINT` gracefully.
  - [ ] Atomic conditional locking verified to prevent race conditions across parallel workers.
- [ ] **SLA Monitor Runner (`bin/sla-monitor.php`):**
  - [ ] Crontab entry configured to run every 5 minutes:
    ```cron
    */5 * * * * docker exec ai-chatbot-php-1 php /var/www/html/bin/sla-monitor.php --once >> /var/log/monkitx-sla.log 2>&1
    ```
- [ ] **Automated Backup Cron (`bin/backup.php`):**
  - [ ] Daily backup scheduled at 02:00 UTC with 7-day retention policy:
    ```cron
    0 2 * * * docker exec ai-chatbot-php-1 php /var/www/html/bin/backup.php --retention-days=7 >> /var/log/monkitx-backup.log 2>&1
    ```

---

## 5. Application Security & Defenses

- [ ] **SSRF & DNS Rebinding Defenses:**
  - [ ] `WebhookService::isSafeUrl` and `executeDelivery` pin IP addresses via `CURLOPT_RESOLVE`.
  - [ ] `WebScraperService::fetchHtml` pins validated public IP addresses via `CURLOPT_RESOLVE`.
  - [ ] Private IP ranges (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 127.0.0.0/8, 169.254.0.0/16) and internal docker hostnames blocked.
- [ ] **File Upload Protections:**
  - [ ] MIME types verified via `finfo` magic bytes.
  - [ ] PDF header `%PDF` signature validated.
  - [ ] Lead CSV imports capped at 5 MB and maximum 1,000 rows per batch.
- [ ] **Session Security:**
  - [ ] `SaaSAuth::logout()` and `AdminAuth::logout()` invalidate session cookies, clear `$_SESSION`, and call `session_destroy()`.

---

## 6. Monitoring & Health Checks

- [ ] **Health Endpoint Operational:**
  - [ ] `GET /api/health.php` returns HTTP 200 OK with `status: "healthy"`.
  - [ ] Latency checks for MySQL, Qdrant, Ollama, and Queue reported accurately.
  - [ ] External monitoring tool (e.g. UptimeRobot, Datadog, Prometheus) configured to poll `/api/health.php` every 60 seconds.
- [ ] **Structured Logging:**
  - [ ] `App\Logging\Logger` logs to `storage/logs/app-YYYY-MM-DD.log`.
  - [ ] Automatic secret redaction verified for passwords, API keys, tokens, and webhook secrets.

---

## 7. Smoke Testing & Regression Sign-off

- [ ] All Phase test suites pass cleanly:
  - [ ] `test_phase1_marketing_auth.js`
  - [ ] `test_phase2_subscription_engine.js` & `test_phase2_unit.php`
  - [ ] `test_phase3_onboarding.js`
  - [ ] `test_phase4_super_admin.js`
  - [ ] `verify_complete_platform.js`
  - [ ] `test_phase5_conversation_operations.js`
  - [ ] `test_phase6_crm_integrations.js`
  - [ ] `test_phase7_automation_analytics.js`
  - [ ] `test_phase8_production_readiness.js`

---

## 8. Rollback Procedures

If critical defects or service outages occur immediately post-deployment:
1. Revert Nginx configuration and reload (`nginx -s reload`).
2. Roll back container images to the previous stable release tag.
3. If database changes must be rolled back, execute the pre-deployment backup per `docs/disaster_recovery_runbook.md`.
4. Verify system recovery via `/api/health.php`.
