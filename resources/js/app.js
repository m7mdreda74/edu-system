import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { createPinia } from 'pinia';
import { ZiggyVue } from 'ziggy-js';

const appName = 'بوابة المجد التعليمية';
const siteThemes = ['royal', 'ocean', 'emerald', 'violet'];

const applySiteTheme = (theme) => {
    document.documentElement.dataset.siteTheme = siteThemes.includes(theme) ? theme : 'royal';
};

const pages = import.meta.glob('./Pages/**/*.vue');

// PWA install: capture beforeinstallprompt early — it can fire before the
// footer button mounts. PwaInstallButton reads it from here.
if (typeof window !== 'undefined') {
    window.__almagdInstallPrompt = null;
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        window.__almagdInstallPrompt = event;
    });

    // Minimal service worker (installability only; see public/sw.js —
    // navigations/API/auth are never cached). Secure contexts only.
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {
                // Install prompt simply will not appear; the site is unaffected.
            });
        });
    }
}

// Preload the page component chunk immediately when Inertia prefetches a page
router.on('prefetched', (event) => {
    const component = event.detail?.response?.component;
    if (component && pages[`./Pages/${component}.vue`]) {
        pages[`./Pages/${component}.vue`]();
    }
});

// NOTE: no global hover-prefetch. It fired full Inertia requests for every
// link the mouse crossed (exports, receipts, admin records…) and served
// 30s-stale data after mutations. Explicit `prefetch` on nav links remains.

// Global Escape-to-close for the hand-rolled .modal-overlay dialogs, which
// have no key handling of their own. Clicks the dialog's own close/cancel
// affordance (close-labelled button, backdrop, or the overlay itself when
// it carries a @click.self handler) so each page's existing close logic —
// and only that logic — runs. Dialogs that already handle Escape
// (ConfirmDialog, WelcomePopup, Modal) keep working: their handler runs
// first and this becomes a no-op once the overlay is gone.
if (typeof window !== 'undefined') {
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented) return;

        const overlays = [...document.querySelectorAll('.modal-overlay')]
            .filter((el) => el.offsetParent !== null || el.getClientRects().length > 0);
        const overlay = overlays[overlays.length - 1];
        if (!overlay) return;

        const closeButton = overlay.querySelector(
            'button[aria-label*="إغلاق"], button[title*="إغلاق"], [data-modal-close]',
        );
        if (closeButton) {
            closeButton.click();
            return;
        }

        const backdrop = overlay.querySelector(':scope > .absolute.inset-0');
        if (backdrop) {
            backdrop.click();
            return;
        }

        overlay.click();
    });
}

createInertiaApp({
    // Avoid "— بوابة المجد التعليمية" on pages with no title and the doubled
    // suffix on pages whose title already contains the app name.
    title: (title) => {
        const clean = (title || '').trim();
        if (!clean) return appName;
        return clean.includes(appName) ? clean : `${clean} — ${appName}`;
    },

    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            pages,
        ),

    setup({ el, App, props, plugin }) {
        const pinia = createPinia();

        applySiteTheme(props.initialPage.props.settings?.site_theme);
        router.on('navigate', (event) => {
            applySiteTheme(event.detail.page.props.settings?.site_theme);
        });

        const app = createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(pinia)
            .use(ZiggyVue);

        // Set RTL direction on the root element
        el.setAttribute('dir', 'rtl');
        el.setAttribute('lang', 'ar');

        return app.mount(el);
    },

    progress: {
        color:    '#28a18d',  // primary-500
        // Show immediately: admin pages can take a couple of seconds on
        // serverless + remote DB, and the default 250ms delay plus a thin
        // bar left the old page looking frozen with no loading sign.
        delay: 0,
        showSpinner: true,
    },
});
