import type { TeamKey } from '@/design-system';
import type { GameImport, ImportedPlayer } from './types';

export interface GroupPlayer {
    name: string;
    /** The rating. */
    skill: number;
    /** The player's favourite vest. */
    vest: number | string | null;
    /** Only when the group's teams are loaded. */
    team?: { color: TeamKey; name: string };
}

export interface GroupSelection {
    id: number;
    name: string;
    /** The ticked players, in the order of the list. */
    players: readonly GroupPlayer[];
}

/**
 * A group's ticked players on the vests: each on the favourite one if it is free, the others, from the end of the
 * list, on the lowest free vests; who is left over is not loaded. The mode, its variations and the music stay.
 *
 * @returns null with nobody ticked: there is nothing to load and the form stays.
 */
export function groupGame(
    group: GroupSelection,
    vests: readonly number[],
    mode: { id: number; variations: Record<string, string> },
): GameImport | null {
    if (group.players.length === 0) return null;
    const free = new Set([...vests].sort((a, b) => a - b));
    const players: Record<string, ImportedPlayer> = {};
    const teams: Record<string, { name: string; color: TeamKey }> = {};
    const rest: ImportedPlayer[] = [];
    for (const { name, skill, vest, team } of group.players) {
        const player: ImportedPlayer = { name, skill, color: team?.color };
        if (team) teams[team.color] ??= { name: team.name, color: team.color };
        const favourite = Number(vest);
        if (free.delete(favourite)) players[favourite] = { ...player, vest: favourite };
        else rest.push(player);
    }
    for (const vest of free) {
        const player = rest.pop();
        if (!player) break;
        players[vest] = { ...player, vest };
    }
    return {
        playerCount: group.players.length,
        mode,
        players,
        teams,
        group: { id: group.id, name: group.name, active: true },
    };
}
