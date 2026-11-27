# Step 2 Super Admin Settings API Contracts

Endpoint: [public/api/admin/settings/index.php](file:///d:/projects/ai-chatbot/public/api/admin/settings/index.php)

## Authentication & Authorization
- `GET` (snapshot): `AdminAuth::requireLogin()`
- `GET ?action=diagnostics|effective_config|registry`: `AdminAuth::requireSuperAdmin()`
- `POST` (updates, `invalidate_cache`, `prune_retention_dry_run`): `AdminAuth::requireSuperAdmin()` + `AdminAuth::requireCsrfToken()`

## GET Contracts
1. `GET /api/admin/settings/index.php`
   - Response (`200`): `{ "success": true, "grouped": { ... }, "settings": { ... } }`
   - Sensitive values (`razorpay_key_secret`, `razorpay_webhook_secret`, `smtp_password`, `slack_webhook_url`) are masked as `'••••••••••••••••'`.
2. `GET /api/admin/settings/index.php?action=effective_config`
   - Response (`200`): `{ "success": true, "effective_config": { "<key>": { "group", "type", "effective_value", "has_value", "is_encrypted", "source", "default", "updated_at", "restart_required", "immediate", "consumer", "implemented", "secret", "editable" } } }`
3. `GET /api/admin/settings/index.php?action=diagnostics`
   - Response (`200`): `{ "success": true, "diagnostics": { "cache", "database", "encryption", "ai_runtime", "providers", "maintenance", "effective_config" } }` (zero secrets exposed).
4. `GET /api/admin/settings/index.php?action=registry`
   - Response (`200`): `{ "success": true, "registry": { "settings": { ... }, "infrastructure": { ... } } }`.

## POST Contracts
1. `POST /api/admin/settings/index.php` (Update settings)
   - Body: `{ "settings": { "<key>": <value>, ... }, "group": "<optional_group>" }`
   - Success (`200`): `{ "success": true, "message": "System settings updated successfully", "updated_count": N, "updated_keys": [...], "skipped_keys": [...] }`
   - Validation error (`422`): `{ "success": false, "error": "<validation reason>" }` (unknown keys, infra keys, out-of-range values, unapproved models, invalid provider switches).
   - Masked bullet placeholders (`••••`) preserve existing encrypted secrets untouched (`skipped_keys`).
   - Updates invalidate L1/L2 caches and write masked before/after changes to `audit_logs`.
2. `POST /api/admin/settings/index.php` with `{ "action": "invalidate_cache" }`
   - Clears L1 request cache, APCu entries (if enabled), and `storage/cache/*`.
3. `POST /api/admin/settings/index.php` with `{ "action": "prune_retention_dry_run" }`
   - Returns `{ "success": true, "report": { "dry_run": true, "policies": {...}, "eligible": {...}, "deleted": {...} } }`.
