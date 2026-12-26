<?php

declare(strict_types=1);

/** @noinspection PhpDynamicFieldDeclarationInspection */

namespace App\Http\Controllers;

use App\Arena\Tables\Models\Table;
use App\Core\Info;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Evo6\GameModes\Gladiator;
use App\GameModels\Game\Lasermaxx\GameModes\Barvicky;
use App\GameModels\Game\Lasermaxx\GameModes\TmaSolo;
use App\GameModels\Game\PrintStyle;
use App\GameModels\Vest;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\MusicGroupDto;
use App\Http\Inertia\VuePageController;
use App\Http\Templates\NewGame\NewGameParams;
use App\Models\GameGroup;
use App\Models\MusicMode;
use App\Models\Playlist;
use App\Models\PriceGroup;
use App\Models\System;
use App\Packs\PackBoard;
use App\Services\FeatureConfig;
use App\Tools\Color;
use Dibi\Row;
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;

/**
 * The staff's "New game" page (assets/js/pages/NewGame.vue). Its props are the form's catalog; what changes while the
 * page is open (console status, last games, the drawers' lists) the page reads from the endpoints itself.
 *
 * @property NewGameParams $params
 */
class NewGame extends VuePageController
{
    use NewGameTrait {
        __construct as private constructBase;
    }

    /**
     * The version of what {@see readModes()} returns, a part of the list's cache key: raise it with every change of that
     * shape. The list is cached without an expiry, and an update does not empty the cache.
     */
    private const int MODES_SHAPE = 2;

    public function __construct(
        FeatureConfig              $featureConfig,
        SessionInterface           $session,
        private readonly PackBoard $packs,
        private readonly Cache     $cache,
        private readonly SerializerInterface $serializer,
    ) {
        $this->constructBase($featureConfig, $session);
    }

    public function init(RequestInterface $request): void {
        parent::init($request);
        $this->baseInit($request);
    }

    /**
     * @param  Request  $request
     * @return ResponseInterface
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     * @throws ValidationException
     */
    public function show(Request $request): ResponseInterface {
        $this->initNewGameParams($request);
        $system = $this->params->system;
        assert($system !== null && $system->id !== null);

        foreach ($this->decorators as $decorator) {
            if ($decorator->decorates('show') && method_exists($decorator, 'decorateShow')) {
                $decorator->decorateShow();
            }
        }

        $this->params->musicModes = MusicMode::getAll();
        $this->initMusicGroups();

        /** @var string|null $game */
        $game = $request->getGet('game');

        return $this->vuePage('NewGame', [
            'system'         => $system->id,
            'systems'        => array_values(array_map(
                static fn (System $item): array => ['id' => (int) $item->id, 'name' => $item->name],
                $this->params->systems,
            )),
            'vests'          => array_values(array_map(self::vest(...), $this->params->vests)),
            'teams'          => $this->teams(),
            'modes'          => $this->modes($system),
            'music'          => array_values(array_map(
                static fn (MusicMode $music): array => [
                    'id'    => (int) $music->id,
                    'name'  => $music->name,
                    'group' => $music->group === '' ? null : $music->group,
                ],
                $this->params->musicModes,
            )),
            'musicCards'     => array_values(array_map(self::musicCard(...), $this->params->musicGroups)),
            'playlists'      => array_values(array_map(
                static fn (Playlist $playlist): array => [
                    'id'       => (int) $playlist->id,
                    'name'     => $playlist->name,
                    'musicIds' => $playlist->getMusicIds(),
                ],
                $this->params->playlists,
            )),
            'groups'         => $this->featureConfig->isFeatureEnabled('groups') ? array_values(array_map(
                static fn (GameGroup $group): array => ['id' => (int) $group->id, 'name' => $group->name],
                GameGroup::getActiveByDate(),
            )) : null,
            'tables'         => $this->tables(),
            // For the payments of a group's detail; a deleted category may still be a player's.
            'priceGroups'    => array_values(array_map(self::priceGroup(...), $this->params->priceGroups)),
            'allPriceGroups' => array_values(array_map(self::priceGroup(...), $this->params->priceGroupsAll)),
            'gateActions'    => $this->gateActions(),
            'printUrls'      => $this->printUrls(),
            'features'       => [
                'control'       => $this->featureConfig->isFeatureEnabled('control'),
                'preparedGames' => $this->featureConfig->isFeatureEnabled('preparedGames'),
                'gates'         => $this->featureConfig->isFeatureEnabled('gates') && ! empty(Info::get('gates_ips')),
                // The signs of the packs only for a system whose agent reports them.
                'packs'         => $this->packs->isReporting($system->id),
            ],
            // The game asked for by `?game=` (the games list's "+"), as the form imports a finished game.
            'game'           => $this->gameData($game),
        ]);
    }

