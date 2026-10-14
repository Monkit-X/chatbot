(() => {
    'use strict';

    let currentOverview = null;
    let allPlans = [];
    let isYearly = false;
    let pendingCheckoutPlan = null;

    // Elements
    const gatewayNoticeBanner = document.getElementById('gatewayNoticeBanner');
    const sandboxModeBanner = document.getElementById('sandboxModeBanner');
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
    }

    async function initSession() {
        try {
            const data = typeof window.__getSaasSession === 'function' 
                ? await window.__getSaasSession() 
                : await fetch('/api/auth/session.php').then(r => r.json());
            if (!data || !data.success) {
                window.location.href = '/login/';
                return;
            }
            if (userNameEl && data.user) {
                userNameEl.textContent = data.user.name || data.user.email || 'Account';
            }
            const userAvatarEl = document.getElementById('userAvatar');
            if (userAvatarEl && typeof window.getInitials === 'function') {
                userAvatarEl.textContent = window.getInitials(data.user.name || data.user.email || 'Account');
            }
        } catch (e) {
            console.error('Session error', e);
        }
    }

    function setupEventListeners() {
        if (logoutBtn) {
            logoutBtn.addEventListener('click', async () => {
                try {
                    await fetch('/api/auth/logout.php', { method: 'POST' });
                    window.location.href = '/dashboard/login.html';
                } catch (e) {
                    window.location.href = '/dashboard/login.html';
                }
            });
        }

        if (cycleToggle) {
            cycleToggle.addEventListener('change', () => {
                isYearly = cycleToggle.checked;
                if (isYearly) {
                    labelYearly.classList.add('active');
                    labelMonthly.classList.remove('active');
                } else {
                    labelMonthly.classList.add('active');
                    labelYearly.classList.remove('active');
                }
                renderPlanCards();
            });
        }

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
        } catch (e) {
            console.error('Failed to load billing overview', e);
            showToast('Unable to connect to billing service.', 'error');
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

        currentPlanPill.textContent = (sub.plan_name || 'Free') + ' Plan';
        currentPlanName.textContent = (sub.plan_name || 'Free') + ' Tier';
        currentPlanDesc.textContent = sub.plan_description || 'Active subscription tier';

        // Status Badge
        subscriptionStatusBadge.className = 'subscription-status-badge status-' + (sub.status || 'active');
        subscriptionStatusBadge.textContent = sub.status ? sub.status.toUpperCase().replace('_', ' ') : 'ACTIVE';

        // Period & Renewal
        const endDate = sub.current_period_end ? new Date(sub.current_period_end) : null;
        currentPeriodEnd.textContent = endDate ? endDate.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—';

        const isFree = sub.price_paise === 0 || sub.plan_slug === 'free';
        currentPlanCycle.textContent = isFree
            ? 'Free (₹0/mo)'
            : '₹' + Number(sub.price_inr).toLocaleString() + ' / month';

        if (sub.cancel_at_period_end) {
            cancelPendingBadge.style.display = 'inline-block';
            currentAutoRenew.textContent = 'Cancels at Period End';
            btnCancelSubscription.style.display = 'none';
            btnReactivateSubscription.style.display = 'inline-flex';
        } else {
            cancelPendingBadge.style.display = 'none';
            currentAutoRenew.textContent = isFree ? 'Standard Access' : 'Auto-Renewing';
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
        valStorageLimit.textContent = quotas.storage.is_unlimited ? '/ Unlimited' : ('/ ' + quotas.storage.limit + ' MB');
        barStorage.style.width = quotas.storage.percentage + '%';
        barStorage.className = 'progress-bar-fill' + (quotas.storage.is_exceeded ? ' danger' : (quotas.storage.percentage > 80 ? ' warning' : ''));
        pctStorage.textContent = quotas.storage.is_unlimited ? 'Unlimited' : (quotas.storage.percentage + '% used');
    }

    function renderPlanCards() {
        if (!pricingGrid) return;

        const currentPlanId = currentOverview && currentOverview.subscription ? currentOverview.subscription.plan_id : 1;

        pricingGrid.innerHTML = allPlans.map(plan => {
            const isCurrent = plan.id === currentPlanId;
            const isFeatured = plan.slug === 'pro';

            // Price calculation (yearly gets ~17% off = 10 months price)
            let displayPrice = plan.price_inr;
            let cycleText = '/ month';
            if (isYearly && plan.price_inr > 0) {
                displayPrice = Math.round(plan.price_inr * 10);
                cycleText = '/ year (Save 17%)';
            }

            const featuresList = (plan.features || []).map(f => `
                <li>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>${escapeHtml(f)}</span>
                </li>
            `).join('');

            let ctaButton = '';
            if (isCurrent) {
                ctaButton = `<button class="plan-cta-btn btn-current" disabled>Current Plan</button>`;
            } else if (plan.slug === 'free') {
                ctaButton = `<button class="plan-cta-btn btn-outline" onclick="window.selectPlan(${plan.id})">Downgrade to Free</button>`;
            } else {
                ctaButton = `<button class="plan-cta-btn ${isFeatured ? 'btn-primary' : 'btn-outline'}" onclick="window.selectPlan(${plan.id})">Upgrade to ${escapeHtml(plan.name)}</button>`;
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
        const plan = allPlans.find(p => p.id === planId);
        if (!plan) return;

        if (plan.slug === 'free' || plan.price_paise === 0) {
            switchToFreeDirectly(plan);
            return;
        }

        // Paid Plan: check gateway configuration
        if (currentOverview && currentOverview.gateway && !currentOverview.gateway.is_configured) {
            showToast('Payment gateway is currently in setup mode. Please configure Razorpay credentials to enable checkout.', 'warning');
            return;
        }

        pendingCheckoutPlan = plan;
        openCheckoutModal(plan);
    };

    function openCheckoutModal(plan) {
        const cycleStr = isYearly ? 'Yearly' : 'Monthly';
        const totalAmount = isYearly ? (plan.price_inr * 10) : plan.price_inr;
        const taxAmount = (totalAmount * 0.18).toFixed(2);

        checkoutPlanName.textContent = plan.name + ' Plan';
        checkoutPlanDesc.textContent = plan.description;
        checkoutCycleLabel.textContent = 'Billing Cycle:';
        checkoutCycleVal.textContent = cycleStr + (isYearly ? ' (10 months pricing)' : '');
        checkoutAmountVal.textContent = '₹' + Number(totalAmount).toLocaleString();
        checkoutTaxVal.textContent = '₹' + Number(taxAmount).toLocaleString();
        checkoutTotalVal.textContent = '₹' + Number(totalAmount).toLocaleString();

        btnProceedText.textContent = 'Proceed to Razorpay Checkout';
        btnProceedRazorpay.disabled = false;
        checkoutModal.style.display = 'flex';
    }

    function closeCheckoutModal() {
        checkoutModal.style.display = 'none';
        pendingCheckoutPlan = null;
    }

    async function switchToFreeDirectly(plan) {
        if (!confirm(`Are you sure you want to switch to the ${plan.name} plan?`)) {
            return;
        }

        try {
            const res = await fetch('/api/billing/create-order.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ plan_id: plan.id, interval: 'monthly' })
            });
            const data = await res.json();
            if (data.success) {
                showToast('Switched to Free plan successfully.', 'success');
                await loadOverview();
            } else {
                showToast(data.error || 'Failed to switch plan.', 'error');
            }
        } catch (e) {
            showToast('Failed to connect to billing API.', 'error');
        }
    }

    async function handleProceedRazorpay() {
        if (!pendingCheckoutPlan) return;

        btnProceedRazorpay.disabled = true;
        btnProceedText.textContent = 'Creating Order...';

        try {
            const interval = isYearly ? 'yearly' : 'monthly';
            const res = await fetch('/api/billing/create-order.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    plan_id: pendingCheckoutPlan.id,
                    interval: interval
                })
            });

            const orderRes = await res.json();

            if (!orderRes.success) {
                showToast(orderRes.error || 'Order creation failed.', 'error');
                btnProceedRazorpay.disabled = false;
                btnProceedText.textContent = 'Proceed to Razorpay Checkout';
                return;
            }

            closeCheckoutModal();

            // Open official Razorpay Checkout SDK
            if (typeof Razorpay === 'undefined') {
                showToast('Razorpay Checkout SDK failed to load from CDN. Please check your internet connection.', 'error');
                return;
            }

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
                    await verifyCheckoutPayment(
                        response.razorpay_order_id,
                        response.razorpay_payment_id,
                        response.razorpay_signature
                    );
                },
                modal: {
                    ondismiss: function() {
                        showToast('Checkout cancelled. No charges were made.', 'warning');
                    }
                }
            };

            const rzp = new Razorpay(options);
            rzp.on('payment.failed', function(resp) {
                showToast('Payment Failed: ' + (resp.error.description || 'Transaction declined'), 'error');
                loadPaymentHistory();
            });
            rzp.open();

        } catch (e) {
            console.error('Checkout error', e);
            showToast('Failed to initiate checkout: ' + e.message, 'error');
            btnProceedRazorpay.disabled = false;
            btnProceedText.textContent = 'Proceed to Razorpay Checkout';
        }
    }

    async function verifyCheckoutPayment(orderId, paymentId, signature) {
        showToast('Verifying payment signature with server...', 'warning');

        try {
            const res = await fetch('/api/billing/verify-payment.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    razorpay_order_id: orderId,
                    razorpay_payment_id: paymentId,
                    razorpay_signature: signature
                })
            });

            const result = await res.json();

            if (result.success) {
                showToast('Payment verified successfully! Your subscription is now active.', 'success');
                await loadOverview();
                await loadPaymentHistory();
            } else {
                showToast('Payment verification failed: ' + (result.error || 'Untrusted signature'), 'error');
            }
        } catch (e) {
            showToast('Network error while verifying payment.', 'error');
        }
    }

    async function handleConfirmCancelSubscription() {
        btnConfirmCancelSub.disabled = true;
        btnConfirmCancelSub.textContent = 'Canceling...';

        try {
            const res = await fetch('/api/billing/cancel.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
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
                headers: { 'Content-Type': 'application/json' },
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
                const statusPillClass = row.payment_status === 'captured' ? 'pill-paid' : (row.payment_status === 'failed' ? 'pill-failed' : 'pill-pending');
                const statusLabel = row.payment_status === 'captured' ? 'Paid' : (row.payment_status === 'failed' ? 'Failed' : 'Pending');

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
                        <td><span class="payment-status-pill ${statusPillClass}">${statusLabel}</span></td>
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
