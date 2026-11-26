/**
 * Monk IT X AI Platform — Marketing Website Authentication & Profile Dropdown
 *
 * Responsibilities:
 * 1. Checks for an active customer session via /api/auth/session.php.
 * 2. If anonymous: Preserves existing "Log In" / "Sign Up Free" buttons unchanged.
 * 3. If authenticated: Replaces static buttons with a responsive customer profile dropdown
 *    displaying customer name, email, organization, active plan, subscription status,
 *    next renewal date, direct "Go to Dashboard" navigation, and secure CSRF-protected Logout.
 * 4. Extends mobile navigation drawer with a dedicated authenticated profile card.
 *
 * Security:
 * - Never stores secrets or session IDs in localStorage or sessionStorage.
 * - Always sends X-CSRF-Token on logout.
 * - Gracefully handles session expiration and network failures.
 */

(() => {
    'use strict';

    if (window.__marketingAuthMounted) {
        return;
    }
    window.__marketingAuthMounted = true;

    let activeSession = null;
    let activeEntitlements = null;
    let authResolved = false;
    let entitlementsError = false;
    let resolveAuthReady = null;
    let authReadyPromise = new Promise((resolve) => {
        resolveAuthReady = resolve;
    });
    let isMenuOpen = false;
    let documentEventsBound = false;

    /**
     * Escape HTML entities to prevent XSS
     */
    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    /**
     * Extract up to 2 uppercase initials from a name or email
     */
    function getInitials(name, email) {
        if (typeof name === 'string' && name.trim()) {
            const parts = name.trim().split(/\s+/).filter(Boolean);
            if (parts.length >= 2) {
                return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
            }
            if (parts.length === 1 && parts[0].length >= 2) {
                return parts[0].substring(0, 2).toUpperCase();
            }
            if (parts.length === 1) {
                return parts[0][0].toUpperCase();
            }
        }
        if (typeof email === 'string' && email.trim()) {
            return email.trim().substring(0, 2).toUpperCase();
        }
        return 'US';
    }

    /**
     * Extract short first name for header display
     */
    function getShortName(fullName) {
        if (!fullName || typeof fullName !== 'string') return 'Account';
        const parts = fullName.trim().split(/\s+/);
        return parts[0] || 'Account';
    }

    /**
     * Format a date string into readable text (e.g. "Nov 30, 2026")
     */
    function formatDisplayDate(dateStr) {
        if (!dateStr) return null;
        try {
            const d = new Date(dateStr.replace(' ', 'T'));
            if (isNaN(d.getTime())) return null;
            return d.toLocaleDateString('en-US', {
                month: 'short',
                day: 'numeric',
                year: 'numeric'
            });
        } catch (_) {
            return null;
        }
    }

    /**
     * Close mobile navigation drawer if open
     */
    function closeMobileNav() {
        const navLinks = document.getElementById('navLinks');
        const toggleBtn = document.getElementById('mobileMenuBtn');
        const backdrop = document.getElementById('mobileMenuBackdrop');
        if (navLinks && navLinks.classList.contains('mobile-open')) {
            navLinks.classList.remove('mobile-open');
        }
        if (toggleBtn && toggleBtn.classList.contains('active')) {
            toggleBtn.classList.remove('active');
        }
        if (backdrop && backdrop.classList.contains('active')) {
            backdrop.classList.remove('active');
        }
        document.body.classList.remove('nav-locked');
    }

    /**
     * Main Entry Point: Check session and conditionally render profile
     */
    async function initMarketingAuth() {
        const ctaGroup = document.querySelector('.header-cta-group');
        if (!ctaGroup) {
            return;
        }

        // Store a reference to the original CTA markup for clean reversion on logout
        if (!ctaGroup.__originalHtml) {
            ctaGroup.__originalHtml = ctaGroup.innerHTML;
        }

        // Reset ready tracking if re-initialized
        authResolved = false;
        entitlementsError = false;
        activeSession = null;
        activeEntitlements = null;
        authReadyPromise = new Promise((resolve) => {
            resolveAuthReady = resolve;
        });

        try {
            // 1. Check customer session (credentials: same-origin sends session cookie)
            const sessionRes = await fetch('/api/auth/session.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json'
                }
            });

            // 401 Unauthorized or non-200 -> Visitor is anonymous
            if (!sessionRes.ok) {
                return;
            }

            const sessionData = await sessionRes.json();
            if (!sessionData || !sessionData.authenticated || !sessionData.user) {
                return;
            }

            activeSession = sessionData;

            // 2. Fetch subscription entitlements for current plan and billing cycle
            try {
                const entRes = await fetch('/api/billing/entitlements.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json'
                    }
                });
                if (entRes.ok) {
                    const entData = await entRes.json();
                    if (entData && entData.success && entData.data) {
                        activeEntitlements = entData.data;
                        entitlementsError = false;
                    } else {
                        entitlementsError = true;
                    }
                } else {
                    entitlementsError = true;
                }
            } catch (entErr) {
                entitlementsError = true;
                console.warn('Entitlements check deferred:', entErr);
            }

            // 3. Render the customer profile dropdown in desktop header and mobile drawer
            renderAuthenticatedHeader(ctaGroup);
            renderAuthenticatedMobileDrawer();
        } catch (err) {
            // Network errors or unexpected failure: Fail-open to anonymous header view
            console.warn('Marketing session check:', err);
        } finally {
            authResolved = true;
            if (typeof resolveAuthReady === 'function') {
                resolveAuthReady({
                    session: activeSession,
                    entitlements: activeEntitlements,
                    entitlementsError
                });
            }

            // Always synchronize dynamic pricing CTAs once auth/entitlements state resolves (logged in or out)
            if (typeof window.renderDynamicPricing === 'function') {
                window.renderDynamicPricing();
            }
        }
    }

    /**
     * Render or update Customer Profile Dropdown in Header
     */
    function renderAuthenticatedHeader(ctaGroup) {
        const user = activeSession.user || {};
        const org = activeSession.organization || {};
        const role = activeSession.role || {};

        const fullName = user.name || 'Customer';
        const shortName = getShortName(fullName);
        const email = user.email || '';
        const orgName = org.name || 'Workspace';
        const initials = getInitials(fullName, email);

        // Resolve plan and subscription details
        let hasActivePlan = false;
        let planName = 'No Active Plan';
        let status = 'no_plan';
        let periodEnd = null;

        if (activeEntitlements) {
            hasActivePlan = Boolean(activeEntitlements.has_active_plan);
            if (activeEntitlements.subscription) {
                status = (activeEntitlements.subscription.status || 'no_plan').toLowerCase();
                periodEnd = activeEntitlements.subscription.current_period_end;
            }
            if (activeEntitlements.plan && activeEntitlements.plan.name && status !== 'no_plan') {
                planName = `${activeEntitlements.plan.name} Plan`;
                hasActivePlan = true;
            } else if (activeEntitlements.subscription && activeEntitlements.subscription.plan_name && status !== 'no_plan') {
                planName = `${activeEntitlements.subscription.plan_name} Plan`;
            }
        }

        const formattedPeriod = formatDisplayDate(periodEnd);
        let statusClass = 'none';
        let statusLabel = 'No Plan';

        if (status === 'trialing' || status === 'trial') {
            statusClass = 'trialing';
            statusLabel = '3-Day Trial';
            if (planName === 'No Active Plan') {
                planName = 'Free Plan';
            }
            hasActivePlan = true;
        } else if (status === 'active' && hasActivePlan) {
            statusClass = 'active';
            statusLabel = 'Active';
        } else if (status === 'past_due' || status === 'canceled') {
            statusClass = 'warning';
            statusLabel = status === 'past_due' ? 'Past Due' : 'Canceled';
        } else if (status === 'suspended') {
            statusClass = 'danger';
            statusLabel = 'Suspended';
        } else if (status === 'expired') {
            statusClass = 'danger';
            statusLabel = 'Expired';
        } else {
            statusClass = 'none';
            statusLabel = 'No Plan';
            planName = 'No Active Plan';
            hasActivePlan = false;
        }

        let periodHtml = '';
        if (status === 'trialing' || status === 'trial') {
            const hoursRemaining = activeEntitlements && activeEntitlements.trial ? activeEntitlements.trial.hours_remaining : 0;
            periodHtml = `<div class="dropdown-period-text">Trial active &bull; <strong>${hoursRemaining}h remaining</strong></div>`;
        } else if (formattedPeriod && (status === 'active' || status === 'past_due')) {
            periodHtml = `<div class="dropdown-period-text">Next billing: <strong>${escapeHtml(formattedPeriod)}</strong></div>`;
        } else if (!hasActivePlan || status === 'no_plan') {
            periodHtml = `<div class="dropdown-period-text">No active subscription &bull; Choose a plan to start</div>`;
        } else {
            periodHtml = `<div class="dropdown-period-text">Subscription inactive</div>`;
        }

        // Check operational status
        const sub = activeEntitlements && activeEntitlements.subscription ? activeEntitlements.subscription : null;
        const isOperational = sub ? Boolean(sub.is_operational) : false;
        const subStatus = sub ? String(sub.status || 'no_plan').toLowerCase() : 'no_plan';

        let dashBtnLabel = 'Go to Dashboard';
        let dashBtnHref = '/dashboard/';

        if (!isOperational) {
            dashBtnHref = '/dashboard/billing/?reason=expired';
            if (subStatus === 'expired' || subStatus === 'past_due' || subStatus === 'canceled' || (sub && sub.plan_id && subStatus !== 'no_plan')) {
                dashBtnLabel = 'Renew Subscription \u2192';
            } else {
                dashBtnLabel = 'Select Plan \u2192';
            }
        }

        // Check if marketingUserMenu already exists (Idempotent update)
        const existingMenu = document.getElementById('marketingUserMenu');
        if (existingMenu) {
            const headerAvatar = existingMenu.querySelector('.marketing-profile-btn .user-avatar-badge');
            if (headerAvatar) {
                headerAvatar.innerHTML = `${escapeHtml(initials)}<span class="user-status-dot" aria-hidden="true"></span>`;
            }
            const nameText = existingMenu.querySelector('.user-name-text');
            if (nameText) nameText.textContent = shortName;

            const dropdownAvatar = existingMenu.querySelector('.dropdown-avatar-badge');
            if (dropdownAvatar) dropdownAvatar.textContent = initials;

            const userName = existingMenu.querySelector('.dropdown-user-name');
            if (userName) userName.textContent = fullName;

            const userEmail = existingMenu.querySelector('.dropdown-user-email');
            if (userEmail) userEmail.textContent = email;

            const orgEl = existingMenu.querySelector('.dropdown-org-name');
            if (orgEl) orgEl.textContent = orgName;

            const planBadge = existingMenu.querySelector('.dropdown-plan-badge');
            if (planBadge) {
                planBadge.className = `dropdown-plan-badge ${!hasActivePlan ? 'no-plan' : ''}`;
                planBadge.textContent = planName;
            }

            const statusPill = existingMenu.querySelector('.dropdown-status-pill');
            if (statusPill) {
                statusPill.className = `dropdown-status-pill status-${statusClass}`;
                statusPill.textContent = statusLabel;
            }

            const periodWrap = existingMenu.querySelector('.dropdown-period-text');
            if (periodWrap) {
                periodWrap.outerHTML = periodHtml;
            } else {
                const planCard = existingMenu.querySelector('.dropdown-plan-card');
                if (planCard) {
                    planCard.insertAdjacentHTML('beforeend', periodHtml);
                }
            }

            const dashBtn = existingMenu.querySelector('#dropdownGoToDashboard');
            if (dashBtn) {
                dashBtn.href = dashBtnHref;
                const dashSpan = dashBtn.querySelector('span');
                if (dashSpan) {
                    dashSpan.textContent = isOperational ? 'Go to Dashboard' : dashBtnLabel;
                }
                const arrowSvg = dashBtn.querySelector('.arrow-right');
                if (arrowSvg) {
                    arrowSvg.style.display = isOperational ? '' : 'none';
                }
            }
            return;
        }

        // Save anonymous buttons HTML for clean logout restoration
        if (!ctaGroup.__originalButtonsHtml) {
            const anonButtons = ctaGroup.querySelectorAll('a.btn-text, a.btn-primary');
            if (anonButtons.length > 0) {
                ctaGroup.__originalButtonsHtml = Array.from(anonButtons).map(b => b.outerHTML).join('');
            }
        }

        // Remove anonymous buttons (Log In / Sign Up Free)
        ctaGroup.querySelectorAll('a.btn-text, a.btn-primary').forEach(el => el.remove());

        // Construct profile dropdown markup
        const userMenuHtml = `
            <div class="marketing-user-menu" id="marketingUserMenu">
                <button type="button" class="marketing-profile-btn" id="marketingProfileBtn" aria-expanded="false" aria-haspopup="true" aria-label="Customer profile menu">
                    <span class="user-avatar-badge">${escapeHtml(initials)}<span class="user-status-dot" aria-hidden="true"></span></span>
                    <span class="user-name-text">${escapeHtml(shortName)}</span>
                    <svg class="chevron-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="6 9 12 15 18 9"></polyline>
                    </svg>
                </button>

                <div class="marketing-profile-dropdown" id="marketingProfileDropdown" role="menu" aria-hidden="true">
                    <!-- User Header -->
                    <div class="dropdown-user-header">
                        <div class="dropdown-avatar-wrap">
                            <span class="dropdown-avatar-badge">${escapeHtml(initials)}</span>
                            <div class="dropdown-user-details">
                                <div class="dropdown-user-name">${escapeHtml(fullName)}</div>
                                <div class="dropdown-user-email">${escapeHtml(email)}</div>
                                <div class="dropdown-org-name">${escapeHtml(orgName)}</div>
                            </div>
                        </div>
                    </div>

                    <!-- Subscription Details -->
                    <div class="dropdown-plan-card">
                        <div class="dropdown-plan-row">
                            <span class="dropdown-plan-badge ${!hasActivePlan ? 'no-plan' : ''}">${escapeHtml(planName)}</span>
                            <span class="dropdown-status-pill status-${statusClass}">${escapeHtml(statusLabel)}</span>
                        </div>
                        ${periodHtml}
                    </div>

                    <div class="dropdown-divider"></div>

                    <!-- Actions -->
                    <div class="dropdown-actions">
                        <a href="${escapeHtml(dashBtnHref)}" class="dropdown-btn-dashboard" id="dropdownGoToDashboard">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>
                            </svg>
                            <span>${escapeHtml(isOperational ? 'Go to Dashboard' : dashBtnLabel)}</span>
                            ${isOperational ? `
                            <svg class="arrow-right" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <line x1="5" y1="12" x2="19" y2="12"></line>
                                <polyline points="12 5 19 12 12 19"></polyline>
                            </svg>
                            ` : ''}
                        </a>

                        <button type="button" class="dropdown-btn-logout" id="dropdownLogoutBtn">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
                            </svg>
                            <span>Sign Out</span>
                        </button>
                    </div>
                </div>
            </div>
        `;

        // Insert marketingUserMenu before mobileMenuBtn so mobileMenuBtn is never replaced or cloned
        const temp = document.createElement('div');
        temp.innerHTML = userMenuHtml.trim();
        const userMenuEl = temp.firstElementChild;

        const mobileMenuBtn = ctaGroup.querySelector('#mobileMenuBtn');
        if (mobileMenuBtn) {
            ctaGroup.insertBefore(userMenuEl, mobileMenuBtn);
        } else {
            ctaGroup.appendChild(userMenuEl);
        }

        bindDropdownEvents();
    }

    /**
     * Render or update Authenticated Card inside Mobile Drawer
     */
    function renderAuthenticatedMobileDrawer() {
        const navLinks = document.getElementById('navLinks');
        if (!navLinks) return;

        const user = activeSession.user || {};
        const org = activeSession.organization || {};
        const fullName = user.name || 'Customer';
        const email = user.email || '';
        const initials = getInitials(fullName, email);

        let hasActivePlan = false;
        let planName = 'No Active Plan';
        if (activeEntitlements) {
            hasActivePlan = Boolean(activeEntitlements.has_active_plan);
            const status = (activeEntitlements.subscription && activeEntitlements.subscription.status ? activeEntitlements.subscription.status : 'no_plan').toLowerCase();
            if (activeEntitlements.plan && activeEntitlements.plan.name && status !== 'no_plan') {
                planName = `${activeEntitlements.plan.name} Plan`;
                hasActivePlan = true;
            } else if (activeEntitlements.subscription && activeEntitlements.subscription.plan_name && status !== 'no_plan') {
                planName = `${activeEntitlements.subscription.plan_name} Plan`;
            } else if (status === 'trialing' || status === 'trial') {
                planName = 'Free Plan (Trial)';
                hasActivePlan = true;
            }
        }

        const sub = activeEntitlements && activeEntitlements.subscription ? activeEntitlements.subscription : null;
        const isOperational = sub ? Boolean(sub.is_operational) : false;
        const subStatus = sub ? String(sub.status || 'no_plan').toLowerCase() : 'no_plan';

        let dashBtnLabel = 'Go to Dashboard';
        let dashBtnHref = '/dashboard/';

        if (!isOperational) {
            dashBtnHref = '/dashboard/billing/?reason=expired';
            if (subStatus === 'expired' || subStatus === 'past_due' || subStatus === 'canceled' || (sub && sub.plan_id && subStatus !== 'no_plan')) {
                dashBtnLabel = 'Renew Subscription \u2192';
            } else {
                dashBtnLabel = 'Select Plan \u2192';
            }
        }

        // If mobile-auth-card already exists, update in place
        let mobileCard = navLinks.querySelector('.mobile-auth-card');
        if (mobileCard) {
            const avatar = mobileCard.querySelector('.user-avatar-badge');
            if (avatar) avatar.textContent = initials;
            const nameEl = mobileCard.querySelector('.mobile-user-name');
            if (nameEl) nameEl.textContent = fullName;
            const emailEl = mobileCard.querySelector('.mobile-user-email');
            if (emailEl) emailEl.textContent = email;
            const planBadge = mobileCard.querySelector('.mobile-plan-badge');
            if (planBadge) {
                planBadge.className = `mobile-plan-badge ${!hasActivePlan ? 'no-plan' : ''}`;
                planBadge.textContent = planName;
            }
            const dashBtn = mobileCard.querySelector('.mobile-dash-btn');
            if (dashBtn) {
                dashBtn.href = dashBtnHref;
                dashBtn.textContent = isOperational ? 'Go to Dashboard \u2192' : dashBtnLabel;
            }
            return;
        }

        mobileCard = document.createElement('div');
        mobileCard.className = 'mobile-auth-card';
        mobileCard.innerHTML = `
            <div class="mobile-user-row">
                <span class="user-avatar-badge">${escapeHtml(initials)}</span>
                <div class="mobile-user-meta">
                    <div class="mobile-user-name">${escapeHtml(fullName)}</div>
                    <div class="mobile-user-email">${escapeHtml(email)}</div>
                    <span class="mobile-plan-badge ${!hasActivePlan ? 'no-plan' : ''}">${escapeHtml(planName)}</span>
                </div>
            </div>
            <div class="mobile-auth-actions">
                <a href="${escapeHtml(dashBtnHref)}" class="btn btn-primary btn-sm mobile-dash-btn">${escapeHtml(isOperational ? 'Go to Dashboard \u2192' : dashBtnLabel)}</a>
                <button type="button" class="btn btn-outline btn-sm mobile-logout-btn" id="mobileLogoutBtn">Sign Out</button>
            </div>
        `;

        navLinks.prepend(mobileCard);

        const mobileLogoutBtn = mobileCard.querySelector('#mobileLogoutBtn');
        if (mobileLogoutBtn && !mobileLogoutBtn.__hasLogoutListener) {
            mobileLogoutBtn.__hasLogoutListener = true;
            mobileLogoutBtn.addEventListener('click', handleLogout);
        }

        const dashBtn = mobileCard.querySelector('.mobile-dash-btn');
        if (dashBtn && !dashBtn.__hasCloseListener) {
            dashBtn.__hasCloseListener = true;
            dashBtn.addEventListener('click', () => {
                closeMobileNav();
            });
        }
    }

    /**
     * Bind Dropdown Interaction Events (Toggle, Click Outside, Keyboard Esc)
     */
    function bindDropdownEvents() {
        const profileBtn = document.getElementById('marketingProfileBtn');
        const dropdown = document.getElementById('marketingProfileDropdown');
        const logoutBtn = document.getElementById('dropdownLogoutBtn');
        const userMenu = document.getElementById('marketingUserMenu');

        if (!profileBtn || !dropdown || !userMenu) return;

        // Toggle dropdown open/close (bound once per button)
        if (!profileBtn.__hasProfileListener) {
            profileBtn.__hasProfileListener = true;
            profileBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                toggleDropdown();
            });
        }

        // Logout action (bound once per button)
        if (logoutBtn && !logoutBtn.__hasLogoutListener) {
            logoutBtn.__hasLogoutListener = true;
            logoutBtn.addEventListener('click', handleLogout);
        }

        // Close dropdown when mobile hamburger is tapped
        const mobileMenuBtn = document.getElementById('mobileMenuBtn');
        if (mobileMenuBtn && !mobileMenuBtn.__hasProfileCloseListener) {
            mobileMenuBtn.__hasProfileCloseListener = true;
            mobileMenuBtn.addEventListener('click', () => {
                if (isMenuOpen) {
                    closeDropdown();
                }
            });
        }

        // Global document listeners (bound only once across lifecycles)
        if (!documentEventsBound) {
            documentEventsBound = true;

            // Close on clicking outside
            document.addEventListener('click', (e) => {
                const currentMenu = document.getElementById('marketingUserMenu');
                if (isMenuOpen && currentMenu && !currentMenu.contains(e.target)) {
                    closeDropdown();
                }
            });

            // Close on escape key
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && isMenuOpen) {
                    closeDropdown();
                    const currentBtn = document.getElementById('marketingProfileBtn');
                    if (currentBtn) currentBtn.focus();
                }
            });
        }
    }

    function toggleDropdown() {
        if (isMenuOpen) {
            closeDropdown();
        } else {
            openDropdown();
        }
    }

    function openDropdown() {
        const profileBtn = document.getElementById('marketingProfileBtn');
        const dropdown = document.getElementById('marketingProfileDropdown');
        if (!profileBtn || !dropdown) return;

        // Close mobile drawer if open
        closeMobileNav();

        isMenuOpen = true;
        profileBtn.setAttribute('aria-expanded', 'true');
        dropdown.setAttribute('aria-hidden', 'false');
        dropdown.classList.add('open');
        profileBtn.classList.add('active');
    }

    function closeDropdown() {
        const profileBtn = document.getElementById('marketingProfileBtn');
        const dropdown = document.getElementById('marketingProfileDropdown');
        if (!profileBtn || !dropdown) return;

        isMenuOpen = false;
        profileBtn.setAttribute('aria-expanded', 'false');
        dropdown.setAttribute('aria-hidden', 'true');
        dropdown.classList.remove('open');
        profileBtn.classList.remove('active');
    }

    /**
     * Handle Customer Logout via Existing /api/auth/logout.php API
     */
    async function handleLogout(e) {
        if (e && e.preventDefault) e.preventDefault();

        const logoutBtn = document.getElementById('dropdownLogoutBtn');
        const mobileLogoutBtn = document.getElementById('mobileLogoutBtn');

        if (logoutBtn) {
            logoutBtn.disabled = true;
            logoutBtn.innerHTML = '<span>Signing out...</span>';
        }
        if (mobileLogoutBtn) {
            mobileLogoutBtn.disabled = true;
            mobileLogoutBtn.textContent = 'Signing out...';
        }

        const csrfToken = activeSession ? activeSession.csrf_token : '';

        try {
            await fetch('/api/auth/logout.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                }
            });

            // Revert state regardless of response status
            activeSession = null;
            activeEntitlements = null;
            entitlementsError = false;
            authResolved = true;
            window.__saasSession = null;
            window.__saasSessionPromise = null;
            window.__cachedEntitlements = null;
            window.__entitlementsPromise = null;
            closeDropdown();
            closeMobileNav();

            try {
                if (window.firebase && typeof window.firebase.auth === 'function') {
                    await window.firebase.auth().signOut();
                }
            } catch (_) {}

            // Remove #marketingUserMenu
            const userMenu = document.getElementById('marketingUserMenu');
            if (userMenu) {
                userMenu.remove();
            }

            // Restore anonymous CTA buttons before #mobileMenuBtn
            const ctaGroup = document.querySelector('.header-cta-group');
            if (ctaGroup) {
                const mobileMenuBtn = ctaGroup.querySelector('#mobileMenuBtn');
                if (ctaGroup.__originalButtonsHtml) {
                    const temp = document.createElement('div');
                    temp.innerHTML = ctaGroup.__originalButtonsHtml;
                    while (temp.firstChild) {
                        if (mobileMenuBtn) {
                            ctaGroup.insertBefore(temp.firstChild, mobileMenuBtn);
                        } else {
                            ctaGroup.appendChild(temp.firstChild);
                        }
                    }
                } else if (ctaGroup.__originalHtml) {
                    ctaGroup.innerHTML = ctaGroup.__originalHtml;
                }
            }

            // Remove mobile auth card from drawer
            const mobileCard = document.querySelector('.mobile-auth-card');
            if (mobileCard) {
                mobileCard.remove();
            }

            // If not currently on the homepage, replace history with homepage; otherwise immediately refresh pricing buttons
            if (window.location.pathname !== '/' && window.location.pathname !== '/index.html') {
                window.location.replace('/');
            } else if (typeof window.refreshMarketingPricing === 'function') {
                await window.refreshMarketingPricing();
            } else if (typeof window.renderDynamicPricing === 'function') {
                window.renderDynamicPricing();
            }
        } catch (err) {
            console.error('Logout error:', err);
            // On unexpected network error, replace page to ensure clean server state
            window.location.replace('/');
        }
    }

    function resetMarketingHeaderToAnonymous() {
        const userMenu = document.getElementById('marketingUserMenu');
        if (userMenu) userMenu.remove();
        const mobileCard = document.querySelector('.mobile-auth-card');
        if (mobileCard) mobileCard.remove();
        const ctaGroup = document.querySelector('.header-cta-group');
        if (ctaGroup && ctaGroup.__originalButtonsHtml && !ctaGroup.querySelector('.btn')) {
            const mobileMenuBtn = ctaGroup.querySelector('#mobileMenuBtn');
            const temp = document.createElement('div');
            temp.innerHTML = ctaGroup.__originalButtonsHtml;
            while (temp.firstChild) {
                if (mobileMenuBtn) {
                    ctaGroup.insertBefore(temp.firstChild, mobileMenuBtn);
                } else {
                    ctaGroup.appendChild(temp.firstChild);
                }
            }
        }
    }

    // Revalidate marketing auth state when restored from BFCache / Back-Forward navigation
    window.addEventListener('pageshow', (event) => {
        const navEntry = (typeof performance !== 'undefined' && performance.getEntriesByType)
            ? performance.getEntriesByType('navigation')[0]
            : null;
        if (event.persisted || (navEntry && navEntry.type === 'back_forward')) {
            resetMarketingHeaderToAnonymous();
            initMarketingAuth();
        }
    });

    // Auto-initialize once DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initMarketingAuth);
    } else {
        initMarketingAuth();
    }

    // Expose helpers globally for synchronization & testing
    window.__marketingAuth = {
        init: initMarketingAuth,
        refresh: initMarketingAuth,
        logout: handleLogout,
        getSession: () => activeSession,
        getEntitlements: () => activeEntitlements,
        isAuthResolved: () => authResolved,
        hasEntitlementsError: () => entitlementsError,
        waitUntilReady: () => authReadyPromise
    };
})();

