let cachedPlans = [];
let cachedTrialConfig = null;

const subState = {
    page: 1,
    perPage: 15,
    q: '',
    planSlug: '',
    status: '',
    billingCycle: '',
    tierType: '',
    startDate: '',
    endDate: '',
    sortBy: 'organization_id',
    sortDir: 'DESC',
    totalPages: 1
};

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('subscriptions');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Subscriptions & Entitlements';

    document.getElementById('subSearchInput')?.addEventListener('keydown', e => {
        if (e.key === 'Enter') applySubFilters();
    });

    await refreshAllSubscriptions();
});

function getHeaders() {
    if (window.AdminShell && typeof AdminShell.getCsrfHeaders === 'function') {
        return AdminShell.getCsrfHeaders();
    }
    const h = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    if (window.AdminShell && AdminShell.csrfToken) {
        h['X-CSRF-Token'] = AdminShell.csrfToken;
    }
    return h;
}

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function showSubError(msg) {
    const b = document.getElementById('subErrorBanner');
    const t = document.getElementById('subErrorBannerText');
    if (b && t) {
        t.textContent = msg || 'Unable to load subscription data.';
        b.style.display = 'block';
    }
}

function hideSubError() {
    const b = document.getElementById('subErrorBanner');
    if (b) b.style.display = 'none';
}

window.refreshAllSubscriptions = async function() {
    hideSubError();
    await Promise.all([
        loadSubscriptionsOverviewAndList(),
        loadHistory()
    ]);
};

function buildSubQuery() {
    const p = new URLSearchParams();
    p.set('page', String(subState.page));
    p.set('per_page', String(subState.perPage));
    p.set('sort_by', subState.sortBy);
    p.set('sort_dir', subState.sortDir);
    if (subState.q) p.set('q', subState.q);
    if (subState.planSlug) p.set('plan_slug', subState.planSlug);
    if (subState.status) p.set('status', subState.status);
    if (subState.billingCycle) p.set('billing_cycle', subState.billingCycle);
    if (subState.tierType) p.set('tier_type', subState.tierType);
    if (subState.startDate) p.set('start_date', subState.startDate);
    if (subState.endDate) p.set('end_date', subState.endDate);
    return p.toString();
}

