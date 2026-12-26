/**
 * The built page "New game" in a browser with the server's answers made here (`pnpm run build` first): no PHP, no
 * database. For its specs (`NewGame*.a11y.spec.ts`).
 */
import { expect, type Page, type Route } from '@playwright/test';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';

const root = process.cwd();
export const origin = 'http://lac.test';

export type Sent = { method: string; url: string; body: unknown };

export type Status = 'STANDBY' | 'ARMED' | 'PLAYING' | 'DOWNLOAD' | 'DOWNLOADING';

export interface Server {
    /** Czech without it. */
    /** The first mode's description. */
    description?: string;
    locale?: 'en_US' | 'uk_UA' | 'fr_FR';
    theme?: 'light' | 'dark';
    /** What the console says; a change shows with the next read. */
    status?: Status;
    /** Changes of the page's props over the defaults of `props()`. */
    props?: Record<string, unknown>;
    games?: unknown[];
    /** Answers instead of the default ones, by path. */
    answers?: Record<string, (route: Route) => Promise<void> | void>;
    /** The load of the game, held until resolved. */
    holdLoad?: Promise<void>;
    /** The arena has an event hub: its updates are answered at `/hub` (`answers`). */
    hub?: boolean;
}

const COLOURS = ['#ff0000', '#00ff00', '#0000ff', '#ff00ff', '#ffff00', '#00ffff'];
const TEAMS = {
    cs_CZ: ['Červený tým', 'Zelený tým', 'Modrý tým', 'Růžový tým', 'Žlutý tým', 'Tyrkysový tým'],
    en_US: ['Red team', 'Green team', 'Blue team', 'Pink team', 'Yellow team', 'Ocean team'],
};

/** The third one was deleted. */
export const PRICES = [
    { id: 1, name: 'Dospělí', price: 120.5 },
    { id: 2, name: 'Děti', price: 90 },
    { id: 3, name: 'Stará', price: 50 },
];

/** A player of a group as `/gameGroups` lists them, with `games` played. */
export const groupPlayer = (name: string, games = 0, vest = 1, skill = 100) => ({
    asciiName: name,
    name,
    skill,
    vest,
    gameCodes: Array.from({ length: games }, (_, i) => `g${i}`),
});

/** A group as `/gameGroups` answers it: players by `asciiName`, and the payments in `meta`. */
export function group(
    id: number,
    name: string,
    players: ReturnType<typeof groupPlayer>[],
    teams: Record<string, { name: string; color: number; players: string[] }> = {},
    payment: Record<string, unknown> = {},
) {
    const byName = (list: ReturnType<typeof groupPlayer>[]) => Object.fromEntries(list.map((player) => [player.asciiName, player]));
    return {
        id,
        name,
        active: true,
        players: byName(players),
        teams: Object.fromEntries(
            Object.entries(teams).map(([key, team]) => [key, { ...team, players: byName(players.filter((p) => team.players.includes(p.name))) }]),
        ),
        meta: Object.keys(payment).length ? { payment } : [],
    };
}

