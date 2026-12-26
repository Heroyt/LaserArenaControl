import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory, pressTab } from '../a11y-harness';
import { expectInWindow, expectInWindowAtAll, WIDTHS } from '../expectInWindow';

const STORY = 'lac-nová-hra-appgamedrawers--zalozky';
const tab = (page: Page, name: string) => page.locator('.app-game-drawers__dock').getByRole('button', { name });
const drawer = (page: Page, name: string) => page.getByRole('dialog', { name });

test('AppGameDrawers › the keyboard opens a panel, Esc and its tab close it, the focus returns', async ({ page }) => {
    await openStory(page, STORY);
    await pressTab(page);
    await expect(tab(page, 'Připravené')).toBeFocused();
    await page.keyboard.press('Enter');
    const prepared = drawer(page, 'Připravené hry');
    await expect(prepared).toBeVisible();
    await expect(prepared.locator(':focus')).toHaveCount(1);
    await expectNoAxeViolations(page, 'open drawer');
    await page.keyboard.press('Escape');
    await expect(prepared).toBeHidden();
    await expect(tab(page, 'Připravené')).toBeFocused();

    await page.keyboard.press('Space');
    await prepared.getByRole('button', { name: 'Připravené', exact: true }).press('Enter');
    await expect(prepared).toBeHidden();
    await expect(tab(page, 'Připravené')).toBeFocused();
});

test('AppGameDrawers › the open panel keeps its tab where it was, the others are behind it', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await openStory(page, STORY);
    for (const [name, title] of [
        ['Skupiny', 'Skupiny'],
        ['Stoly', 'Stoly'],
    ] as const) {
        const before = (await tab(page, name).boundingBox())!;
        await tab(page, name).click();
        const panel = drawer(page, title);
        await expect(panel).toBeVisible();
        const edge = panel.locator('.app-drawer__edge').getByRole('button', { name });
        // The panel slides in: its tab arrives with it.
        await expect.poll(async () => (await edge.boundingBox())!.y).toBeCloseTo(before.y, 0);
        await expect(panel.locator('.app-drawer__edge button:visible')).toHaveCount(1);
        const panelBox = (await panel.boundingBox())!;
        expect((await edge.boundingBox())!.x + before.width).toBeCloseTo(panelBox.x, 0);
        await edge.click();
        await expect(panel).toBeHidden();
    }
});

test('AppGameDrawers › a press beside the panel closes it', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await openStory(page, STORY);
    await tab(page, 'Skupiny').click();
    await expect(drawer(page, 'Skupiny')).toBeVisible();
    await page.mouse.click(40, 500);
    await expect(drawer(page, 'Skupiny')).toBeHidden();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppGameDrawers › the tabs take a finger and open and close', async ({ page }) => {
        await openStory(page, STORY);
        for (const name of ['Připravené', 'Skupiny', 'Stoly']) {
            const box = (await tab(page, name).boundingBox())!;
            expect(box.width).toBeGreaterThanOrEqual(44);
            expect(box.height).toBeGreaterThanOrEqual(44);
        }
        await tab(page, 'Stoly').tap();
        const panel = drawer(page, 'Stoly');
        await expect(panel).toBeVisible();
        await panel.locator('.app-drawer__edge').getByRole('button', { name: 'Stoly' }).tap();
        await expect(panel).toBeHidden();
        await tab(page, 'Připravené').tap();
        await expect(drawer(page, 'Připravené hry')).toBeVisible();
        await page.touchscreen.tap(20, 600);
        await expect(drawer(page, 'Připravené hry')).toBeHidden();
    });
});

for (const [story, title] of [
    ['dlouhe-pripravene', 'Připravené hry'],
    ['dlouhe-skupiny', 'Skupiny'],
    ['dlouhe-stoly', 'Stoly'],
    ['skupiny', 'Skupiny'],
    ['nemecke-skupiny', 'Gruppen'],
] as const) {
    test(`AppGameDrawers › ${story}: nothing sticks out from 320 px up`, async ({ page }) => {
        await openStory(page, `lac-nová-hra-appgamedrawers--${story}`);
        const panel = page.getByRole('dialog', { name: title });
        await expect(panel).toBeVisible();
        if (story.endsWith('skupiny')) {
            const card = panel.locator('.app-group-card').first();
            await card.locator('[data-action="players"]').click();
            await expectInWindowAtAll(page, 'dialog[open]', `${story}, players`);
            await card.locator('.app-group-card__switch').click();
        }
        await expectInWindowAtAll(page, 'dialog[open]', story);
    });
}

test.describe('on a narrow touch screen', () => {
    test.use({ viewport: { width: 320, height: 700 }, hasTouch: true });

    for (const [story, title] of [
        ['dlouhe-pripravene', 'Připravené hry'],
        ['dlouhe-skupiny', 'Skupiny'],
        ['dlouhe-stoly', 'Stoly'],
    ] as const) {
        test(`AppGameDrawers › ${story}: the finger's larger controls still fit at 320 px`, async ({ page }) => {
            await openStory(page, `lac-nová-hra-appgamedrawers--${story}`);
            await expect(page.getByRole('dialog', { name: title })).toBeVisible();
            if (story.endsWith('skupiny')) await page.locator('dialog[open] [data-action="players"]').first().tap();
            await expectInWindow(page, 'dialog[open]', story);
        });
    }
});

test('AppGameDrawers › the tabs stay in the window from 320 px up', async ({ page }) => {
    await openStory(page, STORY);
    for (const width of WIDTHS) {
        await page.setViewportSize({ width, height: 700 });
        await expectInWindow(page, '.app-game-drawers__dock', `tabs at ${width} px`);
    }
});

for (const name of ['Připravené', 'Skupiny'] as const) {
    test(`AppGameDrawers › Tab and Shift+Tab stay inside the ${name} drawer, past the tabs behind it`, async ({ page, browserName }) => {
        await openStory(page, STORY);
        await tab(page, name).click();
        const panel = drawer(page, name === 'Připravené' ? 'Připravené hry' : name);
        const close = panel.getByRole('button', { name: 'Zavřít' });
        await close.focus();
        // Backwards from the first control: the last one, which is in sight, then forwards again to the first.
        await page.keyboard.press(browserName === 'webkit' && process.platform === 'darwin' ? 'Alt+Shift+Tab' : 'Shift+Tab');
        await expect(close).not.toBeFocused();
        expect(
            await panel.evaluate(
                (dialog) => dialog.contains(document.activeElement) && document.activeElement!.checkVisibility({ visibilityProperty: true }),
            ),
        ).toBe(true);
        await pressTab(page);
        await expect(close).toBeFocused();
    });
}
