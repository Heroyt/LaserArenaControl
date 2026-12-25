import strictValue from 'stylelint-declaration-strict-value';

import componentScope from './stylelint-plugin.mjs';

// Colour properties take a token or a keyword that carries no colour of its own.
const COLOUR_PROPERTIES = ['/color$/', 'fill', 'stroke'];
// A colour function with no token in its own arguments (one level of nested parentheses, such as calc(), included), in any property (a shorthand such as `border` included), also next to a token elsewhere in the value.
const COLOUR_LITERAL = '/\\b(rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\\((?!(?:[^()]|\\([^()]*\\))*var\\(\\s*--)(?:[^()]|\\([^()]*\\))*\\)/i';

// A compound selector of html, body or :root (alone, in :is()/:where()/:global()) that carries a :has().
const ROOT_HAS = '/(^|[\\s>+~(,])(html|body|:root)(?![\\w-])[^\\s>+~,]*:has\\(/';

/**
 * The stylelint preset of the design system: strict values, no hex, no `!important`, no ids, no unknown custom properties, described disables, and the
 * scope of a component's CSS file (`design-system/component-scope`).
 * The project's config names the files that declare custom properties in `referenceFiles` (the project's tokens.css).
 * @type {import('stylelint').Config}
 */
export default {
    plugins: [strictValue, componentScope],
    reportDescriptionlessDisables: true,
    reportInvalidScopeDisables: true,
    reportNeedlessDisables: true,
    rules: {
        // A colour is a token. Literals live in tokens.css, below.
        'color-no-hex': true,
        'scale-unlimited/declaration-strict-value': [
            COLOUR_PROPERTIES,
            {
                // A colour function is a literal; var() is a token, and a colour computed from tokens is fine.
                ignoreFunctions: false,
                ignoreValues: ['/^(currentcolor|transparent|inherit|initial|unset|none)$/i', '/^(color-mix|light-dark)\\(.*var\\(--/'],
                message: 'Expected a design token (var(--...)) for "${property}", got "${value}".',
            },
        ],
        'color-named': 'never',
        'declaration-property-value-disallowed-list': [{ '/.*/': [COLOUR_LITERAL] }, { message: 'A colour is a token: var(--...).' }],
        // Sizes are rem, never px.
        'declaration-property-unit-disallowed-list': [{ '/.*/': ['px'] }, { message: 'Sizes are in rem, not px.' }],
        'declaration-no-important': true,
        'selector-max-id': 0,
        // State of the root is an attribute that script sets: the browser re-evaluates a `:has()` anchored at html, body or :root after every change of the DOM.
        'selector-disallowed-list': [
            [ROOT_HAS],
            {
                message:
                    'A :has() anchored at html, body or :root is re-evaluated after every DOM change: set an attribute on the root by script and select on it.',
            },
        ],
        // Which custom properties exist comes from the project's `referenceFiles`.
        'no-unknown-custom-properties': true,
    },
    overrides: [
        {
            // The CSS of a component is `<Name>.css` in the component's folder, in `@layer components`, every selector rooted at its class `.app-<kebab-name>`.
            files: ['**/ui/*/*.css'],
            rules: { 'design-system/component-scope': true },
        },
        {
            // Primitives and values are written here, so literals are allowed.
            files: ['**/tokens.css'],
            rules: {
                'color-no-hex': null,
                'color-named': null,
                'declaration-property-value-disallowed-list': null,
                'scale-unlimited/declaration-strict-value': null,
                'declaration-property-unit-disallowed-list': null,
            },
        },
    ],
};
