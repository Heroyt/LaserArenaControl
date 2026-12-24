<?php

declare(strict_types=1);

namespace App\Gate\Screens\DayStats;

use App\Core\App;
use App\Gate\Screens\GateScreen;
use App\Gate\Widgets\GeneralStats;
use DateTimeImmutable;
use Lsr\Caching\Cache;
use Lsr\Core\Requests\Request;
use Lsr\Core\Templating\Latte;
use Psr\Http\Message\ResponseInterface;

/**
 * General screens that shows today stats and best players.
 */
class GeneralStatsScreen extends GateScreen
{
    public function __construct(
        Latte                         $latte,
        private readonly GeneralStats $generalStats,
        private readonly Cache        $cache,
    ) {
        parent::__construct($latte);
    }

    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Základní denní statistiky', domain: 'gate', context: 'screens');
    }

    public static function getDescription(): string {
        return lang(
            'Obrazovka zobrazující dnešní nejlepší hráče a počet odehraných her.',
            domain: 'gate',
            context: 'screens.description',
        );
    }

    public static function getGroup(): string {
        return lang('Denní statistiky', domain: 'gate', context: 'screens.groups');
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.idle.stats';
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        /** @var Request $request */
        $request = App::getInstance()->getRequest();
        /** @var string $date */
        $date = $request->getGet('date', 'now');
        $today = new DateTimeImmutable($date);

        $this->generalStats->refresh();

        [$generalStatsHash, $generalStatsData] = $this->cache->load(
            'gate.today.generalStats.' . $today->format('Y-m-d'),
            fn () => [
                $this->generalStats->getHash(date: $today, systems: $this->systems),
                [
                    'data' => $this->generalStats->getData(date: $today, systems: $this->systems),
                    'template' => $this->generalStats->getTemplate(),
                ],
            ],
            [
                'tags'   => [
                    'gate',
                    'gate.widgets',
                    'gate.widgets.generalStats',
                    'games/' . $today->format('Y-m-d'),
                ],
                'expire' => '1 days',
            ],
        );


        return $this->view(
            'gate/screens/generalDayStats',
            [
                'screenHash' => $this->screenHash($generalStatsHash),
                'widgets'    => [
                    'generalStats' => $generalStatsData,
                ],
                'addJs'      => ['gate/today.js'],
                'addCss'     => ['gate/todayStats.css'],
            ],
        );
    }
}
