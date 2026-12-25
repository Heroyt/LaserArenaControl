import { expect, test } from '@playwright/test';
import { openStory, pressTab } from '../a11y-harness';

test.describe('AppButton', () => {
    test('a link that turns loading keeps the focus and its place in the tab order, and ignores activation', async ({ page }) => {
        await openStory(page, 'components-appbutton--link-starts-loading');
        const link = page.getByRole('link', { name: 'Export the report' });
        await link.focus();
        const activations = page.getByTestId('activations');
        await page.keyboard.press('Enter');
        await expect(activations).toHaveText('1');
        await expect(link).toHaveAttribute('aria-busy', 'true');
        await expect(link).toHaveAttribute('aria-disabled', 'true');
        await expect(link).toBeFocused();

        // Still in the tab order: away and back with the keyboard.
        await page.keyboard.press('Shift+Tab');
        await pressTab(page);
        await expect(link).toBeFocused();

        const before = page.url();
        await page.keyboard.press('Enter');
        // `aria-disabled` makes Playwright wait for an enabled element: the click is forced, as a user's would land anyway.
        await link.click({ force: true });
        expect(page.url()).toBe(before);
        // The parent's listener ran for the first activation only: the guard stops it, not the listener itself.
        await expect(activations).toHaveText('1');

        // A middle click would open the link in a new tab: the event is cancelled while it loads.
        const cancelled = await link.evaluate(
            (element) => !element.dispatchEvent(new MouseEvent('auxclick', { button: 1, bubbles: true, cancelable: true })),
        );
        expect(cancelled).toBe(true);
    });
});
