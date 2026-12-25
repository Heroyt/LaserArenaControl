import { expect, test } from '@playwright/test';

import { openStory, pressTab } from '../a11y-harness';
import { expectInWindowAtAll } from '../expectInWindow';

test('AppPackNotice › the link and "hide" are reached by the keyboard', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-apppacknotice--udalosti');
    await pressTab(page);
    await expect(page.getByRole('link', { name: 'Stav vest' }).first()).toBeFocused();
    await pressTab(page);
    await expect(page.getByRole('button', { name: 'Skrýt' }).first()).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-log]')).toHaveText('dismiss');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppPackNotice › its link and button take a finger', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-apppacknotice--udalosti');
        const hide = page.getByRole('button', { name: 'Skrýt' }).first();
        expect((await hide.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        expect((await page.getByRole('link', { name: 'Stav vest' }).first().boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await hide.tap();
        await expect(page.locator('[data-log]')).toHaveText('dismiss');
    });
});

test('AppPackNotice › nothing sticks out from 320 px up', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-apppacknotice--udalosti');
    await expectInWindowAtAll(page, '.app-pack-notice', 'notice');
});
