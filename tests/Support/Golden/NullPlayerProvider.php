<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use LogicException;
use Lsr\LaserLiga\DataObjects\LigaPlayer\LigaPlayerData;
use Lsr\LaserLiga\PlayerInterface;
use Lsr\LaserLiga\PlayerProviderInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * LaserLiga player lookup that knows nobody: the result files never get a linked user (no network, no database).
 */
final class NullPlayerProvider implements PlayerProviderInterface
{
    /**
     * @return array<never>
     */
    public function findPlayersLocal(string $search, bool $includeMail = true): array {
        return [];
    }

    public function findPlayersPublic(string $search, bool $noSave = false): ?array {
        return null;
    }

    public function getPlayersFromResponse(ResponseInterface $response, bool $noSave = false): ?array {
        return null;
    }

    public function getPlayerObjectFromData(LigaPlayerData $data, bool $noSave = false): PlayerInterface {
        throw new LogicException('The golden-file harness has no LaserLiga players.');
    }

    public function findPublicPlayerByCode(string $code, bool $noSave = false): ?PlayerInterface {
        return null;
    }

    public function findAllPublicPlayers(bool $noSave = false): ?array {
        return null;
    }

    public function findAllPublicPlayersByCodes(array $codes, bool $noSave = false): ?array {
        return null;
    }

    public function findAllPublicPlayersByOldCode(string $code, bool $noSave = false): ?array {
        return null;
    }
}
