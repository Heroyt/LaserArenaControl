<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\GameMigrationResult;
use App\Game\Infrastructure\LegacyGamesWithoutSecondCopies;
use App\Game\Infrastructure\LegacyModeMappingFile;
use App\Game\Infrastructure\MigrationLock;
use App\Game\Infrastructure\MigrationLockLost;
use App\Game\Infrastructure\MigrationStopped;
use App\Game\Infrastructure\ReadOnlyRun;
use InvalidArgumentException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\DeathOwnTable;
use Lsr\LgDomain\Migration\LegacyAnomaly;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\LgDomain\Migration\Verify\LegacyKey;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Run by hand only: never by the installer or the scheduler.
 */
class MigrateGamesCommand extends Command implements SignalableCommandInterface
{
    private const int SHOWN_ISSUES = 20;

    /** Exit code of a run that did not finish; {@see self::FAILURE} is one that did, with games left out or different */
    private const int ABORTED = 2;

    private bool $stopRequested = false;

    public function __construct(
        private readonly GameMigration $migration,
        private readonly MigrationLock $lock,
        private readonly ReadOnlyRun   $readOnly,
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
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many games not migrated yet, of each system.');
        $this->addOption('death-own', null, InputOption::VALUE_REQUIRED, 'Table of the deathOwn values the legacy rows lost (JSON).');
        $this->addOption('take-over', null, InputOption::VALUE_NONE, 'Write although another run holds the lock, for example one that was killed.');
        $this->setHelp(
            <<<'HELP'
            Without options: a dry run over the games not migrated yet. It reads and maps them and reports what would
            be left out, and stores nothing: it, and <info>--verify</info>, run on a read-only database connection.

            With <info>--write</info> the games are stored, batch by batch in transactions: a stopped run continues
            after its last batch, a repeated run adds the new games and reads again the ones left out before. The legacy
            tables are never changed. <info>--delta</info> first updates the migrated games imported again, regrouped or
            sent since. It does not see every change of an old game (recalculated scores, edits, a forced import that keeps
            the time of the file need <info>--refresh</info>) and never removes a deleted one (<info>--verify</info> lists
            those as gone): at the cutover, empty the unified game tables and migrate everything again. Once something
            else changes the migrated games, <info>--delta</info> and <info>--refresh</info> write over those changes
            (only roster links are kept).

            Of a game stored twice (same start, same players with the same results) one copy is migrated: the one
            migrated already, else the one sent to LaserLiga, else the older one. The others are left out, counted and
            listed; they are no reason for exit code 1.

            The migrated copy takes over what it lacks and another copy has: the account of a player, the group, music,
            mode, table, photo code and tournament links. Where both have a value and they differ, the migrated copy's
            stays. Both are counted and listed. Values are taken over when the migrated copy is read: by a run over games
            not migrated yet, or by <info>--refresh</info>.

            Exit code: <info>0</info> everything moved (a dry run: nothing would be left out) or, with <info>--verify</info>,
            matched; <info>1</info> finished, but games were left out, are not migrated (<info>--limit</info> too), differ or
            are gone; <info>2</info> aborted (wrong options, another run holds the lock, stopped, or an error). Any other
            code is an abort too.

            Each list shows its first 20 entries; <info>-v</info> shows all of them. Give every run that writes, and <info>--verify</info>, the same mapping and
            death-own files.

            Only one run writes at a time. The lock of a killed run expires in two minutes; <info>--take-over</info>
            takes it at once.
            HELP,
        );
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array {
        return defined('SIGINT') ? [SIGINT, SIGTERM, SIGHUP] : [];
    }

    /** The first signal stops before the next game, a second one at once; both release the lock. */
    public function handleSignal(int $signal, int | false $previousExitCode = 0): int | false {
        if ($this->stopRequested) {
            $this->lock->release();
            return 128 + $signal;
        }
        $this->stopRequested = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            [$options, $systems, $limit] = $this->options($input);
        } catch (InvalidArgumentException | JsonException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::ABORTED;
        }

        try {
            if ($options->write && ! $this->lock->acquire((bool) $input->getOption('take-over'))) {
                $output->writeln('<error>Another migration is writing: ' . $this->lock->holder() . '</error>');
                $output->writeln('If that process is not running any more, run again with --take-over.');
                return self::ABORTED;
            }
            if ($input->getOption('verify')) {
                return ($this->readOnly)(
                    fn (Connection $db): int => $this->verify($this->migration->on($db), $systems, $options, $output),
                );
            }
            if ($options->write) {
                $output->writeln('Migrating.');
                return $this->migrate($this->migration, $input, $systems, $options, $limit, $output);
            }
            $output->writeln('Dry run: nothing is stored.');

            return ($this->readOnly)(
                fn (Connection $db): int => $this->migrate($this->migration->on($db), $input, $systems, $options, $limit, $output),
            );
        } catch (MigrationLockLost $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            $output->writeln('<comment>The batch in progress was not stored.</comment>');
            return self::ABORTED;
        } catch (MigrationStopped) {
            $output->writeln('<comment>Stopped. The batch in progress was not stored; run again to continue.</comment>');
            return self::ABORTED;
        } catch (Throwable $e) {
            $output->writeln('<error>Aborted: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            if ($output->isVerbose()) {
                $output->writeln(OutputFormatter::escape((string) $e));
            }
            return self::ABORTED;
        } finally {
            $this->stopRequested = false;
            $this->lock->release();
        }
    }

