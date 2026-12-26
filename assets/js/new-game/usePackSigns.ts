/**
 * The signs of the battery packs on the vest rows and the notice about the last game, for a system whose agent reports
 * its packs.
 */
import { useLacEvents } from '@/composables/useLacEvents';
import type { PackSign } from '@/design-system';
import { request } from '@/utils/http';
import { computed, getCurrentScope, onScopeDispose, ref, shallowRef } from 'vue';

/** Events that arrive after the import rebuild a game's timeline, and its drop-outs, without an event of their own. */
const REFRESH_MS = 30_000;
/** The same key as the Latte page. */
const DISMISSED = 'pack-notice-dismissed';

interface PackState {
    vests: Record<number, PackSign>;
    notice: { id: string; items: { severity: 'check' | 'bad'; text: string; hint: string }[] } | null;
}

export function usePackSigns(systemId: number, eventsUrl: string, storage: Pick<Storage, 'getItem' | 'setItem'> = localStorage) {
    const state = shallowRef<PackState>({ vests: {}, notice: null });
    const dismissed = ref(storage.getItem(DISMISSED));
    let last = '';
    let reads = 0;

    async function load(): Promise<void> {
        const number = ++reads;
        try {
            const answer = await request<PackState>(`/api/packs/${systemId}`);
            const text = JSON.stringify(answer);
            // Only a change redraws the rows.
            if (number !== reads || text === last) return;
            last = text;
            state.value = answer;
        } catch (error) {
            console.warn('Failed to load the state of the packs', error);
        }
    }

    const events = useLacEvents(eventsUrl);
    events.on(['game-imported', 'game-loaded', 'game-started'], () => void load());
    events.onReconnect(() => void load());
    const timer = window.setInterval(() => void load(), REFRESH_MS);
    if (getCurrentScope()) onScopeDispose(() => window.clearInterval(timer));
    void load();

    async function charged(vestId: number): Promise<void> {
        try {
            await request(`/settings/packs/${vestId}/charged`, { method: 'POST' });
        } catch (error) {
            console.warn('Failed to mark the pack as charged', error);
        }
        await load();
    }

    const notice = computed(() => {
        const current = state.value.notice;
        return current && current.id !== dismissed.value ? current : null;
    });
    function dismiss(): void {
        const id = state.value.notice?.id;
        if (!id) return;
        storage.setItem(DISMISSED, id);
        dismissed.value = id;
    }

    return { signs: computed(() => state.value.vests), notice, dismiss, charged };
}
