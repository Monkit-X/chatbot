(() => {
    'use strict';

    const signupForm = document.getElementById('signupForm');
    const nameInput = document.getElementById('name');
    const emailInput = document.getElementById('email');
    const orgInput = document.getElementById('organization_name');
    const passwordInput = document.getElementById('password');
    const signupButton = document.getElementById('signupButton');
    const signupStatus = document.getElementById('signupStatus');

    function setStatus(message, type = '') {
        if (!signupStatus) return;
        signupStatus.hidden = !message;
        signupStatus.textContent = message;
        signupStatus.className = 'login-status' + (type ? ` ${type}` : '');
    }

    // Check if user is already logged in
    async function checkExistingSession() {
        try {
            const response = await fetch('/api/auth/session.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            if (response.ok) {
                const data = await response.json();
                if (data.authenticated) {
                    window.location.replace('/dashboard/');
                }
            }
        } catch (_) {}
    }

    checkExistingSession();

    if (signupForm) {
        signupForm.addEventListener('submit', async (e) => {
            e.preventDefault();

            const name = nameInput.value.trim();
            const email = emailInput.value.trim();
            const orgName = orgInput.value.trim();
            const password = passwordInput.value;

            if (!name || name.length < 2) {
                setStatus('Please enter your full name.', 'error');
                nameInput.focus();
                return;
            }

            if (!email || !email.includes('@')) {
                setStatus('Please enter a valid work email address.', 'error');
                emailInput.focus();
                return;
            }

            if (!orgName) {
                setStatus('Please specify a company or workspace name.', 'error');
                orgInput.focus();
                return;
            }

            if (!password || password.length < 6) {
                setStatus('Password must be at least 6 characters.', 'error');
                passwordInput.focus();
                return;
            }

            signupButton.disabled = true;
            setStatus('Provisioning your workspace & AI bot...', 'pending');

            try {
                const response = await fetch('/api/auth/signup.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        name: name,
                        email: email,
                        organization_name: orgName,
                        password: password
                    })
                });

                const data = await response.json();

                if (response.ok && data.success) {
                    setStatus('Workspace created successfully! Redirecting...', 'success');
                    setTimeout(() => {
                        window.location.href = data.redirect || '/dashboard/';
                    }, 600);
                } else {
                    setStatus(data.error || 'Registration failed. Please try again.', 'error');
                    signupButton.disabled = false;
                }
            } catch (err) {
                setStatus('Network connection error. Please try again.', 'error');
                signupButton.disabled = false;
            }
        });
    }
})();

