<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\GameModels\Game\Lasermaxx\Evo6\Game;
use App\GameModels\Game\Lasermaxx\Evo6\Player;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Lg\Results\LaserMaxx\Evo6\GameStyleType;

/**
 * The rules a running EVO-6 game is scored by, read from the result file the console writes when it arms the game:
 * the points of its `SCORING` line, the form of the game and which vest plays in which team.
 *
 * The bus says who hit whom, nothing else. A game whose score depends on something else (shots, accuracy, special
 * players, switching teams) has no live score at all: {@see $unsupported} says why, and no score is guessed.
 */
final readonly class LiveRules
{
    /** Points come from the team play, the accuracy or the special players of the game, which the bus does not say. */
    public const string UNSUPPORTED_STYLE = 'style';
    public const string UNSUPPORTED_SHOTS = 'shots';
    public const string UNSUPPORTED_ACCURACY = 'accuracy';
    public const string UNSUPPORTED_ENCOURAGEMENT = 'encouragement';
    public const string UNSUPPORTED_SPECIAL = 'special';
    public const string UNSUPPORTED_SWITCH = 'switch';
    public const string UNSUPPORTED_ASSISTED = 'assisted';

    /**
     * @param array<int, array{name: string, team: int, code: string|null}> $players By vest
     * @param array<int, string> $teams Names by team number (colour)
     */
    public function __construct(
        public bool    $solo,
        public int     $hitOther,
        public int     $hitOwn,
        public int     $deathOther,
        public int     $deathOwn,
        public array   $players,
        public array   $teams,
        public ?string $mode = null,
        public ?int    $gameNumber = null,
        public ?string $unsupported = null,
    ) {
    }

    /**
     * @param Game $game The parsed result file of the running game
     * @param string $contents Its raw contents, for the settings the parser does not keep
     * @return self|null Null when the file says nothing about the scoring (yet)
     */
    public static function fromGame(Game $game, string $contents): ?self {
        if ( ! isset($game->scoring)) {
            return null;
        }
        $scoring = $game->scoring;
        $players = [];
        $special = false;
        /** @var Player $player */
        foreach ($game->players as $player) {
            $players[(int) $player->vest] = [
                'name' => $player->name,
                'team' => (int) $player->teamNum,
                'code' => isset($player->user) ? $player->user->getCode() : null,
            ];
            $special = $special || $player->vip;
        }
        if ($players === []) {
            return null;
        }
        $teams = [];
        foreach ($game->teams as $team) {
            $teams[(int) $team->color] = $team->name;
        }

        // ASSISTEDSTYLE[7] "team hits do not score" applies to the assisted players (PACK[6]) only.
        $assisted = preg_match('/^ASSISTEDSTYLE\{(?:[^,}]*,){7}\s*[1-9]/m', $contents) === 1
            && preg_match('/^PACK\{(?:[^,}]*,){6}\s*[1-9]/m', $contents) === 1;

        $unsupported = match (true) {
            $game->gameStyleType !== GameStyleType::SOLO && $game->gameStyleType !== GameStyleType::TEAM => self::UNSUPPORTED_STYLE,
            $special => self::UNSUPPORTED_SPECIAL,
            $game->switchOn => self::UNSUPPORTED_SWITCH,
            $scoring->shot !== 0 => self::UNSUPPORTED_SHOTS,
            $scoring->accuracyBonus->value !== 0 => self::UNSUPPORTED_ACCURACY,
            $scoring->encouragementBonus->value !== 0 => self::UNSUPPORTED_ENCOURAGEMENT,
            $assisted => self::UNSUPPORTED_ASSISTED,
            default => null,
        };

        return new self(
            $game->gameType === GameModeType::SOLO,
            $scoring->hitOther,
            $scoring->hitOwn,
            $scoring->deathOther,
            $scoring->deathOwn,
            $players,
            $teams,
            $game->modeName,
            $game->fileNumber,
            $unsupported,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'solo'        => $this->solo,
            'hitOther'    => $this->hitOther,
            'hitOwn'      => $this->hitOwn,
            'deathOther'  => $this->deathOther,
            'deathOwn'    => $this->deathOwn,
            'players'     => $this->players,
            'teams'       => $this->teams,
            'mode'        => $this->mode,
            'gameNumber'  => $this->gameNumber,
            'unsupported' => $this->unsupported,
        ];
    }

    /**
     * @param array<string, mixed> $data What {@see toArray()} gave, back from the store
     */
    public static function fromArray(array $data): self {
        $players = [];
        foreach ((array) ($data['players'] ?? []) as $vest => $player) {
            if (is_array($player)) {
                $players[(int) $vest] = [
                    'name' => (string) ($player['name'] ?? ''),
                    'team' => (int) ($player['team'] ?? 0),
                    'code' => is_string($player['code'] ?? null) ? $player['code'] : null,
                ];
            }
        }
        return new self(
            (bool) ($data['solo'] ?? false),
            (int) ($data['hitOther'] ?? 0),
            (int) ($data['hitOwn'] ?? 0),
            (int) ($data['deathOther'] ?? 0),
            (int) ($data['deathOwn'] ?? 0),
            $players,
            array_map(strval(...), (array) ($data['teams'] ?? [])),
            is_string($data['mode'] ?? null) ? $data['mode'] : null,
            is_int($data['gameNumber'] ?? null) ? $data['gameNumber'] : null,
            is_string($data['unsupported'] ?? null) ? $data['unsupported'] : null,
        );
    }
}
