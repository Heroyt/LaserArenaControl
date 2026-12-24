<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Cron\ClearGroupsJob;
use App\Cron\CronJob;
use App\Cron\GamesSyncJob;
use App\Cron\LigaOutboxJob;
use App\Cron\LiveEventsCleanupJob;
use App\Cron\LogArchiveJob;
use App\Cron\PlayersSyncJob;
use App\Cron\ResultsImportJob;
use App\Cron\VestSyncJob;
use DateTimeImmutable;
use DateTimeZone;
use Lsr\Scheduler\SchedulerGroupRunnerInterface;
use Lsr\Scheduler\SchedulerJobContext;
use Lsr\Scheduler\SchedulerJobInterface;
use Lsr\Scheduler\SchedulerRunnerInterface;
use Nette\DI\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Tests\Support\Golden\GoldenFixtures;

/**
 * The replacement of `orisai/*` by `lsr/console` and `lsr/scheduler` (LAC-14) changes nothing the operator or the
 * deployment can see, except for the differences listed below.
 *
 * `tests/Fixtures/ConsoleParity` was dumped from the application before the replacement (see its README).
 */
final class ConsoleParityTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/ConsoleParity/';

    /** Symfony Console's own commands: they are not part of the fixture. */
    private const array SYMFONY_COMMANDS = ['_complete', 'completion', 'help', 'list'];

    /**
     * Gone with orisai: `scheduler:run` ran the due jobs once (called by cron every minute), `scheduler:run-job` ran
     * one job, `scheduler:worker` and `scheduler:list` / `scheduler:explain` managed and described the jobs,
     * `commands-debug` and `di:parameters` were orisai's own diagnostics.
     */
    private const array REMOVED_COMMANDS = [
        'commands-debug',
        'di:parameters',
        'scheduler:explain',
        'scheduler:list',
        'scheduler:run-job',
        'scheduler:worker',
    ];

    /**
     * New with lsr: its container and cache maintenance commands (`container:debug --parameters` shows what
     * `di:parameters` did) and the scheduler diagnostics. `scheduler:run` kept its name, but it is now the long-lived
     * scheduler process (RoadRunner supervises it), not a single pass. `games:migrate` is new with the unified schema
     * (LAC-36).
     */
    private const array ADDED_COMMANDS = [
        'config:cache:clean',
        'container:clean',
        'container:debug',
        'debug:scheduler',
        'games:migrate',
        'latte:cache:clean',
        'scheduler:run',
    ];

    /** The scheduled job ids and the services behind them. */
    private const array JOBS = [
        'gamesSync'     => GamesSyncJob::class,
        'vestSync'      => VestSyncJob::class,
        'liveEventsCleanup' => LiveEventsCleanupJob::class,
        'logArchive'    => LogArchiveJob::class,
        'playersSync'   => PlayersSyncJob::class,
        'ligaOutbox'    => LigaOutboxJob::class,
        'resultsImport' => ResultsImportJob::class,
        'clearGroups'   => ClearGroupsJob::class,
    ];

    /** Jobs orisai did not have, with a calendar schedule: kept live events are removed after their time. */
    private const array ADDED_JOBS = ['liveEventsCleanup' => true];

    /**
     * Jobs that run at an interval in seconds, unlike anything in the orisai schedule: the results scan replaced the
     * file watcher (LAC-24), the LaserLiga outbox is new (LAC-16).
     */
    private const array INTERVAL_JOBS = ['resultsImport' => 5, 'ligaOutbox' => 10];

    private Container $container;

    protected function setUp(): void {
        parent::setUp();
        GoldenFixtures::useApplicationContainer();
        $this->container = GoldenFixtures::applicationContainer();
    }

    #[Test]
    public function every_application_command_keeps_its_name_aliases_arguments_and_options(): void {
        $expected = $this->fixture('commands.json');
        $actual = array_filter(
            $this->listCommands(),
            static fn (array $command): bool => ! in_array(
                $command['name'],
                [...self::SYMFONY_COMMANDS, ...self::ADDED_COMMANDS],
                true,
            ),
        );

        self::assertSame($expected['application']['name'], $this->application()->getName());
        self::assertEquals($expected['commands'], array_values($actual));
    }

    #[Test]
    public function the_set_of_commands_differs_only_by_the_listed_changes(): void {
        $expected = array_column($this->fixture('commands.json')['commands'], 'name');
        $expected = [...$expected, ...self::SYMFONY_COMMANDS, ...self::ADDED_COMMANDS];
        $actual = array_column($this->listCommands(), 'name');

        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);

        foreach (self::REMOVED_COMMANDS as $name) {
            self::assertFalse($this->application()->has($name), $name . ' should be gone');
        }
    }

    #[Test]
    public function the_commands_start_sh_runs_exist_and_cache_clean_is_the_application_one(): void {
        foreach (['install', 'cache:clean', 'routes:cache:compile', 'translations:compile', 'regression:update', 'theme:generate'] as $name) {
            self::assertTrue($this->application()->has($name), $name);
        }

        $cacheClean = $this->application()->find('cache:clean');
        self::assertSame('Clean server cache', $cacheClean->getDescription());
        foreach (['d', 'm', 'i', 'c'] as $shortcut) {
            self::assertTrue($cacheClean->getDefinition()->hasShortcut($shortcut), 'cache:clean -' . $shortcut);
        }
    }

    #[Test]
    public function the_scheduled_jobs_have_the_same_schedules_timezone_and_run_times(): void {
        $expected = array_diff_key($this->fixture('schedule.json'), self::INTERVAL_JOBS);
        $tz = new DateTimeZone('Europe/Prague');

        $actual = [];
        foreach ($this->schedule()->getRecurringMessages() as $message) {
            $id = (string) $message->getProvider();
            if (isset(self::INTERVAL_JOBS[$id]) || isset(self::ADDED_JOBS[$id])) {
                continue;
            }
            $trigger = $message->getTrigger();
            $runs = [];
            foreach ($expected[(string) $message->getProvider()]['runs'] ?? [] as $from => $times) {
                $date = new DateTimeImmutable($from, $tz);
                $found = [];
                while (count($found) < count($times)) {
                    $date = $trigger->getNextRunDate($date)
                        ?? throw new RuntimeException('The trigger has no next run.');
                    $found[] = $date->setTimezone($tz)->format('Y-m-d\TH:i:sP');
                }
                $runs[$from] = $found;
            }
            $actual[(string) $message->getProvider()] = [
                'expression' => (string) $trigger,
                // orisai jobs without a timezone run in the application timezone
                'timezone'   => method_exists($trigger, 'getTimezone') ? $trigger->getTimezone() : null,
                'runs'       => $runs,
            ];
        }

        self::assertEquals($expected, $actual);
    }

    #[Test]
    public function the_interval_jobs_run_at_their_interval(): void {
        $intervals = [];
        foreach ($this->schedule()->getRecurringMessages() as $message) {
            $id = (string) $message->getProvider();
            if ( ! isset(self::INTERVAL_JOBS[$id])) {
                continue;
            }
            $first = $message->getTrigger()->getNextRunDate(new DateTimeImmutable('+1 minute'));
            self::assertNotNull($first);
            $second = $message->getTrigger()->getNextRunDate($first);
            self::assertNotNull($second);
            $intervals[$id] = $second->getTimestamp() - $first->getTimestamp();
        }

        self::assertEquals(self::INTERVAL_JOBS, $intervals);
    }

    #[Test]
    public function every_scheduled_job_is_an_application_job_and_none_is_added_or_lost(): void {
        $jobs = [];
        foreach ($this->schedule()->getRecurringMessages() as $message) {
            $provider = $message->getProvider();
            $messages = iterator_to_array(
                $provider->getMessages(new MessageContext(
                    'default',
                    (string) $provider,
                    $message->getTrigger(),
                    new DateTimeImmutable(),
                )),
                false,
            );
            self::assertCount(1, $messages);
            $job = $messages[0]->job;
            self::assertInstanceOf(SchedulerJobInterface::class, $job);
            self::assertInstanceOf(CronJob::class, $job);
            self::assertInstanceOf(SchedulerJobContext::class, $messages[0]->context);
            self::assertSame((string) $provider, $messages[0]->context->id);
            $jobs[(string) $provider] = $job::class;
        }

        self::assertSame(self::JOBS, $jobs);
    }

    /**
     * orisai ran every due job in its own process, so a slow `gamesSync` never delayed the time-critical
     * `resultsImport`. lsr/scheduler runs the jobs of a process one after another: the jobs are split into groups, one
     * process (RoadRunner `service`, see .rr.yaml) per group.
     */
    #[Test]
    public function the_results_import_has_a_process_of_its_own_and_every_job_is_in_one_group(): void {
        $groups = [
            'results'     => ['resultsImport'],
            'liga'        => ['gamesSync', 'ligaOutbox', 'playersSync', 'vestSync'],
            'maintenance' => ['clearGroups', 'liveEventsCleanup', 'logArchive'],
        ];

        $actual = [];
        foreach (array_keys($groups) as $group) {
            $schedule = $this->container->getService('scheduler.schedule.group.' . hash('xxh128', $group));
            self::assertInstanceOf(Schedule::class, $schedule);
            $ids = array_map(
                static fn (RecurringMessage $message): string => (string) $message->getProvider(),
                $schedule->getRecurringMessages(),
            );
            sort($ids);
            $actual[$group] = $ids;
        }
        self::assertSame($groups, $actual);
        $grouped = array_merge(...array_values($actual));
        $all = array_keys(self::JOBS);
        sort($grouped);
        sort($all);
        self::assertSame($all, $grouped);

        self::assertInstanceOf(
            SchedulerGroupRunnerInterface::class,
            $this->container->getByType(SchedulerRunnerInterface::class),
        );
    }

    #[Test]
    public function the_games_sync_job_keeps_its_configured_limit_and_timeout(): void {
        $job = $this->container->getByType(GamesSyncJob::class);

        self::assertSame(200, $job->limit);
        self::assertSame(20.0, $job->timeout);
    }

    private function application(): Application {
        return $this->container->getByType(Application::class);
    }

    private function schedule(): Schedule {
        $schedule = $this->container->getService('scheduler.schedule');
        self::assertInstanceOf(Schedule::class, $schedule);
        return $schedule;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function listCommands(): array {
        $output = new BufferedOutput();
        $code = $this->application()->run(new ArrayInput(['command' => 'list', '--format' => 'json']), $output);
        self::assertSame(0, $code);
        /** @var array{commands: list<array<string,mixed>>} $list */
        $list = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
        return $list['commands'];
    }

    /**
     * @return array<string,mixed>
     */
    private function fixture(string $file): array {
        /** @var array<string,mixed> $data */
        $data = json_decode(
            (string) file_get_contents(self::FIXTURES . $file),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        return $data;
    }
}
