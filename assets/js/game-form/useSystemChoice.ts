import { computed, toValue, type MaybeRefOrGetter, type WritableComputedRef } from 'vue';

/** The page's address for another system; the parameter is replaced, not repeated. */
export function systemHref(href: string, systemId: number): string {
    const url = new URL(href);
    url.searchParams.set('system', String(systemId));
    return url.toString();
}

/**
 * The system select: it shows the system the page is for, and another one opens the page for that system.
 *
 * @param current The page's system.
 */
export function useSystemChoice(
    current: MaybeRefOrGetter<number>,
    visit: (href: string) => void = (href) => location.assign(href),
): WritableComputedRef<number> {
    return computed({
        get: () => toValue(current),
        set: (id: number) => {
            if (id !== toValue(current)) visit(systemHref(location.href, id));
        },
    });
}
