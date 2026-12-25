/** What LAC's stories share: icons, the text catalog, both colour modes side by side, "Dnes | nově" and test fixtures. */
import '@fortawesome/fontawesome-free/css/fontawesome.css';
import '@fortawesome/fontawesome-free/css/solid.css';
import { setup } from '@storybook/vue3-vite';
import { defineComponent, h, onBeforeUnmount, ref, type VNodeChild } from 'vue';
import { createCatalog, installCatalog, loadLocale, loadTexts, type Locale } from '../../copy';
import type { TeamDef } from '../ui/gameTypes';

// The application's Vite plugin loads a component's texts with it; the Storybook has no plugin, so the group is loaded here.
await loadTexts(['game']);
const catalog = createCatalog({ locale: 'cs_CZ' });
setup((app) => installCatalog(app, catalog));

export const stack = (children: VNodeChild[], gap = '1rem') => h('div', { style: { display: 'grid', gap, justifyItems: 'start' } }, children);
export const row = (children: VNodeChild[], gap = '0.75rem') =>
    h('div', { style: { display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap } }, children);
export const caption = (text: string) => h('div', { style: { fontSize: 'var(--step--1)', color: 'var(--text-muted)' } }, text);

/** The content twice: light and dark. */
export function themes(content: () => VNodeChild) {
    return h(
        'div',
        { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 46rem), 1fr))', gap: '1rem' } },
        (['light', 'dark'] as const).map((scheme) =>
            h('section', { 'data-theme': scheme, style: { background: 'var(--surface)', color: 'var(--text)', padding: '1rem', minWidth: 0 } }, [
                content(),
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

/**
 * The smallest darkening (light mode) or lightening (dark mode) of today's colours at which every text passes the contrast check
 * (4.5 : 1, also on the notices' tints). Filled buttons keep their colours. The owner decides whether tokens.css takes them.
 */
const readableColors = {
    '--accent-text': 'light-dark(#2570af, #399df0)',
    '--danger-text': 'light-dark(#c03f3f, #fb6868)',
    '--success-text': 'light-dark(#177c4d, #57a782)',
    '--lac-warning-text': 'light-dark(#876604, #ffc107)',
    '--lac-info-text': 'light-dark(#08778e, #0dcaf0)',
    '--lac-secondary-text': 'light-dark(#666e76, #92999f)',
    '--lac-purple-text': 'light-dark(#8832f0, #b47ef6)',
    '--lac-gold-contrast': '#000',
};
export const readable = (content: VNodeChild) => h('div', { style: { ...readableColors, display: 'contents' } }, [content]);
/** Both colour modes in the readable colours. They are set inside the themed sections, which declare the tokens anew. */
export const readableThemes = (content: () => VNodeChild) => themes(() => readable(content()));

/** "Dnes | nově": today's picture left, the live component right, both at page scale; `readable` adds a third column. */
export function compare(title: string, today: Today[], now: () => VNodeChild, readable?: () => VNodeChild) {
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
                    ...(readable ? [column('Čitelnější', readable())] : []),
                ],
                '2rem',
            ),
        ],
    );
}

/** Shows the story in another language of the catalog (German is the longest here), and returns to Czech on leaving. */
export function inLanguage(locale: Locale, content: () => VNodeChild) {
    return h(
        defineComponent({
            setup() {
                const ready = ref(false);
                void loadLocale(locale).then(() => {
                    catalog.gettext.current = locale;
                    ready.value = true;
                });
                onBeforeUnmount(() => (catalog.gettext.current = 'cs_CZ'));
                return () => (ready.value ? content() : null);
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