export function props(server: Server = {}) {
    const locale = server.locale ?? 'cs_CZ';
    const vests = Array.from({ length: 8 }, (_, i) => ({
        id: 100 + i + 1,
        num: i + 1,
        type: i < 6 ? 'vest' : 'gun',
        status: 'ok',
        info: '',
    }));
    const all = [0, 1, 2, 3, 4, 5];
    return {
        system: 2,
        systems: [
            { id: 1, name: 'Evo5' },
            { id: 2, name: 'Evo6' },
        ],
        vests,
        teams: all.map((key) => ({ key, color: COLOURS[key], textColor: '#000000', defaultName: (TEAMS[locale] ?? TEAMS.cs_CZ)[key] })),
        modes: [
            {
                id: 1,
                name: 'Team Deathmatch',
                label: locale === 'en_US' ? 'Team deathmatch' : 'Týmový deathmatch',
                description: server.description ?? (locale === 'en_US' ? 'Two or more teams.' : 'Dva nebo více týmů.'),
                type: 'TEAM',
                teams: all,
                variations: [
                    {
                        id: 1,
                        name: 'Mines',
                        values: [
                            { suffix: '', label: 'Off' },
                            { suffix: '-BM', label: 'On' },
                        ],
                    },
                ],
                script: '',
            },
            { id: 2, name: 'Deathmatch', label: 'Deathmatch', description: '', type: 'SOLO', teams: [2], variations: [], script: '' },
            { id: 5, name: 'Barvičky', label: 'Color madness', description: '', type: 'TEAM', teams: all, variations: [], script: 'barvicky' },
            { id: 11, name: 'Gladiator', label: 'Gladiator', description: '', type: 'SOLO', teams: [1], variations: [], script: 'gladiator' },
        ],
        music: [
            { id: 9, name: 'Silence', group: null },
            { id: 23, name: 'Rock A', group: 'Rock' },
            { id: 24, name: 'Rock B', group: 'Rock' },
        ],
        musicCards: [
            { name: 'Silence', group: 'Silence', icon: null, background: null, modes: [{ id: 9, name: 'Silence' }] },
            {
                name: 'Rock',
                group: 'Rock',
                icon: null,
                background: null,
                modes: [
                    { id: 23, name: 'Rock A' },
                    { id: 24, name: 'Rock B' },
                ],
            },
        ],
        playlists: [{ id: 1, name: 'Party', musicIds: [23] }],
        groups: [{ id: 4, name: 'Testers' }],
        tables: [
            { id: 2, name: '2', groupId: null, grid: { row: 1, col: 1, width: 1, height: 1 } },
            { id: 3, name: '3', groupId: 4, grid: { row: 1, col: 2, width: 1, height: 1 } },
        ],
        gateActions: ['Show trophies'],
        priceGroups: PRICES.slice(0, 2),
        allPriceGroups: PRICES,
        printUrls: Object.fromEntries([1, 2, 3, 4, 5].map((n) => [n, `/results/last/print/${locale}/${n}/0/default`])),
        features: { control: true, preparedGames: true, gates: true, packs: false },
        game: null,
        ...server.props,
    };
}

/** A finished game as `/api/games?expand=true` answers it. */
export const finished = (code: string, fileNumber: number, start: string, players: string[]) => ({
    code,
    fileNumber,
    start,
    playerCount: players.length,
    mode: { id: 1, name: 'Team Deathmatch', type: 'TEAM' },
    players: Object.fromEntries(players.map((name, i) => [i + 1, { name, vest: i + 1, color: i % 2, skill: 100 + i, vip: false, birthday: false }])),
    teams: [
        { name: 'Sharks', color: 0 },
        { name: 'Whales', color: 1 },
    ],
});

/** The group of the default props. */
export const testers = () => group(4, 'Testers', [groupPlayer('Alpha', 2, 1, 300), groupPlayer('Beta', 1, 2, 200)]);

