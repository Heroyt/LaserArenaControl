import { expect, test } from '@playwright/test';

import { openStory, pressTab } from '../a11y-harness';
import { expectContained } from '../AppPopover/expectContained';

const STORY = 'lac-nová-hra-appprintcontrols--stavy';

test('AppPrintControls › copies and board actions by the keyboard', async ({ page }) => {
    await openStory(page, STORY);
    const first = page.locator('[data-theme="light"] .app-print-controls').first();
    const said = page.locator('[data-theme="light"]').getByRole('status').first();
    await first.getByRole('button', { name: 'Tisknout poslední hru 2×' }).press('Enter');
    await expect(said).toHaveText('tisk 2×');
    await first.getByRole('button', { name: 'Tisknout poslední hru ×', exact: true }).focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    await expect(said).toHaveText('tisk 5×');
    await expect(first.getByRole('button', { name: 'Tisknout poslední hru ×', exact: true })).toBeFocused();
    await pressTab(page);
    await page.keyboard.press('Enter');
    await expect(page.getByRole('menuitem', { name: 'Zobrazit poslední hru' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(said).toHaveText('poslední hra na tabuli');
});

test.describe('at 320 px by touch', () => {
    test.use({ viewport: { width: 320, height: 700 }, hasTouch: true, isMobile: true });

    test('AppPrintControls › the board menu holds its items', async ({ page }) => {
        await openStory(page, STORY);
        await page.locator('[data-theme="light"]').getByRole('button', { name: 'Akce výsledkové tabule' }).first().tap();
        await expectContained(page.getByRole('menu'), 'board menu');
        await page.getByRole('menuitem', { name: 'Testovací obrazovka' }).tap();
        await expect(page.locator('[data-theme="light"]').getByRole('status').first()).toHaveText('akce Testovací obrazovka');
    });
});
