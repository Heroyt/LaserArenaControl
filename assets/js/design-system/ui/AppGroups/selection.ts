/** Which players of a group are ticked for the vests. The operator's own ticks are remembered; the rest follow today's rule. */
import type { GroupMember, GroupSelection, GroupSummary } from '../gameTypes';

/**
 * The players view: as many are ticked as there are vests, from the top of the list, the operator's own choices first.
 * Also a player who came since (a game of the group was imported) is ticked while a vest is left.
 */
export function tickedPlayers(players: readonly GroupMember[], vests: number, chosen: ReadonlyMap<string, boolean>): Set<string> {
    const ticked = new Set(players.filter((player) => chosen.get(player.key) === true).map((player) => player.key));
    for (const player of players) {
        if (ticked.size >= vests) break;
        if (!chosen.has(player.key)) ticked.add(player.key);
    }
    return ticked;
}

/** A row of the teams view: a player may have played in more teams of a group, each row is ticked on its own. */
export const teamTick = (team: string, member: string) => `${team}/${member}`;

/** What goes to the vests: the ticked players of the view, in the order of its list; the teams view brings their teams. `ticked` holds member keys in the players view, `teamTick()` keys in the teams view. */
export function groupSelection(group: GroupSummary, view: 'players' | 'teams', ticked: ReadonlySet<string>): GroupSelection {
    const player = ({ name, skill, vest }: GroupMember) => ({ name, skill, vest });
    const players =
        view === 'players'
            ? group.players.filter((member) => ticked.has(member.key)).map(player)
            : group.teams.flatMap(({ key, color, name, players: members }) =>
                  members.filter((member) => ticked.has(teamTick(key, member.key))).map((member) => ({ ...player(member), team: { color, name } })),
              );
    return { id: group.id, name: group.name, players };
}
