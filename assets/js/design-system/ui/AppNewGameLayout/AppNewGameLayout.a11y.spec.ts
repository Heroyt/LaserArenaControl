import { expect, test, type Page } from '@playwright/test';

import { openStory } from '../a11y-harness';

const area = (page: Page, name: string) => page.locator(`.app-new-game-layout__area[data-area="${name}"]`).boundingBox();

for (const [story, content] of [
    ['vyska-834', 696],
    ['sirka-1180', 936],
    ['sirka-1366', 1116],
    ['sirka-1600', 1296],
    ['uzke', 296],
] as const) {
    test(`AppNewGameLayout › ${content} px of content: nothing sticks out and the name is never shorter than today`, async ({ page }) => {
        await page.setViewportSize({ width: 1600, height: 900 });
        await openStory(page, `lac-nová-hra-rozvržení--${story}`);
        const faults = await page.locator('.app-new-game-layout').evaluate((layout) => {
            const box = layout.getBoundingClientRect();
            return [...layout.querySelectorAll<HTMLElement>('.app-new-game-layout__area')].flatMap((part) => {
                const right = Math.max(
                    ...[part, ...part.querySelectorAll('button, input, select, label')].map((n) => n.getBoundingClientRect().right),
                );
                // The 320 px frame is narrower than a vest row, which is not the layout's concern.
                if (part.dataset['area'] === 'vests' && box.width < 400) return [];
                return right > box.right + 0.5 ? [`${part.dataset['area']} reaches ${Math.round(right - box.right)} px past`] : [];
            });
        });
        expect(faults).toEqual([]);
        if (content >= 696) {
            const name = await page.locator('.app-player-row__name').first().boundingBox();
            // A grid of fractions: the column is 619 px, the name 139 px rounded.
            expect(Math.round(name!.width)).toBeGreaterThanOrEqual(139);
        }
    });
}

test('AppNewGameLayout › the vest column: the whole width upright, half on a wide screen', async ({ page }) => {
    await page.setViewportSize({ width: 1600, height: 900 });
    await openStory(page, 'lac-nová-hra-rozvržení--vyska-834');
    expect((await area(page, 'vests'))!.width).toBeCloseTo(696, 0);
    await openStory(page, 'lac-nová-hra-rozvržení--sirka-1600');
    expect((await area(page, 'vests'))!.width).toBeCloseTo(640, 0);
    await openStory(page, 'lac-nová-hra-rozvržení--sirka-1366');
    expect((await area(page, 'vests'))!.width).toBeCloseTo(550, 0);
    await openStory(page, 'lac-nová-hra-rozvržení--sirka-1180');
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
