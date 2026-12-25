import { expect, test } from '@playwright/test';

import { openStory, pressTab } from '../a11y-harness';

const STORY = 'lac-nová-hra-appmusicselect--stavy';

test('AppMusicSelect › the keyboard reaches every part, the toggles say their state', async ({ page }) => {
    await openStory(page, STORY);
    const first = page.locator('[data-theme="light"] .app-music-select').first();
    const playlists = first.getByRole('button', { name: 'Playlisty' });
    await playlists.focus();
    await pressTab(page);
    await expect(first.getByRole('combobox', { name: 'Hudební mód:' })).toBeFocused();
    await pressTab(page);
    const group = first.getByRole('button', { name: 'Slučovat hudební skupiny' });
    await expect(group).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(group).toHaveAttribute('aria-pressed', 'true');
    await playlists.press('Space');
    await expect(playlists).toHaveAttribute('aria-pressed', 'true');
    await expect(group).toHaveCount(0);
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    test('AppMusicSelect › a tap toggles and shows no hint', async ({ page }) => {
        await openStory(page, STORY);
        const first = page.locator('[data-theme="light"] .app-music-select').first();
        const group = first.getByRole('button', { name: 'Slučovat hudební skupiny' });
        await group.tap();
        await expect(group).toHaveAttribute('aria-pressed', 'true');
        await page.waitForTimeout(500);
        await expect(page.locator('.app-tooltip')).toBeHidden();
    });
});
