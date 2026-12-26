import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';

/*
 * The page "Stav vest" in a browser, as built (`pnpm run build` first), with the server's answers made here: no PHP, no
 * database. The data and saving on the server are tests/Integration/PackHealthTest.php.
 */
const root = process.cwd();
const origin = 'http://lac.test';

type Status = 'ok' | 'playable' | 'broken';

const pack = (num: number, status: Status = 'ok') => ({
    id: 100 + num,
    num,
    type: 'vest',
    severity: status === 'broken' ? 'out' : status === 'playable' ? 'playable' : 'ok',
    severityLabel: status === 'broken' ? 'Mimo provoz' : status === 'playable' ? '' : 'V pořádku',
    reasons: [],
    info: status === 'ok' ? '' : 'Uvolněný řemínek',
    status,
    level: 8,
    empty: false,
    history: [8],
    lost: 0,
    dropouts: 0,
    lastContact: null,
    repair: null,
    service: [],
    chargeable: false,
});

/** Serves the page and its endpoints; returns what the page sent. */
/** What a test can make the mocked server do: hold the reloads and saves back, refuse a state. */
type Server = { holdReload?: Promise<void>; holdPost?: Promise<void>; refuse?: Status; locale?: 'en_US'; rows?: ReturnType<typeof pack>[]; menu?: string[] };

