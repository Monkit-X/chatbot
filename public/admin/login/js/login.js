(() => {
    'use strict';

    const form = document.getElementById('adminLoginForm');
    const emailInput = document.getElementById('adminEmail');
    const passwordInput = document.getElementById('adminPassword');
    const submitBtn = document.getElementById('adminLoginSubmitBtn');
    const alertBox = document.getElementById('adminLoginAlert');

    function showAlert(msg, type = 'error') {
        alertBox.style.display = 'block';
        alertBox.textContent = msg;
        alertBox.style.backgroundColor = type === 'error' ? '#fef2f2' : '#ecfdf5';
        alertBox.style.color = type === 'error' ? '#b91c1c' : '#047857';
        alertBox.style.border = type === 'error' ? '1px solid #fecaca' : '1px solid #a7f3d0';
    }

    // Check if session is already active
    async function checkActiveAdminSession() {
        try {
            const res = await fetch('/api/admin/auth/session.php', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json', 'Cache-Control': 'no-cache' }
            });
            const data = await res.json();
            if (data.authenticated) {
                window.location.replace('/admin/');
            }
        } catch (_) {}
    }

    checkActiveAdminSession();

    const togglePasswordBtn = document.getElementById('toggleAdminPasswordBtn');
    if (togglePasswordBtn && passwordInput) {
        togglePasswordBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();

            const isPassword = passwordInput.type === 'password';
            passwordInput.type = isPassword ? 'text' : 'password';

            const eyeIcon = togglePasswordBtn.querySelector('.eye-icon');
            const eyeOffIcon = togglePasswordBtn.querySelector('.eye-off-icon');

            if (eyeIcon && eyeOffIcon) {
                eyeIcon.style.display = isPassword ? 'none' : 'block';
                eyeOffIcon.style.display = isPassword ? 'block' : 'none';
            }

            togglePasswordBtn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
            togglePasswordBtn.setAttribute('title', isPassword ? 'Hide password' : 'Show password');
        });
    }

    if (form) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const email = emailInput.value.trim();
            const password = passwordInput.value;

            if (!email || !password) {
                showAlert('Please fill in both email and password.');
                return;
            }

            submitBtn.disabled = true;
            submitBtn.textContent = 'Verifying credentials...';
            alertBox.style.display = 'none';

            try {
                const res = await fetch('/api/admin/auth/login.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ email, password })
                });

                const data = await res.json();
                if (res.ok && data.success) {
                    showAlert('Authentication confirmed. Redirecting...', 'success');
                    setTimeout(() => {
                        window.location.href = data.redirect || '/admin/';
                    }, 500);
                } else {
                    showAlert(data.error || 'Authentication rejected. Verify your credentials.');
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Authenticate & Enter Portal';
                }
            } catch (err) {
                showAlert('Network error communicating with authentication service.');
                submitBtn.disabled = false;
                submitBtn.textContent = 'Authenticate & Enter Portal';
            }
        });
    }
})();

