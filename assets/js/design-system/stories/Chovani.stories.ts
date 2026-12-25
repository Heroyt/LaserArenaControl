/** Scenarios for the behaviour tests (ui/behaviour.a11y.spec.ts): what was done shows below the component. */
import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { useConsoleControl } from '../../composables/useConsoleControl';
import NotificationStack from '../../layouts/NotificationStack.vue';
import AppGameControls from '../ui/AppGameControls/AppGameControls.vue';
import AppModal from '../ui/AppModal/AppModal.vue';
import AppNotice from '../ui/AppNotice/AppNotice.vue';
import AppPlayerRow from '../ui/AppPlayerRow/AppPlayerRow.vue';
import AppRepairDialog from '../ui/AppRepairDialog/AppRepairDialog.vue';
import AppSelect from '../ui/AppSelect/AppSelect.vue';
import AppThresholdForm from '../ui/AppThresholdForm/AppThresholdForm.vue';
import AppToast from '../ui/AppToast/AppToast.vue';
import type { ConsoleStatus, PlayerEntry, TeamKey } from '../ui/gameTypes';
import { stack, teams } from './lac'; // also loads the catalog's texts

// Declared, or Storybook drops them from the URL.
const meta = {
    title: 'LAC/Chování',
    argTypes: { status: { control: 'text' }, busy: { control: 'text' } },
} satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

const log = (text: string) => h('output', { 'data-log': '' }, text);

/** `args=status:PLAYING;busy:load`; without a status the console has not answered. */
export const Povely: Story = {
    render: (args: Record<string, unknown>) => ({
        setup() {
            const sent = ref<string[]>([]);
            const add = (command: string) => () => sent.value.push(command);
            return () =>
                stack([
                    h(AppGameControls, {
                        status: (args.status as ConsoleStatus) ?? null,
                        busy: args.busy as 'load' | undefined,
                        onLoad: add('load'),
                        onStart: add('start'),
                        onStop: add('stop'),
                    }),
                    log(sent.value.join(' ')),
                ]);
        },
    }),
};

export const Meze: Story = {
    render: () => ({
        setup() {
            const saved = ref('');
            return () =>
                stack([
                    h(AppThresholdForm, {
                        charge: 4,
                        empty: 3,
                        consoleLevel: 2,
                        onSave: (levels: object) => (saved.value = JSON.stringify(levels)),
                    }),
                    log(saved.value),
                ]);
        },
    }),
};

const button = (label: string, onClick: () => void) => h('button', { type: 'button', onClick }, label);

const toasts = {
    setup() {
        const shown = ref<'none' | 'error' | 'info'>('none');
        return () =>
            stack([
                button('Chyba', () => (shown.value = 'error')),
                button('Zpráva', () => (shown.value = 'info')),
                ...(shown.value === 'none' ? [] : [h(AppToast, { tone: shown.value, message: 'Spojení se ztratilo.' })]),
            ]);
    },
};
export const Hlaseni: Story = { name: 'Hlášení', render: () => toasts };

export const HlaseniVDialogu: Story = {
    name: 'Hlášení v dialogu',
    render: () => ({ setup: () => () => h(AppModal, { open: true, title: 'Oprava' }, () => h(toasts)) }),
};

/** Collapsed rows with each kind of choice; a row keeps what is picked, "Znovu" puts the first choice back. */
const chosen = {
    setup() {
        const first = [0, 2, 5, null] as const;
        const rows = [459, 550].flatMap((width) => first.map((team) => ({ width, team, id: `${width}-${team ?? 'none'}` })));
        const picked = ref<Record<string, TeamKey | null>>({});
        const value = (row: (typeof rows)[number]): TeamKey | null => (row.id in picked.value ? picked.value[row.id]! : row.team);
        return () =>
            stack([
                button('Znovu', () => (picked.value = {})),
                ...rows.map((row) =>
                    h('div', { style: { inlineSize: `${row.width}px` }, 'data-row': row.id }, [
                        h(AppPlayerRow, {
                            teams,
                            vest: { num: 1, type: 'vest', status: 'ok', info: '' },
                            player: { name: 'Hráč', team: value(row), vip: false, birthday: false, skill: 1, registered: false },
                            onUpdate: (change: Partial<PlayerEntry>) => {
                                if (change.team !== undefined) picked.value = { ...picked.value, [row.id]: change.team };
                            },
                        }),
                    ]),
                ),
            ]);
    },
};
export const VyberTymu: Story = { name: 'Výběr týmu v řádku', render: () => chosen };

export const UpozorneniSTextem: Story = {
    name: 'Upozornění s textem',
    render: () => ({
        setup: () => () =>
            stack([
                h(AppNotice, { title: 'Sada 3' }, () => [
                    'Nabijte ',
                    h('strong', 'vestu 6'),
                    ' před další hrou.',
                    h('p', 'Nechte ji nabít.'),
                    'Pak ji zkontrolujte.',
                ]),
            ]),
    }),
};

export const NacitajiciVyber: Story = {
    name: 'Načítající výběr',
    render: () => ({
        setup() {
            const sent = ref<unknown[]>([]);
            const options = [
                { value: 'a', label: 'První' },
                { value: 'b', label: 'Druhý' },
            ];
            return () =>
                stack([
                    h(AppSelect, {
                        label: 'Mód',
                        options,
                        loading: true,
                        modelValue: 'a',
                        'onUpdate:modelValue': (value: unknown) => sent.value.push(value),
                    }),
                    log(sent.value.join(' ')),
                ]);
        },
    }),
};

export const OpravaHnedOtevrena: Story = {
    name: 'Oprava otevřená hned',
    render: () => ({ setup: () => () => stack([h(AppRepairDialog, { open: true, name: 'Vesta 2', today: '2026-12-25' })]) }),
};

/** A message just before a dialog opens: it has to reach the region inside the dialog. */
export const HlaseniPredDialogem: Story = {
    name: 'Hlášení před dialogem',
    render: () => ({
        setup() {
            const open = ref(false);
            const toast = ref(false);
            const both = () => {
                toast.value = true;
                setTimeout(() => (open.value = true), 30);
            };
            return () =>
                stack([
                    button('Ohlásit a otevřít', both),
                    ...(toast.value ? [h(AppToast, { tone: 'info', message: 'Hra je nahraná.' })] : []),
                    h(AppModal, { open: open.value, title: 'Dialog' }, () => 'Obsah'),
                ]);
        },
    }),
};

/** A console command whose error reaches the person: the stack the staff pages' layout shows. */
export const ChybaKonzole: Story = {
    name: 'Chyba příkazu konzole',
    render: () => ({
        setup() {
            const console = useConsoleControl(1, '');
            return () => stack([button('Nahrát', () => void console.load('0-TEAM')), h(NotificationStack)]);
        },
    }),
};
