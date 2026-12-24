import type {LiveView} from './liveFeed';
import type {LiveNotice} from './liveNotices';
import type {LiveLabels} from './liveRender';

/** A pod gives a power to a whole team at once; the console's rows of the packs lie at most this far apart. */
const TEAM_PICKUP_MS = 6000;

/**
 * The notices with the pickups of a whole team (every pack of it, from one pod, at once) as one row in the team's name.
 * The pickups come one per pack, some of them late, so the rows are put together each time the log is drawn. A pickup
 * nothing has shown the pack got (`unconfirmed`) stands only in such a row: the team did get the pod's gift.
 */
export function groupTeamPickups(events: LiveNotice[], view: LiveView | null, labels: LiveLabels): LiveNotice[] {
	const certain = (event: LiveNotice) => !event.pickup?.unconfirmed;
	if (view === null || view.teams.length < 2) {
		return events.filter(certain);
	}
	const size = new Map<number, number>();
	for (const player of view.players) {
		size.set(player.team, (size.get(player.team) ?? 0) + 1);
	}
	const grouped = new Set<LiveNotice>();
	const rows: LiveNotice[] = [];
	const pickups = events.filter(event => event.pickup !== undefined && event.team !== null)
		.sort((a, b) => a.pickup!.at - b.pickup!.at);
	for (const first of pickups) {
		if (grouped.has(first)) {
			continue;
		}
		const together = pickups.filter(other => !grouped.has(other) && other.team === first.team
			&& other.pickup!.at - first.pickup!.at >= 0 && other.pickup!.at - first.pickup!.at <= TEAM_PICKUP_MS
			&& (other.pickup!.pod === null || first.pickup!.pod === null || other.pickup!.pod === first.pickup!.pod));
		const packs = size.get(first.team!) ?? 0;
		if (packs < 2 || new Set(together.map(one => one.pickup!.vest)).size < packs) {
			continue;
		}
		// The power is that of a pack whose row the console named.
		const named = together.find(one => one.pickup!.type !== 'unknown') ?? first;
		const team = view.teams.find(one => one.team === first.team);
		together.forEach(one => grouped.add(one));
		rows.push({
			text: `${team?.name ?? ''}: ${labels[`power.${named.pickup!.type}`] ?? named.pickup!.type}`,
			team: first.team,
			kind: named.kind,
			t: Math.min(...together.map(one => one.t)),
			seq: Math.min(...together.map(one => one.seq)),
		});
	}
	return [...events.filter(event => !grouped.has(event) && certain(event)), ...rows];
}
