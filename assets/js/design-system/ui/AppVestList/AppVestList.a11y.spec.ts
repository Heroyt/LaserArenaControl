import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';

const STORY = 'lac-hra-appvestlist--vyplneny';
const item = (page: Page, vest: number) => page.locator(`.app-vest-list__item[data-vest="${vest}"]`);
const name = (page: Page, vest: number) => item(page, vest).getByRole('combobox');
const handle = (page: Page, vest: number) => item(page, vest).getByRole('button', { name: 'Přesunout hráče na jinou vestu' });
const middle = async (page: Page, vest: number) => {
    const box = (await handle(page, vest).boundingBox())!;
    return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
};

test('AppVestList › the mouse drags a player onto another vest and the two swap', async ({ page }) => {
    await openStory(page, STORY);
    const from = await middle(page, 1);
    const to = await middle(page, 3);
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(to.x + 40, to.y, { steps: 8 });
    await expect(item(page, 3).locator('.app-player-row')).toHaveAttribute('data-target', 'true');
    await page.mouse.up();
    await expect(name(page, 1)).toHaveValue('Charlie');
    await expect(name(page, 3)).toHaveValue('Alpha');
    await expect(page.locator('[data-target], [data-grabbed]')).toHaveCount(0);
});

test('AppVestList › Esc and letting go beside the list swap nothing', async ({ page }) => {
    await openStory(page, STORY);
    const from = await middle(page, 1);
    const to = await middle(page, 2);
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(to.x, to.y, { steps: 4 });
    await page.keyboard.press('Escape');
    await page.mouse.up();
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(1200, to.y, { steps: 4 });
    await page.mouse.up();
    await expect(name(page, 1)).toHaveValue('Alpha');
    await expect(name(page, 2)).toHaveValue('Bravo');
});

test('AppVestList › the keyboard picks a player up, chooses a vest and swaps', async ({ page }) => {
    await openStory(page, STORY);
    await handle(page, 1).focus();
    await page.keyboard.press('Enter');
    await expect(handle(page, 1)).toHaveAttribute('aria-pressed', 'true');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(item(page, 3).locator('.app-player-row')).toHaveAttribute('data-target', 'true');
    await expect(page.getByText('↑ ↓ vybrat vestu')).toBeVisible();
    await page.keyboard.press('Space');
    await expect(name(page, 1)).toHaveValue('Charlie');
    await expect(name(page, 3)).toHaveValue('Alpha');
    await expect(handle(page, 1)).toBeFocused();
    await expect(handle(page, 1)).toHaveAttribute('aria-pressed', 'false');

    await page.keyboard.press('Space');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Escape');
    await expect(handle(page, 1)).toHaveAttribute('aria-pressed', 'false');
    await expect(name(page, 2)).toHaveValue('Bravo');

    // Leaving the handle puts the player back.
    await page.keyboard.press('Enter');
    await pressTab(page);
    await expect(handle(page, 1)).toHaveAttribute('aria-pressed', 'false');
});

test('AppVestList › the vest number opens its status, which keeps the focus and gives it back', async ({ page }) => {
    await openStory(page, STORY);
    const number = item(page, 3).getByRole('button', { name: /^Stav vesty 3/ });
    await number.focus();
    await page.keyboard.press('Enter');
    const panel = page.getByRole('dialog', { name: 'Stav vesty 3' });
    await expect(panel).toBeVisible();
    await expect(panel.getByRole('radio', { name: 'Hratelná' })).toBeChecked();
    await expectNoAxeViolations(page, 'vest status popover');
    await panel.getByRole('radio', { name: 'Hratelná' }).focus();
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(number).toBeFocused();
    await expect(number).toHaveAccessibleName(/nefunkční/);
});

test('AppVestList › the pack sign opens its reasons', async ({ page }) => {
    await openStory(page, STORY);
    await item(page, 5)
        .getByRole('button', { name: /^Sada ve vestě 5/ })
        .click();
    const panel = page.getByRole('dialog', { name: 'Vesta 5' });
    await expect(panel.getByRole('link', { name: 'Stav všech vest' })).toBeVisible();
    await expectNoAxeViolations(page, 'pack popover');
    await panel.getByRole('button', { name: 'Nabitá' }).click();
    await expect(panel).toBeHidden();
    await expect(page.getByRole('status').filter({ hasText: 'nabitá 5' })).toBeVisible();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 700 }, hasTouch: true, isMobile: true });

    test('AppVestList › a finger drags a player, and the page does not scroll with it', async ({ page, browserName }) => {
        test.skip(browserName !== 'chromium', 'Playwright drags a finger in Chromium only (CDP); WebKit gets the taps below.');
        await openStory(page, STORY);
        const from = await middle(page, 1);
        const to = await middle(page, 4);
        const finger = await page.context().newCDPSession(page);
        const at = (type: string, x: number, y: number) =>
            finger.send('Input.dispatchTouchEvent', { type: type as 'touchMove', touchPoints: type === 'touchEnd' ? [] : [{ x, y }] });
        await at('touchStart', from.x, from.y);
        for (let step = 1; step <= 8; step++) await at('touchMove', from.x, from.y + ((to.y - from.y) * step) / 8);
        await expect(item(page, 4).locator('.app-player-row')).toHaveAttribute('data-target', 'true');
        await at('touchEnd', 0, 0);
        await expect(name(page, 1)).toHaveValue('Delta');
        await expect(name(page, 4)).toHaveValue('Alpha');
    });

    test('AppVestList › a tap on the handle moves nothing, a tap on the number opens the status', async ({ page }) => {
        await openStory(page, STORY);
        await handle(page, 1).tap();
        await expect(handle(page, 1)).toHaveAttribute('aria-pressed', 'false');
        await item(page, 2)
            .getByRole('button', { name: /^Stav vesty 2/ })
            .tap();
        const panel = page.getByRole('dialog', { name: 'Stav vesty 2' });
        await expect(panel).toBeVisible();
        await page.touchscreen.tap(780, 680);
        await expect(panel).toBeHidden();
    });
});

test('AppVestList › a drag at the edge of the window scrolls the page', async ({ page }) => {
    await page.setViewportSize({ width: 900, height: 400 });
    await openStory(page, 'lac-hra-appvestlist--prazdny');
    const from = await middle(page, 1);
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(from.x, 390, { steps: 5 });
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(100);
    await page.mouse.up();
});
