/** The staff's mark of the vests (works, playable, broken, and a note), saved as it is changed. */
import { useNotifications } from '@/composables/useNotifications';
import type { Vest } from '@/design-system';
import { HttpError, request } from '@/utils/http';
import { getCurrentScope, onScopeDispose, shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue';
import type { ArenaVest } from './types';

type Mark = { status: Vest['status']; info: string };

export function useVestStatus(vests: MaybeRefOrGetter<ArenaVest[]>) {
    const shown = shallowRef<ArenaVest[]>(toValue(vests));
    /** What the server holds: a refused save goes back to it, not to a choice the server never took. */
    const stored = new Map<number, Mark>();
    watch(
        () => toValue(vests),
        (list) => {
            shown.value = list;
            for (const { id, status, info } of list) stored.set(id, { status, info });
        },
        { immediate: true },
    );
    const change = (id: number, mark: Mark) => (shown.value = shown.value.map((vest) => (vest.id === id ? { ...vest, ...mark } : vest)));

    // One after another: the server takes them in the order they were made.
    let queue: Promise<unknown> = Promise.resolve();
    let waiting = 0;
    /** The newest mark asked for by vest: a refused older one must not bring the state before it back. */
    const asked = new Map<number, Mark>();

    // A note typed just before the page is left is saved at once, whatever is still on its way.
    let leaving = false;
    const leave = () => (leaving = true);
    const back = () => (leaving = false);
    window.addEventListener('pagehide', leave);
    window.addEventListener('pageshow', back);
    if (getCurrentScope()) {
        onScopeDispose(() => {
            window.removeEventListener('pagehide', leave);
            window.removeEventListener('pageshow', back);
        });
    }

    async function send(id: number, mark: Mark): Promise<void> {
        try {
            await request('/settings/vests', { method: 'POST', body: { vest: { [id]: mark } }, keepalive: true });
            stored.set(id, mark);
        } catch (error) {
            // A refusal (400) carries its reasons in `errors`.
            const reasons = error instanceof HttpError ? (error.body as { errors?: string[] } | null)?.errors : undefined;
            if (reasons?.length) useNotifications().notify({ type: 'danger', content: reasons.join(' ') });
            else useNotifications().notifyError(error);
            const held = stored.get(id);
            if (held && asked.get(id) === mark) change(id, held);
        } finally {
            waiting--;
        }
    }

    /** The choice shows at once; a refused one goes back to what the server holds. */
    function save(num: number, mark: Mark): void {
        const vest = shown.value.find((item) => item.num === num);
        if (!vest) return;
        change(vest.id, mark);
        asked.set(vest.id, mark);
        const now = waiting === 0 || leaving;
        waiting++;
        queue = now ? send(vest.id, mark) : queue.then(() => send(vest.id, mark));
    }

    return { vests: shown, save };
}
