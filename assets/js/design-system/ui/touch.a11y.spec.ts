import { expect, test, type Locator } from '@playwright/test';
import { openStory } from './a11y-harness';

// A phone or a tablet: no hover, a coarse pointer. Firefox has no mobile emulation, which these media features need.
test.describe('On a touch screen', () => {
    test.skip(({ browserName }) => browserName === 'firefox', 'Firefox has no mobile emulation');
    test.use({ hasTouch: true, isMobile: true });

    const style = (locator: Locator, property: string) =>
        locator.evaluate((element, name) => getComputedStyle(element).getPropertyValue(name), property);

    for (const [id, selector, property] of [
        ['components-appbutton--secondary', '.app-button', 'background-color'],
        ['components-applink--plain', '.app-link', 'text-decoration-thickness'],
        ['components-apptextfield--default', '.app-text-field__control', 'border-color'],
    ] as const) {
        test(`a tap leaves no hover style on ${selector}`, async ({ page }) => {
            await openStory(page, id);
            const control = page.locator(selector).first();
            const before = await style(control, property);
            await control.tap();
            // :active passes with the tap; a hover style would stay until the next tap elsewhere.
            await expect.poll(() => style(control, property)).toBe(before);
        });
    }

    test('a checkbox offers a 44 px target, and its box stays on the first line of the label', async ({ page }) => {
        await openStory(page, 'components-appcheckbox--default');
        const checkbox = page.getByRole('checkbox');
        const label = await page.locator('.app-checkbox__label').boundingBox();
        const box = await checkbox.boundingBox();
        expect(label?.height).toBeGreaterThanOrEqual(44);
        // The box is centred on the label's first line, as with a mouse.
        expect(Math.abs((box?.y ?? 0) + (box?.height ?? 0) / 2 - ((label?.y ?? 0) + (label?.height ?? 0) / 2))).toBeLessThanOrEqual(1);
        // A tap near the top edge of the target, above the text, toggles it.
        await page.touchscreen.tap((label?.x ?? 0) + 8, (label?.y ?? 0) + 3);
        await expect(checkbox).toBeChecked();
    });
});
