import './AppTooltip/AppTooltip.css';
import './tooltips.css';

/**
 * One dark hint for every control with `data-tooltip` (AppTooltip's look), made on the first use: a table of twenty vests
 * costs no instance per control. Shown on hover of a mouse or pen and on keyboard focus, not by a finger; Esc hides it and
 * the pointer can move onto it. It says nothing to a screen reader: the control's accessible name already does.
 */
const DELAY = 300;
let installed = false;
let bubble: HTMLElement | undefined;
let owner: Element | null = null;
let timer: ReturnType<typeof setTimeout> | undefined;

const target = (node: EventTarget | null) => (node instanceof Element ? node.closest('[data-tooltip]') : null);

function hide() {
    clearTimeout(timer);
    owner = null;
    if (bubble?.matches(':popover-open')) bubble.hidePopover();
}

function show(control: Element) {
    // A control under AppTooltip has its own bubble (the engine marks its trigger).
    if (control.hasAttribute('data-grace-area-trigger')) return;
    const text = control.getAttribute('data-tooltip');
    if (!text || !control.isConnected) return hide();
    if (!bubble) {
        bubble = document.createElement('div');
        bubble.className = 'app-tooltip app-tooltip--shared';
        bubble.dataset.bubble = '';
        bubble.popover = 'manual';
        bubble.setAttribute('aria-hidden', 'true');
    }
    // Inside a modal dialog, the only part of the page a pointer reaches then.
    const host = control.closest('dialog[open]') ?? document.body;
    if (bubble.parentElement !== host) host.append(bubble);
    bubble.textContent = text;
    if (!bubble.matches(':popover-open')) bubble.showPopover();
    owner = control;
    const at = control.getBoundingClientRect();
    const box = bubble.getBoundingClientRect();
    const above = at.top - box.height - 6;
    bubble.dataset.side = above >= 4 ? 'top' : 'bottom';
    bubble.style.top = `${above >= 4 ? above : at.bottom + 6}px`;
    const left = Math.min(Math.max(4, at.left + at.width / 2 - box.width / 2), document.documentElement.clientWidth - box.width - 4);
    bubble.style.left = `${left}px`;
    bubble.style.setProperty('--arrow', `${at.left + at.width / 2 - left}px`);
}

function later(action: () => void, delay: number) {
    clearTimeout(timer);
    timer = setTimeout(action, delay);
}

export function installTooltips(): void {
    if (installed || typeof document === 'undefined') return;
    installed = true;
    document.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch') return;
        const control = target(event.target);
        if (control && control !== owner) later(() => show(control), DELAY);
        else if (control || bubble?.contains(event.target as Node)) clearTimeout(timer);
    });
    document.addEventListener('pointerout', (event) => {
        const to = event.relatedTarget as Node | null;
        if (to && (owner?.contains(to) || bubble?.contains(to))) return;
        if (target(event.target) || bubble?.contains(event.target as Node)) later(hide, 100);
    });
    document.addEventListener('focusin', (event) => {
        const control = target(event.target);
        if (control && (event.target as Element).matches(':focus-visible')) {
            clearTimeout(timer);
            show(control);
        }
    });
    document.addEventListener('focusout', hide);
    // A press acts: the hint is in the way then. A scroll moves the control from under it.
    document.addEventListener('pointerdown', hide, true);
    document.addEventListener('scroll', hide, true);
    document.addEventListener(
        'keydown',
        (event) => {
            if (event.key !== 'Escape' || !bubble?.matches(':popover-open')) return;
            // Esc belongs to the hint: a dialog around it stays.
            event.preventDefault();
            hide();
        },
        true,
    );
}
