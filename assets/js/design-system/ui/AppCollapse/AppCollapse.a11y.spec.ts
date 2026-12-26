import { expect, test } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';

const STORY = 'lac-základ-appcollapse--jeden';

test('AppCollapse › the header opens and closes; closed content is out of the tab order and the tree', async ({ page }) => {
    await openStory(page, STORY);
    const header = page.getByRole('button', { name: 'Variace' });
    await expect(header).toHaveAttribute('aria-expanded', 'false');
    // Lazy: nothing inside before the first opening.
    await expect(page.getByText('Uvnitř')).toHaveCount(0);
    await header.press('Enter');
    await expect(header).toHaveAttribute('aria-expanded', 'true');
    await expect(header).toBeFocused();
    await expect(page.getByRole('button', { name: 'Uvnitř' })).toBeVisible();
    await expect(header).toHaveCSS('border-bottom-left-radius', '0px');
    await expectNoAxeViolations(page, 'open collapse');
    await header.press('Space');
    await expect(page.getByRole('button', { name: 'Uvnitř' })).toHaveCount(0);
    await pressTab(page);
    await expect(page.locator('.app-collapse__body button')).not.toBeFocused();
});

test('AppCollapse › the panel grows and shrinks; with reduced motion it is there at once', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await openStory(page, STORY);
    const header = page.getByRole('button', { name: 'Variace' });
    const panel = page.locator('.app-collapse__panel');
    // The height in every frame for 400 ms after a click: steps between nothing and all mean it moves.
    const frames = () =>
        panel.evaluate(async (element) => {
            (element.previousElementSibling as HTMLElement).click();
            const heights: number[] = [];
            const start = performance.now();
            while (performance.now() - start < 400) {
                await new Promise(requestAnimationFrame);
                heights.push(element.getBoundingClientRect().height);
            }
            return heights;
        });
    const opening = await frames();
    const open = opening.at(-1)!;
    expect(opening.some((height) => height > 1 && height < open - 2)).toBe(true);
    const closing = await frames();
    expect(closing.some((height) => height > 1 && height < open - 2)).toBe(true);
    await expect.poll(async () => (await panel.boundingBox())!.height).toBeLessThan(1);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const still = await frames();
    expect(still.every((height) => height < 1 || height > open - 2)).toBe(true);
    expect(still.at(-1)).toBeCloseTo(open, 0);
});
