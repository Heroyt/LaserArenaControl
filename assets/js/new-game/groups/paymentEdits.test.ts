import type { PaymentRow } from '@/design-system';
import { describe, expect, it } from 'vitest';
import { mergeEdits, noteEdits, settleEdits, shownRows, unsaved, type PaymentEdits } from './paymentEdits';

const row = (key: string, paid: number, priceGroupId = 1): PaymentRow => ({ key, name: key, played: 5, paid, priceGroupId });
const edit = (before: PaymentRow[], after: PaymentRow[], edits: PaymentEdits = new Map()) => noteEdits(edits, before, after);

describe('payments changed here over payments stored by now', () => {
    it('writes only the changed fields: a price category set elsewhere stays beside a payment made here', () => {
        const edits = edit([row('ann', 0), row('bob', 0)], [row('ann', 5), row('bob', 0)]);
        expect(mergeEdits([row('ann', 0, 2), row('bob', 3)], edits)).toEqual({ written: [row('ann', 5, 2)], conflicts: [] });
    });

    it('leaves a player whose changed field somebody else set to another value, and says so', () => {
        const edits = edit([row('ann', 3), row('bob', 0)], [row('ann', 0), row('bob', 5)]);
        expect(mergeEdits([row('ann', 4), row('bob', 0)], edits)).toEqual({ written: [row('bob', 5)], conflicts: ['ann'] });
    });

    it('has nothing to write when the other one made the same change', () => {
        const edits = edit([row('ann', 0)], [row('ann', 5)]);
        expect(mergeEdits([row('ann', 5)], edits)).toEqual({ written: [], conflicts: [] });
    });

    it('asks for nothing when a change was taken back before it was saved', () => {
        const paid = edit([row('ann', 0)], [row('ann', 5)]);
        const back = edit(shownRows([row('ann', 0)], paid), [row('ann', 0)], paid);
        expect(unsaved(back).size).toBe(0);
    });

    it('saves a change taken back while the first one was being saved', () => {
        const paid = edit([row('ann', 0)], [row('ann', 5)]);
        const saved = unsaved(paid);
        const back = edit(shownRows([row('ann', 0)], paid), [row('ann', 0)], paid);
        const left = unsaved(settleEdits(back, saved));
        expect(mergeEdits([row('ann', 5)], left)).toEqual({ written: [row('ann', 0)], conflicts: [] });
    });

    it('drops what was not stored, so the rows show what is', () => {
        const paid = edit([row('ann', 0)], [row('ann', 5)]);
        expect(shownRows([row('ann', 1)], settleEdits(paid, unsaved(paid), ['ann']))).toEqual([row('ann', 1)]);
    });
});

describe('a change taken back', () => {
    it('shows what is stored by now, not the value it started from', () => {
        const there = edit([row('ann', 0, 1)], [row('ann', 0, 2)]);
        const back = edit([row('ann', 0, 2)], [row('ann', 0, 1)], there);
        expect(shownRows([row('ann', 0, 3)], back)).toEqual([row('ann', 0, 3)]);
    });

    it('is no conflict when changed again over what somebody else stored meanwhile', () => {
        const paid = edit([row('ann', 0)], [row('ann', 5)]);
        const back = edit(shownRows([row('ann', 0)], paid), [row('ann', 0)], paid);
        const again = edit(shownRows([row('ann', 2)], back), [row('ann', 4)], back);
        expect(mergeEdits([row('ann', 2)], again)).toEqual({ written: [row('ann', 4)], conflicts: [] });
    });
});
