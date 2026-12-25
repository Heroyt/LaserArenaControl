import { describe, expect, it, vi } from 'vitest';
import { expiredPolyfills, loadPolyfills, polyfills, type Polyfill } from './polyfills';

describe('deletion dates', () => {
    it('keeps no entry past its date (this fails the build once a date has passed: remove the entry in a kit minor)', () => {
        const expired = expiredPolyfills().map((entry) => `${entry.feature} (${entry.removeAfter})`);
        expect(expired).toEqual([]);
    });

    it('gives every entry a valid date or a stated removal event', () => {
        for (const entry of polyfills) {
            if (entry.removeAfter === null) {
                expect(entry.removeWhen, entry.feature).toBeTruthy();
            } else {
                expect(entry.removeAfter, entry.feature).toMatch(/^\d{4}-\d{2}-\d{2}$/);
                expect(Number.isNaN(Date.parse(entry.removeAfter)), entry.feature).toBe(false);
            }
        }
    });

    it('reports an entry from the day after its date, not on the day', () => {
        const entry: Polyfill = {
            feature: 'x',
            removeAfter: '2027-07-27',
            supported: () => true,
            load: async () => {},
        };
        expect(expiredPolyfills([entry], new Date('2027-07-27T12:00:00Z'))).toEqual([]);
        expect(expiredPolyfills([entry], new Date('2027-07-28T00:00:01Z'))).toEqual([entry]);
    });

    it('carries the dates of the plan', () => {
        const dates = Object.fromEntries(polyfills.map((entry) => [entry.feature, entry.removeAfter]));
        expect(dates['popover']).toBe('2027-07-27');
        expect(dates['invoker commands (command, commandfor)']).toBe('2028-06-12');
        expect(dates['anchor positioning']).toBe('2028-07-13');
    });
});

describe('loadPolyfills', () => {
    const entry = (supported: boolean, load = vi.fn(async () => {})): Polyfill => ({
        feature: supported ? 'present' : 'missing',
        removeAfter: '2099-01-01',
        supported: () => supported,
        load,
    });

    it('does nothing outside a browser', async () => {
        const load = vi.fn(async () => {});
        expect(await loadPolyfills([entry(false, load)])).toEqual([]);
        expect(load).not.toHaveBeenCalled();
    });

    it('loads only what the browser lacks', async () => {
        vi.stubGlobal('window', {});
        try {
            const present = vi.fn(async () => {});
            const missing = vi.fn(async () => {});
            expect(await loadPolyfills([entry(true, present), entry(false, missing)])).toEqual(['missing']);
            expect(present).not.toHaveBeenCalled();
            expect(missing).toHaveBeenCalledOnce();
        } finally {
            vi.unstubAllGlobals();
        }
    });
});
