<?php

declare(strict_types=1);

namespace App\Game\Application\LegacyFormat;

use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Game as LegacyGame;
use App\GameModels\Game\Lasermaxx\Player as LegacyPlayer;
use App\GameModels\Game\Team as LegacyTeam;

/**
 * What tells the request LAC sends right after an import from the one it sends later. The legacy import sent the games as
 * the parser read them, the later send reads them from the database, and the two differ. All of the difference is here
 * and in the list of every vest ({@see LegacyGameData::ofImported()}); docs/unified-games.md lists it. It goes away as a
 * whole with LaserLiga's new interface.
 */
final readonly class SentAtImport
{
    /**
     * @param array<string,mixed> $data The JSON of the stored game with every vest listed
     * @param LegacyGame<*, *> $parsed The game as the parser read it
     *
     * @return array<string,mixed>
     */
    public function apply(array $data, LegacyGame $parsed): array {
        // The parser found the mode by the game's own type
        $mode = $parsed->getMode();
        if ($mode instanceof AbstractMode) {
            $json = $mode->jsonSerialize();
            $json['variations'] = $parsed->getMeta()['variations'] ?? [];
            $data['mode'] = $json;
        }
        $data['playEnd'] = $parsed->playEnd;
        $data['realEnd'] = $parsed->realEnd;

        /** @var array<int,array<string,mixed>> $players */
        $players = $data['players'];
        foreach ($players as $vest => $player) {
            $read = $parsed->getVestPlayer($vest);
            if ( ! $read instanceof LegacyPlayer) {
                continue;
            }
            // Computed in memory, not rounded as the columns round them
            $player['relativeHits'] = $read->relativeHits;
            $player['relativeDeaths'] = $read->relativeDeaths;
            $player['color'] = $read->color;
            if (is_array($player['team']) && $read->team instanceof LegacyTeam) {
                // Counted when the parser made the team, before all its players were in it
                $player['team']['playerCount'] = $read->team->playerCount;
            }
            $players[$vest] = self::insertAfter($player, 'user', 'teamNum', $read->teamNum);
        }
        $data['players'] = $players;

        /** @var array<int,array<string,mixed>> $teams */
        $teams = $data['teams'];
        foreach ($parsed->teams as $team) {
            if ($team instanceof LegacyTeam && isset($teams[$team->color])) {
                $teams[$team->color]['playerCount'] = $team->playerCount;
            }
        }
        $data['teams'] = $teams;

        // Saving the game counted its players before it was serialised
        $count = $data['playerCount'];
        unset($data['playerCount']);

        return self::insertAfter($data, 'group', 'playerCount', $count);
    }

    /**
     * @param array<string,mixed> $data
     *
     * @return array<string,mixed>
     */
    private static function insertAfter(array $data, string $after, string $key, mixed $value): array {
        $position = (int) array_search($after, array_keys($data), true) + 1;

        return array_slice($data, 0, $position, true) + [$key => $value] + array_slice($data, $position, null, true);
    }
}
