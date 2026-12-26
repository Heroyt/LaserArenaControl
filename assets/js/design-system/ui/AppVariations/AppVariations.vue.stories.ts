import type { Meta, StoryObj } from '@storybook/vue3';
import { h, ref } from 'vue';
import { langText } from '../../../copy';
import { caption, compare, inLanguage, stack, themes } from '../../stories/lac';
import todayClosed from '../../stories/today/setup-variations-closed.png';
import today from '../../stories/today/setup-variations.png';
import AppCollapse from '../AppCollapse/AppCollapse.vue';
import type { ModeVariation } from '../gameTypes';
import AppVariations from './AppVariations.vue';

const values = (...labels: string[]) => labels.map((label, i) => ({ suffix: `-${i}`, label }));
export const variations: ModeVariation[] = [
    { id: 1, name: 'Délka', values: values('15 minut', '13 minut', '12 minut', '10 minut') },
    { id: 2, name: 'Miny', values: values('Ne', 'Ano') },
    { id: 3, name: 'Hit streak', values: values('Ne', '3 zásahy', '5 zásahů') },
];
const many: ModeVariation[] = [{ id: 4, name: 'Zkušební výběr', values: values('Jedna', 'Dvě', 'Tři', 'Čtyři', 'Pět') }];

const one = (list: ModeVariation[], start = false, width = '40rem') =>
    h({
        setup() {
            const open = ref(start);
            const chosen = ref<Record<string, string>>(Object.fromEntries(list.map((item) => [item.id, item.values[0]!.suffix])));
            return () =>
                h('div', { style: { inlineSize: width, maxInlineSize: '100%' } }, [
                    // As on the page: the content of a collapse, which a mode without variations does not have.
                    list.length
                        ? h(
                              AppCollapse,
                              {
                                  label: langText('setup.variations'),
                                  openIcon: 'eye',
                                  closedIcon: 'eye-slash',
                                  open: open.value,
                                  'onUpdate:open': (v: boolean) => (open.value = v),
                              },
                              () =>
                                  h(AppVariations, {
                                      variations: list,
                                      chosen: chosen.value,
                                      onSetVariation: (id: number, suffix: string) => (chosen.value = { ...chosen.value, [id]: suffix }),
                                  }),
                          )
                        : null,
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppVariations', excludeStories: ['variations'] } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Sbalené a rozbalené'),
                    one(variations),
                    one(variations, true),
                    caption('Od pěti hodnot výběr; mód bez variací neukáže nic'),
                    one(many, true),
                    one([], true),
                    caption('Úzké a německy'),
                    inLanguage('de_DE', () => one(variations, true, '18rem')),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare(
                'Variace',
                [
                    { src: todayClosed, scale: 2 },
                    { src: today, scale: 2 },
                ],
                () => stack([one(variations), one(variations, true)]),
            ),
    }),
};
