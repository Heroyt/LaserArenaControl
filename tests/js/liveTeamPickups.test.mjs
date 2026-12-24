import assert from 'node:assert/strict';
import {test} from 'node:test';
import {groupTeamPickups} from '../../assets/js/includes/liveTeamPickups.ts';

// Run with `pnpm run test:js`.
const view = {
	players: [{vest: 1, team: 1}, {vest: 3, team: 1}, {vest: 8, team: 1}, {vest: 9, team: 2}, {vest: 10, team: 2}],
	teams: [{team: 1, name: 'Zelený tým'}, {team: 2, name: 'Modrý tým'}],
};
const labels = {'power.shield': 'štít', 'power.unknown': 'bonus'};
const at = Date.parse('2030-01-15T18:00:00+01:00');
const pickup = (vest, team, type, delay = 0, pod = 59) => ({
	text: `${vest}: ${type}`, team, kind: type === 'unknown' ? 'bonus' : type, t: 100 + delay / 1000, seq: vest,
	pickup: {vest, type, at: at + delay, pod, unconfirmed: false},
});

test('a pickup of the whole team is one row, named by the pack the console named', () => {
	// Two packs told late as unknown, one named by the console's row.
	const events = [pickup(3, 1, 'shield', 2000, null), pickup(1, 1, 'unknown'), pickup(8, 1, 'unknown'), pickup(9, 2, 'shield')];

	const rows = groupTeamPickups(events, view, labels);

	assert.deepEqual(rows.map(row => [row.text, row.kind, row.t]), [['9: shield', 'shield', 100], ['Zelený tým: štít', 'shield', 100]]);
});

test('single pickups stay, however close', () => {
	// Not the whole team, or not from one pod, or not at once.
	const events = [
		pickup(1, 1, 'shield'), pickup(3, 1, 'shield'),
		pickup(9, 2, 'shield'), pickup(10, 2, 'shield', 500, 60),
		pickup(8, 1, 'shield', 7000),
	];

	assert.deepEqual(groupTeamPickups(events, view, labels), events);
});

test('the base of a game: six shields for the four packs of a team make six rows', () => {
	// As a base gives them: the console names at most one pack's row, a second after the command.
	const green = {
		players: [{vest: 1, team: 1}, {vest: 3, team: 1}, {vest: 8, team: 1}, {vest: 12, team: 1}, {vest: 2, team: 2}],
		teams: view.teams,
	};
	const commands = ['18:00:10', '18:00:40', '18:01:45', '18:02:55', '18:04:05', '18:06:40'];
	const named = {'18:00:10': 1, '18:00:40': 3, '18:02:55': 12};
	const events = commands.flatMap(time => [1, 3, 8, 12].map(vest => {
		const known = named[time] === vest;
		return pickup(vest, 1, known ? 'shield' : 'unknown', Date.parse(`2030-01-15T${time}+01:00`) - at + (known ? 1000 : 0));
	}));

	const rows = groupTeamPickups(events, green, labels);

	assert.deepEqual(rows.map(row => row.text), [
		'Zelený tým: štít', 'Zelený tým: štít', 'Zelený tým: bonus', 'Zelený tým: štít', 'Zelený tým: bonus', 'Zelený tým: bonus',
	]);
});

test('a pickup nothing shows the pack got stands only in the row of its team', () => {
	const doubted = vest => ({...pickup(vest, 1, 'unknown'), pickup: {vest, type: 'unknown', at, pod: 59, unconfirmed: true}});

	assert.deepEqual(groupTeamPickups([doubted(1), doubted(3)], view, labels), []);
	assert.deepEqual(
		groupTeamPickups([doubted(1), doubted(3), pickup(8, 1, 'shield', 1000)], view, labels).map(row => row.text),
		['Zelený tým: štít'],
	);
});
