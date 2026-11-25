let cachedPlans = [];
let cachedSubscriptions = [];
let cachedInvoices = [];

const payState = { page: 1, perPage: 15, q: '', status: '', planId: '', cycle: '', startDate: '', endDate: '', orgId: '', sortBy: 'id', sortDir: 'DESC', totalPages: 1 };
const invState = { page: 1, perPage: 15, q: '', status: '', startDate: '', endDate: '', orgId: '', totalPages: 1 };
const orgBillState = { page: 1, perPage: 10, q: '', billingState: '', totalPages: 1 };

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('billing');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Billing & Subscriptions';

    ['payFilterSearch'].forEach(id => {
        document.getElementById(id)?.addEventListener('keydown', e => {
            if (e.key === 'Enter') applyPaymentFilters();
        });
    });
    document.getElementById('invFilterSearch')?.addEventListener('keydown', e => {
        if (e.key === 'Enter') applyInvoiceFilters();
    });
    document.getElementById('orgBillSearch')?.addEventListener('keydown', e => {
        if (e.key === 'Enter') applyOrgBillingFilters();
    });

    await refreshAllBilling();
});

function showBillingError(msg) {
    const banner = document.getElementById('billingErrorBanner');
    const txt = document.getElementById('billingErrorBannerText');
    if (banner && txt) {
        txt.textContent = msg || 'Unable to load billing data.';
        banner.style.display = 'block';
    }
}

function hideBillingError() {
    const banner = document.getElementById('billingErrorBanner');
    if (banner) banner.style.display = 'none';
}

window.refreshAllBilling = async function() {
    hideBillingError();
    await Promise.all([
        loadBillingData(),
        loadPayments(),
        loadInvoices(),
        loadOrganizationBilling()
    ]);
};

function formatCurrency(amount, currency = 'INR') {
    const n = Number(amount || 0);
    const sym = String(currency || 'INR').toUpperCase() === 'INR' ? '₹' : `${currency} `;
    return sym + n.toLocaleString('en-IN', { maximumFractionDigits: 2 });
}

function getCsrfHeaders() {
    if (window.AdminShell && typeof AdminShell.getCsrfHeaders === 'function') {
        return AdminShell.getCsrfHeaders();
    }
    const h = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    if (window.AdminShell && AdminShell.csrfToken) {
        h['X-CSRF-Token'] = AdminShell.csrfToken;
    }
    return h;
}

