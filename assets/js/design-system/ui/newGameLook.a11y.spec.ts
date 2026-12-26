import { expect, test, type Locator, type Page } from '@playwright/test';

import { openStory } from './a11y-harness';

/** The centre of a dark or coloured mark in a screenshot of an element, away from its background (decoded in the page). */
async function ink(page: Page, element: Locator, area: (width: number, height: number) => [number, number, number, number]) {
    const png = (await element.screenshot({ animations: 'disabled' })).toString('base64');
    const box = (await element.boundingBox())!;
    const [x, y, w, h] = area(box.width, box.height);
    return page.evaluate(
        async ({ png, x, y, w, h, width }) => {
            const image = new Image();
            image.src = `data:image/png;base64,${png}`;
            await image.decode();
            const scale = image.width / width;
            const canvas = new OffscreenCanvas(image.width, image.height);
            const context = canvas.getContext('2d')!;
            context.drawImage(image, 0, 0);
            const data = context.getImageData(Math.round(x * scale), Math.round(y * scale), Math.round(w * scale), Math.round(h * scale));
            const background = data.data.slice(0, 3);
            let top = Infinity;
            let bottom = -1;
            let right = -1;
            for (let row = 0; row < data.height; row++)
                for (let column = 0; column < data.width; column++) {
                    const at = (row * data.width + column) * 4;
                    if ([0, 1, 2].some((c) => Math.abs(data.data[at + c]! - background[c]!) > 90)) {
                        top = Math.min(top, row);
                        bottom = Math.max(bottom, row);
                        right = Math.max(right, column);
                    }
                }
            return { centre: y + (top + bottom) / 2 / scale, right: x + right / scale };
        },
        { png, x, y, w, h, width: box.width },
    );
}

test('1 › a drawer tab holds its icon and word in the middle of what is seen', async ({ page }) => {
    await page.setViewportSize({ width: 1366, height: 900 });
    await openStory(page, 'lac-nová-hra-appgamedrawers--zalozky');
    const tabs = await page.locator('.app-game-drawers__dock .app-drawer-tab').evaluateAll((all) =>
        all.map((tab, index) => {
            const box = tab.getBoundingClientRect();
            const next = all[index + 1]?.getBoundingClientRect();
            const inner = [...tab.children].map((child) => child.getBoundingClientRect());
            const content = (Math.min(...inner.map((r) => r.top)) + Math.max(...inner.map((r) => r.bottom))) / 2;
            return content - (box.top + (next?.top ?? box.bottom)) / 2;
        }),
    );
    for (const off of tabs) expect(Math.abs(off)).toBeLessThanOrEqual(2);
});

test('3 › the corner mark is a ring: its middle is the page', async ({ page }) => {
    for (const scheme of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme: scheme });
        await openStory(page, 'lac-základ-appbusy--nahravani-v-rohu');
        const ring = page.locator('.app-busy[data-variant="corner"] .app-busy__ring');
        const png = (await ring.screenshot({ animations: 'disabled' })).toString('base64');
        const middle = await page.evaluate(async (png) => {
            const image = new Image();
            image.src = `data:image/png;base64,${png}`;
            await image.decode();
            const canvas = new OffscreenCanvas(image.width, image.height);
            const context = canvas.getContext('2d')!;
            context.drawImage(image, 0, 0);
            return [...context.getImageData(image.width / 2, image.height / 2, 1, 1).data];
        }, png);
        const [r, , b] = middle;
        expect(Math.abs(b! - r!), `${scheme}: ${middle}`).toBeLessThan(25);
    }
});

test('4 › a press beside a dialog closes it, one that began inside does not', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appusersearch--stavy');
    await page.getByRole('button').first().click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    const field = (await dialog.getByRole('searchbox').boundingBox())!;
    await page.mouse.move(field.x + 10, field.y + field.height / 2);
    await page.mouse.down();
    await page.mouse.move(5, 5, { steps: 3 });
    await page.mouse.up();
    await expect(dialog).toBeVisible();
    await page.mouse.click(5, 5);
    await expect(dialog).toBeHidden();
});

