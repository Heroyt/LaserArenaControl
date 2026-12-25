import { computed, type WritableComputedRef } from 'vue';

/**
 * The page's address for another system; the parameter is replaced, not repeated. A game asked for by `game` stays
 * with its own system.
 */
export function systemHref(href: string, systemId: number): string {
    const url = new URL(href);
    url.searchParams.set('system', String(systemId));
    url.searchParams.delete('game');
    return url.toString();
}

/**
 * The system select: it shows the system the page is for, and another one opens the page for that system.
 *
 * @param current The page's system.
 */
export function useSystemChoice(current: number, visit: (href: string) => void = (href) => location.assign(href)): WritableComputedRef<number> {
    return computed({
        get: () => current,
        set: (id: number) => {
            if (id !== current) visit(systemHref(location.href, id));
        },
    });
}
