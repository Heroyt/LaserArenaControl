/** What the Vite plugin of lsr-text-catalog puts in place of `copy.ts` in a build: literal calls become gettext calls. */
import * as generated from '@text-catalog/catalog.compiled';
import { createCompiledCatalog } from 'lsr-text-catalog/compiled';

export const { pgettext, npgettext, htmlPgettext, createCatalog, installCatalog, loadLocale } = createCompiledCatalog(generated);
