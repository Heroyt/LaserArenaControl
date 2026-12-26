import { expect, test, type Page } from '@playwright/test';

import { openStory } from '../a11y-harness';

const STORY = 'lac-nová-hra-apptableplan--udalosti';
const log = (page: Page) => page.locator('[data-log]');
const tile = (page: Page, id: number) => page.locator(`.app-table-plan__table[data-table="${id}"]`);

test('AppTablePlan › the keyboard chooses a table, loads it and frees it, the focus stays on it', async ({ page }) => {
    await openStory(page, STORY);
    const select = tile(page, 2).locator('.app-table-plan__select');
    await expect(select).toHaveAttribute('aria-pressed', 'false');
    await select.focus();
    await page.keyboard.press('Enter');
    await expect(select).toHaveAttribute('aria-pressed', 'true');
    await expect(select).toHaveAccessibleName('2 Obsazený');
    await tile(page, 2).getByRole('button', { name: 'Nahrát: 2' }).press('Enter');
    await tile(page, 2).getByRole('button', { name: 'Uvolnit: 2' }).press('Enter');
    await expect(log(page)).toHaveText('select 2 · load 2 · clean 2');
    await expect(tile(page, 2).getByRole('button')).toHaveCount(1);
    await expect(select).toBeFocused();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppTablePlan › a tap anywhere on a table chooses it, its buttons take a finger', async ({ page }) => {
        await openStory(page, STORY);
        const box = (await tile(page, 9).boundingBox())!;
        await page.touchscreen.tap(box.x + 8, box.y + 8);
        await expect(log(page)).toHaveText('select 9');
        for (const button of await tile(page, 11).locator('[data-action]').all()) {
            const size = (await button.boundingBox())!;
            expect(Math.min(size.width, size.height)).toBeGreaterThanOrEqual(44);
        }
    });
});

test('AppTablePlan › the focus stays with each table freed, one after another', async ({ page }) => {
    await openStory(page, STORY);
    for (const table of [2, 11]) {
        const tile = page.locator(`[data-table="${table}"]`);
        await tile.getByRole('button', { name: /^Uvolnit/ }).press('Enter');
        await expect(tile.locator('.app-table-plan__select')).toBeFocused();
    }
});
