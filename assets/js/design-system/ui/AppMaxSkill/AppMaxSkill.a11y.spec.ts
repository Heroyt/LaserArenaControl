import { expect, test } from '@playwright/test';

import { openStory } from '../a11y-harness';

test('AppMaxSkill › a press switches between three and six, the name says which', async ({ page }) => {
    await openStory(page, 'lac-nová-hra-appmaxskill--stavy');
    const button = page.locator('[data-theme="light"] .app-max-skill').first();
    await expect(button).toHaveAccessibleName(/3$/);
    await button.focus();
    await page.keyboard.press('Enter');
    await expect(button).toHaveAccessibleName(/6$/);
    await expect(button).toBeFocused();
});
