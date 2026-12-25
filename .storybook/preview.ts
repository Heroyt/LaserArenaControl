import type { Preview } from '@storybook/vue3-vite';

// The CSS entry of the application: the layers, then tokens.css (docs/design-system/README.md).
import '../assets/css/app.css';
import { loadPolyfills } from '../assets/js/design-system/polyfills';

// What the application's entry does: the polyfills first, so a browser without a feature behaves as one with it.
// The attribute tells the keyboard and axe tests (pnpm run test:a11y) that the loader has finished.
void loadPolyfills().then(() => document.documentElement.setAttribute('data-polyfills', 'ready'));

const preview: Preview = {
    parameters: {
        controls: { matchers: { color: /(background|color)$/i, date: /Date$/i } },
    },
};

export default preview;
