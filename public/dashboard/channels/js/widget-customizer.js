(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
    const CUSTOM_CSS_MAX = 8192;
    const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    const ALLOWED_CSS_PROPS = new Set([
        'position', 'top', 'right', 'bottom', 'left', 'inset',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
        'aspect-ratio', 'box-sizing', 'gap', 'row-gap', 'column-gap',
        'border', 'border-width', 'border-style', 'border-color',
        'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius',
        'border-bottom-left-radius', 'border-bottom-right-radius',
        'outline', 'outline-offset', 'background', 'background-color', 'background-image',
        'color', 'box-shadow', 'opacity', 'transform', 'transform-origin',
        'transition', 'filter', 'backdrop-filter', '-webkit-backdrop-filter',
        'cursor', 'font-size', 'font-weight', 'letter-spacing', 'line-height',
        'z-index', 'object-fit'
    ]);

    let activeBotId = 0;

    function notifyToast(message, type = 'info') {
        if (typeof window.showDashboardToast === 'function') {
            window.showDashboardToast(message, type);
            return;
        }
        const container = document.getElementById('toastContainer');
        if (!container) return;
        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.textContent = message;
        container.appendChild(toast);
        setTimeout(() => toast.remove(), 3200);
    }

    async function ensureCsrfToken(forceRefresh = false) {
        if (!forceRefresh && typeof window.getCsrfToken === 'function') {
            const existing = window.getCsrfToken();
            if (existing) return existing;
        }
        if (!forceRefresh && window.__csrfToken) {
            return window.__csrfToken;
        }
        if (typeof window.__getSaasSession === 'function') {
            try {
                const session = await window.__getSaasSession(forceRefresh);
                const tok = (session && session.csrf_token) || (typeof window.getCsrfToken === 'function' ? window.getCsrfToken() : '');
                if (tok) return tok;
            } catch (_) {}
        }
        try {
            const res = await fetch('/api/auth/session.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' },
            });
            if (res.ok) {
                const data = await res.json();
                if (data && data.csrf_token) {
                    window.__csrfToken = data.csrf_token;
                    return data.csrf_token;
                }
            }
        } catch (_) {}
        return '';
    }

    function getQuickRepliesArray() {
        const raw = ($('widgetQuickReplies')?.value || '').trim();
        if (!raw) return [];
        return raw.split(/\r?\n|,/).map((s) => s.trim()).filter(Boolean).slice(0, 4);
    }

    function getPrechatFields() {
        const out = [];
        if ($('widgetPrechatFieldName')?.checked) out.push('name');
        if ($('widgetPrechatFieldPhone')?.checked) out.push('phone');
        if ($('widgetPrechatFieldEmail')?.checked) out.push('email');
        return out.length ? out : ['name', 'email'];
    }

    function setUploaderBusy(type, busy) {
        const isAvatar = type === 'avatar';
        const browseBtn = $(isAvatar ? 'avatarBrowseBtn' : 'launcherBrowseBtn');
        const removeBtn = $(isAvatar ? 'avatarRemoveBtn' : 'launcherRemoveBtn');
        const dropzone = $(isAvatar ? 'avatarDropzone' : 'launcherDropzone');
        if (browseBtn) browseBtn.disabled = busy;
        if (removeBtn) removeBtn.disabled = busy;
        if (dropzone) dropzone.setAttribute('aria-disabled', busy ? 'true' : 'false');
    }

    function updateUploaderVisual(type, url) {
        const isAvatar = type === 'avatar';
        const hiddenInput = $(isAvatar ? 'widgetAvatarUrl' : 'widgetLauncherIconUrl');
        const previewImg = $(isAvatar ? 'avatarPreviewImg' : 'launcherPreviewImg');
        const defaultIcon = $(isAvatar ? 'avatarDefaultIcon' : 'launcherDefaultIcon');
        const removeBtn = $(isAvatar ? 'avatarRemoveBtn' : 'launcherRemoveBtn');
        const browseBtn = $(isAvatar ? 'avatarBrowseBtn' : 'launcherBrowseBtn');
        const dropLabel = $(isAvatar ? 'avatarDropLabel' : 'launcherDropLabel');

        const cleanUrl = String(url || '').trim();
        if (hiddenInput) hiddenInput.value = cleanUrl;

        if (cleanUrl !== '') {
            if (previewImg) {
                previewImg.src = cleanUrl;
                previewImg.hidden = false;
            }
            if (defaultIcon) defaultIcon.hidden = true;
            if (removeBtn) removeBtn.hidden = false;
            if (browseBtn) browseBtn.textContent = 'Replace Image';
            if (dropLabel) dropLabel.textContent = 'Drop new image to replace';
        } else {
            if (previewImg) {
                previewImg.removeAttribute('src');
                previewImg.hidden = true;
            }
            if (defaultIcon) defaultIcon.hidden = false;
            if (removeBtn) removeBtn.hidden = true;
            if (browseBtn) browseBtn.textContent = 'Choose Image';
            if (dropLabel) dropLabel.textContent = 'Drag & drop or browse image';
        }
    }

    function setUploaderFeedback(type, message, kind) {
        const box = $(type === 'avatar' ? 'avatarUploadFeedback' : 'launcherUploadFeedback');
        if (!box) return;
        if (!message) {
            box.hidden = true;
            box.textContent = '';
            box.className = 'wc-upload-feedback';
            return;
        }
        box.hidden = false;
        box.textContent = message;
        box.className = `wc-upload-feedback ${kind || 'success'}`;
    }

    function setUploaderProgress(type, visible, pct) {
        const wrap = $(type === 'avatar' ? 'avatarUploadProgressWrap' : 'launcherUploadProgressWrap');
        const bar = $(type === 'avatar' ? 'avatarUploadProgressBar' : 'launcherUploadProgressBar');
        const text = $(type === 'avatar' ? 'avatarUploadProgressText' : 'launcherUploadProgressText');
        if (!wrap) return;
        wrap.hidden = !visible;
        const clamped = Math.max(0, Math.min(100, Math.round(pct || 0)));
        if (bar) bar.style.width = `${clamped}%`;
        if (text) text.textContent = `${clamped}%`;
    }

    async function sendImageUploadXhr(type, botId, file, csrfToken) {
        return new Promise((resolve, reject) => {
            const formData = new FormData();
            formData.append('bot_id', String(botId));
            formData.append('type', type);
            formData.append('image', file);
            if (csrfToken) formData.append('csrf_token', csrfToken);

            const xhr = new XMLHttpRequest();
            xhr.open('POST', '/api/channels/widget/upload-image.php', true);
            xhr.withCredentials = true;
            if (csrfToken) xhr.setRequestHeader('X-CSRF-Token', csrfToken);

            xhr.upload.onprogress = (evt) => {
                if (evt.lengthComputable) {
                    const pct = Math.min(92, Math.round((evt.loaded / evt.total) * 90));
                    setUploaderProgress(type, true, pct);
                }
            };

            xhr.onload = () => {
                let data = {};
                try {
                    data = JSON.parse(xhr.responseText || '{}');
                } catch (_) {
                    data = {};
                }
                resolve({ status: xhr.status, data });
            };

            xhr.onerror = () => {
                reject(new Error('Network error while uploading image. Previous asset preserved.'));
            };

            xhr.send(formData);
        });
    }

    async function uploadWidgetImage(type, file) {
        if (!file) return;
        const botId = Number($('widgetAgentSelect')?.value || activeBotId || 0);
        if (!botId) {
            setUploaderFeedback(type, 'Please select an AI Agent first.', 'error');
            return;
        }

        const ext = (file.name || '').split('.').pop()?.toLowerCase() || '';
        const allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
        if (!ALLOWED_TYPES.includes(file.type) && !allowedExts.includes(ext)) {
            setUploaderFeedback(type, 'Only JPG, JPEG, PNG, and WebP images are supported.', 'error');
            return;
        }
        if (file.size <= 0 || file.size > MAX_IMAGE_BYTES) {
            setUploaderFeedback(type, 'Image must be 2 MB or smaller.', 'error');
            return;
        }

        setUploaderFeedback(type, '', '');
        setUploaderProgress(type, true, 5);
        setUploaderBusy(type, true);

        try {
            let csrf = await ensureCsrfToken(false);
            if (!csrf) {
                throw new Error('Your session may have expired. Please refresh and sign in again.');
            }

            let res = await sendImageUploadXhr(type, botId, file, csrf);

            // Auto-refresh CSRF once if session token rotated
            if (res.status === 403 && String(res.data?.error || '').toLowerCase().includes('csrf')) {
                const freshCsrf = await ensureCsrfToken(true);
                if (freshCsrf) {
                    res = await sendImageUploadXhr(type, botId, file, freshCsrf);
                }
            }

            setUploaderProgress(type, false, 100);

            if (res.status === 401) {
                setUploaderFeedback(type, 'Session expired. Redirecting to sign in...', 'error');
                if (window.location.pathname.startsWith('/dashboard')) {
                    window.location.replace('/login/?reason=session_expired');
                }
                return;
            }

            if (res.status >= 200 && res.status < 300 && res.data.success && res.data.asset?.url) {
                updateUploaderVisual(type, res.data.asset.url);
                setUploaderFeedback(type, 'Converted to WebP. Click "Save & Publish" to make live.', 'success');
                renderInstantPreview();
                notifyToast('Image uploaded & converted to WebP. Save & Publish to apply live.', 'success');
            } else {
                const errMsg = res.data.error || `Upload failed (HTTP ${res.status}).`;
                setUploaderFeedback(type, errMsg, 'error');
                notifyToast(errMsg, 'error');
            }
        } catch (err) {
            setUploaderProgress(type, false, 0);
            const errMsg = err?.message || 'Network error while uploading image. Previous asset preserved.';
            setUploaderFeedback(type, errMsg, 'error');
            notifyToast(errMsg, 'error');
        } finally {
            setUploaderBusy(type, false);
        }
    }

    async function removeWidgetImage(type) {
        const isAvatar = type === 'avatar';
        const hiddenInput = $(isAvatar ? 'widgetAvatarUrl' : 'widgetLauncherIconUrl');
        const currentUrl = (hiddenInput?.value || '').trim();
        const botId = Number($('widgetAgentSelect')?.value || activeBotId || 0);

        const match = currentUrl.match(/file=((?:avatar|launcher)_[a-f0-9]{24}\.webp)/);
        if (botId && match) {
            setUploaderBusy(type, true);
            try {
                let csrf = await ensureCsrfToken(false);
                const doDelete = (tok) => fetch('/api/channels/widget/upload-image.php', {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        ...(tok ? { 'X-CSRF-Token': tok } : {}),
                    },
                    body: JSON.stringify({
                        bot_id: botId,
                        type,
                        file: match[1],
                        csrf_token: tok,
                    }),
                });

                let res = await doDelete(csrf);
                let data = await res.json().catch(() => ({}));

                if (res.status === 403 && String(data?.error || '').toLowerCase().includes('csrf')) {
                    csrf = await ensureCsrfToken(true);
                    res = await doDelete(csrf);
                    data = await res.json().catch(() => ({}));
                }

                if (!res.ok || !data.success) {
                    throw new Error(data.error || `Failed to remove image (HTTP ${res.status}).`);
                }
            } catch (err) {
                setUploaderBusy(type, false);
                const msg = err?.message || 'Failed to remove image.';
                setUploaderFeedback(type, msg, 'error');
                notifyToast(msg, 'error');
                return;
            }
            setUploaderBusy(type, false);
        }

        updateUploaderVisual(type, '');
        setUploaderFeedback(type, 'Default image restored in preview. Click "Save & Publish" to apply.', 'success');
        setUploaderProgress(type, false, 0);
        renderInstantPreview();
    }

    function bindUploader(type) {
        const isAvatar = type === 'avatar';
        const dropzone = $(isAvatar ? 'avatarDropzone' : 'launcherDropzone');
        const fileInput = $(isAvatar ? 'widgetAvatarFileInput' : 'widgetLauncherFileInput');
        const browseBtn = $(isAvatar ? 'avatarBrowseBtn' : 'launcherBrowseBtn');
        const removeBtn = $(isAvatar ? 'avatarRemoveBtn' : 'launcherRemoveBtn');

        if (!dropzone || !fileInput) return;

        const openPicker = () => {
            if (browseBtn?.disabled) return;
            fileInput.click();
        };
        dropzone.addEventListener('click', openPicker);
        dropzone.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openPicker();
            }
        });
        browseBtn?.addEventListener('click', openPicker);
        removeBtn?.addEventListener('click', () => removeWidgetImage(type));

        fileInput.addEventListener('change', () => {
            if (fileInput.files && fileInput.files[0]) {
                uploadWidgetImage(type, fileInput.files[0]);
                fileInput.value = '';
            }
        });

        ['dragenter', 'dragover'].forEach((evtName) => {
            dropzone.addEventListener(evtName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.add('drag-over');
            });
        });
        ['dragleave', 'drop'].forEach((evtName) => {
            dropzone.addEventListener(evtName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.remove('drag-over');
            });
        });
        dropzone.addEventListener('drop', (e) => {
            const files = e.dataTransfer?.files;
            if (files && files[0]) {
                uploadWidgetImage(type, files[0]);
            }
        });
    }

    /* ==========================================================================
       Custom CSS Validation & Scoped Live Preview Compiler
       ========================================================================== */
    function updateCustomCssCharCount() {
        const textarea = $('widgetCustomCss');
        const countEl = $('customCssCharCount');
        if (!textarea || !countEl) return;
        const len = textarea.value.length;
        countEl.textContent = `${len} / ${CUSTOM_CSS_MAX}`;
        countEl.className = 'wc-custom-css-count';
        if (len >= CUSTOM_CSS_MAX) {
            countEl.classList.add('at-limit');
        } else if (len >= Math.floor(CUSTOM_CSS_MAX * 0.85)) {
            countEl.classList.add('near-limit');
        }
    }

    function setCustomCssFeedback(message, kind) {
        const box = $('customCssFeedback');
        if (!box) return;
        if (!message) {
            box.hidden = true;
            box.textContent = '';
            box.className = 'wc-upload-feedback';
            return;
        }
        box.hidden = false;
        box.textContent = message;
        box.className = `wc-upload-feedback ${kind || 'success'}`;
    }

    function sanitizeCssDeclListClient(rawDecls, warnings, errors) {
        const parts = [];
        let buf = '';
        let depth = 0;
        for (let i = 0; i < rawDecls.length; i++) {
            const ch = rawDecls[i];
            if (ch === '(') depth++;
            else if (ch === ')' && depth > 0) depth--;
            if (ch === ';' && depth === 0) {
                if (buf.trim()) parts.push(buf.trim());
                buf = '';
            } else {
                buf += ch;
            }
        }
        if (buf.trim()) parts.push(buf.trim());

        const kept = new Map();
        for (const pair of parts) {
            const idx = pair.indexOf(':');
            if (idx === -1) continue;
            const prop = pair.slice(0, idx).trim().toLowerCase();
            let val = pair.slice(idx + 1).trim().replace(/\s*!important\s*$/i, '').trim();
            if (!prop || !val) continue;

            if (!ALLOWED_CSS_PROPS.has(prop)) {
                warnings.push(`Unsupported property "${prop}" ignored.`);
                continue;
            }
            if (/[{}<>\\;]|(?:url|image-set|expression|javascript:|vbscript:|data:|behavior|-moz-binding)/i.test(val)) {
                errors.push(`Blocked unsafe CSS value for "${prop}".`);
                continue;
            }
            if (prop === 'position') {
                // Inside preview mockup, fixed behaves like absolute inside #previewViewport
                val = 'absolute';
            }
            if (prop === 'opacity') {
                const n = Number(val);
                if (Number.isNaN(n)) continue;
                val = String(Math.max(0.1, Math.min(1, n)));
            }
            if (prop === 'background-image' && !/^(?:none|(?:linear|radial|conic)-gradient\(.+\))$/i.test(val)) {
                warnings.push('Only CSS gradients or "none" are supported for background-image.');
                continue;
            }
            kept.set(prop, `${prop}: ${val} !important;`);
        }

        return Array.from(kept.values()).join(' ');
    }

    function scopePreviewSelectorList(rawList, warnings) {
        const sels = rawList.split(',').map((s) => s.trim()).filter(Boolean);
        const out = [];
        const re = /^(?:\.ai-chatbot-button|#ai-chatbot-launcher|\.ai-chatbot-launcher|:host|button)(:(?:hover|focus|focus-visible|active))?(?:\s*(?:>\s*)?(?:(\.ai-chatbot-launcher-icon-img|\.ai-chatbot-unread-badge|img|svg|span)(:(?:hover|focus|focus-visible|active))?))?$/i;

        for (const s of sels) {
            if (/[*+~[\]=<>\\;]/.test(s)) {
                warnings.push(`Ignored selector "${s}". Custom CSS only targets the launcher.`);
                continue;
            }
            const m = s.replace(/\s+/g, ' ').match(re);
            if (!m) {
                warnings.push(`Ignored selector "${s}". Custom CSS only targets the launcher.`);
                continue;
            }
            const rootPseudo = (m[1] || '').toLowerCase();
            let child = m[2] || '';
            const childPseudo = (m[3] || '').toLowerCase();
            if (child === '.ai-chatbot-launcher-icon-img') child = '.mockup-launcher-img';
            const mapped = `#previewViewport #mockupLauncherBtn.mockup-launcher-btn${rootPseudo}` + (child ? ` ${child}${childPseudo}` : '');
            if (!out.includes(mapped)) out.push(mapped);
        }
        return out.join(', ');
    }

    function compilePreviewCss(rawCss) {
        const errors = [];
        const warnings = [];
        let css = String(rawCss || '').replace(/\0/g, '').trim();
        if (!css) return { css: '', errors, warnings };

        if (css.length > CUSTOM_CSS_MAX) {
            errors.push(`Custom CSS cannot exceed ${CUSTOM_CSS_MAX} characters.`);
            css = css.slice(0, CUSTOM_CSS_MAX);
        }
        if (/[<>]/.test(css)) {
            errors.push('HTML tags and angle brackets (< or >) are not permitted.');
            css = css.replace(/[<>]/g, '');
        }
        css = css.replace(/\/\*[\s\S]*?\*\//g, '').trim();
        if (/\\/.test(css)) errors.push('CSS escape sequences (\\) are not permitted.');
        if (/(?:url|image-set|expression|javascript:|vbscript:|data:|behavior\s*:|-moz-binding)/i.test(css)) {
            errors.push('External URLs, scripts, and legacy expressions are not permitted.');
        }

        if (!css) return { css: '', errors, warnings };

        if (!css.includes('{') && !css.includes('}')) {
            const decls = sanitizeCssDeclListClient(css, warnings, errors);
            const compiled = decls ? `#previewViewport #mockupLauncherBtn.mockup-launcher-btn { ${decls} }` : '';
            return { css: compiled, errors, warnings };
        }

        // Verify balanced braces
        let depth = 0;
        for (let i = 0; i < css.length; i++) {
            if (css[i] === '{') depth++;
            else if (css[i] === '}') {
                depth--;
                if (depth < 0) {
                    errors.push('Unbalanced curly braces in Custom CSS.');
                    return { css: '', errors, warnings };
                }
            }
        }
        if (depth !== 0) {
            errors.push('Unbalanced curly braces in Custom CSS.');
            return { css: '', errors, warnings };
        }

        function parseRuleBlocks(src) {
            const rules = [];
            let pos = 0;
            while (pos < src.length) {
                while (pos < src.length && (/\s/.test(src[pos]) || src[pos] === ';')) pos++;
                if (pos >= src.length) break;
                const open = src.indexOf('{', pos);
                if (open === -1) break;
                const prelude = src.slice(pos, open).trim();
                let d = 0;
                let close = -1;
                for (let i = open; i < src.length; i++) {
                    if (src[i] === '{') d++;
                    else if (src[i] === '}') {
                        d--;
                        if (d === 0) { close = i; break; }
                    }
                }
                if (close === -1) break;
                const inner = src.slice(open + 1, close);
                pos = close + 1;

                if (prelude.startsWith('@')) {
                    const mm = prelude.match(/^@media\s+([^{};<>\\]+)$/i);
                    if (mm && /^[a-zA-Z0-9\s(),.:_-]+$/.test(mm[1].trim())) {
                        const sub = parseRuleBlocks(inner);
                        if (sub.length) rules.push(`@media ${mm[1].trim()} {\n${sub.join('\n')}\n}`);
                    } else {
                        warnings.push('Skipped unsupported @-rule block.');
                    }
                    continue;
                }

                const sel = scopePreviewSelectorList(prelude, warnings);
                if (!sel) continue;
                const decls = sanitizeCssDeclListClient(inner, warnings, errors);
                if (!decls) continue;
                rules.push(`${sel} { ${decls} }`);
            }
            return rules;
        }

        const compiled = parseRuleBlocks(css).join('\n');
        return { css: compiled, errors, warnings };
    }

    function applyPreviewCustomCss(enabled, rawCss) {
        let styleEl = document.getElementById('wcCustomCssPreviewStyle');
        const launcher = $('mockupLauncherBtn');

        if (!enabled || !String(rawCss || '').trim()) {
            if (styleEl) styleEl.remove();
            if (launcher) launcher.removeAttribute('data-custom-css-preview');
            return { css: '', errors: [], warnings: [] };
        }

        const result = compilePreviewCss(rawCss);
        if (!styleEl) {
            styleEl = document.createElement('style');
            styleEl.id = 'wcCustomCssPreviewStyle';
            document.head.appendChild(styleEl);
        }
        styleEl.textContent = result.css;
        if (launcher) {
            launcher.setAttribute('data-custom-css-preview', result.css ? '1' : '0');
        }
        return result;
    }

    function populate(s, botId) {
        if (botId) activeBotId = Number(botId);
        if (!s) return;
        const setVal = (id, v) => { const el = $(id); if (el && v !== undefined && v !== null) el.value = v; };
        const setChk = (id, v) => { const el = $(id); if (el) el.checked = Boolean(v); };

        setVal('widgetThemeMode', s.theme_mode || 'light');
        setVal('widgetFontFamily', s.font_family || 'system');
        setVal('widgetTextSize', s.text_size || 'md');
        setVal('widgetUserBubbleColor', s.user_bubble_color || s.primary_color || '#111827');
        setVal('widgetAiBubbleColor', s.ai_bubble_color || '#F3F4F6');
        setVal('widgetCornerRadius', s.corner_radius ?? 16);
        if ($('widgetRadiusDisplay')) $('widgetRadiusDisplay').textContent = String(s.corner_radius ?? 16);

        updateUploaderVisual('avatar', s.avatar_url || '');
        updateUploaderVisual('launcher', s.launcher_icon_url || '');
        setUploaderFeedback('avatar', '', '');
        setUploaderFeedback('launcher', '', '');
        setUploaderProgress('avatar', false, 0);
        setUploaderProgress('launcher', false, 0);

        setVal('widgetOnlineStatusText', s.online_status_text || 'Online');
        setChk('widgetShowOnlineStatus', s.show_online_status !== false);

        const pos = s.position || 'bottom-right';
        setVal('widgetAnchorCorner', pos.includes('-') ? pos : `bottom-${pos}`);
        setVal('widgetOffsetX', s.offset_x ?? 24);
        setVal('widgetOffsetXUnit', s.offset_x_unit || 'px');
        setVal('widgetOffsetY', s.offset_y ?? 24);
        setVal('widgetOffsetYUnit', s.offset_y_unit || 'px');
        setVal('widgetZIndex', s.z_index ?? 999999);
        setChk('widgetDraggableLauncher', s.draggable_launcher);
        setChk('widgetShowDesktop', s.show_on_desktop !== false);
        setChk('widgetShowMobile', s.show_on_mobile !== false);
        setChk('widgetMobileFullscreen', s.mobile_fullscreen !== false);

        setVal('widgetDefaultState', s.default_state || 'closed');
        setChk('widgetProactiveEnabled', s.proactive_greeting_enabled);
        setVal('widgetProactiveDelay', s.proactive_greeting_delay ?? 5);
        setVal('widgetProactiveText', s.proactive_greeting_text || 'Hi there! Need any help?');
        setVal('widgetQuickReplies', Array.isArray(s.quick_replies) ? s.quick_replies.join('\n') : '');
        setChk('widgetSoundEnabled', s.sound_enabled !== false);
        setChk('widgetUnreadBadgeEnabled', s.unread_badge_enabled !== false);
        setChk('widgetPersistHistory', s.persist_history !== false);
        setChk('widgetAllowRestart', s.allow_restart_chat !== false);

        setChk('widgetPrechatEnabled', s.prechat_enabled);
        setVal('widgetPrechatMode', s.prechat_mode || 'skippable');
        const fields = Array.isArray(s.prechat_fields) ? s.prechat_fields : ['name', 'email'];
        setChk('widgetPrechatFieldName', fields.includes('name'));
        setChk('widgetPrechatFieldPhone', fields.includes('phone'));
        setChk('widgetPrechatFieldEmail', fields.includes('email'));
        setChk('widgetWhatsappEnabled', s.whatsapp_enabled);
        setVal('widgetWhatsappNumber', s.whatsapp_number || '');
        setChk('widgetCallbackEnabled', s.callback_enabled);
        setChk('widgetHandoverEnabled', s.handover_enabled);
        setVal('widgetHandoverButtonLabel', s.handover_button_label || 'Request Human Agent');
        if ($('widgetHandoverLabelWrap')) {
            $('widgetHandoverLabelWrap').style.display = s.handover_enabled ? 'block' : 'none';
        }
        setChk('widgetFeedbackEnabled', s.feedback_enabled !== false);
        setVal('previewWebsiteUrlInput', s.preview_website_url || '');

        setChk('widgetCustomCssEnabled', Boolean(s.custom_css_enabled));
        setVal('widgetCustomCss', s.custom_css || '');
        updateCustomCssCharCount();
        setCustomCssFeedback('', '');

        renderInstantPreview();
    }

    function getPayload() {
        return {
            theme_mode: $('widgetThemeMode')?.value || 'light',
            font_family: $('widgetFontFamily')?.value || 'system',
            text_size: $('widgetTextSize')?.value || 'md',
            user_bubble_color: $('widgetUserBubbleColor')?.value || '#111827',
            ai_bubble_color: $('widgetAiBubbleColor')?.value || '#F3F4F6',
            corner_radius: Number($('widgetCornerRadius')?.value ?? 16),
            avatar_url: ($('widgetAvatarUrl')?.value || '').trim(),
            launcher_icon_url: ($('widgetLauncherIconUrl')?.value || '').trim(),
            online_status_text: ($('widgetOnlineStatusText')?.value || 'Online').trim(),
            show_online_status: Boolean($('widgetShowOnlineStatus')?.checked),
            position: $('widgetAnchorCorner')?.value || 'bottom-right',
            offset_x: Number($('widgetOffsetX')?.value ?? 24),
            offset_x_unit: $('widgetOffsetXUnit')?.value || 'px',
            offset_y: Number($('widgetOffsetY')?.value ?? 24),
            offset_y_unit: $('widgetOffsetYUnit')?.value || 'px',
            z_index: Number($('widgetZIndex')?.value ?? 999999),
            draggable_launcher: Boolean($('widgetDraggableLauncher')?.checked),
            show_on_desktop: Boolean($('widgetShowDesktop')?.checked),
            show_on_mobile: Boolean($('widgetShowMobile')?.checked),
            mobile_fullscreen: Boolean($('widgetMobileFullscreen')?.checked),
            default_state: $('widgetDefaultState')?.value || 'closed',
            proactive_greeting_enabled: Boolean($('widgetProactiveEnabled')?.checked),
            proactive_greeting_delay: Number($('widgetProactiveDelay')?.value ?? 5),
            proactive_greeting_text: ($('widgetProactiveText')?.value || '').trim(),
            quick_replies: getQuickRepliesArray(),
            sound_enabled: Boolean($('widgetSoundEnabled')?.checked),
            unread_badge_enabled: Boolean($('widgetUnreadBadgeEnabled')?.checked),
            persist_history: Boolean($('widgetPersistHistory')?.checked),
            allow_restart_chat: Boolean($('widgetAllowRestart')?.checked),
            prechat_enabled: Boolean($('widgetPrechatEnabled')?.checked),
            prechat_mode: $('widgetPrechatMode')?.value || 'skippable',
            prechat_fields: getPrechatFields(),
            whatsapp_enabled: Boolean($('widgetWhatsappEnabled')?.checked),
            whatsapp_number: ($('widgetWhatsappNumber')?.value || '').trim(),
            callback_enabled: Boolean($('widgetCallbackEnabled')?.checked),
            handover_enabled: Boolean($('widgetHandoverEnabled')?.checked),
            handover_button_label: ($('widgetHandoverButtonLabel')?.value || 'Request Human Agent').trim().slice(0, 40) || 'Request Human Agent',
            feedback_enabled: Boolean($('widgetFeedbackEnabled')?.checked),
            preview_website_url: ($('previewWebsiteUrlInput')?.value || '').trim(),
            custom_css_enabled: Boolean($('widgetCustomCssEnabled')?.checked),
            custom_css: $('widgetCustomCss')?.value || '',
        };
    }

    function renderInstantPreview() {
        const win = $('mockupChatWindow');
        const userMsg = $('mockupUserMsg');
        const botMsg = $('mockupGreetingMsg');
        const launcher = $('mockupLauncherBtn');
        const avatarHeaderImg = $('mockupAvatarImg');
        const avatarMsgImg = $('mockupMsgAvatarImg');
        const launcherIconImg = $('mockupLauncherIconImg');
        const launcherDefaultSvg = $('mockupLauncherDefaultSvg');
        const onlineSub = $('mockupOnlineSub');
        const onlineText = $('mockupOnlineText');
        if (!win) return;

        const p = getPayload();
        const isDark = p.theme_mode === 'dark' || (p.theme_mode === 'auto' && window.matchMedia?.('(prefers-color-scheme: dark)').matches);

        win.style.borderRadius = `${p.corner_radius}px`;
        win.style.background = isDark ? '#1e293b' : '#ffffff';
        win.style.color = isDark ? '#f9fafb' : '#111827';

        const fontMap = {
            inter: "'Inter', sans-serif",
            poppins: "'Poppins', sans-serif",
            system: "system-ui, -apple-system, sans-serif",
        };
        win.style.fontFamily = fontMap[p.font_family] || fontMap.system;
        const sizeMap = { sm: '12px', md: '13.5px', lg: '15px' };
        if (botMsg) {
            botMsg.style.background = p.ai_bubble_color;
            botMsg.style.color = isDark ? '#f9fafb' : '#111827';
            botMsg.style.fontSize = sizeMap[p.text_size] || '13.5px';
        }
        if (userMsg) {
            userMsg.style.background = p.user_bubble_color;
            userMsg.style.fontSize = sizeMap[p.text_size] || '13.5px';
        }

        if (onlineSub) onlineSub.style.display = p.show_online_status ? 'flex' : 'none';
        if (onlineText) onlineText.textContent = p.online_status_text || 'Online';

        // Bot Avatar in preview header + AI message bubble
        [avatarHeaderImg, avatarMsgImg].forEach((img) => {
            if (!img) return;
            if (p.avatar_url) {
                img.src = p.avatar_url;
                img.hidden = false;
                img.onerror = () => { img.hidden = true; };
            } else {
                img.removeAttribute('src');
                img.hidden = true;
            }
        });

        // Launcher Icon in preview floating button
        if (launcherIconImg && launcherDefaultSvg) {
            if (p.launcher_icon_url) {
                launcherIconImg.src = p.launcher_icon_url;
                launcherIconImg.hidden = false;
                launcherDefaultSvg.style.display = 'none';
                launcherIconImg.onerror = () => {
                    launcherIconImg.hidden = true;
                    launcherDefaultSvg.style.display = 'block';
                };
            } else {
                launcherIconImg.removeAttribute('src');
                launcherIconImg.hidden = true;
                launcherDefaultSvg.style.display = 'block';
            }
        }

        // Anchor corner preview (when Custom CSS does not override)
        if (launcher) {
            const isLeft = p.position.endsWith('left');
            const isTop = p.position.startsWith('top');
            launcher.style.left = isLeft ? '16px' : 'auto';
            launcher.style.right = isLeft ? 'auto' : '16px';
            launcher.style.top = isTop ? '16px' : 'auto';
            launcher.style.bottom = isTop ? 'auto' : '16px';
        }
        if ($('widgetRadiusDisplay')) {
            $('widgetRadiusDisplay').textContent = String(p.corner_radius);
        }

        if ($('widgetHandoverLabelWrap')) {
            $('widgetHandoverLabelWrap').style.display = p.handover_enabled ? 'block' : 'none';
        }
        const mockupHandoverBar = $('mockupHandoverBar');
        const mockupHandoverLbl = $('mockupHandoverBtnLabel');
        if (mockupHandoverBar) {
            mockupHandoverBar.style.display = p.handover_enabled ? 'flex' : 'none';
            mockupHandoverBar.style.background = isDark ? '#0f172a' : '#ffffff';
            mockupHandoverBar.style.borderTopColor = isDark ? '#334155' : '#e5e7eb';
        }
        if (mockupHandoverLbl) {
            mockupHandoverLbl.textContent = p.handover_button_label || 'Request Human Agent';
            mockupHandoverLbl.style.background = isDark ? '#1e293b' : '#f9fafb';
            mockupHandoverLbl.style.color = isDark ? '#f9fafb' : '#111827';
            mockupHandoverLbl.style.borderColor = isDark ? '#334155' : '#d1d5db';
        }

        applyPreviewCustomCss(p.custom_css_enabled, p.custom_css);
    }

    async function loadContextualWebsitePreview() {
        const url = ($('previewWebsiteUrlInput')?.value || '').trim();
        const iframe = $('previewSiteIframe');
        const btn = $('btnLoadPreviewSite');
        if (!url || !iframe) return;
        if (btn) btn.disabled = true;
        try {
            const res = await fetch(`/api/channels/widget/preview-site.php?url=${encodeURIComponent(url)}`, { credentials: 'same-origin' });
            const data = await res.json();
            if (data.success && data.embeddable && data.url) {
                iframe.src = data.url;
                iframe.style.display = 'block';
            } else {
                iframe.style.display = 'none';
                iframe.removeAttribute('src');
                notifyToast(data.reason || 'Website blocks iframe embedding; showing standard preview.', 'info');
            }
        } catch (_) {
            iframe.style.display = 'none';
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        bindUploader('avatar');
        bindUploader('launcher');

        const ids = [
            'widgetThemeMode', 'widgetFontFamily', 'widgetTextSize', 'widgetUserBubbleColor',
            'widgetAiBubbleColor', 'widgetCornerRadius', 'widgetAvatarUrl', 'widgetLauncherIconUrl',
            'widgetOnlineStatusText', 'widgetShowOnlineStatus', 'widgetAnchorCorner', 'widgetOffsetX',
            'widgetOffsetXUnit', 'widgetOffsetY', 'widgetOffsetYUnit', 'widgetZIndex',
            'widgetDraggableLauncher', 'widgetShowDesktop', 'widgetShowMobile', 'widgetMobileFullscreen',
            'widgetDefaultState', 'widgetProactiveEnabled', 'widgetProactiveDelay', 'widgetProactiveText',
            'widgetQuickReplies', 'widgetSoundEnabled', 'widgetUnreadBadgeEnabled', 'widgetPersistHistory',
            'widgetAllowRestart', 'widgetPrechatEnabled', 'widgetPrechatMode', 'widgetWhatsappEnabled',
            'widgetWhatsappNumber', 'widgetCallbackEnabled', 'widgetHandoverEnabled', 'widgetHandoverButtonLabel', 'widgetFeedbackEnabled',
            'widgetCustomCssEnabled', 'widgetCustomCss',
        ];
        ids.forEach((id) => {
            const el = $(id);
            if (el) {
                el.addEventListener('input', renderInstantPreview);
                el.addEventListener('change', renderInstantPreview);
            }
        });

        $('widgetCustomCss')?.addEventListener('input', () => {
            updateCustomCssCharCount();
            setCustomCssFeedback('', '');
        });

        $('btnPreviewCustomCss')?.addEventListener('click', () => {
            const enabledEl = $('widgetCustomCssEnabled');
            if (enabledEl && !enabledEl.checked) {
                enabledEl.checked = true;
            }
            const raw = $('widgetCustomCss')?.value || '';
            const res = applyPreviewCustomCss(true, raw);
            if (res.errors.length) {
                setCustomCssFeedback(res.errors[0], 'error');
            } else if (res.warnings.length) {
                setCustomCssFeedback(`Preview updated (${res.warnings[0]})`, 'warning');
            } else if (!raw.trim()) {
                setCustomCssFeedback('Enter CSS declarations or .ai-chatbot-button rules to preview.', 'warning');
            } else {
                setCustomCssFeedback('Preview updated (not saved yet). Click "Save Custom CSS" or "Save & Publish" to persist.', 'success');
            }
        });

        $('btnResetCustomCss')?.addEventListener('click', () => {
            const textarea = $('widgetCustomCss');
            const toggle = $('widgetCustomCssEnabled');
            if (textarea) textarea.value = '';
            if (toggle) toggle.checked = false;
            updateCustomCssCharCount();
            renderInstantPreview();
            setCustomCssFeedback('Custom CSS cleared in editor. Click "Save Custom CSS" or "Save & Publish" to apply.', 'warning');
        });

        $('btnSaveCustomCss')?.addEventListener('click', () => {
            const form = $('widgetSettingsForm');
            if (form) {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
                }
            }
        });

        $('btnPreviewDesktop')?.addEventListener('click', () => {
            const m = $('previewBrowserMockup');
            if (m) { m.style.maxWidth = ''; m.style.margin = ''; }
        });
        $('btnPreviewMobile')?.addEventListener('click', () => {
            const m = $('previewBrowserMockup');
            if (m) { m.style.maxWidth = '375px'; m.style.margin = '0 auto'; }
        });
        $('btnLoadPreviewSite')?.addEventListener('click', loadContextualWebsitePreview);
    });

    window.WidgetCustomizer = {
        populate,
        getPayload,
        renderInstantPreview,
        setCustomCssFeedback,
    };
})();
