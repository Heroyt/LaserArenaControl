import { expect, test, type Locator, type Page } from '@playwright/test';
import { name, open } from './newGamePage';

/*
 * The built page in its narrower columns, with long words (Ukrainian, French): nothing may be cut, covered or broken
 * apart.
 */

const box = async (locator: Locator) => (await locator.boundingBox())!;

async function filled(page: Page, width: number, locale: 'uk_UA' | 'fr_FR') {
    await page.setViewportSize({ width, height: 900 });
    await open(page, { locale });
    await name(page, 1).fill('Alpha');
}

for (const locale of ['uk_UA', 'fr_FR'] as const) {
    test(`Layout › ${locale} › at 1180 the buttons keep their icons inside and the pairs stay joined`, async ({ page }) => {
        await filled(page, 1180, locale);
        const buttons = page.locator('.app-game-controls .app-button');
        for (const button of await buttons.all()) {
            const outer = await box(button);
            const icon = await box(button.locator('i'));
            expect(icon.x).toBeGreaterThanOrEqual(outer.x);
            expect(await button.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
        }
        for (const pair of ['.app-gates-buttons__group', '.app-random-teams__buttons']) {
            const [first, second] = await Promise.all((await page.locator(`${pair} .app-button`).all()).map(box));
            expect(second!.y, pair).toBe(first!.y);
            expect(Math.round(second!.x), pair).toBe(Math.round(first!.x + first!.width));
        }
    });

    test(`Layout › ${locale} › on an upright tablet no word of the joined buttons is cut or leaves its column`, async ({ page }) => {
        await filled(page, 834, locale);
        for (const [area, pair] of [
            ['variations', '.app-gates-buttons__group'],
            ['random', '.app-random-teams__buttons'],
        ]) {
            const column = await box(page.locator(`[data-area="${area}"]`));
            for (const button of await page.locator(`${pair} .app-button`).all()) {
                const outer = await box(button);
                expect(outer.x, pair).toBeGreaterThanOrEqual(column.x - 1);
                expect(outer.x + outer.width, pair).toBeLessThanOrEqual(column.x + column.width + 1);
                expect(await button.evaluate((element) => element.scrollWidth - element.clientWidth), pair).toBeLessThanOrEqual(1);
            }
        }
    });

    test(`Layout › ${locale} › at 1366 clear all stays on the line of the table and the group`, async ({ page }) => {
        await filled(page, 1366, locale);
        const bar = page.locator('[data-area="vestsBar"]');
        const select = await box(bar.locator('.app-select').first());
        const clear = await box(bar.locator(':scope > *').last());
        expect(clear.y).toBeLessThan(select.y + select.height);
        expect(clear.x + clear.width).toBeLessThanOrEqual((await box(bar)).x + (await box(bar)).width + 1);
    });
}

test('Layout › a default team name is shown whole', async ({ page }) => {
    await filled(page, 1366, 'uk_UA');
    // A team with a player is listed; the harness names them in Czech, so the longest Ukrainian one is typed.
    await page.locator('[data-vest="1"]').getByRole('radio').first().evaluate((radio: HTMLInputElement) => radio.click());
    const field = page.locator('.app-team-names__name').first();
    await field.fill('Бірюзова команда');
    expect(await field.evaluate((input) => input.scrollWidth - input.clientWidth)).toBeLessThanOrEqual(0);
});

test('Layout › the word of a drawer’s tab is not covered by the next tab', async ({ page }) => {
    await filled(page, 1366, 'uk_UA');
    const tabs = await page.locator('.app-game-drawers__dock .app-drawer-tab').all();
    expect(tabs).toHaveLength(3);
    for (let i = 0; i + 1 < tabs.length; i++) {
        const label = await box(tabs[i]!.locator('.app-drawer-tab__label'));
        expect(label.y + label.height).toBeLessThanOrEqual((await box(tabs[i + 1]!)).y + 1);
    }
});

for (const width of [1180, 1366, 1600]) {
    test(`Layout › at ${width} a long mode description never moves the vests`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        const top = async (description: string) => {
            await open(page, { description });
            return (await box(page.locator('.app-new-game-layout__area[data-area="vests"]'))).y;
        };
        const short = await top('Krátký popis.');
        const long = await top('Omezený počet životů (10). Smrt ubírá 2 životy. '.repeat(8));
        expect(long).toBeCloseTo(short, 0);
    });
}

for (const width of [1180, 1366]) {
    test(`Layout › at ${width} no select's value is cut`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await open(page);
        const cut = await page
            .locator('.app-select__value')
            .evaluateAll((all) => all.filter((value) => value.scrollWidth > value.clientWidth).map((value) => value.textContent));
        expect(cut).toEqual([]);
    });
}
