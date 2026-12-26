/** The staff's mark of the vests (works, playable, broken, and a note), saved as it is changed. */
import { useNotifications } from '@/composables/useNotifications';
import type { Vest } from '@/design-system';
import { request } from '@/utils/http';
import { shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue';
import type { ArenaVest } from './types';

type Mark = { status: Vest['status']; info: string };

export function useVestStatus(vests: MaybeRefOrGetter<ArenaVest[]>) {
    const shown = shallowRef<ArenaVest[]>(toValue(vests));
    watch(
        () => toValue(vests),
        (list) => (shown.value = list),
    );
    const change = (id: number, mark: Mark) => (shown.value = shown.value.map((vest) => (vest.id === id ? { ...vest, ...mark } : vest)));

    // One after another: the server takes them in the order they were made.
    let queue: Promise<unknown> = Promise.resolve();
    /** The newest mark asked for by vest: a refused older one must not bring the state before it back. */
    const asked = new Map<number, Mark>();

    /** The choice shows at once; a refused one goes back to what was there before it. */
    function save(num: number, mark: Mark): void {
        const vest = shown.value.find((item) => item.num === num);
        if (!vest) return;
        const before: Mark = { status: vest.status, info: vest.info };
        change(vest.id, mark);
        asked.set(vest.id, mark);
        queue = queue.then(async () => {
            try {
                const answer = await request<{ errors?: string[] }>('/settings/vests', { method: 'POST', body: { vest: { [vest.id]: mark } } });
                if (answer.errors?.length) throw new Error(answer.errors.join(' '));
            } catch (error) {
                useNotifications().notifyError(error);
                if (asked.get(vest.id) === mark) change(vest.id, before);
            }
        });
    }

    return { vests: shown, save };
}
