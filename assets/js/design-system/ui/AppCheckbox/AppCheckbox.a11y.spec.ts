import { expect, test } from '@playwright/test';
import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';

// The APG checkbox pattern: https://www.w3.org/WAI/ARIA/apg/patterns/checkbox/ (Space toggles; the box is in the Tab order).
const states = ['default', 'checked', 'with-hint', 'invalid', 'disabled', 'disabled-checked', 'label-with-link'];
const name = 'Send me the receipt by email';

test.describe('AppCheckbox', () => {
    test('has no axe violations in every state, in light and dark', async ({ page }) => {
        for (const scheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme: scheme });
            for (const state of states) {
                const id = `components-appcheckbox--${state}`;
                await openStory(page, id);
                await expectNoAxeViolations(page, `${id} (${scheme})`);
                const box = page.getByRole('checkbox');
                if (await box.isEnabled()) {
                    await box.focus();
                    await expectNoAxeViolations(page, `${id}, focused (${scheme})`);
                }
            }
        }
    });

    test('is reached with Tab and toggled with Space, and shows a focus ring', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--default');
        const box = page.getByRole('checkbox', { name });
        await expect(box).not.toBeChecked();
        await pressTab(page);
        await expect(box).toBeFocused();
        await expect(box).toHaveCSS('outline-style', 'solid');
        await page.keyboard.press('Space');
        await expect(box).toBeChecked();
        await page.keyboard.press('Space');
        await expect(box).not.toBeChecked();
    });

    test('a click on the label toggles it', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--default');
        const box = page.getByRole('checkbox', { name });
        await page.locator('label', { hasText: name }).click();
        await expect(box).toBeChecked();
    });

    test('starts checked when it is checked', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--checked');
        const box = page.getByRole('checkbox', { name });
        await expect(box).toBeChecked();
        await box.focus();
        await page.keyboard.press('Space');
        await expect(box).not.toBeChecked();
    });

    test('announces the hint as the description', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--with-hint');
        await expect(page.getByRole('checkbox', { name })).toHaveAccessibleDescription('One email, right after the payment.');
    });

    test('an error marks it invalid and is its description', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--invalid');
        const box = page.getByRole('checkbox', { name: 'I accept the terms' });
        await expect(box).toHaveAttribute('aria-invalid', 'true');
        await expect(box).toHaveAccessibleDescription('You must accept the terms to continue.');
        await pressTab(page);
        await expect(box).toBeFocused();
        await expect(box).toHaveCSS('outline-style', 'solid');
    });

    test('a disabled box is skipped by Tab and does not toggle', async ({ page }) => {
        for (const state of ['disabled', 'disabled-checked']) {
            await openStory(page, `components-appcheckbox--${state}`);
            const box = page.getByRole('checkbox', { name });
            const before = await box.isChecked();
            await expect(box).toBeDisabled();
            await pressTab(page);
            await expect(box).not.toBeFocused();
            await page.keyboard.press('Space');
            await page.locator('label', { hasText: name }).click({ force: true });
            expect(await box.isChecked()).toBe(before);
        }
    });

    test('a link in the label stays a link: Tab goes box, then link', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--label-with-link');
        const box = page.getByRole('checkbox', { name: /I accept the terms of service/ });
        await pressTab(page);
        await expect(box).toBeFocused();
        await pressTab(page);
        await expect(page.getByRole('link', { name: 'terms of service' })).toBeFocused();
    });

    test("keeps the caller's aria-describedby and aria-invalid, joined with the hint and the error", async ({ page }) => {
        await openStory(page, 'components-appcheckbox--caller-described-by');
        const box = page.getByRole('checkbox', { name: 'Send me the receipt by email' });
        await expect(box).toHaveAttribute('aria-describedby', 'story-terms-note');
        await expect(box).toHaveAttribute('aria-invalid', 'true');
        await expect(box).toHaveAccessibleDescription('The terms changed on 1 December.');

        await openStory(page, 'components-appcheckbox--caller-described-by-with-hint');
        await expect(box).toHaveAccessibleDescription('The terms changed on 1 December. One email, right after the payment.');
    });
});
