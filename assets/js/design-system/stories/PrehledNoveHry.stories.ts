import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';

/** What the new game page is made of, with a link to each component's states and its comparison with today's page. */
const link = (id: string, text: string) => h('a', { href: `./?path=/story/${id}`, target: '_top' }, text);
type Row = [name: string, what: string, id: string, today?: boolean];
const parts: [string, Row[]][] = [
    [
        'Celá stránka',
        [
            ['Rozvržení 834 px', 'iPad na výšku: během hry a s otevřenými skupinami', 'lac-nová-hra-rozvržení--vyska-834'],
            ['Rozvržení 1180 px', 'iPad na šířku, se stoly', 'lac-nová-hra-rozvržení--sirka-1180'],
            ['Rozvržení 1366 px', 's připravenými hrami', 'lac-nová-hra-rozvržení--sirka-1366'],
            ['Rozvržení 1600 px', 'se skupinami', 'lac-nová-hra-rozvržení--sirka-1600'],
            ['Tmavě, německy, 320 px', '', 'lac-nová-hra-rozvržení--sirka-1600-tmave'],
            ['Stránka přes celé okno', 'během hry, záložky fungují', 'lac-nová-hra-rozvržení--stranka'],
            ['Před hrou', 's upozorněním na sady', 'lac-nová-hra-rozvržení--stranka-pred-hrou'],
        ],
    ],
    [
        'Zásuvky na pravém a levém okraji',
        [
            ['AppGameDrawers', 'barevné záložky, jedna zásuvka otevřená', 'lac-nová-hra-appgamedrawers--zalozky', true],
            ['AppPreparedGames', 'připravené hry, smazat vše se ptá', 'lac-nová-hra-apppreparedgames--stavy', true],
            ['AppGroups', 'skupiny: hráči, týmy, nahrání na vesty', 'lac-nová-hra-appgroups--stavy', true],
            ['AppTablePlan', 'plánek stolů', 'lac-nová-hra-apptableplan--stavy', true],
            ['AppHelpDrawer', 'nápověda vlevo', 'lac-nová-hra-apphelpdrawer--stavy', true],
        ],
    ],
    [
        'Dialogy',
        [
            ['AppGroupDetail', 'detail skupiny a platby', 'lac-nová-hra-appgroupdetail--stavy', true],
            ['AppUserSearch', 'vyhledání hráče', 'lac-nová-hra-appusersearch--stavy', true],
            ['AppDownloadDialog', 'otázka na stahování, 15 s zámek', 'lac-nová-hra-appdownloaddialog--stavy', true],
            ['AppMusicModes', 'přehled hudby', 'lac-nová-hra-appmusicmodes--stavy', true],
        ],
    ],
    [
        'Živý panel a upozornění',
        [
            ['AppLivePanel', 'všechny fáze, sbalený, agent odpojený', 'lac-nová-hra-applivepanel--stavy', true],
            ['AppPackNotice', 'upozornění na sady nad formulářem', 'lac-nová-hra-apppacknotice--stavy', true],
        ],
    ],
    [
        'Sloupec vest',
        [
            ['AppVestList', 'řádky, přetažení, stav vesty, sada', 'lac-hra-appvestlist--vyplneny'],
            ['Hráči bez týmu', 'řádek pod hráčem a bubliny vedle sebe', 'lac-hra-appvestlist--bez-tymu'],
            ['Propojení hráči', 'znak na úchytu', 'lac-hra-appvestlist--propojeni'],
            ['AppPlayerRow', 'jeden řádek', 'lac-hra-appplayerrow--stavy', true],
            ['AppPlayerName', 'návrhy jmen', 'lac-hra-appplayername--stavy', true],
            ['AppVestStatus', 'stav a poznámka', 'lac-hra-appveststatus--stavy', true],
            ['AppPackReasons', 'důvody u sady', 'lac-hra-apppackreasons--stavy', true],
        ],
    ],
    [
        'Horní řada a pravý sloupec',
        [
            ['AppHideResults', 'skrýt výsledky', 'lac-nová-hra-apphideresults--stavy', true],
            ['AppSystemSelect', 'systém', 'lac-nová-hra-appsystemselect--stavy', true],
            ['AppGameControls', 'nahrát, spustit, ukončit, připravit', 'lac-hra-appgamecontrols--stavy', true],
            ['AppLastGames', 'poslední hry', 'lac-nová-hra-applastgames--stavy', true],
            ['AppPrintControls', 'tisk a výsledková tabule', 'lac-nová-hra-appprintcontrols--stavy', true],
            ['AppTableSelect', 'stůl', 'lac-nová-hra-apptableselect--stavy', true],
            ['AppGroupSelect', 'skupina', 'lac-nová-hra-appgroupselect--stavy', true],
            ['AppMaxSkill', 'maximální úroveň', 'lac-nová-hra-appmaxskill--stavy', true],
            ['AppClearAll', 'smazat vše', 'lac-nová-hra-appclearall--stavy'],
            ['AppModeSelect', 'herní mód', 'lac-nová-hra-appmodeselect--stavy', true],
            ['AppVariations', 'variace', 'lac-nová-hra-appvariations--stavy', true],
            ['AppHiddenTeams', 'skryté týmy', 'lac-nová-hra-apphiddenteams--stavy', true],
            ['AppGatesButtons', 'brány', 'lac-nová-hra-appgatesbuttons--stavy', true],
            ['AppMusicSelect', 'hudba', 'lac-nová-hra-appmusicselect--stavy', true],
            ['AppRandomTeams', 'náhodné týmy', 'lac-nová-hra-apprandomteams--stavy', true],
            ['AppTeamNames', 'názvy týmů', 'lac-nová-hra-appteamnames--stavy', true],
            ['AppHelpButton', 'nápověda', 'lac-nová-hra-apphelpbutton--stavy', true],
        ],
    ],
    [
        'Základní prvky',
        [
            ['AppPopover', 'panel u prvku', 'lac-základ-apppopover--zavreny'],
            ['AppActionMenu', 'rozbalovací nabídka', 'lac-základ-appactionmenu--stavy'],
            ['AppTooltip', 'nápověda tlačítek', 'lac-základ-apptooltip--stavy', true],
            ['AppBusy', 'probíhá práce', 'lac-základ-appbusy--stavy'],
            ['AppBubble', 'hláška u řádku', 'lac-základ-appbubble--stavy', true],
        ],
    ],
];

const meta = { title: 'Přehled nové hry' } satisfies Meta;
export default meta;

export const Komponenty: StoryObj<typeof meta> = {
    render: () => ({
        setup: () => () =>
            h(
                'div',
                { class: 'app-stack' },
                parts.map(([section, rows]) =>
                    h('section', { class: 'app-stack', 'data-gap': 'xs' }, [
                        h('h2', section),
                        h(
                            'ul',
                            rows.map(([name, what, id, today]) =>
                                h('li', [
                                    link(id, name),
                                    what ? ` – ${what}` : '',
                                    today ? [' · ', link(id.replace(/--.*$/, '--dnes-nove'), 'Dnes | nově')] : '',
                                ]),
                            ),
                        ),
                    ]),
                ),
            ),
    }),
};
