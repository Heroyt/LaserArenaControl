import nette from '@nette/vite-plugin';
import vue from '@vitejs/plugin-vue';
import { textCatalog } from 'lsr-text-catalog/vite';
import { execFileSync } from 'node:child_process';
import { readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { defineConfig, type Plugin } from 'vite';

// The Vue pages; the Latte pages' assets are built by esbuild.mjs. Chrome and iPad (docs/adr/0009).

/** nginx serves /dist with `gzip_static`: the compressed files lie beside the originals, as esbuild leaves them. */
const precompress = (): Plugin => ({
    name: 'lac:precompress',
    apply: 'build',
    async writeBundle(options, bundle) {
        await Promise.all(
            Object.keys(bundle)
                .filter((file) => /\.(js|css)$/.test(file))
                .map(async (file) => {
                    const source = path.join(options.dir ?? 'dist/vite', file);
                    await writeFile(`${source}.gz`, gzipSync(await readFile(source), { level: 9 }));
                }),
        );
    },
});

export default defineConfig(({ command }) => ({
    root: './',
    base: '/dist/vite/',
    publicDir: false,
    // postcss.config.cjs belongs to esbuild.mjs; the Vue CSS needs no transforms for Chrome.
    css: { postcss: {} },
    server: {
        strictPort: true,
        fs: {
            deny: ['.env', '.env.*', '*.{crt,pem}', '**/.git/**', `${import.meta.dirname}/{private,config,temp/di,temp/latte,logs,vendor,docker}/**`],
        },
    },
    build: {
        outDir: 'dist/vite',
        assetsDir: 'assets',
        target: 'baseline-widely-available',
    },
    plugins: [
        textCatalog({
            mode: command === 'build' ? 'compiled' : 'runtime',
            sourceDirectory: 'texts/catalog',
            languageDirectory: 'texts/languages',
            frontendDirectory: 'temp/texts',
            facade: 'assets/js/copy.ts',
            compiledFacade: 'assets/js/copy.compiled.ts',
            domain: 'vue',
            sourceLocale: 'cs_CZ',
            locales: ['cs_CZ', 'sk_SK', 'en_US', 'de_DE', 'fr_FR', 'es_ES', 'uk_UA'],
            compile(root) {
                execFileSync('php', ['bin/texts.php', 'compile'], { cwd: root, stdio: 'inherit' });
            },
        }),
        nette({
            entry: ['assets/js/app.ts', 'assets/css/app.css'],
        }),
        // A component of the design system has no effect of its own beyond its CSS import: marked side-effect free, the build drops the ones a page does not use
        // when it imports from the entry point (`@/design-system`), together with the engine (reka-ui) and the CSS that only they bring.
        {
            name: 'design-system:side-effects',
            config: () => ({
                build: {
                    rolldownOptions: {
                        treeshake: {
                            moduleSideEffects: (id: string) => !id.includes('/design-system/ui/') || /\.css(\?|$)/.test(id),
                        },
                    },
                },
            }),
        },
        // The CSS of the components is split by what pages use, in larger modules instead of one small file per component: the bundler puts every component a page uses into `design-system`
        // (one JS and one CSS file, loaded after the global entry's CSS) and the components that need the menu engine (reka-ui and the libraries it brings) into `design-system-engine`,
        // so a page that does not render the menu never loads the engine. A page that uses only a few components still loads the whole group: tune the groups as the pages grow
        // (docs/design-system/README.md, "CSS"): an own widget built on reka-ui joins the engine group in its `test`, a heavy widget that only some pages use gets a group of its own.
        {
            name: 'design-system:chunks',
            config: () => ({
                build: {
                    rolldownOptions: {
                        output: {
                            codeSplitting: {
                                groups: [
                                    {
                                        name: 'design-system-engine',
                                        test: /\/design-system\/ui\/(AppActionMenu|AppMenu|AppPopover|AppTooltip)\/|\/node_modules\/(reka-ui|@floating-ui|@internationalized|@tanstack\/vue-virtual|@vueuse|aria-hidden|defu|ohash)\//,
                                        priority: 2,
                                        includeDependenciesRecursively: false,
                                    },
                                    {
                                        name: 'design-system',
                                        // The new game's parts loaded on first use (design-system/lazy.ts) keep chunks of their own, their CSS
                                        // stays here: Vite does not ask again for a stylesheet that once did not come.
                                        test: (id: string) =>
                                            id.includes('/design-system/ui/') &&
                                            (/\.css(\?|$)/.test(id) ||
                                                !/\/(AppGroupDetail|AppHelpDrawer|AppMusicModes|AppTablePlan|AppUserSearch)\/App/.test(id)),
                                        priority: 1,
                                        includeDependenciesRecursively: false,
                                    },
                                ],
                            },
                        },
                    },
                },
            }),
        },
        precompress(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    resolve: {
        alias: {
            '@': path.resolve(import.meta.dirname, './assets/js'),
            '@text-catalog': path.resolve(import.meta.dirname, './temp/texts'),
        },
    },
}));
