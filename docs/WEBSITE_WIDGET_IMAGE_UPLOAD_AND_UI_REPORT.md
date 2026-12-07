# Website Widget Image Uploads & UI/UX Improvements Report

**Project:** Monk IT X AI Chatbot SaaS  
**Scope:** Customer Workspace → Channels → Website Widget  
**Date:** 2026-12-07  

---

## 1. Audit Findings

1. **Text-Only Avatar Input & Missing Launcher Icon:** `public/dashboard/channels/index.html` exposed only a raw `<input type="url" id="widgetAvatarUrl">` text field for the Bot Logo/Avatar and had no setting or uploader for a custom **Chat Launcher Icon**.
2. **Missing Server-Side WebP Conversion:** The local PHP 8.3 container (`docker/php/Dockerfile`) lacked the `gd` extension and `libwebp-dev` / `libjpeg62-turbo-dev` / `libpng-dev` libraries (`extension_loaded('gd') === false`, `function_exists('imagewebp') === false`), preventing server-side WebP conversion.
3. **Preview & Widget Gaps:**
   - The Live Widget Preview mockup in `public/dashboard/channels/index.html` (`#mockupChatWindow`, `#mockupLauncherBtn`) did not render the bot avatar in the header/messages or a custom launcher icon on the floating button.
   - `public/widget.js` rendered the header avatar (`config.avatar_url`) but did not render `config.avatar_url` beside AI message bubbles or `config.launcher_icon_url` on the floating launcher button.
4. **Responsive Layout Issues:** `public/dashboard/channels/index.html` contained inline `grid-template-columns: repeat(3, ...)` and `repeat(4, ...)` styles that did not collapse on tablet/mobile viewports (`768px`, `430px`), and `.widget-workbench` / `.widget-config-column` / `.widget-preview-column` lacked `min-width: 0` grid guards.

---

## 2. Modified & Added Files

