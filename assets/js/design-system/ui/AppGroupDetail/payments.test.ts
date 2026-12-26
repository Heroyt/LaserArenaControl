// @vitest-environment happy-dom
/** The money of the group's detail: its own sums, and the same as today's page gives for the same players. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    cancelPaid,
    cents,
    formatCzk,
    markPaid,
    paymentRows,
    setPriceGroup,
    storedPayments,
    summarize,
    type PaymentRow,
    type PaymentSummary,
    type PriceGroup,
    type StoredPayment,
} from './payments';

// Today's loaders make Bootstrap modals as soon as they are imported; the sums need none.
vi.mock('../../../loaders', () => ({ startLoading: () => {}, stopLoading: () => {} }));

/** A player of today's detail, as `/gameGroups` lists them. */
interface TodayPlayerData {
    asciiName: string;
    name: string;
    gameCodes: string[];
}
type Ignore = (player: TodayPlayer) => void;
interface TodayPlayer {
    player: TodayPlayerData;
    payment: StoredPayment;
    setPayment(payment: StoredPayment): void;
}
type TodayPlayerClass = new (
    player: TodayPlayerData,
    table: HTMLTableElement,
    active: Map<number, PriceGroup>,
    all: Map<number, PriceGroup>,
    selected: Ignore,
    deselected: Ignore,
    changed: Ignore,
) => TodayPlayer;

// Today's classes, loaded with `import.meta.glob`, so the strict type check of the Vue code does not follow them.
const load = async (modules: Record<string, () => Promise<unknown>>) => (await Object.values(modules)[0]!()) as Record<string, unknown>;
const GroupDetailPlayer = (await load(import.meta.glob('../../../pages/newGame/groupDetail.ts')))['GroupDetailPlayer'] as TodayPlayerClass;
const NewGameGroup = (await load(import.meta.glob('../../../pages/newGame/groups.ts')))['default'] as { prototype: object };
const row = (key: string, played: number, paid: number, priceGroupId: number | null = 1): PaymentRow => ({
    key,
    name: key,
    played,
    paid,
    priceGroupId,
});
const categories: PriceGroup[] = [
    { id: 1, name: 'Dospělí', price: 99.9 },
    { id: 2, name: 'Děti', price: 0.29 },
    { id: 3, name: 'Zrušená', price: 1234.5 },
];

describe('sums', () => {
    it('adds up the unpaid games by category in hundredths, without floating point drift', () => {
        const summary = summarize([row('a', 3, 0), row('b', 5, 2, 2), row('c', 1, 1), row('d', 7, 0, 3)], categories, true);
        expect(summary.lines).toEqual([
            { id: 1, name: 'Dospělí', played: 4, unpaid: 3, playedCents: 39960, unpaidCents: 29970 },
            { id: 2, name: 'Děti', played: 5, unpaid: 3, playedCents: 145, unpaidCents: 87 },
            { id: 3, name: 'Zrušená', played: 7, unpaid: 7, playedCents: 864150, unpaidCents: 864150 },
        ]);
        expect(summary.totalCents).toBe(29970 + 87 + 864150);
        expect(summary).toMatchObject({ played: 16, unpaid: 13 });
    });

    it('takes a price back to the hundredths the database stores', () => {
        for (let hundredths = 0; hundredths <= 100_000; hundredths++) {
            if (cents(hundredths / 100) !== hundredths) throw new Error(`price ${hundredths / 100}`);
        }
    });

    it('counts a player without a category in the games only', () => {
        const summary = summarize([row('a', 2, 0, 9), row('b', 1, 0, null)], categories, true);
        expect(summary).toEqual({ lines: [], played: 3, unpaid: 3, totalCents: 0 });
    });

    it('counts games only when the arena has no price category', () => {
        expect(summarize([row('a', 4, 1, null), row('b', 2, 0, null)], [], false)).toEqual({ lines: [], played: 6, unpaid: 5, totalCents: null });
    });

    it('writes crowns with two decimals', () => {
        // The separators and the symbol are the browser's: compare the digits.
        expect(formatCzk(29970).replace(/[^\d]/g, '')).toBe('29970');
        expect(formatCzk(5).replace(/[^\d]/g, '')).toBe('005');
    });
});

