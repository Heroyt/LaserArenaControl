import type { TeamKey } from '@/design-system';
import { computed, shallowRef, watch, type WritableComputedRef } from 'vue';
import type { GameForm } from './useGameForm';

/**
 * Fisher-Yates in place. The same draws of `Math.random()` as the Latte pages' `includes/functions` `shuffle`, which
 * the strict type check of the Vue code cannot import.
 */
function shuffle<T>(list: T[]): T[] {
    for (let i = list.length - 1; i >= 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [list[i], list[j]] = [list[j]!, list[i]!];
    }
    return list;
}

/** A team for a vest, in the order the teams are given out: of linked rows, the last one counts. */
export type TeamAssignment = [vest: number, team: TeamKey];

/** The shuffled players dealt one by one to the shuffled teams. */
export function randomSplit(players: readonly number[], teams: readonly TeamKey[]): TeamAssignment[] {
    // Players first: the order of the draws.
    const order = shuffle([...players]);
    const colours = shuffle([...teams]);
    return order.map((vest, i) => [vest, colours[i % colours.length]!]);
}

/**
 * The players by their stars, the strongest dealt first, then random swaps between two teams while they bring the
 * teams nearer to the average.
 */
export function fairSplit(players: readonly { vest: number; skill: number }[], teams: readonly TeamKey[]): TeamAssignment[] {
    let groups = shuffle([...teams]).map((team) => ({ team, skill: 0, players: [] as { vest: number; skill: number }[] }));
    const bySkill: Record<number, { vest: number; skill: number }[]> = {};
    let sum = 0;
    for (const player of players) {
        (bySkill[player.skill] ??= []).push(player);
        sum += player.skill;
    }
    // Numeric keys come in ascending order.
    const skills = Object.keys(bySkill).map(Number);
    // Equal players: any split is fair.
    if (skills.length === 1)
        return randomSplit(
            players.map((player) => player.vest),
            teams,
        );
    for (const skill of skills) bySkill[skill] = shuffle(bySkill[skill]!);
    skills
        .reverse()
        .flatMap((skill) => bySkill[skill]!)
        .forEach((player, i) => {
            const group = groups[i % groups.length]!;
            group.players.push(player);
            group.skill += player.skill;
        });

    const average = sum / groups.length;
    for (let i = 0, idle = 0; i < 500 && idle < 40; i++) {
        groups = shuffle(groups);
        const first = groups[0]!;
        const second = groups[1]!;
        const score = Math.abs(first.skill - average) + Math.abs(second.skill - average);
        const a = Math.floor(Math.random() * first.players.length);
        const b = Math.floor(Math.random() * second.players.length);
        const one = first.players[a];
        const other = second.players[b];
        // With more teams than players one of the two may be empty.
        if (!one || !other) {
            idle++;
            continue;
        }
        if (one.skill === other.skill) {
            if (Math.random() <= 0.5) {
                first.players[a] = other;
                second.players[b] = one;
            }
            idle++;
            continue;
        }
        const firstSkill = first.skill - one.skill + other.skill;
        const secondSkill = second.skill - other.skill + one.skill;
        if (Math.abs(firstSkill - average) + Math.abs(secondSkill - average) < score) {
            first.players[a] = other;
            second.players[b] = one;
            first.skill = firstSkill;
            second.skill = secondSkill;
            idle = 0;
            continue;
        }
        idle++;
    }
    return groups.flatMap((group) => group.players.map((player): TeamAssignment => [player.vest, group.team]));
}

export interface RandomTeams {
    /** The colours to split into, in the order of the colours. */
    selected: WritableComputedRef<TeamKey[]>;
    /** False, with the reason in the form's `problems` and the teams as they were, when a split is impossible. */
    shuffle(): boolean;
    shuffleFair(): boolean;
}

/** Random and fair split of the form's players into the picked colours. */
export function useRandomTeams(form: GameForm): RandomTeams {
    const picked = shallowRef<TeamKey[]>([]);
    // A colour the mode does not allow is unpicked, not only hidden.
    watch(
        () => form.allowedTeams.value,
        (allowed) => (picked.value = picked.value.filter((team) => allowed.includes(team))),
        { flush: 'sync' },
    );
    const selected = computed({
        get: () => form.allowedTeams.value.filter((team) => picked.value.includes(team)),
        set: (teams: TeamKey[]) => {
            picked.value = teams;
            form.report(null);
        },
    });

    function split(assign: (vests: number[], teams: TeamKey[]) => TeamAssignment[]): boolean {
        const active = form.activeVests.value;
        // A registered player on two vests is one person: dealt once, and the link gives both vests the team.
        const vests = active.filter((vest) => {
            const { code } = form.players[vest]!;
            return code === '' || active.find((other) => form.players[other]!.code === code) === vest;
        });
        const teams = selected.value;
        if (vests.length < 2) {
            form.report({ rows: 'no-players' });
            return false;
        }
        if (teams.length < 2) {
            form.report({ colours: true });
            return false;
        }
        for (const vest of form.order.value) form.assignTeam(vest, null);
        for (const [vest, team] of assign(vests, teams)) form.assignTeam(vest, team);
        return true;
    }

    return {
        selected,
        shuffle: () => split(randomSplit),
        shuffleFair: () =>
            split((vests, teams) =>
                fairSplit(
                    vests.map((vest) => ({ vest, skill: form.players[vest]!.skill })),
                    teams,
                ),
            ),
    };
}
