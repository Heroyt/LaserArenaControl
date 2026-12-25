import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, onMounted, ref, type VNodeChild } from 'vue';
import AppColorButton from '../ui/AppColorButton/AppColorButton.vue';
import AppPackTable from '../ui/AppPackTable/AppPackTable.vue';
import type { PackRow } from '../ui/AppPackTable/types';
import AppPlayerRow from '../ui/AppPlayerRow/AppPlayerRow.vue';
import AppSelect from '../ui/AppSelect/AppSelect.vue';
import AppTeamPicker from '../ui/AppTeamPicker/AppTeamPicker.vue';
import '../ui/AppToast/AppToast.css';
import AppVestNumber from '../ui/AppVestNumber/AppVestNumber.vue';
import type { PackSign, PlayerEntry, Vest } from '../ui/gameTypes';
import { caption, row, stack, teams, themes } from './lac';
import './navrhy.css';

/** "Dnes schválené | návrh" in light and dark; the owner decides, no component changes until then. */
const pair = (title: string, now: () => VNodeChild, proposal: () => VNodeChild, wrapper = '') =>
    stack(
        [
            h('strong', title),
            // Light over dark: two columns are too narrow for a row beside its proposal.
            themes(
                () =>
                    h('div', { style: { display: 'grid', gap: '1.5rem', justifyItems: 'start' } }, [
                        stack([caption('Dnes schválené'), now()], '0.5rem'),
                        h('div', { class: wrapper }, [stack([caption('Návrh'), proposal()], '0.5rem')]),
                    ]),
                '100rem',
            ),
        ],
        '0.5rem',
    );

const vest = (num: number, extra: Partial<Vest> = {}) => ({ num, type: 'vest' as const, status: 'ok' as const, info: '', ...extra });
const player = (extra: Partial<PlayerEntry> = {}): PlayerEntry => ({
    name: '',
    team: null,
    skill: 1,
    vip: false,
    birthday: false,
    registered: false,
    ...extra,
});
const sign = (severity: 'check' | 'bad'): PackSign => ({ severity, battery: true, label: 'Sada', reasons: [] });
const playerRow = (width: string, props: Record<string, unknown> & { vest: ReturnType<typeof vest>; player: PlayerEntry }) =>
    h('div', { style: { inlineSize: width, maxInlineSize: '100%' } }, [h(AppPlayerRow, { teams, ...props })]);

const states = () =>
    stack(
        [
            row([
                h(AppVestNumber, { vest: vest(3, { status: 'playable' }), team: teams[2] }),
                h(AppVestNumber, { vest: vest(8, { status: 'broken' }), team: teams[2] }),
                h(AppVestNumber, { vest: vest(5), team: teams[4], pack: sign('check') }),
                h(AppVestNumber, { vest: vest(6), team: teams[4], pack: sign('bad') }),
                h(AppVestNumber, { vest: vest(18, { type: 'gun', status: 'broken' }), pack: sign('bad') }),
            ]),
            playerRow('40rem', { vest: vest(2), player: player({ name: 'Bravo', team: 1 }) }),
            playerRow('40rem', { vest: vest(5), player: player({ name: 'Echo', team: 4, birthday: true }) }),
        ],
        '0.5rem',
    );

const focused = () =>
    row(
        [
            h(AppColorButton, { class: 'is-focused', color: 'success' }, () => 'Spustit hru'),
            h(AppColorButton, { class: 'is-focused', color: 'primary' }, () => 'Připravit hru'),
            h(AppColorButton, { class: 'is-focused', color: 'danger' }, () => 'Ukončit hru'),
            h(AppTeamPicker, { teams, modelValue: 4 }),
            h(AppTeamPicker, { teams, modelValue: 5 }),
        ],
        '1rem',
    );

const fields = () =>
    stack(
        [
            h('div', { style: { inlineSize: '16rem' } }, [
                h(AppSelect, { label: 'Herní mód', options: [{ value: 1, label: 'Team Deathmatch' }], modelValue: 1 }),
            ]),
            playerRow('40rem', { vest: vest(7), player: player() }),
        ],
        '0.5rem',
    );

/** A player row at the width the vest column has on an iPad, with the width left for the name measured in the browser. */
const measured = (width: string) =>
    h(
        defineComponent({
            setup() {
                const host = ref<HTMLElement>();
                const left = ref('');
                onMounted(() =>
                    setTimeout(() => {
                        const name = host.value!.querySelector('input[type="text"]')!;
                        left.value = `Na jméno zbývá ${Math.round(name.getBoundingClientRect().width)} px.`;
                    }, 300),
                );
                return () =>
                    h('div', { ref: host }, [
                        stack(
                            [
                                playerRow(width, { vest: vest(1), player: player({ name: 'Maximilián', team: 0, vip: true }) }),
                                playerRow(width, { vest: vest(18, { type: 'gun' }), player: player() }),
                                caption(left.value),
                            ],
                            '0.25rem',
                        ),
                    ]);
            },
        }),
    );

