import { useConsoleControl } from '@/composables/useConsoleControl';
import { resetLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { subscribeHub } from '@/includes/hub';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));

/** The console behind LAC's `/control` endpoints. */
let status = 'STANDBY';
let posted: Array<[string, unknown]> = [];

const json = (body: unknown, code = 200) => new Response(JSON.stringify(body), { status: code, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    status = 'STANDBY';
    posted = [];
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init: RequestInit) => {
            if (url.startsWith('/control/status')) return json({ values: { status } });
            posted.push([url, JSON.parse((init.body as string | undefined) ?? 'null')]);
            return json({});
        }),
    );
});

afterEach(() => {
    resetLacEvents();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

const control = (system: number | null = 2) => effectScope().run(() => useConsoleControl(system, '/.well-known/mercure?topic=lac/events'))!;

describe('useConsoleControl', () => {
    it('starts an armed console with what it has loaded, and does not send a command to a playing one', async () => {
        status = 'ARMED';
        const armed = control();
        expect(await armed.start('TEAM')).toBe(true);
        expect(posted).toEqual([['/control/startSafe/2', { mode: null }]]);
        expect(armed.status.value).toBe('PLAYING');

        status = 'PLAYING';
        posted = [];
        expect(await armed.start('TEAM')).toBe(false);
        expect(await armed.load('TEAM')).toBe(true);
        expect(posted).toEqual([['/control/loadSafe/2', { mode: 'TEAM' }]]);
    });

    it('reports a failed command with the message of the server', async () => {
        const scope = control(null);
        await scope.refresh();
        vi.mocked(fetch).mockImplementationOnce(async () => json({ title: 'No connection to the console', detail: 'timeout' }, 503));
        expect(await scope.load('TEAM')).toBe(false);
        expect(useNotifications().notifications.value.at(-1)).toMatchObject({
            type: 'danger',
            title: 'No connection to the console',
            content: 'timeout',
        });
    });

    it('reads the status again when the arena reports a game event, until its owner is gone', async () => {
        const scope = effectScope();
        const console2 = scope.run(() => useConsoleControl(2, '/.well-known/mercure?topic=lac/events'))!;
        await console2.refresh();
        const { message } = vi.mocked(subscribeHub).mock.calls[0]![1];

        status = 'PLAYING';
        message({ type: 'game-started', data: null, time: 0 });
        await vi.waitFor(() => expect(console2.status.value).toBe('PLAYING'));

        scope.stop();
        status = 'STANDBY';
        const reads = vi.mocked(fetch).mock.calls.length;
        message({ type: 'game-imported', data: null, time: 0 });
        expect(vi.mocked(fetch).mock.calls.length).toBe(reads);
    });
});
