<?php

declare(strict_types=1);

namespace App\DataObjects\Highlights;

use App\Game\Application\View\PlayerView;

/**
 * The player of a trophy highlight as it is stored: what its texts name, not the game's model, so a stored highlight is
 * readable whatever becomes of the game models.
 */
final readonly class HighlightPlayer
{
    public function __construct(
        public int             $vest,
        public string          $name,
        public ?HighlightPlayer $favouriteTarget = null,
        public ?HighlightPlayer $favouriteTargetOf = null,
    ) {
    }

    /** With the other players a trophy of this player may name */
    public static function of(PlayerView $player): self {
        $target = $player->favouriteTarget;
        $targetOf = $player->favouriteTargetOf;
        return new self(
            $player->vest,
            $player->name,
            $target === null ? null : new self($target->vest, $target->name),
            $targetOf === null ? null : new self($targetOf->vest, $targetOf->name),
        );
    }

    /**
     * Of a highlight stored with a legacy player model whose class is gone: what can be read of the object. As in
     * {@see self::of()}, the players it names are read without the ones they name: two who are each other's favourite
     * point at each other.
     */
    public static function fromStored(object $player): ?self {
        $values = (array) $player;
        $named = static function (mixed $value): ?self {
            if ( ! is_object($value)) {
                return null;
            }
            $values = (array) $value;
            return self::fromValues($values['vest'] ?? null, $values['name'] ?? null);
        };
        return self::fromValues(
            $values['vest'] ?? null,
            $values['name'] ?? null,
            $named($values['favouriteTarget'] ?? null),
            $named($values['favouriteTargetOf'] ?? null),
        );
    }

    private static function fromValues(mixed $vest, mixed $name, ?self $target = null, ?self $targetOf = null): ?self {
        return is_int($vest) && is_string($name) ? new self($vest, $name, $target, $targetOf) : null;
    }
}