- [docker/php/Dockerfile](file:///D:/projects/ai-chatbot/docker/php/Dockerfile): Added `libwebp-dev`, `libjpeg62-turbo-dev`, `libpng-dev`, `docker-php-ext-configure gd --with-webp --with-jpeg`, and `gd` extension installation.
- [app/Services/WidgetSettingsService.php](file:///D:/projects/ai-chatbot/app/Services/WidgetSettingsService.php): Added `launcher_icon_url` normalization via `sanitizeUrl()`.
- [public/api/channels/widget/upload-image.php](file:///D:/projects/ai-chatbot/public/api/channels/widget/upload-image.php): New authenticated, CSRF-protected endpoint for uploading `avatar` and `launcher` images (JPG, JPEG, PNG, WebP up to 2 MB), validating real MIME & dimensions, converting server-side via GD (`imagewebp`) with `RIFF....WEBP` signature verification, and storing in Cloudflare R2 (when configured) or `storage/uploads/widget/<org_id>/<bot_id>/<unique>.webp`.
- [public/api/widget/asset.php](file:///D:/projects/ai-chatbot/public/api/widget/asset.php): New secure asset proxy serving `.webp` widget assets with strict filename regex validation, draft tenant isolation (requiring authenticated matching organization session when not yet published in `bots.widget_settings`), `ETag` caching, `X-Content-Type-Options: nosniff`, and R2/local backend support.
- [public/api/channels/widget/update/index.php](file:///D:/projects/ai-chatbot/public/api/channels/widget/update/index.php): Added cleanup of replaced/removed `avatar_url` and `launcher_icon_url` assets on **Save & Publish** (R2 `deleteObject` or local file unlink) to prevent orphaned files.
- [public/dashboard/channels/index.html](file:///D:/projects/ai-chatbot/public/dashboard/channels/index.html): Replaced the Bot Logo/Avatar URL input with two full drag-and-drop uploaders (`Bot Logo / Avatar` and `Chat Launcher Icon`), updated preview mockup header/message/launcher markup, and replaced inline fixed-column grids with responsive CSS classes.
- [public/dashboard/channels/channels.css](file:///D:/projects/ai-chatbot/public/dashboard/channels/channels.css): Added uploader card/dropzone/progress/feedback styles, mockup avatar/launcher styles, `minmax(0, ...)` grid guards, and responsive breakpoints (`<= 1120px`, `<= 768px`, `<= 520px`).
- [public/dashboard/channels/js/widget-customizer.js](file:///D:/projects/ai-chatbot/public/dashboard/channels/js/widget-customizer.js): Implemented drag-and-drop and file-browse uploaders, `XMLHttpRequest` progress bars, client/server validation, draft asset cleanup on Remove, immediate Live Preview updates without publishing before Save & Publish, and agent-switching population.
- [public/dashboard/channels/js/channels.js](file:///D:/projects/ai-chatbot/public/dashboard/channels/js/channels.js): Passed `selected_bot.id` to `WidgetCustomizer.populate()`, merged `extraPayload` into local `currentWidgetData.widget_settings` on save, and kept the submit button label consistent (`Save & Publish`).
- [public/widget.js](file:///D:/projects/ai-chatbot/public/widget.js): Rendered `config.launcher_icon_url` on the floating launcher button (with `onerror` fallback and default SVG restoration when cleared) and `config.avatar_url` in both header and AI message rows (preserving streaming, markdown, feedback, dragging, and click behavior).

---

## 3. Database & Storage Notes

- **No database migration required:** Asset URLs (`avatar_url`, `launcher_icon_url`) are stored in the existing `bots.widget_settings` JSON column.
- **Storage behavior:** When Cloudflare R2 is configured (`R2StorageService::isConfigured()`), converted WebP assets are stored in R2 under `widget-assets/org-<org_id>/bot-<bot_id>/<filename>.webp`. In the local environment where R2 credentials are not configured (`configured: false`), assets are stored outside `public/` under `storage/uploads/widget/<org_id>/<bot_id>/<filename>.webp` and served exclusively via `/api/widget/asset.php`.

---

## 4. Security Checks Implemented & Verified

- **Authentication & Permissions:** `upload-image.php` enforces `SaaSAuth::requireLogin()`, `SaaSAuth::requireOperationalSubscription()`, `channels.manage` / `integrations.manage` / `agents.update`, `SaaSAuth::requireCsrfToken()`, `RateLimiter::enforce()`, and `SaaSAuth::requireBotAccess($botId)`.
- **MIME, Size & Image Validation:** Enforces 2 MB limit (`WIDGET_IMAGE_MAX_BYTES = 2097152`), `finfo_file` MIME check (`image/jpeg`, `image/png`, `image/webp`), `getimagesize()` validation (`<= 4096x4096`), and GD re-encoding to WebP.
- **Tenant Isolation:** Cross-organization upload attempts and cross-organization draft asset fetches return HTTP `403`.
- **Safe Draft vs Published Lifecycle:** Uploaded images do not appear in `/api/widget/config.php` until **Save & Publish** is executed. Failed uploads preserve previously saved assets.

---

## 5. Executed Test Results

### A. PHP Syntax Verification (`php -l`)
All modified/new PHP files passed with `No syntax errors detected`:
- `app/Services/WidgetSettingsService.php`
- `public/api/channels/widget/upload-image.php`
- `public/api/widget/asset.php`
- `public/api/channels/widget/update/index.php`

### B. Automated End-to-End HTTP & Storage Test (`e2e_widget_images_verify.php` via Nginx + PHP-FPM + MySQL)
All checks passed (`exit code 0`), and all disposable test records/files were cleaned up afterward:
1. **GD & WebP Check:** `{"gd":true,"imagewebp":true}`
2. **Security Rejections:** Non-image fake `.png` rejected with `HTTP 415`; `> 2 MB` file rejected with `HTTP 413`; cross-organization upload rejected with `HTTP 403`.
3. **Upload & WebP Conversion:** PNG (`avatar`) and JPEG (`launcher`) uploads returned `HTTP 200`, `mime_type: "image/webp"`.
4. **Draft Preview & Tenant Isolation:** Org 1 fetched draft avatar (`HTTP 200`, `Content-Type: image/webp`, verified `RIFF....WEBP` bytes); Org 2 received `HTTP 403`.
5. **Pre-Publish Isolation:** `/api/widget/config.php` returned empty `avatar_url` and `launcher_icon_url` prior to **Save & Publish**.
6. **Save & Publish + Public Widget Delivery:** After `POST /api/channels/widget/update/` (`HTTP 200`), `/api/widget/config.php` returned matching `avatar_url` and `launcher_icon_url`, and unauthenticated `GET /api/widget/asset.php` returned `HTTP 200` `image/webp` (`RIFF....WEBP`).
7. **Replace, Remove & Orphan Cleanup:** Replacing `avatar` and clearing `launcher_icon_url` on **Save & Publish** deleted both old `.webp` files from disk (`old_av_deleted=YES`, `old_ln_deleted=YES`) and restored `launcher_icon_url: ""` in `/api/widget/config.php`.

### C. HTTP Asset Availability Check
Verified `HTTP 200` on `/dashboard/channels/`, `/dashboard/channels/channels.css`, `/dashboard/channels/js/widget-customizer.js`, and `/widget.js`.

---

## 6. Remaining / Blocked Items

- **Live Chrome Browser / Visual Viewport Verification:** Automated Chrome DevTools testing was blocked because Chrome remote debugging was not active on the host (`Could not find DevToolsActivePort for chrome at C:\Users\dell\AppData\Local\Google\Chrome\User Data\DevToolsActivePort`). Visual inspection in Chrome at `1920px`, `1440px`, `1366px`, `768px`, and `430px` should be performed once Chrome is available or remote debugging is enabled.
