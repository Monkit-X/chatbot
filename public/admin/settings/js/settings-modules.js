(() => {
    'use strict';

    function escapeHtml(val) {
        if (val === null || val === undefined) return '';
        return String(val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function sourceBadgeHtml(source) {
        const s = String(source || 'default').toLowerCase();
        if (s === 'env') return '<span class="cfg-badge badge-src-env" title="Resolved from environment">ENV</span>';
        if (s === 'db') return '<span class="cfg-badge badge-src-db" title="Resolved from MySQL system_settings">DB</span>';
        return '<span class="cfg-badge badge-src-default" title="Resolved from registry default">Default</span>';
    }

    function implementedBadgeHtml(key, def) {
        if (!def) return '';
        if (def.implemented === true) {
            const restart = def.restart_required ? '<span class="cfg-badge badge-warn">Requires Restart</span>' : '';
            return '<span class="cfg-badge badge-ok">Implemented</span>' + restart;
        }
        const isRef = ['billing_tax_rate', 'default_free_messages_quota', 'default_free_docs_quota', 'default_storage_mb'].includes(key);
        if (isRef) {
            return '<span class="cfg-badge badge-ref" title="Reference value only; plans table authoritative">Reference Only</span>';
        }
        return '<span class="cfg-badge badge-pending" title="Backend consumer/dispatcher not yet implemented">Pending Backend Integration</span>';
    }

    function applyRegistryMetadata(registry, effectiveConfig, isSuperAdmin) {
        const defs = (registry && registry.settings) ? registry.settings : {};
        const effMap = effectiveConfig || {};

        let implementedCount = 0;
        let pendingCount = 0;
        for (const def of Object.values(defs)) {
            if (def && def.implemented) implementedCount++;
            else pendingCount++;
        }

        // Update dynamic branding header badge strictly from live registry flags
        const brandingKeys = ['company_logo', 'platform_favicon', 'brand_primary_color', 'brand_secondary_color', 'brand_accent_color'];
        const brandingReady = brandingKeys.some((k) => defs[k] && defs[k].implemented === true);
        const brandingBadge = document.getElementById('brandingModuleStatusBadge');
        const brandingNotice = document.getElementById('brandingPendingNotice');
        if (brandingBadge) {
            brandingBadge.className = `cfg-badge ${brandingReady ? 'badge-ok' : 'badge-pending'}`;
            brandingBadge.textContent = brandingReady ? 'Active' : 'Pending Backend Integration';
        }
        if (brandingNotice) {
            brandingNotice.hidden = brandingReady;
        }

        document.querySelectorAll('[data-setting-key]').forEach((groupEl) => {
            const key = groupEl.getAttribute('data-setting-key');
            const def = defs[key];
            const eff = effMap[key];

            const badgeSlot = document.getElementById(`badges_${key}`) || groupEl.querySelector('.field-meta-badges');
            if (badgeSlot) {
                const src = eff ? eff.source : 'default';
                badgeSlot.innerHTML = (eff ? sourceBadgeHtml(src) : '') + (def ? implementedBadgeHtml(key, def) : '');
            }

            // Apply backend bounds & disabled/readonly state cleanly from registry metadata
            const control = groupEl.querySelector(`[name="${key}"]`) || groupEl.querySelector(`[data-mirror-key="${key}"]`);
            if (control && def) {
                if (typeof def.min === 'number' && control.type === 'number') control.min = String(def.min);
                if (typeof def.max === 'number' && control.type === 'number') control.max = String(def.max);
                if (typeof def.max_len === 'number' && (control.tagName === 'TEXTAREA' || control.type === 'text')) {
                    control.maxLength = def.max_len;
                }

                // Restrict controls that are non-editable, unimplemented in backend, or read-only for Sub Admin
                const isVectorLock = key === 'default_embedding_model' || key === 'vector_dimension';
                const canEdit = Boolean(isSuperAdmin && def.editable && def.implemented && !isVectorLock);
                control.disabled = !canEdit;
                control.dataset.registryImplemented = def.implemented ? 'true' : 'false';

                // Update hint with live default & effective values where helpful
                const metaEl = document.getElementById(`meta_${key}`);
                if (metaEl && eff && !def.secret) {
                    const defStr = (def.default !== undefined && def.default !== '') ? `Default: ${def.default}` : '';
                    const effStr = (eff.effective_value !== undefined && eff.effective_value !== '') ? `Effective: ${eff.effective_value}` : '';
                    const baseText = metaEl.dataset.baseText || metaEl.textContent.trim();
                    metaEl.dataset.baseText = baseText;
                    const parts = [baseText];
                    if (defStr) parts.push(defStr);
                    if (effStr) parts.push(effStr);
                    metaEl.textContent = parts.join(' • ');
                }
            }

            // Secret status display (never expose value)
            if (def && def.secret) {
                const statusEl = document.getElementById(`status_secret_${key}`);
                if (statusEl) {
                    const hasSecret = Boolean(eff && eff.has_value);
                    const isEnc = Boolean(eff && eff.is_encrypted);
                    statusEl.innerHTML = hasSecret
                        ? `<span class="cfg-badge badge-ok">Configured ${isEnc ? '(AES-256-GCM Encrypted)' : ''}</span> Leave input empty to preserve existing secret.`
                        : '<span class="cfg-badge badge-unavail">Not Configured</span> Enter a value only if switching to DB mode.';
                }
                const repEl = document.getElementById(`replace_${key}`);
                if (repEl) {
                    repEl.disabled = !Boolean(isSuperAdmin && def.editable);
                }
            }
        });

        // Apply mirror for sse_timeout_seconds in AI section
        const aiSseEl = document.getElementById('setting_sse_timeout_seconds_ai');
        if (aiSseEl && defs.sse_timeout_seconds) {
            aiSseEl.disabled = !Boolean(isSuperAdmin && defs.sse_timeout_seconds.editable && defs.sse_timeout_seconds.implemented);
        }

        return { implementedCount, pendingCount };
    }

    function renderCustomerDefaultsPlan(subData) {
        const container = document.getElementById('customerDefaultsPlanBox');
        if (!container) return;
        if (!subData || !subData.success) {
            container.innerHTML = '<div class="kpi-mini-card"><div class="kpi-mini-label">Plans Data</div><div class="kpi-mini-val" style="font-size:0.95rem;">Unavailable</div></div>';
            return;
        }
        const plans = Array.isArray(subData.plans) ? subData.plans : [];
        const freePlan = plans.find((p) => (p.slug || '').toLowerCase() === 'free') || plans[0];
        const trialDays = subData.trial_config?.trial_days ?? freePlan?.trial_days ?? '—';

        container.innerHTML = `
            <div class="kpi-mini-card">
                <div class="kpi-mini-label">Default Customer Plan</div>
                <div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(freePlan ? freePlan.name : 'Free / Trial')}</div>
                <div class="kpi-mini-sub">From authoritative <code>plans</code> table</div>
            </div>
            <div class="kpi-mini-card">
                <div class="kpi-mini-label">Default Trial Duration</div>
                <div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(trialDays)} days</div>
                <div class="kpi-mini-sub">Subscription engine configuration</div>
            </div>
            <div class="kpi-mini-card">
                <div class="kpi-mini-label">Plan Agents / Msg Quota</div>
                <div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(freePlan?.max_agents ?? '—')} agents / ${escapeHtml(freePlan?.monthly_messages_quota ?? '—')} msgs</div>
                <div class="kpi-mini-sub">Storage: ${escapeHtml(freePlan?.kb_storage_limit_mb ?? '—')} MB • Team: ${escapeHtml(freePlan?.max_team_members ?? '—')}</div>
            </div>
        `;
    }

    function renderPlansTable(plans) {
        const container = document.getElementById('plansTableContainer');
        if (!container) return;
        if (!Array.isArray(plans) || plans.length === 0) {
            container.innerHTML = '<div style="padding:18px;color:#64748b;">No plans returned by Subscriptions API.</div>';
            return;
        }

        const rows = plans.map((p) => {
            let features = [];
            try {
                const parsed = typeof p.feature_flags === 'string' ? JSON.parse(p.feature_flags) : (p.feature_flags || {});
                features = Object.entries(parsed).filter(([, v]) => Boolean(v)).map(([k]) => escapeHtml(k));
            } catch (_) {}
            const activeBadge = (p.is_active === 1 || p.is_active === true || p.status === 'active')
                ? '<span class="cfg-badge badge-ok">Active</span>'
                : '<span class="cfg-badge badge-unavail">Inactive</span>';

            return `
                <tr>
                    <td><strong>${escapeHtml(p.name)}</strong><br><span style="font-size:0.75rem;color:#64748b;">${escapeHtml(p.slug)}</span></td>
                    <td>${activeBadge}</td>
                    <td>₹${escapeHtml(p.price_inr ?? 0)} / mo</td>
                    <td>₹${escapeHtml(p.yearly_price_inr ?? 0)} / yr</td>
                    <td>${escapeHtml(p.gst_rate_percent ?? 18)}% GST</td>
                    <td>${escapeHtml(p.max_agents ?? '—')}</td>
                    <td>${escapeHtml(p.monthly_messages_quota ?? '—')}</td>
                    <td>${escapeHtml(p.max_team_members ?? '—')}</td>
                    <td>${escapeHtml(p.kb_storage_limit_mb ?? '—')} MB</td>
                    <td><div style="display:flex;gap:4px;flex-wrap:wrap;">${features.map((f) => `<span class="cfg-badge badge-src-default">${f}</span>`).join('') || '<span style="color:#94a3b8;">Standard</span>'}</div></td>
                </tr>
            `;
        }).join('');

        container.innerHTML = `
            <table class="settings-table">
                <thead>
                    <tr>
                        <th>Plan</th><th>Status</th><th>Monthly</th><th>Annual</th><th>Tax Rule</th>
                        <th>AI Agents</th><th>Messages/mo</th><th>Team Seats</th><th>Storage</th><th>Enabled Feature Keys</th>
                    </tr>
                </thead>
                <tbody>${rows}</tbody>
            </table>
        `;
    }

    function renderBillingDiagnostics(diagnostics, effectiveConfig) {
        const strip = document.getElementById('billingDiagnosticsStrip');
        const badge = document.getElementById('billingGatewaySourceBadge');
        const rzp = diagnostics?.providers?.razorpay;
        if (!strip) return;

        if (!rzp) {
            strip.innerHTML = '<div class="kpi-mini-card"><div class="kpi-mini-label">Gateway Diagnostics</div><div class="kpi-mini-val" style="font-size:0.95rem;">Super Admin Required</div></div>';
            return;
        }

        const srcUpper = String(rzp.source || 'env').toUpperCase();
        if (badge) {
            badge.textContent = `Source: ${srcUpper}`;
            badge.className = `cfg-badge ${rzp.source === 'db' ? 'badge-src-db' : 'badge-src-env'}`;
        }

        const keySecHas = Boolean(effectiveConfig?.razorpay_key_secret?.has_value);
        const whSecHas = Boolean(effectiveConfig?.razorpay_webhook_secret?.has_value);

        strip.innerHTML = `
            <div class="kpi-mini-card"><div class="kpi-mini-label">Gateway Switch (ENV)</div><div class="kpi-mini-val" style="font-size:1rem;">${rzp.gateway_enabled ? 'Enabled' : 'Disabled'}</div><div class="kpi-mini-sub">PAYMENT_GATEWAY_ENABLED</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Effective Mode</div><div class="kpi-mini-val" style="font-size:1rem;">${escapeHtml(String(rzp.mode || 'test').toUpperCase())}</div><div class="kpi-mini-sub">Source: ${escapeHtml(srcUpper)}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Credentials Ready</div><div class="kpi-mini-val" style="font-size:1rem;">${rzp.credentials_ready ? 'Configured' : 'Not Configured'}</div><div class="kpi-mini-sub">${rzp.error ? escapeHtml(rzp.error) : 'No secret leakage'}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">DB Encrypted Secrets</div><div class="kpi-mini-val" style="font-size:0.95rem;">Key: ${keySecHas ? 'Set' : 'Unset'} | WH: ${whSecHas ? 'Set' : 'Unset'}</div><div class="kpi-mini-sub">AES-256-GCM at rest</div></div>
        `;
    }

    function renderAiProviders(diagnostics, health, effectiveConfig) {
        const grid = document.getElementById('aiRuntimeTelemetryGrid');
        const liveBadge = document.getElementById('ollamaLiveBadge');
        const selectEl = document.getElementById('setting_default_llm_model');
        const ai = diagnostics?.ai_runtime;
        const hAi = health?.checks?.ai_runtime;

        if (liveBadge) {
            const ok = hAi && hAi.status === 'ok';
            liveBadge.className = `cfg-badge ${ok ? 'badge-ok' : 'badge-warn'}`;
            liveBadge.textContent = ok
                ? `Ollama Online (${hAi.models_available ?? 0} models, ${hAi.latency_ms ?? 0}ms)`
                : (hAi ? `Ollama ${hAi.status}` : 'Diagnostics Pending');
        }

        if (grid) {
            if (!ai) {
                grid.innerHTML = '<div class="kpi-mini-card"><div class="kpi-mini-label">AI Runtime</div><div class="kpi-mini-val" style="font-size:0.95rem;">Super Admin Required</div></div>';
            } else {
                const legacyMismatch = ai.configured_default_model && ai.effective_runnable_model &&
                    ai.configured_default_model.toLowerCase() !== ai.effective_runnable_model.toLowerCase();
                const metaHint = document.getElementById('meta_default_llm_model');
                if (metaHint) {
                    metaHint.textContent = `Only installed Ollama chat models can be saved. • Runnable model: ${ai.effective_runnable_model}` +
                        (legacyMismatch ? ` (DB configured legacy: ${ai.configured_default_model})` : '');
                }
                grid.innerHTML = `
                    <div class="kpi-mini-card"><div class="kpi-mini-label">Effective Runnable Model</div><div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(ai.effective_runnable_model)}</div><div class="kpi-mini-sub">Active inference model</div></div>
                    <div class="kpi-mini-card"><div class="kpi-mini-label">Configured DB Value</div><div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(ai.configured_default_model)}</div><div class="kpi-mini-sub">${legacyMismatch ? 'Legacy value auto-mapped to installed model' : 'Matches runnable model'}</div></div>
                    <div class="kpi-mini-card"><div class="kpi-mini-label">Installed Chat Models</div><div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml((ai.installed_chat_models || []).length)}</div><div class="kpi-mini-sub">${escapeHtml((ai.installed_chat_models || []).join(', ') || 'None')}</div></div>
                    <div class="kpi-mini-card"><div class="kpi-mini-label">Embedding Lock</div><div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(ai.embedding_model)} (${escapeHtml(ai.vector_dimension)}d)</div><div class="kpi-mini-sub">Qdrant compatibility locked</div></div>
                `;
            }
        }

        if (selectEl && ai) {
            const installed = Array.isArray(ai.installed_chat_models) ? ai.installed_chat_models : [];
            const configured = String(ai.configured_default_model || '');
            let optsHtml = '';
            const hasConfiguredInstalled = installed.some((m) => m.toLowerCase() === configured.toLowerCase());

            if (configured && !hasConfiguredInstalled) {
                optsHtml += `<option value="${escapeHtml(configured)}" disabled selected>${escapeHtml(configured)} (Configured in DB — Not Installed)</option>`;
            }
            installed.forEach((modelName) => {
                if (modelName.toLowerCase().includes('embed')) return;
                const isSelected = modelName.toLowerCase() === configured.toLowerCase() || (!hasConfiguredInstalled && modelName === ai.effective_runnable_model);
                optsHtml += `<option value="${escapeHtml(modelName)}"${isSelected ? ' selected' : ''}>${escapeHtml(modelName)}</option>`;
            });
            selectEl.innerHTML = optsHtml || '<option value="" disabled>No chat models detected</option>';
            selectEl.dataset.initialValue = selectEl.value;
        }
    }

    function renderAiUsage(usageData) {
        const kpiGrid = document.getElementById('aiUsageKpiGrid');
        const modelWrap = document.getElementById('aiUsageModelTable');
        const tenantWrap = document.getElementById('aiUsageTenantTable');
        if (!kpiGrid) return;

        if (!usageData || !usageData.success) {
            kpiGrid.innerHTML = '<div class="kpi-mini-card"><div class="kpi-mini-label">Usage Telemetry</div><div class="kpi-mini-val" style="font-size:0.95rem;">Unavailable</div></div>';
            return;
        }

        const gs = usageData.global_stats || {};
        const promptTok = Number(gs.total_prompt_tokens || 0);
        const compTok = Number(gs.total_completion_tokens || 0);
        const totalTok = promptTok + compTok;
        const avgLatency = Math.round(Number(gs.avg_latency_ms || 0));
        const totalErrors = Number(usageData.errors?.total_errors || 0);

        kpiGrid.innerHTML = `
            <div class="kpi-mini-card"><div class="kpi-mini-label">Total AI Requests</div><div class="kpi-mini-val">${escapeHtml(Number(gs.total_requests || 0).toLocaleString())}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Prompt Tokens</div><div class="kpi-mini-val">${escapeHtml(promptTok.toLocaleString())}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Completion Tokens</div><div class="kpi-mini-val">${escapeHtml(compTok.toLocaleString())}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Total Tokens</div><div class="kpi-mini-val">${escapeHtml(totalTok.toLocaleString())}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Avg Latency</div><div class="kpi-mini-val">${escapeHtml(avgLatency)} ms</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Logged Errors</div><div class="kpi-mini-val">${escapeHtml(totalErrors.toLocaleString())}</div></div>
        `;

        if (modelWrap) {
            const models = Array.isArray(usageData.models) ? usageData.models : [];
            modelWrap.innerHTML = models.length
                ? `<table class="settings-table"><thead><tr><th>Model</th><th>Requests</th><th>Prompt</th><th>Completion</th></tr></thead><tbody>${models.map((m) => `<tr><td>${escapeHtml(m.model_name)}</td><td>${escapeHtml(m.request_count)}</td><td>${escapeHtml(m.prompt_tokens)}</td><td>${escapeHtml(m.completion_tokens)}</td></tr>`).join('')}</tbody></table>`
                : '<div style="padding:14px;color:#64748b;">No model request logs recorded yet.</div>';
        }

        if (tenantWrap) {
            const tenants = Array.isArray(usageData.tenants_usage) ? usageData.tenants_usage.slice(0, 8) : [];
            tenantWrap.innerHTML = tenants.length
                ? `<table class="settings-table"><thead><tr><th>Organization</th><th>Plan</th><th>30d Msgs</th><th>Quota %</th></tr></thead><tbody>${tenants.map((t) => `<tr><td>${escapeHtml(t.organization_name)}</td><td>${escapeHtml(t.plan_name || '—')}</td><td>${escapeHtml(t.messages_last_30d)} / ${escapeHtml(t.monthly_messages_quota ?? '—')}</td><td>${escapeHtml(t.quota_pct)}%</td></tr>`).join('')}</tbody></table>`
                : '<div style="padding:14px;color:#64748b;">No active customer usage rows.</div>';
        }
    }

    function renderChannels(intData, diagnostics) {
        const grid = document.getElementById('channelsInventoryContainer');
        if (!grid) return;

        if (!intData || !intData.success) {
            grid.innerHTML = '<div class="feature-item-box">Channel telemetry unavailable.</div>';
            return;
        }

        const channels = Array.isArray(intData.channels) ? intData.channels.slice() : [];
        const smtpDiag = diagnostics?.providers?.smtp;

        // Cross-check email status honestly with MAIL_ENABLED & SMTP readiness
        channels.forEach((ch) => {
            if (ch.id === 'email' && smtpDiag) {
                ch.status = (smtpDiag.mail_enabled && smtpDiag.credentials_ready) ? 'active' : 'partially_configured';
                ch.details = `MAIL_ENABLED=${smtpDiag.mail_enabled ? 'true' : 'false'} • Source=${String(smtpDiag.source || 'env').toUpperCase()}`;
            }
        });

        // Explicitly surface Voice channel status cleanly (not deployed in backend)
        if (!channels.some((c) => c.id === 'voice')) {
            channels.push({
                id: 'voice',
                name: 'Voice AI Channel',
                type: 'Telephony / SIP / WebRTC',
                status: 'unsupported',
                active_instances: 0,
                description: 'Voice streaming transport is not deployed in this release.',
                details: 'Unsupported — no backend voice gateway service configured'
            });
        }

        const statusBadge = (st) => {
            const s = String(st || '').toLowerCase();
            if (s === 'operational' || s === 'active') return '<span class="cfg-badge badge-ok">Active</span>';
            if (s === 'ready') return '<span class="cfg-badge badge-src-env">Configured / Standby</span>';
            if (s === 'beta' || s === 'partially_configured') return '<span class="cfg-badge badge-warn">Partially Configured</span>';
            if (s === 'not_configured') return '<span class="cfg-badge badge-unavail">Not Configured</span>';
            if (s === 'unsupported') return '<span class="cfg-badge badge-unavail">Unsupported</span>';
            return `<span class="cfg-badge badge-unavail">${escapeHtml(st)}</span>`;
        };

        grid.innerHTML = channels.map((ch) => `
            <div class="feature-item-box">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                    <strong style="font-size:0.9rem;color:#0f172a;">${escapeHtml(ch.name)}</strong>
                    ${statusBadge(ch.status)}
                </div>
                <div style="font-size:0.75rem;color:#64748b;">${escapeHtml(ch.type)} • Active instances: <strong>${escapeHtml(ch.active_instances ?? 0)}</strong></div>
                <div style="font-size:0.78rem;color:#334155;">${escapeHtml(ch.details || ch.description || '')}</div>
            </div>
        `).join('');
    }

    function renderSmtpDiagnostics(diagnostics, effectiveConfig) {
        const strip = document.getElementById('smtpDiagnosticsStrip');
        const smtp = diagnostics?.providers?.smtp;
        if (!strip) return;

        if (!smtp) {
            strip.innerHTML = '<div class="kpi-mini-card"><div class="kpi-mini-label">SMTP Status</div><div class="kpi-mini-val" style="font-size:0.95rem;">Super Admin Required</div></div>';
            return;
        }

        const passSet = Boolean(effectiveConfig?.smtp_password?.has_value);
        strip.innerHTML = `
            <div class="kpi-mini-card"><div class="kpi-mini-label">Kill Switch (MAIL_ENABLED)</div><div class="kpi-mini-val" style="font-size:1rem;">${smtp.mail_enabled ? 'Enabled' : 'Disabled'}</div><div class="kpi-mini-sub">Env authoritative flag</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Credential Source</div><div class="kpi-mini-val" style="font-size:1rem;">${escapeHtml(String(smtp.source || 'env').toUpperCase())}</div><div class="kpi-mini-sub">${smtp.credentials_ready ? 'Ready' : 'Host/Secret incomplete'}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">DB Password Stored</div><div class="kpi-mini-val" style="font-size:1rem;">${passSet ? 'Configured' : 'Not Configured'}</div><div class="kpi-mini-sub">Never displayed in UI</div></div>
        `;
    }

    function renderSecurityTeamAndEvents(teamData, auditData, auditForbidden) {
        const teamSummary = document.getElementById('securityTeamSummary');
        const eventsWrap = document.getElementById('securityEventsTable');

        if (teamSummary) {
            const admins = Array.isArray(teamData?.admins) ? teamData.admins : [];
            const supers = admins.filter((a) => a.role === 'super_admin').length;
            const subs = admins.filter((a) => a.role !== 'super_admin').length;
            const currentRole = teamData?.current_admin?.is_super_admin ? 'Super Admin' : 'Sub Admin';
            teamSummary.innerHTML = `
                <div class="kpi-mini-card"><div class="kpi-mini-label">Signed-In Clearance</div><div class="kpi-mini-val" style="font-size:1.05rem;">${escapeHtml(currentRole)}</div></div>
                <div class="kpi-mini-card"><div class="kpi-mini-label">Super Admins</div><div class="kpi-mini-val">${escapeHtml(supers)}</div></div>
                <div class="kpi-mini-card"><div class="kpi-mini-label">Sub Admins</div><div class="kpi-mini-val">${escapeHtml(subs)}</div></div>
            `;
        }

        if (eventsWrap) {
            if (auditForbidden) {
                eventsWrap.innerHTML = '<div style="padding:14px;color:#64748b;">Audit log events require Super Admin privileges.</div>';
                return;
            }
            const logs = Array.isArray(auditData?.logs) ? auditData.logs.slice(0, 8) : [];
            eventsWrap.innerHTML = logs.length
                ? `<table class="settings-table"><thead><tr><th>Timestamp</th><th>Action</th><th>Resource</th><th>IP</th></tr></thead><tbody>${logs.map((l) => `<tr><td>${escapeHtml(l.created_at)}</td><td><code>${escapeHtml(l.action)}</code></td><td>${escapeHtml(l.resource_type)} #${escapeHtml(l.resource_id ?? '—')}</td><td>${escapeHtml(l.ip_address || '—')}</td></tr>`).join('')}</tbody></table>`
                : '<div style="padding:14px;color:#64748b;">No recent admin security events logged.</div>';
        }
    }

    function renderNotifications(notifData) {
        const wrap = document.getElementById('notificationsFeedContainer');
        if (!wrap) return;
        const items = Array.isArray(notifData?.notifications) ? notifData.notifications : [];
        wrap.innerHTML = items.length
            ? `<table class="settings-table"><thead><tr><th>Type</th><th>Event</th><th>Details</th><th>Timestamp</th></tr></thead><tbody>${items.map((n) => `<tr><td><span class="cfg-badge badge-src-default">${escapeHtml(n.type || 'system')}</span></td><td>${escapeHtml(n.title)}</td><td>${escapeHtml(n.description || n.message || '')}</td><td>${escapeHtml(n.created_at || '')}</td></tr>`).join('')}</tbody></table>`
            : '<div style="padding:14px;color:#64748b;">No recent platform notifications found.</div>';
    }

    function renderMonitoringHealth(health, diagnostics, integrations) {
        const grid = document.getElementById('monitoringHealthGrid');
        const overallBadge = document.getElementById('monitoringOverallBadge');
        const schedWrap = document.getElementById('monitoringSchedulerTableWrap');
        const oauthWrap = document.getElementById('monitoringOAuthRenewalWrap');
        if (!grid) return;

        const c = health?.checks || {};
        const cache = diagnostics?.cache;
        const enc = diagnostics?.encryption;
        const whStats = integrations?.webhook_stats;
        const overall = String(health?.status || 'unknown').toLowerCase();

        if (overallBadge) {
            if (overall === 'healthy') {
                overallBadge.className = 'cfg-badge badge-ok';
                overallBadge.textContent = 'System Healthy';
            } else if (overall === 'degraded') {
                overallBadge.className = 'cfg-badge badge-warn';
                overallBadge.textContent = 'System Degraded';
            } else {
                overallBadge.className = 'cfg-badge badge-danger';
                overallBadge.textContent = 'System Unhealthy';
            }
        }

        const dotFor = (st) => {
            const s = String(st || '').toLowerCase();
            if (s === 'ok' || s === 'healthy') return 'ok';
            if (s === 'not_configured' || s === 'unknown') return 'neutral';
            if (s === 'error' || s === 'unhealthy' || s === 'unavailable' || s === 'down') return 'down';
            return 'warn';
        };

        const rInfo = c.redis || {};
        const rStatus = String(rInfo.status || (rInfo.configured === false ? 'not_configured' : 'unknown')).toLowerCase();
        const rDot = rStatus === 'healthy' ? 'ok' : (rStatus === 'not_configured' ? 'neutral' : (rStatus === 'unavailable' && rInfo.mysql_fallback_active ? 'warn' : (rStatus === 'unavailable' ? 'down' : 'warn')));
        const rLabel = rStatus === 'healthy'
            ? `Healthy (${rInfo.latency_ms ?? 0}ms)`
            : (rStatus === 'unavailable' && rInfo.mysql_fallback_active
                ? 'Unavailable (MySQL Fallback Active)'
                : (rStatus === 'not_configured' ? 'Not Configured' : rStatus));

        const wInfo = c.worker || {};
        const cqInfo = c.channel_queue || {};
        const wState = String(wInfo.state || (cqInfo.worker_alive ? 'running' : 'missing'));
        const wDot = wInfo.alive ? 'ok' : (wInfo.status === 'unavailable' ? 'down' : 'warn');
        const wStatusText = wInfo.alive
            ? `Running (${wInfo.heartbeat_source || 'heartbeat'}${wInfo.age_seconds !== null && wInfo.age_seconds !== undefined ? `, ${wInfo.age_seconds}s ago` : ''})`
            : (wState === 'stale' ? `Stale Heartbeat (${wInfo.age_seconds ?? '?'}s old)` : (wState === 'database_unavailable' ? 'Database Unavailable' : 'Stopped / Missing Heartbeat'));

        const schInfo = c.scheduler || {};
        const schCounts = schInfo.counts || {};
        const schDot = schInfo.status === 'healthy' ? 'ok' : (schInfo.status === 'unavailable' ? 'down' : 'warn');

        const oaInfo = c.oauth_renewal || {};
        const oaDot = oaInfo.status === 'healthy' ? 'ok' : (oaInfo.status === 'not_configured' ? 'neutral' : (oaInfo.status === 'unavailable' ? 'down' : 'warn'));

        const emInfo = c.email_subscriptions || {};
        const emDot = emInfo.status === 'healthy' ? 'ok' : (emInfo.status === 'not_configured' ? 'neutral' : (emInfo.status === 'unavailable' ? 'down' : 'warn'));

        const cards = [
            {
                name: 'PHP Application Runtime',
                dot: dotFor(overall),
                status: overall === 'healthy' ? 'Healthy' : (overall === 'degraded' ? 'Degraded' : (overall === 'unhealthy' ? 'Unhealthy' : 'Unknown')),
                detail: health?.php_version ? `PHP ${health.php_version} (${health.environment || 'env'})` : `Env: ${health?.environment || 'production'}`
            },
            {
                name: 'MySQL Database',
                dot: c.database?.status === 'ok' ? 'ok' : 'down',
                status: c.database?.status === 'ok' ? `Connected (${c.database.latency_ms}ms)` : 'Unavailable',
                detail: diagnostics?.database ? `${diagnostics.database.stored_settings_count} settings rows` : 'Primary RDBMS'
            },
            {
                name: 'Redis Cache / Queue',
                dot: rDot,
                status: rLabel,
                detail: rInfo.detail || (rInfo.mysql_fallback_active ? 'Operating on MySQL queue & heartbeat fallback' : 'Channel queue & heartbeat store')
            },
            {
                name: 'Channel Worker Daemon',
                dot: wDot,
                status: wStatusText,
                detail: `Pending: ${cqInfo.pending ?? 0} | Running: ${cqInfo.running ?? 0} | Retrying: ${cqInfo.retrying ?? 0} | Failed: ${cqInfo.failed ?? 0} | Stuck: ${cqInfo.stuck ?? 0}`
            },
            {
                name: 'Channel Scheduler',
                dot: schDot,
                status: schInfo.status === 'healthy' ? `Healthy (${schCounts.healthy ?? 0}/${schInfo.total_tasks ?? 4} tasks)` : `Degraded (${schCounts.overdue ?? 0} overdue, ${(schCounts.backoff ?? 0) + (schCounts.failing ?? 0)} failing, ${schCounts.permanent_failed ?? 0} permanent)`,
                detail: `Missing telemetry: ${schCounts.missing_telemetry ?? 0}`
            },
            {
                name: 'OAuth Refresh Policy',
                dot: oaDot,
                status: oaInfo.status === 'not_configured' ? 'Optional Providers Unconfigured' : (oaInfo.status === 'healthy' ? 'Healthy' : 'Degraded'),
                detail: `Buffer: ${oaInfo.refresh_buffer_seconds ?? 300}s | Gmail: ${oaInfo.providers?.gmail?.state ?? 'unknown'} | M365: ${oaInfo.providers?.microsoft?.state ?? 'unknown'}`
            },
            {
                name: 'Email Push Subscriptions',
                dot: emDot,
                status: emInfo.status === 'not_configured' ? 'Optional Providers Unconfigured' : (emInfo.status === 'healthy' ? 'Healthy' : 'Degraded'),
                detail: `Gmail Watch: ${emInfo.providers?.gmail?.state ?? 'unknown'} | MS Graph: ${emInfo.providers?.microsoft?.state ?? 'unknown'}`
            },
            {
                name: 'Qdrant Vector DB',
                dot: c.vector_store?.status === 'ok' ? 'ok' : 'warn',
                status: c.vector_store?.status === 'ok' ? `Online (${c.vector_store.latency_ms}ms)` : (c.vector_store?.status || 'Unknown'),
                detail: integrations?.platform_services?.qdrant?.details || '768-dim vector collections'
            },
            {
                name: 'Ollama AI Engine',
                dot: c.ai_runtime?.status === 'ok' ? 'ok' : 'warn',
                status: c.ai_runtime?.status === 'ok' ? `Online (${c.ai_runtime.models_available} models, ${c.ai_runtime.latency_ms}ms)` : 'Unavailable',
                detail: diagnostics?.ai_runtime ? `Runnable: ${diagnostics.ai_runtime.effective_runnable_model}` : 'Local LLM inference'
            },
            {
                name: 'Automation Queue',
                dot: c.automation_queue?.status === 'ok' ? 'ok' : 'warn',
                status: c.automation_queue ? `${c.automation_queue.status} (${c.automation_queue.pending ?? 0} pending)` : 'Unknown',
                detail: c.automation_queue ? `Running: ${c.automation_queue.running ?? 0} | Failed: ${c.automation_queue.failed ?? 0} | Stuck: ${c.automation_queue.stuck ?? 0}` : ''
            },
            {
                name: 'Storage & Permissions',
                dot: c.storage?.writable ? 'ok' : 'down',
                status: c.storage?.writable ? 'Writable' : 'Read-Only Error',
                detail: 'storage/logs, backups, cache (0770/0640)'
            },
            {
                name: 'Settings Cache',
                dot: cache ? 'ok' : 'neutral',
                status: cache ? `File Cache (${cache.last_layer}, ${cache.ttl_seconds}s TTL)` : 'Super Admin Diagnostics Required',
                detail: cache ? `APCu: ${cache.apcu_available ? 'Yes' : 'No'} | Hits: ${cache.hits} / Misses: ${cache.misses}` : ''
            },
            {
                name: 'Webhook Processing',
                dot: whStats ? 'ok' : 'neutral',
                status: whStats ? `${whStats.delivery_rate}% success (${whStats.active_webhooks} active)` : 'Unavailable',
                detail: whStats ? `Total deliveries: ${whStats.total_deliveries}` : ''
            },
            {
                name: 'Encryption Boundaries',
                dot: enc?.app_encryption_key_configured ? 'ok' : 'down',
                status: enc ? (enc.app_encryption_key_configured ? 'APP_ENCRYPTION_KEY Configured' : 'Key Missing') : 'Super Admin Only',
                detail: enc ? `APP_KEY: ${enc.app_key_configured ? 'Set' : 'Unset'} | TRUSTED_PROXIES: ${enc.trusted_proxies_configured ? 'Set' : 'Unset'}` : ''
            }
        ];

        grid.innerHTML = cards.map((card) => `
            <div class="health-status-box">
                <span class="health-dot-pill ${card.dot === 'ok' ? '' : card.dot}"></span>
                <div>
                    <div style="font-size:0.84rem;font-weight:700;color:#0f172a;">${escapeHtml(card.name)}</div>
                    <div style="font-size:0.8rem;color:#334155;font-weight:600;margin-top:2px;">${escapeHtml(card.status)}</div>
                    ${card.detail ? `<div style="font-size:0.74rem;color:#64748b;margin-top:2px;">${escapeHtml(card.detail)}</div>` : ''}
                </div>
            </div>
        `).join('');

        if (schedWrap) {
            const taskEntries = Object.entries(schInfo.tasks || {});
            schedWrap.innerHTML = taskEntries.length
                ? `<table class="settings-table">
                    <thead><tr><th>Scheduler Task</th><th>State</th><th>Last Success (UTC)</th><th>Next Scheduled (UTC)</th><th>Failures</th><th>Category / Diagnostic Note</th></tr></thead>
                    <tbody>${taskEntries.map(([name, t]) => {
                        const st = String(t.state || t.last_status || 'unknown');
                        const badgeCls = t.status === 'healthy' ? 'badge-ok' : (t.permanent_failed ? 'badge-danger' : 'badge-warn');
                        const note = t.last_error
                            ? escapeHtml(t.last_error)
                            : (t.overdue ? `Overdue by ${Number(t.overdue_seconds || 0)}s` : (t.backoff_active ? `Backoff ${Number(t.backoff_seconds || 0)}s` : 'On schedule'));
                        return `<tr>
                            <td><code>${escapeHtml(name)}</code><br><span style="font-size:0.72rem;color:#64748b;">Every ${Number(t.cadence_seconds || 60)}s</span></td>
                            <td><span class="cfg-badge ${badgeCls}">${escapeHtml(st)}</span></td>
                            <td>${escapeHtml(t.last_success_at || '—')}</td>
                            <td>${escapeHtml(t.next_run_at || '—')}</td>
                            <td>${Number(t.consecutive_failures || 0)}</td>
                            <td style="font-size:0.76rem;color:#475569;max-width:300px;word-break:break-word;">${note}</td>
                        </tr>`;
                    }).join('')}</tbody>
                </table>`
                : '<div style="padding:14px;color:#64748b;">Scheduler telemetry unavailable.</div>';
        }

        if (oauthWrap) {
            const provRows = ['gmail', 'microsoft'].map((prov) => {
                const oa = oaInfo.providers?.[prov] || {};
                const em = emInfo.providers?.[prov] || {};
                const cts = em.counts || {};
                const oaBadge = oa.status === 'healthy' ? 'badge-ok' : (oa.status === 'not_configured' ? 'badge-unavail' : 'badge-warn');
                const emBadge = em.status === 'healthy' ? 'badge-ok' : (em.status === 'not_configured' ? 'badge-unavail' : 'badge-warn');
                const allIssues = [...(Array.isArray(oa.issues) ? oa.issues : []), ...(Array.isArray(em.issues) ? em.issues : [])];
                const issueSummary = allIssues.length
                    ? allIssues.slice(0, 3).map((iss) => `${iss.category || iss.state}${iss.retry_after_seconds ? ` (retry ${iss.retry_after_seconds}s)` : ''}${iss.error ? ': ' + iss.error : ''}`).join(' | ')
                    : (oa.configured ? 'No active failures' : 'Env credentials not configured');

                return `<tr>
                    <td><strong>${prov === 'gmail' ? 'Google Gmail' : 'Microsoft 365'}</strong></td>
                    <td><span class="cfg-badge ${oaBadge}">${escapeHtml(oa.state || 'unknown')}</span><br><span style="font-size:0.72rem;color:#64748b;">Active: ${Number(oa.active_integrations || 0)} | Cooldown: ${Number(oa.cooldown_active || 0)} | Perm: ${Number(oa.permanent_failures || 0)}</span></td>
                    <td><span class="cfg-badge ${emBadge}">${escapeHtml(em.state || 'unknown')}</span><br><span style="font-size:0.72rem;color:#64748b;">Active: ${Number(cts.active || 0)} | Exp: ${Number(cts.expiring || 0)}/${Number(cts.expired || 0)} | Failed: ${Number((cts.renewal_failed || 0) + (cts.permanent_failed || 0))}</span></td>
                    <td style="font-size:0.76rem;color:#475569;max-width:340px;word-break:break-word;">${escapeHtml(issueSummary)}</td>
                </tr>`;
            }).join('');

            oauthWrap.innerHTML = `<table class="settings-table">
                <thead><tr><th>Email Provider</th><th>OAuth Refresh Status</th><th>Watch / Subscription Renewal</th><th>Sanitized Status Summary</th></tr></thead>
                <tbody>${provRows}</tbody>
            </table>`;
        }
    }

    function renderAuditViewer(auditData, forbidden, onPageChange) {
        const tableWrap = document.getElementById('auditViewerTable');
        const pagBar = document.getElementById('auditPaginationBar');
        const actionFilter = document.getElementById('auditActionFilter');
        if (!tableWrap) return;

        if (forbidden) {
            tableWrap.innerHTML = '<div style="padding:16px;color:#64748b;">Super Admin privileges required to view platform audit logs.</div>';
            if (pagBar) pagBar.innerHTML = '';
            return;
        }

        if (!auditData || !auditData.success) {
            tableWrap.innerHTML = '<div style="padding:16px;color:#b91c1c;">Failed to load audit logs.</div>';
            return;
        }

        if (actionFilter && Array.isArray(auditData.distinct_actions)) {
            const currentVal = actionFilter.value;
            actionFilter.innerHTML = '<option value="">All Actions</option>' +
                auditData.distinct_actions.map((a) => `<option value="${escapeHtml(a)}"${a === currentVal ? ' selected' : ''}>${escapeHtml(a)}</option>`).join('');
        }

        const logs = Array.isArray(auditData.logs) ? auditData.logs : [];
        tableWrap.innerHTML = logs.length
            ? `<table class="settings-table"><thead><tr><th>ID</th><th>Timestamp</th><th>Action</th><th>Organization</th><th>Resource</th><th>IP</th><th>Metadata (Redacted)</th></tr></thead><tbody>${
                logs.map((l) => `<tr>
                    <td>#${escapeHtml(l.id)}</td>
                    <td style="white-space:nowrap;">${escapeHtml(l.created_at)}</td>
                    <td><code>${escapeHtml(l.action)}</code></td>
                    <td>${escapeHtml(l.organization_name || 'Platform')}</td>
                    <td>${escapeHtml(l.resource_type || '')} ${escapeHtml(l.resource_id ?? '')}</td>
                    <td>${escapeHtml(l.ip_address || '—')}</td>
                    <td><code style="font-size:0.74rem;word-break:break-word;">${escapeHtml(String(l.metadata || '').slice(0, 140))}</code></td>
                </tr>`).join('')
            }</tbody></table>`
            : '<div style="padding:16px;color:#64748b;">No audit log entries match the active filters.</div>';

        if (pagBar && auditData.pagination) {
            const pg = auditData.pagination;
            const totalPages = Math.max(1, Number(pg.total_pages || 1));
            const page = Number(pg.page || 1);
            pagBar.innerHTML = `
                <span>Page ${page} of ${totalPages} (${escapeHtml(pg.total ?? 0)} total events)</span>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="btn-settings-secondary" id="auditPrevBtn" ${page <= 1 ? 'disabled' : ''}>Previous</button>
                    <button type="button" class="btn-settings-secondary" id="auditNextBtn" ${page >= totalPages ? 'disabled' : ''}>Next</button>
                </div>
            `;
            document.getElementById('auditPrevBtn')?.addEventListener('click', () => onPageChange(page - 1));
            document.getElementById('auditNextBtn')?.addEventListener('click', () => onPageChange(page + 1));
        }
    }

    function renderFeatureFlags(effectiveConfig, plans, integrations) {
        const platGrid = document.getElementById('platformFeatureFlagsGrid');
        const matrixWrap = document.getElementById('planFeatureMatrixContainer');
        const eff = effectiveConfig || {};

        if (platGrid) {
            const policyFlags = [
                { key: 'allow_self_serve_signup', label: 'Self-Serve Tenant Signup', section: 'customer-defaults' },
                { key: 'require_email_verify', label: 'Email Verification Gate', section: 'customer-defaults' },
                { key: 'auto_provision_bot', label: 'Auto-Provision Onboarding Bot', section: 'customer-defaults' },
                { key: 'allowed_origins_wildcard', label: 'Dev Wildcard Origin Mode', section: 'guardrails' },
                { key: 'log_raw_prompts', label: 'Raw Prompt Diagnostic Logging', section: 'guardrails' },
                { key: 'mask_pii_telemetry', label: 'PII Telemetry Redaction', section: 'guardrails' }
            ];
            platGrid.innerHTML = policyFlags.map((f) => {
                const entry = eff[f.key];
                const enabled = entry ? Boolean(entry.effective_value) : false;
                return `
                    <div class="feature-item-box">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                            <strong style="font-size:0.86rem;color:#0f172a;">${escapeHtml(f.label)}</strong>
                            <span class="cfg-badge ${enabled ? 'badge-ok' : 'badge-unavail'}">${enabled ? 'Enabled' : 'Disabled'}</span>
                        </div>
                        <div style="font-size:0.74rem;color:#64748b;">Platform Runtime Policy (${entry ? escapeHtml(String(entry.source).toUpperCase()) : 'Default'})</div>
                        <div><button type="button" class="btn-settings-secondary" style="padding:4px 10px;font-size:0.76rem;" onclick="window.navigateToSection('${f.section}')">Configure in Policy &rarr;</button></div>
                    </div>
                `;
            }).join('');
        }

        if (matrixWrap) {
            const categories = [
                { name: 'AI Chatbot', scope: 'Platform + Plan', detail: 'Core Ollama SSE & chat runtime active across active subscriptions.' },
                { name: 'Knowledge Base (RAG)', scope: 'Plan Entitlement', detail: 'Qdrant 768-dim vector retrieval; governed by plan max_documents_per_bot & storage MB.' },
                { name: 'API Access (/api/v1)', scope: 'Plan Entitlement', detail: 'Per-plan api_access entitlement & global rate_limit_api_rpm.' },
                { name: 'Advanced Analytics', scope: 'Plan Entitlement', detail: 'Workspace & admin usage telemetry.' },
                { name: 'Outbound Webhooks', scope: 'Plan + External URL', detail: `Active platform webhooks: ${integrations?.webhook_stats?.active_webhooks ?? 0}; governed by plan webhooks entitlement.` },
                { name: 'WhatsApp Messaging', scope: 'Plan + Customer Meta Creds', detail: 'Per-organization Meta Cloud API credentials in channel_integrations.' },
                { name: 'Integrations Hub', scope: 'Plan + Customer Creds', detail: 'Telegram, CRM webhooks, Lead Forms.' },
                { name: 'White Label Branding', scope: 'Plan + Pending Global UI', detail: 'Global platform branding keys currently marked pending backend integration.' },
                { name: 'Advanced Automation', scope: 'Platform Queue + Plan', detail: 'Business hours, SLA rules & queue processor.' },
                { name: 'Voice Channel', scope: 'Not Deployed', detail: 'No Voice/SIP/WebRTC service exists in current backend.' }
            ];
            matrixWrap.innerHTML = `<table class="settings-table"><thead><tr><th>Feature Category</th><th>Entitlement Scope</th><th>Status &amp; Dependency Details</th></tr></thead><tbody>${
                categories.map((c) => `<tr><td><strong>${escapeHtml(c.name)}</strong></td><td><span class="cfg-badge badge-src-default">${escapeHtml(c.scope)}</span></td><td>${escapeHtml(c.detail)}</td></tr>`).join('')
            }</tbody></table>`;
        }
    }

    function renderRetentionDryRun(report) {
        const container = document.getElementById('retentionDryRunOutput');
        if (!container || !report) return;
        const ts = new Date().toLocaleTimeString();
        container.innerHTML = `
            <div class="kpi-mini-card"><div class="kpi-mini-label">Mode</div><div class="kpi-mini-val" style="font-size:1rem;">Dry-Run Only (0 Deleted)</div><div class="kpi-mini-sub">Executed at ${escapeHtml(ts)}</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Eligible Webhook Deliveries</div><div class="kpi-mini-val">${escapeHtml(report.eligible?.webhook_deliveries ?? 0)}</div><div class="kpi-mini-sub">Older than ${escapeHtml(report.policies?.webhook_retention_days ?? 30)} days</div></div>
            <div class="kpi-mini-card"><div class="kpi-mini-label">Eligible Expired Rate Limits</div><div class="kpi-mini-val">${escapeHtml(report.eligible?.expired_rate_limits ?? 0)}</div><div class="kpi-mini-sub">Deleted count: ${escapeHtml(report.deleted?.expired_rate_limits ?? 0)}</div></div>
        `;
    }

    function renderEffectiveConfigMatrix(effectiveConfig) {
        const wrap = document.getElementById('effectiveConfigMatrixWrap');
        if (!wrap) return;
        const entries = Object.entries(effectiveConfig || {});
        if (!entries.length) {
            wrap.innerHTML = '<div style="padding:14px;color:#64748b;">Super Admin privileges required to view effective configuration audit matrix.</div>';
            return;
        }
        wrap.innerHTML = `<table class="settings-table"><thead><tr><th>Key</th><th>Group</th><th>Source</th><th>Status</th><th>Effective Value</th><th>Default</th></tr></thead><tbody>${
            entries.map(([k, info]) => {
                const effDisplay = info.secret ? (info.has_value ? '••••••••' : '—') : (info.effective_value === '' || info.effective_value === null ? '—' : String(info.effective_value));
                const implBadge = info.implemented
                    ? '<span class="cfg-badge badge-ok">Implemented</span>'
                    : '<span class="cfg-badge badge-pending">Pending</span>';
                return `<tr>
                    <td><code>${escapeHtml(k)}</code></td>
                    <td>${escapeHtml(info.group)}</td>
                    <td>${sourceBadgeHtml(info.source)}</td>
                    <td>${implBadge}</td>
                    <td><code style="word-break:break-word;">${escapeHtml(effDisplay)}</code></td>
                    <td><code>${escapeHtml(info.default ?? '—')}</code></td>
                </tr>`;
            }).join('')
        }</tbody></table>`;
    }

    window.SettingsModules = {
        escapeHtml,
        applyRegistryMetadata,
        renderCustomerDefaultsPlan,
        renderPlansTable,
        renderBillingDiagnostics,
        renderAiProviders,
        renderAiUsage,
        renderChannels,
        renderSmtpDiagnostics,
        renderSecurityTeamAndEvents,
        renderNotifications,
        renderMonitoringHealth,
        renderAuditViewer,
        renderFeatureFlags,
        renderRetentionDryRun,
        renderEffectiveConfigMatrix
    };
})();
