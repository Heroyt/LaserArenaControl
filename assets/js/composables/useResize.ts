import { onBeforeUnmount, onMounted, type ShallowRef } from 'vue';

/**
 * Calls `measure` with the element once it is in the page (before it is painted) and whenever its size changes; `gone` when it
 * leaves.
 */
export function useResize(element: Readonly<ShallowRef<HTMLElement | null>>, measure: (element: HTMLElement) => void, gone?: () => void): void {
    let sizes: ResizeObserver | undefined;
    onMounted(() => {
        const target = element.value!;
        measure(target);
        sizes = new ResizeObserver(() => measure(target));
        sizes.observe(target, { box: 'border-box' });
    });
    onBeforeUnmount(() => {
        sizes?.disconnect();
        gone?.();
    });
}
