(() => {
    'use strict';

    const signupForm = document.getElementById('signupForm');
    const nameInput = document.getElementById('name');
    const emailInput = document.getElementById('email');
    const orgInput = document.getElementById('organization_name');
    const passwordInput = document.getElementById('password');
    const signupButton = document.getElementById('signupButton');
    const signupStatus = document.getElementById('signupStatus');
    const googleSignUpBtn = document.getElementById('googleSignUpBtn');

    // OTP Elements
    const otpSection = document.getElementById('otpSection');
    const otpInput = document.getElementById('otpInput');
    const verifyOtpBtn = document.getElementById('verifyOtpBtn');
    const resendOtpBtn = document.getElementById('resendOtpBtn');
    const cooldownTimer = document.getElementById('cooldownTimer');
    const cooldownSecondsSpan = document.getElementById('cooldownSeconds');
    const otpPrompt = document.getElementById('otpPrompt');

    let pendingVerificationEmail = '';
    let cooldownInterval = null;
    let firebaseInitialized = false;

    function setStatus(message, type = '') {
        if (!signupStatus) return;
        signupStatus.hidden = !message;
        signupStatus.textContent = message;
        signupStatus.className = 'auth-status-msg' + (type ? ` ${type}` : '');
    }

    // Initialize Firebase
    async function initFirebase() {
        try {
            const resp = await fetch('/api/auth/firebase-config.php');
            const data = await resp.json();

            if (data.success && data.configured && window.firebase) {
                if (!firebase.apps.length) {
                    firebase.initializeApp(data.config);
                }
                firebaseInitialized = true;
            }
        } catch (e) {
            console.warn('Firebase config check failed:', e);
        }
    }

    initFirebase();

    // Google Sign-Up Handler
    if (googleSignUpBtn) {
        googleSignUpBtn.addEventListener('click', async () => {
            if (!firebaseInitialized || !window.firebase) {
                setStatus('Google Sign-In is not configured yet. Please configure Firebase credentials in .env.', 'error');
                return;
            }

            googleSignUpBtn.disabled = true;
            setStatus('Connecting to Google...');

            try {
                const provider = new firebase.auth.GoogleAuthProvider();
                provider.addScope('email');
                provider.addScope('profile');

                const result = await firebase.auth().signInWithPopup(provider);
                const idToken = await result.user.getIdToken();

                setStatus('Provisioning your workspace via Google...');

                const verifyResp = await fetch('/api/auth/google-login.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ id_token: idToken })
                });

                const verifyData = await verifyResp.json();

                if (verifyResp.ok && verifyData.success) {
                    setStatus('Workspace provisioned successfully! Redirecting...', 'success');
                    window.location.href = verifyData.redirect || '/dashboard/';
                } else {
                    throw new Error(verifyData.error || 'Google authentication failed on server');
                }
            } catch (err) {
                console.error('Google Sign-Up Error:', err);
                if (err.code === 'auth/popup-closed-by-user') {
                    setStatus('Google Sign-Up was cancelled.', '');
                } else {
                    setStatus(err.message || 'Unable to sign up with Google.', 'error');
                }
            } finally {
                googleSignUpBtn.disabled = false;
            }
        });
    }

    function getSafeRedirectUrl(fallback = '/') {
        try {
            const params = new URLSearchParams(window.location.search);
            const redirect = params.get('redirect');
            if (redirect && redirect.startsWith('/') && !redirect.startsWith('//') && !redirect.startsWith('/\\')) {
                return redirect;
            }
            const action = params.get('action');
            if (action === 'trial') {
                return '/pricing/?action=trial';
            }
            const plan = (params.get('plan') || '').trim().toLowerCase();
            if (plan && plan !== 'free' && /^[a-z0-9_-]{2,40}$/.test(plan)) {
                const cycle = params.get('cycle') === 'yearly' ? 'yearly' : 'monthly';
                return `/dashboard/billing/?plan=${encodeURIComponent(plan)}&cycle=${encodeURIComponent(cycle)}&checkout=1`;
            }
        } catch (_) {}
        return fallback;
    }

    // Preserve trial/plan/cycle/redirect query parameters on login switch link
    try {
        const queryParams = new URLSearchParams(window.location.search);
        const actionParam = queryParams.get('action');
        const planParam = queryParams.get('plan');
        const cycleParam = queryParams.get('cycle');
        const redirectParam = queryParams.get('redirect');
        const loginLink = document.querySelector('a[href^="/login"]');
        if (loginLink) {
            const parts = [];
            if (actionParam) parts.push(`action=${encodeURIComponent(actionParam)}`);
            if (planParam) parts.push(`plan=${encodeURIComponent(planParam)}`);
            if (cycleParam) parts.push(`cycle=${encodeURIComponent(cycleParam)}`);
            if (redirectParam) parts.push(`redirect=${encodeURIComponent(redirectParam)}`);
            if (parts.length > 0) {
                loginLink.href = `/login/?${parts.join('&')}`;
            }
        }
    } catch (_) {}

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
                    window.location.replace(getSafeRedirectUrl('/'));
                }
            }
        } catch (_) {}
    }

    checkExistingSession();

    function showOtpView(email, cooldownSeconds = 60) {
        if (!otpSection) return;
        signupForm.style.display = 'none';
        if (googleSignUpBtn) googleSignUpBtn.style.display = 'none';
        const divider = document.querySelector('.auth-divider');
        if (divider) divider.style.display = 'none';

        otpSection.style.display = 'block';
        if (otpPrompt) {
            otpPrompt.textContent = `We sent a 6-digit verification code to ${email}. Enter it below to launch your workspace:`;
        }
        if (otpInput) {
            otpInput.value = '';
            otpInput.focus();
        }
        startCooldownTimer(cooldownSeconds);
    }

    function startCooldownTimer(seconds) {
        clearInterval(cooldownInterval);
        let remaining = seconds;
        if (resendOtpBtn) resendOtpBtn.disabled = true;
        if (cooldownTimer) cooldownTimer.style.display = 'inline';
        if (cooldownSecondsSpan) cooldownSecondsSpan.textContent = remaining;

        cooldownInterval = setInterval(() => {
            remaining -= 1;
            if (cooldownSecondsSpan) cooldownSecondsSpan.textContent = remaining;
            if (remaining <= 0) {
                clearInterval(cooldownInterval);
                if (resendOtpBtn) resendOtpBtn.disabled = false;
                if (cooldownTimer) cooldownTimer.style.display = 'none';
            }
        }, 1000);
    }

    // Standard Form Submit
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
            setStatus('Creating your workspace & AI bot...', 'pending');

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
                    pendingVerificationEmail = email;

                    if (data.verification_required) {
                        setStatus(data.message, 'success');
                        showOtpView(email, data.cooldown_seconds || 60);
                    } else {
                        setStatus('Workspace created successfully! Redirecting...', 'success');
                        setTimeout(() => {
                            window.location.href = getSafeRedirectUrl(data.redirect || '/');
                        }, 600);
                    }
                } else {
                    setStatus(data.error || 'Registration failed. Please try again.', 'error');
                    signupButton.disabled = false;
                }
            } catch (err) {
                setStatus('A network error occurred. Please try again.', 'error');
                signupButton.disabled = false;
            }
        });
    }

    // OTP Verify Handler
    if (verifyOtpBtn) {
        verifyOtpBtn.addEventListener('click', async () => {
            const code = (otpInput ? otpInput.value : '').trim();
            if (!code || code.length < 4) {
                setStatus('Please enter the 6-digit verification code.', 'error');
                return;
            }

            verifyOtpBtn.disabled = true;
            setStatus('Verifying code & activating workspace...');

            try {
                const resp = await fetch('/api/auth/verify-otp.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        email: pendingVerificationEmail,
                        otp_code: code,
                        type: 'signup_otp'
                    })
                });

                const data = await resp.json();

                if (resp.ok && data.success) {
                    setStatus('Account verified! Redirecting...', 'success');
                    setTimeout(() => {
                        window.location.href = getSafeRedirectUrl(data.redirect || '/');
                    }, 500);
                } else {
                    throw new Error(data.error || 'Verification failed. Please check your code.');
                }
            } catch (err) {
                setStatus(err.message, 'error');
            } finally {
                verifyOtpBtn.disabled = false;
            }
        });
    }

    // OTP Resend Handler
    if (resendOtpBtn) {
        resendOtpBtn.addEventListener('click', async () => {
            resendOtpBtn.disabled = true;
            setStatus('Resending verification code...');

            try {
                const resp = await fetch('/api/auth/resend-verification.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        email: pendingVerificationEmail,
                        type: 'signup_otp'
                    })
                });

                const data = await resp.json();

                if (resp.ok && data.success) {
                    setStatus('A fresh code has been sent to your email.', 'success');
                    startCooldownTimer(data.cooldown_seconds || 60);
                } else {
                    throw new Error(data.error || 'Failed to resend code');
                }
            } catch (err) {
                setStatus(err.message, 'error');
                resendOtpBtn.disabled = false;
            }
        });
    }

    // Password Show/Hide Toggle
    const togglePasswordBtn = document.getElementById('togglePasswordBtn');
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
})();
