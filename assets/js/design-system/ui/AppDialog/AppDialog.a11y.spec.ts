import { expect, test } from '@playwright/test';
import { expectNoAxeViolations, openStory } from '../a11y-harness';

// The APG dialog (modal) pattern: https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/

test.describe('AppDialog', () => {
    test('has no axe violations: closed and open, in light and dark', async ({ page }) => {
        for (const scheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme: scheme });
            for (const id of ['components-appdialog--closed', 'components-appdialog--open', 'components-appdialog--without-footer']) {
                await openStory(page, id);
                await expectNoAxeViolations(page, `${id} (${scheme})`);
            }
        }
    });

    test('opens from a native invoker command with the keyboard, keeps the focus inside, closes on Esc and returns the focus', async ({
        page,
        browserName,
    }) => {
        await openStory(page, 'components-appdialog--closed');
        const opener = page.getByRole('button', { name: 'Delete the draft' });
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });

        await expect(dialog).toBeHidden();
        // WebKit on macOS does not Tab to buttons unless the system asks it to; reaching a control by Tab is the browser's, not the component's.
        await opener.focus();
        await expect(opener).toBeFocused();
        await page.keyboard.press('Enter');

        // It is modal and named; the focus moved into it.
        await expect(dialog).toBeVisible();
        await expect(dialog).toHaveAttribute('aria-labelledby', /.+/);
        // The page behind it does not scroll: the attribute that base.css keys the lock on.
        await expect(page.locator('html')).toHaveAttribute('data-scroll-lock', '');
        await expect.poll(() => dialog.evaluate((element) => element.contains(document.activeElement))).toBe(true);

        // Tab and Shift+Tab never leave the dialog: the last control wraps to the first and the first to the last.
        const tabsToButtons = !(browserName === 'webkit' && process.platform === 'darwin');
        for (const key of ['Tab', 'Tab', 'Tab', 'Tab', 'Shift+Tab', 'Shift+Tab', 'Shift+Tab', 'Shift+Tab']) {
            await page.keyboard.press(key);
            expect((await dialog.evaluate((element) => element.contains(document.activeElement))) || !tabsToButtons).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(page.locator('html')).not.toHaveAttribute('data-scroll-lock');
        await expect(opener).toBeFocused();
    });

    test('closes with its buttons: the close button and a footer command', async ({ page }) => {
        await openStory(page, 'components-appdialog--closed');
        const opener = page.getByRole('button', { name: 'Delete the draft' });
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });

        await opener.focus();
        await page.keyboard.press('Space');
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: 'Close' }).press('Enter');
        await expect(dialog).toBeHidden();
        await expect(opener).toBeFocused();

        await page.keyboard.press('Enter');
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: 'Keep it' }).press('Space');
        await expect(dialog).toBeHidden();
        await expect(opener).toBeFocused();
    });

    test('closedby: a click outside closes it, and "none" refuses Esc and a click', async ({ page }) => {
        await openStory(page, 'components-appdialog--closed');
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(dialog).toBeVisible();
        await page.mouse.click(2, 2);
        await expect(dialog).toBeHidden();

        await openStory(page, 'components-appdialog--closed', { closedby: 'none' });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await page.mouse.click(2, 2);
        await expect(dialog).toBeVisible();
    });
});
