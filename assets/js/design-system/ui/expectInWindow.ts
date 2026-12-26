import { expect, type Page } from '@playwright/test';

/** Screen widths a panel or dialog is checked at: from the narrowest phone to the widest desktop of the page. */
export const WIDTHS = [320, 375, 600, 834, 1180, 1366, 1600] as const;

/**
 * Nothing of the element reaches past the window, and nothing in it overflows or scrolls sideways. A tab on a panel's
 * edge stands outside the panel by design: it is held to the window only.
 */
export async function expectInWindow(page: Page, selector: string, label: string) {
    const root = page.locator(selector).first();
    await expect(root).toBeVisible();
    const read = () =>
        root.evaluate((element) => {
            const out: string[] = [];
            const width = document.documentElement.clientWidth;
            if (document.documentElement.scrollWidth > width) out.push(`the page scrolls sideways: ${document.documentElement.scrollWidth}`);
            const box = element.getBoundingClientRect();
            for (const node of [element, ...element.querySelectorAll('*')]) {
                if (!(node instanceof HTMLElement) || node.closest('.visually-hidden') || !node.getClientRects().length) continue;
                if (getComputedStyle(node).visibility === 'hidden') continue;
                // Read, not seen: a title clipped away as `.visually-hidden` does.
                if (getComputedStyle(node).clipPath === 'inset(50%)') continue;
                const name = `${node.tagName.toLowerCase()}.${node.className}`;
                const rect = node.getBoundingClientRect();
                if (rect.left < -0.5 || rect.right > width + 0.5) out.push(`${name} leaves the window: ${rect.left}..${rect.right}`);
                if (!node.closest('.app-drawer__edge') && (rect.left < box.left - 0.5 || rect.right > box.right + 0.5))
                    out.push(`${name} sticks out: ${Math.round(rect.left)}..${Math.round(rect.right)}`);
                // A field scrolls its own text; the dialog of a drawer lets the tab stand on its edge.
                if (node.matches('input, select, textarea, .app-drawer')) continue;
                if (node.clientWidth && node.scrollWidth > node.clientWidth + 1)
                    out.push(`${name} overflows: ${node.scrollWidth} > ${node.clientWidth}`);
            }
            return out;
        });
    await expect.poll(read, { message: label }).toEqual([]);
}

/** Every width, the window keeping its height. */
export async function expectInWindowAtAll(page: Page, selector: string, label: string, height = 700) {
    for (const width of WIDTHS) {
        await page.setViewportSize({ width, height });
        await expectInWindow(page, selector, `${label} at ${width} px`);
    }
}
