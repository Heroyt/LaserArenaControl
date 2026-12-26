import { expect, test } from '@playwright/test';
import { open } from './newGamePage';

test('New game › dialogs are made on their first opening, and open even when the server is gone', async ({ page }) => {
    await open(page);
    await expect(page.locator('dialog.app-user-search, dialog.app-music-modes, .app-help-drawer__content')).toHaveCount(0);
    await expect(page.locator('.app-table-plan')).toHaveCount(0);
    await page.waitForLoadState('networkidle');
    // The parts were fetched ahead: nothing more is needed from the server.
    await page.route('**/dist/**', (route) => route.abort());
    await page.getByRole('button', { name: 'Zobrazit přehled hudebních módů' }).click();
    await expect(page.locator('dialog.app-music-modes')).toBeVisible();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: /hledat/i }).first().click();
    await expect(page.locator('dialog.app-user-search')).toBeVisible();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Nápověda' }).click();
    await expect(page.locator('.app-help-drawer__content')).toBeVisible();
});
