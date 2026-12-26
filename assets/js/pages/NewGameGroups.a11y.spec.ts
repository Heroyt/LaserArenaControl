import { expect, test, type Page, type Route } from '@playwright/test';
import { czech, group, groupPlayer, name, open, testers, type Sent, type Server } from './newGamePage';

/*
 * Groups, payments and tables on the built page, with the server's answers made here.
 */

type Payment = { playerName: string; gamesPlayed: number; gamesPaid: number; priceGroupId: number | null };
type Posted = { meta: { payment: Record<string, Payment> }; expectedPayment: Record<string, Payment> };

const paid = (playerName: string, gamesPlayed: number, gamesPaid: number, priceGroupId = 1): Payment => ({
    playerName,
    gamesPlayed,
    gamesPaid,
    priceGroupId,
});

/** The server of one group (id 4) with payments it stores as LAC does: refused with 409 when they changed meanwhile. */
function groupServer(payment: Record<string, Payment> = {}) {
    const state = {
        players: [groupPlayer('Alpha', 3, 1, 300), groupPlayer('Beta', 1, 2, 200)],
        payment,
        name: 'Testers',
        /** Changes what is stored right before the next save arrives, as another operator would. */
        before: null as null | (() => void),
        fail: false,
    };
    const current = () => group(4, state.name, state.players, {}, state.payment);
    const answer = async (route: Route) => {
        const request = route.request();
        if (request.method() === 'GET') return route.fulfill({ json: current() });
        const body = request.postDataJSON() as Partial<Posted> & { name?: string };
        if (body.name) {
            state.name = body.name;
            return route.fulfill({ json: { status: 'ok', id: 4 } });
        }
        if (state.fail) return route.fulfill({ status: 500, json: { error: 'Save failed' } });
        state.before?.();
        state.before = null;
        if (JSON.stringify(sorted(body.expectedPayment ?? {})) !== JSON.stringify(sorted(state.payment))) {
            return route.fulfill({ status: 409, json: { error: 'Payments changed meanwhile', meta: current().meta } });
        }
        state.payment = body.meta!.payment;
        return route.fulfill({ json: { status: 'ok', id: 4 } });
    };
    const answers = {
        '/gameGroups/4': answer,
        '/gameGroups': (route: Route) => route.fulfill({ json: [current()] }),
    };
    return { state, answers };
}
const sorted = (value: Record<string, Payment>) => Object.entries(value).sort(([a], [b]) => a.localeCompare(b));

// The tab in the dock: a closing drawer shows its own copy on its edge for a moment.
const drawerTab = (page: Page, label: string) => page.locator('.app-game-drawers__dock').getByRole('button', { name: label, exact: true });
const groupsDrawer = (page: Page) => page.getByRole('dialog', { name: 'Skupiny' });
const tablesDrawer = (page: Page) => page.getByRole('dialog', { name: 'Stoly' });
const card = (page: Page, title: string) => groupsDrawer(page).getByRole('article', { name: title, exact: true });
const detail = (page: Page, title = 'Testers') => page.getByRole('dialog', { name: `Detail skupiny - ${title}` });
const groupSelect = (page: Page) => page.getByRole('combobox', { name: 'Skupina' });
const tableSelect = (page: Page) => page.getByRole('combobox', { name: 'Stůl' });
const saves = (sent: Sent[]) => sent.filter((request) => request.url === '/gameGroups/4').map((request) => request.body as Posted);

async function openDetail(page: Page) {
    await drawerTab(page, 'Skupiny').click();
    await groupsDrawer(page).getByRole('button', { name: 'Zobrazit detail skupiny' }).click();
    await expect(detail(page)).toBeVisible();
}
/** The overlay of a running save covers the page: nothing can be typed under it. */
const idle = (page: Page) => expect(page.locator('dialog.app-busy[open]')).toHaveCount(0);
const close = (page: Page) => detail(page).getByRole('button', { name: 'Zavřít' }).click();

