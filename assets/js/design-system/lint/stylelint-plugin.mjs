import { basename } from 'node:path';

import selectorParser from 'postcss-selector-parser';
import stylelint from 'stylelint';

const {
    createPlugin,
    utils: { report, ruleMessages, validateOptions },
} = stylelint;

export const ruleName = 'design-system/component-scope';

const messages = ruleMessages(ruleName, {
    unscoped: (selector, root) =>
        `Expected "${selector}" to contain .${root} (or one of its __parts): a component's CSS is scoped by its class name, not by the compiler.`,
    global: (selector) => `Expected no :global() in "${selector}": the selectors of a component's CSS are rooted at its class.`,
    keyframes: (name, root) =>
        `Expected the keyframes "${name}" to start with "${root}": the names of a component's animations are prefixed with its class name.`,
});

// The at-rules whose content is not a selector of the component.
const NOT_SELECTORS = /^(?:-\w+-)?(?:keyframes|font-face|property)$/i;

/** `AppTextField` -> `app-text-field`; null for a file name that is not a component's (`tokens`, `layout`). */
function rootClassOf(file) {
    const name = basename(file).replace(/\.css$/, '');
    return /^[A-Z][A-Za-z0-9]*$/.test(name) ? name.replace(/([a-z0-9])([A-Z])/g, '$1-$2').toLowerCase() : null;
}

/** A class of the compound itself (not inside `:not()`, `:is()` or `:global()`) that is the root or one of its BEM parts or modifiers. */
function hasRoot(selector, root) {
    const own = new RegExp(`^${root}(?:__[\\w-]+|--[\\w-]+)?$`);
    return selector.nodes.some((node) => node.type === 'class' && own.test(node.value));
}

/** The CSS file of a component, `<Name>.css` next to the component: every selector of it starts from the component's class `.app-<kebab-name>`. */
const rule = (primary) => (root, result) => {
    if (!validateOptions(result, ruleName, { actual: primary })) return;
    const file = root.source?.input.file;
    const rootClass = file ? rootClassOf(file) : null;
    if (!rootClass) return;

    root.walkAtRules(/^(?:-\w+-)?keyframes$/i, (atRule) => {
        if (!atRule.params.startsWith(rootClass)) {
            report({ result, ruleName, node: atRule, message: messages.keyframes(atRule.params, rootClass), word: atRule.params });
        }
    });

    root.walkRules((node) => {
        // A nested rule is relative to the rule that holds it, which is checked itself.
        for (let parent = node.parent; parent; parent = parent.parent) {
            if (parent.type === 'rule') return;
            if (parent.type === 'atrule' && NOT_SELECTORS.test(parent.name)) return;
        }
        let parsed;
        try {
            parsed = selectorParser().astSync(node.selector);
        } catch {
            return;
        }
        for (const selector of parsed.nodes) {
            const text = selector.toString().trim();
            let global = false;
            selector.walkPseudos((pseudo) => {
                global ||= pseudo.value === ':global';
            });
            if (global) report({ result, ruleName, node, message: messages.global(text), word: text });
            else if (!hasRoot(selector, rootClass)) report({ result, ruleName, node, message: messages.unscoped(text, rootClass), word: text });
        }
    });
};

rule.ruleName = ruleName;
rule.messages = messages;

export default createPlugin(ruleName, rule);
