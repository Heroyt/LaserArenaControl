/**
 * The parts of the new game page nobody needs at once: each a chunk of its own, fetched on its first use or ahead of it
 * with `prefetchParts()` when the page is idle, so that they also open after the server has gone away for a moment.
 * A part whose chunk does not come is reported in `failedPart`; drawn anew, it is fetched again.
 */
import { defineAsyncComponent, shallowRef, type Component } from 'vue';

const parts = {
    groupDetail: () => import('./ui/AppGroupDetail/AppGroupDetail.vue'),
    helpDrawer: () => import('./ui/AppHelpDrawer/AppHelpDrawer.vue'),
    musicModes: () => import('./ui/AppMusicModes/AppMusicModes.vue'),
    tablePlan: () => import('./ui/AppTablePlan/AppTablePlan.vue'),
    userSearch: () => import('./ui/AppUserSearch/AppUserSearch.vue'),
};
export type LazyPart = keyof typeof parts;

/** The last part that could not be loaded when drawn; a new object each time. */
export const failedPart = shallowRef<{ part: LazyPart }>();

const lazy = <T extends Component>(part: LazyPart, loader: () => Promise<{ default: T }>) =>
    defineAsyncComponent({
        loader,
        onError(_error, _retry, fail) {
            failedPart.value = { part };
            fail();
        },
    });

export const AppGroupDetail = lazy('groupDetail', parts.groupDetail);
export const AppHelpDrawer = lazy('helpDrawer', parts.helpDrawer);
export const AppMusicModes = lazy('musicModes', parts.musicModes);
export const AppTablePlan = lazy('tablePlan', parts.tablePlan);
export const AppUserSearch = lazy('userSearch', parts.userSearch);

/** Fetches every part; one that cannot be fetched now is fetched on its first use. */
export const prefetchParts = () => Promise.allSettled(Object.values(parts).map((load) => load()));
