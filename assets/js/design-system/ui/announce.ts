/**
 * What appears on the page is spoken by screen readers only from a live region that was already there: the page shell
 * (templates/inertia.latte) has the two regions; where they are missing, as in the Storybook, they are made as soon as a component
 * that announces is loaded.
 */
function region(urgent: boolean): HTMLElement {
    const id = urgent ? 'app-announcer-alert' : 'app-announcer';
    let element = document.getElementById(id);
    if (!element) {
        element = document.createElement('div');
        element.id = id;
        element.className = 'visually-hidden';
        element.setAttribute('role', urgent ? 'alert' : 'status');
        element.setAttribute('aria-atomic', 'false');
        document.body.append(element);
    }
    return element;
}

region(false);
region(true);

export function announce(text: string, urgent = false): void {
    const line = document.createElement('p');
    // After a moment: a region made just now must be in the accessibility tree before its content changes.
    setTimeout(() => {
        line.textContent = text;
        region(urgent).append(line);
        setTimeout(() => line.remove(), 10_000);
    }, 100);
}
