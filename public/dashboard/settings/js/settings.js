(() => {
    'use strict';

    // State
    let currentUser = null;
    let currentOrg = null;
    let userPermissions = [];
    let isSubmitting = false;

    // Elements
    const toastContainer = document.getElementById('toastContainer');
    const migrationNoticeBanner = document.getElementById('migrationNoticeBanner');
    const migrationNoticeText = document.getElementById('migrationNoticeText');

    // Forms
    const formProfile = document.getElementById('formProfile');
    const formSecurity = document.getElementById('formSecurity');
    const formOrganization = document.getElementById('formOrganization');
    const formNotifications = document.getElementById('formNotifications');

    // Buttons
    const btnSaveProfile = document.getElementById('btnSaveProfile');
    const btnChangePassword = document.getElementById('btnChangePassword');
    const btnSaveOrg = document.getElementById('btnSaveOrg');
    const btnSaveNotifications = document.getElementById('btnSaveNotifications');

    // Inputs - Profile
    const profileNameInput = document.getElementById('profileName');
    const profileEmailInput = document.getElementById('profileEmail');
    const profileCreatedInput = document.getElementById('profileCreated');
    const profileLastLoginInput = document.getElementById('profileLastLogin');
    const profileRoleBadge = document.getElementById('profileRoleBadge');

    // Inputs - Security
    const currentPasswordInput = document.getElementById('currentPassword');
    const newPasswordInput = document.getElementById('newPassword');
    const confirmPasswordInput = document.getElementById('confirmPassword');
    const passwordStrengthWrap = document.getElementById('passwordStrengthWrap');
    const passwordStrengthIndicator = document.getElementById('passwordStrengthIndicator');

    // Inputs - Org
    const orgNameInput = document.getElementById('orgName');
    const orgSlugInput = document.getElementById('orgSlug');
    const orgSupportEmailInput = document.getElementById('orgSupportEmail');
    const orgWebsiteInput = document.getElementById('orgWebsite');
    const orgTimezoneSelect = document.getElementById('orgTimezone');
    const orgDateFormatSelect = document.getElementById('orgDateFormat');
    const orgReadOnlyNotice = document.getElementById('orgReadOnlyNotice');
    const orgActionsWrap = document.getElementById('orgActionsWrap');

    // Inputs - Notifications
    const notifLeadAlerts = document.getElementById('notifLeadAlerts');
    const notifConvAlerts = document.getElementById('notifConvAlerts');
    const notifQuotaAlerts = document.getElementById('notifQuotaAlerts');
    const notifReadOnlyNotice = document.getElementById('notifReadOnlyNotice');
    const notifActionsWrap = document.getElementById('notifActionsWrap');

    // Connected Modules Stat Elements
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
       TAB SWITCHING
       ========================================================================== */
    function initTabs() {
        const tabs = document.querySelectorAll('.tab-btn[data-tab]');
        const panes = document.querySelectorAll('.tab-pane');

        function activateTab(tabId) {
            tabs.forEach(t => {
                const isActive = t.dataset.tab === tabId;
                t.classList.toggle('active', isActive);
                t.setAttribute('aria-selected', isActive ? 'true' : 'false');
            });

            panes.forEach(p => {
                const paneId = 'pane' + tabId.charAt(0).toUpperCase() + tabId.slice(1);
                p.classList.toggle('active', p.id === paneId);
            });

            if (history.replaceState) {
                history.replaceState(null, null, '#' + tabId);
            }
        }

        tabs.forEach(tab => {
            tab.addEventListener('click', () => {
                activateTab(tab.dataset.tab);
            });
        });

        // Hash on initial load
        const hash = window.location.hash.replace('#', '');
        if (hash && document.querySelector(`.tab-btn[data-tab="${hash}"]`)) {
            activateTab(hash);
        }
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
                headers: { 'Accept': 'application/json' }
            });

            if (!res.ok) {
                window.location.href = '/login/';
                return false;
            }

            const data = await res.json();
            if (!data.success || !data.authenticated) {
                window.location.href = '/login/';
                return false;
            }

            currentUser = data.user;
            currentOrg = data.organization;
            userPermissions = Array.isArray(data.permissions) ? data.permissions : [];

            // Apply RBAC permissions to Organization and Notification sections
            const canManage = userPermissions.includes('settings.manage');
            const canView = userPermissions.includes('settings.view');

            if (!canManage) {
                // If role cannot manage workspace settings (e.g. Viewer, Agent, Manager)
                if (orgReadOnlyNotice) orgReadOnlyNotice.style.display = 'flex';
                if (notifReadOnlyNotice) notifReadOnlyNotice.style.display = 'flex';
                if (orgActionsWrap) orgActionsWrap.style.display = 'none';
                if (notifActionsWrap) notifActionsWrap.style.display = 'none';

                // Disable inputs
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
            window.location.href = '/login/';
            return false;
        }
    }

    /* ==========================================================================
       API LOADER: PROFILE
       ========================================================================== */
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
            if (profileCreatedInput) profileCreatedInput.value = p.created_at ? new Date(p.created_at).toLocaleDateString() : 'N/A';
            if (profileLastLoginInput) profileLastLoginInput.value = p.last_login_at ? new Date(p.last_login_at).toLocaleString() : 'First session active';
            if (profileRoleBadge) profileRoleBadge.textContent = p.role_name || 'Member';

        } catch (e) {
            showToast('Unable to load profile information: ' + e.message, 'error');
        }
    }

    /* ==========================================================================
       API LOADER: ORGANIZATION SETTINGS
       ========================================================================== */
    async function loadOrganizationSettings() {
        // Only load if user has settings.view permission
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

            // Notification preferences
            if (s.notification_preferences) {
                const np = s.notification_preferences;
                if (notifLeadAlerts) notifLeadAlerts.checked = np.lead_alerts !== false;
                if (notifConvAlerts) notifConvAlerts.checked = np.conversation_alerts !== false;
                if (notifQuotaAlerts) notifQuotaAlerts.checked = np.quota_alerts !== false;
            }

        } catch (e) {
            showToast('Unable to load workspace settings: ' + e.message, 'error');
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
                if (modulePlanName) modulePlanName.textContent = sum.subscription.plan_name || 'Free Plan';
                if (modulePlanStatus) {
                    modulePlanStatus.textContent = (sum.subscription.status || 'Active').toUpperCase();
                    modulePlanStatus.className = sum.subscription.status === 'past_due' ? 'badge-status badge-warning' : 'badge-status badge-success';
                }
            }

            // 2. Team Count
            if (sum.team && moduleTeamCount) {
                const count = sum.team.total_members || 0;
                moduleTeamCount.textContent = count === 1 ? '1 Member' : `${count} Members`;
            }

            // 3. Webhooks Count
            if (sum.integrations && moduleWebhooksCount) {
                const count = sum.integrations.active_webhooks || 0;
                moduleWebhooksCount.textContent = count === 1 ? '1 Active Webhook' : `${count} Active Webhooks`;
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

                showToast(data.message || 'Profile updated successfully!', 'success');
                showInlineStatus('profileStatusMsg', 'Saved successfully', true);

                // Update UI and topbar
                const userNameEl = document.getElementById('userName');
                if (userNameEl && data.profile && data.profile.name) {
                    userNameEl.textContent = data.profile.name;
                }
                const userAvatarEl = document.getElementById('userAvatar');
                if (userAvatarEl && data.profile && data.profile.name && typeof window.getInitials === 'function') {
                    userAvatarEl.textContent = window.getInitials(data.profile.name);
                }

                if (data.profile) {
                    profileNameInput.value = data.profile.name;
                }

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

                // Clear password fields for security
                formSecurity.reset();
                if (passwordStrengthWrap) passwordStrengthWrap.style.display = 'none';

            } catch (err) {
                showToast(err.message, 'error');
                showInlineStatus('securityStatusMsg', err.message, false);
                // Clear password inputs on failure to prevent stale attempts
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

                // Check for Migration 016 missing advisory (HTTP 409 Conflict)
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

        formNotifications.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (isSubmitting) return;

            const leadAlerts = notifLeadAlerts.checked;
            const convAlerts = notifConvAlerts.checked;
            const quotaAlerts = notifQuotaAlerts.checked;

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
                        quota_alerts: quotaAlerts
                    })
                });

                const data = await res.json();

                // Check for Migration 016 missing advisory (HTTP 409 Conflict)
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
       INITIALIZATION
       ========================================================================== */
    async function init() {
        initTabs();
        initPasswordControls();

        const authenticated = await loadSession();
        if (!authenticated) return;

        // Load initial data
        await Promise.all([
            loadProfile(),
            loadOrganizationSettings(),
            loadShortcutsSummary()
        ]);

        initProfileForm();
        initSecurityForm();
        initOrganizationForm();
        initNotificationsForm();
    }

    // Launch on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