const packRows: PackRow[] = Array.from({ length: 8 }, (_, i) => ({
    id: i + 1,
    num: i + 1,
    type: 'vest',
    severity: 'ok',
    severityLabel: 'V pořádku',
    reasons: [],
    info: '',
    status: 'ok',
    level: 8,
    empty: false,
    history: [],
    lost: 0,
    dropouts: 0,
    lastContact: '25. 12. 12:54',
    repair: null,
    service: [],
    chargeable: false,
}));
const packTable = () =>
    h('div', { style: { inlineSize: '64rem', maxInlineSize: '100%' } }, [h(AppPackTable, { rows: packRows, levels: true, contacts: true })]);

/** H4: the state still saves at once; a toast offers to take it back. */
const undo = defineComponent({
    setup() {
        const rows = ref(packRows.slice(0, 2));
        const last = ref<{ id: number; before: PackRow['status'] } | null>({ id: 2, before: 'ok' });
        const set = (id: number, status: PackRow['status']) => (rows.value = rows.value.map((item) => (item.id === id ? { ...item, status } : item)));
        const change = (id: number, status: PackRow['status']) => {
            last.value = { id, before: rows.value.find((item) => item.id === id)!.status };
            set(id, status);
        };
        const back = () => {
            if (last.value) set(last.value.id, last.value.before);
            last.value = null;
        };
        return () =>
            stack([
                h('div', { style: { inlineSize: '64rem', maxInlineSize: '100%' } }, [
                    h(AppPackTable, { rows: rows.value, levels: true, contacts: true, onManual: change }),
                ]),
                last.value
                    ? h('div', { class: 'app-toast', 'data-tone': 'success' }, [
                          h('div', { class: 'app-toast__header' }, [
                              h('span', { class: 'app-toast__mark' }),
                              h('strong', { class: 'app-toast__title' }, 'Stav uložen'),
                          ]),
                          h('p', { class: 'app-toast__message' }, `Vesta ${last.value.id}: nový stav je uložený.`),
                          h('div', { style: { padding: '0 0.75rem 0.75rem', textAlign: 'end' } }, [
                              h(AppColorButton, { outline: true, onClick: back }, () => 'Vrátit'),
                          ]),
                      ])
                    : null,
            ]);
    },
});

const meta = { title: 'Návrhy k rozhodnutí' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Znaky: Story = {
    name: 'M3 Znaky stavů a narozeniny',
    render: () => ({ setup: () => () => pair('Jiný znak pro každý stav vesty, narozeniny vidět i bez barvy', states, states, 'vp-signs') }),
};
export const Fokus: Story = {
    name: 'M7 Kroužek fokusu a tečka týmu',
    render: () => ({
        setup: () => () =>
            pair(
                'Silnější kroužek fokusu, obrys bílé tečky na žlutém a tyrkysovém týmu',
                () => h('div', { class: 'vp-ring-now' }, [focused()]),
                focused,
                'vp-ring',
            ),
    }),
};
export const Ramecky: Story = {
    name: 'M7 Rámečky polí',
    render: () => ({ setup: () => () => pair('Tmavší rámečky polí (kontrast 3 : 1)', fields, fields, 'vp-borders') }),
};
export const SirkaNaIPadu: Story = {
    name: 'M1 Širší tlačítka v řádku na iPadu',
    render: () => ({
        setup: () => () =>
            stack(
                [
                    // Measured on today's page: at both widths the vest row is 619 px and the name field 139 px.
                    pair(
                        'iPad 1024 i 1180 px: řádek vesty 619 px (dnes na jméno 139 px)',
                        () => measured('38.6875rem'),
                        () => measured('38.6875rem'),
                        'vp-wide',
                    ),
                ],
                '2rem',
            ),
    }),
};
export const LepiciHlavicka: Story = {
    name: 'L2 Hlavička tabulky zůstává vidět',
    render: () => ({
        setup: () => () =>
            pair(
                'Posuňte tabulku: v návrhu zůstanou názvy sloupců nahoře',
                () => h('div', { class: 'vp-sticky-box' }, [packTable()]),
                () => h('div', { class: 'vp-sticky' }, [h('div', { class: 'vp-sticky-box' }, [packTable()])]),
            ),
    }),
};
export const VratitStav: Story = {
    name: 'H4 Ruční stav vesty s Vrátit',
    render: () => ({
        setup: () => () =>
            pair(
                'Ruční stav se ukládá hned; návrh k němu nabídne „Vrátit“',
                () =>
                    h('div', { style: { inlineSize: '64rem', maxInlineSize: '100%' } }, [
                        h(AppPackTable, { rows: packRows.slice(0, 2), levels: true, contacts: true }),
                    ]),
                () => h(undo),
            ),
    }),
};
