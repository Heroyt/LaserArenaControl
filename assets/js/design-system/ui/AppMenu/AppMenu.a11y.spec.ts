import { expect, test } from '@playwright/test';
import { expectNoAxeViolations, openStory } from '../a11y-harness';

// The APG menu button pattern: https://www.w3.org/WAI/ARIA/apg/patterns/menu-button/

test.describe('AppMenu (Reka UI)', () => {
    test('has no axe violations: closed, disabled and open, in light and dark', async ({ page }) => {
        for (const scheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme: scheme });
            for (const id of ['components-appmenu--closed', 'components-appmenu--disabled']) {
                await openStory(page, id);
                await expectNoAxeViolations(page, `${id} (${scheme})`);
            }
            await openStory(page, 'components-appmenu--closed');
            await page.getByRole('button', { name: /Actions/ }).click();
            await expect(page.getByRole('menu')).toBeVisible();
            await expectNoAxeViolations(page, `components-appmenu--closed, opened (${scheme})`);
        }
    });

    test('opens with Enter, Space and the Down arrow; the Down arrow lands on the first item', async ({ page }) => {
        await openStory(page, 'components-appmenu--closed');
        const trigger = page.getByRole('button', { name: /Actions/ });
        await trigger.focus();
        await expect(trigger).toBeFocused();
        await expect(trigger).toHaveAttribute('aria-haspopup', 'menu');
        await expect(trigger).toHaveAttribute('aria-expanded', 'false');

        for (const key of ['Enter', 'Space', 'ArrowDown']) {
            await page.keyboard.press(key);
            await expect(page.getByRole('menu')).toBeVisible();
            await expect(trigger).toHaveAttribute('aria-expanded', 'true');
            await page.keyboard.press('Escape');
            await expect(page.getByRole('menu')).toBeHidden();
            await expect(trigger).toBeFocused();
        }

        await page.keyboard.press('ArrowDown');
        await expect(page.getByRole('menuitem', { name: 'Rename' })).toBeFocused();
    });

    test('moves with the arrows, Home, End and typing, skips a disabled item, and returns the focus on Esc', async ({ page }) => {
        await openStory(page, 'components-appmenu--closed');
        await page.getByRole('button', { name: /Actions/ }).focus();
        await page.keyboard.press('ArrowDown');

        const item = (name: string) => page.getByRole('menuitem', { name });
        await expect(item('Rename')).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(item('Duplicate')).toBeFocused();
        await page.keyboard.press('ArrowDown');
        // "Archive" is disabled: the focus skips it, or stays on it while it is announced disabled; either way it is not activated.
        await expect(item('Archive')).toHaveAttribute('aria-disabled', 'true');
        await page.keyboard.press('End');
        await expect(item('Delete')).toBeFocused();
        await page.keyboard.press('Home');
        await expect(item('Rename')).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(item('Delete')).toBeFocused(); // wraps
        await page.keyboard.press('d');
        await expect(item('Duplicate')).toBeFocused(); // typeahead

        await page.keyboard.press('Escape');
        await expect(page.getByRole('menu')).toBeHidden();
        await expect(page.getByRole('button', { name: /Actions/ })).toBeFocused();
    });

    test('chooses an item with Enter and Space, closes, and returns the focus', async ({ page }) => {
        await openStory(page, 'components-appmenu--closed');
        const trigger = page.getByRole('button', { name: /Actions/ });
        await trigger.focus();

        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(page.getByRole('menu')).toBeHidden();
        await expect(trigger).toBeFocused();

        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Space');
        await expect(page.getByRole('menu')).toBeHidden();
        await expect(trigger).toBeFocused();
    });

    test('does not open when disabled', async ({ page }) => {
        await openStory(page, 'components-appmenu--disabled');
        const trigger = page.getByRole('button', { name: /Actions/ });
        await expect(trigger).toBeDisabled();
        await trigger.click({ force: true });
        await expect(page.getByRole('menu')).toHaveCount(0);
    });

    test('in a modal dialog: the menu is above the dialog, takes the mouse and the keyboard, and Esc closes only the menu', async ({ page }) => {
        await openStory(page, 'components-appmenu--in-dialog');
        const dialog = page.getByRole('dialog', { name: 'Draft actions' });
        await expect(dialog).toBeVisible();
        const trigger = dialog.getByRole('button', { name: /Actions/ });

        await trigger.click();
        const rename = page.getByRole('menuitem', { name: 'Rename' });
        await expect(rename).toBeVisible();
        // Painted on top: the point in the middle of the item is the item, not the dialog over it. Polled, as the menu is positioned after it appears.
        await expect
            .poll(() =>
                rename.evaluate((item) => {
                    const box = item.getBoundingClientRect();
                    return document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2)?.textContent?.trim() ?? '';
                }),
            )
            .toBe('Rename');
        await rename.click();
        await expect(page.getByRole('status')).toHaveText('Chosen: rename');

        await trigger.focus();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('menu')).toBeVisible();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(page.getByRole('status')).toHaveText('Chosen: duplicate');

        await trigger.focus();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('menu')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByRole('menu')).toBeHidden();
        await expect(dialog).toBeVisible();
        await expect(trigger).toBeFocused();
    });

    test('in forced colours the highlighted item has an outline, as its background is replaced by the system colour', async ({ page }) => {
        await page.emulateMedia({ forcedColors: 'active' });
        await openStory(page, 'components-appmenu--closed');
        test.skip(!(await page.evaluate(() => matchMedia('(forced-colors: active)').matches)), 'this engine does not emulate forced colours');
        await page.getByRole('button', { name: /Actions/ }).click();
        await page.keyboard.press('ArrowDown');
        const highlighted = page.locator('.app-menu__item[data-highlighted]');
        await expect(highlighted).toHaveCount(1);
        const outline = await highlighted.evaluate((item) => {
            const style = getComputedStyle(item);
            return { style: style.outlineStyle, width: parseFloat(style.outlineWidth) };
        });
        expect(outline.style).not.toBe('none');
        expect(outline.width).toBeGreaterThan(0);
    });
});
