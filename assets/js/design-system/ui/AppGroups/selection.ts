/** Which players of a group are ticked for the vests. */
import type { GroupMember, GroupSelection, GroupSummary } from '../gameTypes';

/**
 * The players view's ticks (by member key) after players arrive: the group's first load, or a game imported since. Each
 * newcomer is ticked while a vest is left, from the top of the list, as today's page ticks when it loads a group. A tick
 * changed by hand changes no other, so more than there are vests can be ticked (the card warns).
 */
export function tickArrivals(players: readonly GroupMember[], vests: number, ticks: ReadonlyMap<string, boolean>): Map<string, boolean> {
    const next = new Map(ticks);
    let taken = players.filter((player) => next.get(player.key)).length;
    for (const player of players) {
        if (next.has(player.key)) continue;
        next.set(player.key, taken < vests);
        if (taken < vests) taken++;
    }
    return next;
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
