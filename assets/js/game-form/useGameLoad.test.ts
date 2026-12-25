/** Load and Start against mocked answers in the shape LAC gives them. */
import { useConsoleControl } from '@/composables/useConsoleControl';
import { useNotifications } from '@/composables/useNotifications';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, type EffectScope } from 'vue';
import { json, newForm } from './testing/catalog';
import { useGameLoad } from './useGameLoad';

type Answer = { code?: number; body: unknown };

const SYSTEM = 2;
const MODE = '1-TEAM-DEATHMACH';

/** The status of the console of the system. */
let status: string;
/** Every request but the status reads, as `[METHOD url, body]`. */
let sent: [string, Record<string, unknown> | undefined][];
/** Answers instead of the usual one. */
let answers: Record<string, Answer>;
/** The load answers only when this resolves. */
let held: Promise<void> | null;
let scopes: EffectScope[];

const success = (values?: Record<string, unknown>): Answer => ({ body: { message: 'Success', ...(values && { values }) } });
const loaded = (values: Record<string, unknown> = {}) =>
    success({ mode: MODE, music: '9', group: null, groupName: null, system: { id: SYSTEM, name: 'Evo6', type: 'evo6' }, ...values });

function lac(url: string, body?: Record<string, unknown>): Answer {
    const command = url.split('/')[2]!;
    if (url.startsWith('/control/')) {
        if (command === 'status') return success({ status });
        if (command === 'startSafe' && status === 'STANDBY' && !body?.mode) return { code: 400, body: { error: 'Missing mode' } };
        status = command === 'loadSafe' || (command === 'startSafe' && status === 'STANDBY') ? 'ARMED' : 'PLAYING';
        return success();
    }
    if (url === `/api/game/load/${SYSTEM}`) return loaded();
    if (url === '/prepared/loaded') return success();
    throw new Error(`No such address: ${url}`);
}

beforeEach(() => {
    status = 'STANDBY';
    sent = [];
    answers = {};
    held = null;
    scopes = [];
    vi.stubGlobal('fetch', async (url: string, init: RequestInit) => {
        const body = init.body === undefined ? undefined : (JSON.parse(init.body as string) as Record<string, unknown>);
        if (!url.startsWith('/control/status')) sent.push([`${init.method} ${url}`, body]);
        const answer = answers[url] ?? lac(url, body);
        if (url.startsWith('/api/game/load')) await held;
        return new Response(JSON.stringify(answer.body), {
            status: answer.code ?? 200,
            headers: { 'Content-Type': 'application/json' },
        });
    });
    vi.spyOn(console, 'error').mockImplementation(() => {});
});