async function loadSubscriptionsOverviewAndList() {
    const listBody = document.getElementById('subListTableBody');
    if (listBody) {
        listBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">Loading subscriptions...</td></tr>';
    }

    try {
        const res = await fetch('/api/admin/subscriptions/index.php?' + buildSubQuery(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            const msg = data.error || 'Failed to load subscription data.';
            showSubError(msg);
            if (listBody) listBody.innerHTML = `<tr><td colspan="7" style="text-align:center; color:#dc2626;">${escapeHtml(msg)}</td></tr>`;
            return;
        }

        const m = data.metrics || {};
        cachedPlans = data.plans || [];
        cachedTrialConfig = data.trial_config || null;

        const setEl = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setEl('subMetricTotalOrgs', String(m.total_organizations ?? 0));
        setEl('subMetricCycleSplit', `Monthly: ${m.monthly_paid_subscriptions ?? 0} | Yearly: ${m.yearly_paid_subscriptions ?? 0}`);
        setEl('subMetricActivePaid', String(m.active_paid_subscriptions ?? 0));
        setEl('subMetricTierBreakdown', `Starter: ${m.starter_subscribers ?? 0} | Pro: ${m.pro_subscribers ?? 0} | Ent: ${m.enterprise_subscribers ?? 0}`);
        setEl('subMetricActiveTrials', String(m.active_trials ?? 0));
        setEl('subMetricExpired', String(m.expired_subscriptions ?? 0));
        setEl('subMetricExpiredDetail', `Trials: ${m.expired_trials ?? 0} | Paid: ${m.expired_paid ?? 0}`);
        setEl('subMetricSuspended', String((m.suspended_subscriptions ?? 0) + (m.canceled_subscriptions ?? 0)));
        setEl('subMetricCanceledDetail', `Suspended: ${m.suspended_subscriptions ?? 0} | Canceled: ${m.canceled_subscriptions ?? 0}`);
        setEl('subMetricNoPlan', String((m.no_plan_organizations ?? 0) + (m.pending_subscriptions ?? 0)));
        setEl('subMetricPendingDetail', `No Plan: ${m.no_plan_organizations ?? 0} | Pending: ${m.pending_subscriptions ?? 0}`);

        const planFilter = document.getElementById('subPlanFilter');
        if (planFilter) {
            const cur = planFilter.value;
            planFilter.innerHTML = '<option value="">All Plans</option>' + cachedPlans.map(p => `<option value="${escapeHtml(p.slug)}">${escapeHtml(p.name)}</option>`).join('');
            planFilter.value = cur;
        }

        renderSubscriptionsTable(data.subscriptions || [], data.pagination || { page: 1, total_pages: 1, total: 0 });
        renderPlansTable(cachedPlans);
        renderTrialSummary(cachedTrialConfig);
    } catch (_) {
        showSubError('Network error loading Super Admin subscriptions.');
        if (listBody) listBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:#dc2626;">Network error loading subscriptions.</td></tr>';
    }
}

function renderSubscriptionsTable(rows, pg) {
    const body = document.getElementById('subListTableBody');
    subState.totalPages = pg.total_pages || 1;
    if (body) {
        if (rows.length === 0) {
            body.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted); padding:24px;">No organizations match the selected subscription filters.</td></tr>';
        } else {
            body.innerHTML = rows.map(r => {
                const start = r.start_date ? r.start_date.substring(0, 10) : '—';
                const exp = r.expiry_date ? r.expiry_date.substring(0, 10) : '—';
                const updated = r.last_updated ? r.last_updated.substring(0, 10) : '—';
                const tierBadge = r.is_trial
                    ? '<span class="badge badge-info" style="font-size:0.7rem;">Trial</span>'
                    : (r.is_paid ? '<span class="badge badge-success" style="font-size:0.7rem;">Paid</span>' : '<span class="badge badge-neutral" style="font-size:0.7rem;">None</span>');
                return `
                    <tr>
                        <td>
                            <strong>${escapeHtml(r.organization_name)}</strong>
                            <div style="font-size:0.74rem; color:var(--admin-text-muted); font-family:monospace;">#${r.organization_id} • ${escapeHtml(r.organization_slug)}</div>
                        </td>
                        <td>
                            <strong>${escapeHtml(r.plan_name || 'No Plan')}</strong>
                            <div style="font-size:0.74rem; color:var(--admin-text-muted); text-transform:capitalize;">${r.plan_name ? escapeHtml(r.billing_cycle || 'monthly') : '—'}</div>
                        </td>
                        <td>
                            <span class="badge badge-${escapeHtml(r.classification_badge || 'neutral')}">${escapeHtml(r.classification_label)}</span>
                            <div style="margin-top:3px;">${tierBadge}</div>
                        </td>
                        <td style="font-size:0.8rem; color:var(--admin-text-muted);">${escapeHtml(start)} -&gt; ${escapeHtml(exp)}</td>
                        <td style="font-size:0.78rem;">
                            ${r.latest_razorpay_payment_id ? `<code>${escapeHtml(r.latest_razorpay_payment_id)}</code>` : (r.latest_razorpay_order_id ? `<code>${escapeHtml(r.latest_razorpay_order_id)}</code>` : '<span style="color:var(--admin-text-muted);">—</span>')}
                        </td>
                        <td style="font-size:0.78rem; color:var(--admin-text-muted);">
                            <div>${r.onboarding_completed ? 'Onboarded' : 'Pending Onboarding'}</div>
                            <div>Updated: ${escapeHtml(updated)}</div>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openSubDetail(${r.organization_id})">Inspect</button>
                        </td>
                    </tr>
                `;
            }).join('');
        }
    }

    const info = document.getElementById('subPaginationInfo');
    if (info) info.textContent = `Page ${pg.page} of ${pg.total_pages} (${pg.total} organizations)`;
    const prev = document.getElementById('btnSubPrev');
    const next = document.getElementById('btnSubNext');
    if (prev) prev.disabled = pg.page <= 1;
    if (next) next.disabled = pg.page >= pg.total_pages;
}

