import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';
import { expectInWindowAtAll } from '../expectInWindow';

const dialog = (page: Page) => page.getByRole('dialog', { name: 'Vyhledat hráče' });

test('AppUserSearch › types, moves into the results with the arrows and picks', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appusersearch--stavy');
    const button = page.getByRole('button', { name: 'Prázdné' });
    await button.press('Enter');
    const field = dialog(page).getByRole('searchbox', { name: 'Hledat...' });
    await expect(field).toBeFocused();
    await page.keyboard.type('Al');
    await expect(dialog(page).locator('.app-user-search__state')).toHaveText('Hledá se...');
    await expect(dialog(page).locator('.app-user-search__result')).toHaveCount(3);
    await expectNoAxeViolations(page, 'results');
    await page.keyboard.press('Enter');
    await expect(dialog(page)).toBeVisible();
    await page.keyboard.press('ArrowDown');
    await expect(dialog(page).getByRole('button', { name: /9-TST01/ })).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    await expect(field).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(dialog(page)).toBeHidden();
    await expect(button).toBeFocused();
    await expect(page.locator('[data-log]').first()).toHaveText('pick 9-TST02');
});

test('AppUserSearch › Esc and a press beside it close it; nothing found is said', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await openStory(page, 'lac-nová-hra-appusersearch--prazdny');
    await dialog(page).getByRole('searchbox').fill('Zzz');
    await expect(dialog(page).locator('.app-user-search__state')).toHaveText('Žádný hráč nenalezen.');
    // Chromium's Esc clears a search field first; an empty one lets it close the dialog.
    await dialog(page).getByRole('searchbox').fill('');
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toBeHidden();
    await openStory(page, 'lac-nová-hra-appusersearch--prazdny');
    await expect(dialog(page)).toBeVisible();
    await page.mouse.click(20, 600);
    await expect(dialog(page)).toBeHidden();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppUserSearch › a result takes a finger', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-appusersearch--otevreny');
        const result = dialog(page).getByRole('button', { name: /9-TST03/ });
        expect((await result.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await result.tap();
        await expect(page.locator('[data-log]')).toHaveText('pick 9-TST03');
    });
});

for (const story of ['dlouhy', 'otevreny']) {
    test(`AppUserSearch › ${story}: nothing sticks out from 320 px up`, async ({ page }) => {
        await openStory(page, `lac-nová-hra-appusersearch--${story}`);
        await expectInWindowAtAll(page, 'dialog[open]', story);
    });
}
