/**
 * The page's keys: Enter or Space sends the game, Ctrl+Backspace or Delete clears the form, V folds the variations, H
 * opens and closes the help. The keys of a player's name are the name field's own (`AppPlayerName`), Ctrl+X the idle
 * screen's.
 */
import { onBeforeUnmount, onMounted } from 'vue';

export interface Shortcuts {
    /** Enter or Space with nothing focused that takes them itself. */
    send(): void;
    clear(): void;
    variations(): void;
    help(): void;
    /** The help is open: H closes it, though its panel is a dialog. */
    helpOpen(): boolean;
}

/** Where typing goes: no key there is the page's. */
const FIELDS = 'input, textarea, [contenteditable]:not([contenteditable="false"])';
/** The live panel's keys are its own. */
const OWN = '.app-live-panel';
/** A dialog, a panel or a popover over the page. */
const OVERLAY = 'dialog, .app-popover, [role="dialog"]';
/** The mark that a load or a command is done: it covers for a moment, and Enter may already mean the next step. */
const MARK = '.app-busy:not([data-state="loading"])';
/** What takes Enter or Space itself: a press there must not send the game too. */
const CONTROLS =
    'button, summary, a[href], [role="button"], [role="combobox"], [role="listbox"], [role="option"], [role="menu"], [role="menuitem"], [role="checkbox"], [role="radio"], [role="switch"], [role="slider"], [tabindex]:not(main)';

const element = (target: EventTarget | null): Element | null => (target instanceof Element ? target : null);
const covered = (): boolean => [...document.querySelectorAll('dialog[open], .app-popover')].some((overlay) => !overlay.matches(MARK));
const SEND = new Set(['Enter', 'NumpadEnter', 'Space']);

/** A browser that cannot tell whether a list is open draws the list itself and keeps the keys pressed in it. */
function isOpen(list: Element): boolean {
    try {
        return list.matches(':open');
    } catch {
        return false;
    }
}

/**
 * Enter on a selection list sends the game (choose a last game, Enter, it loads). Space opens the list, and an Enter
 * in an open list only takes the choice.
 */
function takenByList(target: Element | null, code: string): boolean {
    const list = target?.closest('select');
    return !!list && (code === 'Space' || isOpen(list));
}

export function useKeyboard(shortcuts: Shortcuts): void {
    /** The Enter or Space that went down on the page itself: its release sends. */
    let armed: string | null = null;

    function free(target: Element | null, code: string): boolean {
        const overlay = target?.closest(OVERLAY);
        if (takenByList(target, code)) return false;
        return !covered() && (!overlay || overlay.matches(MARK)) && !target?.closest(`${FIELDS}, ${OWN}, ${CONTROLS}`);
    }

    function down(event: KeyboardEvent): void {
        // A press on a button that moves the focus (a dialog's close, a removed row) is released on the page: it must
        // not send the game.
        if (SEND.has(event.code) && !event.repeat) armed = free(element(event.target), event.code) ? event.code : null;
    }

    function up(event: KeyboardEvent): void {
        const target = element(event.target);
        if (SEND.has(event.code)) {
            const sends = armed === event.code && free(target, event.code) && !event.ctrlKey && !event.altKey && !event.metaKey;
            armed = null;
            if (sends) shortcuts.send();
            return;
        }
        if (target?.closest(`${FIELDS}, ${OWN}`)) return;
        if (event.code === 'KeyH' && !event.ctrlKey && !event.altKey && !event.metaKey) {
            if (shortcuts.helpOpen() || !covered()) shortcuts.help();
            return;
        }
        if (covered()) return;
        if (event.code === 'KeyV' && !event.ctrlKey && !event.altKey && !event.metaKey) shortcuts.variations();
        else if ((event.code === 'Backspace' || event.code === 'Delete') && event.ctrlKey) shortcuts.clear();
    }

    onMounted(() => {
        document.addEventListener('keydown', down);
        document.addEventListener('keyup', up);
    });
    onBeforeUnmount(() => {
        document.removeEventListener('keydown', down);
        document.removeEventListener('keyup', up);
    });
}
