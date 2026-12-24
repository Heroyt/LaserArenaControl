<?php

declare(strict_types=1);

namespace App\Tools\GameLoading;

/**
 * Game load data DTO
 *
 * @phpstan-type MetaLoadData array<string,string|null|numeric>|array{
 *     music: numeric|null,
 *     mode:string,
 *     loadTime:int,
 *     group?: numeric|string,
 *     type?: numeric|string,
 *     variations?: array<int, string>,
 *     resultsHidden?: bool,
 *     vests?: list<int>,
 * }
 */
class LasermaxxLoadData
{
    /**
     * @param  MetaLoadData  $meta
     * @param  LasermaxxLoadPlayerData[]  $players
     * @param  LasermaxxLoadTeamData[]  $teams
     * @param  int<0,5>  $soloTeam
     */
    public function __construct(
        public array $meta = [],
        public array $players = [],
        public array $teams = [],
        public int   $soloTeam = 2,
    ) {
    }

    /**
     * @return array{
     *     meta: MetaLoadData,
     *     players: LasermaxxLoadPlayerData[],
     *     teams: LasermaxxLoadTeamData[],
     *     metaString: string,
     *     soloTeam: int<0,5>,
     * }
     */
    public function getParams(): array {
        return [
            'meta'     => $this->meta,
            'players'  => $this->players,
            'teams'    => $this->teams,
            'metaString' => $this->encodeMeta(),
            'soloTeam' => $this->soloTeam,
        ];
    }

    /**
     * @return string
     */
    public function encodeMeta(): string {
        $meta = json_encode($this->meta, JSON_THROW_ON_ERROR);
        $meta = gzdeflate($meta, 9);
        if ( ! is_string($meta)) {
            return '';
        }
        $meta = gzdeflate($meta, 9);
        if ( ! is_string($meta)) {
            return '';
        }
        return base64_encode($meta);
    }

    /**
     * The metadata {@see encodeMeta()} wrote into the group's note, as a result file carries it back.
     *
     * @return array<mixed> Empty for anything else
     */
    public static function decodeMeta(string $encoded): array {
        $binary = base64_decode($encoded, true);
        $once = $binary === false || $binary === '' ? false : @gzinflate($binary, 1_000_000);
        $json = $once === false || $once === '' ? false : @gzinflate($once, 1_000_000);
        $meta = $json === false ? null : json_decode($json, true);
        return is_array($meta) ? $meta : [];
    }

    /**
     * Filters teams that have at least 1 player
     *
     * @post All teams with less than 1 player are removed
     * @return void
     */
    public function filterTeams(): void {
        $this->teams = array_filter($this->teams, static fn ($team) => $team->playerCount > 0);
    }

    /**
     * Sorts players by vest
     *
     * @return void
     */
    public function sortPlayers(): void {
        ksort($this->players);
    }
}
