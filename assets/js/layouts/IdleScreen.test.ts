// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, ref } from 'vue';

import IdleScreen from './IdleScreen.vue';

const game = { system: 'evo6', players: { '1': { name: 'Testovací hráč', teamNum: 0 } } };
const covered = ref(false);
let unmount: () => void;

const shown = () => document.querySelector('.idle-screen')!.hasAttribute('data-shown');
const after = async (ms: number) => {
    await vi.advanceTimersByTimeAsync(ms);
    await nextTick();
};

describe('IdleScreen', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        covered.value = false;
        const host = document.body.appendChild(document.createElement('div'));
        const app = createApp({ render: () => h(IdleScreen, { game, seconds: null, covered: covered.value }) });
        app.mount(host);
        unmount = () => app.unmount();
    });
    afterEach(() => {
        unmount();
        document.body.innerHTML = '';
        vi.useRealTimers();
    });

    // The new game page says "covered" while the console is stopped or waits for its results.
    it('stays away while the page says it must be seen, and comes at once when that ends', async () => {
        await after(15_000);
        expect(shown()).toBe(true);

        covered.value = true;
        await after(0);
        expect(shown()).toBe(false);
        await after(60_000);
        expect(shown()).toBe(false);

        covered.value = false;
        await after(0);
        expect(shown()).toBe(true);
    });

    it('goes when a dialog opens and waits its 15 seconds again once the dialog is closed', async () => {
        const dialog = document.body.appendChild(document.createElement('dialog'));
        await after(15_000);
        expect(shown()).toBe(true);

        dialog.showModal();
        await after(0);
        expect(shown()).toBe(false);
        await after(40_000);
        expect(shown()).toBe(false);

        dialog.close();
        await after(14_000);
        expect(shown()).toBe(false);
        await after(1000);
        expect(shown()).toBe(true);
    });
});
