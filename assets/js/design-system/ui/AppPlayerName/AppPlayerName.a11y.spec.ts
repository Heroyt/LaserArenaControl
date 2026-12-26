import { expect, test, type Page } from '@playwright/test';

import { expectNoAxeViolations, openStory } from '../a11y-harness';
import { expectContained } from '../AppPopover/expectContained';

const STORY = 'lac-hra-appplayername--stavy';
const field = (page: Page) => page.getByRole('combobox').first();
const said = (page: Page) => page.getByRole('status').first();

test('AppPlayerName › the arrows and Enter take a suggestion, Esc closes the list', async ({ page }) => {
    await openStory(page, STORY);
    const input = field(page);
    await input.pressSequentially('Al');
    await expect(input).toHaveAttribute('aria-expanded', 'false');
    await input.pressSequentially('p');
    await expect(page.getByRole('option')).toHaveCount(3);
    await expectNoAxeViolations(page, 'open suggestions');
    // The first is marked as the list opens, as on today's page.
    await expect(page.getByRole('option').first()).toHaveAttribute('aria-selected', 'true');
    await page.keyboard.press('ArrowDown');
    const second = page.getByRole('option', { name: '9-TST02: Alpine' });
    await expect(second).toHaveAttribute('aria-selected', 'true');
    await expect(input).toHaveAttribute('aria-activedescendant', (await second.getAttribute('id'))!);
    // The arrows in the list do not change the stars.
    await expect(said(page)).toHaveText('');
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue('Alpine');
    await expect(input).toHaveAttribute('aria-expanded', 'false');
    await expect(input).toBeFocused();

    await input.fill('Alp');
    await expect(page.getByRole('option').first()).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(input).toHaveAttribute('aria-expanded', 'false');
    await expect(input).toHaveValue('Alp');
});

test('AppPlayerName › the shortcuts of the closed field', async ({ page }) => {
    await openStory(page, STORY);
    const input = field(page);
    await input.focus();
    await page.keyboard.press('ArrowUp');
    await expect(said(page)).toHaveText('hvězdy +1');
    await page.keyboard.press('ArrowDown');
    await expect(said(page)).toHaveText('hvězdy −1');
    await page.keyboard.press('Control+Digit2');
    await expect(said(page)).toHaveText('tým 2');
    await page.keyboard.press('Control+KeyS');
    await expect(said(page)).toHaveText('VIP');
    await input.fill('Bravo');
    await page.keyboard.press('Control+Backspace');
    await expect(said(page)).toHaveText('smazat řádek');
    await expect(input).toHaveValue('');
});

test.describe('by touch', () => {
    test.use({ viewport: { width: 810, height: 1080 }, hasTouch: true });

    test('AppPlayerName › a tap takes a suggestion', async ({ page }) => {
        await openStory(page, STORY);
        const input = field(page);
        await input.tap();
        await input.pressSequentially('Alp');
        const option = page.getByRole('option', { name: '9-TST01: Alpha Test' });
        expect((await option.boundingBox())!.height).toBeGreaterThanOrEqual(36);
        await option.tap();
        await expect(input).toHaveValue('Alpha Test');
    });
});

test.describe('at 320 px', () => {
    test.use({ viewport: { width: 320, height: 700 } });

    test('AppPlayerName › the list holds its names', async ({ page }) => {
        await openStory(page, STORY);
        await field(page).pressSequentially('Alp');
        await expectContained(page.getByRole('listbox').first(), 'suggestions');
    });
});

test('AppPlayerName › Enter takes the first suggestion and never acts on the page', async ({ page }) => {
    await openStory(page, STORY);
    const input = field(page);
    await input.evaluate((element) => {
        element.addEventListener('keydown', (event) => ((window as unknown as { prevented?: boolean }).prevented = event.defaultPrevented));
    });
    const prevented = () => page.evaluate(() => (window as unknown as { prevented?: boolean }).prevented);
    // Without a list Enter does nothing, and it does not submit.
    await input.pressSequentially('Zz');
    await input.press('Enter');
    expect(await prevented()).toBe(true);
    await input.fill('');
    await input.pressSequentially('Alp');
    await expect(page.getByRole('option')).toHaveCount(3);
    const first = (await page.getByRole('option').first().textContent())!.split(': ')[1]!.trim();
    await input.press('Enter');
    await expect(input).toHaveValue(first);
});
