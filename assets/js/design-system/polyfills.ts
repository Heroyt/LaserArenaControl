/**
 * The polyfill loader: feature-detects each feature and imports its polyfill only where it is missing.
 * Every entry carries the date after which it is deleted from the kit; the kit's tests fail once a date has passed and the entry is
 * still here. A project never imports a polyfill itself (docs: Browser support): it calls `loadPolyfills()` once, early.
 */
export interface Polyfill {
    /** The feature this fills, as the kit's changelog names it. */
    feature: string;
    /** The polyfill's date of deletion, `YYYY-MM-DD`: 30 months after the feature became Baseline Newly. `null`: see `removeWhen`. */
    removeAfter: string | null;
    /** Used instead of a date where none was set: the event that removes the entry. */
    removeWhen?: string;
    /** True where the browser has the feature. */
    supported: () => boolean;
    /** Imports and applies the polyfill. */
    load: () => Promise<void>;
}

export const polyfills = [
    {
        feature: 'popover',
        removeAfter: '2027-07-27',
        supported: () => 'popover' in HTMLElement.prototype,
        load: async () => (await import('@oddbird/popover-polyfill/fn')).apply(),
    },
    {
        feature: 'invoker commands (command, commandfor)',
        removeAfter: '2028-06-12',
        supported: () => 'commandForElement' in HTMLButtonElement.prototype,
        load: async () => (await import('invokers-polyfill/fn')).apply(),
    },
    {
        feature: 'anchor positioning',
        removeAfter: '2028-07-13',
        supported: () => CSS.supports('anchor-name: --a'),
        load: async () => (await import('./polyfills/anchor')).installAnchorFallback(),
    },
    {
        feature: '<dialog closedby>',
        removeAfter: null,
        removeWhen: 'closedby reaches Baseline Widely',
        supported: () => 'closedBy' in HTMLDialogElement.prototype,
        load: async () => (await import('./polyfills/closedby')).installClosedby(),
    },
] as const satisfies readonly Polyfill[];

/** The entries whose deletion date has passed on `now`: a kit minor removes them. */
export function expiredPolyfills(entries: readonly Polyfill[] = polyfills, now: Date = new Date()): Polyfill[] {
    return entries.filter((entry) => entry.removeAfter !== null && now.getTime() > Date.parse(`${entry.removeAfter}T23:59:59Z`));
}

/** Loads each polyfill whose feature is missing, and resolves with the names of the features it filled. Does nothing outside a browser. */
export async function loadPolyfills(entries: readonly Polyfill[] = polyfills): Promise<string[]> {
    if (typeof window === 'undefined') return [];
    const missing = entries.filter((entry) => !entry.supported());
    await Promise.all(missing.map((entry) => entry.load()));
    return missing.map((entry) => entry.feature);
}
