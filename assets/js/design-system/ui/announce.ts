/**
 * What appears on the page is spoken by screen readers only from a live region that was already there: the page shell
 * (templates/inertia.latte) has the two regions; where they are missing, as in the Storybook, they are made as soon as a component
 * that announces is loaded.
 */
function region(urgent: boolean, modal?: HTMLDialogElement): HTMLElement {
    const id = urgent ? 'app-announcer-alert' : 'app-announcer';
    let element = modal ? modal.querySelector<HTMLElement>(`[data-announcer="${id}"]`) : document.getElementById(id);
    if (!element) {
        element = document.createElement('div');
        if (modal) element.dataset.announcer = id;
        else element.id = id;
        element.className = 'visually-hidden';
        element.setAttribute('role', urgent ? 'alert' : 'status');
        element.setAttribute('aria-atomic', 'false');
        (modal ?? document.body).append(element);
    }
    return element;
}

region(false);
region(true);

/** A modal dialog makes the rest of the page inert, the page's live regions with it. */
const openModal = () => [...document.querySelectorAll<HTMLDialogElement>('dialog:modal')].at(-1);

/** The parts as sentences one after another, the empty ones left out. */
export const sentences = (parts: string[]): string =>
    parts
        .map((part) => part.trim().replace(/[.:]$/, ''))
        .filter(Boolean)
        .join('. ') + '.';

export function announce(text: string, urgent = false): void {
    const line = document.createElement('p');
    // After a moment: a region made just now must be in the accessibility tree before its content changes. A dialog opened
    // meanwhile takes another region, which gets its moment too.
    const after = (made: HTMLElement) =>
        setTimeout(() => {
            const current = region(urgent, openModal());
            if (current !== made) return void after(current);
            line.textContent = text;
            current.append(line);
            setTimeout(() => line.remove(), 10_000);
        }, 100);
    after(region(urgent, openModal()));
}
