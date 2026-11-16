(() => {
    'use strict';

    const loginForm = document.getElementById('loginForm');
    const emailInput = document.getElementById('email');
    const passwordInput = document.getElementById('password');
    const loginButton = document.getElementById('loginButton');
    const loginStatus = document.getElementById('loginStatus');
    const googleSignInBtn = document.getElementById('googleSignInBtn');
    const rememberCheckbox = document.getElementById('rememberMe');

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

    // Load saved Remember Me email if present
    const savedEmail = localStorage.getItem('monkitx_remember_email');
    if (savedEmail && emailInput && rememberCheckbox) {
        emailInput.value = savedEmail;
        rememberCheckbox.checked = true;
    }

    function setStatus(message, type = '') {
        if (!loginStatus) return;
        loginStatus.hidden = !message;
        loginStatus.textContent = message;
        loginStatus.className = 'auth-status-msg' + (type ? ` ${type}` : '');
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

    // Google Sign-In Handler
    if (googleSignInBtn) {
        googleSignInBtn.addEventListener('click', async () => {
            if (!firebaseInitialized || !window.firebase) {
                setStatus('Google Sign-In is not configured yet. Please configure Firebase credentials in .env.', 'error');
                return;
            }

            googleSignInBtn.disabled = true;
            setStatus('Connecting to Google...');

            try {
                const provider = new firebase.auth.GoogleAuthProvider();
                provider.addScope('email');
                provider.addScope('profile');

                const result = await firebase.auth().signInWithPopup(provider);
                const idToken = await result.user.getIdToken();

                setStatus('Verifying account with server...');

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
                    setStatus('Signed in successfully! Redirecting...', 'success');
                    window.location.href = verifyData.redirect || '/dashboard/';
                } else {
                    throw new Error(verifyData.error || 'Google authentication failed on server');
                }
            } catch (err) {
                console.error('Google Sign-In Error:', err);
                if (err.code === 'auth/popup-closed-by-user') {
                    setStatus('Google Sign-In was cancelled.', '');
                } else {
                    setStatus(err.message || 'Unable to sign in with Google.', 'error');
                }
            } finally {
                googleSignInBtn.disabled = false;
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

    // Preserve trial/plan/cycle/redirect query parameters on signup switch link
    try {
        const queryParams = new URLSearchParams(window.location.search);
        const actionParam = queryParams.get('action');
        const planParam = queryParams.get('plan');
        const cycleParam = queryParams.get('cycle');
        const redirectParam = queryParams.get('redirect');
        const signupLink = document.querySelector('a[href^="/signup"]');
        if (signupLink) {
            const parts = [];
            if (actionParam) parts.push(`action=${encodeURIComponent(actionParam)}`);
            if (planParam) parts.push(`plan=${encodeURIComponent(planParam)}`);
            if (cycleParam) parts.push(`cycle=${encodeURIComponent(cycleParam)}`);
            if (redirectParam) parts.push(`redirect=${encodeURIComponent(redirectParam)}`);
            if (parts.length > 0) {
                signupLink.href = `/signup/?${parts.join('&')}`;
            }
        }
    } catch (_) {}

    async function checkExistingSession() {
        try {
            const response = await fetch('/api/auth/session.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            if (!response.ok) return false;

            const data = await response.json();
            if (data && data.success) {
                window.location.href = getSafeRedirectUrl('/');
                return true;
            }
        } catch (error) {
            console.error('Session check failed:', error);
        }
        return false;
    }

    async function login(event) {
        event.preventDefault();

        const email = emailInput.value.trim();
        const password = passwordInput.value;
        const remember = rememberCheckbox ? rememberCheckbox.checked : false;

        if (!email || !password) {
            setStatus('Please enter your email and password.', 'error');
            return;
        }

        // Save or remove Remember Me preference
        if (remember) {
            localStorage.setItem('monkitx_remember_email', email);
        } else {
            localStorage.removeItem('monkitx_remember_email');
        }

        loginButton.disabled = true;
        setStatus('Signing in...');

        try {
            const response = await fetch('/api/auth/login.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ email, password, remember })
            });

            const data = await response.json();

            // Handle unverified email requirement
            if (response.status === 403 && data.unverified) {
                pendingVerificationEmail = data.email || email;
                setStatus(data.error, 'error');
                showOtpVerification(pendingVerificationEmail);
                return;
            }

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Invalid email or password.');
            }

            setStatus('Login successful. Redirecting...', 'success');
            window.location.href = getSafeRedirectUrl(data.redirect || '/');
        } catch (error) {
            setStatus(error.message || 'Unable to sign in.', 'error');
        } finally {
            loginButton.disabled = false;
        }
    }

    function showOtpVerification(email) {
        if (!otpSection) return;
        loginForm.style.display = 'none';
        if (googleSignInBtn) googleSignInBtn.style.display = 'none';
        const divider = document.querySelector('.auth-divider');
        if (divider) divider.style.display = 'none';

        otpSection.style.display = 'block';
        if (otpPrompt) {
            otpPrompt.textContent = `Enter the 6-digit verification code sent to ${email}.`;
        }
        if (otpInput) {
            otpInput.value = '';
            otpInput.focus();
        }
        startCooldownTimer(60);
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

    // OTP Verify Handler
    if (verifyOtpBtn) {
        verifyOtpBtn.addEventListener('click', async () => {
            const code = (otpInput ? otpInput.value : '').trim();
            if (!code || code.length < 4) {
                setStatus('Please enter the complete verification code.', 'error');
                return;
            }

            verifyOtpBtn.disabled = true;
            setStatus('Verifying code...');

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
                    setStatus('Email verified successfully! Redirecting...', 'success');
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
                    setStatus('A fresh verification code has been dispatched.', 'success');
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

    // Password Toggle Eye Icon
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

    if (loginForm) {
        loginForm.addEventListener('submit', login);
    }

    checkExistingSession();
})();
