# Monk IT X AI Chatbot SaaS — Disaster Recovery Runbook

**Document Version:** 1.0.0  
**Target Environment:** Production  
**Last Updated:** November 2026  
**Status:** Approved & Verified

---

## 1. Executive Summary & Recovery Objectives

| Metric | Target | Description |
|---|---|---|
| **RPO (Recovery Point Objective)** | **< 24 Hours** | Maximum acceptable data loss duration. Satisfied by daily automated database and document snapshots, plus write-ahead transaction durability. |
| **RTO (Recovery Time Objective)** | **< 60 Minutes** | Target time from disaster declaration to full service availability across web, API, AI runtime, and vector search. |
| **Integrity Target** | **100% SHA-256** | All backups are accompanied by cryptographic checksums verified before any restoration attempt. |

---

## 2. Platform Architecture & Data Storage Domains

The Monk IT X SaaS platform persists state across three primary domains:

1. **Relational Database (`MySQL 8.0`):**
   - Tenancy, organizations, users, roles, permissions.
   - Subscription plans, trial states, invoices, billing records.
   - Bots, documents metadata, conversations, SSE messages.
   - CRM contacts, leads, webhooks, automation rules, and SLA tracking.
2. **Unstructured File Storage (`storage/`):**
   - Ingested knowledge documents (PDF, TXT, MD) under `storage/documents/{botId}/`.
   - Application logs under `storage/logs/`.
   - Automated backups under `storage/backups/`.
3. **Vector Database (`Qdrant`):**
   - Dense vector embeddings for document chunks and RAG knowledge retrieval.
   - Fully re-indexable from `documents` and `storage/documents/` if necessary.

---

## 3. Automated Backup Procedures

### 3.1 Backup Engine (`bin/backup.php`)

The platform includes an automated backup CLI tool:

```bash
# Execute standard backup
docker exec ai-chatbot-php-1 php /var/www/html/bin/backup.php

# Execute with custom retention policy (e.g., 14 days)
docker exec ai-chatbot-php-1 php /var/www/html/bin/backup.php --retention-days=14

# Dry-run test mode
docker exec ai-chatbot-php-1 php /var/www/html/bin/backup.php --dry-run
```

### 3.2 Scheduled Cron Execution

Add the following entry to the host system crontab to execute daily backups at 02:00 UTC:

```cron
0 2 * * * docker exec ai-chatbot-php-1 php /var/www/html/bin/backup.php >> /var/log/monkitx-backup.log 2>&1
```

### 3.3 Output Artifacts

Each execution creates a timestamped bundle under `storage/backups/backup_YYYYMMDD_HHMMSS/`:
- `database.sql`: Full SQL dump with table schemas, constraints, and data.
- `storage_documents.zip`: Compressed archive of all customer knowledge documents.
- `manifest.json`: Metadata, file sizes, timestamps, and cryptographic hashes.
- `CHECKSUMS.sha256`: SHA-256 checksums for integrity verification.

---

## 4. Restoration Procedures

### Phase 1: Pre-Restoration Verification & Environment Preparation

1. **Stop active traffic to prevent partial writes:**
   ```bash
   docker stop ai-chatbot-nginx-1
   ```
2. **Locate and verify backup integrity:**
   ```bash
   cd /var/www/html/storage/backups/backup_YYYYMMDD_HHMMSS
   sha256sum -c CHECKSUMS.sha256
   ```
   *Do NOT proceed if any checksum verification fails.*

### Phase 2: MySQL Database Restoration

1. **Drop existing database and re-create schema container:**
   ```bash
   docker exec -i ai-chatbot-mysql-1 mysql -u root -p${MYSQL_ROOT_PASSWORD} -e "DROP DATABASE IF EXISTS chatbot; CREATE DATABASE chatbot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   ```
2. **Import verified SQL dump:**
   ```bash
   docker exec -i ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot < database.sql
   ```
3. **Verify table count and latest migrations:**
   ```bash
   docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'chatbot'; SELECT migration, executed_at FROM schema_migrations ORDER BY id DESC LIMIT 5;"
   ```

### Phase 3: Storage Documents Restoration

1. **Extract document archives into storage path:**
   ```bash
   unzip -o storage_documents.zip -d /var/www/html/storage/documents/
   ```
2. **Verify permissions:**
   ```bash
   chmod -R 755 /var/www/html/storage/documents
   chown -R www-data:www-data /var/www/html/storage
   ```

### Phase 4: Qdrant Vector Collection Rebuilding (If Vector Store Damaged)

If Qdrant persistence was corrupted or wiped:
1. Ensure Ollama embedding service is operational (`http://ollama:11434/api/tags`).
2. Run document re-ingestion job or re-index endpoint:
   ```bash
   docker exec ai-chatbot-php-1 php -r "
   require 'vendor/autoload.php';
   use App\Database\Database;
   use DocumentIngestionService;
   $pdo = Database::getConnection();
   $docs = $pdo->query('SELECT id, bot_id, file_path, file_type FROM documents WHERE status != \'FAILED\'')->fetchAll();
   $svc = new DocumentIngestionService();
   foreach (\$docs as \$d) {
       echo 'Re-indexing Doc #' . \$d['id'] . PHP_EOL;
       \$svc->ingest((int)\$d['bot_id'], (int)\$d['id'], '/var/www/html/' . \$d['file_path'], \$d['file_type']);
   }
   "
   ```

### Phase 5: Post-Restoration Health Validation

1. **Restart Nginx and background workers:**
   ```bash
   docker start ai-chatbot-nginx-1
   ```
2. **Execute comprehensive health check:**
   ```bash
   curl -i http://localhost:8080/api/health.php
   ```
   *Expected response: HTTP 200 OK, `"status": "healthy"`, all component checks `ok`.*
3. **Run platform sanity test suite:**
   ```bash
   node tests/verify_complete_platform.js
   ```

---

## 5. Escalation Contacts & Roles

| Role | Responsibility | Contact Protocol |
|---|---|---|
| **Incident Commander** | Declares DR state, coordinates engineering | Internal Slack `#incident-response` |
| **Lead DBA / Infrastructure** | Executes backup verification & DB restoration | Emergency Pager / Direct Call |
| **Security Officer** | Reviews breach origin or integrity failures | security@monkitx.com |
| **Customer Success Lead** | Manages tenant notifications & status page | status.monkitx.com |
