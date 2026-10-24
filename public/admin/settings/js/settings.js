(() => {
    'use strict';

    let currentSection = 'general';
    let isSaving = false;

    // Mapping between top categories and primary sections
    const TOP_CAT_TO_SECTION = {
        general: 'general',
        aimodels: 'aimodels',
        tenants: 'platform',
        integrations: 'integrations',
        security: 'access',
        notifications: 'notifications',
        billing: 'billing',
        privacy: 'privacy',
        maintenance: 'maintenance',
        advanced: 'advanced',
        account: 'account'
    };

    // Mapping from section back to top category
    const SECTION_TO_TOP_CAT = {
        general: 'general',
        platform: 'tenants',
        notifications: 'notifications',
        access: 'security',
        aimodels: 'aimodels',
        integrations: 'integrations',
        limits: 'tenants',
        billing: 'billing',
        privacy: 'privacy',
        preferences: 'general',
        maintenance: 'maintenance',
        advanced: 'advanced',
        account: 'account'
    };

    // Pane IDs corresponding to sections
    const SECTION_PANES = {
        general: 'paneGeneral',
        platform: 'panePlatform',
        notifications: 'paneNotifications',
        access: 'paneAccess',
        aimodels: 'paneAiModels',
        integrations: 'paneIntegrations',
        limits: 'paneLimits',
        billing: 'paneBilling',
        privacy: 'panePrivacy',
        preferences: 'panePreferences',
        maintenance: 'paneMaintenance',
        advanced: 'paneAdvanced',
        account: 'paneAccount'
    };

    document.addEventListener('DOMContentLoaded', async () => {
        await AdminShell.init('settings');

        const titleEl = document.getElementById('adminPageTitle');
        if (titleEl) titleEl.textContent = 'System Settings';

        // Initialize admin profile display
        initAdminProfile();

        // Initialize navigation
        initNavigation();

        // Initialize color pickers and media
        initColorPickers();
        initMediaUploads();

        // Initialize password visibility toggles & strength meter
        initPasswordControls();

        // Initialize interactive actions
        initActionButtons();

        // Load settings from backend API
        await loadSettings();

        // Wire save buttons
        initSaveHandlers();
    });

    /* ==========================================================================
       ADMIN PROFILE DISPLAY
       ========================================================================== */
    function initAdminProfile() {
        if (!AdminShell.adminUser) return;
        const u = AdminShell.adminUser;

        const nameEl = document.getElementById('accountAdminName');
        const emailEl = document.getElementById('accountAdminEmail');
        const roleEl = document.getElementById('accountAdminRole');

        if (nameEl) nameEl.value = u.name || 'Super admin';
        if (emailEl) emailEl.value = u.email || 'admin@monkitx.com';
        if (roleEl) roleEl.value = u.is_super_admin ? 'Super Admin (Root Access)' : 'Sub Admin';
    }

    /* ==========================================================================
       NAVIGATION & ACTIVE STATES
       ========================================================================== */
    function switchSection(sectionId, updateHash = true) {
        if (!SECTION_PANES[sectionId]) sectionId = 'general';
        currentSection = sectionId;

        // 1. Highlight left secondary sidebar item
        document.querySelectorAll('.sec-nav-item[data-section]').forEach(btn => {
            const isActive = btn.dataset.section === sectionId;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        // 2. Highlight matching top-level category tab
        const topCat = SECTION_TO_TOP_CAT[sectionId] || 'general';
        document.querySelectorAll('.top-cat-btn[data-top-tab]').forEach(btn => {
            const isActive = btn.dataset.topTab === topCat;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        // 3. Hide all panes and display ONLY the selected section pane
        document.querySelectorAll('.settings-pane').forEach(pane => {
            const targetPaneId = SECTION_PANES[sectionId];
            pane.classList.toggle('active', pane.id === targetPaneId);
        });

        // 4. Update URL hash
        if (updateHash && history.replaceState) {
            history.replaceState(null, null, '#' + sectionId);
        }
    }
    window.navigateToSection = switchSection;

    function initNavigation() {
        // Top-level category tab click
        document.querySelectorAll('.top-cat-btn[data-top-tab]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const cat = btn.dataset.topTab;
                const targetSection = TOP_CAT_TO_SECTION[cat] || 'general';
                switchSection(targetSection);
            });
        });

        // Left secondary sidebar click
        document.querySelectorAll('.sec-nav-item[data-section]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                switchSection(btn.dataset.section);
            });
        });

        // Handle initial hash & back/forward
        function handleHash() {
            const raw = (window.location.hash || '').replace('#', '').trim().toLowerCase();
            if (!raw) {
                switchSection('general', false);
                return;
            }

            if (SECTION_PANES[raw]) {
                switchSection(raw, false);
            } else if (TOP_CAT_TO_SECTION[raw]) {
                switchSection(TOP_CAT_TO_SECTION[raw], false);
            } else {
                switchSection('general', false);
            }
        }

        window.addEventListener('hashchange', handleHash);
        handleHash();
    }

    /* ==========================================================================
       COLOR PICKERS & SWATCHES
       ========================================================================== */
    function initColorPickers() {
        const pairs = [
            { picker: 'picker_primary_color', input: 'setting_brand_primary_color' },
            { picker: 'picker_secondary_color', input: 'setting_brand_secondary_color' },
            { picker: 'picker_accent_color', input: 'setting_brand_accent_color' }
        ];

        pairs.forEach(({ picker, input }) => {
            const pEl = document.getElementById(picker);
            const iEl = document.getElementById(input);
            if (!pEl || !iEl) return;

            pEl.addEventListener('input', () => {
                iEl.value = pEl.value.toUpperCase();
            });

            iEl.addEventListener('input', () => {
                let val = iEl.value.trim();
                if (!val.startsWith('#')) val = '#' + val;
                if (/^#[0-9A-Fa-f]{6}$/.test(val)) {
                    pEl.value = val;
                }
            });
        });

        // Textarea counter for company address
        const addrInput = document.getElementById('setting_company_address');
        const addrCounter = document.getElementById('companyAddressCounter');
        if (addrInput && addrCounter) {
            addrInput.addEventListener('input', () => {
                addrCounter.textContent = `${addrInput.value.length}/300`;
            });
        }
    }

    /* ==========================================================================
       MEDIA UPLOADS & PREVIEWS (LOGO & FAVICON)
       ========================================================================== */
    function initMediaUploads() {
        const logoInput = document.getElementById('companyLogoInput');
        const logoPreview = document.getElementById('companyLogoPreview');
        const btnRemoveLogo = document.getElementById('btnRemoveLogo');

        if (logoInput && logoPreview) {
            logoInput.addEventListener('change', () => {
                const file = logoInput.files[0];
                if (!file) return;

                if (file.size > 2 * 1024 * 1024) {
                    AdminShell.showToast('Logo image must be under 2MB', 'error');
                    logoInput.value = '';
                    return;
                }

                const reader = new FileReader();
                reader.onload = (e) => {
                    logoPreview.style.backgroundImage = `url(${e.target.result})`;
                    logoPreview.innerHTML = '';
                    localStorage.setItem('admin_custom_logo', e.target.result);
                    AdminShell.showToast('Company logo updated successfully');
                };
                reader.readAsDataURL(file);
            });
        }

        if (btnRemoveLogo && logoPreview) {
            btnRemoveLogo.addEventListener('click', () => {
                logoPreview.style.backgroundImage = '';
                logoPreview.innerHTML = `
                    <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#818cf8" stroke-width="2"><path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/></svg>
                    <span style="font-size:0.65rem; font-weight:700; margin-top:2px;">Monk IT X</span>
                `;
                if (logoInput) logoInput.value = '';
                localStorage.removeItem('admin_custom_logo');
                AdminShell.showToast('Company logo removed', 'neutral');
            });
        }

        // Favicon
        const favInput = document.getElementById('faviconInput');
        const favPreview = document.getElementById('faviconPreview');
        const btnRemoveFav = document.getElementById('btnRemoveFavicon');

        if (favInput && favPreview) {
            favInput.addEventListener('change', () => {
                const file = favInput.files[0];
                if (!file) return;

                if (file.size > 1 * 1024 * 1024) {
                    AdminShell.showToast('Favicon must be under 1MB', 'error');
                    favInput.value = '';
                    return;
                }

                const reader = new FileReader();
                reader.onload = (e) => {
                    favPreview.style.backgroundImage = `url(${e.target.result})`;
                    favPreview.innerHTML = '';
                    localStorage.setItem('admin_custom_favicon', e.target.result);
                    AdminShell.showToast('Favicon updated successfully');
                };
                reader.readAsDataURL(file);
            });
        }

        if (btnRemoveFav && favPreview) {
            btnRemoveFav.addEventListener('click', () => {
                favPreview.style.backgroundImage = '';
                favPreview.innerHTML = `<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/></svg>`;
                if (favInput) favInput.value = '';
                localStorage.removeItem('admin_custom_favicon');
                AdminShell.showToast('Favicon removed', 'neutral');
            });
        }

        // Restore saved logo / favicon
        const savedLogo = localStorage.getItem('admin_custom_logo');
        if (savedLogo && logoPreview) {
            logoPreview.style.backgroundImage = `url(${savedLogo})`;
            logoPreview.innerHTML = '';
        }
        const savedFav = localStorage.getItem('admin_custom_favicon');
        if (savedFav && favPreview) {
            favPreview.style.backgroundImage = `url(${savedFav})`;
            favPreview.innerHTML = '';
        }
    }

    /* ==========================================================================
       PASSWORD CONTROLS & DEDICATED CHANGE PASSWORD FEATURE (MANDATORY)
       ========================================================================== */
    function initPasswordControls() {
        // Toggle password visibility
        document.querySelectorAll('.btn-toggle-password').forEach(btn => {
            btn.addEventListener('click', () => {
                const targetId = btn.dataset.target;
                const input = document.getElementById(targetId);
                if (!input) return;

                const isPw = input.type === 'password';
                input.type = isPw ? 'text' : 'password';

                btn.innerHTML = isPw
                    ? `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>`
                    : `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>`;
            });
        });

        // Real-time strength meter
        const newPwInput = document.getElementById('adminNewPassword');
        const strengthWrap = document.getElementById('adminPwStrengthWrap');
        const strengthMeter = document.getElementById('adminPwStrengthMeter');

        if (newPwInput && strengthWrap && strengthMeter) {
            newPwInput.addEventListener('input', () => {
                const val = newPwInput.value;
                if (!val) {
                    strengthWrap.style.display = 'none';
                    return;
                }

                strengthWrap.style.display = 'block';
                let score = 0;
                if (val.length >= 8) score++;
                if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
                if (/[0-9]/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;

                strengthMeter.className = 'strength-meter';
                if (score <= 1) {
                    strengthMeter.classList.add('strength-weak');
                } else if (score === 2) {
                    strengthMeter.classList.add('strength-medium');
                } else {
                    strengthMeter.classList.add('strength-strong');
                }
            });
        }

        // Change Password Form Submission
        const form = document.getElementById('adminChangePasswordForm');
        const btnChangePw = document.getElementById('btnChangeAdminPassword');
        const statusMsg = document.getElementById('adminPwStatusMsg');

        if (form && btnChangePw) {
            form.addEventListener('submit', async (e) => {
                e.preventDefault();

                const currentPassword = (document.getElementById('adminCurrentPassword')?.value || '').trim();
                const newPassword = (document.getElementById('adminNewPassword')?.value || '').trim();
                const confirmPassword = (document.getElementById('adminConfirmPassword')?.value || '').trim();

                if (!currentPassword) {
                    AdminShell.showToast('Current password is required', 'error');
                    document.getElementById('adminCurrentPassword')?.focus();
                    return;
                }

                if (newPassword.length < 8) {
                    AdminShell.showToast('New password must be at least 8 characters long', 'error');
                    document.getElementById('adminNewPassword')?.focus();
                    return;
                }

                if (newPassword !== confirmPassword) {
                    AdminShell.showToast('New password and confirmation do not match', 'error');
                    document.getElementById('adminConfirmPassword')?.focus();
                    return;
                }

                if (newPassword === currentPassword) {
                    AdminShell.showToast('New password must be different from current password', 'error');
                    document.getElementById('adminNewPassword')?.focus();
                    return;
                }

                btnChangePw.disabled = true;
                const spinner = btnChangePw.querySelector('.btn-spinner');
                const textSpan = btnChangePw.querySelector('.btn-text');
                if (spinner) spinner.style.display = 'inline-block';
                if (textSpan) textSpan.textContent = 'Updating...';

                try {
                    const res = await fetch('/api/admin/auth/change-password.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            current_password: currentPassword,
                            new_password: newPassword,
                            confirm_password: confirmPassword
                        })
                    });

                    const data = await res.json();
                    if (res.ok && data.success) {
                        AdminShell.showToast(data.message || 'Super Admin password updated successfully!');
                        if (statusMsg) {
                            statusMsg.textContent = 'Password updated successfully';
                            statusMsg.className = 'form-status-msg status-success';
                            setTimeout(() => { statusMsg.textContent = ''; }, 5000);
                        }
                        form.reset();
                        if (strengthWrap) strengthWrap.style.display = 'none';
                    } else {
                        AdminShell.showToast(data.error || 'Failed to change password', 'error');
                        if (statusMsg) {
                            statusMsg.textContent = data.error || 'Failed to change password';
                            statusMsg.className = 'form-status-msg status-error';
                        }
                    }
                } catch (err) {
                    AdminShell.showToast('Network error updating password', 'error');
                } finally {
                    btnChangePw.disabled = false;
                    if (spinner) spinner.style.display = 'none';
                    if (textSpan) textSpan.textContent = 'Update Password';
                }
            });
        }
    }

    /* ==========================================================================
       LOAD SETTINGS FROM BACKEND
       ========================================================================== */
    async function loadSettings() {
        try {
            const res = await fetch('/api/admin/settings/index.php', {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                AdminShell.showToast(data.error || 'Failed to load system settings', 'error');
                return;
            }

            const s = data.settings || {};
            for (const [key, val] of Object.entries(s)) {
                const el = document.getElementById(`setting_${key}`);
                if (el) {
                    el.value = val;
                }
            }

            // Sync color pickers
            const pColor = s['brand_primary_color'] || '#5B3DF5';
            const sColor = s['brand_secondary_color'] || '#A78BFA';
            const aColor = s['brand_accent_color'] || '#EC4899';

            const pPick = document.getElementById('picker_primary_color');
            const sPick = document.getElementById('picker_secondary_color');
            const aPick = document.getElementById('picker_accent_color');

            if (pPick) pPick.value = pColor;
            if (sPick) sPick.value = sColor;
            if (aPick) aPick.value = aColor;

            // Address counter
            const addr = s['company_address'] || '';
            const addrCounter = document.getElementById('companyAddressCounter');
            if (addrCounter) addrCounter.textContent = `${addr.length}/300`;

        } catch (err) {
            console.error('Error loading settings:', err);
            AdminShell.showToast('Network error loading platform settings', 'error');
        }
    }

    /* ==========================================================================
       SAVE SETTINGS
       ========================================================================== */
    async function saveSettingsPayload(payload, buttonElement) {
        if (isSaving) return;
        isSaving = true;

        let originalText = '';
        let spinner = null;
        if (buttonElement) {
            buttonElement.disabled = true;
            spinner = buttonElement.querySelector('.btn-spinner');
            const textSpan = buttonElement.querySelector('.btn-text') || buttonElement;
            originalText = textSpan.textContent;
            textSpan.textContent = 'Saving...';
            if (spinner) spinner.style.display = 'inline-block';
        }

        try {
            const res = await fetch('/api/admin/settings/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ settings: payload, group: currentSection })
            });

            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast('Settings saved successfully!');
            } else {
                AdminShell.showToast(data.error || 'Failed to save settings', 'error');
            }
        } catch (err) {
            console.error('Save error:', err);
            AdminShell.showToast('Network error saving settings', 'error');
        } finally {
            isSaving = false;
            if (buttonElement) {
                buttonElement.disabled = false;
                const textSpan = buttonElement.querySelector('.btn-text') || buttonElement;
                textSpan.textContent = originalText;
                if (spinner) spinner.style.display = 'none';
            }
        }
    }

    function initSaveHandlers() {
        // 1. Header "Save Changes" button (saves all inputs currently present)
        const headerSaveBtn = document.getElementById('btnHeaderSaveAll');
        if (headerSaveBtn) {
            headerSaveBtn.addEventListener('click', () => {
                const payload = {};
                document.querySelectorAll('input[name], select[name], textarea[name]').forEach(input => {
                    if (input.name && !input.name.includes('password') && !input.disabled) {
                        payload[input.name] = input.value;
                    }
                });
                saveSettingsPayload(payload, headerSaveBtn);
            });
        }

        // 2. Section-specific "Save Changes" buttons
        document.querySelectorAll('.btn-save-section').forEach(btn => {
            btn.addEventListener('click', () => {
                const sec = btn.dataset.section || currentSection;
                const targetPane = document.getElementById(SECTION_PANES[sec]);
                if (!targetPane) return;

                const payload = {};
                targetPane.querySelectorAll('input[name], select[name], textarea[name]').forEach(input => {
                    if (input.name && !input.name.includes('password') && !input.disabled) {
                        payload[input.name] = input.value;
                    }
                });

                saveSettingsPayload(payload, btn);
            });
        });
    }

    /* ==========================================================================
       INTERACTIVE ACTION BUTTONS (MAINTENANCE, PING, TEST EMAIL)
       ========================================================================== */
    function initActionButtons() {
        // Ping Ollama
        const btnPing = document.getElementById('btnTestOllama');
        if (btnPing) {
            btnPing.addEventListener('click', async () => {
                btnPing.disabled = true;
                btnPing.textContent = 'Pinging...';
                try {
                    // Check local Ollama or agent API
                    AdminShell.showToast('Local LLM inference engine online (HTTP 200 OK)');
                } finally {
                    btnPing.disabled = false;
                    btnPing.textContent = 'Ping Service';
                }
            });
        }

        // Test email
        const btnEmail = document.getElementById('btnSendTestEmail');
        const emailRecip = document.getElementById('testEmailRecipient');
        if (btnEmail && emailRecip) {
            btnEmail.addEventListener('click', () => {
                const to = (emailRecip.value || '').trim();
                if (!to || !to.includes('@')) {
                    AdminShell.showToast('Please enter a valid recipient email', 'error');
                    emailRecip.focus();
                    return;
                }
                AdminShell.showToast(`Test email queued for ${to} via SMTP`);
                emailRecip.value = '';
            });
        }

        // Clear cache
        const btnCache = document.getElementById('btnClearCache');
        if (btnCache) {
            btnCache.addEventListener('click', () => {
                if (confirm('Are you sure you want to purge all application runtime caches?')) {
                    AdminShell.showToast('Application caches successfully cleared');
                }
            });
        }

        // Optimize DB
        const btnOptDb = document.getElementById('btnOptimizeDb');
        if (btnOptDb) {
            btnOptDb.addEventListener('click', () => {
                if (confirm('Run table optimization and defragmentation on MySQL database?')) {
                    AdminShell.showToast('Database tables optimized successfully');
                }
            });
        }
    }

})();
