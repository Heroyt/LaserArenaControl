/** The arena's tables and who sits at them (`/tables`), read again whenever that may have changed. */
import { useBusy } from '@/composables/useBusy';
import { useLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import type { PlanTable } from '@/design-system';
import { request } from '@/utils/http';
import { shallowRef } from 'vue';

interface ServerTable {
    id: number;
    name: string;
    grid: PlanTable['grid'];
    group: { id: number } | null;
}

const numeric = (name: string) => name.trim() !== '' && Number.isFinite(Number(name));
/** By number then name, as the tables' decorator sorts the page's prop. */
function byName(a: PlanTable, b: PlanTable): number {
    if (numeric(a.name) && numeric(b.name)) return Number(a.name) - Number(b.name);
    return a.name < b.name ? -1 : Number(a.name > b.name);
}

/**
 * @param initial The page's `tables` prop; null without the feature.
 */
export function useTables(initial: readonly PlanTable[] | null, eventsUrl: string) {
    const busy = useBusy();
    const list = shallowRef(initial);
    let latest = 0;
    let newest = Promise.resolve(true);

    /** Resolves when the list is at least as new as this call; false when it could not be read. */
    function refresh(): Promise<boolean> {
        if (initial === null) return newest;
        const read = ++latest;
        newest = (async () => {
            try {
                const { tables } = await request<{ tables: ServerTable[] }>('/tables');
                if (read !== latest) return newest;
                list.value = tables.map(({ id, name, grid, group }) => ({ id, name, grid, groupId: group?.id ?? null })).sort(byName);
                return true;
            } catch (error) {
                useNotifications().notifyError(error);
                return false;
            }
        })();
        return newest;
    }

    /** Switches the table's group off and frees the table. */
    async function clean(id: number): Promise<void> {
        await busy.run(async () => {
            try {
                // No body: today's page sent `null`, which the server refused.
                await request(`/tables/${id}/clean`, { method: 'POST' });
                return true;
            } catch (error) {
                useNotifications().notifyError(error);
                return false;
            }
        });
        await refresh();
    }

    const groupAt = (id: number | null) => list.value?.find((table) => table.id === id)?.groupId ?? null;

    const events = useLacEvents(eventsUrl);
    events.on('game-imported', () => void refresh());
    events.onReconnect(() => void refresh());

    return { list, refresh, clean, groupAt };
}
