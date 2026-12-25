// `<dialog closedby>` for a browser that does not know the attribute: light dismiss and the "none" rule, in about twenty lines.
// Removed when the attribute reaches Baseline Widely.
export function installClosedby(): void {
    // A press or a click on the ::backdrop is dispatched to the dialog itself: tell it from one on the dialog's own padding.
    const outside = (event: MouseEvent, dialog: HTMLDialogElement) => {
        const box = dialog.getBoundingClientRect();
        return event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom;
    };
    let pressedOutside = false;
    document.addEventListener('pointerdown', (event) => {
        pressedOutside = event.target instanceof HTMLDialogElement && outside(event, event.target);
    });
    document.addEventListener('click', (event) => {
        const dialog = event.target;
        if (!(dialog instanceof HTMLDialogElement) || !dialog.open || dialog.getAttribute('closedby') !== 'any') return;
        // The press and the release outside: a text selection that starts in the dialog and ends on the backdrop is not a dismiss.
        // A light dismiss is a close request: `cancel` first, as the browser fires it, so that a listener can keep the dialog open.
        if (pressedOutside && outside(event, dialog) && dialog.dispatchEvent(new Event('cancel', { cancelable: true }))) dialog.close();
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
