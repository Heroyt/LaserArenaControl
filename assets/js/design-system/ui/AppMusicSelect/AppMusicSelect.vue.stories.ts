import type { Meta, StoryObj } from '@storybook/vue3';
import { computed, h, ref } from 'vue';
import { caption, compare, inLanguage, stack, themes } from '../../stories/lac';
import today from '../../stories/today/setup-music.png';
import AppMusicSelect from './AppMusicSelect.vue';

const music = [
    { id: 1, name: 'Skladba 1', group: 'Skupina A' },
    { id: 2, name: 'Skladba 2', group: 'Skupina A' },
    { id: 3, name: 'Skladba s velmi dlouhým názvem pro zkoušku', group: null },
];
const playlists = [
    { id: 1, name: 'Playlist A' },
    { id: 2, name: 'Playlist B' },
];

const one = (start: { grouped?: boolean; usePlaylist?: boolean } = {}, width = '19.5rem') =>
    h({
        setup() {
            const grouped = ref(start.grouped ?? false);
            const usePlaylist = ref(start.usePlaylist ?? false);
            const options = computed(() =>
                grouped.value
                    ? [
                          { value: 'g-1-2', name: 'Skupina A', group: null },
                          { value: '3', name: music[2]!.name, group: null },
                      ]
                    : music.map((mode) => ({ value: String(mode.id), name: mode.name, group: mode.group })),
            );
            const value = ref(grouped.value ? 'g-1-2' : '1');
            const playlist = ref(1);
            const said = ref('');
            return () =>
                h('div', { style: { inlineSize: width, maxInlineSize: '100%' } }, [
                    h(AppMusicSelect, {
                        options: options.value,
                        playlists,
                        grouped: grouped.value,
                        usePlaylist: usePlaylist.value,
                        value: value.value,
                        playlistId: playlist.value,
                        'onUpdate:grouped': (v: boolean) => ((grouped.value = v), (value.value = v ? 'g-1-2' : '1')),
                        'onUpdate:usePlaylist': (v: boolean) => (usePlaylist.value = v),
                        'onUpdate:value': (v: string) => (value.value = v),
                        'onUpdate:playlistId': (v: number) => (playlist.value = v),
                        onShuffle: () => (said.value = 'náhodně'),
                        onOverview: () => (said.value = 'přehled'),
                    }),
                    h('p', { role: 'status', style: { margin: 0, fontSize: 'var(--step--1)' } }, said.value),
                ]);
        },
    });

const meta = { title: 'LAC/Nová hra/AppMusicSelect' } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;

export const Stavy: Story = {
    render: () => ({
        setup: () => () =>
            themes(() =>
                stack([
                    caption('Jednotlivé skladby, sloučené skupiny, playlist'),
                    one(),
                    one({ grouped: true }),
                    one({ usePlaylist: true }),
                    caption('Úzké: tlačítka se zalomí, jméno se nezkrátí na písmeno'),
                    one({}, '15rem'),
                    inLanguage('de_DE', () => one()),
                ]),
            ),
    }),
};
export const DnesNove: Story = {
    name: 'Dnes | nově',
    render: () => ({ setup: () => () => compare('Hudební mód', [{ src: today, scale: 2 }], () => one()) }),
};
