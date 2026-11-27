# Step 2 Deployment & Rollback Guide

## Deployment Notes
1. No database schema migration beyond applied migration `039_security_hardening.sql` was required (`system_settings.is_encrypted` is reused cleanly).
2. Ensure `APP_ENCRYPTION_KEY` (32-byte AES-256-GCM key) remains set in `.env` and loaded into `ai-chatbot-php-1`.
3. Existing installations default to `razorpay_credentials_source = 'env'` and `smtp_credentials_source = 'env'` so live payment and email providers remain unaffected on deploy.
4. Keep `system_status = 'operational'` unless intentionally starting a maintenance window (`503` enforcement).
5. Ensure `storage/cache/` and the container temp directory (`/tmp/monkitx_sse_slots/`) are writable by `www-data` in PHP-FPM for cross-worker cache coherence (`system_settings_cache.json`, `ollama_models_cache.json`) and concurrent SSE slot locks.

## Rollback Procedure
1. **Immediate Runtime Revert (zero code change):**
   - Switch `razorpay_credentials_source` or `smtp_credentials_source` back to `'env'` and set `system_status` to `'operational'` via Super Admin API or SQL:
     ```sql
     UPDATE system_settings SET setting_value='operational' WHERE setting_key='system_status';
     UPDATE system_settings SET setting_value='env' WHERE setting_key IN ('razorpay_credentials_source','smtp_credentials_source');
     ```
   - Remove shared cache file `storage/cache/system_settings_cache.json` (`rm -f storage/cache/system_settings_cache.json`).
2. **Code Rollback:**
   - All changes are purely PHP backend code edits/additions with zero destructive schema alterations (`git checkout` on modified PHP files + removing `app/Config/SystemSettingsRegistry.php` and `app/Services/SystemSettingsService.php`, plus restoring `public/api/admin/settings/index.php`).
   - Run `php -l` across `app/` and `public/`, clear `storage/cache/`, and verify `GET /api/health.php`.
