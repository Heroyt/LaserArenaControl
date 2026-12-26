import { expect, test, type Route } from '@playwright/test';
import { czech, name, open, type Server } from './newGamePage';

/*
 * What surrounds the form of "New game": vest status, player search, battery packs, the live panel and the idle screen,
 * on the built page with the server's answers made here.
 */
const json = (body: unknown) => (route: Route) => route.fulfill({ json: body });

const players = [
    { id: 1, nickname: 'Alpha Test', code: '9-TST01', email: 'alpha@example.invalid', rank: 350, birthday: null },
    { id: 2, nickname: 'Alphonse', code: '9-TST02', email: 'alphonse@example.invalid', rank: 120, birthday: null },
];
const packs = {
    vests: { 3: { severity: 'bad', label: 'Vesta 3', battery: true, reasons: [{ text: 'Vybitá baterie', hint: 'Nabít.' }] } },
    notice: { id: 'n1', items: [{ severity: 'bad', text: 'Vesta 3 neposlala výsledky.', hint: 'Zkontrolujte ji.' }] },
};
/** `/api/live/2` of a system whose agent has sent nothing yet. */
const idle = { system: { id: 2, name: 'Evo6' }, run: null, lastSeq: null, lostEvents: 0, dropped: 0, merged: 0, updatedAt: null, view: null };
const withPacks: Server = {
    props: { features: { control: true, preparedGames: false, gates: false, packs: true } },
    answers: { '/api/packs/2': json(packs) },
};

test('Vest status › a change is saved at once, the note a moment after typing, and the mark shows', async ({ page }) => {
    const sent = await open(page);
    await page.locator('[data-vest="2"]').getByRole('button', { name: /Stav vesty/ }).click();
    const popover = page.getByRole('dialog', { name: /2/ });
    await popover.getByText('Hratelná').click();
    await popover.getByRole('textbox').pressSequentially('Řemínek', { delay: 20 });
    await expect
        .poll(() => sent.map((request) => request.body))
        .toEqual([{ vest: { '102': { status: 'playable', info: '' } } }, { vest: { '102': { status: 'playable', info: 'Řemínek' } } }]);
});

test('Vest status › a note typed just before the page is left is sent at once', async ({ page }) => {
    const sent = await open(page);
    await page.locator('[data-vest="2"]').getByRole('button', { name: /Stav vesty/ }).click();
    await page.getByRole('dialog', { name: /2/ }).getByRole('textbox').fill('Utržený pásek');
    // A real reload cannot show it: the browser does not report a request made while it leaves.
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
    await expect.poll(() => sent.map((request) => request.body), { timeout: 500 }).toEqual([{ vest: { '102': { status: 'ok', info: 'Utržený pásek' } } }]);
});

test('Players › a suggestion picked under the name makes the row a registered player', async ({ page }) => {
    const asked: string[] = [];
    const sent = await open(page, {
        answers: {
            '/players/find': (route) => {
                asked.push(new URL(route.request().url()).searchParams.get('search')!);
                return route.fulfill({ json: players });
            },
        },
    });
    await name(page, 1).pressSequentially('Alp', { delay: 20 });
    await expect(page.getByRole('listbox').getByRole('option')).toHaveCount(2);
    // As today, the first suggestion is marked: Enter takes it, and never loads the game.
    await name(page, 1).press('Enter');
    await expect(name(page, 1)).toHaveValue('Alpha Test');
    await page.waitForTimeout(100);
    expect(asked).toEqual(['Alp']);
    expect(sent).toEqual([]);
});

test('Players › the search looks here and in LaserLiga, lists a player once, and picks into the row', async ({ page }) => {
    const sent = await open(page, {
        answers: {
            '/players/find': json([players[0]]),
            '/players/public/find': json([players[0], players[1]]),
        },
    });
    await name(page, 2).fill('Alph');
    await page.locator('[data-vest="2"]').getByRole('button', { name: /Vyhledat/ }).click();
    const dialog = page.getByRole('dialog', { name: 'Vyhledat hráče' });
    await expect(dialog.getByRole('searchbox')).toHaveValue('Alph');
    await expect(dialog.getByRole('button', { name: /9-TST/ })).toHaveCount(2);
    await dialog.getByRole('button', { name: /9-TST02/ }).click();
    await expect(dialog).toBeHidden();
    await expect(name(page, 2)).toHaveValue('Alphonse');
    expect(sent).toEqual([]);
});

test('Packs › a sign on its vest, "Charged" sends it, the notice hides until a new one', async ({ page }) => {
    const sent = await open(page, withPacks);
    const row = page.locator('[data-vest="3"]');
    await expect(row.getByText('Vybitá baterie')).toBeVisible();
    await row.getByRole('button', { name: /Vesta 3/ }).click();
    await page.getByRole('button', { name: 'Nabitá' }).click();
    await expect.poll(() => sent.map((request) => request.url)).toEqual(['/settings/packs/103/charged']);

    await page.getByRole('button', { name: 'Skrýt' }).click();
    await expect(page.locator('.app-pack-notice')).toBeHidden();
    await page.reload();
    await expect(name(page, 1)).toBeVisible();
    await expect(row.getByText('Vybitá baterie')).toBeVisible();
    await expect(page.locator('.app-pack-notice')).toBeHidden();
});

