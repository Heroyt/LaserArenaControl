import { expect, test } from '@playwright/test';
import { expectNoAxeViolations, openStory } from '../a11y-harness';

// A labelled text input: https://www.w3.org/WAI/ARIA/apg/practices/names-and-descriptions/ and WCAG 3.3.1, 3.3.2, 1.4.11.
const states = ['default', 'with-hint', 'required', 'invalid', 'disabled', 'password'];

test.describe('AppTextField', () => {
    test('has no axe violations in every state, in light and dark', async ({ page }) => {
        for (const scheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme: scheme });
            for (const state of states) {
                const id = `components-apptextfield--${state}`;
                await openStory(page, id);
                await expectNoAxeViolations(page, `${id} (${scheme})`);
                // The focused state is a state too: the ring must not hide the border, nor fail contrast.
                const input = page.getByRole('textbox').or(page.locator('input[type="password"]'));
                if (await input.isEnabled()) {
                    await input.focus();
                    await expectNoAxeViolations(page, `${id}, focused (${scheme})`);
                }
            }
        }
    });

    test('is reached with Tab, shows a focus ring and takes typing', async ({ page }) => {
        await openStory(page, 'components-apptextfield--default');
        const input = page.getByLabel('Email address');
        await expect(input).toHaveAttribute('type', 'email');
        await expect(input).toHaveAttribute('autocomplete', 'email');
        await expect(input).not.toHaveAttribute('aria-invalid');
        await expect(input).not.toHaveAttribute('aria-describedby');

        await page.keyboard.press('Tab');
        await expect(input).toBeFocused();
        await expect(input).toHaveCSS('outline-style', 'solid');
        await page.keyboard.type('ada@example.com');
        await expect(input).toHaveValue('ada@example.com');
    });

    test('a click on the label focuses the input', async ({ page }) => {
        await openStory(page, 'components-apptextfield--default');
        await page.locator('label', { hasText: 'Email address' }).click();
        await expect(page.getByLabel('Email address')).toBeFocused();
    });

    test('announces the hint as the input description', async ({ page }) => {
        await openStory(page, 'components-apptextfield--with-hint');
        const input = page.getByLabel('Email address');
        await expect(input).toHaveAccessibleDescription('We only use it to send the receipt.');
        await expect(input).not.toHaveAttribute('aria-invalid');
    });

    test('an error marks the input invalid and is announced after the hint', async ({ page }) => {
        await openStory(page, 'components-apptextfield--invalid');
        const input = page.getByLabel('Email address');
        await expect(input).toHaveAttribute('aria-invalid', 'true');
        await expect(input).toHaveAccessibleDescription('We only use it to send the receipt. Enter an email address like name@example.com.');
        await page.keyboard.press('Tab');
        await expect(input).toBeFocused();
        await expect(input).toHaveCSS('outline-style', 'solid');
    });

    test('a required input is announced required; the asterisk is not part of its name', async ({ page }) => {
        await openStory(page, 'components-apptextfield--required');
        const input = page.getByRole('textbox', { name: 'Email address', exact: true });
        await expect(input).toHaveAttribute('required', '');
        await expect(page.locator('.app-text-field__required')).toHaveAttribute('aria-hidden', 'true');
    });

    test('a disabled input is skipped by Tab and takes no typing', async ({ page }) => {
        await openStory(page, 'components-apptextfield--disabled');
        const input = page.getByLabel('Email address');
        await expect(input).toBeDisabled();
        await page.keyboard.press('Tab');
        await expect(input).not.toBeFocused();
        await page.keyboard.type('ignored');
        await expect(input).toHaveValue('');
    });

    test('a password input masks its value and keeps its autocomplete token', async ({ page }) => {
        await openStory(page, 'components-apptextfield--password');
        const input = page.getByLabel('Password');
        await expect(input).toHaveAttribute('type', 'password');
        await expect(input).toHaveAttribute('autocomplete', 'current-password');
        await page.keyboard.press('Tab');
        await page.keyboard.type('secret');
        await expect(input).toHaveValue('secret');
    });
});