describe('paid and cancelled', () => {
    const rows = [row('a', 3, 1), row('b', 5, 5), row('c', 2, 0)];

    it('paid means all games of the chosen players, the others stay', () => {
        expect(markPaid(rows, ['a', 'c']).map((r) => r.paid)).toEqual([3, 5, 2]);
    });

    it('cancel means nothing is paid', () => {
        expect(cancelPaid(rows, ['a', 'b']).map((r) => r.paid)).toEqual([0, 0, 0]);
    });

    it('sets the category of the chosen players', () => {
        expect(setPriceGroup(rows, ['b'], 2).map((r) => r.priceGroupId)).toEqual([1, 2, 1]);
    });
});

describe('rows and stored payments', () => {
    const players = [
        { asciiName: 'Zorro', name: 'Zorro', gameCodes: ['g1', 'g2', 'g3'] },
        { asciiName: 'Cestmir', name: 'Čestmír', gameCodes: ['g1'] },
        { asciiName: 'Alpha', name: 'Alpha', gameCodes: ['g1', 'g2'] },
    ];

    it('sorts by name, counts the games and gives the first category', () => {
        expect(paymentRows(players, {}, categories)).toEqual([
            { key: 'Alpha', name: 'Alpha', played: 2, paid: 0, priceGroupId: 1 },
            { key: 'Cestmir', name: 'Čestmír', played: 1, paid: 0, priceGroupId: 1 },
            { key: 'Zorro', name: 'Zorro', played: 3, paid: 0, priceGroupId: 1 },
        ]);
    });

    it("counts the group's games as played and takes what is paid from the stored payment", () => {
        // Paid for two games; a third was played since.
        const stored = { Zorro: { playerName: 'Zorro', gamesPlayed: 2, gamesPaid: 2, priceGroupId: null } };
        const zorro = paymentRows(players, stored, categories)[2]!;
        expect(zorro).toEqual({ key: 'Zorro', name: 'Zorro', played: 3, paid: 2, priceGroupId: 1 });
        expect(summarize([zorro], categories, true)).toMatchObject({ played: 3, unpaid: 1, totalCents: 9990 });
    });

    it('owes nothing, not less, for a game removed from the group after paying, and keeps the surplus', () => {
        const stored = { Alpha: { playerName: 'Alpha', gamesPlayed: 3, gamesPaid: 3, priceGroupId: 1 } };
        const [alpha, cestmir] = paymentRows(players, stored, categories);
        expect(alpha).toMatchObject({ played: 2, paid: 3 });
        // The surplus of one does not pay the other's game.
        expect(summarize([alpha!, cestmir!], categories, true)).toMatchObject({ played: 3, unpaid: 1, totalCents: 9990 });
        const paid = markPaid([alpha!, cestmir!], ['Alpha', 'Cestmir']);
        expect(paid.map((r) => r.paid)).toEqual([3, 1]);
        expect(storedPayments(paid).Alpha).toMatchObject({ gamesPlayed: 2, gamesPaid: 3 });
    });

    it('charges a renamed player and one without a record for all their games', () => {
        const stored = { Zoro: { playerName: 'Zoro', gamesPlayed: 3, gamesPaid: 3, priceGroupId: 2 } };
        const rows = paymentRows(players, stored, categories);
        expect(rows.map((r) => [r.key, r.paid, r.priceGroupId])).toEqual([
            ['Alpha', 0, 1],
            ['Cestmir', 0, 1],
            ['Zorro', 0, 1],
        ]);
        expect(summarize(rows, categories, true)).toMatchObject({ unpaid: 6, totalCents: 6 * 9990 });
        // The record under the old name is not overwritten by the merge of the new ones.
        expect({ ...stored, ...storedPayments(rows) }.Zoro.gamesPaid).toBe(3);
    });

    it('writes back what the server keeps', () => {
        expect(storedPayments([row('a', 3, 1, 2)])).toEqual({ a: { playerName: 'a', gamesPlayed: 3, gamesPaid: 1, priceGroupId: 2 } });
    });
});

// The sums are a private method of today's page: called on a fake of the parts it reads.
const updateCounts = Reflect.get(NewGameGroup.prototype, 'updateCounts');
if (typeof updateCounts !== 'function') throw new Error("today's updateCounts() is gone");

