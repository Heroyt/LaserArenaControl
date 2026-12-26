import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';
import { expectContained } from '../AppPopover/expectContained';

const STORY = 'lac-hra-appvestlist--vyplneny';
const item = (page: Page, vest: number) => page.locator(`.app-vest-list__item[data-vest="${vest}"]`);
const name = (page: Page, vest: number) => item(page, vest).getByRole('combobox');
const handle = (page: Page, vest: number) => item(page, vest).getByRole('button', { name: /^Přesunout hráče na jinou vestu/ });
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

for (const width of [320, 1280]) {
    test.describe(`at ${width} px`, () => {
        test.use({ viewport: { width, height: 800 } });

        for (const [language, story, dialog] of [
            ['Czech', 'panel-stavu', 'Stav vesty 3'],
            ['German', 'panel-stavu-nemecky', /3/],
        ] as const) {
            test(`AppVestList › the vest status holds its content, ${language}`, async ({ page }) => {
                await openStory(page, `lac-hra-appvestlist--${story}`);
                if (language === 'German') await item(page, 3).locator('.app-vest-number__button').click();
                await expectContained(page.getByRole('dialog', { name: dialog }), `vest status ${language} ${width}`);
            });
        }

        test('AppVestList › the pack reasons hold their content', async ({ page }) => {
            await openStory(page, 'lac-hra-appvestlist--panel-sady');
            await expectContained(page.getByRole('dialog', { name: 'Vesta 5' }), `pack reasons ${width}`);
        });
    });
}

test('AppVestList › the sign of merged results covers no vest number and is readable in both themes', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--propojeni');
    const faults = await page.evaluate(() => {
        const channel = (value: number) => (value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
        const context = document.createElement('canvas').getContext('2d')!;
        const luminance = (color: string) => {
            context.fillStyle = color;
            context.fillRect(0, 0, 1, 1);
            const [r, g, b] = context.getImageData(0, 0, 1, 1).data;
            return 0.2126 * channel(r! / 255) + 0.7152 * channel(g! / 255) + 0.0722 * channel(b! / 255);
        };
        const out: string[] = [];
        const badges = document.querySelectorAll('.app-player-row__link');
        for (const badge of badges) {
            const box = badge.getBoundingClientRect();
            const row = badge.closest('.app-player-row')!;
            const cell = row.querySelector('.app-vest-number')!.getBoundingClientRect();
            const handle = badge.closest('button')!.getBoundingClientRect();
            if (box.left < cell.right - 0.5) out.push('covers the vest cell');
            if (box.left < handle.left || box.right > handle.right || box.top < handle.top || box.bottom > handle.bottom) {
                out.push('sticks out of the handle');
            }
            const style = getComputedStyle(badge);
            const [light, dark] = [luminance(style.color), luminance(style.backgroundColor)].sort((a, b) => b - a);
            const ratio = (light! + 0.05) / (dark! + 0.05);
            if (ratio < 4.5) out.push(`contrast ${ratio.toFixed(2)}`);
        }
        if (badges.length !== 16) out.push(`${badges.length} badges`);
        return out;
    });
    expect(faults).toEqual([]);
});

test('AppVestList › warnings of rows one below another cover no row', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--bez-tymu');
    const list = page.locator('[data-theme="light"] .app-vest-list').first();
    const boxes = await list
        .locator('.app-player-row__line, .app-player-row__warning p')
        .evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect()).map((box) => [box.top, box.bottom]));
    expect(boxes).toHaveLength(10);
    for (let i = 1; i < boxes.length; i++) expect(boxes[i]![0]).toBeGreaterThanOrEqual(boxes[i - 1]![1]! - 0.5);
});

const said = (page: Page) => page.locator('p[role="status"]');
const note = (page: Page) => page.getByRole('textbox', { name: 'Poznámka' });
const openStatus = (page: Page, vest: number) => item(page, vest).locator('.app-vest-number__button').click();

for (const [how, leave] of [
    ['Esc', (page: Page) => page.keyboard.press('Escape')],
    ['a press beside it', (page: Page) => page.mouse.click(5, 5)],
    [
        // The dimmed popover takes the press: it closes, and the press does not reach vest 5.
        'a press on another vest',
        async (page: Page) => {
            const box = (await item(page, 5).locator('.app-vest-number__button').boundingBox())!;
            await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
        },
    ],
    ['leaving the page', (page: Page) => page.evaluate(() => window.dispatchEvent(new Event('pagehide')))],
] as const) {
    test(`AppVestList › a note typed just before ${how} is saved to its own vest`, async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await openStory(page, STORY);
        await openStatus(page, 3);
        await note(page).fill('Kabel');
        await leave(page);
        await expect(said(page)).toHaveText('stav vesty 3: playable Kabel');
        expect(errors).toEqual([]);
    });
}

test('AppVestList › a late answer with older text does not replace what was typed since', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--pomala');
    await openStatus(page, 3);
    await note(page).fill('ab');
    await expect(said(page)).toHaveText('stav vesty 3: playable ab');
    await note(page).press('End');
    await note(page).pressSequentially('c');
    await expect(said(page)).toHaveText('odpověď: ab', { timeout: 5000 });
    await expect(note(page)).toHaveValue('abc');
});

test('AppVestList › a keyboard move lets no Enter or Space through to the page shortcuts, held keys neither', async ({ page }) => {
    await openStory(page, STORY);
    await page.evaluate(() => {
        const seen: string[] = [];
        Object.assign(window, { seen });
        for (const type of ['keydown', 'keyup'] as const)
            document.addEventListener(type, (event) => {
                if (event.key === 'Enter' || event.key === ' ') seen.push(`${type} ${event.key}`);
            });
    });
    await handle(page, 1).focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(said(page)).toHaveText('prohozeno 1 a 2');
    // Held: the repeats neither put the player down nor reach the page.
    await page.keyboard.down('Space');
    await page.keyboard.down('Space');
    await page.keyboard.down('Space');
    await page.keyboard.up('Space');
    await expect(page.locator('.app-vest-list')).toHaveAttribute('data-dragging', 'key');
    await page.keyboard.press('Space');
    expect(await page.evaluate(() => (window as unknown as { seen: string[] }).seen)).toEqual([]);
});

test('AppVestList › a drag ends when its row is taken away', async ({ page }) => {
    await openStory(page, STORY);
    const from = await middle(page, 1);
    const to = await middle(page, 3);
    await page.mouse.move(from.x, from.y);
    await page.mouse.down();
    await page.mouse.move(to.x, to.y, { steps: 4 });
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('story:remove-vest', { detail: 1 })));
    await page.mouse.up();
    await expect(page.locator('.app-vest-list')).not.toHaveAttribute('data-dragging');
    await expect(said(page)).toHaveText('');
});

test('AppVestList › two merged groups of one colour are numbered apart', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestlist--stejna-barva');
    await expect(handle(page, 1)).toHaveAccessibleName(/ 1$/);
    await expect(handle(page, 2)).toHaveAccessibleName(/ 1$/);
    await expect(handle(page, 3)).toHaveAccessibleName(/ 2$/);
});
