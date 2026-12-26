/**
 * The detail of one group and its payments. Games played are the group's, games paid and price categories the stored
 * payment (`meta.payment`).
 *
 * Saved is only what the operator changed, after "paid" and "cancel" and when the dialog closes. Each save reads the
 * group again and writes the changes over its payments of that moment; the server refuses it (409) when another save
 * came between, and it is done again over that one. A player somebody else changed meanwhile is left as stored, and the
 * operator is told: of two saves of one player none is lost without a word.
 */
import { useBusy } from '@/composables/useBusy';
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import {
    cancelPaid,
    markPaid,
    paymentRows,
    setPriceGroup,
    storedPayments,
    type PaymentRow,
    type PriceGroup,
    type StoredPayment,
} from '@/design-system';
import { HttpError, request } from '@/utils/http';
import { computed, ref, shallowRef } from 'vue';
import { inTurn } from './inTurn';
import { mergeEdits, noteEdits, settleEdits, shownRows, unsaved, type PaymentEdits } from './paymentEdits';
import { storedOf, type ServerGroup, type ServerPlayer } from './serverGroup';

/** How often a save is done again over a save that came between. */
const ATTEMPTS = 5;
const NONE: PaymentEdits = new Map();

/**
 * @param print Opens the print dialog with the view at the address.
 */
export function useGroupDetail(priceGroups: () => readonly PriceGroup[], print: (url: string) => Promise<void>, eventsUrl: string) {
    const busy = useBusy();
    const open = ref(false);
    const group = shallowRef<{ id: number; name: string } | null>(null);
    const stored = shallowRef<readonly PaymentRow[]>([]);
    const edits = shallowRef<PaymentEdits>(NONE);
    const rows = computed(() => shownRows(stored.value, edits.value));
    const printing = ref(false);
    /** Reads and saves go one after another, so each sees what the one before stored. */
    const queued = inTurn();

    const read = (id: number) => request<ServerGroup>(`/gameGroups/${id}`);

    /** The server's rows; `more` are players the operator changed who have left the group since. */
    function rowsOf(data: ServerGroup, more: readonly PaymentRow[] = []): PaymentRow[] {
        const players = Object.values<ServerPlayer>(data.players ?? {});
        const gone = more.filter((row) => !players.some((player) => player.asciiName === row.key));
        const extra = gone.map(({ key, name, played }) => ({ asciiName: key, name, gameCodes: Array<string>(played).fill('') }));
        return paymentRows([...players, ...extra], storedOf(data), priceGroups());
    }

    function show(id: number): Promise<void> {
        return queued(async () => {
            try {
                const data = await busy.run(() => read(id));
                group.value = { id, name: data.name };
                edits.value = NONE;
                stored.value = rowsOf(data);
                open.value = true;
            } catch (error) {
                useNotifications().notifyError(error);
            }
        });
    }

    /** A game came in: its players and games are in the detail too. */
    function reload(): void {
        void queued(async () => {
            const id = open.value ? group.value?.id : undefined;
            if (id === undefined) return;
            try {
                const data = await read(id);
                group.value = { id, name: data.name };
                stored.value = rowsOf(data);
            } catch (error) {
                useNotifications().notifyError(error);
            }
        });
    }

    async function write(id: number, saved: PaymentEdits, seen: readonly PaymentRow[]) {
        let data = await read(id);
        const changedRows = seen.filter((row) => saved.has(row.key));
        for (let attempt = 1; ; attempt++) {
            const payment: Record<string, StoredPayment> = storedOf(data);
            const { written, conflicts } = mergeEdits(rowsOf(data, changedRows), saved);
            if (!written.length) return { data, conflicts };
            const meta = { ...data.meta, payment: { ...payment, ...storedPayments(written) } };
            try {
                await request(`/gameGroups/${id}`, { method: 'POST', body: { meta, expectedPayment: payment } });
                return { data: { ...data, meta }, conflicts };
            } catch (error) {
                if (attempt === ATTEMPTS || !(error instanceof HttpError) || error.status !== 409) throw error;
                // The 409 of `POST /gameGroups/{id}` carries the group's meta as it is now.
                const refused = error.body as Pick<ServerGroup, 'meta'>;
                data = { ...data, meta: refused.meta };
            }
        }
    }

    /** False when something the operator changed was not stored. */
    function save(): Promise<boolean> {
        return queued(async () => {
            const current = group.value;
            const saved = unsaved(edits.value);
            if (!current || !saved.size) return true;
            const seen = rows.value;
            const names = (keys: Iterable<string>) => {
                const wanted = new Set(keys);
                return seen
                    .filter((row) => wanted.has(row.key))
                    .map((row) => row.name)
                    .join(', ');
            };
            // The message stays until it is read: the dialog may be closed by then.
            const tell = (content: string) => useNotifications().notify({ type: 'danger', content, autohide: false });
            try {
                const { data, conflicts } = await busy.run(() => write(current.id, saved, seen));
                stored.value = rowsOf(data);
                edits.value = settleEdits(edits.value, saved, conflicts);
                if (!conflicts.length) return true;
                tell(langText('payments.conflict', { group: current.name, names: names(conflicts) }));
            } catch (error) {
                useNotifications().notifyError(error);
                // Back to what is stored: the detail never shows a payment the server does not hold.
                edits.value = settleEdits(edits.value, saved, [...saved.keys()]);
                tell(langText('payments.notSaved', { group: current.name, names: names(saved.keys()) }));
            }
            return false;
        });
    }

    function change(action: (shown: readonly PaymentRow[]) => PaymentRow[]): void {
        edits.value = noteEdits(edits.value, rows.value, action(rows.value));
    }

    async function printList(): Promise<void> {
        const id = group.value?.id;
        if (id === undefined || printing.value) return;
        printing.value = true;
        try {
            // The list is made from what is stored.
            await save();
            await print(`/gameGroups/${id}/print`);
        } finally {
            printing.value = false;
        }
    }

    const events = useLacEvents(eventsUrl);
    events.on('game-imported', reload);
    events.onReconnect(reload);

    return {
        open,
        name: computed(() => group.value?.name ?? ''),
        rows,
        printing,
        show,
        setPriceGroup: (keys: string[], id: number) => change((shown) => setPriceGroup(shown, keys, id)),
        paid(keys: string[]): void {
            change((shown) => markPaid(shown, keys));
            void save();
        },
        cancelPaid(keys: string[]): void {
            change((shown) => cancelPaid(shown, keys));
            void save();
        },
        /** The dialog closed: a changed price category is saved now. */
        close: () => void save(),
        print: () => void printList(),
    };
}
