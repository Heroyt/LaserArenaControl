<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Competition\Dto\ApiTeam;
use App\Competition\Dto\ApiTournament;
use App\Competition\Services\TournamentProvider;
use Lsr\Lg\Results\Enums\GameModeType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;

/**
 * The tournament synchronization reads `/api/tournament` and `/api/tournament/{id}/teams` of LaserLiga. Production
 * LaserLiga (`master`) serializes its models there, the new one (`next`, LaserLiga#53) its `Api*` data objects: both
 * shapes have to deserialize into the DTOs of {@see TournamentProvider::sync()}.
 */
final class LaserLigaTournamentApiShapeTest extends TestCase
{
    private const string TOURNAMENT = <<<'JSON'
        {
          "id": 12, "name": "Cup", "image": "https://laserliga.cz/upload/cup.png", "description": null,
          "format": "TEAM", "teamSize": 4, "teamsInGame": 2, "subCount": 1, "active": true,
          "league": {"id": 3, "name": "League", "image": null, "description": "About"},
          "points": {"win": 3, "draw": 1, "loss": 0, "second": 2, "third": 1, "other": []},
          "start": "2027-01-10T10:00:00+01:00", "end": null
        }
        JSON;

    private const string NEW_TEAM = <<<'JSON'
        {
          "id": 5, "name": "Team", "image": null, "hash": "abc",
          "players": [{
            "id": 9, "nickname": "Nick", "name": null, "surname": null, "captain": true, "sub": false,
            "email": null, "phone": null, "skill": "ADVANCED", "birthYear": 1990, "image": null,
            "user": {
              "id": 77, "nickname": "Nick", "code": "ABC-123", "arena": null, "email": "nick@example.com",
              "birthday": null, "stats": {"rank": 100, "gamesPlayed": 5, "arenasPlayed": 1},
              "connections": [{"type": "rfid", "identifier": "04AABBCC"}], "codeHistory": ["OLD-1"]
            }
          }]
        }
        JSON;

    private const string PRODUCTION_TEAM = <<<'JSON'
        {
          "id": 5, "name": "Team", "image": null, "hash": "abc",
          "createdAt": "2026-12-01T10:00:00+01:00", "updatedAt": null,
          "players": [{
            "id": 9, "nickname": "Nick", "name": "N", "surname": "K", "phone": null, "email": null,
            "parentEmail": null, "parentPhone": null, "birthYear": null, "image": null, "captain": false,
            "sub": false, "skill": "BEGINNER", "user": null,
            "createdAt": "2026-12-01T10:00:00+01:00", "updatedAt": null
          }]
        }
        JSON;

    #[Test]
    public function a_tournament_of_the_new_api_deserializes(): void {
        $tournament = GoldenFixtures::serializer()->deserialize(self::TOURNAMENT, ApiTournament::class, 'json');

        self::assertSame(12, $tournament->id);
        self::assertSame(GameModeType::TEAM, $tournament->format);
        self::assertSame(3, $tournament->points->win);
        self::assertSame(3, $tournament->league?->id);
        self::assertSame('2027-01-10', $tournament->start->format('Y-m-d'));
    }

    #[Test]
    public function a_team_with_the_new_player_objects_deserializes(): void {
        $team = GoldenFixtures::serializer()->deserialize(self::NEW_TEAM, ApiTeam::class, 'json');

        self::assertCount(1, $team->players);
        $player = $team->players[0];
        self::assertTrue($player->captain);
        self::assertSame(77, $player->user?->id);
        self::assertSame(100, $player->user->stats->rank);
        self::assertSame('04AABBCC', $player->user->connections[0]->identifier);
        self::assertSame(['OLD-1'], $player->user->codeHistory);
    }

    #[Test]
    public function a_team_of_the_production_api_still_deserializes(): void {
        $team = GoldenFixtures::serializer()->deserialize(self::PRODUCTION_TEAM, ApiTeam::class, 'json');

        self::assertSame(5, $team->id);
        self::assertCount(1, $team->players);
        self::assertNull($team->players[0]->user);
    }
}
