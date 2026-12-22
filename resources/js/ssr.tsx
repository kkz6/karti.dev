import { createInertiaApp } from '@inertiajs/react';
import createServer from '@inertiajs/react/server';
import { AppNotifications } from '@shared/components/app-notifications';
import { formatDocumentTitle } from '@shared/lib/site-metadata';
import type { SiteSettings } from '@shared/types/site-settings';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { AsyncLocalStorage } from 'node:async_hooks';
import ReactDOMServer from 'react-dom/server';
import { type Config, route } from 'ziggy-js';

// Concurrent renders must resolve route names against their own request URL.
const routes = new AsyncLocalStorage<Config>();
Object.defineProperty(globalThis, 'Ziggy', { get: () => routes.getStore() });
Object.assign(globalThis, { route });

createServer((page) => {
    const ziggy = page.props.ziggy as Config & { location: string };
    return routes.run({ ...ziggy, location: new URL(ziggy.location) }, () =>
        createInertiaApp({
            page,
            render: ReactDOMServer.renderToString,
            title: (title) => formatDocumentTitle(title, (page.props.site as SiteSettings).name, Boolean(page.props.seo)),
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
            setup: ({ App, props }) => (
                <>
                    <App {...props} />
                    <AppNotifications initial={page.props.notifications} />
                </>
            ),
        }),
    );
});