function renderPlansTable(plans) {
    const body = document.getElementById('subPlansBody');
    if (!body) return;
    const paidPlans = plans.filter(p => p.slug !== 'free');
    if (paidPlans.length === 0) {
        body.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No paid plans configured.</td></tr>';
        return;
    }

    body.innerHTML = paidPlans.map(p => {
        const flags = [
            ['Widget', p.allow_widget_customization],
            ['CRM Leads', p.allow_lead_capture],
            ['Handover', p.allow_human_handover],
            ['Tickets', p.allow_support_tickets],
            ['Translation', p.allow_chat_translation],
            ['Analytics', p.allow_advanced_analytics]
        ].map(([label, on]) => `<span class="sub-flag-pill ${on ? 'sub-flag-on' : 'sub-flag-off'}">${escapeHtml(label)}</span>`).join('');

        const gstLabel = (p.gst_rate_percent !== undefined && p.gst_rate_percent !== null && p.gst_rate_percent !== '' && !isNaN(Number(p.gst_rate_percent)))
            ? `${Number(p.gst_rate_percent)}% GST`
            : '<span style="color:#dc2626; font-weight:600;">Tax Rate Unavailable</span>';

        return `
            <tr>
                <td>
                    <strong>${escapeHtml(p.name)}</strong>
                    <div style="font-size:0.75rem; color:var(--admin-text-muted);">${escapeHtml(p.slug)} • 0 trial days</div>
                </td>
                <td>
                    <strong>₹${Math.round(p.price_inr).toLocaleString('en-IN')}/mo</strong>
                    <div style="font-size:0.78rem; color:var(--admin-text-muted);">₹${Math.round(p.yearly_price_inr).toLocaleString('en-IN')}/yr • ${gstLabel}</div>
                </td>
                <td style="font-size:0.8rem;">
                    Agents: <strong>${p.max_agents < 0 ? 'Unlimited' : p.max_agents}</strong><br>
                    Msgs: <strong>${p.monthly_messages_quota < 0 ? 'Unlimited' : Number(p.monthly_messages_quota).toLocaleString()}</strong><br>
                    Team: <strong>${p.max_team_members < 0 ? 'Unlimited' : p.max_team_members}</strong> • KB: <strong>${p.kb_storage_limit_mb < 0 ? 'Unlimited' : (p.kb_storage_limit_mb >= 1024 ? (p.kb_storage_limit_mb / 1024) + ' GB' : p.kb_storage_limit_mb + ' MB')}</strong>
                </td>
                <td>${flags}</td>
                <td><strong>${p.operational_subscribers}</strong> orgs</td>
                <td style="text-align:right;">
                    <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openPlanConfigModal(${p.id})">Configure</button>
                </td>
            </tr>
        `;
    }).join('');
}

function renderTrialSummary(cfg) {
    const el = document.getElementById('trialPolicySummary');
    if (!el) return;
    if (!cfg) {
        el.innerHTML = '<div style="color:#dc2626;">Free plan configuration not found.</div>';
        return;
    }
    const st = cfg.stats || {};
    el.innerHTML = `
        <div class="sub-detail-grid" style="margin-bottom:0;">
            <div class="sub-detail-box"><span>Trial Status</span><strong>${cfg.trial_eligible ? 'Enabled (Explicit Activation)' : 'Disabled for New Activations'}</strong></div>
            <div class="sub-detail-box"><span>Configured Duration</span><strong>${cfg.trial_days} Days (${cfg.trial_hours} Hours)</strong></div>
            <div class="sub-detail-box"><span>Quotas</span><strong>Agents: ${cfg.max_agents} | Msgs: ${cfg.monthly_messages_quota} | KB: ${cfg.kb_storage_limit_mb} MB</strong></div>
            <div class="sub-detail-box"><span>Organization Usage</span><strong>${st.total_trials_used ?? 0} used / ${st.eligible_orgs_remaining ?? 0} eligible</strong></div>
            <div class="sub-detail-box"><span>Active vs Expired</span><strong>${st.active_trials ?? 0} active / ${st.expired_trials ?? 0} expired</strong></div>
        </div>
    `;
}

