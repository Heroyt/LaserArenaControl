import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

// The signs must lie inside the fixed cell: the chip inside it, the glyph inside the chip, and clear of the number.
test('AppVestNumber › every sign fits its cell beside the number', async ({ page }) => {
    await openStory(page, 'lac-hra-appvestnumber--vsechny-znaky');
    await page.evaluate(() => document.fonts.ready);
    // The story must show what is measured: cells, the staff's markers and the packs' signs.
    for (const part of ['.app-vest-number', '.app-vest-number__marker', '.app-vest-number__sign i']) {
        await expect(page.locator(part).first(), part).toBeVisible();
    }
    const problems = await page.evaluate(() => {
        const context = document.createElement('canvas').getContext('2d')!;
        const found: string[] = [];
        for (const cell of document.querySelectorAll('.app-vest-number')) {
            const box = cell.getBoundingClientRect();
            const range = document.createRange();
            range.selectNodeContents(cell.querySelector('.app-vest-number__num')!.firstChild!);
            const number = range.getBoundingClientRect();
            for (const chip of cell.querySelectorAll<HTMLElement>('.app-vest-number__sign i, .app-vest-number__marker')) {
                const sign = chip.getBoundingClientRect();
                const icon = chip.querySelector('i') ?? chip;
                const glyph = getComputedStyle(icon, '::before');
                context.font = `${glyph.fontWeight} ${glyph.fontSize} ${glyph.fontFamily}`;
                const width = context.measureText(glyph.content.split('"')[1] ?? '').width;
                const name = `${cell.textContent?.trim()} ${chip.parentElement?.className} ${chip.className}`;
                if (sign.left < box.left || sign.right > box.right - 1 || sign.top < box.top || sign.bottom > box.bottom)
                    found.push(`${name}: outside the cell`);
                if (width > sign.width - (icon === chip ? 2 : -0.5))
                    found.push(`${name}: the icon (${width.toFixed(1)}) does not fit its box (${sign.width.toFixed(1)})`);
                if (sign.left - number.right < 2) found.push(`${name}: ${(sign.left - number.right).toFixed(1)} px to the number`);
            }
        }
        return [...new Set(found)];
    });
    expect(problems).toEqual([]);
});
