(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
    const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    let activeBotId = 0;

    function getCsrfToken() {
        if (window.CSRF_TOKEN) return window.CSRF_TOKEN;
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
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

    function uploadWidgetImage(type, file) {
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

        const formData = new FormData();
        formData.append('bot_id', String(botId));
        formData.append('type', type);
        formData.append('image', file);
        const csrf = getCsrfToken();
        if (csrf) formData.append('csrf_token', csrf);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/api/channels/widget/upload-image.php', true);
        xhr.withCredentials = true;
        if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);

        xhr.upload.onprogress = (evt) => {
            if (evt.lengthComputable) {
                const pct = Math.min(92, Math.round((evt.loaded / evt.total) * 90));
                setUploaderProgress(type, true, pct);
            }
        };

        xhr.onload = () => {
            setUploaderProgress(type, false, 100);
            let data = {};
            try {
                data = JSON.parse(xhr.responseText || '{}');
            } catch (_) {
                data = {};
            }

            if (xhr.status >= 200 && xhr.status < 300 && data.success && data.asset?.url) {
                updateUploaderVisual(type, data.asset.url);
                setUploaderFeedback(type, 'Converted to WebP. Click "Save & Publish" to make live.', 'success');
                renderInstantPreview();
                if (typeof window.showToast === 'function') {
                    window.showToast('Image uploaded & converted to WebP. Save & Publish to apply live.', 'success');
                }
            } else {
                const errMsg = data.error || `Upload failed (HTTP ${xhr.status}).`;
                setUploaderFeedback(type, errMsg, 'error');
                if (typeof window.showToast === 'function') {
                    window.showToast(errMsg, 'error');
                }
            }
        };

        xhr.onerror = () => {
            setUploaderProgress(type, false, 0);
            setUploaderFeedback(type, 'Network error while uploading image. Previous asset preserved.', 'error');
        };

        xhr.send(formData);
    }

    async function removeWidgetImage(type) {
        const isAvatar = type === 'avatar';
        const hiddenInput = $(isAvatar ? 'widgetAvatarUrl' : 'widgetLauncherIconUrl');
        const currentUrl = (hiddenInput?.value || '').trim();
        const botId = Number($('widgetAgentSelect')?.value || activeBotId || 0);

        updateUploaderVisual(type, '');
        setUploaderFeedback(type, 'Default image restored in preview. Click "Save & Publish" to apply.', 'success');
        setUploaderProgress(type, false, 0);
        renderInstantPreview();

        const match = currentUrl.match(/file=((?:avatar|launcher)_[a-f0-9]{24}\.webp)/);
        if (botId && match) {
            try {
                const csrf = getCsrfToken();
                await fetch('/api/channels/widget/upload-image.php', {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
                    },
                    body: JSON.stringify({
                        bot_id: botId,
                        type,
                        file: match[1],
                        csrf_token: csrf,
                    }),
                });
            } catch (_) {
                // Non-fatal cleanup
            }
        }
    }

    function bindUploader(type) {
        const isAvatar = type === 'avatar';
        const dropzone = $(isAvatar ? 'avatarDropzone' : 'launcherDropzone');
        const fileInput = $(isAvatar ? 'widgetAvatarFileInput' : 'widgetLauncherFileInput');
        const browseBtn = $(isAvatar ? 'avatarBrowseBtn' : 'launcherBrowseBtn');
        const removeBtn = $(isAvatar ? 'avatarRemoveBtn' : 'launcherRemoveBtn');

        if (!dropzone || !fileInput) return;

        const openPicker = () => fileInput.click();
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
        setChk('widgetFeedbackEnabled', s.feedback_enabled !== false);
        setVal('previewWebsiteUrlInput', s.preview_website_url || '');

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
            feedback_enabled: Boolean($('widgetFeedbackEnabled')?.checked),
            preview_website_url: ($('previewWebsiteUrlInput')?.value || '').trim(),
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

        // Anchor corner preview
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
                if (typeof window.showToast === 'function') {
                    window.showToast(data.reason || 'Website blocks iframe embedding; showing standard preview.', 'warning');
                }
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
            'widgetWhatsappNumber', 'widgetCallbackEnabled', 'widgetFeedbackEnabled',
        ];
        ids.forEach((id) => {
            const el = $(id);
            if (el) {
                el.addEventListener('input', renderInstantPreview);
                el.addEventListener('change', renderInstantPreview);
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

    window.WidgetCustomizer = { populate, getPayload, renderInstantPreview };
})();
