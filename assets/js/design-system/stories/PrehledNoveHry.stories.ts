import type { Meta, StoryObj } from '@storybook/vue3';
import { h } from 'vue';

/** What the new game page is made of, with a link to each component's states and its comparison with today's page. */
const link = (id: string, text: string) => h('a', { href: `./?path=/story/${id}`, target: '_top' }, text);
type Row = [name: string, what: string, id: string, today?: boolean];
const parts: [string, Row[]][] = [
    [
        'Celá stránka',
        [
            ['Rozvržení 834 px', 'iPad na výšku: vesty přes celou šířku', 'lac-nová-hra-rozvržení--vyska-834'],
            ['Rozvržení 1180 px', 'iPad na šířku', 'lac-nová-hra-rozvržení--sirka-1180'],
            ['Rozvržení 1366 px', '', 'lac-nová-hra-rozvržení--sirka-1366'],
            ['Rozvržení 1600 px', 'světle i tmavě, německy, 320 px v postranním panelu', 'lac-nová-hra-rozvržení--sirka-1600'],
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
