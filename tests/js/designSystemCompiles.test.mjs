import assert from 'node:assert/strict';
import { test } from 'node:test';
import { build } from 'vite';

// The production build compiles the texts (literal keys only) and reaches a component only once a page imports it:
// this builds every component of the entry point as a page using all of them would.
test('the production build compiles every component of the design system', { timeout: 120_000 }, async () => {
    const entry = 'virtual:every-component';
    const { output } = await build({
        logLevel: 'silent',
        build: { write: false, rolldownOptions: { input: [entry] } },
        plugins: [
            {
                name: 'test:every-component',
                resolveId: (id) => (id === entry ? `\0${entry}` : null),
                load: (id) =>
                    id === `\0${entry}` ? "import * as all from '/assets/js/design-system/index.ts';\nconsole.log(all);" : null,
                // The application's own entries are not this test's subject.
                options: (options) => ({ ...options, input: [entry] }),
            },
        ],
    }).then((result) => (Array.isArray(result) ? result[0] : result));
    assert.ok(output.length > 0);
});
