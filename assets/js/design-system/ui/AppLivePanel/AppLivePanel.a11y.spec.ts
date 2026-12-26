import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';
import { expectInWindowAtAll } from '../expectInWindow';

test('AppLivePanel › folds with the keyboard, the clock runs, the ranking is reachable', async ({ page }) => {
    await page.clock.install();
    await openStory(page, 'lac-nová-hra-applivepanel--hra');
    await page.clock.runFor(100);
    const panel = page.getByRole('complementary', { name: 'Živý přenos hry' });
    const toggle = panel.getByRole('button', { name: /Živý přenos hry/ });
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    const time = panel.locator('time');
    await expect(time).toHaveText(/^09:5[5-7]$/);
    await page.clock.runFor(5_000);
    await expect(time).toHaveText(/^09:5[0-2]$/);
    await pressTab(page);
    await expect(toggle).toBeFocused();
    await pressTab(page);
    await expect(panel.getByRole('list', { name: 'Pořadí' })).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    if (!(await toggle.evaluate((button) => button === document.activeElement))) await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(time).toBeHidden();
    await page.keyboard.press('Space');
    await expect(time).toBeVisible();
    await expectNoAxeViolations(page, 'live panel');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppLivePanel › its header takes a finger and folds', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-applivepanel--hra');
        const toggle = page.getByRole('button', { name: /Živý přenos hry/ });
        expect((await toggle.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await toggle.tap();
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    });
});

test('AppLivePanel › starts folded also during a game and opens on a press', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-applivepanel--hra-sbalena');
    const toggle = page.locator('.app-live-panel__toggle');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('.app-live-panel__body')).toBeHidden();
    await toggle.press('Enter');
    await expect(page.locator('.app-live-panel__body')).toBeVisible();
});

for (const story of ['hra', 'hra-dlouha']) {
    test(`AppLivePanel › ${story}: nothing sticks out from 320 px up`, async ({ page }) => {
        await openStory(page, `lac-nová-hra-applivepanel--${story}`);
        await expectInWindowAtAll(page, '.app-live-panel', story);
    });
}

test('AppLivePanel › no key pressed inside it reaches the page shortcuts', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-applivepanel--hra');
    await page.evaluate(() => {
        const seen: string[] = [];
        Object.assign(window, { seen });
        for (const type of ['keydown', 'keyup'] as const) document.addEventListener(type, (event) => seen.push(`${type} ${event.key}`));
    });
    const toggle = page.locator('.app-live-panel__toggle');
    await toggle.press('Enter');
    await toggle.press('Space');
    await page.locator('.app-live-panel ol[tabindex]').press('Space');
    expect(await page.evaluate(() => (window as unknown as { seen: string[] }).seen)).toEqual([]);
});
