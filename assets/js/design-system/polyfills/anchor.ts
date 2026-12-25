import { autoUpdate, computePosition, flip, offset, shift, type Placement } from '@floating-ui/dom';

// Anchor positioning for a browser without CSS anchor positioning: Floating UI places a popover that names its anchor.
// A `[popover][data-anchor="<id of the anchor>"]` gets its position while it is open; `data-placement` sets the side (default bottom-start).
// Removed with the 2028-07-13 deletion date of the polyfill table.
export function installAnchorFallback(): void {
    const stops = new WeakMap<Element, () => void>();

    document.addEventListener(
        'toggle',
        (event) => {
            const popover = event.target;
            if (!(popover instanceof HTMLElement) || !popover.matches('[popover][data-anchor]')) return;

            stops.get(popover)?.();
            stops.delete(popover);

            const anchor = document.getElementById(popover.dataset.anchor ?? '');
            if ((event as ToggleEvent).newState !== 'open' || !anchor) return;

            const placement = (popover.dataset.placement ?? 'bottom-start') as Placement;
            const update = () =>
                computePosition(anchor, popover, {
                    placement,
                    middleware: [offset(4), flip(), shift({ padding: 8 })],
                }).then(({ x, y }) => {
                    popover.style.setProperty('margin', '0');
                    popover.style.setProperty('inset', `${y}px auto auto ${x}px`);
                });
            stops.set(popover, autoUpdate(anchor, popover, update));
        },
        true,
    );
}
