# Step 2 Architecture — Central Settings Engine & Runtime Wiring

## Overview
Step 2 connects the existing MySQL `system_settings` table and Super Admin settings API cleanly to runtime application services through a centralized, type-safe, cache-backed configuration layer without breaking existing bootstrapping or modifying frontend HTML/JS.

## Core Components
- [SystemSettingsRegistry.php](file:///d:/projects/ai-chatbot/app/Config/SystemSettingsRegistry.php): Defines all supported `system_settings` keys, canonical groups, historical legacy group aliases, scalar data types, numeric bounds, enum allowlists, validation rules, secret/env boundaries, restart vs. immediate semantics, and runtime consumer mappings.
- [SystemSettingsService.php](file:///d:/projects/ai-chatbot/app/Services/SystemSettingsService.php): Authoritative runtime configuration resolver with typed accessors (`get`, `getBoolean`, `getInteger`, `getFloat`, `getString`, `getRuntime`, `getGroup`), validated atomic updates (`set`, `setMany`), explicit provider resolution (`resolveProviderConfig('razorpay'|'smtp')`), Ollama model resolution (`resolveLlmModel`), maintenance mode enforcement (`isMaintenanceMode`, `getMaintenanceState`, `enforceMaintenance`), retention dry-run/cleanup (`pruneRetention`), and redacted diagnostics (`getDiagnostics`, `getEffectiveConfig`).
- Two-Tier Runtime Cache:
  - **L1 Request Cache:** Static PHP array (`SystemSettingsService::$requestCache`, 30s TTL window), guaranteeing zero database queries inside SSE token-streaming loops and repeat lookups.
  - **L2 Cross-Process Shared Cache:** Uses APCu (`apcu_fetch`/`apcu_store`) when `apcu_enabled()`, or an atomic temp-file + `rename()` JSON cache (`storage/cache/system_settings_cache.json`, 30s bounded TTL) so PHP-FPM workers and CLI scripts share cached state consistently even when APCu is not installed (`apcu_loaded=false` in this stack).
  - **Cache Invalidation:** `SystemSettingsService::invalidateCache()` resets L1 state, deletes APCu entries, and removes shared JSON caches immediately upon `set()`/`setMany()` commits or manual `POST action=invalidate_cache`.

## Bootstrapping Safety
- `App\Config\Config` continues to read only `getenv()`, `$_ENV`, `$_SERVER`, and `.env` so database bootstrap (`Database::getConnection()`) never triggers recursive database lookups.
- `Logger` uses a recursion guard (`Logger::$resolvingSettings`) and falls back safely to PHP `error_log()` if DB reads fail.