window.applySubFilters = function() {
    subState.page = 1;
    subState.q = (document.getElementById('subSearchInput')?.value || '').trim();
    subState.planSlug = document.getElementById('subPlanFilter')?.value || '';
    subState.status = document.getElementById('subStatusFilter')?.value || '';
    subState.billingCycle = document.getElementById('subCycleFilter')?.value || '';
    subState.tierType = document.getElementById('subTierFilter')?.value || '';
    subState.startDate = document.getElementById('subDateStart')?.value || '';
    subState.endDate = document.getElementById('subDateEnd')?.value || '';
    const s = (document.getElementById('subSortSelect')?.value || 'organization_id:DESC').split(':');
    subState.sortBy = s[0] || 'organization_id';
    subState.sortDir = s[1] || 'DESC';
    loadSubscriptionsOverviewAndList();
};

window.resetSubFilters = function() {
    ['subSearchInput', 'subPlanFilter', 'subStatusFilter', 'subCycleFilter', 'subTierFilter', 'subDateStart', 'subDateEnd'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = '';
    });
    const sortEl = document.getElementById('subSortSelect');
    if (sortEl) sortEl.value = 'organization_id:DESC';
    Object.assign(subState, { page: 1, q: '', planSlug: '', status: '', billingCycle: '', tierType: '', startDate: '', endDate: '', sortBy: 'organization_id', sortDir: 'DESC' });
    loadSubscriptionsOverviewAndList();
};

window.changeSubPage = function(delta) {
    const target = subState.page + delta;
    if (target < 1 || target > subState.totalPages) return;
    subState.page = target;
    loadSubscriptionsOverviewAndList();
};

