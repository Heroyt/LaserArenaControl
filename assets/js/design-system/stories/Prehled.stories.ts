import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import AppColorButton from '../ui/AppColorButton/AppColorButton.vue';
import '../ui/AppDialog/AppDialog.css';
import AppGameControls from '../ui/AppGameControls/AppGameControls.vue';
import AppGameTimer from '../ui/AppGameTimer/AppGameTimer.vue';
import '../ui/AppModal/AppModal.css';
import AppNotice from '../ui/AppNotice/AppNotice.vue';
import AppPlayerRow from '../ui/AppPlayerRow/AppPlayerRow.vue';
import AppSelect from '../ui/AppSelect/AppSelect.vue';
import AppTeamPicker from '../ui/AppTeamPicker/AppTeamPicker.vue';
import AppToast from '../ui/AppToast/AppToast.vue';
import AppVestNumber from '../ui/AppVestNumber/AppVestNumber.vue';
import type { PlayerEntry } from '../ui/gameTypes';
import { caption, readableThemes, row, stack, teams, themes } from './lac';

const player = (extra: Partial<PlayerEntry>): PlayerEntry => ({
    name: '',
    team: null,
    skill: 1,
    vip: false,
    birthday: false,
    registered: false,
    ...extra,
});
const vest = (num: number) => ({ num, type: 'vest' as const, status: 'ok' as const, info: '' });
const outlineButtons = () => [
    h(AppColorButton, { color: 'secondary', outline: true, size: 's' }, () => 'Stav vest'),
    h(AppColorButton, { color: 'secondary', outline: true, size: 's' }, () => 'Skrýt'),
];
/** The dialog's own box, in the page instead of over it. */
const dialog = () =>
    h(
        'dialog',
        {
            class: 'app-dialog app-modal',
            open: true,
            'data-dismissible': 'false',
            'aria-label': 'Stahují se výsledky',
            style: { position: 'static', margin: 0, inlineSize: '31.25rem' },
        },
        [
            h('div', { class: 'app-dialog__header' }, [h('h2', { class: 'app-dialog__title' }, 'Stahují se výsledky')]),
            h('div', { class: 'app-dialog__body' }, [h('p', 'Systém detekoval nedokončené stahování z výsledků.')]),
            h('div', { class: 'app-dialog__footer' }, [
                h(AppColorButton, null, () => 'Opakovat'),
                h(AppColorButton, { color: 'danger' }, () => 'Zrušit'),
            ]),
        ],
    );

const part = (name: string, content: unknown) => stack([caption(name), content as never], '0.25rem');

const all = () =>
    stack(
        [
            part(
                'Tlačítko',
                row(
                    (['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'purple'] as const).map((color) =>
                        h(AppColorButton, { color }, () => color),
                    ),
                ),
            ),
            part(
                'Obrysové a s ikonou',
                row([
                    ...outlineButtons(),
                    h(AppColorButton, { color: 'info', icon: 'print' }, () => '× 2'),
                    h(AppColorButton, { color: 'danger', icon: 'trash', label: 'Smazat vše' }),
                ]),
            ),
            part('Ovládání hry', h('div', { style: { inlineSize: '40rem', maxInlineSize: '100%' } }, [h(AppGameControls, { status: 'ARMED' })])),
            part(
                'Řádek hráče',
                h('div', { style: { inlineSize: '40.5rem', maxInlineSize: '100%', display: 'grid', gap: '0.5rem' } }, [
                    h(AppPlayerRow, { teams, vest: vest(1), player: player({ name: 'Alpha', team: 0, skill: 2, vip: true }) }),
                    h(AppPlayerRow, { teams, vest: vest(2), player: player({}) }),
                ]),
            ),
            row(
                [
                    part(
                        'Číslo vesty',
                        row([
                            h(AppVestNumber, { vest: vest(3), team: teams[2] }),
                            h(AppVestNumber, {
                                vest: { ...vest(18), type: 'gun', status: 'broken' },
                                pack: { severity: 'bad', battery: true, label: 'Sada', reasons: [] },
                            }),
                        ]),
                    ),
                    part('Výběr týmu', h(AppTeamPicker, { teams, modelValue: 1 })),
                    part('Čas hry', h(AppGameTimer, { seconds: 481, size: 'panel', label: 'Do konce hry' })),
                ],
                '2rem',
            ),
            part(
                'Výběr',
                h('div', { style: { inlineSize: '20rem' } }, [
                    h(AppSelect, { label: 'Herní mód:', options: [{ value: 1, label: 'Team Deathmatch' }], modelValue: 1 }),
                ]),
            ),
            part(
                'Upozornění',
                h('div', { style: { inlineSize: '40rem', maxInlineSize: '100%' } }, [
                    h(
                        AppNotice,
                        { tone: 'bad', title: 'Vesta 6 neposlala výsledky.' },
                        { default: () => 'Před další hrou ji nabijte.', actions: outlineButtons },
                    ),
                ]),
            ),
            row([part('Toast', h(AppToast, { tone: 'error', message: 'PC agent LaserMaxx je offline.' })), part('Dialog', dialog())], '2rem'),
        ],
        '1.25rem',
    );

const meta = { title: 'Přehled' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Vse: Story = { name: 'Celá sada', render: () => ({ setup: () => () => themes(all) }) };

export const Citelnejsi: Story = { name: 'Celá sada, čitelnější', render: () => ({ setup: () => () => readableThemes(all) }) };
