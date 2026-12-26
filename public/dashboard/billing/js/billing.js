(() => {
    'use strict';

    let currentOverview = null;
    let allPlans = [];
    let isYearly = false;
    let pendingCheckoutPlan = null;
    let csrfToken = '';
    let activeOrderId = null;
    let lastAttemptedPlan = null;
    let lastAttemptedYearly = false;
    let isSelectingPlan = false;
    let isCreatingOrder = false;

    // Elements
    const gatewayNoticeBanner = document.getElementById('gatewayNoticeBanner');
    const sandboxModeBanner = document.getElementById('sandboxModeBanner');
    const trialNoticeBanner = document.getElementById('trialNoticeBanner');
    const paymentStatusBanner = document.getElementById('paymentStatusBanner');
    const currentPlanPill = document.getElementById('currentPlanPill');
    const subscriptionStatusBadge = document.getElementById('subscriptionStatusBadge');
    const cancelPendingBadge = document.getElementById('cancelPendingBadge');
    const currentPlanName = document.getElementById('currentPlanName');
    const currentPlanDesc = document.getElementById('currentPlanDesc');
    const currentPlanCycle = document.getElementById('currentPlanCycle');
    const currentPeriodEnd = document.getElementById('currentPeriodEnd');
    const currentAutoRenew = document.getElementById('currentAutoRenew');
    const btnCancelSubscription = document.getElementById('btnCancelSubscription');
    const btnReactivateSubscription = document.getElementById('btnReactivateSubscription');
    const btnChangePlan = document.getElementById('btnChangePlan');
    const btnScrollToPlans = document.getElementById('btnScrollToPlans');

    // Quota Elements
    const valMessagesUsed = document.getElementById('valMessagesUsed');
    const valMessagesLimit = document.getElementById('valMessagesLimit');
    const barMessages = document.getElementById('barMessages');
    const pctMessages = document.getElementById('pctMessages');

    const valAgentsUsed = document.getElementById('valAgentsUsed');
    const valAgentsLimit = document.getElementById('valAgentsLimit');
    const barAgents = document.getElementById('barAgents');
    const pctAgents = document.getElementById('pctAgents');

    const valTeamUsed = document.getElementById('valTeamUsed');
    const valTeamLimit = document.getElementById('valTeamLimit');
    const barTeam = document.getElementById('barTeam');
    const pctTeam = document.getElementById('pctTeam');

    const valStorageUsed = document.getElementById('valStorageUsed');
    const valStorageLimit = document.getElementById('valStorageLimit');
    const barStorage = document.getElementById('barStorage');
    const pctStorage = document.getElementById('pctStorage');

    // Pricing & Cycle Elements
    const cycleToggle = document.getElementById('cycleToggle');
    const labelMonthly = document.getElementById('labelMonthly');
    const labelYearly = document.getElementById('labelYearly');
    const pricingGrid = document.getElementById('pricingGrid');

    // Workspace Lock Banner & Mandatory Billing Modal Elements
    const workspaceLockBanner = document.getElementById('workspaceLockBanner');
    const btnLockBannerChoosePlan = document.getElementById('btnLockBannerChoosePlan');
    const mandatoryBillingModal = document.getElementById('mandatoryBillingModal');
    const mandatoryModalHeading = document.getElementById('mandatoryModalHeading');
    const mandatoryModalDesc = document.getElementById('mandatoryModalDesc');
    const mandatoryCycleToggle = document.getElementById('mandatoryCycleToggle');
    const mandatoryLabelMonthly = document.getElementById('mandatoryLabelMonthly');
    const mandatoryLabelYearly = document.getElementById('mandatoryLabelYearly');
    const mandatoryModalAlert = document.getElementById('mandatoryModalAlert');
    const mandatoryPlansGrid = document.getElementById('mandatoryPlansGrid');
    const mandatoryInvoicesSection = document.getElementById('mandatoryInvoicesSection');
    const mandatoryInvoicesBody = document.getElementById('mandatoryInvoicesBody');
    const btnMandatoryViewInvoices = document.getElementById('btnMandatoryViewInvoices');
    const btnBackToMandatoryPlans = document.getElementById('btnBackToMandatoryPlans');

    // Table & History Elements
    const paymentHistoryBody = document.getElementById('paymentHistoryBody');

    // Modals
    const checkoutModal = document.getElementById('checkoutModal');
    const btnCloseCheckoutModal = document.getElementById('btnCloseCheckoutModal');
    const btnCancelCheckout = document.getElementById('btnCancelCheckout');
    const btnProceedRazorpay = document.getElementById('btnProceedRazorpay');
    const btnProceedText = document.getElementById('btnProceedText');
    const checkoutPlanName = document.getElementById('checkoutPlanName');
    const checkoutPlanDesc = document.getElementById('checkoutPlanDesc');
    const checkoutCycleVal = document.getElementById('checkoutCycleVal');
    const checkoutAmountVal = document.getElementById('checkoutAmountVal');
    const checkoutTaxVal = document.getElementById('checkoutTaxVal');
    const checkoutTotalVal = document.getElementById('checkoutTotalVal');
    const checkoutModalError = document.getElementById('checkoutModalError');

    const cancelSubModal = document.getElementById('cancelSubModal');
    const btnCloseCancelModal = document.getElementById('btnCloseCancelModal');
    const btnKeepSubscription = document.getElementById('btnKeepSubscription');
    const btnConfirmCancelSub = document.getElementById('btnConfirmCancelSub');
    const cancelPeriodEndDate = document.getElementById('cancelPeriodEndDate');

    let userNameEl = document.getElementById('userName');
    let logoutBtn = document.getElementById('logoutButton');

    // Init Page
    async function init() {
        if (window.__topbarReadyPromise) {
            await window.__topbarReadyPromise;
        }
        userNameEl = document.getElementById('userName');
        logoutBtn = document.getElementById('logoutButton');
        await initSession();
        setupEventListeners();
        await loadOverview();
        await loadPaymentHistory();
        await handleUrlCheckoutParams();
    }

    async function initSession() {
        try {
            const data = typeof window.__getSaasSession === 'function' 
                ? await window.__getSaasSession() 
                : await fetch('/api/auth/session.php', { credentials: 'same-origin', cache: 'no-store' }).then(r => r.json());
            if (!data || !data.success || data.authenticated === false) {
                window.location.replace('/login/');
                return;
            }
            csrfToken = data.csrf_token || '';
            if (userNameEl && data.user) {
                userNameEl.textContent = data.user.name || data.user.email || 'Account';
            }
            const userAvatarEl = document.getElementById('userAvatar');
            if (userAvatarEl && typeof window.getInitials === 'function') {
                userAvatarEl.textContent = window.getInitials(data.user.name || data.user.email || 'Account');
            }
        } catch (e) {
            console.error('Session error', e);
            window.location.replace('/login/');
        }
    }

    function setupEventListeners() {
        if (logoutBtn && !logoutBtn.dataset.boundLogout) {
            logoutBtn.dataset.boundLogout = 'true';
            logoutBtn.addEventListener('click', async () => {
                if (typeof window.__saasPerformLogout === 'function') {
                    return window.__saasPerformLogout('/');
                }
                try {
                    await fetch('/api/auth/logout.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'X-CSRF-Token': csrfToken }
                    });
                } catch (_) {}
                window.location.replace('/');
            });
        }

        if (cycleToggle) {
            cycleToggle.addEventListener('change', () => {
                isYearly = cycleToggle.checked;
                syncCycleToggles();
                renderPlanCards();
                renderMandatoryPlanCards();
            });
        }

        if (mandatoryCycleToggle) {
            mandatoryCycleToggle.addEventListener('change', () => {
                isYearly = mandatoryCycleToggle.checked;
                syncCycleToggles();
                renderPlanCards();
                renderMandatoryPlanCards();
            });
        }

        if (btnLockBannerChoosePlan) {
            btnLockBannerChoosePlan.addEventListener('click', () => {
                const sub = currentOverview ? currentOverview.subscription : null;
                showMandatoryBillingPopup(sub);
            });
        }

        if (btnMandatoryViewInvoices) {
            btnMandatoryViewInvoices.addEventListener('click', () => {
                toggleMandatoryInvoices(true);
            });
        }

        if (btnBackToMandatoryPlans) {
            btnBackToMandatoryPlans.addEventListener('click', () => {
                toggleMandatoryInvoices(false);
            });
        }

        // Prevent outside-click dismissal of mandatory modal
        if (mandatoryBillingModal) {
            mandatoryBillingModal.addEventListener('click', (e) => {
                if (e.target === mandatoryBillingModal) {
                    e.stopPropagation();
                }
            });
        }

        // Prevent Escape-key dismissal of mandatory billing modal
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                if (checkoutModal && checkoutModal.style.display !== 'none') {
                    closeCheckoutModal();
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
                if (isMandatoryModalActive()) {
                    e.preventDefault();
                    e.stopPropagation();
                }
            }
        }, true);

        if (btnScrollToPlans) {
            btnScrollToPlans.addEventListener('click', () => {
                const plansSec = document.getElementById('plansSection');
                if (plansSec) plansSec.scrollIntoView({ behavior: 'smooth' });
            });
        }

        if (btnChangePlan) {
            btnChangePlan.addEventListener('click', () => {
                const plansSec = document.getElementById('plansSection');
                if (plansSec) plansSec.scrollIntoView({ behavior: 'smooth' });
            });
        }

        // Checkout Modal buttons
        if (btnCloseCheckoutModal) btnCloseCheckoutModal.addEventListener('click', closeCheckoutModal);
        if (btnCancelCheckout) btnCancelCheckout.addEventListener('click', closeCheckoutModal);
        if (btnProceedRazorpay) btnProceedRazorpay.addEventListener('click', handleProceedRazorpay);

        // Cancel Subscription Modal buttons
        if (btnCancelSubscription) {
            btnCancelSubscription.addEventListener('click', () => {
                if (currentOverview && currentOverview.subscription) {
                    const dt = new Date(currentOverview.subscription.current_period_end);
                    cancelPeriodEndDate.textContent = dt.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
                }
                cancelSubModal.style.display = 'flex';
            });
        }
        if (btnCloseCancelModal) btnCloseCancelModal.addEventListener('click', () => cancelSubModal.style.display = 'none');
        if (btnKeepSubscription) btnKeepSubscription.addEventListener('click', () => cancelSubModal.style.display = 'none');
        if (btnConfirmCancelSub) btnConfirmCancelSub.addEventListener('click', handleConfirmCancelSubscription);

        // Reactivate button
        if (btnReactivateSubscription) {
            btnReactivateSubscription.addEventListener('click', handleReactivateSubscription);
        }
    }

    async function loadOverview() {
        try {
            const res = await fetch('/api/billing/overview.php');
            const result = await res.json();

            if (!result.success) {
                showToast(result.error || 'Failed to load billing overview', 'error');
                return;
            }

            currentOverview = result.data;
            allPlans = currentOverview.plans || [];

            renderGatewayNotice(currentOverview.gateway);
            renderCurrentSubscription(currentOverview.subscription);
            renderQuotas(currentOverview.quotas, currentOverview.subscription);
            renderPlanCards();
            evaluateSubscriptionLock(currentOverview.subscription);
        } catch (e) {
            console.error('Failed to load billing overview', e);
            showToast('Unable to connect to billing service.', 'error');
        }
    }

    function syncCycleToggles() {
        if (cycleToggle) cycleToggle.checked = isYearly;
        if (mandatoryCycleToggle) mandatoryCycleToggle.checked = isYearly;

        if (labelYearly && labelMonthly) {
            labelYearly.classList.toggle('active', isYearly);
            labelMonthly.classList.toggle('active', !isYearly);
        }
        if (mandatoryLabelYearly && mandatoryLabelMonthly) {
            mandatoryLabelYearly.classList.toggle('active', isYearly);
            mandatoryLabelMonthly.classList.toggle('active', !isYearly);
        }
    }

    function isMandatoryModalActive() {
        return mandatoryBillingModal && mandatoryBillingModal.style.display === 'flex';
    }

    function showMandatoryAlert(type, title, message) {
        if (!mandatoryModalAlert) return;
        const styles = {
            error: 'background:#fef2f2; border:1px solid #fecaca; color:#991b1b;',
            warning: 'background:#fffbeb; border:1px solid #fde68a; color:#92400e;',
            info: 'background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af;',
            success: 'background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46;'
        };
        mandatoryModalAlert.style.cssText = 'display:block; margin-bottom:16px; padding:12px 16px; border-radius:8px; font-size:13px; line-height:1.5; ' + (styles[type] || styles.info);
        mandatoryModalAlert.innerHTML = `<strong>${escapeHtml(title)}:</strong> ${escapeHtml(message)}`;
    }

    function showWorkspaceLockBanner() {
        if (workspaceLockBanner) {
            workspaceLockBanner.style.display = 'flex';
        }
    }

    function hideWorkspaceLockBanner() {
        if (workspaceLockBanner) {
            workspaceLockBanner.style.display = 'none';
        }
    }

    function showMandatoryBillingPopup(sub) {
        if (!mandatoryBillingModal) return;

        const status = sub ? String(sub.status || 'no_plan').toLowerCase() : 'no_plan';
        const isNoPlan = status === 'no_plan' || !sub || !sub.plan_id;

        if (mandatoryModalHeading) {
            mandatoryModalHeading.textContent = isNoPlan
                ? 'Choose a Plan to Access Your Workspace'
                : 'Your Workspace Subscription Has Expired';
        }

        if (mandatoryModalDesc) {
            mandatoryModalDesc.textContent = 'Your dashboard access is currently locked. Select a plan and complete payment to restore access to your workspace.';
        }

        syncCycleToggles();
        renderMandatoryPlanCards();
        toggleMandatoryInvoices(false);
        mandatoryBillingModal.style.display = 'flex';
    }

    function hideMandatoryBillingPopup() {
        if (mandatoryBillingModal) {
            mandatoryBillingModal.style.display = 'none';
        }
    }

    function evaluateSubscriptionLock(sub) {
        const isOperational = sub ? Boolean(sub.is_operational) : false;

        if (!isOperational) {
            showWorkspaceLockBanner();
            showMandatoryBillingPopup(sub);
            if (typeof window.applySidebarLockState === 'function') {
                window.applySidebarLockState();
            }
        } else {
            hideWorkspaceLockBanner();
            hideMandatoryBillingPopup();
            if (typeof window.unlockSidebarNavigation === 'function') {
                window.unlockSidebarNavigation();
            }
        }
    }

    function getPlanGstConfig(plan) {
        if (!plan || plan.gst_rate_percent === undefined || plan.gst_rate_percent === null || plan.gst_rate_percent === '') {
            return { isValid: false, rate: null, formatted: '', error: 'Tax configuration missing' };
        }
        const raw = String(plan.gst_rate_percent).trim();
        if (raw === '' || isNaN(Number(raw))) {
            return { isValid: false, rate: null, formatted: '', error: 'Invalid tax rate configuration' };
        }
        const rate = Number(raw);
        if (rate < 0 || rate > 100) {
            return { isValid: false, rate: null, formatted: '', error: 'Tax rate out of valid range (0-100%)' };
        }
        const formatted = (rate % 1 === 0) ? rate.toFixed(0) : rate.toString();
        return {
            isValid: true,
            rate: rate,
            formatted: formatted
        };
    }

    function getPaymentStatusInfo(row) {
        const snapshotVer = row ? row.financial_snapshot_version : null;
        const approvedPaidSnapshots = ['v1_inclusive_invoiced', 'v2_exclusive'];

        if (row && row.payment_status === 'captured') {
            if (snapshotVer === 'legacy_captured_needs_reconciliation') {
                return {
                    label: 'Under Reconciliation',
                    pillClass: 'pill-quarantine'
                };
            }
            if (snapshotVer && approvedPaidSnapshots.includes(snapshotVer)) {
                return {
                    label: 'Paid',
                    pillClass: 'pill-paid'
                };
            }
            // legacy_unconfirmed, null, missing, malformed, or any unknown snapshot
            return {
                label: 'Unverified',
                pillClass: 'pill-unverified'
            };
        }

        if (row && row.payment_status === 'failed') {
            return { label: 'Failed', pillClass: 'pill-failed' };
        }
        if (row && row.payment_status === 'cancelled') {
            return { label: 'Cancelled', pillClass: 'pill-failed' };
        }
        if (row && row.payment_status === 'authorized') {
            return { label: 'Pending Capture', pillClass: 'pill-pending' };
        }

        return { label: 'Pending Verification', pillClass: 'pill-pending' };
    }

    function renderMandatoryPlanCards() {
        if (!mandatoryPlansGrid) return;

        const paidPlans = allPlans.filter(p => p.slug !== 'free' && Number(p.price_paise) > 0);

        if (paidPlans.length === 0) {
            mandatoryPlansGrid.innerHTML = '<div class="plans-loading">Loading subscription plans...</div>';
            return;
        }

        mandatoryPlansGrid.innerHTML = paidPlans.map(plan => {
            const isFeatured = plan.slug === 'pro';

            // Price calculation strictly from DB fields
            let displayPrice = plan.price_inr;
            let cycleText = '/ month';
            let billedAnnuallyText = '';

            if (isYearly) {
                const hasValidYearly = Number(plan.yearly_price_inr) > 0 || Number(plan.yearly_price_paise) > 0;
                if (hasValidYearly) {
                    const annualTotal = Number(plan.yearly_price_inr) > 0 ? Number(plan.yearly_price_inr) : Number(plan.yearly_price_paise) / 100;
                    displayPrice = Math.round(annualTotal / 12);
                    cycleText = '/ month';
                    billedAnnuallyText = `<span style="font-size:11px; color:#64748b; display:block; margin-top:2px;">₹${annualTotal.toLocaleString('en-IN')} billed annually</span>`;
                } else {
                    displayPrice = plan.price_inr;
                    cycleText = '/ month';
                    billedAnnuallyText = `<span style="font-size:11px; color:#94a3b8; display:block; margin-top:2px;">Annual billing unavailable</span>`;
                }
            }

            const featuresList = (plan.features || []).slice(0, 5).map(f => `
                <li>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>${escapeHtml(f)}</span>
                </li>
            `).join('');

            const gstConfig = getPlanGstConfig(plan);
            let gstSubtext = '';
            let isTaxInvalid = false;

            if (gstConfig.isValid) {
                gstSubtext = gstConfig.rate === 0
                    ? '<span class="mandatory-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(0% GST)</span>'
                    : `<span class="mandatory-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">+ ${gstConfig.formatted}% GST</span>`;
            } else {
                isTaxInvalid = true;
                gstSubtext = '<span class="mandatory-gst-text" style="display:block; font-size:12px; color:#dc2626; margin-top:2px; font-weight:500;">Tax Configuration Unavailable</span>';
            }

            let ctaButton = '';
            if (isTaxInvalid) {
                ctaButton = `<button type="button" class="mandatory-plan-btn btn-outline" disabled style="color:#dc2626; border-color:#dc2626; cursor:not-allowed;" title="Tax configuration is unavailable for this plan. Checkout is disabled."><span>Unavailable</span></button>`;
            } else {
                ctaButton = `
                    <button type="button" class="mandatory-plan-btn ${isFeatured ? 'btn-primary' : 'btn-outline'}" onclick="window.selectPlan(${plan.id})">
                        <span>Select ${escapeHtml(plan.name)}</span>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <line x1="5" y1="12" x2="19" y2="12"></line>
                            <polyline points="12 5 19 12 12 19"></polyline>
                        </svg>
                    </button>
                `;
            }

            return `
                <div class="mandatory-plan-card ${isFeatured ? 'featured' : ''}">
                    ${isFeatured ? '<span class="mandatory-featured-badge">Recommended</span>' : ''}
                    <h4 class="mandatory-plan-name">${escapeHtml(plan.name)}</h4>
                    <p class="mandatory-plan-desc">${escapeHtml(plan.description || '')}</p>

                    <div class="mandatory-plan-price">
                        <span class="mandatory-price-curr">₹</span>
                        <span class="mandatory-price-amt">${Number(displayPrice).toLocaleString('en-IN')}</span>
                        <span class="mandatory-price-cycle">${cycleText}</span>
                        ${gstSubtext}
                    </div>
                    ${billedAnnuallyText}

                    <ul class="mandatory-plan-features">
                        ${featuresList}
                    </ul>

                    ${ctaButton}
                </div>
            `;
        }).join('');
    }

    function toggleMandatoryInvoices(show) {
        if (!mandatoryInvoicesSection || !mandatoryPlansGrid) return;
        if (show) {
            mandatoryPlansGrid.style.display = 'none';
            if (mandatoryCycleToggle && mandatoryCycleToggle.closest('.mandatory-cycle-switch')) {
                mandatoryCycleToggle.closest('.mandatory-cycle-switch').style.display = 'none';
            }
            mandatoryInvoicesSection.style.display = 'block';
            loadMandatoryInvoices();
        } else {
            mandatoryInvoicesSection.style.display = 'none';
            mandatoryPlansGrid.style.display = 'grid';
            if (mandatoryCycleToggle && mandatoryCycleToggle.closest('.mandatory-cycle-switch')) {
                mandatoryCycleToggle.closest('.mandatory-cycle-switch').style.display = 'inline-flex';
            }
        }
    }

    async function loadMandatoryInvoices() {
        if (!mandatoryInvoicesBody) return;
        try {
            const res = await fetch('/api/billing/history.php');
            const data = await res.json();
            if (!data.success || !Array.isArray(data.history) || data.history.length === 0) {
                mandatoryInvoicesBody.innerHTML = '<tr><td colspan="5" class="table-empty">No invoices or past transactions recorded.</td></tr>';
                return;
            }
            mandatoryInvoicesBody.innerHTML = data.history.map(row => {
                const dt = new Date(row.created_at);
                const dateFormatted = dt.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
                const statusInfo = getPaymentStatusInfo(row);
                let invoiceAction = '—';
                if (row.invoice_id) {
                    invoiceAction = `<a href="/api/billing/invoice.php?id=${row.invoice_id}&format=html" target="_blank" class="btn-invoice">Download</a>`;
                }
                return `
                    <tr>
                        <td>${dateFormatted}</td>
                        <td>${escapeHtml(row.plan_name)}</td>
                        <td><strong>₹${Number(row.amount_inr).toLocaleString(undefined, { minimumFractionDigits: 2 })}</strong></td>
                        <td><span class="payment-status-pill ${statusInfo.pillClass}">${statusInfo.label}</span></td>
                        <td style="text-align: right;">${invoiceAction}</td>
                    </tr>
                `;
            }).join('');
        } catch (_) {
            mandatoryInvoicesBody.innerHTML = '<tr><td colspan="5" class="table-empty">Failed to load invoices.</td></tr>';
        }
    }

    function renderGatewayNotice(gw) {
        if (!gw.is_configured) {
            gatewayNoticeBanner.style.display = 'flex';
            sandboxModeBanner.style.display = 'none';
        } else {
            gatewayNoticeBanner.style.display = 'none';
            if (gw.mode === 'test') {
                sandboxModeBanner.style.display = 'flex';
            } else {
                sandboxModeBanner.style.display = 'none';
            }
        }
    }

    function renderCurrentSubscription(sub) {
        if (!sub) return;

        const status = String(sub.status || 'no_plan').toLowerCase();

        if (status === 'no_plan' || !sub.plan_id) {
            currentPlanPill.textContent = 'No Active Plan';
            currentPlanName.textContent = 'No Active Plan';
            currentPlanDesc.textContent = 'Select Starter, Pro, or Enterprise below to subscribe, or start a 3-day free trial.';
            subscriptionStatusBadge.className = 'subscription-status-badge status-expired';
            subscriptionStatusBadge.textContent = 'NO ACTIVE PLAN';
            currentPeriodEnd.textContent = '—';
            currentPlanCycle.textContent = 'None';
            currentAutoRenew.textContent = 'Not Subscribed';
            btnCancelSubscription.style.display = 'none';
            btnReactivateSubscription.style.display = 'none';
            if (trialNoticeBanner) {
                trialNoticeBanner.style.display = 'block';
                trialNoticeBanner.style.background = '#f8fafc';
                trialNoticeBanner.style.border = '1px solid #cbd5e1';
                trialNoticeBanner.style.color = '#334155';
                trialNoticeBanner.innerHTML = '<strong>No Active Plan:</strong> Choose a paid plan below to activate your workspace via Razorpay Checkout, or click <strong>Start 3-Day Free Trial</strong> if eligible.';
            }
            return;
        }

        currentPlanPill.textContent = (sub.plan_name || 'Current') + ' Plan';
        currentPlanName.textContent = (sub.plan_name || 'Current') + ' Tier';
        currentPlanDesc.textContent = sub.plan_description || 'Active subscription tier';

        // Trial notification banner
        if (trialNoticeBanner) {
            if (status === 'trialing') {
                trialNoticeBanner.style.display = 'block';
                trialNoticeBanner.style.background = '#eff6ff';
                trialNoticeBanner.style.border = '1px solid #bfdbfe';
                trialNoticeBanner.style.color = '#1e40af';
                const hrs = sub.trial_hours_remaining != null ? sub.trial_hours_remaining : 72;
                trialNoticeBanner.innerHTML = `<strong>⏳ 72-Hour Free Trial Active:</strong> You have <strong>${hrs} hours remaining</strong> in your free trial. Upgrade anytime to avoid interruption.`;
            } else if (status === 'expired') {
                trialNoticeBanner.style.display = 'block';
                trialNoticeBanner.style.background = '#fef2f2';
                trialNoticeBanner.style.border = '1px solid #fecaca';
                trialNoticeBanner.style.color = '#991b1b';
                trialNoticeBanner.innerHTML = `<strong>⚠️ Subscription Expired:</strong> Your previous subscription or trial has expired. Your AI bots have been paused and live chat responses suspended. <strong>Choose a paid plan below</strong> to reactivate your workspace immediately.`;
            } else {
                trialNoticeBanner.style.display = 'none';
            }
        }

        // Status Badge
        subscriptionStatusBadge.className = 'subscription-status-badge status-' + status;
        if (status === 'trialing') {
            subscriptionStatusBadge.textContent = 'TRIAL ACTIVE';
        } else if (status === 'expired') {
            subscriptionStatusBadge.textContent = 'EXPIRED';
        } else {
            subscriptionStatusBadge.textContent = status.toUpperCase().replace('_', ' ');
        }

        // Period & Renewal
        const endDate = sub.current_period_end ? new Date(sub.current_period_end) : null;
        currentPeriodEnd.textContent = endDate ? endDate.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—';

        const isFree = sub.price_paise === 0 || sub.plan_slug === 'free';
        const subCycle = String(sub.billing_cycle || 'monthly').toLowerCase();
        const paidCycleAmount = subCycle === 'yearly'
            ? (Number(sub.yearly_price_inr) > 0 ? Number(sub.yearly_price_inr) : Number(sub.price_inr))
            : Number(sub.price_inr);

        if (status === 'trialing') {
            currentPlanCycle.textContent = `72-Hour Trial (${sub.trial_hours_remaining ?? 72}h left)`;
            currentAutoRenew.textContent = 'Expires after 72 Hours';
            btnCancelSubscription.style.display = 'none';
            btnReactivateSubscription.style.display = 'none';
        } else if (status === 'expired') {
            currentPlanCycle.textContent = 'Expired';
            currentAutoRenew.textContent = 'Suspended';
            btnCancelSubscription.style.display = 'none';
            btnReactivateSubscription.style.display = 'none';
        } else if (sub.cancel_at_period_end) {
            cancelPendingBadge.style.display = 'inline-block';
            currentPlanCycle.textContent = isFree
                ? 'Free Trial (₹0)'
                : ('₹' + paidCycleAmount.toLocaleString('en-IN') + ' / ' + (subCycle === 'yearly' ? 'year' : 'month'));
            currentAutoRenew.textContent = 'Cancels at Period End';
            btnCancelSubscription.style.display = 'none';
            btnReactivateSubscription.style.display = 'inline-flex';
        } else {
            cancelPendingBadge.style.display = 'none';
            currentPlanCycle.textContent = isFree
                ? 'Free Trial (₹0)'
                : ('₹' + paidCycleAmount.toLocaleString('en-IN') + ' / ' + (subCycle === 'yearly' ? 'year' : 'month'));
            currentAutoRenew.textContent = isFree ? '72-Hour Trial' : 'Auto-Renewing';
            btnCancelSubscription.style.display = isFree ? 'none' : 'inline-flex';
            btnReactivateSubscription.style.display = 'none';
        }
    }

    function renderQuotas(quotas, sub) {
        if (!quotas) return;

        // Messages
        valMessagesUsed.textContent = Number(quotas.messages.used).toLocaleString();
        valMessagesLimit.textContent = quotas.messages.is_unlimited ? '/ Unlimited' : ('/ ' + Number(quotas.messages.limit).toLocaleString());
        barMessages.style.width = quotas.messages.percentage + '%';
        barMessages.className = 'progress-bar-fill' + (quotas.messages.is_exceeded ? ' danger' : (quotas.messages.percentage > 80 ? ' warning' : ''));
        pctMessages.textContent = quotas.messages.is_unlimited ? 'Unlimited' : (quotas.messages.percentage + '% used');

        // Agents
        valAgentsUsed.textContent = quotas.agents.used;
        valAgentsLimit.textContent = quotas.agents.is_unlimited ? '/ Unlimited' : ('/ ' + quotas.agents.limit);
        barAgents.style.width = quotas.agents.percentage + '%';
        barAgents.className = 'progress-bar-fill' + (quotas.agents.is_exceeded ? ' danger' : (quotas.agents.percentage > 80 ? ' warning' : ''));
        pctAgents.textContent = quotas.agents.is_unlimited ? 'Unlimited' : (quotas.agents.percentage + '% used');

        // Team
        valTeamUsed.textContent = quotas.team.used;
        valTeamLimit.textContent = quotas.team.is_unlimited ? '/ Unlimited' : ('/ ' + quotas.team.limit);
        barTeam.style.width = quotas.team.percentage + '%';
        barTeam.className = 'progress-bar-fill' + (quotas.team.is_exceeded ? ' danger' : (quotas.team.percentage > 80 ? ' warning' : ''));
        pctTeam.textContent = quotas.team.is_unlimited ? 'Unlimited' : (quotas.team.percentage + '% used');

        // Storage
        valStorageUsed.textContent = quotas.storage.used + ' MB';
        const storageLimitStr = quotas.storage.is_unlimited ? '/ Unlimited' : ('/ ' + (quotas.storage.limit >= 1024 ? (quotas.storage.limit / 1024) + ' GB' : quotas.storage.limit + ' MB'));
        valStorageLimit.textContent = storageLimitStr;
        barStorage.style.width = quotas.storage.percentage + '%';
        barStorage.className = 'progress-bar-fill' + (quotas.storage.is_exceeded ? ' danger' : (quotas.storage.percentage > 80 ? ' warning' : ''));
        pctStorage.textContent = quotas.storage.is_unlimited ? 'Unlimited' : (quotas.storage.percentage + '% used');
    }

    function renderPlanCards() {
        if (!pricingGrid) return;

        const sub = currentOverview && currentOverview.subscription ? currentOverview.subscription : null;
        const currentPlanId = sub && sub.plan_id ? sub.plan_id : 0;
        const currentCycle = sub && sub.billing_cycle ? String(sub.billing_cycle).toLowerCase() : 'monthly';
        const hasUsedTrial = sub ? (Boolean(sub.trial_used) || sub.status === 'expired' || (sub.plan_slug !== 'free' && sub.status === 'active')) : false;

        pricingGrid.innerHTML = allPlans.map(plan => {
            const selectedCycle = isYearly ? 'yearly' : 'monthly';
            const isCurrent = plan.id === currentPlanId && sub && sub.status === 'active' && (plan.slug === 'free' || currentCycle === selectedCycle);
            const isTrialCurrent = plan.id === currentPlanId && sub && (sub.status === 'trialing' || sub.status === 'expired');
            const isFeatured = plan.slug === 'pro';

            // Price calculation strictly from DB fields
            let displayPrice = plan.price_inr;
            let cycleText = '/ month';
            if (plan.slug === 'free') {
                displayPrice = 0;
                cycleText = 'for 72 hours';
            } else if (isYearly) {
                const hasValidYearly = Number(plan.yearly_price_inr) > 0 || Number(plan.yearly_price_paise) > 0;
                if (hasValidYearly) {
                    const annualTotal = Number(plan.yearly_price_inr) > 0 ? Number(plan.yearly_price_inr) : Number(plan.yearly_price_paise) / 100;
                    displayPrice = Math.round(annualTotal / 12);
                    cycleText = `/ month (₹${annualTotal.toLocaleString('en-IN')}/yr)`;
                } else {
                    displayPrice = plan.price_inr;
                    cycleText = '/ month (Annual billing unavailable)';
                }
            }

            const featuresList = (plan.features || []).map(f => `
                <li>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>${escapeHtml(f)}</span>
                </li>
            `).join('');

            const gstConfig = getPlanGstConfig(plan);
            let gstSubtext = '';
            let isTaxInvalid = false;

            if (gstConfig.isValid) {
                gstSubtext = gstConfig.rate === 0
                    ? '<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">(0% GST)</span>'
                    : `<span class="plan-gst-text" style="display:block; font-size:12px; color:#6b7280; margin-top:2px;">+ ${gstConfig.formatted}% GST</span>`;
            } else {
                isTaxInvalid = true;
                gstSubtext = '<span class="plan-gst-text" style="display:block; font-size:12px; color:#dc2626; margin-top:2px; font-weight:500;">Tax Configuration Unavailable</span>';
            }

            let ctaButton = '';
            if (isTrialCurrent) {
                if (sub.status === 'trialing') {
                    ctaButton = `<button class="plan-cta-btn btn-current" disabled>Trial Active</button>`;
                } else {
                    ctaButton = `<button class="plan-cta-btn btn-outline" disabled style="color:#ef4444; border-color:#ef4444;">Trial Expired</button>`;
                }
            } else if (isCurrent) {
                ctaButton = `<button class="plan-cta-btn btn-current" disabled>Current Plan</button>`;
            } else if (plan.slug === 'free') {
                if (hasUsedTrial) {
                    ctaButton = `<button class="plan-cta-btn btn-outline" disabled title="The 72-Hour Free Trial has already been used">Trial Already Used</button>`;
                } else {
                    ctaButton = `<button class="plan-cta-btn btn-primary" onclick="window.activateTrial()">Start 3-Day Free Trial</button>`;
                }
            } else if (isTaxInvalid) {
                ctaButton = `<button class="plan-cta-btn btn-outline" disabled style="color:#dc2626; border-color:#dc2626; cursor:not-allowed;" title="Tax configuration is unavailable for this plan. Checkout is disabled.">Unavailable</button>`;
            } else {
                ctaButton = `<button class="plan-cta-btn ${isFeatured ? 'btn-primary' : 'btn-outline'}" data-plan-id="${plan.id}" data-plan-slug="${escapeHtml(plan.slug)}" onclick="window.selectPlan(${plan.id})">Purchase ${escapeHtml(plan.name)}</button>`;
            }

            return `
                <div class="plan-card ${isFeatured ? 'featured' : ''} ${isCurrent ? 'current' : ''}">
                    ${isFeatured ? '<span class="featured-ribbon">Most Popular</span>' : ''}
                    <div class="plan-header">
                        <h4 class="plan-card-name">${escapeHtml(plan.name)}</h4>
                        <p class="plan-card-desc">${escapeHtml(plan.description || '')}</p>
                    </div>

                    <div class="plan-pricing-wrap">
                        <span class="plan-currency">₹</span>
                        <span class="plan-price-amount">${Number(displayPrice).toLocaleString()}</span>
                        <span class="plan-cycle-text">${cycleText}</span>
                        ${gstSubtext}
                    </div>

                    <ul class="plan-features-list">
                        ${featuresList}
                    </ul>

                    ${ctaButton}
                </div>
            `;
        }).join('');
    }

    // Expose selectPlan globally
    window.selectPlan = function(planId) {
        if (isSelectingPlan) return;
        isSelectingPlan = true;
        setTimeout(() => { isSelectingPlan = false; }, 400);

        const plan = allPlans.find(p => Number(p.id) === Number(planId));
        if (!plan) return;

        if (plan.slug === 'free' || Number(plan.price_paise) === 0) {
            window.activateTrial();
            return;
        }

        // Validate GST rate: fail closed if tax configuration is invalid
        const gstConfig = getPlanGstConfig(plan);
        if (!gstConfig.isValid) {
            const msg = `Tax configuration is unavailable for the ${plan.name} plan. Checkout is disabled.`;
            if (isMandatoryModalActive()) {
                showMandatoryAlert('warning', 'Tax Configuration Error', msg);
            } else {
                showPaymentStatusBanner('error', 'Tax Configuration Error', msg);
                showToast(msg, 'error');
            }
            return;
        }

        // Paid Plan: check gateway configuration
        if (currentOverview && currentOverview.gateway && !currentOverview.gateway.is_configured) {
            const msg = 'Payment gateway is currently in setup mode. Please configure Razorpay credentials to enable checkout.';
            if (isMandatoryModalActive()) {
                showMandatoryAlert('warning', 'Payment Gateway Setup Required', msg);
            } else {
                showToast(msg, 'warning');
            }
            return;
        }

        pendingCheckoutPlan = plan;
        openCheckoutModal(plan);
    };

    // Activate 72-Hour Free Trial
    window.activateTrial = async function() {
        const ok = await window.confirmDashboardAction({
            title: 'Activate 72-Hour Free Trial',
            message: 'Activate your 72-Hour Free Trial now?',
            confirmText: 'Activate Trial',
        });
        if (!ok) return;
        try {
            const session = typeof window.__getSaasSession === 'function' 
                ? await window.__getSaasSession() 
                : await fetch('/api/auth/session.php').then(r => r.json());
            const csrfToken = session && session.csrf_token ? session.csrf_token : '';
            const res = await fetch('/api/billing/trial.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ csrf_token: csrfToken })
            });
            const data = await res.json();
            if (data.success) {
                showToast('72-Hour Free Trial activated successfully!', 'success');
                await loadOverview();
            } else {
                showToast(data.error || 'Failed to activate trial.', 'error');
            }
        } catch (e) {
            showToast('Network error while activating trial.', 'error');
        }
    };

    function showPaymentStatusBanner(variant, title, message, actions = {}) {
        if (!paymentStatusBanner) return;
        const styles = {
            info: 'background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af;',
            warning: 'background:#fffbeb; border:1px solid #fde68a; color:#92400e;',
            error: 'background:#fef2f2; border:1px solid #fecaca; color:#991b1b;',
            success: 'background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46;'
        };
        paymentStatusBanner.style.cssText = 'display:flex; padding:14px 18px; border-radius:8px; margin-bottom:20px; font-size:14px; line-height:1.5; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; ' + (styles[variant] || styles.info);

        let buttonsHtml = '';
        if (actions.retryPlan) {
            buttonsHtml += `<button type="button" id="btnBannerRetryCheckout" class="btn btn-primary" style="padding:7px 14px;font-size:13px;">Retry Checkout</button>`;
        }
        if (actions.orderId) {
            buttonsHtml += `<button type="button" id="btnBannerRefreshStatus" class="btn btn-secondary" style="padding:7px 14px;font-size:13px;">Refresh Payment Status</button>`;
        }

        paymentStatusBanner.innerHTML = `
            <div style="flex:1; min-width:240px;">
                <strong>${escapeHtml(title)}</strong>
                <div style="font-size:13px; margin-top:2px;">${escapeHtml(message)}</div>
            </div>
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                ${buttonsHtml}
            </div>
        `;

        const retryBtn = document.getElementById('btnBannerRetryCheckout');
        if (retryBtn && actions.retryPlan) {
            retryBtn.addEventListener('click', () => {
                isYearly = Boolean(actions.retryYearly);
                if (cycleToggle) cycleToggle.checked = isYearly;
                if (labelYearly && labelMonthly) {
                    labelYearly.classList.toggle('active', isYearly);
                    labelMonthly.classList.toggle('active', !isYearly);
                }
                renderPlanCards();
                window.selectPlan(actions.retryPlan.id);
            });
        }

        const refreshBtn = document.getElementById('btnBannerRefreshStatus');
        if (refreshBtn && actions.orderId) {
            refreshBtn.addEventListener('click', () => refreshOrderStatus(actions.orderId));
        }
    }

    async function refreshOrderStatus(orderId) {
        try {
            const url = orderId
                ? `/api/billing/order-status.php?order_id=${encodeURIComponent(orderId)}`
                : '/api/billing/order-status.php';
            const res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.error || 'Unable to fetch order status.', 'error');
                return;
            }
            const pay = data.payment;
            const sub = data.subscription;
            if (sub && sub.is_operational && pay && pay.status === 'captured') {
                showPaymentStatusBanner('success', 'Payment Verified!', `${pay.plan_name} (${pay.billing_interval}) is active. Redirecting...`);
                setTimeout(() => {
                    window.location.href = data.redirect || '/onboarding/';
                }, 700);
                return;
            }
            if (pay) {
                const st = pay.status;
                if (st === 'failed' || st === 'cancelled') {
                    showPaymentStatusBanner('error', st === 'cancelled' ? 'Checkout Cancelled' : 'Payment Failed', pay.error_description || 'No active subscription was charged.', {
                        retryPlan: allPlans.find(p => p.id === pay.plan_id) || lastAttemptedPlan,
                        retryYearly: pay.billing_interval === 'yearly',
                        orderId: pay.order_id
                    });
                } else {
                    showPaymentStatusBanner('warning', 'Payment Pending Verification', `Order ${pay.order_id} is currently ${st}. Complete checkout or refresh status if webhook arrives.`, {
                        retryPlan: allPlans.find(p => p.id === pay.plan_id) || lastAttemptedPlan,
                        retryYearly: pay.billing_interval === 'yearly',
                        orderId: pay.order_id
                    });
                }
            }
            await loadOverview();
            await loadPaymentHistory();
        } catch (e) {
            showToast('Network error refreshing payment status.', 'error');
        }
    }

    async function handleUrlCheckoutParams() {
        try {
            const params = new URLSearchParams(window.location.search);
            const orderIdParam = params.get('order_id');
            if (orderIdParam) {
                await refreshOrderStatus(orderIdParam);
                return;
            }

            const planSlug = (params.get('plan') || '').trim().toLowerCase();
            const cycleParam = (params.get('cycle') || 'monthly').trim().toLowerCase();

            if (cycleParam === 'yearly') {
                isYearly = true;
                if (cycleToggle) cycleToggle.checked = true;
                if (labelYearly && labelMonthly) {
                    labelYearly.classList.add('active');
                    labelMonthly.classList.remove('active');
                }
                renderPlanCards();
            } else if (cycleParam === 'monthly') {
                isYearly = false;
                if (cycleToggle) cycleToggle.checked = false;
                if (labelYearly && labelMonthly) {
                    labelMonthly.classList.add('active');
                    labelYearly.classList.remove('active');
                }
                renderPlanCards();
            }

            if (planSlug && planSlug !== 'free') {
                const targetPlan = allPlans.find(p => String(p.slug || '').toLowerCase() === planSlug && Number(p.price_paise) > 0);
                if (targetPlan) {
                    const sub = currentOverview && currentOverview.subscription ? currentOverview.subscription : null;
                    const alreadySameActive = sub && sub.status === 'active' && Number(sub.plan_id) === Number(targetPlan.id) && String(sub.billing_cycle || 'monthly').toLowerCase() === (isYearly ? 'yearly' : 'monthly');
                    if (alreadySameActive) {
                        showPaymentStatusBanner('info', 'Current Subscription Active', `Your organization is already subscribed to ${targetPlan.name} (${isYearly ? 'yearly' : 'monthly'}).`);
                    } else {
                        const plansSec = document.getElementById('plansSection');
                        if (plansSec) plansSec.scrollIntoView({ behavior: 'smooth' });
                        window.selectPlan(targetPlan.id);
                    }
                } else {
                    showPaymentStatusBanner('error', 'Invalid Plan Selected', 'The selected subscription plan is unavailable or inactive.');
                }
            }
        } catch (e) {
            console.warn('URL checkout parameter check failed:', e);
        }
    }

    function openCheckoutModal(plan) {
        const modalTitle = document.getElementById('checkoutModalTitle');
        if (modalTitle) {
            modalTitle.textContent = isMandatoryModalActive()
                ? 'Subscription Checkout Confirmation'
                : 'Upgrade Plan Confirmation';
        }

        const cycleStr = isYearly ? 'Yearly' : 'Monthly';
        const grossAmount = isYearly
            ? (plan.yearly_price_paise > 0 ? plan.yearly_price_paise / 100 : (plan.yearly_price_inr > 0 ? plan.yearly_price_inr : null))
            : plan.price_inr;

        if (isYearly && (grossAmount === null || grossAmount <= 0)) {
            showPaymentStatusBanner('error', 'Annual Billing Unavailable', `Annual billing is not configured for the ${plan.name} plan. Please select monthly billing.`);
            return;
        }

        const gstConfig = getPlanGstConfig(plan);
        if (!gstConfig.isValid) {
            showPaymentStatusBanner('error', 'Tax Configuration Error', `Checkout for the ${plan.name} plan is currently unavailable because tax calculation could not be determined. Please contact support.`);
            return;
        }

        const gstRate = gstConfig.rate;
        const baseAmount = grossAmount;
        const taxAmount = gstRate > 0 ? +(baseAmount * (gstRate / 100)).toFixed(2) : 0;
        const totalAmount = +(baseAmount + taxAmount).toFixed(2);

        checkoutPlanName.textContent = plan.name + ' Plan';
        checkoutPlanDesc.textContent = plan.description || '';
        const cycleLabelEl = document.getElementById('checkoutCycleLabel');
        if (cycleLabelEl) cycleLabelEl.textContent = 'Billing Cycle:';
        checkoutCycleVal.textContent = cycleStr;
        checkoutAmountVal.textContent = '₹' + Number(baseAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        const checkoutTaxLabel = document.getElementById('checkoutTaxLabel');
        const formattedRate = gstConfig.formatted;
        if (checkoutTaxLabel) {
            checkoutTaxLabel.textContent = gstRate > 0
                ? `Applicable Taxes (${formattedRate}% GST):`
                : 'Applicable Taxes (0% GST):';
        }
        checkoutTaxVal.textContent = '₹' + Number(taxAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        checkoutTotalVal.textContent = '₹' + Number(totalAmount).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        if (checkoutModalError) {
            checkoutModalError.style.display = 'none';
            checkoutModalError.textContent = '';
        }

        btnProceedText.textContent = 'Proceed to Razorpay Checkout';
        btnProceedRazorpay.disabled = false;
        checkoutModal.style.display = 'flex';
    }

    function closeCheckoutModal(isCancel = true) {
        checkoutModal.style.display = 'none';
        pendingCheckoutPlan = null;
        isCreatingOrder = false;
        if (btnProceedRazorpay) {
            btnProceedRazorpay.disabled = false;
            btnProceedText.textContent = 'Proceed to Razorpay Checkout';
        }
        if (isCancel && isMandatoryModalActive()) {
            showMandatoryAlert('warning', 'Checkout Cancelled', 'You cancelled the checkout process. Select a plan below to restore access to your workspace.');
        }
    }

    async function handleProceedRazorpay() {
        if (!pendingCheckoutPlan || isCreatingOrder) return;
        isCreatingOrder = true;

        const chosenPlan = pendingCheckoutPlan;
        const chosenYearly = isYearly;
        lastAttemptedPlan = chosenPlan;
        lastAttemptedYearly = chosenYearly;

        btnProceedRazorpay.disabled = true;
        btnProceedText.textContent = 'Creating Order...';
        if (checkoutModalError) checkoutModalError.style.display = 'none';

        try {
            const interval = chosenYearly ? 'yearly' : 'monthly';
            const res = await fetch('/api/billing/create-order.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    plan_id: chosenPlan.id,
                    interval: interval
                })
            });

            const orderRes = await res.json();

            if (!res.ok || !orderRes.success) {
                const msg = orderRes.error || 'Order creation failed.';
                if (checkoutModalError) {
                    checkoutModalError.textContent = msg;
                    checkoutModalError.style.display = 'block';
                }
                showToast(msg, 'error');
                btnProceedRazorpay.disabled = false;
                btnProceedText.textContent = 'Proceed to Razorpay Checkout';
                return;
            }

            activeOrderId = orderRes.order_id;
            closeCheckoutModal(false);

            // Open official Razorpay Checkout SDK
            if (typeof Razorpay === 'undefined') {
                const sdkMsg = 'Razorpay Checkout SDK failed to load. Please check your network connection and retry.';
                if (isMandatoryModalActive()) {
                    showMandatoryAlert('error', 'Checkout SDK Unavailable', sdkMsg);
                } else {
                    showPaymentStatusBanner('error', 'Checkout SDK Unavailable', sdkMsg, {
                        retryPlan: chosenPlan,
                        retryYearly: chosenYearly,
                        orderId: orderRes.order_id
                    });
                }
                showToast(sdkMsg, 'error');
                return;
            }

            let paymentCompletedInModal = false;

            const options = {
                key: orderRes.key_id,
                amount: orderRes.amount_paise,
                currency: orderRes.currency || 'INR',
                name: 'Monk IT X',
                description: orderRes.plan_name + ' Subscription (' + orderRes.interval + ')',
                order_id: orderRes.order_id,
                prefill: orderRes.prefill || {},
                theme: {
                    color: '#4f46e5'
                },
                handler: async function(response) {
                    paymentCompletedInModal = true;
                    await verifyCheckoutPayment(
                        response.razorpay_order_id,
                        response.razorpay_payment_id,
                        response.razorpay_signature
                    );
                },
                modal: {
                    ondismiss: async function() {
                        if (paymentCompletedInModal) return;
                        try {
                            await fetch('/api/billing/cancel-order.php', {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-Token': csrfToken
                                },
                                body: JSON.stringify({
                                    razorpay_order_id: orderRes.order_id,
                                    status: 'cancelled',
                                    reason: 'Checkout modal closed without completing payment.'
                                })
                            });
                        } catch (_) {}
                        if (isMandatoryModalActive()) {
                            showMandatoryAlert('warning', 'Checkout Cancelled', 'You closed the Razorpay checkout modal without completing payment. Select a plan below to restore access to your workspace.');
                        } else {
                            showPaymentStatusBanner('warning', 'Checkout Cancelled', 'You closed the Razorpay checkout modal without completing payment. No subscription was activated.', {
                                retryPlan: chosenPlan,
                                retryYearly: chosenYearly,
                                orderId: orderRes.order_id
                            });
                        }
                        loadPaymentHistory();
                    }
                }
            };

            const rzp = new Razorpay(options);
            rzp.on('payment.failed', async function(resp) {
                paymentCompletedInModal = true;
                const reason = (resp && resp.error && resp.error.description) ? resp.error.description : 'Transaction declined';
                const errCode = (resp && resp.error && resp.error.code) ? resp.error.code : 'PAYMENT_FAILED';
                try {
                    await fetch('/api/billing/cancel-order.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': csrfToken
                        },
                        body: JSON.stringify({
                            razorpay_order_id: orderRes.order_id,
                            status: 'failed',
                            error_code: errCode,
                            reason: reason
                        })
                    });
                } catch (_) {}
                if (isMandatoryModalActive()) {
                    showMandatoryAlert('error', 'Payment Failed', reason + '. Please select a plan and retry with another payment method.');
                } else {
                    showPaymentStatusBanner('error', 'Payment Failed', reason, {
                        retryPlan: chosenPlan,
                        retryYearly: chosenYearly,
                        orderId: orderRes.order_id
                    });
                }
                loadPaymentHistory();
            });
            rzp.open();

        } catch (e) {
            console.error('Checkout error', e);
            const errStr = e && e.message ? e.message : 'Unknown checkout error';
            if (checkoutModalError) {
                checkoutModalError.textContent = 'Failed to initiate checkout: ' + errStr;
                checkoutModalError.style.display = 'block';
            }
            if (isMandatoryModalActive()) {
                showMandatoryAlert('error', 'Checkout Error', 'Failed to initiate checkout: ' + errStr);
            }
            showToast('Failed to initiate checkout: ' + errStr, 'error');
            btnProceedRazorpay.disabled = false;
            btnProceedText.textContent = 'Proceed to Razorpay Checkout';
        } finally {
            isCreatingOrder = false;
        }
    }

    async function verifyCheckoutPayment(orderId, paymentId, signature) {
        if (isMandatoryModalActive()) {
            showMandatoryAlert('info', 'Verifying Payment...', 'Validating Razorpay signature and activating your plan on the server...');
        } else {
            showPaymentStatusBanner('info', 'Verifying Payment...', 'Validating Razorpay payment signature and activating your plan with the server.');
        }
        showToast('Verifying payment signature with server...', 'warning');

        try {
            const res = await fetch('/api/billing/verify-payment.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    razorpay_order_id: orderId,
                    razorpay_payment_id: paymentId,
                    razorpay_signature: signature
                })
            });

            const result = await res.json();

            // Fetch fresh entitlements to ensure server-side subscription is operational
            let freshEnt = null;
            try {
                if (typeof window.__invalidateSaasCache === 'function') {
                    window.__invalidateSaasCache('entitlements');
                    window.__invalidateSaasCache('channels');
                    window.__invalidateSaasCache('integrations');
                }
                if (typeof window.__getEntitlements === 'function') {
                    freshEnt = await window.__getEntitlements(true);
                } else {
                    const entRes = await fetch('/api/billing/entitlements.php', { credentials: 'same-origin' });
                    if (entRes.ok) {
                        const entData = await entRes.json();
                        if (entData && entData.success && entData.data) {
                            freshEnt = entData.data;
                            window.__cachedEntitlements = freshEnt;
                        }
                    }
                }
            } catch (_) {}

            const isNowOperational = freshEnt && freshEnt.subscription
                ? Boolean(freshEnt.subscription.is_operational)
                : (res.ok && result.success && result.is_operational !== false);

            if (res.ok && result.success && isNowOperational) {
                hideMandatoryBillingPopup();
                hideWorkspaceLockBanner();
                if (typeof window.unlockSidebarNavigation === 'function') {
                    window.unlockSidebarNavigation();
                }
                showPaymentStatusBanner('success', 'Payment Verified & Subscription Active!', `Your ${result.plan_name || 'Paid'} plan is now active. Restoring workspace access...`);
                showToast('Payment verified successfully! Redirecting...', 'success');
                await loadOverview();
                await loadPaymentHistory();
                const redirectTarget = result.redirect || '/dashboard/';
                setTimeout(() => {
                    window.location.href = redirectTarget;
                }, 750);
            } else {
                const errMsg = result.error || 'Payment could not be verified. Workspace remains locked.';
                if (isMandatoryModalActive()) {
                    showMandatoryAlert('error', 'Payment Verification Failed', errMsg);
                } else {
                    showPaymentStatusBanner('error', 'Payment Verification Failed', errMsg, {
                        retryPlan: lastAttemptedPlan,
                        retryYearly: lastAttemptedYearly,
                        orderId: orderId
                    });
                }
                showToast('Payment verification failed: ' + errMsg, 'error');
                await loadPaymentHistory();
            }
        } catch (e) {
            const errMsg = 'Network interruption during verification. Click Refresh Payment Status to check whether Razorpay completed activation.';
            if (isMandatoryModalActive()) {
                showMandatoryAlert('warning', 'Network Interruption', errMsg);
            } else {
                showPaymentStatusBanner('warning', 'Network Interruption During Verification', errMsg, {
                    retryPlan: lastAttemptedPlan,
                    retryYearly: lastAttemptedYearly,
                    orderId: orderId
                });
            }
            showToast('Network error while verifying payment.', 'error');
        }
    }

    async function handleConfirmCancelSubscription() {
        btnConfirmCancelSub.disabled = true;
        btnConfirmCancelSub.textContent = 'Canceling...';

        try {
            const res = await fetch('/api/billing/cancel.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ action: 'cancel' })
            });
            const data = await res.json();

            if (data.success) {
                showToast('Subscription scheduled to cancel at end of billing period.', 'success');
                cancelSubModal.style.display = 'none';
                await loadOverview();
            } else {
                showToast(data.error || 'Failed to cancel subscription.', 'error');
            }
        } catch (e) {
            showToast('Network error canceling subscription.', 'error');
        } finally {
            btnConfirmCancelSub.disabled = false;
            btnConfirmCancelSub.textContent = 'Confirm Cancellation';
        }
    }

    async function handleReactivateSubscription() {
        try {
            const res = await fetch('/api/billing/cancel.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ action: 'reactivate' })
            });
            const data = await res.json();

            if (data.success) {
                showToast('Auto-renewal restored successfully.', 'success');
                await loadOverview();
            } else {
                showToast(data.error || 'Failed to reactivate subscription.', 'error');
            }
        } catch (e) {
            showToast('Network error restoring subscription.', 'error');
        }
    }

    async function loadPaymentHistory() {
        if (!paymentHistoryBody) return;

        try {
            const res = await fetch('/api/billing/history.php');
            const data = await res.json();

            if (!data.success || !Array.isArray(data.history) || data.history.length === 0) {
                paymentHistoryBody.innerHTML = `
                    <tr>
                        <td colspan="6" class="table-empty">No payment transactions recorded yet.</td>
                    </tr>
                `;
                return;
            }

            paymentHistoryBody.innerHTML = data.history.map(row => {
                const dt = new Date(row.created_at);
                const dateFormatted = dt.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
                const statusInfo = getPaymentStatusInfo(row);

                let invoiceAction = '—';
                if (row.invoice_id) {
                    invoiceAction = `
                        <a href="/api/billing/invoice.php?id=${row.invoice_id}&format=html" target="_blank" class="btn-invoice">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                <polyline points="14 2 14 8 20 8"></polyline>
                            </svg>
                            <span>Invoice</span>
                        </a>
                    `;
                }

                const refId = row.razorpay_payment_id || row.razorpay_order_id || ('#ord_' + row.payment_id);

                return `
                    <tr>
                        <td><strong>${dateFormatted}</strong></td>
                        <td>${escapeHtml(row.plan_name)} (${escapeHtml(row.billing_interval || 'monthly')})</td>
                        <td><strong>₹${Number(row.amount_inr).toLocaleString(undefined, { minimumFractionDigits: 2 })}</strong></td>
                        <td><code style="font-size: 11px; background: #f1f5f9; padding: 2px 6px; border-radius: 4px;">${escapeHtml(refId)}</code></td>
                        <td><span class="payment-status-pill ${statusInfo.pillClass}">${statusInfo.label}</span></td>
                        <td style="text-align: right;">${invoiceAction}</td>
                    </tr>
                `;
            }).join('');
        } catch (e) {
            console.error('Failed to load payment history', e);
        }
    }

    function showToast(msg, type = 'success') {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.textContent = msg;

        container.appendChild(toast);
        setTimeout(() => {
            toast.style.opacity = '0';
            setTimeout(() => toast.remove(), 300);
        }, 4000);
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    document.addEventListener('DOMContentLoaded', init);
})();
