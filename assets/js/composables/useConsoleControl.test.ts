import { currentConsoleStatus, useConsoleControl } from '@/composables/useConsoleControl';
import { resetLacEvents } from '@/composables/useLacEvents';
import { useNotifications } from '@/composables/useNotifications';
import { subscribeHub } from '@/includes/hub';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref, type EffectScope, type MaybeRefOrGetter } from 'vue';

vi.mock('@/includes/hub', () => ({ subscribeHub: vi.fn(() => () => {}) }));

type Answer = { code: number; body: unknown };

/** The console of each system behind LAC's `/control` endpoints. */
let consoles: Record<string, string>;
/** Every request, as `METHOD url`. */
let requests: string[];
let posted: Array<[string, unknown]>;
/** The next command gets this answer instead. */
let refusal: (() => Answer) | null;
let gate: Promise<void> | null;
let scopes: EffectScope[];

const success = (status?: string): Answer => ({ code: 200, body: { message: 'Success', ...(status && { values: { status } }) } });

/** What `GameControl` answers. */
function gameControl(url: string, body: { mode?: string | null } | null): Answer {
    const [, , command, system = ''] = url.split('/') as [string, string, string, string?];
    const status = consoles[system] ?? 'STANDBY';
    const done = (next: string) => {
        consoles[system] = next;
        return success();
    };
    const busy = ['PLAYING', 'DOWNLOAD', 'DOWNLOADING'].includes(status);
    switch (command) {
        case 'status':
            return success(status);
        case 'loadSafe':
            return busy ? success(status) : done('ARMED');
        case 'startSafe':
            if (busy) return success(status);
            if (status !== 'STANDBY') return done('PLAYING');
            if (!body?.mode) return { code: 400, body: { status: 'error', error: 'Missing required parameter - mode' } };
            return done('ARMED');
        case 'stop':
            return done('STANDBY');
        case 'retry':
            return done('DOWNLOADING');
        case 'cancel':
            return done('STANDBY');
        default:
            throw new Error(`No such command: ${url}`);
    }
}

/** The next status read is answered only after the returned function is called, with what it was at the request. */
function holdNextStatus(): () => void {
    const { promise, resolve } = Promise.withResolvers<void>();
    gate = promise;
    return resolve;
}

/** Lets the answers on the way arrive. */
const arrive = () => new Promise((resolve) => setImmediate(resolve));

async function seconds(count: number): Promise<void> {
    for (let passed = 0; passed < count; passed += 5) {
        await vi.advanceTimersByTimeAsync(5_000);
        await arrive();
    }
}

const reads = (system = 2) => requests.filter((request) => request === `GET /control/status/${system}`).length;

/** The status reads of one minute. */
async function readsInAMinute(system = 2): Promise<number> {
    const before = reads(system);
    await seconds(60);
    return reads(system) - before;
}

function mount(system: MaybeRefOrGetter<number | null> = 2) {
    const scope = effectScope();
    scopes.push(scope);
    const control = scope.run(() => useConsoleControl(system, '/.well-known/mercure?topic=lac/events'))!;
    return { ...control, unmount: () => scope.stop() };
}

const hub = () => vi.mocked(subscribeHub).mock.calls[0]![1];

beforeEach(() => {
    consoles = {};
    requests = [];
    posted = [];
    refusal = null;
    gate = null;
    scopes = [];
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval'] });
    vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init: RequestInit) => {
            const method = init.method ?? 'GET';
            requests.push(`${method} ${url}`);
            const sent = JSON.parse((init.body as string | undefined) ?? 'null') as { mode?: string | null } | null;
            let answer: Answer;
            if (method === 'POST') {
                posted.push([url, sent]);
                answer = refusal?.() ?? gameControl(url, sent);
                refusal = null;
            } else {
                answer = gameControl(url, sent);
                const wait = gate;
                gate = null;
                await wait;
            }
            return new Response(JSON.stringify(answer.body), { status: answer.code, headers: { 'Content-Type': 'application/json' } });
        }),
    );
});

