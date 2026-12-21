<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\GameModes\Deathmatch;
use App\GameModels\Game\GameModes\TeamDeathmatch;
use Dibi\Row;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Lg\Results\Interface\GameModeProviderInterface;
use Nette\Utils\Strings;
use ReflectionProperty;

/**
 * Game mode lookup with the catalogue of the game modes pinned in code instead of the database.
 *
 * In the application the console profile title (`STYLE{...}`, e.g. "3-TEAM-CSGO") is matched against the
 * `game_modes-names` table and the matching mode row decides the mode class (scores, bests, win rules). Here the
 * same decision is made by {@see self::CATALOGUE}: the first entry whose keyword is part of the title wins,
 * titles without a match fall back to the plain (team) deathmatch, which is what an unmapped title gets in the app.
 * The class itself is resolved by the real {@see GameModeFactory::tryFindingModeClass()}.
 */
final class GoldenGameModes implements GameModeProviderInterface
{
    /**
     * Keyword (lower-case ASCII, a part of the profile title: the application matches `title LIKE %sysName%`) => mode
     * name as in the database for team and solo games (null: the mode does not exist for that type).
     *
     * @var array<string,array{team:?string,solo:?string}>
     */
    public const array CATALOGUE = [
        'csgo'       => ['team' => 'CSGO', 'solo' => null],
        'apokalypsa' => ['team' => 'Apokalypsa', 'solo' => null],
        'zakladny'   => ['team' => 'Základny', 'solo' => null],
        'barvicky'   => ['team' => 'Barvičky', 'solo' => null],
        'tma'        => ['team' => 'TMA', 'solo' => 'TMA solo'],
        'survival'   => ['team' => 'Team survival', 'solo' => 'Survival'],
    ];

    private const int FIRST_MODE_ID = 100;

    public function find(string $name, GameModeType $type = GameModeType::TEAM, string $system = ''): AbstractMode {
        [$modeName, $id] = $this->resolve($name, $type);

        $row = new Row(['id_mode' => $id, 'name' => $modeName]);
        $class = GameModeFactory::tryFindingModeClass($system, $row, $type)
            ?? ($type === GameModeType::TEAM ? TeamDeathmatch::class : Deathmatch::class);
        $mode = new $class();

        // What the database row would contain.
        $mode->id = $id;
        $mode->name = $modeName;
        $mode->loadName = $name;
        $mode->type = $type;
        $mode->teams = '["0","1","2","3","4","5"]';
        // An empty list of systems means "no system restriction known": the real value is resolved from the database.
        $mode->systems = '';
        // Variations are loaded from the database on first access: mark them as loaded (and empty).
        new ReflectionProperty(AbstractMode::class, 'variations')->setRawValue($mode, [0 => []]);
        return $mode;
    }

    /**
     * @return array{0:string,1:int} Mode name (as in the database) and its pinned id
     */
    private function resolve(string $title, GameModeType $type): array {
        $title = strtolower(Strings::toAscii($title));
        $id = self::FIRST_MODE_ID;
        foreach (self::CATALOGUE as $keyword => $names) {
            $id++;
            $name = $type === GameModeType::TEAM ? $names['team'] : $names['solo'];
            if ($name !== null && str_contains($title, $keyword)) {
                return [$name, $id];
            }
        }
        return $type === GameModeType::TEAM ? ['Team deathmatch', 1] : ['Deathmatch', 2];
    }
}
