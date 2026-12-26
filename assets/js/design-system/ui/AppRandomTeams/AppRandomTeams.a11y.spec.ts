import { expect, test } from '@playwright/test';

import { openStory, pressTab } from '../a11y-harness';

const STORY = 'lac-nová-hra-apprandomteams--stavy';

test('AppRandomTeams › Space picks colours, the buttons only ask', async ({ page }) => {
    await openStory(page, STORY);
    const light = page.locator('[data-theme="light"]');
    const colours = light.getByRole('group', { name: 'Barvy týmů pro náhodné rozdělení' }).first();
    await colours.getByRole('checkbox', { name: 'Červený tým' }).focus();
    await page.keyboard.press('Space');
    await pressTab(page);
    await pressTab(page);
    await page.keyboard.press('Space');
    await expect(colours.getByRole('checkbox', { name: 'Modrý tým' })).toBeChecked();
    await light.getByRole('button', { name: 'Náhodně', exact: true }).first().press('Enter');
    await expect(light.getByRole('status').filter({ hasText: 'náhodně:' })).toHaveText('náhodně: 0,2');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    test('AppRandomTeams › a tap picks and unpicks a colour', async ({ page }) => {
        await openStory(page, STORY);
        const colour = page.locator('[data-theme="light"] .app-random-teams__color').first();
        expect((await colour.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await colour.tap();
        await expect(colour.getByRole('checkbox')).toBeChecked();
        await colour.tap();
        await expect(colour.getByRole('checkbox')).not.toBeChecked();
    });
});
