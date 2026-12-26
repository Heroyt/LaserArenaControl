/**
 * The money of a group's detail, as the Latte page counts it (`pages/newGame/groups.ts`, `groupDetail.ts`).
 *
 * Rounding, all of it:
 * - A price arrives as a number with two decimals (`PriceGroup::getPrice()`, stored as a whole number of hundredths).
 *   `cents()` turns it back into that whole number (`Math.round(price * 100)`), so sums are exact integers.
 * - `formatCzk()` divides by 100 once and lets `Intl` write two decimals (half away from zero); with whole hundredths
 *   there is nothing left to round.
 */

export interface PriceGroup {
    id: number;
    name: string;
    price: number;
}

/** A player of the group's detail: games played and paid, and the price category (null without categories). */
export interface PaymentRow {
    key: string;
    name: string;
    played: number;
    paid: number;
    priceGroupId: number | null;
}

/** A player's stored payment, `meta.payment[asciiName]` of the group. */
export interface StoredPayment {
    playerName: string;
    gamesPlayed: number;
    gamesPaid: number;
    priceGroupId: number | null;
}

export interface PaymentLine {
    id: number;
    name: string;
    played: number;
    unpaid: number;
    playedCents: number;
    unpaidCents: number;
}

export interface PaymentSummary {
    /** By price category, in the order of the categories; empty without categories. */
    lines: PaymentLine[];
    /** Games of the selected players, also of those without a category. */
    played: number;
    unpaid: number;
    /** What is left to pay; null without categories. */
    totalCents: number | null;
}

/**
 * The rows of the detail: players by name (the browser's order). Games played are always the group's games, games paid
 * and the category come from the stored payment; a player without a category gets the first active one. A player without
 * a stored payment (also a renamed one: payments are kept by name) has paid nothing.
 */
export function paymentRows(
    players: readonly { asciiName: string; name: string; gameCodes: readonly string[] }[],
    stored: Readonly<Record<string, StoredPayment>>,
    priceGroups: readonly PriceGroup[],
): PaymentRow[] {
    const first = priceGroups[0]?.id ?? null;
    return [...players]
        .sort((a, b) => a.name.localeCompare(b.name))
        .map(({ asciiName, name, gameCodes }) => {
            const saved = Object.hasOwn(stored, asciiName) ? stored[asciiName] : undefined;
            return { key: asciiName, name, played: gameCodes.length, paid: saved?.gamesPaid ?? 0, priceGroupId: saved?.priceGroupId || first };
        });
}

/** The rows as `meta.payment` of the group. Merge them over the stored ones: a player no longer listed keeps theirs. */
export function storedPayments(rows: readonly PaymentRow[]): Record<string, StoredPayment> {
    return Object.fromEntries(
        rows.map(({ key, name, played, paid, priceGroupId }) => [key, { playerName: name, gamesPlayed: played, gamesPaid: paid, priceGroupId }]),
    );
}

const change = (rows: readonly PaymentRow[], keys: readonly string[], patch: (row: PaymentRow) => Partial<PaymentRow>): PaymentRow[] => {
    const chosen = new Set(keys);
    return rows.map((row) => (chosen.has(row.key) ? { ...row, ...patch(row) } : row));
};

/**
 * Games still to pay. Never below zero: with games removed from the group after paying, more are paid than played; the
 * surplus stays on the record and does not lower what others owe.
 */
export const unpaidGames = ({ played, paid }: PaymentRow): number => Math.max(0, played - paid);

/** "Paid": the chosen players have paid all their games. A surplus already paid stays on the record. */
export const markPaid = (rows: readonly PaymentRow[], keys: readonly string[]) =>
    change(rows, keys, (row) => ({ paid: Math.max(row.played, row.paid) }));
/** "Cancel": the chosen players have paid nothing. */
export const cancelPaid = (rows: readonly PaymentRow[], keys: readonly string[]) => change(rows, keys, () => ({ paid: 0 }));
export const setPriceGroup = (rows: readonly PaymentRow[], keys: readonly string[], id: number) => change(rows, keys, () => ({ priceGroupId: id }));

export const cents = (price: number): number => Math.round(price * 100);

/**
 * The totals of the chosen players. `categories` are all of them, deleted ones too (a player may still carry one);
 * `priced` says whether the arena has any active category. A player whose category is gone from the list counts in the
 * games, but not in the money, as today.
 */
export function summarize(selected: Iterable<PaymentRow>, categories: readonly PriceGroup[], priced: boolean): PaymentSummary {
    const byId = new Map<number | null, { played: number; unpaid: number }>();
    let played = 0;
    let unpaid = 0;
    for (const row of selected) {
        const left = unpaidGames(row);
        played += row.played;
        unpaid += left;
        const group = byId.get(row.priceGroupId);
        if (group) {
            group.played += row.played;
            group.unpaid += left;
        } else {
            byId.set(row.priceGroupId, { played: row.played, unpaid: left });
        }
    }
    if (!priced) return { lines: [], played, unpaid, totalCents: null };

    const lines: PaymentLine[] = [];
    let totalCents = 0;
    for (const { id, name, price } of categories) {
        const group = byId.get(id);
        if (!group) continue;
        const unit = cents(price);
        totalCents += unit * group.unpaid;
        lines.push({ id, name, played: group.played, unpaid: group.unpaid, playedCents: unit * group.played, unpaidCents: unit * group.unpaid });
    }
    return { lines, played, unpaid, totalCents };
}

let czk: Intl.NumberFormat | undefined;

/** Money as today: Czech crowns written by the browser's own locale. */
export function formatCzk(amountCents: number): string {
    czk ??= new Intl.NumberFormat(undefined, { style: 'currency', currency: 'CZK' });
    return czk.format(amountCents / 100);
}
