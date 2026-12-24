import assert from 'node:assert/strict';
import {test} from 'node:test';
import {build} from 'esbuild';
import {restoreForm} from '../../assets/js/pages/newGame/savedForm.ts';

// Run with `pnpm run test:js`.
const storage = saved => {
	const items = new Map(saved === null ? [] : [['form', saved]]);
	return {getItem: key => items.get(key) ?? null, removeItem: key => items.delete(key)};
};

test('a saved game that cannot be restored is forgotten and does not stop the page', t => {
	t.mock.method(console, 'error', () => {});
	for (const [saved, restore] of [['{damaged', () => {}], ['{}', data => data.mode.id]]) {
		const store = storage(saved);
		assert.doesNotThrow(() => restoreForm(undefined, store, 'form', restore));
		assert.equal(store.getItem('form'), null);
	}
});

test('the game of the server wins over the saved one, which stays', t => {
	t.mock.method(console, 'error', () => {});
	const store = storage('{"from":"browser"}');
	const restored = [];
	restoreForm({from: 'server'}, store, 'form', data => restored.push(data.from));
	restoreForm({from: 'server'}, store, 'form', () => {
		throw new Error('no such vest');
	});
	restoreForm(undefined, store, 'form', data => restored.push(data.from));
	assert.deepEqual(restored, ['server', 'browser']);
});

// Bootstrap needs a real DOM as soon as it loads; the form's import does not use it.
const withoutBootstrap = {
	name: 'without-bootstrap',
	setup(api) {
		api.onResolve({filter: /^bootstrap$/}, () => ({path: 'bootstrap', namespace: 'stub'}));
		api.onLoad({filter: /.*/, namespace: 'stub'}, () => ({
			contents: ['Collapse', 'Dropdown', 'Modal', 'Offcanvas', 'Popover', 'Tab', 'Toast', 'Tooltip']
				.map(name => `export class ${name} {}`).join(';'),
		}));
	},
};

test('a game saved without a music mode is restored', async () => {
	const bundle = await build({
		entryPoints: ['assets/js/game/game.ts'], bundle: true, write: false, format: 'esm', platform: 'node',
		logLevel: 'silent', plugins: [withoutBootstrap],
	});
	// Modules of the form look the page up when they load.
	globalThis.window = globalThis;
	globalThis.addEventListener = () => {};
	globalThis.document = {
		addEventListener() {}, getElementById: () => null, querySelector: () => null, querySelectorAll: () => [],
		documentElement: {lang: 'en'}, dispatchEvent: () => true, createElement: () => ({style: {}, content: {}, classList: {add() {}}}),
	};
	const {default: Game} = await import('data:text/javascript,' + encodeURIComponent(bundle.outputFiles[0].text));
	const select = () => ({value: '', querySelector: () => null, dispatchEvent: () => true});
	const form = {
		clearAll() {}, checkPlayerLinks() {}, players: new Map(), teams: new Map(), variationMemory: {},
		$gameMode: select(), $musicMode: select(), $group: null, $table: null, $playlist: null,
		$hideResults: {checked: false},
	};
	// What the form saves while there is no music mode to choose: parseInt('') is stored as null.
	Game.prototype.import.call(form, {playerCount: 0, mode: {id: 1, variations: {}}, music: {id: null}, hideResults: true});
	assert.equal(form.$hideResults.checked, true);
});
