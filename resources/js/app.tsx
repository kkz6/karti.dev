import '@shared/../css/app.css';

import type { Page } from '@inertiajs/core';
import { createInertiaApp, router } from '@inertiajs/react';
import { AppNotifications } from '@shared/components/app-notifications';
import { initializeTheme } from '@shared/hooks/use-appearance';
import { formatDocumentTitle } from '@shared/lib/site-metadata';
import type { SiteSettings } from '@shared/types/site-settings';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { type Config, route } from 'ziggy-js';

// Some page modules create navigation links as soon as their imports resolve.
const initialPage: Page = JSON.parse(document.getElementById('app')!.dataset.page!);
const ziggy = initialPage.props.ziggy as Config;
if (ziggy?.routes) {
    Object.assign(globalThis, { route, Ziggy: { ...ziggy, location: undefined } });
}

let siteName = 'karti.dev';
let hasSeo = false;
router.on('navigate', ({ detail }) => {
    const props = detail.page.props;
    siteName = (props.site as SiteSettings).name;
    hasSeo = Boolean(props.seo);
});

createInertiaApp({
    page: initialPage,
    title: (title) => formatDocumentTitle(title, siteName, hasSeo),
    resolve: (name) => {
        if (name.includes('::')) {
            const [module, page] = name.split('::');

            return resolvePageComponent(
                `../../modules/${module}/resources/js/pages/${page}.tsx`,
                import.meta.glob('../../modules/*/resources/js/pages/**/*.tsx'),
            );
        } else {
            return resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx'));
        }
    },
    setup({ el, App, props }) {
        const shared = props.initialPage.props;
        siteName = (shared.site as SiteSettings).name;
        hasSeo = Boolean(shared.seo);
        const content = (
            <>
                <App {...props} />
                <AppNotifications initial={shared.notifications} />
            </>
        );
        if (el.hasChildNodes()) hydrateRoot(el, content);
        else createRoot(el).render(content);
    },
    progress: {
        color: '#0D9488',
        delay: 100,
    },
});

// This will set light / dark mode on load...
initializeTheme();
