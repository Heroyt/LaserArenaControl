import { expect, test } from '@playwright/test';
import { czech, finished, name, open, origin } from './newGamePage';

/*
 * The page "New game" as built, with the server's answers made in newGamePage.ts. The server's side is
 * tests/Integration/NewGamePageTest.php; the form's logic is assets/js/game-form.
 */
type Body = { player: Record<string, Record<string, string>>; 'game-mode': string; action: string };

const named = async (page: Parameters<typeof name>[0]) => {
    await name(page, 1).fill('Alpha');
    await name(page, 2).fill('Bravo');
    // Vest 1 red, vest 2 blue.
    await name(page, 1).press('Control+Digit1');
    await name(page, 2).press('Control+Digit3');
};
const urls = (sent: { url: string }[]) => sent.map((request) => request.url);

test('New game › in a mode without teams the vest of a named player has the colour, an empty one none', async ({ page }) => {
    await open(page);
    const vest = (num: number) => page.locator(`[data-vest="${num}"] .app-vest-number`);
    await name(page, 1).fill('Alpha');
    await page.getByLabel('Herní mód').selectOption('2');
    await expect(vest(1)).toHaveAttribute('data-team', '2');
    await expect(vest(2)).not.toHaveAttribute('data-team');
    await expect(page.locator('.app-team-picker')).toHaveCount(0);
    await name(page, 2).fill('Bravo');
    await expect(vest(2)).toHaveAttribute('data-team', '2');
    await name(page, 1).fill('');
    await expect(vest(1)).not.toHaveAttribute('data-team');
});

test('New game › Load sends the form and then loads the console', async ({ page }) => {
    const sent = await open(page);
    await named(page);
    await page.getByRole('button', { name: 'Nahrát hru' }).click();
    await expect.poll(() => urls(sent)).toContain('/control/loadSafe/2');
    const load = sent.find((request) => request.url === '/api/game/load/2')!.body as Body;
    expect(load.action).toBe('load');
    expect(load['game-mode']).toBe('1');
    expect(load.player['1']).toMatchObject({ name: 'Alpha', team: '0', skill: '1', vip: '0', birthday: '0' });
    expect(load.player['2']).toMatchObject({ name: 'Bravo', team: '2' });
    expect(load.player['3']!.name).toBe('');
    expect(sent.find((request) => request.url === '/control/loadSafe/2')!.body).toEqual({ mode: '01-T-DM' });
    // Kept as "last loaded".
    expect(urls(sent)).toContain('/prepared/loaded');
});

test('New game › Start from standby checks the form first and then loads and starts', async ({ page }) => {
    const sent = await open(page);
    const start = page.getByRole('button', { name: 'Spustit hru' });
    await start.click();
    await expect(page.getByText('Vyplňte alespoň dva hráče.')).toBeVisible();
    expect(urls(sent)).toEqual([]);

    await named(page);
    await start.click();
    await expect.poll(() => urls(sent)).toContain('/control/startSafe/2');
    expect(sent.find((request) => request.url === '/control/startSafe/2')!.body).toEqual({ mode: '01-T-DM' });
});

test('New game › Start of an armed console sends no form; Stop asks the status first', async ({ page }) => {
    const sent = await open(page, { status: 'ARMED' });
    await page.getByRole('button', { name: 'Spustit hru' }).click();
    await expect.poll(() => urls(sent)).toEqual(['/control/startSafe/2']);
    expect(sent[0]!.body).toEqual({ mode: null });

    await page.getByRole('button', { name: 'Ukončit hru' }).click();
    await expect.poll(() => urls(sent)).toContain('/control/stop/2');
});

