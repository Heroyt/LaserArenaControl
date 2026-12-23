<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cron\ClearGroupsJob;
use App\Game\Application\LoadSnapshotRecorder;
use App\Game\Infrastructure\DibiGameSnapshots;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Game\Infrastructure\DibiModeCatalogue;
use App\Models\SystemType;
use DateTimeImmutable;
use InvalidArgumentException;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\GameSnapshotRecord;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\SettingDifference;
use Lsr\LgDomain\Mode\SettingsSnapshot;
use Lsr\Logging\Logger;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The mode catalogue and the snapshots of loads and games. Needs the database installed (`bin/console install`); run
 * with `composer test:integration`. Every test runs in a rolled-back transaction.
 */
final class ModeSnapshotTest extends TestCase
{
    use UnifiedGamesSandbox;

    private const array META = ['mode' => '3-team-csgo-bm', 'loadTime' => 1766000000, 'hash' => 'd41d8cd98f00b204e9800998ecf8427e'];

    private string $mappingFile = '';

    protected function tearDown(): void {
        if ($this->mappingFile !== '') {
            unlink($this->mappingFile);
        }
    }

    #[Test]
    public function a_load_of_a_mapped_mode_keeps_the_settings_of_its_catalogue_mode(): void {
        $this->catalogue()->save($this->mode('csgo', 'Central'));

        $this->recorder(true, '{"byTitle": {"3-TEAM-CSGO-BM": ["csgo", "bm"]}}')->record(SystemType::EVO5, self::META, null);

        $snapshot = $this->catalogue()->snapshotOfLoad('d41d8cd98f00b204e9800998ecf8427e-1766000000');
        self::assertNotNull($snapshot);
        self::assertSame(['csgo', 'bm', System::Evo5], [$snapshot->modeCode, $snapshot->presetCode, $snapshot->system]);
        self::assertNotSame([], $snapshot->values);
    }

    #[Test]
    public function nothing_is_kept_when_switched_off_unmapped_or_not_in_the_catalogue(): void {
        $this->catalogue()->save($this->mode('csgo', 'Central'));
        $mapping = '{"byTitle": {"3-TEAM-CSGO-BM": ["csgo", null]}}';

        $this->recorder(false, $mapping)->record(SystemType::EVO5, self::META, null);
        $this->recorder(true, '{"byTitle": {"3-TEAM-CSGO": ["csgo", null]}}')->record(SystemType::EVO5, self::META, 3);
        $this->recorder(true, '{"byTitle": {"3-TEAM-CSGO-BM": ["missing", null]}}')->record(SystemType::EVO5, self::META, null);
        // A broken catalogue mode or mapping file must not reach the load either
        $this->recorder(true, '{')->record(SystemType::EVO5, self::META, null);
        $this->recorder(true, '{"byTitle": {"3-TEAM-CSGO-BM": ["csgo", "no-such-preset"]}}')->record(SystemType::EVO5, self::META, null);

        self::assertSame(0, $this->rowCount('mode_load_snapshots'));
    }

    #[Test]
    public function local_modes_are_seen_by_their_arena_and_a_saved_mode_replaces_the_one_of_its_code(): void {
        $catalogue = $this->catalogue();
        $catalogue->save($this->mode('csgo', 'Central'));
        $catalogue->save($this->mode('house', 'Of the arena', false), true, 7);
        $catalogue->save($this->mode('csgo', 'Renamed'));

        self::assertSame('Renamed', $catalogue->byCode('csgo', 7)?->name);
        self::assertNull($catalogue->byCode('house'));
        self::assertSame('Of the arena', $catalogue->byCode('house', 7)?->name);
        self::assertSame(['csgo'], array_map(static fn (GameMode $mode): string => $mode->code, $catalogue->modes()));
        self::assertCount(2, $catalogue->modes(7));
    }

