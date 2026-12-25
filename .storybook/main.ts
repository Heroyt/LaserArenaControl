import type { StorybookConfig } from '@storybook/vue3-vite';

// The Storybook of the design system: the stories of the components (the template's and the project's own), rendered with the project's tokens.
const config: StorybookConfig = {
    stories: ['../assets/js/**/*.stories.ts'],
    framework: {
        name: '@storybook/vue3-vite',
        // Its own Vite config: the application's one starts the Nette plugin, which Storybook neither needs nor can run.
        options: { builder: { viteConfigPath: '.storybook/vite.config.ts' } },
    },
    core: { disableTelemetry: true },
};

export default config;
