import { onBeforeUnmount, onMounted, useTemplateRef } from 'vue';

/**
 * The way out of a closing dialog: it is marked `data-leaving` and stays drawn until its CSS animation ends (not with
 * reduced motion). The browser closes it at once, so the focus is back, and reopening it meanwhile just opens it. A
 * script rather than `transition-behavior`, which WebKit does not apply to a dialog, and no `visibility`, under which
 * WebKit's autofocus finds nothing. `ref`: the template ref of the component whose root is the `<dialog>`.
 */
export function useLeave(ref: string): void {
    const dialog = useTemplateRef<{ $el: unknown }>(ref);
    let observer: MutationObserver | undefined;
    onMounted(() => {
        const element = dialog.value?.$el;
        if (!(element instanceof HTMLDialogElement)) return;
        observer = new MutationObserver(() => {
            if (element.open || matchMedia('(prefers-reduced-motion: reduce)').matches) delete element.dataset.leaving;
            else element.dataset.leaving = '';
        });
        observer.observe(element, { attributes: true, attributeFilter: ['open'] });
        element.addEventListener('animationend', (event) => {
            if (event.target === element) delete element.dataset.leaving;
        });
    });
    onBeforeUnmount(() => observer?.disconnect());
}
