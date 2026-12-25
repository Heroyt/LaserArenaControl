import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';
import { expectInWindowAtAll } from '../expectInWindow';

test('AppHelpDrawer › opens from its button, closes with Esc and returns the focus', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-apphelpdrawer--stavy');
    const button = page.getByRole('button', { name: 'Otevřít nápovědu' });
    await button.focus();
    await page.keyboard.press('Enter');
    const help = page.getByRole('dialog', { name: 'Nápověda' });
    await expect(help).toBeVisible();
    await expect(help.locator(':focus')).toHaveCount(1);
    await expectNoAxeViolations(page, 'help');
    await page.keyboard.press('Escape');
    await expect(help).toBeHidden();
    await expect(button).toBeFocused();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppHelpDrawer › its close button takes a finger', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-apphelpdrawer--otevrena');
        const help = page.getByRole('dialog', { name: 'Nápověda' });
        const close = help.getByRole('button', { name: 'Zavřít' });
        const box = (await close.boundingBox())!;
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
        await close.tap();
        await expect(help).toBeHidden();
    });
});

for (const story of ['otevrena', 'nemecka']) {
    test(`AppHelpDrawer › ${story}: nothing sticks out from 320 px up`, async ({ page }) => {
        await openStory(page, `lac-nová-hra-apphelpdrawer--${story}`);
        await expectInWindowAtAll(page, 'dialog[open]', story);
    });
}