    /**
     * @return array{id: int, name: string, price: float}
     */
    private static function priceGroup(PriceGroup $group): array {
        return ['id' => (int) $group->id, 'name' => $group->name, 'price' => $group->getPrice()];
    }

    /**
     * @return array{id: int, num: int, type: string, status: string, info: string}
     */
    private static function vest(Vest $vest): array {
        return [
            'id'     => (int) $vest->id,
            'num'    => (int) $vest->vestNum,
            'type'   => $vest->type->value,
            'status' => $vest->status->value,
            'info'   => (string) $vest->info,
        ];
    }

    /**
     * @return list<array{key: int, color: string, textColor: string, defaultName: string}>
     */
    private function teams(): array {
        $teams = [];
        foreach ($this->params->colors as $key => $color) {
            $teams[] = [
                'key'         => (int) $key,
                'color'       => $color,
                'textColor'   => Color::getFontColor($color),
                'defaultName' => $this->params->teamNames[$key] ?? '',
            ];
        }
        return $teams;
    }

    /**
     * The system's active modes. Kept, and thrown away, as the Latte page's mode select was: by the tags the settings of
     * modes clean.
     *
     * @return list<array{id: int, name: string, label: string, description: string, type: string, teams: list<int>, variations: list<array{id: int, name: string, values: list<array{suffix: string, label: string}>}>, script: string, loadTeam: int|null}>
     */
    private function modes(System $system): array {
        $lang = App::getInstance()->translations->getLang();
        $all = array_keys($this->params->colors);
        return $this->cache->load(
            'newGame-' . $system->type->value . '-' . $lang . '-modes-v' . self::MODES_SHAPE,
            static fn (): array => self::readModes($system, $all),
            [
                \Nette\Caching\Cache::Tags => ['templates.newGame', 'templates', 'templates.mode', 'templates.' . $lang, AbstractMode::TABLE],
            ],
        );
    }

    /**
     * @param list<int|string> $all The system's colours
     *
     * @return list<array{id: int, name: string, label: string, description: string, type: string, teams: list<int>, variations: list<array{id: int, name: string, values: list<array{suffix: string, label: string}>}>, script: string, loadTeam: int|null}>
     * @throws Throwable
     */
    private static function readModes(System $system, array $all): array {
        return array_values(array_map(
            static function (AbstractMode $mode) use ($system, $all): array {
                /** @var mixed $teams Stored as a JSON list of colour numbers; without one the mode takes every colour. */
                $teams = json_decode($mode->teams ?: '[]', true);
                $variations = [];
                foreach ($mode->variations as $id => $values) {
                    if ($values === []) {
                        continue;
                    }
                    $variations[] = [
                        'id'     => (int) $id,
                        'name'   => $values[0]->variation->name,
                        'values' => array_values(array_map(
                            static fn ($value): array => ['suffix' => $value->suffix, 'label' => $value->value],
                            $values,
                        )),
                    ];
                }
                return [
                    'id'          => (int) $mode->id,
                    'name'        => $mode->getName(),
                    'label'       => lang($mode->getName(), domain: 'gameModes'),
                    'description' => empty($mode->description) ? ''
                        : lang($mode->description, context: $mode->getName(), domain: 'gameModes'),
                    'type'        => $mode->type->value,
                    'teams'       => is_array($teams) && $teams !== []
                        ? array_values(array_map(static fn (mixed $key): int => (int) $key, $teams))
                        : array_map(static fn (int|string $key): int => (int) $key, $all),
                    'variations'  => $variations,
                    ...self::loadRules($system, (int) $mode->id, $mode->name, $mode->type),
                ];
            },
            GameModeFactory::getAll(['system' => $system]),
        ));
    }

