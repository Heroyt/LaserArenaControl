import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdirSync, mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join, resolve} from 'node:path';
import {test} from 'node:test';

// Run with `pnpm run test:js`.
test('an icon that Font Awesome does not know ends the build with an error', t => {
	// The build reads the list of icons from the folder it runs in; this one holds nothing else.
	const dir = mkdtempSync(join(tmpdir(), 'lac-icons-'));
	t.after(() => rmSync(dir, {recursive: true, force: true}));
	mkdirSync(join(dir, 'assets/icons'), {recursive: true});
	writeFileSync(join(dir, 'assets/icons/fontawesome.json'), JSON.stringify({solid: ['star', 'no-such-icon']}));

	const build = spawnSync(process.execPath, [resolve('esbuild.mjs')], {cwd: dir, encoding: 'utf8', timeout: 60_000});

	assert.equal(build.status, 1);
	assert.match(build.stdout + build.stderr, /no-such-icon/);
	// It stops at the icons: nothing else of the build runs.
	assert.doesNotMatch(build.stdout, /Fontawesome:/);
});