async function loadBillingData() {
    try {
        const res = await fetch('/api/admin/billing/index.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            const errMsg = data.error || 'Failed to load billing metrics';
            showBillingError(errMsg);
            AdminShell.showToast(errMsg, 'error');
            return;
        }

        cachedPlans = data.plans || [];
        cachedSubscriptions = data.subscriptions || [];

        const m = data.metrics || {};
        document.getElementById('billingMrr').textContent = '₹' + Math.round(m.mrr || 0).toLocaleString('en-IN');
        document.getElementById('billingArr').textContent = '₹' + Math.round(m.arr || 0).toLocaleString('en-IN');
        document.getElementById('billingActiveSubs').textContent = m.active_subscriptions || 0;
        document.getElementById('billingChurnDesc').textContent = `${m.churned_subscriptions || 0} churned / past due`;
        document.getElementById('billingTotalCollected').textContent = '₹' + Math.round(m.total_revenue_collected || 0).toLocaleString('en-IN');
        document.getElementById('billingFailedPaymentsDesc').textContent = `${m.failed_payments || 0} failed charges (${m.cancelled_payments || 0} cancelled)`;

        const setEl = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setEl('metricSuccessfulPayments', String(m.successful_payments ?? 0));
        setEl('metricCycleSplit', `Monthly: ₹${Math.round(m.monthly_billing_total || 0).toLocaleString('en-IN')} | Yearly: ₹${Math.round(m.yearly_billing_total || 0).toLocaleString('en-IN')}`);
        setEl('metricPendingPayments', String(m.pending_payments ?? 0));
        setEl('metricPendingAmount', `₹${Math.round(m.pending_amount_inr || 0).toLocaleString('en-IN')} awaiting capture`);
        setEl('metricFailedCancelled', `${m.failed_payments ?? 0} / ${m.cancelled_payments ?? 0}`);
        setEl('metricRefundedCount', String(m.refunded_payments ?? 0));
        setEl('metricRefundedAmount', `₹${Math.round(m.refunded_amount_inr || 0).toLocaleString('en-IN')} refunded`);
        setEl('metricTotalInvoices', String(m.total_invoices ?? 0));
        setEl('metricInvoiceBreakdown', `Paid: ${m.paid_invoices ?? 0} | Pending: ${m.pending_invoices ?? 0} | Void: ${m.void_invoices ?? 0}`);
        setEl('metricPaidVsTrial', `${m.active_paid_subscriptions ?? 0} paid / ${m.active_trials ?? 0} trials`);
        setEl('metricExpiredSuspended', `Exp Trials: ${m.expired_trials ?? 0} | Exp Paid: ${m.expired_paid_subscriptions ?? 0} | Susp: ${m.suspended_subscriptions ?? 0}`);
        if (m.calculation_notes) {
            setEl('billingCalculationNotes', m.calculation_notes);
        }

        // Populate Plan filter dropdown for Payments
        const planSelect = document.getElementById('payFilterPlan');
        if (planSelect) {
            const curVal = planSelect.value;
            planSelect.innerHTML = '<option value="">All Plans</option>' + cachedPlans.map(p => `<option value="${p.id}">${escapeHtml(p.name)}</option>`).join('');
            planSelect.value = curVal;
        }

        // Render Plans (Preserved Subscription UI)
        const plansBody = document.getElementById('billingPlansTableBody');
        if (plansBody && cachedPlans) {
            let html = '';
            cachedPlans.forEach(p => {
                const price = Math.round(parseFloat(p.price_inr || 0)).toLocaleString('en-IN');
                const rev = Math.round(parseFloat(p.total_revenue_contribution || 0)).toLocaleString('en-IN');
                const isInactive = parseInt(p.is_active, 10) === 0;
                html += `
                    <tr style="${isInactive ? 'opacity:0.6;' : ''}">
                        <td>
                            <strong>${escapeHtml(p.name)}</strong>
                            ${isInactive ? '<span class="badge badge-neutral" style="margin-left:6px; font-size:0.7rem;">Inactive</span>' : ''}
                        </td>
                        <td><strong>₹${price}</strong>/mo</td>
                        <td>${parseInt(p.monthly_messages_quota || 0, 10).toLocaleString()}</td>
                        <td>${p.max_agents < 0 ? 'Unlimited' : p.max_agents}</td>
                        <td>${p.max_team_members || 1} users</td>
                        <td>${p.kb_storage_limit_mb || 10} MB</td>
                        <td><strong>${p.active_subscribers}</strong> tenants</td>
                        <td><strong style="color:var(--admin-primary);">₹${rev}</strong></td>
                        <td style="text-align:right;">
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openEditPlanModal(${p.id})">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-1px;margin-right:4px;" aria-hidden="true"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"></path></svg>Edit
                            </button>
                        </td>
                    </tr>
                `;
            });
            plansBody.innerHTML = html || '<tr><td colspan="9" style="text-align:center; color:var(--admin-text-muted);">No plans configured.</td></tr>';
        }

        // Render Subscriptions (Preserved Subscription UI)
        const subsBody = document.getElementById('billingSubsTableBody');
        if (subsBody && cachedSubscriptions) {
            if (cachedSubscriptions.length === 0) {
                subsBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">No subscriptions recorded.</td></tr>';
            } else {
                let html = '';
                cachedSubscriptions.forEach(s => {
                    const statusClass = s.status === 'active' ? 'success' : (s.status === 'past_due' || s.status === 'trialing' ? 'warning' : 'danger');
                    const period = `${s.current_period_start ? s.current_period_start.substring(0, 10) : ''} to ${s.current_period_end ? s.current_period_end.substring(0, 10) : ''}`;
                    html += `
                        <tr>
                            <td>
                                <strong>${escapeHtml(s.organization_name)}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${escapeHtml(s.organization_slug)}</div>
                            </td>
                            <td><span class="badge badge-info">${escapeHtml(s.plan_name)}</span></td>
                            <td><span class="badge badge-${statusClass}">${escapeHtml(s.status)}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${escapeHtml(period)}</td>
                            <td>
                                ${s.razorpay_subscription_id
                                    ? `<code style="font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${escapeHtml(s.razorpay_subscription_id)}</code>`
                                    : '<span style="color:var(--admin-text-muted); font-size:0.75rem;">Direct / Standard</span>'}
                            </td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${s.created_at ? escapeHtml(s.created_at.substring(0, 10)) : '-'}</td>
                            <td style="text-align:right;">
                                <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openEditSubModal(${s.id})">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-1px;margin-right:4px;" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 1.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V22h-2.6v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1-1.8-1.8.1-.1A1.7 1.7 0 0 0 8 17a1.7 1.7 0 0 0-1.5-1H6v-2.6h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9l-.1-.1L9 8.6l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.5V7h2.6v.5a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1 1.8 1.8-.1.1a1.7 1.7 0 0 0-1.5 1z"/></svg>Override
                                </button>
                            </td>
                        </tr>
                    `;
                });
                subsBody.innerHTML = html;
            }
        }
    } catch (err) {
        showBillingError('Network error loading billing overview metrics.');
        AdminShell.showToast('Network error loading billing information', 'error');
    }
}

// ==========================================
// Server-Side Paginated Payments Table
// ==========================================
function buildPaymentQueryParams() {
    const p = new URLSearchParams();
    p.set('page', String(payState.page));
    p.set('per_page', String(payState.perPage));
    p.set('sort_by', payState.sortBy);
    p.set('sort_dir', payState.sortDir);
    if (payState.q) p.set('q', payState.q);
    if (payState.status) p.set('status', payState.status);
    if (payState.planId) p.set('plan_id', payState.planId);
    if (payState.cycle) p.set('billing_interval', payState.cycle);
    if (payState.startDate) p.set('start_date', payState.startDate);
    if (payState.endDate) p.set('end_date', payState.endDate);
    if (payState.orgId) p.set('organization_id', payState.orgId);
    return p.toString();
}

function formatPaymentStatus(status, snapshotVersion) {
    const s = String(status || '').toLowerCase().trim();
    const ver = snapshotVersion ? String(snapshotVersion).trim() : '';

    if (s === 'captured') {
        if (ver === 'v1_inclusive_invoiced' || ver === 'v2_exclusive') {
            return {
                label: 'Paid',
                badgeClass: 'badge-success',
                isQuarantined: false,
                isUnverified: false
            };
        }
        if (ver === 'legacy_captured_needs_reconciliation') {
            return {
                label: 'Under Reconciliation',
                badgeClass: 'billing-badge-reconciliation',
                isQuarantined: true,
                isUnverified: false
            };
        }
        return {
            label: 'Unverified',
            badgeClass: 'billing-badge-unverified',
            isQuarantined: false,
            isUnverified: true
        };
    }

    const badgeMap = {
        failed: 'badge-danger',
        cancelled: 'badge-neutral',
        created: 'badge-warning',
        authorized: 'badge-warning',
        refunded: 'badge-neutral'
    };

    const label = s ? (s.charAt(0).toUpperCase() + s.slice(1)) : 'Unknown';
    return {
        label: label,
        badgeClass: badgeMap[s] || 'badge-neutral',
        isQuarantined: false,
        isUnverified: false
    };
}

function hasValidFinancialSnapshot(p) {
    if (!p) return false;
    const base = p.base_amount_paise;
    const tax = p.tax_paise;
    const rate = p.gst_rate_percent;

    if (base === null || base === undefined || base === '' || isNaN(Number(base))) return false;
    if (tax === null || tax === undefined || tax === '' || isNaN(Number(tax))) return false;
    if (rate === null || rate === undefined || rate === '' || isNaN(Number(rate))) return false;

    const numBase = Number(base);
    const numTax = Number(tax);
    const numRate = Number(rate);

    if (numBase < 0 || numTax < 0 || numRate < 0 || numRate > 100) return false;

    return true;
}

window.formatPaymentStatus = formatPaymentStatus;
window.hasValidFinancialSnapshot = hasValidFinancialSnapshot;

async function loadPayments() {
    const payBody = document.getElementById('billingPaymentsTableBody');
    if (payBody) {
        payBody.innerHTML = '<tr><td colspan="8" style="text-align:center; color:var(--admin-text-muted);">Loading payments...</td></tr>';
    }
    try {
        const res = await fetch('/api/admin/billing/payments.php?' + buildPaymentQueryParams(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            if (payBody) payBody.innerHTML = `<tr><td colspan="8" style="text-align:center; color:#dc2626;">${escapeHtml(data.error || 'Failed to load payments')}</td></tr>`;
            return;
        }

        const rows = data.payments || [];
        const pg = data.pagination || { page: 1, total_pages: 1, total: rows.length };
        payState.totalPages = pg.total_pages || 1;

        if (payBody) {
            if (rows.length === 0) {
                payBody.innerHTML = '<tr><td colspan="8" style="text-align:center; color:var(--admin-text-muted); padding:24px;">No payment records match the current filters.</td></tr>';
            } else {
                payBody.innerHTML = rows.map(p => {
                    const st = formatPaymentStatus(p.status, p.financial_snapshot_version);
                    return `
                        <tr>
                            <td><strong>#${p.id}</strong></td>
                            <td>
                                <div style="font-family:monospace; font-size:0.78rem;">${escapeHtml(p.razorpay_payment_id || '—')}</div>
                                <div style="font-family:monospace; font-size:0.72rem; color:var(--admin-text-muted);">${escapeHtml(p.razorpay_order_id || 'No Order ID')}</div>
                            </td>
                            <td>
                                <strong>${escapeHtml(p.organization_name)}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted);">${escapeHtml(p.customer_email || p.customer_name || '—')}</div>
                            </td>
                            <td>
                                <span class="badge badge-info">${escapeHtml(p.plan_name || 'Unknown')}</span>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); text-transform:capitalize; margin-top:2px;">${escapeHtml(p.billing_interval || 'monthly')}</div>
                            </td>
                            <td><strong>${formatCurrency(p.amount, p.currency)}</strong> <span style="font-size:0.72rem; color:var(--admin-text-muted);">${escapeHtml(p.currency || 'INR')}</span></td>
                            <td><span class="badge ${st.badgeClass}">${escapeHtml(st.label)}</span></td>
                            <td style="font-size:0.78rem; color:var(--admin-text-muted);">
                                <div>${p.created_at ? escapeHtml(p.created_at.substring(0, 16)) : '—'}</div>
                                ${p.verified_at ? `<div style="color:#059669;">Verified: ${escapeHtml(p.verified_at.substring(0, 16))}</div>` : ''}
                            </td>
                            <td style="text-align:right;">
                                <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openPaymentDetail(${p.id})">Details</button>
                            </td>
                        </tr>
                    `;
                }).join('');
            }
        }

        const info = document.getElementById('payPaginationInfo');
        if (info) info.textContent = `Page ${pg.page} of ${pg.total_pages} (${pg.total} total payments)`;
        const prev = document.getElementById('btnPayPrev');
        const next = document.getElementById('btnPayNext');
        if (prev) prev.disabled = pg.page <= 1;
        if (next) next.disabled = pg.page >= pg.total_pages;
    } catch (_) {
        if (payBody) payBody.innerHTML = '<tr><td colspan="8" style="text-align:center; color:#dc2626;">Network error loading payment ledger.</td></tr>';
    }
}

window.applyPaymentFilters = function() {
    payState.page = 1;
    payState.q = (document.getElementById('payFilterSearch')?.value || '').trim();
    payState.status = document.getElementById('payFilterStatus')?.value || '';
    payState.planId = document.getElementById('payFilterPlan')?.value || '';
    payState.cycle = document.getElementById('payFilterCycle')?.value || '';
    payState.startDate = document.getElementById('payFilterStart')?.value || '';
    payState.endDate = document.getElementById('payFilterEnd')?.value || '';
    const sortVal = (document.getElementById('paySortSelect')?.value || 'id:DESC').split(':');
    payState.sortBy = sortVal[0] || 'id';
    payState.sortDir = sortVal[1] || 'DESC';
    loadPayments();
};

window.resetPaymentFilters = function() {
    ['payFilterSearch', 'payFilterStatus', 'payFilterPlan', 'payFilterCycle', 'payFilterStart', 'payFilterEnd'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = '';
    });
    const sortEl = document.getElementById('paySortSelect');
    if (sortEl) sortEl.value = 'id:DESC';
    payState.orgId = '';
    payState.page = 1;
    payState.q = '';
    payState.status = '';
    payState.planId = '';
    payState.cycle = '';
    payState.startDate = '';
    payState.endDate = '';
    payState.sortBy = 'id';
    payState.sortDir = 'DESC';
    loadPayments();
};

window.changePaymentPage = function(delta) {
    const target = payState.page + delta;
    if (target < 1 || target > payState.totalPages) return;
    payState.page = target;
    loadPayments();
};

window.filterByOrganization = function(orgId, orgName) {
    payState.orgId = String(orgId || '');
    payState.q = '';
    payState.page = 1;
    const input = document.getElementById('payFilterSearch');
    if (input) input.value = orgName || '';
    loadPayments();
    document.getElementById('billingPaymentsTableBody')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
};

window.openPaymentDetail = async function(paymentId) {
    const modal = document.getElementById('paymentDetailModal');
    const body = document.getElementById('paymentDetailBody');
    if (!modal || !body) return;
    body.innerHTML = '<div style="text-align:center; padding:24px; color:var(--admin-text-muted);">Loading payment record...</div>';
    modal.style.display = 'flex';

    try {
        const res = await fetch(`/api/admin/billing/payment-detail.php?id=${encodeURIComponent(paymentId)}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success || !data.payment) {
            body.innerHTML = `<div style="padding:16px; color:#b91c1c; background:#fef2f2; border-radius:8px;">${escapeHtml(data.error || 'Payment record not found.')}</div>`;
            return;
        }
        const p = data.payment;
        const st = formatPaymentStatus(p.status, p.financial_snapshot_version);
        const auditsHtml = (p.audit_events || []).length > 0
            ? `<ul style="margin:8px 0 0; padding-left:18px; font-size:0.8rem; color:var(--admin-text-muted);">${p.audit_events.map(a => `<li><strong>${escapeHtml(a.action)}</strong> — ${escapeHtml(a.created_at)}</li>`).join('')}</ul>`
            : '<div style="font-size:0.8rem; color:var(--admin-text-muted);">No audit entries recorded for this payment.</div>';

        let quarantineBannerHtml = '';
        if (st.isQuarantined) {
            quarantineBannerHtml = `
                <div class="billing-quarantine-banner">
                    <div class="billing-quarantine-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    </div>
                    <div class="billing-quarantine-text">
                        <strong>Under Reconciliation Notice</strong>
                        <p>This payment was captured under historical billing logic and requires manual reconciliation before its tax breakdown can be verified.</p>
                    </div>
                </div>
            `;
        } else if (st.isUnverified) {
            quarantineBannerHtml = `
                <div class="billing-unverified-banner">
                    <div style="flex-shrink:0; margin-top:2px;">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    </div>
                    <div>
                        <strong style="display:block; font-size:0.875rem; font-weight:700; margin-bottom:2px; color:#334155;">Unverified Snapshot Notice</strong>
                        <p style="margin:0; font-size:0.8rem; line-height:1.4; color:#64748b;">This captured payment has an unverified financial snapshot. Tax details cannot be confirmed.</p>
                    </div>
                </div>
            `;
        }

        let financialBreakdownHtml = '';
        if (hasValidFinancialSnapshot(p)) {
            const baseInr = Number(p.base_amount_paise) / 100;
            const taxInr = Number(p.tax_paise) / 100;
            const rateNum = Number(p.gst_rate_percent);
            const rateFormatted = (rateNum % 1 === 0 ? rateNum.toFixed(0) : rateNum.toFixed(2)) + '%';
            const totalInr = (p.amount_paise !== null && p.amount_paise !== undefined && !isNaN(Number(p.amount_paise)))
                ? Number(p.amount_paise) / 100
                : Number(p.amount || 0);

            financialBreakdownHtml = `
                <div class="billing-financial-card">
                    <div class="billing-financial-title">Financial Breakdown (Captured Snapshot)</div>
                    <div class="billing-financial-grid">
                        <div class="billing-financial-cell">
                            <span>Base Amount</span>
                            <strong>${formatCurrency(baseInr, p.currency)}</strong>
                        </div>
                        <div class="billing-financial-cell">
                            <span>GST Rate</span>
                            <strong>${rateFormatted}</strong>
                        </div>
                        <div class="billing-financial-cell">
                            <span>Tax Amount</span>
                            <strong>${formatCurrency(taxInr, p.currency)}</strong>
                        </div>
                        <div class="billing-financial-cell">
                            <span>Total Amount</span>
                            <strong style="color:var(--admin-primary);">${formatCurrency(totalInr, p.currency)}</strong>
                        </div>
                    </div>
                </div>
            `;
        } else {
            financialBreakdownHtml = `
                <div class="billing-financial-card" style="background:#f8fafc;">
                    <div class="billing-financial-title" style="color:var(--admin-text-muted);">Financial Breakdown</div>
                    <div style="font-size:0.875rem; color:#64748b; padding:4px 0;">
                        <strong>Financial Breakdown: Not Available</strong>
                        <div style="font-size:0.78rem; color:var(--admin-text-muted); margin-top:2px;">Snapshot data is incomplete or unavailable for this record.</div>
                    </div>
                </div>
            `;
        }

        body.innerHTML = `
            ${quarantineBannerHtml}
            ${financialBreakdownHtml}
            <div class="billing-detail-grid">
                <div class="billing-detail-item"><span>Payment ID</span><strong>#${p.id}</strong></div>
                <div class="billing-detail-item"><span>Status</span><div><span class="badge ${st.badgeClass}">${escapeHtml(st.label)}</span></div></div>
                <div class="billing-detail-item"><span>Snapshot Version</span><strong style="font-family:monospace; font-size:0.82rem;">${escapeHtml(p.financial_snapshot_version || 'None')}</strong></div>
                <div class="billing-detail-item"><span>Amount &amp; Currency</span><strong>${formatCurrency(p.amount, p.currency)} (${escapeHtml(p.currency || 'INR')})</strong></div>
                <div class="billing-detail-item"><span>Plan &amp; Interval</span><strong>${escapeHtml(p.plan_name || '—')} (${escapeHtml(p.billing_interval || 'monthly')})</strong></div>
                <div class="billing-detail-item"><span>Organization</span><strong>${escapeHtml(p.organization_name)} (${escapeHtml(p.organization_slug)})</strong></div>
                <div class="billing-detail-item"><span>Customer</span><strong>${escapeHtml(p.customer_name || '—')} ${p.customer_email ? `(${escapeHtml(p.customer_email)})` : ''}</strong></div>
                <div class="billing-detail-item"><span>Razorpay Order ID</span><strong>${escapeHtml(p.razorpay_order_id || '—')}</strong></div>
                <div class="billing-detail-item"><span>Razorpay Payment ID</span><strong>${escapeHtml(p.razorpay_payment_id || '—')}</strong></div>
                <div class="billing-detail-item"><span>Created At</span><strong>${escapeHtml(p.created_at || '—')}</strong></div>
                <div class="billing-detail-item"><span>Verified At</span><strong>${escapeHtml(p.verified_at || 'Not verified')}</strong></div>
                <div class="billing-detail-item"><span>Associated Invoice</span><strong>${p.invoice_number ? `${escapeHtml(p.invoice_number)} (${escapeHtml(p.invoice_status)})` : 'None'}</strong></div>
                <div class="billing-detail-item"><span>Error Info</span><strong>${p.error_code ? `${escapeHtml(p.error_code)}: ${escapeHtml(p.error_description || '')}` : 'None'}</strong></div>
            </div>
            <div style="background:#f8fafc; border:1px solid var(--admin-card-border,#e2e8f0); border-radius:8px; padding:12px; margin-top:16px;">
                <strong style="font-size:0.8rem; text-transform:uppercase; color:var(--admin-text-muted);">Related Billing Audit Events</strong>
                ${auditsHtml}
            </div>
        `;
    } catch (_) {
        body.innerHTML = '<div style="padding:16px; color:#b91c1c; background:#fef2f2; border-radius:8px;">Network error loading payment details.</div>';
    }
};

