import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { compare, inLanguage } from '../../stories/lac';
import downloadDialog from '../../stories/today/download-dialog.png';
import AppColorButton from '../AppColorButton/AppColorButton.vue';
import '../AppDialog/AppDialog.css';
import './AppModal.css';
import AppModal from './AppModal.vue';

const paragraphs = () => [
    h('p', 'Systém detekoval nedokončené stahování z výsledků. Zkontrolujte vesty a případně klikněte na „Opakovat“.'),
    h('p', 'Při kliknutí na „Zrušit“ se výsledky z vest nestáhnou.'),
];
const buttons =
    (locked = false, retry = 'Opakovat', cancel = 'Zrušit') =>
    () => [
        h(AppColorButton, { color: 'primary', disabled: locked }, () => retry),
        h(AppColorButton, { color: 'danger', disabled: locked }, () => cancel),
    ];

/** A button that opens the dialog, so that each state can be seen on the page's own backdrop. */
function demo(label: string, props: Record<string, unknown>, slots: Record<string, () => unknown>, startOpen = false) {
    return {
        setup() {
            const open = ref(startOpen);
            return () =>
                h('div', { style: { display: 'inline-block', margin: '0 0.5rem 0.5rem 0' } }, [
                    h(AppColorButton, { onClick: () => (open.value = true) }, () => label),
                    h(
                        AppModal,
                        { title: 'Stahují se výsledky', ...props, open: open.value, 'onUpdate:open': (value: boolean) => (open.value = value) },
                        slots,
                    ),
                ]);
        },
    };
}

const meta = { title: 'LAC/Základ/AppModal' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Otevrene: Story = {
    name: 'Otevřený (jako dnes, zamčený)',
    render: () => demo('Otevřít', { dismissible: false }, { default: paragraphs, footer: buttons() }, true),
};
export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            h('div', [
                h(demo('Zamčený, tlačítka vypnutá', { dismissible: false }, { default: paragraphs, footer: buttons(true) })),
                h(demo('Zavíratelný', {}, { default: paragraphs, footer: buttons() })),
                h(demo('Bez patičky, široký', { size: 'xl', title: 'Hudební módy' }, { default: paragraphs })),
                h(
                    demo(
                        'Dlouhý obsah',
                        { title: 'Velmi dlouhý nadpis dialogu, který se musí zalomit na druhý řádek' },
                        { default: () => Array.from({ length: 12 }, paragraphs).flat(), footer: buttons() },
                    ),
                ),
                h(
                    demo(
                        'Prázdný',
                        { title: 'Vyhledávání hráčů' },
                        { default: () => h('p', { style: { color: 'var(--text-muted)' } }, 'Nic nenalezeno.') },
                    ),
                ),
                inLanguage('de_DE', () =>
                    h(
                        demo(
                            'Němčina',
                            { title: 'Die Ergebnisse werden heruntergeladen' },
                            { default: paragraphs, footer: buttons(false, 'Erneut versuchen', 'Abbrechen') },
                        ),
                    ),
                ),
            ]),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    // The dialog's own box is shown in the page (not modal), so it can stand beside the picture.
    render: () => ({
        setup: () => () =>
            compare('Dialog stahování', [{ src: downloadDialog, scale: 2 }], () =>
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
                        h('div', { class: 'app-dialog__body' }, paragraphs()),
                        h('div', { class: 'app-dialog__footer' }, buttons()()),
                    ],
                ),
            ),
    }),
};