test('Groups › one is made, renamed and switched off, and the group select follows', async ({ page }) => {
    let list = [testers()];
    let made = 5;
    const sent = await open(page, {
        answers: {
            '/gameGroups': async (route) => {
                if (route.request().method() === 'GET') return route.fulfill({ json: list });
                const { name: title } = route.request().postDataJSON() as { name: string };
                list = [group(made, title, []), ...list];
                return route.fulfill({ json: { status: 'ok', id: made++ } });
            },
            '/gameGroups/4': (route) => route.fulfill({ json: { status: 'ok', id: 4 } }),
        },
    });
    await drawerTab(page, 'Skupiny').click();
    const drawer = groupsDrawer(page);

    await drawer.getByRole('textbox', { name: 'Nová skupina' }).fill('Oslava');
    await drawer.getByRole('button', { name: 'Vytvořit' }).click();
    await expect(card(page, 'Oslava')).toBeVisible();
    await expect(drawer.getByRole('textbox', { name: 'Nová skupina' })).toHaveValue('');
    await idle(page);

    await drawer.getByRole('textbox', { name: 'Název' }).nth(1).fill('Testers B');
    await expect.poll(() => saves(sent)).toEqual([{ name: 'Testers B' }]);
    await page.keyboard.press('Escape');
    await groupSelect(page).selectOption({ label: 'Testers B' });
    await expect(groupSelect(page)).toHaveValue('4');

    await drawerTab(page, 'Skupiny').click();
    await drawer.getByRole('button', { name: 'Deaktivovat' }).nth(1).click();
    await expect(drawer.getByRole('article')).toHaveCount(1);
    expect(saves(sent).at(-1)).toEqual({ active: false });
    await expect(groupSelect(page)).toHaveValue('');
    await expect(groupSelect(page).locator('option', { hasText: 'Testers B' })).toHaveCount(0);
});

const crowd = () =>
    group(
        4,
        'Testers',
        Array.from({ length: 10 }, (_, i) => groupPlayer(`P${i + 1}`, 1, ((i + 2) % 8) + 1, 400 - i)),
        { a: { name: 'Sharks', color: 0, players: ['P1', 'P2'] }, b: { name: 'Whales', color: 1, players: ['P3'] } },
    );
const otherGroup = () =>
    group(7, 'Other', [groupPlayer('P1', 1, 1), groupPlayer('P2', 1, 2)], { a: { name: 'Sharks', color: 0, players: ['P1', 'P2'] } });

test('Groups › more players than vests: the ticked ones fill the vests, the rest stay out, at the group’s table', async ({ page }) => {
    const sent = await open(page, {
        answers: { '/gameGroups': (route) => route.fulfill({ json: [crowd(), otherGroup()] }) },
    });
    await drawerTab(page, 'Skupiny').click();
    const first = card(page, 'Testers');

    // As many are ticked as there are vests.
    await first.getByRole('button', { name: 'Zobrazit hráče skupiny' }).click();
    await expect(first.getByRole('checkbox', { checked: true })).toHaveCount(8);
    // The operator's own ticks: nine of them, one more than there are vests.
    for (let i = 0; i < 8; i++) {
        await first.getByRole('checkbox').nth(i).uncheck();
        await first.getByRole('checkbox').nth(i).check();
    }
    await first.getByRole('checkbox').nth(8).check();
    await expect(first.getByText('Vybráno hráčů: 9, vest: 8.')).toBeVisible();
    await first.getByRole('button', { name: 'Nahrát na vesty' }).click();
    await page.keyboard.press('Escape');

    for (let vest = 1; vest <= 8; vest++) await expect(name(page, vest)).not.toHaveValue('');
    await expect(groupSelect(page)).toHaveValue('4');
    // Table 3 is where the group sits.
    await expect(tableSelect(page)).toHaveValue('3');
    await page.getByRole('button', { name: 'Připravit hru' }).click();
    await expect.poll(() => sent.some((request) => request.url === '/prepared')).toBe(true);
    const body = sent.find((request) => request.url === '/prepared')!.body as { group: unknown; table: unknown; playerCount: number };
    expect(body).toMatchObject({ group: { id: 4, name: 'Testers' }, table: { id: 3 }, playerCount: 8 });
});

