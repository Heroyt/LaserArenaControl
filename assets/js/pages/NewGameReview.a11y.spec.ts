import { expect, test, type Page, type Route } from '@playwright/test';
import { finished, group, groupPlayer, name, open } from './newGamePage';

/* What the review of the page found: late answers, a print that cannot print, refused saves, a failed read. */

/** The tables drawer's answer: table 3 with the group who sits at it; held until released. */
function tables() {
    const state = { sitting: 0, wait: null as Promise<void> | null };
    const answer = async (route: Route) => {
        await state.wait;
        await route.fulfill({
            json: {
                tables: [
                    { id: 3, name: '3', grid: { row: 1, col: 1, width: 1, height: 1 }, group: state.sitting ? { id: state.sitting } : null },
                ],
            },
        });
    };
    return { state, answer };
}

const games = (table?: number) => [
    { ...finished('g2', 12, '2026-01-15T15:30:00+01:00', ['Eve', 'Frank']), ...(table ? { table: { id: table } } : {}) },
    { ...finished('g1', 11, '2026-01-15T14:00:00+01:00', ['Carol', 'Dan']), ...(table ? { table: { id: table } } : {}) },
];
const lastGames = (page: Page) => page.getByRole('combobox', { name: 'Poslední hry' });
const tableSelect = (page: Page) => page.getByRole('combobox', { name: 'Stůl' });
const groupSelect = (page: Page) => page.getByRole('combobox', { name: 'Skupina' });

test('Review › a game is in the form at once, and a later choice is not overwritten by an earlier one', async ({ page }) => {
    const server = tables();
    const gate = Promise.withResolvers<void>();
    await open(page, { games: games(), answers: { '/tables': server.answer } });
    server.state.wait = gate.promise;
    await lastGames(page).selectOption('g1');
    await expect(name(page, 1)).toHaveValue('Carol');
    await lastGames(page).selectOption('g2');
    await name(page, 2).fill('Typed');
    const read = page.waitForResponse('**/tables');
    gate.resolve();
    await read;
    await page.waitForTimeout(100);
    await expect(name(page, 1)).toHaveValue('Eve');
    await expect(name(page, 2)).toHaveValue('Typed');
});

test('Review › a table taken again by the next game is warned about again', async ({ page }) => {
    const server = tables();
    server.state.sitting = 4;
    await open(page, { games: games(3), answers: { '/tables': server.answer } });
    const warning = page.locator('.app-toast', { hasText: 'teď sedí jiná skupina' });
    await lastGames(page).selectOption('g1');
    await expect(tableSelect(page)).toHaveValue('');
    await expect(warning).toHaveCount(1);
    await lastGames(page).selectOption('g2');
    await expect(warning).toHaveCount(2);
});

test('Review › a table freed since the page last read it comes with its game', async ({ page }) => {
    const server = tables();
    await open(page, { games: games(3), answers: { '/tables': server.answer } });
    // The page still has table 3 as another group's; the next read finds it free.
    await lastGames(page).selectOption('g1');
    await expect(tableSelect(page)).toHaveValue('3');
    await expect(page.locator('.app-toast', { hasText: 'teď sedí jiná skupina' })).toHaveCount(0);
});

test('Review › a group chosen by hand after an occupied table stays', async ({ page }) => {
    const server = tables();
    const gate = Promise.withResolvers<void>();
    server.state.sitting = 4;
    const groups = [group(4, 'Testers', [groupPlayer('Alpha')]), group(7, 'Others', [groupPlayer('Zoe')])];
    await open(page, {
        props: { groups: [{ id: 4, name: 'Testers' }, { id: 7, name: 'Others' }] },
        answers: { '/tables': server.answer, '/gameGroups': (route) => route.fulfill({ json: groups }) },
    });
    server.state.wait = gate.promise;
    await tableSelect(page).selectOption('3');
    await groupSelect(page).selectOption('7');
    const read = page.waitForResponse('**/tables');
    gate.resolve();
    await read;
    await page.waitForTimeout(100);
    await expect(groupSelect(page)).toHaveValue('7');
});

test('Review › a print view that does not load says so and lets the staff go on', async ({ page }) => {
    await page.clock.install();
    await open(page);
    await page.route('**/results/**', (route) => route.abort());
    await page.getByRole('button', { name: 'Tisknout poslední hru 1×' }).click();
    // Chromium loads its error page, which refuses to print; WebKit fires nothing, and the time limit ends the wait.
    const said = page.locator('.app-toast', { hasText: 'Server neodpovídá' });
    await expect
        .poll(async () => {
            await page.clock.runFor(2500);
            return said.count();
        })
        .toBeGreaterThan(0);
    await expect(page.locator('dialog.app-busy[open]')).toHaveCount(0);
});

test('Review › a list of groups that fails to load says our sentence and is read again by itself', async ({ page }) => {
    let reads = 0;
    await open(page, {
        answers: {
            '/gameGroups': (route) =>
                ++reads === 1
                    ? route.fulfill({ status: 500, json: { title: 'Internal error', detail: 'PHP went wrong' } })
                    : route.fulfill({ json: [group(7, 'Back again', [groupPlayer('Zoe')])] }),
        },
    });
    await page.getByRole('button', { name: 'Skupiny', exact: true }).click();
    await expect(page.getByText('Server nahlásil chybu (500)', { exact: false }).first()).toBeVisible();
    await expect(page.getByText('PHP went wrong')).toHaveCount(0);
    await expect(groupSelect(page).locator('option', { hasText: 'Back again' })).toHaveCount(1, { timeout: 6000 });
});

