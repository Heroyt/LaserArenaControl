/** The text catalog of the Vue pages (texts/catalog, lsr/text-catalog). In production builds `copy.compiled.ts` takes its place. */
import { createRuntimeCatalog } from 'lsr-text-catalog/runtime';
import * as generated from '../../temp/texts/catalog';

export const { langText, langTextPlural, createCatalog, installCatalog, loadLocale, loadTexts } = createRuntimeCatalog(generated);

export type Locale = (typeof generated.locales)[number];
export type { TextKey } from '../../temp/texts/catalog';
