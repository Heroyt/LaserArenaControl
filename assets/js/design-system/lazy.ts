/**
 * The parts of the new game page nobody needs at once: each a chunk of its own, fetched on its first use or ahead of it
 * with `prefetchParts()` when the page is idle, so that they also open after the server has gone away for a moment.
 */
import { defineAsyncComponent } from 'vue';

const parts = {
    groupDetail: () => import('./ui/AppGroupDetail/AppGroupDetail.vue'),
    helpDrawer: () => import('./ui/AppHelpDrawer/AppHelpDrawer.vue'),
    musicModes: () => import('./ui/AppMusicModes/AppMusicModes.vue'),
    tablePlan: () => import('./ui/AppTablePlan/AppTablePlan.vue'),
    userSearch: () => import('./ui/AppUserSearch/AppUserSearch.vue'),
};

export const AppGroupDetail = defineAsyncComponent(parts.groupDetail);
export const AppHelpDrawer = defineAsyncComponent(parts.helpDrawer);
export const AppMusicModes = defineAsyncComponent(parts.musicModes);
export const AppTablePlan = defineAsyncComponent(parts.tablePlan);
export const AppUserSearch = defineAsyncComponent(parts.userSearch);

/** Fetches every part; one that cannot be fetched now is fetched on its first use. */
export const prefetchParts = () => Promise.allSettled(Object.values(parts).map((load) => load()));
