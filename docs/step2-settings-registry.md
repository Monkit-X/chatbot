# Step 2 Typed Settings Registry

Canonical registry source: [SystemSettingsRegistry.php](file:///d:/projects/ai-chatbot/app/Config/SystemSettingsRegistry.php).

## Group Reconciliation
Historical `system_settings.group_name` entries (`defaults`, `preferences`, `branding`, `general`, `security`, `advanced`, `maintenance`, `retention`, `billing`, `integrations`, `notifications`, `aimodels`, `tenants`) are preserved in MySQL without destructive key renames. `SystemSettingsRegistry` maps both canonical groups (`general`, `branding`, `defaults`, `tenants`, `aimodels`, `billing`, `integrations`, `notifications`, `security`, `advanced`, `maintenance`, `retention`) and historical aliases so legacy reads and API queries merge consistently.

## Key Summary & Validation Bounds
- **Infrastructure (`env_only = true`, non-editable):** `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_ENCRYPTION_KEY`, `APP_KEY`, `TRUSTED_PROXIES`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `OLLAMA_HOST`, `OLLAMA_PORT`, `QDRANT_HOST`, `QDRANT_PORT`, `MAIL_ENABLED`, `MAIL_VERIFICATION_REQUIRED`, `PAYMENT_GATEWAY_ENABLED`, `PAYMENT_GATEWAY_MODE`.
- **AI & RAG:**
  - `default_llm_model` (`qwen3:0.6b` fallback; validated against local Ollama chat catalogue, rejects embedding models)
  - `default_embedding_model` (`nomic-embed-text`, locked to 768-dim Qdrant compatibility)
  - `vector_dimension` (`768`, strictly locked)
  - `llm_temperature` (`float`, `0.0..2.0`, default `0.4`)
  - `llm_top_p` (`float`, `0.05..1.0`, default `0.9`)
  - `llm_max_tokens` (`int`, `32..4096`, default `350`)
  - `llm_context_window` (`int`, `512..32768`, default `2048`)
  - `vector_similarity_threshold` (`float`, `0.0..1.0`, default `0.45`)
  - `rag_top_k` (`int`, `1..20`, default `3`)
  - `rag_max_context_chars` (`int`, `200..12000`, default `1400`)
  - `rag_chunk_size` (`int`, `200..4000`, default `1000`)
  - `rag_chunk_overlap` (`int`, `0..1000`, default `150`, enforced `< rag_chunk_size`)
- **Webhooks & Rate Limits:** `webhook_connect_timeout` (`1..30`, default `3`, enforced `<= webhook_timeout`), `webhook_timeout` (`1..60`, default `5`), `webhook_retries` (`0..10`, default `3`), `webhook_backoff_base_seconds` (`5..600`, default `60`), `webhook_max_retry_delay` (`60..86400`, default `3600`), `webhook_retention_days` (`1..3650`, default `30`), `rate_limit_rpm` (`5..6000`, default `60`), `rate_limit_chat_rpm` (`5..1000`, default `30`), `rate_limit_presence_rpm` (`10..3000`, default `120`), `rate_limit_api_rpm` (`10..6000`, default `120`), `rate_limit_upload_per_5m` (`2..500`, default `20`), `rate_limit_signup_per_5m` (`2..200`, default `10`), `max_concurrent_streams` (`1..100`, default `10`), `sse_timeout_seconds` (`30..300`, default `180`), `max_upload_size_mb` (`1..100`, default `10`).
- **Auth, Maintenance, Billing, SMTP, Privacy & Retention:** `session_timeout_minutes` (`5..43200`, default `1440`), `max_failed_logins` (`3..20`, default `5`), `lockout_minutes` (`1..1440`, default `5`), `allow_self_serve_signup` (`bool`, `true`), `require_email_verify` (`bool`, `true`), `auto_provision_bot` (`bool`, `true`), `system_status` (`operational|maintenance`), `maintenance_message`, `maintenance_retry_after` (`30..86400`, default `300`), `razorpay_credentials_source` (`env|db`, default `env`), `smtp_credentials_source` (`env|db`, default `env`), `invoice_prefix` (`^[A-Za-z0-9_-]+$`, fallback `INV-`), `billing_currency`, `billing_legal_name`, `billing_address`, `debug_log_level` (`debug|info|warning|error|critical`), `log_raw_prompts` (`bool`, `true`), `mask_pii_telemetry` (`bool`, `true`), `data_retention_days` (`7..3650`, default `365`), `audit_retention_days` (`30..3650`, default `365`).
- **Pending Future UI/Dispatcher Keys (`implemented = false`):** `company_logo`, `brand_primary_color`, `brand_secondary_color`, `brand_accent_color`, `platform_favicon`, `default_dashboard_view`, `default_ai_agent`, `default_free_messages_quota`, `default_free_docs_quota`, `default_storage_mb`, `billing_tax_rate` (plan-level `plans.gst_rate_percent` stays authoritative), `slack_webhook_url`, `whatsapp_phone_id`, `widget_cdn_url`, `alert_tenant_signup`, `alert_quota_exhausted`, `enforce_2fa_for_admins`.
