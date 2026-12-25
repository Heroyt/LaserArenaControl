import { defineConfig, devices } from '@playwright/test';

// The keyboard and axe tests of the components (`*.a11y.spec.ts`) run against the built Storybook: `pnpm run storybook:build`, then `pnpm run test:a11y`.
// They are local checks, not a CI stage. Browsers: `pnpm exec playwright install chromium firefox webkit` once.
export default defineConfig({
    testDir: 'assets/js',
    testMatch: '**/*.a11y.spec.ts',
    outputDir: 'tmp/a11y-results',
    fullyParallel: true,
    // The scan of a component with many states (AppCheckbox) takes 20 to 35 s in Firefox while nine workers share the machine: the default 30 s is too tight.
    timeout: 90_000,
    reporter: 'list',
    use: { baseURL: 'http://localhost:6007', trace: 'retain-on-failure', reducedMotion: 'reduce' },
    webServer: {
        // The Storybook's own Vite config: the application's one starts the framework's plugins, which a static preview neither needs nor can run.
        command: 'vite preview --config .storybook/vite.config.ts --outDir storybook-static --port 6007 --strictPort',
        url: 'http://localhost:6007/iframe.html',
        reuseExistingServer: true,
    },
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
        { name: 'webkit', use: { ...devices['Desktop Safari'] } },
    ],
});