test('4 › a press between the cards let go over one closes nothing', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appmusicmodes--karty');
    await page.getByRole('button', { name: 'Přehled hudby' }).click();
    const dialog = page.getByRole('dialog');
    const cards = dialog.locator('.app-music-modes__card');
    await expect(cards.first()).toBeVisible();
    const first = (await cards.first().boundingBox())!;
    const second = (await cards.nth(1).boundingBox())!;
    await page.mouse.move((first.x + first.width + second.x) / 2, first.y + first.height / 2);
    await page.mouse.down();
    await page.mouse.move(second.x + second.width / 2, second.y + second.height - 4, { steps: 3 });
    await page.mouse.up();
    await page.waitForTimeout(200);
    await expect(dialog).toBeVisible();
});

test('5 › a drawer slides out as it slid in, and the focus is back at once', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await openStory(page, 'lac-nová-hra-appgamedrawers--zalozky');
    const tab = page.locator('.app-game-drawers__dock .app-drawer-tab').first();
    // By the keyboard: Safari gives a clicked button no focus to return to.
    await tab.press('Enter');
    const dialog = page.locator('dialog.app-drawer').first();
    await page.waitForTimeout(400);
    const layout = () => dialog.locator('.app-dialog__header').evaluate((header) => header.getBoundingClientRect().top);
    const opened = await layout();
    await page.keyboard.press('Escape');
    await page.waitForTimeout(60);
    // It leaves as it was: nothing in it moves but the whole panel.
    expect(await layout()).toBeCloseTo(opened, 0);
    const leaving = await dialog.evaluate((element) => ({ display: getComputedStyle(element).display, left: element.getBoundingClientRect().left }));
    expect(leaving.display).not.toBe('none');
    // The dimming goes with it, not at once.
    expect(await dialog.evaluate((element) => getComputedStyle(element).boxShadow)).toMatch(/0px 0px 0px \d{3,}px/);
    await expect(tab).toBeFocused();
    await expect(dialog).toBeHidden();
    // Reopened while it was still leaving, it stays open.
    await tab.press('Enter');
    await page.waitForTimeout(400);
    await page.keyboard.press('Escape');
    await tab.press('Enter');
    await page.waitForTimeout(400);
    await expect(dialog).toBeVisible();
});

test('7 › controls say what they do in one dark bubble, by hover and keyboard, not by touch', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--vyplneny');
    const row = page.locator('.app-vest-list__item').first();
    const bubble = page.locator('[data-bubble]:visible');
    for (const control of [row.locator('.app-player-row__skill'), row.locator('.app-player-row__clear')]) {
        await expect(control).not.toHaveAttribute('title');
        await control.hover();
        await expect(bubble).toHaveText(/.+/);
    }
    await page.keyboard.press('Escape');
    await expect(bubble).toHaveCount(0);
    await row.locator('.app-player-row__clear').focus();
    await page.keyboard.press(
        (await page.evaluate(() => navigator.vendor.includes('Apple'))) && process.platform === 'darwin' ? 'Alt+Shift+Tab' : 'Shift+Tab',
    );
    await expect(bubble).toHaveCount(1);
    expect(await page.locator('[data-bubble]').count()).toBe(1);
    expect(await page.locator('#storybook-root [title]').evaluateAll((all) => all.map((e) => e.outerHTML.slice(0, 160)))).toEqual([]);
});

test('7 › the menu buttons of the print row have the same bubble', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appprintcontrols--stavy');
    const trigger = page.locator('.app-action-menu__trigger').first();
    await expect(trigger).not.toHaveAttribute('title');
    await trigger.hover();
    await expect(page.locator('[data-bubble]:visible')).toHaveText((await trigger.getAttribute('aria-label')) as string);
});

