/** Test data of the side panels, dialogs and the live panel of the new game page: invented names only. */
import { defineComponent, h, ref, type PropType, type VNodeChild } from 'vue';
import type { LiveSnapshot, LiveView } from '../../includes/liveFeed';
import { paymentRows, type PriceGroup, type StoredPayment } from '../ui/AppGroupDetail/payments';
import type { MusicCard } from '../ui/AppMusicModes/AppMusicModes.vue';
import type { SearchResult } from '../ui/AppUserSearch/AppUserSearch.vue';
import type { GroupSummary, PlanTable, PreparedGame, TeamKey } from '../ui/gameTypes';

export const longName = 'Velmi dlouhý název narozeninové oslavy Maximiliána a jeho kamarádů z fotbalového oddílu';

export const prepared: PreparedGame[] = [
    {
        id: 4,
        type: 'loaded',
        modeName: 'Team Deathmatch',
        groupName: 'Testers',
        players: [
            { name: 'Alpha', team: 0 },
            { name: 'Bravo', team: 0 },
            { name: 'Charlie', team: 1 },
            { name: 'Delta', team: 2 },
        ],
    },
    { id: 3, type: 'user-public', modeName: 'Deathmatch', groupName: null, players: [{ name: 'Echo', team: null }] },
    {
        id: 2,
        type: 'user-local',
        modeName: 'Vlajky',
        groupName: 'Narozeniny',
        players: [
            { name: 'Foxtrot', team: 3 },
            { name: 'Golf', team: 4 },
            { name: 'Hotel', team: 5 },
        ],
    },
    { id: 1, type: 'prepared', modeName: 'Team Deathmatch', groupName: 'Testers', players: [{ name: 'India', team: 0 }] },
];
export const preparedLong: PreparedGame[] = [
    {
        id: 9,
        type: 'loaded',
        modeName: 'Týmový deathmatch s obzvlášť dlouhým názvem herního módu',
        groupName: longName,
        players: Array.from({ length: 20 }, (_, i) => ({ name: i % 3 ? `Hráč ${i + 1}` : 'Maximilián X', team: (i % 6) as TeamKey })),
    },
];

const member = (name: string, vest: number, skill: number) => ({ key: name, name, vest, skill });
export const groups: GroupSummary[] = [
    {
        id: 2,
        name: 'Testers B',
        players: ['Foxtrot', 'Echo', 'Delta', 'Charlie', 'Bravo', 'Alpha'].map((name, i) => member(name, 6 - i, 640 - i * 90)),
        teams: [
            { key: '1', name: 'Red team', color: 0, players: [member('Bravo', 2, 280), member('Charlie', 3, 370)] },
            { key: '2', name: 'Green team', color: 1, players: [member('Delta', 4, 460), member('Echo', 5, 550)] },
            { key: '3', name: 'Blue team', color: 2, players: [member('Alpha', 1, 190), member('Foxtrot', 6, 640)] },
        ],
    },
    { id: 1, name: 'Testers', players: [member('Alpha', 1, 190)], teams: [] },
];
export const groupsLong: GroupSummary[] = [
    {
        id: 9,
        name: longName,
        players: Array.from({ length: 14 }, (_, i) => member(`Maximilián ${i + 1}`, (i % 12) + 1, 1234 + i)),
        teams: [{ key: '1', name: 'Tým s opravdu velmi dlouhým jménem, které se musí zalomit', color: 4, players: [member('Maximilián 1', 1, 100)] }],
    },
    { id: 10, name: 'Nová skupina', players: [], teams: [] },
];

export const priceGroups: PriceGroup[] = [
    { id: 1, name: 'Dospělí', price: 99 },
    { id: 2, name: 'Děti do 12 let', price: 79.9 },
];
export const allPriceGroups: PriceGroup[] = [...priceGroups, { id: 3, name: 'Studenti (zrušeno)', price: 89 }];

export const detailPlayers = ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot'].map((name, i) => ({
    asciiName: name,
    name,
    gameCodes: Array.from({ length: 1 + (i % 3) }, (_, g) => `g${g}`),
}));
const stored: Record<string, StoredPayment> = {
    Bravo: { playerName: 'Bravo', gamesPlayed: 2, gamesPaid: 2, priceGroupId: 2 },
    Echo: { playerName: 'Echo', gamesPlayed: 3, gamesPaid: 1, priceGroupId: 3 },
};
export const paymentFixture = (priced = true) => paymentRows(detailPlayers, stored, priced ? priceGroups : []);

export const tables: PlanTable[] = [
    { id: 1, name: '1', groupId: null, grid: { row: 1, col: 1, width: 1, height: 1 } },
    { id: 2, name: '2', groupId: 7, grid: { row: 1, col: 2, width: 1, height: 2 } },
    { id: 3, name: '3', groupId: null, grid: { row: 1, col: 4, width: 1, height: 2 } },
    { id: 4, name: '4', groupId: null, grid: { row: 1, col: 5, width: 1, height: 2 } },
    ...[5, 6, 7, 8].map((id, i) => ({ id, name: String(id), groupId: null, grid: { row: 3, col: 3 + i, width: 1, height: 1 } })),
    { id: 9, name: '9', groupId: null, grid: { row: 4, col: 2, width: 2, height: 1 } },
    { id: 10, name: '10', groupId: null, grid: { row: 4, col: 4, width: 1, height: 1 } },
    { id: 11, name: '11', groupId: 8, grid: { row: 4, col: 5, width: 2, height: 1 } },
    ...[1, 2, 3, 4, 5, 6].map((bar) => ({ id: 20 + bar, name: `Bar ${bar}`, groupId: null, grid: { row: 5, col: bar, width: 1, height: 1 } })),
];
export const tablesLong: PlanTable[] = [
    { id: 1, name: 'Velký stůl u okna pro narozeninové oslavy', groupId: 3, grid: { row: 1, col: 1, width: 2, height: 1 } },
    { id: 2, name: 'Bar', groupId: null, grid: { row: 1, col: 10, width: 1, height: 1 } },
];

