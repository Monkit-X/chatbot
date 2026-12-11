# Widget Upload CSRF Fix & Custom CSS Implementation Report

**Repository:** `D:\projects\ai-chatbot`  
**Scope:** Customer Workspace → Website Widget (`Appearance & Behavior`, image upload/removal endpoints, embed config delivery, and live `widget.js` rendering)  
**Date:** 2026-12-10

---

## 1. Root Cause Analysis — Image Upload CSRF Errors

1. **Shadowed `getCsrfToken()` returning empty strings (`public/dashboard/channels/js/widget-customizer.js`):**
   - `public/dashboard/components/sidebar.js` stores the active PHP session CSRF token from `/api/auth/session.php` in `window.__csrfToken` / `window.__saasSession.csrf_token`, exports `window.getCsrfToken()`, and wraps `window.fetch` to auto-inject `X-CSRF-Token` on same-origin mutating `/api/*` requests.
   - `sidebar.js` does not set `window.CSRF_TOKEN`, render a `<meta name="csrf-token">`, or wrap `XMLHttpRequest`.
   - `widget-customizer.js` previously defined a private `getCsrfToken()` checking only `window.CSRF_TOKEN` and `<meta name="csrf-token">`, returning `""`.
   - `uploadWidgetImage()` used `new XMLHttpRequest()` (to report progress via `xhr.upload.onprogress`), bypassing `window.fetch` auto-injection and omitting both the `X-CSRF-Token` header and `csrf_token` form field — causing `SaaSAuth::requireCsrfToken()` in `public/api/channels/widget/upload-image.php` to fail with `HTTP 403 Invalid or missing CSRF token`.
2. **Secondary Gaps Addressed:**
   - Added async `ensureCsrfToken()` session bootstrapping and one-time automatic CSRF refresh + XHR retry if a token rotates (`403` CSRF mismatch), plus explicit `401` expiry redirect handling.
   - Replaced dead `window.showToast` calls in `widget-customizer.js` with `notifyToast()` backed by `window.showDashboardToast`.
   - Made `removeWidgetImage()` verify the `DELETE /api/channels/widget/upload-image.php` outcome instead of swallowing errors or clearing state before confirmation.
   - Hardened `public/api/channels/widget/upload-image.php` to require genuine `is_uploaded_file($tmpPath)` on multipart `POST` uploads and return `HTTP 413` cleanly when `CONTENT_LENGTH` exceeds 2 MB.

---

## 2. Modified & Created Files

