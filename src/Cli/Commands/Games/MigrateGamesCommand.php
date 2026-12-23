<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Infrastructure\LegacyModeMappingFile;
use InvalidArgumentException;
use JsonException;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\DeathOwnTable;
use Lsr\LgDomain\Migration\MigrationReport;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Run by hand only: never by the installer or the scheduler.
 */
class MigrateGamesCommand extends Command
{
    private const int SHOWN_ISSUES = 20;

    public function __construct(
        private readonly GameMigration $migration,
        private readonly LockFactory   $lockFactory,
    ) {
        parent::__construct();
    }

    public static function getDefaultName(): ?string {
        return 'games:migrate';
    }

    public static function getDefaultDescription(): ?string {
        return 'Migrate the legacy games into the unified game tables. Without --write nothing is stored.';
    }

    protected function configure(): void {
        $this->addOption('write', null, InputOption::VALUE_NONE, 'Store the games. Needs --mode-mapping.');
        $this->addOption('mode-mapping', null, InputOption::VALUE_REQUIRED, 'The approved mapping of the legacy modes (JSON).');
        $this->addOption('delta', null, InputOption::VALUE_NONE, 'Also update migrated games imported again, regrouped or sent since.');
        $this->addOption('refresh', null, InputOption::VALUE_NONE, 'Read every legacy game again, for example after the mapping changed.');
        $this->addOption('verify', null, InputOption::VALUE_NONE, 'Compare the legacy games with the migrated ones. Stores nothing.');
        $this->addOption('system', null, InputOption::VALUE_REQUIRED, 'evo5, evo6 or all', 'all');
        $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Games per transaction', '500');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many new games of each system.');
        $this->addOption('death-own', null, InputOption::VALUE_REQUIRED, 'Table of the deathOwn values the legacy rows lost (JSON).');
        $this->setHelp(
            <<<'HELP'
            Without options: a dry run over the games not migrated yet. It reads and maps them and reports what would
            be left out, and stores nothing.

            With <info>--write</info> the games are stored, batch by batch in transactions: a stopped run continues
            after its last batch, a repeated run adds only new games. The legacy tables are never changed.
            <info>--delta</info> first updates the migrated games imported again, regrouped or sent since. Other
            changes of a migrated game (recalculated scores) need <info>--refresh</info>. Give every run that writes
            the same mapping and death-own files.
            HELP,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            [$options, $systems, $limit] = $this->options($input);
        } catch (InvalidArgumentException | JsonException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::INVALID;
        }

        $lock = $this->lockFactory->createLock('games-migrate', 86400);
        if ($options->write && ! $lock->acquire()) {
            $output->writeln('<error>Another migration is writing.</error>');
            return self::FAILURE;
        }
        try {
            if ($input->getOption('verify')) {
                return $this->verify($systems, $options, $output);
            }
            $output->writeln($options->write ? 'Migrating.' : 'Dry run: nothing is stored.');
            foreach ($systems as $system) {
                if ($input->getOption('refresh')) {
                    $ids = $this->migration->legacyGames($system);
                    $this->report($system, 'refresh', $this->migration->refresh($system, $options, $ids), $output);
                    continue;
                }
                if ($input->getOption('delta')) {
                    $ids = $this->migration->changedGames($system);
                    $this->report($system, 'changed', $this->migration->refresh($system, $options, $ids), $output);
                }
                $this->report($system, 'new', $this->migration->backfill($system, $options, $limit), $output);
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{GameMigrationOptions, list<System>, int|null}
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    private function options(InputInterface $input): array {
        $write = (bool) $input->getOption('write');
        $modes = array_filter(['--delta' => $input->getOption('delta'), '--refresh' => $input->getOption('refresh')]);
        if ($input->getOption('verify') && ($write || $modes !== [])) {
            throw new InvalidArgumentException('--verify only reads: do not combine it with --write, --delta or --refresh.');
        }
        if (count($modes) > 1) {
            throw new InvalidArgumentException('--refresh reads every game: do not combine it with --delta.');
        }

        $mappingFile = $input->getOption('mode-mapping');
        if ($write && ! is_string($mappingFile)) {
            throw new InvalidArgumentException('Writing needs the approved mode mapping: --mode-mapping=file.json.');
        }
        $mapping = is_string($mappingFile) ? LegacyModeMappingFile::load($mappingFile) : new NoLegacyModeMapping();

        $deathOwn = null;
        $deathOwnFile = $input->getOption('death-own');
        if (is_string($deathOwnFile)) {
            $json = is_file($deathOwnFile) ? file_get_contents($deathOwnFile) : false;
            if ($json === false) {
                throw new InvalidArgumentException('Cannot read the death-own table ' . $deathOwnFile);
            }
            $deathOwn = DeathOwnTable::fromArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        }

        $system = $input->getOption('system');
        $systems = match ($system) {
            'all'   => [System::Evo5, System::Evo6],
            'evo5'  => [System::Evo5],
            'evo6'  => [System::Evo6],
            default => throw new InvalidArgumentException('--system is evo5, evo6 or all.'),
        };

        $batch = filter_var($input->getOption('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limit = $input->getOption('limit');
        if ($limit !== null) {
            if ($input->getOption('verify') || $input->getOption('refresh')) {
                throw new InvalidArgumentException('--limit is for new games only.');
            }
            $limit = filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        }
        if ($batch === false || $limit === false) {
            throw new InvalidArgumentException('--batch and --limit are positive numbers.');
        }

        return [new GameMigrationOptions($mapping, $deathOwn, $write, $batch), $systems, $limit];
    }

    private function report(System $system, string $games, MigrationReport $report, OutputInterface $output): void {
        $output->writeln(
            sprintf(
                '%s %s games: read %d, inserted %d, updated %d, left out %d %s',
                $system->value,
                $games,
                $report->read,
                $report->inserted,
                $report->updated,
                count($report->anomalies),
                json_encode($report->anomalyCounts()),
            ),
        );
        foreach (array_slice($report->anomalies, 0, self::SHOWN_ISSUES) as $anomaly) {
            $output->writeln('  ' . $anomaly->getMessage());
        }
        if ($report->notes !== []) {
            $output->writeln('  Migrated with notes: ' . json_encode($report->noteCounts()));
        }
        if ($report->deathOwnRepaired > 0 || $report->deathOwnUnknown > 0) {
            $output->writeln(
                sprintf('  deathOwn: %d from the table, %d unknown', $report->deathOwnRepaired, $report->deathOwnUnknown),
            );
        }
    }

    /**
     * @param list<System> $systems
     */
    private function verify(array $systems, GameMigrationOptions $options, OutputInterface $output): int {
        $clean = true;
        foreach ($systems as $system) {
            $report = $this->migration->verify($system, $options);
            $clean = $clean && $report->isClean();
            $output->writeln(
                sprintf(
                    '%s: checked %d, match %d, mismatches %d, missing %d, anomalies %d, deviations %s, NULLs %s, legacy row gone %d',
                    $system->value,
                    $report->checked,
                    $report->matching,
                    count($report->mismatches),
                    count($report->missing),
                    $report->anomalies,
                    json_encode($report->deviations),
                    json_encode($report->nulls),
                    $this->migration->orphans($system),
                ),
            );
            foreach (array_slice($report->mismatches, 0, self::SHOWN_ISSUES) as $mismatch) {
                $output->writeln(
                    '  game ' . $mismatch['legacyId'] . ': '
                    . implode(', ', array_map(static fn ($difference): string => $difference->path, array_slice($mismatch['differences'], 0, 5))),
                );
            }
        }

        return $clean ? self::SUCCESS : self::FAILURE;
    }
}
