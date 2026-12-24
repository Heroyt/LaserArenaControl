import assert from 'node:assert/strict';
import {test} from 'node:test';
import {build} from 'esbuild';

// Run with `pnpm run test:js`.
test('the idle screen never covers a dialog, nor a console that plays no game', async t => {
	const bundle = await build({
		entryPoints: ['assets/js/activityMonitor.ts'], bundle: true, write: false, format: 'esm', platform: 'node', logLevel: 'silent',
	});
	const {default: ActivityMonitor} = await import(`data:text/javascript,${encodeURIComponent(bundle.outputFiles[0].text)}`);

	const screen = {style: {display: 'none'}, classList: {add() {}, remove() {}}, querySelector: () => ({innerHTML: ''})};
	const page = new EventTarget();
	let dialog = null;
	page.getElementById = () => screen;
	page.querySelector = () => dialog;
	page.body = {dataset: {}};
	globalThis.document = page;
	globalThis.activeGame = {players: {}};
	t.mock.timers.enable({apis: ['setTimeout']});

	const monitor = new ActivityMonitor();
	const shownAfterIdle = () => {
		monitor.reset();
		t.mock.timers.tick(15_300);
		return screen.style.display === 'flex';
	};
	assert.equal(shownAfterIdle(), true);

	// A dialog opens over the idle screen: the screen goes, and does not come back while the dialog is open.
	dialog = {};
	page.dispatchEvent(new Event('show.bs.modal'));
	t.mock.timers.tick(15_300);
	assert.equal(screen.style.display, 'none');
	dialog = null;

	for (const status of ['DOWNLOAD', 'DOWNLOADING', 'STANDBY']) {
		page.body.dataset.consoleStatus = status;
		assert.equal(shownAfterIdle(), false, status);
	}
	for (const status of ['ARMED', 'PLAYING']) {
		page.body.dataset.consoleStatus = status;
		assert.equal(shownAfterIdle(), true, status);
	}
	// The game is stopped while the screen is up.
	page.body.dataset.consoleStatus = 'STANDBY';
	page.dispatchEvent(new Event('console-status'));
	t.mock.timers.tick(300);
	assert.equal(screen.style.display, 'none');
});