window.closePaymentDetailModal = function() {
    const m = document.getElementById('paymentDetailModal');
    if (m) m.style.display = 'none';
};

// ==========================================
// Server-Side Paginated Invoices Table
// ==========================================
async function loadInvoices() {
    const invBody = document.getElementById('billingInvoicesTableBody');
    if (invBody) {
        invBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">Loading invoices...</td></tr>';
    }

    const p = new URLSearchParams();
    p.set('page', String(invState.page));
    p.set('per_page', String(invState.perPage));
    if (invState.q) p.set('q', invState.q);
    if (invState.status) p.set('status', invState.status);
    if (invState.startDate) p.set('start_date', invState.startDate);
    if (invState.endDate) p.set('end_date', invState.endDate);

    try {
        const res = await fetch('/api/admin/billing/invoices.php?' + p.toString(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            if (invBody) invBody.innerHTML = `<tr><td colspan="7" style="text-align:center; color:#dc2626;">${escapeHtml(data.error || 'Failed to load invoices')}</td></tr>`;
            return;
        }

        cachedInvoices = data.invoices || [];
        const pg = data.pagination || { page: 1, total_pages: 1, total: cachedInvoices.length };
        invState.totalPages = pg.total_pages || 1;

        if (invBody) {
            if (cachedInvoices.length === 0) {
                invBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted); padding:24px;">No invoices match the current filters.</td></tr>';
            } else {
                invBody.innerHTML = cachedInvoices.map(i => {
                    const statusClass = i.status === 'paid' ? 'success' : (i.status === 'pending' ? 'warning' : 'neutral');
                    return `
                        <tr>
                            <td><strong>${escapeHtml(i.invoice_number)}</strong></td>
                            <td>${escapeHtml(i.organization_name)}</td>
                            <td>
                                ${i.razorpay_payment_id ? `<code style="font-size:0.75rem;">${escapeHtml(i.razorpay_payment_id)}</code>` : (i.payment_id ? `Payment #${i.payment_id}` : '<span style="color:var(--admin-text-muted);">No linked payment</span>')}
                            </td>
                            <td><strong>${formatCurrency(i.amount, i.currency)}</strong></td>
                            <td><span class="badge badge-${statusClass}">${escapeHtml(i.status)}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${i.invoice_date ? escapeHtml(i.invoice_date.substring(0, 10)) : '-'}</td>
                            <td style="text-align:right; white-space:nowrap;">
                                <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openInvoiceDetail(${i.id})">Details</button>
                            </td>
                        </tr>
                    `;
                }).join('');
            }
        }

        const info = document.getElementById('invPaginationInfo');
        if (info) info.textContent = `Page ${pg.page} of ${pg.total_pages} (${pg.total} total invoices)`;
        const prev = document.getElementById('btnInvPrev');
        const next = document.getElementById('btnInvNext');
        if (prev) prev.disabled = pg.page <= 1;
        if (next) next.disabled = pg.page >= pg.total_pages;
    } catch (_) {
        if (invBody) invBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:#dc2626;">Network error loading invoices.</td></tr>';
    }
}

window.applyInvoiceFilters = function() {
    invState.page = 1;
    invState.q = (document.getElementById('invFilterSearch')?.value || '').trim();
    invState.status = document.getElementById('invFilterStatus')?.value || '';
    invState.startDate = document.getElementById('invFilterStart')?.value || '';
    invState.endDate = document.getElementById('invFilterEnd')?.value || '';
    loadInvoices();
};

window.resetInvoiceFilters = function() {
    ['invFilterSearch', 'invFilterStatus', 'invFilterStart', 'invFilterEnd'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = '';
    });
    invState.page = 1;
    invState.q = '';
    invState.status = '';
    invState.startDate = '';
    invState.endDate = '';
    loadInvoices();
};

window.changeInvoicePage = function(delta) {
    const target = invState.page + delta;
    if (target < 1 || target > invState.totalPages) return;
    invState.page = target;
    loadInvoices();
};

window.openInvoiceDetail = async function(invoiceId) {
    const modal = document.getElementById('invoiceDetailModal');
    const body = document.getElementById('invoiceDetailBody');
    const footer = document.getElementById('invoiceDetailFooter');
    if (!modal || !body) return;
    body.innerHTML = '<div style="text-align:center; padding:24px; color:var(--admin-text-muted);">Loading invoice details...</div>';
    modal.style.display = 'flex';

    try {
        const res = await fetch(`/api/admin/billing/invoice-detail.php?id=${encodeURIComponent(invoiceId)}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success || !data.invoice) {
            body.innerHTML = `<div style="padding:16px; color:#b91c1c; background:#fef2f2; border-radius:8px;">${escapeHtml(data.error || 'Invoice not found.')}</div>`;
            return;
        }
        const inv = data.invoice;
        const taxRateDisplay = (inv.tax_rate_percent !== undefined && inv.tax_rate_percent !== null && inv.tax_rate_percent !== '')
            ? `${Number(inv.tax_rate_percent)}%`
            : 'Unavailable';
        body.innerHTML = `
            <div class="billing-detail-grid">
                <div class="billing-detail-item"><span>Invoice Number</span><strong>${escapeHtml(inv.invoice_number)}</strong></div>
                <div class="billing-detail-item"><span>Status</span><strong>${escapeHtml(inv.status)}</strong></div>
                <div class="billing-detail-item"><span>Organization</span><strong>${escapeHtml(inv.organization_name)}</strong></div>
                <div class="billing-detail-item"><span>Plan</span><strong>${escapeHtml(inv.plan_name)} (${escapeHtml(inv.billing_interval || '—')})</strong></div>
                <div class="billing-detail-item"><span>Subtotal (Recorded)</span><strong>${formatCurrency(inv.amount_inr, inv.currency)}</strong></div>
                <div class="billing-detail-item"><span>Tax Rate (%)</span><strong>${taxRateDisplay}</strong></div>
                <div class="billing-detail-item"><span>Tax (Recorded)</span><strong>${formatCurrency(inv.tax_inr, inv.currency)}</strong></div>
                <div class="billing-detail-item"><span>Total Amount</span><strong>${formatCurrency(inv.total_inr, inv.currency)} ${escapeHtml(inv.currency || 'INR')}</strong></div>
                <div class="billing-detail-item"><span>Issue Date</span><strong>${escapeHtml(inv.created_at || '—')}</strong></div>
                <div class="billing-detail-item"><span>Razorpay Payment ID</span><strong>${escapeHtml(inv.razorpay_payment_id || '—')}</strong></div>
                <div class="billing-detail-item"><span>Razorpay Order ID</span><strong>${escapeHtml(inv.razorpay_order_id || '—')}</strong></div>
                <div class="billing-detail-item"><span>PDF Storage</span><strong>${inv.has_stored_pdf ? 'Stored PDF Available' : 'No stored PDF file (use Printable View)'}</strong></div>
            </div>
        `;
        if (footer) {
            const pdfBtn = inv.has_stored_pdf && inv.pdf_url
                ? `<a href="${escapeHtml(inv.pdf_url)}" target="_blank" class="btn-admin btn-admin-primary">Download PDF</a>`
                : '';
            footer.innerHTML = `
                <button type="button" class="btn-admin btn-admin-secondary" onclick="closeInvoiceDetailModal()">Close</button>
                <a href="/api/admin/billing/invoice-detail.php?id=${inv.id}&format=html" target="_blank" rel="noopener" class="btn-admin btn-admin-secondary">Printable Statement</a>
                ${pdfBtn}
            `;
        }
    } catch (_) {
        body.innerHTML = '<div style="padding:16px; color:#b91c1c; background:#fef2f2; border-radius:8px;">Network error loading invoice details.</div>';
    }
};

window.closeInvoiceDetailModal = function() {
    const m = document.getElementById('invoiceDetailModal');
    if (m) m.style.display = 'none';
};

// ==========================================
// Organization Billing State Table
// ==========================================
async function loadOrganizationBilling() {
    const body = document.getElementById('billingOrgTableBody');
    if (body) {
        body.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">Loading organization billing states...</td></tr>';
    }

    const p = new URLSearchParams();
    p.set('page', String(orgBillState.page));
    p.set('per_page', String(orgBillState.perPage));
    if (orgBillState.q) p.set('q', orgBillState.q);
    if (orgBillState.billingState) p.set('billing_state', orgBillState.billingState);

    try {
        const res = await fetch('/api/admin/billing/organizations.php?' + p.toString(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            if (body) body.innerHTML = `<tr><td colspan="7" style="text-align:center; color:#dc2626;">${escapeHtml(data.error || 'Failed to load organization states')}</td></tr>`;
            return;
        }

        const rows = data.organizations || [];
        const pg = data.pagination || { page: 1, total_pages: 1, total: rows.length };
        orgBillState.totalPages = pg.total_pages || 1;

        if (body) {
            if (rows.length === 0) {
                body.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted); padding:24px;">No organizations match this billing state filter.</td></tr>';
            } else {
                body.innerHTML = rows.map(o => {
                    const startDate = (o.trial_activated_at || o.current_period_start || '').substring(0, 10) || '—';
                    const endDate = (o.trial_ends_at || o.current_period_end || '').substring(0, 10) || '—';
                    return `
                        <tr>
                            <td>
                                <strong>${escapeHtml(o.organization_name)}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${escapeHtml(o.organization_slug)}</div>
                            </td>
                            <td>
                                <strong>${escapeHtml(o.plan_name || 'None')}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); text-transform:capitalize;">${o.billing_cycle ? escapeHtml(o.billing_cycle) : '—'}</div>
                            </td>
                            <td><span class="badge badge-${escapeHtml(o.billing_state_badge || 'neutral')}">${escapeHtml(o.billing_state_label)}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${escapeHtml(startDate)} -> ${escapeHtml(endDate)}</td>
                            <td style="font-size:0.8rem;">
                                ${o.latest_payment_id ? `<strong>${formatCurrency(o.latest_payment_amount, o.latest_payment_currency)}</strong> (${escapeHtml(o.latest_payment_status)})` : '<span style="color:var(--admin-text-muted);">No payments</span>'}
                            </td>
                            <td style="font-size:0.8rem;">
                                ${o.latest_invoice_number ? `<code>${escapeHtml(o.latest_invoice_number)}</code>` : '<span style="color:var(--admin-text-muted);">—</span>'}
                            </td>
                            <td style="text-align:right;">
                                <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="filterByOrganization(${o.organization_id}, '${escapeHtml(o.organization_name)}')">View Payments</button>
                            </td>
                        </tr>
                    `;
                }).join('');
            }
        }

        const info = document.getElementById('orgBillPaginationInfo');
        if (info) info.textContent = `Page ${pg.page} of ${pg.total_pages} (${pg.total} organizations)`;
        const prev = document.getElementById('btnOrgBillPrev');
        const next = document.getElementById('btnOrgBillNext');
        if (prev) prev.disabled = pg.page <= 1;
        if (next) next.disabled = pg.page >= pg.total_pages;
    } catch (_) {
        if (body) body.innerHTML = '<tr><td colspan="7" style="text-align:center; color:#dc2626;">Network error loading organization billing overview.</td></tr>';
    }
}

window.applyOrgBillingFilters = function() {
    orgBillState.page = 1;
    orgBillState.q = (document.getElementById('orgBillSearch')?.value || '').trim();
    orgBillState.billingState = document.getElementById('orgBillState')?.value || '';
    loadOrganizationBilling();
};

window.resetOrgBillingFilters = function() {
    const q = document.getElementById('orgBillSearch');
    const st = document.getElementById('orgBillState');
    if (q) q.value = '';
    if (st) st.value = '';
    orgBillState.page = 1;
    orgBillState.q = '';
    orgBillState.billingState = '';
    loadOrganizationBilling();
};

window.changeOrgBillingPage = function(delta) {
    const target = orgBillState.page + delta;
    if (target < 1 || target > orgBillState.totalPages) return;
    orgBillState.page = target;
    loadOrganizationBilling();
};

window.exportBillingCsv = function(type) {
    const p = new URLSearchParams();
    p.set('type', type === 'invoices' ? 'invoices' : 'payments');
    if (type === 'invoices') {
        if (invState.q) p.set('q', invState.q);
        if (invState.status) p.set('status', invState.status);
        if (invState.startDate) p.set('start_date', invState.startDate);
        if (invState.endDate) p.set('end_date', invState.endDate);
    } else {
        if (payState.q) p.set('q', payState.q);
        if (payState.status) p.set('status', payState.status);
        if (payState.planId) p.set('plan_id', payState.planId);
        if (payState.cycle) p.set('billing_interval', payState.cycle);
        if (payState.startDate) p.set('start_date', payState.startDate);
        if (payState.endDate) p.set('end_date', payState.endDate);
        if (payState.orgId) p.set('organization_id', payState.orgId);
    }
    window.location.href = '/api/admin/billing/export.php?' + p.toString();
};

// ==========================================
// Modal 1: Edit & Create Plan (Preserved + CSRF)
// ==========================================
window.openCreatePlanModal = function() {
    document.getElementById('editPlanId').value = '0';
    document.querySelector('#editPlanModal .admin-modal-title').textContent = 'Create New Subscription Plan';
    document.getElementById('editPlanName').value = '';
    document.getElementById('editPlanDescription').value = '';
    document.getElementById('editPlanFeaturesText').value = 'Embeddable Web Widget\nLead Capture CRM\nMulti-channel support';
    document.getElementById('editPlanPriceInr').value = '1999';
    document.getElementById('editPlanYearlyPriceInr').value = '19990';
    document.getElementById('editPlanGstRate').value = '';
    document.getElementById('editPlanTrialDays').value = '0';
    document.getElementById('editPlanTrialEligible').value = '0';
    document.getElementById('editPlanMaxAgents').value = '2';
    document.getElementById('editPlanMessages').value = '2000';
    document.getElementById('editPlanTeamMembers').value = '3';
    document.getElementById('editPlanKbStorage').value = '25';
    document.getElementById('editPlanActive').value = '1';
    document.getElementById('editAllowWidget').checked = true;
    document.getElementById('editAllowLeadCapture').checked = true;
    document.getElementById('editAllowHandover').checked = false;
    document.getElementById('editAllowTickets').checked = false;
    document.getElementById('editAllowTranslation').checked = false;
    document.getElementById('editAllowAnalytics').checked = false;
    const previewBox = document.getElementById('planPreviewBox');
    if (previewBox) { previewBox.style.display = 'none'; previewBox.innerHTML = ''; }
    document.getElementById('editPlanModal').style.display = 'flex';
};

window.openEditPlanModal = function(planId) {
    document.querySelector('#editPlanModal .admin-modal-title').textContent = 'Edit Plan Features & Pricing';
    const plan = cachedPlans.find(p => parseInt(p.id, 10) === parseInt(planId, 10));
    if (!plan) return;
    document.getElementById('editPlanId').value = plan.id;
    document.getElementById('editPlanName').value = plan.name;
    document.getElementById('editPlanDescription').value = plan.description || '';
    let feats = plan.features || [];
    if (typeof feats === 'string') { try { feats = JSON.parse(feats); } catch (e) { feats = []; } }
    document.getElementById('editPlanFeaturesText').value = Array.isArray(feats) ? feats.join('\n') : '';
    document.getElementById('editPlanPriceInr').value = parseFloat(plan.price_inr);
    document.getElementById('editPlanYearlyPriceInr').value = parseFloat(plan.yearly_price_inr || (plan.price_inr * 10));
    document.getElementById('editPlanGstRate').value = (plan.gst_rate_percent !== undefined && plan.gst_rate_percent !== null) ? plan.gst_rate_percent : '';
    document.getElementById('editPlanTrialDays').value = parseInt(plan.trial_days || 0, 10);
    document.getElementById('editPlanTrialEligible').value = String(plan.trial_eligible || 0);
    document.getElementById('editPlanMaxAgents').value = parseInt(plan.max_agents, 10);
    document.getElementById('editPlanMessages').value = parseInt(plan.monthly_messages_quota, 10);
    document.getElementById('editPlanTeamMembers').value = parseInt(plan.max_team_members || 2, 10);
    document.getElementById('editPlanKbStorage').value = parseInt(plan.kb_storage_limit_mb || 10, 10);
    document.getElementById('editPlanActive').value = String(plan.is_active !== undefined ? plan.is_active : 1);
    document.getElementById('editAllowWidget').checked = parseInt(plan.allow_widget_customization ?? 1, 10) === 1;
    document.getElementById('editAllowLeadCapture').checked = parseInt(plan.allow_lead_capture ?? 1, 10) === 1;
    document.getElementById('editAllowHandover').checked = parseInt(plan.allow_human_handover ?? 0, 10) === 1;
    document.getElementById('editAllowTickets').checked = parseInt(plan.allow_support_tickets ?? 0, 10) === 1;
    document.getElementById('editAllowTranslation').checked = parseInt(plan.allow_chat_translation ?? 0, 10) === 1;
    document.getElementById('editAllowAnalytics').checked = parseInt(plan.allow_advanced_analytics ?? 0, 10) === 1;
    const previewBox = document.getElementById('planPreviewBox');
    if (previewBox) { previewBox.style.display = 'none'; previewBox.innerHTML = ''; }
    document.getElementById('editPlanModal').style.display = 'flex';
};

window.closeEditPlanModal = function() {
    document.getElementById('editPlanModal').style.display = 'none';
};

window.previewPlanChanges = async function() {
    const priceInr = parseFloat(document.getElementById('editPlanPriceInr').value) || 0;
    const yearlyPriceInr = parseFloat(document.getElementById('editPlanYearlyPriceInr').value) || 0;
    const trialDays = parseInt(document.getElementById('editPlanTrialDays').value, 10) || 0;
    const trialEligible = parseInt(document.getElementById('editPlanTrialEligible').value, 10) || 0;
    const previewBox = document.getElementById('planPreviewBox');

    const rawGst = document.getElementById('editPlanGstRate') ? document.getElementById('editPlanGstRate').value.trim() : '';
    if (rawGst === '' || isNaN(Number(rawGst)) || !Number.isFinite(Number(rawGst)) || Number(rawGst) < 0 || Number(rawGst) > 100) {
        AdminShell.showToast('Please enter a valid GST rate between 0% and 100%', 'warning');
        return;
    }
    const gstRate = +(Math.round(Number(rawGst) + 'e+2') + 'e-2');

    try {
        const res = await fetch('/api/admin/billing/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: getCsrfHeaders(),
            body: JSON.stringify({
                action: 'preview_plan',
                name: document.getElementById('editPlanName').value.trim(),
                price_inr: priceInr,
                yearly_price_inr: yearlyPriceInr,
                gst_rate_percent: gstRate,
                trial_days: trialDays,
                trial_eligible: trialEligible,
                max_agents: parseInt(document.getElementById('editPlanMaxAgents').value, 10),
                monthly_messages_quota: parseInt(document.getElementById('editPlanMessages').value, 10),
                max_team_members: parseInt(document.getElementById('editPlanTeamMembers').value, 10),
                kb_storage_limit_mb: parseInt(document.getElementById('editPlanKbStorage').value, 10)
            })
        });
        const data = await res.json();
        if (data.success && data.preview && previewBox) {
            const p = data.preview;
            const previewTaxRate = (p.gst_rate_percent !== undefined && p.gst_rate_percent !== null) ? Number(p.gst_rate_percent) : gstRate;
            previewBox.style.display = 'block';
            previewBox.innerHTML = `
                <div style="font-weight:700; margin-bottom:4px;">Plan Preview: ${escapeHtml(p.name)} (${previewTaxRate}% GST)</div>
                <div>Monthly: ₹${p.price_inr.toLocaleString()} /mo • Yearly: ₹${p.yearly_price_inr.toLocaleString()} /yr (Saves ₹${p.yearly_savings_inr.toLocaleString()} / ${p.yearly_discount_percent}% off)</div>
                <div style="margin-top:4px;">Trial: ${p.trial_eligible ? `Eligible (${p.trial_days} days)` : 'No free trial (Direct paid checkout)'}</div>
            `;
        } else if (!data.success && previewBox) {
            previewBox.style.display = 'block';
            previewBox.innerHTML = `<div style="color:#b91c1c;">${escapeHtml(data.error || 'Preview failed')}</div>`;
        }
    } catch (_) {
        AdminShell.showToast('Failed to generate preview', 'error');
    }
};

window.savePlanChanges = async function() {
    const btn = document.getElementById('btnSavePlan');
    const planId = parseInt(document.getElementById('editPlanId').value, 10);
    const name = document.getElementById('editPlanName').value.trim();
    const description = document.getElementById('editPlanDescription') ? document.getElementById('editPlanDescription').value.trim() : '';
    const featuresRaw = document.getElementById('editPlanFeaturesText') ? document.getElementById('editPlanFeaturesText').value : '';
    const featuresList = featuresRaw.split('\n').map(f => f.trim()).filter(f => f.length > 0);
    const priceInr = parseFloat(document.getElementById('editPlanPriceInr').value);
    const yearlyPriceInr = parseFloat(document.getElementById('editPlanYearlyPriceInr').value);
    const trialDays = parseInt(document.getElementById('editPlanTrialDays').value, 10);
    const trialEligible = parseInt(document.getElementById('editPlanTrialEligible').value, 10);
    const maxAgents = parseInt(document.getElementById('editPlanMaxAgents').value, 10);
    const monthlyMessages = parseInt(document.getElementById('editPlanMessages').value, 10);
    const maxTeamMembers = parseInt(document.getElementById('editPlanTeamMembers').value, 10);
    const kbStorageMb = parseInt(document.getElementById('editPlanKbStorage').value, 10);
    const isActive = parseInt(document.getElementById('editPlanActive').value, 10);

    const rawGst = document.getElementById('editPlanGstRate') ? document.getElementById('editPlanGstRate').value.trim() : '';
    if (rawGst === '' || isNaN(Number(rawGst)) || !Number.isFinite(Number(rawGst)) || Number(rawGst) < 0 || Number(rawGst) > 100) {
        AdminShell.showToast('Please enter a valid GST rate between 0% and 100%', 'warning');
        return;
    }
    const gstRate = +(Math.round(Number(rawGst) + 'e+2') + 'e-2');

    if (!name || isNaN(priceInr) || priceInr < 0 || isNaN(maxAgents) || isNaN(monthlyMessages) || maxTeamMembers < 1 || kbStorageMb < 0) {
        AdminShell.showToast('Please enter valid plan configuration values', 'warning');
        return;
    }

    try {
        btn.disabled = true;
        btn.textContent = 'Saving...';
        const isNew = (planId <= 0);
        const res = await fetch('/api/admin/billing/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: getCsrfHeaders(),
            body: JSON.stringify({
                action: isNew ? 'create_plan' : 'update_plan',
                plan_id: isNew ? undefined : planId,
                name,
                description,
                features: featuresList,
                price_inr: priceInr,
                yearly_price_inr: isNaN(yearlyPriceInr) ? priceInr * 10 : yearlyPriceInr,
                gst_rate_percent: gstRate,
                trial_days: isNaN(trialDays) ? 0 : trialDays,
                trial_eligible: trialEligible,
                max_agents: maxAgents,
                monthly_messages_quota: monthlyMessages,
                max_team_members: maxTeamMembers,
                kb_storage_limit_mb: kbStorageMb,
                allow_widget_customization: document.getElementById('editAllowWidget').checked ? 1 : 0,
                allow_lead_capture: document.getElementById('editAllowLeadCapture').checked ? 1 : 0,
                allow_human_handover: document.getElementById('editAllowHandover').checked ? 1 : 0,
                allow_support_tickets: document.getElementById('editAllowTickets').checked ? 1 : 0,
                allow_chat_translation: document.getElementById('editAllowTranslation').checked ? 1 : 0,
                allow_advanced_analytics: document.getElementById('editAllowAnalytics').checked ? 1 : 0,
                is_active: isActive
            })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to update plan', 'error');
            return;
        }
        AdminShell.showToast(data.message || 'Plan updated successfully', 'success');
        closeEditPlanModal();
        loadBillingData();
    } catch (err) {
        AdminShell.showToast('Network error while saving plan', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Changes';
    }
};

// ==========================================
// Modal 2: Override Subscription Status & Plan (Preserved + CSRF)
// ==========================================
window.openEditSubModal = function(subId) {
    const sub = cachedSubscriptions.find(s => parseInt(s.id, 10) === parseInt(subId, 10));
    if (!sub) return;
    document.getElementById('editSubId').value = sub.id;
    document.getElementById('editSubTenantName').value = `${sub.organization_name} (${sub.organization_slug})`;
    const planSelect = document.getElementById('editSubPlanSelect');
    planSelect.innerHTML = cachedPlans.map(p => `
        <option value="${p.id}" ${parseInt(p.id, 10) === parseInt(sub.plan_id, 10) ? 'selected' : ''}>
            ${escapeHtml(p.name)} (₹${Math.round(p.price_inr)}/mo)
        </option>
    `).join('');
    document.getElementById('editSubStatusSelect').value = sub.status || 'active';
    document.getElementById('editSubModal').style.display = 'flex';
};

window.closeEditSubModal = function() {
    document.getElementById('editSubModal').style.display = 'none';
};

window.saveSubChanges = async function() {
    const btn = document.getElementById('btnSaveSub');
    const subId = parseInt(document.getElementById('editSubId').value, 10);
    const planId = parseInt(document.getElementById('editSubPlanSelect').value, 10);
    const status = document.getElementById('editSubStatusSelect').value;

    try {
        btn.disabled = true;
        btn.textContent = 'Saving...';
        const res = await fetch('/api/admin/billing/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: getCsrfHeaders(),
            body: JSON.stringify({
                action: 'update_subscription',
                subscription_id: subId,
                plan_id: planId,
                status: status
            })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to update subscription', 'error');
            return;
        }
        AdminShell.showToast(data.message || 'Subscription updated successfully', 'success');
        closeEditSubModal();
        refreshAllBilling();
    } catch (err) {
        AdminShell.showToast('Network error while saving subscription', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Subscription';
    }
};

// ==========================================
// Modal 3: Update Invoice Status (Locked / Read-Only Guard)
// ==========================================
window.openEditInvoiceModal = function(invId) {
    const inv = cachedInvoices.find(i => parseInt(i.id, 10) === parseInt(invId, 10));
    if (!inv) return;
    document.getElementById('editInvoiceId').value = inv.id;
    document.getElementById('editInvoiceSummary').innerHTML = `
        <strong>${escapeHtml(inv.invoice_number)}</strong> — ₹${Math.round(parseFloat(inv.amount || 0)).toLocaleString('en-IN')}<br>
        <span style="color:var(--admin-text-muted); font-size:0.8rem;">Tenant: ${escapeHtml(inv.organization_name)}</span>
    `;
    const statusSelect = document.getElementById('editInvoiceStatusSelect');
    if (statusSelect) {
        statusSelect.value = inv.status || 'paid';
        statusSelect.disabled = true;
    }
    const saveBtn = document.getElementById('btnSaveInvoice');
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.style.display = 'none';
    }
    const lockedNotice = document.getElementById('editInvoiceLockedNotice');
    if (lockedNotice) {
        lockedNotice.style.display = 'flex';
    }
    document.getElementById('editInvoiceModal').style.display = 'flex';
};

window.closeEditInvoiceModal = function() {
    document.getElementById('editInvoiceModal').style.display = 'none';
};

window.saveInvoiceChanges = async function() {
    // Defensive client-side guard: invoices are immutable legal documents. Abort without dispatching request.
    AdminShell.showToast('Invoice status transitions are locked. Paid and legal invoices cannot be modified.', 'error');
    const saveBtn = document.getElementById('btnSaveInvoice');
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.style.display = 'none';
    }
    return false;
};

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
