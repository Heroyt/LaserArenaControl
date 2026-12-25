<?php

declare(strict_types=1);

namespace App\DataObjects\NewGame;

class PlayerLoadData
{
    public string $name = '';
    public int | string $vest = '';
    public bool $vip = false;
    public int | string | null $teamNum = null;
    public int | string | null $color = null;
    public string $code = '';

    // The fields below have no default: a game that was sent without one is listed without it too.

    /** Stars. */
    public int | string | null $skill;
    public ?bool $birthday;
    /** What the stars are scaled from, when that is not the stars themselves. */
    public int | string | null $rating;
}
