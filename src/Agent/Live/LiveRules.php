<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Tools\GameLoading\LasermaxxLoadData;
use DateTimeImmutable;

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
    public const string UNSUPPORTED_KNOCKOUT = 'knockout';
    public const string UNSUPPORTED_ACTIVITY = 'activity';

    /**
     * @param array<int, array{name: string, team: int, code: string|null, hitSeconds?: int|null}> $players By vest;
     *     `hitSeconds` is how long a hit puts the pack of the player out, null when the file does not say
     * @param array<int, string> $teams Names by team number (colour)
     * @param array<int, string> $mines Names of the minipods by their unit ({@see LiveScores::FIRST_MINE})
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
        public ?int    $minutes = null,
        public int     $hitByMine = 0,
        public int     $powerPoints = 0,
        public array   $mines = [],
    ) {
    }

    /**
     * @param string $contents The result file of the running game, as the console wrote it
     * @return self|null Null when the file says nothing about the scoring or the players (yet)
     */
    public static function fromContents(string $contents): ?self {
        $lines = self::lines($contents);
        $scoring = $lines['SCORING'][0] ?? [];
        $style = $lines['STYLE'][0] ?? [];
        if (count($scoring) < 18 || count($style) < 6 || ! isset($lines['PACK'])) {
            return null;
        }
        $meta = self::metadata($lines['GROUP'][0][1] ?? '');
        // How long a hit pack is out: the console's `HitTime`, and `AssistHitTime` for assisted players.
        $hitSeconds = self::seconds($lines['STYLEX'][0][0] ?? '');
        $assistedSeconds = self::seconds($lines['ASSISTEDSTYLE'][0][6] ?? '');

        $players = [];
        $special = $junior = false;
        foreach ($lines['PACK'] as $pack) {
            if (count($pack) < 8) {
                return null;
            }
            $vest = (int) $pack[0];
            $code = $meta['p' . $vest . 'u'] ?? null;
            $players[$vest] = [
                'name' => mb_substr($pack[1], 0, 60),
                'team' => (int) $pack[2],
                'code' => is_string($code) && preg_match('/^\d+-[A-Z\d]{5}$/', $code) === 1 ? $code : null,
                // A special player's pack may be out for a time of its role, which is not read.
                'hitSeconds' => match (true) {
                    (int) $pack[4] !== 0 => null,
                    (int) $pack[6] !== 0 => $assistedSeconds,
                    default              => $hitSeconds,
                },
            ];
            $special = $special || (int) $pack[4] !== 0;
            $junior = $junior || (int) $pack[6] !== 0;
        }
        $teams = [];
        foreach ($lines['TEAM'] ?? [] as $team) {
            $color = (int) ($team[0] ?? 0);
            $teams[$color] = ($team[1] ?? '') !== '' ? $team[1] : match ($color) {
                0 => lang('Red team'),
                1 => lang('Green team'),
                2 => lang('Blue team'),
                3 => lang('Pink team'),
                4 => lang('Yellow team'),
                5 => lang('Ocean team'),
                default => lang('Team'),
            };
        }

        // `MINESTYLE{index,…,name}` of every minipod; "Unnamed Unit" is the console's for none.
        $mines = [];
        foreach ($lines['MINESTYLE'] ?? [] as $mine) {
            $name = trim(implode(',', array_slice($mine, 4)));
            if (ctype_digit($mine[0]) && $name !== '' && $name !== 'Unnamed Unit') {
                $mines[LiveScores::FIRST_MINE + (int) $mine[0]] = mb_substr($name, 0, 30);
            }
        }

        // A style that is on and gives points for what no hit says.
        $awards = static fn (string $key): bool => (int) ($lines[$key][0][0] ?? 0) !== 0 && (int) ($lines[$key][0][1] ?? 0) !== 0;
        $unsupported = match (true) {
            ! in_array((int) $style[5], [0, 1], true) => self::UNSUPPORTED_STYLE,
            $special => self::UNSUPPORTED_SPECIAL,
            (int) ($lines['SWITCHSTYLE'][0][0] ?? 0) !== 0 => self::UNSUPPORTED_SWITCH,
            (int) $scoring[5] !== 0 => self::UNSUPPORTED_SHOTS,
            (int) $scoring[11] !== 0 => self::UNSUPPORTED_ACCURACY,
            (int) $scoring[14] !== 0 => self::UNSUPPORTED_ENCOURAGEMENT,
            // ASSISTEDSTYLE[7] "team hits do not score" applies to the assisted players (PACK[6]) only.
            $junior && (int) ($lines['ASSISTEDSTYLE'][0][7] ?? 0) !== 0 => self::UNSUPPORTED_ASSISTED,
            $awards('KNOCKOUTSTYLE') => self::UNSUPPORTED_KNOCKOUT,
            $awards('ACTIVITYSTYLE') => self::UNSUPPORTED_ACTIVITY,
            default => null,
        };

        $number = (int) ($lines['GAME'][0][0] ?? 0);
        $minutes = (int) $style[3];
        return new self(
            (int) $style[2] !== 1,
            (int) $scoring[1],
            (int) $scoring[3],
            (int) $scoring[0],
            (int) $scoring[2],
            $players,
            $teams,
            $style[0] !== '' ? $style[0] : null,
            $number > 0 ? $number : null,
            $unsupported,
            $minutes > 0 ? $minutes : null,
            // `SCORING[4]`, death from a pod, and `SCORING[16]`, a power picked up.
            (int) $scoring[4],
            (int) $scoring[16],
            $mines,
        );
    }

    /** A time the console allows for a pack that is out, else null. */
    private static function seconds(string $value): ?int {
        $seconds = ctype_digit($value) ? (int) $value : 0;
        return $seconds > 0 && $seconds <= 120 ? $seconds : null;
    }

    /**
     * When the game of the file began (its entry, else the start of play), in the console's time; null before that.
     */
    public static function startedAt(string $contents): ?DateTimeImmutable {
        $lines = self::lines($contents);
        foreach ([$lines['GAME'][0][2] ?? '', $lines['TIMING'][0][3] ?? ''] as $value) {
            // The console writes 2000-01-01 for "not yet".
            $date = strlen($value) === 14 && ! str_starts_with($value, '2000')
                ? DateTimeImmutable::createFromFormat('YmdHis', $value)
                : false;
            if ($date !== false) {
                return $date;
            }
        }
        return null;
    }

    /**
     * The `KEY{value,value}#` lines of the file.
     *
     * @return array<string, list<list<string>>>
     */
    private static function lines(string $contents): array {
        if ( ! mb_check_encoding($contents, 'UTF-8')) {
            $contents = (string) iconv('CP1250', 'UTF-8//IGNORE', $contents);
        }
        preg_match_all('/^([A-Z]+)\{(.*)\}#\r?$/m', $contents, $matches, PREG_SET_ORDER);
        $lines = [];
        foreach ($matches as [, $key, $values]) {
            $lines[$key][] = array_map(trim(...), explode(',', $values));
        }
        return $lines;
    }

    /**
     * What LAC put into the group's note when it loaded the game: JSON deflated twice, in base64
     * ({@see LasermaxxLoadData::encodeMeta()}).
     *
     * @return array<mixed>
     */
    private static function metadata(string $encoded): array {
        $binary = base64_decode($encoded, true);
        $once = $binary === false || $binary === '' ? false : @gzinflate($binary, 1_000_000);
        $json = $once === false || $once === '' ? false : @gzinflate($once, 1_000_000);
        $meta = $json === false ? null : json_decode($json, true);
        return is_array($meta) ? $meta : [];
    }

    /**
     * Whether every player of a `ranking` is in the rules, and in the same team.
     *
     * @param array<mixed> $ranked The players of the ranking
     */
    public function agreesWith(array $ranked): bool {
        foreach ($ranked as $player) {
            if ( ! is_array($player) || ! is_int($player['vest'] ?? null)) {
                continue;
            }
            $known = $this->players[$player['vest']] ?? null;
            if ($known === null || ( ! $this->solo && $known['team'] !== (is_int($player['team'] ?? null) ? $player['team'] : 0))) {
                return false;
            }
        }
        return true;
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
            'minutes'     => $this->minutes,
            'hitByMine'   => $this->hitByMine,
            'powerPoints' => $this->powerPoints,
            'mines'       => $this->mines,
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
                    'hitSeconds' => is_int($player['hitSeconds'] ?? null) ? $player['hitSeconds'] : null,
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
            is_int($data['minutes'] ?? null) ? $data['minutes'] : null,
            (int) ($data['hitByMine'] ?? 0),
            (int) ($data['powerPoints'] ?? 0),
            array_map(strval(...), (array) ($data['mines'] ?? [])),
        );
    }
}