test('Groups › the teams view loads teams; nothing ticked loads nothing, and a team tick stays in its card', async ({ page }) => {
    await open(page, {
        answers: { '/gameGroups': (route) => route.fulfill({ json: [crowd(), otherGroup()] }) },
    });
    await name(page, 8).fill('Zed');
    await drawerTab(page, 'Skupiny').click();
    const first = card(page, 'Testers');
    const second = card(page, 'Other');
    for (const one of [first, second]) {
        await one.getByRole('button', { name: 'Zobrazit hráče skupiny' }).click();
        await one.getByRole('button', { name: 'Zobrazit týmy' }).click();
    }

    // Today nothing ticked emptied the form.
    const load = first.getByRole('button', { name: 'Nahrát na vesty' });
    await expect(load).toHaveAttribute('aria-disabled', 'true');
    await load.click({ force: true });
    await expect(name(page, 8)).toHaveValue('Zed');

    // Today the same team of another group was ticked with it.
    await first.getByRole('checkbox', { name: 'Vybrat tým Sharks' }).check();
    await expect(second.getByRole('checkbox', { checked: true })).toHaveCount(0);
    await load.click();
    await page.keyboard.press('Escape');
    await expect(name(page, 8)).toHaveValue('');
    // Each on the favourite vest, with the team and its name.
    await expect(name(page, 3)).toHaveValue('P1');
    await expect(name(page, 4)).toHaveValue('P2');
    await expect(page.locator('[data-vest="3"]').getByRole('radio', { checked: true })).toHaveAccessibleName(/Červený/);
    await expect(page.getByRole('textbox', { name: 'Název týmu 1' })).toHaveValue('Sharks');
});

test('Payments › only what was changed is saved, over what the server holds by then', async ({ page }) => {
    const server = groupServer({ Beta: paid('Beta', 1, 0), Gone: paid('Gone', 4, 4) });
    const sent = await open(page, { answers: server.answers });
    await openDetail(page);
    // Nothing changed: nothing is saved (today the whole group was).
    await close(page);
    await groupsDrawer(page).getByRole('button', { name: 'Zobrazit detail skupiny' }).click();

    // Somebody else took Beta's money while the dialog was open.
    server.state.payment = { ...server.state.payment, Beta: paid('Beta', 1, 1) };
    await detail(page).getByRole('checkbox', { name: 'Vybrat hráče Alpha' }).check();
    await detail(page).getByRole('button', { name: 'Zaplaceno', exact: true }).click();
    await expect.poll(() => server.state.payment.Alpha).toEqual(paid('Alpha', 3, 3));
    expect(server.state.payment).toEqual({ Alpha: paid('Alpha', 3, 3), Beta: paid('Beta', 1, 1), Gone: paid('Gone', 4, 4) });
    expect(saves(sent)).toHaveLength(1);
    // The dialog shows what the other one did too.
    await expect(detail(page).getByRole('row', { name: /Beta/ })).toContainText('1/1');

    // A price category is saved when the dialog closes, and only then.
    await detail(page).getByRole('combobox', { name: 'Cenová kategorie hráče Beta' }).selectOption({ label: 'Děti' });
    expect(saves(sent)).toHaveLength(1);
    await close(page);
    await expect.poll(() => server.state.payment.Beta).toEqual(paid('Beta', 1, 1, 2));
    expect(server.state.payment.Alpha).toEqual(paid('Alpha', 3, 3));
});