/** Serves the page and its endpoints; returns what the page sent (every request that changes something). */
export async function open(page: Page, server: Server = {}, address = '/'): Promise<Sent[]> {
    const manifest = JSON.parse(readFileSync(path.join(root, 'dist/vite/.vite/manifest.json'), 'utf8')) as Record<string, { file: string }>;
    const locale = server.locale ?? 'cs_CZ';
    const sent: Sent[] = [];
    server.status ??= 'STANDBY';
    const data = (url: URL) => ({
        component: 'NewGame',
        url: url.pathname + url.search,
        version: '1',
        props: {
            ...props(server),
            errors: {},
            shell: {
                appName: 'LAC',
                version: 'next-0123abc (0123abcd)',
                locale,
                theme: server.theme ?? 'light',
                languages: [{ id: 'cs_CZ', country: 'Czech Republic', flag: '/assets/flags/Czech%20Republic.png', current: true }],
                menu: [],
                notices: [],
                eventsUrl: server.hub ? '/hub' : '',
                timer: { offset: 0, idleShowAfter: 30 },
            },
        },
    });
    const html = (url: URL) => `<!DOCTYPE html><html lang="${locale.replace('_', '-')}" data-theme="${server.theme ?? 'light'}"><head>
        <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="${server.theme ?? 'light'}">
        <title data-inertia="">LAC</title><link rel="stylesheet" href="/dist/fontawesome.css">
        ${existsSync(path.join(root, 'dist/theme.css')) ? '<link rel="stylesheet" href="/dist/theme.css">' : ''}<link rel="stylesheet" href="/dist/vite/${manifest['assets/css/app.css']!.file}"></head><body>
        <div id="app-announcer" class="visually-hidden" role="status" aria-atomic="false"></div>
        <script data-page="app" type="application/json">${JSON.stringify(data(url)).replaceAll('<', '\\u003C')}</script><div id="app"></div>
        <script type="module" src="/dist/vite/${manifest['assets/js/app.ts']!.file}"></script></body></html>`;

    await page.route(`${origin}/**`, async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        const method = request.method();
        if (url.pathname.startsWith('/dist/') || url.pathname.startsWith('/assets/')) {
            if (url.pathname.endsWith('service-worker.js')) return route.fulfill({ status: 404, body: '' });
            return route.fulfill({ path: path.join(root, decodeURIComponent(url.pathname)) });
        }
        if (method !== 'GET') sent.push({ method, url: url.pathname, body: request.postDataJSON() });
        const answer = server.answers?.[url.pathname];
        if (answer) return answer(route);
        if (url.pathname === '/') {
            if (request.headers()['x-inertia']) return route.fulfill({ json: data(url), headers: { 'X-Inertia': 'true' } });
            return route.fulfill({ contentType: 'text/html', body: html(url) });
        }
        if (url.pathname.startsWith('/control/status/')) return route.fulfill({ json: { message: 'Success', values: { status: server.status } } });
        if (url.pathname.startsWith('/control/')) return route.fulfill({ json: { message: 'Success' } });
        if (url.pathname === '/api/games') return route.fulfill({ json: server.games ?? [] });
        if (url.pathname === '/gameGroups' && method === 'GET') return route.fulfill({ json: [testers()] });
        if (url.pathname === '/gameGroups/4' && method === 'GET') return route.fulfill({ json: testers() });
        if (url.pathname === '/tables') {
            const tables = data(url).props.tables ?? [];
            const answer = tables.map(({ id, name, grid, groupId }) => ({ id, name, grid, group: groupId === null ? null : { id: groupId } }));
            return route.fulfill({ json: { tables: answer } });
        }
        if (url.pathname === '/api/game/loaded') return route.fulfill({ status: 404, json: { title: 'No game found' } });
        if (url.pathname.startsWith('/api/game/load/')) {
            await server.holdLoad;
            return route.fulfill({ json: { message: 'Success', values: { mode: '01-T-DM', group: null, groupName: null } } });
        }
        if (url.pathname.startsWith('/results/last/print/')) return route.fulfill({ contentType: 'text/html', body: '<p>print</p>' });
        if (method === 'POST') return route.fulfill({ json: { message: 'Success', status: 'ok' } });
        return route.fulfill({ status: 404, json: { title: 'Not found' } });
    });
    await page.goto(origin + address);
    await expect(name(page, 1)).toBeVisible();
    return sent;
}

/** The name field of a vest's row. */
export const name = (page: Page, vest: number) => page.locator(`[data-vest="${vest}"] input[role="combobox"]`);

/** The Czech sources of the catalog that another language writes differently: none may show on a page in that language. */
export async function czech(page: Page, locale = 'en_US'): Promise<string[]> {
    const po = readFileSync(path.join(root, `texts/languages/${locale}/LC_MESSAGES/vue.po`), 'utf8');
    const sources = [...po.matchAll(/^msgid "(.+)"\nmsgstr "(.+)"$/gm)]
        .filter(([, source, text]) => source !== text && source!.length >= 4 && !source!.includes('%{'))
        .map(([, source]) => new RegExp(`(?<!\\p{L})${source!.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?!\\p{L})`, 'u'));
    expect(sources.length).toBeGreaterThan(100);
    // What is read and what is heard: the text, the names of controls, the live regions.
    const all = await page.evaluate(() =>
        [
            document.title,
            document.body.textContent ?? '',
            ...[...document.querySelectorAll('[aria-label], [title], [placeholder]')].flatMap((element) => [
                element.getAttribute('aria-label') ?? '',
                element.getAttribute('title') ?? '',
                element.getAttribute('placeholder') ?? '',
            ]),
        ].join('\n'),
    );
    return sources.filter((source) => source.test(all)).map((source) => source.source);
}
