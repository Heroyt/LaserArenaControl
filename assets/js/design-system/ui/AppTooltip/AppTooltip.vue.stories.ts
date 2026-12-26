import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';
import { caption, compare, darkPage, inLanguage, row, stack } from '../../stories/lac';
import today from '../../stories/today/setup-tooltip.png';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import AppTooltip from './AppTooltip.vue';

const tipped = (text: string, open = false) =>
    h(AppTooltip, { text, defaultOpen: open }, () => h(AppColorButton, { color: 'danger', size: 'l', icon: 'trash', label: text, title: undefined }));

const meta = { title: 'LAC/Základ/AppTooltip' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

const content = () =>
    stack(
        [
            caption('Po najetí myší nebo po zaostření klávesnicí (prstem se neotevře)'),
            h('div', { style: { paddingBlock: '3rem' } }, [
                row([tipped('Smazat vše'), tipped('Tisknout poslední hru 1×'), tipped('Propojení hráči (sloučené výsledky)')], '6rem'),
            ]),
            inLanguage('de_DE', () => h('div', { style: { paddingBlockStart: '3rem' } }, [tipped('Ergebnisanzeige: Aktionen')])),
        ],
        '1rem',
    );

export const Stavy: Story = { render: () => ({ setup: () => content }) };
export const Otevreny: Story = {
    name: 'Otevřený',
    render: () => ({ setup: () => () => h('div', { style: { padding: '4rem 6rem' } }, [tipped('Smazat vše', true)]) }),
};
export const Tmavy: Story = { name: 'Tmavý', render: () => ({ setup: () => () => darkPage(content) }) };
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Nápověda tlačítka tisku', [{ src: today, scale: 2 }], () =>
                h('div', { style: { padding: '2.75rem 4rem 0' } }, [
                    h(AppTooltip, { text: 'Tisknout poslední hru 1×', defaultOpen: true }, () =>
                        h(AppColorButton, { color: 'info', size: 'l', icon: 'print', title: undefined }, () => [
                            h('span', { class: 'visually-hidden' }, 'Tisknout poslední hru '),
                            '× 1',
                        ]),
                    ),
                ]),
            ),
    }),
};
