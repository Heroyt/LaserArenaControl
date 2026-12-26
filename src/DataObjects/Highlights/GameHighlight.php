<?php

declare(strict_types=1);

namespace App\DataObjects\Highlights;

use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use JsonSerializable;
use OpenApi\Attributes as OA;

#[OA\Schema(properties: [new OA\Property(property: 'description', type: 'string')])]
class GameHighlight implements JsonSerializable
{
    public const int VERY_HIGH_RARITY = 100;
    public const int HIGH_RARITY = 90;
    public const int MEDIUM_RARITY = 50;
    public const int LOW_RARITY = 10;

    /**
     * @param  GameHighlightType  $type
     * @param  string  $value
     * @param  int  $rarityScore  Score that indicates the importance of this highlight (for sorting) - higher
     *                                       value = more important/interesting highlight
     */
    public function __construct(
        #[OA\Property]
        public readonly GameHighlightType $type,
        #[OA\Property]
        public string                     $value,
        #[OA\Property]
        public int                        $rarityScore = self::LOW_RARITY,
    ) {
    }

    /**
     * @param  array{type:string,score:int,value:string,description:string}  $data
     * @return static|null Null when the data name nothing of this game
     * @phpstan-ignore missingType.generics
     */
    public static function fromJson(array $data, Game|GameView $game): ?static {
        /** @phpstan-ignore new.static */
        return new static(
            GameHighlightType::from($data['type']),
            $data['value'],
            $data['score'],
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array {
        return [
            'type'        => $this->type,
            'score'       => $this->rarityScore,
            'value'       => $this->value,
            'description' => $this->getDescription(),
        ];
    }

    public function getDescription(): string {
        return $this->value;
    }
}
