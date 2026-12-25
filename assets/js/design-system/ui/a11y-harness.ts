import AxeBuilder from '@axe-core/playwright';
import { expect, type Page } from '@playwright/test';

/** Opens one story of the built Storybook alone (`iframe.html`), after the polyfills have run (the preview of .storybook/ loads them). */
export async function openStory(page: Page, id: string, args?: Record<string, string>) {
    const query = args
        ? `&args=${Object.entries(args)
              .map(([key, value]) => `${key}:${value}`)
              .join(';')}`
        : '';
    await page.goto(`/iframe.html?id=${id}&viewMode=story${query}`);
    await page.locator('body.sb-show-main').waitFor();
    // An Astro story renders on the server side and Storybook shows the canvas before that is done: the story is there when the canvas holds an element
    // that is not the framework's "Rendering story..." indicator (a grey status line that axe would scan as part of the page). Other frameworks never have it.
    await page.locator('#storybook-root > :not(script, style, [data-storybook-astro-loading])').first().waitFor({ state: 'attached' });
    await page.locator('[data-storybook-astro-loading]').waitFor({ state: 'detached' });
    // The preview marks the root when the loader has finished: a browser that lacks a feature has its polyfill before the test touches it.
    await page.locator('html[data-polyfills="ready"]').waitFor({ state: 'attached' });
}

/** The WCAG 2.2 A and AA rules of axe-core; no rule is disabled. */
export async function expectNoAxeViolations(page: Page, label: string) {
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const summary = results.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(' ')).join(', ')}`);
    expect(summary, `axe violations in ${label}`).toEqual([]);
}

/** The element that has the focus, as a locator-friendly description for a failure message. */
export async function focused(page: Page) {
    return page.evaluate(() => {
        const element = document.activeElement;
        return element
            ? `${element.tagName.toLowerCase()}${element.id ? `#${element.id}` : ''}[${element.textContent?.trim().slice(0, 24) ?? ''}]`
            : 'none';
    });
}

/**
 * Tab. WebKit on macOS follows Safari's setting and tabs to text fields only; Alt+Tab reaches every control there.
 * Everywhere else it is the plain Tab key, which is what a user presses.
 */
export async function pressTab(page: Page) {
    const macWebkit = page.context().browser()?.browserType().name() === 'webkit' && process.platform === 'darwin';
    await page.keyboard.press(macWebkit ? 'Alt+Tab' : 'Tab');
}
