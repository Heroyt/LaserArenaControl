import { expect, test, type Page, type Route } from '@playwright/test';
import { name, open, type Server } from './newGamePage';

/*
 * The big loading ring of the built page: in the middle of the window, over the dimmed page, without a frame of its own
 * (today's loader). Each wait is held open while the ring is measured.
 */

async function inTheMiddle(page: Page) {
    const ring = page.locator('dialog.app-busy[open]');
    await expect(ring).toBeVisible();
    const box = (await ring.boundingBox())!;
    const view = page.viewportSize()!;
    expect(Math.abs(box.x + box.width / 2 - view.width / 2)).toBeLessThanOrEqual(1);
    expect(Math.abs(box.y + box.height / 2 - view.height / 2)).toBeLessThanOrEqual(1);
    // The dialog takes the focus: no outline may show around the ring.
    expect(await ring.evaluate((element) => getComputedStyle(element).outlineStyle)).toBe('none');
}

/** A request answered only when the test says so. */
function held() {
    const gate = Promise.withResolvers<void>();
    const answer = (json: unknown) => async (route: Route) => {
        await gate.promise;
        await route.fulfill({ json });
    };
    return { answer, release: () => gate.resolve() };
}

async function fill(page: Page) {
    for (const [vest, player] of ['Alpha', 'Beta'].entries()) {
        await name(page, vest + 1).fill(player);
        await page
            .locator(`[data-vest="${vest + 1}"]`)
            .getByRole('radio')
            .nth(vest)
            .evaluate((radio: HTMLInputElement) => radio.click());
    }
}

const views = [
    { width: 1365, height: 900, theme: 'light' },
    { width: 834, height: 1112, theme: 'dark' },
] as const;

for (const { width, height, theme } of views) {
    for (const button of ['Nahrát hru', 'Spustit hru'] as const) {
        test(`Busy › ${width} ${theme} › ${button}: the ring stands in the middle, and so does its mark`, async ({ page }) => {
            const load = held();
            await page.setViewportSize({ width, height });
            const server: Server = {
                theme,
                answers: { '/api/game/load/2': load.answer({ message: 'Success', values: { mode: '01-T-DM' } }) },
            };
            await open(page, server);
            await fill(page);
            await page.getByRole('button', { name: button }).click();
            await inTheMiddle(page);
            load.release();
            // Start goes on to the console, whose command takes the indicator over at once; Load ends here with its mark.
            if (button === 'Nahrát hru') {
                await expect(page.locator('dialog.app-busy[data-state="success"]')).toBeVisible();
                await inTheMiddle(page);
            }
        });
    }

    test(`Busy › ${width} ${theme} › making a group and printing its list: the ring stands in the middle`, async ({ page }) => {
        const create = held();
        const print = held();
        await page.setViewportSize({ width, height });
        await open(page, {
            theme,
            answers: {
                '/gameGroups': (route) =>
                    route.request().method() === 'POST' ? create.answer({ status: 'ok', id: 5 })(route) : route.fulfill({ json: [] }),
                '/gameGroups/4/print': print.answer({}),
            },
        });
        await page.getByRole('button', { name: 'Skupiny', exact: true }).click();
        const drawer = page.getByRole('dialog', { name: 'Skupiny' });
        await drawer.getByRole('textbox', { name: 'Nová skupina' }).fill('Oslava');
        await drawer.getByRole('button', { name: 'Vytvořit' }).click();
        await inTheMiddle(page);
        create.release();
        await expect(page.locator('dialog.app-busy[open]')).toHaveCount(0);
    });

    test(`Busy › ${width} ${theme} › printing a group’s list over its detail: the ring stands in the middle`, async ({ page }) => {
        const print = held();
        await page.setViewportSize({ width, height });
        await open(page, { theme, answers: { '/gameGroups/4/print': print.answer({}) } });
        await page.getByRole('button', { name: 'Skupiny', exact: true }).click();
        await page.getByRole('dialog', { name: 'Skupiny' }).getByRole('button', { name: 'Zobrazit detail skupiny' }).click();
        await page.getByRole('dialog', { name: 'Detail skupiny - Testers' }).getByRole('button', { name: 'Tisknout' }).click();
        await inTheMiddle(page);
        print.release();
        await expect(page.locator('dialog.app-busy[data-state="success"]')).toBeVisible();
        await inTheMiddle(page);
    });
}

test('Busy › Stop lets the staff go on: its small ring stands at the top right, nothing covers the page', async ({ page }) => {
    const stop = held();
    await open(page, { status: 'PLAYING', answers: { '/control/stop/2': stop.answer({ message: 'Success' }) } });
    await page.getByRole('button', { name: 'Ukončit hru' }).click();
    const ring = page.locator('.app-busy[data-variant="corner"][data-state="loading"]');
    const box = (await ring.boundingBox())!;
    expect(box.x + box.width).toBeGreaterThan(page.viewportSize()!.width - 20);
    expect(box.y).toBeLessThan(20);
    await expect(page.locator('dialog.app-busy[open]')).toHaveCount(0);
    stop.release();
});

test('Busy › turning the gates on: the ring stands in the middle', async ({ page }) => {
    const gates = held();
    await open(page, { answers: { '/api/gates/start': gates.answer({ status: 'ok' }) } });
    await page.getByRole('button', { name: 'Zapnout brány' }).click();
    await inTheMiddle(page);
    gates.release();
});

test('Busy › a console slow to load does not keep the page covered: the next names can be typed', async ({ page }) => {
    const console_ = held();
    const sent = await open(page, { answers: { '/control/loadSafe/2': console_.answer({ message: 'Success' }) } });
    await fill(page);
    await page.getByRole('button', { name: 'Nahrát hru' }).click();
    await expect.poll(() => sent.some((request) => request.url === '/control/loadSafe/2')).toBe(true);
    await expect(page.locator('dialog.app-busy[open]')).toHaveCount(0);
    await expect(page.locator('.app-busy[data-variant="corner"][data-state="loading"]')).toBeVisible();
    await name(page, 1).fill('Next');
    await expect(name(page, 1)).toHaveValue('Next');
    console_.release();
});