| File | Summary of Changes |
| :--- | :--- |
| [WidgetCssSanitizer.php](file:///D:/projects/ai-chatbot/app/Services/WidgetCssSanitizer.php) | New strict CSS tokenizer, allowlist property/value validator, dangerous-construct blocker (`url()`, `@import`, `<`/`>`, backslash escapes, click-blocking rules), and launcher-only selector normalizer (`8192`-char limit). |
| [WidgetSettingsService.php](file:///D:/projects/ai-chatbot/app/Services/WidgetSettingsService.php) | Added `custom_css_enabled` (`bool`, default `false`) and sanitized `custom_css` to normalized bot `widget_settings`. |
| [upload-image.php](file:///D:/projects/ai-chatbot/public/api/channels/widget/upload-image.php) | Enforced strict `is_uploaded_file($tmpPath)` multipart validation and `CONTENT_LENGTH > 2 MB` `413` check. |
| [update/index.php](file:///D:/projects/ai-chatbot/public/api/channels/widget/update/index.php) | Validated `custom_css` via `WidgetCssSanitizer::sanitize()`, returning HTTP `422` on syntax/forbidden errors and surfacing `css_warnings`. |
| [config.php](file:///D:/projects/ai-chatbot/public/api/widget/config.php) | Exposed `custom_css` on public widget config only when `custom_css_enabled` is `true` (retaining drafts in dashboard `/api/channels/widget/`). |
| [channels/index.html](file:///D:/projects/ai-chatbot/public/dashboard/channels/index.html) | Added Custom CSS editor card (Enable/Disable toggle, warning note, multiline monospace textarea with placeholder, live `0 / 8192` counter, status feedback, `Preview`, `Clear / Reset`, and `Save Custom CSS` controls). |
| [channels.css](file:///D:/projects/ai-chatbot/public/dashboard/channels/channels.css) | Styled Custom CSS editor, dark monospace editor surface, counter limit states, and responsive controls. |
| [widget-customizer.js](file:///D:/projects/ai-chatbot/public/dashboard/channels/js/widget-customizer.js) | Fixed XHR/DELETE CSRF token resolution & retry flow, strengthened image removal error handling, added Custom CSS editor/preview compiler scoped strictly to `#previewViewport #mockupLauncherBtn`, and wired `Preview`, `Clear / Reset`, and `Save Custom CSS`. |
| [channels.js](file:///D:/projects/ai-chatbot/public/dashboard/channels/js/channels.js) | Integrated `WidgetCustomizer.renderInstantPreview()` cleanly on load/save, disabled `Save Custom CSS` button during submission, synced normalized server `widget_settings` & `css_warnings`/`css_errors` after Save & Publish. |
| [widget.js](file:///D:/projects/ai-chatbot/public/widget.js) | Refactored baseline launcher inline positioning/colors onto CSS variables (`--ai-btn-*`), gated mobile `@media (max-width: 480px)` base override behind `:not([data-custom-css="1"])`, scoped injected `<style>` rules strictly to `.ai-chatbot-button[data-ai-widget-launcher="<scope>"]`, appended post-rule click/visibility invariants, and isolated `.ai-chatbot-window` & host page DOM. |

---

## 3. API & Database Details

- **Database Migrations:** None required (`bots.widget_settings` is already a native MySQL `json` column, storing `custom_css_enabled` and `custom_css` per bot cleanly with zero impact on existing bots).
- **Dashboard Read (`GET /api/channels/widget/`):** Returns both `custom_css_enabled` and saved draft `custom_css` even when toggled off so merchants do not lose written styles when disabling temporarily.
- **Dashboard Save (`POST /api/channels/widget/update/`):** Returns HTTP `422` when syntax errors, HTML tags, backslash escapes, or blocked `url()` / expression vectors are submitted; returns `{ success: true, widget_settings, css_warnings }` when valid.
- **Public Embed Config (`GET /api/widget/config.php?key=...`):** Sends `custom_css` only when `custom_css_enabled === true`; otherwise returns `custom_css_enabled: false` and `custom_css: ""`.

---

## 4. Security & Isolation Boundaries

- **CSRF & Session Integrity:** Preserved `SaaSAuth::requireCsrfToken()`, `requireLogin()`, `requireOperationalSubscription()`, `requirePermission()`, and `requireBotAccess()` across image upload/deletion and settings updates. `FormData` relies on browser-generated multipart boundaries (`Content-Type` never manually set on XHR) while transmitting both `X-CSRF-Token` header and `csrf_token` field.
- **Custom CSS Untrusted Input Mitigation:**
  - `WidgetCssSanitizer` strips HTML/style tags (`<`, `>`), CSS comments, and rejects backslash escapes, `url(...)`, `image-set(...)`, `expression(...)`, `javascript:`, `vbscript:`, `data:`, `behavior`, `-moz-binding`, `@import`, `@charset`, `@font-face`, `@namespace`, `@keyframes`, and unbalanced `{ }`.
  - Selectors are parsed and rewritten strictly onto `.ai-chatbot-button` (and allowed children `.ai-chatbot-launcher-icon-img`, `.ai-chatbot-unread-badge`, `img`, `svg`, `span`, with `:hover`/`:focus`/`:focus-visible`/`:active`), blocking host selectors (`body`, `*`, `.ai-chatbot-window`, sibling/attribute selectors).
  - Property allowlist permits only safe layout/visual properties for the launcher while blocking `display`, `visibility`, `pointer-events`, `content`, non-`fixed` `position`, and non-gradient `background-image`.
  - `widget.js` re-scopes CSS per embed key via `.ai-chatbot-button[data-ai-widget-launcher="<scope>"]`, enforces `.ai-chatbot-hidden` for disabled/viewport-hidden widgets, enforces `pointer-events: auto !important; visibility: visible !important;` on active launchers, and isolates `.ai-chatbot-window` from Custom CSS.

---

## 5. Actual Verification Results

### A. Static Syntax Checks
- **`php -l`** passed (`0` errors) on all 7 checked PHP files:
  - `app/Services/WidgetCssSanitizer.php`
  - `app/Services/WidgetSettingsService.php`
  - `public/api/channels/widget/upload-image.php`
  - `public/api/channels/widget/update/index.php`
  - `public/api/widget/config.php`
  - `public/api/channels/widget/index.php`
  - `public/api/widget/asset.php`
- **`node --check`** passed (`JS_LINT_OK`, `0` errors) on `public/dashboard/channels/js/widget-customizer.js`, `public/dashboard/channels/js/channels.js`, and `public/widget.js`.

### B. Authenticated HTTP, Storage, GD & Database E2E Suite
Executed against live Nginx (`http://nginx:8080`) in `ai-chatbot-php-1` using isolated disposable organizations, bots, API keys, and test images cleaned up afterward — **all 27 assertions passed**:
- Verified updated HTML/JS delivery for Custom CSS UI, CSRF fix helpers, and `widget.js` launcher scoping.
- Verified unauthenticated upload rejected (`401`), missing CSRF rejected (`403`), and invalid CSRF rejected (`403`).
- Verified valid PNG (`avatar`) and JPG (`launcher`) uploads converted server-side to genuine `RIFF`/`WEBP` assets via GD, stored/served through `/api/widget/asset.php`.
- Verified cross-tenant unpublished draft asset access blocked (`403`) and cross-tenant upload blocked (`403`).
- Verified oversized `> 2 MB` payload rejected (`413`) and renamed PHP text file `evil.png` rejected (`415`).
- Verified replacement, Save & Publish persistence across `/api/channels/widget/` and `/api/widget/config.php`, removal cleanup, and default restoration.
- Verified `422` rejection of `</style><script>`, `url(...)`, and unbalanced-brace CSS; stripping of host (`body`), `.ai-chatbot-window`, `pointer-events`, and `display` rules; multi-bot isolation between bots in the same org; and suppression of `custom_css` in public `/api/widget/config.php` when `custom_css_enabled` is toggled off.

### C. Node Runtime DOM Smoke Test (`public/widget.js`)
Executed `public/widget.js` inside Node `vm` with mocked DOM/fetch (`WIDGET_JS_RUNTIME_SMOKE_OK`):
- Confirmed `button` receives `[data-ai-widget-launcher]` and `data-custom-css="1"`.
- Confirmed `<style id="ai-chatbot-custom-css-...">` scopes `.ai-chatbot-button` rules onto `.ai-chatbot-button[data-ai-widget-launcher="..."]`, strips `body` host selectors, and appends the `pointer-events: auto !important; visibility: visible !important;` invariant.
- Confirmed launcher click events continue opening and closing `.ai-chatbot-window`.

---

## 6. Known Limitations

1. **Launcher-Only Target Scope:** By design and security requirement, Custom CSS targets only the floating launcher button and its direct icon/badge children. Rules targeting `.ai-chatbot-window`, message bubbles, or arbitrary page elements are stripped.
2. **External Media URLs & Animations Disallowed:** `url(...)`, `image-set(...)`, `@import`, `@font-face`, and `@keyframes` are rejected to prevent CSS exfiltration, XSS, and external asset loading; gradients (`linear-gradient`, `radial-gradient`, `conic-gradient`) and `transition`/`transform` work natively. Custom launcher artwork should use the dedicated **Chat Launcher Icon** WebP uploader.
3. **Live Browser Visual Rendering Not Executed:** Functional HTTP/API/storage/sanitizer tests and a headless Node VM DOM smoke test ran cleanly, while live visual inspection in an interactive Chrome window was not run in this environment.
