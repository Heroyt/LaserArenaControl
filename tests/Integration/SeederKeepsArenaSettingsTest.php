<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\Gate\Logic\ScreenTriggerType;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\GateType;
use App\Install\Seeder;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `bin/console install` runs on every container start: it adds what is missing and leaves what the arena has set.
 *
 * Needs the database installed (run with `composer test:integration`). Changed rows are put back after the test.
 */
final class SeederKeepsArenaSettingsTest extends TestCase
{
    private mixed $printTemplate = null;
    private int $screenOrder = 0;
    private int $screenId = 0;

    protected function setUp(): void {
        self::assertTrue(Seeder::install());
        $this->printTemplate = Info::get('default_print_template');

        $gate = GateType::getBySlug('default');
        self::assertNotNull($gate);
        $screen = $gate->getScreensForTrigger(ScreenTriggerType::GAME_ENDED)[0] ?? null;
        self::assertInstanceOf(GateScreenModel::class, $screen);
        $this->screenId = (int) $screen->id;
        $this->screenOrder = $screen->order;
    }

    protected function tearDown(): void {
        Info::set('default_print_template', $this->printTemplate);
        DB::update(GateScreenModel::TABLE, ['order' => $this->screenOrder], ['id_screen = %i', $this->screenId]);
        $this->forgetCaches();
    }

    #[Test]
    public function a_second_start_keeps_the_print_template_and_the_default_gate(): void {
        Info::set('default_print_template', 'the-arenas-own');
        DB::update(GateScreenModel::TABLE, ['order' => 42], ['id_screen = %i', $this->screenId]);
        $this->forgetCaches();
        $before = $this->rows();

        self::assertTrue(Seeder::install());

        $this->forgetCaches();
        self::assertSame('the-arenas-own', Info::get('default_print_template', null, false));
        self::assertEquals($before, $this->rows());
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function rows(): array {
        $rows = [];
        foreach ([GateType::TABLE, GateScreenModel::TABLE] as $table) {
            $rows[$table] = array_map(
                static fn (object $row): array => (array) $row,
                DB::select($table, '*')->fetchAll(cache: false),
            );
        }
        return $rows;
    }

    private function forgetCaches(): void {
        Info::clearStaticCache();
        /** @var Cache $cache */
        $cache = App::getService('cache');
        $cache->clean([Cache::All => true]);
        ModelRepository::clearInstances();
    }
}