async function serve(page: Page, game: object | null = null, idleShowAfter = 30, server: Server = {}) {
    const manifest = JSON.parse(readFileSync(path.join(root, 'dist/vite/.vite/manifest.json'), 'utf8')) as Record<string, { file: string }>;
    const sent: { url: string; body: unknown }[] = [];
    const rows = server.rows ?? [pack(1), pack(2)];
    const data = () => ({
        component: 'settings/Packs',
        url: '/settings/packs',
        version: '1',
        props: {
            systems: [{ id: 1, name: 'Evo' }],
            system: 1,
            // The labels the server writes, in the request's language.
            rows: server.locale ? rows.map((row) => ({ ...row, severityLabel: row.severityLabel && { ok: 'OK', out: 'Out of service' }[row.severity] })) : rows,
            contacts: false,
            contactsReadAt: null,
            thresholds: { charge: 7, empty: null, console: 4 },
            today: '2026-01-15',
            errors: {},
            shell: {
                appName: 'LAC',
                version: 'next-0123abc (0123abcd)',
                locale: server.locale ?? 'cs_CZ',
                theme: 'light',
                languages: [{ id: 'cs_CZ', country: 'Czech Republic', flag: '/assets/flags/Czech%20Republic.png', current: true }],
                menu: [
                    ...(server.menu ?? []).map((name) => ({ name, url: `/${name}`, icon: '', active: false, restart: false, children: [] })),
                    { name: 'Restart', url: '/restart', icon: '', active: false, restart: true, children: [] },
                ],
                notices: [],
                eventsUrl: '',
                timer: { offset: 0, idleShowAfter },
            },
        },
    });
    const html = `<!DOCTYPE html><html lang="cs-CZ" data-theme="light"><head><meta charset="UTF-8"><meta name="color-scheme" content="light">
        <link rel="stylesheet" href="/dist/vite/${manifest['assets/css/app.css']!.file}"></head><body>
        <script data-page="app" type="application/json">${JSON.stringify(data()).replaceAll('<', '\\u003C')}</script><div id="app"></div>
        <script type="module" src="/dist/vite/${manifest['assets/js/app.ts']!.file}"></script></body></html>`;

    await page.route(`${origin}/**`, async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.pathname.startsWith('/dist/vite/') && !url.pathname.endsWith('service-worker.js')) {
            return route.fulfill({ path: path.join(root, decodeURIComponent(url.pathname)) });
        }
        if (url.pathname.startsWith('/assets/')) return route.fulfill({ path: path.join(root, decodeURIComponent(url.pathname)) });
        if (url.pathname === '/api/game/loaded') {
            return game ? route.fulfill({ json: game }) : route.fulfill({ status: 404, json: {} });
        }
        if (url.pathname === '/restart') {
            sent.push({ url: url.pathname, body: null });
            await server.holdPost;
            return route.fulfill({ contentType: 'text/plain', body: 'Restarting...' });
        }
        if (request.method() === 'POST') {
            const body = request.postDataJSON() as { vest?: Record<string, { status: Status }> } | null;
            sent.push({ url: url.pathname, body });
            await server.holdPost;
            if (Object.values(body?.vest ?? {}).some((change) => change.status === server.refuse)) {
                return route.fulfill({ status: 400, json: { success: false, errors: ['Nejde uložit.'] } });
            }
            for (const [id, change] of Object.entries(body?.vest ?? {})) {
                const index = rows.findIndex((row) => row.id === Number(id));
                rows[index] = pack(rows[index]!.num, change.status);
            }
            return route.fulfill({ json: { success: true, errors: [] } });
        }
        if (url.pathname === '/settings/packs') {
            if (request.headers()['x-inertia']) {
                await server.holdReload;
                return route.fulfill({ json: data(), headers: { 'X-Inertia': 'true' } });
            }
            return route.fulfill({ contentType: 'text/html', body: html });
        }
        return route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${origin}/settings/packs`);
    await expect(page.getByRole('heading', { name: server.locale ? 'Vest status' : 'Stav vest', level: 1 })).toBeVisible();
    return sent;
}

test('Stav vest › the running version stands under the page', async ({ page }) => {
    await serve(page);
    await expect(page.locator('.staff-layout__footer')).toHaveText('Laser Arena Control next-0123abc (0123abcd)');
});

test('Stav vest › a manual state is saved at once and "Vrátit" puts the last one back', async ({ page }) => {
    const sent = await serve(page);
    const state = page.getByRole('combobox', { name: 'Ruční stav 2' });
    await state.selectOption('broken');
    await expect(page.locator('.app-toast').getByText('Vesta 2: nový stav je uložený.')).toBeVisible();
    await expect(page.getByText('1 × Mimo provoz')).toBeVisible();
    await page.getByRole('button', { name: 'Vrátit' }).click();
    await expect(state).toHaveValue('ok');
    await expect(page.getByText('1 × Mimo provoz')).toBeHidden();
    expect(sent).toEqual([
        { url: '/settings/vests', body: { vest: { '102': { status: 'broken' } } } },
        { url: '/settings/vests', body: { vest: { '102': { status: 'ok' } } } },
    ]);
});

test('Stav vest › a repair and the battery levels are sent as filled in', async ({ page }) => {
    const sent = await serve(page);
    await page.getByRole('row', { name: /2/ }).getByRole('button', { name: 'Opraveno' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByText('Senzory').click();
    await dialog.getByLabel('Poznámka').fill('Kabel u pravého ramene');
    await dialog.getByRole('button', { name: 'Uložit' }).click();
    await expect(dialog).toBeHidden();

    await page.getByLabel('Nabít před hrou při úrovni nejvýše').fill('6');
    await page.getByLabel('Vybitá při úrovni nejvýše').fill('2');
    await page.getByRole('button', { name: 'Uložit' }).click();
    await expect.poll(() => sent.length).toBe(2);
    expect(sent).toEqual([
        { url: '/settings/packs/102/repaired', body: { parts: ['sensors'], at: '2026-01-15', note: 'Kabel u pravého ramene' } },
        { url: '/settings/packs/levels', body: { charge: 6, empty: 2 } },
    ]);
});

test('Stav vest › the theme is switched and kept in the cookie the Latte pages read', async ({ page, context }) => {
    await serve(page);
    await page.getByRole('button', { name: 'Přepnout na tmavý režim' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    expect((await context.cookies()).find((cookie) => cookie.name === 'mode')?.value).toBe('dark');
});

test('Stav vest › with a game running and nobody at the page, the idle screen comes; a key takes it away', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-01-15T12:00:00') });
    const start = new Date('2026-01-15T12:00:00').getTime() / 1000;
    await serve(page, {
        started: true,
        ended: false,
        finished: false,
        startTime: start,
        gameLength: 600,
        game: { system: 'evo5', players: { '1': { name: 'Alpha', teamNum: 0 } } },
    });
    const screen = page.locator('.idle-screen');
    await expect(screen).not.toHaveAttribute('data-shown');
    await page.clock.runFor(16_000);
    await expect(screen).toHaveAttribute('data-shown', 'true');
    await expect(screen.getByText('Alpha')).toBeVisible();
    await expect(screen.getByText(/^0?9:[0-9]{2}$/)).toBeVisible();
    await page.keyboard.press('Shift');
    await expect(screen).not.toHaveAttribute('data-shown');
});

test('Stav vest › every manual state shows in its row and the summary, there, back and with "Vrátit"', async ({ page }) => {
    await serve(page);
    const row = page.getByRole('row').filter({ has: page.getByRole('combobox', { name: 'Ruční stav 2' }) });
    const state = row.getByRole('combobox');
    const shows = async (status: Status) => {
        const badge = { ok: 'V pořádku', playable: 'Hratelná', broken: 'Mimo provoz' }[status];
        await expect(state).toHaveValue(status);
        await expect(row.locator('.app-badge')).toHaveText(badge);
        await expect(row).toHaveAttribute('data-severity', { ok: 'ok', playable: 'playable', broken: 'out' }[status]);
        await expect(row.getByText('Ručně označená jako hratelná.')).toHaveCount(status === 'playable' ? 1 : 0);
        await expect(row.getByText('Uvolněný řemínek')).toHaveCount(status === 'ok' ? 0 : 1);
        await expect(page.locator('.packs-page__summary')).toContainText(`${status === 'ok' ? 2 : 1} × ${badge}`);
    };
    for (const [from, to] of [
        ['ok', 'playable'],
        ['playable', 'broken'],
        ['broken', 'playable'],
        ['playable', 'ok'],
        ['ok', 'broken'],
        ['broken', 'ok'],
    ] as const) {
        await state.selectOption(to);
        await shows(to);
        await page.getByRole('button', { name: 'Vrátit' }).click();
        await shows(from);
        await state.selectOption(to);
        await shows(to);
    }
});

const running = (start: number, length: number) => ({
    started: true,
    ended: false,
    finished: false,
    startTime: start,
    gameLength: length,
    game: { system: 'evo5', players: { '1': { name: 'Alpha', teamNum: 0 } } },
});

// The Latte header's rule: the clock from 30 minutes left, staying at 00:00; the idle screen has its own setting.
test('Stav vest › the header clock keeps its own rule, not the idle screen setting', async ({ page }) => {
    const start = new Date('2026-01-15T12:00:00').getTime() / 1000;
    await page.clock.install({ time: new Date('2026-01-15T12:00:00') });
    await serve(page, running(start, 600), 5);
    const header = page.locator('header').getByRole('timer');
    await expect(header).toHaveText(/^(10:00|09:[45]\d)$/);
    await page.clock.runFor(16_000);
    // Five minutes not reached: the idle screen has no clock yet.
    await expect(page.locator('.idle-screen')).toHaveAttribute('data-shown', 'true');
    await expect(page.locator('.idle-screen .app-game-timer')).toHaveCount(0);
    await page.clock.fastForward('10:00');
    await expect(header).toHaveText('00:00');
    await expect(page.locator('.idle-screen .app-game-timer')).toHaveText('00:00');
});

test('Stav vest › no header clock while more than half an hour is left', async ({ page }) => {
    const start = new Date('2026-01-15T12:00:00').getTime() / 1000;
    await page.clock.install({ time: new Date('2026-01-15T12:00:00') });
    await serve(page, running(start, 40 * 60), 60);
    await page.clock.runFor(1_000);
    await expect(page.locator('header').getByRole('timer')).toHaveCount(0);
});

const stateOf = (page: Page, num: number) => page.getByRole('combobox', { name: `Ruční stav ${num}` });
const undo = (page: Page) => page.getByRole('button', { name: 'Vrátit' });

test('Stav vest › after two quick changes "Vrátit" leads to the state before the last one', async ({ page }) => {
    let release = () => {};
    const server: Server = {};
    const sent = await serve(page, null, 30, server);
    server.holdReload = new Promise((resolve) => (release = resolve));
    const state = stateOf(page, 2);
    await state.selectOption('playable');
    // The overview has not come back yet: the row already shows what was chosen.
    await expect(state).toHaveValue('playable');
    await state.selectOption('broken');
    await expect.poll(() => sent.length).toBe(2);
    await undo(page).click();
    await expect.poll(() => sent.length).toBe(3);
    expect(sent[2]!.body).toEqual({ vest: { '102': { status: 'playable' } } });
    release();
    await expect(state).toHaveValue('playable');
});

test('Stav vest › a refused change keeps "Vrátit" of the one before, a refused undo can be tried again', async ({ page }) => {
    const server: Server = {};
    const sent = await serve(page, null, 30, server);
    const state = stateOf(page, 2);
    await state.selectOption('playable');
    await expect(undo(page)).toBeVisible();

    server.refuse = 'broken';
    await state.selectOption('broken');
    await expect(page.locator('.app-toast').getByText('Stav vesty se nepodařilo uložit.')).toBeVisible();
    await expect(state).toHaveValue('playable');

    server.refuse = 'ok';
    await undo(page).click();
    await expect.poll(() => sent.length).toBe(3);
    await expect(undo(page)).toBeVisible();
    server.refuse = undefined;
    await undo(page).click();
    await expect(state).toHaveValue('ok');
    expect(sent.at(-1)!.body).toEqual({ vest: { '102': { status: 'ok' } } });
});

test('Stav vest › the idle screen comes after a dialog that closed without anyone touching it', async ({ page }) => {
    await page.clock.install({ time: new Date('2026-01-15T12:00:00') });
    await serve(page, running(new Date('2026-01-15T12:00:00').getTime() / 1000, 600));
    await page.getByRole('row').filter({ has: stateOf(page, 2) }).getByRole('button', { name: 'Opraveno' }).click();
    await page.clock.runFor(16_000);
    await expect(page.locator('.idle-screen')).not.toHaveAttribute('data-shown');
    // As after a slow save: closed by the page, not by a person.
    await page.evaluate(() => document.querySelector('dialog')!.close());
    await page.clock.runFor(16_000);
    await expect(page.locator('.idle-screen')).toHaveAttribute('data-shown', 'true');
});

test('Stav vest › a theme cookie left on a narrower path does not win over the switch', async ({ page, context }) => {
    await context.addCookies([{ name: 'mode', value: 'light', domain: 'lac.test', path: '/settings' }]);
    await serve(page);
    await page.getByRole('button', { name: 'Přepnout na tmavý režim' }).click();
    const cookies = await context.cookies(`${origin}/settings/packs`);
    expect(cookies.filter((cookie) => cookie.name === 'mode').map((cookie) => cookie.value)).toEqual(['dark']);
});

test('Stav vest › in forced colours the logo, the way home, stays visible', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'forced colours are a Windows mode');
    await page.emulateMedia({ forcedColors: 'active' });
    await page.setViewportSize({ width: 834, height: 1112 });
    await serve(page);
    const color = (selector: string) => page.locator(selector).evaluate((element) => getComputedStyle(element).backgroundColor);
    expect(await color('.app-nav-bar__logo')).not.toBe(await color('.app-nav-bar'));
});

/** The Czech sources of the catalog that another language writes differently: none may show on a page in that language. */
function czechSources(locale: string): RegExp[] {
    const po = readFileSync(path.join(root, `texts/languages/${locale}/LC_MESSAGES/vue.po`), 'utf8');
    return [...po.matchAll(/^msgid "(.+)"\nmsgstr "(.+)"$/gm)]
        .filter(([, source, text]) => source !== text && source!.length >= 4 && !source!.includes('%{'))
        .map(([, source]) => new RegExp(`(?<!\\p{L})${source!.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?!\\p{L})`, 'u'));
}

test('Stav vest › in English, nothing that happens after the first rendering is in Czech', async ({ page }) => {
    const server: Server = { locale: 'en_US' };
    const sent = await serve(page, null, 30, server);
    const sources = czechSources('en_US');
    expect(sources.length).toBeGreaterThan(50);
    // What is read and what is heard: the text, the names of controls, the live regions.
    const czech = async () => {
        const all = await page.evaluate(() =>
            [
                document.title,
                document.body.textContent ?? '',
                ...[...document.querySelectorAll('[aria-label], [title]')].flatMap((element) => [
                    element.getAttribute('aria-label') ?? '',
                    element.getAttribute('title') ?? '',
                ]),
            ].join('\n'),
        );
        return sources.filter((source) => source.test(all)).map((source) => source.source);
    };
    const state = page.getByRole('combobox', { name: 'Manual status 2' });
    expect(await czech()).toEqual([]);

    await state.selectOption('playable');
    await expect(page.locator('.app-toast').getByText('the new status is saved')).toBeVisible();
    await expect(page.locator('.packs-page__summary')).toContainText('1 × Playable');
    expect(await czech()).toEqual([]);

    server.refuse = 'broken';
    await state.selectOption('broken');
    await expect(page.locator('.app-toast[data-tone="error"]')).toBeVisible();
    expect(await czech()).toEqual([]);

    server.refuse = undefined;
    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(state).toHaveValue('ok');
    expect(await czech()).toEqual([]);

    await page.getByRole('button', { name: 'Switch to dark mode' }).click();
    await expect(page.getByRole('button', { name: 'Switch to light mode' })).toBeVisible();
    await page.getByRole('row').filter({ has: state }).getByRole('button', { name: 'Repaired' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect.poll(() => sent.length).toBe(4);
    await page.locator('header').getByRole('link', { name: 'Restart' }).click();
    await expect(page.locator('.app-toast').getByText('System is restarting')).toBeVisible();
    expect(await czech()).toEqual([]);
});

test('Stav vest › the summary runs worst first, and a narrow screen folds only a row with nothing to say', async ({ page }) => {
    await page.setViewportSize({ width: 834, height: 1112 });
    const repaired = { ...pack(2), repair: { date: '2. 1. 2026', parts: 'Kabel / nabíjení', note: 'Nový kabel' } };
    const check = { ...pack(3), severity: 'check', severityLabel: 'Zkontrolovat' };
    await serve(page, null, 30, { rows: [check, pack(1), repaired] });
    await expect(page.locator('.packs-page__summary .app-badge')).toHaveText(['1 × Zkontrolovat', '2 × V pořádku']);
    const row = (num: number) => page.getByRole('row').filter({ has: page.getByRole('combobox', { name: `Ruční stav ${num}` }) });
    // Folded: only the number, the state and the actions stay.
    await expect(row(1).getByText('Poslední kontakt').or(row(1).getByText('Neposlané výsledky (30 dní)'))).toBeHidden();
    await expect(row(2).getByText('Nový kabel')).toBeVisible();
});

// The Latte page blocks itself with its loader while the service restarts.
test('Stav vest › a second click on a restart that has not answered posts nothing', async ({ page }) => {
    let answer = () => {};
    const sent = await serve(page, null, 30, { holdPost: new Promise<void>((resolve) => (answer = resolve)) });
    const restart = page.locator('header').getByRole('link', { name: 'Restart' });
    await restart.click();
    await restart.click();
    answer();
    await expect(page.locator('.app-toast').getByText('Systém se restartuje')).toBeVisible();
    expect(sent.filter(({ url }) => url === '/restart')).toHaveLength(1);
});

// `.fixed-top` on the Latte pages: the clock stays in sight. The header is as high as its content (one line or two), and the
// table's headings stay right under it.
test('Stav vest › the header stays at the top, and neither it nor the headings cover what the keyboard focuses', async ({ page }) => {
    await page.setViewportSize({ width: 1365, height: 700 });
    await serve(page, null, 30, {
        rows: Array.from({ length: 30 }, (_, index) => pack(index + 1)),
        menu: ['Nová hra', 'Výsledky odehraných her', 'Turnaje a dlouhodobé ligy', 'Rezervace drah', 'Statistiky hráčů', 'Tisk výsledků', 'Nastavení'],
    });
    const heights: number[] = [];
    for (const width of [1365, 1600, 834]) {
        await page.setViewportSize({ width, height: 700 });
        // WebKit applies the new width's media queries with its next rendering. Scrolled before that, the column names
        // still wrap to two lines; when they unwrap above the view, scroll anchoring moves scrollY to hold the rows still.
        await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
        await page.evaluate(() => window.scrollTo(0, 900));
        await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(900);
        const header = page.locator('header');
        await expect(header).toBeInViewport({ ratio: 1 });
        heights.push((await header.boundingBox())!.height);
        // Narrow, the rows are cards without headings.
        if (width > 900) {
            await expect
                .poll(() =>
                    page.evaluate(
                        () => document.querySelector('thead th')!.getBoundingClientRect().top - document.querySelector('header')!.getBoundingClientRect().bottom,
                    ),
                )
                .toBeCloseTo(0, 0);
        }
        // Backwards from the last row, every control comes into view from above: under both, never behind.
        await page.getByRole('button', { name: 'Opraveno' }).last().focus();
        for (let step = 0; step < 70; step++) {
            await page.keyboard.press('Shift+Tab');
            const covered = await page.evaluate(() => {
                const focused = document.activeElement!;
                if (!focused.closest('tbody')) return null;
                const head = document.querySelector('thead')!.getBoundingClientRect();
                const limit = Math.max(document.querySelector('header')!.getBoundingClientRect().bottom, head.height ? head.bottom : 0);
                return Math.max(0, Math.round(limit - focused.getBoundingClientRect().top));
            });
            if (covered === null) break;
            expect(covered, `${width}px, step ${step}`).toBe(0);
        }
    }
    expect(heights[0]).toBeGreaterThan(heights[1]!);
});

