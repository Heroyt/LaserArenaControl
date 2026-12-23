<?php

declare(strict_types=1);

namespace App\Models;

use App\GameModels\Game\GameModes\AbstractMode;
use JsonSerializable;

class GameModeVariationValue implements JsonSerializable
{
    public function __construct(
        public GameModeVariation $variation,
        public AbstractMode      $mode,
        public string            $value,
        public string            $suffix,
        public int               $order = 0,
    ) {
    }

    /**
     * Without the mode: the mode holds its variations, so it would never end ("Recursion detected").
     *
     * @return array{variation: GameModeVariation, value: string, suffix: string, order: int}
     */
    public function jsonSerialize(): array {
        return ['variation' => $this->variation, 'value' => $this->value, 'suffix' => $this->suffix, 'order' => $this->order];
    }
}
