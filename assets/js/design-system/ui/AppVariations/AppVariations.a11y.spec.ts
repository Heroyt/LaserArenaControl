import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';

const STORY = 'lac-nová-hra-appvariations--stavy';

test('AppVariations › the button unfolds, arrows choose, Tab goes to the next variation', async ({ page }) => {
    await openStory(page, STORY);
    const first = page.locator('[data-theme="light"] .app-variations').first();
    const toggle = first.getByRole('button', { name: 'Variace' });
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expectNoAxeViolations(page, 'open variations');
    await pressTab(page);
    const length = first.getByRole('group', { name: 'Délka:' });
    await expect(length.getByRole('radio', { name: '15 minut' })).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(length.getByRole('radio', { name: '13 minut' })).toBeChecked();
    await pressTab(page);
    await expect(first.getByRole('group', { name: 'Miny:' }).getByRole('radio', { name: 'Ne' })).toBeFocused();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    test('AppVariations › a tap unfolds and chooses a value of 44 px', async ({ page }) => {
        await openStory(page, STORY);
        const first = page.locator('[data-theme="light"] .app-variations').first();
        await first.getByRole('button', { name: 'Variace' }).tap();
        const value = first.locator('.app-variations__value', { hasText: '10 minut' });
        expect((await value.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await value.tap();
        await expect(value.getByRole('radio')).toBeChecked();
    });
});
