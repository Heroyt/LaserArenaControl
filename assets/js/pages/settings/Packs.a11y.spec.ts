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
async function serve(page: Page, game: object | null = null, idleShowAfter = 30) {
    const manifest = JSON.parse(readFileSync(path.join(root, 'dist/vite/.vite/manifest.json'), 'utf8')) as Record<string, { file: string }>;
    const sent: { url: string; body: unknown }[] = [];
    const rows = [pack(1), pack(2)];
    const data = () => ({
        component: 'settings/Packs',
        url: '/settings/packs',
        version: '1',
        props: {
            systems: [{ id: 1, name: 'Evo' }],
            system: 1,
            rows,
            contacts: false,
            contactsReadAt: null,
            thresholds: { charge: 7, empty: null, console: 4 },
            today: '2026-01-15',
            errors: {},
            shell: {
                appName: 'LAC',
                locale: 'cs_CZ',
                theme: 'light',
                languages: [{ id: 'cs_CZ', country: 'Czech Republic', flag: '/assets/flags/Czech%20Republic.png', current: true }],
                menu: [],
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
        if (request.method() === 'POST') {
            const body = request.postDataJSON() as { vest?: Record<string, { status: Status }> } | null;
            sent.push({ url: url.pathname, body });
            for (const [id, change] of Object.entries(body?.vest ?? {})) {
                const index = rows.findIndex((row) => row.id === Number(id));
                rows[index] = pack(rows[index]!.num, change.status);
            }
            return route.fulfill({ json: { success: true, errors: [] } });
        }
        if (url.pathname === '/settings/packs') {
            if (request.headers()['x-inertia']) return route.fulfill({ json: data(), headers: { 'X-Inertia': 'true' } });
            return route.fulfill({ contentType: 'text/html', body: html });
        }
        return route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${origin}/settings/packs`);
    await expect(page.getByRole('heading', { name: 'Stav vest', level: 1 })).toBeVisible();
    return sent;
}

test('Stav vest › a manual state is saved at once and "Vrátit" puts the last one back', async ({ page }) => {
    const sent = await serve(page);
    const state = page.getByRole('combobox', { name: 'Ruční stav 2' });
    await state.selectOption('broken');
    await expect(page.getByText('Vesta 2: nový stav je uložený.')).toBeVisible();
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
