(() => {
    'use strict';

    const SECTIONS = [
        'general', 'customer-defaults', 'plans', 'billing',
        'ai-providers', 'ai-usage', 'channels', 'smtp',
        'security', 'limits', 'guardrails', 'notifications',
        'monitoring', 'feature-flags', 'retention', 'maintenance'
    ];

    const HASH_ALIASES = {
        platform: 'customer-defaults',
        aimodels: 'ai-providers',
        integrations: 'channels',
        access: 'security',
        account: 'security',
        privacy: 'guardrails',
        preferences: 'general',
        advanced: 'limits'
    };

    const state = {
        currentSection: 'general',
        isSuperAdmin: false,
        registry: null,
        effectiveConfig: null,
        diagnostics: null,
        snapshotSettings: {},
        health: null,
        integrations: null,
        plans: [],
        initialValues: {},
        dirtyKeys: new Set(),
        isSaving: false,
        auditPage: 1
    };

    document.addEventListener('DOMContentLoaded', async () => {
        await AdminShell.init('settings');
        state.isSuperAdmin = Boolean(AdminShell.isSuperAdmin);

        const titleEl = document.getElementById('adminPageTitle');
        if (titleEl) titleEl.textContent = 'System Settings';

        initAdminProfile();
        initNavigation();
        initSearchFilter();
        initValidationSync();
        initChangeTracking();
        initSaveAndResetHandlers();
        initActionButtons();
        initPasswordControls();
        initAuditViewerControls();

        await loadAllSettingsState();
    });

    /* ======================================================================
       SAFE API FETCH HELPER (PRESERVES AUTH / CSRF / ERROR BOUNDARIES)
       ====================================================================== */
    async function apiFetch(url, options = {}) {
        const opts = {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options,
            headers: {
                Accept: 'application/json',
                ...(options.headers || {})
            }
        };
        if (opts.method && ['POST', 'PUT', 'PATCH', 'DELETE'].includes(opts.method.toUpperCase())) {
            opts.headers['Content-Type'] = 'application/json';
            const csrf = AdminShell.getCsrfToken();
            if (csrf) opts.headers['X-CSRF-Token'] = csrf;
        }
        const res = await fetch(url, opts);
        let data = null;
        try {
            data = await res.json();
        } catch (_) {}

        if (res.status === 401) {
            window.location.replace('/admin/login/');
            throw new Error('Administrator authentication required.');
        }
        return { ok: res.ok, status: res.status, data };
    }

    function initAdminProfile() {
        const u = AdminShell.adminUser;
        if (!u) return;
        const n = document.getElementById('accountAdminName');
        const e = document.getElementById('accountAdminEmail');
        const r = document.getElementById('accountAdminRole');
        if (n) n.value = u.name || 'Administrator';
        if (e) e.value = u.email || '';
        if (r) r.value = u.is_super_admin ? 'Super Admin (Full Control)' : 'Sub Admin (Read-Only Settings)';
    }

    /* ======================================================================
       ACCESSIBLE 16-SECTION NAVIGATION + KEYBOARD SUPPORT
       ====================================================================== */
    function switchSection(rawSection, updateHash = true) {
        const resolved = HASH_ALIASES[rawSection] || rawSection;
        const sectionId = SECTIONS.includes(resolved) ? resolved : 'general';
        state.currentSection = sectionId;

        const tabButtons = [...document.querySelectorAll('.sec-nav-item[data-section]')];
        tabButtons.forEach((btn) => {
            const active = btn.dataset.section === sectionId;
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
            btn.tabIndex = active ? 0 : -1;
            if (active) {
                btn.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            }
        });

        document.querySelectorAll('.settings-pane').forEach((pane) => {
            const isActive = pane.id === `pane-${sectionId}`;
            pane.hidden = !isActive;
            if (isActive) {
                pane.setAttribute('tabindex', '0');
            } else {
                pane.removeAttribute('tabindex');
            }
        });

        const mobileSel = document.getElementById('mobileSectionSelect');
        if (mobileSel && mobileSel.value !== sectionId) {
            mobileSel.value = sectionId;
        }

        if (updateHash && history.replaceState) {
            history.replaceState(null, '', `#${sectionId}`);
        }

        if (updateHash) {
            const ws = document.getElementById('settingsWorkspace');
            if (ws) {
                const rect = ws.getBoundingClientRect();
                if (rect.top < 76) {
                    window.scrollTo({ top: Math.max(0, window.scrollY + rect.top - 84), behavior: 'smooth' });
                }
            }
        }

        if (rawSection === 'account') {
            document.getElementById('adminPasswordCard')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }
    window.navigateToSection = switchSection;

    function initNavigation() {
        const tabs = [...document.querySelectorAll('.sec-nav-item[data-section]')];
        tabs.forEach((btn, idx) => {
            btn.addEventListener('click', () => switchSection(btn.dataset.section));
            btn.addEventListener('keydown', (e) => {
                let targetIdx = null;
                if (e.key === 'ArrowDown' || e.key === 'ArrowRight') targetIdx = (idx + 1) % tabs.length;
                else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') targetIdx = (idx - 1 + tabs.length) % tabs.length;
                else if (e.key === 'Home') targetIdx = 0;
                else if (e.key === 'End') targetIdx = tabs.length - 1;
                if (targetIdx !== null) {
                    e.preventDefault();
                    const visible = tabs.filter((t) => !t.hidden);
                    const nextTab = visible[targetIdx % visible.length] || tabs[targetIdx];
                    if (nextTab) {
                        nextTab.focus();
                        switchSection(nextTab.dataset.section);
                    }
                }
            });
        });

        document.getElementById('mobileSectionSelect')?.addEventListener('change', (e) => {
            switchSection(e.target.value);
        });

        const applyHash = () => {
            const h = (window.location.hash || '').replace('#', '').trim().toLowerCase();
            switchSection(h || 'general', false);
        };
        window.addEventListener('hashchange', applyHash);
        applyHash();
    }

    /* ======================================================================
       LIVE SEARCH ACROSS 16 MODULES
       ====================================================================== */
    function initSearchFilter() {
        const searchEl = document.getElementById('settingsSearchInput');
        const countEl = document.getElementById('settingsSearchCount');
        if (!searchEl) return;

        const runFilter = () => {
            const q = searchEl.value.trim().toLowerCase();
            const navItems = [...document.querySelectorAll('.sec-nav-item[data-section]')];
            let matchCount = 0;

            navItems.forEach((btn) => {
                const secId = btn.dataset.section;
                const pane = document.getElementById(`pane-${secId}`);
                const haystack = `${btn.textContent} ${btn.dataset.keywords || ''} ${pane ? pane.textContent : ''}`.toLowerCase();
                const matched = !q || haystack.includes(q);
                btn.hidden = !matched;
                if (matched) matchCount++;

                if (pane) {
                    pane.querySelectorAll('.settings-card').forEach((card) => {
                        const cardHay = `${card.textContent} ${card.dataset.search || ''}`.toLowerCase();
                        card.classList.toggle('is-search-dimmed', Boolean(q && matched && !cardHay.includes(q)));
                    });
                }
            });

            // Hide section group headings when all following items until next heading are hidden
            const sidebar = document.querySelector('.settings-secondary-sidebar');
            if (sidebar) {
                const children = [...sidebar.children];
                for (let i = 0; i < children.length; i++) {
                    if (!children[i].classList.contains('nav-group-heading')) continue;
                    let anyVisible = false;
                    for (let j = i + 1; j < children.length && !children[j].classList.contains('nav-group-heading'); j++) {
                        if (children[j].classList.contains('sec-nav-item') && !children[j].hidden) {
                            anyVisible = true;
                            break;
                        }
                    }
                    children[i].hidden = !anyVisible;
                }
            }

            if (countEl) {
                countEl.textContent = q ? `${matchCount} of 16 modules match "${q}"` : '16 modules';
            }

            if (q && matchCount > 0) {
                const activeBtn = document.querySelector(`.sec-nav-item[data-section="${state.currentSection}"]`);
                if (activeBtn && activeBtn.hidden) {
                    const firstVisible = navItems.find((b) => !b.hidden);
                    if (firstVisible) switchSection(firstVisible.dataset.section, false);
                }
            }
        };

        searchEl.addEventListener('input', runFilter);
        searchEl.addEventListener('search', runFilter);
    }

    /* ======================================================================
       PARALLEL LOAD OF SETTINGS, REGISTRY, DIAGNOSTICS & MODULE APIS
       ====================================================================== */
    async function loadAllSettingsState() {
        const errBanner = document.getElementById('settingsErrorBanner');
        const errText = document.getElementById('settingsErrorBannerText');
        const subBanner = document.getElementById('subAdminBanner');
        if (errBanner) errBanner.hidden = true;
        if (subBanner) subBanner.hidden = state.isSuperAdmin;

        try {
            const requests = [
                apiFetch('/api/admin/settings/index.php'),
                apiFetch('/api/health.php'),
                apiFetch('/api/admin/subscriptions/index.php'),
                apiFetch('/api/admin/subscriptions/plans.php'),
                apiFetch('/api/admin/usage/index.php'),
                apiFetch('/api/admin/integrations/index.php'),
                apiFetch('/api/admin/team/index.php'),
                apiFetch('/api/admin/notifications/index.php?limit=5'),
                apiFetch('/api/admin/health.php')
            ];

            if (state.isSuperAdmin) {
                requests.push(
                    apiFetch('/api/admin/settings/index.php?action=registry'),
                    apiFetch('/api/admin/settings/index.php?action=effective_config'),
                    apiFetch('/api/admin/settings/index.php?action=diagnostics')
                );
            }

            const results = await Promise.allSettled(requests);
            const getRes = (idx) => (results[idx] && results[idx].status === 'fulfilled') ? results[idx].value : null;

            const snapRes = getRes(0);
            const healthRes = getRes(1);
            const subRes = getRes(2);
            const plansRes = getRes(3);
            const usageRes = getRes(4);
            const intRes = getRes(5);
            const teamRes = getRes(6);
            const notifRes = getRes(7);
            const adminHealthRes = getRes(8);

            const regRes = state.isSuperAdmin ? getRes(9) : null;
            const effRes = state.isSuperAdmin ? getRes(10) : null;
            const diagRes = state.isSuperAdmin ? getRes(11) : null;

            if (!snapRes || !snapRes.ok || !snapRes.data?.success) {
                if (errBanner && errText) {
                    errText.textContent = snapRes?.data?.error || 'Failed to load core platform settings snapshot.';
                    errBanner.hidden = false;
                }
            } else {
                state.snapshotSettings = snapRes.data.settings || {};
            }

            state.health = healthRes?.data || null;
            state.adminHealth = adminHealthRes?.data?.success ? adminHealthRes.data : null;
            state.integrations = intRes?.data || null;
            state.plans = plansRes?.data?.plans || [];
            state.registry = regRes?.ok ? regRes.data.registry : null;
            state.effectiveConfig = effRes?.ok ? effRes.data.effective_config : null;
            state.diagnostics = diagRes?.ok ? diagRes.data.diagnostics : null;

            populateFormValues();

            SettingsModules.applyRegistryMetadata(state.registry, state.effectiveConfig, state.isSuperAdmin);
            SettingsModules.renderCustomerDefaultsPlan(subRes?.data);
            SettingsModules.renderPlansTable(state.plans);
            SettingsModules.renderBillingDiagnostics(state.diagnostics, state.effectiveConfig);
            SettingsModules.renderAiProviders(state.diagnostics, state.health, state.effectiveConfig);
            SettingsModules.renderAiUsage(usageRes?.data);
            SettingsModules.renderChannels(state.integrations, state.diagnostics);
            SettingsModules.renderSmtpDiagnostics(state.diagnostics, state.effectiveConfig);
            SettingsModules.renderNotifications(notifRes?.data);
            SettingsModules.renderMonitoringHealth(state.adminHealth || state.health, state.diagnostics, state.integrations);
            SettingsModules.renderFeatureFlags(state.effectiveConfig, state.plans, state.integrations);
            SettingsModules.renderEffectiveConfigMatrix(state.effectiveConfig);

            updateMaintenanceAndCacheUi();
            enforceSuperAdminControlStates();
            resetDirtyState();

            await loadAuditLogs(1, teamRes?.data);

            const tsEl = document.getElementById('settingsSyncTimestamp');
            if (tsEl) tsEl.textContent = `Synced ${new Date().toLocaleTimeString()}`;
        } catch (err) {
            if (errBanner && errText) {
                errText.textContent = err.message || 'Network error loading configuration.';
                errBanner.hidden = false;
            }
        }
    }

    function populateFormValues() {
        const eff = state.effectiveConfig || {};
        const snap = state.snapshotSettings || {};

        document.querySelectorAll('#settingsWorkspace [name]').forEach((el) => {
            const key = el.name;
            if (!key) return;
            const effEntry = eff[key];
            if (effEntry && effEntry.secret) return;

            let val;
            if (effEntry && effEntry.effective_value !== undefined && effEntry.effective_value !== null) {
                val = typeof effEntry.effective_value === 'boolean'
                    ? (effEntry.effective_value ? 'true' : 'false')
                    : String(effEntry.effective_value);
            } else if (snap[key] !== undefined && snap[key] !== null) {
                val = String(snap[key]);
            }

            if (val !== undefined) {
                if (el.tagName === 'SELECT' && !Array.from(el.options).some((o) => o.value === val)) {
                    const opt = document.createElement('option');
                    opt.value = val;
                    opt.textContent = val;
                    el.appendChild(opt);
                }
                el.value = val;
            }
            state.initialValues[key] = el.value;
        });

        // Clear password replacement fields cleanly (never populate with masked bullets)
        document.querySelectorAll('[data-secret-key]').forEach((el) => {
            el.value = '';
        });

        // Sync SSE timeout mirror in Section 5 AI providers
        const aiSseEl = document.getElementById('setting_sse_timeout_seconds_ai');
        const mainSseEl = document.getElementById('setting_sse_timeout_seconds');
        if (aiSseEl && mainSseEl) {
            aiSseEl.value = mainSseEl.value;
        }

        // Sync color swatches strictly as visual preview (without persisting to localStorage)
        ['brand_primary_color', 'brand_secondary_color', 'brand_accent_color'].forEach((ck) => {
            const picker = document.getElementById(`picker_${ck}`);
            const text = document.getElementById(`setting_${ck}`);
            if (picker && text && /^#[0-9A-Fa-f]{6}$/.test(text.value)) {
                picker.value = text.value;
            }
        });
    }

    function updateMaintenanceAndCacheUi() {
        const maint = state.diagnostics?.maintenance;
        const isMaint = maint ? Boolean(maint.enabled) : (state.snapshotSettings?.system_status === 'maintenance');
        const badge = document.getElementById('globalSystemStateBadge');
        const secPill = document.getElementById('maintenanceModeStatusPill');
        const banner = document.getElementById('activeMaintenanceBanner');
        const bannerText = document.getElementById('activeMaintenanceBannerText');

        if (badge) {
            badge.className = `cfg-badge ${isMaint ? 'badge-danger' : 'badge-ok'}`;
            badge.textContent = isMaint ? 'Maintenance Mode Active (503)' : 'Operational';
        }
        if (secPill) {
            secPill.className = `cfg-badge ${isMaint ? 'badge-danger' : 'badge-ok'}`;
            secPill.textContent = isMaint ? 'Maintenance Mode' : 'Operational';
        }
        if (banner) {
            banner.hidden = !isMaint;
            if (isMaint && bannerText && maint?.message) {
                bannerText.textContent = `${maint.message} (Retry-After: ${maint.retry_after || 300}s).`;
            }
        }

        const cacheEl = document.getElementById('cacheOpsStatusSummary');
        const c = state.diagnostics?.cache;
        if (cacheEl) {
            cacheEl.textContent = c
                ? `Active cache: File (${c.last_layer}) • APCu: ${c.apcu_available ? 'Yes' : 'No'} • TTL: ${c.ttl_seconds}s • Hits: ${c.hits} / Misses: ${c.misses}`
                : 'Super Admin privileges required for live cache telemetry.';
        }
    }

    function enforceSuperAdminControlStates() {
        const canMutate = state.isSuperAdmin;
        const hdrSave = document.getElementById('btnHeaderSaveAll');
        const btnCache = document.getElementById('btnClearCache');
        const btnDryRun = document.getElementById('btnRetentionDryRun');
        if (hdrSave) hdrSave.disabled = !canMutate;
        if (btnCache) btnCache.disabled = !canMutate;
        if (btnDryRun) btnDryRun.disabled = !canMutate;
        document.querySelectorAll('.btn-save-section').forEach((btn) => {
            btn.disabled = !canMutate;
        });

        if (!canMutate) {
            document.querySelectorAll('#settingsWorkspace input, #settingsWorkspace select, #settingsWorkspace textarea').forEach((el) => {
                if (!el.closest('#adminPasswordCard')) {
                    el.disabled = true;
                }
            });
        }
    }

    /* ======================================================================
       DIRTY STATE TRACKING & UNSAVED GUARD
       ====================================================================== */
    function updateDirtyBadges() {
        const badge = document.getElementById('unsavedChangesBadge');
        const resetBtn = document.getElementById('btnResetUnsaved');
        const count = state.dirtyKeys.size;

        if (badge) {
            badge.hidden = count === 0;
            badge.textContent = `${count} Unsaved Change${count === 1 ? '' : 's'}`;
        }
        if (resetBtn) {
            resetBtn.disabled = count === 0;
        }

        document.querySelectorAll('.sec-nav-item[data-section]').forEach((btn) => {
            const pane = document.getElementById(`pane-${btn.dataset.section}`);
            let hasDirty = false;
            if (pane) {
                pane.querySelectorAll('[name], [data-secret-key]').forEach((el) => {
                    const k = el.name || el.dataset.secretKey;
                    if (k && state.dirtyKeys.has(k)) hasDirty = true;
                });
            }
            btn.classList.toggle('is-dirty', hasDirty);
        });
    }

    function resetDirtyState() {
        state.dirtyKeys.clear();
        updateDirtyBadges();
    }

    function initChangeTracking() {
        const ws = document.getElementById('settingsWorkspace');
        if (!ws) return;

        const handleFieldChange = (el) => {
            if (el.dataset.mirrorKey === 'sse_timeout_seconds') {
                const main = document.getElementById('setting_sse_timeout_seconds');
                if (main) {
                    main.value = el.value;
                    if (main.value !== (state.initialValues.sse_timeout_seconds ?? '')) {
                        state.dirtyKeys.add('sse_timeout_seconds');
                    } else {
                        state.dirtyKeys.delete('sse_timeout_seconds');
                    }
                    updateDirtyBadges();
                }
                return;
            }
            if (el.name === 'sse_timeout_seconds') {
                const mirror = document.getElementById('setting_sse_timeout_seconds_ai');
                if (mirror) mirror.value = el.value;
            }

            if (el.dataset.secretKey) {
                if (el.value.trim() !== '') state.dirtyKeys.add(el.dataset.secretKey);
                else state.dirtyKeys.delete(el.dataset.secretKey);
                updateDirtyBadges();
                return;
            }

            if (el.name && Object.prototype.hasOwnProperty.call(state.initialValues, el.name)) {
                if (el.value !== state.initialValues[el.name]) state.dirtyKeys.add(el.name);
                else state.dirtyKeys.delete(el.name);
                updateDirtyBadges();
            }
        };

        ws.addEventListener('input', (e) => handleFieldChange(e.target));
        ws.addEventListener('change', (e) => handleFieldChange(e.target));

        window.addEventListener('beforeunload', (e) => {
            if (state.dirtyKeys.size > 0) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
    }

    /* ======================================================================
       VALIDATE INPUT AFTER INTERACTION + ACCESSIBLE ERROR SYNC
       ====================================================================== */
    function initValidationSync() {
        const ws = document.getElementById('settingsWorkspace');
        const announcer = document.getElementById('settingsAriaLive');
        if (!ws) return;

        const supportsUserInvalid = typeof CSS !== 'undefined' && CSS.supports && CSS.supports('selector(:user-invalid)');
        const interacted = new WeakSet();

        const syncField = (el, announce = false) => {
            if (!el.matches?.('input, select, textarea') || el.disabled || el.readOnly) return;
            const isValid = el.checkValidity();
            if (!supportsUserInvalid) {
                el.classList.toggle('user-invalid-fallback', !isValid);
                el.classList.toggle('user-valid-fallback', isValid);
            }
            el.setAttribute('aria-invalid', isValid ? 'false' : 'true');
            const errId = el.dataset.error;
            if (errId) {
                const errEl = document.getElementById(errId);
                if (!isValid && announce && announcer && errEl) {
                    announcer.textContent = errEl.textContent.trim();
                }
            }
        };

        ws.querySelectorAll('input, select, textarea').forEach((el) => el.setAttribute('aria-invalid', 'false'));
        ws.addEventListener('blur', (e) => {
            interacted.add(e.target);
            syncField(e.target, true);
        }, true);
        ws.addEventListener('input', (e) => {
            if (interacted.has(e.target) || e.target.getAttribute('aria-invalid') === 'true') {
                syncField(e.target, false);
            }
        });
        ws.addEventListener('change', (e) => syncField(e.target, true));
    }

    /* ======================================================================
       NATIVE CONFIRMATION MODAL (<dialog>.showModal())
       ====================================================================== */
    function openConfirmDialog({ title, message, confirmText = 'Confirm Change', danger = false }) {
        const dialog = document.getElementById('settingsConfirmDialog');
        const titleEl = document.getElementById('confirmDialogTitle');
        const msgEl = document.getElementById('confirmDialogMessage');
        const proceedBtn = document.getElementById('confirmDialogProceedBtn');

        if (!dialog || typeof dialog.showModal !== 'function') {
            return Promise.resolve(window.confirm(`${title}\n\n${message}`));
        }

        if (titleEl) titleEl.textContent = title;
        if (msgEl) msgEl.textContent = message;
        if (proceedBtn) {
            proceedBtn.textContent = confirmText;
            proceedBtn.className = danger ? 'btn-settings-danger' : 'btn-save-primary';
        }

        dialog.returnValue = '';
        return new Promise((resolve) => {
            const onClose = () => {
                const chosen = dialog.returnValue;
                dialog.returnValue = '';
                resolve(chosen === 'confirm');
            };
            dialog.addEventListener('close', onClose, { once: true });
            dialog.showModal();
        });
    }

    /* ======================================================================
       PAYLOAD COLLECTION, CLIENT CHECKS & SAVE FLOW
       ====================================================================== */
    function collectEditablePayload(scopeEl) {
        const payload = {};
        const invalidEls = [];

        scopeEl.querySelectorAll('[name]').forEach((el) => {
            if (!el.name || el.disabled || el.readOnly) return;
            const def = state.registry?.settings?.[el.name];
            if (def && (!def.editable || !def.implemented)) return;

            if (!el.checkValidity()) {
                el.setAttribute('aria-invalid', 'true');
                el.classList.add('user-invalid-fallback');
                invalidEls.push(el);
            }

            if (state.dirtyKeys.has(el.name)) {
                payload[el.name] = el.value;
            }
        });

        // Secret replacements: only include when explicitly typed and NOT bullet placeholder
        scopeEl.querySelectorAll('[data-secret-key]').forEach((el) => {
            if (el.disabled) return;
            const k = el.dataset.secretKey;
            const raw = (el.value || '').trim();
            if (raw !== '' && !/^[\u2022*]+$/.test(raw)) {
                payload[k] = raw;
            }
        });

        if (invalidEls.length > 0) {
            invalidEls[0].focus();
            throw new Error('Please fix highlighted validation errors before saving.');
        }

        // Cross-field backend invariants
        const effVal = (k, fallback) => {
            if (payload[k] !== undefined) return Number(payload[k]);
            if (state.initialValues[k] !== undefined && state.initialValues[k] !== '') return Number(state.initialValues[k]);
            return fallback;
        };
        if (payload.webhook_connect_timeout !== undefined || payload.webhook_timeout !== undefined) {
            if (effVal('webhook_connect_timeout', 3) > effVal('webhook_timeout', 5)) {
                throw new Error('Webhook connect timeout must not exceed total webhook timeout.');
            }
        }
        if (payload.rag_chunk_size !== undefined || payload.rag_chunk_overlap !== undefined) {
            if (effVal('rag_chunk_overlap', 150) >= effVal('rag_chunk_size', 1000)) {
                throw new Error('Document chunk overlap must be strictly smaller than chunk size.');
            }
        }

        return payload;
    }

    async function maybeConfirmSensitiveChanges(payload) {
        if (payload.system_status === 'maintenance' && state.initialValues.system_status !== 'maintenance') {
            const ok = await openConfirmDialog({
                title: 'Activate Maintenance Mode?',
                message: 'Activating Maintenance Mode immediately returns HTTP 503 on public pages, customer workspaces, widget endpoints, and chat streams. Super Admin routes and /api/health.php remain accessible.',
                confirmText: 'Activate Maintenance Mode',
                danger: true
            });
            if (!ok) return false;
        }

        if (payload.default_llm_model !== undefined && payload.default_llm_model !== state.initialValues.default_llm_model) {
            const ok = await openConfirmDialog({
                title: 'Switch Default Chat LLM Model?',
                message: `Change global default model to "${payload.default_llm_model}"? Agents without a custom model override will use this model immediately.`,
                confirmText: 'Switch Default Model'
            });
            if (!ok) return false;
        }

        if (payload.razorpay_credentials_source !== undefined || payload.razorpay_env !== undefined || payload.smtp_credentials_source !== undefined) {
            const ok = await openConfirmDialog({
                title: 'Confirm Provider Configuration Change',
                message: 'Changing credential source (ENV vs DB) or payment gateway mode takes effect immediately. Switching to DB requires valid encrypted DB credentials.',
                confirmText: 'Apply Provider Config'
            });
            if (!ok) return false;
        }

        if (payload.allow_self_serve_signup !== undefined || payload.require_email_verify !== undefined) {
            const ok = await openConfirmDialog({
                title: 'Confirm Customer Registration Policy Change',
                message: 'Updating public registration or email verification gates affects all upcoming tenant signups immediately.',
                confirmText: 'Update Policy'
            });
            if (!ok) return false;
        }

        return true;
    }

    async function performSave(scopeEl, buttonEl) {
        if (!state.isSuperAdmin) {
            AdminShell.showToast('Super Admin privileges required to save settings.', 'error');
            return;
        }
        if (state.isSaving) return;

        let payload;
        try {
            payload = collectEditablePayload(scopeEl);
        } catch (err) {
            AdminShell.showToast(err.message, 'error');
            return;
        }

        if (Object.keys(payload).length === 0) {
            AdminShell.showToast('No modified settings to save.', 'neutral');
            return;
        }

        const confirmed = await maybeConfirmSensitiveChanges(payload);
        if (!confirmed) return;

        state.isSaving = true;
        const origText = buttonEl ? buttonEl.textContent : '';
        if (buttonEl) {
            buttonEl.disabled = true;
            const txt = buttonEl.querySelector('.btn-text') || buttonEl;
            txt.textContent = 'Saving...';
        }

        try {
            const res = await apiFetch('/api/admin/settings/index.php', {
                method: 'POST',
                body: JSON.stringify({ settings: payload, group: state.currentSection })
            });

            if (res.ok && res.data?.success) {
                AdminShell.showToast(`Saved ${res.data.updated_count || Object.keys(payload).length} setting(s) cleanly.`);
                await loadAllSettingsState();
            } else {
                const msg = res.data?.error || `Save rejected (HTTP ${res.status})`;
                AdminShell.showToast(msg, 'error');
            }
        } catch (err) {
            AdminShell.showToast(err.message || 'Network error saving configuration.', 'error');
        } finally {
            state.isSaving = false;
            if (buttonEl) {
                buttonEl.disabled = false;
                const txt = buttonEl.querySelector('.btn-text') || buttonEl;
                txt.textContent = origText;
            }
        }
    }

    function initSaveAndResetHandlers() {
        document.getElementById('btnHeaderSaveAll')?.addEventListener('click', (e) => {
            performSave(document.getElementById('settingsWorkspace'), e.currentTarget);
        });

        document.querySelectorAll('.btn-save-section').forEach((btn) => {
            btn.addEventListener('click', () => {
                const sec = btn.dataset.section || state.currentSection;
                const pane = document.getElementById(`pane-${sec}`);
                if (pane) performSave(pane, btn);
            });
        });

        document.getElementById('btnResetUnsaved')?.addEventListener('click', async () => {
            const ok = await openConfirmDialog({
                title: 'Discard Unsaved Form Edits?',
                message: 'Reset form fields to the latest saved backend values? Saved database values are not modified.',
                confirmText: 'Reset Unsaved Changes'
            });
            if (!ok) return;
            populateFormValues();
            resetDirtyState();
            AdminShell.showToast('Unsaved changes discarded.', 'neutral');
        });

        document.getElementById('btnRefreshAllConfig')?.addEventListener('click', async () => {
            await loadAllSettingsState();
            AdminShell.showToast('Configuration & diagnostics refreshed.');
        });
    }

    /* ======================================================================
       OPERATIONAL ACTIONS (OLLAMA TEST, CACHE INVALIDATE, RETENTION DRY-RUN)
       ====================================================================== */
    function initActionButtons() {
        // Real Ollama & Diagnostics connectivity check
        document.getElementById('btnTestOllama')?.addEventListener('click', async (e) => {
            const btn = e.currentTarget;
            const outBox = document.getElementById('ollamaConnectionResult');
            btn.disabled = true;
            btn.textContent = 'Testing Ollama...';
            try {
                const [hRes, dRes] = await Promise.all([
                    apiFetch('/api/health.php'),
                    state.isSuperAdmin ? apiFetch('/api/admin/settings/index.php?action=diagnostics') : Promise.resolve(null)
                ]);

                const oHealth = hRes?.data?.checks?.ai_runtime;
                const aiDiag = dRes?.data?.diagnostics?.ai_runtime;
                if (dRes?.data?.diagnostics) {
                    state.diagnostics = dRes.data.diagnostics;
                    SettingsModules.renderAiProviders(state.diagnostics, hRes?.data, state.effectiveConfig);
                }

                if (outBox) {
                    outBox.hidden = false;
                    if (oHealth?.status === 'ok') {
                        const models = (aiDiag?.installed_chat_models || []).join(', ') || `${oHealth.models_available} model(s)`;
                        outBox.className = 'settings-banner settings-banner-info';
                        outBox.innerHTML = `<strong>Ollama Connected (${SettingsModules.escapeHtml(oHealth.latency_ms)}ms):</strong> <span>Installed chat models: ${SettingsModules.escapeHtml(models)} • Runnable fallback: ${SettingsModules.escapeHtml(aiDiag?.effective_runnable_model || 'verified')}</span>`;
                        AdminShell.showToast(`Ollama online (${oHealth.latency_ms}ms)`);
                    } else {
                        outBox.className = 'settings-banner settings-banner-warning';
                        outBox.textContent = `Ollama check reported status: ${oHealth?.status || 'unavailable'}.`;
                        AdminShell.showToast('Ollama runtime is currently degraded/unavailable.', 'error');
                    }
                }
            } catch (err) {
                AdminShell.showToast(err.message || 'Failed checking Ollama health.', 'error');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Test Ollama Connection';
            }
        });

        // Cache Invalidation via real API
        document.getElementById('btnClearCache')?.addEventListener('click', async () => {
            if (!state.isSuperAdmin) return;
            const ok = await openConfirmDialog({
                title: 'Invalidate Runtime Settings Cache?',
                message: 'Removes L2 shared cache files and resets APCu/Ollama model caches. Next request will reload fresh values from MySQL.',
                confirmText: 'Invalidate Cache'
            });
            if (!ok) return;

            try {
                const res = await apiFetch('/api/admin/settings/index.php', {
                    method: 'POST',
                    body: JSON.stringify({ action: 'invalidate_cache' })
                });
                if (res.ok && res.data?.success) {
                    AdminShell.showToast(res.data.message || 'Runtime cache invalidated.');
                    await loadAllSettingsState();
                } else {
                    AdminShell.showToast(res.data?.error || 'Failed to invalidate cache.', 'error');
                }
            } catch (err) {
                AdminShell.showToast(err.message || 'Cache invalidation failed.', 'error');
            }
        });

        // Retention Dry-Run via real API (never live deletion)
        document.getElementById('btnRetentionDryRun')?.addEventListener('click', async (e) => {
            if (!state.isSuperAdmin) return;
            const btn = e.currentTarget;
            btn.disabled = true;
            try {
                const res = await apiFetch('/api/admin/settings/index.php', {
                    method: 'POST',
                    body: JSON.stringify({ action: 'prune_retention_dry_run' })
                });
                if (res.ok && res.data?.success && res.data.report) {
                    SettingsModules.renderRetentionDryRun(res.data.report);
                    AdminShell.showToast('Retention dry-run inspection completed (0 rows deleted).');
                } else {
                    AdminShell.showToast(res.data?.error || 'Dry-run failed.', 'error');
                }
            } catch (err) {
                AdminShell.showToast(err.message || 'Retention dry-run request failed.', 'error');
            } finally {
                btn.disabled = false;
            }
        });

        document.getElementById('btnRefreshMonitoring')?.addEventListener('click', async () => {
            await loadAllSettingsState();
            AdminShell.showToast('Monitoring telemetry refreshed.');
        });
    }

    /* ======================================================================
       AUDIT LOG VIEWER (FILTER / SEARCH / PAGINATION)
       ====================================================================== */
    async function loadAuditLogs(page = 1, teamDataOverride = null) {
        if (!state.isSuperAdmin) {
            if (teamDataOverride !== null) {
                SettingsModules.renderSecurityTeamAndEvents(teamDataOverride, null, true);
            }
            SettingsModules.renderAuditViewer(null, true, () => {});
            return;
        }
        state.auditPage = Math.max(1, page);
        const search = encodeURIComponent((document.getElementById('auditSearchInput')?.value || '').trim());
        const action = encodeURIComponent((document.getElementById('auditActionFilter')?.value || '').trim());

        let auditRes = null;
        let forbidden = false;
        try {
            auditRes = await apiFetch(`/api/admin/audit/index.php?page=${state.auditPage}&limit=10&search=${search}&action=${action}`);
            if (auditRes.status === 403) forbidden = true;
        } catch (_) {
            forbidden = !state.isSuperAdmin;
        }

        if (teamDataOverride !== null) {
            SettingsModules.renderSecurityTeamAndEvents(teamDataOverride, auditRes?.data, forbidden);
        }
        SettingsModules.renderAuditViewer(auditRes?.data, forbidden, (nextPage) => loadAuditLogs(nextPage));
    }

    function initAuditViewerControls() {
        let timer = null;
        document.getElementById('auditSearchInput')?.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => loadAuditLogs(1), 300);
        });
        document.getElementById('auditActionFilter')?.addEventListener('change', () => loadAuditLogs(1));
    }

    /* ======================================================================
       PRESERVED ADMIN CHANGE PASSWORD FLOW
       ====================================================================== */
    function initPasswordControls() {
        document.querySelectorAll('.btn-toggle-password').forEach((btn) => {
            btn.addEventListener('click', () => {
                const input = document.getElementById(btn.dataset.target);
                if (!input) return;
                input.type = input.type === 'password' ? 'text' : 'password';
            });
        });

        const newPw = document.getElementById('adminNewPassword');
        const wrap = document.getElementById('adminPwStrengthWrap');
        const meter = document.getElementById('adminPwStrengthMeter');
        if (newPw && wrap && meter) {
            newPw.addEventListener('input', () => {
                const v = newPw.value;
                if (!v) { wrap.style.display = 'none'; return; }
                wrap.style.display = 'block';
                let s = 0;
                if (v.length >= 8) s++;
                if (/[A-Z]/.test(v) && /[a-z]/.test(v)) s++;
                if (/[0-9]/.test(v) || /[^A-Za-z0-9]/.test(v)) s++;
                meter.className = 'strength-meter ' + (s <= 1 ? 'strength-weak' : s === 2 ? 'strength-medium' : 'strength-strong');
            });
        }

        const form = document.getElementById('adminChangePasswordForm');
        const btn = document.getElementById('btnChangeAdminPassword');
        const msgEl = document.getElementById('adminPwStatusMsg');
        form?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const cur = (document.getElementById('adminCurrentPassword')?.value || '').trim();
            const npw = (document.getElementById('adminNewPassword')?.value || '').trim();
            const cpw = (document.getElementById('adminConfirmPassword')?.value || '').trim();
            if (!cur || npw.length < 8 || npw !== cpw || npw === cur) {
                AdminShell.showToast('Verify current password and matching 8+ character new password.', 'error');
                return;
            }
            if (btn) btn.disabled = true;
            try {
                const res = await apiFetch('/api/admin/auth/change-password.php', {
                    method: 'POST',
                    body: JSON.stringify({ current_password: cur, new_password: npw, confirm_password: cpw })
                });
                if (res.ok && res.data?.success) {
                    AdminShell.showToast(res.data.message || 'Password updated.');
                    if (msgEl) msgEl.textContent = 'Password updated.';
                    form.reset();
                    if (wrap) wrap.style.display = 'none';
                } else {
                    AdminShell.showToast(res.data?.error || 'Failed to update password.', 'error');
                }
            } catch (err) {
                AdminShell.showToast(err.message || 'Network error.', 'error');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }
})();