export const cards: MusicCard[] = [
    { name: 'Music 17', modes: [{ id: 17, name: 'Music 17' }] },
    {
        name: 'Group A',
        icon: 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"%3E%3Ccircle cx="12" cy="12" r="10"/%3E%3C/svg%3E',
        modes: [
            { id: 24, name: 'Music 24' },
            { id: 23, name: 'Music 23' },
            { id: 27, name: 'Music 27' },
        ],
    },
    {
        name: 'Music 3',
        background:
            'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 4"%3E%3Crect width="4" height="4" fill="%23a44"/%3E%3C/svg%3E',
        modes: [{ id: 3, name: 'Music 3' }],
    },
    { name: 'Hudba s velmi dlouhým názvem, který se musí zalomit na více řádků', modes: [{ id: 4, name: 'Music 4' }] },
    { name: 'Missing art', background: 'missing.png', icon: 'missing.png', modes: [{ id: 5, name: 'Missing art' }] },
    { name: 'Group E', modes: [28, 30, 2].map((id) => ({ id, name: `Music ${id}` })) },
];

export const searchResults: SearchResult[] = [
    { code: '9-TST01', nickname: 'Alpha Test', email: 'alpha@example.invalid', rank: 350 },
    { code: '9-TST02', nickname: 'Alpine', email: 'alpine@example.invalid', rank: 410 },
    { code: '9-TST03', nickname: 'Alto', email: 'alto@example.invalid', rank: 120 },
];
export const searchLong: SearchResult[] = [
    {
        code: '9-TSTLONG',
        nickname: 'Maximiliána Dlouhá',
        email: 'maximiliana.dlouha-velmi-dlouha-adresa@example.invalid',
        rank: 500,
    },
];

const livePlayer = (vest: number, name: string, team: number, position: number, hits: number, deaths: number, score: number) => ({
    vest,
    name,
    team,
    position,
    code: null,
    hits,
    deaths,
    ownHits: 0,
    score,
    streak: 0,
    bestStreak: 0,
});

export const liveView = (patch: Partial<LiveView> = {}): LiveView => ({
    systemId: 1,
    systemType: 'evo6',
    run: 'run-1',
    gameSeq: 1,
    game: 'g1',
    phase: 'playing',
    ended: false,
    stale: false,
    shown: true,
    remainingSeconds: 597,
    startsInSeconds: null,
    lengthSeconds: 600,
    hits: 8,
    mode: 'Team Deathmatch',
    partial: false,
    players: [
        livePlayer(1, 'Alpha', 1, 1, 4, 1, 350),
        livePlayer(2, 'Bravo', 0, 2, 4, 4, 200),
        livePlayer(4, 'Delta', 0, 3, 0, 0, 0),
        livePlayer(5, 'Echo', 1, 3, 0, 0, 0),
        livePlayer(6, 'Foxtrot', 0, 3, 0, 0, 0),
        livePlayer(3, 'Charlie', 1, 6, 0, 3, -150),
    ],
    teams: [
        { team: 0, name: 'Red team', players: 3, hits: 4, score: 200 },
        { team: 1, name: 'Green team', players: 3, hits: 4, score: 200 },
    ],
    lostEvents: 0,
    updatedAt: null,
    unscored: null,
    incompleteSince: null,
    interrupted: false,
    gameNumber: 1,
    hidden: false,
    ...patch,
});

export const snapshot = (view: LiveView | null = liveView(), patch: Partial<LiveSnapshot> = {}): LiveSnapshot => ({
    systemId: 1,
    run: 'run-1',
    lastSeq: 40,
    lostEvents: 0,
    dropped: 0,
    merged: 0,
    updatedAt: null,
    view,
    hits: [],
    receivedAt: performance.now(),
    ...patch,
});

type Content = (open: boolean, set: (value: boolean) => void) => VNodeChild;

// One definition each: a component made anew at every render would remount the sample and drop its state.
const Opener = defineComponent({
    props: { label: { type: String, required: true }, content: { type: Function as PropType<Content>, required: true }, initially: Boolean },
    setup(props) {
        const open = ref(props.initially);
        return () =>
            h('div', [
                h('button', { type: 'button', onClick: () => (open.value = true) }, props.label),
                props.content(open.value, (value) => (open.value = value)),
            ]);
    },
});

const Logged = defineComponent({
    props: { content: { type: Function as PropType<(log: (entry: string) => void) => VNodeChild>, required: true } },
    setup(props) {
        const entries = ref<string[]>([]);
        const log = (entry: string) => entries.value.push(entry);
        return () =>
            h('div', { style: { display: 'grid', gap: '0.5rem' } }, [
                props.content(log),
                h('output', { 'data-log': '', style: { fontSize: 'var(--step--1)', color: 'var(--text-muted)' } }, entries.value.join(' · ')),
            ]);
    },
});

/** A sample that opens on its own button, for panels and dialogs that render over the whole page. */
export const opener = (label: string, content: Content, initially = false) => h(Opener, { label, content, initially });

/** The log of what a sample emitted, under it. */
export const logged = (content: (log: (entry: string) => void) => VNodeChild) => h(Logged, { content });
