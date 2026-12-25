import { expect, test, type Page } from '@playwright/test';

import { openStory, pressTab } from './a11y-harness';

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
    const name = row.getByRole('combobox');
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
                    // A segment's label passes its click on to the radio inside it: both are the segment.
                    const target = event.target as Element;
                    const hit = target.closest('.app-team-picker__team') ?? target.closest('button, input');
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
            // The name's far end: an open picker may cover the rest of it.
            const x = index === 0 ? box!.x + 8 : box!.x + box!.width / 2;
            const y = box!.y + box!.height / 2;
            // What the finger sees there is what reacts, and nothing else: the neighbour, or the segment lying over it.
            const seen = await page.evaluate(
                ([x, y]) => document.elementFromPoint(x!, y!)!.closest('button, input, .app-team-picker__team')!.className,
                [x, y],
            );
            if (index === 0) {
                // A mouse click, for a finger so near the picker's edge would be moved onto it by the browser's touch adjustment.
                await page.mouse.click(x, y);
            } else {
                await page.touchscreen.tap(x, y);
            }
            // Polled: WebKit may deliver the click after the tap has returned.
            await expect.poll(hit).toBe(seen);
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

// A collapsed row's picker shows only the chosen team. A click on that place, without moving the pointer, never changes or
// clears it, however the picker was opened; another segment, or a second click on the chosen one, does.
test.describe('AppPlayerRow › the team picker of a narrow row', () => {
    const rows = ['459-0', '459-2', '459-5', '459-none', '550-0', '550-2', '550-5', '550-none'];
    const story = async (page: Page) => {
        await openStory(page, 'lac-chování--vyber-tymu');
        // The reduced-motion reset moves everything through a 0.01 ms transition: give it a frame.
        return () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    };
    const parts = (page: Page, id: string) => {
        const picker = page.locator(`[data-row="${id}"] .app-team-picker`);
        return {
            picker,
            chosen: () => picker.evaluate((element) => element.querySelector<HTMLInputElement>('input:checked')?.value ?? 'none'),
            spot: async () => {
                await picker.scrollIntoViewIfNeeded();
                const box = (await picker.boundingBox())!;
                return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
            },
            segment: async (team: number) => {
                const box = (await picker.locator(`label:has(input[value="${team}"])`).boundingBox())!;
                return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
            },
        };
    };

    for (const wait of [0, 100, 1000]) {
        test(`one mouse click ${wait} ms after hovering leaves the team`, async ({ page }) => {
            const frame = await story(page);
            for (const id of rows) {
                const { chosen, spot } = parts(page, id);
                const before = await chosen();
                const at = await spot();
                await page.mouse.move(at.x, at.y);
                await frame();
                await page.waitForTimeout(wait);
                await page.mouse.down();
                await page.mouse.up();
                await frame();
                expect(await chosen(), id).toBe(before);
                await page.mouse.move(0, 0);
            }
        });
    }

    test('by mouse, every other segment chooses its team and a second click on the chosen one clears it', async ({ page }) => {
        const frame = await story(page);
        for (const id of rows) {
            const { chosen, spot, segment } = parts(page, id);
            for (const team of [0, 1, 2, 3, 4, 5]) {
                if (String(team) === (await chosen())) continue;
                await page.mouse.move(0, 0);
                const at = await spot();
                await page.mouse.move(at.x, at.y);
                await frame();
                const to = await segment(team);
                // A segment lying on the collapsed place (no team chosen, at the row's edge) takes a second, separate click.
                const box = (await parts(page, id).picker.boundingBox())!;
                if (to.x >= box.x && to.x <= box.x + box.width) {
                    await page.mouse.click(to.x, to.y);
                    await frame();
                }
                await page.mouse.click(to.x, to.y);
                await frame();
                expect(await chosen(), `${id} → ${team}`).toBe(String(team));
            }
            // Choosing closed it: the next hover opens it, the first click on the spot does nothing, the one after clears.
            await page.mouse.move(0, 0);
            const at = await spot();
            await page.mouse.move(at.x, at.y);
            await frame();
            await page.mouse.click(at.x, at.y);
            expect(await chosen(), id).toBe('5');
            await page.waitForTimeout(400);
            const own = await segment(5);
            await page.mouse.click(own.x, own.y);
            await frame();
            expect(await chosen(), id).toBe('none');
        }
    });

    test('after the keyboard opened it, one click on the spot leaves the team', async ({ page }) => {
        const frame = await story(page);
        for (const id of rows) {
            const { picker, chosen, spot } = parts(page, id);
            const before = await chosen();
            const at = await spot();
            // Focus as Tab gives it: from the search button before the picker.
            await page.locator(`[data-row="${id}"] .app-player-row__search`).focus();
            await pressTab(page);
            await expect(picker).toHaveAttribute('data-open', 'true');
            await frame();
            await page.mouse.click(at.x, at.y);
            await frame();
            expect(await chosen(), id).toBe(before);
            await page.mouse.move(0, 0);
        }
    });

    test.describe('by touch', () => {
        test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

        test('a tap and a double tap leave the team, a tap on another segment chooses it', async ({ page }) => {
            const frame = await story(page);
            for (const id of rows) {
                const { picker, chosen, spot, segment } = parts(page, id);
                const before = await chosen();
                const at = await spot();
                await page.touchscreen.tap(at.x, at.y);
                await frame();
                await expect(picker, id).toHaveAttribute('data-open', 'true');
                await page.touchscreen.tap(at.x, at.y);
                await frame();
                expect(await chosen(), id).toBe(before);
                // At once after the opening tap, a tap elsewhere is a choice already.
                await page.touchscreen.tap(0, 0);
                const quick = before === '3' ? 2 : 3;
                await page.touchscreen.tap(at.x, at.y);
                await frame();
                const other = await segment(quick);
                const box = (await picker.boundingBox())!;
                if (other.x < box.x || other.x > box.x + box.width) {
                    await page.touchscreen.tap(other.x, other.y);
                    await expect.poll(chosen, { message: `${id} quick → ${quick}` }).toBe(String(quick));
                }
                for (const team of [1, 4]) {
                    await page.touchscreen.tap(0, 0);
                    await page.touchscreen.tap(at.x, at.y);
                    await frame();
                    await page.waitForTimeout(400);
                    const to = await segment(team);
                    await page.touchscreen.tap(to.x, to.y);
                    await expect.poll(chosen, { message: `${id} → ${team}` }).toBe(String(team));
                }
            }
        });
    });
});

