/** What the Vite plugin of lsr-text-catalog puts in place of `copy.ts` in a build: literal calls become gettext calls. */
import * as generated from '@text-catalog/catalog.compiled';
import { createCompiledCatalog } from 'lsr-text-catalog/compiled';
import { inPage, inPageGlobals, rememberPage } from './copy.page';

const catalog = createCompiledCatalog(generated);

export const { createCatalog, loadLocale } = catalog;
export const pgettext = inPage(catalog.pgettext);
export const npgettext = inPage(catalog.npgettext);
export const htmlPgettext = inPage(catalog.htmlPgettext);
export const installCatalog: typeof catalog.installCatalog = (app, instance) => {
    rememberPage(app);
    catalog.installCatalog(app, instance);
    inPageGlobals(app);
};
