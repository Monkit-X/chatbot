(() => {

    'use strict';


    const loginForm =
        document.getElementById('loginForm');

    const emailInput =
        document.getElementById('email');

    const passwordInput =
        document.getElementById('password');

    const loginButton =
        document.getElementById('loginButton');

    const loginStatus =
        document.getElementById('loginStatus');


    function setStatus(
        message,
        type = ''
    ) {

        loginStatus.hidden =
            !message;

        loginStatus.textContent =
            message;

        loginStatus.className =
            'login-status' +
            (type
                ? ` ${type}`
                : '');

    }


    async function checkExistingSession() {

        try {

            const response =
                await fetch(
                    '/api/auth/session.php',
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: {
                            'Accept':
                                'application/json'
                        }
                    }
                );

            if (!response.ok) {
                return false;
            }

            const data =
                await response.json();

            if (
                data &&
                data.success
            ) {

                window.location.href =
                    '/dashboard/';

                return true;

            }

        } catch (error) {

            console.error(
                'Session check failed:',
                error
            );

        }

        return false;

    }


    async function login(event) {

        event.preventDefault();

        const email =
            emailInput.value.trim();

        const password =
            passwordInput.value;


        if (!email || !password) {

            setStatus(
                'Please enter your email and password.',
                'error'
            );

            return;

        }


        loginButton.disabled = true;

        setStatus('Signing in...');


        try {

            const response =
                await fetch(
                    '/api/auth/login.php',
                    {
                        method: 'POST',
                        credentials: 'same-origin',

                        headers: {
                            'Content-Type':
                                'application/json',

                            'Accept':
                                'application/json'
                        },

                        body: JSON.stringify({
                            email,
                            password
                        })
                    }
                );


            const data =
                await response.json();


            if (
                !response.ok ||
                !data.success
            ) {

                throw new Error(
                    data.error ||
                    'Invalid email or password.'
                );

            }


            setStatus(
                'Login successful. Redirecting...'
            );


            window.location.href =
                '/dashboard/';


        } catch (error) {

            setStatus(
                error.message ||
                'Unable to sign in.',
                'error'
            );

        } finally {

            loginButton.disabled = false;

        }

    }


    loginForm.addEventListener(
        'submit',
        login
    );


    checkExistingSession();

})();
