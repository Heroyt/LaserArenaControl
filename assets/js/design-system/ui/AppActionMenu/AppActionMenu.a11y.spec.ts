import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';
import { expectContained } from '../AppPopover/expectContained';

const STORY = 'lac-základ-appactionmenu--stavy';

test('AppActionMenu › the keyboard opens, moves, chooses and returns to the button', async ({ page }) => {
    await openStory(page, STORY);
    const button = page.getByRole('button', { name: 'Tisknout poslední hru ×' });
    await button.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('menuitem', { name: '× 3' })).toBeFocused();
    await expectNoAxeViolations(page, 'open menu');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').first()).toHaveText('Vybráno: 4');
    await expect(button).toBeFocused();

    await page.keyboard.press('ArrowDown');
    await expect(page.getByRole('menu')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('menu')).toBeHidden();
    await expect(button).toBeFocused();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true });

    test('AppActionMenu › a tap opens and chooses, the items take a finger', async ({ page }) => {
        await openStory(page, STORY);
        await page.getByRole('button', { name: 'Tisknout poslední hru ×' }).tap();
        const item = page.getByRole('menuitem', { name: '× 5' });
        expect((await item.boundingBox())!.height).toBeGreaterThanOrEqual(36);
        await item.tap();
        await expect(page.getByRole('status').first()).toHaveText('Vybráno: 5');
        await expect(page.getByRole('menu')).toBeHidden();
    });
});

test.describe('at 320 px', () => {
    test.use({ viewport: { width: 320, height: 700 } });

    test('AppActionMenu › the menu holds its items, long and German', async ({ page }) => {
        await openStory(page, STORY);
        for (const name of ['Akce výsledkové tabule', 'Ergebnisanzeige']) {
            await page.getByRole('button', { name }).click();
            await expectContained(page.getByRole('menu'), name);
            await page.keyboard.press('Escape');
        }
    });
});
