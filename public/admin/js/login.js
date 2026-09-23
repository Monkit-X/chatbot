const loginForm =
    document.getElementById('loginForm');

const emailInput =
    document.getElementById('email');

const passwordInput =
    document.getElementById('password');

const loginButton =
    document.getElementById('loginButton');

const loginError =
    document.getElementById('loginError');


async function checkExistingSession() {

    try {

        const response = await fetch(
            '/api/admin-session.php',
            {
                credentials: 'same-origin'
            }
        );

        if (response.ok) {

            const data =
                await response.json();

            if (
                data.success &&
                data.authenticated
            ) {
                window.location.href =
                    '/admin/index.html';
            }
        }

    } catch (error) {

        console.error(
            'Session check failed:',
            error
        );
    }
}


loginForm.addEventListener(
    'submit',
    async function (event) {

        event.preventDefault();

        loginError.hidden = true;
        loginError.textContent = '';

        const email =
            emailInput.value.trim();

        const password =
            passwordInput.value;

        loginButton.disabled = true;
        loginButton.textContent =
            'Signing in...';

        try {

            const response =
                await fetch(
                    '/api/admin-login.php',
                    {
                        method: 'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'Content-Type':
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

            if (!response.ok || !data.success) {

                throw new Error(
                    data.error ||
                    'Unable to sign in.'
                );
            }

            window.location.href =
                '/admin/index.html';

        } catch (error) {

            loginError.textContent =
                error.message;

            loginError.hidden = false;

            loginButton.disabled = false;
            loginButton.textContent =
                'Sign In';
        }
    }
);


checkExistingSession();