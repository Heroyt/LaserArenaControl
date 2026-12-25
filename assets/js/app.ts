import { createCatalog, installCatalog, loadLocale } from '@/copy';
import { loadPolyfills } from '@/design-system/polyfills';
import type { ShellProps } from '@/payload/types';
import { createInertiaApp } from '@inertiajs/vue3';
import { createApp, h, type DefineComponent } from 'vue';

// The pages of the controllers: `vuePage('settings/Packs')` is `pages/settings/Packs.vue`.
const pages = import.meta.glob<DefineComponent>('./pages/**/*.vue', { import: 'default' });

// The polyfills of the features that are not yet everywhere, before anything renders (they import nothing where the browser has them).
await loadPolyfills().catch((error: unknown) => console.error(error));

createInertiaApp({
    id: 'app',
    resolve: async (name, page) => {
        const load = pages[`./pages/${name}.vue`];
        if (!load) throw new Error(`Unknown Inertia page: ${name}`);
        // A page's texts load with it: the language must be chosen first.
        await loadLocale((page?.props.shell as ShellProps).locale);
        return load();
    },
    setup({ el, App, props, plugin }) {
        const app = createApp({ render: () => h(App, props) }).use(plugin);
        installCatalog(app, createCatalog({ locale: (props.initialPage.props.shell as ShellProps).locale }));
        app.mount(el);
    },
});

// The same service worker as on the Latte pages, so it is updated from any page.
if ('serviceWorker' in navigator) {
    void navigator.serviceWorker.register('/dist/service-worker.js', { scope: '/' });
}
