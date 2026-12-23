<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * The texts of the live screens (the gate screen and the operator panel), translated once on the server and handed to
 * the browser, which draws the screens (LAC-91).
 */
final class LiveLabels
{
    /**
     * @return array<string, string>
     */
    public static function all(): array {
        return [
            'phase.entry'     => lang('Vstup do arény', context: 'live', domain: 'gate'),
            'phase.playing'   => lang('Hra běží', context: 'live', domain: 'gate'),
            'phase.over'      => lang('Hra skončila', context: 'live', domain: 'gate'),
            'phase.results'   => lang('Čekání na výsledky', context: 'live', domain: 'gate'),
            'phase.none'      => lang('Žádná hra neběží', context: 'live', domain: 'gate'),
            'phase.setup'     => lang('Příprava hry', context: 'live', domain: 'gate'),
            'phase.idle'      => lang('Konzole je volná', context: 'live', domain: 'gate'),
            'remaining'       => lang('Zbývá', context: 'live', domain: 'gate'),
            'startsIn'        => lang('Start za', context: 'live', domain: 'gate'),
            'ranking'         => lang('Pořadí', context: 'live', domain: 'gate'),
            'noRanking'       => lang('Pořadí zatím není k dispozici', context: 'live', domain: 'gate'),
            'hits'            => lang('Poslední zásahy', context: 'live', domain: 'gate'),
            'mine'            => lang('Mina', context: 'live', domain: 'gate'),
            'base.hit'        => lang('základna zasažena', context: 'live', domain: 'gate'),
            'lives'           => lang('životů', context: 'live', domain: 'gate'),
            'livesTaken'      => lang('ubrány životy', context: 'live', domain: 'gate'),
            'power.shield'    => lang('štít', context: 'live', domain: 'gate'),
            'power.stealth'   => lang('neviditelnost', context: 'live', domain: 'gate'),
            'power.spy'       => lang('špion', context: 'live', domain: 'gate'),
            'power.blast'     => lang('blaster', context: 'live', domain: 'gate'),
            'power.unknown'   => lang('bonus', context: 'live', domain: 'gate'),
            'noHits'          => lang('Zatím žádné zásahy', context: 'live', domain: 'gate'),
            'incomplete'      => lang('Neúplné údaje od', context: 'live', domain: 'gate'),
            'approx'          => lang(
                'Živé údaje jsou orientační, ne všechny zásahy dorazí. Platí výsledky po hře.',
                context: 'live',
                domain: 'gate',
            ),
            'interrupted'     => lang('Přenos přerušen, agent neodpovídá', context: 'live', domain: 'gate'),
            'unscored'        => lang('U této hry se body živě nepočítají', context: 'live', domain: 'gate'),
            'hitsColumn'      => lang('Zásahy', context: 'live', domain: 'gate'),
            'deathsColumn'    => lang('Zasažen', context: 'live', domain: 'gate'),
            'scoreColumn'     => lang('Body', context: 'live', domain: 'gate'),
            'players'         => lang('Hráči', context: 'live', domain: 'gate'),
            'game'            => lang('Hra', context: 'live', domain: 'gate'),
            'hidden'          => lang('Konec hry je překvapení', context: 'live', domain: 'gate'),
            'hiddenText'      => lang('Výsledky budou následovat', context: 'live', domain: 'gate'),
            'hiddenOver'      => lang('Čekáme na výsledky', context: 'live', domain: 'gate'),
            'notice.lead'     => lang('jde do vedení', context: 'live', domain: 'gate'),
            'notice.closing'  => lang('dotahuje', context: 'live', domain: 'gate'),
            'notice.streak'   => lang('série', context: 'live', domain: 'gate'),
            // The present tense says nothing of the player's gender, which a nickname does not tell.
            'notice.ended'    => lang('ukončuje sérii', context: 'live', domain: 'gate'),
            'notice.lastMinute' => lang('Poslední minuta!', context: 'live', domain: 'gate'),
            'title'           => lang('Živý přenos hry', context: 'live', domain: 'gate'),
            'agent'           => lang('Agent', context: 'live', domain: 'gate'),
            'agent.online'    => lang('Připojen', context: 'live', domain: 'gate'),
            'agent.offline'   => lang('Odpojen', context: 'live', domain: 'gate'),
            'agent.none'      => lang('Bez agenta', context: 'live', domain: 'gate'),
            'hitCount'        => lang('Zásahy v přenosu', context: 'live', domain: 'gate'),
            'lost'            => lang('Ztracené události', context: 'live', domain: 'gate'),
            'dropped'         => lang('Zahozené události', context: 'live', domain: 'gate'),
            'merged'          => lang('Sloučené snímky', context: 'live', domain: 'gate'),
            'unavailable'     => lang('Živá data nejsou dostupná', context: 'live', domain: 'gate'),
            'lostHint'        => lang(
                'Události, které agent očísloval, ale nedorazily',
                context: 'live',
                domain: 'gate',
            ),
            'droppedHint'     => lang(
                'Události, které agent zahodil neodeslané (zásahy ztracené jen tímto způsobem)',
                context: 'live',
                domain: 'gate',
            ),
            'mergedHint'      => lang(
                'Snímky nahrazené novějším před odesláním (neškodné)',
                context: 'live',
                domain: 'gate',
            ),
        ];
    }
}
