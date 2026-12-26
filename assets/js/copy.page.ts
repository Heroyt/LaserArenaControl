/**
 * lsr-text-catalog takes the language from Vue's injection context and answers with the Czech source outside of one: after a
 * click, in a watcher, a computed or a promise. A page of LAC is one app in the browser (no server rendering), so such calls
 * run in that app's context. Both facades (`copy.ts`, and `copy.compiled.ts` in a build) wrap their functions with this.
 */
import { hasInjectionContext, type App } from 'vue';

let page: App | undefined;

/** The first app that gets a catalog is the page's (Storybook installs further ones for single samples). */
export const rememberPage = (app: App): void => void (page ??= app);

export const inPage = <F extends (...args: never[]) => unknown>(translate: F): F =>
    ((...args: Parameters<F>) =>
        hasInjectionContext() || !page ? translate(...args) : page.runWithContext(() => translate(...args))) as F;

/** The template globals the catalog installs, wrapped the same way: a template's handler calls them outside of a render. */
export function inPageGlobals(app: App): void {
    const globals = app.config.globalProperties as unknown as Record<string, unknown>;
    for (const name of ['$langText', '$langTextPlural', '$langHtmlText', '$pgettext', '$npgettext', '$htmlPgettext']) {
        const translate = globals[name];
        if (typeof translate === 'function') globals[name] = inPage(translate as (...args: never[]) => unknown);
    }
}

