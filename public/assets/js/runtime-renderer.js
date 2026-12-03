(function () {
    'use strict';

    if (window.GlobalRuntimeRenderer) {
        return;
    }

    const RENDER_ENDPOINT = '/api/runtime/render.php';
    const CHANNEL_NAME = 'global-runtime-theme';
    let lastVersion = null;
    let lastBundle = null;
    let channel = null;

    try {
        if (typeof BroadcastChannel === 'function') {
            channel = new BroadcastChannel(CHANNEL_NAME);
            channel.addEventListener('message', (ev) => {
                if (ev && ev.data && ev.data.type === 'theme_updated') {
                    if (ev.data.bundle) {
                        applyBundle(ev.data.bundle);
                    } else {
                        refresh(true);
                    }
                }
            });
        }
    } catch (_) {}

    function ensureStyleEl(id) {
        let el = document.getElementById(id);
        if (!el) {
            el = document.createElement('style');
            el.id = id;
            document.head.appendChild(el);
        }
        return el;
    }

    function ensureFaviconLink() {
        let link = document.querySelector('link[rel="icon"], link[rel="shortcut icon"]');
        if (!link) {
            link = document.createElement('link');
            link.rel = 'icon';
            document.head.appendChild(link);
        }
        return link;
    }

    function applyBundle(bundle) {
        if (!bundle || typeof bundle !== 'object') return;
        if (bundle.is_published === false) return;

        lastBundle = bundle;
        lastVersion = bundle.version || null;

        const root = document.documentElement;
        const vars = bundle.css_variables || {};
        Object.keys(vars).forEach((key) => {
            if (vars[key]) {
                root.style.setProperty(key, String(vars[key]));
            }
        });

        // Map to existing dashboard/admin primary CSS tokens when customized
        if (vars['--brand-primary']) {
            root.style.setProperty('--primary', String(vars['--brand-primary']));
            root.style.setProperty('--admin-primary', String(vars['--brand-primary']));
        }
        if (vars['--brand-font']) {
            root.style.setProperty('--font-sans', String(vars['--brand-font']));
        }

        // Custom font stylesheet
        const existingFont = document.getElementById('global-runtime-font-link');
        if (bundle.font_url) {
            const fontLink = existingFont || document.createElement('link');
            fontLink.id = 'global-runtime-font-link';
            fontLink.rel = 'stylesheet';
            fontLink.href = String(bundle.font_url);
            if (!existingFont) document.head.appendChild(fontLink);
        } else if (existingFont) {
            existingFont.remove();
        }

        // Custom CSS & background image variable
        const assets = bundle.assets || {};
        if (assets.background_url) {
            root.style.setProperty('--brand-bg-image', `url("${String(assets.background_url).replace(/"/g, '\\"')}")`);
        } else {
            root.style.removeProperty('--brand-bg-image');
        }

        const styleEl = ensureStyleEl('global-runtime-custom-css');
        styleEl.textContent = bundle.custom_css ? String(bundle.custom_css) : '';

        // Favicon
        if (assets.favicon_url) {
            const fav = ensureFaviconLink();
            fav.href = String(assets.favicon_url);
        }

        // Logo elements
        if (assets.logo_url) {
            document.querySelectorAll('[data-runtime-logo]').forEach((img) => {
                if (img.tagName === 'IMG') {
                    img.src = String(assets.logo_url);
                    img.hidden = false;
                }
            });
        }

        // Background elements
        document.querySelectorAll('[data-runtime-bg]').forEach((el) => {
            if (assets.background_url) {
                el.style.backgroundImage = `url("${String(assets.background_url).replace(/"/g, '\\"')}")`;
                el.style.backgroundSize = 'cover';
                el.style.backgroundPosition = 'center';
            } else {
                el.style.backgroundImage = '';
            }
        });

        // Sanitized HTML slots (header, footer, banner)
        const htmlSlots = bundle.html || {};
        ['header', 'footer', 'banner'].forEach((slot) => {
            const content = htmlSlots[slot] || '';
            const targets = document.querySelectorAll(`[data-runtime-slot="${slot}"]`);
            targets.forEach((el) => {
                el.innerHTML = content;
                el.hidden = !content;
            });
        });

        // Auto-mount banner if configured and no explicit banner slot exists
        if (document.querySelectorAll('[data-runtime-slot="banner"]').length === 0) {
            let bannerMount = document.getElementById('globalRuntimeBannerMount');
            if (htmlSlots.banner) {
                if (!bannerMount && document.body) {
                    bannerMount = document.createElement('div');
                    bannerMount.id = 'globalRuntimeBannerMount';
                    bannerMount.setAttribute('data-runtime-slot', 'banner');
                    bannerMount.style.cssText = 'width:100%;padding:8px 16px;text-align:center;font-size:13px;background:var(--brand-primary,#5B3DF5);color:#fff;z-index:9999;';
                    document.body.insertBefore(bannerMount, document.body.firstChild);
                }
                if (bannerMount) {
                    bannerMount.innerHTML = htmlSlots.banner;
                    bannerMount.hidden = false;
                }
            } else if (bannerMount) {
                bannerMount.innerHTML = '';
                bannerMount.hidden = true;
            }
        }

        window.dispatchEvent(new CustomEvent('runtime:applied', { detail: { bundle } }));
    }

    async function refresh(force = false) {
        try {
            const url = force ? `${RENDER_ENDPOINT}?_ts=${Date.now()}` : RENDER_ENDPOINT;
            const res = await fetch(url, { credentials: 'same-origin' });
            if (res.status === 304) return lastBundle;
            if (!res.ok) return null;
            const data = await res.json();
            if (data && data.success && data.bundle) {
                if (force || data.bundle.version !== lastVersion) {
                    applyBundle(data.bundle);
                }
                return data.bundle;
            }
        } catch (_) {
            // Silent runtime fetch fallback
        }
        return null;
    }

    function broadcast(bundle) {
        if (bundle) {
            applyBundle(bundle);
        }
        try {
            if (channel) {
                channel.postMessage({ type: 'theme_updated', bundle: bundle || null });
            }
        } catch (_) {}
    }

    window.GlobalRuntimeRenderer = {
        refresh,
        applyBundle,
        broadcast,
        getLastBundle: () => lastBundle,
    };

    window.addEventListener('runtime:refresh', () => refresh(true));

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => refresh(false));
    } else {
        refresh(false);
    }

    // Periodic lightweight ETag-cached check so published theme updates apply live without reload
    setInterval(() => refresh(false), 30000);
})();
