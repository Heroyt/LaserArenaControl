import { expect, test, type Page } from '@playwright/test';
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

const later = [
    { part: 'AppHelpDrawer', button: (page: Page) => page.getByRole('button', { name: 'Nápověda' }), shown: '.app-help-drawer__content' },
    { part: 'AppMusicModes', button: (page: Page) => page.getByRole('button', { name: 'Zobrazit přehled hudebních módů' }), shown: 'dialog.app-music-modes' },
    { part: 'AppTablePlan', button: (page: Page) => page.locator('.app-game-drawers__dock .app-drawer-tab', { hasText: 'Stoly' }), shown: '.app-table-plan' },
];
for (const { part, button, shown } of later) {
    test(`New game › ${part} whose code did not come says so, and comes on the next opening`, async ({ page }) => {
        // Not fetched ahead: the opening itself asks for it.
        await page.addInitScript(() => (window.requestIdleCallback = () => 0));
        await open(page);
        let gone = true;
        await page.route(`**/${part}-*`, (route) => (gone ? route.abort() : route.fallback()));
        await button(page).click();
        await expect(page.locator('.app-toast', { hasText: 'Server neodpovídá' })).toBeVisible();
        await expect(page.locator(shown)).toHaveCount(0);
        gone = false;
        await button(page).click();
        await expect(page.locator(shown)).toBeVisible();
    });
}
