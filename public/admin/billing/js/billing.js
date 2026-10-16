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

        const m = data.metrics || {};
        document.getElementById('billingMrr').textContent = '₹' + Math.round(m.mrr || 0).toLocaleString('en-IN');
        document.getElementById('billingArr').textContent = '₹' + Math.round(m.arr || 0).toLocaleString('en-IN');
        document.getElementById('billingActiveSubs').textContent = m.active_subscriptions || 0;
        document.getElementById('billingChurnDesc').textContent = `${m.churned_subscriptions || 0} churned / past due`;
        document.getElementById('billingTotalCollected').textContent = '₹' + Math.round(m.total_revenue_collected || 0).toLocaleString('en-IN');
        document.getElementById('billingFailedPaymentsDesc').textContent = `${m.failed_payments || 0} failed charges`;

        // Render Plans
        const plansBody = document.getElementById('billingPlansTableBody');
        if (plansBody && data.plans) {
            let html = '';
            data.plans.forEach(p => {
                const price = Math.round(parseFloat(p.price_inr || 0)).toLocaleString('en-IN');
                const rev = Math.round(parseFloat(p.total_revenue_contribution || 0)).toLocaleString('en-IN');
                html += `
                    <tr>
                        <td><strong>${p.name}</strong></td>
                        <td>₹${price}/mo</td>
                        <td>${parseInt(p.monthly_messages_quota || 0, 10).toLocaleString()}</td>
                        <td>${p.max_agents < 0 ? 'Unlimited' : p.max_agents}</td>
                        <td><strong>${p.active_subscribers}</strong> tenants</td>
                        <td><strong style="color:var(--admin-primary);">₹${rev}</strong></td>
                    </tr>
                `;
            });
            plansBody.innerHTML = html;
        }

        // Render Subscriptions
        const subsBody = document.getElementById('billingSubsTableBody');
        if (subsBody && data.subscriptions) {
            if (data.subscriptions.length === 0) {
                subsBody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No subscriptions recorded.</td></tr>';
            } else {
                let html = '';
                data.subscriptions.forEach(s => {
                    const statusClass = s.status === 'active' ? 'success' : (s.status === 'past_due' ? 'warning' : 'danger');
                    const period = `${s.current_period_start ? s.current_period_start.substring(0, 10) : ''} to ${s.current_period_end ? s.current_period_end.substring(0, 10) : ''}`;
                    html += `
                        <tr>
                            <td>
                                <strong>${s.organization_name}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${s.organization_slug}</div>
                            </td>
                            <td><span class="badge badge-info">${s.plan_name}</span></td>
                            <td><span class="badge badge-${statusClass}">${s.status}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${period}</td>
                            <td>
                                ${s.razorpay_subscription_id 
                                    ? `<code style="font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${s.razorpay_subscription_id}</code>` 
                                    : '<span style="color:var(--admin-text-muted); font-size:0.75rem;">Free Tier (Direct)</span>'}
                            </td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${s.created_at ? s.created_at.substring(0, 10) : '-'}</td>
                        </tr>
                    `;
                });
                subsBody.innerHTML = html;
            }
        }

        // Render Invoices
        const invBody = document.getElementById('billingInvoicesTableBody');
        if (invBody && data.invoices) {
            if (data.invoices.length === 0) {
                invBody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No invoices recorded.</td></tr>';
            } else {
                let html = '';
                data.invoices.forEach(i => {
                    html += `
                        <tr>
                            <td><strong>${i.invoice_number}</strong></td>
                            <td>${i.organization_name}</td>
                            <td>₹${Math.round(parseFloat(i.amount || 0)).toLocaleString('en-IN')}</td>
                            <td><span class="badge badge-${i.status === 'paid' ? 'success' : 'neutral'}">${i.status}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${i.invoice_date ? i.invoice_date.substring(0, 10) : '-'}</td>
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
                            <td><code style="font-size:0.75rem;">${p.razorpay_payment_id || '#' + p.id}</code></td>
                            <td>${p.organization_name}</td>
                            <td>₹${Math.round(parseFloat(p.amount || 0)).toLocaleString('en-IN')}</td>
                            <td><span class="badge badge-${statusClass}">${p.status}</span></td>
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

