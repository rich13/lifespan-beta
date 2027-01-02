import './bootstrap';
import './bootstrap-icon-map';
import './span-link';
import 'bootstrap';
import './dropdown-debug';
import './debug';
import './routes';
import './tools-button-functions';
// Session bridge disabled to isolate navigation B→A→B behaviour
// import SessionBridge from './session-bridge';
// window.SessionBridge = SessionBridge;
// No-op stub so layout and logout forms don't break
window.SessionBridge = {
    storeBridgeTokenFromServer: function() {},
    logout: function() {}
};

// Navigation debug: enable with localStorage.setItem('debug_nav', '1')
if (localStorage.getItem('debug_nav') === '1' && !window.__navDebugSetup) {
    window.__navDebugSetup = true;

    const navLog = (label, details = {}) => {
        const payload = {
            label,
            url: window.location.href,
            timestamp: new Date().toISOString(),
            ...details
        };
        // eslint-disable-next-line no-console
        console.warn('[nav-debug]', payload, new Error().stack);
    };

    window.addEventListener('beforeunload', () => navLog('beforeunload'));
    window.addEventListener('pagehide', (e) => navLog('pagehide', { persisted: e.persisted }));
    window.addEventListener('pageshow', (e) => navLog('pageshow', { persisted: e.persisted }));
    window.addEventListener('visibilitychange', () => navLog('visibilitychange', { state: document.visibilityState }));
    window.addEventListener('popstate', () => navLog('popstate'));

    const wrapMethod = (target, key, labelPrefix = '') => {
        if (!target || typeof target[key] !== 'function') {
            return;
        }

        const original = target[key];
        target[key] = function wrappedMethod(...args) {
            navLog(`${labelPrefix}${key}`, { args });
            return original.apply(this, args);
        };
    };

    wrapMethod(history, 'pushState');
    wrapMethod(history, 'replaceState');

    if (window.Location && window.Location.prototype) {
        const wrapLocation = (method) => {
            if (typeof window.Location.prototype[method] !== 'function') {
                return;
            }

            const original = window.Location.prototype[method];
            window.Location.prototype[method] = function wrappedLocationMethod(...args) {
                navLog(`location.${method}`, { args });
                return original.apply(this, args);
            };
        };

        ['assign', 'replace', 'reload'].forEach((method) => {
            try {
                wrapLocation(method);
            } catch (error) {
                navLog('location.wrap-error', { method, error: error.message });
            }
        });
    }
}

// Import timeline manager
import './timeline/timeline-manager';

// Import shared components first
import './shared/user-switcher';
import './mobile-right-nav';
import './topnav/global-search';

// Import admin mode toggle
import './admin-mode-toggle';

// Import page-specific scripts
import './desert-island-discs-explorer';
import './improvement-coordinator';
import './place-geocode-assistant';
import './place-geometry-boundaries';
import './admin-clear-january-first-dates';
import './admin-numbered-slug-renames';
import './admin-echolocation-starter';
import './admin-nasa-import';
import './admin-film-import';
import './admin-programme-import';
import './admin-book-import';
import './admin-wikimedia-commons-import';
import './admin-convert-heic-photos';
import './admin-info-statistics';
import './admin-info-ontology';
import './admin-span-configuration';
import './admin-create-user-from-span';
import './spans/show';
import './spans/create-link-import';
import './stories/show';
import './photos/show';
import './places/celestial';
import './explore/echo';
import './explore/echolocation';
import './date-explore-echoes';
import './home-experimental';
import './collections/show';
import './echoes/show';
import './spans/improve-connection';
import './spans/improve';
import './research/notes-template';
import './research/magic-spanner';
import './spans/index';
import './spans/edit';
import './types-explorer-infinite';
import './types-explorer-json-highlight';
import './types-explorer-connections';
import './layouts/user-dropdown';
import './settings/privacy';
import './settings/flickr-import';
import './tours/tour-runner';

// Import component enhancements
import './components/responsive-button-groups';

// Import modal functionality
import './add-connection-modal';
import './new-span-modal-loader';
import './echo-question-modal';
import './echo-questions-card';

import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.start();
