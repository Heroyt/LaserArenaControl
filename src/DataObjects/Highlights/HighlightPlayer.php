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
     * Of a highlight stored with a legacy player model whose class is gone: what can be read of the object.
     */
    public static function fromStored(object $player): ?self {
        $values = (array) $player;
        if ( ! is_int($values['vest'] ?? null) || ! is_string($values['name'] ?? null)) {
            return null;
        }
        $other = static fn (mixed $value): ?self => is_object($value) ? self::fromStored($value) : null;
        return new self(
            $values['vest'],
            $values['name'],
            $other($values['favouriteTarget'] ?? null),
            $other($values['favouriteTargetOf'] ?? null),
        );
    }
}
