import { expect, test } from '@playwright/test';

import { openStory, pressTab } from '../a11y-harness';

test('AppVestStatus › a mark is sent at once, the note when the typing stops', async ({ page }) => {
    await openStory(page, 'lac-hra-appveststatus--stavy');
    const light = page.locator('[data-theme="light"]');
    const panel = light.locator('.app-popover').first().locator('..');
    const sent = panel.getByRole('status');
    await panel.getByRole('radio', { name: 'V pořádku' }).focus();
    await page.keyboard.press('ArrowRight');
    await expect(panel.getByRole('radio', { name: 'Hratelná' })).toBeChecked();
    await expect(sent).toHaveText('playable:');

    await pressTab(page);
    const note = panel.getByRole('textbox', { name: 'Poznámka' });
    await expect(note).toBeFocused();
    await note.pressSequentially('Kabel', { delay: 20 });
    // Not on each keystroke.
    await expect(sent).toHaveText('playable:', { timeout: 100 });
    await expect(sent).toHaveText('playable: Kabel');
    await note.pressSequentially(' drží');
    await pressTab(page);
    await expect(sent).toHaveText('playable: Kabel drží', { timeout: 300 });
});

test('AppVestStatus › untouched text follows a change from elsewhere, typed text stays', async ({ page }) => {
    await openStory(page, 'lac-hra-appveststatus--stavy');
    const panel = page.locator('[data-theme="light"]').locator('.app-popover').first().locator('..');
    const note = panel.getByRole('textbox', { name: 'Poznámka' });
    const sent = panel.getByRole('status');
    const elsewhere = (text: string) => page.evaluate((detail) => window.dispatchEvent(new CustomEvent('vest-elsewhere', { detail })), text);

    // Only the cursor is in the field: leaving it must not send the old text back.
    await note.focus();
    await elsewhere('Nový text');
    await expect(note).toHaveValue('Nový text');
    await note.blur();
    await expect(sent).toHaveText('ok: Nový text');

    await note.focus();
    await note.fill('Napsáno');
    await elsewhere('Jiný text');
    await expect(note).toHaveValue('Napsáno');
    await note.blur();
    await expect(sent).toHaveText('ok: Napsáno');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true, isMobile: true });

    test('AppVestStatus › the choices take a finger', async ({ page }) => {
        await openStory(page, 'lac-hra-appveststatus--dnes-nove');
        const option = page.locator('.app-vest-status__option[data-value="broken"]');
        expect((await option.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await option.tap();
        await expect(option.getByRole('radio')).toBeChecked();
    });
});

test('AppVestStatus › the marks are named as on the page of the vests', async ({ page }) => {
    await openStory(page, 'lac-hra-appveststatus--stavy');
    await expect(page.getByRole('radio', { name: 'Funktioniert nicht' })).toHaveCount(2);
});
