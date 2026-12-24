import assert from 'node:assert/strict';
import {test} from 'node:test';
import {RELOAD_REQUEST_PAUSE_MS, takeReloadTurn} from '../../assets/js/includes/reloadPause.ts';

// Run with `pnpm run test:js`.
test('one reload pause for every screen of the page', () => {
	const start = 1_000_000;
	// The screen of an ended game asks.
	assert.equal(takeReloadTurn(start), true);
	// The copy the gate loads for it sees the game ended in its first state: it must wait.
	assert.equal(takeReloadTurn(start + 50), false);
	assert.equal(takeReloadTurn(start + RELOAD_REQUEST_PAUSE_MS - 1), false);
	assert.equal(takeReloadTurn(start + RELOAD_REQUEST_PAUSE_MS), true);
});
