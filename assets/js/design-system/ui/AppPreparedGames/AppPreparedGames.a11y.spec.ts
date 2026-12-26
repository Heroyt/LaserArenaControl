import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';

const STORY = 'lac-nová-hra-apppreparedgames--udalosti';
const log = (page: Page) => page.locator('[data-log]');

test('AppPreparedGames › the keyboard loads and deletes, the focus stays in the list', async ({ page }) => {
    await openStory(page, STORY);
    const cards = page.locator('.app-prepared-games__card');
    await cards.nth(0).locator('[data-action="load"]').focus();
    await page.keyboard.press('Enter');
    await expect(log(page)).toHaveText('load 4');
    await cards.nth(1).locator('[data-action="delete"]').focus();
    await page.keyboard.press('Enter');
    await expect(log(page)).toContainText('delete 3');
    await expect(cards).toHaveCount(3);
    await expect(cards.nth(1).locator('[data-action="delete"]')).toBeFocused();
});

test('AppPreparedGames › delete all asks first, keeping is the focused answer', async ({ page }) => {
    await openStory(page, STORY);
    const all = page.getByRole('button', { name: 'Smazat vše' });
    await all.focus();
    await page.keyboard.press('Enter');
    const question = page.getByRole('dialog', { name: 'Smazat všechny připravené hry?' });
    await expect(question.getByRole('button', { name: 'Ponechat' })).toBeFocused();
    await expectNoAxeViolations(page, 'delete all question');
    await page.keyboard.press('Escape');
    await expect(question).toBeHidden();
    await expect(all).toBeFocused();
    await expect(log(page)).toHaveText('');

    await page.keyboard.press('Enter');
    await question.getByRole('button', { name: 'Smazat vše' }).click();
    await expect(log(page)).toHaveText('deleteAll');
    await expect(page.getByText('Žádné připravené hry.')).toBeVisible();
    await expect(all).toHaveAttribute('aria-disabled', 'true');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppPreparedGames › the buttons take a finger', async ({ page }) => {
        await openStory(page, STORY);
        const load = page.locator('[data-action="load"]').first();
        const box = (await load.boundingBox())!;
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
        await load.tap();
        await expect(log(page)).toHaveText('load 4');
    });
});