window.openSubDetail = async function(orgId) {
    const modal = document.getElementById('subDetailModal');
    const body = document.getElementById('subDetailModalBody');
    const footer = document.getElementById('subDetailModalFooter');
    if (!modal || !body) return;
    body.innerHTML = '<div style="text-align:center; padding:24px; color:var(--admin-text-muted);">Loading subscription details...</div>';
    if (footer) footer.innerHTML = '<button type="button" class="btn-admin btn-admin-secondary" onclick="closeSubDetailModal()">Close</button>';
    modal.style.display = 'flex';

    try {
        const res = await fetch(`/api/admin/subscriptions/detail.php?organization_id=${encodeURIComponent(orgId)}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success || !data.detail) {
            body.innerHTML = `<div style="padding:14px; background:#fef2f2; color:#b91c1c; border-radius:8px;">${escapeHtml(data.error || 'Subscription record not found.')}</div>`;
            return;
        }

        const d = data.detail;
        const org = d.organization || {};
        const sub = d.subscription || {};
        const tr = d.trial || {};
        const q = d.quotas || {};
        const del = d.deletion_eligibility || {};
        const act = d.available_actions || {};

        const featHtml = Object.entries(d.features || {}).map(([k, v]) =>
            `<span class="sub-flag-pill ${v ? 'sub-flag-on' : 'sub-flag-off'}">${escapeHtml(k.replace(/_/g, ' '))}</span>`
        ).join('');

        const histHtml = (d.history || []).length > 0
            ? `<ul style="margin:6px 0 0; padding-left:18px; font-size:0.8rem; color:var(--admin-text-muted);">${d.history.slice(0, 8).map(h => `<li><strong>${escapeHtml(h.action)}</strong> — ${escapeHtml(h.created_at)}${h.metadata?.reason ? ` (${escapeHtml(h.metadata.reason)})` : ''}</li>`).join('')}</ul>`
            : '<div style="font-size:0.8rem; color:var(--admin-text-muted);">No subscription history events recorded.</div>';

        body.innerHTML = `
            <div class="sub-detail-grid">
                <div class="sub-detail-box"><span>Organization</span><strong>#${org.id} — ${escapeHtml(org.name)} (${escapeHtml(org.status)})</strong></div>
                <div class="sub-detail-box"><span>Classification</span><strong>${escapeHtml(d.classification?.label)} (${sub.is_operational ? 'Operational' : 'Restricted'})</strong></div>
                <div class="sub-detail-box"><span>Plan &amp; Cycle</span><strong>${escapeHtml(d.plan?.name || 'No Plan')} (${escapeHtml(sub.billing_cycle || 'monthly')})</strong></div>
                <div class="sub-detail-box"><span>Period Start / Expiry</span><strong>${escapeHtml(sub.current_period_start || '—')} -&gt; ${escapeHtml(sub.current_period_end || '—')}</strong></div>
                <div class="sub-detail-box"><span>Trial State</span><strong>used=${tr.trial_used ? 'Yes' : 'No'} | activated=${escapeHtml(tr.trial_activated_at || '—')} | ends=${escapeHtml(tr.trial_ends_at || '—')}</strong></div>
                <div class="sub-detail-box"><span>Latest Payment Ref</span><strong>${d.latest_payment ? `${escapeHtml(d.latest_payment.razorpay_payment_id || d.latest_payment.razorpay_order_id || '#' + d.latest_payment.id)} (${escapeHtml(d.latest_payment.status)})` : 'None'}</strong></div>
                <div class="sub-detail-box"><span>Bots &amp; Onboarding</span><strong>Bots: ${d.bots?.active ?? 0}/${d.bots?.total ?? 0} active | Onboarded: ${org.onboarding_completed ? 'Yes' : 'No'}</strong></div>
                <div class="sub-detail-box"><span>Quotas Used / Limit</span><strong>Agents ${q.agents?.used ?? 0}/${q.agents?.is_unlimited ? '∞' : q.agents?.limit ?? 0} • Msgs ${q.messages?.used ?? 0}/${q.messages?.is_unlimited ? '∞' : q.messages?.limit ?? 0} • Storage ${q.storage?.used_formatted || '0 KB'}/${q.storage?.limit_formatted || '0 MB'}</strong></div>
            </div>
            ${del.is_suspended ? `<div style="padding:10px 12px; margin-bottom:12px; border-radius:8px; background:#fffbeb; border:1px solid #fde68a; font-size:0.82rem; color:#92400e;"><strong>3-Day Suspension Policy:</strong> Suspended at ${escapeHtml(del.suspended_at)}. Deletion eligible at ${escapeHtml(del.eligible_at)} (${del.eligible_for_deletion ? 'Eligible for Super Admin review' : 'Cooling period active'}). Auto-deletion is disabled.</div>` : ''}
            ${act.reactivate_block_reason ? `<div style="padding:10px 12px; margin-bottom:12px; border-radius:8px; background:#f8fafc; border:1px solid #cbd5e1; font-size:0.8rem; color:#475569;"><strong>Payment Protection:</strong> ${escapeHtml(act.reactivate_block_reason)}</div>` : ''}
            <div style="margin-bottom:12px;">
                <div style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:var(--admin-text-muted); margin-bottom:6px;">Entitlement Flags</div>
                ${featHtml}
            </div>
            <div style="background:#f8fafc; border:1px solid var(--admin-card-border,#e2e8f0); border-radius:8px; padding:10px 12px;">
                <div style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:var(--admin-text-muted);">Recent Audit History</div>
                ${histHtml}
            </div>
        `;

        if (footer) {
            let btns = '<button type="button" class="btn-admin btn-admin-secondary" onclick="closeSubDetailModal()">Close</button>';
            if (act.can_suspend) {
                btns += `<button type="button" id="btnTriggerSuspend" class="btn-admin btn-admin-secondary" style="color:#dc2626; border-color:#fecaca;" onclick="openLifecycleModal(${org.id}, 'suspend', '${escapeHtml(org.name)}')">Suspend Subscription</button>`;
            }
            if (act.can_cancel) {
                btns += `<button type="button" id="btnTriggerCancel" class="btn-admin btn-admin-secondary" onclick="openLifecycleModal(${org.id}, 'cancel', '${escapeHtml(org.name)}')">Cancel Subscription</button>`;
            }
            if (act.can_reactivate) {
                btns += `<button type="button" id="btnTriggerReactivate" class="btn-admin btn-admin-primary" onclick="openLifecycleModal(${org.id}, 'reactivate', '${escapeHtml(org.name)}')">Reactivate Eligible Subscription</button>`;
            }
            footer.innerHTML = btns;
        }
    } catch (_) {
        body.innerHTML = '<div style="padding:14px; background:#fef2f2; color:#b91c1c; border-radius:8px;">Network error loading subscription details.</div>';
    }
};

window.closeSubDetailModal = function() {
    const m = document.getElementById('subDetailModal');
    if (m) m.style.display = 'none';
};

window.openPlanConfigModal = function(planId) {
    const p = cachedPlans.find(x => parseInt(x.id, 10) === parseInt(planId, 10));
    if (!p) return;
    document.getElementById('planConfigAlert').style.display = 'none';
    document.getElementById('planConfigTitle').textContent = `Configure ${p.name} Plan`;
    document.getElementById('cfgPlanId').value = p.id;
    document.getElementById('cfgPlanName').value = p.name;
    document.getElementById('cfgPlanMonthly').value = p.price_inr;
    document.getElementById('cfgPlanYearly').value = p.yearly_price_inr;
    document.getElementById('cfgPlanGstRate').value = (p.gst_rate_percent !== undefined && p.gst_rate_percent !== null) ? p.gst_rate_percent : '';
    document.getElementById('cfgPlanAgents').value = p.max_agents;
    document.getElementById('cfgPlanMsgs').value = p.monthly_messages_quota;
    document.getElementById('cfgPlanTeam').value = p.max_team_members;
    document.getElementById('cfgPlanStorage').value = p.kb_storage_limit_mb;
    document.getElementById('cfgPermWidget').checked = !!p.allow_widget_customization;
    document.getElementById('cfgPermLead').checked = !!p.allow_lead_capture;
    document.getElementById('cfgPermHandover').checked = !!p.allow_human_handover;
    document.getElementById('cfgPermTickets').checked = !!p.allow_support_tickets;
    document.getElementById('cfgPermTranslation').checked = !!p.allow_chat_translation;
    document.getElementById('cfgPermAnalytics').checked = !!p.allow_advanced_analytics;
    document.getElementById('planConfigModal').style.display = 'flex';
};

window.closePlanConfigModal = function() {
    document.getElementById('planConfigModal').style.display = 'none';
};

window.savePlanConfiguration = async function() {
    const alertEl = document.getElementById('planConfigAlert');
    const btn = document.getElementById('btnSavePlanConfig');
    alertEl.style.display = 'none';

    const gstRateRaw = parseFloat(document.getElementById('cfgPlanGstRate').value);
    if (isNaN(gstRateRaw) || gstRateRaw < 0 || gstRateRaw > 100) {
        alertEl.textContent = 'GST Rate must be a valid number between 0% and 100%.';
        alertEl.style.display = 'block';
        return;
    }

    const payload = {
        plan_id: parseInt(document.getElementById('cfgPlanId').value, 10),
        name: document.getElementById('cfgPlanName').value.trim(),
        price_inr: parseFloat(document.getElementById('cfgPlanMonthly').value),
        yearly_price_inr: parseFloat(document.getElementById('cfgPlanYearly').value),
        gst_rate_percent: parseFloat(gstRateRaw.toFixed(2)),
        max_agents: parseInt(document.getElementById('cfgPlanAgents').value, 10),
        monthly_messages_quota: parseInt(document.getElementById('cfgPlanMsgs').value, 10),
        max_team_members: parseInt(document.getElementById('cfgPlanTeam').value, 10),
        kb_storage_limit_mb: parseInt(document.getElementById('cfgPlanStorage').value, 10),
        allow_widget_customization: document.getElementById('cfgPermWidget').checked ? 1 : 0,
        allow_lead_capture: document.getElementById('cfgPermLead').checked ? 1 : 0,
        allow_human_handover: document.getElementById('cfgPermHandover').checked ? 1 : 0,
        allow_support_tickets: document.getElementById('cfgPermTickets').checked ? 1 : 0,
        allow_chat_translation: document.getElementById('cfgPermTranslation').checked ? 1 : 0,
        allow_advanced_analytics: document.getElementById('cfgPermAnalytics').checked ? 1 : 0
    };

    const ok = await AdminShell.confirmAction({
        title: 'Save Plan Updates',
        message: `Confirm saving plan updates for "${payload.name}"? Historical invoices and payments will not be modified.`,
        confirmText: 'Save Plan',
    });
    if (!ok) {
        return;
    }

    try {
        btn.disabled = true;
        btn.textContent = 'Saving...';
        const res = await fetch('/api/admin/subscriptions/plans.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: getHeaders(),
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            alertEl.textContent = data.error || 'Failed to save plan configuration.';
            alertEl.style.display = 'block';
            return;
        }
        AdminShell.showToast(data.message || 'Plan updated cleanly', 'success');
        closePlanConfigModal();
        refreshAllSubscriptions();
    } catch (_) {
        alertEl.textContent = 'Network error saving plan configuration.';
        alertEl.style.display = 'block';
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Plan Configuration';
    }
};

window.openTrialConfigModal = function() {
    if (!cachedTrialConfig) return;
    document.getElementById('trialConfigAlert').style.display = 'none';
    document.getElementById('trCfgEligible').value = cachedTrialConfig.trial_eligible ? '1' : '0';
    document.getElementById('trCfgDays').value = cachedTrialConfig.trial_days || 3;
    document.getElementById('trCfgAgents').value = cachedTrialConfig.max_agents || 1;
    document.getElementById('trCfgMsgs').value = cachedTrialConfig.monthly_messages_quota ?? 500;
    document.getElementById('trCfgTeam').value = cachedTrialConfig.max_team_members || 2;
    document.getElementById('trCfgStorage').value = cachedTrialConfig.kb_storage_limit_mb ?? 1;
    document.getElementById('trialConfigModal').style.display = 'flex';
};

window.closeTrialConfigModal = function() {
    document.getElementById('trialConfigModal').style.display = 'none';
};

window.saveTrialConfiguration = async function() {
    const alertEl = document.getElementById('trialConfigAlert');
    const btn = document.getElementById('btnSaveTrialConfig');
    alertEl.style.display = 'none';

    const payload = {
        trial_eligible: parseInt(document.getElementById('trCfgEligible').value, 10),
        trial_days: parseInt(document.getElementById('trCfgDays').value, 10),
        max_agents: parseInt(document.getElementById('trCfgAgents').value, 10),
        monthly_messages_quota: parseInt(document.getElementById('trCfgMsgs').value, 10),
        max_team_members: parseInt(document.getElementById('trCfgTeam').value, 10),
        kb_storage_limit_mb: parseInt(document.getElementById('trCfgStorage').value, 10)
    };

    const ok = await AdminShell.confirmAction({
        title: 'Update Free Trial Policy',
        message: 'Confirm updating Free Trial policy for future eligible activations? Existing trial_used records and trials remain unchanged.',
        confirmText: 'Update Policy',
    });
    if (!ok) {
        return;
    }

    try {
        btn.disabled = true;
        btn.textContent = 'Saving...';
        const res = await fetch('/api/admin/subscriptions/trial.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: getHeaders(),
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            alertEl.textContent = data.error || 'Failed to update trial configuration.';
            alertEl.style.display = 'block';
            return;
        }
        AdminShell.showToast(data.message || 'Trial policy updated cleanly', 'success');
        closeTrialConfigModal();
        refreshAllSubscriptions();
    } catch (_) {
        alertEl.textContent = 'Network error saving trial policy.';
        alertEl.style.display = 'block';
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Trial Policy';
    }
};

window.openLifecycleModal = function(orgId, actionType, orgName) {
    document.getElementById('lcConfirmAlert').style.display = 'none';
    document.getElementById('lcOrgId').value = orgId;
    document.getElementById('lcActionType').value = actionType;
    document.getElementById('lcReasonInput').value = '';
    const labels = {
        suspend: `Suspend "${orgName}" subscription? Active AI bots will pause and the 3-day deletion cooling window will begin (never auto-deletes).`,
        cancel: `Mark "${orgName}" subscription as canceled?`,
        reactivate: `Reactivate eligible subscription for "${orgName}"?`
    };
    document.getElementById('lcConfirmTitle').textContent = `Confirm ${actionType.toUpperCase()} Action`;
    document.getElementById('lcConfirmDesc').textContent = labels[actionType] || '';
    document.getElementById('lifecycleConfirmModal').style.display = 'flex';
};

window.closeLifecycleModal = function() {
    document.getElementById('lifecycleConfirmModal').style.display = 'none';
};

window.submitLifecycleAction = async function() {
    const alertEl = document.getElementById('lcConfirmAlert');
    const btn = document.getElementById('btnConfirmLifecycle');
    alertEl.style.display = 'none';

    const organization_id = parseInt(document.getElementById('lcOrgId').value, 10);
    const action = document.getElementById('lcActionType').value;
    const reason = (document.getElementById('lcReasonInput').value || '').trim();

    try {
        btn.disabled = true;
        btn.textContent = 'Processing...';
        const res = await fetch('/api/admin/subscriptions/lifecycle.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: getHeaders(),
            body: JSON.stringify({ organization_id, action, reason })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            alertEl.textContent = data.error || 'Lifecycle action rejected.';
            alertEl.style.display = 'block';
            return;
        }
        AdminShell.showToast(data.message || 'Lifecycle action recorded', 'success');
        closeLifecycleModal();
        closeSubDetailModal();
        refreshAllSubscriptions();
    } catch (_) {
        alertEl.textContent = 'Network error executing lifecycle action.';
        alertEl.style.display = 'block';
    } finally {
        btn.disabled = false;
        btn.textContent = 'Confirm Action';
    }
};

async function loadHistory() {
    const body = document.getElementById('subHistoryTableBody');
    if (!body) return;
    try {
        const res = await fetch('/api/admin/subscriptions/history.php?page=1&per_page=15', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            body.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#dc2626;">Unable to load audit history.</td></tr>';
            return;
        }
        const events = data.events || [];
        if (events.length === 0) {
            body.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted); padding:20px;">No subscription audit events recorded yet.</td></tr>';
            return;
        }
        body.innerHTML = events.map(ev => {
            const m = ev.metadata || {};
            const summary = m.reason || (m.previous_status && m.new_status ? `${m.previous_status} -> ${m.new_status}` : (m.plan_slug || m.plan_name || 'Updated'));
            return `
                <tr>
                    <td><code>#${ev.id}</code></td>
                    <td><span class="badge badge-info">${escapeHtml(ev.action)}</span></td>
                    <td>${ev.organization_name ? escapeHtml(ev.organization_name) : '<span style="color:var(--admin-text-muted);">Platform Config</span>'}</td>
                    <td style="font-size:0.8rem;">${escapeHtml(summary)}</td>
                    <td style="font-size:0.78rem; color:var(--admin-text-muted);">${m.admin_id ? `Admin #${m.admin_id}` : escapeHtml(ev.user_email || 'System')} • ${escapeHtml(ev.ip_address || '')}</td>
                    <td style="font-size:0.78rem; color:var(--admin-text-muted);">${escapeHtml(ev.created_at)}</td>
                </tr>
            `;
        }).join('');
    } catch (_) {
        body.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#dc2626;">Network error loading audit trail.</td></tr>';
    }
}