test('Review › two refused vest marks leave the mark the server holds', async ({ page }) => {
    const sent = await open(page, {
        answers: { '/settings/vests': (route) => route.fulfill({ status: 400, json: { errors: ['Vesta neexistuje'] } }) },
    });
    const vest = page.locator('[data-vest="1"]');
    await vest.locator('.app-vest-number__button').click();
    const panel = page.getByRole('dialog').filter({ has: page.locator('.app-vest-status') });
    const state = panel.locator('[data-value="broken"] input');
    await state.evaluate((radio: HTMLInputElement) => radio.click());
    await panel.getByRole('textbox', { name: 'Poznámka' }).fill('cable');
    await panel.getByRole('textbox', { name: 'Poznámka' }).press('Tab');
    await expect.poll(() => sent.filter((request) => request.url === '/settings/vests').length).toBe(2);
    await expect(page.getByText('Vesta neexistuje').first()).toBeVisible();
    await expect(state).not.toBeChecked();
});

test('Review › Enter on a chosen last game loads that game at once, also while the tables are slow; Space does not', async ({ page }) => {
    const server = tables();
    const gate = Promise.withResolvers<void>();
    const sent = await open(page, { games: games(), answers: { '/tables': server.answer } });
    server.state.wait = gate.promise;
    const loads = () => sent.filter((request) => request.url === '/api/game/load/2');
    await lastGames(page).selectOption('g1');
    await lastGames(page).press('Enter');
    await expect.poll(() => loads().length).toBe(1);
    expect(JSON.stringify(loads()[0]!.body)).toContain('Carol');
    gate.resolve();
    await expect(page.locator('dialog.app-busy[open]')).toHaveCount(0);
    await lastGames(page).press('Space');
    await page.waitForTimeout(200);
    expect(loads()).toHaveLength(1);
});

test('Review › Enter on a list sends nothing while a drawer is open', async ({ page }) => {
    const sent = await open(page, { games: games() });
    await lastGames(page).selectOption('g1');
    await page.getByRole('button', { name: 'Skupiny', exact: true }).click();
    await page.getByRole('dialog', { name: 'Skupiny' }).press('Enter');
    await page.waitForTimeout(200);
    expect(sent.filter((request) => request.url === '/api/game/load/2')).toEqual([]);
});

test('Review › a reload keeps the table the form was loaded with, never one another group has taken since', async ({ page }) => {
    const free = (groupId: number | null) => [
        { id: 2, name: '2', groupId, grid: { row: 1, col: 1, width: 1, height: 1 } },
        { id: 3, name: '3', groupId: 4, grid: { row: 1, col: 2, width: 1, height: 1 } },
    ];
    const server = { props: { tables: free(null) } };
    const sent = await open(page, server);
    for (const [vest, player] of ['Alpha', 'Beta'].entries()) {
        await name(page, vest + 1).fill(player);
        await page
            .locator(`[data-vest="${vest + 1}"]`)
            .getByRole('radio')
            .nth(vest)
            .evaluate((radio: HTMLInputElement) => radio.click());
    }
    await tableSelect(page).selectOption('2');
    await page.getByRole('button', { name: 'Nahrát hru' }).click();
    await expect.poll(() => sent.some((request) => request.url === '/control/loadSafe/2')).toBe(true);

    // LAC made a group for the table with this game; the game plays, or has ended.
    server.props.tables = free(9);
    await page.reload();
    await expect(name(page, 1)).toHaveValue('Alpha');
    await expect(tableSelect(page)).toHaveValue('2');

    // Cleaned meanwhile: a free table stays chosen.
    server.props.tables = free(null);
    await page.reload();
    await expect(tableSelect(page)).toHaveValue('2');

    server.props.tables = free(8);
    await page.reload();
    await expect(name(page, 1)).toHaveValue('Alpha');
    await expect(tableSelect(page)).toHaveValue('');
});

test('Review › a reload keeps a chosen group with its table', async ({ page }) => {
    await open(page);
    await tableSelect(page).selectOption('3');
    await expect(groupSelect(page)).toHaveValue('4');
    await page.reload();
    await expect(tableSelect(page)).toHaveValue('3');
    await expect(groupSelect(page)).toHaveValue('4');
});

test('Review › a new name stays when a list asked for before it arrives', async ({ page }) => {
    const gate = Promise.withResolvers<void>();
    let slow = false;
    await open(page, {
        answers: {
            '/gameGroups': async (route) => {
                // The answer as the server had it when it was asked: the old name.
                if (slow) await gate.promise;
                await route.fulfill({ json: [group(4, 'Testers', [groupPlayer('Alpha')])] });
            },
            '/gameGroups/4': (route) => route.fulfill({ json: { status: 'ok' } }),
        },
    });
    await expect(groupSelect(page).locator('option', { hasText: 'Testers' })).toHaveCount(1);
    slow = true;
    await page.getByRole('button', { name: 'Skupiny', exact: true }).click();
    const field = page.getByRole('dialog', { name: 'Skupiny' }).getByRole('textbox', { name: /Název/ }).first();
    await field.fill('Renamed');
    await field.press('Enter');
    gate.resolve();
    await page.waitForTimeout(300);
    await expect(groupSelect(page).locator('option', { hasText: 'Renamed' })).toHaveCount(1);
});

test('Review › a game brings no table when the tables cannot be read', async ({ page }) => {
    await open(page, {
        games: games(2),
        answers: { '/tables': (route) => route.fulfill({ status: 500, json: { title: 'No' } }) },
    });
    await lastGames(page).selectOption('g1');
    await expect(name(page, 1)).toHaveValue('Carol');
    await expect(tableSelect(page)).toHaveValue('');
});
