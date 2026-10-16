document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('settings');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'System & Platform Settings';

    loadSettings();

    document.getElementById('btnSaveAllSettings')?.addEventListener('click', saveAllSettings);
});

async function loadSettings() {
    try {
        const res = await fetch('/api/admin/settings/index.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load system settings', 'error');
            return;
        }

        const s = data.settings || {};
        for (const [key, val] of Object.entries(s)) {
            const el = document.getElementById(`setting_${key}`);
            if (el) {
                el.value = val;
            }
        }

    } catch (err) {
        AdminShell.showToast('Network error loading settings', 'error');
    }
}

async function saveAllSettings() {
    const form = document.getElementById('systemSettingsForm');
    const inputs = form.querySelectorAll('input, select');
    const payload = {};

    inputs.forEach(input => {
        if (input.name) {
            payload[input.name] = input.value;
        }
    });

    const btn = document.getElementById('btnSaveAllSettings');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/settings/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ settings: payload })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Platform settings saved successfully');
        } else {
            AdminShell.showToast(data.error || 'Failed to update settings', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving settings', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save All Settings';
    }
}

