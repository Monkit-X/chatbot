let cachedPlans = [];
let cachedSubscriptions = [];
let cachedInvoices = [];

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('billing');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Billing & Subscriptions';

    loadBillingData();
});

async function loadBillingData() {
    try {
        const res = await fetch('/api/admin/billing/index.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load billing metrics', 'error');
            return;
        }

        cachedPlans = data.plans || [];
        cachedSubscriptions = data.subscriptions || [];
        cachedInvoices = data.invoices || [];

        const m = data.metrics || {};
        document.getElementById('billingMrr').textContent = '₹' + Math.round(m.mrr || 0).toLocaleString('en-IN');
        document.getElementById('billingArr').textContent = '₹' + Math.round(m.arr || 0).toLocaleString('en-IN');
        document.getElementById('billingActiveSubs').textContent = m.active_subscriptions || 0;
        document.getElementById('billingChurnDesc').textContent = `${m.churned_subscriptions || 0} churned / past due`;
        document.getElementById('billingTotalCollected').textContent = '₹' + Math.round(m.total_revenue_collected || 0).toLocaleString('en-IN');
        document.getElementById('billingFailedPaymentsDesc').textContent = `${m.failed_payments || 0} failed charges`;

        // Render Plans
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
            plansBody.innerHTML = html;
        }

        // Render Subscriptions
        const subsBody = document.getElementById('billingSubsTableBody');
        if (subsBody && cachedSubscriptions) {
            if (cachedSubscriptions.length === 0) {
                subsBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">No subscriptions recorded.</td></tr>';
            } else {
                let html = '';
                cachedSubscriptions.forEach(s => {
                    const statusClass = s.status === 'active' ? 'success' : (s.status === 'past_due' ? 'warning' : 'danger');
                    const period = `${s.current_period_start ? s.current_period_start.substring(0, 10) : ''} to ${s.current_period_end ? s.current_period_end.substring(0, 10) : ''}`;
                    html += `
                        <tr>
                            <td>
                                <strong>${escapeHtml(s.organization_name)}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${escapeHtml(s.organization_slug)}</div>
                            </td>
                            <td><span class="badge badge-info">${escapeHtml(s.plan_name)}</span></td>
                            <td><span class="badge badge-${statusClass}">${escapeHtml(s.status)}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${period}</td>
                            <td>
                                ${s.razorpay_subscription_id 
                                    ? `<code style="font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${escapeHtml(s.razorpay_subscription_id)}</code>` 
                                    : '<span style="color:var(--admin-text-muted); font-size:0.75rem;">Direct / Standard</span>'}
                            </td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${s.created_at ? s.created_at.substring(0, 10) : '-'}</td>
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

        // Render Invoices
        const invBody = document.getElementById('billingInvoicesTableBody');
        if (invBody && cachedInvoices) {
            if (cachedInvoices.length === 0) {
                invBody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No invoices recorded.</td></tr>';
            } else {
                let html = '';
                cachedInvoices.forEach(i => {
                    const statusClass = i.status === 'paid' ? 'success' : (i.status === 'pending' ? 'warning' : 'neutral');
                    html += `
                        <tr>
                            <td><strong>${escapeHtml(i.invoice_number)}</strong></td>
                            <td>${escapeHtml(i.organization_name)}</td>
                            <td>₹${Math.round(parseFloat(i.amount || 0)).toLocaleString('en-IN')}</td>
                            <td><span class="badge badge-${statusClass}">${escapeHtml(i.status)}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${i.invoice_date ? i.invoice_date.substring(0, 10) : '-'}</td>
                            <td style="text-align:right;">
                                <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openEditInvoiceModal(${i.id})">Update</button>
                            </td>
                        </tr>
                    `;
                });
                invBody.innerHTML = html;
            }
        }

        // Render Payments
        const payBody = document.getElementById('billingPaymentsTableBody');
        if (payBody && data.payments) {
            if (data.payments.length === 0) {
                payBody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No payment attempts yet.</td></tr>';
            } else {
                let html = '';
                data.payments.forEach(p => {
                    const statusClass = p.status === 'captured' ? 'success' : (p.status === 'failed' ? 'danger' : 'neutral');
                    html += `
                        <tr>
                            <td><code style="font-size:0.75rem;">${escapeHtml(p.razorpay_payment_id || '#' + p.id)}</code></td>
                            <td>${escapeHtml(p.organization_name)}</td>
                            <td>₹${Math.round(parseFloat(p.amount || 0)).toLocaleString('en-IN')}</td>
                            <td><span class="badge badge-${statusClass}">${escapeHtml(p.status)}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${p.created_at ? p.created_at.substring(0, 10) : '-'}</td>
                        </tr>
                    `;
                });
                payBody.innerHTML = html;
            }
        }

    } catch (err) {
        AdminShell.showToast('Network error loading billing information', 'error');
    }
}

// ==========================================
// Modal 1: Edit Plan Features & Pricing
// ==========================================
window.openEditPlanModal = function(planId) {
    const plan = cachedPlans.find(p => parseInt(p.id, 10) === parseInt(planId, 10));
    if (!plan) return;

    document.getElementById('editPlanId').value = plan.id;
    document.getElementById('editPlanName').value = plan.name;
    document.getElementById('editPlanDescription').value = plan.description || '';
    let feats = plan.features || [];
    if (typeof feats === 'string') {
        try { feats = JSON.parse(feats); } catch (e) { feats = []; }
    }
    document.getElementById('editPlanFeaturesText').value = Array.isArray(feats) ? feats.join('\n') : '';
    document.getElementById('editPlanPriceInr').value = parseFloat(plan.price_inr);
    document.getElementById('editPlanMaxAgents').value = parseInt(plan.max_agents, 10);
    document.getElementById('editPlanMessages').value = parseInt(plan.monthly_messages_quota, 10);
    document.getElementById('editPlanTeamMembers').value = parseInt(plan.max_team_members || 2, 10);
    document.getElementById('editPlanKbStorage').value = parseInt(plan.kb_storage_limit_mb || 10, 10);
    document.getElementById('editPlanActive').value = String(plan.is_active !== undefined ? plan.is_active : 1);

    document.getElementById('editPlanModal').style.display = 'flex';
};

window.closeEditPlanModal = function() {
    document.getElementById('editPlanModal').style.display = 'none';
};

window.savePlanChanges = async function() {
    const btn = document.getElementById('btnSavePlan');
    const planId = parseInt(document.getElementById('editPlanId').value, 10);
    const name = document.getElementById('editPlanName').value.trim();
    const description = document.getElementById('editPlanDescription') ? document.getElementById('editPlanDescription').value.trim() : '';
    const featuresRaw = document.getElementById('editPlanFeaturesText') ? document.getElementById('editPlanFeaturesText').value : '';
    const featuresList = featuresRaw
        .split('\n')
        .map(f => f.trim())
        .filter(f => f.length > 0);
    const priceInr = parseFloat(document.getElementById('editPlanPriceInr').value);
    const maxAgents = parseInt(document.getElementById('editPlanMaxAgents').value, 10);
    const monthlyMessages = parseInt(document.getElementById('editPlanMessages').value, 10);
    const maxTeamMembers = parseInt(document.getElementById('editPlanTeamMembers').value, 10);
    const kbStorageMb = parseInt(document.getElementById('editPlanKbStorage').value, 10);
    const isActive = parseInt(document.getElementById('editPlanActive').value, 10);

    if (!name || isNaN(priceInr) || priceInr < 0 || isNaN(maxAgents) || isNaN(monthlyMessages) || maxTeamMembers < 1 || kbStorageMb < 0) {
        AdminShell.showToast('Please enter valid plan configuration values', 'warning');
        return;
    }

    try {
        btn.disabled = true;
        btn.textContent = 'Saving...';

        const res = await fetch('/api/admin/billing/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                action: 'update_plan',
                plan_id: planId,
                name: name,
                description: description,
                features: featuresList,
                price_inr: priceInr,
                max_agents: maxAgents,
                monthly_messages_quota: monthlyMessages,
                max_team_members: maxTeamMembers,
                kb_storage_limit_mb: kbStorageMb,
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
// Modal 2: Override Subscription Status & Plan
// ==========================================
window.openEditSubModal = function(subId) {
    const sub = cachedSubscriptions.find(s => parseInt(s.id, 10) === parseInt(subId, 10));
    if (!sub) return;

    document.getElementById('editSubId').value = sub.id;
    document.getElementById('editSubTenantName').value = `${sub.organization_name} (${sub.organization_slug})`;
    
    // Populate plan dropdown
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
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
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
        loadBillingData();
    } catch (err) {
        AdminShell.showToast('Network error while saving subscription', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Subscription';
    }
};

// ==========================================
// Modal 3: Update Invoice Status
// ==========================================
window.openEditInvoiceModal = function(invId) {
    const inv = cachedInvoices.find(i => parseInt(i.id, 10) === parseInt(invId, 10));
    if (!inv) return;

    document.getElementById('editInvoiceId').value = inv.id;
    document.getElementById('editInvoiceSummary').innerHTML = `
        <strong>${escapeHtml(inv.invoice_number)}</strong> — ₹${Math.round(parseFloat(inv.amount || 0)).toLocaleString('en-IN')}<br>
        <span style="color:var(--admin-text-muted); font-size:0.8rem;">Tenant: ${escapeHtml(inv.organization_name)}</span>
    `;
    document.getElementById('editInvoiceStatusSelect').value = inv.status || 'paid';
    document.getElementById('editInvoiceModal').style.display = 'flex';
};

window.closeEditInvoiceModal = function() {
    document.getElementById('editInvoiceModal').style.display = 'none';
};

window.saveInvoiceChanges = async function() {
    const btn = document.getElementById('btnSaveInvoice');
    const invId = parseInt(document.getElementById('editInvoiceId').value, 10);
    const status = document.getElementById('editInvoiceStatusSelect').value;

    try {
        btn.disabled = true;
        btn.textContent = 'Saving...';

        const res = await fetch('/api/admin/billing/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                action: 'update_invoice_status',
                invoice_id: invId,
                status: status
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to update invoice status', 'error');
            return;
        }

        AdminShell.showToast(data.message || 'Invoice status updated successfully', 'success');
        closeEditInvoiceModal();
        loadBillingData();
    } catch (err) {
        AdminShell.showToast('Network error while saving invoice status', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Status';
    }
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


