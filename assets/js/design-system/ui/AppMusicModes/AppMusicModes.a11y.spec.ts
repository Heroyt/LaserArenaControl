import { expect, test, type Page } from '@playwright/test';

import { openStory } from '../a11y-harness';
import { expectInWindowAtAll } from '../expectInWindow';

const overview = (page: Page) => page.getByRole('dialog', { name: 'Hudební módy' });
const log = (page: Page) => page.locator('[data-log]').first();

test('AppMusicModes › a card picks its group, a member its mode, the dialog closes', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appmusicmodes--stavy');
    const button = page.getByRole('button', { name: 'Přehled hudby' });
    await button.press('Enter');
    await overview(page).getByRole('button', { name: 'Group A' }).press('Enter');
    await expect(overview(page)).toBeHidden();
    await expect(button).toBeFocused();
    await expect(log(page)).toHaveText('pickGroup Group A');
    await page.keyboard.press('Enter');
    await overview(page).getByRole('button', { name: 'Music 30' }).press('Enter');
    await expect(log(page)).toHaveText('pickGroup Group A · pickMode 30');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppMusicModes › a tap on a card picks the group, on a member the mode', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-appmusicmodes--otevreny');
        const member = overview(page).getByRole('button', { name: 'Music 23' });
        expect((await member.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        const card = (await overview(page).locator('.app-music-modes__card').first().boundingBox())!;
        await page.touchscreen.tap(card.x + card.width - 8, card.y + card.height - 8);
        await expect(log(page)).toHaveText('pickGroup Music 17');
    });
});

test('AppMusicModes › nothing sticks out from 320 px up', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appmusicmodes--otevreny');
    await expectInWindowAtAll(page, 'dialog[open]', 'overview');
});
