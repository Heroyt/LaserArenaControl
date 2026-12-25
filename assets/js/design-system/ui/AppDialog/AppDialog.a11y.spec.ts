import { expect, test, type Page } from '@playwright/test';
import { expectNoAxeViolations, openStory } from '../a11y-harness';

// The APG dialog (modal) pattern: https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/

// The browsers of this suite know `closedby`: without the property the loader takes the polyfill, as an older browser does. The engine still
// light-dismisses by the attribute, so its own (trusted) `cancel` is refused: only the polyfill, whose `cancel` is synthetic, can close the dialog.
async function forceClosedbyPolyfill(page: Page) {
    await page.addInitScript(() => {
        delete (HTMLDialogElement.prototype as { closedBy?: string }).closedBy;
        document.addEventListener(
            'cancel',
            (event) => {
                if (event.isTrusted) event.preventDefault();
            },
            true,
        );
    });
}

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

    test('reopened in the same moment as it closes, it stays open', async ({ page }) => {
        await openStory(page, 'components-appdialog--closed');
        const opener = page.getByRole('button', { name: 'Delete the draft' });
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        await opener.click();
        await expect(dialog).toBeVisible();

        // Closed, and opened again before the browser delivers the `close` event (a task later); then the event and Vue's update after it.
        const openAfterLateClose = await page.evaluate(async () => {
            const element = document.querySelector('dialog');
            const late = new Promise((resolve) => element?.addEventListener('close', resolve, { once: true }));
            const buttons = [...document.querySelectorAll('button')];
            buttons.find((button) => button.getAttribute('aria-label') === 'Close')?.click();
            for (let i = 0; i < 3; i++) await Promise.resolve();
            buttons.find((button) => button.textContent?.trim() === 'Delete the draft')?.click();
            await late;
            await new Promise((resolve) => setTimeout(resolve));
            return element?.open;
        });
        expect(openAfterLateClose).toBe(true);
        await expect(dialog).toBeVisible();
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

    test('closedby="none" offers no close button: only the program and its own commands close it', async ({ page }) => {
        await openStory(page, 'components-appdialog--closed', { closedby: 'none' });
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Close' })).toHaveCount(0);
        await dialog.getByRole('button', { name: 'Keep it' }).click();
        await expect(dialog).toBeHidden();
    });

    test('a click outside asks first: a cancel listener can keep the dialog open', async ({ page }) => {
        await openStory(page, 'components-appdialog--cancel-keeps-open');
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(dialog).toBeVisible();
        await page.mouse.click(2, 2);
        await expect(dialog).toBeVisible();
    });

    test('a click outside asks first also where the polyfill provides closedby', async ({ page }) => {
        await forceClosedbyPolyfill(page);
        await openStory(page, 'components-appdialog--cancel-keeps-open');
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(dialog).toBeVisible();
        await page.mouse.click(2, 2);
        await expect(dialog).toBeVisible();
    });

    test('autofocus on a control of the dialog starts the focus there, each time it opens', async ({ page }) => {
        await openStory(page, 'components-appdialog--initial-focus');
        const opener = page.getByRole('button', { name: 'Delete the draft' });
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        for (let round = 0; round < 2; round++) {
            await opener.click();
            await expect(dialog.getByRole('button', { name: 'Keep it' })).toBeFocused();
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        }
    });

    test('the closedby polyfill closes on a press and a release outside, not on a text selection that ends there', async ({ page }) => {
        await forceClosedbyPolyfill(page);
        await openStory(page, 'components-appdialog--closed');
        const dialog = page.getByRole('dialog', { name: 'Delete the draft?' });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(dialog).toBeVisible();

        const text = await dialog.getByText('The draft and its attachments').boundingBox();
        expect(text).not.toBeNull();
        await page.mouse.move((text?.x ?? 0) + 4, (text?.y ?? 0) + 4);
        await page.mouse.down();
        await page.mouse.move(2, 2, { steps: 5 });
        await page.mouse.up();
        await expect(dialog).toBeVisible();

        await page.mouse.click(2, 2);
        await expect(dialog).toBeHidden();
    });
});
