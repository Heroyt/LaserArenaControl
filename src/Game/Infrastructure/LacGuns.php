<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\GameModels\Vest;
use App\GameModels\VestType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Skill\GunNumbers;

/**
 * Which vest numbers are guns, from the vests of the arena as they are set now (their players take the gun penalty of the
 * skill). Read through the model, whose cache a change of the vests clears.
 */
final readonly class LacGuns implements GunNumbers
{
    public function isGun(System $system, ?int $arenaId, int $number): bool {
        foreach (Vest::getForSystem($system->value) as $vest) {
            if ($vest->type === VestType::GUN && (int) $vest->vestNum === $number) {
                return true;
            }
        }

        return false;
    }
}
