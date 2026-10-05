(() => {

    'use strict';


    const pageTitle =
        document.getElementById('pageTitle');

    const contentTitle =
        document.getElementById('contentTitle');

    const userName =
        document.getElementById('userName');

    const sidebar =
        document.getElementById('sidebar');

    const sidebarToggle =
        document.getElementById('sidebarToggle');

    const logoutButton =
        document.getElementById('logoutButton');


    function getCurrentPage() {

        const path =
            window.location.pathname;

        if (
            path === '/dashboard/' ||
            path === '/dashboard/index.html'
        ) {
            return 'dashboard';
        }

        const match =
            path.match(
                /\/dashboard\/([^/]+)\.html$/
            );

        return match
            ? match[1]
            : 'dashboard';

    }


    function activateSidebar() {

        const currentPage =
            getCurrentPage();

        const links =
            document.querySelectorAll(
                '#sidebar-nav a[data-page]'
            );

        links.forEach(link => {

            const isActive =
                link.dataset.page === currentPage;

            link.classList.toggle(
                'active',
                isActive
            );

        });

        const activeLink =
            document.querySelector(
                `#sidebar-nav a[data-page="${currentPage}"]`
            );

        if (activeLink) {

            const title =
                activeLink.textContent.trim();

            if (pageTitle) {
                pageTitle.textContent = title;
            }

            if (contentTitle) {
                contentTitle.textContent = title;
            }

        }

    }


    async function loadSession() {

        const response =
            await fetch(
                '/api/auth/session.php',
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json'
                    }
                }
            );

        let data = null;

        try {
            data = await response.json();
        } catch (error) {
            data = null;
        }

        if (
            !response.ok ||
            !data ||
            !data.success
        ) {
            window.location.href =
                '/login/';

            return false;
        }

        if (data.user) {

            userName.textContent =
                data.user.name ||
                data.user.email ||
                'User';

        }

        return true;

    }


    async function logout() {

        logoutButton.disabled = true;

        try {

            const response =
                await fetch(
                    '/api/auth/logout.php',
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json'
                        }
                    }
                );

            if (!response.ok) {
                throw new Error(
                    'Logout failed.'
                );
            }

        } catch (error) {

            console.error(
                'Logout error:',
                error
            );

        } finally {

            window.location.href =
                '/login/';

        }

    }


    sidebarToggle.addEventListener(
        'click',
        () => {

            sidebar.classList.toggle(
                'open'
            );

        }
    );


    document
        .querySelectorAll('#sidebar-nav a')
        .forEach(link => {

            link.addEventListener(
                'click',
                () => {

                    sidebar.classList.remove(
                        'open'
                    );

                }
            );

        });


    logoutButton.addEventListener(
        'click',
        logout
    );


    async function init() {

        try {

            const authenticated =
                await loadSession();

            if (!authenticated) {
                return;
            }

            activateSidebar();

        } catch (error) {

            console.error(
                'Dashboard initialization failed:',
                error
            );

            window.location.href =
                '/login/';

        }

    }

    init();

})();






