<?php

declare(strict_types=1);

namespace App\Services\LaserLiga\Outbox;

/**
 * What LAC sends to LaserLiga. The entity of a row is the game code, or {@see OutboxKind::ALL} for the
 * kinds that are sent as a whole.
 */
enum OutboxKind: string
{
    public const string ALL = 'all';

    case GAME = 'game';
    case MUSIC = 'music';
    case VESTS = 'vests';
}
