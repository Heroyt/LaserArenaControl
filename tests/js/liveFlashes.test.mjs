import assert from 'node:assert/strict';
import {test} from 'node:test';
import {takeFlashes} from '../../assets/js/includes/liveFlashes.ts';

// Run with `pnpm run test:js`.
test('a part of the screen flashes at most three times in any second', () => {
	const recent = [];
	// A hit's flash, then the two of a respawn, then another player's respawn.
	assert.equal(takeFlashes(recent, 1, 0), true);
	assert.equal(takeFlashes(recent, 2, 500), true);
	assert.equal(takeFlashes(recent, 2, 900), false);
	assert.equal(takeFlashes(recent, 1, 999), false);
	assert.equal(takeFlashes(recent, 1, 1000), true);
	assert.equal(takeFlashes(recent, 2, 1500), true);
});
