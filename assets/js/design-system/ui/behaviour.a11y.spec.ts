import { expect, test } from '@playwright/test';

import { openStory } from './a11y-harness';

// What LAC's components promise by behaviour, in Chromium and WebKit (docs/adr/0009).

test('AppSelect › every select is as tall as the other controls', async ({ page }) => {
    await openStory(page, 'lac-základ-appselect--stavy');
    const heights = await page
        .locator('.app-select__control')
        .evaluateAll((selects) => selects.map((select) => select.getBoundingClientRect().height));
    expect(Math.min(...heights)).toBeGreaterThanOrEqual(37);
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    test('AppToggleChips › a chip tapped twice looks unchecked again', async ({ page }) => {
        await openStory(page, 'lac-vesty-apprepairdialog--stavy');
        const chip = page.locator('.app-toggle-chips__chip').first();
        const background = () => chip.evaluate((element) => getComputedStyle(element).backgroundColor);
        const empty = await background();
        await chip.tap();
        await expect(chip.getByRole('checkbox')).toBeChecked();
        await chip.tap();
        await expect(chip.getByRole('checkbox')).not.toBeChecked();
        // Polled: with reduced motion every property changes through a 0.01 ms transition (the kit's reset).
        await expect.poll(background).toBe(empty);
    });
});

test('AppGameControls › the pressed button keeps the focus while and after the command runs', async ({ page }) => {
    await openStory(page, 'lac-hra-appgamecontrols--prikaz');
    const start = page.getByRole('button', { name: 'Spustit hru' });
    await start.focus();
    await start.press('Enter');
    await expect(start).toHaveAttribute('aria-busy', 'true');
    await expect(start).toBeFocused();
    await expect(start).not.toHaveAttribute('aria-busy');
    await expect(start).toBeFocused();
    await expect(start).toHaveAttribute('aria-disabled', 'true');
});

test('AppToast › its text goes into a live region that was there before', async ({ page }) => {
    await openStory(page, 'lac-základ-apptoast--objeveni');
    const region = page.locator('#app-announcer-alert');
    await expect(region).toHaveAttribute('role', 'alert');
    await expect(region).toBeEmpty();
    await page.getByRole('button', { name: 'Ukázat hlášení' }).click();
    await expect(region).toContainText('PC agent LaserMaxx je offline.');
});

test('AppRepairForm › a repair without a date is not saved', async ({ page }) => {
    await openStory(page, 'lac-vesty-apprepairdialog--otevreni');
    await page.getByRole('button', { name: 'Opraveno' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('checkbox').first()).toBeFocused();
    await dialog.getByLabel('Kdy').fill('');
    await dialog.getByRole('button', { name: 'Uložit' }).click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Kdy')).toHaveJSProperty('validity.valueMissing', true);
});

test('AppPlayerRow › rows and their controls are told apart, names are typed as given', async ({ page }) => {
    await openStory(page, 'lac-hra-appplayerrow--mnoho-radku');
    const row = page.getByRole('group', { name: 'Vesta 3', exact: true });
    const name = row.getByRole('textbox');
    await expect(name).toHaveAttribute('autocorrect', 'off');
    await expect(name).toHaveAttribute('autocapitalize', 'none');
    await expect(name).toHaveAttribute('spellcheck', 'false');
    await expect(row.getByRole('radiogroup')).toHaveAccessibleDescription(/zruší/);
});

test('AppPackTable › the table is named and every row has its vest as the header', async ({ page }) => {
    await openStory(page, 'lac-vesty-apppacktable--dnes-nove');
    const table = page.getByRole('table', { name: 'Stav vest' });
    await expect(table.getByRole('rowheader', { name: 'Zbraň 18' })).toBeVisible();
    await expect(table.getByRole('button', { name: 'Opraveno' }).first()).toHaveAccessibleDescription('Vesta 2');
});

test('AppPlayerRow › the name is never shorter than today, and targets reach 44 px where there is room', async ({ page }) => {
    await openStory(page, 'lac-hra-appplayerrow--sirky-sekce');
    const widths = await page.locator('[data-section]').evaluateAll((sections) =>
        sections.map((section) => {
            const width = (selector: string) => section.querySelector(selector)!.getBoundingClientRect().width;
            return {
                section: Number((section as HTMLElement).dataset.section),
                name: width('.app-player-row__name'),
                birthday: width('.app-player-row__birthday'),
                team: width('.app-team-picker__team'),
            };
        }),
    );
    for (const row of widths) expect(row.name, `name at ${row.section} px`).toBeGreaterThanOrEqual(139);
    const widest = widths.find((row) => row.section === 780)!;
    expect(widest.birthday).toBeGreaterThanOrEqual(44);
    expect(widest.team).toBeGreaterThanOrEqual(44);
});
