import { expect, test } from '@playwright/test';
import { openStory } from '../a11y-harness';

// A file of its own: the launch option below needs a worker of its own.
// A classic scrollbar takes width (Windows, Linux, or macOS set to always show scrollbars). Headless Chromium hides scrollbars unless told
// otherwise; where the engine still shows overlay scrollbars (macOS by default), there is nothing to shift and the test is skipped.
test.use({ launchOptions: { ignoreDefaultArgs: ['--hide-scrollbars'] } });

test.describe('AppDialog with a classic scrollbar', () => {
    test("the scroll lock keeps the scrollbar's gutter, so the page does not shift sideways", async ({ page }) => {
        await openStory(page, 'components-appdialog--closed');
        // The width the page lays out in. The root's own clientWidth leaves out a gutter that `overflow: hidden` keeps, so the body is measured.
        const width = () => page.evaluate(() => document.body.getBoundingClientRect().width);
        const opener = page.getByRole('button', { name: 'Delete the draft' });
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });

        // A page without a scrollbar gets no gutter either.
        const shortPage = await width();
        await opener.click();
        await expect(dialog).toBeVisible();
        expect(await width()).toBe(shortPage);
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();

        await page.evaluate(() => document.body.append(Object.assign(document.createElement('div'), { style: 'block-size: 300vh' })));
        const longPage = await width();
        test.skip(longPage === shortPage, 'this engine shows overlay scrollbars only');
        await opener.click();
        await expect(dialog).toBeVisible();
        expect(await width()).toBe(longPage);
    });
});