test('Payments › a rename stays after the detail, which saves the payments alone', async ({ page }) => {
    const server = groupServer();
    const sent = await open(page, { answers: server.answers });
    await drawerTab(page, 'Skupiny').click();
    await groupsDrawer(page).getByRole('textbox', { name: 'Název' }).fill('Renamed');
    await expect.poll(() => server.state.name).toBe('Renamed');
    await groupsDrawer(page).getByRole('button', { name: 'Zobrazit detail skupiny' }).click();
    await detail(page, 'Renamed').getByRole('checkbox', { name: 'Vybrat všechny' }).check();
    await detail(page, 'Renamed').getByRole('button', { name: 'Zaplaceno', exact: true }).click();
    await expect.poll(() => Object.keys(server.state.payment)).toEqual(['Alpha', 'Beta']);
    expect(saves(sent).map((body) => Object.keys(body).sort())).toEqual([['name'], ['expectedPayment', 'meta']]);
    expect(server.state.name).toBe('Renamed');
});

test('Payments › another save of the same player between reading and saving is kept, and the operator is told', async ({ page }) => {
    const server = groupServer({ Alpha: paid('Alpha', 3, 1) });
    await open(page, { answers: server.answers });
    await openDetail(page);
    await detail(page).getByRole('checkbox', { name: 'Vybrat všechny' }).check();
    // Alpha is cancelled here while the other operator records two paid games of hers.
    server.state.before = () => (server.state.payment = { Alpha: paid('Alpha', 3, 2) });
    await detail(page).getByRole('button', { name: 'Zrušit' }).click();

    await expect(page.getByText('U hráčů Alpha se vaše změna neuložila', { exact: false })).toBeVisible();
    await expect(detail(page).getByRole('row', { name: /Alpha/ })).toContainText('2/3');
    expect(server.state.payment.Alpha).toEqual(paid('Alpha', 3, 2));
});

test('Payments › another player saved in between: both payments stay', async ({ page }) => {
    const server = groupServer();
    await open(page, { answers: server.answers });
    await openDetail(page);
    await detail(page).getByRole('checkbox', { name: 'Vybrat hráče Alpha' }).check();
    server.state.before = () => (server.state.payment = { Beta: paid('Beta', 1, 1) });
    await detail(page).getByRole('button', { name: 'Zaplaceno', exact: true }).click();
    await expect.poll(() => server.state.payment).toEqual({ Alpha: paid('Alpha', 3, 3), Beta: paid('Beta', 1, 1) });
    await expect(detail(page).getByRole('row', { name: /Beta/ })).toContainText('1/1');
});

test('Payments › a failed save says whose payment is not stored, and shows what is', async ({ page }) => {
    const server = groupServer();
    server.state.fail = true;
    await open(page, { answers: server.answers });
    await openDetail(page);
    await detail(page).getByRole('checkbox', { name: 'Vybrat hráče Alpha' }).check();
    await detail(page).getByRole('button', { name: 'Zaplaceno', exact: true }).click();
    await expect(page.getByText('Platby skupiny Testers se neuložily (hráči: Alpha).', { exact: false })).toBeVisible();
    await expect(detail(page).getByRole('row', { name: /Alpha/ })).toContainText('0/3');
});

test('Payments › the list is printed from what is stored', async ({ page }) => {
    const server = groupServer();
    const order: string[] = [];
    await open(page, {
        answers: {
            ...server.answers,
            '/gameGroups/4': async (route) => {
                order.push(route.request().method());
                await server.answers['/gameGroups/4'](route);
            },
            '/gameGroups/4/print': (route) => {
                order.push('PRINT');
                return route.fulfill({ contentType: 'text/html', body: '<p>list</p>' });
            },
        },
    });
    await openDetail(page);
    await detail(page).getByRole('combobox', { name: 'Cenová kategorie hráče Alpha' }).selectOption({ label: 'Děti' });
    await detail(page).getByRole('button', { name: 'Tisknout' }).click();
    await expect.poll(() => order.at(-1)).toBe('PRINT');
    expect(order.filter((step) => step !== 'GET')).toEqual(['POST', 'PRINT']);
});