afterEach(() => {
    scopes.forEach((scope) => scope.stop());
    useNotifications().notifications.value.forEach(({ id }) => useNotifications().dismiss(id));
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

function open({ control = true, keepLoaded = false, named = true } = {}) {
    const scope = effectScope();
    scopes.push(scope);
    return scope.run(() => {
        const form = newForm();
        if (named) {
            form.setName(1, 'Alpha');
            form.setTeam(1, 0);
            form.setName(2, 'Bravo');
            form.setTeam(2, 1);
        }
        const console_ = control ? useConsoleControl(SYSTEM, '') : null;
        const onKept = vi.fn();
        const game = useGameLoad({ systemId: SYSTEM, form, control: console_, keepLoaded, onKept });
        return { form, game, console: console_, onKept, leave: () => scope.stop() };
    })!;
}

const addresses = () => sent.map(([request]) => request);
const messages = () => useNotifications().notifications.value.map((notification) => notification.content);
const LOAD = `POST /api/game/load/${SYSTEM}`;
const LOAD_SAFE = `POST /control/loadSafe/${SYSTEM}`;
const START = `POST /control/startSafe/${SYSTEM}`;

describe('Load (NG-010)', () => {
    it('sends the form and arms the console with the mode the server answers', async () => {
        const page = open();
        await expect(page.game.load()).resolves.toBe(true);
        expect(sent).toEqual([
            [LOAD, json(page.form.toLoadBody('load'))],
            [LOAD_SAFE, { mode: MODE }],
        ]);
        expect(page.console!.status.value).toBe('ARMED');
    });

    it('keeps the game as the last loaded one (NG-121)', async () => {
        const page = open({ keepLoaded: true });
        await page.game.load();
        expect(sent[0]).toEqual(['POST /prepared/loaded', { ...json(page.form.toExport()), system: SYSTEM }]);
        await vi.waitFor(() => expect(page.onKept).toHaveBeenCalled());
    });

    it('sends nothing for a form that fails the checks', async () => {
        const page = open({ named: false, keepLoaded: true });
        await expect(page.game.load()).resolves.toBe(false);
        expect(sent).toEqual([]);
        expect(page.form.problems.value.rows).toBe('no-players');
    });

    it('is not done when the console refuses the command', async () => {
        const page = open();
        answers[`/control/loadSafe/${SYSTEM}`] = success({ status: 'PLAYING' });
        await expect(page.game.load()).resolves.toBe(false);
        expect(page.console!.status.value).not.toBe('ARMED');
        expect(page.game.loading.value).toBe(false);

        answers[`/control/loadSafe/${SYSTEM}`] = { code: 500, body: { title: 'API call failed', detail: 'busy: a game is running or downloading' } };
        await expect(page.game.load()).resolves.toBe(false);
        expect(messages()).toEqual(['busy: a game is running or downloading']);
    });

    it('gives no command when the server cannot load the game', async () => {
        const page = open();
        answers[`/api/game/load/${SYSTEM}`] = { code: 400, body: { error: 'Invalid system type', trace: [] } };
        await expect(page.game.load()).resolves.toBe(false);
        expect(addresses()).toEqual([LOAD]);
        expect(messages()).toEqual(['Invalid system type']);
    });

    it('ignores another press while it is on its way, and finishes after the page was left', async () => {
        const page = open();
        const { promise, resolve } = Promise.withResolvers<void>();
        held = promise;
        page.form.group.value = 'new-custom';
        answers[`/api/game/load/${SYSTEM}`] = loaded({ group: 8, groupName: 'Party' });
        const first = page.game.load();
        expect(page.game.loading.value).toBe(true);
        await expect(page.game.load()).resolves.toBe(false);
        await expect(page.game.start()).resolves.toBe(false);

        page.leave();
        resolve();
        await expect(first).resolves.toBe(true);
        // What the operator asked for reaches the console; the form of the left page stays as it was.
        expect(addresses()).toEqual([LOAD, LOAD_SAFE]);
        expect(page.form.group.value).toBe('new-custom');
    });

    it('chooses the group the server made for a new one, so the next load makes no other', async () => {
        const page = open();
        page.form.group.value = 'new-custom';
        answers[`/api/game/load/${SYSTEM}`] = loaded({ group: 8, groupName: 'Party' });
        await page.game.load();
        expect(page.form.group.value).toBe(8);
        expect(page.form.toLoadBody('load')).toMatchObject({ groupSelect: '8', groupName: 'Party' });
    });

    it('only writes the game file without the feature `control`, where Start does nothing', async () => {
        const page = open({ control: false });
        await expect(page.game.load()).resolves.toBe(true);
        await expect(page.game.start()).resolves.toBe(false);
        expect(addresses()).toEqual([LOAD]);
    });
});

describe('Start (NG-011)', () => {
    it('loads the form into a console standing by and starts it', async () => {
        const page = open();
        await expect(page.game.start()).resolves.toBe(true);
        expect(sent).toEqual([
            [LOAD, json(page.form.toLoadBody('start'))],
            [START, { mode: MODE }],
        ]);
    });

    it('starts an armed console without the form, whatever is in it', async () => {
        status = 'ARMED';
        const page = open({ named: false });
        await expect(page.game.start()).resolves.toBe(true);
        expect(sent).toEqual([[START, { mode: null }]]);
    });

    it('does nothing while the console plays', async () => {
        status = 'PLAYING';
        const page = open();
        await expect(page.game.start()).resolves.toBe(false);
        expect(sent).toEqual([]);
    });

    it('F-08: checks the form before it goes to a console standing by', async () => {
        const page = open({ named: false });
        await expect(page.game.start()).resolves.toBe(false);
        // Today an empty game is loaded and started, and the console's refusal is shown as "API call failed".
        expect(sent).toEqual([]);
        expect(page.form.problems.value.rows).toBe('no-players');
    });
});