test('New game › without console control Load still writes the game, and nothing goes to the console', async ({ page }) => {
    const sent = await open(page, { props: { features: { control: false, preparedGames: true, gates: false, packs: false } } });
    await expect(page.getByRole('button', { name: 'Spustit hru' })).toHaveCount(0);
    await named(page);
    await page.getByRole('button', { name: 'Nahrát hru' }).click();
    await expect.poll(() => urls(sent)).toContain('/api/game/load/2');
    await page.locator('body').click({ position: { x: 5, y: 200 } });
    await page.keyboard.press('Enter');
    await expect.poll(() => urls(sent).filter((url) => url === '/api/game/load/2')).toHaveLength(2);
    expect(urls(sent).filter((url) => url.startsWith('/control/'))).toEqual([]);
});

test('New game › Enter and Space send the game from the page only, never from a control or a field', async ({ page }) => {
    const sent = await open(page);
    await named(page);
    // A button does its own thing (today it also loaded the game).
    const variations = page.getByRole('button', { name: 'Variace' });
    await variations.press('Enter');
    await expect(variations).toHaveAttribute('aria-expanded', 'true');
    await page.getByRole('combobox', { name: 'Stůl' }).press('Space');
    await page.keyboard.press('Escape');
    await page.getByRole('textbox', { name: 'Název týmu 1' }).press('Enter');
    await name(page, 1).press('Enter');
    // A button that closes what it is on: the key is released on the page, but went down on the button.
    await page.getByRole('button', { name: 'Nápověda' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Zavřít' }).press('Enter');
    await page.waitForTimeout(100);
    expect(urls(sent)).toEqual([]);

    await page.locator('body').click({ position: { x: 5, y: 200 } });
    await page.keyboard.press('Enter');
    await expect.poll(() => urls(sent)).toContain('/control/loadSafe/2');
});

test('New game › a player moved by the keyboard goes nowhere but to another vest', async ({ page }) => {
    const sent = await open(page);
    await named(page);
    const handle = page.locator('[data-vest="1"]').getByRole('button', { name: /Přesunout/ });
    await handle.focus();
    for (const key of ['Space', 'ArrowDown', 'ArrowDown', 'Space']) await page.keyboard.press(key);
    await expect(name(page, 3)).toHaveValue('Alpha');
    await page.locator('[data-vest="3"]').getByRole('button', { name: /Přesunout/ }).press('Enter');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(100);
    expect(urls(sent)).toEqual([]);
});

test('New game › H, V and Ctrl+Backspace are the page’s, not the fields’', async ({ page }) => {
    await open(page);
    await named(page);
    await name(page, 1).press('h');
    await expect(page.getByRole('dialog')).toBeHidden();
    // Typed into the name, wherever the caret stood.
    await expect(name(page, 1)).toHaveValue(/h/);

    await page.locator('body').click({ position: { x: 5, y: 200 } });
    await page.keyboard.press('h');
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.keyboard.press('h');
    await expect(page.getByRole('dialog')).toBeHidden();

    const variations = page.getByRole('button', { name: 'Variace' });
    await expect(variations).toHaveAttribute('aria-expanded', 'false');
    await page.keyboard.press('v');
    await expect(variations).toHaveAttribute('aria-expanded', 'true');

    await page.keyboard.press('Control+Backspace');
    await expect(name(page, 1)).toHaveValue('');
});

test('New game › the form survives a reload', async ({ page }) => {
    await open(page);
    await named(page);
    await page.reload();
    await expect(name(page, 1)).toHaveValue('Alpha');
    await expect(name(page, 2)).toHaveValue('Bravo');
});

test('New game › the game of ?game= fills the form and leaves the address', async ({ page }) => {
    await open(page, { props: { game: finished('g1', 7, '2026-01-15T14:00:00+01:00', ['Carol', 'Dave']) } }, '/?system=2&game=g1');
    await expect(name(page, 1)).toHaveValue('Carol');
    await expect(name(page, 2)).toHaveValue('Dave');
    await expect(page).toHaveURL(`${origin}/?system=2`);
});

test('New game › the newest finished games are offered, and one fills the form', async ({ page }) => {
    await open(page, {
        games: [
            finished('g2', 12, '2026-01-15T15:30:00+01:00', ['Eve', 'Frank']),
            finished('g1', 11, '2026-01-15T14:00:00+01:00', ['Carol']),
        ],
    });
    const select = page.getByRole('combobox', { name: 'Poslední hry' });
    await expect(select.locator('option')).toHaveText([
        'Vybrat hru',
        /^12 - \[15:30\] Týmový deathmatch: 2 hráči, 2 týmy, Eve, Frank$/,
        /^11 - \[14:00\] Týmový deathmatch: 1 hráč, 2 týmy, Carol$/,
    ]);
    await select.selectOption('g2');
    await expect(name(page, 1)).toHaveValue('Eve');
});

test('New game › another system opens its page, and the select shows the page’s system', async ({ page }) => {
    await open(page);
    const select = page.getByRole('combobox', { name: 'Vybrat LG systém' });
    await expect(select).toHaveValue('2');
    await select.selectOption('1');
    await expect(page).toHaveURL(`${origin}/?system=1`);
});

test('New game › the download question waits 15 s and the idle screen keeps away', async ({ page }) => {
    await page.clock.install();
    const sent = await open(page, { status: 'DOWNLOAD' });
    const dialog = page.getByRole('dialog', { name: 'Stahují se výsledky' });
    await expect(dialog).toBeVisible();
    const retry = dialog.getByRole('button', { name: /Opakovat/ });
    await expect(retry).toHaveAttribute('aria-disabled', 'true');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeVisible();
    await page.clock.runFor(16_000);
    await retry.click();
    await expect.poll(() => urls(sent)).toEqual(['/control/retry/2']);
});

test('New game › a second press on print waits for the first', async ({ page }) => {
    let release!: () => void;
    const held = new Promise<void>((resolve) => (release = resolve));
    let prints = 0;
    await open(page, {
        answers: {
            '/results/last/print/cs_CZ/1/0/default': async (route) => {
                prints++;
                await held;
                await route.fulfill({ contentType: 'text/html', body: '<p>print</p>' });
            },
        },
    });
    const button = page.getByRole('button', { name: 'Tisknout poslední hru 1×' });
    await button.click();
    await button.click({ force: true });
    release();
    await expect.poll(() => prints).toBe(1);
});

test('New game › the result board and the gates', async ({ page }) => {
    const sent = await open(page);
    await page.getByRole('button', { name: 'Akce výsledkové tabule' }).click();
    await page.getByRole('menuitem', { name: 'Zobrazit poslední hru' }).click();
    await page.getByRole('button', { name: 'Akce výsledkové tabule' }).click();
    await page.getByRole('menuitem', { name: 'Show trophies' }).click();
    await page.getByRole('button', { name: 'Zapnout brány' }).click();
    await page.getByRole('button', { name: 'Vypnout brány' }).click();
    await expect.poll(() => sent).toEqual([
        { method: 'POST', url: '/gate/set/all', body: { game: 'last' } },
        { method: 'POST', url: '/gate/event', body: { event: 'Show trophies', time: 60 } },
        { method: 'POST', url: '/api/gates/start', body: null },
        { method: 'POST', url: '/api/gates/stop', body: null },
    ]);
});

test('New game › in English, nothing that happens after the first rendering is in Czech', async ({ page }) => {
    await open(page, { locale: 'en_US', games: [finished('g1', 3, '2026-01-15T14:00:00+01:00', ['Carol', 'Dave'])] });
    expect(await czech(page)).toEqual([]);

    await page.getByRole('button', { name: 'Load game' }).click();
    await expect(page.getByText('Fill in at least two players.')).toBeVisible();
    expect(await czech(page)).toEqual([]);

    await named(page);
    await page.locator('body').click({ position: { x: 5, y: 200 } });
    await page.keyboard.press('v');
    await page.keyboard.press('h');
    expect(await czech(page)).toEqual([]);
    await page.keyboard.press('h');
    await page.getByRole('button', { name: 'Load game' }).click();
    await expect(page.getByRole('button', { name: 'Load game' })).not.toHaveAttribute('aria-busy', 'true');
    expect(await czech(page)).toEqual([]);
});
