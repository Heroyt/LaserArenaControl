<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Cli\Colors;
use App\Cli\Enums\ForegroundColors;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\Services\GameSaver;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class RecalculateSkillsGameCommand extends Command
{
    public function __construct(private readonly UnifiedGamesSwitch $unifiedGames) {
        parent::__construct('regression:skills');
    }

    public static function getDefaultName(): ?string {
        return 'regression:skills';
    }

    public static function getDefaultDescription(): ?string {
        return 'Recalculate game skills.';
    }

    protected function configure(): void {
        $this->addArgument('offset', InputArgument::OPTIONAL, 'Games DB offset', 0);
        $this->addArgument('limit', InputArgument::OPTIONAL, 'Games DB limit', 200);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        // It reads and saves the legacy games, which nothing shows once the switch is on
        if ($this->unifiedGames->enabled) {
            $output->writeln(
                '<error>Skills cannot be recalculated with LAC_UNIFIED_GAMES on yet: this command works with the legacy game tables only. Nothing was changed.</error>',
            );
            return self::FAILURE;
        }

        $limit = (int) $input->getArgument('limit');
        $offset = (int) $input->getArgument('offset');

        $games = GameFactory::queryGames(true)
            ->orderBy('start')
            ->desc()
            ->offset($offset)
            ->limit($limit)
            ->fetchIterator();

        foreach ($games as $row) {
            $game = GameFactory::getByCode($row->code);
            if ( ! isset($game)) {
                continue;
            }
            assert($game->isFinished());
            $output->writeln(sprintf('Calculating game %s (%s)', $game->start->format('d.m.Y H:i'), $game->code));
            $game->calculateSkills();
            if ( ! GameSaver::save($game)) {
                $output->writeln(
                    Colors::color(ForegroundColors::RED) . 'Failed to save game into DB' . Colors::reset(),
                );
            }
            unset($game);
        }

        $output->writeln(
            Colors::color(ForegroundColors::GREEN) . 'Done' . Colors::reset(),
        );
        return self::SUCCESS;
    }
}
