/**
 * The arena's groups as the drawer and the group select list them (`/gameGroups`): read, made, renamed and switched off.
 */
import { useBusy } from '@/composables/useBusy';
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { langText } from '@/copy';
import type { GroupSummary } from '@/design-system';
import type { GroupOption } from '@/game-form/types';
import { HttpError, request } from '@/utils/http';
import { computed, getCurrentScope, onScopeDispose, shallowRef } from 'vue';
import { inTurn } from './inTurn';
import { groupSummary, type ServerGroup } from './serverGroup';

const RETRY_MS = 3000;

/**
 * @param initial The page's `groups` prop: the list until the first read; null without the feature.
 */
export function useGameGroups(initial: readonly GroupOption[] | null, eventsUrl: string) {
    const busy = useBusy();
    const listed = shallowRef<readonly GroupSummary[] | null>(null);
    /** Groups read one by one (a table's group that is switched off): listed until the page is left. */
    const kept = shallowRef<readonly GroupSummary[]>([]);
    const groups = computed(() => {
        const list = listed.value ?? [];
        return [...list, ...kept.value.filter((group) => !list.some((other) => other.id === group.id))];
    });
    const options = computed(() => {
        if (initial === null) return null;
        return listed.value === null ? initial : groups.value.map(({ id, name }) => ({ id, name }));
    });
    /** Reads and writes go one after another: a list read before a rename arrived would give the old name back. */
    const queued = inTurn();

    /** A failed read is tried once more by itself: a server that answered badly once is usually fine a moment later. */
    let again: number | undefined;
    if (getCurrentScope()) onScopeDispose(() => clearTimeout(again));

    async function read(retry = true): Promise<void> {
        clearTimeout(again);
        try {
            listed.value = (await request<ServerGroup[]>('/gameGroups')).map(groupSummary);
        } catch (error) {
            console.error(error);
            if (!retry) return;
            // Our own sentence, not the server's text.
            const content = error instanceof HttpError ? langText('shell.error.server', { status: error.status }) : langText('shell.error.network');
            useNotifications().notify({ type: 'danger', content });
            again = window.setTimeout(() => void queued(() => read(false)), RETRY_MS);
        }
    }
    const refresh = () => (initial === null ? Promise.resolve() : queued(read));

    /** A write with the indicator on; a failed one says why and reads what the server holds. */
    function write(url: string, body: Record<string, unknown>, done: () => unknown, kind: 'small' | 'full' = 'small'): Promise<boolean> {
        return queued(() =>
            busy.run(async () => {
                try {
                    await request(url, { method: 'POST', body });
                    await done();
                    return true;
                } catch (error) {
                    useNotifications().notifyError(error);
                    await read();
                    return false;
                }
            }, kind),
        );
    }

    const change = (id: number, patch: Partial<GroupSummary> | null) => {
        const apply = (list: readonly GroupSummary[]) =>
            patch === null ? list.filter((group) => group.id !== id) : list.map((group) => (group.id === id ? { ...group, ...patch } : group));
        if (listed.value) listed.value = apply(listed.value);
        kept.value = apply(kept.value);
    };

    /** Forget a group switched off elsewhere (its table was cleaned). */
    const forget = (id: number) => change(id, null);

    /** The group in the list, reading it when it is not there. */
    async function ensure(id: number): Promise<boolean> {
        if (groups.value.some((group) => group.id === id)) return true;
        try {
            const group = await busy.run(() => request<ServerGroup>(`/gameGroups/${id}`));
            kept.value = [...kept.value, groupSummary(group)];
            return true;
        } catch (error) {
            useNotifications().notifyError(error);
            return false;
        }
    }

    const events = useLacEvents(eventsUrl);
    events.on('game-imported', () => void refresh());
    events.onReconnect(() => void refresh());
    void refresh();

    return {
        groups,
        /** For the group select; null without the feature. */
        options,
        refresh,
        ensure,
        forget,
        /** False when it was not made. */
        create: (name: string) => write('/gameGroups', { name }, read, 'full'),
        rename(id: number, name: string): void {
            change(id, { name });
            // Again once it is written: a list asked for before the write may have brought the old name back.
            void write(`/gameGroups/${id}`, { name }, () => change(id, { name }));
        },
        disable: (id: number) => void write(`/gameGroups/${id}`, { active: false }, () => change(id, null)),
    };
}
