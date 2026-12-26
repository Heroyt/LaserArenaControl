import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppBubble › a press goes through the bubble to what lies under it', async ({ page }) => {
    await openStory(page, 'lac-základ-appbubble--stavy');
    const bubble = page.locator('.app-bubble__text').first();
    const box = (await bubble.boundingBox())!;
    const hit = await page.evaluate(
        ([x, y]) => document.elementFromPoint(x!, y!)?.closest('.app-bubble') === null,
        [box.x + box.width / 2, box.y + box.height / 2],
    );
    expect(hit).toBe(true);
});
