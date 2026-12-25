// `<dialog closedby>` for a browser that does not know the attribute: light dismiss and the "none" rule, in about ten lines.
// Removed when the attribute reaches Baseline Widely.
export function installClosedby(): void {
    document.addEventListener('click', (event) => {
        const dialog = event.target;
        if (!(dialog instanceof HTMLDialogElement) || !dialog.open || dialog.getAttribute('closedby') !== 'any') return;
        // A click on the ::backdrop is dispatched to the dialog itself: tell it from a click on the dialog's own padding.
        const box = dialog.getBoundingClientRect();
        const outside = event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom;
        // A light dismiss is a close request: `cancel` first, as the browser fires it, so that a listener can keep the dialog open.
        if (outside && dialog.dispatchEvent(new Event('cancel', { cancelable: true }))) dialog.close();
    });
    // Esc on a dialog that nobody but the program may close.
    document.addEventListener(
        'cancel',
        (event) => {
            if (event.target instanceof HTMLDialogElement && event.target.getAttribute('closedby') === 'none') {
                event.preventDefault();
            }
        },
        true,
    );
}
