/**
 * The scroll lock behind a modal dialog: `html[data-scroll-lock]` (base.css) is set while a `<dialog>` is open as a modal.
 * A CSS `html:has(dialog:modal)` would do it without script, but the browser re-evaluates a `:has()` anchored at the root after
 * every DOM change of the page; an attribute that script sets costs one check per change of an `open` attribute.
 * `AppDialog` calls `syncScrollLock()` itself. A native `<dialog>` of the project outside `AppDialog` calls `watchScrollLock()` once, early,
 * next to `loadPolyfills()`.
 */

/** Sets or clears `data-scroll-lock` on the root by whether a modal dialog is open now. */
export function syncScrollLock(): void {
    if (typeof document === 'undefined') return;
    document.documentElement.toggleAttribute('data-scroll-lock', document.querySelector('dialog:modal') !== null);
}

/** Keeps `data-scroll-lock` in step with every `<dialog>` of the document, whoever opens it (`showModal()`, an invoker command, a library). Returns the stop function. */
export function watchScrollLock(): () => void {
    if (typeof document === 'undefined') return () => {};
    const observer = new MutationObserver(syncScrollLock);
    observer.observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open'] });
    syncScrollLock();
    return () => observer.disconnect();
}
