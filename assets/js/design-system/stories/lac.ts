/** What LAC's stories share: icons, the text catalog, both colour modes side by side, "Dnes | nově" and test fixtures. */
import '@fortawesome/fontawesome-free/css/fontawesome.css';
import '@fortawesome/fontawesome-free/css/solid.css';
import { setup } from '@storybook/vue3-vite';
import { createApp, defineComponent, h, onBeforeUnmount, onMounted, ref, type App, type VNodeChild } from 'vue';
import { createCatalog, installCatalog, loadLocale, loadTexts, type Locale } from '../../copy';
import type { TeamDef } from '../ui/gameTypes';

// The application's Vite plugin loads a component's texts with it; the Storybook has no plugin, so the group is loaded here.
await loadTexts(['dialogs', 'drawers', 'game', 'live', 'packs', 'payments', 'setup', 'shell']);
const catalog = createCatalog({ locale: 'cs_CZ' });
setup((app) => installCatalog(app, catalog));

export const stack = (children: VNodeChild[], gap = '1rem') => h('div', { style: { display: 'grid', gap, justifyItems: 'start' } }, children);
export const row = (children: VNodeChild[], gap = '0.75rem') =>
    h('div', { style: { display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap } }, children);
export const caption = (text: string) => h('div', { style: { fontSize: 'var(--step--1)', color: 'var(--text-muted)' } }, text);

/** The content twice: light and dark. */
export function themes(content: (theme: 'light' | 'dark') => VNodeChild, column = '46rem') {
    return h(
        'div',
        { style: { display: 'grid', gridTemplateColumns: `repeat(auto-fit, minmax(min(100%, ${column}), 1fr))`, gap: '1rem' } },
        (['light', 'dark'] as const).map((scheme) =>
            h('section', { 'data-theme': scheme, style: { background: 'var(--surface)', color: 'var(--text)', padding: '1rem', minWidth: 0 } }, [
                content(scheme),
            ]),
        ),
    );
}

export interface Today {
    src: string;
    /** Device scale factor the picture was taken at: it is shown at its size on the page. */
    scale: number;
}

const TodayImage = defineComponent({
    props: { src: { type: String, required: true }, scale: { type: Number, required: true } },
    setup: (props) => () =>
        h('img', {
            src: props.src,
            alt: 'Dnešní vzhled',
            style: { display: 'block' },
            onLoad: (event: Event) => {
                const image = event.target as HTMLImageElement;
                image.width = Math.round(image.naturalWidth / props.scale);
            },
        }),
});

/** "Dnes | nově": today's picture left, the live component right, both at page scale. */
export function compare(title: string, today: Today[], now: () => VNodeChild) {
    const column = (heading: string, content: VNodeChild) =>
        h('div', { style: { display: 'grid', gap: '0.5rem', alignContent: 'start' } }, [caption(heading), content]);
    return h(
        'section',
        { 'data-theme': 'light', style: { display: 'grid', gap: '0.5rem', background: 'var(--surface)', color: 'var(--text)', padding: '1rem' } },
        [
            h('strong', title),
            row(
                [
                    // Without a picture of today's state, the first column shows the new component in today's colours.
                    ...(today.length
                        ? [
                              column(
                                  'Dnes',
                                  stack(
                                      today.map((picture) => h(TodayImage, picture)),
                                      '0.5rem',
                                  ),
                              ),
                              column('Nově', now()),
                          ]
                        : [column('Dnešní barvy', now())]),
                ],
                '2rem',
            ),
        ],
    );
}

/**
 * Shows one sample in another language of the catalog (German is the longest here). It is an app of its own, because the catalog's
 * language is one per app: switching it would translate the whole story.
 */
let samples = 0;
export function inLanguage(locale: Locale, content: () => VNodeChild) {
    return h(
        defineComponent({
            setup() {
                const host = ref<HTMLElement>();
                let app: App | undefined;
                onMounted(async () => {
                    await loadLocale(locale);
                    app = createApp({ render: content });
                    // One prefix per app: two samples of a language on a page must not share their ids.
                    app.config.idPrefix = `${locale}-${++samples}`;
                    installCatalog(app, createCatalog({ locale }));
                    app.mount(host.value as HTMLElement);
                });
                onBeforeUnmount(() => app?.unmount());
                return () => h('div', { ref: host, style: { inlineSize: '100%' } });
            },
        }),
    );
}

/** The default LaserMaxx team colours (App\GameModels\Game\Lasermaxx\Game), with test names. */
export const teams: TeamDef[] = [
    { key: 0, color: '#E00000', textColor: '#fff', defaultName: 'Červený tým' },
    { key: 1, color: '#008500', textColor: '#fff', defaultName: 'Zelený tým' },
    { key: 2, color: '#0000ff', textColor: '#fff', defaultName: 'Modrý tým' },
    { key: 3, color: '#D100C7', textColor: '#fff', defaultName: 'Růžový tým' },
    { key: 4, color: '#E0A800', textColor: '#000', defaultName: 'Žlutý tým' },
    { key: 5, color: '#24AAC2', textColor: '#000', defaultName: 'Tyrkysový tým' },
];

/**
 * The content on a dark page: popovers, menus and dialogs render at the end of the page, outside the dark column of `themes`, so
 * their dark look needs the whole page dark.
 */
export function darkPage(content: () => VNodeChild) {
    return h(
        defineComponent({
            setup() {
                // Before the first render: switched afterwards, inherited colours change one level a frame (the reset's transitions).
                document.documentElement.dataset.theme = 'dark';
                onBeforeUnmount(() => delete document.documentElement.dataset.theme);
                return () => h('div', { style: { background: 'var(--surface)', color: 'var(--text)', padding: '1rem' } }, [content()]);
            },
        }),
    );
}

/** A box as wide as a side panel, for the content of one. */
export const panel = (width: string, content: VNodeChild) =>
    h(
        'div',
        {
            'data-panel': '',
            style: { inlineSize: `min(100%, ${width})`, border: 'thin solid var(--border)', padding: '1rem', boxSizing: 'border-box' },
        },
        [content],
    );

/**
 * Another story in a window of its own size: drawers, dialogs, the tabs and the panel stand at the edges of the window,
 * so a sample of them at a chosen width is a frame with that story in it.
 */
export const storyFrame = (id: string, width: number, height: number, title: string) =>
    h('iframe', {
        src: `iframe.html?id=${encodeURIComponent(id)}&viewMode=story`,
        title,
        'data-story-frame': '',
        style: { inlineSize: `${width}px`, blockSize: `${height}px`, border: 'thin solid var(--border)', background: 'var(--surface)' },
    });