for (const [theme, locale] of [
    ['light', undefined],
    ['dark', 'uk_UA'],
] as const) {
    test(`Version › ${theme} › from 320 to 1600 px the line under the page is whole, clear of what floats over the page`, async ({ page }) => {
        await open(page, {
            theme,
            locale,
            answers: {
                '/api/agents': json({ agents: [{ system: { id: 2 }, state: 'online', agent: 'Agent A', lastSeenAt: null }] }),
                '/api/live/2': json(idle),
            },
        });
        const footer = page.locator('.staff-layout__footer');
        await expect(footer).toHaveText('Laser Arena Control next-0123abc (0123abcd)');
        await expect(page.locator('.app-live-panel__toggle')).toBeVisible();
        for (const width of [320, 390, 768, 1180, 1600]) {
            // Low enough for the drawers' tabs to reach the end of the page.
            await page.setViewportSize({ width, height: 500 });
            // Again until the page has settled at the new width and is scrolled to its end.
            await expect(async () => {
                await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
                // The words themselves, not the block: it is as wide as the window.
                const words = await footer.evaluate((element) => {
                    const range = document.createRange();
                    range.selectNodeContents(element);
                    return range.getBoundingClientRect().toJSON() as DOMRect;
                });
                expect(words.left, `${width}`).toBeGreaterThanOrEqual(0);
                expect(words.right, `${width}`).toBeLessThanOrEqual(width);
                for (const floating of ['.app-help-button', '.app-live-panel', '.app-game-drawers__dock']) {
                    const box = (await page.locator(floating).boundingBox())!;
                    const covered = box.x < words.right && box.x + box.width > words.left && box.y < words.bottom && box.y + box.height > words.top;
                    expect(covered, `${floating} at ${width}`).toBe(false);
                }
            }).toPass({ timeout: 5000 });
        }
    });
}

test('Live panel › starts folded, shows the agent and keeps its keys', async ({ page }) => {
    const sent = await open(page, {
        answers: {
            '/api/agents': json({ agents: [{ system: { id: 2 }, state: 'online', agent: 'Agent A', lastSeenAt: null }] }),
            '/api/live/2': json(idle),
        },
    });
    const toggle = page.locator('.app-live-panel__toggle');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(toggle).toContainText('Připojen');
    await toggle.press('Enter');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await page.waitForTimeout(100);
    expect(sent).toEqual([]);
});

test('Music › a card of the overview chooses its group, a card of one mode that mode', async ({ page }) => {
    await open(page);
    const overview = page.getByRole('button', { name: 'Zobrazit přehled hudebních módů' });
    const music = page.getByRole('combobox', { name: 'Hudební mód:' });
    await overview.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Rock B' }).click();
    await expect(music).toHaveValue('24');
    await overview.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Rock', exact: true }).click();
    await expect(music).toHaveValue('g-23-24');
    await overview.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Silence' }).click();
    await expect(music).toHaveValue('9');
});

for (const [status, covered] of [
    ['STANDBY', true],
    ['PLAYING', false],
] as const) {
    test(`Idle screen › with a game running it ${covered ? 'keeps away' : 'comes'} while the console is ${status}`, async ({ page }) => {
        await page.clock.install({ time: new Date('2026-01-15T14:00:00+01:00') });
        const started = new Date('2026-01-15T13:59:00+01:00').getTime() / 1000;
        await open(page, {
            status,
            answers: {
                '/api/game/loaded': json({
                    started: true,
                    ended: false,
                    finished: false,
                    startTime: started,
                    gameLength: 600,
                    game: { system: 'evo6', players: { 1: { name: 'Alpha', teamNum: 0 } } },
                }),
            },
        });
        await expect.poll(() => page.locator('.idle-screen__player').count()).toBe(1);
        await page.clock.runFor(16_000);
        await expect(page.locator('.idle-screen[data-shown]')).toHaveCount(covered ? 0 : 1);
    });
}

test('Panels › in English, nothing that happens in them is in Czech', async ({ page }) => {
    await open(page, {
        locale: 'en_US',
        props: withPacks.props,
        answers: {
            '/api/packs/2': json({ vests: {}, notice: null }),
            '/players/find': json(players),
            '/players/public/find': json([]),
            '/api/agents': json({ agents: [{ system: { id: 2 }, state: 'offline', agent: 'Agent A', lastSeenAt: null }] }),
            '/api/live/2': json(idle),
        },
    });
    await page.locator('.app-live-panel__toggle').click();
    await page.locator('[data-vest="2"]').getByRole('button', { name: /Status of vest 2/ }).click();
    expect(await czech(page)).toEqual([]);
    await page.keyboard.press('Escape');
    await page.locator('[data-vest="2"]').getByRole('button', { name: 'Find player' }).click();
    await page.getByRole('dialog').getByRole('searchbox').fill('Alp');
    await expect(page.getByRole('dialog').getByRole('button', { name: /9-TST01/ })).toBeVisible();
    expect(await czech(page)).toEqual([]);
    await page.getByRole('dialog').getByRole('button', { name: 'Close' }).click();
    await page.getByRole('button', { name: 'Show music mode overview' }).click();
    expect(await czech(page)).toEqual([]);
});
