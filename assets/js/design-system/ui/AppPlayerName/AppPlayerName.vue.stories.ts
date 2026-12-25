import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { caption, compare, darkPage, inLanguage, stack } from '../../stories/lac';
import today from '../../stories/today/setup-suggestions.png';
import type { PlayerSuggestion } from '../gameTypes';
import AppPlayerName from './AppPlayerName.vue';

const players: PlayerSuggestion[] = [
    { code: '9-TST01', nickname: 'Alpha Test', rank: 300 },
    { code: '9-TST02', nickname: 'Alpine', rank: 200 },
    { code: '9-TST03', nickname: 'Alpaka Dlouhá', rank: 100 },
];

/** A field that answers its own `query` from the test players, and says what the shortcuts emitted. */
const field = (props: Record<string, unknown> = {}) =>
    h({
        setup() {
            const name = ref(String(props['modelValue'] ?? ''));
            const found = ref<PlayerSuggestion[]>([]);
            const said = ref('');
            return () =>
                h('div', [
                    h('div', { style: { display: 'flex', inlineSize: '10rem' } }, [
                        h(AppPlayerName, {
                            label: 'Přezdívka hráče na vestě 1',
                            ...props,
                            style: { flex: 1 },
                            modelValue: name.value,
                            suggestions: found.value,
                            'onUpdate:modelValue': (value: string) => ((name.value = value), (found.value = [])),
                            onQuery: (text: string) =>
                                (found.value = players.filter((player) => player.nickname.toLowerCase().startsWith(text.toLowerCase()))),
                            onPick: (player: PlayerSuggestion) => (name.value = player.nickname),
                            onSkill: (step: number) => (said.value = `hvězdy ${step > 0 ? '+1' : '−1'}`),
                            onTeam: (position: number) => (said.value = `tým ${position}`),
                            onToggleVip: () => (said.value = 'VIP'),
                            onClear: () => ((name.value = ''), (said.value = 'smazat řádek')),
                        }),
                    ]),
                    h('p', { role: 'status', style: { margin: 0, fontSize: 'var(--step--1)' } }, said.value),
                ]);
        },
    });

const meta = { title: 'LAC/Hra/AppPlayerName' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

const content = () =>
    stack(
        [
            caption('Prázdné, vyplněné, registrovaný (tučně), chyba; napište „Alp“ pro návrhy'),
            field(),
            field({ modelValue: 'Bravo' }),
            field({ modelValue: 'Charlie', registered: true }),
            field({ modelValue: 'Delta', invalid: true }),
            field({ modelValue: 'WWWWWWWWWWWW' }),
            inLanguage('de_DE', () => field({ label: 'Spielername der Weste 1' })),
        ],
        '0.5rem',
    );

export const Stavy: Story = { render: () => ({ setup: () => () => h('div', { style: { paddingBlockEnd: '10rem' } }, [content()]) }) };
export const Tmavy: Story = { name: 'Tmavý', render: () => ({ setup: () => () => darkPage(content) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    // The open list, as in today's picture.
    play: async ({ canvasElement }) => {
        const input = canvasElement.querySelector('input')!;
        input.focus();
        input.value = 'Alp';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await new Promise((resolve) => setTimeout(resolve, 200));
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    },
    render: () => ({
        setup: () => () =>
            compare('Návrhy jmen (napište „Alp“)', [{ src: today, scale: 2 }], () => h('div', { style: { blockSize: '9rem' } }, [field()])),
    }),
};
