import { expect, type Locator } from '@playwright/test';

/**
 * A popover, menu or list holds everything it shows: nothing in it scrolls sideways, sticks out of its box, or lets the box itself
 * reach past the window's edges.
 */
export async function expectContained(panel: Locator, label: string) {
    await expect(panel).toBeVisible();
    // Polled: the engine places a panel after it is shown, and again when its content changes size.
    const read = () =>
        panel.evaluate((root) => {
            const out: string[] = [];
            const box = root.getBoundingClientRect();
            const width = document.documentElement.clientWidth;
            if (box.left < -0.5 || box.right > width + 0.5) out.push(`the panel leaves the window: ${box.left}..${box.right} of ${width}`);
            for (const node of [root, ...root.querySelectorAll('*')]) {
                if (!(node instanceof HTMLElement) || node.closest('.visually-hidden') || !node.getClientRects().length) continue;
                // The engine's arrow sits outside the panel by design.
                if (node.querySelector(':scope > svg[class$="__arrow"]')) continue;
                const name = `${node.tagName.toLowerCase()}.${node.className}`;
                const style = getComputedStyle(node);
                // A textarea or a list scrolls its own text by design; a box that shows its overflow must not have one.
                if (style.overflowX === 'visible' && node.clientWidth && node.scrollWidth > node.clientWidth + 1) {
                    out.push(`${name} overflows: ${node.scrollWidth} > ${node.clientWidth}`);
                }
                const rect = node.getBoundingClientRect();
                if (rect.left < box.left - 0.5 || rect.right > box.right + 0.5) out.push(`${name} sticks out of the panel`);
            }
            return out;
        });
    await expect.poll(read, { message: label }).toEqual([]);
}