/** The server of the tables: one group per occupied table. */
function tableServer(occupied: Record<number, number>) {
    const grid = (col: number) => ({ row: 1, col, width: 1, height: 1 });
    const state = { occupied, cleaned: [] as (string | null)[] };
    const answers = {
        '/tables': (route: Route) =>
            route.fulfill({
                json: {
                    tables: [3, 2].map((id, i) => ({
                        id,
                        name: String(id),
                        grid: grid(2 - i),
                        group: state.occupied[id] ? { id: state.occupied[id] } : null,
                    })),
                },
            }),
        '/tables/3/clean': (route: Route) => {
            state.cleaned.push(route.request().postData());
            delete state.occupied[3];
            return route.fulfill({ json: { id: 3, name: '3', grid: grid(2), group: null } });
        },
    };
    return { state, answers };
}

test('Tables › a tile chooses the table and its group; the group is loaded as its card is ticked; cleaning frees it', async ({ page }) => {
    const tables = tableServer({ 3: 4 });
    let active = true;
    const sent = await open(page, {
        answers: {
            ...tables.answers,
            '/gameGroups': (route) => route.fulfill({ json: active ? [testers()] : [] }),
        },
    });
    // The card's own ticks: without Beta.
    await drawerTab(page, 'Skupiny').click();
    await card(page, 'Testers').getByRole('button', { name: 'Zobrazit hráče skupiny' }).click();
    await card(page, 'Testers').getByRole('checkbox').nth(1).uncheck();
    await page.keyboard.press('Escape');

    await drawerTab(page, 'Stoly').click();
    const drawer = tablesDrawer(page);
    await drawer.getByRole('button', { name: /^2/ }).click();
    await expect(tableSelect(page)).toHaveValue('2');
    await expect(groupSelect(page)).toHaveValue('');
    await drawer.getByRole('button', { name: /^3/ }).click();
    await expect(tableSelect(page)).toHaveValue('3');
    await expect(groupSelect(page)).toHaveValue('4');

    await drawer.getByRole('button', { name: 'Nahrát: 3' }).click();
    await expect(name(page, 1)).toHaveValue('Alpha');
    await expect(name(page, 2)).toHaveValue('');
    await expect(tableSelect(page)).toHaveValue('3');

    active = false;
    await drawer.getByRole('button', { name: 'Uvolnit: 3' }).click();
    await expect(drawer.getByRole('button', { name: 'Uvolnit: 3' })).toHaveCount(0);
    // Today's page sent `null`, which LAC refused.
    expect(tables.state.cleaned).toEqual([null]);
    await expect(groupSelect(page)).toHaveValue('');
    await expect(tableSelect(page)).toHaveValue('3');
    expect(sent.filter((request) => request.url === '/tables/3/clean')).toHaveLength(1);
});

test('Tables › the group of a table that is not listed is read, then loaded', async ({ page }) => {
    const tables = tableServer({ 3: 9 });
    await open(page, {
        answers: {
            ...tables.answers,
            '/gameGroups/9': (route) => route.fulfill({ json: group(9, 'Old party', [groupPlayer('Zoe', 1, 5)]) }),
        },
    });
    await drawerTab(page, 'Stoly').click();
    await tablesDrawer(page).getByRole('button', { name: 'Nahrát: 3' }).click();
    await expect(name(page, 5)).toHaveValue('Zoe');
    await expect(groupSelect(page)).toHaveValue('9');
    await expect(tableSelect(page)).toHaveValue('3');
});

test('Tables › a last game does not take a table others have sat down at meanwhile', async ({ page }) => {
    const tables = tableServer({});
    const game = {
        code: 'g1',
        fileNumber: 7,
        start: '2026-12-25T10:00:00+01:00',
        playerCount: 1,
        mode: { id: 1, name: 'Team Deathmatch', type: 'TEAM' },
        players: { 1: { name: 'Ann', vest: 1, color: 0, skill: 100 } },
        teams: [],
        table: { id: 2, name: '2' },
        group: null,
    };
    await open(page, { games: [game], answers: tables.answers });
    // The page was loaded with table 2 free; now another party sits there.
    tables.state.occupied[2] = 4;
    await page.getByRole('combobox', { name: 'Poslední hry' }).selectOption('g1');
    await expect(name(page, 1)).toHaveValue('Ann');
    await expect(tableSelect(page)).toHaveValue('');
    await expect(page.getByText('U stolu té hry teď sedí jiná skupina', { exact: false })).toBeVisible();
});

