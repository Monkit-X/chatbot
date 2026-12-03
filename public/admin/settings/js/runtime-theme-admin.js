(function () {
    'use strict';

    const state = {
        logoAssetId: null,
        faviconAssetId: null,
        backgroundAssetId: null,
        r2Configured: false,
    };

    function getCsrfToken() {
        if (window.AdminShell && typeof window.AdminShell.getCsrfToken === 'function') {
            return window.AdminShell.getCsrfToken();
        }
        return '';
    }

    function notify(msg, type = 'success') {
        if (window.AdminShell && typeof window.AdminShell.showToast === 'function') {
            window.AdminShell.showToast(msg, type);
        }
    }

    function updatePreview() {
        const box = document.getElementById('globalThemeLivePreview');
        if (!box) return;
        const primary = document.getElementById('setting_brand_primary_color')?.value || '#5B3DF5';
        const surface = document.getElementById('rt_surface_color')?.value || '#FFFFFF';
        const text = document.getElementById('rt_text_color')?.value || '#0F172A';
        const font = document.getElementById('rt_font_family')?.value || 'Inter, sans-serif';

        box.style.background = surface;
        box.style.color = text;
        box.style.fontFamily = font;
        box.style.borderColor = primary;
    }

    function applyThemeToForm(theme, r2) {
        state.r2Configured = Boolean(r2 && r2.configured);
        const r2Badge = document.getElementById('r2RuntimeStatusBadge');
        if (r2Badge) {
            r2Badge.className = `cfg-badge ${state.r2Configured ? 'badge-ok' : 'badge-pending'}`;
            r2Badge.textContent = state.r2Configured ? `R2 Connected (${r2.bucket})` : 'R2 Not Configured (.env)';
        }

        if (!theme) return;
        state.logoAssetId = theme.logo_asset_id || null;
        state.faviconAssetId = theme.favicon_asset_id || null;
        state.backgroundAssetId = theme.background_asset_id || null;

        const setVal = (id, v) => {
            const el = document.getElementById(id);
            if (el && v !== undefined && v !== null) el.value = v;
        };

        setVal('setting_brand_primary_color', theme.primary_color);
        setVal('picker_brand_primary_color', theme.primary_color);
        setVal('setting_brand_secondary_color', theme.secondary_color);
        setVal('picker_brand_secondary_color', theme.secondary_color);
        setVal('setting_brand_accent_color', theme.accent_color);
        setVal('picker_brand_accent_color', theme.accent_color);
        setVal('rt_background_color', theme.background_color);
        setVal('rt_surface_color', theme.surface_color);
        setVal('rt_text_color', theme.text_color);
        setVal('rt_font_family', theme.font_family);
        setVal('rt_custom_css', theme.custom_css || '');
        setVal('rt_html_banner', theme.sanitized_html_banner || '');

        if (theme.logo_url) setVal('setting_company_logo', theme.logo_url);
        if (theme.favicon_url) setVal('setting_platform_favicon', theme.favicon_url);

        const logoImg = document.getElementById('previewGlobalLogo');
        const liveLogoImg = document.getElementById('livePreviewLogoImg');
        const btnRemLogo = document.getElementById('btnRemoveGlobalLogo');
        if (logoImg) { logoImg.src = theme.logo_url || ''; logoImg.hidden = !theme.logo_url; }
        if (liveLogoImg) { liveLogoImg.src = theme.logo_url || ''; liveLogoImg.hidden = !theme.logo_url; }
        if (btnRemLogo) btnRemLogo.hidden = !state.logoAssetId;

        const favImg = document.getElementById('previewGlobalFavicon');
        const btnRemFav = document.getElementById('btnRemoveGlobalFavicon');
        if (favImg) { favImg.src = theme.favicon_url || ''; favImg.hidden = !theme.favicon_url; }
        if (btnRemFav) btnRemFav.hidden = !state.faviconAssetId;

        const bgLabel = document.getElementById('labelGlobalBg');
        const btnRemBg = document.getElementById('btnRemoveGlobalBg');
        if (bgLabel) bgLabel.textContent = theme.background_url ? `Asset #${state.backgroundAssetId}` : 'None';
        if (btnRemBg) btnRemBg.hidden = !state.backgroundAssetId;

        updatePreview();
    }

    async function loadGlobalTheme() {
        try {
            const res = await fetch('/api/runtime/theme.php?scope=global', { credentials: 'same-origin' });
            const data = await res.json();
            if (res.ok && data && data.success) {
                applyThemeToForm(data.theme, data.r2);
            }
        } catch (_) {}
    }

    function uploadAssetWithProgress(file, assetType, replaceId, progressEl, onSuccess) {
        const maxBytes = 5 * 1024 * 1024;
        if (file.size > maxBytes) {
            notify('File exceeds 5 MB upload limit.', 'error');
            return;
        }

        const fd = new FormData();
        fd.append('scope', 'global');
        fd.append('asset_type', assetType);
        fd.append('visibility', 'public');
        if (replaceId) fd.append('replace_asset_id', String(replaceId));
        fd.append('file', file);
        const csrf = getCsrfToken();
        if (csrf) fd.append('_csrf_token', csrf);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/api/runtime/assets.php', true);
        xhr.withCredentials = true;
        if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);

        if (progressEl) {
            progressEl.value = 0;
            progressEl.hidden = false;
        }

        xhr.upload.onprogress = (e) => {
            if (progressEl && e.lengthComputable) {
                progressEl.value = Math.round((e.loaded / e.total) * 100);
            }
        };

        xhr.onload = () => {
            if (progressEl) progressEl.hidden = true;
            try {
                const data = JSON.parse(xhr.responseText);
                if (xhr.status >= 200 && xhr.status < 300 && data.success) {
                    notify(`${assetType} uploaded to Cloudflare R2.`, 'success');
                    onSuccess(data.asset);
                } else {
                    notify(data.error || 'Upload failed.', 'error');
                }
            } catch (_) {
                notify('Invalid response from asset upload API.', 'error');
            }
        };

        xhr.onerror = () => {
            if (progressEl) progressEl.hidden = true;
            notify('Network error uploading asset.', 'error');
        };

        xhr.send(fd);
    }

    async function removeAsset(assetId, keyField) {
        if (!assetId) return;
        const headers = window.AdminShell ? window.AdminShell.getCsrfHeaders() : { 'Content-Type': 'application/json' };
        try {
            const res = await fetch(`/api/runtime/assets.php?scope=global&id=${Number(assetId)}`, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ scope: 'global', id: assetId }),
            });
            const data = await res.json();
            if (res.ok && data.success) {
                state[keyField] = null;
                notify('Asset removed from Cloudflare R2.', 'success');
                await loadGlobalTheme();
                if (window.GlobalRuntimeRenderer) window.GlobalRuntimeRenderer.refresh(true);
            } else {
                notify(data.error || 'Failed to delete asset.', 'error');
            }
        } catch (_) {
            notify('Network error removing asset.', 'error');
        }
    }

    async function publishGlobalTheme() {
        const btn = document.getElementById('btnPublishGlobalTheme');
        if (btn) btn.disabled = true;

        const payload = {
            scope: 'global',
            theme: {
                primary_color: document.getElementById('setting_brand_primary_color')?.value || '#5B3DF5',
                secondary_color: document.getElementById('setting_brand_secondary_color')?.value || '#A78BFA',
                accent_color: document.getElementById('setting_brand_accent_color')?.value || '#EC4899',
                background_color: document.getElementById('rt_background_color')?.value || '#F8FAFC',
                surface_color: document.getElementById('rt_surface_color')?.value || '#FFFFFF',
                text_color: document.getElementById('rt_text_color')?.value || '#0F172A',
                font_family: document.getElementById('rt_font_family')?.value || 'Inter, system-ui, -apple-system, sans-serif',
                logo_asset_id: state.logoAssetId,
                favicon_asset_id: state.faviconAssetId,
                background_asset_id: state.backgroundAssetId,
                custom_css: document.getElementById('rt_custom_css')?.value || '',
                sanitized_html_banner: document.getElementById('rt_html_banner')?.value || '',
                is_published: true,
            },
        };

        try {
            const headers = window.AdminShell ? window.AdminShell.getCsrfHeaders() : { 'Content-Type': 'application/json' };
            const res = await fetch('/api/runtime/theme.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify(payload),
            });
            const data = await res.json();
            if (res.ok && data.success) {
                notify('Global runtime theme saved and published.', 'success');
                if (window.GlobalRuntimeRenderer && data.bundle) {
                    window.GlobalRuntimeRenderer.broadcast(data.bundle);
                }
            } else {
                notify(data.error || 'Failed to publish theme.', 'error');
            }
        } catch (_) {
            notify('Network error publishing theme.', 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function bindUploader(btnId, fileId, progressId, assetType, stateKey, urlInputId) {
        const btn = document.getElementById(btnId);
        const input = document.getElementById(fileId);
        const prog = document.getElementById(progressId);
        if (!btn || !input) return;

        btn.addEventListener('click', () => input.click());
        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            input.value = '';
            if (!file) return;
            uploadAssetWithProgress(file, assetType, state[stateKey], prog, (asset) => {
                state[stateKey] = asset.id;
                if (urlInputId) {
                    const urlEl = document.getElementById(urlInputId);
                    if (urlEl) urlEl.value = asset.url;
                }
                publishGlobalTheme();
            });
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        loadGlobalTheme();

        ['brand_primary_color', 'brand_secondary_color', 'brand_accent_color'].forEach((ck) => {
            const picker = document.getElementById(`picker_${ck}`);
            const text = document.getElementById(`setting_${ck}`);
            if (picker && text) {
                picker.addEventListener('input', () => {
                    text.value = picker.value.toUpperCase();
                    updatePreview();
                });
                text.addEventListener('input', () => {
                    if (/^#[0-9A-Fa-f]{6}$/.test(text.value)) picker.value = text.value;
                    updatePreview();
                });
            }
        });

        ['rt_background_color', 'rt_surface_color', 'rt_text_color', 'rt_font_family'].forEach((id) => {
            document.getElementById(id)?.addEventListener('input', updatePreview);
        });

        bindUploader('btnUploadGlobalLogo', 'fileGlobalLogo', 'progressGlobalLogo', 'logo', 'logoAssetId', 'setting_company_logo');
        bindUploader('btnUploadGlobalFavicon', 'fileGlobalFavicon', 'progressGlobalFavicon', 'favicon', 'faviconAssetId', 'setting_platform_favicon');
        bindUploader('btnUploadGlobalBg', 'fileGlobalBg', 'progressGlobalBg', 'background', 'backgroundAssetId', null);

        document.getElementById('btnRemoveGlobalLogo')?.addEventListener('click', () => removeAsset(state.logoAssetId, 'logoAssetId'));
        document.getElementById('btnRemoveGlobalFavicon')?.addEventListener('click', () => removeAsset(state.faviconAssetId, 'faviconAssetId'));
        document.getElementById('btnRemoveGlobalBg')?.addEventListener('click', () => removeAsset(state.backgroundAssetId, 'backgroundAssetId'));
        document.getElementById('btnPublishGlobalTheme')?.addEventListener('click', publishGlobalTheme);
    });
})();
