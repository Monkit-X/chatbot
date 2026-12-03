(function () {
    'use strict';

    const state = {
        logoAssetId: null,
        r2Configured: false,
    };

    function getCsrfToken() {
        return typeof window.getCsrfToken === 'function' ? window.getCsrfToken() : '';
    }

    function setStatus(msg, ok = true) {
        const el = document.getElementById('wsThemeStatusMsg');
        if (el) {
            el.textContent = msg;
            el.style.color = ok ? '#059669' : '#dc2626';
        }
    }

    async function loadWorkspaceTheme() {
        try {
            const res = await fetch('/api/runtime/theme.php', { credentials: 'same-origin' });
            const data = await res.json();
            if (!res.ok || !data || !data.success) return;

            state.r2Configured = Boolean(data.r2 && data.r2.configured);
            const badge = document.getElementById('wsRuntimeR2Badge');
            if (badge) {
                badge.className = `badge-status-pill ${state.r2Configured ? 'badge-success' : 'badge-warning'}`;
                badge.textContent = state.r2Configured ? 'R2 Connected' : 'R2 Not Configured';
            }

            const t = data.theme;
            if (!t) return;
            state.logoAssetId = t.logo_asset_id || null;

            const setVal = (id, v) => {
                const el = document.getElementById(id);
                if (el && v !== undefined && v !== null) el.value = v;
            };
            setVal('wsThemePrimary', t.primary_color);
            setVal('wsThemeSecondary', t.secondary_color);
            setVal('wsThemeAccent', t.accent_color);
            setVal('wsThemeFont', t.font_family);
            setVal('wsThemeCustomCss', t.custom_css || '');

            const img = document.getElementById('previewWsRuntimeLogo');
            const remBtn = document.getElementById('btnRemoveWsRuntimeLogo');
            if (img) {
                img.src = t.logo_url || '';
                img.hidden = !t.logo_url;
            }
            if (remBtn) remBtn.hidden = !state.logoAssetId;
        } catch (_) {}
    }

    function uploadWorkspaceLogo(file) {
        if (file.size > 5 * 1024 * 1024) {
            setStatus('File exceeds 5 MB limit.', false);
            return;
        }
        const fd = new FormData();
        fd.append('asset_type', 'org_logo');
        fd.append('visibility', 'organization');
        if (state.logoAssetId) fd.append('replace_asset_id', String(state.logoAssetId));
        fd.append('file', file);
        const csrf = getCsrfToken();
        if (csrf) fd.append('_csrf_token', csrf);

        const prog = document.getElementById('progressWsRuntimeLogo');
        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/api/runtime/assets.php', true);
        xhr.withCredentials = true;
        if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);

        if (prog) { prog.value = 0; prog.hidden = false; }
        xhr.upload.onprogress = (e) => {
            if (prog && e.lengthComputable) prog.value = Math.round((e.loaded / e.total) * 100);
        };
        xhr.onload = () => {
            if (prog) prog.hidden = true;
            try {
                const data = JSON.parse(xhr.responseText);
                if (xhr.status >= 200 && xhr.status < 300 && data.success) {
                    state.logoAssetId = data.asset.id;
                    setStatus('Logo uploaded to R2. Publishing theme...', true);
                    publishWorkspaceTheme();
                } else {
                    setStatus(data.error || 'Upload failed.', false);
                }
            } catch (_) {
                setStatus('Invalid upload response.', false);
            }
        };
        xhr.onerror = () => {
            if (prog) prog.hidden = true;
            setStatus('Network error during upload.', false);
        };
        xhr.send(fd);
    }

    async function publishWorkspaceTheme() {
        const btn = document.getElementById('btnPublishWsTheme');
        if (btn) btn.disabled = true;

        try {
            const csrf = getCsrfToken();
            const res = await fetch('/api/runtime/theme.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
                },
                body: JSON.stringify({
                    theme: {
                        primary_color: document.getElementById('wsThemePrimary')?.value || '#5B3DF5',
                        secondary_color: document.getElementById('wsThemeSecondary')?.value || '#A78BFA',
                        accent_color: document.getElementById('wsThemeAccent')?.value || '#EC4899',
                        font_family: document.getElementById('wsThemeFont')?.value || 'Inter, system-ui, -apple-system, sans-serif',
                        logo_asset_id: state.logoAssetId,
                        custom_css: document.getElementById('wsThemeCustomCss')?.value || '',
                        is_published: true,
                    },
                }),
            });
            const data = await res.json();
            if (res.ok && data.success) {
                setStatus('Workspace theme published!', true);
                await loadWorkspaceTheme();
                if (window.GlobalRuntimeRenderer && data.bundle) {
                    window.GlobalRuntimeRenderer.broadcast(data.bundle);
                }
            } else {
                setStatus(data.error || 'Failed to publish workspace theme.', false);
            }
        } catch (_) {
            setStatus('Network error publishing theme.', false);
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function removeWorkspaceLogo() {
        if (!state.logoAssetId) return;
        const csrf = getCsrfToken();
        try {
            const res = await fetch(`/api/runtime/assets.php?id=${Number(state.logoAssetId)}`, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
                },
                body: JSON.stringify({ id: state.logoAssetId }),
            });
            const data = await res.json();
            if (res.ok && data.success) {
                state.logoAssetId = null;
                setStatus('Logo removed.', true);
                await loadWorkspaceTheme();
                if (window.GlobalRuntimeRenderer) window.GlobalRuntimeRenderer.refresh(true);
            } else {
                setStatus(data.error || 'Failed to remove logo.', false);
            }
        } catch (_) {
            setStatus('Network error removing logo.', false);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        loadWorkspaceTheme();
        const btnUp = document.getElementById('btnUploadWsRuntimeLogo');
        const fileIn = document.getElementById('fileWsRuntimeLogo');
        if (btnUp && fileIn) {
            btnUp.addEventListener('click', () => fileIn.click());
            fileIn.addEventListener('change', () => {
                const f = fileIn.files && fileIn.files[0];
                fileIn.value = '';
                if (f) uploadWorkspaceLogo(f);
            });
        }
        document.getElementById('btnRemoveWsRuntimeLogo')?.addEventListener('click', removeWorkspaceLogo);
        document.getElementById('btnPublishWsTheme')?.addEventListener('click', publishWorkspaceTheme);
    });
})();
