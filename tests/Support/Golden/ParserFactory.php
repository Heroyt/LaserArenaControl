<?php

declare(strict_types=1);

namespace Tests\Support\Golden;

use App\Tools\ResultParsing\Evo5\ResultsParser as Evo5ResultsParser;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use Lsr\LaserLiga\PlayerProviderInterface;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Lg\Results\Interface\GameModeProviderInterface;
use Tests\Mocks\NoDbGameGroup;
use Tests\Mocks\NoDbMusicMode;
use Tests\Mocks\NoDbPlayer;
use Tests\Support\Golden\Model\Evo5\Game as Evo5Game;
use Tests\Support\Golden\Model\Evo6\Game as Evo6Game;

/**
 * The application result parsers without any database access: the metadata lookups (music, group, user) are replaced
 * by empty ones, the game mode lookup by the given provider.
 */
final class ParserFactory
{
    /**
     * @param  'evo5'|'evo6'|string  $system  Anything but "evo6" selects the EVO-5 parser
     * @return AbstractResultsParser<*>
     */
    public static function create(
        string                     $system,
        GameModeProviderInterface  $gameModeProvider,
        ?PlayerProviderInterface   $playerProvider = null,
    ): AbstractResultsParser {
        $playerProvider ??= new NullPlayerProvider();
        return match ($system) {
            'evo6'  => new class ($playerProvider, $gameModeProvider, Evo6Game::class) extends Evo6ResultsParser {
                public const string MUSIC_CLASS = NoDbMusicMode::class;
                public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
                public const string USER_CLASS = NoDbPlayer::class;
            },
            default => new class ($playerProvider, $gameModeProvider, Evo5Game::class) extends Evo5ResultsParser {
                public const string MUSIC_CLASS = NoDbMusicMode::class;
                public const string GAME_GROUP_CLASS = NoDbGameGroup::class;
                public const string USER_CLASS = NoDbPlayer::class;
            },
        };
    }
}
