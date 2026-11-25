(() => {
    'use strict';

    let initPromise = null;
    let firebaseReady = false;
    let redirectHandled = false;

    function createProvider() {
        const provider = new window.firebase.auth.GoogleAuthProvider();
        provider.addScope('email');
        provider.addScope('profile');
        provider.setCustomParameters({ prompt: 'select_account' });
        return provider;
    }

    function mapAuthError(err) {
        const code = (err && err.code) ? String(err.code) : '';

        if (code === 'auth/popup-closed-by-user') {
            return { message: 'Google Sign-In was cancelled.', type: '' };
        }
        if (code === 'auth/cancelled-popup-request') {
            return { message: 'Previous Google sign-in attempt was cancelled. Please try again.', type: '' };
        }
        if (code === 'auth/unauthorized-domain') {
            return {
                message: 'This domain is not authorized for Google Sign-In in Firebase settings. Please use your configured domain or email login.',
                type: 'error'
            };
        }
        if (code === 'auth/operation-not-allowed') {
            return {
                message: 'Google Sign-In is currently disabled in Firebase Authentication settings.',
                type: 'error'
            };
        }
        if (
            code === 'auth/invalid-api-key' ||
            code === 'auth/app-not-authorized' ||
            code === 'auth/project-not-found' ||
            code === 'auth/invalid-app-credential' ||
            code === 'auth/configuration-not-found'
        ) {
            return {
                message: 'Google Sign-In is misconfigured. Please contact support or sign in with email and password.',
                type: 'error'
            };
        }
        if (code === 'auth/network-request-failed') {
            return {
                message: 'Network error while connecting to Google. Please check your internet connection and try again.',
                type: 'error'
            };
        }
        if (code === 'auth/account-exists-with-different-credential') {
            return {
                message: 'An account already exists with this email using a different sign-in method.',
                type: 'error'
            };
        }
        if (code === 'auth/popup-blocked') {
            return {
                message: 'Sign-in popup was blocked by your browser. Please allow popups or try again.',
                type: 'error'
            };
        }

        return {
            message: (err && err.message) ? err.message : 'Unable to complete Google Sign-In. Please try again.',
            type: 'error'
        };
    }

    async function init() {
        if (initPromise) return initPromise;

        initPromise = (async () => {
            try {
                const resp = await fetch('/api/auth/firebase-config.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });
                if (!resp.ok) {
                    return false;
                }
                const data = await resp.json();
                if (!data || !data.success || !data.configured || !data.config || !window.firebase) {
                    return false;
                }

                const cfg = data.config;
                if (!cfg.apiKey || !cfg.projectId || !cfg.authDomain) {
                    return false;
                }

                if (!window.firebase.apps.length) {
                    window.firebase.initializeApp(cfg);
                }
                firebaseReady = true;
                return true;
            } catch (err) {
                console.warn('Firebase configuration initialization failed:', err);
                return false;
            }
        })();

        return initPromise;
    }

    async function exchangeFirebaseUserWithBackend(user, options) {
        const {
            setStatus,
            getSafeRedirectUrl,
            mode = 'login'
        } = options;

        const idToken = await user.getIdToken(true);
        if (!idToken) {
            throw new Error('Unable to obtain a verified Google session token.');
        }

        setStatus(
            mode === 'signup'
                ? 'Provisioning your workspace via Google...'
                : 'Verifying account with server...'
        );

        let verifyResp;
        try {
            verifyResp = await fetch('/api/auth/google-login.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ id_token: idToken })
            });
        } catch (_) {
            throw new Error('Unable to reach the authentication server. Please check your connection and try again.');
        }

        let verifyData = null;
        try {
            verifyData = await verifyResp.json();
        } catch (_) {
            verifyData = null;
        }

        if (!verifyResp.ok || !verifyData || !verifyData.success) {
            const msg = (verifyData && verifyData.error)
                ? verifyData.error
                : (verifyResp.status === 401
                    ? 'Your Google sign-in session could not be verified or expired. Please try again.'
                    : 'Unable to sign in with Google right now. Please try again.');
            throw new Error(msg);
        }

        // Clear transient client Firebase auth state so SaaS logout cleanly supports account switching
        try {
            if (window.firebase && typeof window.firebase.auth === 'function') {
                await window.firebase.auth().signOut();
            }
        } catch (_) {}

        setStatus(
            mode === 'signup'
                ? 'Workspace ready! Redirecting...'
                : 'Signed in successfully! Redirecting...',
            'success'
        );

        const targetUrl = typeof getSafeRedirectUrl === 'function'
            ? getSafeRedirectUrl(verifyData.redirect || '/')
            : (verifyData.redirect || '/');

        window.location.href = targetUrl;
    }

    async function attach(options) {
        const {
            button,
            setStatus,
            getSafeRedirectUrl,
            mode = 'login'
        } = options;

        if (!button) return;

        // Kick off Firebase config fetch immediately on page load
        const readyPromise = init();

        // Check if returning from a signInWithRedirect fallback flow
        readyPromise.then(async (ready) => {
            if (!ready || redirectHandled || !window.firebase) return;
            redirectHandled = true;
            try {
                const redirectResult = await window.firebase.auth().getRedirectResult();
                if (redirectResult && redirectResult.user) {
                    button.disabled = true;
                    setStatus('Completing Google sign-in...');
                    await exchangeFirebaseUserWithBackend(redirectResult.user, {
                        setStatus,
                        getSafeRedirectUrl,
                        mode
                    });
                }
            } catch (err) {
                const mapped = mapAuthError(err);
                if (mapped.message) {
                    setStatus(mapped.message, mapped.type);
                }
                button.disabled = false;
            }
        });

        let activeAttemptSeq = 0;

        button.addEventListener('click', async () => {
            const attemptSeq = ++activeAttemptSeq;
            button.disabled = true;
            setStatus('Preparing Google Sign-In...');

            const ready = await init();
            if (!ready || !firebaseReady || !window.firebase) {
                setStatus('Google Sign-In is not configured. Please check Firebase settings in .env or sign in with email.', 'error');
                button.disabled = false;
                return;
            }

            setStatus('Connecting to Google...');

            let settled = false;
            let focusRecoveryTimer = null;

            const cleanupListeners = () => {
                if (focusRecoveryTimer) {
                    clearTimeout(focusRecoveryTimer);
                    focusRecoveryTimer = null;
                }
                window.removeEventListener('focus', onWindowFocusReturn);
            };

            // Chrome COOP policy blocks Firebase's window.closed polling when the user closes
            // the Google popup directly. Re-enable the UI gracefully if focus returns cleanly
            // without settling after a short grace period, while still letting a valid completion win.
            function onWindowFocusReturn() {
                if (settled || attemptSeq !== activeAttemptSeq) return;
                if (focusRecoveryTimer) clearTimeout(focusRecoveryTimer);
                focusRecoveryTimer = setTimeout(() => {
                    if (settled || attemptSeq !== activeAttemptSeq) return;
                    button.disabled = false;
                    setStatus('Google sign-in window closed or waiting. Click Continue with Google to try again.', '');
                }, 2500);
            }

            window.addEventListener('focus', onWindowFocusReturn);

            try {
                const provider = createProvider();
                const result = await window.firebase.auth().signInWithPopup(provider);
                settled = true;
                cleanupListeners();

                if (attemptSeq !== activeAttemptSeq) {
                    return;
                }

                await exchangeFirebaseUserWithBackend(result.user, {
                    setStatus,
                    getSafeRedirectUrl,
                    mode
                });
            } catch (err) {
                settled = true;
                cleanupListeners();

                // Ignore stale rejections after user started a fresh click attempt
                if (attemptSeq !== activeAttemptSeq && err && err.code === 'auth/cancelled-popup-request') {
                    return;
                }

                // Automatic redirect fallback if browser blocks popups
                if (err && err.code === 'auth/popup-blocked') {
                    try {
                        setStatus('Popup blocked by browser. Redirecting to Google Sign-In...');
                        const provider = createProvider();
                        await window.firebase.auth().signInWithRedirect(provider);
                        return;
                    } catch (redirErr) {
                        const mappedRedir = mapAuthError(redirErr);
                        setStatus(mappedRedir.message, mappedRedir.type);
                        button.disabled = false;
                        return;
                    }
                }

                console.error('Google Sign-In Error:', err);
                const mapped = mapAuthError(err);
                setStatus(mapped.message, mapped.type);
                button.disabled = false;
            }
        });
    }

    window.FirebaseGoogleAuth = {
        init,
        attach,
        mapAuthError
    };
})();
