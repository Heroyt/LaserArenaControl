import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';

const STORY = 'lac-základ-apptooltip--stavy';

test('AppTooltip › shows on keyboard focus and on hover, Esc hides it', async ({ page }) => {
    await openStory(page, STORY);
    const button = page.getByRole('button', { name: 'Smazat vše' });
    await pressTab(page);
    await expect(button).toBeFocused();
    const hint = page.getByRole('tooltip', { name: 'Smazat vše' });
    await expect(hint).toBeAttached();
    await expect(page.locator('.app-tooltip')).toBeVisible();
    await expectNoAxeViolations(page, 'open tooltip');
    await page.keyboard.press('Escape');
    await expect(page.locator('.app-tooltip')).toBeHidden();
    await expect(button).toBeFocused();

    await page.getByRole('button', { name: 'Tisknout poslední hru 1×' }).hover();
    await expect(page.locator('.app-tooltip')).toBeVisible();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true });

    test('AppTooltip › a tap presses the button and leaves no hint', async ({ page }) => {
        await openStory(page, STORY);
        await page.getByRole('button', { name: 'Smazat vše' }).tap();
        await page.waitForTimeout(500);
        await expect(page.locator('.app-tooltip')).toBeHidden();
    });
});

test('AppTooltip › the print button of the comparison is named for what the tooltip says', async ({ page }) => {
    await openStory(page, 'lac-základ-apptooltip--dnes-nove');
    await expect(page.getByRole('button', { name: /Tisknout/ })).toHaveCount(1);
});