test('Events › a finished game gives its table a group; both lists follow it, and again after a reconnect', async ({ page }) => {
    const tables = tableServer({});
    let list = [testers()];
    const waiting: PromiseWithResolvers<string>[] = [];
    await open(page, {
        hub: true,
        answers: {
            ...tables.answers,
            '/gameGroups': (route) => route.fulfill({ json: list }),
            '/hub': async (route) => {
                const next = Promise.withResolvers<string>();
                waiting.push(next);
                const body = await next.promise;
                await route.fulfill({ contentType: 'text/event-stream', body: `retry: 50\n\n${body}` });
            },
        },
    });
    /** Answers the open subscription; the browser then connects again. */
    const push = async (body: string) => {
        await expect.poll(() => waiting.length).toBeGreaterThan(0);
        waiting.shift()!.resolve(body);
    };
    await drawerTab(page, 'Stoly').click();
    await expect(tablesDrawer(page).getByRole('button', { name: /Obsazený/ })).toHaveCount(0);

    tables.state.occupied[2] = 12;
    list = [group(12, 'Stůl 2 - 26.12.2026', [groupPlayer('Ann', 1)]), ...list];
    await push(`data: ${JSON.stringify({ type: 'game-imported', data: null, time: 1 })}\n\n`);
    await expect(tablesDrawer(page).getByRole('button', { name: /^2.*Obsazený/ })).toBeVisible();
    await expect(groupSelect(page).locator('option', { hasText: 'Stůl 2 - 26.12.2026' })).toHaveCount(1);

    // Events sent while the connection was lost are not sent again: the reconnect reads the lists.
    tables.state.occupied[3] = 4;
    await push('');
    await expect(tablesDrawer(page).getByRole('button', { name: /^3.*Obsazený/ })).toBeVisible();
});

test('Features › without groups there is no drawer of them, without tables no table select', async ({ page }) => {
    const server: Server = { props: { groups: null, tables: null } };
    await open(page, server);
    await expect(drawerTab(page, 'Připravené')).toBeVisible();
    await expect(drawerTab(page, 'Skupiny')).toHaveCount(0);
    await expect(drawerTab(page, 'Stoly')).toHaveCount(0);
    await expect(tableSelect(page)).toHaveCount(0);
    await expect(groupSelect(page)).toHaveCount(0);
});

test('English › the drawers, the detail and its messages have no Czech left', async ({ page }) => {
    const server = groupServer();
    server.state.fail = true;
    await open(page, { locale: 'en_US', answers: { ...server.answers, ...tableServer({ 3: 4 }).answers } });
    await page.getByRole('button', { name: 'Groups', exact: true }).click();
    const groups = page.getByRole('dialog', { name: 'Groups' });
    await groups.getByRole('button', { name: 'Show the group’s players' }).click();
    expect(await czech(page)).toEqual([]);
    await groups.getByRole('button', { name: 'Show the group’s detail' }).click();
    const dialog = page.getByRole('dialog', { name: 'Group detail - Testers' });
    await dialog.getByRole('checkbox', { name: 'Select all' }).check();
    await dialog.getByRole('button', { name: 'Paid', exact: true }).click();
    await expect(page.getByText('The payments of the group Testers were not saved', { exact: false })).toBeVisible();
    expect(await czech(page)).toEqual([]);
    await dialog.getByRole('button', { name: 'Close', exact: true }).click();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Tables', exact: true }).click();
    await expect(page.getByRole('dialog', { name: 'Tables' }).getByRole('button', { name: 'Free the table: 3' })).toBeVisible();
    expect(await czech(page)).toEqual([]);
});
