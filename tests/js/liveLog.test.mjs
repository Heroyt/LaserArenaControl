import assert from 'node:assert/strict';
import {test} from 'node:test';
import {LOG_FLASH_GAP_MS, logFlashes, logKey} from '../../assets/js/includes/liveLog.ts';

// Run with `pnpm run test:js`.
test('the log lights up at most as often as the gap allows, however fast the hits come', () => {
	const starts = [];
	let drawn = new Set();
	let flashedAt = -Infinity;
	// A hit every 100 ms for five seconds.
	for (let now = 0; now < 5000; now += 100) {
		const keys = [logKey({seq: now, t: 1, shooter: 1, target: 2}), ...drawn];
		if (logFlashes(drawn, keys, now, flashedAt)) {
			starts.push(now);
			flashedAt = now;
		}
		drawn = new Set(keys);
	}

	for (const start of starts) {
		assert.ok(starts.filter(other => other >= start && other < start + 1000).length <= 3, `more than three in the second from ${start}`);
	}
	assert.ok(starts.every((start, i) => i === 0 || start - starts[i - 1] >= LOG_FLASH_GAP_MS));
});

test('a row drawn before does not light the log up again, a changed one does once', () => {
	const notice = {kind: 'lead', t: 10, seq: 3, team: 1, text: 'P3 vede'};
	const team = {kind: 'shield', t: 9, seq: 2, team: 1, text: 'Red: štít'};
	const drawn = new Set([logKey(notice)]);

	assert.equal(logFlashes(drawn, [logKey(notice)], 10_000, -Infinity), false);
	// The pickups of a pair put together into the team's row.
	assert.equal(logFlashes(drawn, [logKey(notice), logKey(team)], 10_000, -Infinity), true);
	assert.equal(logFlashes(null, [logKey(team)], 10_000, -Infinity), false, 'the first drawing');
});
