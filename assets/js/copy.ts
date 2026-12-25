/** The text catalog of the Vue pages (texts/catalog, lsr/text-catalog). In production builds `copy.compiled.ts` takes its place. */
import * as generated from '../../temp/texts/catalog';
import { createRuntimeCatalog } from 'lsr-text-catalog/runtime';

export const { langText, langTextPlural, createCatalog, installCatalog, loadLocale } = createRuntimeCatalog(generated);

export type Locale = (typeof generated.locales)[number];
export type { TextKey } from '../../temp/texts/catalog';
