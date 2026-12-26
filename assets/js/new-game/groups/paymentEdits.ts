/**
 * What the operator changed in a group's detail and has not saved yet: by player and field, the value seen when it was
 * changed and the one wanted. A save writes only these, over what the server holds by then.
 */
import type { PaymentRow } from '@/design-system';

const FIELDS = ['paid', 'priceGroupId'] as const;
type Field = (typeof FIELDS)[number];
type Change = { from: number | null; to: number | null };
export type PaymentEdits = ReadonlyMap<string, Partial<Record<Field, Change>>>;

/** The rows as the detail shows them: the server's with the operator's changes over them. */
export function shownRows(rows: readonly PaymentRow[], edits: PaymentEdits): PaymentRow[] {
    return rows.map((row) => {
        const edit = edits.get(row.key);
        if (!edit) return row;
        return {
            ...row,
            // A field changed and changed back is no change: what is stored by now shows.
            paid: edit.paid && edit.paid.from !== edit.paid.to ? edit.paid.to! : row.paid,
            priceGroupId: edit.priceGroupId && edit.priceGroupId.from !== edit.priceGroupId.to ? edit.priceGroupId.to : row.priceGroupId,
        };
    });
}

/** The edits with what an action changed between the rows shown before and after it (same order). */
export function noteEdits(edits: PaymentEdits, shown: readonly PaymentRow[], after: readonly PaymentRow[]): PaymentEdits {
    const next = new Map(edits);
    after.forEach((row, i) => {
        const before = shown[i]!;
        for (const field of FIELDS) {
            if (row[field] === before[field]) continue;
            const edit = next.get(row.key);
            const pending = edit?.[field];
            // One taken back asks for nothing: the next change starts from what is shown now.
            const from = pending && pending.from !== pending.to ? pending.from : before[field];
            next.set(row.key, { ...edit, [field]: { from, to: row[field] } });
        }
    });
    return next;
}

/** The edits that ask for something else than was seen. */
export function unsaved(edits: PaymentEdits): PaymentEdits {
    const pending = new Map<string, Partial<Record<Field, Change>>>();
    for (const [key, edit] of edits) {
        const changed = FIELDS.filter((field) => edit[field] && edit[field].from !== edit[field].to);
        if (changed.length) pending.set(key, Object.fromEntries(changed.map((field) => [field, edit[field]])));
    }
    return pending;
}

/**
 * The edits over the server's rows of now. A field somebody else changed to another value than the one seen and the one
 * wanted is a conflict: that player is not written at all, so no payment is written over without anybody knowing.
 */
export function mergeEdits(current: readonly PaymentRow[], edits: PaymentEdits): { written: PaymentRow[]; conflicts: string[] } {
    const written: PaymentRow[] = [];
    const conflicts: string[] = [];
    for (const row of current) {
        const edit = edits.get(row.key);
        if (!edit) continue;
        const merged = { ...row };
        let conflict = false;
        let changed = false;
        for (const field of FIELDS) {
            const change = edit[field];
            if (!change || row[field] === change.to) continue;
            if (row[field] !== change.from) conflict = true;
            changed = true;
            merged[field] = change.to!;
        }
        if (conflict) conflicts.push(row.key);
        else if (changed) written.push(merged);
    }
    return { written, conflicts };
}

/**
 * The edits left after a save of `saved`: what was saved (or given up) is gone, and a field changed again meanwhile
 * is now a change from the saved value.
 */
export function settleEdits(edits: PaymentEdits, saved: PaymentEdits, given: readonly string[] = []): PaymentEdits {
    const next = new Map(edits);
    for (const [key, done] of saved) {
        const edit = { ...next.get(key) };
        for (const field of FIELDS) {
            const change = edit[field];
            if (!done[field] || !change) continue;
            if (given.includes(key) || change.to === done[field].to) delete edit[field];
            else edit[field] = { from: done[field].to, to: change.to };
        }
        if (Object.keys(edit).length) next.set(key, edit);
        else next.delete(key);
    }
    return next;
}
