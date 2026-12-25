import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';
import { expectContained } from './expectContained';

const STORY = 'lac-základ-apppopover--zavreny';

test('AppPopover › opens beside its button, Esc closes it and the focus returns', async ({ page }) => {
    await openStory(page, STORY);
    const button = page.getByRole('button', { name: 'Panel vedle' });
    await button.focus();
    await page.keyboard.press('Enter');
    const panel = page.getByRole('dialog', { name: 'Sada', exact: true });
    await expect(panel).toBeVisible();
    await expect(panel.locator(':focus')).toHaveCount(1);
    await expectNoAxeViolations(page, 'open popover');
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(button).toBeFocused();
});

test('AppPopover › its button closes it again, a press elsewhere closes it too', async ({ page }) => {
    await openStory(page, STORY);
    const button = page.getByRole('button', { name: 'Panel vedle' });
    const panel = page.getByRole('dialog', { name: 'Sada', exact: true });
    await button.click();
    await expect(panel).toBeVisible();
    await button.click();
    await expect(panel).toBeHidden();
    await button.click();
    await expect(panel).toBeVisible();
    // The engine listens for outside presses from the next task on.
    await page.waitForTimeout(100);
    await page.mouse.click(5, 400);
    await expect(panel).toBeHidden();
});

test('AppPopover › dimmed: the focus stays inside and a press outside closes it', async ({ page }) => {
    await openStory(page, STORY);
    const button = page.getByRole('button', { name: 'Se ztmavením a záhlavím' });
    await button.click();
    const panel = page.getByRole('dialog', { name: 'Stav vesty' });
    await expect(panel).toBeVisible();
    await pressTab(page);
    await pressTab(page);
    await expect(panel.locator(':focus')).toHaveCount(1);
    await page.mouse.click(5, 400);
    await expect(panel).toBeHidden();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true });

    test('AppPopover › a tap opens, a tap outside closes', async ({ page }) => {
        await openStory(page, STORY);
        await page.getByRole('button', { name: 'Panel vedle' }).tap();
        const panel = page.getByRole('dialog', { name: 'Sada', exact: true });
        await expect(panel).toBeVisible();
        await page.touchscreen.tap(400, 900);
        await expect(panel).toBeHidden();
    });
});

test.describe('at 320 px', () => {
    test.use({ viewport: { width: 320, height: 700 } });

    test('AppPopover › the panel holds a long text', async ({ page }) => {
        await openStory(page, 'lac-základ-apppopover--otevreny');
        await expectContained(page.getByRole('dialog', { name: 'Sada', exact: true }), 'popover');
    });
});
