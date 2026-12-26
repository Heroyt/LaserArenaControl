import { expect, test, type Page } from '@playwright/test';

import { openStory } from '../a11y-harness';

const area = (page: Page, name: string) => page.locator(`.app-new-game-layout__area[data-area="${name}"]`).boundingBox();
/** The whole page in a window of a screen's width. */
async function openPage(page: Page, width: number) {
    await page.setViewportSize({ width, height: 900 });
    await openStory(page, 'lac-nová-hra-rozvržení--stranka');
    await expect(page.locator('.app-new-game-layout')).toBeVisible();
}

for (const [width, content] of [
    [834, 696],
    [1180, 936],
    [1366, 1116],
    [1600, 1296],
    [320, 296],
] as const) {
    test(`AppNewGameLayout › ${width} px window: nothing sticks out and the name is never shorter than today`, async ({ page }) => {
        await openPage(page, width);
        const faults = await page.locator('.app-new-game-layout').evaluate((layout) => {
            const box = layout.getBoundingClientRect();
            return [...layout.querySelectorAll<HTMLElement>('.app-new-game-layout__area')].flatMap((part) => {
                const right = Math.max(
                    ...[part, ...part.querySelectorAll('button, input, select, label')].map((n) => n.getBoundingClientRect().right),
                );
                // A 320 px window is narrower than a vest row, which is not the layout's concern.
                if (part.dataset['area'] === 'vests' && box.width < 400) return [];
                return right > box.right + 0.5 ? [`${part.dataset['area']} reaches ${Math.round(right - box.right)} px past`] : [];
            });
        });
        expect(faults).toEqual([]);
        expect((await page.locator('.app-new-game-layout').boundingBox())!.width).toBeCloseTo(content, -1);
        if (content >= 696) {
            const name = await page.locator('.app-player-row__name').first().boundingBox();
            // A grid of fractions: the column is 619 px, the name 139 px rounded.
            expect(Math.round(name!.width)).toBeGreaterThanOrEqual(139);
        }
    });
}

test('AppNewGameLayout › the vest column: the whole width upright, half on a wide screen', async ({ page }) => {
    await openPage(page, 834);
    expect((await area(page, 'vests'))!.width).toBeCloseTo(696, -1);
    await openPage(page, 1600);
    expect((await area(page, 'vests'))!.width).toBeCloseTo(640, -1);
    await openPage(page, 1366);
    expect((await area(page, 'vests'))!.width).toBeCloseTo(550, -1);
    await openPage(page, 1180);
    expect((await area(page, 'vests'))!.width).toBeCloseTo(619, -1);
});

test('AppNewGameLayout › slots that are left out take no place', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-rozvržení--jen-system-a-vesty');
    const box = async (area: string) => (await page.locator(`.app-new-game-layout__area[data-area="${area}"]`).boundingBox())!;
    const system = await box('system');
    const vests = await box('vests');
    // One gap between the two, not one for every row without content.
    expect(vests.y - (system.y + system.height)).toBeLessThanOrEqual(24);
});
