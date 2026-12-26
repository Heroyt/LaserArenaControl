import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';

const STORY = 'lac-nová-hra-appgroups--udalosti';
const log = (page: Page) => page.locator('[data-log]');
const card = (page: Page, at: number) => page.locator('.app-group-card').nth(at);
const loaded = async (page: Page) => {
    const entry = (await log(page).textContent())!
        .split(' · ')
        .filter((line) => line.startsWith('load '))
        .at(-1)!;
    return JSON.parse(entry.slice(entry.indexOf('['))) as { name: string; team?: { name: string } }[];
};

test('AppGroups › the keyboard opens a group, ticks and loads as many as there are vests', async ({ page }) => {
    await openStory(page, STORY);
    const players = card(page, 0).locator('[data-action="players"]');
    await expect(players).toHaveAttribute('aria-expanded', 'false');
    await players.focus();
    await page.keyboard.press('Enter');
    await expect(players).toHaveAttribute('aria-expanded', 'true');
    await expectNoAxeViolations(page, 'open group');

    const boxes = card(page, 0).getByRole('checkbox');
    await expect(boxes).toHaveCount(6);
    await expect(card(page, 0).getByRole('checkbox', { checked: true })).toHaveCount(4);
    await boxes.first().focus();
    await page.keyboard.press('Space');
    // The vest freed by the untick stays free.
    await expect(boxes.nth(4)).not.toBeChecked();
    await card(page, 0).locator('[data-action="load"]').press('Enter');
    expect((await loaded(page)).map((player) => player.name)).toEqual(['Echo', 'Delta', 'Charlie']);

    await card(page, 0).getByRole('button', { name: 'Zobrazit týmy' }).press('Enter');
    const load = card(page, 0).locator('[data-action="load"]');
    await expect(load).toHaveAttribute('aria-disabled', 'true');
    await expect(card(page, 0).getByText('Vyberte hráče, které chcete nahrát.')).toBeVisible();
    const red = card(page, 0).getByRole('checkbox', { name: 'Vybrat tým Red team' });
    await red.focus();
    await page.keyboard.press('Space');
    await expect(card(page, 0).getByRole('checkbox', { checked: true })).toHaveCount(3);
    await card(page, 0)
        .getByRole('checkbox', { name: /Charlie/ })
        .press('Space');
    expect(await red.evaluate((box: HTMLInputElement) => box.indeterminate)).toBe(true);
    await load.press('Enter');
    expect(await loaded(page)).toEqual([{ name: 'Bravo', skill: 280, vest: 2, team: { color: 0, name: 'Red team' } }]);
    await expectNoAxeViolations(page, 'teams view');
});

test('AppGroups › a name is saved a second after typing or on leaving, never empty', async ({ page }) => {
    await openStory(page, STORY);
    const name = card(page, 1).getByRole('textbox', { name: 'Název' });
    await name.fill('Oslava');
    await expect(log(page)).toHaveText('');
    await expect(log(page)).toHaveText('rename 1 Oslava', { timeout: 3000 });
    await name.fill('Turnaj');
    await name.blur();
    await expect(log(page)).toContainText('rename 1 Turnaj');
    await name.fill('');
    await name.blur();
    await expect(name).toHaveValue('Testers');
    await expect(log(page)).toHaveText('rename 1 Oslava · rename 1 Turnaj');
});

test('AppGroups › a new group needs a name; deactivating moves the focus on', async ({ page }) => {
    await openStory(page, STORY);
    const create = page.getByRole('button', { name: 'Vytvořit' });
    await create.click();
    await expect(page.getByText('Vyplňte název', { exact: true })).toBeVisible();
    await page.getByRole('textbox', { name: 'Nová skupina' }).fill('Zkouška');
    await create.press('Enter');
    await expect(log(page)).toHaveText('create Zkouška');

    await card(page, 0).locator('[data-action="detail"]').press('Enter');
    await expect(log(page)).toContainText('detail 2');
    await card(page, 0).locator('[data-action="disable"]').press('Enter');
    await expect(log(page)).toContainText('disable 2');
    await expect(card(page, 0).locator('[data-action="disable"]')).toBeFocused();
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppGroups › buttons take a finger, a tap anywhere on a row ticks', async ({ page }) => {
        await openStory(page, STORY);
        const players = card(page, 0).locator('[data-action="players"]');
        const box = (await players.boundingBox())!;
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
        await players.tap();
        const row = card(page, 0).locator('.app-group-row').first();
        expect((await row.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await row.locator('.app-group-row__player').tap();
        await expect(row.getByRole('checkbox')).not.toBeChecked();
    });
});

const renames = async (page: Page) => (await log(page).textContent())!.split(' · ').filter((line) => line.startsWith('rename '));
const nameField = (page: Page) => card(page, 0).getByRole('textbox', { name: 'Název' });

test('AppGroups › a name is sent trimmed and only once', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appgroups--prejmenovani');
    await nameField(page).fill('Oslava ');
    await nameField(page).press('Enter');
    await nameField(page).press('Tab');
    await nameField(page).focus();
    await nameField(page).press('Tab');
    expect(await renames(page)).toEqual(['rename 2 Oslava']);
});

test('AppGroups › a name that was not saved can be sent again', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appgroups--prejmenovani');
    await nameField(page).fill('Chyba');
    await nameField(page).press('Enter');
    await expect.poll(() => renames(page)).toHaveLength(1);
    await nameField(page).press('Tab');
    expect(await renames(page)).toHaveLength(1);
    // Coming back to the field and leaving it tries again.
    await nameField(page).focus();
    await nameField(page).press('Tab');
    expect(await renames(page)).toHaveLength(2);
});

test('AppGroups › ticking by hand changes no other tick, and more than the vests are warned about', async ({ page }) => {
    await openStory(page, STORY);
    await card(page, 0).locator('[data-action="players"]').click();
    const boxes = card(page, 0).getByRole('checkbox');
    await expect(card(page, 0).getByRole('checkbox', { checked: true })).toHaveCount(4);
    await boxes.first().uncheck();
    await expect(card(page, 0).getByRole('checkbox', { checked: true })).toHaveCount(3);
    await boxes.nth(4).check();
    await boxes.nth(5).check();
    await expect(card(page, 0).getByRole('checkbox', { checked: true })).toHaveCount(5);
    await expect(card(page, 0).locator('[data-action="load"]')).toHaveAttribute('aria-describedby', /-hint$/);
});
