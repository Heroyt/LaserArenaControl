<?php

declare(strict_types=1);

namespace App\DataObjects\Highlights;

use App\Game\Application\View\GameView;
use App\Game\Application\View\PlayerView;
use App\GameModels\Game\Game;
use App\GameModels\Game\Player;
use App\GameModels\Game\PlayerTrophy;
use App\Helpers\Gender;
use App\Services\GenderService;
use App\Services\NameInflectionService;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use RuntimeException;
use Throwable;

class TrophyHighlight extends GameHighlight
{
    /**
     * A legacy player model, or what is stored of a player of the unified tables
     *
     * @phpstan-ignore missingType.generics
     */
    public readonly Player|HighlightPlayer $player;

    /** @phpstan-ignore missingType.generics */
    public function __construct(
        string                            $value,
        Player|PlayerView|HighlightPlayer $player,
        int                               $rarityScore = GameHighlight::LOW_RARITY,
    ) {
        $this->player = $player instanceof PlayerView ? HighlightPlayer::of($player) : $player;
        parent::__construct(GameHighlightType::TROPHY, $value, $rarityScore);
    }

    /**
     * Also reads a highlight stored with a legacy player model after its class is gone.
     *
     * @param array<string,mixed> $data
     */
    public function __unserialize(array $data): void {
        $player = $data['player'];
        if ( ! $player instanceof Player && ! $player instanceof HighlightPlayer) {
            assert(is_object($player));
            $player = HighlightPlayer::fromStored($player) ?? throw new RuntimeException('The highlight has no player.');
        }
        $this->player = $player;
        /** @var array{type:GameHighlightType,value:string,rarityScore:int} $data */
        $this->type = $data['type'];
        $this->value = $data['value'];
        $this->rarityScore = $data['rarityScore'];
    }

    /**
     * @param  array{type:string,score:int,value:string,description:string,player:array{vest:int|string,name:string}}  $data
     * @return static|null Null for a player the game does not have: the trophy says nothing about it
     * @phpstan-ignore missingType.generics
     */
    public static function fromJson(array $data, Game|GameView $game): ?static {
        $player = $game->getVestPlayer($data['player']['vest']);
        /** @phpstan-ignore new.static */
        return $player === null ? null : new static(
            $data['value'],
            $player,
            $data['score'],
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array {
        $data = parent::jsonSerialize();
        $data['player'] = ['vest' => $this->player->vest, 'name' => $this->player->name];
        return $data;
    }

    /**
     * @return string
     * @throws ModelNotFoundException
     * @throws ValidationException
     * @throws DirectoryCreationException
     * @throws Throwable
     */
    public function getDescription(): string {
        $fields = PlayerTrophy::getFields();
        $name = $this->player->name;
        if ($this->value === 'favouriteTarget') {
            /** @phpstan-ignore nullsafe.neverNull */
            $name2 = $this->player->favouriteTarget?->name ?? '';
            $gender = GenderService::rankWord($name);
            return sprintf(
                lang(
                    match ($gender) {
                        Gender::MALE => '%s si zasedl na %s',
                        Gender::FEMALE => '%s si zasedla na %s',
                        Gender::OTHER => '%s si zasedlo na %s',
                    },
                    context: 'trophy',
                    domain: 'highlights',
                ),
                '@' . $name . '@',
                '@' . $name2 . '@<' . NameInflectionService::accusative($name2) . '>',
            );
        }
        if ($this->value === 'favouriteTargetOf') {
            /** @phpstan-ignore nullsafe.neverNull */
            $name2 = $this->player->favouriteTargetOf?->name ?? '';
            $gender = GenderService::rankWord($name);
            return sprintf(
                lang(
                    match ($gender) {
                        Gender::MALE => '%s byl pronásledovaný od %s',
                        Gender::FEMALE => '%s byla pronásledovaná od %s',
                        Gender::OTHER => '%s bylo pronásledováno od %s',
                    },
                    context: 'trophy',
                    domain: 'highlights',
                ),
                '@' . $name . '@',
                '@' . $name2 . '@<' . NameInflectionService::genitive($name2) . '>',
            );
        }
        return sprintf(
            lang(
                '%s získává trofej: %s',
                context: 'trophy',
                domain: 'highlights',
            ),
            '@' . $name . '@',
            ($fields[$this->value] ?? ['name' => lang('Hráč', context: 'bests', domain: 'results')])['name'],
        );
    }
}
