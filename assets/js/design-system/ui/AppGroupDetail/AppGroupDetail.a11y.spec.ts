import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';
import { expectInWindow, expectInWindowAtAll } from '../expectInWindow';

// The money is written by the browser's locale, as today.
test.use({ locale: 'cs-CZ' });

const open = async (page: Page, story = 'otevreny') => {
    await openStory(page, `lac-nová-hra-appgroupdetail--${story}`);
    const dialog = page.locator('dialog[open]');
    await expect(dialog).toBeVisible();
    return dialog;
};
const row = (page: Page, name: string) => page.locator('.app-group-detail__row').filter({ has: page.getByRole('rowheader', { name }) });
const money = (text: string | null) => (text ?? '').replace(/\s/g, ' ');

test('AppGroupDetail › the keyboard chooses, sums, marks paid and cancels', async ({ page }) => {
    const dialog = await open(page);
    const paid = dialog.getByRole('button', { name: 'Zaplaceno', exact: true });
    await expect(paid).toHaveAttribute('aria-disabled', 'true');
    const alpha = dialog.getByRole('checkbox', { name: 'Vybrat hráče Alpha' });
    await alpha.focus();
    await page.keyboard.press('Space');
    const total = dialog.locator('.app-group-detail__to-pay');
    await expect.poll(async () => money(await total.textContent())).toContain('99,00');
    await dialog.getByRole('checkbox', { name: 'Vybrat hráče Foxtrot' }).press('Space');
    await expect.poll(async () => money(await total.textContent())).toContain('396,00');
    await paid.press('Enter');
    await expect(page.locator('[data-log]')).toHaveText('paid Alpha,Foxtrot');
    await expect(row(page, 'Foxtrot')).toContainText('3/3');
    await expect(row(page, 'Foxtrot')).toContainText('zaplaceno');
    await expect(alpha).not.toBeChecked();

    const all = dialog.getByRole('checkbox', { name: 'Vybrat všechny' });
    await all.press('Space');
    await dialog.getByRole('button', { name: 'Zrušit' }).press('Enter');
    await expect(row(page, 'Bravo')).toContainText('0/2');
    await expect(all).not.toBeChecked();
});

test('AppGroupDetail › a press on the row ticks it, on its price category does not', async ({ page }) => {
    const dialog = await open(page);
    const bravo = row(page, 'Bravo');
    await bravo.getByRole('rowheader').click();
    await expect(bravo.getByRole('checkbox')).toBeChecked();
    await bravo.getByRole('combobox').click();
    await expect(bravo.getByRole('checkbox')).toBeChecked();
    await bravo.getByRole('combobox').selectOption('1');
    await expect(page.locator('[data-log]')).toHaveText('setPriceGroup Bravo 1');
    await expect(bravo.getByRole('checkbox')).toBeChecked();

    await dialog.getByRole('combobox', { name: 'Nastavit všem' }).selectOption('2');
    await expect(row(page, 'Alpha').getByRole('combobox')).toHaveValue('2');
    await expect(dialog.getByRole('combobox', { name: 'Nastavit všem' })).toHaveValue('0');
});

test('AppGroupDetail › Esc closes and returns to the button, the choice starts empty again', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appgroupdetail--stavy');
    const button = page.getByRole('button', { name: 'Hráči s kategoriemi' });
    await button.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Detail skupiny - Testers B' });
    await dialog.getByRole('checkbox', { name: 'Vybrat hráče Alpha' }).press('Space');
    await expectNoAxeViolations(page, 'detail');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(button).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('checkbox', { name: 'Vybrat hráče Alpha' })).not.toBeChecked();
    await expect(page.locator('[data-log]').first()).toHaveText('close');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 834, height: 1112 }, hasTouch: true });

    test('AppGroupDetail › ticks and buttons take a finger', async ({ page }) => {
        const dialog = await open(page);
        const tick = dialog.locator('.app-group-detail__row .app-group-detail__tick').first();
        const box = (await tick.boundingBox())!;
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
        await tick.tap();
        const paid = dialog.getByRole('button', { name: 'Zaplaceno', exact: true });
        expect((await paid.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await paid.tap();
        await expect(page.locator('[data-log]')).toHaveText('paid Alpha');
    });
});

test.describe('on a narrow touch screen', () => {
    test.use({ viewport: { width: 320, height: 700 }, hasTouch: true });

    test("AppGroupDetail › the finger's larger controls still fit at 320 px", async ({ page }) => {
        await open(page, 'dlouhy');
        await expectInWindow(page, 'dialog[open]', 'long detail by touch');
    });
});

for (const story of ['vybrani', 'dlouhy', 'nemecky']) {
    test(`AppGroupDetail › ${story}: nothing sticks out from 320 px up`, async ({ page }) => {
        await open(page, story);
        await expectInWindowAtAll(page, 'dialog[open]', story);
    });
}
