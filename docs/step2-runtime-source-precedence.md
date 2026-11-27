# Step 2 Configuration Source Precedence

Implemented in [SystemSettingsService.php](file:///d:/projects/ai-chatbot/app/Services/SystemSettingsService.php).

## Precedence Categories

1. **Category A — Infrastructure-Only Keys (`env` strictly authoritative):**
   - Keys such as `APP_ENCRYPTION_KEY`, `APP_KEY`, `TRUSTED_PROXIES`, `DB_*`, `OLLAMA_*`, `QDRANT_*`, `MAIL_ENABLED`, `PAYMENT_GATEWAY_ENABLED`, `PAYMENT_GATEWAY_MODE` are read solely from environment/process config (`Config::get()`).
   - `SystemSettingsRegistry::normalizeAndValidate()` rejects any attempt to modify infrastructure keys through `system_settings` or the Super Admin API (`HTTP 422`).
2. **Category B — Platform Runtime Policies (`db` -> `default`):**
   - Non-secret runtime parameters resolve from validated MySQL `system_settings` (via L1/L2 cache) and fall back to registry defaults preserving pre-Step-2 runtime behavior.
3. **Category C — Explicit Provider Credentials (`razorpay`, `smtp`):**
   - **Default Mode (`env`):** All existing installations default to `razorpay_credentials_source = 'env'` and `smtp_credentials_source = 'env'`, reading credentials via `Config::get()`.
   - **Explicit Database Mode (`db`):** Activated only when a Super Admin explicitly saves `razorpay_credentials_source = 'db'` or `smtp_credentials_source = 'db'`. `SystemSettingsService::validateProviderSourceActivation()` verifies that required host/key ID fields and valid AES-256-GCM encrypted secrets (`enc:v1:...`) exist and decrypt cleanly before committing.
   - **Fail-Closed Safety:** When set to `'db'`, `resolveProviderConfig()` decrypts DB secrets via `CryptoService::decrypt()` and fails closed on missing/unencrypted/empty secrets rather than silently mixing sources. `MAIL_ENABLED` and `PAYMENT_GATEWAY_ENABLED` remain environment-level operational kill switches.
