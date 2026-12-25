import { computed, reactive, toValue, type ComputedRef, type MaybeRefOrGetter, type WritableComputedRef } from 'vue';
import type { MusicModeOption, PlaylistOption } from './types';

/** The same keys as the Latte pages. */
const GROUPED_KEY = 'group-music-mode';
const PLAYLIST_KEY = 'use-playlist';

export interface MusicChoiceOption {
    /** A music mode's id, or `g-{id}-{id}…` for a group: the server picks one of them at load. */
    value: string;
    name: string;
    /** The group heading of a single music mode. */
    group: string | null;
    /** The music modes the option stands for. */
    ids: number[];
}

export interface MusicChoice {
    /** For watching: everything the choice consists of. */
    readonly state: Readonly<{ grouped: boolean; usePlaylist: boolean; value: string; playlistId: number | null }>;
    /** The choices of the select; grouped, each run of modes of one group is one choice. */
    options: ComputedRef<MusicChoiceOption[]>;
    grouped: WritableComputedRef<boolean>;
    usePlaylist: WritableComputedRef<boolean>;
    /** The chosen option's value; empty for no music. */
    value: WritableComputedRef<string>;
    playlistId: WritableComputedRef<number | null>;
    /** A random choice of the select. */
    shuffle(): void;
    /** A group's card of the overview: the whole group. */
    pickGroup(name: string): void;
    /** One mode of a card of the overview. */
    pickMode(id: number): void;
    /** The mode of a game put into the form. One the arena no longer has leaves no music chosen. */
    choose(id: number): void;
    choosePlaylist(id: number): void;
    /** The one music mode a game is saved with: a random one of the playlist or of the group. */
    pickId(): number | null;
    /** After the lists changed: a choice they no longer offer gives way to a fresh form's. */
    follow(): void;
}

/** The music of a game: one mode, one of a group of modes, or one of a playlist. */
export function useMusicChoice(
    music: MaybeRefOrGetter<readonly MusicModeOption[]>,
    playlists: MaybeRefOrGetter<readonly PlaylistOption[]>,
    storage: Pick<Storage, 'getItem' | 'setItem'> = localStorage,
): MusicChoice {
    const state = reactive({
        grouped: storage.getItem(GROUPED_KEY) === '1',
        usePlaylist: storage.getItem(PLAYLIST_KEY) === '1',
        value: '',
        playlistId: (toValue(playlists)[0]?.id ?? null) as number | null,
    });

    const options = computed(() => {
        const list: MusicChoiceOption[] = [];
        for (const mode of toValue(music)) {
            const group = mode.group || null;
            const last = list.at(-1);
            if (state.grouped && group !== null) {
                if (last && last.value.startsWith('g-') && last.name === group) last.ids.push(mode.id);
                else list.push({ value: 'g-', name: group, group: null, ids: [mode.id] });
            } else {
                list.push({ value: String(mode.id), name: mode.name, group, ids: [mode.id] });
            }
        }
        // By id, as the old page made a group's value: the order of the list may differ.
        for (const option of list) {
            if (option.value === 'g-') option.value = `g-${option.ids.sort((a, b) => a - b).join('-')}`;
        }
        return list;
    });

    /** A fresh form's choice: the first one; grouped, the group of the first mode. */
    function fresh(): string {
        const first = toValue(music)[0];
        return (state.grouped && first ? holding(first.id) : undefined) ?? options.value[0]?.value ?? '';
    }
    state.value = fresh();

    /** The group choice that holds the mode. */
    function holding(id: number): string | undefined {
        return options.value.find((option) => option.value.startsWith('g-') && option.ids.includes(id))?.value;
    }

    const random = <T>(list: readonly T[]): T | undefined => list[Math.floor(Math.random() * list.length)];

    function setGrouped(grouped: boolean): void {
        if (grouped === state.grouped) return;
        // Ungrouping leaves one of the group's modes chosen.
        const members = options.value.find((option) => option.value === state.value)?.ids ?? [];
        const wasGroup = state.value.startsWith('g-');
        state.grouped = grouped;
        storage.setItem(GROUPED_KEY, grouped ? '1' : '0');
        if (grouped) {
            const id = Number(state.value);
            state.value = holding(id) ?? state.value;
        } else if (wasGroup) {
            state.value = String(random(members));
        }
    }

    function follow(): void {
        if (state.value !== '' && !options.value.some((option) => option.value === state.value)) {
            // A group whose modes changed is still that group.
            const members = state.value.startsWith('g-') ? state.value.slice(2).split('-').map(Number) : [];
            state.value = members.map((id) => holding(id)).find((value) => value !== undefined) ?? fresh();
        }
        const lists = toValue(playlists);
        if (state.playlistId !== null && !lists.some((list) => list.id === state.playlistId)) state.playlistId = lists[0]?.id ?? null;
    }

    function setUsePlaylist(usePlaylist: boolean): void {
        state.usePlaylist = usePlaylist;
        storage.setItem(PLAYLIST_KEY, usePlaylist ? '1' : '0');
    }

    function shuffle(): void {
        const option = random(options.value);
        if (option) state.value = option.value;
    }

    function pickGroup(name: string): void {
        setGrouped(true);
        const option =
            options.value.find((item) => item.value.startsWith('g-') && item.name === name) ??
            // A mode without a group has its own card.
            options.value.find((item) => item.group === null && item.name === name);
        if (option) state.value = option.value;
    }

    function pickMode(id: number): void {
        setGrouped(false);
        state.value = String(id);
    }

    function choose(id: number): void {
        state.value = options.value.some((option) => option.value === String(id)) ? String(id) : (holding(id) ?? '');
    }

    function choosePlaylist(id: number): void {
        state.playlistId = toValue(playlists).some((playlist) => playlist.id === id) ? id : null;
    }

    function pickId(): number | null {
        if (state.usePlaylist && state.playlistId !== null) {
            const playlist = toValue(playlists).find((item) => item.id === state.playlistId);
            return random(playlist?.musicIds ?? []) ?? null;
        }
        if (state.value.startsWith('g-')) return random(options.value.find((option) => option.value === state.value)?.ids ?? []) ?? null;
        return state.value === '' ? null : Number(state.value);
    }

    return {
        state,
        options,
        grouped: computed({ get: () => state.grouped, set: setGrouped }),
        usePlaylist: computed({ get: () => state.usePlaylist, set: setUsePlaylist }),
        value: computed({ get: () => state.value, set: (value: string) => (state.value = value) }),
        playlistId: computed({ get: () => state.playlistId, set: (id: number | null) => (state.playlistId = id) }),
        shuffle,
        pickGroup,
        pickMode,
        choose,
        choosePlaylist,
        pickId,
        follow,
    };
}
