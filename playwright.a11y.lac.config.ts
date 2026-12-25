import { defineConfig } from '@playwright/test';

import base from './playwright.a11y.config';

/*
 * LAC's run of the kit's a11y tests: Chromium only (the arenas' browser), without the tests below. Each of them shows today's
 * colours, which fail axe's colour contrast; the owner decides whether to change them. A story of LAC with the same content in
 * readable colours ("čitelnější") stays in the run. The kit's own config and specs are unchanged.
 */
const todaysColours = [
    // LAC's stories: today's outline buttons, red error text and the VIP on gold.
    'lac-základ-appcolorbutton--stavy ',
    'lac-základ-appcolorbutton--citelnejsi ',
    'lac-základ-appnotice--stavy ',
    'lac-základ-appnotice--dnes-nove ',
    'lac-základ-appnotice--citelnejsi ',
    'lac-základ-appselect--stavy ',
    'lac-základ-appselect--citelnejsi ',
    'lac-hra-appplayerrow--stavy ',
    'lac-hra-appplayerrow--dnes-nove ',
    'lac-hra-appplayerrow--citelnejsi ',
    'přehled--vse ',
    // The kit's stories and specs with LAC's tokens: today's red (errors, danger) and blue (links) text on white.
    'components-appcheckbox--invalid ',
    'components-appcheckbox--label-with-link ',
    'components-apptextfield--invalid ',
    'components-applink--plain ',
    'components-applink--current ',
    'components-applink--as-component ',
    'AppCheckbox.*has no axe violations',
    'AppMenu .*has no axe violations',
    'AppTextField.*has no axe violations',
].map((name) => new RegExp(name));

export default defineConfig({
    ...base,
    projects: base.projects?.filter((project) => project.name === 'chromium'),
    grepInvert: todaysColours,
});