/** Today's page: the rows of `GroupDetailPlayer` and the sums of `NewGameGroup.updateCounts()`, run on a fake modal. */
function today(players: TodayPlayerData[], stored: Record<string, StoredPayment>, active: PriceGroup[], all: PriceGroup[]) {
    const table = document.createElement('table');
    table.append(document.createElement('tbody'));
    const info = document.createElement('div');
    info.dataset.playedLabel = 'Played';
    info.dataset.unpaidLabel = 'Unpaid';
    info.dataset.topayLabel = 'To pay';
    const activeMap = new Map(active.map((g) => [g.id, g]));
    const allMap = new Map(all.map((g) => [g.id, g]));
    const rows = [...players]
        .sort((a, b) => a.name.localeCompare(b.name))
        .map((player) => {
            const item = new GroupDetailPlayer(
                player,
                table,
                activeMap,
                allMap,
                () => {},
                () => {},
                () => {},
            );
            if (player.asciiName in stored) item.setPayment(structuredClone(stored[player.asciiName]));
            return item;
        });
    const page = {
        groupDetailPaidBtn: document.createElement('button'),
        groupDetailCancelBtn: document.createElement('button'),
        groupDetailSelectAll: document.createElement('input'),
        groupDetailPaymentInfo: info,
        priceGroups: activeMap,
        priceGroupsAll: allMap,
        groupPlayers: new Map(rows.map((r) => [r.player.asciiName, r])),
        selectedPlayers: new Set<TodayPlayer>(),
    };
    return {
        rows,
        /** The footer's text with the chosen players. */
        sums(keys: string[]) {
            page.selectedPlayers = new Set(rows.filter((r) => keys.includes(r.player.asciiName)));
            updateCounts.call(page);
            return info.textContent;
        },
    };
}

/** The new summary written the way today's footer writes it. */
function written(summary: PaymentSummary): string {
    if (summary.totalCents === null) {
        const played = summary.played === summary.unpaid ? '' : `Played: ${summary.played}`;
        return `${played}Unpaid: ${summary.unpaid}`;
    }
    const lines = summary.lines.map((line) => {
        const played = line.played === line.unpaid ? '' : `Played: ${line.played} (${formatCzk(line.playedCents)})`;
        return `${line.name}:${played}Unpaid: ${line.unpaid} (${formatCzk(line.unpaidCents)})`;
    });
    return `${lines.join('')}To pay: ${formatCzk(summary.totalCents)}`;
}

describe('the same sums as today, with no game added or removed since the payment', () => {
    beforeEach(() => {
        vi.spyOn(console, 'log').mockImplementation(() => {});
    });

    it('for random groups, categories, stored payments and selections', () => {
        let seed = 42;
        const random = (n: number) => {
            seed = (seed * 16807) % 2147483647;
            return seed % n;
        };
        for (let run = 0; run < 60; run++) {
            const all: PriceGroup[] = Array.from({ length: random(4) }, (_, i) => ({
                id: i + 1,
                name: `Cat ${i + 1}`,
                price: random(100_000) / 100,
            }));
            const active = all.filter((_, i) => i !== 2);
            const players: TodayPlayerData[] = Array.from({ length: 1 + random(12) }, (_, i) => ({
                asciiName: `p${i}`,
                name: `P${random(20)} ${i}`,
                gameCodes: Array.from({ length: random(30) }, (_, g) => `g${g}`),
            }));
            const stored: Record<string, StoredPayment> = {};
            for (const player of players) {
                if (random(3) !== 0) continue;
                // Saved since the last game: today keeps the saved count of games, the new rows count the group's.
                const played = player.gameCodes.length;
                stored[player.asciiName] = {
                    playerName: player.name,
                    gamesPlayed: played,
                    gamesPaid: random(played + 1),
                    priceGroupId: all.length && random(4) ? 1 + random(all.length) : null,
                };
            }
            const old = today(players, stored, active, all);
            const rows = paymentRows(players, stored, active);
            expect(rows.map((r) => r.key)).toEqual(old.rows.map((r) => r.player.asciiName));
            expect(storedPayments(rows)).toEqual(Object.fromEntries(old.rows.map((r) => [r.player.asciiName, r.payment])));
            const keys = rows.filter(() => random(2)).map((r) => r.key);
            const chosen = rows.filter((r) => keys.includes(r.key));
            expect(written(summarize(chosen, all, active.length > 0))).toBe(old.sums(keys));
        }
    });
});