    /**
     * @param list<System> $systems
     */
    private function migrate(
        GameMigration        $migration,
        InputInterface       $input,
        array                $systems,
        GameMigrationOptions $options,
        ?int                 $limit,
        OutputInterface      $output,
    ): int {
        $complete = true;
        foreach ($systems as $system) {
            $leftOut = 0;
            $source = $migration->source($system);
            $this->listSecondCopies($source, $output);
            if ($input->getOption('refresh')) {
                $result = $migration->refresh($source, $options, $migration->legacyGames($system));
                $leftOut += $this->report($system, 'refresh', $result, $output);
            } else {
                if ($input->getOption('delta')) {
                    $changed = $migration->refresh($source, $options, $migration->changedGames($source));
                    $leftOut += $this->report($system, 'changed', $changed, $output);
                }
                $result = $migration->backfill($source, $options, $limit);
                $leftOut += $this->report($system, 'new', $result, $output);
            }
            // A dry run stores nothing: there the games it read do not count as left behind
            $complete = $leftOut === 0
                && ! $migration->unmigrated($source, $options->write ? 0 : $result->report->read)
                && $complete;
        }

        return $complete ? self::SUCCESS : self::FAILURE;
    }

    private function listSecondCopies(LegacyGamesWithoutSecondCopies $source, OutputInterface $output): void {
        if ($source->secondCopies === []) {
            return;
        }
        $output->writeln(
            sprintf('%s second copies of games stored twice, left out: %d', $source->system->value, count($source->secondCopies)),
        );
        foreach ($this->shown(array_values($source->secondCopies), $output) as $copy) {
            $output->writeln(
                sprintf(
                    '  game %d (%s), a second copy of game %d (%s)%s',
                    $copy->id,
                    $copy->code,
                    $copy->keptId,
                    $copy->keptCode,
                    $copy->sent ? ', sent to LaserLiga too' : '',
                ),
            );
        }
        $lists = [
            'values taken over from second copies'          => $source->takenOver,
            'values in which copies differ (kept one wins)' => $source->conflicts,
        ];
        foreach ($lists as $title => $lines) {
            $output->writeln(sprintf('%s %s: %d', $source->system->value, $title, count($lines)));
            foreach ($this->shown($lines, $output) as $line) {
                $output->writeln('  ' . $line);
            }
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
        if ($input->getOption('verify') && ! is_string($mappingFile)) {
            throw new InvalidArgumentException('--verify needs the mode mapping the games were written with: --mode-mapping=file.json.');
        }
        if ($input->getOption('take-over') && ! $write) {
            throw new InvalidArgumentException('--take-over is for runs that write.');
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

        $heartbeat = function (): void {
            if ($this->stopRequested) {
                throw new MigrationStopped('Stopped by a signal.');
            }
            $this->lock->renew();
        };

        return [new GameMigrationOptions($mapping, $deathOwn, $write, $batch, $heartbeat), $systems, $limit];
    }

    /**
     * @return int Games left out
     */
    private function report(System $system, string $games, GameMigrationResult $result, OutputInterface $output): int {
        $report = $result->report;
        $output->writeln(
            sprintf(
                '%s %s games: read %d, inserted %d, updated %d, left out %d %s',
                $system->value,
                $games,
                $report->read,
                $report->inserted,
                $report->updated,
                count($report->anomalies) + count($result->unstorable),
                json_encode(
                    $report->anomalyCounts()
                    + ($result->unstorable === [] ? [] : ['unstorable' => count($result->unstorable)]),
                ),
            ),
        );
        $leftOut = [
            ...array_map(static fn (LegacyAnomaly $anomaly): string => $anomaly->getMessage(), $report->anomalies),
            ...$result->unstorable,
        ];
        foreach ($this->shown($leftOut, $output) as $message) {
            $output->writeln('  ' . $message);
        }
        if ($report->notes !== []) {
            $output->writeln('  Migrated with notes: ' . json_encode($report->noteCounts()));
        }
        if ($report->deathOwnRepaired > 0 || $report->deathOwnUnknown > 0) {
            $output->writeln(
                sprintf('  deathOwn: %d from the table, %d unknown', $report->deathOwnRepaired, $report->deathOwnUnknown),
            );
        }

        return count($leftOut);
    }

    /**
     * @param list<System> $systems
     */
    private function verify(GameMigration $migration, array $systems, GameMigrationOptions $options, OutputInterface $output): int {
        $clean = true;
        foreach ($systems as $system) {
            $source = $migration->source($system);
            [$report, $snapshots, $numbers] = $migration->verify($source, $options);
            // Anomalies are no differences, but they are games that did not move
            $clean = $clean && $report->isClean() && $report->anomalies === 0 && $snapshots === [] && $numbers === [];
            $output->writeln(
                sprintf(
                    '%s: checked %d, match %d, mismatches %d, missing %d, gone %d, snapshots differing %d, mode numbers differing %d, anomalies %d, second copies left out %d, deviations %s, NULLs %s',
                    $system->value,
                    $report->checked,
                    $report->matching,
                    count($report->mismatches),
                    count($report->missing),
                    count($report->gone),
                    count($snapshots),
                    count($numbers),
                    $report->anomalies,
                    count($source->secondCopies),
                    json_encode($report->deviations),
                    json_encode($report->nulls),
                ),
            );
            foreach ($this->shown($report->mismatches, $output) as $mismatch) {
                $output->writeln(
                    '  game ' . $mismatch['legacyId'] . ': '
                    . implode(', ', array_map(static fn ($difference): string => $difference->path, array_slice($mismatch['differences'], 0, 5))),
                );
            }
            if ($report->missing !== []) {
                $output->writeln(
                    '  missing games: ' . implode(', ', $this->shown(
                        array_map(static fn (LegacyKey $key): int => $key->legacyId, $report->missing),
                        $output,
                    )),
                );
            }
            if ($report->gone !== []) {
                $output->writeln(
                    '  gone from the legacy tables: ' . implode(', ', $this->shown(
                        array_map(static fn (LegacyKey $key): int => $key->legacyId, $report->gone),
                        $output,
                    )),
                );
            }
            if ($snapshots !== []) {
                $output->writeln('  snapshots differ: ' . implode(', ', $this->shown($snapshots, $output)));
            }
            if ($numbers !== []) {
                $output->writeln('  mode numbers differ: ' . implode(', ', $this->shown($numbers, $output)));
            }
        }

        // The data's own gap, not a difference of the migration: it changes no exit code
        $matches = $migration->matchesWithoutGame();
        if ($matches !== []) {
            $output->writeln(sprintf('tournament matches whose game is not stored: %d', count($matches)));
            $output->writeln('  matches: ' . implode(', ', $this->shown($matches, $output)));
        }

        return $clean ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The first entries of a list, all of them with -v; says how many are not shown.
     *
     * @template T
     * @param list<T> $entries
     *
     * @return list<T>
     */
    private function shown(array $entries, OutputInterface $output): array {
        if ($output->isVerbose() || count($entries) <= self::SHOWN_ISSUES) {
            return $entries;
        }
        $output->writeln(sprintf('  (%d of %d shown; -v shows all)', self::SHOWN_ISSUES, count($entries)));

        return array_slice($entries, 0, self::SHOWN_ISSUES);
    }
}
