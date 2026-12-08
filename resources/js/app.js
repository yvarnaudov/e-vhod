import '../css/app.css';

import { createInertiaApp, router, usePage } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import ConfirmDialog from './Components/ConfirmDialog.vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { i18nPlugin } from './i18n';

// Ziggy's config is rendered by @routes on full page loads only (and the global `route()` reads it). Inertia visits
// (login → tenant, tenant switcher) change the current tenant without a reload, so `Ziggy.defaults` follows the
// current page props. (`Ziggy` is a global `const` declared by @routes.)
Object.defineProperty(Ziggy, 'defaults', {
    configurable: true,
    get: () => usePage().props?.routeDefaults ?? {},
});

// The service worker makes the app installable and receives push; the browser's "install" offer is kept for the preferences page.
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}
window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    window.installPrompt = event;
    window.dispatchEvent(new Event('installprompt-ready'));
});
window.addEventListener('appinstalled', () => {
    window.installPrompt = null;
    window.dispatchEvent(new Event('installprompt-ready'));
});

// Browser back/forward shows what was saved with that history entry (Inertia's props, or the browser's cached HTML after a full-page
// navigation such as a notification's redirect), so the bell and "Съобщения" badges would show the counts from back then. After such
// a navigation only the counters are refreshed (a partial reload; the rest of the page stays as it was).
// Lives here, not in the layout: the layout is remounted by every navigation and would lose the flag.
const refreshCounters = () => usePage().props.auth?.user && router.reload({ only: ['unreadNotifications', 'unreadAnnouncements'] });
let historyNavigation = false;
window.addEventListener('popstate', () => (historyNavigation = true));
router.on('navigate', () => {
    if (!historyNavigation) return;
    historyNavigation = false;
    refreshCounters();
});
window.addEventListener('pageshow', (event) => event.persisted && refreshCounters());

// A save that comes back with errors brings the first one into view and puts the cursor in its field: on a long form the message may be
// far above or below the button. An open modal (a drawer) is looked in first, as the page behind it is not what was saved.
router.on('error', () => {
    setTimeout(() => {
        const visible = (root) => [...root.querySelectorAll('[data-field-error]')].find((el) => el.offsetParent !== null);
        const dialog = [...document.querySelectorAll('dialog[open]')].at(-1);
        const error = dialog ? visible(dialog) : visible(document);
        if (!error) return;
        error.scrollIntoView({ block: 'center', behavior: 'smooth' });
        error.parentElement?.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])')?.focus({ preventScroll: true });
    });
});

const appName = import.meta.env.VITE_APP_NAME || 'еВход';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => [h(App, props), h(ConfirmDialog)] })
            .use(plugin)
            .use(ZiggyVue)
            .use(i18nPlugin)
            .mount(el);
    },
    progress: {
        color: '#4540c9',
    },
}).then(() => {
    if (performance.getEntriesByType('navigation')[0]?.type === 'back_forward') refreshCounters();
});
