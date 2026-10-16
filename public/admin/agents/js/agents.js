let fleetAgents = [];

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('agents');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'AI Agent Fleet Manager';

    loadAgents();

    document.getElementById('agentSearch')?.addEventListener('input', debounce(loadAgents, 300));
    document.getElementById('agentStatusFilter')?.addEventListener('change', loadAgents);
    document.getElementById('btnSaveAgentConfig')?.addEventListener('click', saveAgentConfig);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadAgents() {
    const search = document.getElementById('agentSearch')?.value.trim() || '';
    const status = document.getElementById('agentStatusFilter')?.value || '';
    const tbody = document.getElementById('agentsTableBody');

    try {
        const url = `/api/admin/agents/index.php?search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}`;
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load agents', 'error');
            return;
        }

        fleetAgents = data.agents || [];
        if (fleetAgents.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; color:var(--admin-text-muted);">No agents found.</td></tr>';
            return;
        }

        let html = '';
        fleetAgents.forEach(a => {
            const isActive = a.status === 'active';
            const statusBadge = isActive 
                ? '<span class="badge badge-success">Active</span>' 
                : '<span class="badge badge-neutral">Disabled</span>';

            const toggleActionText = isActive ? 'Disable' : 'Enable';
            const newStatus = isActive ? 'inactive' : 'active';

            const domainsStr = a.domains && a.domains.length > 0 
                ? a.domains.map(d => `<span style="display:inline-block; font-size:0.75rem; background:#f1f5f9; padding:1px 6px; border-radius:4px; margin:2px;">${d.domain}</span>`).join('') 
                : '<span style="color:var(--admin-text-muted); font-size:0.75rem;">None</span>';

            html += `
                <tr>
                    <td>
                        <div style="font-weight:700;">${a.name}</div>
                        <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${a.slug}</div>
                    </td>
                    <td><strong>${a.organization_name}</strong></td>
                    <td>${statusBadge}</td>
                    <td><strong>${a.documents_count}</strong> docs</td>
                    <td>${a.conversations_count}</td>
                    <td>${a.messages_count}</td>
                    <td>
                        ${a.public_key ? `<code style="font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${a.public_key.substring(0, 16)}...</code>` : '<span style="color:var(--admin-text-muted); font-size:0.75rem;">No Key</span>'}
                    </td>
                    <td>${domainsStr}</td>
                    <td style="text-align:right;">
                        <div style="display:inline-flex; gap:6px;">
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openAgentConfigModal(${a.id})">Config</button>
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="toggleAgentStatus(${a.id}, '${newStatus}')">${toggleActionText}</button>
                        </div>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

    } catch (err) {
        AdminShell.showToast('Network error loading fleet', 'error');
    }
}

async function toggleAgentStatus(botId, newStatus) {
    if (!confirm(`Change agent status to ${newStatus}?`)) return;

    try {
        const res = await fetch('/api/admin/agents/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'toggle_status',
                bot_id: botId,
                status: newStatus
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Agent status updated');
            loadAgents();
        } else {
            AdminShell.showToast(data.error || 'Failed to update status', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating agent', 'error');
    }
}

function openAgentConfigModal(botId) {
    const agent = fleetAgents.find(a => a.id === botId);
    if (!agent) return;

    document.getElementById('modalBotId').value = agent.id;
    document.getElementById('modalBotName').value = `${agent.name} (${agent.organization_name})`;
    document.getElementById('modalBotPrompt').value = agent.system_prompt || '';
    document.getElementById('modalBotWelcome').value = agent.welcome_message || '';

    document.getElementById('agentConfigModal').style.display = 'flex';
}

function closeAgentConfigModal() {
    document.getElementById('agentConfigModal').style.display = 'none';
}

async function saveAgentConfig() {
    const botId = parseInt(document.getElementById('modalBotId').value, 10);
    const prompt = document.getElementById('modalBotPrompt').value;
    const welcome = document.getElementById('modalBotWelcome').value;

    const btn = document.getElementById('btnSaveAgentConfig');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/agents/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'update_prompt',
                bot_id: botId,
                system_prompt: prompt,
                welcome_message: welcome
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Agent prompt saved successfully');
            closeAgentConfigModal();
            loadAgents();
        } else {
            AdminShell.showToast(data.error || 'Failed to save configuration', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving configuration', 'error');
    } finally {
        btn.disabled = false;
    }
}

