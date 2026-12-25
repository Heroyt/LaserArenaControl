import { onBeforeUnmount, readonly, shallowRef, type Ref } from 'vue';

/** A player picked up to be swapped with another vest's: by the pointer (mouse, finger, pen) or by the keyboard. */
export interface SwapDrag {
    from: number;
    /** The vest that would be swapped with, null when the pointer is not over one. */
    to: number | null;
    by: 'pointer' | 'key';
    /** How far the picked up row follows the pointer. */
    offset: number;
}

/** A press becomes a drag after this many pixels, so that a tap does not lift the row. */
const SLOP = 4;
/** Within this distance from the top or bottom of the window a drag scrolls the page. */
const EDGE = 64;

/** The nearest ancestor that scrolls, or the page. */
function scrollerOf(element: Element): Element {
    for (let node = element.parentElement; node; node = node.parentElement) {
        if (node.scrollHeight > node.clientHeight && /auto|scroll/.test(getComputedStyle(node).overflowY)) return node;
    }
    return document.scrollingElement ?? document.documentElement;
}

/**
 * Drag and drop that swaps two rows (the rows stay, their players move). `list` holds one child per vest with `data-vest`.
 * The pointer is captured by the handle; Esc cancels; near the edges of the window the page scrolls.
 */
export function useSwapDrag(list: Readonly<Ref<HTMLElement | null>>, swap: (from: number, to: number) => void) {
    const drag = shallowRef<SwapDrag | null>(null);
    let stop: (() => void) | undefined;

    function vestAt(x: number, y: number): number | null {
        const box = list.value!.getBoundingClientRect();
        // Well beside the list is outside it: letting go there keeps everything as it was.
        if (x < box.left - 2 * EDGE || x > box.right + 2 * EDGE || y < box.top - EDGE || y > box.bottom + EDGE) return null;
        let nearest: number | null = null;
        let distance = Infinity;
        for (const item of list.value!.children) {
            const rect = item.getBoundingClientRect();
            const from = Math.abs(y - (rect.top + rect.height / 2));
            if (from < distance) {
                distance = from;
                nearest = Number((item as HTMLElement).dataset.vest);
            }
        }
        return nearest;
    }

    function end() {
        stop?.();
        stop = undefined;
        drag.value = null;
    }

    function drop() {
        const state = drag.value;
        end();
        if (state && state.to !== null && state.to !== state.from) swap(state.from, state.to);
    }

    /** `pointerdown` on the handle of a vest's row. */
    function press(vest: number, event: PointerEvent) {
        if (event.button !== 0 || !event.isPrimary) return;
        end();
        const handle = event.currentTarget as HTMLElement;
        const { pointerId, clientX: startX, clientY: startY } = event;
        const scroller = scrollerOf(list.value!);
        const startScroll = scroller.scrollTop;
        let x = startX;
        let y = startY;
        let frame = 0;
        handle.setPointerCapture(pointerId);
        // Focus, so that Esc reaches the handle's row and a blur elsewhere ends the drag.
        handle.focus({ preventScroll: true });

        function place() {
            const offset = y - startY + scroller.scrollTop - startScroll;
            drag.value = { from: vest, to: vestAt(x, y), by: 'pointer', offset };
        }
        function tick() {
            const speed = y < EDGE ? y - EDGE : Math.max(0, y - (window.innerHeight - EDGE));
            if (speed) {
                const before = scroller.scrollTop;
                scroller.scrollTop += speed / 4;
                if (scroller.scrollTop !== before) place();
            }
            frame = requestAnimationFrame(tick);
        }
        function onMove(move: PointerEvent) {
            if (move.pointerId !== pointerId) return;
            x = move.clientX;
            y = move.clientY;
            if (!drag.value && Math.hypot(x - startX, y - startY) < SLOP) return;
            if (!frame) frame = requestAnimationFrame(tick);
            place();
        }
        function onUp(up: PointerEvent) {
            if (up.pointerId === pointerId) drop();
        }
        function onCancel(cancel: PointerEvent) {
            if (cancel.pointerId === pointerId) end();
        }
        function onKey(key: KeyboardEvent) {
            if (key.key !== 'Escape' || !drag.value) return;
            key.preventDefault();
            key.stopPropagation();
            end();
        }
        handle.addEventListener('pointermove', onMove);
        handle.addEventListener('pointerup', onUp);
        handle.addEventListener('pointercancel', onCancel);
        window.addEventListener('keydown', onKey, true);
        stop = () => {
            cancelAnimationFrame(frame);
            handle.removeEventListener('pointermove', onMove);
            handle.removeEventListener('pointerup', onUp);
            handle.removeEventListener('pointercancel', onCancel);
            window.removeEventListener('keydown', onKey, true);
            if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
        };
    }

    /** Picks up a vest's player by the keyboard; the target starts on itself. */
    function grab(vest: number) {
        end();
        drag.value = { from: vest, to: vest, by: 'key', offset: 0 };
    }

    function aim(vest: number) {
        if (drag.value) drag.value = { ...drag.value, to: vest };
    }

    onBeforeUnmount(end);

    return { drag: readonly(drag), press, grab, aim, drop, cancel: end };
}
