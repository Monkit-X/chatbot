(() => {
    'use strict';

    const HASH_ALIASES = {
        profile: 'profile',
        preferences: 'profile',
        language: 'profile',
        password: 'password',
        workspace: 'workspace',
        organization: 'workspace',
        team: 'team',
        notifications: 'notifications',
        security: 'security',
        privacy: 'privacy',
        'delete-account': 'privacy',
        activity: 'activity',
        modules: 'modules',
        billing: 'modules',
        integrations: 'modules',
        'api-access': 'modules',
        aiprefs: 'modules',
    };

    const state = {
        session: null,
        user: null,
        organization: null,
        roleName: '',
        roleId: 0,
        permissions: [],
        activeSection: 'profile',
        profile: null,
        orgSettings: null,
        notifPreferences: null,
        emailCooldownTimer: null,
        loadedSections: new Set(),
        modules: {},
    };

    function hasPermission(perm) {
        return Array.isArray(state.permissions) && state.permissions.includes(perm);
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getCsrfToken() {
        if (typeof window.getCsrfToken === 'function' && window.getCsrfToken()) {
            return window.getCsrfToken();
        }
        return (state.session && state.session.csrf_token) || '';
    }

    function announceAria(message) {
        const announcer = document.getElementById('settingsAriaAnnouncer');
        if (!announcer) return;
        announcer.textContent = '';
        setTimeout(() => {
            announcer.textContent = message;
        }, 50);
    }

    function showToast(message, type = 'success') {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.setAttribute('role', 'status');
        toast.textContent = message;
        container.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 0.2s ease';
            setTimeout(() => toast.remove(), 220);
        }, 4000);
    }
    window.showToast = showToast;

    function showInlineStatus(elementId, message, isSuccess) {
        const el = document.getElementById(elementId);
        if (!el) return;
        el.textContent = message;
        el.className = `form-status-msg ${isSuccess ? 'status-success' : 'status-error'}`;
        if (!isSuccess) {
            announceAria(message);
        }
        setTimeout(() => {
            if (el.textContent === message) {
                el.textContent = '';
            }
        }, 6000);
    }

    function setButtonLoading(button, isLoading, loadingText = 'Saving...') {
        if (!button) return;
        const textSpan = button.querySelector('.btn-text');
        const spinner = button.querySelector('.btn-spinner');

        button.disabled = isLoading;
        if (isLoading) {
            if (textSpan && !textSpan.dataset.originalText) {
                textSpan.dataset.originalText = textSpan.textContent;
            }
            if (textSpan) textSpan.textContent = loadingText;
            if (spinner) spinner.hidden = false;
        } else {
            if (textSpan && textSpan.dataset.originalText) {
                textSpan.textContent = textSpan.dataset.originalText;
            }
            if (spinner) spinner.hidden = true;
        }
    }

    function formatDateTime(value) {
        if (!value) return '—';
        const d = new Date(String(value).replace(' ', 'T') + (String(value).includes('T') || String(value).endsWith('Z') ? '' : ''));
        if (Number.isNaN(d.getTime())) return String(value);
        return d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    }

    function formatBytes(bytes) {
        const n = Number(bytes);
        if (!Number.isFinite(n) || n <= 0) return '0 B';
        if (n < 1024) return `${n} B`;
        if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
        return `${(n / (1024 * 1024)).toFixed(2)} MB`;
    }

    async function apiFetch(url, options = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;
        const headers = {
            Accept: 'application/json',
            ...(options.headers || {}),
        };

        const csrf = getCsrfToken();
        if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
            if (csrf && !headers['X-CSRF-Token']) {
                headers['X-CSRF-Token'] = csrf;
            }
            if (!isFormData && !headers['Content-Type']) {
                headers['Content-Type'] = 'application/json';
            }
        }

        let body = options.body;
        if (isFormData && csrf && !body.has('_csrf_token')) {
            body.append('_csrf_token', csrf);
        } else if (body && typeof body === 'object' && !isFormData && !(body instanceof Blob)) {
            body = JSON.stringify(csrf && !body._csrf_token ? { ...body, _csrf_token: csrf } : body);
        }

        const res = await fetch(url, {
            ...options,
            method,
            credentials: 'same-origin',
            cache: options.cache || 'no-store',
            headers,
            body,
        });

        let data = null;
        try {
            data = await res.json();
        } catch (_) {
            data = null;
        }
        return { res, data };
    }

    function openConfirmDialog({ title, message, confirmText = 'Confirm', danger = true }) {
        return new Promise((resolve) => {
            const dialog = document.getElementById('dialogConfirmAction');
            const titleEl = document.getElementById('confirmDialogTitle');
            const msgEl = document.getElementById('confirmDialogMessage');
            const btnProceed = document.getElementById('btnConfirmDialogProceed');
            if (!dialog || typeof dialog.showModal !== 'function') {
                resolve(false);
                return;
            }

            if (titleEl) titleEl.textContent = title || 'Confirm Action';
            if (msgEl) msgEl.textContent = message || 'Are you sure?';
            if (btnProceed) {
                btnProceed.textContent = confirmText;
                btnProceed.className = danger ? 'btn btn-danger btn-sm' : 'btn btn-primary btn-sm';
            }

            dialog.returnValue = '';
            const onClose = () => {
                dialog.removeEventListener('close', onClose);
                const result = dialog.returnValue === 'confirm';
                dialog.returnValue = '';
                resolve(result);
            };
            dialog.addEventListener('close', onClose);
            dialog.showModal();
        });
    }

    function renderPagination(containerId, pagination, onPageChange) {
        const container = document.getElementById(containerId);
        if (!container) return;
        if (!pagination || pagination.total_pages <= 1) {
            container.innerHTML = pagination && pagination.total > 0
                ? `<span>Showing ${pagination.total} record${pagination.total === 1 ? '' : 's'}</span>`
                : '';
            return;
        }

        const page = Number(pagination.page) || 1;
        const totalPages = Number(pagination.total_pages) || 1;
        const total = Number(pagination.total) || 0;

        container.innerHTML = `
            <span>Page ${page} of ${totalPages} (${total} total)</span>
            <div class="pagination-controls">
                <button type="button" class="btn btn-outline btn-sm" data-pg="${page - 1}" ${page <= 1 ? 'disabled' : ''}>Previous</button>
                <button type="button" class="btn btn-outline btn-sm" data-pg="${page + 1}" ${page >= totalPages ? 'disabled' : ''}>Next</button>
            </div>
        `;
        container.querySelectorAll('button[data-pg]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const next = Number(btn.dataset.pg);
                if (next >= 1 && next <= totalPages) {
                    onPageChange(next);
                }
            });
        });
    }

    /* ==========================================================================
       ACCESSIBLE CLIENT-SIDE VALIDATION SYNC (:user-invalid + ARIA)
       ========================================================================== */
    function initAriaValidationSync() {
        const supportsUserInvalid = typeof CSS !== 'undefined' && CSS.supports && CSS.supports('selector(:user-invalid)');
        const dirty = new WeakSet();

        const syncField = (el, onBlur = false) => {
            if (!el || !el.matches || !el.matches('input, select, textarea')) return;
            if (!el.willValidate) return;
            const valid = el.validity.valid;
            if (!supportsUserInvalid && (onBlur || dirty.has(el))) {
                el.classList.toggle('user-invalid-fallback', !valid);
            }
            const showInvalid = !valid && (supportsUserInvalid ? el.matches(':user-invalid') : (onBlur || dirty.has(el)));
            el.setAttribute('aria-invalid', showInvalid ? 'true' : 'false');
            const errId = el.dataset.error;
            if (errId) {
                const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter((x) => x && x !== errId);
                if (showInvalid) ids.push(errId);
                if (ids.length) el.setAttribute('aria-describedby', ids.join(' '));
                else el.removeAttribute('aria-describedby');
            }
        };

        document.querySelectorAll('.settings-page input, .settings-page select, .settings-page textarea').forEach((el) => {
            el.setAttribute('aria-invalid', 'false');
        });
        document.addEventListener('blur', (e) => {
            dirty.add(e.target);
            syncField(e.target, true);
        }, true);
        document.addEventListener('input', (e) => {
            if (e.target.hasAttribute('aria-invalid')) syncField(e.target, false);
        });
        document.addEventListener('invalid', (e) => {
            dirty.add(e.target);
            syncField(e.target, true);
        }, true);
    }

    /* ==========================================================================
       NAVIGATION & LIVE SEARCH
       ========================================================================== */
    function switchSection(sectionId, updateHash = true) {
        const normalized = HASH_ALIASES[sectionId] || 'profile';
        state.activeSection = normalized;

        document.querySelectorAll('.settings-nav-btn[data-section]').forEach((btn) => {
            const active = btn.dataset.section === normalized;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        const mobileSelect = document.getElementById('mobileCategorySelect');
        if (mobileSelect && mobileSelect.value !== normalized) {
            mobileSelect.value = normalized;
        }

        document.querySelectorAll('.settings-section').forEach((panel) => {
            panel.hidden = panel.id !== `section-${normalized}`;
        });

        if (updateHash && window.history && window.history.replaceState) {
            window.history.replaceState(null, '', `#${normalized}`);
        }

        onSectionActivated(normalized);
    }

    function onSectionActivated(section) {
        if (section === 'team' && !state.loadedSections.has('team') && state.modules.loadTeam) {
            state.loadedSections.add('team');
            state.modules.loadTeam();
        } else if (section === 'security' && !state.loadedSections.has('security') && state.modules.loadSecurity) {
            state.loadedSections.add('security');
            state.modules.loadSecurity();
        } else if (section === 'privacy' && !state.loadedSections.has('privacy') && state.modules.loadPrivacy) {
            state.loadedSections.add('privacy');
            state.modules.loadPrivacy();
        } else if (section === 'activity' && !state.loadedSections.has('activity') && state.modules.loadActivity) {
            state.loadedSections.add('activity');
            state.modules.loadActivity();
        }
    }

    function initNavigationAndSearch() {
        document.querySelectorAll('.settings-nav-btn[data-section]').forEach((btn) => {
            btn.addEventListener('click', () => switchSection(btn.dataset.section, true));
        });

        const mobileSelect = document.getElementById('mobileCategorySelect');
        if (mobileSelect) {
            mobileSelect.addEventListener('change', () => switchSection(mobileSelect.value, true));
        }

        const searchInput = document.getElementById('settingsSearchInput');
        const emptyNotice = document.getElementById('settingsSearchEmpty');
        if (searchInput) {
            searchInput.addEventListener('input', () => {
                const q = searchInput.value.trim().toLowerCase();
                let visibleCount = 0;
                document.querySelectorAll('.settings-nav-btn[data-section]').forEach((btn) => {
                    const text = (btn.textContent + ' ' + (btn.dataset.keywords || '')).toLowerCase();
                    const match = !q || text.includes(q);
                    btn.hidden = !match;
                    if (match) visibleCount++;
                });
                if (emptyNotice) {
                    emptyNotice.hidden = visibleCount > 0;
                }
            });
        }

        const applyHash = () => {
            const raw = (window.location.hash || '').replace('#', '').trim().toLowerCase();
            const target = HASH_ALIASES[raw] || 'profile';
            switchSection(target, false);
            if (raw === 'delete-account') {
                const delCard = document.getElementById('privacyDeleteCard');
                if (delCard) setTimeout(() => delCard.scrollIntoView({ behavior: 'smooth', block: 'start' }), 80);
            }
        };

        window.addEventListener('hashchange', applyHash);
        applyHash();
    }

    /* ==========================================================================
       SESSION BOOTSTRAP
       ========================================================================== */
    async function loadSession() {
        try {
            let data = null;
            if (typeof window.__getSaasSession === 'function') {
                data = await window.__getSaasSession();
            } else {
                const out = await apiFetch('/api/auth/session.php');
                if (!out.res.ok) throw new Error('Unauthenticated');
                data = out.data;
            }

            if (!data || !data.success || data.authenticated === false || !data.user) {
                window.location.replace('/login/');
                return false;
            }

            state.session = data;
            state.user = data.user;
            state.organization = data.organization || {};
            state.roleName = data.role && data.role.name ? String(data.role.name) : '';
            state.roleId = data.role && data.role.id ? Number(data.role.id) : 0;
            state.permissions = Array.isArray(data.permissions) ? data.permissions : [];

            const lockWs = document.getElementById('navLockWorkspace');
            if (lockWs) lockWs.hidden = hasPermission('settings.view');

            const lockAct = document.getElementById('navLockActivity');
            if (lockAct) lockAct.hidden = hasPermission('activity.view');

            return true;
        } catch (err) {
            console.error('Settings session check failed:', err);
            window.location.replace('/login/');
            return false;
        }
    }

    /* ==========================================================================
       MODULE 2: ACCOUNT, PROFILE, AVATAR, EMAIL OTP, PHONE & PASSWORD
       ========================================================================== */
    function renderAvatar(profile) {
        const initialsEl = document.getElementById('profileAvatarInitials');
        const imgEl = document.getElementById('profileAvatarImg');
        const btnRemove = document.getElementById('btnRemoveAvatar');

        const name = (profile && profile.name) || (state.user && state.user.name) || 'User';
        const initials = typeof window.getInitials === 'function'
            ? window.getInitials(name)
            : name.trim().slice(0, 2).toUpperCase();

        if (initialsEl) initialsEl.textContent = initials;

        if (profile && profile.has_uploaded_avatar && profile.avatar_url && imgEl) {
            imgEl.src = `${profile.avatar_url}?t=${Date.now()}`;
            imgEl.hidden = false;
            if (initialsEl) initialsEl.hidden = true;
            if (btnRemove) btnRemove.disabled = false;
        } else {
            if (imgEl) {
                imgEl.src = '';
                imgEl.hidden = true;
            }
            if (initialsEl) initialsEl.hidden = false;
            if (btnRemove) btnRemove.disabled = true;
        }
    }

    function applyProfileToUI(p) {
        state.profile = p;
        const setVal = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.value = val ?? '';
        };

        setVal('profileName', p.name || '');
        setVal('profileJobTitle', p.job_title || '');
        setVal('profileLanguage', p.preferred_language || 'en');
        setVal('profileTimezone', p.preferred_timezone || '');
        setVal('profileBio', p.bio || '');
        setVal('profilePhoneInput', p.phone || '');

        const bioCounter = document.getElementById('bioCharCounter');
        if (bioCounter) bioCounter.textContent = `${(p.bio || '').length}/500`;

        const roleBadge = document.getElementById('profileRoleBadge');
        if (roleBadge) roleBadge.textContent = p.role_name || state.roleName || 'Member';

        const createdEl = document.getElementById('profileCreatedAt');
        if (createdEl) createdEl.textContent = formatDateTime(p.created_at);

        const lastLoginEl = document.getElementById('profileLastLoginAt');
        if (lastLoginEl) lastLoginEl.textContent = formatDateTime(p.last_login_at);

        const currentEmailEl = document.getElementById('profileCurrentEmail');
        if (currentEmailEl) currentEmailEl.textContent = p.email || '';

        const pendingBadge = document.getElementById('emailPendingBadge');
        const pendingNotice = document.getElementById('pendingEmailNotice');
        const pendingAddr = document.getElementById('pendingEmailAddress');
        if (p.pending_email) {
            if (pendingBadge) pendingBadge.hidden = false;
            if (pendingNotice) pendingNotice.hidden = false;
            if (pendingAddr) pendingAddr.textContent = p.pending_email;
            const panel = document.getElementById('emailChangePanel');
            const toggleBtn = document.getElementById('btnToggleEmailChangeForm');
            if (panel) panel.hidden = false;
            if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'true');
        } else {
            if (pendingBadge) pendingBadge.hidden = true;
            if (pendingNotice) pendingNotice.hidden = true;
        }

        const phoneBadge = document.getElementById('phoneVerifyBadge');
        if (phoneBadge) {
            if (!p.phone) {
                phoneBadge.className = 'badge-status-pill badge-neutral';
                phoneBadge.textContent = 'No Phone Saved';
            } else if (p.phone_verified) {
                phoneBadge.className = 'badge-status-pill badge-success';
                phoneBadge.textContent = 'Verified';
            } else {
                phoneBadge.className = 'badge-status-pill badge-warning';
                phoneBadge.textContent = 'Saved (Unverified)';
            }
        }

        renderAvatar(p);
    }

    async function loadProfile() {
        try {
            const { res, data } = await apiFetch('/api/settings/profile.php');
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load profile.');
            }
            applyProfileToUI(data.profile);
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    function initProfileForms() {
        const bioInput = document.getElementById('profileBio');
        const bioCounter = document.getElementById('bioCharCounter');
        if (bioInput && bioCounter) {
            bioInput.addEventListener('input', () => {
                bioCounter.textContent = `${bioInput.value.length}/500`;
            });
        }

        // Avatar upload
        const avatarInput = document.getElementById('profileAvatarInput');
        if (avatarInput) {
            avatarInput.addEventListener('change', async () => {
                const file = avatarInput.files && avatarInput.files[0];
                if (!file) return;
                if (file.size > 2 * 1024 * 1024) {
                    showInlineStatus('avatarStatusMsg', 'File exceeds 2MB limit.', false);
                    avatarInput.value = '';
                    return;
                }
                const fd = new FormData();
                fd.append('avatar', file);
                try {
                    const { res, data } = await apiFetch('/api/settings/profile/avatar.php', {
                        method: 'POST',
                        body: fd,
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Avatar upload failed.');
                    }
                    applyProfileToUI(data.profile);
                    showToast('Profile avatar uploaded.', 'success');
                    showInlineStatus('avatarStatusMsg', 'Uploaded', true);
                } catch (err) {
                    showInlineStatus('avatarStatusMsg', err.message, false);
                    showToast(err.message, 'error');
                } finally {
                    avatarInput.value = '';
                }
            });
        }

        // Avatar removal
        const btnRemoveAvatar = document.getElementById('btnRemoveAvatar');
        if (btnRemoveAvatar) {
            btnRemoveAvatar.addEventListener('click', async () => {
                try {
                    const { res, data } = await apiFetch('/api/settings/profile/avatar.php', {
                        method: 'DELETE',
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to remove avatar.');
                    }
                    applyProfileToUI(data.profile);
                    showToast('Profile avatar removed.', 'info');
                } catch (err) {
                    showToast(err.message, 'error');
                }
            });
        }

        // Profile update
        const formProfile = document.getElementById('formProfile');
        const btnSaveProfile = document.getElementById('btnSaveProfile');
        if (formProfile) {
            formProfile.addEventListener('submit', async (e) => {
                e.preventDefault();
                const name = (document.getElementById('profileName').value || '').trim();
                if (name.length < 2 || name.length > 100) {
                    showInlineStatus('profileStatusMsg', 'Full name must be 2–100 characters.', false);
                    document.getElementById('profileName').focus();
                    return;
                }

                setButtonLoading(btnSaveProfile, true, 'Saving...');
                try {
                    const payload = {
                        name,
                        job_title: (document.getElementById('profileJobTitle').value || '').trim(),
                        bio: (document.getElementById('profileBio').value || '').trim(),
                        preferred_language: document.getElementById('profileLanguage').value || 'en',
                        preferred_timezone: document.getElementById('profileTimezone').value || '',
                    };
                    const { res, data } = await apiFetch('/api/settings/profile/update.php', {
                        method: 'POST',
                        body: payload,
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Profile update failed.');
                    }
                    applyProfileToUI(data.profile);
                    const topName = document.getElementById('userName');
                    if (topName) topName.textContent = data.profile.name;
                    if (typeof window.__invalidateSaasCache === 'function') {
                        window.__invalidateSaasCache('session');
                    }
                    if (typeof window.refreshSharedTopbar === 'function') {
                        window.refreshSharedTopbar();
                    }
                    showToast('Profile saved.', 'success');
                    showInlineStatus('profileStatusMsg', 'Saved successfully', true);
                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('profileStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btnSaveProfile, false);
                }
            });
        }

        // Email Change Toggle & 2-Step OTP
        const btnToggleEmail = document.getElementById('btnToggleEmailChangeForm');
        const emailPanel = document.getElementById('emailChangePanel');
        if (btnToggleEmail && emailPanel) {
            btnToggleEmail.addEventListener('click', () => {
                const open = emailPanel.hidden;
                emailPanel.hidden = !open;
                btnToggleEmail.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }

        const formReqEmail = document.getElementById('formRequestEmailChange');
        const btnReqOtp = document.getElementById('btnRequestEmailOtp');
        if (formReqEmail) {
            formReqEmail.addEventListener('submit', async (e) => {
                e.preventDefault();
                const newEmail = (document.getElementById('newEmailInput').value || '').trim();
                const pwEl = document.getElementById('emailChangePassword');
                const currentPassword = pwEl.value || '';
                if (!newEmail || !currentPassword) {
                    showInlineStatus('emailChangeStatusMsg', 'New email and current password are required.', false);
                    return;
                }

                setButtonLoading(btnReqOtp, true, 'Sending...');
                try {
                    const { res, data } = await apiFetch('/api/settings/profile/request-email-change.php', {
                        method: 'POST',
                        body: { new_email: newEmail, current_password: currentPassword },
                    });
                    pwEl.value = '';
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to request verification code.');
                    }
                    const pendingNotice = document.getElementById('pendingEmailNotice');
                    const pendingAddr = document.getElementById('pendingEmailAddress');
                    const pendingBadge = document.getElementById('emailPendingBadge');
                    if (pendingAddr) pendingAddr.textContent = data.pending_email;
                    if (pendingNotice) pendingNotice.hidden = false;
                    if (pendingBadge) pendingBadge.hidden = false;

                    startEmailCooldown(Number(data.cooldown_seconds) || 60);
                    showToast(data.message || 'Verification code issued.', 'success');
                    showInlineStatus('emailChangeStatusMsg', '6-digit code sent. Check your new inbox.', true);
                    document.getElementById('emailOtpInput').focus();
                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('emailChangeStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btnReqOtp, false);
                }
            });
        }

        const formVerifyEmail = document.getElementById('formVerifyEmailChange');
        const btnVerifyOtp = document.getElementById('btnVerifyEmailOtp');
        if (formVerifyEmail) {
            formVerifyEmail.addEventListener('submit', async (e) => {
                e.preventDefault();
                const otpEl = document.getElementById('emailOtpInput');
                const otp = (otpEl.value || '').trim();
                if (!/^\d{6}$/.test(otp)) {
                    showInlineStatus('emailChangeStatusMsg', 'Enter a valid 6-digit numeric code.', false);
                    otpEl.focus();
                    return;
                }

                setButtonLoading(btnVerifyOtp, true, 'Verifying...');
                try {
                    const { res, data } = await apiFetch('/api/settings/profile/verify-email-change.php', {
                        method: 'POST',
                        body: { otp_code: otp },
                    });
                    otpEl.value = '';
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Verification failed.');
                    }
                    applyProfileToUI(data.profile);
                    if (typeof window.__getSaasSession === 'function') {
                        window.__getSaasSession(true).catch(() => {});
                    }
                    showToast('Email address updated cleanly.', 'success');
                    showInlineStatus('emailChangeStatusMsg', 'Email verified and updated.', true);
                } catch (err) {
                    otpEl.value = '';
                    showToast(err.message, 'error');
                    showInlineStatus('emailChangeStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btnVerifyOtp, false);
                }
            });
        }

        // Phone form
        const formPhone = document.getElementById('formPhone');
        const btnSavePhone = document.getElementById('btnSavePhone');
        const btnClearPhone = document.getElementById('btnClearPhone');
        const btnVerifySms = document.getElementById('btnVerifyPhoneSms');

        async function savePhoneNumber(value) {
            setButtonLoading(btnSavePhone, true, 'Saving...');
            try {
                const { res, data } = await apiFetch('/api/settings/profile/phone.php', {
                    method: 'POST',
                    body: { phone: value },
                });
                if (!res.ok || !data || !data.success) {
                    throw new Error((data && data.error) || 'Failed to update phone number.');
                }
                applyProfileToUI(data.profile);
                showToast(value ? 'Phone number saved (unverified).' : 'Phone number cleared.', 'success');
                showInlineStatus('phoneStatusMsg', value ? 'Saved (SMS verification unavailable)' : 'Phone cleared', true);
            } catch (err) {
                showToast(err.message, 'error');
                showInlineStatus('phoneStatusMsg', err.message, false);
            } finally {
                setButtonLoading(btnSavePhone, false);
            }
        }

        if (formPhone) {
            formPhone.addEventListener('submit', (e) => {
                e.preventDefault();
                const val = (document.getElementById('profilePhoneInput').value || '').trim();
                if (val && !/^\+[1-9]\d{6,14}$/.test(val)) {
                    showInlineStatus('phoneStatusMsg', 'Use E.164 format (e.g. +919876543210).', false);
                    return;
                }
                savePhoneNumber(val);
            });
        }

        if (btnClearPhone) {
            btnClearPhone.addEventListener('click', () => {
                document.getElementById('profilePhoneInput').value = '';
                savePhoneNumber('');
            });
        }

        if (btnVerifySms) {
            btnVerifySms.addEventListener('click', async () => {
                try {
                    const { res, data } = await apiFetch('/api/settings/profile/phone.php', {
                        method: 'POST',
                        body: { action: 'request_verification' },
                    });
                    const msg = (data && data.error) || `SMS verification unavailable (${res.status}).`;
                    showInlineStatus('phoneStatusMsg', msg, false);
                    showToast(msg, 'warning');
                } catch (err) {
                    showToast(err.message, 'error');
                }
            });
        }
    }

    function startEmailCooldown(seconds) {
        if (state.emailCooldownTimer) clearInterval(state.emailCooldownTimer);
        const msgEl = document.getElementById('emailRequestCooldownMsg');
        const btn = document.getElementById('btnRequestEmailOtp');
        let remaining = seconds;
        const tick = () => {
            if (remaining <= 0) {
                clearInterval(state.emailCooldownTimer);
                state.emailCooldownTimer = null;
                if (btn) btn.disabled = false;
                if (msgEl) msgEl.textContent = '';
                return;
            }
            if (btn) btn.disabled = true;
            if (msgEl) msgEl.textContent = `Resend available in ${remaining}s`;
            remaining--;
        };
        tick();
        state.emailCooldownTimer = setInterval(tick, 1000);
    }

    function initPasswordForm() {
        document.querySelectorAll('.btn-toggle-password').forEach((btn) => {
            btn.addEventListener('click', () => {
                const target = document.getElementById(btn.dataset.target);
                if (!target) return;
                const showing = target.type === 'text';
                target.type = showing ? 'password' : 'text';
                btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
                btn.textContent = showing ? 'Show' : 'Hide';
            });
        });

        const newPw = document.getElementById('newPassword');
        const strengthWrap = document.getElementById('passwordStrengthWrap');
        const strengthBar = document.getElementById('passwordStrengthIndicator');
        if (newPw && strengthWrap && strengthBar) {
            newPw.addEventListener('input', () => {
                const v = newPw.value;
                if (!v) {
                    strengthWrap.hidden = true;
                    return;
                }
                strengthWrap.hidden = false;
                let score = 0;
                if (v.length >= 8) score++;
                if (/[A-Z]/.test(v) && /[a-z]/.test(v)) score++;
                if (/\d/.test(v) || /[^A-Za-z0-9]/.test(v)) score++;
                strengthBar.className = 'strength-meter ' + (score <= 1 ? 'strength-weak' : score === 2 ? 'strength-medium' : 'strength-strong');
            });
        }

        const form = document.getElementById('formSecurity');
        const btn = document.getElementById('btnChangePassword');
        if (form) {
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const cur = document.getElementById('currentPassword');
                const np = document.getElementById('newPassword');
                const cp = document.getElementById('confirmPassword');

                if (!cur.value || np.value.length < 8 || np.value !== cp.value || np.value === cur.value) {
                    const errMsg = !cur.value
                        ? 'Current password is required.'
                        : np.value.length < 8
                            ? 'New password must be at least 8 characters.'
                            : np.value !== cp.value
                                ? 'New password and confirmation do not match.'
                                : 'New password must differ from current password.';
                    showInlineStatus('securityStatusMsg', errMsg, false);
                    return;
                }

                setButtonLoading(btn, true, 'Updating...');
                try {
                    const { res, data } = await apiFetch('/api/settings/security/change-password.php', {
                        method: 'POST',
                        body: {
                            current_password: cur.value,
                            new_password: np.value,
                            confirm_password: cp.value,
                        },
                    });
                    form.reset();
                    if (strengthWrap) strengthWrap.hidden = true;
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to update password.');
                    }
                    showToast(data.message || 'Password updated.', 'success');
                    showInlineStatus('securityStatusMsg', 'Password updated successfully.', true);
                } catch (err) {
                    form.reset();
                    if (strengthWrap) strengthWrap.hidden = true;
                    showToast(err.message, 'error');
                    showInlineStatus('securityStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btn, false);
                }
            });
        }
    }

    /* ==========================================================================
       MODULE 1: GENERAL & WORKSPACE SETTINGS
       ========================================================================== */
    function renderOrgLogo(settings) {
        const fallback = document.getElementById('orgLogoFallbackText');
        const img = document.getElementById('orgLogoImg');
        const btnRemove = document.getElementById('btnRemoveOrgLogo');
        const canManage = hasPermission('settings.manage');

        const initials = ((settings && settings.name) || 'ORG').trim().slice(0, 3).toUpperCase();
        if (fallback) fallback.textContent = initials;

        if (settings && settings.has_logo && settings.logo_url && img) {
            img.src = `${settings.logo_url}?t=${Date.now()}`;
            img.hidden = false;
            if (fallback) fallback.hidden = true;
            if (btnRemove) btnRemove.disabled = !canManage;
        } else {
            if (img) {
                img.src = '';
                img.hidden = true;
            }
            if (fallback) fallback.hidden = false;
            if (btnRemove) btnRemove.disabled = true;
        }
    }

    function applyOrganizationToUI(s) {
        state.orgSettings = s;
        const setVal = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.value = val ?? '';
        };
        setVal('orgName', s.name || '');
        setVal('orgSlug', s.slug || '');
        setVal('orgSupportEmail', s.support_email || '');
        setVal('orgBillingEmail', s.billing_email || '');
        setVal('orgWebsite', s.website || '');
        setVal('orgIndustry', s.industry || '');
        setVal('orgCompanySize', s.company_size || '');
        setVal('orgTimezone', s.timezone || 'UTC');
        setVal('orgDateFormat', s.date_format || 'YYYY-MM-DD');
        setVal('orgLocale', s.locale || 'en-US');
        setVal('orgCurrency', s.currency || 'USD');
        setVal('orgBrandColorHex', s.brand_primary_color || '');
        setVal('orgBrandColorPicker', /^#[0-9a-fA-F]{6}$/.test(s.brand_primary_color || '') ? s.brand_primary_color : '#6d28d9');
        setVal('orgBusinessDescription', s.business_description || '');

        const descCounter = document.getElementById('orgDescCounter');
        if (descCounter) descCounter.textContent = `${(s.business_description || '').length}/500`;

        const statusBadge = document.getElementById('orgStatusBadge');
        if (statusBadge) statusBadge.textContent = (s.status || 'active').toUpperCase();

        renderOrgLogo(s);
    }

    async function loadOrganizationSettings() {
        const noViewNotice = document.getElementById('orgNoViewNotice');
        const readOnlyNotice = document.getElementById('orgReadOnlyNotice');
        const bodyWrap = document.getElementById('workspaceBodyWrap');
        const actionsWrap = document.getElementById('orgActionsWrap');
        const logoInput = document.getElementById('orgLogoInput');
        const logoLabel = document.getElementById('orgLogoUploadLabel');
        const clearColorBtn = document.getElementById('btnClearBrandColor');

        if (!hasPermission('settings.view')) {
            if (noViewNotice) noViewNotice.hidden = false;
            if (bodyWrap) bodyWrap.hidden = true;
            return;
        }

        const canManage = hasPermission('settings.manage');
        if (noViewNotice) noViewNotice.hidden = true;
        if (bodyWrap) bodyWrap.hidden = false;
        if (readOnlyNotice) readOnlyNotice.hidden = canManage;
        if (actionsWrap) actionsWrap.hidden = !canManage;

        if (!canManage) {
            document.querySelectorAll('#formOrganization input, #formOrganization select, #formOrganization textarea').forEach((el) => {
                el.disabled = true;
            });
            if (logoInput) logoInput.disabled = true;
            if (logoLabel) logoLabel.classList.add('btn-disabled');
            if (clearColorBtn) clearColorBtn.disabled = true;
        }

        try {
            const { res, data } = await apiFetch('/api/settings/organization.php');
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load workspace settings.');
            }
            applyOrganizationToUI(data.settings);
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    function initOrganizationForm() {
        const picker = document.getElementById('orgBrandColorPicker');
        const hex = document.getElementById('orgBrandColorHex');
        const clearBtn = document.getElementById('btnClearBrandColor');
        if (picker && hex) {
            picker.addEventListener('input', () => { hex.value = picker.value.toUpperCase(); });
            hex.addEventListener('input', () => {
                if (/^#[0-9a-fA-F]{6}$/.test(hex.value.trim())) picker.value = hex.value.trim();
            });
        }
        if (clearBtn && hex) {
            clearBtn.addEventListener('click', () => {
                hex.value = '';
            });
        }

        const desc = document.getElementById('orgBusinessDescription');
        const counter = document.getElementById('orgDescCounter');
        if (desc && counter) {
            desc.addEventListener('input', () => { counter.textContent = `${desc.value.length}/500`; });
        }

        const logoInput = document.getElementById('orgLogoInput');
        if (logoInput) {
            logoInput.addEventListener('change', async () => {
                const file = logoInput.files && logoInput.files[0];
                if (!file) return;
                if (file.size > 2 * 1024 * 1024) {
                    showInlineStatus('orgLogoStatusMsg', 'Logo exceeds 2MB limit.', false);
                    logoInput.value = '';
                    return;
                }
                const fd = new FormData();
                fd.append('logo', file);
                try {
                    const { res, data } = await apiFetch('/api/settings/organization/logo.php', {
                        method: 'POST',
                        body: fd,
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to upload workspace logo.');
                    }
                    applyOrganizationToUI(data.settings);
                    showToast('Workspace logo uploaded.', 'success');
                    showInlineStatus('orgLogoStatusMsg', 'Uploaded', true);
                } catch (err) {
                    showInlineStatus('orgLogoStatusMsg', err.message, false);
                    showToast(err.message, 'error');
                } finally {
                    logoInput.value = '';
                }
            });
        }

        const btnRemoveLogo = document.getElementById('btnRemoveOrgLogo');
        if (btnRemoveLogo) {
            btnRemoveLogo.addEventListener('click', async () => {
                try {
                    const { res, data } = await apiFetch('/api/settings/organization/logo.php', {
                        method: 'DELETE',
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to remove logo.');
                    }
                    applyOrganizationToUI(data.settings);
                    showToast('Workspace logo removed.', 'info');
                } catch (err) {
                    showToast(err.message, 'error');
                }
            });
        }

        const formOrg = document.getElementById('formOrganization');
        const btnSaveOrg = document.getElementById('btnSaveOrg');
        if (formOrg) {
            formOrg.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (!hasPermission('settings.manage')) return;

                const brandHex = (document.getElementById('orgBrandColorHex').value || '').trim();
                if (brandHex && !/^#[0-9a-fA-F]{6}$/.test(brandHex)) {
                    showInlineStatus('orgStatusMsg', 'Brand color must be #RRGGBB hex.', false);
                    return;
                }

                const payload = {
                    name: (document.getElementById('orgName').value || '').trim(),
                    support_email: (document.getElementById('orgSupportEmail').value || '').trim() || null,
                    billing_email: (document.getElementById('orgBillingEmail').value || '').trim() || null,
                    website: (document.getElementById('orgWebsite').value || '').trim() || null,
                    industry: (document.getElementById('orgIndustry').value || '').trim() || null,
                    company_size: document.getElementById('orgCompanySize').value || null,
                    timezone: document.getElementById('orgTimezone').value,
                    date_format: document.getElementById('orgDateFormat').value,
                    locale: document.getElementById('orgLocale').value,
                    currency: document.getElementById('orgCurrency').value,
                    brand_primary_color: brandHex || null,
                    business_description: (document.getElementById('orgBusinessDescription').value || '').trim() || null,
                };

                setButtonLoading(btnSaveOrg, true, 'Saving...');
                try {
                    const { res, data } = await apiFetch('/api/settings/organization/update.php', {
                        method: 'POST',
                        body: payload,
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to save workspace settings.');
                    }
                    applyOrganizationToUI(data.settings);
                    if (typeof window.__invalidateSaasCache === 'function') {
                        window.__invalidateSaasCache('org');
                    }
                    showToast('Workspace settings saved.', 'success');
                    showInlineStatus('orgStatusMsg', 'Saved successfully', true);
                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('orgStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btnSaveOrg, false);
                }
            });
        }
    }

    /* ==========================================================================
       MODULE 4: NOTIFICATION PREFERENCES (10 CATEGORIES + CHANNELS)
       ========================================================================== */
    function renderNotificationPreferences(prefs, orgDefaults) {
        state.notifPreferences = prefs;
        const capsEl = document.getElementById('notifCapabilitiesGrid');
        const bodyEl = document.getElementById('notifMatrixBody');

        const caps = prefs.dispatch_capabilities || {};
        if (capsEl) {
            const emailStatus = caps.email && caps.email.configured ? 'Live SMTP' : 'SMTP Disabled (Saved Only)';
            const emailBadge = caps.email && caps.email.configured ? 'badge-success' : 'badge-warning';
            capsEl.innerHTML = `
                <div class="capability-card">
                    <div class="capability-card-top">
                        <strong>In-App Notifications</strong>
                        <span class="badge-status-pill badge-success">Active</span>
                    </div>
                    <p>Delivered to your dashboard notification bell and chime.</p>
                </div>
                <div class="capability-card">
                    <div class="capability-card-top">
                        <strong>Email Delivery</strong>
                        <span class="badge-status-pill ${emailBadge}">${escapeHtml(emailStatus)}</span>
                    </div>
                    <p>${escapeHtml((caps.email && caps.email.note) || 'Email dispatch follows server SMTP status.')}</p>
                </div>
                <div class="capability-card">
                    <div class="capability-card-top">
                        <strong>SMS Delivery</strong>
                        <span class="badge-status-pill badge-neutral">Unconfigured</span>
                    </div>
                    <p>${escapeHtml((caps.sms && caps.sms.note) || 'No SMS provider is configured on this platform.')}</p>
                </div>
            `;
        }

        if (bodyEl && prefs.categories) {
            const entries = Object.values(prefs.categories);
            bodyEl.innerHTML = entries.map((cat) => `
                <tr data-notif-key="${escapeHtml(cat.key)}">
                    <td>
                        <div class="cell-primary">${escapeHtml(cat.label)}</div>
                        <div class="cell-secondary">${escapeHtml(cat.key)}</div>
                    </td>
                    <td class="text-center">
                        <label class="switch" aria-label="${escapeHtml(cat.label)} In-App">
                            <input type="checkbox" data-channel="in_app" data-key="${escapeHtml(cat.key)}" ${cat.in_app ? 'checked' : ''}>
                            <span class="slider"></span>
                        </label>
                    </td>
                    <td class="text-center">
                        <label class="switch" aria-label="${escapeHtml(cat.label)} Email">
                            <input type="checkbox" data-channel="email" data-key="${escapeHtml(cat.key)}" ${cat.email ? 'checked' : ''}>
                            <span class="slider"></span>
                        </label>
                    </td>
                    <td class="text-center">
                        <span class="badge-status-pill badge-neutral" title="SMS provider unconfigured">Unavailable</span>
                    </td>
                </tr>
            `).join('');
        }

        const sound = prefs.sound || {};
        const soundToggle = document.getElementById('notifSoundToggle');
        const soundTone = document.getElementById('notifSoundTone');
        if (soundToggle) soundToggle.checked = sound.sound_enabled !== false;
        if (soundTone && sound.sound_tone) soundTone.value = sound.sound_tone;

        localStorage.setItem('monk_notif_sound_enabled', String(sound.sound_enabled !== false));
        if (sound.sound_tone) localStorage.setItem('monk_notif_sound_tone', String(sound.sound_tone));

        // Optional Org Defaults section
        const orgCard = document.getElementById('orgNotifDefaultsCard');
        if (orgCard) {
            const canManage = hasPermission('settings.manage');
            orgCard.hidden = !canManage;
            if (canManage && orgDefaults) {
                const l = document.getElementById('orgNotifLead');
                const c = document.getElementById('orgNotifConv');
                const q = document.getElementById('orgNotifQuota');
                if (l) l.checked = orgDefaults.lead_alerts !== false;
                if (c) c.checked = orgDefaults.conversation_alerts !== false;
                if (q) q.checked = orgDefaults.quota_alerts !== false;
            }
        }
    }

    async function loadNotificationPreferences() {
        try {
            const { res, data } = await apiFetch('/api/settings/notifications/preferences.php');
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load notification preferences.');
            }
            renderNotificationPreferences(data.preferences, data.organization_defaults);
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    function initNotificationsForm() {
        const btnPreview = document.getElementById('btnTestSound');
        if (btnPreview) {
            btnPreview.addEventListener('click', () => {
                const tone = (document.getElementById('notifSoundTone') && document.getElementById('notifSoundTone').value) || 'chime';
                if (typeof window.playNotificationSound === 'function') {
                    window.playNotificationSound(tone, true);
                }
            });
        }

        const form = document.getElementById('formNotificationsMatrix');
        const btnSave = document.getElementById('btnSaveNotifications');
        if (form) {
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const categories = {};
                document.querySelectorAll('#notifMatrixBody tr[data-notif-key]').forEach((row) => {
                    const key = row.dataset.notifKey;
                    const inApp = row.querySelector('input[data-channel="in_app"]');
                    const email = row.querySelector('input[data-channel="email"]');
                    categories[key] = {
                        in_app: Boolean(inApp && inApp.checked),
                        email: Boolean(email && email.checked),
                    };
                });

                const soundEnabled = Boolean(document.getElementById('notifSoundToggle')?.checked);
                const soundTone = document.getElementById('notifSoundTone')?.value || 'chime';

                setButtonLoading(btnSave, true, 'Saving...');
                try {
                    const { res, data } = await apiFetch('/api/settings/notifications/preferences.php', {
                        method: 'POST',
                        body: {
                            scope: 'user',
                            categories,
                            sound_enabled: soundEnabled,
                            sound_tone: soundTone,
                        },
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to save notification preferences.');
                    }
                    renderNotificationPreferences(data.preferences, state.orgSettings?.notification_preferences);
                    showToast('Notification preferences saved.', 'success');
                    showInlineStatus('notifStatusMsg', 'Preferences saved', true);
                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('notifStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btnSave, false);
                }
            });
        }

        const orgForm = document.getElementById('formOrgNotifDefaults');
        if (orgForm) {
            orgForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (!hasPermission('settings.manage')) return;
                try {
                    const { res, data } = await apiFetch('/api/settings/notifications/preferences.php', {
                        method: 'POST',
                        body: {
                            scope: 'organization',
                            lead_alerts: Boolean(document.getElementById('orgNotifLead')?.checked),
                            conversation_alerts: Boolean(document.getElementById('orgNotifConv')?.checked),
                            quota_alerts: Boolean(document.getElementById('orgNotifQuota')?.checked),
                        },
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to save workspace defaults.');
                    }
                    showToast('Workspace notification defaults updated.', 'success');
                    showInlineStatus('orgNotifStatusMsg', 'Defaults saved', true);
                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('orgNotifStatusMsg', err.message, false);
                }
            });
        }
    }

    async function loadShortcutsSummary() {
        if (!hasPermission('settings.view')) return;
        try {
            const { res, data } = await apiFetch('/api/settings/shortcuts-summary.php');
            if (!res.ok || !data || !data.success) return;
            const sum = data.summary || {};

            if (sum.subscription) {
                const plan = document.getElementById('modulePlanName');
                const status = document.getElementById('modulePlanStatus');
                if (plan) plan.textContent = sum.subscription.plan_name || 'Free';
                if (status) status.textContent = String(sum.subscription.status || 'Active').toUpperCase();
            }
            if (sum.team) {
                const tc = document.getElementById('moduleTeamCount');
                const count = Number(sum.team.total_members || 0);
                if (tc) tc.textContent = count === 1 ? '1 Member' : `${count} Members`;
            }
            if (sum.integrations) {
                const wc = document.getElementById('moduleWebhooksCount');
                const count = Number(sum.integrations.active_webhooks || 0);
                if (wc) wc.textContent = count === 1 ? '1 Active' : `${count} Active`;
            }
        } catch (_) {}
    }

    // Export shared helpers for settings-modules.js
    window.CustomerSettings = {
        state,
        hasPermission,
        escapeHtml,
        apiFetch,
        showToast,
        showInlineStatus,
        setButtonLoading,
        openConfirmDialog,
        renderPagination,
        formatDateTime,
        formatBytes,
        switchSection,
    };

    async function init() {
        initAriaValidationSync();
        initNavigationAndSearch();

        const ok = await loadSession();
        if (!ok) return;

        initProfileForms();
        initPasswordForm();
        initOrganizationForm();
        initNotificationsForm();

        if (state.modules.init) {
            state.modules.init();
        }

        await Promise.all([
            loadProfile(),
            loadOrganizationSettings(),
            loadNotificationPreferences(),
            loadShortcutsSummary(),
        ]);

        // Load deferred section if URL hash opened directly on it
        onSectionActivated(state.activeSection);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
