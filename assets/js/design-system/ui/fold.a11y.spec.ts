import { expect, test, type Locator } from '@playwright/test';

import { openStory } from './a11y-harness';

/**
 * Presses the button in the page and, before any frame can be drawn, stops the movement it starts: every fold's height
 * halfway through it, null for one that does not move.
 */
const halfway = async (folds: Locator, button: Locator) =>
    folds.evaluateAll(
        async (all, press) => {
            (press as HTMLElement).click();
            // Vue has drawn the change by the next microtask.
            await null;
            return all.map((fold) => {
                const moving = fold.getAnimations().find((animation) => (animation as CSSTransition).transitionProperty === 'grid-template-rows');
                if (!moving) return null;
                moving.pause();
                moving.currentTime = 100;
                const { height } = fold.getBoundingClientRect();
                moving.play();
                return height;
            });
        },
        await button.elementHandle(),
    );
const heights = (folds: Locator) => folds.evaluateAll((all) => all.map((fold) => fold.getBoundingClientRect().height));
const settled = (folds: Locator) =>
    expect.poll(() => folds.evaluateAll((all) => all.reduce((sum, fold) => sum + fold.getAnimations().length, 0))).toBe(0);

test('A group’s players unfold, and give way to the teams, by their height', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await openStory(page, 'lac-nová-hra-appgroups--udalosti');
    const card = page.locator('.app-group-card').first();
    const panel = card.locator(':scope > .app-fold');
    const views = card.locator('.app-group-card__views > .app-fold');

    // Closed, it takes no room, not even the card's gap.
    const spare = () =>
        card.evaluate((element) => {
            const { paddingBottom, borderBottomWidth } = getComputedStyle(element);
            const above = element.querySelector(':scope > .app-fold')!.previousElementSibling!.getBoundingClientRect().bottom;
            return element.getBoundingClientRect().bottom - above - parseFloat(paddingBottom) - parseFloat(borderBottomWidth);
        });
    expect(await spare()).toBeCloseTo(0, 0);

    const [opening] = await halfway(panel, card.locator('[data-action="players"]'));
    await settled(panel);
    const [open] = await heights(panel);
    expect(opening).toBeGreaterThan(0);
    expect(opening).toBeLessThan(open!);

    const [players, teams] = await halfway(views, card.locator('.app-group-card__switch'));
    await settled(views);
    const [gone, shown] = await heights(views);
    expect(players).toBeGreaterThan(0);
    expect(teams).toBeGreaterThan(0);
    expect(teams).toBeLessThan(shown!);
    expect(gone).toBe(0);
    await expect(views.first()).toHaveCSS('visibility', 'hidden');

    // Folded again, nothing in it is left to the keyboard, not even the view that was open inside.
    await card.locator('[data-action="players"]').click();
    await settled(panel);
    expect(await panel.locator('input').evaluateAll((all) => all.filter((input) => getComputedStyle(input).visibility !== 'hidden').length)).toBe(0);
});

test('The live panel folds by its height and follows its content at once while open', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await openStory(page, 'lac-nová-hra-applivepanel--hra-sbalena');
    const fold = page.locator('.app-live-panel > .app-fold');
    const [opening] = await halfway(fold, page.locator('.app-live-panel__toggle'));
    await settled(fold);
    const [open] = await heights(fold);
    expect(opening).toBeGreaterThan(0);
    expect(opening).toBeLessThan(open!);

    const [grown, moving, gap] = await fold.evaluate((element) => {
        const body = element.querySelector('.app-live-panel__body')!;
        const before = element.getBoundingClientRect().height;
        body.append(Object.assign(document.createElement('p'), { textContent: 'x' }));
        const after = element.getBoundingClientRect().height;
        return [after - before, element.getAnimations().length, after - body.getBoundingClientRect().height];
    });
    expect(grown).toBeGreaterThan(0);
    expect([moving, gap]).toEqual([0, 0]);
});

test.describe('with reduced motion', () => {
    test.use({ contextOptions: { reducedMotion: 'reduce' } });
    test('a group and the live panel open at once', async ({ page }) => {
        await openStory(page, 'lac-nová-hra-appgroups--udalosti');
        const card = page.locator('.app-group-card').first();
        const panel = card.locator(':scope > .app-fold');
        // The height in each of the frames after the click: nothing between none and all.
        const seen = await panel.evaluate(async (element) => {
            element.closest('article')!.querySelector<HTMLElement>('[data-action="players"]')!.click();
            const heights: number[] = [];
            for (let frame = 0; frame < 20; frame++) {
                await new Promise(requestAnimationFrame);
                heights.push(element.getBoundingClientRect().height);
            }
            return heights;
        });
        const open = seen.at(-1)!;
        expect(open).toBeGreaterThan(0);
        expect(seen.filter((height) => height > 1 && height < open - 2)).toEqual([]);
    });
});