    #[Test]
    public function a_local_and_a_central_mode_never_share_a_code(): void {
        $catalogue = $this->catalogue();
        $catalogue->save($this->mode('csgo', 'Central'));
        $catalogue->save($this->mode('house', 'Of the arena', false), true, 7);

        foreach ([[null, 'csgo'], [0, 'csgo'], [7, 'CSGO']] as [$arena, $code]) {
            try {
                $catalogue->save($this->mode($code, 'Mine', false), true, $arena);
                self::fail('A local mode took the code of a central one.');
            } catch (InvalidArgumentException) {
            }
        }
        try {
            $catalogue->save($this->mode('House', 'Central house'));
            self::fail('A central mode took the code of a local one.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(
            ['Central', 'Of the arena'],
            array_map(static fn (GameMode $mode): string => $mode->name, $catalogue->modes(7)),
        );
    }

    #[Test]
    public function the_daily_job_drops_only_old_loads_that_no_game_was_played_from(): void {
        $played = time() - 8 * 86400;
        $insert = 'INSERT INTO [mode_load_snapshots] ([load_id], [snapshot], [created_at]) VALUES (%s, \'{}\', NOW() - INTERVAL %i DAY)';
        $this->db->query($insert, 'played-' . $played, 8);
        $this->db->query($insert, 'unplayed-' . $played, 8);
        $this->db->query($insert, 'recent-' . (time() - 6 * 86400), 6);
        $this->db->insert('evo5_games', [
            'code'  => 'load-played',
            'start' => new DateTimeImmutable('@' . ($played + 300)),
            // As the legacy models store it
            'meta'  => base64_encode((string) igbinary_serialize(['hash' => 'played', 'loadTime' => $played])),
        ]);
        // The job of the application, without the RoadRunner metrics a test run has not got
        $bus = App::getServiceByType(CommandBus::class);
        self::assertNotNull($bus);
        $job = new ClearGroupsJob($bus, new DibiLoadSnapshots($this->db), $this->createStub(Metrics::class));

        $job->run(new SchedulerJobContext('clearGroups', new DateTimeImmutable(), null));

        $left = [];
        foreach ($this->db->query('SELECT [load_id], [game_code] FROM [mode_load_snapshots] ORDER BY [load_id]')->fetchAll() as $row) {
            $left[(string) strtok((string) $row->load_id, '-')] = $row->game_code;
        }
        self::assertSame(['played' => 'load-played', 'recent' => null], $left);
    }

    #[Test]
    public function the_snapshot_of_a_game_comes_back_and_goes_with_the_game(): void {
        $this->db->insert('games', ['code' => 'snapshot', 'system' => 'evo5', 'start' => '2026-12-01 10:00:00']);
        $id = $this->db->getInsertId();
        $snapshots = new DibiGameSnapshots($this->db);
        $record = new GameSnapshotRecord(
            new SettingsSnapshot('csgo', System::Evo5, null, [], ['lives' => 5], [], true),
            manual: true,
            rankable: false,
            differences: [new SettingDifference('lives', 5, 9)],
        );

        $snapshots->save($id, $record);
        $snapshots->save($id, $record);

        self::assertEquals($record, $snapshots->find($id));
        $this->db->delete('games', ['[id] = %i', $id]);
        self::assertNull($snapshots->find($id));
    }

    private function catalogue(): DibiModeCatalogue {
        return App::getServiceByType(DibiModeCatalogue::class) ?? self::fail('No mode catalogue service.');
    }

    private function recorder(bool $enabled, string $mapping): LoadSnapshotRecorder {
        if ($this->mappingFile !== '') {
            unlink($this->mappingFile);
        }
        $file = tempnam(sys_get_temp_dir(), 'mapping');
        self::assertIsString($file);
        file_put_contents($file, $mapping);
        $this->mappingFile = $file;

        return new LoadSnapshotRecorder(
            $this->catalogue(),
            new DibiLoadSnapshots($this->db),
            new Logger(ROOT . 'logs/', 'modes-test'),
            $enabled,
            $file,
        );
    }

    private function mode(string $code, string $name, bool $rankable = true): GameMode {
        return GameMode::fromArray([
            'code'     => $code,
            'name'     => $name,
            'type'     => 'TEAM',
            'rankable' => $rankable,
            'presets'  => ['bm' => ['code' => 'bm', 'name' => 'Blaster']],
        ]);
    }
}
