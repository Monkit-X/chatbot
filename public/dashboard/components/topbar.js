/**
 * Shared Topbar Component Module
 * Monk IT X AI Chatbot SaaS
 *
 * Coordinates topbar mounting, dynamic title/user updates,
 * date picker interactions, and authentication state.
 */
(() => {
    'use strict';

    /**
     * Trigger topbar mount or update
     */
    window.loadSharedTopbar = function() {
        if (window.__topbarReadyPromise) {
            return window.__topbarReadyPromise;
        }
        if (typeof window.mountSharedTopbar === 'function') {
            window.__topbarReadyPromise = window.mountSharedTopbar();
            return window.__topbarReadyPromise;
        }
        return Promise.resolve(document.getElementById('topbar'));
    };

    /**
     * Direct alias to refresh heading and user information
     */
    window.refreshSharedTopbar = function() {
        if (typeof window.updateSharedTopbar === 'function') {
            window.updateSharedTopbar();
        }
    };
})();
