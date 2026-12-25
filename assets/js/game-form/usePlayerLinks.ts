import { computed, toValue, type ComputedRef, type MaybeRefOrGetter } from 'vue';
import { isActive } from './players';
import type { FormPlayer } from './types';

/** Linked rows share a colour of this list; it is not a team colour. */
const COLOURS = [
    '#e6194b',
    '#3cb44b',
    '#ffe119',
    '#4363d8',
    '#f58231',
    '#911eb4',
    '#46f0f0',
    '#f032e6',
    '#bcf60c',
    '#fabebe',
    '#008080',
    '#e6beff',
    '#9a6324',
    '#fffac8',
    '#800000',
    '#aaffc3',
    '#808000',
    '#ffd8b1',
    '#000075',
    '#808080',
];

export interface PlayerLink {
    /** Sent with the export: the results of players with the same hash are merged. */
    hash: number;
    color: string;
    /** The linked vests, this one included, in the order of the rows. */
    vests: number[];
}

/** Who is the same person: the same code, or without a code the same name in the same team. */
export const playerIdentifier = (player: Readonly<FormPlayer>): string => player.code || `${player.name}|${player.team}`;

export function linkHash(identifier: string): number {
    let hash = 0;
    for (let i = 0; i < identifier.length; i++) hash = identifier.charCodeAt(i) + ((hash << 5) - hash);
    return Math.abs(hash);
}

export interface PlayerLinks {
    /** The linked rows by vest number. */
    links: ComputedRef<Record<number, PlayerLink>>;
    /** The vest and everybody linked with it. */
    groupOf(vest: number): readonly number[];
}

/**
 * The linked rows of the form, recomputed from the players.
 *
 * @param order The vest numbers in the order of the rows.
 */
export function usePlayerLinks(players: Readonly<Record<number, Readonly<FormPlayer>>>, order: MaybeRefOrGetter<readonly number[]>): PlayerLinks {
    const links = computed(() => {
        const groups = new Map<string, number[]>();
        for (const vest of toValue(order)) {
            const player = players[vest]!;
            // Without a code and a team, the same name says nothing: two players, not one.
            if (!isActive(player) || (player.code === '' && player.team === null)) continue;
            const identifier = playerIdentifier(player);
            const group = groups.get(identifier);
            if (group) group.push(vest);
            else groups.set(identifier, [vest]);
        }
        const linked: Record<number, PlayerLink> = {};
        for (const [identifier, vests] of groups) {
            if (vests.length < 2) continue;
            const hash = linkHash(identifier);
            const link = { hash, color: COLOURS[hash % COLOURS.length]!, vests };
            for (const vest of vests) linked[vest] = link;
        }
        return linked;
    });

    return {
        links,
        groupOf: (vest: number) => links.value[vest]?.vests ?? [vest],
    };
}
