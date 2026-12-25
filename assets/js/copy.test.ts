import { createApp } from 'vue';
import { describe, expect, it } from 'vitest';

import { createCatalog, installCatalog, langText, loadLocale, loadTexts } from '@/copy';

describe('the text facade', () => {
    // A click, a watcher or a promise has no injection context: the page's language must still answer.
    it('speaks the page’s language outside of setup and render', async () => {
        await loadTexts(['packs']);
        await loadLocale('en_US');
        const app = createApp({});
        installCatalog(app, createCatalog({ locale: 'en_US' }));

        expect(langText('packs.undo')).toBe('Undo');
        // A template's handler reaches the text through the app's global.
        expect((app.config.globalProperties.$langText as typeof langText)('packs.undo')).toBe('Undo');
    });
});
