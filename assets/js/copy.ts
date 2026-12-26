/** The text catalog of the Vue pages (texts/catalog, lsr/text-catalog). In production builds `copy.compiled.ts` takes its place. */
import { createRuntimeCatalog } from 'lsr-text-catalog/runtime';
import * as generated from '../../temp/texts/catalog';
import { inPage, inPageGlobals, rememberPage } from './copy.page';

const catalog = createRuntimeCatalog(generated);

export const { createCatalog, loadLocale, loadTexts } = catalog;
export const langText = inPage(catalog.langText);
export const langTextPlural = inPage(catalog.langTextPlural);
export const installCatalog: typeof catalog.installCatalog = (app, instance) => {
    rememberPage(app);
    catalog.installCatalog(app, instance);
    inPageGlobals(app);
};

export type Locale = (typeof generated.locales)[number];
export type { TextKey } from '../../temp/texts/catalog';
