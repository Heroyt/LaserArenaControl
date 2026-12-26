import { expect, test, type Route } from '@playwright/test';
import { czech, name, open } from './newGamePage';

/*
 * The side panels of "New game" on the built page with the server's answers made here. What the server stores is
 * tests/Integration/PreparedGamesContractTest.php.
 */
const json = (body: unknown) => (route: Route) => route.fulfill({ json: body });

/** As `GET /prepared` lists a game saved from the page, every field of the form in it. */
const stored = (id: number, type: string) => ({
    id_game: id,
    type,
    datetime: '2026-01-15T14:00:00+01:00',
    active: true,
    data: {
        playerCount: 2,
        mode: { id: 1, name: 'Týmový deathmatch', type: 'TEAM', variations: { 1: '-BM' } },
        music: { id: 24 },
        playlist: null,
        hideResults: true,
        players: {
            3: { name: 'Carol', vest: 3, teamNum: 2, color: 2, vip: true, birthday: true, skill: 3, code: '' },
            4: { name: 'Dave', vest: 4, teamNum: 4, color: 4, vip: false, birthday: false, skill: 2, code: '' },
        },
        teams: { 2: { name: 'Sharks', color: 2, playerCount: 1 } },
        table: { id: 2, name: '2' },
    },
});

test('Prepared › the list is read when the drawer opens, and a card fills the form with all it holds', async ({ page }) => {
    let reads = 0;
    const sent = await open(page, {
        answers: {
            '/prepared': (route) => {
                if (route.request().method() === 'GET') reads++;
                return route.fulfill({ json: [stored(7, 'user-local')] });
            },
        },
    });
    expect(reads).toBe(0);
    await page.getByRole('button', { name: 'Připravené' }).click();
    const drawer = page.getByRole('dialog', { name: 'Připravené hry' });
    await expect(drawer.getByText('Carol')).toBeVisible();
    await drawer.getByRole('button', { name: 'Nahrát', exact: true }).click();
    await expect(drawer).toBeHidden();
    await expect(name(page, 3)).toHaveValue('Carol');
    await expect(page.getByRole('switch', { name: 'Skrýt výsledky na výsledkové tabuli' })).toBeChecked();
    await expect(page.getByRole('combobox', { name: 'Stůl' })).toHaveValue('2');

    await page.getByRole('button', { name: 'Připravit hru' }).click();
    await expect.poll(() => sent.map((request) => request.url)).toEqual(['/prepared']);
    const body = sent[0]!.body as { system: number; players: Record<string, unknown>; hideResults: boolean; table: unknown };
    expect(body.system).toBe(2);
    expect(body.hideResults).toBe(true);
    expect(body.table).toEqual({ id: 2, name: '2' });
    expect(body.players['3']).toMatchObject({ name: 'Carol', vip: true, birthday: true, skill: 3, teamNum: 2 });
});

test('Prepared › one is deleted at once, all only after a confirmation', async ({ page }) => {
    let games = [stored(7, 'prepared'), stored(8, 'loaded')];
    const sent = await open(page, {
        answers: {
            '/prepared': (route) => {
                if (route.request().method() === 'DELETE') games = [];
                return route.fulfill({ json: route.request().method() === 'GET' ? games : { status: 'ok' } });
            },
            '/prepared/7/delete': (route) => {
                games = games.filter((game) => game.id_game !== 7);
                return route.fulfill({ json: { message: 'Success' } });
            },
        },
    });
    await page.getByRole('button', { name: 'Připravené' }).click();
    const drawer = page.getByRole('dialog', { name: 'Připravené hry' });
    await drawer.getByRole('button', { name: 'Smazat', exact: true }).first().click();
    await expect.poll(() => sent.map((request) => `${request.method} ${request.url}`)).toEqual(['POST /prepared/7/delete']);

    await drawer.getByRole('button', { name: 'Smazat vše' }).click();
    await page.getByRole('dialog', { name: 'Smazat všechny připravené hry?' }).getByRole('button', { name: 'Smazat vše' }).click();
    await expect.poll(() => sent.map((request) => `${request.method} ${request.url}`)).toEqual(['POST /prepared/7/delete', 'DELETE /prepared']);
});

test('Drawers › in English, nothing that happens in them is in Czech', async ({ page }) => {
    await open(page, {
        locale: 'en_US',
        answers: { '/prepared': json([{ ...stored(7, 'user-public'), data: { ...stored(7, 'user-public').data, mode: { id: 1, name: 'Team deathmatch' } } }]) },
    });
    await page.getByRole('button', { name: 'Prepared', exact: true }).click();
    await expect(page.getByRole('dialog').getByText('Carol')).toBeVisible();
    expect(await czech(page)).toEqual([]);
});
