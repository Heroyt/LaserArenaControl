import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';
import { expectInWindowAtAll } from '../expectInWindow';

const question = (page: Page) => page.getByRole('dialog', { name: 'Stahují se výsledky' });
const retry = (page: Page) => question(page).getByRole('button', { name: 'Opakovat' });
const cancel = (page: Page) => question(page).getByRole('button', { name: 'Zrušit' });
const log = (page: Page) => page.locator('[data-log]');

test('AppDownloadDialog › locked for 15 s every time, nothing but an answer closes it', async ({ page }) => {
    await page.clock.install();
    await openStory(page, 'lac-nová-hra-appdownloaddialog--zamcene');
    for (const answer of ['retry', 'retry · cancel']) {
        await page.clock.runFor(100);
        await expect(retry(page)).toBeFocused();
        await expect(retry(page)).toHaveAttribute('aria-disabled', 'true');
        await expect(question(page).getByRole('button')).toHaveCount(2);
        await page.keyboard.press('Enter');
        await page.keyboard.press('Escape');
        await page.keyboard.press('Escape');
        await cancel(page).click({ force: true });
        await expect(question(page)).toBeVisible();
        await page.clock.runFor(11_000);
        await expect(retry(page)).toHaveAttribute('aria-disabled', 'true');
        await page.clock.runFor(4_000);
        await expect(retry(page)).not.toHaveAttribute('aria-disabled');
        const last = answer.split(' · ').at(-1)!;
        await (last === 'retry' ? retry(page) : cancel(page)).press('Enter');
        await expect(question(page)).toBeHidden();
        await expect(log(page)).toHaveText(answer);
        if (answer === 'retry') await page.getByRole('button', { name: 'Stahování čeká' }).press('Enter');
    }
});

test('AppDownloadDialog › unlocked state passes axe', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appdownloaddialog--odemcene');
    await expect(question(page)).toBeVisible();
    await expectNoAxeViolations(page, 'unlocked');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppDownloadDialog › the buttons take a finger', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-appdownloaddialog--odemcene');
        for (const button of [retry(page), cancel(page)]) expect((await button.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await cancel(page).tap();
        await expect(log(page)).toHaveText('cancel');
    });
});

for (const story of ['zamcene', 'nemecke']) {
    test(`AppDownloadDialog › ${story}: nothing sticks out from 320 px up`, async ({ page }) => {
        await openStory(page, `lac-nová-hra-appdownloaddialog--${story}`);
        await expectInWindowAtAll(page, 'dialog[open]', story);
    });
}