    /**
     * The mode's own rules: the script of the form, and the colour its load rule puts every player in
     * (`TmaSolo::modifyGameDataBeforeLoad()`). `GameModeFactory::getAll()` makes the generic classes, so the class the
     * system has for the mode is looked up here, without reading the mode once more.
     *
     * @return array{script: string, loadTeam: int|null}
     */
    private static function loadRules(System $system, int $id, string $name, GameModeType $type): array {
        $class = GameModeFactory::tryFindingModeClass(
            $system->type->value,
            new Row(['id_mode' => $id, 'name' => $name]),
            $type,
        );
        return [
            'script'   => match (true) {
                $class === null                      => '',
                is_a($class, Barvicky::class, true)  => 'barvicky',
                is_a($class, Gladiator::class, true) => 'gladiator',
                default                              => '',
            },
            'loadTeam' => $class !== null && is_a($class, TmaSolo::class, true) ? 0 : null,
        ];
    }

    /**
     * A card of the music overview: a group of public modes, or one mode without a group.
     *
     * @return array{name: string, group: string, icon: ?string, background: ?string, modes: list<array{id: int, name: string}>}
     */
    private static function musicCard(MusicGroupDto $group): array {
        $modes = array_values(array_map(
            static fn (MusicMode $music): array => ['id' => (int) $music->id, 'name' => lang($music->name, domain: 'music')],
            $group->music,
        ));
        // A picture that cannot be read leaves the card plain.
        $icon = null;
        $background = null;
        try {
            $image = $group->getIcon();
            if ($image !== null) {
                $icon = $image->getType() === 'svg' ? $image->getUrl() : $image->getOptimized()['original'];
            }
        } catch (Throwable) {
        }
        try {
            $background = $group->getBackgroundImage()?->getSize(250);
        } catch (Throwable) {
        }
        return [
            'name'       => count($modes) === 1 ? $modes[0]['name'] : lang($group->name, context: 'group', domain: 'music'),
            'group'      => $group->name,
            'icon'       => $icon,
            'background' => $background,
            'modes'      => $modes,
        ];
    }

    /**
     * @return list<array{id: int, name: string, groupId: ?int, grid: array{row: int, col: int, width: int, height: int}}>|null
     */
    private function tables(): ?array {
        if ( ! $this->featureConfig->isFeatureEnabled('tables')) {
            return null;
        }
        /** @var Table[] $tables Sorted by the tables' decorator. */
        $tables = $this->params->tables ?? [];
        return array_values(array_map(
            static fn (Table $table): array => [
                'id'      => (int) $table->id,
                'name'    => $table->name,
                'groupId' => $table->group?->id,
                'grid'    => [
                    'row'    => $table->grid->row,
                    'col'    => $table->grid->col,
                    'width'  => $table->grid->width,
                    'height' => $table->grid->height,
                ],
            ],
            $tables,
        ));
    }

    /**
     * The result board's actions: the events its screens wait for.
     *
     * @return list<string>
     */
    private function gateActions(): array {
        $actions = [];
        foreach (GateScreenModel::query()->where('trigger_value IS NOT NULL')->get() as $screen) {
            if ( ! empty($screen->triggerValue)) {
                $actions[$screen->triggerValue] = $screen->triggerValue;
            }
        }
        return array_values($actions);
    }

    /**
     * The print views of the last game, one to five copies. Kept as long as the Latte page kept its buttons: until the
     * template cache is cleared.
     *
     * @return array<int, string> By number of copies
     */
    private function printUrls(): array {
        $lang = App::getInstance()->translations->getLang();
        return $this->cache->load(
            'newGame-' . $lang . '-print',
            static function () use ($lang): array {
                $style = PrintStyle::getActiveStyleId();
                /** @var string $template */
                $template = Info::get('default_print_template', 'default');
                $urls = [];
                for ($copies = 1; $copies <= 5; $copies++) {
                    $urls[$copies] = App::getLink(['results', 'last', 'print', $lang, (string) $copies, (string) $style, $template]);
                }
                return $urls;
            },
            [
                \Nette\Caching\Cache::Tags => ['templates.newGame', 'templates', 'templates.' . $lang],
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     * @throws Throwable
     */
    private function gameData(?string $code): ?array {
        $game = empty($code) ? null : GameFactory::getByCode($code);
        if ($game === null) {
            return null;
        }
        // As the Latte page wrote it (`|json`): the serializer cuts the cycle of a player and his game, json_encode does not.
        /** @var array<string, mixed> $data */
        $data = json_decode($this->serializer->serialize($game, 'json'), true, flags: JSON_THROW_ON_ERROR);
        return $data;
    }
}
