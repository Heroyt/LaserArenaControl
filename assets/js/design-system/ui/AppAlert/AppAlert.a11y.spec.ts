import { expect, test } from '@playwright/test';
import { expectNoAxeViolations, openStory } from '../a11y-harness';

// Live regions: `danger` and `warning` are role="alert", `info` and `success` role="status" (WCAG 4.1.3).
const tones = [
    { story: 'info', role: 'status', title: 'Heads up' },
    { story: 'success', role: 'status', title: 'Saved' },
    { story: 'warning', role: 'alert', title: 'Almost full' },
    { story: 'danger', role: 'alert', title: 'Payment failed' },
] as const;

test.describe('AppAlert', () => {
    test('has no axe violations in every tone and without a title, in light and dark', async ({ page }) => {
        for (const scheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme: scheme });
            for (const story of [...tones.map((tone) => tone.story), 'without-title', 'tones']) {
                const id = `components-appalert--${story}`;
                await openStory(page, id);
                await expectNoAxeViolations(page, `${id} (${scheme})`);
            }
        }
    });

    for (const { story, role, title } of tones) {
        test(`the ${story} tone is role="${role}" with its title and text`, async ({ page }) => {
            await openStory(page, `components-appalert--${story}`);
            const alert = page.getByRole(role);
            await expect(alert).toHaveCount(1);
            await expect(alert).toHaveAttribute('data-tone', story);
            await expect(alert).toContainText(title);
            await expect(alert).toContainText('Your changes are saved as a draft');
        });
    }

    test('the other role is absent: a status is not an alert and the reverse', async ({ page }) => {
        await openStory(page, 'components-appalert--info');
        await expect(page.getByRole('alert')).toHaveCount(0);
        await openStory(page, 'components-appalert--danger');
        await expect(page.getByRole('status')).toHaveCount(0);
    });

    test('is not in the Tab order and renders without a title', async ({ page }) => {
        await openStory(page, 'components-appalert--without-title');
        await expect(page.locator('.app-alert__title')).toHaveCount(0);
        await page.keyboard.press('Tab');
        expect(await page.evaluate(() => document.activeElement === document.body)).toBe(true);
    });

    test('the tones differ by their marker, not only by text', async ({ page }) => {
        await openStory(page, 'components-appalert--tones');
        const colours = await page
            .locator('.app-alert')
            .evaluateAll((alerts) => alerts.map((alert) => getComputedStyle(alert).borderInlineStartColor));
        expect(new Set(colours).size).toBe(4);
    });
});