test('7 › a vest that does not play normally says so in its bubble, with and without a note', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--vyplneny');
    const marked = page.locator('.app-vest-number__button:has(.app-vest-number__marker)');
    for (const button of await marked.all()) {
        await button.hover();
        await expect(page.locator('[data-bubble]:visible')).toHaveText((await button.getAttribute('aria-label'))!);
    }
    expect(await marked.count()).toBeGreaterThan(0);
});

test('7 › a bubble is as wide as its words wherever the one before it stood', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--vyplneny');
    const control = page.locator('.app-player-row__skill').first();
    const bubble = page.locator('[data-bubble]:visible');
    await control.hover();
    const width = (await bubble.boundingBox())!.width;
    await page.mouse.move(0, 0);
    await page.keyboard.press('Escape');
    await page.locator('[data-bubble]').evaluate((element) => (element.style.left = `${innerWidth - 40}px`));
    await control.hover();
    await expect(bubble).toBeVisible();
    expect((await bubble.boundingBox())!.width).toBeCloseTo(width, 0);
});

test.describe('7 by touch', () => {
    test.use({ hasTouch: true });
    test('7 › a tap shows no bubble', async ({ page }) => {
        await openStory(page, 'lac-hra-appvestlist--vyplneny');
        await page.locator('.app-player-row__skill').first().tap();
        await page.waitForTimeout(500);
        await expect(page.locator('[data-bubble]:visible')).toHaveCount(0);
    });
});

test('8 › the music overview is its cards on the dimmed page', async ({ page }) => {
    await page.setViewportSize({ width: 1366, height: 900 });
    await openStory(page, 'lac-nová-hra-appmusicmodes--karty');
    await page.getByRole('button', { name: 'Přehled hudby' }).click();
    const dialog = page.getByRole('dialog', { name: 'Hudební módy' });
    await expect(dialog.getByRole('heading')).toHaveCSS('position', 'absolute');
    await expect(dialog).toHaveCSS('background-color', 'rgba(0, 0, 0, 0)');
    const icon = dialog.locator('.app-music-modes__image-icon').first();
    await expect(icon).toBeVisible();
    expect((await icon.boundingBox())!.width).toBeGreaterThan(20);
    // Every name starts at the same height in its card, with a picture that failed too.
    const names = await dialog
        .locator('.app-music-modes__card')
        .evaluateAll((cards) =>
            cards.map((card) =>
                Math.round(card.querySelector('.app-music-modes__name')!.getBoundingClientRect().top - card.getBoundingClientRect().top),
            ),
        );
    expect(new Set(names.slice(0, 4)).size).toBe(1);
    await expect(dialog.getByRole('button', { name: 'Zavřít' })).toBeInViewport();
    const cards = dialog.locator('.app-music-modes__card');
    const first = (await cards.first().boundingBox())!;
    const second = (await cards.nth(1).boundingBox())!;
    await page.mouse.click((first.x + first.width + second.x) / 2, first.y + first.height / 2);
    await expect(dialog).toBeHidden();
});

test('9 › the arrow of a select is in the middle of the field and off its edge', async ({ page }) => {
    await openStory(page, 'lac-základ-appselect--stavy');
    for (const select of [
        page.locator('.app-select[data-floating] select').first(),
        page.locator('.app-select:not([data-floating]) select').first(),
    ]) {
        const box = (await select.boundingBox())!;
        const arrow = await ink(page, select, (width, height) => [width - 40, 2, 37, height - 4]);
        expect(Math.abs(arrow.centre - box.height / 2), 'centred').toBeLessThanOrEqual(2.5);
        expect(box.width - arrow.right, 'gap to the edge').toBeGreaterThanOrEqual(10);
    }
});

test('9 › the small label of a floating select is seen over the field', async ({ page }) => {
    await openStory(page, 'lac-základ-appselect--stavy');
    const label = page.locator('.app-select[data-floating] .app-select__label').first();
    // Painted, not only in the document: something in the label's box differs from the field behind it.
    const arrow = await ink(page, label, (width, height) => [0, 0, width, height]);
    expect(arrow.right).toBeGreaterThan(20);
});
