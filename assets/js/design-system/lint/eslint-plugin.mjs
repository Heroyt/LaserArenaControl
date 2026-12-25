// The design system's ESLint rules, as a local plugin (rule prefix `design-system/`). They are distinct from core rules on purpose: a project's own
// `no-restricted-imports` block for the same files would replace a preset's, and these cannot be replaced that way.

// Packages the components are built on. Only the design system (its folder) imports them; a page asks for a component instead.
const ENGINE_PACKAGES = /^(reka-ui|@floating-ui\/|@oddbird\/popover-polyfill|invokers-polyfill)/;

// The folders of the design system and the files of each that a page may import: the entry point and, where it has one, the polyfill loader and the
// Vue island entry, and the lint modules the configs of the project import. Anything deeper is a component's own file.
const ENTRY_POINTS = [
    { folder: /(?:^|\/)design-system(?:\/(.*))?$/, allowed: ['index', 'polyfills', /^lint\//], name: 'design-system' },
    { folder: /(?:^|\/)components\/ui(?:\/(.*))?$/, allowed: ['index', 'vue', 'polyfills', /^lint\//], name: 'components/ui' },
];

/** @param {string} source */
function engineMessage(source) {
    return ENGINE_PACKAGES.test(source)
        ? `"${source}" is the engine of the design system. Import the component from the design system's entry point, or build an own component inside the design-system folder.`
        : null;
}

/**
 * @param {(string | RegExp)[]} allowed
 * @param {string} path
 */
const isAllowed = (allowed, path) => allowed.some((entry) => (typeof entry === 'string' ? entry === path : entry.test(path)));

/** @param {string} source */
function deepImportMessage(source) {
    for (const { folder, allowed, name } of ENTRY_POINTS) {
        const inside = source.replace(/\.(?:ts|js|mjs)$/, '').match(folder)?.[1];
        if (inside !== undefined && inside !== '' && !isAllowed(allowed, inside)) {
            return `"${source}" is a file inside ${name}. Import from the design system's entry point (${name}) instead.`;
        }
    }
    return null;
}

/**
 * A rule that checks the source of every import, re-export and dynamic import.
 * @param {string} description
 * @param {(source: string) => string | null} message
 * @returns {import('eslint').Rule.RuleModule}
 */
const importRule = (description, message) => ({
    meta: { type: 'problem', schema: [], docs: { description } },
    create(context) {
        /** @param {import('estree').Node & { source?: import('estree').Node | null }} node */
        const check = (node) => {
            const source = node.source;
            if (!source || source.type !== 'Literal' || typeof source.value !== 'string') return;
            const text = message(source.value);
            if (text) context.report({ node: source, message: text });
        };
        return {
            ImportDeclaration: check,
            ExportNamedDeclaration: check,
            ExportAllDeclaration: check,
            ImportExpression: check,
        };
    },
});

const noEngineImports = importRule(
    'The engine of the components (reka-ui, floating-ui, the polyfill packages) is imported inside the design-system folder only.',
    engineMessage,
);

const noDeepImports = importRule(
    "Outside the design-system folder, only the design system's entry point is imported, not the files of a component.",
    deepImportMessage,
);

/**
 * Whether the text of a static `style` attribute declares custom properties only (`--marquee-duration: 225s`). An empty text, a real property and a
 * declaration that cannot be read (a `;` inside a value) are not.
 * @param {string} text
 */
const declaresCustomPropertiesOnly = (text) => {
    const declarations = text
        .split(';')
        .map((declaration) => declaration.trim())
        .filter(Boolean);
    return declarations.length > 0 && declarations.every((declaration) => /^--[\w-]+\s*:/.test(declaration));
};

/**
 * Whether a template literal declares custom properties only: its static parts name every declaration (`--a: ${x}; --b: 1`), and an expression
 * stands in a value, never in a name or across a `;`. The static parts are read as one text where each expression is a placeholder without `;` or `:`.
 * @param {any} literal
 */
const templateDeclaresCustomPropertiesOnly = (literal) => {
    const text = literal.quasis.map((/** @type {any} */ quasi) => quasi.value.cooked ?? '').join('\u0000');
    const declarations = text
        .split(';')
        .map((declaration) => declaration.trim())
        .filter(Boolean);
    // The name is static and before the first colon; an expression (the placeholder) belongs to the value only.
    return declarations.length > 0 && declarations.every((declaration) => /^--[\w-]+\s*:/.test(declaration));
};

/**
 * Whether the value of an Astro `style` attribute declares custom properties only: a string, a template literal, or an object whose keys are all `'--name'` strings.
 * @param {any} value the JSX attribute value
 */
const jsxDeclaresCustomPropertiesOnly = (value) => {
    if (value?.type === 'Literal' && typeof value.value === 'string') return declaresCustomPropertiesOnly(value.value);
    const object = value?.type === 'JSXExpressionContainer' ? value.expression : null;
    if (object?.type === 'TemplateLiteral') return templateDeclaresCustomPropertiesOnly(object);
    return (
        object?.type === 'ObjectExpression' &&
        object.properties.length > 0 &&
        object.properties.every(
            (/** @type {any} */ property) =>
                property.type === 'Property' &&
                !property.computed &&
                property.key.type === 'Literal' &&
                typeof property.key.value === 'string' &&
                property.key.value.startsWith('--'),
        )
    );
};

/**
 * Static or bound `style` attribute on any element of a Vue template, or any `style` attribute in Astro markup.
 * With `allowCustomProperties` (the design-system folder) a static attribute that sets custom properties only is allowed: the per-instance value of a component.
 */
/** @type {import('eslint').Rule.RuleModule} */
const noInlineStyle = {
    meta: {
        type: 'problem',
        schema: [{ type: 'object', properties: { allowCustomProperties: { type: 'boolean' } }, additionalProperties: false }],
        docs: {
            description: 'No `style` attribute: arrangement is a layout class, appearance is a token.',
        },
    },
    create(context) {
        const allowCustomProperties = context.options[0]?.allowCustomProperties === true;
        const message = allowCustomProperties
            ? 'An inline style may set custom properties only (style="--name: value"). Use a layout class, a utility, a component variant, or an own component for anything else.'
            : 'An inline style is not allowed. Use a layout class, a utility, a component variant, or an own component.';
        const services = context.sourceCode.parserServices;
        if (services?.defineTemplateBodyVisitor) {
            return services.defineTemplateBodyVisitor({
                'VAttribute[directive=false][key.name="style"]': (node) => {
                    if (allowCustomProperties && node.value && declaresCustomPropertiesOnly(node.value.value)) return;
                    context.report({ node, message });
                },
            });
        }
        return {
            'JSXAttribute[name.name="style"]': (node) => {
                if (allowCustomProperties && jsxDeclaresCustomPropertiesOnly(node.value)) return;
                context.report({ node, message });
            },
        };
    },
};

/** A bound `:style` in a Vue template. */
/** @type {import('eslint').Rule.RuleModule} */
const noStyleBinding = {
    meta: { type: 'problem', schema: [], docs: { description: 'No `:style` binding outside the design system.' } },
    create(context) {
        const services = context.sourceCode.parserServices;
        if (!services?.defineTemplateBodyVisitor) return {};
        return services.defineTemplateBodyVisitor({
            'VAttribute[directive=true][key.name.name="bind"][key.argument.name="style"]': (node) =>
                context.report({
                    node,
                    message: 'A :style binding is not allowed outside the design system. Use a variant or a token.',
                }),
        });
    },
};

/**
 * A `<style>` block of a Vue single-file component, or a `<style>` element of an Astro component. Outside the design system it is reported as a
 * warning: a rule of its own in a page is a sign that it belongs in a component, a layout primitive or a utility. Inside it (`{ inside: true }`, an
 * error) a component's CSS is `<Name>.css` next to it, imported by the component.
 */
/** @type {import('eslint').Rule.RuleModule} */
const noStyleBlock = {
    meta: {
        type: 'problem',
        schema: [{ type: 'object', properties: { inside: { type: 'boolean' } }, additionalProperties: false }],
        docs: { description: 'A `<style>` block is discouraged outside the design system and not allowed inside it.' },
    },
    create(context) {
        const message = context.options[0]?.inside
            ? 'A <style> block is not allowed in a design-system component: write its CSS in <Name>.css next to it, rooted at its class, and import it.'
            : 'A <style> block outside the design system is discouraged: a rule of its own belongs in a component, a layout primitive or a utility.';
        const services = context.sourceCode.parserServices;
        if (services?.getDocumentFragment) {
            return {
                Program() {
                    const fragment = services.getDocumentFragment();
                    for (const child of fragment?.children ?? []) {
                        if (child.type === 'VElement' && child.name === 'style') context.report({ loc: child.loc, message });
                    }
                },
            };
        }
        return {
            'JSXElement[openingElement.name.name="style"]': (node) => context.report({ node, message }),
        };
    },
};

export default {
    meta: { name: 'design-system', namespace: 'design-system' },
    rules: {
        'no-engine-imports': noEngineImports,
        'no-deep-imports': noDeepImports,
        'no-inline-style': noInlineStyle,
        'no-style-binding': noStyleBinding,
        'no-style-block': noStyleBlock,
    },
};
