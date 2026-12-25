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

test.describe('a narrow player row by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    // The open team picker lies over its neighbours: nothing moves under the finger and a tap does only what it aims at.
    test('AppPlayerRow › an open team picker moves nothing and a tap reaches only its target', async ({ page }) => {
        await openStory(page, 'lac-hra-appplayerrow--sirky-sekce');
        const section = page.locator('[data-section="459"]');
        await page.evaluate(() => {
            document.addEventListener(
                'click',
                (event) => {
                    const hit = (event.target as Element).closest('button, input, .app-team-picker__team');
                    (window as unknown as { hit: string }).hit = hit?.className || hit?.tagName || '';
                },
                true,
            );
        });
        const hit = () => page.evaluate(() => (window as unknown as { hit: string }).hit);
        const targets = ['name', 'birthday', 'vip', 'clear'].map((part) => section.locator(`.app-player-row__${part}`));
        const picker = section.locator('.app-player-row__teams');
        const boxes = () => Promise.all(targets.map((target) => target.boundingBox()));
        const before = await boxes();
        const at = (await picker.boundingBox())!;
        const open = async () => {
            await page.touchscreen.tap(at.x + at.width / 2, at.y + at.height / 2);
            // A frame: the reduced-motion reset moves everything through a 0.01 ms transition.
            await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
        };
        const chosen = picker.getByRole('radio').first();

        await open();
        await expect(picker).toHaveAttribute('data-open', 'true');
        expect(await boxes()).toEqual(before);
        expect(await section.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0);
        // A double tap must not change or clear the team.
        await open();
        await expect(chosen).toBeChecked();

        for (const [index, box] of before.entries()) {
            if ((await picker.getAttribute('data-open')) === null) await open();
            if (index === 0) {
                // The open picker covers most of the name: its far end stays. A mouse click, for a finger so near the picker's
                // edge would be moved onto it by the browser's touch adjustment.
                await page.mouse.click(box!.x + 8, box!.y + box!.height / 2);
            } else {
                await page.touchscreen.tap(box!.x + box!.width / 2, box!.y + box!.height / 2);
            }
            // Polled: WebKit may deliver the click after the tap has returned.
            await expect
                .poll(hit)
                .toContain(['app-player-row__name', 'app-player-row__birthday', 'app-player-row__vip', 'app-player-row__clear'][index]);
            await expect(chosen).toBeChecked();
        }
    });
});

test('AppTeamPicker › the keyboard clears the chosen team', async ({ page }) => {
    await openStory(page, 'lac-hra-appteampicker--stavy');
    const picker = page.locator('.app-team-picker').first();
    for (const key of ['Space', 'Delete', 'Backspace']) {
        const chosen = picker.getByRole('radio', { checked: true });
        const radio = (await chosen.count()) ? chosen : picker.getByRole('radio').nth(1);
        if (!(await chosen.count())) await picker.locator('label').nth(1).click();
        const value = await radio.getAttribute('value');
        await picker.locator(`input[value="${value}"]`).press(key);
        await expect(picker.getByRole('radio', { checked: true }), key).toHaveCount(0);
    }
});

test('AppGameControls › only the commands the console allows are sent, by click and by keyboard', async ({ page }) => {
    // What today's page leaves enabled; an unreadable console must not lock the staff out.
    const allowed: Record<string, string[]> = {
        '': [],
        STANDBY: ['load', 'start'],
        ARMED: ['load', 'start', 'stop'],
        PLAYING: ['stop'],
        DOWNLOAD: [],
        DOWNLOADING: [],
        UNKNOWN: ['load', 'start', 'stop'],
    };
    const names = { load: 'Nahrát hru', start: 'Spustit hru', stop: 'Ukončit hru' };
    for (const [status, commands] of Object.entries(allowed)) {
        for (const busy of ['', 'load']) {
            await openStory(page, 'lac-chování--povely', { ...(status && { status }), ...(busy && { busy }) });
            for (const [command, name] of Object.entries(names)) {
                const button = page.getByRole('button', { name });
                // Forced: Playwright would wait for an aria-disabled button to be enabled; a finger does not.
                await button.click({ force: true });
                await button.press('Enter');
                await button.press('Space');
                const sent = (await page.locator('[data-log]').textContent())!.split(' ').filter((one) => one === command);
                expect(sent.length, `${status || 'no answer'} ${busy} ${command}`).toBe(!busy && commands.includes(command) ? 3 : 0);
            }
        }
    }
});

test('AppThresholdForm › a half-written level is not saved as "as on the console"', async ({ page, browserName }) => {
    await openStory(page, 'lac-chování--meze');
    const empty = page.getByLabel('Vybitá při úrovni nejvýše');
    await empty.fill('');
    // A number input reports such text as an empty value.
    await empty.pressSequentially(browserName === 'webkit' ? '1.' : '1e');
    await page.getByRole('button', { name: 'Uložit' }).click();
    await expect(page.locator('[data-log]')).toBeEmpty();
    await empty.fill('');
    await page.getByRole('button', { name: 'Uložit' }).click();
    await expect(page.locator('[data-log]')).toHaveText('{"charge":4,"empty":null}');
});

test('AppPackTable › the select shows the saved state until the page saves another', async ({ page }) => {
    await openStory(page, 'lac-vesty-apppacktable--stavy');
    const select = page.getByRole('combobox').first();
    const saved = await select.inputValue();
    await select.selectOption(saved === 'broken' ? 'ok' : 'broken');
    await expect(select).toHaveValue(saved);
});

test('AppToast › the announcement is a sentence, said again when the tone changes', async ({ page }) => {
    await openStory(page, 'lac-chování--hlaseni');
    await page.getByRole('button', { name: 'Zpráva' }).click();
    await expect(page.locator('#app-announcer')).toHaveText('Informace. Spojení se ztratilo.');
    await page.getByRole('button', { name: 'Chyba', exact: true }).click();
    await expect(page.locator('#app-announcer-alert')).toHaveText('Chyba. Spojení se ztratilo.');
});

test('AppToast › over an open dialog the announcement is inside it', async ({ page }) => {
    await openStory(page, 'lac-chování--hlaseni-v-dialogu');
    await page.getByRole('button', { name: 'Chyba', exact: true }).click();
    await expect(page.locator('dialog[open] [role="alert"]')).toContainText('Spojení se ztratilo.');
});
