import type { Meta, StoryObj } from '@storybook/vue3';
import { defineComponent, h, ref } from 'vue';
import { opener, searchLong, searchResults } from '../../stories/drawersData';
import { compare, darkPage, inLanguage, row, stack, storyFrame } from '../../stories/lac';
import today from '../../stories/today/user-search.png';
import AppUserSearch, { type SearchResult } from './AppUserSearch.vue';

/** The dialog with a search of its own: it answers the fixtures after a moment. */
const search = (options: { query?: string; results?: SearchResult[]; loading?: boolean; initially?: boolean; label?: string } = {}) =>
    h(
        defineComponent({
            setup() {
                const query = ref(options.query ?? '');
                const results = ref(options.results ?? []);
                const loading = ref(options.loading ?? false);
                const picked = ref('');
                let timer: ReturnType<typeof setTimeout> | undefined;
                const type = (value: string) => {
                    query.value = value;
                    results.value = [];
                    loading.value = value !== '';
                    clearTimeout(timer);
                    timer = setTimeout(() => {
                        results.value = searchResults.filter((r) => `${r.code} ${r.nickname} ${r.email}`.toLowerCase().includes(value.toLowerCase()));
                        loading.value = false;
                    }, 500);
                };
                return () =>
                    stack([
                        opener(
                            options.label ?? 'Vyhledat hráče',
                            (open, set) =>
                                h(AppUserSearch, {
                                    open,
                                    'onUpdate:open': set,
                                    query: query.value,
                                    'onUpdate:query': type,
                                    results: results.value,
                                    loading: loading.value,
                                    onPick: (result: SearchResult) => (picked.value = `pick ${result.code}`),
                                }),
                            options.initially,
                        ),
                        h('output', { 'data-log': '' }, picked.value),
                    ]);
            },
        }),
    );

const meta = { title: 'LAC/Nová hra/AppUserSearch' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            row([
                search({ label: 'Prázdné' }),
                search({ label: 'Hledá se', query: 'Al', results: searchResults.slice(0, 1), loading: true }),
                search({ label: 'Nalezeno', query: 'Al', results: searchResults }),
                search({ label: 'Nic nenalezeno', query: 'Zzz' }),
                search({ label: 'Dlouhé texty', query: 'Max', results: searchLong }),
                inLanguage('de_DE', () => search({ label: 'Deutsch', query: 'Al', results: searchResults })),
            ]),
    }),
};
export const Otevreny: Story = {
    name: 'Otevřený',
    render: () => ({ setup: () => () => search({ query: 'Al', results: searchResults, initially: true }) }),
};
export const Prazdny: Story = { name: 'Prázdný', render: () => ({ setup: () => () => search({ initially: true }) }) };
export const Dlouhy: Story = {
    name: 'Dlouhé texty',
    render: () => ({ setup: () => () => search({ query: 'Max', results: searchLong, initially: true }) }),
};
export const Tmavy: Story = {
    name: 'Tmavý',
    render: () => ({ setup: () => () => darkPage(() => search({ query: 'Al', results: searchResults, initially: true })) }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({
        setup: () => () =>
            compare('Vyhledání hráče', [{ src: today, scale: 1 }], () =>
                storyFrame('lac-nová-hra-appusersearch--otevreny', 520, 440, 'Nové vyhledání'),
            ),
    }),
};
