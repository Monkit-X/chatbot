(() => {
    'use strict';

    // State
    let currentUser = null;
    let currentOrg = null;
    let currentUserRole = '';
    let userPermissions = [];
    let isSubmitting = false;
    let currentTopTab = 'profile';
    let currentSubTab = 'profile';

    // Elements
    const toastContainer = document.getElementById('toastContainer');
    const migrationNoticeBanner = document.getElementById('migrationNoticeBanner');
    const migrationNoticeText = document.getElementById('migrationNoticeText');

    // Forms
    const formProfile = document.getElementById('formProfile');
    const formSecurity = document.getElementById('formSecurity');
    const formPreferences = document.getElementById('formPreferences');
    const formLangRegion = document.getElementById('formLangRegion');
    const formOrganization = document.getElementById('formOrganization');
    const formNotifications = document.getElementById('formNotifications');
    const formAiPrefs = document.getElementById('formAiPrefs');

    // Buttons
    const btnSaveProfile = document.getElementById('btnSaveProfile');
    const btnChangePassword = document.getElementById('btnChangePassword');
    const btnSavePreferences = document.getElementById('btnSavePreferences');
    const btnSavePreferencesTop = document.getElementById('btnSavePreferencesTop');
    const btnSaveLangRegion = document.getElementById('btnSaveLangRegion');
    const btnSaveOrg = document.getElementById('btnSaveOrg');
    const btnSaveNotifications = document.getElementById('btnSaveNotifications');
    const btnSaveAiPrefs = document.getElementById('btnSaveAiPrefs');

    // Inputs - Profile
    const profileNameInput = document.getElementById('profileName');
    const profileEmailInput = document.getElementById('profileEmail');
    const profilePhoneCountry = document.getElementById('profilePhoneCountry');
    const profilePhoneInput = document.getElementById('profilePhone');
    const profileJobTitleInput = document.getElementById('profileJobTitle');
    const profileAboutInput = document.getElementById('profileAbout');
    const aboutCharCounter = document.getElementById('aboutCharCounter');
    const profileRoleBadge = document.getElementById('profileRoleBadge');
    const profileInitialsAvatar = document.getElementById('profileInitialsAvatar');
    const profilePhotoInput = document.getElementById('profilePhotoInput');
    const btnRemovePhoto = document.getElementById('btnRemovePhoto');

    // Inputs - Security
    const currentPasswordInput = document.getElementById('currentPassword');
    const newPasswordInput = document.getElementById('newPassword');
    const confirmPasswordInput = document.getElementById('confirmPassword');
    const passwordStrengthWrap = document.getElementById('passwordStrengthWrap');
    const passwordStrengthIndicator = document.getElementById('passwordStrengthIndicator');

    // Inputs - Preferences
    const prefDefaultDashboard = document.getElementById('prefDefaultDashboard');
    const prefDefaultBot = document.getElementById('prefDefaultBot');
    const prefLanguage = document.getElementById('prefLanguage');
    const prefDateFormat = document.getElementById('prefDateFormat');
    const prefTimezone = document.getElementById('prefTimezone');

    // Inputs - Language & Region
    const langSelect = document.getElementById('langSelect');
    const regionDateFormat = document.getElementById('regionDateFormat');
    const regionTimezone = document.getElementById('regionTimezone');

    // Inputs - Organization
    const orgNameInput = document.getElementById('orgName');
    const orgSlugInput = document.getElementById('orgSlug');
    const orgSupportEmailInput = document.getElementById('orgSupportEmail');
    const orgWebsiteInput = document.getElementById('orgWebsite');
    const orgTimezoneSelect = document.getElementById('orgTimezone');
    const orgDateFormatSelect = document.getElementById('orgDateFormat');
    const orgReadOnlyNotice = document.getElementById('orgReadOnlyNotice');
    const orgActionsWrap = document.getElementById('orgActionsWrap');
    const orgStatusBadge = document.getElementById('orgStatusBadge');

    // Inputs - Notifications
    const notifLeadAlerts = document.getElementById('notifLeadAlerts');
    const notifConvAlerts = document.getElementById('notifConvAlerts');
    const notifQuotaAlerts = document.getElementById('notifQuotaAlerts');
    const notifSoundToggle = document.getElementById('notifSoundToggle');
    const notifSoundTone = document.getElementById('notifSoundTone');
    const btnTestSound = document.getElementById('btnTestSound');
    const notifReadOnlyNotice = document.getElementById('notifReadOnlyNotice');
    const notifActionsWrap = document.getElementById('notifActionsWrap');

    // Inputs - AI Preferences
    const aiPrefDefaultBot = document.getElementById('aiPrefDefaultBot');
    const toggleStreaming = document.getElementById('toggleStreaming');
    const toggleLeadQualify = document.getElementById('toggleLeadQualify');

    // API Access & Copy
    const publicWidgetKeyInput = document.getElementById('publicWidgetKeyInput');
    const btnCopyWidgetKey = document.getElementById('btnCopyWidgetKey');

    // Data & Privacy
    const btnExportData = document.getElementById('btnExportData');
    const btnTriggerDeleteAccount = document.getElementById('btnTriggerDeleteAccount');
    const btnToggleGoogle = document.getElementById('btnToggleGoogle');

    // Summary Elements
    const topWebhooksCount = document.getElementById('topWebhooksCount');
    const billingCardPlanName = document.getElementById('billingCardPlanName');
    const billingCardPlanStatus = document.getElementById('billingCardPlanStatus');
    const modulePlanName = document.getElementById('modulePlanName');
    const modulePlanStatus = document.getElementById('modulePlanStatus');
    const moduleTeamCount = document.getElementById('moduleTeamCount');
    const moduleWebhooksCount = document.getElementById('moduleWebhooksCount');

    /* ==========================================================================
       TOAST NOTIFICATIONS
       ========================================================================== */
    function showToast(message, type = 'success') {
        if (!toastContainer) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.setAttribute('role', 'status');

        let iconSvg = '';
        if (type === 'success') {
            iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>';
        } else if (type === 'error') {
            iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>';
        } else if (type === 'warning') {
            iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>';
        } else {
            iconSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>';
        }

        toast.innerHTML = `${iconSvg}<span>${escapeHtml(message)}</span>`;
        toastContainer.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(8px)';
            toast.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
            setTimeout(() => toast.remove(), 250);
        }, 4000);
    }
    window.showToast = showToast;

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    /* ==========================================================================
       BUTTON SPINNERS & FORM HELPERS
       ========================================================================== */
    function setButtonLoading(button, isLoading, loadingText = 'Saving...') {
        if (!button) return;
        const textSpan = button.querySelector('.btn-text');
        const spinner = button.querySelector('.btn-spinner');

        button.disabled = isLoading;
        if (isLoading) {
            if (textSpan) textSpan.dataset.originalText = textSpan.textContent;
            if (textSpan) textSpan.textContent = loadingText;
            if (spinner) spinner.style.display = 'inline-block';
        } else {
            if (textSpan && textSpan.dataset.originalText) {
                textSpan.textContent = textSpan.dataset.originalText;
            }
            if (spinner) spinner.style.display = 'none';
        }
    }

    function showInlineStatus(elementId, message, isSuccess) {
        const el = document.getElementById(elementId);
        if (!el) return;
        el.textContent = message;
        el.className = `form-status-msg ${isSuccess ? 'status-success' : 'status-error'}`;
        setTimeout(() => {
            el.textContent = '';
        }, 5000);
    }

    /* ==========================================================================
       NAVIGATION: TOP TABS & SUBSECTIONS
       Critical Requirement: Only the currently selected settings section is displayed.
       ========================================================================== */
    const TOP_TABS = {
        profile: 'paneTopProfile',
        organization: 'paneTopOrganization',
        aiprefs: 'paneTopAiPrefs',
        integrations: 'paneTopIntegrations',
        notifications: 'paneTopNotifications',
        security: 'paneTopSecurity',
        billing: 'paneTopBilling'
    };

    const SUB_PANES = {
        profile: 'subpaneProfile',
        password: 'subpanePassword',
        preferences: 'subpanePreferences',
        language: 'subpaneLanguage',
        connected: 'subpaneConnected',
        'api-access': 'subpaneApiAccess',
        privacy: 'subpanePrivacy',
        'delete-account': 'subpaneDeleteAccount'
    };

    function switchTopTab(tabId, updateUrl = true) {
        if (!TOP_TABS[tabId]) tabId = 'profile';
        currentTopTab = tabId;

        // 1. Update top nav buttons
        document.querySelectorAll('.top-nav-btn[data-top-tab]').forEach(btn => {
            const isActive = btn.dataset.topTab === tabId;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        // 2. Hide all top panes and show only the target top pane
        document.querySelectorAll('.top-pane').forEach(pane => {
            const targetPaneId = TOP_TABS[tabId];
            pane.classList.toggle('active', pane.id === targetPaneId);
        });

        // 3. If switching to profile, enforce that ONLY the active subsection is displayed
        if (tabId === 'profile') {
            switchSubTab(currentSubTab || 'profile', false);
        }

        // 4. Update URL hash
        if (updateUrl && history.replaceState) {
            const hash = tabId === 'profile' ? currentSubTab : tabId;
            history.replaceState(null, null, '#' + hash);
        }
    }

    function switchSubTab(subId, updateUrl = true) {
        if (!SUB_PANES[subId]) subId = 'profile';
        currentSubTab = subId;

        // Ensure top tab is profile
        if (currentTopTab !== 'profile') {
            switchTopTab('profile', false);
        }

        // 1. Update subnav buttons
        document.querySelectorAll('.subnav-btn[data-sub]').forEach(btn => {
            const isActive = btn.dataset.sub === subId;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        // 2. CRITICAL: Hide all sub-panes and display ONLY the selected sub-pane
        document.querySelectorAll('.sub-pane').forEach(pane => {
            const targetSubPaneId = SUB_PANES[subId];
            pane.classList.toggle('active', pane.id === targetSubPaneId);
        });

        // 3. Update URL hash
        if (updateUrl && history.replaceState) {
            history.replaceState(null, null, '#' + subId);
        }
    }
    window.navigateToSubTab = switchSubTab;

    function initNavigation() {
        // Top-level tab click events
        document.querySelectorAll('.top-nav-btn[data-top-tab]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                switchTopTab(btn.dataset.topTab);
            });
        });

        // Subsection tab click events
        document.querySelectorAll('.subnav-btn[data-sub]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                switchSubTab(btn.dataset.sub);
            });
        });

        // Handle initial URL hash or back/forward
        function handleHash() {
            const rawHash = (window.location.hash || '').replace('#', '').trim();
            if (!rawHash) {
                // Default: Profile & Account -> Profile Information ONLY
                switchTopTab('profile', false);
                switchSubTab('profile', false);
                return;
            }

            if (SUB_PANES[rawHash]) {
                switchSubTab(rawHash, false);
            } else if (TOP_TABS[rawHash]) {
                switchTopTab(rawHash, false);
            } else {
                switchTopTab('profile', false);
                switchSubTab('profile', false);
            }
        }

        window.addEventListener('hashchange', handleHash);
        handleHash();
    }

    /* ==========================================================================
       PASSWORD VISIBILITY & STRENGTH
       ========================================================================== */
    function initPasswordControls() {
        document.querySelectorAll('.btn-toggle-password').forEach(btn => {
            btn.addEventListener('click', () => {
                const targetId = btn.dataset.target;
                const input = document.getElementById(targetId);
                if (!input) return;

                const isPassword = input.type === 'password';
                input.type = isPassword ? 'text' : 'password';

                btn.innerHTML = isPassword
                    ? `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>`
                    : `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>`;
            });
        });

        if (newPasswordInput && passwordStrengthWrap && passwordStrengthIndicator) {
            newPasswordInput.addEventListener('input', () => {
                const val = newPasswordInput.value;
                if (!val) {
                    passwordStrengthWrap.style.display = 'none';
                    return;
                }

                passwordStrengthWrap.style.display = 'block';
                let score = 0;
                if (val.length >= 8) score++;
                if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
                if (/[0-9]/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;

                passwordStrengthIndicator.className = 'strength-meter';
                if (score <= 1) {
                    passwordStrengthIndicator.classList.add('strength-weak');
                } else if (score === 2) {
                    passwordStrengthIndicator.classList.add('strength-medium');
                } else {
                    passwordStrengthIndicator.classList.add('strength-strong');
                }
            });
        }
    }

    /* ==========================================================================
       SESSION & PERMISSIONS BOOTSTRAP
       ========================================================================== */
    async function loadSession() {
        try {
            const res = await fetch('/api/auth/session.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });

            if (!res.ok) {
                window.location.replace('/login/');
                return false;
            }

            const data = await res.json();
            if (!data.success || !data.authenticated) {
                window.location.replace('/login/');
                return false;
            }

            currentUser = data.user;
            currentOrg = data.organization;
            currentUserRole = data.role ? (typeof data.role === 'object' ? data.role.name : data.role) : '';
            userPermissions = Array.isArray(data.permissions) ? data.permissions : [];

            // Apply RBAC permissions to Organization and Notification sections
            const canManage = userPermissions.includes('settings.manage');

            if (!canManage) {
                if (orgReadOnlyNotice) orgReadOnlyNotice.style.display = 'flex';
                if (notifReadOnlyNotice) notifReadOnlyNotice.style.display = 'flex';
                if (orgActionsWrap) orgActionsWrap.style.display = 'none';
                if (notifActionsWrap) notifActionsWrap.style.display = 'none';

                [orgNameInput, orgSupportEmailInput, orgWebsiteInput, orgTimezoneSelect, orgDateFormatSelect].forEach(input => {
                    if (input) {
                        input.disabled = true;
                        input.classList.add('input-readonly');
                    }
                });

                [notifLeadAlerts, notifConvAlerts, notifQuotaAlerts].forEach(toggle => {
                    if (toggle) toggle.disabled = true;
                });
            }

            return true;
        } catch (e) {
            console.error('Session loading failed:', e);
            window.location.replace('/login/');
            return false;
        }
    }

    /* ==========================================================================
       API LOADER: PROFILE
       ========================================================================== */
    function updateAvatarInitials(name) {
        if (!profileInitialsAvatar) return;
        const initials = (name || 'User')
            .trim()
            .split(/\s+/)
            .map(n => n[0])
            .join('')
            .toUpperCase()
            .slice(0, 2);

        const span = profileInitialsAvatar.querySelector('span:first-child');
        if (span) span.textContent = initials || 'U';
    }

    async function loadProfile() {
        try {
            const res = await fetch('/api/settings/profile.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to load profile.');
            }

            const p = data.profile;
            if (profileNameInput) profileNameInput.value = p.name || '';
            if (profileEmailInput) profileEmailInput.value = p.email || '';
            if (profileRoleBadge) profileRoleBadge.textContent = p.role_name || currentUserRole || 'Owner';

            updateAvatarInitials(p.name);

            // Restore extra profile fields from localStorage if saved
            const savedExtra = localStorage.getItem('user_profile_meta_' + (p.id || 'default'));
            if (savedExtra) {
                try {
                    const parsed = JSON.parse(savedExtra);
                    if (profilePhoneInput && parsed.phone) profilePhoneInput.value = parsed.phone;
                    if (profilePhoneCountry && parsed.phoneCountry) profilePhoneCountry.value = parsed.phoneCountry;
                    if (profileJobTitleInput && parsed.jobTitle) profileJobTitleInput.value = parsed.jobTitle;
                    if (profileAboutInput && parsed.about) {
                        profileAboutInput.value = parsed.about;
                        if (aboutCharCounter) aboutCharCounter.textContent = `${parsed.about.length}/500`;
                    }
                } catch (e) {
                    console.warn('Failed parsing saved profile meta:', e);
                }
            }

            // Restore photo if previously uploaded
            const savedAvatar = localStorage.getItem('user_avatar_img_' + (p.id || 'default'));
            if (savedAvatar && profileInitialsAvatar) {
                profileInitialsAvatar.style.backgroundImage = `url(${savedAvatar})`;
                const span = profileInitialsAvatar.querySelector('span:first-child');
                if (span) span.style.display = 'none';
            }

        } catch (e) {
            showToast('Unable to load profile information: ' + e.message, 'error');
        }
    }

    /* ==========================================================================
       API LOADER: ORGANIZATION SETTINGS
       ========================================================================== */
    async function loadOrganizationSettings() {
        if (!userPermissions.includes('settings.view')) {
            return;
        }

        try {
            const res = await fetch('/api/settings/organization.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to load organization settings.');
            }

            const s = data.settings;
            if (orgNameInput) orgNameInput.value = s.name || '';
            if (orgSlugInput) orgSlugInput.value = s.slug || '';
            if (orgSupportEmailInput) orgSupportEmailInput.value = s.support_email || '';
            if (orgWebsiteInput) orgWebsiteInput.value = s.website || '';
            if (orgTimezoneSelect && s.timezone) orgTimezoneSelect.value = s.timezone;
            if (orgDateFormatSelect && s.date_format) orgDateFormatSelect.value = s.date_format;

            // Sync with preferences subpane
            if (prefTimezone && s.timezone) prefTimezone.value = s.timezone;
            if (prefDateFormat && s.date_format) prefDateFormat.value = s.date_format;
            if (regionTimezone && s.timezone) regionTimezone.value = s.timezone;
            if (regionDateFormat && s.date_format) regionDateFormat.value = s.date_format;

            // Notification preferences
            if (s.notification_preferences) {
                const np = s.notification_preferences;
                if (notifLeadAlerts) notifLeadAlerts.checked = np.lead_alerts !== false;
                if (notifConvAlerts) notifConvAlerts.checked = np.conversation_alerts !== false;
                if (notifQuotaAlerts) notifQuotaAlerts.checked = np.quota_alerts !== false;
                if (notifSoundToggle) notifSoundToggle.checked = np.sound_enabled !== false;
                if (notifSoundTone && np.sound_tone) notifSoundTone.value = np.sound_tone;

                // Sync with localStorage
                localStorage.setItem('monk_notif_sound_enabled', String(np.sound_enabled !== false));
                if (np.sound_tone) localStorage.setItem('monk_notif_sound_tone', String(np.sound_tone));
            }

        } catch (e) {
            showToast('Unable to load workspace settings: ' + e.message, 'error');
        }
    }

    /* ==========================================================================
       API LOADER: ACTIVE AI AGENTS
       ========================================================================== */
    async function loadAiAgents() {
        try {
            const res = await fetch('/api/agents/index.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            const data = await res.json();
            if (!res.ok || !data.success) return;

            const agents = Array.isArray(data.agents) ? data.agents : (Array.isArray(data.data) ? data.data : []);
            const selects = [prefDefaultBot, aiPrefDefaultBot].filter(Boolean);

            selects.forEach(select => {
                select.innerHTML = '';
                if (agents.length === 0) {
                    const opt = document.createElement('option');
                    opt.value = '';
                    opt.textContent = 'No active bots found';
                    select.appendChild(opt);
                } else {
                    agents.forEach((bot, index) => {
                        const opt = document.createElement('option');
                        opt.value = bot.id || bot.uuid || bot.name;
                        opt.textContent = bot.name + (bot.is_active ? ' (Active)' : '');
                        if (index === 0) opt.selected = true;
                        select.appendChild(opt);
                    });
                }
            });

            // Restore saved default bot
            const savedBot = localStorage.getItem('pref_default_bot');
            if (savedBot) {
                selects.forEach(s => {
                    if (s.querySelector(`option[value="${savedBot}"]`)) {
                        s.value = savedBot;
                    }
                });
            }

        } catch (e) {
            console.warn('Could not load AI agents:', e);
        }
    }

    /* ==========================================================================
       API LOADER: SHORTCUTS SUMMARY
       ========================================================================== */
    async function loadShortcutsSummary() {
        try {
            const res = await fetch('/api/settings/shortcuts-summary.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            const data = await res.json();
            if (!res.ok || !data.success) return;

            const sum = data.summary;

            // 1. Subscription Plan
            if (sum.subscription) {
                const planName = sum.subscription.plan_name || 'Free Plan';
                const planStatus = (sum.subscription.status || 'Active').toUpperCase();

                if (billingCardPlanName) billingCardPlanName.textContent = planName;
                if (billingCardPlanStatus) {
                    billingCardPlanStatus.textContent = planStatus;
                    billingCardPlanStatus.className = sum.subscription.status === 'past_due' ? 'badge-status badge-warning' : 'badge-status badge-success';
                }

                if (modulePlanName) modulePlanName.textContent = planName;
                if (modulePlanStatus) {
                    modulePlanStatus.textContent = planStatus;
                    modulePlanStatus.className = sum.subscription.status === 'past_due' ? 'badge-status badge-warning' : 'badge-status badge-success';
                }
            }

            // 2. Team Count
            if (sum.team && moduleTeamCount) {
                const count = sum.team.total_members || 0;
                moduleTeamCount.textContent = count === 1 ? '1 Member' : `${count} Members`;
            }

            // 3. Webhooks Count
            if (sum.integrations) {
                const count = sum.integrations.active_webhooks || 0;
                if (topWebhooksCount) topWebhooksCount.textContent = count.toString();
                if (moduleWebhooksCount) {
                    moduleWebhooksCount.textContent = count === 1 ? '1 Active Webhook' : `${count} Active Webhooks`;
                }
            }

        } catch (e) {
            console.warn('Could not load shortcuts summary:', e);
        }
    }

    /* ==========================================================================
       FORM SUBMISSION: PROFILE
       ========================================================================== */
    function initProfileForm() {
        if (!formProfile) return;

        // Character counter for About You
        if (profileAboutInput && aboutCharCounter) {
            profileAboutInput.addEventListener('input', () => {
                const len = profileAboutInput.value.length;
                aboutCharCounter.textContent = `${len}/500`;
            });
        }

        // Profile photo upload preview
        if (profilePhotoInput && profileInitialsAvatar) {
            profilePhotoInput.addEventListener('change', () => {
                const file = profilePhotoInput.files[0];
                if (!file) return;

                if (file.size > 2 * 1024 * 1024) {
                    showToast('Photo exceeds 2MB limit.', 'error');
                    profilePhotoInput.value = '';
                    return;
                }

                const reader = new FileReader();
                reader.onload = (e) => {
                    const dataUrl = e.target.result;
                    profileInitialsAvatar.style.backgroundImage = `url(${dataUrl})`;
                    const span = profileInitialsAvatar.querySelector('span:first-child');
                    if (span) span.style.display = 'none';

                    const uid = currentUser ? currentUser.id : 'default';
                    localStorage.setItem('user_avatar_img_' + uid, dataUrl);
                    showToast('Profile photo updated!', 'success');
                };
                reader.readAsDataURL(file);
            });
        }

        // Remove photo
        if (btnRemovePhoto && profileInitialsAvatar) {
            btnRemovePhoto.addEventListener('click', () => {
                profileInitialsAvatar.style.backgroundImage = '';
                const span = profileInitialsAvatar.querySelector('span:first-child');
                if (span) span.style.display = 'block';

                const uid = currentUser ? currentUser.id : 'default';
                localStorage.removeItem('user_avatar_img_' + uid);
                if (profilePhotoInput) profilePhotoInput.value = '';
                showToast('Profile photo removed.', 'info');
            });
        }

        formProfile.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (isSubmitting) return;

            const name = (profileNameInput.value || '').trim();
            if (name.length < 2 || name.length > 100) {
                showToast('Full name must be between 2 and 100 characters.', 'error');
                showInlineStatus('profileStatusMsg', 'Name must be 2–100 characters', false);
                return;
            }

            isSubmitting = true;
            setButtonLoading(btnSaveProfile, true, 'Saving Profile...');

            try {
                const res = await fetch('/api/settings/profile/update.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({ name })
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to update profile.');
                }

                // Persist client-side metadata
                const uid = currentUser ? currentUser.id : 'default';
                const meta = {
                    phoneCountry: profilePhoneCountry ? profilePhoneCountry.value : '+91',
                    phone: profilePhoneInput ? profilePhoneInput.value.trim() : '',
                    jobTitle: profileJobTitleInput ? profileJobTitleInput.value.trim() : '',
                    about: profileAboutInput ? profileAboutInput.value.trim() : ''
                };
                localStorage.setItem('user_profile_meta_' + uid, JSON.stringify(meta));

                showToast(data.message || 'Profile updated successfully!', 'success');
                showInlineStatus('profileStatusMsg', 'Saved successfully', true);

                updateAvatarInitials(name);

                // Update UI and topbar
                const userNameEl = document.getElementById('userName');
                if (userNameEl) userNameEl.textContent = name;

            } catch (err) {
                showToast(err.message, 'error');
                showInlineStatus('profileStatusMsg', err.message, false);
            } finally {
                isSubmitting = false;
                setButtonLoading(btnSaveProfile, false);
            }
        });
    }

    /* ==========================================================================
       FORM SUBMISSION: CHANGE PASSWORD
       ========================================================================== */
    function initSecurityForm() {
        if (!formSecurity) return;

        formSecurity.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (isSubmitting) return;

            const currentPassword = currentPasswordInput.value || '';
            const newPassword = newPasswordInput.value || '';
            const confirmPassword = confirmPasswordInput.value || '';

            if (!currentPassword) {
                showToast('Current password is required.', 'error');
                currentPasswordInput.focus();
                return;
            }

            if (newPassword.length < 8) {
                showToast('New password must be at least 8 characters long.', 'error');
                newPasswordInput.focus();
                return;
            }

            if (newPassword !== confirmPassword) {
                showToast('New password and confirmation do not match.', 'error');
                confirmPasswordInput.focus();
                return;
            }

            if (newPassword === currentPassword) {
                showToast('New password must be different from current password.', 'error');
                newPasswordInput.focus();
                return;
            }

            isSubmitting = true;
            setButtonLoading(btnChangePassword, true, 'Updating Password...');

            try {
                const res = await fetch('/api/settings/security/change-password.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        current_password: currentPassword,
                        new_password: newPassword,
                        confirm_password: confirmPassword
                    })
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Password update failed.');
                }

                showToast(data.message || 'Password changed successfully!', 'success');
                showInlineStatus('securityStatusMsg', 'Password updated successfully', true);

                formSecurity.reset();
                if (passwordStrengthWrap) passwordStrengthWrap.style.display = 'none';

            } catch (err) {
                showToast(err.message, 'error');
                showInlineStatus('securityStatusMsg', err.message, false);
                currentPasswordInput.value = '';
                newPasswordInput.value = '';
                confirmPasswordInput.value = '';
                if (passwordStrengthWrap) passwordStrengthWrap.style.display = 'none';
            } finally {
                isSubmitting = false;
                setButtonLoading(btnChangePassword, false);
            }
        });
    }

    /* ==========================================================================
       FORM SUBMISSION: PREFERENCES & THEMES
       ========================================================================== */
    function initPreferencesForm() {
        // Theme selector buttons
        document.querySelectorAll('.theme-btn[data-theme]').forEach(btn => {
            btn.addEventListener('click', () => {
                const theme = btn.dataset.theme;
                document.querySelectorAll('.theme-btn').forEach(b => {
                    const isSelected = b === btn;
                    b.classList.toggle('active', isSelected);
                    b.setAttribute('aria-checked', isSelected ? 'true' : 'false');
                    const check = b.querySelector('.theme-check-icon');
                    if (check) check.remove();
                    if (isSelected) {
                        const checkSpan = document.createElement('span');
                        checkSpan.className = 'theme-check-icon';
                        checkSpan.textContent = '✓';
                        b.appendChild(checkSpan);
                    }
                });

                localStorage.setItem('user_pref_theme', theme);
                document.documentElement.setAttribute('data-theme', theme);
                showToast(`Theme updated to ${theme.charAt(0).toUpperCase() + theme.slice(1)}.`, 'info');
            });
        });

        // Restore saved theme
        const savedTheme = localStorage.getItem('user_pref_theme') || 'light';
        const activeThemeBtn = document.querySelector(`.theme-btn[data-theme="${savedTheme}"]`);
        if (activeThemeBtn) {
            document.querySelectorAll('.theme-btn').forEach(b => {
                b.classList.remove('active');
                b.setAttribute('aria-checked', 'false');
                const check = b.querySelector('.theme-check-icon');
                if (check) check.remove();
            });
            activeThemeBtn.classList.add('active');
            activeThemeBtn.setAttribute('aria-checked', 'true');
            const checkSpan = document.createElement('span');
            checkSpan.className = 'theme-check-icon';
            checkSpan.textContent = '✓';
            activeThemeBtn.appendChild(checkSpan);
        }

        // Restore saved dashboard
        const savedDash = localStorage.getItem('pref_default_dashboard');
        if (savedDash && prefDefaultDashboard) {
            prefDefaultDashboard.value = savedDash;
        }

        async function savePreferences() {
            if (isSubmitting) return;
            isSubmitting = true;

            const defDash = prefDefaultDashboard ? prefDefaultDashboard.value : '/dashboard/';
            const defBot = prefDefaultBot ? prefDefaultBot.value : '';
            const defLang = prefLanguage ? prefLanguage.value : 'en';
            const defDateFormat = prefDateFormat ? prefDateFormat.value : 'YYYY-MM-DD';
            const defTz = prefTimezone ? prefTimezone.value : 'UTC';

            localStorage.setItem('pref_default_dashboard', defDash);
            if (defBot) localStorage.setItem('pref_default_bot', defBot);
            localStorage.setItem('pref_language', defLang);

            // Sync with Organization timezone & date_format if user has permissions
            if (userPermissions.includes('settings.manage') && orgNameInput && orgNameInput.value) {
                try {
                    await fetch('/api/settings/organization/update.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            name: orgNameInput.value.trim(),
                            timezone: defTz,
                            date_format: defDateFormat
                        })
                    });
                } catch (e) {
                    console.warn('Syncing org locale failed:', e);
                }
            }

            isSubmitting = false;
            showToast('Preferences saved successfully!', 'success');
            showInlineStatus('preferencesStatusMsg', 'Preferences saved', true);
        }

        if (formPreferences) {
            formPreferences.addEventListener('submit', (e) => {
                e.preventDefault();
                savePreferences();
            });
        }

        if (btnSavePreferencesTop) {
            btnSavePreferencesTop.addEventListener('click', (e) => {
                e.preventDefault();
                savePreferences();
            });
        }
    }

    /* ==========================================================================
       FORM SUBMISSION: LANGUAGE & REGION
       ========================================================================== */
    function initLanguageRegionForm() {
        if (!formLangRegion) return;

        formLangRegion.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (isSubmitting) return;

            const lang = langSelect ? langSelect.value : 'en';
            const dateFormat = regionDateFormat ? regionDateFormat.value : 'YYYY-MM-DD';
            const timezone = regionTimezone ? regionTimezone.value : 'UTC';

            localStorage.setItem('pref_language', lang);

            if (userPermissions.includes('settings.manage') && orgNameInput && orgNameInput.value) {
                isSubmitting = true;
                setButtonLoading(btnSaveLangRegion, true, 'Saving Regional...');

                try {
                    const res = await fetch('/api/settings/organization/update.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            name: orgNameInput.value.trim(),
                            timezone,
                            date_format: dateFormat
                        })
                    });

                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        throw new Error(data.error || 'Failed updating region.');
                    }

                    if (orgTimezoneSelect) orgTimezoneSelect.value = timezone;
                    if (orgDateFormatSelect) orgDateFormatSelect.value = dateFormat;
                    if (prefTimezone) prefTimezone.value = timezone;
                    if (prefDateFormat) prefDateFormat.value = dateFormat;

                    showToast('Regional settings saved successfully!', 'success');
                    showInlineStatus('langRegionStatusMsg', 'Regional settings saved', true);

                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('langRegionStatusMsg', err.message, false);
                } finally {
                    isSubmitting = false;
                    setButtonLoading(btnSaveLangRegion, false);
                }
            } else {
                showToast('Regional preferences saved for this browser.', 'success');
                showInlineStatus('langRegionStatusMsg', 'Preferences saved', true);
            }
        });
    }

    /* ==========================================================================
       FORM SUBMISSION: ORGANIZATION SETTINGS
       ========================================================================== */
    function initOrganizationForm() {
        if (!formOrganization) return;

        formOrganization.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (isSubmitting) return;

            const name = (orgNameInput.value || '').trim();
            const supportEmail = (orgSupportEmailInput.value || '').trim();
            const website = (orgWebsiteInput.value || '').trim();
            const timezone = orgTimezoneSelect.value;
            const dateFormat = orgDateFormatSelect.value;

            if (name.length < 2 || name.length > 255) {
                showToast('Organization name must be between 2 and 255 characters.', 'error');
                return;
            }

            if (supportEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(supportEmail)) {
                showToast('Please enter a valid support email address.', 'error');
                return;
            }

            if (website && !/^https?:\/\/.+/.test(website)) {
                showToast('Website must start with http:// or https://', 'error');
                return;
            }

            isSubmitting = true;
            setButtonLoading(btnSaveOrg, true, 'Saving Workspace...');

            try {
                const res = await fetch('/api/settings/organization/update.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        name,
                        support_email: supportEmail || null,
                        website: website || null,
                        timezone,
                        date_format: dateFormat
                    })
                });

                const data = await res.json();

                if (res.status === 409) {
                    if (migrationNoticeBanner) {
                        migrationNoticeBanner.style.display = 'flex';
                        if (migrationNoticeText) {
                            migrationNoticeText.innerHTML = `<strong>Migration 016 Required:</strong> Workspace preferences cannot be saved to the database until migration <code>016_settings_module.sql</code> is applied. Your unsaved form values have been preserved.`;
                        }
                    }
                    showToast('Workspace settings save unavailable: Migration 016 required.', 'warning');
                    showInlineStatus('orgStatusMsg', 'Migration 016 pending — values preserved', false);
                    return;
                }

                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to update organization settings.');
                }

                if (migrationNoticeBanner) migrationNoticeBanner.style.display = 'none';
                showToast(data.message || 'Workspace settings saved successfully!', 'success');
                showInlineStatus('orgStatusMsg', 'Workspace settings saved', true);

                // Sync with preferences inputs
                if (prefTimezone) prefTimezone.value = timezone;
                if (prefDateFormat) prefDateFormat.value = dateFormat;
                if (regionTimezone) regionTimezone.value = timezone;
                if (regionDateFormat) regionDateFormat.value = dateFormat;

            } catch (err) {
                showToast(err.message, 'error');
                showInlineStatus('orgStatusMsg', err.message, false);
            } finally {
                isSubmitting = false;
                setButtonLoading(btnSaveOrg, false);
            }
        });
    }

    /* ==========================================================================
       FORM SUBMISSION: NOTIFICATIONS
       ========================================================================== */
    function initNotificationsForm() {
        if (!formNotifications) return;

        // Preview / Test Sound Button
        if (btnTestSound) {
            btnTestSound.addEventListener('click', (e) => {
                e.preventDefault();
                const tone = notifSoundTone ? notifSoundTone.value : 'chime';
                if (typeof window.playNotificationSound === 'function') {
                    window.playNotificationSound(tone, true);
                }
            });
        }

        formNotifications.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (isSubmitting) return;

            const leadAlerts = notifLeadAlerts.checked;
            const convAlerts = notifConvAlerts.checked;
            const quotaAlerts = notifQuotaAlerts.checked;
            const soundEnabled = notifSoundToggle ? notifSoundToggle.checked : true;
            const soundTone = notifSoundTone ? notifSoundTone.value : 'chime';

            // Store immediately in localStorage
            localStorage.setItem('monk_notif_sound_enabled', String(soundEnabled));
            localStorage.setItem('monk_notif_sound_tone', soundTone);

            isSubmitting = true;
            setButtonLoading(btnSaveNotifications, true, 'Saving Preferences...');

            try {
                const res = await fetch('/api/settings/notifications/update.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        lead_alerts: leadAlerts,
                        conversation_alerts: convAlerts,
                        quota_alerts: quotaAlerts,
                        sound_enabled: soundEnabled,
                        sound_tone: soundTone
                    })
                });

                const data = await res.json();

                if (res.status === 409) {
                    if (migrationNoticeBanner) {
                        migrationNoticeBanner.style.display = 'flex';
                        if (migrationNoticeText) {
                            migrationNoticeText.innerHTML = `<strong>Migration 016 Required:</strong> Notification preferences cannot be saved to the database until migration <code>016_settings_module.sql</code> is applied. Your toggles have been preserved.`;
                        }
                    }
                    showToast('Notification preferences save unavailable: Migration 016 required.', 'warning');
                    showInlineStatus('notifStatusMsg', 'Migration 016 pending — toggles preserved', false);
                    return;
                }

                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to update notification preferences.');
                }

                if (migrationNoticeBanner) migrationNoticeBanner.style.display = 'none';
                showToast(data.message || 'Notification preferences saved successfully!', 'success');
                showInlineStatus('notifStatusMsg', 'Notification preferences saved', true);

            } catch (err) {
                showToast(err.message, 'error');
                showInlineStatus('notifStatusMsg', err.message, false);
            } finally {
                isSubmitting = false;
                setButtonLoading(btnSaveNotifications, false);
            }
        });
    }

    /* ==========================================================================
       AI PREFERENCES FORM
       ========================================================================== */
    function initAiPrefsForm() {
        if (btnSaveAiPrefs) {
            btnSaveAiPrefs.addEventListener('click', () => {
                const bot = aiPrefDefaultBot ? aiPrefDefaultBot.value : '';
                const streaming = toggleStreaming ? toggleStreaming.checked : true;
                const leadQualify = toggleLeadQualify ? toggleLeadQualify.checked : true;

                if (bot) localStorage.setItem('pref_default_bot', bot);
                localStorage.setItem('pref_ai_streaming', streaming ? '1' : '0');
                localStorage.setItem('pref_ai_qualify', leadQualify ? '1' : '0');

                showToast('AI Preferences saved successfully!', 'success');
            });
        }
    }

    /* ==========================================================================
       CONNECTED ACCOUNTS & INTEGRATIONS
       ========================================================================== */
    function initConnectedAccounts() {
        if (btnToggleGoogle) {
            btnToggleGoogle.addEventListener('click', () => {
                const isConnected = btnToggleGoogle.textContent.trim() === 'Disconnect';
                if (isConnected) {
                    btnToggleGoogle.textContent = 'Connect';
                    const pill = btnToggleGoogle.parentElement.querySelector('.badge-status-pill');
                    if (pill) {
                        pill.className = 'badge-status-pill badge-info';
                        pill.textContent = 'Disconnected';
                    }
                    showToast('Google account unlinked.', 'info');
                } else {
                    btnToggleGoogle.textContent = 'Disconnect';
                    const pill = btnToggleGoogle.parentElement.querySelector('.badge-status-pill');
                    if (pill) {
                        pill.className = 'badge-status-pill badge-success';
                        pill.textContent = '● Connected';
                    }
                    showToast('Google account connected.', 'success');
                }
            });
        }

        // Copy widget key
        if (btnCopyWidgetKey && publicWidgetKeyInput) {
            btnCopyWidgetKey.addEventListener('click', () => {
                publicWidgetKeyInput.select();
                navigator.clipboard.writeText(publicWidgetKeyInput.value).then(() => {
                    showToast('Widget key copied to clipboard!', 'success');
                }).catch(() => {
                    document.execCommand('copy');
                    showToast('Widget key copied to clipboard!', 'success');
                });
            });
        }

        // Export data
        if (btnExportData) {
            btnExportData.addEventListener('click', () => {
                const exportPayload = {
                    user: currentUser,
                    organization: currentOrg,
                    exported_at: new Date().toISOString(),
                    note: 'Monk IT X AI Platform User Account Archive'
                };
                const blob = new Blob([JSON.stringify(exportPayload, null, 2)], { type: 'application/json' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `account-data-export-${new Date().toISOString().slice(0, 10)}.json`;
                a.click();
                URL.revokeObjectURL(url);
                showToast('Account data export downloaded.', 'success');
            });
        }

        // Delete account
        if (btnTriggerDeleteAccount) {
            btnTriggerDeleteAccount.addEventListener('click', () => {
                const confirm1 = confirm('Are you sure you want to delete your account? This action cannot be undone.');
                if (!confirm1) return;

                const role = (currentUserRole || (currentUser && currentUser.role ? (typeof currentUser.role === 'object' ? currentUser.role.name : currentUser.role) : '')).toLowerCase();
                if (role === 'owner') {
                    alert('As the Workspace Owner, you must transfer ownership to another team member in Team Management before deleting your account.');
                    window.location.href = '/dashboard/team/';
                } else {
                    showToast('Account deletion request queued. Contact your workspace administrator to finalize.', 'warning');
                }
            });
        }
    }

    /* ==========================================================================
       INITIALIZATION
       ========================================================================== */
    async function init() {
        initNavigation();
        initPasswordControls();
        initConnectedAccounts();

        const authenticated = await loadSession();
        if (!authenticated) return;

        // Load real database data from APIs
        await Promise.all([
            loadProfile(),
            loadOrganizationSettings(),
            loadAiAgents(),
            loadShortcutsSummary()
        ]);

        initProfileForm();
        initSecurityForm();
        initPreferencesForm();
        initLanguageRegionForm();
        initOrganizationForm();
        initNotificationsForm();
        initAiPrefsForm();
    }

    // Launch on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