afterEach(() => {
    scopes.forEach((scope) => scope.stop());
    resetLacEvents();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

describe('useConsoleControl', () => {
    it.each(['DOWNLOAD', 'DOWNLOADING'])('asks every 5 s while the console is in %s, else every minute', async (status) => {
        consoles['2'] = status;
        mount();
        await arrive();
        expect(await readsInAMinute()).toBe(12);

        consoles['2'] = 'STANDBY';
        await seconds(5);
        expect(await readsInAMinute()).toBe(1);
    });

    it('asks every 5 s from a page mounted while the status is already DOWNLOADING', async () => {
        consoles['2'] = 'DOWNLOADING';
        const first = mount();
        await arrive();
        first.unmount();

        mount();
        await arrive();
        expect(await readsInAMinute()).toBe(12);
    });

    it('leaves no timer behind, also when an answer arrives after the page is gone', async () => {
        consoles['2'] = 'DOWNLOADING';
        const release = holdNextStatus();
        const page = mount();
        page.unmount();
        release();
        await arrive();

        expect(vi.getTimerCount()).toBe(0);
        expect(await readsInAMinute()).toBe(0);
    });

    it('polls a system once for two instances, as long as one of them is there', async () => {
        consoles['2'] = 'DOWNLOADING';
        const first = mount();
        const second = mount();
        await arrive();
        expect(await readsInAMinute()).toBe(12);

        first.unmount();
        expect(await readsInAMinute()).toBe(12);
        expect(second.status.value).toBe('DOWNLOADING');

        second.unmount();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('knows nothing of a system it switches to until that one answers, and drops the answers of the old one', async () => {
        consoles = { '1': 'ARMED', '2': 'STANDBY' };
        const system = ref(1);
        const page = mount(system);
        await arrive();
        expect(page.status.value).toBe('ARMED');

        const release = holdNextStatus();
        void page.refresh();
        system.value = 2;
        expect(page.status.value).toBeNull();
        expect(currentConsoleStatus.value).toBeNull();
        await arrive();
        expect(page.status.value).toBe('STANDBY');

        consoles['1'] = 'DOWNLOAD';
        release();
        await arrive();
        expect(page.status.value).toBe('STANDBY');
        expect(currentConsoleStatus.value).toBe('STANDBY');
        expect(await readsInAMinute(1)).toBe(0);

        expect(await page.start('TEAM')).toBe(true);
        expect(posted).toEqual([['/control/startSafe/2', { mode: 'TEAM' }]]);
    });

    it.each([
        { name: 'load', from: 'STANDBY', url: 'loadSafe', to: 'ARMED' },
        { name: 'start', from: 'ARMED', url: 'startSafe', to: 'PLAYING' },
        { name: 'stop', from: 'PLAYING', url: 'stop', to: 'STANDBY' },
        { name: 'retryDownload', from: 'DOWNLOAD', url: 'retry', to: 'DOWNLOADING' },
        { name: 'cancelDownload', from: 'DOWNLOAD', url: 'cancel', to: 'STANDBY' },
    ] as const)('reads the status afresh after $name, whatever was asked before it', async ({ name, from, url, to }) => {
        consoles['2'] = from;
        const page = mount();
        await arrive();

        const release = holdNextStatus();
        void page.refresh();
        const done = name === 'load' || name === 'start' ? page[name]('TEAM') : page[name]();
        await arrive();
        release();
        expect(await done).toBe(true);
        await arrive();

        expect(posted.map(([to]) => to)).toEqual([`/control/${url}/2`]);
        expect(requests.slice(requests.indexOf(`POST /control/${url}/2`) + 1)).toContain('GET /control/status/2');
        expect(page.status.value).toBe(to);
    });

    it('starts an armed console with what it has loaded, and sends nothing to a playing one', async () => {
        consoles['2'] = 'ARMED';
        const page = mount();
        expect(await page.start('TEAM')).toBe(true);
        expect(posted).toEqual([['/control/startSafe/2', { mode: null }]]);

        posted = [];
        expect(await page.start('TEAM')).toBe(false);
        expect(await page.stop()).toBe(true);
        expect(posted).toEqual([['/control/stop/2', null]]);
    });

    it('does not take a load of a playing console for done', async () => {
        consoles['2'] = 'PLAYING';
        const page = mount();
        await arrive();
        expect(await page.load('TEAM')).toBe(false);
        expect(page.status.value).toBe('PLAYING');
    });

    it('reports a refused command with the message of the server and reads what the console does instead', async () => {
        const page = mount(null);
        await arrive();
        refusal = () => {
            consoles[''] = 'DOWNLOAD';
            return { code: 503, body: { type: 'internal_error', title: 'No connection to the console', detail: 'timeout' } };
        };

        expect(await page.load('TEAM')).toBe(false);
        expect(useNotifications().notifications.value.at(-1)).toMatchObject({
            type: 'danger',
            title: 'No connection to the console',
            content: 'timeout',
        });
        expect(page.status.value).toBe('DOWNLOAD');
    });

    it('takes a status it does not know for UNKNOWN', async () => {
        consoles['2'] = 'timeout: no reply';
        const page = mount();
        await arrive();
        expect(page.status.value).toBe('UNKNOWN');
    });

    it('reads the status again when the arena reports a game event, until its owner is gone', async () => {
        const page = mount();
        await arrive();

        consoles['2'] = 'PLAYING';
        const before = reads();
        hub().message({ type: 'game-started', data: null, time: 0 });
        hub().message({ type: 'game-loaded', data: null, time: 0 });
        await arrive();
        expect(reads()).toBe(before + 1);
        expect(page.status.value).toBe('PLAYING');

        page.unmount();
        hub().message({ type: 'game-imported', data: null, time: 0 });
        expect(reads()).toBe(before + 1);
    });

    it('reads the status afresh when the connection to the hub is back', async () => {
        const page = mount();
        await arrive();

        const release = holdNextStatus();
        void page.refresh();
        consoles['2'] = 'PLAYING';
        hub().reconnected!();
        await arrive();
        release();
        await arrive();

        expect(page.status.value).toBe('PLAYING');
    });
});
