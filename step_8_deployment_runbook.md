# STEP 8 — PRODUCTION DEPLOYMENT RUNBOOK

**Project:** Monk IT X AI Chatbot SaaS  
**Target Stack:** Docker Compose (Nginx + PHP 8.3-FPM + MySQL 8.0 + Qdrant + Ollama + Worker Supervision)

---

## 1. Preconditions

1. Target Linux host(s) with Docker & Compose v2 installed, firewall restricting `:3306`, `:6333`, `:11434`, and `:9000` to internal Docker/private network only (`80`/`443` via TLS proxy/Nginx).
2. Verified DNS A/AAAA records pointing to production domain (`APP_URL=https://<domain>`), valid TLS certificate, and external SMTP relay credentials ready.
3. Pre-deployment security blockers from `step_8_security_and_production_readiness.md` resolved and merged onto the clean release Git tag.
4. Authorized staging sign-off completed (public widget install + cross-origin lead submission + Razorpay test webhook replay).

---

## 2. Required Secrets & Environment Configuration (`.env`)

Populate on server via secret manager or root-owned `0600` `.env` (never commit `.env`):
- **Core App:** `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<production-domain>`
- **Database:** `DB_HOST=mysql`, `DB_PORT=3306`, `DB_DATABASE=chatbot`, `DB_USERNAME=<app_user>`, `DB_PASSWORD=<strong-32char>`
- **Vector / LLM:** `QDRANT_HOST=qdrant`, `QDRANT_PORT=6333`, `OLLAMA_HOST=ollama`, `OLLAMA_PORT=11434`
- **Payments:** `PAYMENT_GATEWAY_ENABLED=true`, `PAYMENT_GATEWAY_MODE=live`, `PAYMENT_CURRENCY=INR`, `RAZORPAY_KEY_ID=<live_key>`, `RAZORPAY_KEY_SECRET=<live_secret>`, `RAZORPAY_WEBHOOK_SECRET=<live_webhook_secret>`
- **Mail / Auth:** `MAIL_ENABLED=true`, `MAIL_HOST=<smtp>`, `MAIL_PORT=587`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_VERIFICATION_REQUIRED=true`, `FIREBASE_*`, `GOOGLE_CLIENT_ID`

---

## 3. Pre-Deploy Backup Procedure

```bash
# 1. Create timestamped MySQL + storage archive & SHA-256 manifest
docker exec ai-chatbot-php-1 php /var/www/html/bin/backup.php --output-dir=/var/www/html/storage/backups

# 2. Verify checksums locally
LATEST_BK=$(ls -1dt storage/backups/backup_* | head -n1)
(cd "$LATEST_BK" && sha256sum -c CHECKSUMS.sha256)

# 3. Sync encrypted archive off-server before applying migrations
# (e.g. aws s3 cp / rclone copy "$LATEST_BK" to immutable off-site bucket)
```

---

## 4. Ordered Deployment & Migration Validation

1. **Pull release & remove dev/test/backup artifacts** from `public/` (no `*.backup-*` or `*widget*test.html`).
2. **Start/update containers:**
   ```bash
   docker compose up -d --build
   ```
3. **Validate Nginx & PHP configs:**
   ```bash
   docker exec ai-chatbot-nginx-1 nginx -t
   docker exec ai-chatbot-php-1 php -i | grep -E "display_errors|expose_php|opcache.enable"
   ```
4. **Verify Ollama models & Qdrant collection:**
   ```bash
   curl -fsS http://127.0.0.1:6333/collections/chatbot_knowledge | jq .result.status
   docker exec ai-chatbot-ollama-1 ollama list
   ```
5. **Apply & validate SQL migrations sequentially** (record before/after count):
   ```bash
   docker exec ai-chatbot-mysql-1 mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" chatbot -e "SELECT id, migration, executed_at FROM schema_migrations ORDER BY id DESC LIMIT 10;"
   ```
6. **Verify database plan baselines (Free 3d/72h explicit trial; Starter/Pro/Enterprise 0 trial days):**
   ```bash
   docker exec ai-chatbot-mysql-1 mysql -u "$DB_USERNAME" -p"$DB_PASSWORD" chatbot -e "SELECT id, slug, price_inr, yearly_price_inr, trial_days, trial_eligible, is_active FROM plans ORDER BY id;"
   ```
7. **Start background workers & cron schedules:**
   - Supervisor/systemd daemon: `php /var/www/html/bin/automation-worker.php --daemon --sleep=2`
   - Cron (every 5 min): `php /var/www/html/bin/sla-monitor.php --once`
   - Cron (daily 02:00 UTC): `php /var/www/html/bin/backup.php --retention-days=14` (+ off-site sync script)
8. **Configure Razorpay Live Webhook URL:** `https://<production-domain>/api/billing/webhook.php` subscribing to `payment.captured`, `payment.failed`, `subscription.cancelled`, `subscription.halted` matching `RAZORPAY_WEBHOOK_SECRET`.

---

## 5. Post-Deployment Smoke Tests

1. `curl -fsS https://<domain>/api/health.php` -> `status: "healthy"`, `database: "ok"`, `vector_store: "ok"`, `ai_runtime: "ok"`, `storage.writable: true`.
2. Marketing (`/`, `/pricing/`) -> HTTP `200`; `GET /.env`, `GET /api/admin-bots.php.backup-db-namespace` -> HTTP `403`/`404`.
3. Create fresh staging smoke user -> verify signup leaves **No Active Plan** (`trial_used = 0`), then run one controlled test checkout/trial or Super Admin login check (`/admin/`, `/admin/billing/`, `/admin/subscriptions/` -> HTTP `200`, Knowledge `/admin/knowledge/` blocked).
4. Execute `php /var/www/html/bin/automation-worker.php --once --batch-size=5` & `php /var/www/html/bin/sla-monitor.php --once` -> both exit `0`.

---

## 6. Rollback & Recovery Instructions

1. **Application Rollback:** Checkout previous Git release tag -> `docker compose up -d --build php nginx` -> `docker exec ai-chatbot-nginx-1 nginx -s reload`.
2. **Database Restore (only if a failed migration corrupted schema — NEVER restore blindly over new customer transactions without backup snapshot first):**
   ```bash
   # Verify checksum before restore
   (cd "$LATEST_BK" && sha256sum -c CHECKSUMS.sha256)
   docker exec -i ai-chatbot-mysql-1 mysql -u root -p"$MYSQL_ROOT_PASSWORD" chatbot < "$LATEST_BK/database.sql"
   unzip -o "$LATEST_BK/storage_documents.zip" -d /var/www/html/storage/documents/
   ```
3. **Qdrant Recovery:** Recreate `chatbot_knowledge` (`768` dim, `Cosine`) and re-index existing `documents` via `DocumentIngestionService`.