test('AppNotice › plain text of its body is announced with the elements', async ({ page }) => {
    await openStory(page, 'lac-chování--upozorneni-s-textem');
    // Inline elements belong to their sentence, a block is one of its own.
    await expect(page.locator('#app-announcer')).toHaveText('Sada 3. Nabijte vestu 6 před další hrou. Nechte ji nabít. Pak ji zkontrolujte.');
});

test('AppSelect › a choice made while it loads changes nothing', async ({ page }) => {
    await openStory(page, 'lac-chování--nacitajici-vyber');
    const select = page.getByRole('combobox');
    // As a list opened before the loading began would: the change arrives without a press on the control.
    await select.evaluate((element: HTMLSelectElement) => {
        element.value = 'b';
        element.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await expect(select).toHaveValue('a');
    await expect(page.locator('[data-log]')).toBeEmpty();
});

test('AppRepairDialog › open from the start, its first chip has the focus', async ({ page }) => {
    await openStory(page, 'lac-chování--oprava-hned-otevrena');
    await expect(page.getByRole('dialog').getByRole('checkbox').first()).toBeFocused();
});

test('AppToast › a dialog opened while the message waits gets it, into a region made before', async ({ page }) => {
    await openStory(page, 'lac-chování--hlaseni-pred-dialogem');
    await page.evaluate(() => {
        const times: Record<string, number> = {};
        (window as unknown as { times: typeof times }).times = times;
        new MutationObserver((records) => {
            for (const record of records) {
                for (const node of record.addedNodes) {
                    if (!(node instanceof HTMLElement) || !node.closest('dialog')) continue;
                    if (node.dataset.announcer) times.region = performance.now();
                    if (node.parentElement?.dataset.announcer) times.text = performance.now();
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    });
    await page.getByRole('button', { name: 'Ohlásit a otevřít' }).click();
    await expect(page.locator('dialog [role="status"]')).toContainText('Hra je nahraná.');
    const { region, text } = await page.evaluate(() => (window as unknown as { times: { region: number; text: number } }).times);
    // A live region that gets its text the moment it appears may not be read.
    expect(text - region).toBeGreaterThanOrEqual(80);
});

test('the stories of another language do not share ids', async ({ page }) => {
    await openStory(page, 'lac-vesty-appthresholdform--stavy');
    await expect(page.getByLabel('Leer bei Stand bis').nth(1)).toBeVisible();
    const repeated = await page.evaluate(() => {
        const ids = [...document.querySelectorAll('[id]')].map((element) => element.id);
        return ids.filter((id, index) => ids.indexOf(id) !== index);
    });
    expect(repeated).toEqual([]);
});

test.describe('a picker alone by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    test('AppTeamPicker › its segments are a finger wide', async ({ page }) => {
        await openStory(page, 'lac-hra-appteampicker--stavy');
        const segment = (await page.locator('.app-team-picker__team').first().boundingBox())!;
        expect(segment.width).toBeGreaterThanOrEqual(44);
    });
});

// The row's edge shifts the open overlay, so part of another team lies on the collapsed place. Moving there and pressing is a
// choice, at once; only a press without moving is not.
test.describe('AppPlayerRow › a shifted team picker', () => {
    const cases = ['459-0', '459-5', '459-none'];

    /** Where each other team can be pressed: the middle of its segment, and its part of the collapsed place where it has one. */
    const choose = async (page: Page, press: (at: { x: number; y: number }, to: { x: number; y: number }) => Promise<void>) => {
        await openStory(page, 'lac-chování--vyber-tymu');
        const frame = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
        let strips = 0;
        for (const id of cases) {
            const picker = page.locator(`[data-row="${id}"] .app-team-picker`);
            const chosen = () => picker.evaluate((element) => element.querySelector<HTMLInputElement>('input:checked')?.value ?? 'none');
            const before = await chosen();
            for (const team of ['0', '1', '2', '3', '4', '5'].filter((one) => one !== before)) {
                for (const where of ['middle', 'place'] as const) {
                    await page.getByRole('button', { name: 'Znovu' }).click();
                    await frame();
                    await picker.scrollIntoViewIfNeeded();
                    const spot = (await picker.boundingBox())!;
                    const at = { x: spot.x + spot.width / 2, y: spot.y + spot.height / 2 };
                    // The open place of the segment is known only when open: measured by the press itself.
                    await press(at, at);
                    await frame();
                    const segment = (await picker.locator(`label:has(input[value="${team}"])`).boundingBox())!;
                    const left = Math.max(segment.x, spot.x);
                    const right = Math.min(segment.x + segment.width, spot.x + spot.width);
                    const to = { x: segment.x + segment.width / 2, y: at.y };
                    // The segment already under the pointer when it opened is not one it moved to.
                    if (at.x >= segment.x && at.x <= segment.x + segment.width) continue;
                    if (where === 'place') {
                        if (right - left < 3) continue;
                        to.x = (left + right) / 2;
                        strips++;
                    }
                    await press(at, to);
                    await expect.poll(chosen, { message: `${id} → ${team} on the ${where}` }).toBe(team);
                }
            }
        }
        // The cases are about shifted overlays: without a part on the collapsed place this would test nothing.
        expect(strips).toBeGreaterThan(0);
    };

    test('by mouse, moving onto another team and clicking chooses it', async ({ page }) => {
        await choose(page, async (at, to) => {
            if (at === to) {
                await page.mouse.move(0, 0);
                await page.mouse.move(at.x, at.y);
            } else {
                await page.mouse.move(to.x, to.y, { steps: 4 });
                await page.mouse.down();
                await page.mouse.up();
            }
        });
    });

    test.describe('by touch', () => {
        test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

        test('a tap on another team chooses it at once', async ({ page }) => {
            await choose(page, async (at, to) => {
                if (at === to) await page.touchscreen.tap(0, 0);
                await page.touchscreen.tap(to.x, to.y);
            });
        });
    });
});

test('NotificationStack › an error of a console command is shown and read out', async ({ page }) => {
    await page.route('**/control/**', (route) =>
        route.request().url().includes('/loadSafe/')
            ? route.fulfill({ status: 500, json: { title: 'Konzole neodpovídá' } })
            : route.fulfill({ json: { values: { status: 'STANDBY' } } }),
    );
    await openStory(page, 'lac-chování--chyba-konzole');
    await page.getByRole('button', { name: 'Nahrát' }).click();
    await expect(page.locator('.app-toast')).toContainText('Konzole neodpovídá');
    await expect(page.locator('#app-announcer-alert')).toContainText('Konzole neodpovídá');
});

test('AppTeamPicker › after the keyboard opened it, a first click anywhere on the collapsed place leaves the team', async ({ page }) => {
    await openStory(page, 'lac-chování--vyber-tymu');
    const frame = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    for (const id of ['459-0', '459-none', '459-5', '550-0']) {
        const picker = page.locator(`[data-row="${id}"] .app-team-picker`);
        const chosen = () => picker.evaluate((element) => element.querySelector<HTMLInputElement>('input:checked')?.value ?? 'none');
        const before = await chosen();
        // The place from one edge to the other: where the row's edge shifted the overlay, another team lies on part of it.
        for (const part of [0.05, 0.5, 0.95]) {
            await page.getByRole('button', { name: 'Znovu' }).click();
            await page.mouse.move(0, 0);
            await picker.scrollIntoViewIfNeeded();
            const spot = (await picker.boundingBox())!;
            await page.locator(`[data-row="${id}"] .app-player-row__search`).focus();
            await pressTab(page);
            await expect(picker).toHaveAttribute('data-open', 'true');
            await frame();
            await page.mouse.click(spot.x + spot.width * part, spot.y + spot.height / 2);
            await frame();
            expect(await chosen(), `${id} at ${part}`).toBe(before);
            await page.locator('body').click({ position: { x: 1, y: 1 } });
        }
    }
});
